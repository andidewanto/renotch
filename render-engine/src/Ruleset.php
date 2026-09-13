<?php

declare(strict_types=1);

final class Ruleset
{
    /** @var array<string, mixed> */
    private array $data;

    /** @param array<string, mixed> $data */
    private function __construct(array $data)
    {
        $this->data = $data;
    }

    public static function load(string $path): self
    {
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException('Unable to read rules file: ' . $path);
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !isset($decoded['rules']) || !is_array($decoded['rules'])) {
            throw new RuntimeException('Invalid render-rules.json');
        }
        return new self($decoded);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->data;
    }

    public function matchMode(): string
    {
        $match = $this->data['match'] ?? [];
        return is_array($match) && isset($match['mode']) ? (string) $match['mode'] : 'exact';
    }

    public function tolerance(): int
    {
        $match = $this->data['match'] ?? [];
        return is_array($match) && isset($match['tolerance']) ? (int) $match['tolerance'] : 0;
    }

    public function preserveGeometry(): bool
    {
        return (bool) ($this->data['preserve_geometry'] ?? true);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function rules(): array
    {
        /** @var list<array<string, mixed>> $rules */
        $rules = $this->data['rules'];
        return $rules;
    }

    public function rgbKey(array $rgb): string
    {
        return sprintf('%d,%d,%d', (int) $rgb[0], (int) $rgb[1], (int) $rgb[2]);
    }
}
