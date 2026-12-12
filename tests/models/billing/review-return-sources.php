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
 * A return request raises the "returns to answer" count, and accepting, refusing or the buyer
 * withdrawing it lowers it. No one-off admin notice is raised for it.
 *
 * Usage:  php tests/models/billing/review-return-sources.php       (standalone, own scratch database)
 *         php tests/run-models.php review-return-sources     (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/mail-recorder.php';

use mindstellar\admin\AdminNoticeStore;
use mindstellar\admin\review\ReviewQueue;
use mindstellar\billing\Billing;
use mindstellar\billing\Order;
use mindstellar\billing\OrderLineStore;
use mindstellar\billing\OrderStore;
use mindstellar\billing\Receipts;
use mindstellar\billing\ReturnPolicy;
use mindstellar\billing\Returns;
use mindstellar\billing\Shipments;

if (api_admin_isolated(__FILE__)) {
    return;
}

$admin = api_admin_boot('osc_models_review_returns');
scratchdb_pin_site_mode($admin, 'shop');
seed_locale($admin);
seed_currency($admin);
$sue = seed_user($admin, 'sue', 'sue@example.test');
foreach (['language' => 'en_US', 'currency' => 'USD', 'billing_currency' => 'USD', 'billing_receipt_email' => '0', ReturnPolicy::DAYS_PREF => '14'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
test_record_mail();
Receipts::$mailer = static fn (array $params): bool => true;

$m     = static fn (float $units): int => (int) round($units * 1_000_000);
$order = static function () use ($sue, $m): Order {
    $o = OrderStore::create($sue, 'offline', $m(35), 'USD', 0, ['_kind' => Order::KIND_GOODS, '_label' => 'Tee', '_buyer' => ['email' => 'buyer@example.test', 'name' => 'Buyer']]);
    OrderLineStore::add($o->getId(), [['kind' => 'item', 'item_id' => 1, 'title' => 'Tee', 'qty' => 3, 'unit' => $m(10), 'amount' => $m(30)]]);
    Billing::markPaid($o, 'ref-' . $o->getId());
    Shipments::add($o->getId(), null, 'Post', 'T1', '');

    return OrderStore::find($o->getId());
};
$fresh   = static fn (Order $o): Order => OrderStore::find($o->getId());
$request = static function (Order $o): void {
    seed_return($o, [OrderLineStore::itemLines($o->getId())[0]['id'] => 1], 'changed_mind', '');
};
$count   = static fn (): int => ReviewQueue::getInstance()->counts()['order.return'];
$notices = static function (): array {
    $store = new AdminNoticeStore();
    $store->load();

    return array_keys($store->oneOffs());
};

harness_section('a request');
pin('nothing to answer at first', 0, $count());
$a = $order();
$request($a);
pin('a return request counts on the next read', 1, $count());
pin('and raises no one-off notice', [], array_values(array_filter($notices(), static fn (string $id): bool => str_starts_with($id, 'order_return:'))));
$b = $order();
$request($b);
pin('a second one counts', 2, $count());

harness_section('answering');
Returns::accept($fresh($a), 1, 7);
pin('accepting lowers the count', 1, $count());
Returns::refuse($fresh($b), 1, 'Sold as seconds.', 7);
pin('refusing lowers it', 0, $count());
$c = $order();
$request($c);
pin('a third counts', 1, $count());
Returns::withdraw($fresh($c), 1);
pin('the buyer withdrawing lowers it', 0, $count());

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
