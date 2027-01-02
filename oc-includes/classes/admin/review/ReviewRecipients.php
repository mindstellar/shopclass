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

/**
 * Who gets an admin mail: every administrator, and a moderator only for a page they can open.
 */
final class ReviewRecipients
{
    /** A page no moderator can open, for a kind only full admins are told about. */
    public const ADMINS_ONLY = '(administrators)';

    /**
     * Every administrator, and the moderators who can open $page.
     *
     * @return list<array{email:string,name:string}>
     */
    public static function forPage(string $page): array
    {
        return self::moderatorsMayOpen($page) ? self::all(null) : self::all(false);
    }

    /**
     * Every admin account, moderators included.
     *
     * @return list<array{email:string,name:string}>
     */
    public static function everyone(): array
    {
        return self::all(null);
    }

    /**
     * @return list<array{email:string,name:string}>
     */
    public static function administrators(): array
    {
        return self::all(false);
    }

    /**
     * @return list<array{email:string,name:string}>
     */
    public static function moderators(): array
    {
        return self::all(true);
    }

    /** Whether a moderator can open the admin $page, as ModeratorAccess::pages() names it. */
    public static function moderatorsMayOpen(string $page): bool
    {
        return in_array($page, ModeratorAccess::pages(), true);
    }

    /**
     * @return list<array{email:string,name:string}>
     */
    private static function all(?bool $moderators): array
    {
        $list = [];
        foreach ((array) \Admin::getInstance()->listAll() as $admin) {
            $email = trim((string) ($admin['s_email'] ?? ''));
            if ($email === '' || ($moderators !== null && $moderators !== !empty($admin['b_moderator']))) {
                continue;
            }
            $list[] = ['email' => $email, 'name' => (string) ($admin['s_name'] ?? '')];
        }

        return $list;
    }
}
