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

namespace mindstellar\messaging;

use mindstellar\admin\review\ReviewMail;
use mindstellar\container\Container;
use mindstellar\listing\ListingStore;
use mindstellar\messaging\event\ConversationReported;
use mindstellar\messaging\event\MessageHeld;
use mindstellar\user\UserStore;

/**
 * Tells the admins about a held message or a reported conversation. The mail names the sender
 * and the listing, never the message.
 */
final class MessageReviewMail
{
    public static function onMessageHeld(MessageHeld $event): void
    {
        ReviewMail::getInstance()->notifyGeneric('message.held', $event->messageId(), static function () use ($event): array {
            $sender = UserStore::find($event->senderId());

            return [
                'text' => trim((string) ($sender['s_name'] ?? '') . ' - ' . self::listingTitle($event->conversationId()), ' -'),
                'path' => '?page=messages',
            ];
        });
    }

    public static function onConversationReported(ConversationReported $event): void
    {
        ReviewMail::getInstance()->notifyGeneric('conversation.reported', $event->conversationId(), static fn (): array => [
            'text' => trim(self::listingTitle($event->conversationId()) . ' - ' . $event->reason(), ' -'),
            'path' => '?page=messages&action=reported',
        ]);
    }

    private static function listingTitle(int $conversationId): string
    {
        $conversation = Container::root()->get(ConversationStore::class)->find($conversationId);
        if ($conversation === null) {
            return '';
        }
        $itemId = (int) $conversation['fk_i_item_id'];

        return ListingStore::titles([$itemId], osc_language())[$itemId] ?? '';
    }
}
