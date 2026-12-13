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
 * A shop hides credits: the buy, wallet and pay-to-publish pages are 404 while the order pages
 * stay, the account menu has no credit links, and a receipt has no wallet link. Classifieds
 * keeps all of it for a seller, and switching back brings it back. A user with no listing and no
 * credits gets no credit links; Addresses is listed once the user has saved one.
 * Usage: php tests/unit/billing/billing-shop-credits.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/pay-gateway.php';

use mindstellar\billing\Billing;
use mindstellar\billing\ListingCheckout;
use mindstellar\billing\OrderStore;
use mindstellar\billing\PackageStore;
use mindstellar\billing\PaymentGatewayRegistry;
use mindstellar\billing\Receipts;
use mindstellar\billing\Wallet;
use mindstellar\user\AddressBook;

$admin = api_admin_boot('osc_billing_shop_credits');

seed_locale($admin);
seed_currency($admin);
seed_country($admin, 'US', 'United States');
foreach (array('enabled_users' => '1', 'language' => 'en_US', 'currency' => 'USD', 'billing_currency' => 'USD') as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
osc_set_preference(Billing::PREF_ENABLED, '1', Billing::PREF_GROUP, 'BOOLEAN');
scratchdb_forget_cache();
osc_reset_preferences();

/** Where a GET of $page ends for the signed-in user: '404', a redirect or 'view:<file>'. */
function shop_credits_open(string $action, string $page = 'billing'): string
{
    $_GET  = array('page' => $page, 'action' => $action);
    $_POST = array();
    $_SERVER['REQUEST_METHOD'] = 'GET';
    Params::init();
    $request = test_request(static fn () => ($page === 'user' ? new ShopCreditsUser() : new ShopCreditsBilling())->doModel(), 'pubMessages');

    return $request['redirect'] . $request['html'];
}

/** The real controller; the view is only named. */
final class ShopCreditsBilling extends CWebBilling
{
    use StopsAtRedirect;

    public function doView($file)
    {
        echo 'view:' . $file;
    }
}

/** The account controller, for the address book page. */
final class ShopCreditsUser extends CWebUser
{
    use StopsAtRedirect;

    public function doView($file)
    {
        echo 'view:' . basename((string) $file);
    }
}

PaymentGatewayRegistry::getInstance()->register(new TestPayGateway('scgw', 'Gateway'));
PackageStore::create(array('s_name' => 'Five pack', 'i_amount' => 2_000_000, 's_currency' => 'USD', 'i_credits' => 5));

$uid = seed_user($admin, 'amy', 'amy@example.test');
test_sign_in_user(User::getInstance()->findByPrimaryKey($uid));

$mode = static function (string $mode): void {
    osc_set_preference('site_mode', $mode);
    osc_reset_preferences();
};
$menu = static fn (): array => array_column(osc_apply_filter('user_menu_filter', array()), 'class');
$order  = OrderStore::create($uid, 'scgw', 2_000_000, 'USD', 5);
$wallet = static fn (): string => (string) Receipts::vars($order)['wallet'];
foreach (array('billing_slot_enabled' => '1', 'billing_premium_enabled' => '1', 'billing_bump_enabled' => '1', 'billing_free_live_listings' => '1') as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
$listing = Item::getInstance()->findByPrimaryKey(seed_item($admin, seed_category($admin, 'Mugs', null, 'en_US'), $uid, 'Mug', 9.0));
$selling = static fn (): array => array(
    'pay at post' => osc_billing_pay_at_post(),
    'feature'     => osc_item_can_be_featured($listing),
    'bump'        => osc_item_can_bump($listing),
    'over limit'  => ListingCheckout::postingRule($uid),
);
$slotPrompt = static function (): string {
    ob_start();
    require ABS_PATH . 'oc-includes/osclass/gui/billing/slot-prompt.php';

    return trim((string) ob_get_clean());
};

harness_section('classifieds');
$mode('classifieds');
check('credits are on', osc_billing_credits_enabled() && osc_billing_can_buy());
pin('the buy and wallet pages draw', array('view:user-billing-buy.php', 'view:user-billing-wallet.php'), array(shop_credits_open('buy'), shop_credits_open('')));
pin('the account menu links Credits and Buy credits, not Addresses', array('opt_billing_wallet', 'opt_billing_buy'), $menu());
pin('and the address book page is 404', '404', shop_credits_open('addresses', 'user'));
$bob = seed_user($admin, 'bob', 'bob@example.test');
test_sign_in_user(User::getInstance()->findByPrimaryKey($bob));
pin('a user with no listing and no credits gets no credit links', array(), $menu());
Wallet::credit($bob, 3, Wallet::REASON_GRANT);
pin('credits held with no listing give the credit links', array('opt_billing_wallet', 'opt_billing_buy'), $menu());
$cara = seed_user($admin, 'cara', 'cara@example.test');
seed_item($admin, (int) $listing['fk_i_category_id'], $cara, 'Cup', 4.0);
test_sign_in_user(User::getInstance()->findByPrimaryKey($cara));
pin('a listing with no credits gives them too', array(0, array('opt_billing_wallet', 'opt_billing_buy')), array(osc_user_credits(), $menu()));
test_sign_in_user(User::getInstance()->findByPrimaryKey($uid));
check('the receipt links the wallet', $wallet() !== '');
pin('a seller can pay at post, feature and bump', array('pay at post' => true, 'feature' => true, 'bump' => true, 'over limit' => ListingCheckout::POST_HOLD), $selling());
check('a seller at the limit is offered a slot', $slotPrompt() !== '');

harness_section('shop');
$mode('shop');
check('credits are off', !osc_billing_credits_enabled() && !osc_billing_can_buy());
pin('buy, wallet, checkout, upgrades and the pay step are 404', array_fill(0, 6, '404'), array_map('shop_credits_open', array('buy', '', 'checkout', 'upgrade', 'account_upgrade', 'publish')));
pin('the order list still draws', 'view:user-billing-orders.php', shop_credits_open('orders'));
pin('the address book page draws', 'view:user-addresses.php', shop_credits_open('addresses', 'user'));
check('the account menu has no Addresses before one is saved', !in_array('opt_addresses', $menu(), true));
(new AddressBook())->add($uid, array('name' => 'Amy', 'phone' => '5550100', 'line1' => '1 Main St', 'city' => 'Austin', 'state' => 'Texas', 'postcode' => '73301', 'country' => 'US'));
pin('and lists it in the Settings group once one is', array('account', 'pin'), array_values(array_intersect_key(
    array_column(osc_apply_filter('user_menu_filter', array()), null, 'class')['opt_addresses'] ?? array(),
    array('group' => 1, 'icon' => 1)
)));
pin('the account menu has no credit links', array(), array_values(array_intersect(array('opt_billing_wallet', 'opt_billing_buy'), $menu())));
pin('the receipt has no wallet link', '', $wallet());
pin('no paying at post, featuring, bumping or listing limit', array('pay at post' => false, 'feature' => false, 'bump' => false, 'over limit' => ListingCheckout::POST_PUBLISH), $selling());
pin('and no slot offer', '', $slotPrompt());

harness_section('shop, with an admin signed in');
test_sign_in_admin(api_admin_seed_admin($admin, 'boss'));
check('not a shopper', !osc_is_shopper());
pin('the buy page is still 404', '404', shop_credits_open('buy'));
pin('and the menu has no credit links', array(), array_values(array_intersect(array('opt_billing_wallet', 'opt_billing_buy'), $menu())));

harness_section('back to classifieds');
$mode('classifieds');
pin('the buy page draws again', 'view:user-billing-buy.php', shop_credits_open('buy'));
pin('and the menu links come back', array('opt_billing_wallet', 'opt_billing_buy'), $menu());

exit(harness_result());
