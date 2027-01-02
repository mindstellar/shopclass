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
 * Every mail of a guest order links pages the guest can open: the order page or a document page,
 * each with a key that opens that order. An account order's mails keep their old links, with no key.
 * Usage: php tests/unit/billing/guest-order-mails.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/mail-recorder.php';
require_once __DIR__ . '/../../lib/pay-gateway.php';

use mindstellar\billing\Billing;
use mindstellar\billing\DocumentStore;
use mindstellar\billing\Order;
use mindstellar\billing\OrderLineStore;
use mindstellar\billing\OrderLink;
use mindstellar\billing\OrderStock;
use mindstellar\billing\OrderStore;
use mindstellar\billing\PaymentGatewayRegistry;
use mindstellar\billing\Receipts;
use mindstellar\billing\Shipments;
use mindstellar\listing\VariantStore;

$admin = api_admin_boot('osc_billing_guest_order_mails');
$p     = DB_TABLE_PREFIX;

$locale = seed_locale($admin);
seed_currency($admin);
seed_country($admin, 'US', 'United States');
$cat = seed_category($admin, 'Goods', null, $locale);
$sue = seed_user($admin, 'sue', 'sue@example.test');
$tom = seed_user($admin, 'tom', 'tom@example.test');
foreach (['enabled_users' => '1', 'language' => 'en_US', 'currency' => 'USD', 'billing_enabled' => '1', 'billing_currency' => 'USD', 'contactEmail' => 'owner@shop.test', 'billing_offline_enabled' => '1', 'billing_receipt_email' => '1', 'rewriteEnabled' => '0'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
test_record_mail();
PaymentGatewayRegistry::getInstance()->register(new TestPayGateway());

$m     = static fn (float $units): int => (int) round($units * 1_000_000);
$tee   = seed_item($admin, $cat, $sue, 'Tee', 10.0);
$vTee  = VariantStore::saveDefault($tee, ['i_stock' => 50]);
$fresh = static fn (Order $o): Order => OrderStore::find($o->getId());
$make  = static function (int $userId, string $gateway) use ($m, $tee, $vTee): Order {
    $email = $userId > 0 ? 'tom@example.test' : 'gail@example.test';
    $o     = OrderStore::create($userId, $gateway, $m(35), 'USD', 0, [
        '_kind'     => Order::KIND_GOODS,
        '_label'    => 'Tee × 3',
        '_shipping' => ['method' => 'standard', 'label' => 'Standard delivery'],
        '_address'  => ['name' => 'Gail', 'phone' => '5550100', 'line1' => '1 Main St', 'line2' => '', 'city' => 'Austin', 'state' => 'TX', 'postcode' => '73301', 'country' => 'US'],
        '_buyer'    => ['email' => $email, 'name' => 'Gail', 'phone' => '5550100'],
    ]);
    OrderLineStore::add($o->getId(), [
        ['kind' => 'item', 'item_id' => $tee, 'variant_id' => $vTee, 'title' => 'Tee', 'qty' => 3, 'unit' => $m(10), 'amount' => $m(30)],
        ['kind' => 'shipping', 'title' => 'Standard delivery', 'qty' => 1, 'unit' => $m(5), 'amount' => $m(5)],
    ]);
    OrderStock::take($o->getId());

    return OrderStore::find($o->getId());
};
/** The buyer's mails since the last call; the shop owner's copies are left out. */
$mails = static function (): array {
    $out = array_values(array_filter(TestMailer::$sent, static fn (array $s): bool => $s['to'] !== 'owner@shop.test'));
    TestMailer::$sent = [];

    return $out;
};
/** Each billing page link in a mail as [action, id, key]. */
$links = static function (array $mail): array {
    preg_match_all('~href="(http://localhost/[^"]*)"~', $mail['body'], $found);
    $out = [];
    foreach ($found[1] as $href) {
        parse_str((string) parse_url(html_entity_decode($href), PHP_URL_QUERY), $q);
        if (($q['page'] ?? '') !== 'billing') {
            continue;
        }
        $out[] = [(string) ($q['action'] ?? ''), (int) ($q['id'] ?? 0), (string) ($q['key'] ?? '')];
    }

    return $out;
};
/** Whether every link in the mails opens for a guest: the order page or one of the order's documents, by a key that opens the order. */
$opens = static function (array $sent, Order $order) use ($links): bool {
    if ($sent === []) {
        return false;
    }
    $docs = array_map(static fn ($d): int => $d->id, DocumentStore::forOrder($order->getId()));
    foreach ($sent as $mail) {
        $all = $links($mail);
        if ($all === [] || $mail['to'] !== 'gail@example.test') {
            return false;
        }
        foreach ($all as [$action, $id, $key]) {
            $mine = ($action === 'guest_order' && $id === $order->getId()) || ($action === 'guest_document' && in_array($id, $docs, true));
            if (!$mine || !OrderLink::opens($order, $key)) {
                return false;
            }
        }
    }

    return true;
};
/** Whether no link in the mails carries a key or points at a guest page. */
$plain = static function (array $sent) use ($links): bool {
    foreach ($sent as $mail) {
        foreach ($links($mail) as [$action, , $key]) {
            if ($key !== '' || str_starts_with($action, 'guest_')) {
                return false;
            }
        }
    }

    return $sent !== [];
};
$lineOf = static fn (Order $o): int => (int) OrderLineStore::itemLines($o->getId())[0]['id'];

foreach (['guest' => 0, 'account' => $tom] as $who => $userId) {
    $guest = $userId === 0;
    $says  = $guest ? 'links the guest order with its key' : 'keeps its links, with no key';
    $check = static fn (string $label, array $sent, Order $o) => check($label . ' ' . $says, $guest ? $opens($sent, $fresh($o)) : $plain($sent));

    harness_section('a card order of a ' . $who . ', from placed to refunded');
    $order = $make($userId, 'fake');
    Receipts::notify(Receipts::MAIL_PLACED, $order->getId());
    $check('the placed mail', $mails(), $order);
    Billing::markPaid($order, 'ext-' . $who);
    $paid = $mails();
    $check('the paid mail (receipt and invoice)', $paid, $order);
    if ($guest) {
        check('which names the invoice', str_contains($paid[0]['body'] ?? '', DocumentStore::invoiceOf($order->getId())->number));
    } else {
        check('which still links the receipt page', in_array('receipt', array_column($links($paid[0] ?? ['body' => '']), 0), true));
    }
    Shipments::add($order->getId(), [$lineOf($order) => 1], 'DHL', 'P1', '');
    $check('the part shipped mail', $mails(), $order);
    Shipments::add($order->getId(), null, 'DHL', 'P2', '');
    $check('the shipped mail', $mails(), $order);
    Billing::deliver($fresh($order));
    $check('the delivered mail', $mails(), $order);
    Billing::refundPart($fresh($order), 0, [$lineOf($order) => 1], 'Too small', true, false);
    $check('the part refunded mail', $mails(), $order);
    Billing::refund($fresh($order));
    $check('the refunded mail', $mails(), $order);
    $invoice = DocumentStore::invoiceOf($order->getId());
    OrderStore::withMeta($order->getId(), static function (array $meta): array {
        unset($meta['_mail_' . Receipts::MAIL_INVOICE]);

        return $meta;
    });
    Receipts::sendLateInvoice($invoice->id);
    $check('the late invoice mail', $mails(), $order);

    harness_section('a bank transfer order of a ' . $who . ', cancelled');
    $bank = $make($userId, 'offline');
    Receipts::notify(Receipts::MAIL_PLACED, $bank->getId());
    $check('its placed mail', $mails(), $bank);
    OrderStore::cancel($bank->getId());
    $check('the cancelled mail', $mails(), $bank);
}

harness_section('the receipt of a guest order');
$order = $make(0, 'fake');
Billing::markPaid($order, 'ext-receipt');
$vars = Receipts::vars($fresh($order));
pin('its page link is the order page, as the receipt page needs a sign-in', $vars['order_url'], $vars['url']);
$mails();
$account = Receipts::vars($make($tom, 'fake'));
check('an account order\'s receipt link is the receipt page', $account['url'] === Receipts::url($account['number']) && $account['url'] !== $account['order_url']);

exit(harness_result());
