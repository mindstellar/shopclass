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
 * Return requests: asking (what is stored and what is refused), withdraw, accept and refuse from
 * every state, the index rows, the events after the commit, the admin notice, and the admin list.
 *
 * Usage:  php tests/models/billing/returns.php       (standalone, own scratch database)
 *         php tests/run-models.php returns          (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/mail-recorder.php';

use mindstellar\admin\AdminNotices;
use mindstellar\admin\AdminNoticeStore;
use mindstellar\billing\Billing;
use mindstellar\billing\event\ReturnDecided;
use mindstellar\billing\event\ReturnRequested;
use mindstellar\billing\Order;
use mindstellar\billing\OrderLineStore;
use mindstellar\billing\OrderStore;
use mindstellar\billing\Receipts;
use mindstellar\billing\ReturnIndex;
use mindstellar\billing\ReturnPolicy;
use mindstellar\billing\ReturnRequest;
use mindstellar\billing\Returns;
use mindstellar\billing\Shipments;
use mindstellar\boot\CoreServices;
use mindstellar\database\Db;
use mindstellar\exception\ConflictException;
use mindstellar\exception\InvalidException;
use mindstellar\exception\NotFoundException;
use mindstellar\model\KeyValue;

if (api_admin_isolated(__FILE__)) {
    return;
}

$admin = api_admin_boot('osc_models_returns');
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

$m = static fn (float $units): int => (int) round($units * 1_000_000);
/** A paid, shipped order of three tees and a mug, for $user (0 is a guest). */
$order = static function (int $user = -1) use ($sue, $m): Order {
    $o = OrderStore::create($user < 0 ? $sue : $user, 'offline', $m(44), 'USD', 0, ['_kind' => Order::KIND_GOODS, '_label' => 'Tee × 3, Mug', '_buyer' => ['email' => 'buyer@example.test', 'name' => 'Buyer']]);
    OrderLineStore::add($o->getId(), [
        ['kind' => 'item', 'item_id' => 1, 'title' => 'Tee', 'qty' => 3, 'unit' => $m(10), 'amount' => $m(30)],
        ['kind' => 'item', 'item_id' => 2, 'title' => 'Mug', 'qty' => 1, 'unit' => $m(5), 'amount' => $m(5)],
        ['kind' => 'shipping', 'title' => 'Standard delivery', 'qty' => 1, 'unit' => $m(5), 'amount' => $m(5)],
        ['kind' => 'tax', 'title' => 'VAT 10%', 'qty' => 1, 'unit' => $m(4), 'amount' => $m(4), 'meta' => ['id' => 'vat']],
    ]);
    Billing::markPaid($o, 'ref-' . $o->getId());
    Shipments::add($o->getId(), null, 'Post', 'T1', '');

    return OrderStore::find($o->getId());
};
$line = static function (Order $o, string $title): int {
    foreach (OrderLineStore::itemLines($o->getId()) as $l) {
        if ($l['title'] === $title) {
            return $l['id'];
        }
    }

    return 0;
};
$fresh = static fn (Order $o): Order => OrderStore::find($o->getId());
$kv    = new KeyValue();
$row   = static fn (string $group, Order $o): ?array => $kv->get($group, (string) $o->getId());
/** What a call threw: the exception's class and reason or first pointer, or 'ok'. */
$try = static function (callable $fn): string {
    try {
        $fn();

        return 'ok';
    } catch (InvalidException $e) {
        return 'invalid ' . implode(' ', array_map(static fn (array $err): string => $err['pointer'] . ':' . $err['code'], $e->errors()));
    } catch (ConflictException $e) {
        return 'conflict ' . $e->reason();
    } catch (NotFoundException) {
        return 'not found';
    }
};
$events = [];
CoreServices::dispatcher()->listen(ReturnRequested::class, static function (ReturnRequested $e) use (&$events): void {
    $events[] = ['requested', $e->orderId(), $e->n(), Db::inTransaction(), $e->request()?->state];
});
CoreServices::dispatcher()->listen(ReturnDecided::class, static function (ReturnDecided $e) use (&$events): void {
    $events[] = [$e->state(), $e->orderId(), $e->n(), Db::inTransaction(), $e->request()?->state];
});
$notices = static function (): array {
    $store = new AdminNoticeStore();
    $store->load();

    return array_keys($store->oneOffs());
};

harness_section('a request is stored with its buyer step and index row');
$a    = $order();
$teeA = $line($a, 'Tee');
$r    = seed_return($a, [$teeA => 2], 'damaged', "Two arrived torn.\r\nSee photos.");
pin('return 1, requested, the units, the reason and the note', [1, 'requested', [$teeA => 2], 'damaged', "Two arrived torn.\nSee photos."], [$r->n, $r->state, $r->lines, $r->reason, $r->note]);
$stored = $fresh($a)->returns()[0] ?? null;
pin('it is on the order', [1, 'requested'], [$stored?->n, $stored?->state]);
pin('one buyer step with the buyer\'s id', [['requested', 'buyer', $sue]], array_map(static fn (array $s): array => [$s['state'], $s['by'], $s['id']], $stored?->steps ?? []));
pin('the reason has its label', 'Damaged or faulty', $stored?->reasonLabel());
pin('the index row is open and requested', 'requested', $row(ReturnIndex::OPEN_GROUP, $a)['state'] ?? null);
pin('its value names the return', 1, json_decode((string) ($row(ReturnIndex::OPEN_GROUP, $a)['value'] ?? ''), true)['n'] ?? null);
pin('the event fired once, after the commit, with the stored return', [['requested', $a->getId(), 1, false, 'requested']], $events);
check('no one-off admin notice is raised any more', !in_array('order_return:' . $a->getId(), $notices(), true));
pin('a second request while one is open', 'conflict open', $try(static fn () => seed_return($fresh($a), [$teeA => 1], 'other', '')));
pin('so there is still one return', 1, count($fresh($a)->returns()));

harness_section('a request that is wrong stores nothing');
$b    = $order();
$teeB = $line($b, 'Tee');
$mugB = $line($b, 'Mug');
$events = [];
pin('no line', 'invalid /lines:empty', $try(static fn () => seed_return($b, [], 'damaged', '')));
pin('a line of another order', 'invalid /lines/0/line_id:unknown', $try(static fn () => seed_return($b, [$teeA => 1], 'damaged', '')));
pin('0 units', 'invalid /lines/1/qty:minimum', $try(static fn () => seed_return($b, [$teeB => 1, $mugB => 0], 'damaged', '')));
pin('more units than shipped', 'invalid /lines/0/qty:maximum', $try(static fn () => seed_return($b, [$teeB => 4], 'damaged', '')));
pin('an unknown reason', 'invalid /reason:unknown', $try(static fn () => seed_return($b, [$teeB => 1], 'bored', '')));
pin('a 501-character note', 'invalid /note:maxLength', $try(static fn () => seed_return($b, [$teeB => 1], 'other', str_repeat('é', 501))));
pin('and the message names the limit', 'Keep the note to at most 500 characters', (static function () use ($b, $teeB): string {
    try {
        seed_return($b, [$teeB => 1], 'other', str_repeat('a', 501));
    } catch (\mindstellar\exception\InvalidException $e) {
        return $e->errors()[0]['message'] ?? '';
    }

    return '';
})());
pin('a 500-character note is fine', 'ok', $try(static fn () => seed_return($b, [$teeB => 1], 'other', str_repeat('é', 500))));
pin('only that one was stored', [1], array_map(static fn (ReturnRequest $x): int => $x->n, $fresh($b)->returns()));
$closed = $order();
OrderStore::withMeta($closed->getId(), static function (array $meta): array {
    $meta['_shipments'][0]['at'] = '2020-01-01 10:00:00';

    return $meta;
});
pin('a closed window', 'conflict not_allowed', $try(static fn () => seed_return($fresh($closed), [$line($closed, 'Tee') => 1], 'other', '')));
pin('nothing stored, no index row', [[], null], [$fresh($closed)->returns(), $row(ReturnIndex::OPEN_GROUP, $closed)]);
pin('an order that is gone', 'not found', $try(static fn () => seed_return(new Order(999999, $sue, 'offline', null, 1, 'USD', 0, 'shipped'), [$teeB => 1], 'other', '')));

harness_section('a guest order records the buyer as id 0');
$g = $order(0);
seed_return($g, [$line($g, 'Mug') => 1], 'wrong_item', '');
pin('by buyer, id 0', ['buyer', 0], [$fresh($g)->returns()[0]->steps[0]['by'] ?? null, $fresh($g)->returns()[0]->steps[0]['id'] ?? null]);

/** An order with return 1 moved into $state. */
$in = static function (string $state) use ($order, $line, $fresh, $sue): Order {
    $o = $order();
    seed_return($o, [$line($o, 'Tee') => 1], 'changed_mind', '');
    match ($state) {
        'accepted'  => Returns::accept($fresh($o), 1, 7),
        'refused'   => Returns::refuse($fresh($o), 1, 'No.', 7),
        'withdrawn' => Returns::withdraw($fresh($o), 1),
        'refunded'  => [Returns::accept($fresh($o), 1, 7), Returns::refund($fresh($o), 1, 0, [$line($o, 'Tee') => 1], 'Return 1', false, false, 7)],
        default     => null,
    };

    return $fresh($o);
};
$moves = [
    'withdraw' => static fn (Order $o): ReturnRequest => Returns::withdraw($o, 1),
    'accept'   => static fn (Order $o): ReturnRequest => Returns::accept($o, 1, 7),
    'refuse'   => static fn (Order $o): ReturnRequest => Returns::refuse($o, 1, 'Sold as seconds.', 7),
];
$allowed = [
    'withdraw' => ['requested' => 'withdrawn'],
    'accept'   => ['requested' => 'accepted'],
    'refuse'   => ['requested' => 'refused', 'accepted' => 'refused'],
];

foreach ($moves as $name => $move) {
    harness_section("$name from every state");
    foreach (ReturnRequest::STATES as $state) {
        $o      = $in($state);
        pin("starts $state", $state, $o->returns()[0]->state);
        if ($state === 'requested') {
            AdminNotices::getInstance()->raise('info', 'Raised before the update', ['id' => 'order_return:' . $o->getId()]);
            check('an old notice row is up', in_array('order_return:' . $o->getId(), $notices(), true));
        }
        $events = [];
        $result = $try(static fn () => $move($o));
        $to     = $allowed[$name][$state] ?? null;
        if ($to === null) {
            pin("$name from $state is refused", 'conflict state', $result);
            pin('and changes nothing, fires nothing', [$state, []], [$fresh($o)->returns()[0]->state, $events]);
            continue;
        }
        pin("$name from $state passes", 'ok', $result);
        $now = $fresh($o)->returns()[0];
        pin("it is $to, with the new step last", [$to, $to], [$now->state, $now->steps[count($now->steps) - 1]['state'] ?? null]);
        pin('the event fired once, after the commit', [[$to, $o->getId(), 1, false, $to]], $events);
        if ($to === 'accepted') {
            pin('the index row is accepted', 'accepted', $row(ReturnIndex::OPEN_GROUP, $o)['state'] ?? null);
            pin('the admin\'s step names the admin', ['admin', 7], [$now->step('accepted')['by'] ?? null, $now->step('accepted')['id'] ?? null]);
        } else {
            pin('the open row is gone and a done row holds the state', [null, $to], [$row(ReturnIndex::OPEN_GROUP, $o), $row(ReturnIndex::DONE_GROUP, $o)['state'] ?? null]);
            check('which expires in about a year', abs(($row(ReturnIndex::DONE_GROUP, $o)['expires'] ?? 0) - (time() + 365 * 86400)) < 120);
        }
        if ($state === 'requested') {
            check('the admin notice is cleared', !in_array('order_return:' . $o->getId(), $notices(), true));
        }
    }
}

harness_section('refuse needs an answer; withdraw is the buyer\'s');
$o = $in('requested');
pin('an empty answer', 'invalid /answer:required', $try(static fn () => Returns::refuse($o, 1, "  \n ", 7)));
pin('a 501-character answer', 'invalid /answer:maxLength', $try(static fn () => Returns::refuse($o, 1, str_repeat('x', 501), 7)));
Returns::refuse($o, 1, "Sold as seconds.\nSee the page.", 7);
pin('the answer is kept as plain text', "Sold as seconds.\nSee the page.", $fresh($o)->returns()[0]->answer);
$w = $in('withdrawn');
pin('withdraw is by the buyer, with the order\'s user', ['buyer', $sue], [$w->returns()[0]->step('withdrawn')['by'] ?? null, $w->returns()[0]->step('withdrawn')['id'] ?? null]);
pin('an unknown return', 'not found', $try(static fn () => Returns::accept($w, 9, 7)));

harness_section('accept checks the units again');
$c    = $order();
$teeC = $line($c, 'Tee');
seed_return($c, [$teeC => 2], 'damaged', '');
Billing::refundPart($fresh($c), 0, [$teeC => 2], 'Refunded by hand', false, false);
pin('a part refund of the same units in between makes Accept fail', 'conflict units', $try(static fn () => Returns::accept($fresh($c), 1, 7)));
pin('the return still waits', 'requested', $fresh($c)->returns()[0]->state);

harness_section('events wait for the caller\'s commit, and a rollback sends none');
$e      = $order();
$events = [];
Db::transaction(static function () use ($e, $line, &$events): void {
    seed_return($e, [$line($e, 'Tee') => 1], 'other', '');
    pin('nothing fired inside the transaction', [], $events);
});
pin('it fired after the commit', 1, count($events));
$events = [];
try {
    Db::transaction(static function () use ($e, $fresh): void {
        Returns::withdraw($fresh($e), 1);
        throw new RuntimeException('rolled back');
    });
} catch (RuntimeException) {
}
pin('a rolled-back withdraw fires nothing and changes nothing', [[], 'requested', 'requested'], [$events, $fresh($e)->returns()[0]->state, $row(ReturnIndex::OPEN_GROUP, $e)['state'] ?? null]);

harness_section('the admin list and counts');
foreach ([ReturnIndex::OPEN_GROUP, ReturnIndex::DONE_GROUP] as $group) {
    $kv->deleteGroup($group);
}
$req  = $in('requested');
$acc  = $in('accepted');
$ref  = $in('refused');
$wd   = $in('withdrawn');
$ids  = static fn (array $rows): array => array_map(static fn (array $x): int => $x['order']->getId(), $rows);
$sort = static function (array $list): array {
    sort($list);

    return $list;
};
pin('counts', ['open' => 2, 'requested' => 1, 'accepted' => 1], ReturnIndex::counts());
pin('open', $sort([$req->getId(), $acc->getId()]), $sort($ids(ReturnIndex::listed('open'))));
pin('waiting for the shop', [$req->getId()], $ids(ReturnIndex::listed('requested')));
pin('accepted', [$acc->getId()], $ids(ReturnIndex::listed('accepted')));
pin('all returns', $sort([$req->getId(), $acc->getId(), $ref->getId(), $wd->getId()]), $sort($ids(ReturnIndex::listed('all'))));
pin('an unknown filter lists nothing', [], ReturnIndex::listed('bogus'));
pin('each row carries its return', ['accepted', 1], [ReturnIndex::listed('accepted')[0]['return']->state ?? null, ReturnIndex::listed('accepted')[0]['return']->n ?? null]);
$kv->set(ReturnIndex::OPEN_GROUP, (string) $order()->getId(), '{"n":1,"at":"2026-01-01 00:00:00"}', null, 'requested');
$kv->set(ReturnIndex::OPEN_GROUP, '999999', '{"n":1,"at":"2026-01-01 00:00:00"}', null, 'requested');
pin('stale rows count until pruned', 4, ReturnIndex::counts()['open']);
pin('the list leaves them out and keeps them', [2, 4], [count(ReturnIndex::listed('open')), ReturnIndex::counts()['open']]);
ReturnIndex::prune();
pin('prune deletes them and only them', ['open' => 2, 'requested' => 1, 'accepted' => 1], ReturnIndex::counts());
pin('and keeps the closed rows', $sort([$req->getId(), $acc->getId(), $ref->getId(), $wd->getId()]), $sort($ids(ReturnIndex::listed('all'))));
pin('instructions are plain text', 'Send to 1 Main St', (static function (): string {
    Preference::getInstance()->set(ReturnPolicy::NOTE_PREF, "Send to 1 Main St\x07");

    return Returns::instructions();
})());

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
