<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/src/bootstrap.php';

function assert_true(bool $ok, string $msg): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: $msg\n");
        exit(1);
    }
}

$tmp = sys_get_temp_dir() . '/render-engine-test-' . bin2hex(random_bytes(4));
mkdir($tmp, 0775, true);

$im = imagecreatetruecolor(20, 10);
$bg = imagecolorallocate($im, 10, 10, 10);
imagefill($im, 0, 0, $bg);
$led = imagecolorallocate($im, 0, 0, 100);
$acryl = imagecolorallocate($im, 255, 0, 255);
imagefilledrectangle($im, 0, 0, 4, 4, $led); // 25 pixels
imagefilledrectangle($im, 10, 2, 12, 3, $acryl); // 6 pixels
$src = $tmp . '/src.png';
imagepng($im, $src);
imagedestroy($im);

$rules = Ruleset::load($root . '/config/render-rules.json');
$detector = new MarkerDetector();
$out = $detector->detect($src, $rules, $tmp . '/masks', 'testdetect000000');

assert_true($out['width'] === 20 && $out['height'] === 10, 'dimensions');
$byName = [];
foreach ($out['detections'] as $d) {
    $byName[$d['name']] = $d;
}
assert_true(isset($byName['white_led']), 'LED detected');
assert_true($byName['white_led']['pixel_count'] === 25, 'LED pixel count, got ' . ($byName['white_led']['pixel_count'] ?? 0));
assert_true($byName['white_led']['rgb'] === [0, 0, 100], 'LED rgb');
assert_true(isset($byName['clear_acrylic']) && $byName['clear_acrylic']['pixel_count'] === 6, 'acrylic count');
assert_true(!isset($byName['glass']), 'glass absent');
assert_true(is_file($tmp . '/masks/white_led-mask.png'), 'LED mask written');

$compiler = new PromptCompiler();
$prompt = $compiler->compile($rules, $out, ['kelvin' => 3500, 'intensity' => 'high']);
assert_true(str_contains($prompt, 'WHITE_LED_MASK detected'), 'prompt names LED');
assert_true(str_contains($prompt, 'RGB(0,0,100)'), 'prompt has RGB');
assert_true(str_contains($prompt, '3500 K'), 'kelvin override');
assert_true(str_contains($prompt, 'Do not search the image for RGB values yourself'), 'model not used for RGB');

echo "OK\n";
