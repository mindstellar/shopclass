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
use mindstellar\billing\OrderStore;
use mindstellar\billing\ReturnIndex;
use mindstellar\messaging\ConversationStore;
use mindstellar\messaging\MessageStore;
use mindstellar\moderation\ListingReviewQuery;

/**
 * The kinds of things core counts for the admin, limited to the ones this site has.
 */
final class ReviewKinds
{
    /** @var array<string,ReviewKind>|null */
    private ?array $shown = null;

    /**
     * The kinds this site shows, by id: message kinds while messaging is on, order kinds in a shop.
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
                static fn (int $n): string => sprintf(_n('%d listing waits for approval', '%d listings wait for approval', $n), $n),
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
        $this->shown = [];
        foreach ($kinds as $kind) {
            $this->shown[$kind->id] = $kind;
        }

        return $this->shown;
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

        return array_values(array_filter($kinds, static fn (ReviewKind $kind): bool => in_array($kind->page, $pages, true)));
    }
}
