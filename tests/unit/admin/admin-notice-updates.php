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
 * The heads-up notices for plugin, theme and language updates: shown with a count, gone at zero,
 * hideable, not for moderators, and quiet when the check was never saved.
 *
 * DB-free.  Usage:  php tests/unit/admin/admin-notice-updates.php
 */

declare(strict_types=1);

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/fake-key-value.php';

use mindstellar\admin\AdminNoticeFeed;
use mindstellar\admin\AdminNotices;
use mindstellar\admin\AdminNoticeStore;
use mindstellar\admin\UpdateNotices;
use mindstellar\model\KeyValue;

ini_set('error_log', (string) tempnam(sys_get_temp_dir(), 'update_notices_'));

final class DoneFeed extends AdminNoticeFeed
{
    public function notices(AdminNoticeStore $s, int $admin, bool $moderator, int $now): array
    {
        return [[], true];
    }
}

$service = static fn (): AdminNotices => new AdminNotices(new AdminNoticeStore(), new DoneFeed(), null, true);
$seed    = static function (array $counts): void {
    KeyValue::$rows = [];
    foreach ($counts as $kind => $count) {
        osc_update_check_save($kind, ['checked' => time(), 'count' => $count, 'to_update' => []]);
    }
};
/** @return array<string,array{0:string,1:string,2:string,3:string}> id => [text, title, link, level] */
$rows = static function (AdminNotices $n, bool $moderator = false, int $admin = 1): array {
    $out = [];
    foreach ($n->view($admin, $moderator)->active as $row) {
        $out[$row->id] = [$row->text, $row->title, $row->link, $row->level];
    }
    ksort($out);

    return $out;
};

harness_section('a row with the count for each kind');
$seed(['plugins' => 3, 'themes' => 1, 'languages' => 2]);
$n = $service();
UpdateNotices::register($n);
$got = $rows($n);
pin('the ids', ['update:languages', 'update:plugins', 'update:themes'], array_keys($got));
pin('plugins', ['3 plugin updates', '', '?page=plugins', 'headsup'], $got['update:plugins']);
pin('themes, singular', ['1 theme update', '', '?page=appearance', 'headsup'], $got['update:themes']);
pin('languages', ['2 language updates', '', '?page=languages', 'headsup'], $got['update:languages']);

harness_section('gone at zero');
$seed(['plugins' => 0, 'themes' => 0, 'languages' => 1]);
$n = $service();
UpdateNotices::register($n);
pin('only languages', ['update:languages'], array_keys($rows($n)));

harness_section('no saved check');
KeyValue::$rows = [];
$n = $service();
UpdateNotices::register($n);
pin('no rows', [], $rows($n));
$n = $service();
UpdateNotices::register($n, static function (string $kind): array {
    throw new RuntimeException('store down');
});
pin('a failing read gives no rows', [], $rows($n));

harness_section('hide');
$seed(['plugins' => 2]);
$n = $service();
UpdateNotices::register($n);
check('admin 1 hides it', $n->hide(1, false, 'update:plugins'));
check('admin 1 no longer sees it', !isset($rows($n, false, 1)['update:plugins']));
check('admin 2 still sees it', isset($rows($n, false, 2)['update:plugins']));

harness_section('moderators');
$seed(['plugins' => 2, 'themes' => 2, 'languages' => 2]);
$n = $service();
UpdateNotices::register($n);
pin('a moderator sees none', [], $rows($n, true));

harness_section('a new count after a hide');
$seed(['plugins' => 2, 'themes' => 1]);
$n = $service();
UpdateNotices::register($n);
pin('two plugins', '2 plugin updates', $rows($n)['update:plugins'][0] ?? null);
osc_update_check_save('plugins', ['checked' => time(), 'count' => 0, 'to_update' => []]);
check('hide another row', $n->hide(1, false, 'update:themes'));
pin('the same service reads the new count', [], $rows($n));

harness_section('switched on for the admin');
$seed(['plugins' => 4]);
osc_remove_hook('init_admin', '_osc_admin_toolbar_init');
$n = $service();
test_instance(AdminNotices::class, $n);
osc_run_hook('init_admin');
pin('init_admin adds the plugin notice', '4 plugin updates', $rows($n)['update:plugins'][0] ?? null);

exit(harness_result());
