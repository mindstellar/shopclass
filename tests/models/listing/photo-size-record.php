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
 * A listing photo's own size is kept in t_resource.i_width and i_height: written by the upload,
 * rewritten by Regenerate from the file it cuts from, and read back with the photo's row.
 *
 * Usage:  php tests/models/listing/photo-size-record.php        (standalone, own scratch database)
 *         php tests/run-models.php photo-size-record             (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/image-engine.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

$admin = api_admin_boot('osc_models_photo_size_record');

use mindstellar\listing\PhotoService;

$p      = DB_TABLE_PREFIX;
$locale = seed_locale($admin);
$cars   = seed_category($admin, 'Cars', null, $locale);
scratchdb_forget_cache();
test_image_engine(false);

$prefs = static function (array $values): void {
    foreach ($values as $name => $value) {
        Preference::getInstance()->set($name, $value);
    }
    osc_reset_preferences();
};
$prefs(array('dimNormal' => '640x480', 'dimPreview' => '480x340', 'dimThumbnail' => '240x200', 'force_aspect_image' => '1', 'keep_original_image' => '1', 'maxSizeKb' => '20480'));

$dir    = test_temp_dir('photo-size-record');
$upload = static function (int $w, int $h) use ($dir): array {
    $path = $dir . '/' . uniqid('up', true) . '.png';
    $im   = imagecreatetruecolor($w, $h);
    imagefill($im, 0, 0, imagecolorallocate($im, 30, 90, 160));
    imagepng($im, $path);
    imagedestroy($im);

    return array('error' => array(UPLOAD_ERR_OK), 'tmp_name' => array($path), 'size' => array(filesize($path)));
};
$stored = static function (array $files, int $item): array {
    $photos = new PhotoService();
    $photos->store($files, $item);

    return $photos->storedRows()[0] ?? array();
};
$size = static fn (array $row): string => ($row['i_width'] ?? 'null') . 'x' . ($row['i_height'] ?? 'null');
$file = static function (array $row, string $suffix = ''): string {
    $info = @getimagesize(osc_base_path() . $row['s_path'] . $row['pk_i_id'] . $suffix . '.' . $row['s_extension']);

    return $info ? $info[0] . 'x' . $info[1] : 'missing';
};
$fresh = static fn (array $row): array => ItemResource::getInstance()->findByPrimaryKey((int) $row['pk_i_id']) ?: array();

harness_section('The upload records the photo\'s own size');
$item = seed_item($admin, $cars, null, 'Big photo');
$row  = $stored($upload(1200, 900), $item);
pin('the stored row carries the upload\'s size', '1200x900', $size($row));
pin('...not the normal file\'s', '640x480', $file($row));
pin('the listing\'s photo list carries it too', '1200x900', $size(ItemResource::getInstance()->getAllResourcesFromItem($item)[0] ?? array()));

harness_section('Regenerate records the size it cuts from');
$prefs(array('dimNormal' => '1600x1200'));
PhotoService::regenerateImages($row);
pin('with the original kept, the size stays the original\'s and normal grows to it', array('1200x900', '1200x900'), array($size($fresh($row)), $file($row)));

$old = seed_photo($admin, $item, array('s_name' => 'old', 's_extension' => 'png', 's_content_type' => 'image/png', 's_path' => $row['s_path']));
copy(osc_base_path() . $row['s_path'] . $row['pk_i_id'] . '.png', osc_base_path() . $row['s_path'] . $old . '.png');
$oldRow = $fresh(array('pk_i_id' => $old));
pin('an old photo has no size', 'nullxnull', $size($oldRow));
PhotoService::regenerateImages($oldRow);
pin('...until it is regenerated', '1200x900', $size($fresh($oldRow)));

harness_section('Without the original, the normal file is the most there is');
$prefs(array('dimNormal' => '640x480', 'keep_original_image' => '0'));
$small = $stored($upload(800, 600), seed_item($admin, $cars, null, 'No original'));
pin('the upload records its own size', '800x600', $size($small));
$prefs(array('dimNormal' => '1600x1200'));
PhotoService::regenerateImages($small);
pin('after a bigger box, Regenerate records the normal file it cut from, not enlarged', array('640x480', '640x480'), array($size($fresh($small)), $file($small)));

harness_section('The migration');
$migration = require ABS_PATH . 'oc-includes/osclass/installer/migrations/0108_resource_size.php';
$admin->query("ALTER TABLE {$p}t_resource DROP COLUMN i_width, DROP COLUMN i_height");
$migration->up(\mindstellar\database\Connection::getInstance());
$migration->up(\mindstellar\database\Connection::getInstance());
$columns = array();
foreach ($admin->query("SHOW COLUMNS FROM {$p}t_resource WHERE Field IN ('i_width', 'i_height')")->fetch_all(MYSQLI_ASSOC) as $column) {
    $columns[] = $column['Field'] . ' ' . $column['Type'] . ' ' . $column['Null'];
}
pin('adds both columns, and a second run changes nothing', array('i_width smallint(5) unsigned YES', 'i_height smallint(5) unsigned YES'), str_replace('smallint unsigned', 'smallint(5) unsigned', $columns));

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
