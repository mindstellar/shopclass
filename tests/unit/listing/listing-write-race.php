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
 * Listing writes lock their rows before they read, so a row another request changes meanwhile
 * makes them wait instead of failing with error 1020 (MariaDB 11.6+, snapshot isolation ON):
 * delete, by hand or of an unpaid listing (t_item_stats row), edit (variant row), activate, enable, spam, premium and photo add
 * (t_item row), and a post counting its rate limit once its transaction has committed.
 * Usage: php tests/unit/listing/listing-write-race.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/race.php';

use mindstellar\billing\Billing;
use mindstellar\billing\EntitlementStore;
use mindstellar\billing\Order;
use mindstellar\billing\OrderStore;
use mindstellar\billing\Wallet;
use mindstellar\listing\ListingHoldJobs;
use mindstellar\listing\ListingStore;
use mindstellar\listing\VariantStore;
use mindstellar\security\ActionThrottle;
use mindstellar\security\RateLimit;

$admin = api_admin_boot('osc_listing_write_race');
scratchdb_pin_site_mode($admin, 'classifieds');
$p     = DB_TABLE_PREFIX;
$db    = (string) $admin->query('SELECT DATABASE()')->fetch_row()[0];

$locale = seed_locale($admin);
seed_currency($admin);
seed_country($admin, 'US', 'United States');
$cat = seed_category($admin, 'Cars', seed_category($admin, 'Vehicles', null, $locale), $locale);
$sue = seed_user($admin, 'sue', 'sue@example.test');
foreach (['moderate_items' => '-1', 'items_wait_time' => '0', 'language' => 'en_US', 'title_character_length' => '100',
    'description_character_length' => '5000', 'moderate_admin_edit' => '1', 'map_type' => 'openstreet', 'numImages@items' => '3', 'enableField#images@items' => '1', 'maxSizeKb' => '2048',
    'allowedExt' => 'png,gif,jpg,jpeg,webp', 'billing_enabled' => '1', 'billing_currency' => 'USD', 'billing_credits_enabled' => '1', 'billing_bump_enabled' => '1', 'billing_bump_credits' => '5', 'dimNormal' => '640x480', 'dimPreview' => '480x340', 'dimThumbnail' => '240x200'] as $k => $v) {
    osc_set_preference($k, $v, 'osclass', 'STRING');
}
scratchdb_forget_cache();
osc_reset_preferences();
$_SERVER['REMOTE_ADDR'] = '192.0.2.81';
Params::init();

$uploads = sys_get_temp_dir() . '/osc-listing-write-race-' . getmypid();
@mkdir($uploads, 0777, true);
register_shutdown_function(static function () use ($uploads): void {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($uploads, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($uploads);
});

$strict = race_snapshot_isolation($admin);
$child  = __DIR__ . '/../../lib/listing-write-child.php';

/**
 * Hold $lockSql, run one child, wait until the server has it waiting on a lock, run $thenSql, release.
 *
 * @return array{0:int,1:string} how many transactions waited, and what the child printed
 */
$raceOne = static function (string $lockSql, string $mode, int $item, ?string $thenSql = null) use ($admin, $db, $child, $sue, $uploads): array {
    race_hold($admin, $lockSql);
    $run     = race_run($child, $db, [$mode, $item, $sue, $uploads]);
    $waiting = 0;
    for ($try = 0; $try < 200 && $waiting < 1; $try++) {
        usleep(50000);
        // A statement that has run for a second is stuck on the held lock.
        $waiting = (int) $admin->query(
            "SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND DB = '$db' AND COMMAND = 'Query' AND TIME >= 1"
        )->fetch_row()[0];
    }
    if ($thenSql !== null) {
        $admin->query($thenSql);
    }
    $out = race_release($admin, [$run]);

    // A notice the legacy code prints on stderr follows the answer.
    preg_match('/^(ok|false|threw.*)$/m', $out[0], $m);

    return [$waiting, $m[1] ?? trim($out[0])];
};
$listing = static function (int $active = 1) use ($admin, $cat, $sue): int {
    $id = seed_item($admin, $cat, $sue, 'Tee', 10.0, $active);
    VariantStore::saveDefault($id, ['i_stock' => 5]);

    return $id;
};
$value = static fn (string $sql) => $admin->query($sql)->fetch_row()[0] ?? null;

harness_section('delete waits for the stats row');
$id = $listing();
[$waiting, $out] = $raceOne("UPDATE {$p}t_item_stats SET i_num_views = i_num_views + 1 WHERE fk_i_item_id = $id", 'delete', $id);
pin('the delete waited on the held row', 1, $waiting);
pin('and then succeeded', 'ok', $out);
pin('the listing is gone', '0', (string) $value("SELECT COUNT(*) FROM {$p}t_item WHERE pk_i_id = $id"));

harness_section('the delete of an unpaid listing waits for the stats row');
$id = $listing(0);
$admin->query("UPDATE {$p}t_item SET b_enabled = 0, dt_first_pub_date = NULL, dt_expiration = DATE_SUB(NOW(), INTERVAL 2 DAY) WHERE pk_i_id = $id");
ListingHoldJobs::queue($id, 7);
[$waiting, $out] = race($admin, "UPDATE {$p}t_item_stats SET i_num_views = i_num_views + 1 WHERE fk_i_item_id = $id", $db, [[__DIR__ . '/../../lib/listing-expire-child.php', [$id, 'sweep']]], "%{$p}t_item_stats%");
pin('the delete waited and then succeeded', [1, 'deleted'], [$waiting, trim($out[0])]);

harness_section('edit waits for a variant row');
$id      = $listing();
$variant = (int) $value("SELECT pk_i_id FROM {$p}t_item_variant WHERE fk_i_item_id = $id");
[$waiting, $out] = $raceOne("UPDATE {$p}t_item_variant SET i_stock = i_stock - 1 WHERE pk_i_id = $variant", 'edit', $id);
pin('the edit waited on the held row', 1, $waiting);
pin('and then succeeded', 'ok', $out);
pin('the stock is the edit, not lost', '7', (string) $value("SELECT i_stock FROM {$p}t_item_variant WHERE pk_i_id = $variant"));

harness_section('moderation and photos wait for the listing row');
$touch = static fn (int $id): string => "UPDATE {$p}t_item SET dt_mod_date = DATE_ADD(dt_mod_date, INTERVAL 1 SECOND) WHERE pk_i_id = $id";
$id = $listing(0);
[$waiting, $out] = $raceOne($touch($id), 'activate', $id);
pin('activate waited, then succeeded', [1, 'ok', '1'], [$waiting, $out, (string) $value("SELECT b_active FROM {$p}t_item WHERE pk_i_id = $id")]);
$id = $listing(1);
$admin->query("UPDATE {$p}t_item SET b_enabled = 0 WHERE pk_i_id = $id");
[$waiting, $out] = $raceOne($touch($id), 'enable', $id);
pin('enable waited, then succeeded', [1, 'ok', '1'], [$waiting, $out, (string) $value("SELECT b_enabled FROM {$p}t_item WHERE pk_i_id = $id")]);
$id = $listing(1);
[$waiting, $out] = $raceOne($touch($id), 'spam', $id);
pin('spam waited, then succeeded', [1, 'ok', '1'], [$waiting, $out, (string) $value("SELECT b_spam FROM {$p}t_item WHERE pk_i_id = $id")]);
$id = $listing(1);
[$waiting, $out] = $raceOne($touch($id), 'premium', $id);
pin('premium waited, then succeeded', [1, 'ok', '1'], [$waiting, $out, (string) $value("SELECT b_premium FROM {$p}t_item WHERE pk_i_id = $id")]);
$id = $listing(1);
[$waiting, $out] = $raceOne($touch($id), 'photo', $id);
pin('a photo add waited, then succeeded', [1, 'ok', '1'], [$waiting, $out, (string) $value("SELECT COUNT(*) FROM {$p}t_resource WHERE s_owner_type = 'item' AND i_owner_id = $id")]);

harness_section('a block beside an approval of the same listing');
$id = $listing(1);
$admin->query("UPDATE {$p}t_item SET b_enabled = 0 WHERE pk_i_id = $id");
[$waiting, $out] = $raceOne("UPDATE {$p}t_item SET b_enabled = 1 WHERE pk_i_id = $id", 'block', $id);
pin('the block waits for the approval, then blocks the listing', [1, 'ok', '0'], [$waiting, $out, (string) $value("SELECT b_enabled FROM {$p}t_item WHERE pk_i_id = $id")]);

harness_section('publish waits for the unpaid-listing jobs');
// A moderated site makes publish read the seller's counts to pick the new status.
osc_set_preference('moderate_items', '5', 'osclass', 'STRING');
$id = $listing(0);
$admin->query("UPDATE {$p}t_item SET b_enabled = 0, dt_first_pub_date = NULL WHERE pk_i_id = $id");
ListingHoldJobs::queue($id, 3);
[$waiting, $out] = $raceOne("UPDATE {$p}t_job_queue SET i_attempts = i_attempts + 1 WHERE s_unique = '$id' AND s_type LIKE 'listing.unpaid%'", 'publish', $id);
pin('publish waited on the held job rows', 1, $waiting);
pin('and then succeeded', 'ok', $out);
osc_set_preference('moderate_items', '-1', 'osclass', 'STRING');
pin('the jobs are gone', '0', (string) $value("SELECT COUNT(*) FROM {$p}t_job_queue WHERE s_unique = '$id' AND s_type LIKE 'listing.unpaid%'"));

harness_section('Block, Unblock and a payment wait for the unpaid-listing jobs');
// One more live listing costs 3 credits.
$prices = ['billing_slot_enabled' => '1', 'billing_free_live_listings' => (string) EntitlementStore::liveListings($sue), 'billing_slot_credits' => '3', 'billing_slot_quantity' => '1'];
foreach ($prices as $k => $v) {
    osc_set_preference($k, $v, 'osclass', 'INTEGER');
}
osc_reset_preferences();
osc_register_billing_slot();
$jobs = static fn (int $id): string => "UPDATE {$p}t_job_queue SET i_attempts = i_attempts + 1 WHERE s_unique = '$id' AND s_type LIKE 'listing.unpaid%'";
$held = static function () use ($admin, $p, $listing): int {
    $id = $listing(0);
    $admin->query("UPDATE {$p}t_item SET b_enabled = 0, dt_first_pub_date = NULL WHERE pk_i_id = $id");
    ListingHoldJobs::queue($id, 3);

    return $id;
};
$queued = static fn (int $id): int => (int) $value("SELECT COUNT(*) FROM {$p}t_job_queue WHERE s_unique = '$id' AND s_type LIKE 'listing.unpaid%'");
$id     = $held();
[$waiting, $out] = $raceOne($jobs($id), 'block', $id);
pin('Block waited, then blocked it', [1, 'ok', true, 0], [$waiting, $out, ListingStore::blockedUnpaid($id), $queued($id)]);
$flagged = $held();
pin('so does one through the API, beside a spam mark', [1, 'ok'], $raceOne($jobs($flagged), 'flags', $flagged));
$edited = $held();
pin('and one saved with an edit', [1, 'ok'], $raceOne($jobs($edited), 'edit-block', $edited));
$stuck = $held();
race_hold($admin, $jobs($stuck));
$run  = race_run($child, $db, ['block-timeout', $stuck, $sue, $uploads]);
$said = stream_get_contents($run['out']);
race_release($admin, [$run]);
pin('one that cannot get the jobs fails, not reads as done', [true, false, 2], [str_starts_with($said, 'threw'), ListingStore::blockedUnpaid($stuck), $queued($stuck)]);
ListingHoldJobs::queue($id, 3);
[$waiting, $out] = $raceOne($jobs($id), 'unblock', $id);
pin('Unblock waited, then it waits for payment again', [1, 'ok', false, 2], [$waiting, $out, ListingStore::blockedUnpaid($id), $queued($id)]);
$order = OrderStore::create($sue, 'fake', 1000000, 'USD', 5, ['_kind' => Order::KIND_LISTING, '_item' => $id, '_label' => 'Tee']);
[$waiting, $out] = $raceOne($jobs($id), 'paid', $id);
pin('a payment waited, then spent its credits and published it', [1, 'ok', 2, '1', null, 0], [$waiting, $out, Wallet::balance($sue), (string) $value("SELECT b_enabled FROM {$p}t_item WHERE pk_i_id = $id"),
    OrderStore::find($order->getId())->meta(OrderStore::PUBLISH_FAILED), $queued($id)]);
$id     = $held();
$order  = OrderStore::create($sue, 'fake', 1000000, 'USD', 5, ['_kind' => Order::KIND_LISTING, '_item' => $id, '_label' => 'Tee']);
[$waiting, $out] = $raceOne("UPDATE {$p}t_item_stats SET i_num_views = i_num_views + 1 WHERE fk_i_item_id = $id", 'paid', $id);
pin('so does a payment beside a page view', [1, 'ok', 4, '1'], [$waiting, $out, Wallet::balance($sue), (string) $value("SELECT b_enabled FROM {$p}t_item WHERE pk_i_id = $id")]);
$id     = $held();
$order  = OrderStore::create($sue, 'fake', 1000000, 'USD', 5, ['_kind' => Order::KIND_LISTING, '_item' => $id, '_label' => 'Tee']);
$admin->query("UPDATE {$p}t_item SET b_enabled = 0, b_active = 1 WHERE pk_i_id = $id");
$admin->query("INSERT INTO {$p}t_key_value (s_group, s_key, dt_created) VALUES ('listing.unpaid_block', '$id', UTC_TIMESTAMP())");
Billing::markPaid($order);
[$waiting, $out] = $raceOne($jobs($id), 'unblock', $id);
pin('Unblock of a paid one waited, then spent its credits and published it', [1, 'ok', 6, '1', 0], [$waiting, $out, Wallet::balance($sue), (string) $value("SELECT b_enabled FROM {$p}t_item WHERE pk_i_id = $id"), $queued($id)]);
array_map(static fn (string $k) => osc_delete_preference($k), array_keys($prices));
$admin->query("UPDATE {$p}t_billing_wallet SET i_balance = 0 WHERE fk_i_user_id = $sue");
$admin->query("DELETE FROM {$p}t_user_entitlement WHERE fk_i_user_id = $sue");

harness_section('a block that lands first wins over a payment');
$id = $listing(0);
$admin->query("UPDATE {$p}t_item SET b_enabled = 0, dt_first_pub_date = NULL WHERE pk_i_id = $id");
ListingHoldJobs::queue($id, 3);
[$waiting, $out] = $raceOne("UPDATE {$p}t_item SET b_active = 1 WHERE pk_i_id = $id", 'publish', $id);
pin('publish waited, then left the blocked listing alone', [1, 'false', '0'], [$waiting, $out, (string) $value("SELECT b_enabled FROM {$p}t_item WHERE pk_i_id = $id")]);
$id = $listing(0);
$admin->query("UPDATE {$p}t_item SET b_enabled = 0, dt_first_pub_date = NULL WHERE pk_i_id = $id");
ListingHoldJobs::queue($id, 3);
$order = OrderStore::create($sue, 'fake', 1000000, 'USD', 5, ['_kind' => Order::KIND_LISTING, '_item' => $id, '_label' => 'Tee']);
[$waiting, $out] = $raceOne(
    "UPDATE {$p}t_item SET b_active = 1 WHERE pk_i_id = $id",
    'paid',
    $id,
    "INSERT INTO {$p}t_key_value (s_group, s_key, dt_created) VALUES ('listing.unpaid_block', '$id', UTC_TIMESTAMP())"
);
pin('a payment beside a Block: the credits are kept and the order says why', [1, 'ok', 5, 'listing_blocked'], [$waiting, $out, Wallet::balance($sue),
    OrderStore::find($order->getId())->meta(OrderStore::PUBLISH_FAILED)['reason'] ?? null]);
Wallet::credit($sue, 15, Wallet::REASON_GRANT);
$id = $listing(1);
$admin->query("UPDATE {$p}t_item SET dt_pub_date = '2026-01-01 00:00:00' WHERE pk_i_id = $id");
[$waiting, $out] = $raceOne("UPDATE {$p}t_item SET b_enabled = 0 WHERE pk_i_id = $id", 'bump', $id);
pin('a bump waited, then took no credits', [1, 'false', 20], [$waiting, $out, Wallet::balance($sue)]);
$admin->query("UPDATE {$p}t_item SET b_enabled = 1 WHERE pk_i_id = $id");
[$waiting, $out] = $raceOne($touch($id), 'bump', $id);
pin('a bump of a live one waited, then took them', [1, 'ok', 15], [$waiting, $out, Wallet::balance($sue)]);

harness_section('a post counts its rate limit after it commits');
$posts = static fn (): string => (string) $value('SELECT COUNT(*) FROM ' . DB_TABLE_PREFIX . 't_item');
// At least five seconds left in the ten-second slice, so the first count and the child's land on one row.
while (time() % RateLimit::SLICE > RateLimit::SLICE - 6) {
    usleep(100000);
}
ActionThrottle::record('item_post', 60);
$before = (int) $posts();
[$waiting, $out] = $raceOne('UPDATE ' . $p . 't_rate_counter' . ' SET i_count = i_count + 1', 'post', $cat);
pin('the post waited on the held counter', 1, $waiting);
pin('and then succeeded', 'ok', $out);
pin('with its listing saved', $before + 1, (int) $posts());

exit(harness_result());
