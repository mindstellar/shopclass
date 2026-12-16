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
 * osc_resource_image() prints a listing photo's <img> with every real size in srcset, and
 * osc_resource_image_data() gives the same facts to a gallery script. The <img> is read as HTML.
 *
 * DB-free.  Usage: php tests/unit/listing/resource-image-helper.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

foreach (array('dimNormal' => '640x480', 'dimPreview' => '480x340', 'dimThumbnail' => '240x200', 'keep_original_image' => '1', 'force_aspect_image' => '1') as $name => $value) {
    osc_set_preference($name, $value);
}

$row = static fn (int $id, ?int $w, ?int $h): array => array(
    'pk_i_id' => (string) $id, 'fk_i_item_id' => '3', 's_name' => 'x', 's_extension' => 'jpg', 's_content_type' => 'image/jpeg',
    's_path' => 'oc-content/uploads/0/', 's_storage' => 'local',
    'i_width' => $w === null ? null : (string) $w, 'i_height' => $h === null ? null : (string) $h,
);
$base = osc_base_url() . 'oc-content/uploads/0/';

/** The attributes of the one <img> in $html, or null when there is not exactly one element. */
$img = static function (string $html): ?array {
    $doc = new DOMDocument();
    @$doc->loadHTML('<!DOCTYPE html><html><body>' . $html . '</body></html>');
    $body = $doc->getElementsByTagName('body')->item(0);
    if ($body === null || $body->childNodes->length !== 1 || $body->firstChild->nodeName !== 'img') {
        return null;
    }
    $out = array();
    foreach ($body->firstChild->attributes as $attr) {
        $out[$attr->name] = $attr->value;
    }

    return $out;
};
/** "url width" pairs of a srcset. */
$srcset = static fn (string $value): array => array_map('trim', explode(',', $value));

$view = View::getInstance();
$view->_exportVariableToView('item', array('pk_i_id' => '3', 'locale' => array('en_US' => array('s_title' => 'Red bike'))));

harness_section('The current photo of the loop');
$view->_exportVariableToView('resources', array($row(7, 4000, 3000), $row(8, 200, 150)));
check('first photo of the loop', osc_has_item_resources());
$a = $img(osc_resource_image()) ?? array();
pin('srcset lists every size with its real width', array(
    $base . '7_thumbnail.jpg 240w', $base . '7_preview.jpg 454w', $base . '7.jpg 640w', $base . '7_original.jpg 4000w',
), $srcset($a['srcset'] ?? ''));
pin('src is the preview', $base . '7_preview.jpg', $a['src'] ?? null);
pin('width and height are those of src', array('454', '340'), array($a['width'] ?? null, $a['height'] ?? null));
pin('sizes defaults to 100vw', '100vw', $a['sizes'] ?? null);
pin('lazy by default, decoded async', array('lazy', 'async'), array($a['loading'] ?? null, $a['decoding'] ?? null));
pin('alt is the listing title', 'Red bike', $a['alt'] ?? null);
check('no class, no fetchpriority unless asked', !isset($a['class']) && !isset($a['fetchpriority']));

check('second photo of the loop', osc_has_item_resources());
$a = $img(osc_resource_image()) ?? array();
pin('a photo smaller than every box lists one size', array($base . '8.jpg 200w'), $srcset($a['srcset'] ?? ''));
pin('src falls to the size that serves the preview', array($base . '8.jpg', '200', '150'), array($a['src'] ?? null, $a['width'] ?? null, $a['height'] ?? null));
check('the loop ends', !osc_has_item_resources());
pin('no photo prints nothing', '', osc_resource_image(array('photo' => '')));
pin('no photo has no data', array(), osc_resource_image_data(array('photo' => array())));

harness_section('Options');
$a = $img(osc_resource_image(array(
    'photo' => $row(7, 4000, 3000), 'sizes' => '(min-width: 1100px) 770px, 100vw', 'loading' => 'eager',
    'fetchpriority' => 'high', 'class' => 'stage', 'src' => 'normal',
))) ?? array();
pin('sizes hint, eager, high priority, class', array('(min-width: 1100px) 770px, 100vw', 'eager', 'high', 'stage'), array($a['sizes'] ?? null, $a['loading'] ?? null, $a['fetchpriority'] ?? null, $a['class'] ?? null));
pin('src can be another size', array($base . '7.jpg', '640', '480'), array($a['src'] ?? null, $a['width'] ?? null, $a['height'] ?? null));
$a = $img(osc_resource_image(array('photo' => $row(7, 4000, 3000), 'loading' => 'soon', 'fetchpriority' => 'now'))) ?? array();
pin('unknown loading is lazy, unknown fetchpriority is left out', array('lazy', null), array($a['loading'] ?? null, $a['fetchpriority'] ?? null));
$a = $img(osc_resource_image(array('photo' => $row(9, null, null)))) ?? array();
pin('a photo with no recorded size shows the file asked for', $base . '9_preview.jpg', $a['src'] ?? null);
pin('...with no srcset, sizes, width or height it cannot vouch for', array(null, null, null, null), array($a['srcset'] ?? null, $a['sizes'] ?? null, $a['width'] ?? null, $a['height'] ?? null));
$d = osc_resource_image_data(array('photo' => $row(9, null, null), 'src' => 'original'));
pin('...and the normal file stands in for the original and for full', array($base . '9.jpg', '', 0, $base . '9.jpg'), array($d['src'] ?? null, $d['srcset'] ?? null, $d['width'] ?? null, $d['full'] ?? null));

harness_section('Escaping and extra attributes');
$hostile = '"><script>alert(1)</script>';
$html    = osc_resource_image(array('photo' => $row(7, 4000, 3000), 'alt' => $hostile, 'class' => $hostile, 'sizes' => $hostile));
$a       = $img($html);
check('a hostile alt, class and sizes stay one <img>', $a !== null, $html);
pin('the hostile alt is kept as text', $hostile, $a['alt'] ?? null);
pin('the hostile class is kept as text', $hostile, $a['class'] ?? null);
$a = $img(osc_resource_image(array('photo' => $row(7, 4000, 3000), 'attrs' => array(
    'data-gallery-stage' => true, 'data-index' => 2, 'data-note' => $hostile, 'data-off' => false,
    'onerror' => 'alert(1)', 'src' => 'https://evil.test/x.jpg', 'Data-Up' => 'x', 'a b' => 'x', 'x"y' => 'x',
)))) ?? array();
pin('a true attribute prints its name alone', '', $a['data-gallery-stage'] ?? null);
pin('values are escaped', array('2', $hostile), array($a['data-index'] ?? null, $a['data-note'] ?? null));
pin('false, event handlers, core attributes and bad names are dropped', array(), array_values(array_intersect(array_keys($a), array('data-off', 'onerror', 'data-up', 'a', 'b', 'x"y'))));
pin('src is not replaced by attrs', $base . '7_preview.jpg', $a['src'] ?? null);

harness_section('A REST Photo');
$rest = array(
    'id' => 12, 'thumbnail' => 'https://cdn.test/12_thumbnail.jpg', 'preview' => 'https://cdn.test/12_preview.jpg', 'normal' => 'https://cdn.test/12.jpg', 'original' => null,
    'sizes' => array(
        array('name' => 'normal', 'url' => 'https://cdn.test/12.jpg', 'width' => 1600, 'height' => 1200),
        array('name' => 'thumbnail', 'url' => 'https://cdn.test/12_thumbnail.jpg', 'width' => 480, 'height' => 360),
        array('name' => 'preview', 'url' => 'https://cdn.test/12 preview.jpg', 'width' => 960, 'height' => 720),
    ),
);
$a = $img(osc_resource_image(array('photo' => $rest, 'alt' => 'Lamp'))) ?? array();
pin('srcset from the API sizes, smallest first, a space encoded', array(
    'https://cdn.test/12_thumbnail.jpg 480w', 'https://cdn.test/12%20preview.jpg 960w', 'https://cdn.test/12.jpg 1600w',
), $srcset($a['srcset'] ?? ''));
pin('src and its size', array('https://cdn.test/12 preview.jpg', '960', '720', 'Lamp'), array($a['src'] ?? null, $a['width'] ?? null, $a['height'] ?? null, $a['alt'] ?? null));
$d = osc_resource_image_data(array('photo' => array('id' => 3, 'thumbnail' => 'https://cdn.test/3t.jpg', 'preview' => 'https://cdn.test/3p.jpg', 'normal' => 'https://cdn.test/3.jpg', 'sizes' => array()), 'src' => 'thumbnail'));
pin('a REST Photo whose size is not recorded yet shows the file asked for, with no srcset', array('https://cdn.test/3t.jpg', '', 0, 'https://cdn.test/3.jpg'), array($d['src'] ?? null, $d['srcset'] ?? null, $d['width'] ?? null, $d['full'] ?? null));
pin('a REST Photo with no sizes prints nothing', '', osc_resource_image(array('photo' => array('id' => 1, 'preview' => 'https://cdn.test/1.jpg'))));

harness_section('Data for a gallery script');
$data = osc_resource_image_data(array('photo' => $row(7, 4000, 3000)));
pin('full is the original when kept and wider', $base . '7_original.jpg', $data['full'] ?? null);
pin('src, width, height, alt', array($base . '7_preview.jpg', 454, 340, 'Red bike'), array($data['src'] ?? null, $data['width'] ?? null, $data['height'] ?? null, $data['alt'] ?? null));
pin('srcset matches the <img>', $img(osc_resource_image(array('photo' => $row(7, 4000, 3000))))['srcset'] ?? null, $data['srcset'] ?? null);
osc_set_preference('keep_original_image', '0');
pin('full is the normal size when originals are not kept', $base . '7.jpg', osc_resource_image_data(array('photo' => $row(7, 4000, 3000)))['full'] ?? null);
osc_set_preference('keep_original_image', '1');
pin('full of a REST Photo is its largest size', 'https://cdn.test/12.jpg', osc_resource_image_data(array('photo' => $rest))['full'] ?? null);

exit(harness_result());
