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

use Cookie;
use mindstellar\security\AdminTwoFactor;
use mindstellar\security\SignedPayload;

/**
 * A signed cookie on the admin path that signs an admin in again when the server lost the
 * session, as a deploy or a restart does. The browser drops it when it closes.
 */
final class AdminReturnCookie
{
    public const COOKIE = 'oc_admin_return';

    private const PURPOSE = 'admin-return';

    /** Seconds the cookie stays valid after the last admin page. */
    public const TTL = 8 * 3600;

    /** Seconds after sign-in when renewals stop, so a stolen copy cannot be renewed for ever. */
    public const MAX_AGE = 24 * 3600;

    /** An admin page renews a cookie older than this many seconds. */
    public const RENEW_AFTER = 300;

    private function __construct()
    {
    }

    /**
     * Set the cookie for a signed-in admin.
     *
     * @param array<string,mixed> $admin the t_admin row
     * @param int|null            $since when the admin signed in; now when null
     */
    public static function issue(array $admin, string $locale, ?int $since = null, ?int $now = null): void
    {
        $now   = $now ?? time();
        $since = $since ?? $now;
        $token = SignedPayload::pack(
            self::PURPOSE,
            ['a' => (int) $admin['pk_i_id'], 's' => AuthStamp::of($admin), 'b' => self::binding($admin), 'l' => $locale, 'f' => $since, 'i' => $now],
            min(self::TTL, $since + self::MAX_AGE - $now),
            0,
            $now
        );
        $_COOKIE[self::COOKIE] = $token;
        Cookie::write(self::COOKIE, $token, 0, osc_admin_cookie_path());
    }

    /**
     * On an admin page: renew the cookie while the session lives.
     */
    public static function keep(?int $now = null): void
    {
        $now     = $now ?? time();
        $session = \Session::getInstance();
        $adminId = (int) $session->_get('adminId');
        $locale  = (string) $session->_get('adminLocale');
        $since   = (int) $session->_get('adminSince') ?: $now;
        if ($since === $now && session_status() === PHP_SESSION_ACTIVE) {
            // A session from before this cookie existed holds no sign-in time.
            $session->_set('adminSince', $since);
        }
        if ($now >= $since + self::MAX_AGE) {
            return;
        }
        $data = SignedPayload::unpack(self::PURPOSE, self::token(), $now);
        if ($data !== null
            && [$data['a'] ?? null, $data['s'] ?? null, $data['l'] ?? null] === [$adminId, (int) $session->_get('adminStamp'), $locale]
            && $now - (int) ($data['i'] ?? 0) < self::RENEW_AFTER
        ) {
            return;
        }
        $admin = \Admin::getInstance()->findByPrimaryKey($adminId);
        if (isset($admin['pk_i_id'])) {
            self::issue($admin, $locale, $since, $now);
        }
    }

    /**
     * The admin, language and sign-in time the request's cookie names, or null when it is forged or expired,
     * or the admin changed the password, changed two-step sign-in or signed out everywhere since.
     *
     * @return array{admin:array<string,mixed>,locale:string,since:int}|null
     */
    public static function read(?int $now = null): ?array
    {
        $token = self::token();
        $data  = $token === '' ? null : SignedPayload::unpack(self::PURPOSE, $token, $now);
        if ($data === null) {
            return null;
        }
        $admin = \Admin::getInstance()->findByPrimaryKey((int) ($data['a'] ?? 0));
        if (!isset($admin['pk_i_id'])
            || ($data['s'] ?? null) !== AuthStamp::of($admin)
            || !hash_equals(self::binding($admin), (string) ($data['b'] ?? ''))
        ) {
            return null;
        }

        return ['admin' => $admin, 'locale' => (string) ($data['l'] ?? ''), 'since' => (int) ($data['f'] ?? 0)];
    }

    /**
     * Hold this admin in a new session.
     *
     * @param array<string,mixed> $admin the t_admin row
     * @param int|null            $since when the admin signed in; now when null
     */
    public static function startSession(array $admin, string $locale, ?int $since = null): void
    {
        // A new session id, so one planted before sign-in is useless.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $session = \Session::getInstance();
        $session->_set('adminId', $admin['pk_i_id']);
        $session->_set('adminUserName', $admin['s_username']);
        $session->_set('adminName', $admin['s_name']);
        $session->_set('adminEmail', $admin['s_email']);
        $session->_set('adminStamp', AuthStamp::of($admin));
        $session->_set('adminLocale', $locale);
        $session->_set('adminSince', $since ?? time());
    }

    /**
     * Drop the cookie. A public page never receives it, so there a live admin session is the
     * sign that the browser holds one; call this before the session ends.
     *
     * @param bool $always drop it with no such sign, as a sign-out does
     */
    public static function clear(bool $always = false): void
    {
        if ($always || self::token() !== '' || \Session::getInstance()->_get('adminId') != '') {
            unset($_COOKIE[self::COOKIE]);
            Cookie::write(self::COOKIE, '', time() - 3600, osc_admin_cookie_path());
        }
    }

    /**
     * A fingerprint of the password hash and the two-step secret, so changing either ends the cookie.
     *
     * @param array<string,mixed> $admin
     */
    private static function binding(array $admin): string
    {
        return hash_hmac('sha256', 'admin-return|' . AdminTwoFactor::rememberBinding($admin), \mindstellar\security\SigningKey::get());
    }

    private static function token(): string
    {
        $token = $_COOKIE[self::COOKIE] ?? '';

        return is_string($token) ? $token : '';
    }
}
