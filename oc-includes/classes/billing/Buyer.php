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

namespace mindstellar\billing;

use mindstellar\exception\InvalidException;
use mindstellar\user\AddressBook;

/**
 * Who places an order: a user (id above 0) or a guest known by e-mail only. An order keeps these
 * values in its `_buyer` meta, so its mails reach the buyer whatever happens to the account.
 */
final class Buyer
{
    /** Longest e-mail a guest may give, as t_user.s_email holds. */
    public const EMAIL_MAX = 100;

    private function __construct(
        public readonly int $userId,
        public readonly string $email,
        public readonly string $name,
        public readonly string $phone
    ) {
    }

    /**
     * The buyer behind a t_user row.
     *
     * @param array<string,mixed> $row
     */
    public static function ofUser(array $row): self
    {
        return new self((int) ($row['pk_i_id'] ?? 0), (string) ($row['s_email'] ?? ''), (string) ($row['s_name'] ?? ''), (string) ($row['s_phone_mobile'] ?? ''));
    }

    /**
     * A guest. The e-mail is trimmed and lower-cased, so one mailbox is one buyer in every count.
     *
     * @throws InvalidException at `/contact/email` (invalid, banned)
     */
    public static function guest(string $email, string $name = '', string $phone = ''): self
    {
        $email = self::normalise($email);
        if ($email === '' || mb_strlen($email, 'UTF-8') > self::EMAIL_MAX || !osc_validate_email($email)) {
            throw new InvalidException('/contact/email', 'invalid', _m('Enter a valid e-mail address'));
        }
        if (osc_is_email_banned($email, osc_ban_rules())) {
            throw new InvalidException('/contact/email', 'banned', _m('Your current email is not allowed'));
        }

        return new self(
            0,
            $email,
            mb_substr(trim($name), 0, AddressBook::ADDRESS['name'], 'UTF-8'),
            mb_substr(trim($phone), 0, AddressBook::ADDRESS['phone'], 'UTF-8')
        );
    }

    /**
     * An e-mail as every guest count, claim and order key compares it: trimmed and lower-cased.
     */
    public static function normalise(string $email): string
    {
        return mb_strtolower(trim($email), 'UTF-8');
    }

    public function isGuest(): bool
    {
        return $this->userId === 0;
    }

    /**
     * The `_buyer` meta an order keeps.
     *
     * @return array{email:string,name:string,phone:string}
     */
    public function meta(): array
    {
        return ['email' => $this->email, 'name' => $this->name, 'phone' => $this->phone];
    }
}
