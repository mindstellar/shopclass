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

use mindstellar\billing\event\ReturnDecided;
use mindstellar\billing\event\ReturnRequested;
use mindstellar\database\Db;
use mindstellar\messaging\event\ConversationReported;
use mindstellar\messaging\event\MessageHeld;
use mindstellar\user\role\event\RoleRequestDecided;
use mindstellar\user\role\event\RoleRequested;

/**
 * Where everything that waits for the admin reports itself. Sources call changed() when an item
 * starts waiting or is dealt with; admin screens read counts().
 */
final class ReviewQueue
{
    private static ?self $instance = null;

    /** Whether this request has already marked the counts stale since it last read them. */
    private bool $marked = false;

    /** @var array<string,int>|null this request's counts, until a change */
    private ?array $read = null;

    public function __construct(
        private ReviewKinds $kinds = new ReviewKinds(),
        private ReviewCounts $counts = new ReviewCounts()
    ) {
    }

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    /**
     * An item of $kind started waiting or was dealt with. Runs after the open transaction
     * commits, and never throws.
     */
    public function changed(string $kind): void
    {
        try {
            Db::afterCommit(function (): void {
                $this->read = null;
                if ($this->marked) {
                    return;
                }
                try {
                    $this->counts->markStale();
                    $this->marked = true;
                } catch (\Throwable $e) {
                    self::log('counts not marked stale: ' . $e->getMessage());
                }
            });
        } catch (\Throwable $e) {
            self::log('change not queued: ' . $e->getMessage());
        }
    }

    /**
     * How many wait, by kind id, for the kinds this site shows. Read once per request.
     *
     * @return array<string,int>
     */
    public function counts(): array
    {
        if ($this->read !== null) {
            return $this->read;
        }
        $this->marked = false;
        $stored       = [];
        $out          = [];
        foreach ($this->kinds->shown() as $id => $kind) {
            $out[$id] = 0;
            if (!$kind->live) {
                $stored[] = $kind;
            }
        }
        try {
            $out = $this->counts->read($stored) + $out;
        } catch (\Throwable $e) {
            self::log('counts not read: ' . $e->getMessage());
        }
        foreach ($this->kinds->shown() as $id => $kind) {
            if ($kind->live) {
                try {
                    $out[$id] = $kind->count();
                } catch (\Throwable $e) {
                    self::log($id . ' not counted: ' . $e->getMessage());
                }
            }
        }

        return $this->read = $out;
    }

    /**
     * Reported and keyword-hidden listings together, as the toolbar and dashboard show them.
     * The two kinds never hold the same listing: a reported one is not marked spam.
     *
     * @param array<string,int> $counts from counts()
     */
    public static function reportedListings(array $counts): int
    {
        return ($counts['listing.reported'] ?? 0) + ($counts['listing.flagged'] ?? 0);
    }

    /**
     * The kinds an admin may see; a moderator only those whose page they can open.
     *
     * @return list<ReviewKind>
     */
    public function visible(bool $moderator): array
    {
        return $this->kinds->visible($moderator);
    }

    /**
     * Every kind this site shows, whoever may open it.
     *
     * @return array<string,ReviewKind>
     */
    public function allKinds(): array
    {
        return $this->kinds->shown();
    }

    /** A kind this site shows, or null. */
    public function kind(string $id): ?ReviewKind
    {
        return $this->kinds->shown()[$id] ?? null;
    }

    public static function onRoleRequested(RoleRequested $event): void
    {
        self::getInstance()->changed('role.request');
    }

    public static function onRoleRequestDecided(RoleRequestDecided $event): void
    {
        self::getInstance()->changed('role.request');
    }

    public static function onMessageHeld(MessageHeld $event): void
    {
        self::getInstance()->changed('message.held');
    }

    public static function onConversationReported(ConversationReported $event): void
    {
        self::getInstance()->changed('conversation.reported');
    }

    public static function onReturnRequested(ReturnRequested $event): void
    {
        self::getInstance()->changed('order.return');
    }

    public static function onReturnDecided(ReturnDecided $event): void
    {
        self::getInstance()->changed('order.return');
    }

    private static function log(string $message): void
    {
        error_log('ReviewQueue: ' . $message);
    }
}
