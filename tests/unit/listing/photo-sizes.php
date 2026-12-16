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
 * PhotoSizes::candidates() lists the files a listing photo really has: the sizes match the files
 * an upload writes, a photo with no recorded size lists none, equal widths list once, and the
 * original only when kept, unmarked and wider than normal. URLs go through the resource filters.
 *
 * DB-free.  Usage: php tests/unit/listing/photo-sizes.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/image-engine.php';

use mindstellar\listing\PhotoService;
use mindstellar\listing\PhotoSizes;

$dir = test_temp_dir('photo-sizes');
foreach (array('maxSizeKb' => '20480', 'allowedExt' => 'jpg,png', 'dimNormal' => '640x480', 'dimPreview' => '480x340', 'dimThumbnail' => '240x200', 'keep_original_image' => '1', 'force_aspect_image' => '1') as $name => $value) {
    osc_set_preference($name, $value);
}
test_image_engine(false);

$row = static fn (?int $w, ?int $h): array => array(
    'pk_i_id' => '7', 'fk_i_item_id' => '3', 's_name' => 'x', 's_extension' => 'jpg', 's_content_type' => 'image/jpeg',
    's_path' => 'oc-content/uploads/0/', 's_storage' => 'local',
    'i_width' => $w === null ? null : (string) $w, 'i_height' => $h === null ? null : (string) $h,
);
/** "name WxH" for each candidate, smallest first. */
$list = static fn (array $candidates): array => array_map(static fn (array $c): string => $c['name'] . ' ' . $c['width'] . 'x' . $c['height'], $candidates);

harness_section('The sizes match the files an upload writes');
$uploaded = static function (int $w, int $h) use ($dir): array {
    $path = $dir . "/src-{$w}x{$h}-" . uniqid() . '.png';
    $im   = imagecreatetruecolor($w, $h);
    imagefill($im, 0, 0, imagecolorallocate($im, 40, 120, 40));
    imagepng($im, $path);
    imagedestroy($im);
    $photos = new PhotoService();
    $photos->prepare(array('error' => array(UPLOAD_ERR_OK), 'tmp_name' => array($path), 'size' => array(filesize($path))));
    $photo = (new ReflectionProperty($photos, 'prepared'))->getValue($photos)[$path];
    $files = array();
    foreach (array('_thumbnail' => 'thumbnail', '_preview' => 'preview', '' => 'normal', '_original' => 'original') as $suffix => $name) {
        $size = isset($photo['files'][$suffix]) ? @getimagesize($photo['files'][$suffix]) : false;
        if ($size) {
            $files[$name] = $size[0] . 'x' . $size[1];
        }
    }
    $photos->discardPrepared();

    return array($photo['width'], $photo['height'], $files);
};
foreach (array('1' => 'own shape kept', '0' => 'padded to the box') as $force => $mode) {
    osc_set_preference('force_aspect_image', (string) $force);
    foreach (array(array(4000, 3000), array(1000, 1500), array(333, 777), array(641, 479), array(300, 200), array(900, 120)) as [$w, $h]) {
        [$realW, $realH, $files] = $uploaded($w, $h);
        $candidates = PhotoSizes::candidates($row($realW, $realH));
        $wrong      = array();
        foreach ($candidates as $c) {
            if (($files[$c['name']] ?? 'missing') !== $c['width'] . 'x' . $c['height']) {
                $wrong[] = $c['name'] . ' says ' . $c['width'] . 'x' . $c['height'] . ', file is ' . ($files[$c['name']] ?? 'missing');
            }
        }
        $fileWidths = array_unique(array_map(static fn (string $s): int => (int) $s, array_diff_key($files, array('original' => 1))));
        pin("$mode, {$w}x{$h}: each size is its file's size", array(), $wrong);
        pin("$mode, {$w}x{$h}: every width written is listed once", count($fileWidths), count(array_diff(array_column($candidates, 'name'), array('original'))));
    }
}
osc_set_preference('force_aspect_image', '1');

harness_section('Smallest first, equal widths once');
pin('a large photo lists each size', array('thumbnail 240x180', 'preview 454x340', 'normal 640x480', 'original 4000x3000'), $list(PhotoSizes::candidates($row(4000, 3000))));
pin('a photo smaller than every box is listed once, as normal', array('normal 200x150'), $list(PhotoSizes::candidates($row(200, 150))));
pin('a photo between two boxes keeps the smaller one apart', array('thumbnail 240x180', 'normal 400x300'), $list(PhotoSizes::candidates($row(400, 300))));

harness_section('No recorded size: no sizes are claimed');
pin('a photo not rebuilt since the sizes changed lists nothing', array(), PhotoSizes::candidates($row(null, null)));
pin('nor does a row read before the columns existed', array(), PhotoSizes::candidates(array_diff_key($row(1, 1), array('i_width' => 1, 'i_height' => 1))));

harness_section('The original: kept, recorded and wider than normal');
osc_set_preference('keep_original_image', '0');
pin('not listed when the site does not keep originals', array('thumbnail 240x180', 'preview 454x340', 'normal 640x480'), $list(PhotoSizes::candidates($row(4000, 3000))));
osc_set_preference('keep_original_image', '1');
pin('not listed when it is no wider than normal', array('thumbnail 240x180', 'preview 454x340', 'normal 600x450'), $list(PhotoSizes::candidates($row(600, 450))));

osc_set_preference('watermark_text', 'Mine');
pin('not listed when photos get a watermark, since the original has none', array('thumbnail 240x180', 'preview 454x340', 'normal 640x480'), $list(PhotoSizes::candidates($row(4000, 3000))));
osc_set_preference('watermark_text', '');
osc_set_preference('watermark_image', 'watermark.png');
pin('nor with an image watermark', array('thumbnail', 'preview', 'normal'), array_column(PhotoSizes::candidates($row(4000, 3000)), 'name'));
osc_set_preference('watermark_image', '');

harness_section('One size rule for files and srcset');
$wrong = array();
foreach (array(array(4000, 3000), array(1000, 1500), array(333, 777), array(641, 479), array(7, 3000), array(3000, 7)) as [$w, $h]) {
    foreach (array(array(640, 480), array(240, 200), array(1600, 1200)) as [$bw, $bh]) {
        foreach (array(true, false) as $up) {
            $img  = imagecreatetruecolor($w, $h);
            $path = $dir . '/fit.png';
            imagepng($img, $path);
            imagedestroy($img);
            $processor = mindstellar\image\Processor::site();
            $out       = $processor->resizeTo($processor->open($path), $bw, $bh, true, $up);
            if (mindstellar\image\Processor::fitSize($w, $h, $bw, $bh, $up) !== array($out->width, $out->height)) {
                $wrong[] = "{$w}x{$h} in {$bw}x{$bh}";
            }
        }
    }
}
pin('fitSize() is the size resizeTo() writes', array(), $wrong);

harness_section('URLs come through the resource filters');
$cdn = static fn (string $base, array $resource): string => 'https://cdn.example.test/' . $resource['s_path'];
osc_add_filter('resource_path', $cdn);
$urls = array_column(PhotoSizes::candidates($row(4000, 3000)), 'url', 'name');
osc_remove_filter('resource_path', $cdn);
pin('every size is served from the filtered base', array(
    'thumbnail' => 'https://cdn.example.test/oc-content/uploads/0/7_thumbnail.jpg',
    'preview'   => 'https://cdn.example.test/oc-content/uploads/0/7_preview.jpg',
    'normal'    => 'https://cdn.example.test/oc-content/uploads/0/7.jpg',
    'original'  => 'https://cdn.example.test/oc-content/uploads/0/7_original.jpg',
), $urls);
$built = PhotoSizes::candidates($row(4000, 3000), static fn (array $r, string $variant): string => 'u:' . $variant);
pin('a URL builder gets each size\'s variant', array('u:thumbnail', 'u:preview', 'u:', 'u:original'), array_column($built, 'url'));

exit(harness_result());
