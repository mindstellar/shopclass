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
 * Pins the installer's one-unit-per-request endpoint: the account request only creates the admin,
 * starter categories and places wait for the admin row, a failed or lost unit leaves a flag for the
 * done step, unknown actions do nothing, and the session guard answers fatal.
 *
 * DB-backed (the admin row).  Usage: php tests/unit/install/install-unit-steps.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';

$admin = scratchdb_session('osc_install_unit_steps');

define('CONTENT_PATH', sys_get_temp_dir() . '/install-unit-steps-' . getmypid() . '/');
mkdir(CONTENT_PATH . 'themes', 0777, true);
register_shutdown_function(static function (): void {
    @rmdir(CONTENT_PATH . 'themes/storefront');
    @rmdir(CONTENT_PATH . 'themes');
    @rmdir(CONTENT_PATH);
});

require_once LIB_PATH . 'osclass/install-functions.php';

// The session starts before any output, so its cookie can still be set.
$session = Session::getInstance();
$choose  = static function (string $type, bool $sample = false, array $plugins = array()) use ($session): void {
    $_SESSION = array();
    $session->_set('install_site_type', $type);
    $session->_set('install_sample_data', $sample ? 1 : 0);
    $session->_set('install_shop_plugins', $plugins);
};
$count = static fn (string $table): int => (int) $admin->query('SELECT COUNT(*) FROM ' . DB_TABLE_PREFIX . $table)->fetch_row()[0];

harness_section('the endpoint');
/**
 * One request to install-location.php in a child process, with a session that has passed the
 * database step under nonce n1. Returns the decoded answer, or the raw output.
 */
$endpoint = static function (array $post): mixed {
    $dir = test_temp_dir('install-endpoint');
    $sid = 'installendpoint' . getmypid() . 'abcdefgh';
    file_put_contents($dir . 'sess_' . $sid, 'install_nonce|s:2:"n1";install_db_done|i:1;');
    $code = 'session_save_path(' . var_export($dir, true) . '); $_COOKIE["osclass"] = ' . var_export($sid, true) . ';'
        . ' $_POST = ' . var_export($post, true) . '; $_SERVER["REQUEST_METHOD"] = "POST";'
        . ' require ' . var_export(LIB_PATH . 'osclass/install-location.php', true) . ';';
    $env = array(
        'OSC_IGNORE_CONFIG_FILE' => '1', 'DB_HOST' => DB_HOST, 'DB_PORT' => (string) ini_get('mysqli.default_port'),
        'DB_USER' => DB_USER, 'DB_PASSWORD' => DB_PASSWORD, 'DB_NAME' => DB_NAME, 'DB_TABLE_PREFIX' => DB_TABLE_PREFIX, 'WEB_PATH' => WEB_PATH,
        'PATH' => (string) getenv('PATH'),
    );
    // No mail leaves the machine: the account unit sends one.
    $proc = proc_open(array(PHP_BINARY, '-d', 'sendmail_path=/bin/true', '-r', $code), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null, $env);
    $out  = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
    proc_close($proc);

    return json_decode($out, true) ?? $out;
};
$account = array('action' => 'account', 's_name' => 'admin', 's_passwd' => 'a-good-password-1', 'email' => 'owner@example.test', 'webtitle' => 'Shop');
$res     = $endpoint($account + array('install_nonce' => 'wrong'));
check('a wrong nonce is refused with a fatal answer', is_array($res) && $res['fatal'] === true && $res['status'] === false, json_encode($res));
check('...before the account unit runs', $count('t_admin') === 0);
$res = $endpoint(array('action' => 'drop_tables', 'install_nonce' => 'n1'));
pin('the right nonce reaches the units', array('status' => false, 'message' => 'This step is not part of this install.'), $res);
harness_section('an unknown action');
$choose('classifieds');
$before = $_SESSION;
$res    = install_run_unit('drop_tables');
check('is refused with a message', $res['status'] === false && $res['message'] !== '');
check('and changes nothing', $_SESSION === $before && $count('t_admin') === 0);

harness_section('before the admin account exists');
// With these inputs each real unit would pass without network, so only the guard can refuse them.
Params::setParam('location-json', '');
mkdir(CONTENT_PATH . 'themes/storefront');
check('no admin row yet', install_admin_exists() === false);
$guarding = '';
register_shutdown_function(static function () use (&$guarding): void {
    if ($guarding !== '') {
        echo "FAIL  {$guarding} ran its real unit before the admin account existed and crashed\n";
    }
});
foreach (array('locations', 'storefront', 'starter') as $action) {
    $guarding = $action;
    $res      = install_run_unit($action);
    $guarding = '';
    check($action . ' is refused', $res['status'] === false && $res['message'] === 'Create the admin account first.');
}
check('no flag was set', $_SESSION === $before);
check('no category was written', $count('t_category') === 0);

harness_section('the account unit');
Params::setParam('s_name', 'bad name!');
Params::setParam('email', 'owner@example.test');
Params::setParam('webtitle', 'Shop');
$res = install_run_unit('account');
check('a bad field answers the field', $res['status'] === false && $res['field'] === 'admin_user' && $res['error'] !== '');
check('and saves no admin', $count('t_admin') === 0);
$res = $endpoint($account + array('install_nonce' => 'n1'));
check('good fields save the admin', is_array($res) && $res['status'] === true && $count('t_admin') === 1, is_string($res) ? $res : '');
pin('...and add no place, category or listing', array(0, 0, 0, 0), array($count('t_country'), $count('t_city'), $count('t_category'), $count('t_item')));

harness_section('once the admin account exists');
check('the guard sees the admin row', install_admin_exists() === true);
check('a unit runs', install_run_unit('locations')['status'] === true);
rmdir(CONTENT_PATH . 'themes/storefront');

harness_section('places');
Params::setParam('skip-location-input', 'skip');
$res = install_run_unit('locations');
check('skip imports nothing and passes', $res['status'] === true && $session->_get('install_location_failed') === '');
Params::setParam('skip-location-input', '');
Params::setParam('location-json', '');
check('no country passes', install_run_unit('locations')['status'] === true);
$asked = array();
$fail  = array('ok' => false, 'done' => true, 'progress' => 0.0);
$done  = array('ok' => true, 'done' => true, 'progress' => 1.0);
$res   = install_locations_unit('XX-No-Such', 0, static function (string $code) use (&$asked, $fail): array {
    $asked[] = $code;

    return $fail;
});
check('a failed import answers false with a message', $res['status'] === false && $res['message'] !== '');
check('and keeps the code for the done step', $session->_get('install_location_failed') === 'XX-No-Such' && $asked === array('XX-No-Such'));
$res = install_locations_unit('XX', 0, static function (): array {
    throw new RuntimeException('down');
});
check('an import that throws is a failure too', $res['status'] === false && $session->_get('install_location_failed') === 'XX');
check('an import that works clears the flag', install_locations_unit('MT', 0, static fn (): array => $done)['status'] === true
    && $session->_get('install_location_failed') === '');
$asked = array();
$res   = install_locations_unit('../../etc/passwd', 0, static function (string $code) use (&$asked, $done): array {
    $asked[] = $code;

    return $done;
});
check('a path never reaches the download', $res['status'] === false && $asked === array() && $session->_get('install_location_failed') === 'lost');
Params::setParam('location-json', '../x.json');
check('nor through the endpoint', install_run_unit('locations')['status'] === false);

$seen = array();
$res  = install_country('MT', static function (string $code, int $batch) use (&$seen): array {
    $seen[] = $code . $batch;

    return array('ok' => true, 'done' => $batch === 2, 'progress' => 0.5);
});
check('an install with no browser imports every batch', $res['status'] === true && $seen === array('MT0', 'MT1', 'MT2'), implode(',', $seen));
$seen = 0;
$res  = install_country('MT', static function () use (&$seen, $fail): array {
    $seen++;

    return $fail;
});
check('and stops at a failure', $res['status'] === false && $seen === 1);
$res = install_country('MT', static fn (): array => array('ok' => true, 'done' => false, 'progress' => 0.0));
check('and gives up on an import that never moves', $res['status'] === false);

harness_section('starter categories and Storefront');
$res = install_starter_unit(static fn (string $type): bool => false);
check('failed starter categories answer a message', $res['status'] === false && $res['message'] !== '' && $session->_get('install_starter_failed') === 1);
check('a retry that works clears it', install_starter_unit(static fn (string $type): bool => true)['status'] === true && $session->_get('install_starter_failed') === 0);
$type = '';
install_starter_unit(static function (string $t) use (&$type): bool {
    $type = $t;

    return true;
});
check('the starter unit seeds the chosen site type', $type === 'classifieds');
$res = install_storefront_unit(static fn (): bool => false);
check('a failed Storefront download answers a message', $res['status'] === false && $res['message'] !== '' && $session->_get('install_storefront_failed') === 1);
install_storefront_unit(static function (): bool {
    throw new RuntimeException('offline');
});
check('a download that throws is a failure', $session->_get('install_storefront_failed') === 1);
check('a download that works clears it', install_storefront_unit(static fn (): bool => true)['status'] === true && $session->_get('install_storefront_failed') === 0);

harness_section('example content');
$choose('classifieds');
$res = install_run_unit('sample_batch');
check('a sample batch that was not chosen answers false with a message', $res['status'] === false && $res['message'] !== '');
$res = install_run_unit('sample_photos');
check('so do example photos', $res['status'] === false && $res['message'] !== '');

harness_section('time limits');
check('a unit may run longer than a whole download', install_unit_time_limit() > \mindstellar\utility\FileSystem::DOWNLOAD_TIMEOUT_SECONDS);
check('the browser waits longer than the server may run', install_unit_browser_timeout() > install_unit_time_limit() * 1000);
set_time_limit(30);
install_run_unit('sample_photos');
check('a sample unit raises the time limit', (int) ini_get('max_execution_time') === install_unit_time_limit());
set_time_limit(0);

harness_section('requests the browser got no answer to');
$choose('classifieds');
install_record_lost_steps(array('locations', 'starter', 'storefront', 'plugin:evil', 'theme:aisle'));
check('lost places are flagged without trusting a posted code', $session->_get('install_location_failed') === 'lost');
check('lost starter categories are flagged', $session->_get('install_starter_failed') === 1);
check('a lost Storefront download is flagged', $session->_get('install_storefront_failed') === 1);
check('a plugin that was not chosen sets nothing', (array) $session->_get('install_shop_failed') === array());
$choose('shop', false, array('shipping'));
install_record_lost_steps(array('plugin:evil'));
check('not on a shop install either', (array) $session->_get('install_shop_failed') === array());
mkdir(CONTENT_PATH . 'themes/storefront');
$session->_set('install_storefront_failed', 0);
install_record_lost_steps(array('storefront'));
check('Storefront on disk is not reported missing', !$session->_get('install_storefront_failed'));

harness_section('the site title');
$title = static fn (string $name): ?string => $admin->query("SELECT s_value FROM " . DB_TABLE_PREFIX . "t_preference WHERE s_section = 'osclass' AND s_name = '" . $name . "'")->fetch_row()[0] ?? null;
$admin->query("REPLACE INTO " . DB_TABLE_PREFIX . "t_preference (s_name, s_value, s_section, e_type) VALUES ('language', 'es_ES', 'osclass', 'STRING')");
install_site_title('Tienda');
check('a fresh install stores the title for the install language and as the fallback', $title('pageTitlees_ES') === 'Tienda' && $title('pageTitle') === 'Tienda');
check('and under no other language', $count("t_preference WHERE s_name LIKE 'pageTitle%'") === 2);

harness_section('timezone, countries and mail sender');
$zone = static fn (string $code): string => \mindstellar\install\SiteDetails::timezoneForCountry($code);
pin('a country with many timezones picks its main one', array('America/New_York', 'Australia/Sydney', 'America/Toronto', 'Europe/Berlin'), array_map($zone, array('US', 'AU', 'CA', 'DE')));
check('a country picks its first timezone', \mindstellar\install\SiteDetails::timezoneForCountry('IN') === 'Asia/Kolkata' && \mindstellar\install\SiteDetails::timezoneForCountry('in.json') === 'Asia/Kolkata');
check('no country or an unknown one is UTC', \mindstellar\install\SiteDetails::timezoneForCountry('skip') === 'UTC' && \mindstellar\install\SiteDetails::timezoneForCountry('') === 'UTC' && \mindstellar\install\SiteDetails::timezoneForCountry('ZZ') === 'UTC');
Params::setParam('skip-location-input', '');
Params::setParam('location-json', 'MT');
install_run_unit('locations');
$tz = static fn (): string => (string) $admin->query("SELECT s_value FROM " . DB_TABLE_PREFIX . "t_preference WHERE s_name = 'timezone'")->fetch_row()[0];
check('the chosen country sets the saved timezone', $tz() === 'Europe/Malta');
Params::setParam('skip-location-input', 'skip');
install_run_unit('locations');
check('skipping a country saves UTC', $tz() === 'UTC');
$sorted = array_column(\mindstellar\install\SiteDetails::sortCountries(array(
    array('code' => 'AE', 'name' => 'United Arab Emirates'),
    array('code' => 'AF', 'name' => 'Afghanistan'),
    array('code' => 'AD', 'name' => 'Andorra'),
)), 'name');
check('countries sort by name, not code', $sorted === array('Afghanistan', 'Andorra', 'United Arab Emirates'));
check('mail comes from the admin address', \mindstellar\install\SiteDetails::mailFrom('owner@example.test', '', 'https://x.test/') === 'owner@example.test');
check('else from the site domain, with www dropped', \mindstellar\install\SiteDetails::mailFrom('', 'www.shop.test', '') === 'noreply@shop.test');
check('empty SERVER_NAME uses the site address', \mindstellar\install\SiteDetails::mailFrom('bad', '', 'https://www.shop.test/a/') === 'noreply@shop.test');

exit(harness_result());
