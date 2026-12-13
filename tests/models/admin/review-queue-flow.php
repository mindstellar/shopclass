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
 * One item of every review kind, made through the real services, shows in the bell, the badges
 * and the toolbar; dealing with each through the real moderation actions takes it away again.
 * Runs in both site modes (OSC_TEST_SITE_MODE); the return and to-ship kinds need the shop.
 *
 * Usage:  php tests/models/admin/review-queue-flow.php       (standalone, own scratch database)
 *         php tests/run-models.php review-queue-flow   (as part of the suite)
 */

defined('MODELS_RUNNER') || define('OC_ADMIN', true);
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/mail-recorder.php';

use mindstellar\admin\AdminNoticeFeed;
use mindstellar\admin\AdminNotices;
use mindstellar\admin\AdminNoticeStore;
use mindstellar\admin\review\ReviewChecks;
use mindstellar\admin\review\ReviewQueue;
use mindstellar\auth\Actor;
use mindstellar\billing\Billing;
use mindstellar\billing\Order;
use mindstellar\billing\OrderLineStore;
use mindstellar\billing\OrderStore;
use mindstellar\billing\Receipts;
use mindstellar\billing\ReturnPolicy;
use mindstellar\billing\Returns;
use mindstellar\billing\Shipments;
use mindstellar\comment\CommentService;
use mindstellar\container\Container;
use mindstellar\event\DispatcherInterface;
use mindstellar\listing\event\ListingEnabling;
use mindstellar\listing\ListingCounters;
use mindstellar\listing\ListingHoldJobs;
use mindstellar\listing\ListingInput;
use mindstellar\listing\ListingService;
use mindstellar\messaging\event\MessageSending;
use mindstellar\messaging\MessagingService;
use mindstellar\moderation\CommentModeration;
use mindstellar\moderation\ListingApproval;
use mindstellar\moderation\ListingModeration;
use mindstellar\moderation\MessageModeration;

final class FlowFeed extends AdminNoticeFeed
{
    public function notices(AdminNoticeStore $s, int $admin, bool $moderator, int $now): array
    {
        return [[], true];
    }
}

$admin = api_admin_boot('osc_models_review_flow');
$shop  = osc_is_shop_mode();
$p     = DB_TABLE_PREFIX;
$en    = seed_locale($admin);
seed_currency($admin);
seed_country($admin, 'US', 'United States');
$cat    = seed_category($admin, 'Cars', seed_category($admin, 'Vehicles', null, $en), $en);
$seller = seed_user($admin, 'sue', 'sue@example.test');
$buyer  = seed_user($admin, 'bea', 'bea@example.test');
$admin->query("DELETE FROM {$p}t_admin");
$bossId = api_admin_seed_admin($admin, 'boss');
seed_exec($admin, "INSERT INTO {$p}t_keyword_block (s_keyword, s_scope, b_substring, dt_date) VALUES ('casino', 'all', 0, '2026-01-01 00:00:00')", '', []);
foreach ([
    'moderate_items' => '-1', 'items_wait_time' => '0', 'language' => 'en_US', 'enabled_users' => '1', 'enabled_messaging' => '1',
    'throttle_message_send' => '0', 'throttle_message_start' => '0', 'enabled_comments' => '1', 'reg_user_post_comments' => '0',
    'notify_new_comment' => '0', 'notify_new_comment_user' => '0', 'moderate_comments' => '0', 'currency' => 'USD', 'billing_currency' => 'USD',
    'billing_receipt_email' => '0', 'version' => OSCLASS_VERSION, 'admin_theme' => 'modern', ReturnPolicy::DAYS_PREF => '14',
] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
foreach (['moderate_admin_post' => '1', 'moderate_admin_edit' => '1', 'notify_new_item' => '0', 'notify_item_approved' => '0', 'keyword_spam_enabled' => '1', 'report_autoblock_enabled' => '0'] as $k => $v) {
    osc_set_preference($k, $v, 'osclass', 'BOOLEAN');
}
osc_reset_preferences();
$_SERVER['REMOTE_ADDR'] = '192.0.2.73';
test_record_mail();
Receipts::$mailer = static fn (array $params): bool => true;
require_once __DIR__ . '/../../lib/admin-shell.php';
test_sign_in_admin($bossId);

/** A new request: the queue reads its counts afresh. */
$request = static function (): ReviewQueue {
    $queue = new ReviewQueue();
    test_instance(ReviewQueue::class, $queue);

    return $queue;
};
$queue   = $request();
$service = new ListingService();
$member  = Actor::user($seller, '192.0.2.73');
$boss    = Actor::admin($bossId, '192.0.2.73');
$form    = static fn (string $title): array => [
    'catId' => (string) $cat, 'countryId' => 'US', 'country' => 'United States', 'region' => 'Texas', 'city' => 'Austin',
    'address' => '1 Main Street', 'title' => ['en_US' => $title],
    'description' => ['en_US' => 'A blue sedan with one owner and a full service history.'], 'price' => '900',
    'contactName' => 'Sue', 'contactEmail' => 'sue@example.test', 'contactPhone' => '5550199',
];
$post = static fn (Actor $actor, string $title, bool $import = false): int => $service->create(ListingInput::fromArray($form($title), $actor, true), $actor, $import)->id();
/** A member's post; in a shop only admins post, so the admin imports it for the member. */
$memberPost = static fn (string $title): int => $shop ? $post($boss, $title, true) : $post($member, $title);

Container::root();
harness_reset_container();
$c      = Container::root();
$svc    = $c->get(MessagingService::class);
$mod    = $c->get(MessageModeration::class);
$events = $c->get(DispatcherInterface::class);
$hold   = static function (MessageSending $e): void {
    $e->hold('test');
};
$asBuyer  = Actor::user($buyer, '10.0.0.1');
$asSeller = Actor::user($seller, '10.0.0.2');

/** Every place the admin sees the counts, read fresh: [counts, bell ids, badges, toolbar]. */
$view = static function () use ($request, $shop): array {
    $queue  = $request();
    $counts = $queue->counts();
    $notices = new AdminNotices(new AdminNoticeStore(), new FlowFeed(), null, true);
    ReviewChecks::register($notices, $queue, false);
    $bell = [];
    foreach ($notices->view(1, false)->active as $row) {
        $bell[] = $row->id;
    }
    sort($bell);
    $menu = new AdminMenu();
    $menu->init();
    $items = $menu->get_array_menu()['items'];
    $badge = ['items' => $items['count'] ?? 0];
    foreach (['items_manage', 'items_reported', 'items_comments', 'items_messages'] as $sub) {
        $badge[$sub] = $items['sub'][$sub]['count'] ?? 0;
    }
    if ($shop) {
        $badge['billing'] = $menu->get_array_menu()['billing']['count'] ?? 0;
    }
    $bar = new AdminToolbar();
    test_instance(AdminToolbar::class, $bar);
    osc_admin_toolbar_comments();
    osc_admin_toolbar_spam();
    $nodes = (new ReflectionProperty($bar, 'nodes'))->getValue($bar);
    $tool  = [];
    foreach (['comments', 'spam'] as $id) {
        $tool[$id] = isset($nodes[$id]) ? (int) strip_tags(preg_replace('~^.*<i class="circle[^"]*">(\d+)</i>$~', '$1', $nodes[$id]->title)) : 0;
    }

    return [$counts, $bell, $badge, $tool];
};
/** What the view should show for these counts. */
$expect = static function (array $counts) use ($shop): array {
    $ids = [];
    foreach ($counts as $id => $n) {
        if ($n > 0 && $id !== 'order.to_ship') {
            $ids[] = ReviewChecks::PREFIX . $id;
        }
    }
    if (($counts['order.to_ship'] ?? 0) > 0) {
        $ids[] = ReviewChecks::PREFIX . 'order.to_ship';
    }
    sort($ids);
    $badges = [
        'items'          => $counts['listing.held'] + $counts['listing.flagged'] + $counts['listing.reported'] + $counts['comment.pending'] + $counts['message.held'] + $counts['conversation.reported'],
        'items_manage'   => $counts['listing.held'],
        'items_reported' => $counts['listing.flagged'] + $counts['listing.reported'],
        'items_comments' => $counts['comment.pending'],
        'items_messages' => $counts['message.held'] + $counts['conversation.reported'],
    ];
    if ($shop) {
        $badges['billing'] = $counts['order.return'] + $counts['order.to_ship'];
    }

    return [
        $ids,
        $badges,
        ['comments' => $counts['comment.pending'], 'spam' => $counts['listing.reported'] + $counts['listing.flagged']],
    ];
};
/** Pin the counts of every kind and that the bell, the badges and the toolbar agree with them. */
$state = static function (string $label, array $want) use ($view, $expect, $shop): void {
    $want += array_fill_keys(['listing.held', 'listing.flagged', 'listing.reported', 'comment.pending', 'message.held', 'conversation.reported'], 0);
    if ($shop) {
        $want += ['order.return' => 0, 'order.to_ship' => 0];
    }
    ksort($want);
    [$counts, $bell, $badge, $tool] = $view();
    ksort($counts);
    pin($label . ': counts', $want, $counts);
    [$ids, $badges, $toolbar] = $expect($want);
    pin($label . ': bell rows', $ids, $bell);
    pin($label . ': badges', $badges, $badge);
    pin($label . ': toolbar', $toolbar, $tool);
};

harness_section('nothing waits');
$state('empty', []);

harness_section('one item of every kind');
/** Make one item and pin that its kind went up on the very next read. */
$step = static function (string $label, string $kind, int $to, callable $make) use ($request) {
    $request()->counts();
    $made = $make();
    pin($label . ' raises ' . $kind, $to, $request()->counts()[$kind] ?? -1);

    return $made;
};
$live   = seed_item($admin, $cat, $seller, 'Blue sedan');
$other  = $post($boss, 'Green estate');
$held   = $step('a held post', 'listing.held', 1, static fn (): int => $memberPost('Red coupe'));
osc_set_preference('moderate_admin_post', '0', 'osclass', 'BOOLEAN');
osc_reset_preferences();
/** The owner's edit; a shop refuses it, so the edit runs as on a classifieds site. */
$ownerEdit = static function (int $id, string $title) use ($service, $form, $member, $shop) {
    $mode = osc_site_mode();
    if ($shop) {
        osc_set_preference('site_mode', 'classifieds');
        osc_reset_preferences();
    }
    try {
        return $service->update(ListingInput::fromArray(['id' => (string) $id, 'title' => ['en_US' => $title]] + $form($title), $member, false), $member);
    } finally {
        if ($shop) {
            osc_set_preference('site_mode', $mode);
            osc_reset_preferences();
        }
    }
};
$step('a held edit', 'listing.held', 2, static fn () => $ownerEdit($live, 'Blue sedan, new tyres'));
$flagged = $step('a keyword hit', 'listing.flagged', 1, static fn (): int => $memberPost('Casino night'));
$step('a first report', 'listing.reported', 1, static fn () => $service->mark($other, 'spam'));
$comment = $step('a held comment', 'comment.pending', 1, static fn (): int => (new CommentService())->post($other, ['author_name' => 'Ann', 'author_email' => 'a@example.test', 'title' => 'Hi', 'body' => 'Nice'], Actor::visitor())->id());
$heldMessage = $step('a held message', 'message.held', 1, static function () use ($events, $hold, $svc, $other, $asBuyer) {
    $events->listen(MessageSending::class, $hold);
    try {
        return $svc->start($other, 'Is it still there?', $asBuyer);
    } finally {
        $events->remove(MessageSending::class, $hold);
    }
});
$chat = $post($boss, 'Grey van');
$open = $svc->start($chat, 'Hello', $asBuyer);
$step('a reported thread', 'conversation.reported', 1, static fn () => $svc->report($open->conversationId(), 'spam', $asSeller));
$want = ['listing.held' => 2, 'listing.flagged' => 1, 'listing.reported' => 1, 'comment.pending' => 1, 'message.held' => 1, 'conversation.reported' => 1];
if ($shop) {
    $m      = static fn (float $units): int => (int) round($units * 1_000_000);
    $make   = static function () use ($seller, $m): Order {
        $o = OrderStore::create($seller, 'offline', $m(35), 'USD', 0, ['_kind' => Order::KIND_GOODS, '_label' => 'Tee', '_buyer' => ['email' => 'buyer@example.test', 'name' => 'Buyer']]);
        OrderLineStore::add($o->getId(), [['kind' => 'item', 'item_id' => 1, 'title' => 'Tee', 'qty' => 3, 'unit' => $m(10), 'amount' => $m(30)]]);
        Billing::markPaid($o, 'ref-' . $o->getId());

        return OrderStore::find($o->getId());
    };
    $returned = $make();
    Shipments::add($returned->getId(), null, 'Post', 'T1', '');
    $returned = OrderStore::find($returned->getId());
    $step('a return request', 'order.return', 1, static fn () => seed_return($returned, [OrderLineStore::itemLines($returned->getId())[0]['id'] => 1], 'changed_mind', ''));
    $toShip = $step('a paid order', 'order.to_ship', 1, $make);
    $want  += ['order.return' => 1, 'order.to_ship' => 1];
}
$state('seeded', $want);

harness_section('a page of statements');
$page = static function () use ($view): int {
    return harness_query_count(static function () use ($view): void {
        $view();
    });
};
$stale = static function () use ($queue): void {
    $queue->changed('listing.reported');
};
$page();
$warm  = $page();
pin('a second warm page costs the same', $warm, $page());
$stale();
$cold  = $page();
$stored = count(array_filter($queue->visible(false), static fn ($kind): bool => !$kind->live));
check('a page after a change runs one count per stored kind more than a warm one', $cold - $warm >= $stored, "cold $cold, warm $warm, stored kinds $stored");
pin('and the next page is warm again', $warm, $page());

harness_section('a real admin page');
$r = test_admin_request(static fn () => (new class () extends CAdminItems {
    use StopsAtRedirect;
})->doModel(), 'items', '', [], ['waiting' => '1']);
check('the Listings list with the waiting filter draws', $r['html'] !== '');
check('it lists the held post and the held edit', str_contains($r['html'], 'Red coupe') && str_contains($r['html'], 'Blue sedan, new tyres'), substr($r['html'], 0, 200));
check('and not the live listing', !str_contains($r['html'], 'Green estate'));

harness_section('a plugin holds the listing');
$hold = static fn (ListingEnabling $event) => $event->veto('Approval <required>.');
$events->listen(ListingEnabling::class, $hold);
$items = static fn () => (new class () extends CAdminItems {
    use StopsAtRedirect;
})->doModel();
$_SERVER['HTTP_REFERER'] = osc_admin_base_url(true) . '?page=items';
$single = test_admin_request($items, 'items', 'status', ['id' => $held, 'value' => 'ENABLE']);
pin('a refused enable shows the reason', ['error:Approval &lt;required&gt;.'], $single['messages']);
$bulk = static fn () => test_admin_request($items, 'items', 'bulk_actions', ['bulk_actions' => 'enable_all', 'id' => [$held, $live]]);
pin('all refused shows only one warning', ['warning:Approval &lt;required&gt;.'], $bulk()['messages']);
$unpaid = seed_item($admin, $cat, $seller, 'Unpaid', active: 0, enabled: 0);
$admin->query("UPDATE {$p}t_item SET dt_first_pub_date = NULL WHERE pk_i_id = {$unpaid}");
ListingHoldJobs::queue($unpaid, 7);
$free = test_admin_request($items, 'items', 'publish_free', ['id' => $unpaid]);
pin('publishing without charge shows the escaped veto', ['error:Approval &lt;required&gt;.'], $free['messages']);
$events->remove(ListingEnabling::class, $hold);
$conflict = test_admin_request($items, 'items', 'bulk_actions', ['bulk_actions' => 'enable_all', 'id' => [$unpaid]]);
pin('a payment hold gives the count without a veto warning', ['ok:0 listings have been enabled'], $conflict['messages']);
$state('the reviews are still waiting', $want);

harness_section('dealing with each');
$moderation = ListingModeration::make();
$holdEdit = static function (ListingEnabling $event) use ($live): void {
    if ($event->itemId() === $live) {
        $event->veto('Approval <required>.');
    }
};
$events->listen(ListingEnabling::class, $holdEdit);
pin('a partial enable reports the count and the warning', ['ok:1 listing has been enabled', 'warning:Approval &lt;required&gt;.'], $bulk()['messages']);
$events->remove(ListingEnabling::class, $holdEdit);
$want['listing.held'] = 1;
$state('post approved', $want);
check('the admin enables the held edit', $moderation->apply('enable', $live, 1, ''));
pin('already enabled gives a count', ['ok:0 listings have been enabled'], $bulk()['messages']);
$want['listing.held'] = 0;
$state('edit approved', $want);
$service->spam($flagged, false);
$want['listing.flagged'] = 0;
$state('keyword hit released', $want);
ListingCounters::clearAllReports($other);
$want['listing.reported'] = 0;
$state('reports cleared', $want);
CommentModeration::make()->activate($comment);
$want['comment.pending'] = 0;
$state('comment approved', $want);
$mod->release($heldMessage->messageId(), $boss);
$want['message.held'] = 0;
$state('message released', $want);
$mod->close($open->conversationId(), $boss);
$want['conversation.reported'] = 0;
$state('thread closed', $want);
if ($shop) {
    Returns::accept(OrderStore::find($returned->getId()), 1, $bossId);
    $want['order.return'] = 0;
    $state('return accepted', $want);
    Shipments::add($toShip->getId(), null, 'Post', 'T2', '');
    $want['order.to_ship'] = 0;
    $state('order shipped', $want);
}

harness_section('approval after an owner\'s edit');
$approvedTo = static function (): array {
    $to               = array_column(array_filter(TestMailer::$sent, static fn (array $m): bool => str_contains($m['subject'], 'is approved')), 'to');
    TestMailer::$sent = [];

    return array_values($to);
};
osc_set_preference('notify_item_approved', '1', 'osclass', 'BOOLEAN');
osc_reset_preferences();
$wagon = seed_item($admin, $cat, $seller, 'White wagon');
$ownerEdit($wagon, 'White wagon, roof rack');
pin('the owner\'s edit of a live listing waits as an edit', ListingApproval::EDIT, ListingApproval::why($wagon));
TestMailer::$sent = [];
check('the admin enables it', $moderation->apply('enable', $wagon, 1, ''));
pin('the owner gets one approved mail', 1, count($approvedTo()));

$jeep = seed_item($admin, $cat, $seller, 'Black jeep', 19.5, 1, 0);
ListingApproval::await($jeep, ListingApproval::POST);
$ownerEdit($jeep, 'Black jeep, low miles');
pin('a held post edited by its owner keeps the post reason', ListingApproval::POST, ListingApproval::why($jeep));
$moderation->apply('enable', $jeep, 1, '');
pin('and approving it with only edit moderation on mails nobody', [], $approvedTo());

$truck = seed_item($admin, $cat, $seller, 'Old truck', 19.5, 1, 0);
$ownerEdit($truck, 'Old truck, runs');
pin('an owner\'s edit of a listing an admin blocked gets no marker', null, ListingApproval::why($truck));
osc_set_preference('notify_item_approved', '0', 'osclass', 'BOOLEAN');
osc_reset_preferences();

harness_section('enabling a keyword hit');
$hit = $memberPost('Casino weekend');
pin('a keyword hit counts', 1, $request()->counts()['listing.flagged']);
$moderation->apply('enable', $hit, 1, '');
pin('enabling it takes it out of the count', 0, $request()->counts()['listing.flagged']);

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
