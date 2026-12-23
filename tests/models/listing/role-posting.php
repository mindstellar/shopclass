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
 * Shop mode: a user posting as a held role that posts products adds a product, disabled and outside core's
 * approval list, and edits only their own. Every other non-admin, and the public form, is refused; the
 * owner's plain edit and delete are closed. Classifieds mode ignores the role.
 *
 * Usage:  php tests/models/listing/role-posting.php     (standalone, own scratch database)
 *         php tests/run-models.php role-posting         (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/role-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

use mindstellar\auth\Actor;
use mindstellar\billing\CartPricer;
use mindstellar\boot\CoreServices;
use mindstellar\container\Container;
use mindstellar\exception\ForbiddenException;
use mindstellar\exception\RefusedException;
use mindstellar\form\FormSettings;
use mindstellar\listing\event\ListingEnabling;
use mindstellar\listing\form\ListingForm;
use mindstellar\listing\ListingInput;
use mindstellar\listing\ListingPolicy;
use mindstellar\listing\ListingService;
use mindstellar\listing\ListingStore;
use mindstellar\listing\PhotoService;
use mindstellar\listing\VariantStore;
use mindstellar\moderation\ListingApproval;
use mindstellar\moderation\ListingModeration;
use mindstellar\moderation\ListingReviewQuery;
use mindstellar\user\AccountService;
use mindstellar\user\role\RolePolicy;
use mindstellar\user\role\RoleService;
use mindstellar\user\role\UserRoleStore;

$admin = api_admin_boot('osc_models_roles2_t6');
scratchdb_pin_site_mode($admin, 'shop');
$p = DB_TABLE_PREFIX;
seed_locale($admin);
seed_currency($admin);
seed_country($admin, 'US', 'United States');
$cat = seed_category($admin, 'Baking', seed_category($admin, 'Courses'));
foreach ([
    'currency'                     => 'USD',
    'enableField#f_price@items'    => '1',
    'moderate_items'               => '0',
    'logged_user_item_validation'  => '0',
    'moderate_admin_post'          => '1',
    'moderate_admin_edit'          => '1',
    'notify_new_item'              => '1',
    'items_wait_time'              => '0',
    'description_character_length' => '5000',
    'language'                     => 'en_US',
] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
const T6_IP = '192.0.2.81';
$_SERVER['REMOTE_ADDR'] = T6_IP;

$teacher  = seed_user($admin, 'tess', 'tess@example.test');
$other    = seed_user($admin, 'otto', 'otto@example.test');
$employer = seed_user($admin, 'emma', 'emma@example.test');
$asked    = seed_user($admin, 'abe', 'abe@example.test');
$refused  = seed_user($admin, 'rex', 'rex@example.test');
$taken    = seed_user($admin, 'tim', 'tim@example.test');
$blocked  = seed_user($admin, 'bob', 'bob@example.test', 1, 0);
$waiting  = seed_user($admin, 'una', 'una@example.test', 0, 1);
$banned   = seed_user($admin, 'ben', 'ben@banned.test');
$store    = new UserRoleStore();
foreach ([$teacher, $other, $taken, $blocked, $waiting, $banned] as $id) {
    $store->put($id, 'teacher', 'held', null, '2026-12-01 10:00:00');
}
$store->put($employer, 'employer', 'held', null, '2026-12-01 10:00:00');
$store->put($asked, 'teacher', 'asked', 'Please', '2026-12-01 10:00:00');
$store->put($refused, 'teacher', 'refused', 'No', '2026-12-01 10:00:00');
$admin->query("INSERT INTO {$p}t_ban_rule (s_name, s_ip, s_email) VALUES ('ip', '192.0.2.99', ''), ('mail', '', '*@banned.test')");
role_kit_load();
$policy = static fn (): RolePolicy => Container::root()->get(RolePolicy::class);

$fired = ['posted_item' => 0, 'hook_email_admin_new_item' => 0, 'hook_email_item_validation' => 0];
foreach (array_keys($fired) as $hook) {
    osc_add_hook($hook, static function () use (&$fired, $hook): void {
        $fired[$hook]++;
    });
}
$fresh = static function () use (&$fired): void {
    $fired = array_map(static fn (): int => 0, $fired);
    test_record_mail();
};

$form = static fn (array $extra = []): array => $extra + [
    'catId'       => (string) $cat,
    'countryId'   => 'US',
    'country'     => 'United States',
    'title'       => ['en_US' => 'Learn to bake bread'],
    'description' => ['en_US' => 'Six lessons on flour, water, salt and time.'],
    'price'        => '25',
    'product'      => ['sell' => '1'],
    'contactName'  => 'Shop',
    'contactEmail' => 'shop@example.test',
];
$service = new ListingService();
$post    = static fn (Actor $actor, array $extra = [], ?ListingService $with = null): int => ($with ?? $service)->create(ListingInput::fromArray($form($extra), $actor, true), $actor)->id();
/** 'allowed', or the reason the post was refused. */
$refusal = static function (callable $work): string {
    try {
        $work();
    } catch (ForbiddenException $e) {
        return $e->reason();
    } catch (RefusedException $e) {
        return 'refused: ' . $e->getMessage();
    }

    return 'allowed';
};
$row   = static fn (int $id): array => (array) $admin->query("SELECT * FROM {$p}t_item WHERE pk_i_id = $id")->fetch_assoc();
$title = static fn (int $id): string => (string) ($admin->query("SELECT s_title FROM {$p}t_item_description WHERE fk_i_item_id = $id")->fetch_row()[0] ?? '');
$count = static fn (): int => (int) $admin->query("SELECT COUNT(*) FROM {$p}t_item")->fetch_row()[0];
$as    = static fn (int $id, string $role = 'teacher', string $ip = T6_IP): Actor => Actor::user($id, $ip)->postingAs($role);

harness_section('a teacher posts a product as their role');
$fresh();
$heldBefore = ListingReviewQuery::waiting();
$course     = 0;
pin('a held teacher posts', 'allowed', $refusal(static function () use (&$course, $post, $as, $teacher): void {
    $course = $post($as($teacher));
}));
$saved      = $row($course);
pin('it is saved disabled and live otherwise', ['b_enabled' => '0', 'b_active' => '1'], ['b_enabled' => $saved['b_enabled'], 'b_active' => $saved['b_active']]);
pin('it belongs to the teacher', (string) $teacher, $saved['fk_i_user_id']);
pin('it has its price', (string) (25 * 1000000), $saved['i_price']);
check('it has a sell row', VariantStore::isBuyable($course));
pin('no approval marker', null, ListingApproval::why($course));
pin('the held count is unchanged with moderate_admin_post on', $heldBefore, ListingReviewQuery::waiting());
pin('no admin or validation mail', [0, 0, []], [$fired['hook_email_admin_new_item'], $fired['hook_email_item_validation'], TestMailer::$sent]);
pin('posted_item fired once', 1, $fired['posted_item']);
$variant = (int) VariantStore::defaultRow($course)['pk_i_id'];
pin('it cannot be bought while disabled', ['not_buyable'], array_column((new CartPricer())->quote([['variant' => $variant, 'qty' => 1]])->problems(), 'code'));
harness_section('account state preserves plugin approval');
$accounts = new AccountService();
$boss = Actor::admin(api_admin_seed_admin($admin, 'owner'), T6_IP);
$approved = $post($as($teacher));
$service->enable($approved);
$ordinary = seed_item($admin, $cat, $teacher, 'Visible');
$moderated = seed_item($admin, $cat, $teacher, 'Hidden before account block', 5.0, 1, 0);
$heldDuringBlock = seed_item($admin, $cat, $teacher, 'Held while blocked');
$adminHold = seed_item($admin, $cat, $teacher, 'Moderated during the block');
$apiHold = seed_item($admin, $cat, $teacher, 'API hold during the block');
$transferred = seed_item($admin, $cat, $teacher, 'Transferred during a block');
check('role before block', osc_user_has_role('teacher', $teacher));
$accounts->disable($teacher, $boss);
pin('an ordinary listing follows the account block', '0', $row($ordinary)['b_enabled']);
$admin->query("UPDATE " . DB_TABLE_PREFIX . "t_item SET fk_i_user_id = $other WHERE pk_i_id = $transferred");
$accounts->disable($other, $boss);
$accounts->enable($other, $boss);
pin('a new owner does not inherit the previous owner’s restoration marker', '0', $row($transferred)['b_enabled']);
$moderation = ListingModeration::make();
$moderation->apply('disable', $adminHold, 1, '');
$moderation->applyFlags($apiHold, ['blocked' => true], 1, '');
$service->disable($heldDuringBlock);
$accounts->disable($teacher, $boss);
pin('approved product hidden with its owner', '0', $row($approved)['b_enabled']);
check('blocked owner immediately loses role access', !osc_user_has_role('teacher', $teacher));
$accounts->enable($teacher, $boss);
check('unblocked owner regains role access', osc_user_has_role('teacher', $teacher));
pin('a repeated block still restores an ordinary listing', '1', $row($ordinary)['b_enabled']);
pin('unblocking respects an earlier admin decision', '0', $row($moderated)['b_enabled']);
pin('an explicit hold during the block stops restoration', '0', $row($heldDuringBlock)['b_enabled']);
pin('bulk moderation during the block survives restoration', '0', $row($adminHold)['b_enabled']);
pin('an explicit blocked flag survives restoration', '0', $row($apiHold)['b_enabled']);
pin('approved product returns', '1', $row($approved)['b_enabled']);
pin('unblocking cannot approve a product', '0', $row($course)['b_enabled']);
pin('pending product stays unbuyable', ['not_buyable'], array_column((new CartPricer())->quote([['variant' => $variant, 'qty' => 1]])->problems(), 'code'));
$accounts->deactivate($teacher, $boss);
check('deactivation invalidates role access', !osc_user_has_role('teacher', $teacher));
$accounts->activate($teacher, $boss);
pin('reactivation restores only approved products', ['0', '1'], [$row($course)['b_enabled'], $row($approved)['b_enabled']]);

$accounts->disable($teacher, $boss);
$service->enable($approved);
$service->disable($approved);
$accounts->enable($teacher, $boss);
pin('a later moderation decision survives account restoration', '0', $row($approved)['b_enabled']);

$service->enable($approved);
$accounts->disable($teacher, $boss);
$service->disable($approved);
$accounts->enable($teacher, $boss);
pin('a plugin can keep an already blocked product hidden', '0', $row($approved)['b_enabled']);

harness_section('a role owner changes a live product while edits are held');
$service->enable($approved);
foreach (['numImages@items' => '9', 'maxSizeKb' => '2048', 'allowedExt' => 'png', 'dimThumbnail' => '240x200', 'dimPreview' => '480x340', 'dimNormal' => '640x480'] as $name => $value) {
    osc_set_preference($name, $value);
}
ListingForm::declare();
(new FormSettings())->saveRules('listing', 'photos', ['mode' => 'optional']);
osc_reset_preferences();
$file = UPLOADS_PATH . 'temp/' . bin2hex(random_bytes(6)) . '.png';
imagepng(imagecreatetruecolor(40, 30), $file);
$added = (new PhotoService())->add($approved, ['name' => ['a.png'], 'type' => ['image/png'], 'tmp_name' => [$file], 'error' => [UPLOAD_ERR_OK], 'size' => [filesize($file)]], $as($teacher));
pin('a new photo leaves it live, as a text edit does', [1, '1'], [count($added), $row($approved)['b_enabled']]);

harness_section('a plugin can keep its product off until approval');
$enabled = [];
osc_add_hook('enable_item', static function ($id) use (&$enabled): void {
    $enabled[] = (int) $id;
});
$seen = [];
$hold = static function (ListingEnabling $event) use ($course, $row, &$seen): void {
    if ($event->itemId() === $course) {
        $seen[] = $row($course)['b_enabled'];
        $event->veto('This course needs review.');
    }
};
CoreServices::dispatcher()->listen(ListingEnabling::class, $hold);
pin('a direct enable reports the reason', 'refused: This course needs review.', $refusal(static fn () => $service->enable($course)));
pin('the admin gets the reason', 'refused: This course needs review.', $refusal(static fn () => $moderation->apply('enable', $course, 1, '')));
pin('the old item action returns false on a veto', false, (new ItemActions())->enable($course));
pin('each check saw the disabled product', ['0', '0', '0'], $seen);
pin('a veto writes nothing and fires no enable hook', ['0', []], [$row($course)['b_enabled'], $enabled]);
CoreServices::dispatcher()->remove(ListingEnabling::class, $hold);
check('the plugin puts it live', $service->enable($course));
pin('the approved product fires the enable hook once', [$course], $enabled);
$teacherCount = static fn (): int => (int) $admin->query("SELECT i_items FROM {$p}t_user WHERE pk_i_id = $teacher")->fetch_row()[0];
$beforeRepeat = $teacherCount();
check('repeating enable through the old item action still succeeds', (new ItemActions())->enable($course));
pin('a repeated enable does not count the listing twice', $beforeRepeat, $teacherCount());
pin('the repeat still fires the compatibility hook', [$course, $course], $enabled);
$quote = (new CartPricer())->quote([['variant' => $variant, 'qty' => 1]]);
pin('then it can be bought at its price', [[], 25 * 1000000], [$quote->problems(), (int) ($quote->lines()[0]['unit'] ?? 0)]);
pin('an admin product goes live as before', '1', $row($post(Actor::admin(1, T6_IP), [], new ListingService()))['b_enabled']);

harness_section('retry a vetoed account restore');
$retry = seed_item($admin, $cat, $other, 'Waiting for review');
$visible = seed_item($admin, $cat, $other, 'No veto');
$heldAfterVeto = seed_item($admin, $cat, $other, 'Moderated after a veto');
$accounts->disable($other, $boss);
$holdRestore = static function (ListingEnabling $event) use ($retry, $heldAfterVeto): void {
    if (in_array($event->itemId(), [$retry, $heldAfterVeto], true)) {
        $event->veto('Review in progress.');
    }
};
CoreServices::dispatcher()->listen(ListingEnabling::class, $holdRestore);
$accounts->enable($other, $boss);
CoreServices::dispatcher()->remove(ListingEnabling::class, $holdRestore);
pin('only vetoed listings stay off', ['0', '0', '1'], [$row($retry)['b_enabled'], $row($heldAfterVeto)['b_enabled'], $row($visible)['b_enabled']]);
pin('only vetoed markers remain', [true, true, false], [
    ListingStore::blockedByAccount($retry),
    ListingStore::blockedByAccount($heldAfterVeto),
    ListingStore::blockedByAccount($visible),
]);
$moderation->apply('disable', $heldAfterVeto, 1, '');
check('a later admin hold cancels the retry', !ListingStore::blockedByAccount($heldAfterVeto));
$accounts->disable($other, $boss);
$accounts->enable($other, $boss);
pin('the next unblock retries only the pending restore', ['1', '0'], [$row($retry)['b_enabled'], $row($heldAfterVeto)['b_enabled']]);
check('a successful retry clears the marker', !ListingStore::blockedByAccount($retry));

harness_section('who is refused');
$before = $count();
$refusals = [
    'the teacher with no role on the actor'     => Actor::user($teacher, T6_IP),
    'an employer posting as employer'           => $as($employer, 'employer'),
    'an employer posting as teacher'            => $as($employer),
    'an asked teacher'                          => $as($asked),
    'a refused teacher'                         => $as($refused),
    'a blocked teacher'                         => $as($blocked),
    'a not-confirmed teacher'                   => $as($waiting),
    'a guest'                                   => Actor::guest(T6_IP),
    'a guest posting as teacher'                => Actor::guest(T6_IP)->postingAs('teacher'),
    'a teacher posting as an unregistered role' => $as($teacher, 'ghost'),
];
foreach ($refusals as $label => $actor) {
    pin($label, ForbiddenException::DISABLED, $refusal(static fn () => $post($actor, [], new ListingService())));
    pin("$label, at ListingPolicy::mayPost() itself", ListingPolicy::SHOP_MODE, ListingPolicy::mayPost($actor, 'shop@example.test'));
}
check('a guest actor keeps no role', Actor::guest()->postingAs('teacher')->postingRole() === null);
$store->remove($taken, 'teacher');
$policy()->forget($taken);
pin('a teacher whose role was taken away', ForbiddenException::DISABLED, $refusal(static fn () => $post($as($taken), [], new ListingService())));
role_kit_unload();
pin('a teacher whose plugin is off', ForbiddenException::DISABLED, $refusal(static fn () => $post($as($teacher), [], new ListingService())));
role_kit_load();
pin('nothing was written', $before, $count());

harness_section('the memo carries the role');
$memo = new ListingService();
$post($as($teacher), [], $memo);
pin('a plain create by the same user on the same service is refused', ForbiddenException::DISABLED, $refusal(static fn () => $post(Actor::user($teacher, T6_IP), [], $memo)));

$roles = Container::root()->get(RoleService::class);
$mayPost = static fn () => $memo->mayPost($as($teacher), 'shop@example.test');
pin('the current grant permits a post', 'allowed', $refusal($mayPost));
$roles->take($teacher, 'teacher', $boss);
pin('the same permission check sees the revocation', ForbiddenException::DISABLED, $refusal($mayPost));
pin('a reused service rechecks revoked role access', ForbiddenException::DISABLED, $refusal(static fn () => $post($as($teacher), [], $memo)));
$roles->give($teacher, 'teacher', $boss);

$revoke = static fn () => $roles->take($teacher, 'teacher', $boss);
osc_add_hook('pre_item_add', $revoke);
$before = $count();
pin('a grant removed before insertion stops the post', ForbiddenException::DISABLED, $refusal(static fn () => $post($as($teacher))));
pin('the interrupted post leaves no product', $before, $count());
osc_remove_hook('pre_item_add', $revoke);
$roles->give($teacher, 'teacher', $boss);

harness_section('bans still apply');
pin('a banned address', ForbiddenException::BANNED, $refusal(static fn () => $post($as($teacher, 'teacher', '192.0.2.99'), [], new ListingService())));
pin('a banned e-mail', ForbiddenException::BANNED, $refusal(static fn () => $post($as($banned), [], new ListingService())));

harness_section('product fields a role does not set');
$rich = $post($as($teacher), ['product' => [
    'sell' => '1', 'sku' => 'SKU-1', 'stock' => '7', 'compareAt' => '40',
    'hasOptions' => '1', 'optionNames' => ['Size'], 'variants' => [['options' => ['S'], 'price' => '5', 'stock' => '3'], ['options' => ['M'], 'price' => '6']],
]]);
$rows = VariantStore::ofItem($rich);
pin('one default row, no options, stock, sku or compare price', [[null, null, null, null, null]], array_map(static fn (array $r): array => [$r['s_options'], $r['i_stock'], $r['s_sku'], $r['i_compare_price'], $r['i_price']], $rows));

harness_section('editing as the role');
$secret = static fn (int $id): string => (string) $row($id)['s_secret'];
$edit   = static fn (int $id, Actor $actor, string $text, ?ListingService $with = null) => ($with ?? new ListingService())->update(ListingInput::fromArray($form(['id' => $id, 'secret' => $secret($id), 'title' => ['en_US' => $text]]), $actor, false), $actor);
$edit($course, $as($teacher), 'Bake bread at home');
pin('the teacher edits their own product', 'Bake bread at home', $title($course));
pin('it stays live with moderate_admin_edit on', ['1', null], [$row($course)['b_enabled'], ListingApproval::why($course)]);
$otherCourse = $post($as($other));
pin('another teacher\'s product is refused inside the service', ForbiddenException::DISABLED, $refusal(static fn () => $edit($otherCourse, $as($teacher), 'Mine now')));
pin('and is unchanged', 'Learn to bake bread', $title($otherCourse));
pin('another teacher\'s product cannot be deleted', ForbiddenException::DISABLED, $refusal(static fn () => (new ListingService())->delete($otherCourse, $secret($otherCourse), $as($teacher))));
$assigned = $post(Actor::admin(1, T6_IP), [], new ListingService());
$admin->query("UPDATE {$p}t_item SET fk_i_user_id = $teacher WHERE pk_i_id = $assigned");
pin('their own product posted by the admin cannot be edited as the role', ForbiddenException::DISABLED, $refusal(static fn () => $edit($assigned, $as($teacher), 'Mine now')));
pin('nor deleted as the role', ForbiddenException::DISABLED, $refusal(static fn () => (new ListingService())->delete($assigned, $secret($assigned), $as($teacher))));
pin('a product posted as another role cannot be changed', ForbiddenException::DISABLED, $refusal(static fn () => $edit($course, $as($teacher, 'employer'), 'Mine now')));
$admin->query("INSERT INTO {$p}t_item_variant (fk_i_item_id, s_options, i_price, i_stock, i_position) VALUES ($course, '{\"Size\":\"L\"}', 9000000, 2, 1)");
$edit($course, $as($teacher), 'Bake bread at home again');
pin('an edit keeps the rows an admin set', 2, count(VariantStore::ofItem($course)));

harness_section('a role post keeps rich text, cleaned');
$markup = '<p><strong>Bold</strong> and <em>soft</em></p><ul><li>One</li></ul><a href="https://example.test/x">a link</a>'
    . '<script>alert(1)</script><img src="x.png" onerror="alert(2)"><a href="javascript:alert(3)">bad</a>';
$body   = static fn (int $id): string => (string) ($admin->query("SELECT s_description FROM {$p}t_item_description WHERE fk_i_item_id = $id")->fetch_row()[0] ?? '');
$rich   = $body($post($as($teacher), ['description' => ['en_US' => $markup]], new ListingService()));
pin('bold, a list and a link survive', [true, true, true], [str_contains($rich, '<strong>Bold</strong>'), str_contains($rich, '<ul><li>One</li></ul>'), str_contains($rich, 'href="https://example.test/x"')]);
pin('no script, handler or javascript: link', [false, false, false], [str_contains($rich, '<script'), str_contains($rich, 'onerror'), str_contains($rich, 'javascript:')]);
$plainInput = ListingInput::fromArray($form(['description' => ['en_US' => $markup]]), Actor::user($teacher, T6_IP), true);
pin('a plain user post is still stripped to text', false, str_contains((string) $plainInput['description']['en_US'], '<'));

harness_section('the owner\'s plain edit and delete are closed in shop mode');
pin('a plain edit by the owner', ForbiddenException::DISABLED, $refusal(static fn () => $edit($course, Actor::user($teacher, T6_IP), 'Plain')));
pin('a plain delete by the owner', ForbiddenException::DISABLED, $refusal(static fn () => (new ListingService())->delete($course, $secret($course), Actor::user($teacher, T6_IP))));
pin('a delete by a guest with the secret', ForbiddenException::DISABLED, $refusal(static fn () => (new ListingService())->delete($course, $secret($course), Actor::guest(T6_IP, $secret($course)))));
pin('the product is unchanged', ['Bake bread at home again', '1'], [$title($course), $row($course)['b_enabled']]);
$edit($otherCourse, Actor::admin(1, T6_IP), 'Edited by the admin');
pin('an admin still edits', 'Edited by the admin', $title($otherCourse));
check('an admin still deletes', (new ListingService())->delete($otherCourse, $secret($otherCourse), Actor::admin(1, T6_IP)) === 1);
$gone = $post($as($teacher));
check('the role holder deletes their own', (new ListingService())->delete($gone, $secret($gone), $as($teacher)) === 1);
pin('the role marker goes with the product', null, \mindstellar\listing\ListingRole::of($gone));
$kept = $post($as($other));
$store->remove($other, 'teacher');
$policy()->forget($other);
pin('a holder whose role was taken away cannot edit', ForbiddenException::DISABLED, $refusal(static fn () => $edit($kept, $as($other), 'Still mine')));
pin('nor delete', ForbiddenException::DISABLED, $refusal(static fn () => (new ListingService())->delete($kept, $secret($kept), $as($other))));

harness_section('the public form');
$userRow = static fn (int $id): array => (array) $admin->query("SELECT * FROM {$p}t_user WHERE pk_i_id = $id")->fetch_assoc();
$web     = static function (array $get, ?array $postFields) use ($userRow, $teacher): array {
    test_sign_in_user($userRow($teacher));
    $sent = test_public_request(static fn () => (new class () extends CWebItem {
        use StopsAtRedirect;
    })->doModel(), ['page' => 'item'] + $get, $postFields);
    test_sign_in_user(null);

    return $sent;
};
$before = $count();
$sent   = $web(['action' => 'item_add_post'], $form(['role' => 'teacher', 'posting_as' => 'teacher', 'postingRole' => 'teacher']));
pin('a post with role fields is refused', [$before, true], [$count(), in_array('error:' . ListingService::refusalMessage(ListingPolicy::SHOP_MODE), $sent['messages'], true)]);
$sent = $web(['action' => 'item_edit_post'], $form(['id' => $course, 'secret' => $secret($course), 'title' => ['en_US' => 'Web edit'], 'role' => 'teacher']));
pin('the owner\'s edit post is turned away', ['Bake bread at home again', ['warning:' . ListingPolicy::changeRefusal()]], [$title($course), $sent['messages']]);
$sent = $web(['action' => 'item_edit', 'id' => $course], null);
pin('the edit form is turned away', ['warning:' . ListingPolicy::changeRefusal()], $sent['messages']);
$sent = $web(['action' => 'item_delete', 'id' => $course, 'secret' => $secret($course)], null);
pin('the owner\'s delete link is turned away', [true, ['warning:' . ListingPolicy::changeRefusal()]], [$row($course) !== [], $sent['messages']]);

harness_section('classifieds mode ignores the role');
osc_set_preference('site_mode', 'classifieds');
osc_set_preference('moderate_admin_post', '0');
scratchdb_forget_cache();
osc_reset_preferences();
$fresh();
$plain = $post($as($teacher), [], new ListingService());
$saved = $row($plain);
pin('a role post is a plain listing', ['1', '0', false], [$saved['b_enabled'], $saved['b_active'], VariantStore::isBuyable($plain)]);
pin('with the usual mails', [1, 1], [$fired['hook_email_admin_new_item'], $fired['hook_email_item_validation']]);
pin('an employer posting as teacher posts as any user', 'allowed', $refusal(static fn () => $post($as($employer), [], new ListingService())));
$plainId = $post(Actor::user($employer, T6_IP), ['description' => ['en_US' => $markup]], new ListingService());
pin('a plain user post keeps no markup', [false, false], [str_contains($body($plainId), '<'), str_contains($body($plainId), 'alert')]);
$edit($plain, Actor::user($teacher, T6_IP), 'Plain edit');
pin('the owner edits with no role', 'Plain edit', $title($plain));

exit(harness_result());
