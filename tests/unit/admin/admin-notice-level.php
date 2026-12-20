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
 * Notice levels: default from type, round trip, title rules, the critical hide refusal,
 * ordering and the attention lists.
 *
 * Usage: php tests/unit/admin/admin-notice-level.php
 */

declare(strict_types=1);

define('WEB_PATH', 'https://example.com/');

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/fake-key-value.php';

use mindstellar\admin\AdminNotice;
use mindstellar\admin\AdminNoticeFeed;
use mindstellar\admin\AdminNotices;
use mindstellar\admin\AdminNoticeStore;
use mindstellar\admin\AdminNoticeView;
use mindstellar\model\KeyValue;

final class EmptyFeed extends AdminNoticeFeed
{
    public function notices(AdminNoticeStore $s, int $admin, bool $moderator, int $now): array
    {
        return [[], true];
    }
}

$now     = 1_800_000_000;
$clock   = static fn (): int => $now;
$service = static fn (): AdminNotices => new AdminNotices(new AdminNoticeStore(new KeyValue(), $clock), new EmptyFeed(), $clock, true);
$reset   = static function (): void {
    KeyValue::$rows   = [];
    KeyValue::$broken = false;
    KeyValue::$calls  = 0;
};
$ids = static fn (array $list): array => array_map(static fn (AdminNotice $n): string => $n->id, $list);

harness_section('default level');
pin('error is action', 'action', (new AdminNotice('a', 'error', 'x'))->level);
pin('warning is headsup', 'headsup', (new AdminNotice('a', 'warning', 'x'))->level);
pin('unknown level follows the type', 'action', (new AdminNotice('a', 'error', 'x', level: 'bogus'))->level);
pin('explicit level wins over type', 'critical', (new AdminNotice('a', 'info', 'x', level: 'critical'))->level);
pin('old stored row without a level', 'action', AdminNotice::fromArray(['id' => 'a', 'type' => 'error', 'text' => 'x'])->level);
pin('critical groups as action', 'action', (new AdminNotice('a', 'info', 'x', level: 'critical'))->group());
pin('headsup error groups as headsup', 'headsup', (new AdminNotice('a', 'error', 'x', level: 'headsup'))->group());
check('critical cannot hide', !(new AdminNotice('a', 'error', 'x', level: 'critical'))->canHide());
check('action can hide', (new AdminNotice('a', 'error', 'x'))->canHide());

harness_section('store round trip');
$reset();
$s = $service();
$s->raise('warning', 'Disk is full', ['id' => 'disk', 'level' => 'critical', 'title' => '<b>Disk</b> full']);
$n = $service()->view(1, false)->active[0] ?? null;
pin('level survives the store', 'critical', $n?->level);
pin('title is cleaned', 'Disk full', $n?->title);
$reset();
$service()->raise('info', 'Long', ['id' => 'long', 'title' => str_repeat('ü', 200)]);
pin('title capped at 120', 120, mb_strlen($service()->view(1, false)->active[0]->title, 'UTF-8'));
$reset();
$service()->raise('info', 'Plain', ['id' => 'plain']);
pin('no title stays empty', '', $service()->view(1, false)->active[0]->title);

harness_section('critical hide');
$reset();
$s = $service();
$s->raise('error', 'Site down', ['id' => 'down', 'level' => 'critical']);
$s->raise('error', 'Fix me', ['id' => 'fix']);
check('critical hide refused', !$s->hide(1, false, 'down'));
pin('no snooze written', [], array_values(array_filter(array_keys(KeyValue::$rows['admin_notice'] ?? []), static fn ($k) => str_starts_with((string) $k, 'snooze:'))));
check('action hide works', $s->hide(1, false, 'fix'));
pin('critical stays active', ['down'], $ids($s->view(1, false)->critical()));

harness_section('old snooze ignored');
$reset();
(new KeyValue())->set('admin_notice', 'snooze:1:down', '{"until":' . ($now + 999) . '}', $now + 999);
$s = $service();
$s->raise('error', 'Site down', ['id' => 'down', 'level' => 'critical']);
$view = $s->view(1, false);
pin('critical with an old snooze is active', ['down'], $ids($view->active));
pin('and not hidden', [], $ids($view->hidden));

harness_section('order and lists');
$view = new AdminNoticeView([
    new AdminNotice('h-new', 'info', 'x', since: 300),
    new AdminNotice('a-old', 'error', 'x', since: 100),
    new AdminNotice('c-old', 'info', 'x', since: 50, level: 'critical'),
    new AdminNotice('a-new', 'error', 'x', since: 200),
    new AdminNotice('c-new', 'info', 'x', since: 60, level: 'critical'),
    new AdminNotice('h-old', 'warning', 'x', since: 10),
]);
pin('critical, action, headsup, newest first', ['c-new', 'c-old', 'a-new', 'a-old', 'h-new', 'h-old'], $ids($view->active));
pin('critical()', ['c-new', 'c-old'], $ids($view->critical()));
pin('attention()', ['c-new', 'c-old', 'a-new', 'a-old'], $ids($view->attention()));
pin('actionCount counts action and critical', 4, $view->actionCount());
pin('count unchanged', 6, $view->count());

harness_section('actions button');
$osc = AdminNoticeView::actions(new AdminNotice('c', 'error', 'x', level: 'critical'), false);
check('critical has no Hide button', !str_contains($osc, 'data-osc-notice-hide'));
check('action has a Hide button', str_contains(AdminNoticeView::actions(new AdminNotice('c', 'error', 'x'), false), 'data-osc-notice-hide'));

exit(harness_result());
