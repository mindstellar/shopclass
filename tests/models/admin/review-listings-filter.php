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
 * The admin Listings list: the "waiting for approval" filter and the "Edited, waits for approval"
 * reason.
 *
 * Usage:  php tests/models/admin/review-listings-filter.php       (standalone, own scratch database)
 *         php tests/run-models.php review-listings-filter   (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/seeds.php';

use mindstellar\moderation\ListingApproval;

$admin = scratchdb_session('osc_models_review_filter');
$p     = DB_TABLE_PREFIX;
osc_set_preference('site_mode', 'classifieds');
osc_reset_preferences();
scratchdb_forget_cache();
$en   = seed_locale($admin);
$cars = seed_category($admin, 'Cars', null, $en);
$bikes = seed_category($admin, 'Bikes', null, $en);
$sue  = seed_user($admin, 'sue', 'sue@example.test');
$item = static fn (string $title, int $cat, int $enabled = 1): int => seed_item($admin, $cat, $sue, $title, 10, 1, $enabled);

$post     = $item('Held post', $cars, 0);
ListingApproval::await($post);
$edit     = $item('Held edit', $bikes, 0);
ListingApproval::await($edit, ListingApproval::EDIT);
$validate = $item('Validating', $cars, 1);
ListingApproval::await($validate, ListingApproval::VALIDATE);
$block    = $item('Plain block', $cars, 0);
$live     = $item('Live', $cars);

$rows = static function (array $query): array {
    $table = new ItemsDataTable();
    Params::setParam('iDisplayLength', '50');
    $table->table($query + ['sort' => 'date', 'direction' => 'desc']);
    $titles = array_map(static fn (array $row): string => (string) ($row['s_title'] ?? $row['title'] ?? ''), $table->rawRows());
    sort($titles);

    return $titles;
};

harness_section('the filter');
pin('waiting=1 lists the held post and the held edit only', ['Held edit', 'Held post'], $rows(['waiting' => '1']));
pin('it combines with the category filter', ['Held edit'], $rows(['waiting' => '1', 'catId' => (string) $bikes]));
pin('without it every listing shows', ['Held edit', 'Held post', 'Live', 'Plain block', 'Validating'], $rows([]));
pin('waiting=abc is off', 5, count($rows(['waiting' => 'abc'])));
pin('waiting[]=1 is off', 5, count($rows(['waiting' => ['1']])));
pin('waiting=1 shows as a chip that drops it', [['label' => 'Waiting for approval', 'value' => 'ON', 'url' => osc_admin_base_url(true) . '?page=items']], ItemsDataTable::filterChips(['waiting' => '1'], static fn (string $id): string => $id));
pin('waiting=abc shows no chip', [], ItemsDataTable::filterChips(['waiting' => 'abc'], static fn (string $id): string => $id));

harness_section('status tabs');
$set = static function (int $id, string $sql) use ($admin, $p): void {
    $admin->query("UPDATE {$p}t_item SET $sql WHERE pk_i_id = $id");
};
$expired = $item('Expired', $cars);
$set($expired, 'dt_expiration = DATE_SUB(NOW(), INTERVAL 1 DAY)');
$premium = $item('Premium past date', $cars);
$set($premium, 'b_premium = 1, dt_expiration = DATE_SUB(NOW(), INTERVAL 1 DAY)');
$spam = $item('Spam', $cars);
$set($spam, 'b_spam = 1');
$spamWaiting = $item('Spam and waiting', $cars, 0);
$set($spamWaiting, 'b_spam = 1');
ListingApproval::await($spamWaiting);
$unpaid = $item('Unpaid', $cars, 0);
$set($unpaid, 'b_active = 0, dt_first_pub_date = NULL');
$inactive = $item('Inactive', $cars);
$set($inactive, 'b_active = 0');
scratchdb_forget_cache();

$tabs = [
    'live'    => ['Live', 'Premium past date', 'Validating'],
    'waiting' => ['Held edit', 'Held post', 'Spam and waiting'],
    'blocked' => ['Plain block', 'Spam'],
    'unpaid'  => ['Unpaid'],
];
foreach ($tabs as $tab => $titles) {
    pin("status=$tab lists exactly its listings", $titles, $rows(['status' => $tab]));
}
$all = $rows([]);
pin('All lists every listing', 11, count($all));
pin('an unknown status is ignored', $all, $rows(['status' => 'nope']));
pin('status as an array is ignored', $all, $rows(['status' => ['live']]));
pin('the old waiting=1 link gives the Waiting tab', $tabs['waiting'], $rows(['waiting' => '1']));
pin('an item id stays inside its tab', [], $rows(['status' => 'live', 'itemId' => (string) $post]));
pin('...and finds it in the right tab', ['Held post'], $rows(['status' => 'waiting', 'itemId' => (string) $post]));
pin('...and is not found in another tab', [], $rows(['status' => 'blocked', 'itemId' => (string) $live]));
pin('...also with the old waiting=1 link, in either order', [[], []], [$rows(['itemId' => (string) $live, 'waiting' => '1']), $rows(['waiting' => '1', 'itemId' => (string) $live])]);
pin('an item id with no tab still finds any listing', ['Held post'], $rows(['itemId' => (string) $post]));

$counts = null;
$queries = harness_query_count(static function () use (&$counts): void {
    $counts = (new \mindstellar\listing\ListingQuery())->adminTabCounts();
});
pin('the badge counts match the rows', ['all' => 11] + array_map('count', $tabs), $counts);
pin('...in one query', 1, $queries);

// A tab's number is what a click on it lists, under each filter.
$tabbed = static function (array $query) use ($rows): array {
    $table = new ItemsDataTable();
    $table->table($query + ['sort' => 'date', 'direction' => 'desc']);
    $listed = [];
    foreach (['all' => '', 'live' => 'live', 'waiting' => 'waiting', 'blocked' => 'blocked', 'unpaid' => 'unpaid'] as $tab => $status) {
        parse_str((string) parse_url(ItemsDataTable::statusUrl($query, $status), PHP_URL_QUERY), $link);
        $listed[$tab] = count($rows($link));
    }

    return [$table->tabCounts(), $listed];
};
foreach (['no filter' => [], 'a category' => ['catId' => (string) $bikes], 'a keyword' => ['sSearch' => 'Held'], 'a user' => ['userId' => (string) $sue], 'an item id' => ['itemId' => (string) $post], 'premium' => ['b_premium' => '1'], 'a category in a tab' => ['catId' => (string) $cars, 'status' => 'live'], 'the old waiting=1 link' => ['waiting' => '1'], 'no match' => ['sSearch' => 'zzzz']] as $name => $query) {
    [$badges, $listed] = $tabbed($query);
    pin("the badges match the links with $name", $listed, $badges);
}
pin('the category filter narrows the badges', ['all' => 1, 'live' => 0, 'waiting' => 1, 'blocked' => 0, 'unpaid' => 0], $tabbed(['catId' => (string) $bikes])[0]);
$narrow = static function (Search $search) use ($live): void {
    $search->addConditions(DB_TABLE_PREFIX . 't_item.pk_i_id = ' . $live);
};
osc_add_hook('manage_item_search_conditions', $narrow);
pin("a plugin's condition narrows the badges too", 1, $tabbed([])[0]['all']);
osc_remove_hook('manage_item_search_conditions', $narrow);
$broken = static fn (Search $search) => $search->addConditions('no_such_column = 1');
osc_add_hook('manage_item_search_conditions', $broken);
$table = new ItemsDataTable();
$rows  = $table->table([])['aRows'];
pin("a plugin's broken condition gives an empty list and badges of 0", [[], [0, 0, 0, 0, 0]], [$rows, array_values($table->tabCounts())]);
osc_remove_hook('manage_item_search_conditions', $broken);
$table = new ItemsDataTable();
$table->table(['catId' => (string) $cars]);
pin('the filtered badges take one query', 1, harness_query_count(static fn () => $table->tabCounts()));
check('the tab links keep the other filters', str_contains(ItemsDataTable::statusUrl(['catId' => (string) $cars], 'live'), 'catId=' . $cars . '&status=live'));

harness_section('why hidden');
$reason = static function (int $id): string {
    $method = new ReflectionMethod(ItemsDataTable::class, 'reasonCell');

    return strip_tags((string) $method->invoke(new ItemsDataTable(), $id));
};
pin('a held edit reads Edited, waits for approval', 'Edited, waits for approval', $reason($edit));
pin('a held post has no reason', '', $reason($post));
ItemModerationLog::getInstance()->add($edit, 'keyword', 'cheap', 'title', 'spam');
$admin->query("UPDATE {$p}t_key_value SET dt_updated = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR) WHERE s_group = 'listing_approval' AND s_key = '$edit'");
pin('a newer keyword log entry keeps its own reason', 'keyword: &quot;cheap&quot;', $reason($edit));

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
