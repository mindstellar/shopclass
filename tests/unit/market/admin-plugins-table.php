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
 * The Plugins screen as it prints: the Installed tab as an admin data table (bulk form, status tabs,
 * search, row actions, paging) and the Updates tab as a table, with every action link and update hook kept.
 *
 * DB-free.  Usage:  php tests/unit/market/admin-plugins-table.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/admin-shell.php';

// The toolbar counts comments in the database.
osc_remove_hook('init_admin', '_osc_admin_toolbar_init');
test_sign_in_admin(1);

/** One plugin record, as PluginsDataTable::packages() builds it. */
function plugins_pkg(string $slug, string $state, array $extra = array()): array
{
    return $extra + array(
        'slug' => $slug, 'file' => $slug . '/index.php', 'name' => ucfirst($slug), 'version' => '1.0',
        'author' => 'A', 'author_uri' => '', 'plugin_uri' => '', 'support_uri' => '',
        'description' => ucfirst($slug) . ' does things', 'state' => $state,
        'installed' => $state !== 'uninstalled', 'enabled' => $state === 'active',
        'update' => false, 'configurable' => false, 'modes' => array(),
    );
}

$packages = array(
    plugins_pkg('mid', 'active', array('configurable' => true, 'plugin_uri' => 'https://mid.example.test/', 'support_uri' => 'https://help.example.test/')),
    plugins_pkg('alpha', 'disabled'),
    plugins_pkg('bzeta', 'uninstalled'),
);
for ($i = 1; $i <= 12; $i++) {
    $packages[] = plugins_pkg(sprintf('more%02d', $i), 'active');
}
$table = new PluginsDataTable($packages);
$data  = $table->table(array('sort' => 'name', 'direction' => 'asc', 'iDisplayLength' => 10));
$meta  = array('last_checked' => time(), 'writable' => true, 'disabled' => false, 'error' => '');
foreach (array(
    'iDisplayLength' => 10, 'aData' => $data, 'aRawRows' => $table->rawRows(), 'aCounts' => $table->counts(),
    'bulk_options'   => array(array('value' => 'bulk_enable', 'data-dialog-content' => 'Enable them?', 'label' => 'Enable')),
    'aMarketBrowse'  => array(), 'aMarketUpdates' => array(), 'aMarketMeta' => $meta,
) as $key => $value) {
    View::getInstance()->_exportVariableToView($key, $value);
}
$page = html_of(static function (): void {
    require AdminThemes::getInstance()->getCurrentThemePath() . 'plugins/index.php';
});
$form = (string) strstr((string) strstr($page, '<form id="datatablesForm"'), '</form>', true);

harness_section('Installed tab');
check('a data table form with bulk actions', $form !== '' && preg_match('/<select[^>]*form="datatablesForm"[^>]*>.*?value="bulk_enable"/s', $page) === 1
    && str_contains($page, 'id="bulkActionsModal"'));
check('renders one table, from the data table columns', substr_count($form, '<table') === 1 && preg_match('/<table[^>]*class="[^"]*plugins-table/', $form) === 1);
check('one row per plugin, with its id, state class and detail data', preg_match('/<tr[^>]*id="pkg-mid"[^>]*>/', $form, $row) === 1
    && str_contains($row[0], 'plugin-active') && str_contains($row[0], 'data-market-item='));
check('status chips and a search box', str_contains($page, 'class="osc-chip"') && str_contains($page, 'status=disabled') && preg_match('/<input type="search"[^>]*\sname="sSearch"/', $page) === 1);
check('row actions sit in the table', str_contains($form, '<div class="actions"><ul>'));
check('paged like the other tables', str_contains($page, 'Showing 1 to 10 of 15 results') && str_contains($page, 'aria-label="Page 2"'));
check('no longer a card list', !str_contains($page, 'osc-pkg-list'));
foreach (array('Settings', 'Website', 'Support', 'Uninstall', 'Delete files', 'Enable', 'Disable', 'Install', 'Details') as $word) {
    check("keeps the $word action", preg_match('/>\s*' . preg_quote($word, '/') . '\s*</', $form) === 1);
}
$csrf = new \mindstellar\security\Csrf();
foreach (array('uninstall_dialog(' => 'uninstall_dialog(', 'delete_plugin(' => 'delete_plugin(', 'the CSRF token in the row links' => 'CSRFToken=' . $csrf->getCsrfTokenValue(), 'data-market-open-detail' => 'data-market-open-detail') as $name => $needle) {
    check("keeps $name", str_contains($form, $needle));
}
check('the detail dialog still finds its row', preg_match('/<tr[^>]*data-market-item=/', $form) === 1);

harness_section('Updates tab');
$updates = html_of(static fn () => osc_market_render_updates(array(array(
    'slug' => 'mid', 'name' => 'Mid', 'installed_version' => '1.0', 'new_version' => '1.1', 'size' => 2048, 'compat' => array('status' => 'compatible'),
)), $meta, 'plugin'));
check('renders a table inside the list wrapper', preg_match('/class="market-updates-list[^"]*">\s*<table class="table"/', $updates) === 1);
check('rows keep the hooks market.js reads', preg_match('/<tr class="market-update-item"[^>]*data-market-slug="mid"/', $updates) === 1
    && str_contains($updates, 'data-market-action="update"'));
check('Update all stays', str_contains($updates, 'market-update-all'));

exit(harness_result());
