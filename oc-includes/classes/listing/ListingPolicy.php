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

namespace mindstellar\listing;

use mindstellar\auth\Actor;
use mindstellar\container\Container;
use mindstellar\exception\ForbiddenException;
use mindstellar\moderation\ListingApproval;
use mindstellar\security\ActionThrottle;
use mindstellar\user\role\RolePolicy;
use mindstellar\user\role\UserRoles;

/**
 * Who may see, change and post listings, for the web pages and the API alike.
 */
final class ListingPolicy
{
    /** mayPost(): allowed. */
    public const ALLOWED = '';

    /** mayPost(): the site takes listings from signed-in users only. */
    public const REGISTERED_ONLY = 'registered_only';

    /** mayPost(): the site is a shop and only admins post. */
    public const SHOP_MODE = 'shop_mode';

    /** An admin blocked the listing, so its seller cannot edit it. */
    public const BLOCKED = 'blocked';

    /** maySpendOn(): the upgrade is only for a live listing, and this one is not. */
    public const NOT_LIVE = 'not_live';

    /** mayPost(): a ban rule matches the contact e-mail. */
    public const BANNED_EMAIL = 'banned_email';

    /** mayPost(): a ban rule matches the address. */
    public const BANNED_IP = 'banned_ip';

    private function __construct()
    {
    }

    /**
     * Whether the listing page shows the seller's contact: not on an expired listing, and not to
     * guests when only signed-in users may contact sellers.
     *
     * @param array<string,mixed> $item a t_item row
     */
    public static function contactIsOpen(array $item, bool $needsSignIn, bool $viewerIsUser, ?int $now = null): bool
    {
        return !($needsSignIn && !$viewerIsUser) && ListingStatus::of($item, $now) !== ListingStatus::EXPIRED;
    }

    /**
     * Whether the public view shows the seller's phone: the contact is open and the site does not hide phones.
     * The REST listing and the page's structured data both ask here.
     *
     * @param array<string,mixed> $item a t_item row
     */
    public static function phoneIsPublic(array $item, bool $hidePhone, bool $needsSignIn, bool $viewerIsUser, ?int $now = null): bool
    {
        return !$hidePhone && self::contactIsOpen($item, $needsSignIn, $viewerIsUser, $now);
    }

    /**
     * Not validated, disabled or spam. An expired listing is not hidden: its own page still
     * shows it, with a notice, while search and lists leave it out through ListingStatus.
     *
     * @param array<string,mixed> $item a t_item row
     */
    public static function isHidden(array $item): bool
    {
        return (int) ($item['b_active'] ?? 0) !== 1
            || (int) ($item['b_enabled'] ?? 0) === 0
            || (int) ($item['b_spam'] ?? 0) === 1;
    }

    /**
     * @param array<string,mixed> $item a t_item row
     */
    public static function isOwner(array $item, Actor $actor): bool
    {
        return $actor->userId() !== null && (int) ($item['fk_i_user_id'] ?? 0) === $actor->userId();
    }

    /**
     * One listing on its own page or at its own API address: everyone unless it is hidden,
     * and then its owner and admins.
     *
     * @param array<string,mixed> $item a t_item row
     */
    public static function canView(array $item, Actor $actor): bool
    {
        return $actor->isAdmin() || !self::isHidden($item) || self::isOwner($item, $actor);
    }

    /**
     * Edit, delete or remove photos: an admin, the owner, or for a guest listing whoever
     * sends its edit secret.
     *
     * @param array<string,mixed> $item a t_item row
     */
    public static function canManage(array $item, Actor $actor): bool
    {
        if ($actor->isAdmin() || self::isOwner($item, $actor)) {
            return true;
        }

        return empty($item['fk_i_user_id']) && self::holdsSecret($item, $actor);
    }

    /**
     * The listing when this actor may manage it, else null.
     *
     * @return array<string,mixed>|null a t_item row
     */
    public static function manageable(int $id, Actor $actor): ?array
    {
        $item = $id > 0 ? \Item::getInstance()->findByPrimaryKey($id) : null;

        return is_array($item) && isset($item['pk_i_id']) && self::canManage($item, $actor) ? $item : null;
    }

    /**
     * Whether the actor sent the listing's edit secret, as the links in its e-mails carry it.
     *
     * @param array<string,mixed> $item a t_item row
     */
    public static function holdsSecret(array $item, Actor $actor): bool
    {
        return $actor->secret() !== '' && hash_equals((string) ($item['s_secret'] ?? ''), $actor->secret());
    }

    /**
     * Whether a photo row belongs to the listing and matches the code sent with it.
     *
     * @param array<string,mixed>|mixed $resource a listing photo row, or what a failed lookup returned
     * @param array<string,mixed>       $item
     * @param string                    $code     the photo's s_name as sent
     */
    public static function isPhotoOf(mixed $resource, array $item, string $code): bool
    {
        return is_array($resource)
            && isset($resource['fk_i_item_id'], $resource['s_name'], $item['pk_i_id'])
            && (int) $resource['fk_i_item_id'] === (int) $item['pk_i_id']
            && $code !== ''
            && hash_equals((string) $resource['s_name'], $code);
    }

    /**
     * Whether this actor may post a listing with this contact e-mail. Admins always may.
     *
     * In shop mode only a user posting as a held role that posts products may.
     *
     * @return string ALLOWED, SHOP_MODE, REGISTERED_ONLY, BANNED_EMAIL or BANNED_IP
     */
    public static function mayPost(Actor $actor, string $email): string
    {
        if ($actor->isAdmin()) {
            return self::ALLOWED;
        }
        if (osc_is_shop_mode() && !self::postsAsRole($actor)) {
            return self::SHOP_MODE;
        }
        if (self::requiresSignIn($actor)) {
            return self::REGISTERED_ONLY;
        }

        return match ((int) osc_is_banned($email, $actor->ip())) {
            1       => self::BANNED_EMAIL,
            2       => self::BANNED_IP,
            default => self::ALLOWED,
        };
    }

    /**
     * Whether the site's mode lets this actor edit or delete the listing, or its photos; canManage() is checked
     * apart. In shop mode only an admin, or the owner posting as the held role the product was posted as, may.
     * A listing that does not exist is ALLOWED here, for the caller's own not-found answer.
     *
     * @return string ALLOWED or SHOP_MODE
     */
    public static function mayChange(int $itemId, Actor $actor): string
    {
        if ($actor->isAdmin() || !osc_is_shop_mode()) {
            return self::ALLOWED;
        }
        $item = ListingStore::find($itemId, ['pk_i_id', 'fk_i_user_id']);
        if ($item === null) {
            return self::ALLOWED;
        }
        $role = $actor->postingRole();

        return self::isOwner($item, $actor) && $role !== null && ListingRole::of($itemId) === $role && self::postsAsRole($actor)
            ? self::ALLOWED
            : self::SHOP_MODE;
    }

    /**
     * Refuse an edit or delete of the listing, or of its photos, that mayChange() refuses.
     *
     * @throws ForbiddenException
     */
    public static function checkChange(int $itemId, Actor $actor): void
    {
        if (self::mayChange($itemId, $actor) !== self::ALLOWED) {
            throw new ForbiddenException(self::changeRefusal(), ForbiddenException::DISABLED);
        }
    }

    /**
     * mayChange() for an edit of the listing or its photos: a seller cannot edit a blocked listing, only delete
     * it. In shop mode the plugin that owns the role decides that for its products.
     *
     * @param array<string,mixed>|null $item the t_item row when the caller has it
     *
     * @return string ALLOWED, SHOP_MODE or BLOCKED
     */
    public static function mayEdit(int $itemId, Actor $actor, ?array $item = null): string
    {
        $refusal = self::mayChange($itemId, $actor);
        if ($refusal !== self::ALLOWED || $actor->isAdmin() || osc_is_shop_mode()) {
            return $refusal;
        }
        $item ??= ListingStore::find($itemId, ['pk_i_id', 'fk_i_category_id', 'b_enabled', 'b_active', 'b_spam', 'dt_first_pub_date']);

        return $item !== null && self::isBlocked($item) ? self::BLOCKED : self::ALLOWED;
    }

    /**
     * Refuse an edit of the listing, or of its photos, that mayEdit() refuses.
     *
     * @param array<string,mixed>|null $item the t_item row when the caller has it
     *
     * @throws ForbiddenException
     */
    public static function checkEdit(int $itemId, Actor $actor, ?array $item = null): void
    {
        $refusal = self::mayEdit($itemId, $actor, $item);
        if ($refusal !== self::ALLOWED) {
            throw new ForbiddenException(
                self::changeRefusal($refusal),
                $refusal === self::BLOCKED ? ForbiddenException::LISTING_BLOCKED : ForbiddenException::DISABLED
            );
        }
    }

    /**
     * Whether an admin blocked the listing: it is off, and not for payment, spam, an approval it waits for, a block
     * of its owner's account or a switched-off category.
     *
     * @param array<string,mixed> $item a t_item row; the status columns and the category are enough
     */
    public static function isBlocked(array $item): bool
    {
        $id = (int) $item['pk_i_id'];

        return ListingStatus::of($item) === ListingStatus::DISABLED
            && ListingApproval::why($id) === null
            && !ListingStore::blockedByAccount($id)
            && !ListingStore::hiddenByCategory($id, (int) $item['fk_i_category_id']);
    }

    /**
     * Whether a seller may spend credits on the listing: never on a blocked one, and only on a live one for an
     * upgrade that needs it. In shop mode the plugin that owns the role decides about a block, as in mayEdit().
     *
     * @param array<string,mixed> $item the t_item row
     *
     * @return string ALLOWED, BLOCKED or NOT_LIVE
     */
    public static function maySpendOn(array $item, bool $needsLive): string
    {
        return match (true) {
            !osc_is_shop_mode() && self::isBlocked($item)   => self::BLOCKED,
            $needsLive && !ListingStatus::isLive($item)     => self::NOT_LIVE,
            default                                         => self::ALLOWED,
        };
    }

    /**
     * The message for a maySpendOn() refusal.
     */
    public static function spendRefusal(string $refusal): string
    {
        return $refusal === self::BLOCKED
            ? _m('This listing is blocked. You cannot promote it.')
            : _m('This listing is not live. You can promote it when it is live.');
    }

    /**
     * The message for an edit or delete mayChange() or mayEdit() refuses.
     */
    public static function changeRefusal(string $refusal = self::SHOP_MODE): string
    {
        return $refusal === self::BLOCKED
            ? _m('This listing is blocked. You cannot edit it.')
            : _m('Only the shop owner can change or delete products');
    }

    /**
     * Whether the actor is a user posting as a role registered to post products, which they hold now.
     */
    public static function postsAsRole(Actor $actor): bool
    {
        $role   = $actor->postingRole();
        $userId = $actor->userId();
        if ($role === null || $userId === null) {
            return false;
        }
        $c = Container::root();

        return ($c->get(UserRoles::class)->get($role)->postsProducts ?? false) && $c->get(RolePolicy::class)->holds($userId, $role);
    }

    /**
     * Whether a guest gave the e-mail of an account, which has to sign in to post with it. The
     * web form asks before posting; the service itself does not, so plugins that post as a
     * guest keep working.
     */
    public static function usesAccountEmail(Actor $actor, string $email): bool
    {
        return $actor->isGuest() && $email !== '' && isset(\User::getInstance()->findByEmail($email)['pk_i_id']);
    }

    /**
     * Whether the site takes listings from signed-in users only and this actor is not one.
     */
    public static function requiresSignIn(Actor $actor): bool
    {
        return !$actor->isAdmin() && $actor->userId() === null && osc_reg_user_post();
    }

    /**
     * Whether the posting wait since this address's last listing is still running. The
     * wait is the site's, or none for a user whose plan waives it; admins never wait.
     */
    public static function postingTooSoon(Actor $actor): bool
    {
        if ($actor->isAdmin()) {
            return false;
        }
        $wait = (int) osc_items_wait_time_for_user($actor->userId());

        return $wait > 0 && ActionThrottle::exceeded('item_post', 1, $wait);
    }

    /**
     * The account a listing posted or edited by this actor belongs to, as a t_user row; null
     * for none. A user owns their own. An admin names the owner with $ownerId (0 for none) or,
     * without it, by a contact e-mail that is an account's.
     *
     * @return array<string,mixed>|null
     */
    public static function owner(Actor $actor, ?int $ownerId, string $contactEmail): ?array
    {
        $users = \User::getInstance();
        if ($actor->isAdmin()) {
            $row = $ownerId === null ? $users->findByEmail($contactEmail) : ($ownerId > 0 ? $users->findByPrimaryKey($ownerId) : array());
        } else {
            $row = $actor->userId() === null ? array() : $users->findByPrimaryKey($actor->userId());
        }

        return is_array($row) && isset($row['pk_i_id']) && is_numeric($row['pk_i_id']) ? $row : null;
    }

    /**
     * The status a new listing starts in, 'ACTIVE' or 'INACTIVE', from the site's moderation
     * settings and who posts. Admins post active.
     */
    public static function newListingStatus(Actor $actor): string
    {
        if ($actor->isAdmin()) {
            return 'ACTIVE';
        }
        $moderate = osc_moderate_items();
        $loggedIn = $actor->userId() !== null;
        if ($moderate > 0) {
            if (!$loggedIn) {
                return 'INACTIVE';
            }
            if (osc_logged_user_item_validation()) {
                return 'ACTIVE';
            }
            $user = \User::getInstance()->findByPrimaryKey($actor->userId());

            return $user['i_items'] < $moderate ? 'INACTIVE' : 'ACTIVE';
        }
        if ($moderate == 0) {
            return $loggedIn && osc_logged_user_item_validation() ? 'ACTIVE' : 'INACTIVE';
        }

        return 'ACTIVE';
    }
}
