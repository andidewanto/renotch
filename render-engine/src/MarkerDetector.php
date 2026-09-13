<?php

declare(strict_types=1);

final class MarkerDetector
{
    /**
     * Scan an image for exact (or tolerance) RGB markers defined in the ruleset.
     *
     * @return array{
     *   width: int,
     *   height: int,
     *   detections: list<array<string, mixed>>,
     *   overlay_path: string,
     *   combined_mask_path: string
     * }
     */
    public function detect(string $imagePath, Ruleset $rules, string $outputDir, string $jobId): array
    {
        $im = $this->loadImage($imagePath);
        $width = imagesx($im);
        $height = imagesy($im);
        $tolerance = max(0, $rules->tolerance());

        $rulesList = $rules->rules();
        $index = [];
        foreach ($rulesList as $i => $rule) {
            $rgb = $rule['rgb'] ?? null;
            if (!is_array($rgb) || count($rgb) < 3) {
                continue;
            }
            $r = (int) $rgb[0];
            $g = (int) $rgb[1];
            $b = (int) $rgb[2];
            $index[] = [
                'i' => $i,
                'r' => $r,
                'g' => $g,
                'b' => $b,
                'rule' => $rule,
                'count' => 0,
                'minX' => $width,
                'minY' => $height,
                'maxX' => -1,
                'maxY' => -1,
                'sumX' => 0,
                'sumY' => 0,
            ];
        }

        $n = count($index);
        $lookup = [];
        if ($tolerance === 0) {
            foreach ($index as $slot => $row) {
                $lookup[$row['r'] . ',' . $row['g'] . ',' . $row['b']] = $slot;
            }
        }

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $rgba = imagecolorat($im, $x, $y);
                $pr = ($rgba >> 16) & 0xFF;
                $pg = ($rgba >> 8) & 0xFF;
                $pb = $rgba & 0xFF;

                $slot = null;
                if ($tolerance === 0) {
                    $key = $pr . ',' . $pg . ',' . $pb;
                    if (isset($lookup[$key])) {
                        $slot = $lookup[$key];
                    }
                } else {
                    for ($s = 0; $s < $n; $s++) {
                        if (
                            abs($pr - $index[$s]['r']) <= $tolerance &&
                            abs($pg - $index[$s]['g']) <= $tolerance &&
                            abs($pb - $index[$s]['b']) <= $tolerance
                        ) {
                            $slot = $s;
                            break;
                        }
                    }
                }
                if ($slot === null) {
                    continue;
                }
                $index[$slot]['count']++;
                $index[$slot]['sumX'] += $x;
                $index[$slot]['sumY'] += $y;
                if ($x < $index[$slot]['minX']) {
                    $index[$slot]['minX'] = $x;
                }
                if ($y < $index[$slot]['minY']) {
                    $index[$slot]['minY'] = $y;
                }
                if ($x > $index[$slot]['maxX']) {
                    $index[$slot]['maxX'] = $x;
                }
                if ($y > $index[$slot]['maxY']) {
                    $index[$slot]['maxY'] = $y;
                }
            }
        }

        if (!is_dir($outputDir) && !mkdir($outputDir, 0775, true) && !is_dir($outputDir)) {
            imagedestroy($im);
            throw new RuntimeException('Unable to create output directory');
        }

        $overlay = imagecreatetruecolor($width, $height);
        imagealphablending($overlay, false);
        imagesavealpha($overlay, true);
        $clear = imagecolorallocatealpha($overlay, 0, 0, 0, 80);
        imagefill($overlay, 0, 0, $clear);
        imagealphablending($overlay, true);
        imagecopy($overlay, $im, 0, 0, 0, 0, $width, $height);

        $combined = imagecreatetruecolor($width, $height);
        $black = imagecolorallocate($combined, 0, 0, 0);
        imagefill($combined, 0, 0, $black);

        $detections = [];
        $totalPixels = max(1, $width * $height);

        foreach ($index as $row) {
            if ($row['count'] === 0) {
                continue;
            }
            $mask = imagecreatetruecolor($width, $height);
            imagealphablending($mask, false);
            imagesavealpha($mask, true);
            $trans = imagecolorallocatealpha($mask, 0, 0, 0, 127);
            imagefill($mask, 0, 0, $trans);
            $white = imagecolorallocatealpha($mask, 255, 255, 255, 0);
            $tint = imagecolorallocatealpha(
                $overlay,
                $row['r'],
                $row['g'],
                $row['b'],
                40
            );
            $combColor = imagecolorallocate($combined, $row['r'], $row['g'], $row['b']);

            $minX = $row['minX'];
            $minY = $row['minY'];
            $maxX = $row['maxX'];
            $maxY = $row['maxY'];

            for ($y = $minY; $y <= $maxY; $y++) {
                for ($x = $minX; $x <= $maxX; $x++) {
                    $rgba = imagecolorat($im, $x, $y);
                    $pr = ($rgba >> 16) & 0xFF;
                    $pg = ($rgba >> 8) & 0xFF;
                    $pb = $rgba & 0xFF;
                    $hit = $tolerance === 0
                        ? ($pr === $row['r'] && $pg === $row['g'] && $pb === $row['b'])
                        : (
                            abs($pr - $row['r']) <= $tolerance &&
                            abs($pg - $row['g']) <= $tolerance &&
                            abs($pb - $row['b']) <= $tolerance
                        );
                    if (!$hit) {
                        continue;
                    }
                    imagesetpixel($mask, $x, $y, $white);
                    imagesetpixel($overlay, $x, $y, $tint);
                    imagesetpixel($combined, $x, $y, $combColor);
                }
            }

            $cx = (int) round($row['sumX'] / $row['count']);
            $cy = (int) round($row['sumY'] / $row['count']);
            $rule = $row['rule'];
            $name = (string) ($rule['name'] ?? 'marker');
            $maskName = $name . '-mask.png';
            $maskPath = $outputDir . '/' . $maskName;
            imagepng($mask, $maskPath);
            imagedestroy($mask);

            $boxW = $maxX - $minX + 1;
            $boxH = $maxY - $minY + 1;
            $this->strokeRect($overlay, $minX, $minY, $boxW, $boxH, $row['r'], $row['g'], $row['b']);

            $detections[] = [
                'name' => $name,
                'label' => (string) ($rule['label'] ?? $name),
                'type' => (string) ($rule['type'] ?? 'material'),
                'rgb' => [$row['r'], $row['g'], $row['b']],
                'pixel_count' => $row['count'],
                'coverage_percent' => round(100 * $row['count'] / $totalPixels, 4),
                'bbox' => [
                    'x' => $minX,
                    'y' => $minY,
                    'width' => $boxW,
                    'height' => $boxH,
                ],
                'centroid' => ['x' => $cx, 'y' => $cy],
                'mask_file' => $maskName,
                'rule' => $rule,
            ];
        }

        $overlayPath = $outputDir . '/overlay.png';
        $combinedPath = $outputDir . '/combined-mask.png';
        imagepng($overlay, $overlayPath);
        imagepng($combined, $combinedPath);
        imagedestroy($overlay);
        imagedestroy($combined);
        imagedestroy($im);

        return [
            'width' => $width,
            'height' => $height,
            'detections' => $detections,
            'overlay_path' => $overlayPath,
            'combined_mask_path' => $combinedPath,
            'job_id' => $jobId,
        ];
    }

    private function loadImage(string $path)
    {
        $info = @getimagesize($path);
        if ($info === false) {
            throw new RuntimeException('Not a valid image file.');
        }
        $mime = $info['mime'] ?? '';
        $im = match ($mime) {
            'image/png' => imagecreatefrompng($path),
            'image/jpeg' => imagecreatefromjpeg($path),
            'image/webp' => function_exists('imagecreatefromwebp') ? imagecreatefromwebp($path) : false,
            'image/gif' => imagecreatefromgif($path),
            default => false,
        };
        if ($im === false) {
            throw new RuntimeException('Unsupported image type: ' . $mime);
        }
        imagepalettetotruecolor($im);
        return $im;
    }

    private function strokeRect($im, int $x, int $y, int $w, int $h, int $r, int $g, int $b): void
    {
        $color = imagecolorallocate($im, $r, $g, $b);
        imagerectangle($im, $x, $y, $x + $w - 1, $y + $h - 1, $color);
        if ($w > 2 && $h > 2) {
            imagerectangle($im, $x + 1, $y + 1, $x + $w - 2, $y + $h - 2, $color);
        }
    }
}
