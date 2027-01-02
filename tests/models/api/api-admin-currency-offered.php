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
 * `PATCH admin/currencies/{code}` with `offered`: the answer, the public currency list, the site
 * currency refused with 409, the scope, and the demo refusal.
 * Usage: php tests/models/api/api-admin-currency-offered.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

$admin = api_admin_boot('osc_models_api_admin_currency_offered');
$p     = DB_TABLE_PREFIX;
seed_locale($admin);
seed_currency($admin);
seed_currency($admin, 'EUR', 'Euro');
foreach (['language' => 'en_US', 'currency' => 'USD'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
$_SERVER['REMOTE_ADDR'] = '192.0.2.71';

$bossId  = api_admin_seed_admin($admin, 'boss');
$boss    = api_admin_key($bossId);
$narrow  = api_admin_key($bossId, false, ['admin:listings']);
$call    = api_admin_caller();
$public  = static fn (): array => array_column($call('GET', 'currencies', null, $boss)->body()['data'] ?? [], 'code');
$enabled = static fn (string $code): string => (string) $admin->query("SELECT b_enabled FROM {$p}t_currency WHERE pk_c_code = '$code'")->fetch_row()[0];

harness_section('switch a currency off and on');
$r = $call('GET', 'admin/currencies/EUR', null, $boss);
pin('the admin answer says it is offered', [200, true], [$r->status(), $r->body()['data']['offered'] ?? null]);
pin('matches the schema', [], api_admin_schema_errors('CurrencyDocument', $r));
$r = $call('PATCH', 'admin/currencies/EUR', ['offered' => false], $boss);
pin('PATCH offered false: 200, not offered, name kept', [200, false, 'Euro'], [$r->status(), $r->body()['data']['offered'] ?? null, $r->body()['data']['name'] ?? null]);
pin('matches the schema', [], api_admin_schema_errors('CurrencyDocument', $r));
pin('the row is off', '0', $enabled('EUR'));
pin('GET currencies leaves it out', ['USD'], $public());
$r = $call('PATCH', 'admin/currencies/EUR', ['offered' => true, 'symbol' => '€'], $boss);
pin('PATCH offered true with a symbol: both saved', [200, true, '€'], [$r->status(), $r->body()['data']['offered'] ?? null, $r->body()['data']['symbol'] ?? null]);
pin('GET currencies lists it again', ['EUR', 'USD'], $public());

harness_section('refusals');
pin('the site currency cannot be switched off', '409 conflict', api_admin_code($call('PATCH', 'admin/currencies/USD', ['offered' => false, 'name' => 'Dollar'], $boss)));
pin('and nothing of that request is saved', ['1', 'US Dollar'], [$enabled('USD'), (string) $admin->query("SELECT s_name FROM {$p}t_currency WHERE pk_c_code = 'USD'")->fetch_row()[0]]);
pin('offered must be a boolean', 422, $call('PATCH', 'admin/currencies/EUR', ['offered' => 'no'], $boss)->status());
pin('a key without admin:taxonomy is refused', '403 insufficient_scope', api_admin_code($call('PATCH', 'admin/currencies/EUR', ['offered' => false], $narrow)));
pin('an unknown currency is 404', 404, $call('PATCH', 'admin/currencies/ZZZ', ['offered' => false], $boss)->status());
pin('EUR is still offered', '1', $enabled('EUR'));
$refused = '';
try {
    mindstellar\currency\CurrencyService::make()->update('EUR', 'Changed', null, 9, false);
} catch (mindstellar\exception\InvalidException $e) {
    $refused = $e->getMessage();
}
pin('a switch-off with bad decimals is refused whole', ['Decimals must be between 0 and 4.', '1', 'Euro'], [$refused, $enabled('EUR'), (string) $admin->query("SELECT s_name FROM {$p}t_currency WHERE pk_c_code = 'EUR'")->fetch_row()[0]]);
// The fees currency is its own only on a classifieds site; a shop charges fees in the site currency.
$envMode = osc_is_shop_mode() ? 'shop' : 'classifieds';
scratchdb_pin_site_mode($admin, 'classifieds');
Preference::getInstance()->set('billing_currency', 'EUR');
scratchdb_forget_cache();
osc_reset_preferences();
pin('the fees currency cannot be deleted', '409 conflict', api_admin_code($call('DELETE', 'admin/currencies/EUR', null, $boss)));
Preference::getInstance()->set('billing_currency', '');
scratchdb_pin_site_mode($admin, $envMode);
scratchdb_forget_cache();
osc_reset_preferences();

// Defined last, because it cannot be undefined.
define('DEMO', true);
pin('a demo site refuses the switch', '403 demo_site', api_admin_code($call('PATCH', 'admin/currencies/EUR', ['offered' => false], $boss)));
pin('and EUR stays offered', '1', $enabled('EUR'));

exit(harness_result());
