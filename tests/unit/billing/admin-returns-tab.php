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
 * The Returns tab: it shows on the three billing lists while returns are on or the index holds a
 * return, counts the open returns only, each filter lists the right rows, a guest row says
 * "Guest", and the buyer's name is escaped.
 * Usage: php tests/unit/billing/admin-returns-tab.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/admin-billing.php';

use mindstellar\billing\Billing;
use mindstellar\billing\Order;
use mindstellar\billing\OrderLineStore;
use mindstellar\billing\OrderStore;
use mindstellar\billing\Receipts;
use mindstellar\billing\ReturnIndex;
use mindstellar\billing\ReturnPolicy;
use mindstellar\billing\Returns;
use mindstellar\billing\Shipments;
use mindstellar\model\KeyValue;

$admin = admin_billing_site('osc_admin_returns_tab', 'shop', [ReturnPolicy::DAYS_PREF => '14', 'billing_receipt_email' => '0', 'rewriteEnabled' => '0']);
$p     = DB_TABLE_PREFIX;
$jonas = seed_user($admin, 'jonas', 'jonas@example.test');
$ada   = (int) $admin->query("SELECT pk_i_id FROM {$p}t_admin WHERE s_username = 'ada'")->fetch_row()[0];
Receipts::$mailer = static fn (array $params): bool => true;

$m    = static fn (float $units): int => (int) round($units * 1_000_000);
$make = static function (int $userId, string $name, string $title = 'Tee') use ($m): Order {
    $o = OrderStore::create($userId, 'offline', $m(24), 'USD', 0, [
        '_kind'  => Order::KIND_GOODS,
        '_label' => $title . ' × 2',
        '_buyer' => ['email' => 'buyer@example.test', 'name' => $name, 'phone' => ''],
    ]);
    OrderLineStore::add($o->getId(), [['kind' => 'item', 'item_id' => 1, 'variant_id' => 1, 'title' => $title, 'qty' => 2, 'unit' => $m(12), 'amount' => $m(24)]]);
    if ($userId === 0) {
        \mindstellar\billing\GuestOrders::remember($o);
    }
    Billing::markPaid($o, 'ref-' . $o->getId());
    Shipments::add($o->getId(), null, 'Post', 'T1', '');

    return OrderStore::find($o->getId());
};
$line = static fn (Order $o): int => (int) OrderLineStore::itemLines($o->getId())[0]['id'];
$ask  = static function (Order $o, string $reason = 'damaged') use ($line): Order {
    seed_return($o, [$line($o) => 1], $reason, '');

    return OrderStore::find($o->getId());
};
$rowsOf = static function (string $html): array {
    preg_match_all('#action=order&amp;id=(\d+)#', (string) (preg_match('#<table[^>]*returns-table.*?</table>#s', $html, $t) ? $t[0] : ''), $ids);

    return array_map('intval', $ids[1]);
};
$show = static fn (string $filter = ''): string => drive('returns', [], $filter === '' ? [] : ['show' => $filter])['html'];

harness_section('nothing yet, returns on');
check('the tab shows on the orders list with a zero count', (bool) preg_match('#action=returns[^>]*>Returns <span class="osc-count is-zero">0</span>#', drive('')['html']));
check('the tab page says there is nothing', str_contains($show(), 'No returns to show'));

$guest    = $make(0, '<b>Anna</b> Weber', 'Stoneware Mug');
$account  = $make($jonas, 'Jonas Becker', 'Cotton Tee');
$refused  = $make($jonas, 'Jonas Becker');
$withdrawn = $make($jonas, 'Jonas Becker');
$refunded = $make($jonas, 'Jonas Becker');
$ask($guest);
Returns::accept($ask($account, 'changed_mind'), 1, $ada);
Returns::refuse($ask($refused), 1, 'No', $ada);
Returns::withdraw($ask($withdrawn), 1);
Returns::accept($ask($refunded), 1, $ada);
Returns::refund(OrderStore::find($refunded->getId()), 1, 0, [$line($refunded) => 1], 'x', false, false, $ada);

harness_section('the tab and its count');
$tab = '#action=returns[^>]*>Returns <span class="osc-count">2</span>#';
check('the orders list has the tab, counting the 2 open returns only', (bool) preg_match($tab, drive('')['html']), drive('')['html']);
check('so does the Invoices page', (bool) preg_match($tab, drive('documents')['html']));
check('and the Returns page, with its own tab current', (bool) preg_match('#<a href="[^"]*action=returns"[^>]*aria-current="page"#', $show()));
check('the Orders tab is still there to go back', (bool) preg_match('#<a href="[^"]*page=billing"[^>]*>Orders</a>#', $show()));

harness_section('filters');
$default = $rowsOf($show());
sort($default);
pin('the default is the open returns', [$guest->getId(), $account->getId()], $default);
pin('open: two rows', 2, count($rowsOf($show('open'))));
pin('waiting for you: the guest', [$guest->getId()], $rowsOf($show('requested')));
pin('accepted: the account order', [$account->getId()], $rowsOf($show('accepted')));
$all = $rowsOf($show('all'));
sort($all);
pin('all returns: the five', [$guest->getId(), $account->getId(), $refused->getId(), $withdrawn->getId(), $refunded->getId()], $all);
pin('an unknown filter is the open list', 2, count($rowsOf($show('bogus'))));
$html = $show();
check('the summary line counts open, waiting and accepted', str_contains($html, '<strong>2</strong> open') && str_contains($html, '<strong>1</strong> waiting for you') && str_contains($html, '<strong>1</strong> accepted'), $html);

harness_section('the rows');
check('a guest row says Guest and escapes the name', str_contains($html, '&lt;b&gt;Anna&lt;/b&gt; Weber') && !str_contains($html, '<b>Anna</b>') && str_contains($html, 'Guest'));
check('an account row links the user, not "Guest" twice', str_contains($html, 'page=users&amp;action=edit&amp;id=' . $jonas));
check('each row has its items, reason, to refund and the order link', str_contains($html, '1 × Stoneware Mug') && str_contains($html, '1 × Cotton Tee') && str_contains($html, 'Damaged or faulty') && str_contains($html, 'Changed my mind') && str_contains($html, '12.00 USD'));
check('the statuses are named', str_contains($html, 'Waiting for you') && str_contains($html, 'Accepted'));
AdminThemes::getInstance()->declare(['features' => ['record-rows']]);
$list = test_html_xpath($show());
$link = "//a[contains(@href,'action=order&id=" . $guest->getId() . "')]";
pin('one link holds the order number and return number', 1, $list->query(
    $link . "[span[@class='osc-record-title']='#" . $guest->getId() . "' and span[@class='osc-record-meta']='Return 1']"
)->length);
AdminThemes::getInstance()->declare([]);

$html = $show('all');
check('closed returns show their words under All returns', str_contains($html, 'Refused') && str_contains($html, 'Withdrawn') && str_contains($html, 'Refunded'));

harness_section('a stale index row');
$kv = new KeyValue();
$kv->set(ReturnIndex::OPEN_GROUP, '999999', '{"n":1,"at":"2026-01-01 00:00:00"}', null, 'requested');
pin('it counts until the tab is opened', 3, ReturnIndex::counts()['open']);
$show();
pin('opening the tab deletes it', [2, null], [ReturnIndex::counts()['open'], $kv->get(ReturnIndex::OPEN_GROUP, '999999')]);

harness_section('when the tab hides');
osc_set_preference(ReturnPolicy::DAYS_PREF, '0');
osc_reset_preferences();
check('with returns off but returns in the index the tab stays', str_contains(drive('')['html'], 'action=returns'));
foreach ([ReturnIndex::OPEN_GROUP, ReturnIndex::DONE_GROUP] as $group) {
    foreach ($kv->group($group) as $key => $row) {
        $kv->delete($group, (string) $key, $row['state'], $row['value']);
    }
}
check('with returns off and nothing in the index it is gone from every list', !str_contains(drive('')['html'], 'action=returns') && !str_contains(drive('documents')['html'], 'action=returns'));
osc_set_preference(ReturnPolicy::DAYS_PREF, '14');
osc_reset_preferences();
check('with returns on it is back', str_contains(drive('')['html'], 'action=returns'));
$classifieds = admin_billing_site('osc_admin_returns_tab_cl', 'classifieds', [ReturnPolicy::DAYS_PREF => '14']);
(new KeyValue())->set(ReturnIndex::OPEN_GROUP, '12', '{"n":1}', null, 'requested');
check('a classifieds site has no Returns tab, even with a return left in the index', !str_contains(drive('')['html'], 'action=returns'));

exit(harness_result());
