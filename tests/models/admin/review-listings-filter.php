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
