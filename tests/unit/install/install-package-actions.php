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
 * Pins the installer's shop set-up requests: they need the nonce and a finished database step,
 * only Aisle and the plugins ticked on the site-type step are installed, a theme that fails
 * leaves the site classifieds, and shop mode is set only after Aisle is the theme.
 *
 * DB-free, with a fake fetcher.  Usage: php tests/unit/install/install-package-actions.php
 */

define('ABS_PATH', dirname(__DIR__, 3) . '/');
define('LIB_PATH', ABS_PATH . 'oc-includes/');
define('OSCLASS_VERSION', '7.1.0');

$GLOBALS['installsOff'] = false;
$GLOBALS['prefs']       = array();

function osc_market_changes_blocked()
{
    return $GLOBALS['installsOff'];
}

function osc_package_installs_disabled()
{
    return $GLOBALS['installsOff'];
}

function osc_set_preference($key, $value)
{
    $GLOBALS['prefs'][] = array($key, $value);
}

function osc_run_hook($hook, ...$args)
{
}

function __($text)
{
    return $text;
}

function _m($text)
{
    return $text;
}

require_once LIB_PATH . 'vendor/autoload.php';
require_once LIB_PATH . 'osclass/install-functions.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\install\ShopSetup;

$release = static fn (string $version, string $requires = '7.0.0'): array => array(
    'version' => $version, 'requires' => $requires, 'url' => 'https://github.com/x/' . $version . '.zip', 'sha256' => str_repeat('a', 64),
);

/**
 * A ShopSetup on a fixture catalogue. $themeOk: whether a theme fetch puts Aisle on disk.
 *
 * @return array{0: ShopSetup, 1: ArrayObject}
 */
$make = static function (bool $themeOk = true, array $required = array()) use ($release): array {
    $log  = new ArrayObject(array('fetched' => array(), 'switched' => array(), 'aisle' => false));
    $setup = new ShopSetup(
        array('aisle' => array($release('1.0.0'), $release('9.0.0', '99.0.0'))),
        array('aisle' => array('slug' => 'aisle')),
        array('shipping' => array($release('0.1.1')), 'razorpay' => array($release('0.1.0')), 'stripe' => array($release('0.2.0'))),
        array(),
        static function (string $type, string $slug, array $entry) use ($log, $themeOk): array {
            $log['fetched'] = array_merge($log['fetched'], array($type . ':' . $slug . '@' . $entry['version']));
            if ($type === 'theme' && $themeOk) {
                $log['aisle'] = true;
            }

            return array('ok' => $type !== 'theme' || $themeOk, 'message' => 'fake');
        },
        static fn (): ?array => $log['aisle'] ? array('required' => $required, 'recommended' => array('shipping' => '^0.1.0', 'razorpay' => '^0.1.0')) : null,
        static function (string $slug) use ($log): ?string {
            $log['switched'] = array_merge($log['switched'], array($slug));

            return null;
        },
        array()
    );

    return array($setup, $log);
};

// The session starts before any output, so its cookie can still be set.
$session = Session::getInstance();
$session->_set('install_nonce', 'n1');
$choose  = static function (string $type, array $plugins) use ($session): void {
    $_SESSION = array();
    $session->_set('install_site_type', $type);
    $session->_set('install_shop_plugins', $plugins);
};
$prefSet = static fn (string $key): array => array_values(array_filter($GLOBALS['prefs'], static fn ($p) => $p[0] === $key));

harness_section('the request guard');
Params::setParam('install_nonce', '');
check('no nonce is refused', install_ajax_allowed() === false);
Params::setParam('install_nonce', 'n1');
check('a nonce without the database step is refused', install_ajax_allowed() === false);
$session->_set('install_db_done', 1);
Params::setParam('install_nonce', 'wrong');
check('a wrong nonce is refused', install_ajax_allowed() === false);
Params::setParam('install_nonce', 'n1');
check('the nonce and the database step pass', install_ajax_allowed() === true);
$loc = (string) file_get_contents(LIB_PATH . 'osclass/install-location.php');
check('install-location.php checks the guard before any unit runs', strpos($loc, 'install_ajax_allowed()') !== false
    && strpos($loc, 'install_ajax_allowed()') < (int) strpos($loc, 'install_run_unit('));
check('shop steps run through the unit dispatcher', strpos((string) file_get_contents(LIB_PATH . 'osclass/install-functions.php'), "install_shop_step(\$action, Params::getParamString('type')") !== false);

harness_section('one sequence');
[$setup] = $make();
$order   = array_map(static fn (array $s): string => $s['action'] . ':' . $s['slug'], $setup->steps(array('razorpay', 'shipping', 'tax')));
check('Aisle, then the chosen plugins the catalogue has in their order, then shop mode', $order === array(
    'install_package:aisle', 'install_package:shipping', 'install_package:razorpay', 'activate_theme:aisle',
));
check('the default plugins are the ticked ones', ShopSetup::defaultPlugins() === array('shipping', 'tax', 'promotions', 'shop-emails', 'digital-goods'));

harness_section('the allow-list');
[$setup, $log] = $make();
$log['aisle'] = true;
$choose('shop', array('shipping'));
check('a plugin that was not ticked is refused', install_shop_step('install_package', 'plugin', 'razorpay', $setup)['ok'] === false);
check('a theme other than Aisle is refused', install_shop_step('install_package', 'theme', 'storefront', $setup)['ok'] === false);
check('a path is refused', install_shop_step('install_package', 'plugin', '../shipping', $setup)['ok'] === false);
check('an unknown action is refused', install_shop_step('drop_tables', 'theme', 'aisle', $setup)['ok'] === false);
check('an unknown action on a ticked plugin is refused', install_shop_step('drop_tables', 'plugin', 'shipping', $setup)['ok'] === false);
check('nothing was fetched', $log['fetched'] === array());
$choose('shop', array('stripe'));
$res = install_shop_step('install_package', 'plugin', 'stripe', $setup);
check('a ticked plugin the theme manifest does not list installs', $res['ok'] === true);
check('and was fetched and switched on', $log['fetched'] === array('plugin:stripe@0.2.0') && $log['switched'] === array('stripe'));
$log['fetched'] = array();
$choose('shop', array('evil'));
check('a slug outside the offered plugins is still refused', $setup->installPlugin('evil')['ok'] === false && $log['fetched'] === array());
$choose('classifieds', array('shipping'));
check('on a classifieds site even Aisle is refused', install_shop_step('install_package', 'theme', 'aisle', $setup)['ok'] === false);
check('and so is turning shop mode on', install_shop_step('activate_theme', '', '', $setup)['ok'] === false);
check('still nothing fetched or set', $log['fetched'] === array() && $GLOBALS['prefs'] === array());

harness_section('the theme fails');
[$setup, $log] = $make(false);
$choose('shop', array('shipping'));
$GLOBALS['prefs'] = array();
check('the theme step reports the failure', install_shop_step('install_package', 'theme', 'aisle', $setup)['ok'] === false);
check('a plugin is skipped', install_shop_step('install_package', 'plugin', 'shipping', $setup)['ok'] === false);
check('only the theme was fetched', $log['fetched'] === array('theme:aisle@1.0.0'));
check('turning shop mode on fails', install_shop_step('activate_theme', '', '', $setup)['ok'] === false);
check('site_mode stays classifieds', $prefSet('site_mode') === array());
check('the theme is not changed', $prefSet('theme') === array());
$failed = $session->_get('install_shop_failed');
check('the finish page gets both failures', isset($failed['aisle'], $failed['shipping']) && $failed['shipping']['type'] === 'plugin');
$notice = install_shop_notice('classifieds');
check('the finish page says Aisle could not be installed', $notice['ok'] === false && strpos($notice['text'], 'could not be installed') !== false);
check('and that the site stays classifieds with shop categories', strpos($notice['text'], 'classifieds site with the shop categories') !== false);

harness_section('Aisle installs but shop mode cannot turn on');
[$setup, $log] = $make(true, array('stripe' => '>=1.0.0'));
$choose('shop', array());
$GLOBALS['prefs'] = array();
check('the theme installs', install_shop_step('install_package', 'theme', 'aisle', $setup)['ok'] === true);
check('turning shop mode on fails', install_shop_step('activate_theme', '', '', $setup)['ok'] === false);
check('site_mode stays classifieds', $prefSet('site_mode') === array());
$notice = install_shop_notice('classifieds');
check('the finish page does not say Aisle failed to install', strpos($notice['text'], 'could not be installed') === false);
check('it says shop mode could not be turned on, and why', strpos($notice['text'], 'shop mode could not be turned on: A plugin the Aisle theme needs') !== false);
check('the theme is not listed as a failed package', !isset($session->_get('install_shop_failed')['aisle']));

harness_section('requests the browser got no answer to');
$choose('shop', array('shipping'));
$session->_set('install_sample_data', 1);
install_record_lost_steps(array('plugin:shipping', 'plugin:razorpay', 'theme:storefront', 'activate', 'sample_photos', 'sample_batch', array('x')));
$failed = (array) $session->_get('install_shop_failed');
check('a chosen plugin is listed as failed', isset($failed['shipping']) && $failed['shipping']['type'] === 'plugin');
check('a plugin that was not chosen is ignored', !isset($failed['razorpay']) && !isset($failed['storefront']));
check('shop mode is reported off', (string) $session->_get('install_shop_activate_error') !== '');
check('the photos are reported missing', (bool) $session->_get('install_sample_photos_failed'));
check('the sample warning is raised', (bool) $session->_get('install_sample_warning'));
$choose('classifieds', array());
check('a classifieds install gets no shop notice', install_shop_notice('classifieds') === null);

harness_section('the shop installs');
[$setup, $log] = $make();
$choose('shop', array('shipping'));
$GLOBALS['prefs'] = array();
check('the theme installs', install_shop_step('install_package', 'theme', 'aisle', $setup)['ok'] === true);
check('the newest release this core can run was fetched', $log['fetched'] === array('theme:aisle@1.0.0'));
check('the ticked plugin installs', install_shop_step('install_package', 'plugin', 'shipping', $setup)['ok'] === true);
check('and is switched on', $log['switched'] === array('shipping'));
check('shop mode turns on', install_shop_step('activate_theme', '', '', $setup)['ok'] === true);
check('Aisle becomes the theme', $prefSet('theme') === array(array('theme', 'aisle')));
check('site_mode is shop', $prefSet('site_mode') === array(array('site_mode', 'shop')));
$keys = array_column($GLOBALS['prefs'], 0);
check('site_mode is set after the theme', array_search('theme', $keys, true) < array_search('site_mode', $keys, true));
check('no failures are left for the finish page', $session->_get('install_shop_failed') === array());

harness_section('Aisle ships in the zip');
$bundled = static function (string $requires) use ($release): array {
    $log   = new ArrayObject(array('fetched' => array()));
    $setup = new ShopSetup(
        array('aisle' => array($release('1.0.0'))),
        array('aisle' => array('slug' => 'aisle')),
        array(),
        array(),
        static function (string $type, string $slug, array $entry) use ($log): array {
            $log['fetched'] = array_merge($log['fetched'], array($type . ':' . $slug));

            return array('ok' => false, 'message' => 'The server did not answer in time.');
        },
        static fn (): ?array => array('required' => array(), 'recommended' => array()),
        null,
        array(),
        static fn (): array => array('name' => 'Aisle', 'requires' => $requires)
    );

    return array($setup, $log);
};
[$setup, $log] = $bundled('7.1.0');
$GLOBALS['installsOff'] = true;
check('a copy this core runs is used without a download, even with package installs off', $setup->installTheme()['ok'] === true && $log['fetched'] === array());
$GLOBALS['installsOff'] = false;
[$setup, $log] = $bundled('99.0.0');
$res = $setup->installTheme();
check('a copy that needs a newer core is not used', $res['ok'] === false);
check('a release that fits is downloaded instead', $log['fetched'] === array('theme:aisle'));
check('the failure says why the copy on disk was passed over', strpos($res['message'], 'Requires Shopclass 99.0.0') === 0 && strpos($res['message'], 'did not answer') !== false);

harness_section('time limits');
set_time_limit(30);
ignore_user_abort(false);
[$setup] = $make();
$choose('shop', array('shipping'));
install_shop_step('install_package', 'plugin', 'razorpay', $setup);
check('a step that was not chosen keeps the time limit', (int) ini_get('max_execution_time') === 30 && ignore_user_abort() === 0);
install_shop_step('install_package', 'theme', 'aisle', $setup);
check('a chosen step raises it', (int) ini_get('max_execution_time') === install_unit_time_limit());
check('and finishes when the browser goes', ignore_user_abort() === 1);
set_time_limit(0);
ignore_user_abort(false);
$child = 'define("ABS_PATH", ' . var_export(ABS_PATH, true) . '); define("LIB_PATH", ABS_PATH . "oc-includes/");'
    . ' require LIB_PATH . "vendor/autoload.php"; require LIB_PATH . "osclass/install-functions.php"; echo install_unit_browser_timeout();';
$hostLimit = static fn (string $ini): string => trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . $ini . ' -r ' . escapeshellarg($child) . ' 2>/dev/null'));
check('the browser waits a minute past the raised limit', $hostLimit('') === (string) ((install_unit_time_limit() + 60) * 1000));
check('or past the host limit when it cannot be raised', $hostLimit('-d disable_functions=set_time_limit -d max_execution_time=30') === '90000');

harness_section('package installs turned off');
[$setup, $log] = $make();
$GLOBALS['installsOff'] = true;
check('the theme is refused', $setup->installTheme()['ok'] === false);
check('without a fetch', $log['fetched'] === array());
$GLOBALS['installsOff'] = false;

exit(harness_result());
