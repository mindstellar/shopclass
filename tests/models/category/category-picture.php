<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * The category picture: saved and cleared from the edit drawer into t_category.s_icon, refused
 * when it is not an image address, and read back by osc_category_picture_url() in each size.
 *
 * Usage:  php tests/models/category/category-picture.php
 *         php tests/run-models.php category-picture
 */

require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\admin\ajax\CategoryAjax;

$admin = api_admin_boot('osc_models_category_picture');
$p     = DB_TABLE_PREFIX;
require_once ABS_PATH . 'oc-includes/osclass/helpers/hCategories.php';

$locale = seed_locale($admin);
seed_currency($admin);
foreach (['language' => $locale, 'currency' => 'USD'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
if (!function_exists('osc_add_flash_ok_message')) {
    function osc_add_flash_ok_message($msg, $section = 'pubMessages')
    {
    }
}

/** Run a drawer handler with the posted values and return what it answered. */
$call = static function (string $method, array $post): array {
    foreach (['id', 'parent_id', 's_icon', 'i_expiration_days', 'b_price_enabled'] as $k) {
        Params::unsetParam($k);
    }
    foreach ($post as $k => $v) {
        Params::setParam($k, $v);
    }
    $handler = (new ReflectionClass(CategoryAjax::class))->newInstanceWithoutConstructor();
    ob_start();
    $handler->$method();

    return json_decode((string) ob_get_clean(), true) ?? ['unparsed' => true];
};
// The shared Category object holds the rows it read; a page reads them again on its next load.
$reload = static function (): void {
    (new ReflectionProperty(Category::class, 'instance'))->setValue(null, null);
};
$stored = static fn (int $id): ?string => $admin->query("SELECT s_icon FROM {$p}t_category WHERE pk_i_id = $id")->fetch_row()[0] ?? null;
$edit   = static fn (int $id, array $more = []): array => $call('editPost', ['id' => (string) $id, $locale . '#s_name' => 'Lamps', 'i_expiration_days' => '0', 'b_price_enabled' => '1'] + $more);
/** The helper for $id read the way a theme loop reads it: the category as the current one. */
$current = static function (int $id, string $size = 'preview') use ($reload): string {
    $reload();
    View::getInstance()->_exportVariableToView('category', Category::getInstance()->findByPrimaryKey($id));

    return osc_category_picture_url($size);
};

$lamps = seed_category($admin, 'Lamps', null, $locale);
$library = seed_exec(
    $admin,
    "INSERT INTO {$p}t_resource (s_owner_type, i_owner_id, s_name, s_extension, s_content_type, s_path, s_storage, dt_created)
     VALUES ('library', 0, 'lamp', 'jpg', 'image/jpeg', 'oc-content/uploads/library/0/', 'local', NOW())",
    '',
    []
);
$upload = '/oc-content/uploads/library/0/' . $library . '.jpg';

harness_section('save and clear');
$r = $edit($lamps, ['s_icon' => 'http://localhost' . $upload]);
pin('a picture is saved, as a site path for this site', [0, $upload], [$r['error'] ?? null, $stored($lamps)]);
pin('the helper returns the preview size of an upload', 'http://localhost/oc-content/uploads/library/0/' . $library . '_preview.jpg', $current($lamps));
pin('and each other size', [
    'http://localhost/oc-content/uploads/library/0/' . $library . '_thumbnail.jpg',
    'http://localhost/oc-content/uploads/library/0/' . $library . '.jpg',
    '',
], [$current($lamps, 'thumbnail'), $current($lamps, 'normal'), $current($lamps, 'huge')]);
$reload();
pin('and by category id', 'http://localhost/oc-content/uploads/library/0/' . $library . '_thumbnail.jpg', osc_category_picture_url('thumbnail', $lamps));

$edit($lamps, ['s_icon' => 'https://cdn.example.test/lamp.png']);
pin('a link is kept as it is', 'https://cdn.example.test/lamp.png', $stored($lamps));
pin('and is the same address in every size', ['https://cdn.example.test/lamp.png', 'https://cdn.example.test/lamp.png'], [$current($lamps, 'thumbnail'), $current($lamps, 'normal')]);

$edit($lamps);
pin('a form without the field leaves the picture alone', 'https://cdn.example.test/lamp.png', $stored($lamps));

$r = $edit($lamps, ['s_icon' => 'javascript:alert(1)']);
pin('a value that is not an image address is refused, with the reason', [3, true], [$r['error'] ?? null, str_contains((string) ($r['msg'] ?? ''), 'picture')]);
pin('and the picture stays as it was', 'https://cdn.example.test/lamp.png', $stored($lamps));
$r = $edit($lamps, ['s_icon' => 'https://cdn.example.test/' . str_repeat('a', 260) . '.png']);
pin('an address too long to keep is refused', [3, 'https://cdn.example.test/lamp.png'], [$r['error'] ?? null, $stored($lamps)]);

$edit($lamps, ['s_icon' => '']);
pin('an empty value clears it', '', (string) $stored($lamps));
$reload();
pin('and the helper returns nothing', ['', ''], [$current($lamps), osc_category_picture_url('preview', $lamps)]);
pin('an unknown category has none', '', osc_category_picture_url('preview', 99999));

harness_section('create');
$r  = $call('editPost', ['id' => '', $locale . '#s_name' => 'Rugs', 'i_expiration_days' => '0', 'b_price_enabled' => '1', 's_icon' => '/rug.webp']);
pin('a new category keeps its picture', [0, '/rug.webp'], [$r['error'] ?? null, $stored((int) ($r['id'] ?? 0))]);
$r = $call('editPost', ['id' => '', $locale . '#s_name' => 'Bad', 'i_expiration_days' => '0', 'b_price_enabled' => '1', 's_icon' => 'ftp://x/y.png']);
pin('a bad picture refuses the new category', [2, 0], [$r['error'] ?? null, (int) $admin->query("SELECT COUNT(*) FROM {$p}t_category_description WHERE s_name = 'Bad'")->fetch_row()[0]]);

harness_section('cache');
$edit($lamps, ['s_icon' => '/one.png']);
Category::getInstance()->toTree();
$before = \mindstellar\cache\CacheGroup::generation('category');
$edit($lamps, ['s_icon' => '/two.png']);
check('a save moves the category cache on', \mindstellar\cache\CacheGroup::generation('category') !== $before);
$row = array_values(array_filter(\mindstellar\category\CategoryQuery::enabledRows() ?? [], static fn (array $c): bool => (int) $c['pk_i_id'] === $lamps))[0] ?? [];
pin('the cached rows carry the new picture', '/two.png', $row['s_icon'] ?? null);

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
