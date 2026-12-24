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

harness_section('the grouped sidebar after permission checks');
AdminThemes::getInstance()->declare(['features' => ['menu-groups']]);
osc_add_filter('admin_menu_items', static function (array $items): array {
    $items['items']['group'] = 'Workspace';
    $items['pages']['group'] = $items['stats']['group'] = 'Website';
    $items['tools']['group'] = 'Administration';

    return $items;
});
$badges(['listing.held' => 2], true);
$menu = new AdminMenu();
$menu->add_menu('Listings', '/items', 'items', 'moderator', 'bi bi-list-ul');
$menu->add_submenu('items', 'All listings', '/items', 'items_manage', 'moderator');
$menu->add_menu('Pages', '/pages', 'pages', 'administrator');
$menu->add_menu('Statistics', '/stats', 'stats', 'moderator');
$menu->add_menu('Tools', '/tools', 'tools', 'administrator');
(new ReflectionMethod($menu, 'addReviewBadges'))->invoke($menu);
ob_start();
$menu->renderAdminMenu();
$html = ob_get_clean();
$tree = test_html_xpath($html);
pin('one parent badge for both levels', 1.0, $tree->evaluate("count(//span[@class='osc-count' and text()='2'])"));
pin('the queue is described on its parent', 1.0, $tree->evaluate("count(//a[@class='h6' and @href='/items' and contains(@aria-description,'approval')])"));
pin('the child describes its own queue', 1.0, $tree->evaluate("count(//a[@id='items_manage' and contains(@aria-description,'approval')])"));
pin('no empty administration section', 2.0, $tree->evaluate("count(//li[@class='osc-nav-label'])"));
pin('the first allowed website entry follows its heading', 1.0, $tree->evaluate("count(//li[text()='Website']/following-sibling::li[1]//a[@href='/stats'])"));
check('restricted links are absent', !str_contains($html, '/pages') && !str_contains($html, '/tools'));
unlink($logFile);
exit(harness_result());
