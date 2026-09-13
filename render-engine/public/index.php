<?php

declare(strict_types=1);

/** @var array{root:string,public:string,config:string,storage:string} $app */
$app = require dirname(__DIR__) . '/src/bootstrap.php';

$rules = Ruleset::load($app['config']);
$store = new JobStore($app['storage']);
$detector = new MarkerDetector();
$compiler = new PromptCompiler();

session_start();
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['csrf'];

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$path = rtrim($path, '/') ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function require_csrf(string $token): void
{
    $got = $_POST['csrf'] ?? '';
    if (!hash_equals($token, (string) $got)) {
        http_response_code(400);
        echo 'Invalid CSRF token';
        exit;
    }
}

function send_file(string $path): void
{
    $mime = mime_content_type($path) ?: 'application/octet-stream';
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($path));
    header('X-Content-Type-Options: nosniff');
    readfile($path);
}

function ext_from_upload(array $file): string
{
    $name = strtolower((string) ($file['name'] ?? ''));
    $ext = pathinfo($name, PATHINFO_EXTENSION);
    return in_array($ext, ['png', 'jpg', 'jpeg', 'webp', 'gif'], true) ? $ext : 'png';
}

function save_as_png(string $src, string $dest): void
{
    $info = @getimagesize($src);
    if ($info === false) {
        throw new RuntimeException('Not a valid image.');
    }
    $mime = $info['mime'] ?? '';
    $im = match ($mime) {
        'image/png' => imagecreatefrompng($src),
        'image/jpeg' => imagecreatefromjpeg($src),
        'image/webp' => function_exists('imagecreatefromwebp') ? imagecreatefromwebp($src) : false,
        'image/gif' => imagecreatefromgif($src),
        default => false,
    };
    if ($im === false) {
        throw new RuntimeException('Could not decode image (' . $mime . ').');
    }
    imagepalettetotruecolor($im);
    imagepng($im, $dest);
    imagedestroy($im);
}

$maxBytes = (int) (Env::get('MAX_UPLOAD_BYTES', '20971520') ?? 20971520);
$flashError = null;
$job = null;
$hasKey = (Env::get('OPENAI_API_KEY', '') ?? '') !== '';

if ($path === '/health') {
    header('Content-Type: application/json');
    echo json_encode(['ok' => true, 'host' => $_SERVER['HTTP_HOST'] ?? '']);
    exit;
}

if ($path === '/sample') {
    $sample = $app['root'] . '/fixtures/sample-markers.png';
    if (!is_file($sample)) {
        http_response_code(404);
        echo 'Sample missing';
        exit;
    }
    send_file($sample);
    exit;
}

if (preg_match('#^/media/(upload|mask|output)/([a-f0-9]{16})/([^/]+)$#', $path, $m)) {
    $file = $store->resolveFile($m[1], $m[2], $m[3]);
    if ($file === null) {
        http_response_code(404);
        echo 'Not found';
        exit;
    }
    send_file($file);
    exit;
}

if ($method === 'POST' && $path === '/detect') {
    require_csrf($csrf);
    try {
        if (empty($_FILES['image']) || !is_uploaded_file($_FILES['image']['tmp_name'])) {
            throw new RuntimeException('Choose a 3D/render still to upload.');
        }
        $file = $_FILES['image'];
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Upload failed (code ' . (int) $file['error'] . ').');
        }
        if ((int) $file['size'] > $maxBytes) {
            throw new RuntimeException('File is too large (max ' . (int) ($maxBytes / 1024 / 1024) . ' MB).');
        }
        $id = $store->newId();
        $tmpExt = ext_from_upload($file);
        $tmpPath = $store->uploadPath($id, $tmpExt);
        if (!move_uploaded_file($file['tmp_name'], $tmpPath)) {
            throw new RuntimeException('Could not store upload.');
        }
        $pngPath = $store->uploadPath($id, 'png');
        save_as_png($tmpPath, $pngPath);
        if ($tmpPath !== $pngPath) {
            @unlink($tmpPath);
        }
        $analysis = $detector->detect($pngPath, $rules, $store->maskDir($id), $id);
        $prompt = $compiler->compile($rules, $analysis, []);
        $job = [
            'id' => $id,
            'created_at' => gmdate('c'),
            'source_file' => 'source.png',
            'analysis' => $analysis,
            'prompt' => $prompt,
            'status' => 'detected',
            'error' => null,
            'result_file' => null,
        ];
        $store->save($job);
        header('Location: /?job=' . $id, true, 303);
        exit;
    } catch (Throwable $e) {
        $flashError = $e->getMessage();
    }
}

if ($method === 'POST' && $path === '/render') {
    require_csrf($csrf);
    $id = (string) ($_POST['job_id'] ?? '');
    $job = $store->load($id);
    if ($job === null) {
        $flashError = 'Unknown job. Upload an image first.';
    } else {
        try {
            $overrides = [
                'kelvin' => (string) ($_POST['kelvin'] ?? '4000'),
                'intensity' => (string) ($_POST['intensity'] ?? 'medium'),
                'acrylic_transmission' => (string) ($_POST['acrylic_transmission'] ?? '0.9'),
                'acrylic_roughness' => (string) ($_POST['acrylic_roughness'] ?? '0.1'),
                'roughness' => (string) ($_POST['roughness'] ?? ''),
            ];
            if ($overrides['roughness'] === '') {
                unset($overrides['roughness']);
            }
            $prompt = $compiler->compile($rules, $job['analysis'] ?? [], $overrides);
            $job['prompt'] = $prompt;
            $job['overrides'] = $overrides;
            $job['status'] = 'rendering';
            $store->save($job);

            $client = OpenAIImageClient::fromEnv();
            $source = $store->uploadPath($id, 'png');
            $overlay = $store->maskDir($id) . '/overlay.png';
            $combined = $store->maskDir($id) . '/combined-mask.png';
            $images = [$source];
            if (is_file($overlay)) {
                $images[] = $overlay;
            }
            if (is_file($combined)) {
                $images[] = $combined;
            }
            $result = $client->edit($images, $prompt);
            $out = $store->outputPath($id);
            $client->saveResult($result, $out);
            $job['status'] = 'done';
            $job['result_file'] = basename($out);
            $job['error'] = null;
            $store->save($job);
            header('Location: /?job=' . $id, true, 303);
            exit;
        } catch (Throwable $e) {
            $job['status'] = 'error';
            $job['error'] = $e->getMessage();
            $store->save($job);
            $flashError = $e->getMessage();
        }
    }
}

if ($method === 'GET' && isset($_GET['job'])) {
    $loaded = $store->load((string) $_GET['job']);
    if ($loaded !== null) {
        $job = $loaded;
    } elseif ($flashError === null) {
        $flashError = 'Job not found.';
    }
}

$ruleRows = $rules->rules();
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Material-ID Render Engine</title>
    <link rel="stylesheet" href="/assets/app.css">
</head>
<body>
    <header class="top">
        <div>
            <p class="eyebrow">render.test · OpenAI image API</p>
            <h1>AI rendering engine</h1>
            <p class="lede">Upload a 3D still with color IDs. PHP detects exact RGB markers, compiles lighting/material instructions, then the image model renders them. ChatGPT’s UI is not embedded.</p>
        </div>
        <dl class="meta">
            <div><dt>Host</dt><dd><?= h((string) ($_SERVER['HTTP_HOST'] ?? 'render.test')) ?></dd></div>
            <div><dt>API key</dt><dd class="<?= $hasKey ? 'ok' : 'warn' ?>"><?= $hasKey ? 'configured' : 'missing (.env)' ?></dd></div>
            <div><dt>Match</dt><dd><?= h($rules->matchMode()) ?> RGB ±<?= (int) $rules->tolerance() ?></dd></div>
        </dl>
    </header>

    <?php if ($flashError): ?>
        <div class="banner error" role="alert"><?= h($flashError) ?></div>
    <?php endif; ?>

    <main class="grid">
        <section class="card">
            <h2>1. Source still</h2>
            <form action="/detect" method="post" enctype="multipart/form-data" class="upload">
                <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                <label class="drop" id="drop">
                    <input type="file" name="image" id="image" accept="image/png,image/jpeg,image/webp,image/gif" required>
                    <span id="drop-label">Drop a PNG/JPEG 3D render, or click to choose</span>
                </label>
                <p class="hint">Empty state: nothing uploaded yet. Markers must be painted as flat RGB IDs (not approximated by the model).</p>
                <div class="row">
                    <button type="submit">Detect markers</button>
                    <a class="btn ghost" href="/sample">Download sample IDs</a>
                </div>
            </form>
        </section>

        <section class="card">
            <h2>Rule table</h2>
            <p class="hint">Configurable in <code>config/render-rules.json</code>.</p>
            <table>
                <thead>
                    <tr><th>RGB</th><th>Role</th><th>Name</th></tr>
                </thead>
                <tbody>
                <?php foreach ($ruleRows as $rule): ?>
                    <?php $rgb = $rule['rgb'] ?? [0, 0, 0]; ?>
                    <tr>
                        <td>
                            <span class="swatch" style="background:rgb(<?= (int)$rgb[0] ?>,<?= (int)$rgb[1] ?>,<?= (int)$rgb[2] ?>)"></span>
                            RGB(<?= (int)$rgb[0] ?>,<?= (int)$rgb[1] ?>,<?= (int)$rgb[2] ?>)
                        </td>
                        <td><?= h((string) ($rule['type'] ?? '')) ?></td>
                        <td><?= h((string) ($rule['label'] ?? $rule['name'] ?? '')) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </section>

        <?php if ($job): ?>
            <?php
                $id = (string) $job['id'];
                $dets = $job['analysis']['detections'] ?? [];
            ?>
            <section class="card span-2">
                <h2>2. Detections</h2>
                <div class="previews">
                    <figure>
                        <img src="/media/upload/<?= h($id) ?>/source.png" alt="Source upload">
                        <figcaption>Source</figcaption>
                    </figure>
                    <figure>
                        <img src="/media/mask/<?= h($id) ?>/overlay.png" alt="Marker overlay">
                        <figcaption>PHP overlay</figcaption>
                    </figure>
                    <figure>
                        <img src="/media/mask/<?= h($id) ?>/combined-mask.png" alt="Combined color ID mask">
                        <figcaption>Combined mask</figcaption>
                    </figure>
                </div>
                <?php if (!$dets): ?>
                    <p class="banner warn">No exact RGB markers found. You can still send a photorealistic pass, but no ID-driven lights/materials will be applied.</p>
                <?php else: ?>
                    <ul class="hits">
                        <?php foreach ($dets as $d): ?>
                            <li>
                                <strong><?= h((string) $d['label']) ?></strong>
                                RGB(<?= (int)$d['rgb'][0] ?>,<?= (int)$d['rgb'][1] ?>,<?= (int)$d['rgb'][2] ?>)
                                · <?= (int) $d['pixel_count'] ?> px
                                · bbox <?= (int)$d['bbox']['x'] ?>,<?= (int)$d['bbox']['y'] ?>
                                <?= (int)$d['bbox']['width'] ?>×<?= (int)$d['bbox']['height'] ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>

            <section class="card">
                <h2>3. Compiled instructions</h2>
                <form action="/render" method="post">
                    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                    <input type="hidden" name="job_id" value="<?= h($id) ?>">
                    <div class="controls">
                        <label>LED Kelvin
                            <input type="number" name="kelvin" value="4000" min="1800" max="8000" step="50">
                        </label>
                        <label>LED intensity
                            <select name="intensity">
                                <option>low</option>
                                <option selected>medium</option>
                                <option>high</option>
                            </select>
                        </label>
                        <label>Acrylic transmission
                            <input type="number" name="acrylic_transmission" value="0.9" min="0" max="1" step="0.05">
                        </label>
                        <label>Acrylic roughness
                            <input type="number" name="acrylic_roughness" value="0.1" min="0" max="1" step="0.05">
                        </label>
                    </div>
                    <textarea name="prompt_preview" id="prompt" readonly rows="16"><?= h((string) ($job['prompt'] ?? '')) ?></textarea>
                    <p class="hint">Instructions are regenerated from detections + the controls above when you render.</p>
                    <button type="submit" <?= $hasKey ? '' : 'formnovalidate' ?>>Send to OpenAI image API</button>
                    <?php if (!$hasKey): ?>
                        <p class="hint warn-text">No API key: this will fail with a clear error until <code>OPENAI_API_KEY</code> is set in <code>.env</code>.</p>
                    <?php endif; ?>
                </form>
            </section>

            <section class="card">
                <h2>4. Result</h2>
                <?php if (($job['status'] ?? '') === 'done' && !empty($job['result_file'])): ?>
                    <figure>
                        <img src="/media/output/<?= h($id) ?>/result.png" alt="Rendered output">
                        <figcaption>Saved to storage/outputs/<?= h($id) ?>.png</figcaption>
                    </figure>
                    <p><a class="btn ghost" href="/media/output/<?= h($id) ?>/result.png" download>Download PNG</a></p>
                <?php elseif (($job['status'] ?? '') === 'error'): ?>
                    <p class="banner error"><?= h((string) ($job['error'] ?? 'Render failed')) ?></p>
                <?php else: ?>
                    <p class="empty">No photoreal pass yet. Compile looks good locally; the image model step needs a key.</p>
                <?php endif; ?>
            </section>
        <?php else: ?>
            <section class="card span-2 empty-panel" id="empty-state">
                <h2>Waiting for a still</h2>
                <p>Nothing in the pipeline. Upload a SketchUp/CAD frame with painted IDs, or use the sample image (white LED, acrylic, glass, chrome, cutout, matte metal).</p>
            </section>
        <?php endif; ?>
    </main>
    <footer>
        <p>PHP color-ID parser → masks → prompt compiler → OpenAI Images edits. Geometry / material / lighting rules stay in JSON.</p>
    </footer>
    <script src="/assets/app.js"></script>
</body>
</html>
