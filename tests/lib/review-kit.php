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
 * For tests that need a plugin review kind: review_kit_load() adds `kit.thing` through the real
 * `admin_review_kinds` hook, review_kit_unload() is the plugin being off. The kind's count and
 * whether it throws are in review_kit_state(). Load it after boot.php.
 */

use mindstellar\admin\review\event\ReviewKindsCollecting;
use mindstellar\admin\review\ReviewKind;
use mindstellar\admin\review\ReviewQueue;
use mindstellar\boot\CoreServices;

/**
 * @return array{count:int,throws:bool,typed:bool,bad:bool} what the kit's kind reports
 */
function &review_kit_state(): array
{
    static $state = ['count' => 0, 'throws' => false, 'typed' => false, 'bad' => false];

    return $state;
}

/**
 * A kind of the kit. A plugin that forgets adminsOnly is what the kit plays, to see core force it.
 */
function review_kit_kind(string $id, string $page = 'items'): ReviewKind
{
    return new ReviewKind(
        id: $id,
        text: static fn (int $n): string => sprintf('%d kit thing waits', $n),
        link: '?page=kitthing',
        menu: 'plugins',
        submenu: 'plugins_manage',
        page: $page,
        source: 'Kit plugin',
        type: ReviewKind::WARNING,
        count: static function (): int {
            $state = &review_kit_state();
            if ($state['throws']) {
                throw new RuntimeException('the kit cannot count');
            }

            return $state['count'];
        },
        mailPref: ['kit', 'notify_thing'],
        mailLabel: static fn (): string => 'Kit thing'
    );
}

/** The hook callback the kit adds, so unloading removes the same one. */
function review_kit_callback(): Closure
{
    static $callback = null;

    return $callback ??= static function (ReviewKindsCollecting $event): void {
        $event->add(review_kit_kind('kit.thing'));
        if (review_kit_state()['bad']) {
            $event->add(review_kit_kind('listing.held'));
            $event->add(review_kit_kind('NoDot'));
        }
    };
}

/** The typed listener the kit adds. */
function review_kit_typed(): Closure
{
    static $listener = null;

    return $listener ??= static function (ReviewKindsCollecting $event): void {
        if (review_kit_state()['typed']) {
            $event->add(review_kit_kind('kit.typed'));
        }
    };
}

/** A new queue, so the next read starts afresh. */
function review_kit_queue(): ReviewQueue
{
    $queue = new ReviewQueue();
    test_instance(ReviewQueue::class, $queue);

    return $queue;
}

function review_kit_load(): ReviewQueue
{
    osc_remove_hook('admin_review_kinds', review_kit_callback());
    osc_add_hook('admin_review_kinds', review_kit_callback());
    $events = CoreServices::dispatcher();
    $events->remove(ReviewKindsCollecting::class, review_kit_typed());
    $events->listen(ReviewKindsCollecting::class, review_kit_typed());

    return review_kit_queue();
}

function review_kit_unload(): ReviewQueue
{
    osc_remove_hook('admin_review_kinds', review_kit_callback());
    CoreServices::dispatcher()->remove(ReviewKindsCollecting::class, review_kit_typed());

    return review_kit_queue();
}
