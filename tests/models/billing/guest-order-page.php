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
 * Core's guest order page, its document page and its pay and cancel posts, through index.php over
 * HTTP: the key opens one guest order, every refusal is the same 404 page, the posts need the CSRF
 * token and the key, and every value the buyer typed is escaped.
 * Usage: php tests/models/billing/guest-order-page.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/seeds.php';

if (api_admin_isolated(__FILE__)) {
    return;
}
require_once __DIR__ . '/../../lib/mail-recorder.php';
require_once __DIR__ . '/../../lib/pay-gateway.php';
require_once __DIR__ . '/../../lib/site-server.php';

use mindstellar\billing\Billing;
use mindstellar\billing\Buyer;
use mindstellar\billing\DocumentStore;
use mindstellar\billing\GoodsCheckout;
use mindstellar\billing\Order;
use mindstellar\billing\OrderLineStore;
use mindstellar\billing\OrderLink;
use mindstellar\billing\OrderStore;
use mindstellar\billing\PaymentGatewayRegistry;
use mindstellar\billing\Receipts;
use mindstellar\database\Connection;
use mindstellar\listing\VariantStore;

$admin = api_admin_boot('osc_models_guest_order_page');
scratchdb_pin_site_mode($admin, 'shop');
$p = DB_TABLE_PREFIX;

$locale = seed_locale($admin, 'en_US', 'English (US)');
Connection::getInstance()->executeScript(scratchdb_install_sql());
$runner = \mindstellar\migration\MigrationRunner::forCore();
$runner->ensureLedger();
$runner->baseline();
seed_country($admin, 'US', 'United States');
$cat = seed_category($admin, 'Goods', null, $locale);
$sue = seed_user($admin, 'sue', 'sue@example.test');
foreach ([
    'osclass_installed'            => '1',
    'version'                      => OSCLASS_VERSION,
    'language'                     => 'en_US',
    'currency'                     => 'USD',
    'billing_enabled'              => '1',
    'billing_currency'             => 'USD',
    'contactEmail'                 => 'owner@shop.test',
    'billing_offline_enabled'      => '1',
    'billing_offline_instructions' => 'Pay to account 123',
    'billing_cod_enabled'          => '1',
    'billing_guest_checkout'       => '1',
    'rewriteEnabled'               => '0',
] as $k => $v) {
    osc_set_preference($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
test_record_mail();
PaymentGatewayRegistry::getInstance()->register(new TestPayGateway('card', 'Card'));

$dir = test_temp_dir('guest-page');
file_put_contents($dir . 'setup.php', '<?php
require_once ' . var_export(__DIR__ . '/../../lib/pay-gateway.php', true) . ';
\mindstellar\billing\PaymentGatewayRegistry::getInstance()->register(new TestPayGateway("card", "Card"));
');
$site = test_site_server($dir . 'setup.php');

$tee      = VariantStore::saveDefault(seed_item($admin, $cat, $sue, 'Tee', 10.0), ['i_stock' => 100]);
$address  = ['name' => 'Gail Guest', 'phone' => '5550100', 'line1' => '1 Main St', 'line2' => '', 'city' => 'Austin', 'state' => 'TX', 'postcode' => '73301', 'country' => 'US'];
$stock    = static fn (): int => (int) $admin->query("SELECT i_stock FROM {$p}t_item_variant WHERE pk_i_id = $tee")->fetch_row()[0];
$checkout = new GoodsCheckout();
$n        = 0;
/** A guest order placed as the checkout places it. */
$place = static function (string $gateway, array $over = [], string $note = '') use ($checkout, $tee, $address, $admin, $p, &$n): Order {
    $admin->query("DELETE FROM {$p}t_rate_counter");
    $n++;

    return $checkout->placeGuest(Buyer::guest('gail' . $n . '@example.com'), '198.51.100.' . $n, [['variant' => $tee, 'qty' => 1]], $over + $address, 'standard', $gateway, $note)['order'];
};
$fresh  = static fn (Order $o): Order => OrderStore::find($o->getId());
$open   = static fn (int $id, ?string $key, string $more = ''): array => $site('/index.php?page=billing&action=guest_order&id=' . $id . ($key === null ? '' : '&key=' . rawurlencode($key)) . $more);
$action = static fn (string $action, Order $o, ?string $key, array $csrf): array => $site('/index.php', ['page' => 'billing', 'action' => $action, 'id' => (string) $o->getId()] + ($key === null ? [] : ['key' => $key]) + $csrf);

harness_section('the page');
$cod  = $place('cod', [], 'Ring twice');
$key  = OrderLink::key($cod);
$page = $open($cod->getId(), $key);
pin('the key opens the order', 200, $page['status']);
check('with its number, e-mail, line, total and address', str_contains($page['body'], 'Order ' . Receipts::number($cod))
    && str_contains($page['body'], 'gail1@example.com') && str_contains($page['body'], '>Tee<')
    && str_contains($page['body'], '10.00 $') && str_contains($page['body'], '1 Main St') && str_contains($page['body'], 'Ring twice'));
pin('the three headers are sent', ['private, no-store', 'no-referrer', 'noindex'], [$page['headers']['cache-control'] ?? '', $page['headers']['referrer-policy'] ?? '', $page['headers']['x-robots-tag'] ?? '']);
pin('no thank-you line without placed=1', false, str_contains($page['body'], 'Thank you, your order is placed.'));
pin('placed=1 shows it', true, str_contains($open($cod->getId(), $key, '&placed=1')['body'], 'Thank you, your order is placed.'));
check('a cash on delivery order offers Cancel, not Pay now', str_contains($page['body'], '>Cancel order<') && !str_contains($page['body'], 'value="guest_pay"'));
pin('the first press only asks: no cancel post yet', [false, true], [str_contains($page['body'], 'value="guest_cancel"'), str_contains($page['body'], 'cancel=1#osc-cancel')]);
$asked = $open($cod->getId(), $key, '&cancel=1')['body'];
check('cancel=1 asks to confirm, with the post and a way back', str_contains($asked, 'value="guest_cancel"') && str_contains($asked, 'Yes, cancel the order') && str_contains($asked, 'Keep the order'));
check('and the page has no script', !str_contains($page['body'], '<script'));

harness_section('every refusal is the same 404 page');
$other = $place('cod');
$gone  = $open(PHP_INT_MAX, $key);
pin('a missing order is a 404', 404, $gone['status']);
check('that says the link no longer works', str_contains($gone['body'], 'This link no longer works'));
pin('it is not stored either', ['private, no-store', 'no-referrer', 'noindex'], [$gone['headers']['cache-control'] ?? '', $gone['headers']['referrer-policy'] ?? '', $gone['headers']['x-robots-tag'] ?? '']);
$mine = OrderStore::create($sue, 'cod', 1_000_000, 'USD', 0, ['_kind' => Order::KIND_GOODS, '_label' => 'Tee', '_buyer' => ['email' => 'sue@example.test', 'name' => 'Sue', 'phone' => '']]);
foreach ([
    'no key'                                => $open($cod->getId(), null),
    'an empty key'                          => $open($cod->getId(), ''),
    'a changed key'                         => $open($cod->getId(), substr($key, 0, -2) . (str_ends_with($key, 'xx') ? 'yy' : 'xx')),
    'another guest order\'s key'            => $open($cod->getId(), OrderLink::key($other)),
    'an account order, with a guest key'    => $open($mine->getId(), $key),
] as $what => $got) {
    pin($what . ': the same 404 page', [404, $gone['body']], [$got['status'], $got['body']]);
}
$claimed = $place('cod');
$old     = OrderLink::key($claimed);
$admin->query("UPDATE {$p}t_billing_order SET fk_i_user_id = $sue WHERE pk_i_id = {$claimed->getId()}");
pin('an order that joined an account: the same, with its old key', [404, $gone['body']], (static function () use ($open, $claimed, $old): array {
    $got = $open($claimed->getId(), $old);

    return [$got['status'], $got['body']];
})());

harness_section('the document page');
$paid = $place('cod');
Billing::markPaid($fresh($paid), 'cash-1');
$docs = DocumentStore::forOrder($paid->getId());
pin('the paid order has its invoice', 1, count($docs));
$doc     = $docs[0] ?? null;
$invoice = $site('/index.php?page=billing&action=guest_document&id=' . (int) $doc?->id . '&key=' . rawurlencode(OrderLink::key($fresh($paid))));
pin('it opens with the order\'s key, privately', [200, true, 'private, no-store'], [$invoice['status'], $doc !== null && str_contains($invoice['body'], $doc->number), $invoice['headers']['cache-control'] ?? '']);
$refused = $site('/index.php?page=billing&action=guest_document&id=' . (int) $doc?->id . '&key=' . rawurlencode($key));
pin('another guest order\'s key: the same 404 page', [404, $gone['body']], [$refused['status'], $refused['body']]);
$paidPage = $open($paid->getId(), OrderLink::key($fresh($paid)));
check('the order page links the invoice with the key', str_contains($paidPage['body'], 'action=guest_document&amp;id=' . (int) $doc?->id . '&amp;key='));
check('and offers no cancel for a paid order, even with cancel=1', !str_contains($paidPage['body'], '>Cancel order<')
    && !str_contains($open($paid->getId(), OrderLink::key($fresh($paid)), '&cancel=1')['body'], 'value="guest_cancel"'));

harness_section('cancel');
$before = $stock();
pin('without the CSRF token nothing changes', ['pending', $before], (static function () use ($action, $cod, $key, $fresh, $stock): array {
    $action('guest_cancel', $cod, $key, []);

    return [$fresh($cod)->getStatus(), $stock()];
})());
$noKey = $action('guest_cancel', $cod, null, test_csrf_fields());
pin('without the key: the 404 page, nothing changes', [404, 'pending'], [$noKey['status'], $fresh($cod)->getStatus()]);
pin('with a GET: the same', [404, 'pending'], [$site('/index.php?page=billing&action=guest_cancel&id=' . $cod->getId() . '&key=' . rawurlencode($key))['status'], $fresh($cod)->getStatus()]);
$done = $action('guest_cancel', $cod, $key, test_csrf_fields());
parse_str((string) parse_url($done['headers']['location'] ?? '', PHP_URL_QUERY), $back);
pin('with both it cancels and goes back to the order page', [302, 'cancelled', 'guest_order', true], [$done['status'], $fresh($cod)->getStatus(), $back['action'] ?? '', OrderLink::opens($fresh($cod), (string) ($back['key'] ?? ''))]);
pin('the stock comes back', $before + 1, $stock());
$history = $fresh($cod)->history();
pin('the history names the buyer', ['pending', 'cancelled', 'buyer'], (static function () use ($history): array {
    $last = end($history);

    return is_array($last) ? [$last['from'], $last['to'], $last['by']] : [];
})());
$action('guest_cancel', $paid, OrderLink::key($fresh($paid)), test_csrf_fields());
pin('a paid order is not cancelled', Order::STATUS_PAID, $fresh($paid)->getStatus());

harness_section('pay again');
$card    = OrderStore::create(0, 'card', 1_000_000, 'USD', 0, ['_kind' => Order::KIND_GOODS, '_label' => 'Tee', '_buyer' => ['email' => 'carl@example.com', 'name' => 'Carl', 'phone' => '']]);
OrderLineStore::add($card->getId(), [['kind' => 'item', 'item_id' => 1, 'variant_id' => $tee, 'title' => 'Tee', 'qty' => 1, 'unit' => 1_000_000, 'amount' => 1_000_000]]);
$cardKey = OrderLink::key($fresh($card));
check('a pending card order offers Pay now', str_contains($open($card->getId(), $cardKey)['body'], 'value="guest_pay"'));
pin('Pay now is pressed only with pay=1', [false, true], [
    str_contains($open($card->getId(), $cardKey)['body'], 'data-osc-autopay'),
    str_contains($open($card->getId(), $cardKey, '&placed=1&pay=1')['body'], 'data-osc-autopay'),
]);
pin('pay=1 presses nothing on an order with no Pay now', false, str_contains($open($cod->getId(), $key, '&pay=1')['body'], 'data-osc-autopay'));
$noCsrf = $action('guest_pay', $card, $cardKey, []);
pin('without the CSRF token it is not sent to pay', false, str_starts_with($noCsrf['headers']['location'] ?? '', 'https://pay.example.test/'));
pin('without the key: the 404 page', 404, $action('guest_pay', $card, null, test_csrf_fields())['status']);
$pay = $action('guest_pay', $card, $cardKey, test_csrf_fields());
pin('with both it goes to the gateway', [302, 'https://pay.example.test/' . $card->getId()], [$pay['status'], $pay['headers']['location'] ?? '']);

harness_section('what the buyer typed is escaped');
$typed  = $place('cod', ['name' => '<b>Bold</b> Gail', 'line1' => '<script>alert(1)</script>'], '<img src=x onerror=alert(2)>');
$marked = $open($typed->getId(), OrderLink::key($typed))['body'];
check('no markup the buyer typed reaches the page', !str_contains($marked, '<b>Bold</b>') && !str_contains($marked, '<script>alert(1)') && !str_contains($marked, '<img src=x'));
check('it shows as text', str_contains($marked, '&lt;b&gt;Bold&lt;/b&gt; Gail') && str_contains($marked, '&lt;script&gt;alert(1)&lt;/script&gt;') && str_contains($marked, '&lt;img src=x onerror=alert(2)&gt;'));

exit(harness_result());
