<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * A listing photo is never enlarged: a small upload makes no file wider than itself, a large
 * one fits each box, and with "Keep each photo's own shape" off the small photo sits unscaled
 * on the full box. Runs with GD, and with Imagick when it is loaded.
 *
 * DB-free.  Usage: php tests/unit/media/photo-no-upscale.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/image-engine.php';

use mindstellar\listing\PhotoService;

$dir = test_temp_dir('photo-no-upscale');
foreach (array('maxSizeKb' => '20480', 'allowedExt' => 'jpg,png', 'dimNormal' => '640x480', 'dimPreview' => '480x340', 'dimThumbnail' => '240x200', 'keep_original_image' => '0') as $name => $value) {
    osc_set_preference($name, $value);
}

$source = static function (int $w, int $h) use ($dir): string {
    $path = $dir . "/src-{$w}x{$h}-" . uniqid() . '.png';
    $im   = imagecreatetruecolor($w, $h);
    imagefill($im, 0, 0, imagecolorallocate($im, 200, 40, 40));
    imagepng($im, $path);
    imagedestroy($im);

    return $path;
};

/** Each size prepare() wrote, as "WxH", and the real size it reports. */
$sizes = static function (string $file): array {
    $photos = new PhotoService();
    $photos->prepare(array('error' => array(UPLOAD_ERR_OK), 'tmp_name' => array($file), 'size' => array(filesize($file))));
    $photo = (new ReflectionProperty($photos, 'prepared'))->getValue($photos)[$file] ?? array('files' => array());
    $out   = array();
    foreach (array('' => 'normal', '_preview' => 'preview', '_thumbnail' => 'thumbnail') as $suffix => $name) {
        $size       = @getimagesize($photo['files'][$suffix] ?? '');
        $out[$name] = $size ? $size[0] . 'x' . $size[1] : 'missing';
    }
    $out['real'] = isset($photo['width']) ? $photo['width'] . 'x' . $photo['height'] : 'none';
    $photos->discardPrepared();

    return $out;
};

// The opaque columns along the middle row of a PNG.
$opaqueWidth = static function (string $file): int {
    $im = imagecreatefrompng($file);
    imagepalettetotruecolor($im);
    $y  = intdiv(imagesy($im), 2);
    $n  = 0;
    for ($x = 0; $x < imagesx($im); $x++) {
        $n += ((imagecolorat($im, $x, $y) >> 24) & 0x7f) < 64 ? 1 : 0;
    }

    return $n;
};

$engines = array('GD' => false);
if (extension_loaded('imagick')) {
    $engines['Imagick'] = true;
}

foreach ($engines as $engine => $imagick) {
    test_image_engine($imagick);
    osc_set_preference('force_aspect_image', '1');

    harness_section($engine . ': a small photo is never enlarged');
    pin('a 300x200 upload makes no file wider than 300', array('normal' => '300x200', 'preview' => '300x200', 'thumbnail' => '240x160', 'real' => '300x200'), $sizes($source(300, 200)));

    harness_section($engine . ': a large photo fits each box');
    pin('a 4000x3000 upload fits each box', array('normal' => '640x480', 'preview' => '454x340', 'thumbnail' => '240x180', 'real' => '4000x3000'), $sizes($source(4000, 3000)));

    harness_section($engine . ': own shape off still pads to the box');
    osc_set_preference('force_aspect_image', '0');
    $small  = $source(300, 200);
    $photos = new PhotoService();
    $photos->prepare(array('error' => array(UPLOAD_ERR_OK), 'tmp_name' => array($small), 'size' => array(filesize($small))));
    $normal = (new ReflectionProperty($photos, 'prepared'))->getValue($photos)[$small]['files'][''] ?? '';
    $size   = @getimagesize($normal);
    pin('the normal file is the whole box', '640x480', $size ? $size[0] . 'x' . $size[1] : 'missing');
    pin('...with the photo on it at its own width', 300, $normal === '' ? 0 : $opaqueWidth($normal));
    $photos->discardPrepared();
}

exit(harness_result());
