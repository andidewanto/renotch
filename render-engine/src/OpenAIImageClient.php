<?php

declare(strict_types=1);

final class OpenAIImageClient
{
    public function __construct(
        private readonly string $apiKey,
        private readonly string $baseUrl,
        private readonly string $model,
    ) {
    }

    public static function fromEnv(): self
    {
        $key = Env::get('OPENAI_API_KEY', '');
        if ($key === null || $key === '') {
            throw new RuntimeException('OPENAI_API_KEY is not set. Add it to render-engine/.env');
        }
        $base = rtrim((string) Env::get('OPENAI_API_BASE', 'https://api.openai.com/v1'), '/');
        $model = (string) Env::get('OPENAI_IMAGE_MODEL', 'gpt-image-1');
        return new self($key, $base, $model);
    }

    /**
     * Edit/render using the Images API. Sends the source still plus a mask overlay as extra reference.
     *
     * @param list<string> $imagePaths
     * @return array{b64_json?: string, url?: string, raw: array<string, mixed>}
     */
    public function edit(array $imagePaths, string $prompt, ?string $size = null): array
    {
        if ($imagePaths === []) {
            throw new InvalidArgumentException('At least one image is required');
        }

        $url = $this->baseUrl . '/images/edits';
        $post = [
            'model' => $this->model,
            'prompt' => $prompt,
            'n' => '1',
        ];
        if ($size !== null && $size !== '') {
            $post['size'] = $size;
        }

        // gpt-image-1 accepts multiple images as image[] ; dall-e-2 uses a single `image` + optional mask.
        if (count($imagePaths) === 1 || str_contains(strtolower($this->model), 'dall-e-2')) {
            $post['image'] = new CURLFile($imagePaths[0], 'image/png', basename($imagePaths[0]));
            if (isset($imagePaths[1]) && is_file($imagePaths[1])) {
                $post['mask'] = new CURLFile($imagePaths[1], 'image/png', basename($imagePaths[1]));
            }
        } else {
            $i = 0;
            foreach ($imagePaths as $path) {
                $post['image[' . $i . ']'] = new CURLFile($path, 'image/png', basename($path));
                $i++;
            }
        }

        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Unable to init curl');
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $post,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $this->apiKey,
            ],
            CURLOPT_TIMEOUT => 180,
        ]);
        $body = curl_exec($ch);
        $errno = curl_errno($ch);
        $err = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($body === false) {
            throw new RuntimeException('OpenAI request failed: ' . $err . ' (' . $errno . ')');
        }
        $decoded = json_decode((string) $body, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('OpenAI returned non-JSON (HTTP ' . $status . ')');
        }
        if ($status >= 400) {
            $msg = $decoded['error']['message'] ?? ('HTTP ' . $status);
            throw new RuntimeException('OpenAI error: ' . $msg);
        }
        $data = $decoded['data'][0] ?? null;
        if (!is_array($data)) {
            throw new RuntimeException('OpenAI response missing image data');
        }
        return [
            'b64_json' => isset($data['b64_json']) ? (string) $data['b64_json'] : null,
            'url' => isset($data['url']) ? (string) $data['url'] : null,
            'raw' => $decoded,
        ];
    }

    public function saveResult(array $result, string $destPath): void
    {
        if (!empty($result['b64_json'])) {
            $bin = base64_decode((string) $result['b64_json'], true);
            if ($bin === false) {
                throw new RuntimeException('Invalid base64 image from OpenAI');
            }
            if (file_put_contents($destPath, $bin) === false) {
                throw new RuntimeException('Unable to write result image');
            }
            return;
        }
        if (!empty($result['url'])) {
            $bin = file_get_contents((string) $result['url']);
            if ($bin === false) {
                throw new RuntimeException('Unable to download result image');
            }
            file_put_contents($destPath, $bin);
            return;
        }
        throw new RuntimeException('OpenAI result had neither b64_json nor url');
    }
}
