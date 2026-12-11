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
 * The key that opens a guest order: what opens it and what never does, the access it gives, the
 * two helpers for gateways, the order and document URLs that carry it, and the account offer.
 * Usage: php tests/unit/billing/order-link.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

use mindstellar\billing\Document;
use mindstellar\billing\DocumentPage;
use mindstellar\billing\event\OrderReturnUrlResolving;
use mindstellar\billing\event\OrderUrlResolving;
use mindstellar\billing\Order;
use mindstellar\billing\OrderAccess;
use mindstellar\billing\OrderLink;
use mindstellar\billing\OrderStore;
use mindstellar\boot\CoreServices;
use mindstellar\security\SignedPayload;

$admin = api_admin_boot('osc_billing_order_link');
$p     = DB_TABLE_PREFIX;

seed_locale($admin);
seed_currency($admin);
foreach (['enabled_users' => '1', 'language' => 'en_US', 'currency' => 'USD', 'billing_enabled' => '1', 'billing_currency' => 'USD', 'rewriteEnabled' => '0'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();

$tom = seed_user($admin, 'tom', 'tom@example.test');
$ann = seed_user($admin, 'ann', 'ann@example.test');

$goods = static fn (int $userId, string $email = 'gail@example.test'): Order => OrderStore::create($userId, 'offline', 9_000_000, 'USD', 0, ['_kind' => Order::KIND_GOODS, '_label' => 'Tee', '_buyer' => ['email' => $email, 'name' => 'Gail', 'phone' => '']]);
$fresh = static fn (Order $o): Order => OrderStore::find($o->getId());
/** Sign in as $userId (0: signed out) and send `key` as a request parameter. */
$visit = static function (int $userId, string $key = ''): void {
    test_sign_in_user($userId > 0 ? User::getInstance()->findByPrimaryKey($userId) : null);
    $_GET     = $key === '' ? [] : ['key' => $key];
    $_REQUEST = $_GET;
    Params::init();
};

harness_section('what opens a guest order');
$order = $goods(0);
$other = $goods(0);
$key   = OrderLink::key($order);
check('a key is made for a guest order', $key !== '');
check('it opens its order', OrderLink::opens($order, $key));
check('another guest order\'s key does not', !OrderLink::opens($order, OrderLink::key($other)));
check('nor does its key open the other', !OrderLink::opens($other, $key));
$flip  = static fn (string $s, int $at): string => substr($s, 0, $at) . ($s[$at] === 'A' ? 'B' : 'A') . substr($s, $at + 1);
check('a key with one character changed in the payload does not', !OrderLink::opens($order, $flip($key, 3)));
check('nor one changed in the signature', !OrderLink::opens($order, $flip($key, strlen($key) - 2)));
$data = SignedPayload::unpack(OrderLink::PURPOSE, $key);
check('a key with the same data packed for another purpose does not', !OrderLink::opens($order, SignedPayload::pack('guest-account', ['o' => $data['o'], 'h' => $data['h']], OrderLink::TTL)));
check('a signed key whose hash shares all but its last character does not', !OrderLink::opens($order, SignedPayload::pack(OrderLink::PURPOSE, ['o' => $data['o'], 'h' => $flip($data['h'], 15)], OrderLink::TTL)));
check('nor one with no hash', !OrderLink::opens($order, SignedPayload::pack(OrderLink::PURPOSE, ['o' => $data['o']], OrderLink::TTL)));
check('nor one naming the order as text', !OrderLink::opens($order, SignedPayload::pack(OrderLink::PURPOSE, ['o' => (string) $data['o'], 'h' => $data['h']], OrderLink::TTL)));
check('an empty key does not', !OrderLink::opens($order, ''));
check('a key made 179 days ago still opens', OrderLink::opens($order, OrderLink::key($order, time() - 179 * 86400)));
check('a key made 181 days ago does not', !OrderLink::opens($order, OrderLink::key($order, time() - 181 * 86400)));
$setEmail = static fn (string $email): bool => OrderStore::withMeta($order->getId(), static fn (array $meta): array => ['_buyer' => ['email' => $email] + $meta['_buyer']] + $meta);
$setEmail('someone@example.test');
check('the order\'s e-mail changed: the old key does not', !OrderLink::opens($fresh($order), $key));
$setEmail('gail@example.test');
check('changed back, it opens again', OrderLink::opens($fresh($order), $key));
$admin->query("UPDATE {$p}t_billing_order SET fk_i_user_id = {$tom} WHERE pk_i_id = {$order->getId()}");
check('the order joined an account: its key does not open it', !OrderLink::opens($fresh($order), $key));
pin('and no key is made for it', '', OrderLink::key($fresh($order)));
$admin->query("UPDATE {$p}t_billing_order SET fk_i_user_id = 0 WHERE pk_i_id = {$order->getId()}");
$mine = $goods($tom);
pin('no key is made for an account order', '', OrderLink::key($mine));
$credits = OrderStore::create(0, 'offline', 1_000_000, 'USD', 10, []);
pin('nor for a user-0 credits order', '', OrderLink::key($credits));

harness_section('the access a key gives');
$rule = static function (Order $o, int $userId, string $k): array {
    $a = OrderAccess::of($o, $userId, false, $k);

    return [$a->canView(), $a->canAct(), $a->byLink()];
};
pin('the key\'s holder sees and acts, by the link', [true, true, true], $rule($order, 0, $key));
pin('a signed-in user with the key too', [true, true, true], $rule($order, $ann, $key));
pin('nobody without it', [false, false, false], $rule($order, 0, ''));
pin('a signed-in user without it', [false, false, false], $rule($order, $ann, ''));
pin('with a bad key', [false, false, false], $rule($order, 0, $flip($key, 3)));
pin('the owner of an account order, not by the link', [true, true, false], $rule($mine, $tom, ''));
pin('another user with a key from a guest order gets nothing on an account order', [false, false, false], $rule($mine, $ann, $key));
pin('an admin sees, not by the link', [true, false, false], [OrderAccess::of($order, 0, true)->canView(), OrderAccess::of($order, 0, true)->canAct(), OrderAccess::of($order, 0, true)->byLink()]);
$keyOf = static function (string $url): string {
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

    return (string) ($q['key'] ?? '');
};

harness_section('osc_billing_can_view_order');
$visit($tom);
check('the owner, signed in', osc_billing_can_view_order($mine->getId()));
$visit(0, $key);
check('the holder of the key, signed out', osc_billing_can_view_order($order->getId()));
$visit(0);
check('not a signed-out visitor without the key', !osc_billing_can_view_order($order->getId()));
$visit($ann);
check('not another signed-in user without it', !osc_billing_can_view_order($order->getId()));
check('nor on another user\'s order', !osc_billing_can_view_order($mine->getId()));
$visit(0, $key);
check('nor for an unknown order, key or not', !osc_billing_can_view_order(PHP_INT_MAX) && !osc_billing_can_view_order(0));
check('a guest order\'s key does not open another guest order', !osc_billing_can_view_order($other->getId()));
$visit(0);

harness_section('osc_billing_order_key, for a visitor who brings the key');
$mailed  = $goods(0);
$mailKey = OrderLink::key($mailed, time() - 86400);
$visit(0, $mailKey);
pin('the visitor\'s own key is passed on, not a new one', $mailKey, osc_billing_order_key($mailed->getId()));
pin('the order URL carries it', $mailKey, $keyOf(osc_billing_order_url($mailed->getId())));
pin('so does the return URL', $mailKey, $keyOf(osc_billing_order_return_url($mailed->getId())));
$visit(0);
pin('none for an account order or an unknown one', ['', ''], [osc_billing_order_key($mine->getId()), osc_billing_order_key(PHP_INT_MAX)]);

harness_section('the helpers give no key for an id alone');
$unseen = $goods(0);
$visit(0);
pin('a signed-out visitor who names a guest order gets no key', '', osc_billing_order_key($unseen->getId()));
$noKey = osc_billing_order_url($unseen->getId());
pin('its URL is the guest page without one', osc_core_url('billing_guest_order', ['id' => $unseen->getId()]), $noKey);
pin('nor its return URL', osc_core_url('billing_guest_order', ['id' => $unseen->getId()]), osc_billing_order_return_url($unseen->getId()));
$visit($tom);
pin('nor a signed-in user', '', osc_billing_order_key($unseen->getId()));
$visit(0, $key);
pin('nor the holder of another guest order\'s key', '', osc_billing_order_key($unseen->getId()));
$visit(0);
OrderLink::grant($unseen);
check('once the request placed it, the key opens it', OrderLink::opens($unseen, osc_billing_order_key($unseen->getId())));
check('and the URL carries it', OrderLink::opens($unseen, (static function (string $url): string {
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

    return (string) ($q['key'] ?? '');
})(osc_billing_order_url($unseen->getId()))));

harness_section('the order URL');
$visit(0, $key);
$core = osc_core_url('billing_guest_order', ['id' => $order->getId()]);
$url  = osc_billing_order_url($order->getId());
check('a theme without guest-orders: core\'s guest page', str_starts_with($url, $core . '&key='));
check('with a key that opens the order', OrderLink::opens($order, $keyOf($url)));
$theme = osc_themes_path() . 'guesty/';
@mkdir($theme, 0777, true);
file_put_contents($theme . 'shopclass.json', json_encode(['order_url' => 'index.php?page=custom&route=order&id={id}']));
osc_set_preference('theme', 'guesty');
osc_reset_preferences();
$url = osc_billing_order_url($order->getId());
check('still core\'s page while the theme does not declare guest-orders, though it has a pattern', str_starts_with($url, $core . '&key='));
$seen = [];
$spy  = static function (OrderUrlResolving|OrderReturnUrlResolving $e) use (&$seen): void {
    $seen[] = $e::class;
};
CoreServices::dispatcher()->listen(OrderUrlResolving::class, $spy);
CoreServices::dispatcher()->listen(OrderReturnUrlResolving::class, $spy);
osc_billing_order_url($order->getId());
osc_billing_order_return_url($order->getId());
pin('and no theme listener is asked', [], $seen);
osc_add_theme_support('guest-orders');
$url = osc_billing_order_url($order->getId());
check('declared: the theme\'s pattern with the key', str_starts_with($url, 'http://localhost/index.php?page=custom&route=order&id=' . $order->getId() . '&key='));
check('the key opens the order', OrderLink::opens($order, $keyOf($url)));
pin('the theme\'s listener is asked', [OrderUrlResolving::class], $seen);
$return = osc_billing_order_return_url($order->getId());
check('the return URL is the theme\'s page with the key, after its listener', str_starts_with($return, 'http://localhost/index.php?page=custom&route=order&id=' . $order->getId() . '&key=') && OrderLink::opens($order, $keyOf($return)));
pin('which is asked too', [OrderUrlResolving::class, OrderReturnUrlResolving::class], $seen);
CoreServices::dispatcher()->listen(OrderUrlResolving::class, static function (OrderUrlResolving $e): void {
    $e->setUrl('https://shop.test/orders/' . $e->orderId() . '#top');
});
$url = osc_billing_order_url($order->getId());
check('the key goes in after the listener\'s change, before the fragment', str_starts_with($url, 'https://shop.test/orders/' . $order->getId() . '?key=') && str_ends_with($url, '#top') && OrderLink::opens($order, $keyOf(substr($url, 0, -4))));
pin('an account order\'s URL takes no key', '', $keyOf(osc_billing_order_url($mine->getId())));
check('and is the listener\'s URL as before', osc_billing_order_url($mine->getId()) === 'https://shop.test/orders/' . $mine->getId() . '#top');
pin('an account order\'s return URL is the orders list as before', osc_billing_orders_url(), osc_billing_order_return_url($mine->getId()));
osc_remove_theme_support('guest-orders');

harness_section('the document URL');
$doc  = static fn (Order $o): Document => new Document(77, Document::INVOICE, 'INV-1', date('Y-m-d H:i:s'), $o->getId(), 0, 'USD', []);
$durl = DocumentPage::url($doc($order));
check('a guest order\'s document: the guest document page with the order\'s key', str_starts_with($durl, osc_core_url('billing_guest_document', ['id' => 77]) . '&key=') && OrderLink::opens($order, $keyOf($durl)));
pin('on a page opened by the key it is the visitor\'s key', $key, $keyOf($durl));
$visit(0);
$unopened = $goods(0);
check('a guest order this request never opened, as in a mail: a new key that opens it', OrderLink::opens($unopened, $keyOf(DocumentPage::url($doc($unopened)))));
$visit(0, $key);
check('the same when the caller gives the order', OrderLink::opens($order, $keyOf(DocumentPage::url($doc($order), $order))));
pin('an account order\'s document: the page as before, no key', osc_core_url('billing_document', ['id' => 77]), DocumentPage::url($doc($mine)));
pin('an order given that is not the document\'s is not trusted', osc_core_url('billing_document', ['id' => 77]), DocumentPage::url($doc($mine), $order));

harness_section('the account offer');
foreach (['enabled_users' => '1', 'enabled_user_registration' => '1'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
$offer = static function (int $orderId): string {
    ob_start();
    osc_billing_guest_account_offer($orderId);

    return (string) ob_get_clean();
};
$offered = $goods(0, 'olive@example.test');
$offKey  = OrderLink::key($offered);
$visit(0, $offKey);
$form = $offer($offered->getId());
check('with the order\'s key the block is printed, its form carrying that key', str_contains($form, 'value="guest_account"') && str_contains($form, 'value="' . osc_esc_html($offKey) . '"'), $form);
$visit(0);
pin('no key: nothing', '', $offer($offered->getId()));
$visit(0, $flip($offKey, 3));
pin('a wrong key: nothing', '', $offer($offered->getId()));
$visit(0, OrderLink::key($other));
pin('another order\'s key: nothing', '', $offer($offered->getId()));
$visit($tom);
pin('an account order, its owner signed in: nothing', '', $offer($mine->getId()));
$visit(0, $offKey);
pin('an unknown order: nothing', '', $offer(PHP_INT_MAX));
Preference::getInstance()->set('enabled_user_registration', '0');
scratchdb_forget_cache();
osc_reset_preferences();
pin('sign-ups closed: nothing', '', $offer($offered->getId()));

exit(harness_result());
