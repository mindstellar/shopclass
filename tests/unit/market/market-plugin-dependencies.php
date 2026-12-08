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
 * Pins PluginDependencies: the state of each plugin a theme asks for, that a missing
 * required plugin holds the theme back, that recommended ones can be skipped, that only a
 * slug in the theme's manifest is installed, and that theme_activate fires once, when live.
 * Also the guards on installs, switchOn() against fixture plugins, and the admin ajax action.
 *
 * DB-free.  Usage: php tests/unit/market/market-plugin-dependencies.php
 */

define('ABS_PATH', dirname(__DIR__, 3) . '/');
define('OSCLASS_VERSION', '7.0.0');

// The harness prints as it goes, so AjaxResponse's headers-already-sent notice is expected.
error_reporting(E_ALL & ~E_USER_NOTICE);

$pluginsDir = sys_get_temp_dir() . '/osc-deps-plugins-' . bin2hex(random_bytes(4)) . '/';
foreach (array('fresh', 'off', 'needy', 'toonew', 'phptoonew', 'lowreq') as $dir) {
    mkdir($pluginsDir . $dir, 0777, true);
    file_put_contents($pluginsDir . $dir . '/index.php', '<?php');
}
file_put_contents($pluginsDir . 'off/index.php', "<?php\n/*\nPlugin Name: Off Plugin\nVersion: 0.1.0\n*/\n");
file_put_contents($pluginsDir . 'needy/shopclass.json', '{"plugins":{"required":{"absent":"^0.2.0","off":"^0.1.0"}}}');
file_put_contents($pluginsDir . 'toonew/index.php', "<?php\n/*\nPlugin Name: Too New\nVersion: 1.0.0\nRequires Shopclass: 99.0.0\n*/\n");
file_put_contents($pluginsDir . 'phptoonew/index.php', "<?php\n/*\nPlugin Name: Php Too New\nVersion: 1.0.0\nRequires PHP: 99.0\n*/\n");
file_put_contents($pluginsDir . 'lowreq/index.php', "<?php\n/*\nPlugin Name: Low Req\nVersion: 1.0.0\nRequires Shopclass: 6.0.0\nRequires PHP: 8.0\n*/\n");
define('PLUGINS_PATH', $pluginsDir);

$GLOBALS['prefs']       = array();
$GLOBALS['fired']       = array();
$GLOBALS['pluginPrefs'] = array('installed_plugins' => serialize(array('off/index.php')), 'active_plugins' => serialize(array()));
$GLOBALS['installsOff'] = false;

function osc_site_mode(): string
{
    return $GLOBALS['siteMode'] ?? 'classifieds';
}

function osc_set_preference($key, $value)
{
    $GLOBALS['prefs'][]          = array($key, $value);
    $GLOBALS['pluginPrefs'][$key] = $value;
}

function osc_installed_plugins()
{
    return $GLOBALS['pluginPrefs']['installed_plugins'];
}

function osc_active_plugins()
{
    return $GLOBALS['pluginPrefs']['active_plugins'];
}

function osc_reset_preferences()
{
}

function osc_plugins_path()
{
    return PLUGINS_PATH;
}

// A cached catalog that names one plugin, so no test reaches the network.
function osc_kv_get(string $group, string $key, $default = null)
{
    if ($key === 'market_plugins_index_json') {
        return '{"off":{"name":"Off Plugin"}}';
    }

    return str_ends_with($key, '_json') ? '{}' : $default;
}

function _m($text)
{
    return $text;
}

function osc_run_hook($hook, ...$args)
{
    $GLOBALS['fired'][] = array($hook, $args);
}

function osc_package_installs_disabled()
{
    return $GLOBALS['installsOff'];
}

function osc_themes_path()
{
    return $GLOBALS['themesDir'];
}

require ABS_PATH . 'oc-includes/vendor/autoload.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/stubs.php';

use mindstellar\admin\ajax\MarketAjax;
use mindstellar\market\PluginDependencies as Deps;
use mindstellar\market\VersionConstraint;

$entry = static fn (string $v, string $requires = '6.0') => array(
    'version' => $v, 'requires' => $requires, 'requires_php' => '8.0', 'tested' => '7.0',
    'url' => 'https://github.com/x/' . $v . '.zip', 'sha256' => str_repeat('a', 64),
);

$installed = array(
    'stripe'   => array('name' => 'Stripe', 'version' => '1.4.0', 'enabled' => true),
    'tax'      => array('name' => 'Tax', 'version' => '1.0.0', 'enabled' => false),
    'shipping' => array('name' => 'Shipping', 'version' => '0.9.0', 'enabled' => true),
    'old-only' => array('name' => 'Old', 'version' => '1.0.0', 'enabled' => true),
);
$versions = array(
    'stripe'        => array($entry('1.4.0')),
    'digital-goods' => array($entry('2.2.0'), $entry('2.1.0')),
    'shipping'      => array($entry('1.1.0'), $entry('1.0.0')),
    'old-only'      => array($entry('1.0.0')),
    'future'        => array($entry('3.0.0', '9.0')),
);
$index = array('digital-goods' => array('name' => 'Digital Goods', 'short_description' => 'Downloads after payment.'));

$deps = new Deps($installed, $versions, $index);

harness_section('version constraints');
pin('a bare version is a minimum', array(true, false), array(VersionConstraint::satisfies('1.3', '1.2'), VersionConstraint::satisfies('1.1', '1.2')));
pin('>= and <', array(true, false), array(VersionConstraint::satisfies('1.2.0', '>=1.2.0'), VersionConstraint::satisfies('2.0', '<2.0')));
pin('= is exact', array(true, false), array(VersionConstraint::satisfies('1.0.0', '=1.0'), VersionConstraint::satisfies('1.0.1', '=1.0')));
pin('^ stays below the next major', array(true, false), array(VersionConstraint::satisfies('1.9', '^1.2'), VersionConstraint::satisfies('2.0', '^1.2')));
pin('^0.x stays below the next minor', array(true, false), array(VersionConstraint::satisfies('0.3.5', '^0.3'), VersionConstraint::satisfies('0.4.0', '^0.3')));
pin('~ stays below the next minor of a patch', array(true, false), array(VersionConstraint::satisfies('1.2.9', '~1.2.3'), VersionConstraint::satisfies('1.3.0', '~1.2.3')));
pin('empty accepts any version', true, VersionConstraint::satisfies('0.1', ''));
pin('no version meets a constraint', false, VersionConstraint::satisfies('', '>=1.0'));
pin('a suffix in the constraint counts', array(true, false), array(VersionConstraint::satisfies('1.2.0-rc1', '>=1.2.0-beta'), VersionConstraint::satisfies('1.2.0-alpha', '>=1.2.0-beta')));
pin('four parts are read', array(true, false), array(VersionConstraint::satisfies('1.2.3.5', '>=1.2.3.4'), VersionConstraint::satisfies('1.2.3.3', '>=1.2.3.4')));
pin('isAbove: newer than ^, ~, < and =', array(true, true, true, true), array(VersionConstraint::isAbove('0.2.1', '^0.1.0'), VersionConstraint::isAbove('1.3.0', '~1.2.3'), VersionConstraint::isAbove('2.0', '<2.0'), VersionConstraint::isAbove('1.0.1', '=1.0')));
pin('isAbove: older, met, or a minimum is not', array(false, false, false, false), array(VersionConstraint::isAbove('0.0.9', '^0.1.0'), VersionConstraint::isAbove('0.1.4', '^0.1.0'), VersionConstraint::isAbove('9.0', '>=1.0'), VersionConstraint::isAbove('1.0', '>1.0')));
pin('a constraint the manifest refuses is met by nothing', array(false, false), array(VersionConstraint::isValid('>=1.2 junk'), VersionConstraint::satisfies('9.0', '>=1.2 junk')));

harness_section('resolver states');
$state = static fn (string $slug, string $c = '') => $deps->row($slug, $c, true);
pin('installed and on: active', array(Deps::ACTIVE, 'none'), array($state('stripe', '>=1.2')['status'], $state('stripe', '>=1.2')['action']));
pin('installed and off: inactive, activate', array(Deps::INACTIVE, 'activate'), array($state('tax')['status'], $state('tax')['action']));
$missing = $state('digital-goods', '>=2.1');
pin('not on disk, in catalog: missing, install', array(Deps::MISSING, 'install', '2.2.0'), array($missing['status'], $missing['action'], $missing['offer']['version']));
pin('...named from the catalog', array('Digital Goods', 'Downloads after payment.'), array($missing['name'], $missing['description']));
$old = $state('shipping', '>=1.0');
pin('installed but too old: update to the best match', array(Deps::TOO_OLD, 'update', '1.1.0'), array($old['status'], $old['action'], $old['offer']['version']));
$newer = $state('stripe', '~1.2.0');
pin('installed but newer: says so, offers nothing', array(Deps::TOO_NEW, 'none', null, ''), array($newer['status'], $newer['action'], $newer['offer'], $newer['manual_url']));
check('...with a message', str_contains($newer['message'], 'newer'));
$stuck = $state('old-only', '>=2.0');
pin('too old with nothing newer: no action, says why', array(Deps::TOO_OLD, 'none'), array($stuck['status'], $stuck['action']));
check('...with a message', $stuck['message'] !== '');
$none = $state('nowhere');
pin('not on disk, not in catalog', array(Deps::NOT_IN_CATALOG, 'none', ''), array($none['status'], $none['action'], $none['manual_url']));
$future = $state('future');
pin('only releases this core cannot run: incompatible', array(Deps::INCOMPATIBLE, 'none'), array($future['status'], $future['action']));
check('...with the manual zip link', $future['manual_url'] === 'https://github.com/x/3.0.0.zip');

$resolved = $deps->resolve(array(
    'required'    => array('stripe' => '', 'digital-goods' => ''),
    'recommended' => array('stripe' => '', 'tax' => ''),
));
pin('resolve splits required and recommended', array(array('stripe', 'digital-goods'), array('tax')), array(
    array_column($resolved['required'], 'slug'),
    array_column($resolved['recommended'], 'slug'),
));

harness_section('activation is held, then goes live');
$needs = array('required' => array('digital-goods' => '>=2.0'), 'recommended' => array());
pin('held while a required plugin is missing', 'held', $deps->activateTheme('aisle', $needs, true));
pin('...no preference written', array(), $GLOBALS['prefs']);
pin('...no theme_activate', array(), $GLOBALS['fired']);

$after = new Deps($installed + array('digital-goods' => array('name' => 'Digital Goods', 'version' => '2.2.0', 'enabled' => true)), $versions, $index);
pin('live once it is active', 'live', $after->activateTheme('aisle', $needs, false));
pin('...the theme preference is set', array(array('theme', 'aisle')), $GLOBALS['prefs']);
pin('theme_activate fires once, with the theme', array(array('theme_activate', array('aisle'))), $GLOBALS['fired']);

harness_section('recommended plugins');
$soft = array('required' => array('stripe' => ''), 'recommended' => array('tax' => ''));
check('a missing recommended plugin shows the screen first', $deps->holds($soft, false));
check('...and can be skipped once seen', !$deps->holds($soft, true));
pin('missingRequired ignores recommended ones', array(), $deps->missingRequired($soft));

harness_section('installing one plugin');
$calls   = array();
$fetcher = static function (string $mode, string $slug, array $entry) use (&$calls) {
    $calls[] = array('fetch', $mode, $slug, $entry['version']);

    return array('ok' => true, 'message' => '');
};
$switcher = static function (string $slug) use (&$calls) {
    $calls[] = array('switch', $slug);

    return null;
};
$live = new Deps($installed, $versions, $index, null, null, $fetcher, $switcher);
$manifest = array('required' => array('digital-goods' => '>=2.0'), 'recommended' => array('tax' => ''));

$r = $live->ensure($manifest, 'stripe');
pin('a slug outside the manifest is refused', false, $r['ok']);
pin('...and nothing runs', array(), $calls);

$r = $live->ensure($manifest, 'digital-goods');
pin('a missing plugin is fetched then switched on', array(array('fetch', 'install', 'digital-goods', '2.2.0'), array('switch', 'digital-goods')), $calls);
pin('...and reports active', array(true, Deps::ACTIVE), array($r['ok'], $r['status']));

$calls = array();
$live->ensure($manifest, 'tax');
pin('an off plugin is only switched on', array(array('switch', 'tax')), $calls);

$failing = new Deps($installed, $versions, $index, null, null, static fn () => array('ok' => false, 'message' => 'The plugins folder is not writable.'), $switcher);
$r = $failing->ensure($manifest, 'digital-goods');
pin('a failed download says why and links the zip', array(false, 'https://github.com/x/2.2.0.zip'), array($r['ok'], $r['manual_url']));
check('...keeping the installer message', strpos($r['message'], 'not writable') !== false, $r['message']);

$r = $live->ensure(array('required' => array('nowhere' => '')), 'nowhere');
pin('a plugin not in the market is refused with what to do', array(false, Deps::NOT_IN_CATALOG), array($r['ok'], $r['status']));

$calls = array();
$live->ensure(array('required' => array('shipping' => '>=1.0')), 'shipping');
pin('a plugin too old is fetched as an update', array(array('fetch', 'update', 'shipping', '1.1.0'), array('switch', 'shipping')), $calls);

$calls                  = array();
$GLOBALS['installsOff'] = true;
$r                      = $live->ensure($manifest, 'digital-goods');
$GLOBALS['installsOff'] = false;
pin('with package installs off nothing is fetched', array(false, array()), array($r['ok'], $calls));

harness_section('switching a plugin on');
pin('an installed plugin that is off is activated', array(null, array('off/index.php')), array(Deps::switchOn('off'), unserialize($GLOBALS['pluginPrefs']['active_plugins'])));
pin('a plugin only on disk is installed and on', null, Deps::switchOn('fresh'));
pin('...in both lists', array(true, true), array(
    in_array('fresh/index.php', unserialize($GLOBALS['pluginPrefs']['installed_plugins']), true),
    in_array('fresh/index.php', unserialize($GLOBALS['pluginPrefs']['active_plugins']), true),
));
check('a plugin with no files says so', str_contains((string) Deps::switchOn('gone'), 'files are missing'));

harness_section('a plugin that needs other plugins');
pin('requirements come from its shopclass.json', array('required' => array('absent' => '^0.2.0', 'off' => '^0.1.0'), 'recommended' => array()), Deps::pluginRequirements('needy/index.php'));
pin('a path outside the plugins folder has none', array('required' => array(), 'recommended' => array()), Deps::pluginRequirements('../needy/index.php'));
$GLOBALS['pluginPrefs']['active_plugins'] = serialize(array());
$blocked = (string) Deps::switchOn('needy');
check('switching it on is refused, naming each plugin and version', str_contains($blocked, 'absent version ^0.2.0') && str_contains($blocked, 'Off Plugin version ^0.1.0'), $blocked);
pin('...and it stays off and not installed', array(false, false), array(
    in_array('needy/index.php', unserialize($GLOBALS['pluginPrefs']['active_plugins']), true),
    in_array('needy/index.php', unserialize($GLOBALS['pluginPrefs']['installed_plugins']), true),
));
pin('a plugin with no requirements is not held', null, Deps::refuseActivation('fresh/index.php'));
check('a plugin that needs a newer Shopclass is refused', str_contains((string) Deps::refuseActivation('toonew/index.php'), 'Requires Shopclass 99.0.0 or newer (you have 7.0.0)'), (string) Deps::refuseActivation('toonew/index.php'));
check('a plugin that needs a newer PHP is refused', str_contains((string) Deps::refuseActivation('phptoonew/index.php'), 'Requires PHP 99.0'), (string) Deps::refuseActivation('phptoonew/index.php'));
pin('a plugin whose Requires lines are met is allowed', null, Deps::refuseActivation('lowreq/index.php'));
$GLOBALS['pluginPrefs']['active_plugins'] = serialize(array());
check('switchOn refuses a too-new plugin and leaves it off', str_contains((string) Deps::switchOn('toonew'), 'Requires Shopclass 99.0.0') && !in_array('toonew/index.php', unserialize($GLOBALS['pluginPrefs']['installed_plugins']), true));
pin('switchOn lets a compatible plugin on', null, Deps::switchOn('lowreq'));
pin('met requirements do not block', null, $deps->activationBlocker(array('required' => array('stripe' => '>=1.2'))));
$newer = static fn (bool $on): ?string => (new Deps(array('tax' => array('name' => 'Tax', 'version' => '0.3.0', 'enabled' => $on)), array(), array()))->activationBlocker(array('required' => array('tax' => '^0.2.0')));
pin('a newer required plugin that is on does not block, so updating it locks nothing out', null, $newer(true));
check('a newer one that is off still blocks', str_contains((string) $newer(false), 'Tax version ^0.2.0'), (string) $newer(false));

harness_section('theme manifest');
$GLOBALS['themesDir'] = sys_get_temp_dir() . '/osc-deps-' . bin2hex(random_bytes(4)) . '/';
mkdir($GLOBALS['themesDir'] . 'aisle', 0777, true);
file_put_contents($GLOBALS['themesDir'] . 'aisle/index.php', "<?php\n/*\nTheme Name: Aisle\nVersion: 1.0\n*/\n");
file_put_contents($GLOBALS['themesDir'] . 'aisle/shopclass.json', '{"plugins":{"required":{"stripe":">=1.2"},"recommended":{"tax":""}}}');
pin('an installed theme lists its plugins', array('required' => array('stripe' => '>=1.2'), 'recommended' => array('tax' => '')), Deps::themeRequirements('aisle'));
mkdir($GLOBALS['themesDir'] . 'toonew', 0777, true);
file_put_contents($GLOBALS['themesDir'] . 'toonew/index.php', "<?php\n/*\nTheme Name: Too New\nVersion: 1.0\nRequires Shopclass: 99.0.0\n*/\n");
check('a theme that needs a newer Shopclass is refused', str_contains((string) Deps::refuseTheme('toonew'), 'Requires Shopclass 99.0.0'), (string) Deps::refuseTheme('toonew'));
pin('a theme with no Requires line is allowed', null, Deps::refuseTheme('aisle'));
unlink($GLOBALS['themesDir'] . 'toonew/index.php');
rmdir($GLOBALS['themesDir'] . 'toonew');
pin('a theme that is not installed is null', null, Deps::themeRequirements('../aisle'));
$shopOnly = (new WebThemes())->loadThemeInfo('aisle');
pin('a classifieds theme has no mode problem on a classifieds site', null, Deps::themeModeProblem($shopOnly));
file_put_contents($GLOBALS['themesDir'] . 'aisle/shopclass.json', '{"modes":["shop"]}');
$shopOnly = (new WebThemes())->loadThemeInfo('aisle');
pin('a shop-only theme on a classifieds site is installed but made for shop sites', 'Aisle is installed but made for shop sites.', Deps::themeModeProblem($shopOnly));
$GLOBALS['siteMode'] = 'shop';
pin('...and is fine on a shop site', null, Deps::themeModeProblem($shopOnly));
pin('a classifieds-only theme on a shop site says classifieds sites', 'Aisle is installed but made for classifieds sites.', Deps::themeModeProblem(array('name' => 'aisle', 'modes' => array('classifieds'))));
pin('the theme name is escaped', '&lt;b&gt; is installed but made for classifieds sites.', Deps::themeModeProblem(array('name' => '<b>', 'modes' => array('classifieds'))));
unset($GLOBALS['siteMode']);

$ajax = (new ReflectionClass(MarketAjax::class))->newInstanceWithoutConstructor();
$send = static function (string $theme, string $slug) use ($ajax): array {
    Params::setParam('theme', $theme);
    Params::setParam('slug', $slug);
    ob_start();
    $ajax->installDependency();

    return (array) json_decode((string) ob_get_clean(), true);
};
$r = $send('ghost', 'stripe');
pin('ajax: an unknown theme is refused', array(false, 'That theme is not installed.'), array($r['ok'] ?? null, $r['message'] ?? null));
$r = $send('aisle', 'evil');
pin('ajax: a slug outside the manifest is refused', array(false, 'The theme does not ask for this plugin.'), array($r['ok'] ?? null, $r['message'] ?? null));
harness_section('the Details window lists the plugins a package needs');
$needs = static fn (string $type, string $slug, array $raw = array()): array => (new ReflectionMethod(MarketAjax::class, 'marketRequiredPlugins'))->invoke(null, $type, $slug, $raw);
pin('an installed plugin: from its manifest, named from the catalog', array(array('name' => 'absent', 'constraint' => '^0.2.0'), array('name' => 'Off Plugin', 'constraint' => '^0.1.0')), $needs('plugin', 'needy'));
pin('an installed theme: from its manifest', array(array('name' => 'stripe', 'constraint' => '>=1.2')), $needs('theme', 'aisle'));
pin('not installed: from the catalog entry, dropping a bad slug', array(array('name' => 'Off Plugin', 'constraint' => '')), $needs('plugin', 'remote', array('plugins' => array('required' => array('off', '../evil')))));
pin('none', array(), $needs('plugin', 'fresh'));
if (!function_exists('osc_base_url')) {
    function osc_base_url()
    {
        return 'https://example.test/';
    }
}
mkdir(PLUGINS_PATH . 'hand_made');
file_put_contents(PLUGINS_PATH . 'hand_made/index.php', "<?php\n/*\nPlugin Name: Hand Made\nVersion: 1.0.0\n*/\n");
file_put_contents(PLUGINS_PATH . 'hand_made/shopclass.json', '{"plugins":{"required":{"off":"^0.1.0"}}}');
Params::setParam('type', 'plugin');
Params::setParam('slug', 'hand_made');
ob_start();
$ajax->detail();
$r = (array) json_decode((string) ob_get_clean(), true);
pin('ajax: the detail of a package off the catalog carries them', array(array('name' => 'Off Plugin', 'constraint' => '^0.1.0')), $r['detail']['requires_plugins'] ?? $r);
array_map('unlink', glob(PLUGINS_PATH . 'hand_made/*'));
rmdir(PLUGINS_PATH . 'hand_made');

array_map('unlink', glob($GLOBALS['themesDir'] . 'aisle/*'));
rmdir($GLOBALS['themesDir'] . 'aisle');
rmdir($GLOBALS['themesDir']);

harness_section('demo site');
define('DEMO', true);
$calls = array();
$r     = $live->ensure($manifest, 'digital-goods');
pin('a demo site fetches nothing', array(false, array()), array($r['ok'], $calls));

unlink($pluginsDir . 'needy/shopclass.json');
foreach (array('fresh', 'off', 'needy', 'toonew', 'phptoonew', 'lowreq') as $dir) {
    unlink($pluginsDir . $dir . '/index.php');
    rmdir($pluginsDir . $dir);
}
rmdir($pluginsDir);

harness_section('the theme plugins page');
$view = (string) file_get_contents(ABS_PATH . 'oc-admin/themes/modern/appearance/dependencies.php');
check('the missing-plugin warning needs an open required plugin', (bool) preg_match('/\\$isActiveTheme && \\$requiredOpen > 0\\)\\s*\\?\\s*sprintf\\(__\\(\'%s needs these plugins\'\\)/', $view));
check('with nothing open it says all are active', str_contains($view, "_e('All the plugins this theme needs are active.')"));

exit(harness_result());
