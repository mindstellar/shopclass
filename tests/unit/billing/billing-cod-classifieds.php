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
 * A site that switched from shop to classifieds still knows cash on delivery, so old orders
 * keep their method and can still be viewed, cancelled and shipped, but checkout and credit
 * purchases no longer offer it.
 * Usage: php tests/unit/billing/billing-cod-classifieds.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/admin-billing.php';

use mindstellar\billing\Order;
use mindstellar\billing\OrderStore;
use mindstellar\billing\PaymentGatewayRegistry;

$admin = admin_billing_site('osc_billing_cod_classifieds', 'shop', ['billing_cod_enabled' => '1', 'billing_offline_enabled' => '1', 'billing_offline_instructions' => 'Pay to account 123']);
$tom   = seed_user($admin, 'tom', 'tom@example.test');
$codOrder = static fn (): Order => OrderStore::create($tom, 'cod', 10000000, 'USD', 0, ['_kind' => Order::KIND_GOODS, '_label' => 'Tee']);
$toShip   = $codOrder();
$toCancel = $codOrder();

osc_set_preference('site_mode', 'classifieds');
$registry = PaymentGatewayRegistry::getInstance();
harness_section('classifieds mode');
pin('an old cash on delivery order still finds its gateway', true, $registry->get('cod') !== null);
pin('so it keeps its method name', true, $registry->get('cod')?->getName() !== null);
pin('checkout does not offer it', false, isset($registry->available('USD')['cod']));
pin('credit purchases do not offer it', false, isset(osc_billing_gateways()['cod']));
pin('bank transfer is still offered', true, isset(osc_billing_gateways()['offline']));

harness_section('an old cash on delivery order in classifieds mode');
pin('the order list names its method', 'Cash on delivery', osc_billing_gateway_name('cod'));
$page = drive('order', [], ['id' => $toShip->getId()]);
check('the order page names its method', str_contains($page['html'], 'Cash on delivery'), implode(' ', $page['messages']));
check('and does not call the plugin inactive', !str_contains($page['html'], 'is not active'));
$page = drive('order_ship', ['id' => $toShip->getId(), 'carrier' => 'DHL', 'tracking' => 'JD1']);
pin('it can still be shipped', ['shipped', true], [OrderStore::find($toShip->getId())->getStatus(), str_contains(implode(' ', $page['messages']), 'marked shipped')]);
$page = drive('order_cancel', ['id' => $toCancel->getId()]);
pin('it can still be cancelled', ['cancelled', true], [OrderStore::find($toCancel->getId())->getStatus(), str_contains(implode(' ', $page['messages']), 'is cancelled')]);

harness_section('shop mode');
osc_set_preference('site_mode', 'shop');
pin('checkout offers it again', true, isset($registry->available('USD')['cod']));
pin('a cart in another currency can pay by bank transfer or cash', [true, true], [isset($registry->available('INR')['offline']), isset($registry->available('INR')['cod'])]);
pin('credit purchases still pay in the billing currency only', ['USD'], $registry->get('offline')->getSupportedCurrencies());

exit(harness_result());
