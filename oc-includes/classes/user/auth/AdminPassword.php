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

namespace mindstellar\auth;

use mindstellar\database\Db;
use mindstellar\security\SignedPayload;

/**
 * An admin's new password, from the profile screen, the recovery link and the CLI alike: it is
 * stored and the admin is signed out everywhere in one transaction.
 */
final class AdminPassword
{
    /** How long a reset link works, in seconds: as long as a user's. */
    public const RESET_TTL = 86400;

    private function __construct()
    {
    }

    /**
     * @param array<string,mixed> $also other t_admin columns to write with it, such as a used-up reset code
     *
     * @return bool whether the admin exists and the password was stored
     * @throws \mindstellar\database\DbException
     */
    public static function set(int $adminId, string $new, array $also = []): bool
    {
        $values = ['s_password' => osc_hash_password($new)] + $also + ['s_secret' => null];

        return (bool) Db::transaction(static function () use ($adminId, $values): bool {
            if (AdminStore::update($adminId, $values) === 0) {
                return false;
            }

            return SignOut::everywhereAdmin($adminId);
        });
    }

    /**
     * Store a fresh hash of the password the admin just signed in with. Unlike set(), other
     * sessions stay signed in; a failed write is ignored so the sign-in still goes ahead.
     *
     * @return string the new hash
     */
    public static function rehash(int $adminId, string $password): string
    {
        $hash = osc_hash_password($password);
        try {
            AdminStore::update($adminId, ['s_password' => $hash]);
        } catch (\mindstellar\database\DbException) {
        }

        return $hash;
    }

    /**
     * Start a password reset: store a fingerprint of a new random code and return the code
     * for the e-mailed link. A failed write is ignored, so the reply never shows whether the account exists.
     */
    public static function issueReset(int $adminId): string
    {
        require_once dirname(__DIR__, 3) . '/osclass/helpers/hSecurity.php';
        $code = SignedPayload::pack('admin-reset', ['c' => osc_genRandomPassword(40), 'e' => self::emailMark(AdminStore::find($adminId, ['s_email']))], self::RESET_TTL);
        try {
            AdminStore::update($adminId, ['s_secret' => \mindstellar\security\ActionToken::hash($code)]);
        } catch (\mindstellar\database\DbException) {
        }

        return $code;
    }

    /**
     * The admin a reset link was mailed to.
     *
     * @return array<string,string|null>|false false when the link is wrong, used, too old or mailed to another address
     */
    public static function findByReset(int $adminId, string $code): array|false
    {
        $payload = SignedPayload::unpack('admin-reset', $code);
        if ($payload === null) {
            return false;
        }
        $admin = \Admin::getInstance()->findByIdSecret($adminId, \mindstellar\security\ActionToken::hash($code));

        return $admin && hash_equals(self::emailMark($admin), (string) ($payload['e'] ?? '')) ? $admin : false;
    }

    /**
     * Ties a reset link to the address it was mailed to, so a new address ends the link.
     *
     * @param array<string,mixed>|null $admin
     */
    private static function emailMark(?array $admin): string
    {
        return hash('sha256', (string) ($admin['s_email'] ?? ''));
    }

    /**
     * The admin's current sign-out stamp, for the screen that keeps its own session signed in
     * after the admin changes their own password.
     *
     * @return int|null null when there is no such admin
     * @throws \mindstellar\database\DbException
     */
    public static function stamp(int $adminId): ?int
    {
        $row = $adminId > 0
            ? AdminStore::stampRow($adminId)
            : null;

        return $row === null ? null : AuthStamp::of($row);
    }
}
