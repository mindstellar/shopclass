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
 * The admin lists print what visitors typed as text: a tag in a listing, user, comment, alert, ban
 * rule or log row is escaped in every cell that shows it.
 *
 * DB-backed.  Usage: php tests/unit/admin/admin-lists-escape.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/seeds.php';

const TAG     = '<img src=x onerror=1>';
const ESCAPED = '&lt;img src=x onerror=1&gt;';

$admin = scratchdb_session('osc_admin_lists_escape');
$p     = DB_TABLE_PREFIX;
seed_locale($admin);
seed_currency($admin);
seed_country($admin);
test_sign_in_admin(seed_admin($admin));

$user = seed_user($admin, 'sue', 'sue@example.test');
$set  = static function (string $table, int $id, array $columns, string $key = 'pk_i_id') use ($admin, $p): void {
    $admin->query("UPDATE $p$table SET " . implode(', ', array_map(static fn (string $c): string => "$c = '" . TAG . "'", $columns)) . " WHERE $key = $id");
};
$set('t_user', $user, array('s_name', 's_username', 's_email'));
$category = seed_category($admin, TAG);
$region   = seed_region($admin, 'US', TAG);
$city     = seed_city($admin, $region, TAG, 'US');
$items    = array(seed_item($admin, $category, $user, TAG, 10), seed_item($admin, $category, null, TAG, 10));
foreach ($items as $item) {
    $set('t_item', $item, array('s_contact_name', 's_contact_email'));
    $admin->query("UPDATE {$p}t_item_location SET fk_i_region_id = $region, s_region = '" . TAG . "', fk_i_city_id = $city, s_city = '" . TAG . "', s_country = '" . TAG . "' WHERE fk_i_item_id = $item");
    $admin->query("UPDATE {$p}t_item_stats SET i_num_spam = 1 WHERE fk_i_item_id = $item");
}
seed_comment($admin, $items[0], array('s_title' => TAG, 's_body' => TAG, 's_author_name' => TAG, 's_author_email' => TAG));
seed_alert($admin, TAG);
seed_ban_rule($admin, TAG, TAG, TAG);
// Two rows of one action, which the log shows as one row and a list.
$log = "(NOW(), '" . TAG . "', '" . TAG . "', 1, '" . TAG . "', '1.1.1.1', '" . TAG . "', 1)";
$admin->query("INSERT INTO {$p}t_log (dt_date, s_section, s_action, fk_i_id, s_data, s_ip, s_who, fk_i_who_id) VALUES $log, $log");

foreach (array(
    'ItemsDataTable::table'         => array('image', 'title', 'user', 'category', 'location'),
    'ItemsDataTable::tableReported' => array('title', 'user'),
    'UsersDataTable::table'         => array('email', 'username', 'name'),
    'CommentsDataTable::table'      => array('author', 'comment'),
    'AlertsDataTable::table'        => array('email'),
    'BanRulesDataTable::table'      => array('name', 'ip', 'email'),
    'LogsDataTable::table'          => array('section', 'action', 'who', 'details'),
) as $method => $cells) {
    [$class, $table] = explode('::', $method);
    harness_section($method);
    $_GET = array('iDisplayLength' => '10', 'iPage' => '1');
    Params::init();
    $list = new $class();
    $list->$table(Params::getParamsAsArray());
    $rows = $list->getData()['aRows'];
    check('it has rows', $rows !== array());
    foreach ($rows as $i => $row) {
        pin("row $i: no cell holds the tag", array(), array_keys(array_filter($row, static fn ($cell): bool => str_contains((string) $cell, '<img src=x'))));
        pin("row $i: the cells that show it, escaped", $cells, array_values(array_filter($cells, static fn (string $cell): bool => str_contains((string) ($row[$cell] ?? ''), ESCAPED))));
    }
}

harness_section('two-line records');
require_once ABS_PATH . 'oc-admin/themes/modern/parts/ui.php';
AdminThemes::getInstance()->declare(['features' => ['record-rows', 'folded-columns']]);
seed_page($admin, 'sample-page', TAG);
foreach ([new UsersDataTable(), new PagesDataTable()] as $list) {
    $data = $list->table(Params::getParamsAsArray());
    pin('a later getData call returns the same records and columns', $data, $list->getData());
    ob_start();
    osc_admin_data_table($data);
    $html = (string) ob_get_clean();
    check('the title survives as escaped text', str_contains($html, '<span class="osc-record-title">' . ESCAPED)
        && !str_contains($html, TAG), $html);
    if ($list instanceof PagesDataTable) {
        ob_start();
        osc_admin_data_table($data, ['cell' => static fn ($key) => $key === 'title' ? '<em>Override</em>' : null]);
        $custom = (string) ob_get_clean();
        check('a cell callback overrides the default record', str_contains($custom, '<em>Override</em>') && !str_contains($custom, 'osc-record'));
        check('the only page cannot move in either direction', substr_count($html, ' disabled>') === 2, $html);
        check('the internal name is beside the title', str_contains($html, 'osc-record-meta">sample-page</span>'), $html);
    } else {
        check('email and username belong to the name', str_contains($html, ESCAPED . ' · ' . ESCAPED)
            && !str_contains($html, 'col-email'), $html);
        check('the item count links to this user', str_contains($html, '?page=items&amp;userId=' . $user . '&amp;user='), $html);
    }
}

seed_page($admin, 'plugin-page', 'Second page');
osc_add_filter('pages_processing_row', static function (array $row, array $page): array {
    if ($page['s_internal_name'] === 'plugin-page') {
        $row['title'] = '<em>Plugin page</em>';
    }

    return $row;
});
$data = (new PagesDataTable())->table(Params::getParamsAsArray());
check('a changed row keeps the slug column on all pages', isset($data['aColumns']['internal_name']) && !isset($data['records']));
check('the plugin title survives', in_array('<em>Plugin page</em>', array_column($data['aRows'], 'title'), true));

exit(harness_result());

/* file end: ./tests/unit/admin/admin-lists-escape.php */
