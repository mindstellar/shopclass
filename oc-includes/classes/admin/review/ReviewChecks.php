<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace mindstellar\admin\review;

use mindstellar\admin\AdminNotices;

/**
 * Puts one bell row on the admin panel for each kind of review this admin may open.
 */
final class ReviewChecks
{
    /** Id prefix of core's rows in the bell. */
    public const PREFIX = 'review:';

    /**
     * Add a standing check for each kind visible to the signed-in admin. The numbers come from
     * the queue's counts, read once per request when the bell is first drawn.
     */
    public static function register(?AdminNotices $notices = null, ?ReviewQueue $queue = null, ?bool $moderator = null): void
    {
        $notices   ??= AdminNotices::getInstance();
        $queue     ??= ReviewQueue::getInstance();
        $moderator ??= (bool) osc_is_moderator();
        $read      = static fn (): array => $queue->counts();
        foreach ($queue->visible($moderator) as $kind) {
            $id = $kind->id;
            $notices->addCheck(
                [
                    'id'         => self::PREFIX . $id,
                    'type'       => $kind->type,
                    'text'       => static fn (): string => $kind->text($read()[$id] ?? 0),
                    'link'       => $kind->link,
                    'link_label' => __('Review'),
                    'menu'       => $kind->menu,
                    'submenu'    => $kind->submenu,
                    'source'     => $kind->source,
                    // visible() already left out what a moderator cannot open.
                    'moderator'  => true,
                ],
                static fn (): bool => ($read()[$id] ?? 0) > 0
            );
        }
    }
}
