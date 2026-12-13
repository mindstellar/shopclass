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
 * A plugin adds a review kind on `admin_review_kinds`: it gets a bell row, a count and a menu badge, only full
 * admins see it, a count that throws leaves the other counts right, and osc_review_changed() recounts and mails.
 *
 * Usage:  php tests/models/admin/review-plugin-kinds.php       (standalone, own scratch database)
 *         php tests/run-models.php review-plugin-kinds   (as part of the suite)
 */

defined('MODELS_RUNNER') || define('OC_ADMIN', true);
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}
require_once __DIR__ . '/../../lib/mail-recorder.php';
require_once __DIR__ . '/../../lib/review-kit.php';
require_once __DIR__ . '/../../lib/admin-shell.php';

use mindstellar\admin\AdminNoticeFeed;
use mindstellar\admin\AdminNotices;
use mindstellar\admin\AdminNoticeStore;
use mindstellar\admin\review\ReviewChecks;
use mindstellar\job\JobWorker;
use mindstellar\moderation\ListingApproval;

final class PluginKindFeed extends AdminNoticeFeed
{
    public function notices(AdminNoticeStore $s, int $admin, bool $moderator, int $now): array
    {
        return [[], true];
    }
}

$admin = api_admin_boot('osc_models_review_plugin_kinds');
$p     = DB_TABLE_PREFIX;
$en    = seed_locale($admin);
seed_currency($admin);
$cat = seed_category($admin, 'Cars', null, $en);
$sue = seed_user($admin, 'sue', 'sue@example.test');
$admin->query("DELETE FROM {$p}t_admin");
$bossId = seed_admin($admin, 'boss', ['s_email' => 'boss@example.test']);
$modId  = seed_admin($admin, 'mod', ['s_email' => 'mod@example.test', 'b_moderator' => 1]);
foreach (['language' => 'en_US', 'version' => OSCLASS_VERSION, 'admin_theme' => 'modern', 'moderate_items' => '-1', 'items_wait_time' => '0'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
$_SERVER['REMOTE_ADDR'] = '192.0.2.81';
test_sign_in_admin($bossId);
test_record_mail();

/** The bell rows and the Plugins menu badge, read fresh as $moderator. */
$view = static function (bool $moderator) {
    $queue   = review_kit_queue();
    $notices = new AdminNotices(new AdminNoticeStore(), new PluginKindFeed(), null, true);
    ReviewChecks::register($notices, $queue, $moderator);
    $bell = [];
    foreach ($notices->view(1, false)->active as $row) {
        $bell[$row->id] = $row->text;
    }
    ksort($bell);
    $menu = new AdminMenu();
    $menu->init();
    $badge = $menu->get_array_menu()['plugins']['sub']['plugins_manage']['count'] ?? 0;

    return [$bell, $badge];
};
$state = &review_kit_state();

harness_section('a plugin adds a kind');
review_kit_load();
$state['count'] = 3;
$state['typed'] = true;
$queue          = review_kit_queue();
$counts         = $queue->counts();
pin('the hook callback and the typed listener each add one', [3, 3], [$counts['kit.thing'] ?? -1, $counts['kit.typed'] ?? -1]);
[$bell, $badge] = $view(false);
pin('the bell says how many wait', '3 kit thing waits', $bell['review:kit.thing'] ?? null);
check('the typed kind has its own bell row', isset($bell['review:kit.typed']));
pin('the Plugins menu carries both counts', 6, $badge);
check('the kind is full admins only, though the plugin did not say so', $queue->kind('kit.thing')->adminsOnly);
pin('and it keeps its mail switch', ['kit', 'notify_thing'], $queue->kind('kit.thing')->mailPref);

harness_section('left out');
$state['bad'] = true;
$queue        = review_kit_queue();
$shown        = array_keys($queue->allKinds());
check('a bad id is left out', !in_array('NoDot', $shown, true));
pin('a core id keeps core\'s own kind', true, in_array($queue->kind('listing.held')->source, ['Listings', 'Products'], true));
$state['bad'] = false;

harness_section('full admins only');
$mod = review_kit_queue()->visible(true);
check('a moderator is not given the kind, though its page is open to moderators', !in_array('kit.thing', array_map(static fn ($k) => $k->id, $mod), true));
check('the page is one moderators may open', in_array('items', mindstellar\admin\ModeratorAccess::pages(), true));
[$modBell, $modBadge] = $view(true);
pin('the moderator\'s bell has no row for it', [], array_values(array_filter(array_keys($modBell), static fn ($id) => str_contains($id, 'kit.'))));
$view(false);

harness_section('a count that throws');
$post = seed_item($admin, $cat, $sue, 'A car', 10, 1, 0);
ListingApproval::await($post);
$state['throws'] = true;
review_kit_queue()->changed('listing.held');
$counts = review_kit_queue()->counts();
pin('the throwing kind counts 0', 0, $counts['kit.thing']);
pin('and the others are still right', 1, $counts['listing.held']);
$state['throws'] = false;

harness_section('osc_review_changed');
$state['count'] = 2;
$queue          = review_kit_queue();
pin('the old count is kept until a change', 0, $queue->counts()['kit.thing']);
$state['count'] = 5;
pin('it is still the old one on a warm read', 0, review_kit_queue()->counts()['kit.thing']);
osc_review_changed('kit.thing');
pin('after osc_review_changed() the next read counts again', 5, review_kit_queue()->counts()['kit.thing']);
osc_review_changed('kit.nobody');
pin('an unknown kind does nothing', true, !isset(review_kit_queue()->counts()['kit.nobody']));

harness_section('a plugin screen added on admin_menu_init');
$screenKind = static function (mindstellar\admin\review\event\ReviewKindsCollecting $event): void {
    $event->add(new mindstellar\admin\review\ReviewKind(
        id: 'kit.screen',
        text: static fn (int $n): string => $n . ' kit screen waits',
        link: '?page=plugins&action=renderplugin&route=kit-screen',
        menu: 'plugins',
        submenu: 'kit-screen',
        page: 'plugins',
        source: 'Kit',
        type: mindstellar\admin\review\ReviewKind::WARNING,
        count: static fn (): int => 2,
    ));
};
$screenEntry = static function (): void {
    Plugins::runAs('plugin', 'kit', static function (): void {
        AdminMenu::getInstance()->add_submenu('plugins', 'Kit screen', osc_admin_base_url(true) . '?page=plugins&action=renderplugin&route=kit-screen', 'kit-screen', 'administrator');
    });
};
osc_add_hook('admin_review_kinds', $screenKind);
osc_add_hook('admin_menu_init', $screenEntry);
review_kit_queue();
$menu = AdminMenu::getInstance();
$menu->clear_menu();
$menu->init();
pin('the entry the plugin added on the hook gets its count', 2, $menu->get_array_menu()['plugins']['sub']['kit-screen']['count'] ?? 0);
$entries = array_column($menu->pluginGroups(['kit' => 'Kit'])[0]['entries'] ?? [], 'count', 'id');
pin('the plugin group in the sidebar keeps it', 2, $entries['kit-screen'] ?? null);
osc_remove_hook('admin_menu_init', $screenEntry);
osc_remove_hook('admin_review_kinds', $screenKind);
$menu->clear_menu();
review_kit_queue();

harness_section('the kind\'s mail');
$reset = static function () use ($admin, $p): void {
    $admin->query("DELETE FROM {$p}t_key_value WHERE s_group IN ('review_feed', 'review_mailed')");
    $admin->query("DELETE FROM {$p}t_rate_counter");
    $admin->query("DELETE FROM {$p}t_job_queue");
    test_record_mail();
};
$to = static function (): array {
    $to = array_column(TestMailer::$sent, 'to');
    sort($to);

    return $to;
};
osc_set_preference('admin_review_mail', 'each', 'osclass', 'STRING');
osc_reset_preferences();
$reset();
osc_review_changed('kit.thing', 7);
pin('with no text there is no mail', [], $to());
osc_set_preference('notify_thing', '0', 'kit', 'BOOLEAN');
osc_reset_preferences();
osc_review_changed('kit.thing', 8, 'Algebra waits');
pin('with the kind\'s switch off nothing is sent', [], $to());
osc_set_preference('notify_thing', '1', 'kit', 'BOOLEAN');
osc_reset_preferences();
osc_review_changed('kit.thing', 9, 'Algebra <b>waits</b>');
pin('with the switch on, one mail goes to the administrator and not the moderator', ['boss@example.test'], $to());
check('it names the kind and the text, escaped', str_contains(TestMailer::$sent[0]['body'], 'Kit thing') && str_contains(TestMailer::$sent[0]['body'], 'Algebra &lt;b&gt;waits') && !str_contains(TestMailer::$sent[0]['body'], '<b>waits'), TestMailer::$sent[0]['body'] ?? '');
check('and the link to the kind\'s page', str_contains(TestMailer::$sent[0]['body'], '?page=kitthing'));
osc_review_changed('kit.thing', 9, 'Algebra again');
pin('the same subject twice in a day is one mail', 1, count(TestMailer::$sent));

osc_set_preference('admin_review_mail', 'hourly', 'osclass', 'STRING');
osc_reset_preferences();
$reset();
osc_review_changed('kit.thing', 10, 'Geometry waits');
pin('in hourly mode nothing is sent at once', [], $to());
$admin->query("UPDATE {$p}t_job_queue SET dt_next_run = DATE_SUB(NOW(), INTERVAL 1 HOUR) WHERE s_type = 'review.summary'");
JobWorker::run(10);
pin('the summary goes to the administrator only', ['boss@example.test'], $to());
check('and has one line for it', str_contains(TestMailer::$sent[0]['body'], 'Geometry waits'));

harness_section('the plugin is off');
$reset();
osc_review_changed('kit.thing', 11, 'Chemistry waits');
$unloaded = review_kit_unload();
$admin->query("UPDATE {$p}t_job_queue SET dt_next_run = DATE_SUB(NOW(), INTERVAL 1 HOUR) WHERE s_type = 'review.summary'");
JobWorker::run(10);
pin('the feed rows of the kind are dropped and nothing is mailed', [0, []], [(int) $admin->query("SELECT COUNT(*) FROM {$p}t_key_value WHERE s_group = 'review_feed'")->fetch_row()[0], $to()]);
$counts = $unloaded->counts();
check('the kind is gone from the counts, the others stay', !isset($counts['kit.thing']) && $counts['listing.held'] === 1);
[$bell, $badge] = $view(false);
check('and from the bell', !isset($bell['review:kit.thing']));
osc_review_changed('kit.thing', 12, 'Nobody home');
pin('osc_review_changed() for it does nothing', [], $to());

harness_section('core ids are reserved');
require_once __DIR__ . '/../../lib/role-kit.php';
role_kit_load();
scratchdb_pin_site_mode($admin, 'shop');
foreach (['enabled_users' => '1', 'enabled_messaging' => '1'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
$reserved = (new ReflectionClassConstant(mindstellar\admin\review\ReviewKinds::class, 'CORE_IDS'))->getValue();
$coreIds  = array_keys((new mindstellar\admin\review\ReviewKinds())->shown());
pin('every kind core shows, with every feature on, is in the reserved list', [], array_values(array_diff($coreIds, $reserved)));
role_kit_unload();

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
