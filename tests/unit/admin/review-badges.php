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
 * The Listings menu badges: the numbers on the menu and each sub-item, none at zero, and what
 * a moderator may see. They come from the counts snapshot only.
 *
 * DB-free.  Usage:  php tests/unit/admin/review-badges.php
 */

declare(strict_types=1);

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/fake-key-value.php';

use mindstellar\admin\review\ReviewQueue;
use mindstellar\model\KeyValue;

$logFile = (string) tempnam(sys_get_temp_dir(), 'review_badges_');
ini_set('error_log', $logFile);

osc_set_preference('site_mode', 'classifieds');
osc_set_preference('enabled_users', '1');
osc_set_preference('enabled_messaging', '1');
osc_reset_preferences();
test_sign_in_admin(1);

$zero = ['listing.held' => 0, 'listing.flagged' => 0, 'listing.reported' => 0, 'comment.pending' => 0, 'message.held' => 0, 'conversation.reported' => 0];
/** The count on the Listings menu and its subs, for a snapshot. */
$badges = static function (array $counts, bool $moderator = false) use ($zero): array {
    KeyValue::$rows = [];
    (new KeyValue())->set('review', 'counts', (string) json_encode($counts + $zero), time() + 86400);
    test_instance(ReviewQueue::class, new ReviewQueue());
    test_sign_in_admin(1, $moderator);
    $menu = new AdminMenu();
    $menu->add_menu('Listings', 'http://localhost/oc-admin/?page=items', 'items', 'moderator');
    foreach (['items_manage', 'items_reported', 'items_comments', 'items_messages'] as $sub) {
        $menu->add_submenu('items', $sub, 'http://localhost/oc-admin/?page=' . $sub, $sub, 'moderator');
    }
    (new ReflectionMethod($menu, 'addReviewBadges'))->invoke($menu);
    $items = $menu->get_array_menu()['items'];
    $out   = ['items' => $items['count'] ?? 0];
    foreach (['items_manage', 'items_reported', 'items_comments', 'items_messages'] as $sub) {
        $out[$sub] = $items['sub'][$sub]['count'] ?? 0;
    }

    return $out;
};

harness_section('the numbers');
pin(
    'each sub carries its kinds and the menu the sum',
    ['items' => 14, 'items_manage' => 3, 'items_reported' => 3, 'items_comments' => 4, 'items_messages' => 4],
    $badges(['listing.held' => 3, 'listing.flagged' => 1, 'listing.reported' => 2, 'comment.pending' => 4, 'message.held' => 3, 'conversation.reported' => 1])
);
pin(
    'nothing at zero',
    ['items' => 0, 'items_manage' => 0, 'items_reported' => 0, 'items_comments' => 0, 'items_messages' => 0],
    $badges([])
);
check('no lock taken, so no count ran', !isset(KeyValue::$rows['review']['counts:lock']));

harness_section('the badge is drawn only above zero');
$draw = new ReflectionMethod(AdminMenu::class, 'countBadge');
check('zero draws nothing', $draw->invoke(null, 0) === '');
check('three draws 3', str_contains($draw->invoke(null, 3), '>3<'));

harness_section('moderators');
pin(
    'a moderator sees the listing badges',
    ['items' => 5, 'items_manage' => 5, 'items_reported' => 0, 'items_comments' => 0, 'items_messages' => 0],
    $badges(['listing.held' => 5], true)
);
$drop = static fn (array $pages): array => array_values(array_diff($pages, ['messages']));
osc_add_filter('moderator_access', $drop);
pin(
    'without messages access a moderator gets no message badge',
    ['items' => 2, 'items_manage' => 2, 'items_reported' => 0, 'items_comments' => 0, 'items_messages' => 0],
    $badges(['listing.held' => 2, 'message.held' => 7], true)
);
osc_remove_filter('moderator_access', $drop);

unlink($logFile);
exit(harness_result());
