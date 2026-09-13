<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$dir = $root . '/fixtures';
if (!is_dir($dir)) {
    mkdir($dir, 0775, true);
}

$w = 640;
$h = 360;
$im = imagecreatetruecolor($w, $h);
$bg = imagecolorallocate($im, 48, 52, 58);
$floor = imagecolorallocate($im, 72, 68, 64);
$booth = imagecolorallocate($im, 90, 92, 96);
imagefill($im, 0, 0, $bg);
imagefilledrectangle($im, 0, 260, 639, 359, $floor);
imagefilledrectangle($im, 80, 70, 560, 280, $booth);

$markers = [
    [[0, 0, 100], 120, 90, 80, 40],       // white LED strip
    [[255, 0, 255], 220, 140, 90, 70],    // acrylic
    [[0, 255, 0], 330, 140, 70, 70],      // glass
    [[255, 0, 0], 420, 150, 50, 50],      // chrome
    [[0, 255, 255], 500, 200, 40, 40],    // remove
    [[255, 255, 0], 120, 200, 90, 50],    // matte metal
];

foreach ($markers as [$rgb, $x, $y, $mw, $mh]) {
    $c = imagecolorallocate($im, $rgb[0], $rgb[1], $rgb[2]);
    imagefilledrectangle($im, $x, $y, $x + $mw - 1, $y + $mh - 1, $c);
}

$path = $dir . '/sample-markers.png';
imagepng($im, $path);
imagedestroy($im);
echo "Wrote $path\n";
