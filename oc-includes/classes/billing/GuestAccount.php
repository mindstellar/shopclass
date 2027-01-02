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

namespace mindstellar\billing;

use mindstellar\auth\Actor;
use mindstellar\database\Db;
use mindstellar\exception\ForbiddenException;
use mindstellar\exception\InvalidException;
use mindstellar\mail\CoreEmails;
use mindstellar\model\KeyValue;
use mindstellar\security\RateLimit;
use mindstellar\security\SignedPayload;
use mindstellar\user\AccountService;
use mindstellar\user\UserStore;

/**
 * A guest's account from their order page. The buyer asks for a mail; its link proves the
 * mailbox, and only then is an account made or the orders of that e-mail joined to one.
 * Nobody is signed in on either step.
 */
final class GuestAccount
{
    public const PURPOSE = 'guest-account';

    /** How long the mailed link works. */
    public const TTL = 86400;

    /** What finish() did: made an account, joined an existing one, nothing, or needs that account's sign-in. */
    public const CREATED = 'created';
    public const JOINED  = 'joined';
    public const NONE    = 'none';
    public const SIGN_IN = 'sign_in';

    /** Mails a day for one order. */
    private const PER_DAY = 5;

    /** Seconds between two mails for one order. */
    private const GAP = 600;

    private const GAP_GROUP   = 'guest_account_offer';
    private const DAY_CONTEXT = 'guest_account_offer';

    private function __construct()
    {
    }

    /**
     * Whether the order page may offer an account: a guest order on a site that takes sign-ups.
     */
    public static function offered(Order $order): bool
    {
        return $order->isGuest() && AccountService::signUpOpen() === null;
    }

    /**
     * Mail the buyer the link that makes or joins their account. The caller checked the order's
     * key; it answers the same whatever happened here, so nothing tells whether an account exists.
     */
    public static function offer(Order $order, ?int $now = null): void
    {
        $now ??= time();
        if (!self::offered($order) || $order->buyerEmail() === '') {
            return;
        }
        if (!(new KeyValue())->claim(self::GAP_GROUP, (string) $order->getId(), $now + self::GAP, 'sent', null, $now)
            || !RateLimit::hit(self::DAY_CONTEXT, (string) $order->getId(), self::PER_DAY, 86400, false, $now)) {
            return;
        }
        CoreEmails::guestAccount($order, osc_core_url('billing_guest_claim', ['t' => self::token($order, $now)]));
    }

    /**
     * The link's token: the order and a hash of its e-mail, for TTL seconds.
     */
    public static function token(Order $order, ?int $now = null): string
    {
        return SignedPayload::pack(self::PURPOSE, ['o' => $order->getId(), 'e' => self::emailHash($order->buyerEmail())], self::TTL, 0, $now);
    }

    /**
     * The order a token was made for, while it is signed for this purpose, not expired, and the
     * order's e-mail is still the one it was sent to; else null.
     */
    public static function opened(string $token, ?int $now = null): ?Order
    {
        $data  = $token === '' ? null : SignedPayload::unpack(self::PURPOSE, $token, $now);
        $order = is_int($data['o'] ?? null) && is_string($data['e'] ?? null) ? OrderStore::find($data['o']) : null;

        return $order !== null && $order->isGoods() && $order->buyerEmail() !== '' && hash_equals(self::emailHash($order->buyerEmail()), $data['e']) ? $order : null;
    }

    /**
     * Make the account for a proven e-mail, or join its orders to the active account that has it
     * when $signedIn is that account: the mailbox shows who owns the e-mail, not who made the
     * account. Signed out, the answer is SIGN_IN. An account that is not active or is blocked gets
     * nothing; its orders join at activation.
     *
     * @param int $signedIn the signed-in user, 0 for none
     *
     * @return array{result:string,url:string} url: where a new account sets its password
     */
    public static function finish(Order $order, int $signedIn = 0): array
    {
        $email = Buyer::normalise($order->buyerEmail());

        return Db::transaction(static function () use ($order, $email, $signedIn): array {
            // A new account takes over the e-mail's listings: locked before any plain read, and before
            // the e-mail's order row, as a sign-up confirmation does.
            UserStore::lockGuestListings($email);
            // Two finishes for one e-mail wait for each other, so only one makes the account.
            GuestOrders::lock($email);
            $user = \User::getInstance()->findByEmail($email);
            if (is_array($user) && (int) ($user['pk_i_id'] ?? 0) > 0) {
                if ((int) $user['b_active'] !== 1 || (int) $user['b_enabled'] !== 1) {
                    return ['result' => self::NONE, 'url' => ''];
                }
                if ($signedIn !== (int) $user['pk_i_id']) {
                    return ['result' => $signedIn === 0 ? self::SIGN_IN : self::NONE, 'url' => ''];
                }
                GuestOrders::claim((int) $user['pk_i_id'], (string) $user['s_email']);

                return ['result' => self::JOINED, 'url' => ''];
            }
            if (AccountService::signUpOpen() !== null) {
                return ['result' => self::NONE, 'url' => ''];
            }
            $name = trim($order->buyerName());
            try {
                // The verified sign-up claims the e-mail's guest orders and listings itself.
                $made = (new AccountService())->registerVerified(
                    ['s_name' => $name !== '' ? $name : strstr($email, '@', true), 's_email' => $email],
                    Actor::guest(get_ip())
                );
            } catch (InvalidException|ForbiddenException) {
                return ['result' => self::NONE, 'url' => ''];
            }
            $code = \User::getInstance()->issuePassCode($made['id'], \User::PASS_CODE_RESET);

            return ['result' => self::CREATED, 'url' => osc_forgot_user_password_confirm_url($made['id'], $code)];
        });
    }

    private static function emailHash(string $email): string
    {
        return hash('sha256', Buyer::normalise($email));
    }
}
