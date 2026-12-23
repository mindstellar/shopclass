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
 * The admin finder's pages: what each admin may open, the menu labels the site's mode and
 * billing give, plugin pages under their plugin, and the version key that refreshes the list.
 *
 * DB-backed.  Usage:  php tests/unit/admin/admin-finder-pages.php
 */

declare(strict_types=1);

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/seeds.php';

use mindstellar\admin\finder\AdminFinder;

$db = scratchdb_session('osc_admin_finder_pages');
seed_locale($db, 'en_US', 'English');
osc_set_preference('version', OSCLASS_VERSION);
$adminId     = seed_admin($db, 'ada');
$moderatorId = seed_admin($db, 'mo', array('b_moderator' => 1));
$base        = osc_admin_base_url(true);

// An active plugin that adds one screen to Tools.
$pluginDir = osc_plugins_path() . 'finderdemo';
@mkdir($pluginDir);
file_put_contents($pluginDir . '/index.php', "<?php\n/*\nPlugin Name: Finder demo\n*/\n");
osc_set_preference('active_plugins', serialize(array('finderdemo/index.php')));
osc_reset_preferences();
$pluginEntry = static function () use ($base): void {
    Plugins::runAs('plugin', 'finderdemo', static function () use ($base): void {
        osc_add_admin_submenu_page('tools', 'Demo screen', $base . '?page=plugins&action=renderplugin&route=finderdemo', 'finderdemo_screen', 'moderator');
    });
};
osc_add_hook('admin_menu_init', $pluginEntry);

/** Build the menu afresh for a mode, billing switch and admin, and return the finder rows. */
$build = static function (string $mode = 'classifieds', bool $billing = true, bool $moderator = false) use ($adminId, $moderatorId): array {
    osc_set_preference('site_mode', $mode);
    osc_set_preference(\mindstellar\billing\Billing::PREF_ENABLED, $billing ? '1' : '0', \mindstellar\billing\Billing::PREF_GROUP);
    osc_reset_preferences();
    test_sign_in_admin($moderator ? $moderatorId : $adminId);
    test_instance(AdminMenu::class, new AdminMenu());
    AdminMenu::getInstance()->init();

    return AdminFinder::rows();
};
$pages = static fn (array $rows): array => array_column(array_filter($rows, static fn (array $r): bool => $r[0] === AdminFinder::TYPE_PAGE), 1);
$byUrl = static fn (array $rows): array => array_column($rows, null, 3);

harness_section('An administrator');
$rows = $build();
check('every row has six columns', $rows !== array() && array_filter($rows, static fn (array $r): bool => count($r) !== 6) === array());
$rows = array_values(array_filter($rows, static fn (array $r): bool => $r[0] <= AdminFinder::TYPE_FIELD));
check('gets Users pages', in_array('Manage users', $pages($rows), true));
check('gets Settings screens', in_array('Mail server', $pages($rows), true));
check('gets settings sections and fields', array_filter($rows, static fn (array $r): bool => $r[0] === AdminFinder::TYPE_FIELD) !== array());
$search = \mindstellar\admin\SettingsSearch::build();
pin('the settings rows end the list, as the settings search gives them', array_map(static fn (array $r): array => array_slice($r, 0, 5), $search), array_map(
    static fn (array $r): array => array_slice($r, 0, 5),
    array_slice($rows, count($rows) - count($search))
));
$menuUrls = array_column(array_slice($rows, 0, count($rows) - count($search)), 3);
pin('no two menu pages share a link', count($menuUrls), count(array_unique($menuUrls)));
pin('no menu page repeats a settings link', array(), array_values(array_intersect($menuUrls, array_column($search, 3))));
check('every link is on the admin', array_filter($rows, static fn (array $r): bool => strpos($r[3], osc_admin_base_url()) !== 0) === array());
pin('Manage listings sits under Listings', 'Listings', $byUrl($rows)[$base . '?page=items'][2] ?? null);
pin('a plugin entry sits under Plugins › its name', 'Plugins › Finder demo', $byUrl($rows)[$base . '?page=plugins&action=renderplugin&route=finderdemo'][2] ?? null);
check('the Billing pages are there with billing on', in_array('Orders', $pages($rows), true));

harness_section('Mode and billing follow the site');
$shop = $build('shop');
check('shop mode labels Manage products', in_array('Manage products', $pages($shop), true) && !in_array('Manage listings', $pages($shop), true));
$noBilling = $build('classifieds', false);
check('billing off has no Billing pages', !in_array('Orders', $pages($noBilling), true)
    && array_filter($noBilling, static fn (array $r): bool => $r[0] === AdminFinder::TYPE_PAGE && str_contains($r[3], 'page=billing')) === array());

harness_section('Links that leave the admin are dropped');
osc_add_hook('admin_menu_init', static function (): void {
    osc_add_admin_submenu_page('tools', 'Elsewhere', 'https://example.org/oc-admin/index.php?page=tools', 'finder_outside', 'administrator');
    osc_add_admin_submenu_page('tools', 'Up a folder', osc_admin_base_url() . '../oc-content/x.php', 'finder_up', 'administrator');
});
$rows = $build();
check('an outside link is not listed', !in_array('Elsewhere', $pages($rows), true));
check('a path above the admin is not listed', !in_array('Up a folder', $pages($rows), true));

harness_section('A moderator');
$rows = $build('classifieds', true, true);
check('gets Manage listings', in_array('Manage listings', $pages($rows), true));
check('gets no Users pages', !in_array('Manage users', $pages($rows), true));
check('gets no Settings screens', !in_array('Mail server', $pages($rows), true));
pin('gets no settings sections or fields', array(), array_values(array_filter($rows, static fn (array $r): bool => in_array($r[0], array(AdminFinder::TYPE_SECTION, AdminFinder::TYPE_FIELD), true))));
$modMenu = AdminMenu::getInstance()->finderEntries(true);
pin('the menu alone gives a moderator no Users or Settings entries', array(), array_values(array_filter($modMenu, static fn (array $e): bool => in_array($e[0], array('users', 'settings'), true) || in_array($e[2][0] ?? '', array('Users', 'Settings'), true))));
check('a moderator entry on a page they cannot open is dropped', !in_array('Demo screen', $pages($rows), true));
$open = static fn (array $p): array => array_merge($p, array('plugins'));
osc_add_filter('moderator_access', $open);
$rows = $build('classifieds', true, true);
check('it is listed once moderator_access opens its page', in_array('Demo screen', $pages($rows), true));
check('the Plugins section itself stays hidden', !in_array('Plugins', $pages($rows), true));
pin('url() is null for a moderator', null, AdminFinder::url());
osc_remove_filter('moderator_access', $open);

harness_section('The version key');
$build();
$v = AdminFinder::version();
check('is 12 hex characters', (bool) preg_match('/^[0-9a-f]{12}$/', $v), $v);
pin('is the same across two calls', $v, AdminFinder::version());
pin('url() carries it', $base . '?page=ajax&action=admin_index&v=' . $v, AdminFinder::url());
Session::getInstance()->_setEphemeral('adminLocale', 'fr_FR');
check('changes with the admin language', AdminFinder::version() !== $v);
Session::getInstance()->_dropEphemeral('adminLocale');
pin('and comes back', $v, AdminFinder::version());
$build('classifieds', true, true);
check('changes for a moderator', AdminFinder::version() !== $v);
$build('shop');
check('changes with the site mode', AdminFinder::version() !== $v);
$build();
AdminMenu::getInstance()->add_submenu('tools', 'New screen', $base . '?page=tools&action=newscreen', 'finder_new', 'administrator');
check('changes with an added menu entry', AdminFinder::version() !== $v);
$build();
AdminMenu::getInstance()->add_submenu('tools', 'Demo screen', $base . '?page=plugins&action=renderplugin&route=finderdemo2', 'finderdemo_screen', 'moderator');
check('changes when an entry only changes its link', AdminFinder::version() !== $v);
$build();
pin('is back for the same menu', $v, AdminFinder::version());
touch($pluginDir . '/index.php', time() + 120);
clearstatcache();
check('changes when an active plugin file is touched', AdminFinder::version() !== $v);

harness_section('Waiting orders do not change it');
$build();
AdminMenu::getInstance()->add_submenu('billing', 'Orders', $base . '?page=billing', 'billing_orders', 'administrator');
$v = AdminFinder::version();
AdminMenu::getInstance()->add_submenu('billing', 'Orders', $base . '?page=billing&toShip=1', 'billing_orders', 'administrator');
$orders = array_values(array_filter(AdminMenu::getInstance()->finderEntries(), static fn (array $e): bool => $e[0] === 'billing_orders'))[0] ?? null;
pin('the Orders link drops the to-ship filter', $base . '?page=billing', $orders[3] ?? null);
pin('the version stays', $v, AdminFinder::version());

exit(harness_result());
