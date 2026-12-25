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
 * A seller cannot edit a blocked listing or its photos, with or without an account, only delete it. The admin can.
 * A listing that is off for another reason keeps its own rules, and a Block made while the category is off stays.
 *
 * Usage:  php tests/models/listing/listing-blocked-no-edit.php      (standalone, own scratch database)
 *         php tests/run-models.php listing-blocked-no-edit  (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}
ob_start();
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once ABS_PATH . 'oc-includes/osclass/gui/page-fn.php';

use mindstellar\auth\Actor;
use mindstellar\billing\Billing;
use mindstellar\billing\Feature;
use mindstellar\billing\Wallet;
use mindstellar\category\CategoryService;
use mindstellar\exception\ForbiddenException;
use mindstellar\listing\ListingInput;
use mindstellar\listing\ListingOffReasons;
use mindstellar\listing\ListingPolicy;
use mindstellar\listing\ListingService;
use mindstellar\listing\PhotoService;
use mindstellar\listing\SellerRow;
use mindstellar\model\KeyValue;
use mindstellar\moderation\ListingApproval;
use mindstellar\moderation\ListingModeration;
use mindstellar\user\AccountService;

$admin = api_admin_boot('osc_models_listing_blocked_no_edit');
scratchdb_pin_site_mode($admin, 'classifieds');
$p = DB_TABLE_PREFIX;

/** The real listing controller with the template only named. */
final class BlockedEditItem extends CWebItem
{
    use StopsAtRedirect;

    public function doView($file)
    {
        $GLOBALS['view'] = $file;
    }
}

seed_locale($admin);
seed_currency($admin);
seed_country($admin, 'US', 'United States');
$cat   = seed_category($admin, 'Lamps', seed_category($admin, 'Home'));
$owner = seed_user($admin, 'olga', 'olga@example.test');
$boss  = Actor::admin(api_admin_seed_admin($admin, 'boss'), '10.0.0.9');
foreach (['enabled_users' => '1', 'moderate_items' => '-1', 'moderate_admin_edit' => '1', 'items_wait_time' => '0', 'language' => 'en_US',
    'numImages@items' => '9', 'enableField#images@items' => '1', 'billing_enabled' => '1', 'billing_credits_enabled' => '1',
    'billing_bump_enabled' => '1', 'billing_bump_credits' => '5'] as $k => $v) {
    Preference::getInstance()->replace($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
$_SERVER['REMOTE_ADDR'] = '10.0.0.9';

$col      = static fn (string $sql) => $admin->query($sql)->fetch_row()[0] ?? null;
$secret   = static fn (int $id): string => (string) $col("SELECT s_secret FROM {$p}t_item WHERE pk_i_id = $id");
$title    = static fn (int $id): string => (string) $col("SELECT s_title FROM {$p}t_item_description WHERE fk_i_item_id = $id");
$moderate = static fn (string $action, int $id): bool => ListingModeration::make()->apply($action, $id, 1, '');
$form     = static fn (int $id): array => [
    'id' => (string) $id, 'secret' => $secret($id), 'catId' => (string) $cat, 'countryId' => 'US', 'country' => 'United States', 'region' => 'Texas',
    'city' => 'Austin', 'title' => ['en_US' => 'Changed lamp'], 'description' => ['en_US' => 'A lamp with another text than before.'],
    'price' => '12', 'contactName' => 'Olga', 'contactEmail' => 'olga@example.test',
];
/** One request as $as: a user id, or null for a guest. */
$request = static function (?int $as, array $get, ?array $post = null, ?callable $run = null): array {
    test_sign_in_user($as === null ? null : User::getInstance()->findByPrimaryKey($as));
    $GLOBALS['view'] = null;

    return test_public_request($run ?? static fn () => (new BlockedEditItem())->doModel(), $get, $post) + ['view' => $GLOBALS['view']];
};
$refused = 'warning:' . ListingPolicy::changeRefusal(ListingPolicy::BLOCKED);

foreach (['a signed-in seller' => $owner, 'a guest with the edit link' => null] as $who => $as) {
    harness_section("$who and a blocked listing");
    $id    = seed_item($admin, $cat, $as, 'Old lamp');
    $photo = seed_photo($admin, $id, ['s_name' => 'abc123']);
    $home  = $as === null ? osc_home_url() : osc_user_list_items_url();
    $link  = ['page' => 'item', 'action' => 'item_edit', 'id' => $id, 'secret' => $secret($id)];
    pin('the form opens while it is live', ['', true], [$request($as, $link)['redirect'], $GLOBALS['view'] !== null]);
    $moderate('disable', $id);
    test_record_mail();
    $r = $request($as, $link);
    pin('blocked, the form sends them back and says why', [$home, [$refused], null], [$r['redirect'], $r['messages'], $r['view']]);
    $r = $request($as, ['page' => 'item', 'action' => 'item_edit_post'], $form($id));
    pin('so does a save of a form opened before', [$home, [$refused], 'Old lamp'], [$r['redirect'], $r['messages'], $title($id)]);
    $r = $request($as, ['page' => 'item', 'action' => 'deleteResources', 'id' => $photo, 'item' => $id, 'code' => 'abc123', 'secret' => $secret($id)]);
    pin('a photo cannot be deleted', '1', $col("SELECT COUNT(*) FROM {$p}t_resource WHERE pk_i_id = $photo"));
    pin('no mail went out and it stays blocked', [[], '0', null], [TestMailer::$sent, $col("SELECT b_enabled FROM {$p}t_item WHERE pk_i_id = $id"), ListingApproval::why($id)]);
    $r = $request($as, ['page' => 'item', 'action' => 'item_delete', 'id' => $id, 'secret' => $secret($id)]);
    pin('they can delete it', '0', $col("SELECT COUNT(*) FROM {$p}t_item WHERE pk_i_id = $id"));
}

harness_section('the services refuse it too');
$seller = Actor::user($owner, '10.0.0.9');
$id     = seed_item($admin, $cat, $owner, 'Old lamp');
$photo  = seed_photo($admin, $id, ['s_name' => 'abc123']);
$edit   = static fn (int $id, Actor $actor) => (new ListingService())->update(ListingInput::fromArray($form($id), $actor, false), $actor);
$reason = static function (callable $work): string {
    try {
        $work();
    } catch (ForbiddenException $e) {
        return $e->reason();
    }

    return 'allowed';
};
$moderate('disable', $id);
pin('text, a new photo and a deleted photo', array_fill(0, 3, ForbiddenException::LISTING_BLOCKED), [
    $reason(static fn () => $edit($id, $seller)),
    $reason(static fn () => (new PhotoService())->add($id, ['name' => [], 'type' => [], 'tmp_name' => [], 'error' => [], 'size' => []], $seller)),
    $reason(static fn () => (new PhotoService())->delete($photo, $id, $seller)),
]);
pin('the admin edits it', ['allowed', 'Changed lamp'], [$reason(static fn () => $edit($id, $boss)), $title($id)]);
$moderate('enable', $id);
$block = static function () use (&$block, $moderate, $id): void {
    osc_remove_hook('pre_item_edit', $block);
    $moderate('disable', $id);
};
osc_add_hook('pre_item_edit', $block);
$admin->query("UPDATE {$p}t_item_description SET s_title = 'Old lamp' WHERE fk_i_item_id = $id");
pin('blocked while the save runs, it is refused and nothing is kept', [ForbiddenException::LISTING_BLOCKED, 'Old lamp'], [$reason(static fn () => $edit($id, $seller)), $title($id)]);

harness_section('off for another reason: the rules of today');
$may    = static fn (int $id): string => ListingPolicy::mayEdit($id, $seller);
$states = [
    'waiting for the admin'         => static fn (int $id) => ListingApproval::await($id),
    'an edit waiting for the admin' => static fn (int $id) => ListingApproval::await($id, ListingApproval::EDIT),
    'unpaid'                        => static fn (int $id) => $admin->query("UPDATE {$p}t_item SET b_active = 0, dt_first_pub_date = NULL WHERE pk_i_id = $id"),
];
foreach ($states as $what => $make) {
    $id = seed_item($admin, $cat, $owner, 'Lamp', 10.0, 1, 0);
    $make($id);
    pin($what, ListingPolicy::ALLOWED, $may($id));
}
$unconfirmed = seed_item($admin, $cat, $owner, 'Lamp', 10.0, 0);
ListingApproval::await($unconfirmed, ListingApproval::VALIDATE);
pin('waiting for its e-mail link', ListingPolicy::ALLOWED, $may($unconfirmed));
$spam = seed_item($admin, $cat, $owner, 'Lamp');
$moderate('spam', $spam);
pin('spam', ListingPolicy::ALLOWED, $may($spam));
$expired = seed_item($admin, $cat, $owner, 'Lamp');
$admin->query("UPDATE {$p}t_item SET dt_expiration = '2020-01-01 00:00:00' WHERE pk_i_id = $expired");
pin('expired', ListingPolicy::ALLOWED, $may($expired));
$ofAccount = seed_item($admin, $cat, $owner, 'Lamp');
(new AccountService())->disable($owner, $boss);
pin('its owner\'s account is blocked', ListingPolicy::ALLOWED, $may($ofAccount));
(new AccountService())->enable($owner, $boss);

harness_section('a Block while the category is off');
$switch  = static fn (bool $on) => CategoryService::make()->setEnabled($cat, $on, (array) $admin->query("SELECT * FROM {$p}t_category WHERE pk_i_id = $cat")->fetch_assoc());
$enabled = static fn (int $id): string => (string) $col("SELECT b_enabled FROM {$p}t_item WHERE pk_i_id = $id");
$free    = seed_item($admin, $cat, $owner, 'Lamp');
$byRow   = seed_item($admin, $cat, $owner, 'Lamp');
$byFlag  = seed_item($admin, $cat, $owner, 'Lamp');
$undone  = seed_item($admin, $cat, $owner, 'Lamp');
$switch(false);
pin('off with its category only, the seller edits it', ['0', ListingPolicy::ALLOWED], [$enabled($free), $may($free)]);
check('Block is a change', $moderate('disable', $byRow));
pin('and so is the blocked flag', ['disable'], ListingModeration::make()->applyFlags($byFlag, ['blocked' => true], 1, ''));
$moderate('disable', $undone);
pin('the seller cannot edit them', [ListingPolicy::BLOCKED, ListingPolicy::BLOCKED], [$may($byRow), $may($byFlag)]);
$moderate('enable', $undone);
pin('Unblock removes the mark', null, (new KeyValue())->get(ListingOffReasons::GROUP, (string) $undone));
$switch(true);
pin('the category comes back: only the blocked ones stay off', ['1', '0', '0', '1'], [$enabled($free), $enabled($byRow), $enabled($byFlag), $enabled($undone)]);
pin('and they are still blocked', [ListingPolicy::BLOCKED, ListingPolicy::BLOCKED], [$may($byRow), $may($byFlag)]);

harness_section('a listing moved out of a switched-off category');
$other = seed_category($admin, 'Chairs', seed_category($admin, 'Rooms'));
$hold  = static function (string $value): void {
    osc_set_preference('moderate_admin_edit', $value, 'osclass', 'BOOLEAN');
    osc_reset_preferences();
};
$move = static function (Actor $actor, ?callable $before = null) use ($admin, $cat, $owner, $form, $other, $switch, $enabled): array {
    $id = seed_item($admin, $cat, $owner, 'Lamp');
    $switch(false);
    if ($before !== null) {
        $before($id);
    }
    (new ListingService())->update(ListingInput::fromArray(['catId' => (string) $other] + $form($id), $actor, false), $actor);
    $switch(true);

    return [$enabled($id), ListingApproval::why($id)];
};
$hold('0');
pin('it goes live, by the seller or the admin', [['1', null], ['1', null]], [$move($seller), $move($boss)]);
pin('a blocked one the admin moves stays blocked', ['0', null], $move($boss, static fn (int $id) => $moderate('disable', $id)));
$hold('1');
pin('with edits held it waits', ['0', ListingApproval::EDIT], $move($seller));

harness_section('credits');
Wallet::credit($owner, 50, Wallet::REASON_GRANT);
osc_register_billing_item_upgrades();
$buy = static fn (int $id): array => $request($owner, ['page' => 'billing', 'action' => 'upgrade'], ['itemId' => $id, 'feature' => 'item.bump'], static fn () => (new class () extends CWebBilling {
    use StopsAtRedirect;
})->doModel());
pin('a bump of a blocked listing is refused and costs nothing', [['warning:' . _m('This listing is blocked. You cannot promote it.')], 50], [$buy($byRow)['messages'], Wallet::balance($owner)]);
$admin->query("UPDATE {$p}t_item SET dt_pub_date = '2026-01-01 00:00:00' WHERE pk_i_id = $free");
$buy($free);
pin('a live one is bumped', 45, Wallet::balance($owner));

$state = static function (string $columns) use ($admin, $cat, $owner, $p): int {
    $id = seed_item($admin, $cat, $owner, 'Lamp');
    $admin->query("UPDATE {$p}t_item SET dt_pub_date = '2026-01-01 00:00:00', $columns WHERE pk_i_id = $id");

    return $id;
};
$notLive = [
    'waiting' => $state('b_enabled = 0'),
    'not validated' => $state('b_active = 0'),
    'spam' => $state('b_spam = 1'),
    'expired' => $state("dt_expiration = '2026-01-02 00:00:00'"),
    'unpaid' => $state('b_enabled = 0, b_active = 0, dt_first_pub_date = NULL'),
];
ListingApproval::await($notLive['waiting'], ListingApproval::POST);
$text = 'warning:' . _m('This listing is not live. You can promote it when it is live.');
foreach ($notLive as $name => $id) {
    pin("a bump of one that is not live is refused: $name", [[$text], 45], [$buy($id)['messages'], Wallet::balance($owner)]);
}
$offers = static fn (int $id): array => osc_item_upgrade_offers(Item::getInstance()->findByPrimaryKey($id));
test_sign_in_user(User::getInstance()->findByPrimaryKey($owner));
$live = $state('b_active = 1');
pin('the buttons follow the same rule', [true] + array_fill(1, 5, false), array_map(static fn (int $id): bool => $offers($id) !== [], [$live, ...array_values($notLive)]));

$sold = [];
osc_register_billing_feature('test.files', [
    'label' => 'Files', 'consumes' => Feature::CONSUMES_QUANTITY, 'scope' => Feature::SCOPE_ITEM, 'price' => 2,
    'apply' => static function (int $userId, array $ctx) use (&$sold): bool {
        $sold[] = $ctx['itemId'];

        return true;
    },
]);
$spend = static fn (int $id, string $feature = 'test.files'): bool => Billing::spend($owner, $feature, ['itemId' => $id, 'ref_type' => 'item', 'ref_id' => $id]);
pin('a plugin upgrade is sold for one that waits, is expired or unpaid', [true, true, true, 39], [
    $spend($notLive['waiting']), $spend($notLive['expired']), $spend($notLive['unpaid']), Wallet::balance($owner)]);
pin('but not for a blocked one, or spam', [false, false, 3, 39], [$spend($byRow), $spend($notLive['spam']), count($sold), Wallet::balance($owner)]);
pin('spend() itself refuses a bump of one that is not live', [false, 39], [$spend($notLive['expired'], 'item.bump'), Wallet::balance($owner)]);
$racing = $live;
osc_add_filter('billing_feature_price', static function ($price) use (&$racing, $moderate) {
    if ($racing !== null) {
        [$id, $racing] = [$racing, null];
        $moderate('disable', $id);
    }

    return $price;
});
pin('a listing blocked while the seller pays takes no credits', [['warning:' . _m('This listing is blocked. You cannot promote it.')], 39], [$buy($live)['messages'], Wallet::balance($owner)]);

harness_section('the seller\'s list');
$row = static function (int $id) use ($owner): string {
    test_sign_in_user(User::getInstance()->findByPrimaryKey($owner));
    View::getInstance()->_exportVariableToView('items', [Item::getInstance()->findByPrimaryKey($id)]);

    return html_of(static fn () => osc_gui_listing_list('dashboard', true));
};
$shown = static function (string $html): array {
    preg_match('~<span class="oe-badge [^"]*">([^<]*)</span>~', $html, $m);

    return [$m[1] ?? '', str_contains($html, 'item_edit'), str_contains($html, 'item_delete')];
};
$waiting = seed_item($admin, $cat, $owner, 'Lamp', 10.0, 1, 0);
ListingApproval::await($waiting, ListingApproval::EDIT);
$unsure = seed_item($admin, $cat, $owner, 'Lamp', 10.0, 0);
ListingApproval::await($unsure, ListingApproval::VALIDATE);
pin('blocked: no Edit, but Delete', ['Blocked', false, true], $shown($row($byRow)));
pin('waiting for the admin', ['Awaiting review', true, true], $shown($row($waiting)));
pin('waiting for its e-mail link', ['Awaiting validation', true, true], $shown($row($unsure)));
$shut   = seed_category($admin, 'Shades', seed_category($admin, 'Attic'));
$inShut = seed_item($admin, $shut, $owner, 'Lamp');
CategoryService::make()->setEnabled($shut, false, (array) $admin->query("SELECT * FROM {$p}t_category WHERE pk_i_id = $shut")->fetch_assoc());
pin('off with its category: it says so and keeps Edit', ['Not shown: its category is switched off', true, true], $shown($row($inShut)));
$own = static function (int $id): array {
    $item = Item::getInstance()->findByPrimaryKey($id);
    $mine = ['status' => ['label' => 'Blocked', 'class' => 'danger', 'icon' => 'ban']];

    return [
        osc_apply_filter('listing_row_badges', $mine, $item, 'user_items')['status']['label'],
        isset(osc_apply_filter('listing_row_actions', ['edit' => ['label' => 'Edit', 'url' => 'e']], $item, 'user_items')['edit']),
    ];
};
pin(
    'a theme that draws its own rows gets the reason and the right Edit from the filters',
    [['Blocked', false], ['Awaiting review', true], ['Not shown: its category is switched off', true]],
    [$own($byRow), $own($waiting), $own($inShut)]
);
$notice = static function (int $id): array {
    Session::getInstance()->_dropMessage('pubMessages');
    (new ReflectionMethod(CWebItem::class, 'flashStatusNotice'))->invoke((new ReflectionClass(CWebItem::class))->newInstanceWithoutConstructor(), (array) Item::getInstance()->findByPrimaryKey($id));
    $queued = Session::getInstance()->_getMessage('pubMessages');
    Session::getInstance()->_dropMessage('pubMessages');

    return is_array($queued) ? array_column($queued, 'msg') : [];
};
pin('its page says the same, a blocked one\'s that it is blocked', [['Not shown: its category is switched off'], ['The listing has been blocked or is awaiting moderation from the admin']], [$notice($inShut), $notice($byRow)]);
$blockedRows = [];
for ($i = 0; $i < 8; $i++) {
    $blockedRows[] = seed_item($admin, $cat, $owner, 'Lamp');
    $moderate('disable', end($blockedRows));
}
$blockedRows = array_map(static fn (int $id) => Item::getInstance()->findByPrimaryKey($id), $blockedRows);
$list = static function (int $n) use ($blockedRows): void {
    (new ReflectionProperty(SellerRow::class, 'reasons'))->setValue(null, []);
    View::getInstance()->_exportVariableToView('items', array_slice($blockedRows, 0, $n));
    html_of(static fn () => osc_gui_listing_list('dashboard', true));
};
// Once first, so what the request caches is not counted.
$list(8);
harness_assert_no_n_plus_1('the list reads why its rows are off once, not per row', $list);

$result = harness_result();
ob_end_flush();
exit($result);
