<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace mindstellar\admin\review;

use mindstellar\admin\ModeratorAccess;
use mindstellar\admin\review\event\ReviewKindsCollecting;
use mindstellar\billing\OrderStore;
use mindstellar\billing\ReturnIndex;
use mindstellar\container\Container;
use mindstellar\event\DispatcherInterface;
use mindstellar\messaging\ConversationStore;
use mindstellar\messaging\MessageStore;
use mindstellar\moderation\ListingReviewQuery;
use mindstellar\user\role\UserRoles;
use mindstellar\user\role\UserRoleStore;

/**
 * The kinds of things core counts for the admin, limited to the ones this site has.
 */
final class ReviewKinds
{
    /** Ids core uses, on any site, or keeps for its own mails; a plugin's kind may not take one. */
    private const CORE_IDS = [
        'listing.held', 'listing.flagged', 'listing.reported', 'listing.new', 'listing.edited', 'comment.pending',
        'comment.new', 'user.new', 'message.held', 'conversation.reported', 'order.return', 'order.to_ship', 'role.request',
    ];

    /** @var array<string,ReviewKind>|null */
    private ?array $shown = null;

    /**
     * The kinds this site shows, by id: message kinds while messaging is on, order kinds in a shop, role
     * requests while a role is registered, and the kinds plugins add on `admin_review_kinds`.
     *
     * @return array<string,ReviewKind>
     */
    public function shown(): array
    {
        if ($this->shown !== null) {
            return $this->shown;
        }
        $listings = osc_mode_text(__('Listings'), __('Products'));
        $billing  = __('Billing');
        $kinds    = [
            new ReviewKind(
                'listing.held',
                static fn (int $n): string => sprintf(_n('%d new or edited listing waits for approval', '%d new or edited listings wait for approval', $n), $n),
                '?page=items&waiting=1',
                'items',
                'items_manage',
                'items',
                $listings,
                ReviewKind::WARNING,
                static fn (): int => ListingReviewQuery::waiting()
            ),
            new ReviewKind(
                'listing.flagged',
                static fn (int $n): string => sprintf(_n('%d listing hidden by the keyword filter', '%d listings hidden by the keyword filter', $n), $n),
                '?page=items&action=items_reported',
                'items',
                'items_reported',
                'items',
                $listings,
                ReviewKind::WARNING,
                static fn (): int => ListingReviewQuery::flagged()
            ),
            new ReviewKind(
                'listing.reported',
                static fn (int $n): string => sprintf(_n('%d reported listing', '%d reported listings', $n), $n),
                '?page=items&action=items_reported',
                'items',
                'items_reported',
                'items',
                $listings,
                ReviewKind::WARNING,
                static fn (): int => ListingReviewQuery::reported()
            ),
            new ReviewKind(
                'comment.pending',
                static fn (int $n): string => sprintf(_n('%d comment waits for review', '%d comments wait for review', $n), $n),
                '?page=comments',
                'items',
                'items_comments',
                'comments',
                $listings,
                ReviewKind::WARNING,
                static fn (): int => (int) \ItemComment::getInstance()->countAll(\ItemComment::PENDING)
            ),
        ];
        if (osc_messaging_enabled()) {
            $kinds[] = new ReviewKind(
                'message.held',
                static fn (int $n): string => sprintf(_n('%d message held for review', '%d messages held for review', $n), $n),
                '?page=messages',
                'items',
                'items_messages',
                'messages',
                $listings,
                ReviewKind::WARNING,
                static fn (): int => (new MessageStore())->countHeld()
            );
            $kinds[] = new ReviewKind(
                'conversation.reported',
                static fn (int $n): string => sprintf(_n('%d reported conversation', '%d reported conversations', $n), $n),
                '?page=messages&action=reported',
                'items',
                'items_messages',
                'messages',
                $listings,
                ReviewKind::WARNING,
                static fn (): int => (new ConversationStore(new MessageStore()))->countReported()
            );
        }
        if (osc_is_shop_mode() && osc_billing_enabled()) {
            // A shop with returns never switched on has no index rows, so this counts 0.
            $kinds[] = new ReviewKind(
                'order.return',
                static fn (int $n): string => sprintf(_n('%d return to answer', '%d returns to answer', $n), $n),
                '?page=billing&action=returns',
                'billing',
                'billing_orders',
                'billing',
                $billing,
                ReviewKind::INFO,
                static fn (): int => ReturnIndex::counts()['requested']
            );
            $kinds[] = new ReviewKind(
                'order.to_ship',
                static fn (int $n): string => sprintf(_n('%d order to ship', '%d orders to ship', $n), $n),
                '?page=billing&toShip=1',
                'billing',
                'billing_orders',
                'billing',
                $billing,
                ReviewKind::INFO,
                static fn (): int => OrderStore::toShipCount(),
                true
            );
        }
        $roles = Container::root()->get(UserRoles::class);
        if ($roles->any()) {
            $kinds[] = new ReviewKind(
                id: 'role.request',
                text: static fn (int $n): string => sprintf(_n('%d role request waits', '%d role requests wait', $n), $n),
                link: '?page=users&requests=1',
                menu: 'users',
                submenu: 'users_manage',
                page: 'users',
                source: __('Users'),
                type: ReviewKind::WARNING,
                count: static fn (): int => Container::root()->get(UserRoleStore::class)->countWaiting(array_keys($roles->all())),
                adminsOnly: true,
                mailPref: ['osclass', 'notify_review_roles'],
                mailLabel: static fn (): string => __('Role request')
            );
        }
        $shown = [];
        foreach ($kinds as $kind) {
            $shown[$kind->id] = $kind;
        }
        foreach ($this->pluginKinds() as $kind) {
            $shown[$kind->id] ??= $kind;
        }
        // Plugins that are not loaded yet may still add kinds, so an early read is not kept.
        if (\Plugins::loaded()) {
            $this->shown = $shown;
        }

        return $shown;
    }

    /**
     * @return list<ReviewKind> the kinds plugins added that are fit to show
     */
    private function pluginKinds(): array
    {
        $event = new ReviewKindsCollecting();
        try {
            Container::root()->get(DispatcherInterface::class)->dispatch($event);
        } catch (\Throwable $e) {
            error_log('ReviewKinds: admin_review_kinds failed: ' . $e->getMessage());
        }
        $out = [];
        foreach ($event->kinds() as $kind) {
            if (!preg_match('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/', $kind->id) || in_array($kind->id, self::CORE_IDS, true)
                || !str_starts_with($kind->link, '?') || isset($out[$kind->id])) {
                error_log('ReviewKinds: the kind "' . $kind->id . '" was left out: a plugin kind needs an id like plugin.thing that core does not use, a link starting with "?", and may be added once.');
                continue;
            }
            $out[$kind->id] = $kind->forPlugin();
        }

        return array_values($out);
    }

    /**
     * The shown kinds an admin may open: a moderator gets only those whose page they can open.
     *
     * @return list<ReviewKind>
     */
    public function visible(bool $moderator): array
    {
        $kinds = array_values($this->shown());
        if (!$moderator) {
            return $kinds;
        }
        $pages = ModeratorAccess::pages();

        return array_values(array_filter($kinds, static fn (ReviewKind $kind): bool => !$kind->adminsOnly && in_array($kind->page, $pages, true)));
    }
}
