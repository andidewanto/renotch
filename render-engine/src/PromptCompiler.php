<?php

declare(strict_types=1);

final class PromptCompiler
{
    /**
     * @param array<string, mixed> $analysis
     * @param array<string, mixed> $overrides LED intensity/kelvin, roughness, etc.
     */
    public function compile(Ruleset $rules, array $analysis, array $overrides = []): string
    {
        $lines = [];
        $lines[] = 'You are an AI rendering engine editing a 3D/CAD still into a photorealistic photograph.';
        $lines[] = 'Work from the attached source image and the attached color-ID / mask reference.';
        $lines[] = 'Do not invent a different product, booth, or camera angle.';
        if ($rules->preserveGeometry()) {
            $lines[] = 'GEOMETRY RULES: preserve silhouette, proportions, panel gaps, fasteners, and camera framing. Do not reshape objects except where a geometry rule explicitly says remove/replace.';
        }
        $lines[] = '';
        $lines[] = 'Marker colors were detected deterministically in software (exact RGB), not by you. Trust the masks and bounding boxes below. Do not search the image for RGB values yourself.';
        $lines[] = '';

        $detections = $analysis['detections'] ?? [];
        if (!is_array($detections) || $detections === []) {
            $lines[] = 'No material-ID markers were found. Make the image photorealistic while strictly preserving geometry and materials as painted.';
            return implode("\n", $lines);
        }

        $byType = ['light' => [], 'material' => [], 'geometry' => []];
        foreach ($detections as $d) {
            $type = (string) ($d['type'] ?? 'material');
            if (!isset($byType[$type])) {
                $byType[$type] = [];
            }
            $byType[$type][] = $d;
        }

        $lines[] = '=== Lighting rules ===';
        if ($byType['light'] === []) {
            $lines[] = '(none detected)';
        } else {
            foreach ($byType['light'] as $d) {
                $lines[] = $this->formatDetection($d, $overrides);
            }
        }
        $lines[] = '';
        $lines[] = '=== Material rules ===';
        if ($byType['material'] === []) {
            $lines[] = '(none detected)';
        } else {
            foreach ($byType['material'] as $d) {
                $lines[] = $this->formatDetection($d, $overrides);
            }
        }
        $lines[] = '';
        $lines[] = '=== Geometry rules ===';
        if ($byType['geometry'] === []) {
            $lines[] = '(none detected)';
        } else {
            foreach ($byType['geometry'] as $d) {
                $lines[] = $this->formatDetection($d, $overrides);
            }
        }
        $lines[] = '';
        $lines[] = 'Apply light falloff, bloom, and bounce only from detected light emitters onto nearby surfaces.';
        $lines[] = 'Keep unmasked regions consistent with the source render, upgraded to photoreal lighting and materials.';

        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $d
     * @param array<string, mixed> $overrides
     */
    private function formatDetection(array $d, array $overrides): string
    {
        $rgb = $d['rgb'] ?? [0, 0, 0];
        $name = (string) ($d['name'] ?? 'marker');
        $label = (string) ($d['label'] ?? $name);
        $bbox = $d['bbox'] ?? [];
        $centroid = $d['centroid'] ?? [];
        $rule = is_array($d['rule'] ?? null) ? $d['rule'] : [];

        $block = [];
        $block[] = sprintf(
            '%s_MASK detected. RGB(%d,%d,%d) — %s (%s).',
            strtoupper($name),
            (int) $rgb[0],
            (int) $rgb[1],
            (int) $rgb[2],
            $label,
            (string) ($d['type'] ?? '')
        );
        $block[] = sprintf(
            'Location: bbox x=%d y=%d w=%d h=%d; centroid (%d,%d); pixels=%d (%.4f%%).',
            (int) ($bbox['x'] ?? 0),
            (int) ($bbox['y'] ?? 0),
            (int) ($bbox['width'] ?? 0),
            (int) ($bbox['height'] ?? 0),
            (int) ($centroid['x'] ?? 0),
            (int) ($centroid['y'] ?? 0),
            (int) ($d['pixel_count'] ?? 0),
            (float) ($d['coverage_percent'] ?? 0)
        );

        $instructions = $rule['instructions'] ?? [];
        if (is_array($instructions)) {
            foreach ($instructions as $line) {
                $block[] = '→ ' . $line;
            }
        }

        if (($d['type'] ?? '') === 'light') {
            $kelvin = $overrides['kelvin'] ?? $rule['temperature'] ?? 4000;
            $intensity = $overrides['intensity'] ?? $rule['intensity'] ?? 'medium';
            $block[] = sprintf('Parameters: color temperature %s K, intensity %s.', $kelvin, $intensity);
            $effects = $rule['effects'] ?? [];
            if (is_array($effects) && $effects !== []) {
                $block[] = 'Effects: ' . implode(', ', array_map('strval', $effects)) . '.';
            }
        }
        if (($d['name'] ?? '') === 'clear_acrylic') {
            $t = $overrides['acrylic_transmission'] ?? $rule['transmission'] ?? 0.9;
            $r = $overrides['acrylic_roughness'] ?? $rule['roughness'] ?? 0.1;
            $block[] = sprintf('Parameters: transmission %s, roughness %s.', $t, $r);
        }
        if (isset($overrides['roughness']) && ($d['type'] ?? '') === 'material' && ($d['name'] ?? '') !== 'clear_acrylic') {
            $block[] = 'Override roughness: ' . $overrides['roughness'] . '.';
        }

        return implode("\n", $block);
    }
}
