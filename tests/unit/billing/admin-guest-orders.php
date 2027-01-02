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
 * A guest order in the admin: the order page and the list say "Guest" with the escaped e-mail and
 * no wallet link, search finds it by number or the full e-mail only, and "E-mail the order link"
 * sends one mail with a link that opens the order. The post needs CSRF, is refused in demo and
 * is held to once a minute.
 * Usage: php tests/unit/billing/admin-guest-orders.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/admin-billing.php';

use mindstellar\billing\GuestOrders;
use mindstellar\billing\Order;
use mindstellar\billing\OrderLineStore;
use mindstellar\billing\OrderLink;
use mindstellar\billing\OrderStore;

$admin = admin_billing_site('osc_admin_guest_orders', 'shop', ['billing_guest_checkout' => '1', 'billing_offline_enabled' => '1', 'rewriteEnabled' => '0']);
$tom   = seed_user($admin, 'tom', 'tom@example.test');

$mail   = 'Gail+<i>x</i>@Example.test';
$make   = static function (int $userId, string $email, string $name = 'Gail') use ($tom): Order {
    $order = OrderStore::create($userId, 'offline', 9_000_000, 'USD', 0, [
        '_kind'  => Order::KIND_GOODS,
        '_label' => 'Tee',
        '_buyer' => ['email' => $email, 'name' => $name, 'phone' => ''],
    ]);
    OrderLineStore::add($order->getId(), [['kind' => 'item', 'item_id' => 1, 'variant_id' => 1, 'title' => 'Tee', 'qty' => 1, 'unit' => 9_000_000, 'amount' => 9_000_000]]);
    if ($userId === 0) {
        GuestOrders::remember($order);
    }

    return $order;
};
$guest   = $make(0, $mail);
$plain   = $make(0, 'gail@example.test', '<b>Gail</b>');
$account = $make($tom, 'tom@example.test', 'Tom');

harness_section('the order page');
$html = drive('order', [], ['id' => $guest->getId()])['html'];
check('says Guest', str_contains($html, '>Guest</') || str_contains($html, 'Guest <span'));
check('shows the e-mail escaped', str_contains($html, 'Gail+&lt;i&gt;x&lt;/i&gt;@Example.test') && !str_contains($html, '<i>x</i>@'));
check('no wallet link and no deleted-account line', !str_contains($html, 'action=wallet') && !str_contains($html, 'This account has been deleted'));
check('offers the link button', str_contains($html, 'value="order_link"') && str_contains($html, 'E-mail the order link'));
$html = drive('order', [], ['id' => $plain->getId()])['html'];
check('a typed name with markup is escaped', !str_contains($html, '<b>Gail</b>'));
$html = drive('order', [], ['id' => $account->getId()])['html'];
check('an account order keeps its user link and has no link button', str_contains($html, 'action=wallet') && !str_contains($html, 'value="order_link"') && !str_contains($html, '>Guest<'));

harness_section('the list');
$html = drive('')['html'];
check('lists the guest with the escaped e-mail', str_contains($html, 'Guest') && str_contains($html, 'Gail+&lt;i&gt;x&lt;/i&gt;@Example.test') && !str_contains($html, '<i>x</i>@'));
check('an account order still links its user', str_contains($html, 'page=users&amp;action=edit&amp;id=' . $tom));

harness_section('search');
$ids = static fn (string $q): array => array_map(static fn (Order $o): int => $o->getId(), OrderStore::search(['q' => $q], 50));
pin('the full e-mail finds the guest order, in any letter case', [[$plain->getId()], [$plain->getId()]], [$ids('gail@example.test'), $ids('GAIL@Example.test')]);
pin('the full e-mail with markup finds its own order', [[$guest->getId()]], [$ids($mail)]);
pin('half of the e-mail finds nothing', [[], []], [$ids('gail@exam'), $ids('gail')]);
pin('the number finds it', [$guest->getId()], $ids((string) $guest->getId()));
pin('the count agrees', 1, OrderStore::searchCount(['q' => 'gail@example.test']));

harness_section('to ship');
\mindstellar\billing\Billing::markPaid($plain, 'ext-1');
$byId  = [];
foreach (OrderStore::oldestToShip(5) as $row) {
    $byId[$row['order']->getId()] = $row['buyer'];
}
pin('a paid guest order waits with the typed name', '<b>Gail</b>', $byId[$plain->getId()] ?? null);

harness_section('e-mail the order link');
test_record_mail();
$page = drive('order_link', ['id' => $plain->getId()]);
$sent = TestMailer::$sent;
pin('sends one mail to the buyer', [1, 'gail@example.test'], [count($sent), $sent[0]['to'] ?? '']);
preg_match('~href="([^"]*(?:&amp;|[?&])key=[^"]+)"~', (string) ($sent[0]['body'] ?? ''), $m);
$url = html_entity_decode($m[1] ?? '');
parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
check('the mail carries a link that opens the order', ($query['key'] ?? '') !== '' && OrderLink::opens(OrderStore::find($plain->getId()), (string) $query['key']));
check('says it was sent', str_contains(implode(' ', $page['messages']), 'e-mailed'));
test_record_mail();
$page = drive('order_link', ['id' => $plain->getId()]);
pin('a second press inside a minute sends nothing', [0, true], [count(TestMailer::$sent), str_contains(implode(' ', $page['messages']), 'warning:')]);
test_record_mail();
$noToken = $make(0, 'nina@example.test', 'Nina');
drive('order_link', ['id' => $noToken->getId()], [], false);
pin('without the CSRF token nothing is sent', 0, count(TestMailer::$sent));
test_record_mail();
drive('order_link', ['id' => $account->getId()]);
pin('an account order is refused', 0, count(TestMailer::$sent));
test_record_mail();
drive('order_link', ['id' => 999999]);
pin('a missing order sends nothing', 0, count(TestMailer::$sent));

harness_section('demo');
$inDemo = $make(0, 'dora@example.test', 'Dora');
define('DEMO', true);
$page = drive('order_link', ['id' => $inDemo->getId()]);
pin('a demo site is refused with its message', [false, true], [str_contains(implode(' ', $page['messages']), 'e-mailed'), str_contains(implode(' ', $page['messages']), \mindstellar\security\Demo::message())]);

exit(harness_result());
