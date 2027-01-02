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
 * A seller cancels their own pending listing-fee or credits order from the order list: the list
 * shows a Cancel form with a CSRF token, the listing stays held, and nobody cancels a paid order
 * or someone else's. A post with no token changes nothing.
 * Usage: php tests/unit/billing/billing-order-cancel.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/mail-recorder.php';

use mindstellar\billing\Billing;
use mindstellar\billing\Order;
use mindstellar\billing\OrderStore;

$admin = api_admin_boot('osc_billing_order_cancel');
test_record_mail();
$p     = DB_TABLE_PREFIX;

seed_locale($admin);
seed_currency($admin);
$cat = seed_category($admin, 'Cars', null, 'en_US', 1, 30);
foreach (array('enabled_users' => '1', 'language' => 'en_US', 'currency' => 'USD', 'billing_currency' => 'USD') as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
osc_set_preference(Billing::PREF_ENABLED, '1', Billing::PREF_GROUP, 'BOOLEAN');
scratchdb_forget_cache();
osc_reset_preferences();

/** POST a cancel for $orderId as $userId, with a good CSRF token unless $token is false. */
function cancel_post(int $userId, int $orderId, bool $token = true): array
{
    test_sign_in_user(User::getInstance()->findByPrimaryKey($userId));
    $_GET  = array('page' => 'billing', 'action' => 'cancel');
    $_POST = array('id' => (string) $orderId) + ($token ? test_csrf_fields() : array());
    $_SERVER['REQUEST_METHOD'] = 'POST';
    Params::init();

    return test_request(static function (): void {
        $page = new class () extends CWebBilling {
            use StopsAtRedirect;
        };
        $page->doModel();
    }, 'pubMessages');
}

$render = static function (array $orders): string {
    ob_start();
    require ABS_PATH . 'oc-includes/osclass/gui/billing/parts/order-list.php';

    return (string) ob_get_clean();
};

$sam  = seed_user($admin, 'sam', 'sam@example.test');
$kim  = seed_user($admin, 'kim', 'kim@example.test');
$held = seed_item($admin, $cat, $sam, 'Held car');
$admin->query("UPDATE {$p}t_item SET b_enabled = 0, b_active = 0, dt_first_pub_date = NULL, dt_expiration = DATE_ADD(NOW(), INTERVAL 7 DAY) WHERE pk_i_id = {$held}");

$fee = OrderStore::create($sam, 'offline', 5_000_000, 'USD', 0, array('_kind' => Order::KIND_LISTING, '_item' => $held, '_label' => 'Listing: Held car'));
OrderStore::linkListing($held, $fee->getId(), time() + 86400);
$credits = OrderStore::create($sam, 'offline', 2_000_000, 'USD', 10, array());
$paid    = OrderStore::create($sam, 'offline', 2_000_000, 'USD', 10, array());
OrderStore::settle($paid->getId(), Order::STATUS_PAID, 'ref-1');
$paid = OrderStore::find($paid->getId());
$card = OrderStore::create($sam, 'fake', 2_000_000, 'USD', 10, array());
$status = static fn (int $id): string => OrderStore::find($id)->getStatus();

harness_section('the order list');
$html = $render(array($fee, $credits, $paid, $card));
check('a pending listing fee and credits order each get a Cancel form', substr_count($html, 'name="action" value="cancel"') === 2
    && str_contains($html, 'value="' . $fee->getId() . '"') && str_contains($html, 'value="' . $credits->getId() . '"'));
check('the form carries a CSRF token', str_contains($html, "name='CSRFToken'"));
check('a paid order has none', !str_contains($html, 'name="id" value="' . $paid->getId() . '"'));
check('a pending card order has none', !str_contains($html, 'name="id" value="' . $card->getId() . '"'));

harness_section('someone else');
$r = cancel_post($kim, $fee->getId());
pin('kim cannot cancel sam\'s order', array(osc_billing_orders_url(), Order::STATUS_PENDING), array($r['redirect'], $status($fee->getId())));
check('and is told so', str_starts_with($r['messages'][0] ?? '', 'error:'));

harness_section('the seller');
$r = cancel_post($sam, $fee->getId());
pin('sam cancels the listing fee and goes back to the orders', array(osc_billing_orders_url(), Order::STATUS_CANCELLED), array($r['redirect'], $status($fee->getId())));
check('with a word that it worked', str_starts_with($r['messages'][0] ?? '', 'ok:'));
pin('the listing stays held', 'held', OrderStore::listingState($held));
$r = cancel_post($sam, $credits->getId());
pin('and the credits order', Order::STATUS_CANCELLED, $status($credits->getId()));
$r = cancel_post($sam, $credits->getId());
pin('twice changes nothing', array(Order::STATUS_CANCELLED, true), array($status($credits->getId()), str_starts_with($r['messages'][0] ?? '', 'warning:')));
$r = cancel_post($sam, $paid->getId());
pin('a paid order stays paid', Order::STATUS_PAID, $status($paid->getId()));
$r = cancel_post($sam, 999999);
pin('an unknown order goes back to the list', osc_billing_orders_url(), $r['redirect']);
$r = cancel_post($sam, $card->getId());
pin('a pending card order stays open, as its payment page may still take the money', array(Order::STATUS_PENDING, true), array($status($card->getId()), str_starts_with($r['messages'][0] ?? '', 'warning:')));

harness_section('shop mode and shopper accounts');
osc_set_preference('site_mode', \mindstellar\site\SiteMode::SHOP);
scratchdb_forget_cache();
osc_reset_preferences();
$shopOrder = OrderStore::create($sam, 'offline', 2_000_000, 'USD', 10, array());
$r = cancel_post($sam, $shopOrder->getId());
pin('in shop mode the cancel runs instead of a 404', array(true, osc_billing_orders_url(), Order::STATUS_CANCELLED), array(osc_is_shop_mode(), $r['redirect'], $status($shopOrder->getId())));
pin('a shopper keeps the billing cancel page', array(true, false), array(in_array('cancel', OSC_SHOPPER_PAGES['billing']['keep'], true), osc_shopper_page_hidden('billing', 'cancel')));
pin('a shopper keeps the alerts page, for followed products, but not the listings page', array(false, true), array(osc_shopper_page_hidden('user', 'alerts'), osc_shopper_page_hidden('user', 'items')));

harness_section('no CSRF token');
$open = OrderStore::create($sam, 'offline', 2_000_000, 'USD', 10, array());
$r    = cancel_post($sam, $open->getId(), false);
pin('a post without a token stops before the cancel', array(array('error:Probable invalid request.'), Order::STATUS_PENDING), array($r['messages'], $status($open->getId())));

$_SERVER['REQUEST_METHOD'] = 'GET';
exit(harness_result());
