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
 * The admin Listings screen and editor for a listing that waits for payment: its badge, the
 * "Waiting for payment" filter, "Publish without payment", and the notice when an old
 * Activate link is followed.
 * Usage: php tests/unit/listing/admin-items-held.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

use mindstellar\listing\ListingHoldJobs;

$admin = api_admin_boot('osc_admin_items_held');
$p     = DB_TABLE_PREFIX;

seed_locale($admin);
seed_currency($admin);
seed_country($admin, 'US', 'United States');
$cat = seed_category($admin, 'Cars', null, 'en_US', 1, 30);
$tom = seed_user($admin, 'tom', 'tom@example.test');
$adminId = api_admin_seed_admin($admin, 'boss');
foreach (['version' => OSCLASS_VERSION, 'admin_theme' => 'modern', 'enabled_users' => '1', 'language' => 'en_US', 'currency' => 'USD', 'moderate_items' => '-1'] as $k => $v) {
    osc_set_preference($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();

test_sign_in_admin($adminId);

/** The screen, with the admin signed in. */
final class HeldItemsScreen extends CAdminItems
{
    use StopsAtRedirect;

    /** The page is not drawn: its template declares a function, so it can be drawn once a process. */
    public function doView($view)
    {
    }
}

/** One request to the screen. */
function drive(string $action, array $query = array(), bool $token = true): array
{
    $sent = test_admin_request(static fn () => (new HeldItemsScreen())->doModel(), 'items', $action, array(), $query, $token);
    $GLOBALS['redirects'] = $sent['redirect'] === '' ? array() : array($sent['redirect']);

    return array('flashes' => $sent['messages'], 'aData' => __get('aData'), 'filterChips' => __get('filterChips'), 'statusUrls' => __get('statusUrls'));
}

$live    = seed_item($admin, $cat, $tom, 'Live one');
$blocked = seed_item($admin, $cat, $tom, 'Blocked one');
$held    = seed_item($admin, $cat, $tom, 'Held one');
$admin->query("UPDATE {$p}t_item SET b_enabled = 0 WHERE pk_i_id = {$blocked}");
$admin->query("UPDATE {$p}t_item SET b_enabled = 0, b_active = 0, dt_first_pub_date = NULL, dt_expiration = DATE_ADD(NOW(), INTERVAL 7 DAY) WHERE pk_i_id = {$held}");
ListingHoldJobs::queue($held, 7);

$posted = 0;
osc_add_hook('posted_item', static function () use (&$posted): void {
    $posted++;
});
$row   = static fn (int $id): array => $admin->query("SELECT b_enabled, b_active, dt_first_pub_date IS NULL AS blank FROM {$p}t_item WHERE pk_i_id = {$id}")->fetch_assoc();
$state = static fn (int $id): string => implode('/', array_map('strval', $row($id)));
$cells = static function (array $aData): array {
    $out = array();
    foreach ($aData['aRows'] ?? array() as $r) {
        $out[] = $r;
    }

    return $out;
};
$ids = static function (array $aData) use ($cells): array {
    $found = array();
    foreach ($cells($aData) as $r) {
        if (preg_match('/value="(\d+)"/', (string) ($r['bulkactions'] ?? ''), $m)) {
            $found[] = (int) $m[1];
        }
    }
    sort($found);

    return $found;
};
$rowFor = static function (array $aData, int $id) use ($cells): string {
    foreach ($cells($aData) as $r) {
        if (str_contains((string) ($r['bulkactions'] ?? ''), 'value="' . $id . '"')) {
            return implode(' ', array_map('strval', $r));
        }
    }

    return '';
};

pin('the admin address has no index.php unless asked for', array('http://localhost/oc-admin/', 'http://localhost/oc-admin/index.php'), array(osc_admin_base_url(), osc_admin_base_url(true)));

harness_section('the list');
$all = drive('')['aData'];
$heldRow    = $rowFor($all, $held);
$blockedRow = $rowFor($all, $blocked);
pin('the held row reads Waiting for payment', true, str_contains($heldRow, 'Waiting for payment') && !str_contains($heldRow, 'Blocked'));
pin('the blocked row still reads Blocked', true, str_contains($blockedRow, 'Blocked') && !str_contains($blockedRow, 'Waiting for payment'));
pin('the held row offers publish_free and no Activate or Unblock', [true, false, false], [
    str_contains($heldRow, 'action=publish_free'),
    str_contains($heldRow, 'value=ACTIVE'),
    str_contains($heldRow, 'value=ENABLE'),
]);
pin('the blocked row offers Deactivate and Unblock, the live row Deactivate and Block', [true, true, true, true], [
    (bool) preg_match('#<a href="[^"]*\?page=items&amp;action=status&amp;id=' . $blocked . '&amp;[^"]*&amp;value=INACTIVE">Deactivate</a>#', $blockedRow),
    (bool) preg_match('#<a href="[^"]*\?page=items&amp;action=status&amp;id=' . $blocked . '&amp;[^"]*&amp;value=ENABLE">Unblock</a>#', $blockedRow),
    str_contains($rowFor($all, $live), '&amp;value=INACTIVE">Deactivate</a>'),
    str_contains($rowFor($all, $live), '&amp;value=DISABLE">Block</a>'),
]);
check('the held link is the publish_free action for that row', (bool) preg_match('#<a href="[^"]*\?page=items&amp;action=publish_free&amp;id=' . $held . '&amp;[^"]+">Publish without payment</a>#', $heldRow));
pin('the filter returns only the held listing', array($held), $ids(drive('', array('status' => 'unpaid'))['aData']));
pin('the raw Block filter is untouched: both rows', array($blocked, $held), $ids(drive('', array('b_enabled' => '0'))['aData']));

harness_section('active filters');
$chips = drive('', array('status' => 'unpaid', 'catId' => (string) $cat, 'b_enabled' => '0', 'iDisplayLength' => '25'))['filterChips'];
pin('each applied filter is a chip, the status tab is not', array('Category: Cars', 'Block: ON'), array_map(static fn (array $c): string => $c['label'] . ': ' . $c['value'], $chips));
check('removing a chip keeps the tab, the page length and the other filter', str_contains($chips[0]['url'], 'status=unpaid') && str_contains($chips[0]['url'], 'iDisplayLength=25')
    && str_contains($chips[0]['url'], 'b_enabled=0') && !str_contains($chips[0]['url'], 'catId'));
pin('no filters, no chips', array(), drive('', array('status' => 'unpaid'))['filterChips']);
$loc = ItemsDataTable::filterChips(array('countryId' => 'US', 'region' => 'Texas', 'regionId' => '4', 'city' => 'Austin', 'cityId' => '9'));
check('dropping the country drops its region and city', !str_contains($loc[0]['url'], 'region') && !str_contains($loc[0]['url'], 'city'));

$urls = drive('', array('sSearch' => 'bike', 'catId' => (string) $cat, 'iDisplayLength' => '25'))['statusUrls'];
check('the Waiting for payment chip keeps the search and filters', is_array($urls) && str_contains($urls['unpaid'], 'status=unpaid')
    && str_contains($urls['unpaid'], 'sSearch=bike') && str_contains($urls['unpaid'], 'catId=' . $cat) && str_contains($urls['unpaid'], 'iDisplayLength=25'));
check('the All chip keeps them and drops the status', is_array($urls) && str_contains($urls[''], 'sSearch=bike') && !str_contains(drive('', array('status' => 'unpaid', 'sSearch' => 'bike'))['statusUrls'][''] ?? 'status=', 'status='));

harness_section('Publish without payment');
$bank = \mindstellar\billing\OrderStore::create($tom, 'offline', 2000000, 'USD', 5, array('_kind' => \mindstellar\billing\Order::KIND_LISTING, '_item' => $held));
\mindstellar\billing\OrderStore::linkListing($held, $bank->getId(), time() + 86400);
$page = drive('publish_free', array('id' => $held));
pin("the seller's pending order is cancelled and unlinked", [\mindstellar\billing\Order::STATUS_CANCELLED, null], [\mindstellar\billing\OrderStore::find($bank->getId())->getStatus(), \mindstellar\billing\OrderStore::listingOrder($held)]);
$log  = $admin->query("SELECT s_who FROM {$p}t_log WHERE s_section = 'item' AND s_action = 'publish' AND fk_i_id = {$held}")->fetch_assoc();
pin('the listing is live, one posted_item, logged as the admin', ['1/1/0', 1, 'admin'], array($state($held), $posted, $log['s_who'] ?? null));
pin('with no referrer it goes back to the listings list', array('http://localhost/oc-admin/index.php?page=items'), $GLOBALS['redirects']);
check('the flash says it is published and the seller was not charged', in_array('ok:The listing is published; the seller was not charged', $page['flashes'], true));
pin('no ledger row', 0, (int) $admin->query("SELECT COUNT(*) FROM {$p}t_billing_ledger")->fetch_row()[0]);
$exp = strtotime((string) $admin->query("SELECT dt_expiration FROM {$p}t_item WHERE pk_i_id = {$held}")->fetch_row()[0]);
check('it runs about 30 days from now', abs($exp - (time() + 30 * 86400)) < 3600);

$page = drive('publish_free', array('id' => $held));
check('again: not waiting for payment, nothing changes', in_array('error:The listing is not waiting for payment', $page['flashes'], true) && $posted === 1);
// Old dates, so a publish that slipped past the guards would change the row and report success.
$admin->query("UPDATE {$p}t_item SET b_enabled = 1, b_active = 1, dt_pub_date = '2020-01-01 00:00:00', dt_first_pub_date = '2020-01-01 00:00:00' WHERE pk_i_id = {$live}");
$page = drive('publish_free', array('id' => $live));
check('a live listing: the same notice', in_array('error:The listing is not waiting for payment', $page['flashes'], true) && $posted === 1);
pin('...and its dates are untouched', '2020-01-01 00:00:00', $admin->query("SELECT dt_first_pub_date FROM {$p}t_item WHERE pk_i_id = {$live}")->fetch_row()[0]);
$before = seed_item($admin, $cat, $tom, 'Published before');
$admin->query("UPDATE {$p}t_item SET b_enabled = 0, b_active = 0, dt_pub_date = '2020-01-01 00:00:00', dt_first_pub_date = '2020-01-01 00:00:00' WHERE pk_i_id = {$before}");
$page = drive('publish_free', array('id' => $before));
check('an off listing published before: the same notice', in_array('error:The listing is not waiting for payment', $page['flashes'], true) && $posted === 1);
pin('...and it stays off', '0/0/0', $state($before));

$held2 = seed_item($admin, $cat, $tom, 'Held two');
$admin->query("UPDATE {$p}t_item SET b_enabled = 0, b_active = 0, dt_first_pub_date = NULL WHERE pk_i_id = {$held2}");
ListingHoldJobs::queue($held2, 7);
$held3 = seed_item($admin, $cat, $tom, 'Held three');
$admin->query("UPDATE {$p}t_item SET b_enabled = 0, b_active = 0, dt_first_pub_date = NULL WHERE pk_i_id = {$held3}");
ListingHoldJobs::queue($held3, 7);
$page = drive('publish_free', array('id' => $held3), false);
pin('a post without a token is refused: nothing is published', ['0/0/1', 1], [$state($held3), $posted]);
pin('...with the real message, back to the admin home', [['error:Probable invalid request.'], [osc_admin_base_url(true)]], [$page['flashes'], $GLOBALS['redirects']]);
$page = drive('publish_free', array('id' => $held3));
pin('with the token it publishes', ['1/1/0', 2], [$state($held3), $posted]);

harness_section('an old Activate link');
$page = drive('status', array('id' => $held2, 'value' => 'ACTIVE'));
check('says it is waiting for payment', (bool) array_filter($page['flashes'], static fn ($f) => str_contains($f, 'waiting for payment')), json_encode($page['flashes']) . ($page['threw'] ? $page['threw']->getMessage() : ''));
pin('the row stays held', '0/0/1', $state($held2));

harness_section('the editor');
drive('item_edit', array('id' => $held2));
$pills = __get('itemStatus');
$moves = __get('itemActions');
pin('first pill is unpaid', 'unpaid', $pills[0][0] ?? null);
pin('one routine move: Publish without payment', array('Publish without payment'), array_column($moves['routine'], 'label'));
pin('the danger moves are Block and spam', array(osc_mode_text('Block listing', 'Block product'), 'Mark as spam'), array_column($moves['danger'], 'label'));
pin('it shows no publish date, only that it waits for payment', 'Waiting for payment', __get('itemFacts')['published'] ?? null);
drive('status', array('id' => $held2, 'value' => 'DISABLE'));
drive('item_edit', array('id' => $held2));
pin('blocked: no Activate or Deactivate, only premium', array('Mark as premium'), array_column(__get('itemActions')['routine'], 'label'));
$page = drive('status', array('id' => $held2, 'value' => 'ENABLE'));
check('Unblock says it waits for payment again', (bool) array_filter($page['flashes'], static fn ($f) => str_starts_with($f, 'warning:') && str_contains($f, 'waits for payment again')), json_encode($page['flashes']));
drive('item_edit', array('id' => $live));
$moves = __get('itemActions');
pin('a live listing keeps Deactivate, Mark as premium, Block listing, Mark as spam', array('Deactivate', 'Mark as premium', osc_mode_text('Block listing', 'Block product'), 'Mark as spam'), array_merge(array_column($moves['routine'], 'label'), array_column($moves['danger'], 'label')));
pin('and its first pill is active', 'active', __get('itemStatus')[0][0] ?? null);
pin('a live listing shows its publish date', osc_format_date('2020-01-01 00:00:00'), __get('itemFacts')['published'] ?? null);

harness_section('off with its category');
$closed = seed_category($admin, 'Closed', null, 'en_US', 0);
$inside = seed_item($admin, $closed, $tom, 'In a closed category', 10, 1, 0);
drive('item_edit', array('id' => $inside));
pin('the first pill is blocked and names the category', array('blocked', 'Off: its category is switched off'), __get('itemStatus')[0] ?? null);
pin('the editor offers Block, not Unblock', array(osc_mode_text('Block listing', 'Block product'), 'Mark as spam'), array_column(__get('itemActions')['danger'], 'label'));
drive('status', array('id' => $inside, 'value' => 'DISABLE'));
drive('item_edit', array('id' => $inside));
pin('blocked there, the pill reads Blocked and the editor offers Unblock', array('Blocked', osc_mode_text('Unblock listing', 'Unblock product')), array(__get('itemStatus')[0][1] ?? null, __get('itemActions')['danger'][0]['label'] ?? null));
$page = drive('status', array('id' => $inside, 'value' => 'ENABLE'));
$spam = seed_item($admin, $cat, $tom, 'Spam that waits', enabled: 0);
\mindstellar\moderation\ListingApproval::await($spam);
$admin->query("UPDATE {$p}t_item SET b_spam = 1 WHERE pk_i_id = {$spam}");
pin('Unblock says why it stays off', array('warning:The listing stays off: its category is switched off.'), $page['flashes']);
pin('and it is off', '0/1/0', $state($inside));
drive('item_edit', array('id' => $spam));
pin('spam that waits for approval keeps its pill and offers Approve', array('spam', 'Approve'), array(__get('itemStatus')[0][0] ?? null, __get('itemActions')['danger'][0]['label'] ?? null));

harness_section('the mark on Approve in the editor');
$wait = seed_item($admin, $cat, $tom, 'Waits', enabled: 0);
\mindstellar\moderation\ListingApproval::await($wait);
$stopped = seed_item($admin, $cat, $tom, 'Stopped', enabled: 0);
$marks = array();
foreach (array($wait, $spam, $stopped) as $id) {
    drive('item_edit', array('id' => $id));
    $marks[] = __get('itemActions')['danger'][0]['attrs']['data-awaits-approval'] ?? null;
}
pin('a waiting listing has it, spam too, and a blocked one does not', array('1', '1', null), $marks);

exit(harness_result());
