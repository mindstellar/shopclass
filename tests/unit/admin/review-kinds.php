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
 * The review kinds a site shows by mode, billing and messaging, and the ones a moderator may see.
 *
 * DB-free.  Usage:  php tests/unit/admin/review-kinds.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\admin\review\ReviewKind;
use mindstellar\admin\review\ReviewKinds;

$site = static function (string $mode, bool $billing, bool $messaging): void {
    osc_set_preference('site_mode', $mode);
    osc_set_preference(\mindstellar\billing\Billing::PREF_ENABLED, $billing ? '1' : '0', \mindstellar\billing\Billing::PREF_GROUP);
    osc_set_preference('enabled_users', '1');
    osc_set_preference('enabled_messaging', $messaging ? '1' : '0');
    osc_reset_preferences();
};
$ids = static fn (array $kinds): array => array_values(array_map(static fn (ReviewKind $k): string => $k->id, $kinds));

$listing  = ['listing.held', 'listing.flagged', 'listing.reported', 'comment.pending'];
$messages = ['message.held', 'conversation.reported'];
$orders   = ['order.return', 'order.to_ship'];

harness_section('by site');
$site('classifieds', true, false);
pin('classifieds with billing on: no order kinds', $listing, $ids((new ReviewKinds())->shown()));
$site('classifieds', true, true);
pin('messaging on adds the two message kinds', array_merge($listing, $messages), $ids((new ReviewKinds())->shown()));
$site('shop', true, true);
pin('a shop with billing on has both order kinds', array_merge($listing, $messages, $orders), $ids((new ReviewKinds())->shown()));
$site('shop', true, false);
pin('messaging off drops the message kinds in a shop too', array_merge($listing, $orders), $ids((new ReviewKinds())->shown()));

harness_section('who may see them');
$site('shop', true, true);
$kinds = new ReviewKinds();
pin('an administrator sees every shown kind', array_merge($listing, $messages, $orders), $ids($kinds->visible(false)));
pin('a moderator sees listing, comment and message kinds, no order kinds', array_merge($listing, $messages), $ids($kinds->visible(true)));
$drop = static fn (array $pages): array => array_values(array_diff($pages, ['messages']));
osc_add_filter('moderator_access', $drop);
pin('a moderator_access filter without messages drops the message kinds', $listing, $ids($kinds->visible(true)));
osc_remove_filter('moderator_access', $drop);

harness_section('what a kind says');
$shown = $kinds->shown();
pin('the bell line is singular for one', '1 new or edited listing waits for approval', $shown['listing.held']->text(1));
pin('and plural for more', '3 new or edited listings wait for approval', $shown['listing.held']->text(3));
pin('held listings open the waiting filter', '?page=items&waiting=1', $shown['listing.held']->link);
pin('to ship is counted live, not kept', [true, false], [$shown['order.to_ship']->live, $shown['order.return']->live]);
pin('order kinds are info, listing kinds warnings', [ReviewKind::INFO, ReviewKind::WARNING], [$shown['order.return']->type, $shown['listing.reported']->type]);
check('each kind names its menu, submenu and page', array_filter($shown, static fn (ReviewKind $k): bool => $k->menu === '' || $k->submenu === '' || $k->page === '') === []);

exit(harness_result());
