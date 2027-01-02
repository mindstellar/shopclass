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
 * The installed plugins data table (rows, status tabs, search, sort, paging) and the Enable,
 * Disable and Uninstall bulk actions: each goes through the same one-plugin step as the
 * single action, skips what cannot change, fires its hook and is refused without a CSRF token.
 *
 * DB-free.  Usage: php tests/unit/market/admin-plugins-datatable.php
 */

define('OC_ADMIN', true);
define('OSCLASS_VERSION', '7.1.0');

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/fake-key-value.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

// The toolbar counts comments in the database.
osc_remove_hook('init_admin', '_osc_admin_toolbar_init');
test_sign_in_admin(1);
$tokenUrl = osc_csrf_token_url();

foreach (array('alpha', 'beta', 'gamma', 'needy') as $slug) {
    mkdir(osc_plugins_path() . $slug);
    file_put_contents(osc_plugins_path() . $slug . '/index.php', "<?php\n/*\nPlugin Name: " . ucfirst($slug) . "\nVersion: 1.0\n*/\n");
    foreach (array('enable', 'disable', 'uninstall') as $step) {
        osc_add_hook($slug . '/index.php_' . $step, static function () use ($step, $slug): void {
            $GLOBALS['steps'][] = $step . ' ' . $slug;
        });
    }
}
file_put_contents(osc_plugins_path() . 'needy/shopclass.json', '{"plugins":{"required":{"absent":""}}}');
foreach (array('enable', 'disable', 'uninstall') as $step) {
    osc_add_hook('plugin_bulk_' . $step, static function (array $plugins) use ($step): void {
        $GLOBALS['hooks'][] = array('plugin_bulk_' . $step, $plugins);
    });
}

/** One plugin record, as PluginsDataTable::packages() builds it. */
function pkg(string $slug, string $name, string $state, array $extra = array()): array
{
    return $extra + array(
        'slug' => $slug, 'file' => $slug . '/index.php', 'name' => $name, 'version' => '1.0',
        'author' => 'A', 'author_uri' => '', 'plugin_uri' => '', 'support_uri' => '',
        'description' => $name . ' does things', 'state' => $state,
        'installed' => $state !== 'uninstalled', 'enabled' => $state === 'active',
        'update' => false, 'configurable' => false, 'modes' => array(),
    );
}

$packages = array(
    pkg('zeta', 'Zeta', 'uninstalled'),
    pkg('alpha', 'Alpha', 'disabled', array('update' => true, 'description' => 'Sends <b>mail</b>')),
    pkg('mid', 'Mid', 'active', array('configurable' => true, 'support_uri' => 'https://help.example.test/')),
    pkg('beta', 'Beta', 'active'),
);

/** The table for one set of params: [names in order, data, counts]. */
function run_table(array $packages, array $params): array
{
    $table = new PluginsDataTable($packages);
    $data  = $table->table($params);

    return array(array_map(static fn ($r) => $r['name'], $table->rawRows()), $data, $table->counts());
}

harness_section('Rows and columns');
[$names, $data, $counts] = run_table($packages, array());
pin('columns', array('bulkactions', 'status', 'name', 'version'), array_keys($data['aColumns']));
pin('row cells follow the columns', array('bulkactions', 'status', 'name', 'version'), array_keys($data['aRows'][0]));
pin('default order is by status, then name', array('Beta', 'Mid', 'Alpha', 'Zeta'), $names);
pin('counts per tab', array('all' => 4, 'active' => 2, 'disabled' => 1, 'uninstalled' => 1, 'update' => 1), $counts);
$mid = $data['aRows'][1];
check('the checkbox carries the plugin file', strpos($mid['bulkactions'], 'name="plugin[]" value="mid/index.php"') !== false);
check('the name is bold, then one line of description, then the row actions', (bool) preg_match('#^<strong class="plugin-name" dir="auto">Mid</strong><span class="plugin-desc"[^>]*>[^<]*</span><div class="actions">#', $mid['name']));
foreach (array(
    'Settings' => 'action=admin&amp;plugin=mid%2Findex.php&amp;' . $tokenUrl,
    'Disable'  => 'action=disable&amp;plugin=mid%2Findex.php&amp;' . $tokenUrl,
    'Uninstall' => 'action=uninstall&amp;plugin=mid%2Findex.php&amp;' . $tokenUrl,
    'Support'  => 'https://help.example.test/',
) as $label => $url) {
    check("$label keeps its address", strpos($mid['name'], $url) !== false && strpos($mid['name'], ">$label</a>") !== false);
}
check('Uninstall keeps its confirm dialog', strpos($mid['name'], 'onclick="return uninstall_dialog(') !== false);
check('Details opens the detail dialog', strpos($mid['name'], 'data-market-open-detail') !== false);
$zeta = $data['aRows'][3];
check('a plugin not installed offers Install and Delete files', strpos($zeta['name'], 'action=install&amp;plugin=zeta%2Findex.php') !== false
    && strpos($zeta['name'], 'delete_plugin(') !== false && strpos($zeta['name'], '>Delete files</a>') !== false);
check('the description is escaped', strpos($data['aRows'][2]['name'], '&lt;b&gt;mail&lt;/b&gt;') !== false);
$long = run_table(array(pkg('long', 'Long', 'active', array('description' => str_repeat('word ', 40)))), array())[1]['aRows'][0]['name'] ?? '';
check('a long description is one short line with the full text in its title', strpos($long, '…') !== false && strpos($long, 'title="word word') !== false);
pin('status is the plain state', 'disabled', $data['aRows'][2]['status']);
check('a plugin with an update says so under its name, with a link to the Updates tab', (bool) preg_match('#^<strong class="plugin-name" dir="auto">Alpha</strong><p class="osc-pkg-note osc-pkg-note--update">Update available. <a href="\#market-tab-updates">Open Updates</a></p><span class="plugin-desc"#', $data['aRows'][2]['name']), $data['aRows'][2]['name']);
check('...and one without an update has no note', strpos($mid['name'], 'osc-pkg-note') === false);

harness_section('Status tabs');
pin('Active', array('Beta', 'Mid'), run_table($packages, array('status' => 'active'))[0]);
pin('Disabled', array('Alpha'), run_table($packages, array('status' => 'disabled'))[0]);
pin('Not installed', array('Zeta'), run_table($packages, array('status' => 'uninstalled'))[0]);
pin('Update ready', array('Alpha'), run_table($packages, array('status' => 'update'))[0]);
pin('an unknown status shows all', 4, count(run_table($packages, array('status' => 'nope'))[0]));

harness_section('Search');
[$names, , $counts] = run_table($packages, array('sSearch' => 'MAIL'));
pin('matches the description, any case', array('Alpha'), $names);
pin('the tab counts follow the search', array('all' => 1, 'active' => 0, 'disabled' => 1, 'uninstalled' => 0, 'update' => 1), $counts);
pin('matches the name', array('Zeta'), run_table($packages, array('sSearch' => 'zet'))[0]);
pin('search and tab together', array(), run_table($packages, array('sSearch' => 'zet', 'status' => 'active'))[0]);
pin('an array search is ignored', 4, count(run_table($packages, array('sSearch' => array('x')))[0]));

harness_section('Sort');
pin('name ascending', array('Alpha', 'Beta', 'Mid', 'Zeta'), run_table($packages, array('sort' => 'name', 'direction' => 'asc'))[0]);
pin('name descending', array('Zeta', 'Mid', 'Beta', 'Alpha'), run_table($packages, array('sort' => 'name', 'direction' => 'desc'))[0]);
pin('status descending', array('Zeta', 'Alpha', 'Mid', 'Beta'), run_table($packages, array('sort' => 'status', 'direction' => 'desc'))[0]);
$head = run_table($packages, array('sort' => 'name', 'direction' => 'asc', 'status' => 'active'))[1]['aColumns']['name'];
check('the sorted header links to the other direction and keeps the tab', strpos($head, 'status=active&amp;sort=name&amp;direction=desc') !== false);

harness_section('Paging');
[$names, $data] = run_table($packages, array('sort' => 'name', 'iDisplayLength' => 3, 'iPage' => 2));
pin('the second page', array('Zeta'), $names);
pin('totals', array(4, 4, 3), array($data['iTotalRecords'], $data['iTotalDisplayRecords'], $data['iDisplayLength']));

harness_section('Bulk actions');

/** Store these as the installed plugins and the ones that are on. */
$plugins = static function (array $installed, array $enabled): void {
    $files = static fn (array $slugs): string => serialize(array_map(static fn (string $slug): string => $slug . '/index.php', $slugs));
    osc_set_preference('installed_plugins', $files($installed));
    osc_set_preference('active_plugins', $files($enabled));
};
/** The plugins that are stored as on, or as installed. */
$stored = static fn (string $list): array => array_map('dirname', array_values((array) unserialize(osc_get_preference($list))));
/** Run one controller action as a new request; returns the redirect and the messages. */
$drive = static function (string $action, array $query): array {
    // Plugins keeps its two lists for the request.
    (new ReflectionProperty(Plugins::class, 'installed'))->setValue(null, null);
    (new ReflectionProperty(Plugins::class, 'enabled'))->setValue(null, null);
    $_GET = $query + array('page' => 'plugins', 'action' => $action);
    Params::init();
    $GLOBALS['steps'] = array();
    $GLOBALS['hooks'] = array();
    $done             = test_request(static fn () => (new CAdminPlugins())->doModel());

    return array('redirect' => $done['redirect'], 'messages' => $done['messages']);
};

$all = array('alpha/index.php', 'beta/index.php', 'gamma/index.php', 'needy/index.php', 'stray/index.php');
parse_str($tokenUrl, $ok);
$home    = 'http://localhost/oc-admin/index.php';
$refused = array('redirect' => $home, 'messages' => array('error:Probable invalid request.'));

$plugins(array('alpha', 'beta', 'needy'), array('beta'));
pin('enable without a token is refused', $refused, $drive('bulk_enable', array('plugin' => $all)));
pin('...and changes nothing', array(array(), array('beta')), array($GLOBALS['steps'], $stored('active_plugins')));
$done = $drive('bulk_enable', array('plugin' => $all) + $ok);
pin('enable turns on the installed plugin that is off', array(array('enable alpha'), array('beta', 'alpha')), array($GLOBALS['steps'], $stored('active_plugins')));
pin('...flashes the count, the refusal and the skipped', array(
    'error:Install and turn on these plugins first: absent.',
    'ok:1 plugin has been enabled',
    'warning:Skipped, nothing to change: beta, gamma, stray',
), $done['messages']);
pin('...fires its hook with the plugins that changed', array(array('plugin_bulk_enable', array('alpha/index.php'))), $GLOBALS['hooks']);
pin('...and returns to the list', $home . '?page=plugins', $done['redirect']);

$plugins(array('alpha', 'beta', 'needy'), array('beta'));
$done = $drive('enable', array('plugin' => 'needy/index.php') + $ok);
pin('the single Enable gives the same refusal', array('error:Install and turn on these plugins first: absent.'), $done['messages']);
$drive('enable', array('plugin' => 'alpha/index.php') + $ok);
pin('the single Enable takes the same step', array(array('enable alpha'), array('beta', 'alpha')), array($GLOBALS['steps'], $stored('active_plugins')));

pin('disable without a token is refused', $refused, $drive('bulk_disable', array('plugin' => $all)));
$done = $drive('bulk_disable', array('plugin' => $all, 'status' => 'active', 'sSearch' => 'a b') + $ok);
pin('disable reaches only plugins that are on', array(array('disable alpha', 'disable beta'), array()), array($GLOBALS['steps'], $stored('active_plugins')));
pin('...counts two, and names the ones that were off', array('ok:2 plugins have been disabled', 'warning:Skipped, nothing to change: gamma, needy, stray'), $done['messages']);
pin('...fires its hook', array(array('plugin_bulk_disable', array('alpha/index.php', 'beta/index.php'))), $GLOBALS['hooks']);
pin('...and keeps the tab and search', $home . '?page=plugins&status=active&sSearch=a+b', $done['redirect']);
$done = $drive('disable', array('plugin' => 'needy/index.php') + $ok);
pin('the single Disable says an installed plugin is off already', array(array(), array('error:Plugin is already disabled')), array($GLOBALS['steps'], $done['messages']));
$done = $drive('disable', array('plugin' => 'gamma/index.php') + $ok);
pin('the single Disable skips a plugin not installed', array(array(), array('error:Plugin is already disabled')), array($GLOBALS['steps'], $done['messages']));

pin('uninstall without a token is refused', $refused, $drive('bulk_uninstall', array('plugin' => $all)));
pin('...and uninstalls nothing', array(array(), array('alpha', 'beta', 'needy')), array($GLOBALS['steps'], $stored('installed_plugins')));
$drive('bulk_uninstall', array('plugin' => array('alpha/index.php', 'gamma/index.php')) + $ok);
pin('uninstall reaches only the installed plugin', array(array('disable alpha', 'uninstall alpha'), array('beta', 'needy')), array($GLOBALS['steps'], $stored('installed_plugins')));
pin('...and fires its hook', array(array('plugin_bulk_uninstall', array('alpha/index.php'))), $GLOBALS['hooks']);
$done = $drive('uninstall', array('plugin' => 'gamma/index.php') + $ok);
pin('the single Uninstall refuses a plugin not installed', array(array(), array("error:Plugin couldn't be uninstalled")), array($GLOBALS['steps'], $done['messages']));

exit(harness_result());
