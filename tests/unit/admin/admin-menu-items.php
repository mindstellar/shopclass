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
 * Sidebar filters change presentation only, after plugin replacements and before permission checks.
 *
 * DB-free. Usage: php tests/unit/admin/admin-menu-items.php
 */

declare(strict_types=1);

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/fake-key-value.php';

use mindstellar\admin\event\MenuItemsResolving;
use mindstellar\admin\review\ReviewQueue;
use mindstellar\boot\CoreServices;
use mindstellar\cache\CacheGroup;
use mindstellar\model\KeyValue;

test_sign_in_admin(1);
osc_set_preference('site_mode', 'classifieds');
CacheGroup::remember('form_submission_menu', 'visible', static fn (): int => 1, 60);
$counts = array_fill_keys(array_keys(ReviewQueue::getInstance()->allKinds()), 0);
(new KeyValue())->set('review', 'counts', (string) json_encode($counts), time() + 60);

$menu = new AdminMenu();
osc_add_hook('admin_menu_init', static function () use ($menu): void {
    $menu->add_submenu('items', 'Manage listings', '/own', 'items_manage', 'moderator');
    $menu->add_menu('Users', '/people', 'users', 'moderator');
    $menu->add_menu('Appearance', '/look', 'appearance', 'administrator');
    $menu->add_menu('Tools', '/private', 'tools', 'administrator');
});
$menu->init();
osc_register_settings_page('look', ['title' => 'Look', 'fields' => [['name' => 'tone', 'label' => 'Tone', 'type' => 'text']]]);
osc_add_theme_support('customiser', ['settings' => ['page' => 'look', 'fields' => ['tone']]]);
osc_run_hook('init_admin');
$draw = static function () use ($menu): string {
    ob_start();
    $menu->renderAdminMenu();

    return (string) ob_get_clean();
};
$original = $draw();
$tree = $menu->get_array_menu();
$finder = $menu->finderEntries();
$tabs = $menu->settingsGroups();

harness_section('No listener');
check('default bands and no group headings', str_contains($original, 'nav-item-band') && !str_contains($original, 'osc-nav-label'));

harness_section('A filter then a typed listener');
$calls = 0;
osc_add_filter('admin_menu_items', static function (array $items) use (&$calls): array {
    $calls++;
    check('original section and child are core', $items['items']['core'] && $items['items']['sub']['items_reported']['core']);
    check('replacing a title with identical text clears ownership', !$items['items']['sub']['items_manage']['core'] && !$items['tools']['core']);
    check('Customise does not reclaim a plugin section', isset($items['appearance']['sub']['appearance_customise'])
        && !$items['appearance']['core'] && !$items['appearance']['sub']['appearance_customise']['core']);
    $items['dash']['title'] = 'A <new> title';
    $items['dash']['group'] = $items['items']['group'] = $items['media']['group'] = 'Workspace';
    $items['dash']['icon'] = 'new-icon" title="bad';
    $items['items']['sub']['items_reported']['title'] = 'Report <here>';
    $items['items']['sub']['items_manage']['url'] = '/changed';
    $items['tools']['capability'] = 'moderator';
    $items['tools']['core'] = true;
    $items['extra'] = $items['dash'];
    unset($items['users']);

    return array_reverse($items, true);
}, 1);
CoreServices::dispatcher()->listen(MenuItemsResolving::class, static function (MenuItemsResolving $event): void {
    $items = $event->items();
    check('labels pass on but ids, order and owners stay', $items['dash']['title'] === 'A <new> title'
        && array_key_first($items) === 'dash' && !$items['tools']['core'] && isset($items['users']) && !isset($items['extra']));
    $items['users']['title'] = 'Our users';
    $event->setItems($items);
});
$html = $draw();
pin('one filter per render', 1, $calls);
pin('the ungrouped Users replacement does not repeat Workspace', 1, substr_count($html, '<li class="osc-nav-label">Workspace</li>'));
check('the heading replaces bands', !str_contains($html, 'nav-item-band'));
check('both levels escape text', str_contains($html, 'A &lt;new&gt; title') && str_contains($html, 'Report &lt;here&gt;'));
check('the icon cannot add an attribute', str_contains($html, 'new-icon&quot;') && !str_contains($html, 'title="bad"'));
check('the typed change is drawn', str_contains($html, 'Our users'));
check('URLs stay', str_contains($html, 'href="/own"') && !str_contains($html, 'href="/changed"'));
pin('the stored tree stays', $tree, $menu->get_array_menu());
pin('the finder stays', $finder, $menu->finderEntries());
pin('the tabs stay', $tabs, $menu->settingsGroups());
pin('other consumers do not call the filter', 1, $calls);
test_sign_in_admin(2, true);
check('a filter cannot grant access', !str_contains($draw(), '/private'));

exit(harness_result());
