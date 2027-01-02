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
 * Currencies offered to sellers: the switch, the site currency that cannot be switched off, a
 * listing that keeps its own, prices in a switched-off currency at no extra query, the use
 * counts, the money warnings, and migration 0099.
 * Usage: php tests/models/billing/currency-offered.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\billing\CallbackResult;
use mindstellar\billing\CheckoutIntent;
use mindstellar\billing\Order;
use mindstellar\billing\PaymentGateway;
use mindstellar\billing\PaymentGatewayRegistry;
use mindstellar\currency\CurrencyService;
use mindstellar\database\Connection;
use mindstellar\exception\ConflictException;
use mindstellar\exception\NotFoundException;

/** An online gateway for some codes, set up or not. */
final class OfferedGateway implements PaymentGateway
{
    public bool $configured = true;

    /** @param string[] $codes */
    public function __construct(private array $codes)
    {
    }

    public function getId(): string
    {
        return 'online';
    }

    public function getName(): string
    {
        return 'Online';
    }

    public function getSupportedCurrencies(): array
    {
        return $this->codes;
    }

    public function isConfigured(): bool
    {
        return $this->configured;
    }

    public function createCheckout(Order $order): CheckoutIntent
    {
        return CheckoutIntent::redirect('https://pay.example.test/' . $order->getId());
    }

    public function handleCallback(array $request): CallbackResult
    {
        return CallbackResult::ignored('none');
    }
}

$admin = api_admin_boot('osc_models_currency_offered');
$p     = DB_TABLE_PREFIX;

$locale = seed_locale($admin);
foreach (['EUR' => 'Euro', 'INR' => 'Indian Rupee', 'USD' => 'US Dollar', 'XAU' => 'Gold'] as $code => $name) {
    seed_currency($admin, $code, $name);
}
$admin->query("UPDATE {$p}t_currency SET b_enabled = 0, s_description = '&euro;', i_decimals = 2 WHERE pk_c_code IN ('EUR', 'XAU')");
$set = static function (array $prefs): void {
    foreach ($prefs as $name => $value) {
        osc_set_preference($name, $value);
    }
    scratchdb_forget_cache();
    osc_reset_preferences();
};
$mode = static function (string $mode) use ($admin): void {
    scratchdb_pin_site_mode($admin, $mode);
    scratchdb_forget_cache();
    osc_reset_preferences();
};
$set(['language' => 'en_US', 'currency' => 'USD', 'billing_currency' => '']);
$service = CurrencyService::make();
$codes   = static fn (array $rows): array => array_column($rows, 'pk_c_code');
$refusal = static function (callable $fn): string {
    try {
        $fn();
    } catch (ConflictException) {
        return 'conflict';
    } catch (NotFoundException) {
        return 'not found';
    }

    return 'none';
};

harness_section('offered');
pin('switched-on currencies, in code order', ['INR', 'USD'], $codes($service->offered()));
pin('the enabled list is the same', ['INR', 'USD'], $codes($service->enabled()));
pin('a listing keeps its own switched-off currency', ['INR', 'USD', 'XAU'], $codes($service->offered('xau')));
pin('an unknown keep adds nothing', ['INR', 'USD'], $codes($service->offered('ZZZ')));
pin('isOffered', [true, false, true], [$service->isOffered('inr'), $service->isOffered('EUR'), $service->isOffered('USD')]);
$admin->query("UPDATE {$p}t_currency SET b_enabled = 0 WHERE pk_c_code = 'USD'");
scratchdb_forget_cache();
pin('the site currency is offered even when its row is off', ['INR', 'USD'], $codes($service->offered()));
$admin->query("UPDATE {$p}t_currency SET b_enabled = 1 WHERE pk_c_code = 'USD'");
scratchdb_forget_cache();

harness_section('the switch');
pin('switching INR off says it changed', true, $service->setOffered('inr', false));
pin('INR leaves the offered list at once', ['USD'], $codes($service->offered()));
pin('and its row is off', '0', (string) $admin->query("SELECT b_enabled FROM {$p}t_currency WHERE pk_c_code = 'INR'")->fetch_row()[0]);
pin('switching it off again changes nothing', false, $service->setOffered('INR', false));
pin('the site currency cannot be switched off', 'conflict', $refusal(static fn () => $service->setOffered('USD', false)));
pin('and stays on', ['1', true], [(string) $admin->query("SELECT b_enabled FROM {$p}t_currency WHERE pk_c_code = 'USD'")->fetch_row()[0], $service->isOffered('USD')]);
pin('an unknown code is not found', 'not found', $refusal(static fn () => $service->setOffered('ZZZ', true)));
pin('switching INR on restores it', [true, ['INR', 'USD']], [$service->setOffered('INR', true), $codes($service->offered())]);

harness_section('prices in a switched-off currency');
$cat  = seed_category($admin, 'Cars', null, $locale);
$sue  = seed_user($admin, 'sue', 'sue@example.test');
$euro = seed_item($admin, $cat, $sue, 'Euro car', 10.0);
$admin->query("UPDATE {$p}t_item SET fk_c_currency_code = 'EUR' WHERE pk_i_id = $euro");
$service->offered();
View::newInstance()->_exportVariableToView('item', ['fk_c_currency_code' => 'USD']);
osc_format_price(1500000);
$n = harness_query_count(static function () use ($service): void {
    $service->findMany(['EUR', 'xau']);
    $service->symbol('EUR');
    $service->decimals('XAU');
    View::newInstance()->_exportVariableToView('item', ['fk_c_currency_code' => 'EUR']);
    osc_format_price(1500000);
});
pin('rows, symbol, decimals and a price read no table', 0, $n);
pin('the rows are found', ['EUR', 'XAU'], array_keys($service->findMany(['eur', 'XAU', 'ZZZ'])));
pin('with their symbol', '€', $service->symbol('EUR'));

harness_section('used by');
foreach (['USD', 'USD', 'INR'] as $i => $code) {
    $id = seed_item($admin, $cat, $sue, 'Item ' . $i, 5.0);
    $admin->query("UPDATE {$p}t_item SET fk_c_currency_code = '$code' WHERE pk_i_id = $id");
}
$usage = $service->usage();
ksort($usage);
pin('listings per currency; none reads 0', ['EUR' => 1, 'INR' => 1, 'USD' => 2, 'XAU' => 0], $usage);

harness_section('money warnings');
$gaps   = static fn (): array => CurrencyService::make()->moneyGaps();
$online = new OfferedGateway(['INR']);
PaymentGatewayRegistry::getInstance()->register($online);
$mode('classifieds');
$set(['billing_enabled' => '0']);
pin('classifieds, billing off: none', ['unpaid' => null, 'manual' => false, 'outside' => []], $gaps());
$set(['billing_enabled' => '1']);
pin('classifieds, fees in USD, no method takes it, nothing by hand', ['unpaid' => 'USD', 'manual' => false, 'outside' => []], $gaps());
$set(['billing_offline_enabled' => '1', 'billing_offline_instructions' => 'Pay to account 1.']);
pin('with bank transfer on', ['unpaid' => 'USD', 'manual' => true, 'outside' => []], $gaps());
$set(['billing_currency' => 'INR']);
pin('fees in INR, which a method takes: none, and no product count outside a shop', ['unpaid' => null, 'manual' => false, 'outside' => []], $gaps());
$mode('shop');
pin('shop in USD: no method, and the products outside it', ['unpaid' => 'USD', 'manual' => true, 'outside' => ['EUR' => 1, 'INR' => 1]], $gaps());
$set(['billing_offline_enabled' => '0']);
pin('nothing by hand either', ['USD', false], [$gaps()['unpaid'], $gaps()['manual']]);
$set(['currency' => 'INR']);
$admin->query("UPDATE {$p}t_item SET fk_c_currency_code = 'INR' WHERE fk_c_currency_code <> 'INR'");
pin('shop in INR, which a method takes, every product in it: none', ['unpaid' => null, 'manual' => false, 'outside' => []], $gaps());
$online->configured = false;
$admin->query("UPDATE {$p}t_item SET fk_c_currency_code = 'USD' WHERE pk_i_id IN ($euro, $id)");
pin('no method set up, and two products in USD', ['unpaid' => 'INR', 'manual' => false, 'outside' => ['USD' => 2]], $gaps());

harness_section('migration 0099');
$mig = require ABS_PATH . 'oc-includes/osclass/installer/migrations/0099_currencies_offered.php';
$admin->query("UPDATE {$p}t_currency SET b_enabled = 0 WHERE pk_c_code IN ('EUR', 'XAU')");
$off = static fn (): int => (int) $admin->query("SELECT COUNT(*) FROM {$p}t_currency WHERE b_enabled = 0")->fetch_row()[0];
pin('two rows start off', 2, $off());
scratchdb_forget_cache();
pin('a switched-off row is not offered before it', false, $service->isOffered('EUR'));
$fees = static fn (): ?string => ($admin->query("SELECT s_value FROM {$p}t_preference WHERE s_section = 'osclass' AND s_name = 'billing_currency'")->fetch_row() ?? [null])[0];
$set(['billing_currency' => ' ']);
$mig->up(Connection::getInstance());
pin('every row is on after it', 0, $off());
pin('and the cached table sees it in the same request', true, $service->isOffered('EUR'));
pin('an empty fees currency is stored as the USD it read as', 'USD', $fees());
$set(['billing_currency' => 'EUR']);
$mig->up(Connection::getInstance());
pin('a stored fees currency is kept', 'EUR', $fees());
$admin->query("DELETE FROM {$p}t_preference WHERE s_section = 'osclass' AND s_name = 'billing_currency'");
$mig->up(Connection::getInstance());
pin('a missing fees currency is stored as USD', 'USD', $fees());
$before = $admin->query("SELECT pk_c_code, s_name, s_description, b_enabled, i_decimals FROM {$p}t_currency ORDER BY pk_c_code")->fetch_all();
$mig->up(Connection::getInstance());
pin('a second run changes nothing', $before, $admin->query("SELECT pk_c_code, s_name, s_description, b_enabled, i_decimals FROM {$p}t_currency ORDER BY pk_c_code")->fetch_all());

exit(harness_result());
