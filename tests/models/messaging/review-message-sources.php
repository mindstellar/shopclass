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
 * A held message and a reported thread raise the review counts, and releasing, removing,
 * closing and clearing the report lower them in the same request.
 *
 * Usage:  php tests/models/messaging/review-message-sources.php      (standalone, own scratch database)
 *         php tests/run-models.php review-message-sources  (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\admin\review\ReviewQueue;
use mindstellar\auth\Actor;
use mindstellar\container\Container;
use mindstellar\event\DispatcherInterface;
use mindstellar\messaging\event\MessageHeld;
use mindstellar\messaging\event\MessageSending;
use mindstellar\messaging\MessagingService;
use mindstellar\moderation\MessageModeration;

$admin = api_admin_boot('osc_models_review_messages');
foreach (['enabled_users' => '1', 'enabled_messaging' => '1', 'throttle_message_send' => '0', 'throttle_message_start' => '0'] as $k => $v) {
    Preference::getInstance()->replace($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();

$buyer    = seed_user($admin, 'bea', 'bea@example.test');
$seller   = seed_user($admin, 'sam', 'sam@example.test');
$cat      = seed_category($admin);
$bike     = seed_item($admin, $cat, $seller, 'Bike');
$lamp     = seed_item($admin, $cat, $seller, 'Lamp');
$asBuyer  = Actor::user($buyer, '10.0.0.1');
$asSeller = Actor::user($seller, '10.0.0.2');
$asAdmin  = Actor::admin(1, '10.0.0.9');

harness_reset_container();
$c      = Container::root();
$svc    = $c->get(MessagingService::class);
$mod    = $c->get(MessageModeration::class);
$events = $c->get(DispatcherInterface::class);
$counts = static fn (): array => ReviewQueue::getInstance()->counts();
$both   = static fn (): array => [$counts()['message.held'], $counts()['conversation.reported']];
$hold   = static function (MessageSending $e): void {
    $e->hold('test');
};
$held = static function (int $item, string $body, Actor $actor) use ($svc, $events, $hold) {
    $events->listen(MessageSending::class, $hold);
    try {
        return $svc->start($item, $body, $actor);
    } finally {
        $events->remove(MessageSending::class, $hold);
    }
};
$seen = [];
$events->listen(MessageHeld::class, static function (MessageHeld $e) use (&$seen): void {
    $seen[] = $e->messageId();
});

harness_section('a held message');
pin('nothing waits at first', [0, 0], $both());
$first = $held($bike, 'Is the secret code 4321?', $asBuyer);
pin('a held message counts on the next read', [1, 0], $both());
$second = $held($bike, 'A second one', $asBuyer);
pin('and the next one too', [2, 0], $both());
$open = $svc->start($lamp, 'Hello', $asBuyer);
pin('a sent message does not count', [2, 0], $both());

harness_section('releasing and removing');
$mod->release($first->messageId(), $asAdmin);
pin('releasing lowers the count', [1, 0], $both());
$mod->remove($second->messageId(), $asAdmin);
pin('removing lowers it', [0, 0], $both());

harness_section('a reported thread');
$conv = $open->conversationId();
$svc->report($conv, 'spam', $asSeller);
pin('a reported thread counts', [0, 1], $both());
$mod->clearReport($conv, $asAdmin);
pin('clearing the report lowers it', [0, 0], $both());
$svc->report($conv, 'scam', $asSeller);
pin('a second report counts again', [0, 1], $both());
$mod->close($conv, $asAdmin);
pin('closing the thread lowers it', [0, 0], $both());

harness_section('what the queue is told');
pin('the held event fired for each held message', [$first->messageId(), $second->messageId()], $seen);

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
