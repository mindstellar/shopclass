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
 * ListingStatus is the one live rule: the row check, the SQL Item::liveConditions() hands to
 * search, and osc_item_is_counted() agree, a missing expiry included. Actor carries who acts.
 *
 * DB-free.  Usage: php tests/unit/listing/listing-status.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\auth\Actor;
use mindstellar\database\QueryBuilder;
use mindstellar\listing\ListingStatus;

$now  = strtotime('2026-06-01 12:00:00');
$live = array('b_enabled' => '1', 'b_active' => '1', 'b_spam' => '0', 'b_premium' => '0', 'dt_expiration' => '2026-07-01 00:00:00');

harness_section('the row');
pin('live', ListingStatus::ACTIVE, ListingStatus::of($live, $now));
pin('past its expiry', ListingStatus::EXPIRED, ListingStatus::of(array('dt_expiration' => '2026-05-01 00:00:00') + $live, $now));
pin('a missing expiry counts as passed, as NULL does in SQL', ListingStatus::EXPIRED, ListingStatus::of(array('dt_expiration' => null) + $live, $now));
pin('premium stays live past its expiry', ListingStatus::ACTIVE, ListingStatus::of(array('dt_expiration' => null, 'b_premium' => '1') + $live, $now));
pin('spam before blocked before pending before expired', array('spam', 'disabled', 'pending'), array(
    ListingStatus::of(array('b_spam' => '1', 'b_enabled' => '0', 'b_active' => '0', 'dt_expiration' => null) + $live, $now),
    ListingStatus::of(array('b_enabled' => '0', 'b_active' => '0', 'dt_expiration' => null) + $live, $now),
    ListingStatus::of(array('b_active' => '0', 'dt_expiration' => null) + $live, $now),
));
check('isLive() is of() === active', ListingStatus::isLive($live, $now) && !ListingStatus::isLive(array('b_active' => 0) + $live, $now));

harness_section('held for payment');
$held = array('b_enabled' => '0', 'b_active' => '0', 'b_spam' => '0', 'dt_first_pub_date' => null) + $live;
pin('a held row reads unpaid', ListingStatus::UNPAID, ListingStatus::of($held, $now));
pin('an empty string is held too', ListingStatus::UNPAID, ListingStatus::of(array('dt_first_pub_date' => '') + $held, $now));
pin('the same row once published reads disabled', ListingStatus::DISABLED, ListingStatus::of(array('dt_first_pub_date' => '2026-05-01 00:00:00') + $held, $now));
pin('held wins over spam', ListingStatus::UNPAID, ListingStatus::of(array('b_spam' => '1') + $held, $now));
pin('a row with no dt_first_pub_date key is not held', ListingStatus::DISABLED, ListingStatus::of(array('b_enabled' => '0', 'b_active' => '0') + $live, $now));
pin('an enabled row with a NULL first date is not held', ListingStatus::PENDING, ListingStatus::of(array('b_enabled' => '1') + $held, $now));
pin('isHeld(): held', true, ListingStatus::isHeld($held));
pin('isHeld(): an empty first date is held, as of() reads it', true, ListingStatus::isHeld(array('dt_first_pub_date' => '') + $held));
pin('isHeld(): a row that once went live is not', false, ListingStatus::isHeld(array('dt_first_pub_date' => '2026-01-01 00:00:00') + $held));
pin('isHeld(): one flag off is not', false, ListingStatus::isHeld(array('b_enabled' => '1') + $held));
pin('isHeld(): a row without the column is not', false, ListingStatus::isHeld(array('b_enabled' => 0, 'b_active' => 0)));
pin('the jobs class keeps no copy of the rule', false, method_exists(\mindstellar\listing\ListingHoldJobs::class, 'isHeld'));
check('ALL lists unpaid', in_array('unpaid', ListingStatus::ALL, true));
$where = static fn (string $status): string => ListingStatus::condition(new QueryBuilder('t_item'), array($status), $now)->toSql();
pin('the held rule as SQL', '(i.b_enabled = 0 AND i.b_active = 0 AND i.dt_first_pub_date IS NULL)', ListingStatus::heldSql('i.'));
check('unpaid SQL is that rule', strpos($where(ListingStatus::UNPAID), ListingStatus::heldSql()) !== false);
check('disabled SQL excludes held rows', strpos($where(ListingStatus::DISABLED), 'b_spam = 0 AND b_enabled = 0 AND NOT ' . ListingStatus::heldSql()) !== false);
check('pending SQL keeps an enabled row with no first date, as of() does', strpos($where(ListingStatus::PENDING), 'dt_first_pub_date') === false);
$src = '';
foreach (array('osclass/classes/model/Item.php', 'classes/listing/ListingStore.php', 'classes/billing/EntitlementStore.php') as $file) {
    $src .= (string) file_get_contents(__DIR__ . '/../../../oc-includes/' . $file);
}
pin('no other class spells the held rule out', 0, preg_match_all('/dt_first_pub_date IS (NOT )?NULL/', $src));

harness_section('the SQL');
$sql = ListingStatus::liveConditions('i.', $now);
pin('the fragments search has always joined', array(
    'i.b_enabled = 1', 'i.b_active = 1', 'i.b_spam = 0', "(i.b_premium = 1 || i.dt_expiration >= '2026-06-01 12:00:00')",
), $sql);
check('no NULL escape: a NULL expiry is not live in SQL either', strpos(implode(' ', $sql), 'IS NULL') === false);
do {
    $second = time();
    $search = Item::liveConditions('i.');
    $rule   = ListingStatus::liveConditions('i.', $second);
} while ($second !== time());
pin('Item::liveConditions() hands over to it', $rule, $search);
$open = array('dt_expiration' => '2999-01-01 00:00:00') + $live;
$rows = array(
    'live'      => $open,
    'expired'   => array('dt_expiration' => '2001-01-01 00:00:00') + $open,
    'no expiry' => array('dt_expiration' => null) + $open,
    'premium'   => array('dt_expiration' => null, 'b_premium' => '1') + $open,
    'spam'      => array('b_spam' => '1') + $open,
    'pending'   => array('b_active' => '0') + $open,
    'held'      => $held,
);
pin(
    'osc_item_is_counted() hands over to it',
    array_map(static fn (array $row): bool => ListingStatus::isLive($row), $rows),
    array_map('osc_item_is_counted', $rows)
);
check('...and the rows cover both answers', count(array_unique(array_map('osc_item_is_counted', $rows))) === 2);

harness_section('Actor');
$both = new Actor(7, 3, '192.0.2.1', 'sec');
pin('a user who is also a signed-in admin', array(7, 3, true, false, 'admin', 3), array($both->userId(), $both->adminId(), $both->isAdmin(), $both->isGuest(), $both->logRole(), $both->logId()));
pin('a guest', array(null, null, false, true, 'user', 0), array(Actor::guest()->userId(), Actor::guest()->adminId(), Actor::guest()->isAdmin(), Actor::guest()->isGuest(), Actor::guest()->logRole(), Actor::guest()->logId()));
pin('admin rights with nobody signed in', array(true, 0), array(Actor::admin(0)->isAdmin(), Actor::admin(0)->logId()));
pin('a user id of 0 is nobody', null, (new Actor(0, null))->userId());
pin('withSecret() leaves the original alone', array('', 'x'), array(Actor::user(5)->secret(), Actor::user(5)->withSecret('x')->secret()));

harness_section('the delete job waits whole calendar days, like the deadline');
$tz     = new DateTimeZone('Europe/London');
$before = new DateTimeImmutable('2026-03-28 12:00:00', $tz); // the clocks go forward on 29 March
pin('across the spring change, 2 days are 47 hours', 47 * 3600, \mindstellar\listing\ListingHoldJobs::daysAhead(2, $before));
pin('across the autumn change, 2 days are 49 hours', 49 * 3600, \mindstellar\listing\ListingHoldJobs::daysAhead(2, new DateTimeImmutable('2026-10-24 12:00:00', $tz)));
pin('with no change, 2 days are 48 hours', 48 * 3600, \mindstellar\listing\ListingHoldJobs::daysAhead(2, new DateTimeImmutable('2026-06-01 12:00:00', $tz)));

exit(harness_result());
