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
 * keeps all of it, and switching back brings it back.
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

$admin = api_admin_boot('osc_billing_shop_credits');

seed_locale($admin);
seed_currency($admin);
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
check('the receipt links the wallet', $wallet() !== '');
pin('a seller can pay at post, feature and bump', array('pay at post' => true, 'feature' => true, 'bump' => true, 'over limit' => ListingCheckout::POST_HOLD), $selling());
check('a seller at the limit is offered a slot', $slotPrompt() !== '');

harness_section('shop');
$mode('shop');
check('credits are off', !osc_billing_credits_enabled() && !osc_billing_can_buy());
pin('buy, wallet, checkout, upgrades and the pay step are 404', array_fill(0, 6, '404'), array_map('shop_credits_open', array('buy', '', 'checkout', 'upgrade', 'account_upgrade', 'publish')));
pin('the order list still draws', 'view:user-billing-orders.php', shop_credits_open('orders'));
pin('the address book page draws', 'view:user-addresses.php', shop_credits_open('addresses', 'user'));
check('and the account menu links it', in_array('opt_addresses', $menu(), true));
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
