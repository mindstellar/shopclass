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
 * The currency that applies to fees: the site currency in a shop, the stored fees currency on a
 * classifieds site. A shop order, a fee order and an older order keep their own currency and amount.
 * Usage: php tests/models/billing/currency-applies.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/seeds.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\billing\CallbackResult;
use mindstellar\billing\CheckoutIntent;
use mindstellar\billing\GoodsCheckout;
use mindstellar\billing\ListingCheckout;
use mindstellar\billing\Order;
use mindstellar\billing\OrderStore;
use mindstellar\billing\PackageStore;
use mindstellar\billing\PaymentGateway;
use mindstellar\billing\PaymentGatewayRegistry;
use mindstellar\currency\CurrencyService;
use mindstellar\exception\InvalidException;
use mindstellar\listing\VariantStore;

/** A gateway that takes the listed codes, or only the billing currency when none are listed. */
final class AppliesGateway implements PaymentGateway
{
    /** @param string[] $codes */
    public function __construct(private string $id, private array $codes = [])
    {
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getName(): string
    {
        return ucfirst($this->id);
    }

    public function getSupportedCurrencies(): array
    {
        return $this->codes === [] ? [osc_billing_currency()] : $this->codes;
    }

    public function isConfigured(): bool
    {
        return true;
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

$admin = api_admin_boot('osc_models_currency_applies');
$p     = DB_TABLE_PREFIX;
$m     = static fn (float $units): int => (int) round($units * 1000000);

$locale = seed_locale($admin);
foreach (['USD' => 'US Dollar', 'INR' => 'Indian Rupee', 'EUR' => 'Euro'] as $code => $name) {
    seed_currency($admin, $code, $name);
}
seed_country($admin, 'US', 'United States');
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
$stored = static fn (): string => (string) $admin->query("SELECT s_value FROM {$p}t_preference WHERE s_section = 'osclass' AND s_name = 'billing_currency'")->fetch_row()[0];
$set(['language' => 'en_US', 'currency' => 'INR', 'billing_currency' => 'USD', 'enabled_users' => '1', 'billing_enabled' => '1', 'billing_shipping_flat' => (string) $m(49)]);

harness_section('the currency that applies');
$mode('shop');
pin('a shop charges in the site currency, whatever is stored', ['INR', 'INR'], [osc_billing_currency(), CurrencyService::feesCode()]);
pin('the stored fees currency is not rewritten', ['USD', 'USD'], [$stored(), osc_get_preference('billing_currency')]);
$mode('classifieds');
pin('back on classifieds the stored fees currency applies again', 'USD', osc_billing_currency());
$set(['billing_currency' => '']);
pin('an empty fees currency is the site currency', 'INR', osc_billing_currency());
$set(['billing_currency' => 'eur']);
pin('a stored code reads in capitals', 'EUR', osc_billing_currency());
$set(['billing_currency' => 'USD']);

harness_section('an order placed earlier keeps its currency');
$buyer   = seed_user($admin, 'tom', 'tom@example.test');
$earlier = seed_order($buyer, [['kind' => 'item', 'title' => 'Old tee', 'qty' => 1, 'unit' => $m(20), 'amount' => $m(20)]], ['currency' => 'USD', 'gateway' => 'billing']);
$mode('shop');
$kept = OrderStore::find($earlier->getId());
pin('after the switch it is still USD for the same amount', ['USD', $m(20)], [$kept->getCurrency(), $kept->getAmount()]);

harness_section('a shop cart in the site currency');
$billingOnly = new AppliesGateway('billing');
PaymentGatewayRegistry::getInstance()->register($billingOnly);
$cat   = seed_category($admin, 'Tees', seed_category($admin, 'Goods', null, $locale), $locale);
$sue   = seed_user($admin, 'sue', 'sue@example.test');
$tee   = seed_item($admin, $cat, $sue, 'Tee', 500.0);
$admin->query("UPDATE {$p}t_item SET fk_c_currency_code = 'INR' WHERE pk_i_id = $tee");
$teeV  = VariantStore::saveDefault($tee, []);
$quote = (new \mindstellar\billing\CartPricer())->quote([['variant' => $teeV, 'qty' => 2]]);
pin('the cart is in INR at the listing price', ['INR', $m(1000 + 49)], [$quote->currency(), $quote->total()]);
pin('a gateway with an empty list takes the shop currency', ['billing'], array_keys(array_intersect_key(GoodsCheckout::gateways($quote), ['billing' => true])));
$address = ['name' => 'Tom', 'phone' => '5550100', 'line1' => '1 Main St', 'line2' => '', 'city' => 'Austin', 'state' => 'TX', 'postcode' => '73301', 'country' => 'US'];
try {
    $placed = (new GoodsCheckout())->place($buyer, [['variant' => $teeV, 'qty' => 2]], $address, 'standard', 'billing');
    $order  = OrderStore::find($placed['order']->getId());
    $result = [$order->getCurrency(), $order->getAmount(), $order->getGateway()];
} catch (InvalidException $e) {
    $result = array_map(static fn (array $x): string => $x['pointer'] . ' ' . $x['code'], $e->errors());
}
pin('the order is placed through it in INR for the cart total', ['INR', $m(1049), 'billing'], $result);
$mode('classifieds');
pin('a classifieds site with USD fees does not offer it for INR', [], array_keys(array_intersect_key(GoodsCheckout::gateways($quote), ['billing' => true])));

harness_section('a fee order takes the package currency');
$set(['billing_currency' => '', 'billing_slot_enabled' => '1', 'billing_free_live_listings' => '1', 'billing_slot_credits' => '3', 'billing_slot_quantity' => '1', 'moderate_items' => '-1']);
osc_register_billing_slot();
PaymentGatewayRegistry::getInstance()->register(new AppliesGateway('euro', ['EUR']));
$cars = seed_category($admin, 'Cars', null, $locale, 1, 30);
$sam  = seed_user($admin, 'sam', 'sam@example.test');
seed_item($admin, $cars, $sam, 'Live car');
$held = seed_item($admin, $cars, $sam, 'Held car');
$admin->query("UPDATE {$p}t_item SET b_enabled = 0, b_active = 0, dt_first_pub_date = NULL, dt_expiration = DATE_ADD(NOW(), INTERVAL 7 DAY) WHERE pk_i_id = $held");
$pkg = PackageStore::create(['s_name' => 'Five', 'i_amount' => $m(12), 's_currency' => 'EUR', 'i_credits' => 5]);
pin('fees are in the site currency here', 'INR', osc_billing_currency());
$fee = OrderStore::find(ListingCheckout::startOrder($held, $sam, $pkg, 'euro')['order']->getId());
pin('the fee order is in the package currency and amount', ['EUR', $m(12), 5], [$fee->getCurrency(), $fee->getAmount(), $fee->getCredits()]);
pin('the earlier order is untouched', ['USD', $m(20)], [OrderStore::find($earlier->getId())->getCurrency(), OrderStore::find($earlier->getId())->getAmount()]);

exit(harness_result());
