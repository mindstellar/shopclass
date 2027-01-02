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
 * Returns changed at once by two processes: two refunds of one return make one note, a refund and
 * a refusal never both happen, accept and withdraw leave one answer, and two requests leave one open
 * return. Each race holds the order's row while the children start, then lets them go.
 *
 * Usage:  php tests/models/billing/returns-race.php       (standalone, own scratch database)
 *         php tests/run-models.php returns-race          (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/mail-recorder.php';
require_once __DIR__ . '/../../lib/race.php';
require_once __DIR__ . '/../../lib/scratchdb.php';

use mindstellar\billing\Billing;
use mindstellar\billing\CallbackResult;
use mindstellar\billing\Document;
use mindstellar\billing\DocumentStore;
use mindstellar\billing\Order;
use mindstellar\billing\OrderLineStore;
use mindstellar\billing\OrderStore;
use mindstellar\billing\Receipts;
use mindstellar\billing\ReturnPolicy;
use mindstellar\billing\Returns;
use mindstellar\billing\Shipments;
use mindstellar\exception\RefusedException;

// The child side: one move on return 1 of an order, printing "ok <state>", "refunded", "ignored <why>",
// "refused <class> <reason>" or "threw".
if (($_SERVER['argv'][2] ?? '') === '--return-child') {
    [, $database, , $orderId, $action, $lineId] = $_SERVER['argv'] + array_fill(0, 6, '');
    $child = scratchdb_bootstrap($database);
    $child->select_db($database);
    api_admin_env();
    test_record_mail();
    Receipts::$mailer = static fn (array $params): bool => true;
    try {
        $order = OrderStore::find((int) $orderId);
        $out   = match ($action) {
            'refund'   => Returns::refund($order, 1, 0, [(int) $lineId => 1], 'race', false, false, 7),
            'refuse'   => Returns::refuse($order, 1, 'No.', 7),
            'accept'   => Returns::accept($order, 1, 7),
            'withdraw' => Returns::withdraw($order, 1),
            'request'  => seed_return($order, [(int) $lineId => 1], 'other', ''),
        };
        if ($out instanceof CallbackResult) {
            echo $out->getOutcome() === CallbackResult::OUTCOME_REFUNDED ? "refunded\n" : 'ignored ' . $out->getMessage() . "\n";
        } else {
            echo 'ok ' . $out->state . "\n";
        }
    } catch (RefusedException $e) {
        echo 'refused ' . (new ReflectionClass($e))->getShortName() . ' ' . (method_exists($e, 'reason') ? $e->reason() : '') . "\n";
    } catch (Throwable $e) {
        echo 'threw ' . get_class($e) . ': ' . $e->getMessage() . "\n";
    }
    exit(0);
}

if (api_admin_isolated(__FILE__)) {
    return;
}

$dbName = scratchdb_name('osc_models_returns_race');
$admin  = api_admin_boot($dbName);
scratchdb_pin_site_mode($admin, 'shop');
$p = DB_TABLE_PREFIX;
seed_locale($admin);
seed_currency($admin);
$sue = seed_user($admin, 'sue', 'sue@example.test');
foreach (['language' => 'en_US', 'currency' => 'USD', 'billing_currency' => 'USD', 'billing_receipt_email' => '0', ReturnPolicy::DAYS_PREF => '14'] as $k => $v) {
    osc_set_preference($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
test_record_mail();
Receipts::$mailer = static fn (array $params): bool => true;
$self = __FILE__;
$m    = static fn (float $units): int => (int) round($units * 1_000_000);

/** A paid, shipped order of four tees; return 1 asks for one when $state is not null. */
$order = static function (?string $state) use ($sue, $m): array {
    $o = OrderStore::create($sue, 'offline', $m(40), 'USD', 0, ['_kind' => Order::KIND_GOODS, '_label' => 'Tee × 4']);
    OrderLineStore::add($o->getId(), [['kind' => 'item', 'item_id' => 1, 'title' => 'Tee', 'qty' => 4, 'unit' => $m(10), 'amount' => $m(40)]]);
    Billing::markPaid($o, 'ref-' . $o->getId());
    Shipments::add($o->getId(), null, 'Post', 'T1', '');
    $line = OrderLineStore::itemLines($o->getId())[0]['id'];
    if ($state !== null) {
        seed_return(OrderStore::find($o->getId()), [$line => 1], 'damaged', '');
    }
    if ($state === 'accepted') {
        Returns::accept(OrderStore::find($o->getId()), 1, 7);
    }

    return [$o->getId(), $line];
};
$hold   = static fn (int $id): string => "SELECT s_meta FROM {$p}t_billing_order WHERE pk_i_id = $id FOR UPDATE";
$onRow  = "%{$p}t_billing_order%FOR UPDATE%";
$child  = static fn (int $id, string $action, int $line): array => race_run($self, $dbName, ['--return-child', $id, $action, $line]);
$notes  = static fn (int $id): int => count(array_filter(DocumentStore::forOrder($id), static fn (Document $d): bool => $d->isCreditNote()));
$state  = static fn (int $id): ?string => OrderStore::find($id)?->returns()[0]?->state;
$sorted = static function (array $out): array {
    $out = array_map('trim', $out);
    sort($out);

    return $out;
};

harness_section('two refunds of one return');
[$id, $line] = $order('accepted');
race_hold($admin, $hold($id));
$kids   = [$child($id, 'refund', $line), $child($id, 'refund', $line)];
$onRowN = race_wait_for($dbName, $onRow, 1);
$onLock = race_wait_for($dbName, '%GET_LOCK%', 1);
$out    = $sorted(race_release($admin, $kids));
pin('one waited on the order row, one on the refund lock', [1, 1], [$onRowN, $onLock]);
pin('one refunded, the other found it refunded', ['ignored This return is already refunded', 'refunded'], $out);
pin('one note, the return refunded', [1, 'refunded'], [$notes($id), $state($id)]);

harness_section('a refund and a refusal of an accepted return, the refund first');
[$id, $line] = $order('accepted');
race_hold($admin, $hold($id));
$kids[0] = $child($id, 'refund', $line);
pin('the refund waits on the order row', 1, race_wait_for($dbName, $onRow, 1));
$refuse  = $child($id, 'refuse', $line);
$refused = stream_get_contents($refuse['out']) . stream_get_contents($refuse['err']);
proc_close($refuse['proc']);
pin('the refusal is turned away at once while the refund runs', 'refused ConflictException busy', trim($refused));
pin('the refund went through', ['refunded'], array_map('trim', race_release($admin, [$kids[0]])));
pin('one note, refunded', [1, 'refunded'], [$notes($id), $state($id)]);

harness_section('a refusal and a refund of an accepted return, the refusal first');
[$id, $line] = $order('accepted');
race_hold($admin, $hold($id));
$kids[0] = $child($id, 'refuse', $line);
pin('the refusal waits on the order row', 1, race_wait_for($dbName, $onRow, 1));
$kids[1] = $child($id, 'refund', $line);
pin('the refund waits on the refund lock', 1, race_wait_for($dbName, '%GET_LOCK%', 1));
$out = race_release($admin, $kids);
pin('the refusal stands, the refund moved nothing', ['ok refused', 'ignored This return was refused'], array_map('trim', $out));
pin('no note, refused', [0, 'refused'], [$notes($id), $state($id)]);

harness_section('accept and withdraw at once');
[$id, $line] = $order('requested');
[$waiting, $out] = race($admin, $hold($id), $dbName, [[$self, ['--return-child', $id, 'accept', $line]], [$self, ['--return-child', $id, 'withdraw', $line]]], $onRow);
$out = $sorted($out);
pin('both waited on the order row', 2, $waiting);
pin('one passed, one was refused', 1, count(array_filter($out, static fn (string $o): bool => str_starts_with($o, 'ok '))));
check('the loser was told the state moved', in_array('refused ConflictException state', $out, true), implode(' | ', $out));
check('the stored state is the winner\'s', in_array('ok ' . $state($id), $out, true), (string) $state($id));
pin('one step after the request', 2, count(OrderStore::find($id)?->returns()[0]?->steps ?? []));

harness_section('two requests at once');
[$id, $line] = $order(null);
[$waiting, $out] = race($admin, $hold($id), $dbName, [[$self, ['--return-child', $id, 'request', $line]], [$self, ['--return-child', $id, 'request', $line]]], $onRow);
pin('both waited on the order row', 2, $waiting);
pin('one asked, one found the open return', ['ok requested', 'refused ConflictException open'], $sorted($out));
pin('one return on the order', 1, count(OrderStore::find($id)?->returns() ?? []));

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
