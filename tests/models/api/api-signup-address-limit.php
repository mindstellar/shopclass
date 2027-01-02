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
 * The per-address sign-up limit (Settings -> API), through real POST users calls and the real counter.
 * Usage: php tests/models/api/api-signup-address-limit.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/api-doubles.php';
require_once __DIR__ . '/../../lib/mail-recorder.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

require_once __DIR__ . '/../../lib/seeds.php';

use mindstellar\admin\form\ApiSettingsScreen;
use mindstellar\api\ApiServices;
use mindstellar\api\auth\UserRows;
use mindstellar\api\identity\WebIdentity;
use mindstellar\api\ratelimit\RateLimiter;
use mindstellar\api\read\SiteFacts;
use mindstellar\api\Request;
use mindstellar\api\schema\Schema;
use mindstellar\api\schema\Validator;
use mindstellar\apikey\ApiSettings;
use mindstellar\apikey\Scopes;
use mindstellar\model\ApiCredential;
use mindstellar\utility\SystemClock;

$admin = scratchdb_session('osc_models_api_signup_address_limit');
$p     = DB_TABLE_PREFIX;
seed_locale($admin);
foreach (array('enabled_users' => '1', 'enabled_user_registration' => '1', 'enabled_user_validation' => '1', 'language' => 'en_US') as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
Params::init();

$validator = new Validator(Schema::components());
$facts     = new SiteFacts('en_US', array('en_US' => array('name' => 'English', 'direction' => 'ltr')));
$n         = 0;
/** One POST users from $ip with a new e-mail; its status and code. */
$signUp = static function (string $ip) use ($validator, $facts, &$n): string {
    $services = new ApiServices(ApiSettings::fromPreferences(), new Scopes(), new ApiCredential(), new UserRows(), new SystemClock(), RateLimiter::fromSite(new SystemClock()), $facts, new TestLinks());
    $body     = (string) json_encode(array('name' => 'Neo', 'email' => 'neo' . ++$n . '@example.test', 'password' => 'red pill', 'username' => 'neo' . $n));
    $_SERVER['REMOTE_ADDR'] = $ip;
    Params::init();
    WebIdentity::forget();
    $r = api_services_kernel($services, $validator)->handle(new Request('POST', 'v1/users', array(), array('Content-Type' => 'application/json'), $ip, $body));

    return $r->status() . ' ' . (string) ($r->body()['code'] ?? '');
};
/** Store the limit ('' or null: no stored value), switch sign-up on, and start every counter again. */
$setting = static function (?string $value) use ($admin, $p): void {
    $admin->query("DELETE FROM {$p}t_rate_counter");
    $admin->query("DELETE FROM {$p}t_preference WHERE s_section = 'api' AND s_name = 'api_signups_per_address'");
    Preference::getInstance()->set('api_signups_per_address', '', 'api');
    if ($value !== null) {
        Preference::getInstance()->replace('api_signups_per_address', $value, 'api', 'INTEGER');
        Preference::getInstance()->set('api_signups_per_address', $value, 'api');
    }
    foreach (array('api_enabled', 'api_registration') as $name) {
        Preference::getInstance()->replace($name, '1', 'api', 'BOOLEAN');
        Preference::getInstance()->set($name, '1', 'api');
    }
    scratchdb_forget_cache();
};
$accounts = static fn (): int => (int) $admin->query("SELECT COUNT(*) FROM {$p}t_user")->fetch_row()[0];

harness_section('the limit is a setting');
$setting('2');
pin('settings read 2', 2, ApiSettings::fromPreferences()->signUpsPerAddress());
$out = array($signUp('198.51.100.1'), $signUp('198.51.100.1'), $signUp('198.51.100.1'));
pin('the third sign-up from one address is 429', array('201 ', '201 ', '429 rate_limited'), $out);
pin('and made no account', 2, $accounts());
pin('another address still passes', '201 ', $signUp('198.51.100.2'));

harness_section('no stored value, or a bad one');
$setting(null);
pin('no value: 5', 5, ApiSettings::fromPreferences()->signUpsPerAddress());
$out = array();
for ($i = 0; $i < 6; $i++) {
    $out[] = $signUp('198.51.100.3');
}
pin('the sixth sign-up from one address is 429', array('201 ', '201 ', '201 ', '201 ', '201 ', '429 rate_limited'), $out);
foreach (array('0', 'junk', '-4') as $bad) {
    $setting($bad);
    pin("stored '$bad' reads 1, never unlimited", 1, ApiSettings::fromPreferences()->signUpsPerAddress());
}
$setting('0');
pin('with 0 stored the second sign-up from an address is 429', array('201 ', '429 rate_limited'), array($signUp('198.51.100.4'), $signUp('198.51.100.4')));

harness_section('the screen');
$setting('5');
$save = static fn (string $value): array => (array) Params::withRequest(
    array('api_enabled' => '1', 'api_registration' => '1', 'api_rate_limit_default' => '120', 'api_rate_limit_anon' => '60', 'api_rate_limit_write' => '30', 'api_cache_max_age' => '60', 'api_signups_per_hour' => '100', 'api_signups_per_address' => $value),
    static fn () => osc_settings_save(ApiSettingsScreen::register())
);
$save('1');
scratchdb_forget_cache();
pin('the screen stores the number', '1', $admin->query("SELECT s_value FROM {$p}t_preference WHERE s_section = 'api' AND s_name = 'api_signups_per_address'")->fetch_row()[0] ?? null);
pin('and the next request uses it', array('201 ', '429 rate_limited'), array($signUp('198.51.100.5'), $signUp('198.51.100.5')));
$setting('5');
$save('0');
scratchdb_forget_cache();
pin('a 0 saved on the screen is stored as 1', '1', $admin->query("SELECT s_value FROM {$p}t_preference WHERE s_section = 'api' AND s_name = 'api_signups_per_address'")->fetch_row()[0] ?? null);

harness_section('the site cap counts on top');
$setting('50');
Preference::getInstance()->replace('api_signups_per_hour', '1', 'api', 'INTEGER');
Preference::getInstance()->set('api_signups_per_hour', '1', 'api');
scratchdb_forget_cache();
pin('a site cap of 1 stops a second address though its own limit is 50', array('201 ', '429 rate_limited'), array($signUp('198.51.100.6'), $signUp('198.51.100.7')));

exit(harness_result());
