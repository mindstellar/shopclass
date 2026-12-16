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
 * A listing's photos carry `sizes`: every file with its real width, smallest first, the same
 * list PhotoSizes gives themes. The original is listed only when the site keeps originals.
 * Usage: php tests/unit/api/listing-photo-sizes.php
 */

require_once __DIR__ . '/../../lib/api-boot.php';

use mindstellar\api\schema\Schema;
use mindstellar\api\schema\Validator;
use mindstellar\api\serializer\CustomFieldSerializer;
use mindstellar\api\serializer\ExtensionMembers;
use mindstellar\api\serializer\Extensions;
use mindstellar\api\serializer\ListingSerializer;
use mindstellar\listing\PhotoSizes;

foreach (['dimNormal' => '640x480', 'dimPreview' => '480x340', 'dimThumbnail' => '240x200', 'keep_original_image' => '1', 'force_aspect_image' => '1'] as $name => $value) {
    osc_set_preference($name, $value);
}

$links = new TestLinks('https://site.test');
$build = static fn (bool $originals): ListingSerializer => new ListingSerializer($links, new Extensions(new ExtensionMembers(), static function (string $m): void {
}), new CustomFieldSerializer(), false, $originals);
$row = static fn (?int $w, ?int $h): array => [
    'pk_i_id' => '100', 'fk_i_item_id' => '42', 's_path' => 'oc-content/uploads/0/', 's_extension' => 'jpg', 's_storage' => 'local',
    'i_width' => $w === null ? null : (string) $w, 'i_height' => $h === null ? null : (string) $h,
];
$names = static fn (array $photo): array => array_map(static fn (array $s): string => $s['name'] . ' ' . $s['width'], $photo['sizes']);

harness_section('sizes of a recorded photo');
$photo = $build(true)->photos([$row(1280, 960)])[0];
pin('every file, smallest first', ['thumbnail 240', 'preview 454', 'normal 640', 'original 1280'], $names($photo));
pin('a size carries its height', 960, $photo['sizes'][3]['height']);
pin('urls are the photo links', ['https://site.test/oc-content/uploads/0/100_thumbnail.jpg', 'https://site.test/oc-content/uploads/0/100_preview.jpg', 'https://site.test/oc-content/uploads/0/100.jpg', 'https://site.test/oc-content/uploads/0/100_original.jpg'], array_column($photo['sizes'], 'url'));
pin('widths match PhotoSizes', array_column(PhotoSizes::candidates($row(1280, 960)), 'width'), array_column($photo['sizes'], 'width'));

harness_section('originals');
pin('no original when the API hides originals', ['thumbnail 240', 'preview 454', 'normal 640'], $names($build(false)->photos([$row(1280, 960)])[0]));
osc_set_preference('keep_original_image', '0');
pin('no original when the site does not keep them', ['thumbnail 240', 'preview 454', 'normal 640'], $names($build(true)->photos([$row(1280, 960)])[0]));
osc_set_preference('keep_original_image', '1');

harness_section('small and old photos');
pin('a small photo is never enlarged', ['thumbnail 240', 'normal 300'], $names($build(true)->photos([$row(300, 200)])[0]));
pin('a photo whose size is not recorded yet lists no sizes', [], $names($build(true)->photos([$row(null, null)])[0]));

harness_section('schema');
$validator = new Validator(Schema::components());
pin('the response matches the Photo schema', [], $validator->check(Schema::ref('Photo'), $photo));
$broken = $photo;
unset($broken['sizes'][0]['width']);
check('a size without a width fails the schema', $validator->check(Schema::ref('Photo'), $broken) !== []);

exit(harness_result());
