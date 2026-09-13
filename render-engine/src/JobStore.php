<?php

declare(strict_types=1);

final class JobStore
{
    public function __construct(private readonly string $root)
    {
        foreach (['uploads', 'masks', 'outputs', 'jobs'] as $dir) {
            $path = $this->root . '/' . $dir;
            if (!is_dir($path)) {
                mkdir($path, 0775, true);
            }
        }
    }

    public function newId(): string
    {
        return bin2hex(random_bytes(8));
    }

    public function uploadPath(string $id, string $ext = 'png'): string
    {
        return $this->root . '/uploads/' . $id . '.' . $ext;
    }

    public function maskDir(string $id): string
    {
        $dir = $this->root . '/masks/' . $id;
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        return $dir;
    }

    public function outputPath(string $id): string
    {
        return $this->root . '/outputs/' . $id . '.png';
    }

    /** @param array<string, mixed> $job */
    public function save(array $job): void
    {
        $id = (string) $job['id'];
        $path = $this->root . '/jobs/' . $id . '.json';
        file_put_contents($path, json_encode($job, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /** @return array<string, mixed>|null */
    public function load(string $id): ?array
    {
        if (!preg_match('/^[a-f0-9]{16}$/', $id)) {
            return null;
        }
        $path = $this->root . '/jobs/' . $id . '.json';
        if (!is_file($path)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($path), true);
        return is_array($data) ? $data : null;
    }

    public function resolveFile(string $kind, string $id, string $name): ?string
    {
        if (!preg_match('/^[a-f0-9]{16}$/', $id)) {
            return null;
        }
        $base = basename($name);
        if ($base !== $name || !preg_match('/^[a-z0-9._-]+$/i', $base)) {
            return null;
        }
        $path = match ($kind) {
            'upload' => $this->root . '/uploads/' . $id . '.' . pathinfo($base, PATHINFO_EXTENSION),
            'mask' => $this->root . '/masks/' . $id . '/' . $base,
            'output' => $this->root . '/outputs/' . $id . '.png',
            default => null,
        };
        if ($path === null || !is_file($path)) {
            return null;
        }
        $realRoot = realpath($this->root);
        $realFile = realpath($path);
        if ($realRoot === false || $realFile === false || !str_starts_with($realFile, $realRoot)) {
            return null;
        }
        return $realFile;
    }
}
