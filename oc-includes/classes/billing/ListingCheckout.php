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

use mindstellar\admin\AdminNotices;
use mindstellar\auth\Actor;
use mindstellar\billing\event\OrderPaid;
use mindstellar\billing\event\OrderReturnUrlResolving;
use mindstellar\billing\gateway\CashOnDeliveryGateway;
use mindstellar\database\Db;
use mindstellar\exception\ConflictException;
use mindstellar\exception\ForbiddenException;
use mindstellar\exception\InvalidException;
use mindstellar\listing\ListingEnableVetoException;
use mindstellar\listing\ListingHoldJobs;
use mindstellar\listing\ListingOffReasons;
use mindstellar\listing\ListingQuery;
use mindstellar\listing\ListingService;
use mindstellar\listing\ListingStatus;
use mindstellar\listing\ListingStore;
use RuntimeException;
use Throwable;

/**
 * What a held listing costs and paying for it. The web page, the API and the order listeners
 * all come through here, so the price and the double-spend guard live in one place.
 *
 * @package mindstellar\billing
 */
final class ListingCheckout
{
    /** The feature whose slots a listing over the limit has to buy. */
    private const FEATURE = 'listing.slot';

    public const LANDING_HELD       = 'held';
    public const LANDING_LIVE       = 'live';
    public const LANDING_VALIDATION = 'validation';
    public const LANDING_MODERATION = 'moderation';
    public const LANDING_CLOSED     = 'closed';

    public const POST_PUBLISH = 'publish';
    public const POST_HOLD    = 'hold';
    public const POST_REFUSE  = 'refuse';

    /** The columns landing() reads. */
    private const STATUS_COLUMNS = array('pk_i_id', 'fk_i_user_id', 'fk_i_category_id', 'b_enabled', 'b_active', 'b_spam', 'b_premium', 'dt_expiration', 'dt_first_pub_date');

    /**
     * The price of putting the listing live, worked out fresh on every call.
     *
     * @return array{held: bool, live: bool, slots: int, credits: int, balance: int, shortfall: int}
     *
     * @throws ForbiddenException when the listing is not the user's
     */
    public static function quote(int $itemId, int $userId): array
    {
        return self::price(self::ownedRow($itemId, $userId), $userId);
    }

    /**
     * Spend the credits and put the listing live. Nothing is spent when it is not held, the
     * balance is short, it is marked as spam and would stay hidden (reason `spam`), or a plugin
     * refuses it through `billing_can_publish` (reason `refused`).
     * Locking the seller makes two simultaneous calls, for one listing or two, spend once.
     * `landing` is where the listing stands afterwards (see landing()). Once it commits, the
     * seller's other orders still waiting to pay for the listing are cancelled.
     *
     * @return array{published: bool, reason: ?string, landing: string, quote: array{held: bool, live: bool, slots: int, credits: int, balance: int, shortfall: int}}
     *
     * @throws ForbiddenException when the actor is not the listing's owner, or an admin blocked it before it was paid
     * @throws ConflictException when its category or its owner is off, so it would not show
     */
    public static function publish(int $itemId, Actor $actor): array
    {
        return self::publishHeld($itemId, $actor, false);
    }

    /**
     * publish(). A payment that already came in ($paid) also publishes a listing whose category or
     * owner is off: it shows when they come back.
     *
     * @return array{published: bool, reason: ?string, landing: string, quote: array{held: bool, live: bool, slots: int, credits: int, balance: int, shortfall: int}}
     */
    private static function publishHeld(int $itemId, Actor $actor, bool $paid): array
    {
        $userId = (int) $actor->userId();

        return Db::transaction(static function () use ($itemId, $actor, $userId, $paid): array {
            // The seller, the wallet, the listing, then its jobs, all before the first plain read: the price
            // depends on the seller's other listings, and the spend writes the wallet.
            EntitlementStore::lockSeller($userId);
            Wallet::lock($userId);
            $row = ListingStore::lockForWrite($itemId);
            if ($row === null || $userId <= 0 || (int) $row['fk_i_user_id'] !== $userId) {
                throw new ForbiddenException('', ForbiddenException::NOT_OWNER);
            }
            ListingHoldJobs::lock($itemId);
            $row   = Db::stringifyRow($row);
            $quote = self::price($row, $userId, true);
            $kept  = static fn (string $reason): array => array('published' => false, 'reason' => $reason, 'landing' => self::landing($row), 'quote' => $quote);

            if (!$quote['held']) {
                self::checkNotBlocked($itemId);

                return $kept('not_held');
            }
            if (!empty($row['b_spam'])) {
                return $kept('spam');
            }
            if ($quote['shortfall'] > 0) {
                return $kept('insufficient_credits');
            }
            if (!EntitlementStore::canPublish($userId, array('item' => $row), true)) {
                return $kept('refused');
            }
            if (!$paid) {
                self::checkWouldShow($row);
            }
            // Billing::spend fires hooks that a database rollback cannot undo.
            $charge = static function () use ($quote, $userId, $itemId): void {
                for ($i = 0; $i < $quote['slots']; $i++) {
                    if (!Billing::spend($userId, self::FEATURE, array('ref_type' => 'item', 'ref_id' => $itemId))) {
                        throw new RuntimeException('Could not spend the credits for listing #' . $itemId);
                    }
                }
            };
            try {
                if (!(new ListingService())->publish($itemId, $actor, $charge)) {
                    throw new RuntimeException('Listing #' . $itemId . ' could not be published');
                }
            } catch (ListingEnableVetoException) {
                return $kept('refused');
            }
            Db::afterCommit(static function () use ($itemId, $userId): void {
                self::closeOrders($itemId, $userId);
            });

            $after = ListingStore::find($itemId, self::STATUS_COLUMNS);

            return array('published' => true, 'reason' => null, 'landing' => $after === null ? self::LANDING_CLOSED : self::landing(Db::stringifyRow($after)), 'quote' => $quote);
        });
    }

    /**
     * Put a held listing live without charging anyone, as an admin may. The admin screen and
     * the API both come here. Once that commits, the seller's orders still waiting to pay for
     * it are cancelled and its order link dropped.
     *
     * @return bool whether this call published it
     * @throws ListingEnableVetoException when a plugin vetoes publication
     */
    public static function publishFree(int $itemId, Actor $actor): bool
    {
        $ownerId = ListingStore::ownerId($itemId);

        return (bool) Db::transaction(static function () use ($itemId, $actor, $ownerId): bool {
            if (!(new ListingService())->publish($itemId, $actor)) {
                return false;
            }
            Db::afterCommit(static function () use ($itemId, $ownerId): void {
                self::closeOrders($itemId, $ownerId);
            });

            return true;
        });
    }

    /**
     * Cancel the listing's open orders, without the cancelled mail, and drop its order link.
     * Runs once the listing goes live or is deleted.
     */
    private static function closeOrders(int $itemId, int $sellerId): void
    {
        $linked = OrderStore::listingOrder($itemId);
        if ($linked !== null) {
            AdminNotices::getInstance()->clear('order_publish:' . $linked->getId());
        }
        OrderStore::unlinkListing($itemId);
        foreach (self::openOrders($itemId, $sellerId, $linked) as $order) {
            OrderStore::markMailSent($order->getId(), Receipts::MAIL_CANCELLED);
            OrderStore::cancel($order->getId());
        }
    }

    /**
     * The seller's orders still waiting to pay for the listing, and its linked order when that
     * one is still waiting too.
     *
     * @return Order[]
     */
    private static function openOrders(int $itemId, int $sellerId, ?Order $linked): array
    {
        $orders = OrderStore::pendingForListing($sellerId, $itemId);
        $ids    = array_map(static fn (Order $o): int => $o->getId(), $orders);
        if ($linked !== null && $linked->isPending() && !in_array($linked->getId(), $ids, true)) {
            $orders[] = $linked;
        }

        return $orders;
    }

    /**
     * Start an order for the credits a held listing is short of. The amount, currency and
     * credits come from the package row, never from the caller.
     *
     * @return array{order: Order, next: CheckoutIntent}
     *
     * @throws ForbiddenException when the listing is not the user's, or an admin blocked it before it was paid
     * @throws InvalidException with `/package` (nothing_to_pay, unavailable, too_small) or `/gateway` (unavailable)
     */
    public static function startOrder(int $itemId, int $userId, int $packageId, string $gatewayId): array
    {
        $row   = self::ownedRow($itemId, $userId);
        $quote = self::price($row, $userId);
        self::checkNotBlocked($itemId);
        if ($quote['held'] && !empty($row['b_spam'])) {
            throw new InvalidException('/package', 'unavailable', _m('This site does not allow this listing to be published. Contact the site owner.'));
        }
        if ($quote['held']) {
            self::checkWouldShow($row);
        }
        if ($quote['shortfall'] <= 0) {
            throw new InvalidException('/package', 'nothing_to_pay', _m('You have enough credits to publish this listing.'));
        }
        $package = PackageStore::find($packageId);
        if ($package === null || empty($package['b_enabled'])) {
            throw new InvalidException('/package', 'unavailable', _m('That package is no longer available'));
        }
        if ((int) $package['i_credits'] < $quote['shortfall']) {
            throw new InvalidException('/package', 'too_small', _m('That package does not cover the credits this listing needs.'));
        }
        $currency  = (string) $package['s_currency'];
        $available = self::gateways($currency);
        if (!isset($available[$gatewayId])) {
            throw new InvalidException('/gateway', 'unavailable', _m('That payment method is not available'));
        }

        $deadline = ListingStore::find($itemId, array('dt_expiration'))['dt_expiration'] ?? null;
        $ends     = ($deadline === null ? time() + osc_billing_hold_days() * 86400 : (int) strtotime((string) $deadline)) + 86400;
        $reused   = self::openManualOrder($itemId, $userId, $gatewayId, $package);
        $intent   = $reused === null ? null : Billing::checkout($reused);
        if ($reused !== null && $intent !== null) {
            OrderStore::linkListing($itemId, $reused->getId(), $ends);

            return array('order' => $reused, 'next' => $intent);
        }

        $order = OrderStore::create($userId, $gatewayId, (int) $package['i_amount'], $currency, (int) $package['i_credits'], array(
            '_kind'  => Order::KIND_LISTING,
            '_item'  => $itemId,
            '_label' => mb_substr(sprintf(_m('Listing: %s'), self::title($itemId)), 0, 200, 'UTF-8'),
        ));
        // Linked before the gateway runs, so a buyer who never comes back still leaves the link.
        $previous = OrderStore::listingOrder($itemId);
        OrderStore::linkListing($itemId, $order->getId(), $ends);

        $intent = Billing::checkout($order);
        if ($intent === null) {
            if ($previous !== null) {
                OrderStore::linkListing($itemId, $previous->getId(), $ends);
            } else {
                OrderStore::unlinkListing($itemId);
            }
            OrderStore::markMailSent($order->getId(), Receipts::MAIL_CANCELLED);
            OrderStore::cancel($order->getId());
            throw new InvalidException('/gateway', 'unavailable', _m('That payment method is not available right now. Try again or choose another.'));
        }

        return array('order' => $order, 'next' => $intent);
    }

    /**
     * A paid listing order publishes its listing when it is still held and still the payer's.
     * Otherwise the credits stay in the wallet; the order and the admin bell say so when an admin blocked it.
     */
    public static function onOrderPaid(OrderPaid $e): void
    {
        $order  = $e->order();
        $itemId = $order === null ? null : $order->listingId();
        if ($order === null || $itemId === null) {
            return;
        }
        $row = ListingStore::find($itemId, array('fk_i_user_id', 'b_enabled', 'b_active', 'dt_first_pub_date'));
        if ($row === null || (!ListingStatus::isHeld(Db::stringifyRow($row)) && !ListingStore::blockedUnpaid($itemId))) {
            return;
        }
        if ((int) $row['fk_i_user_id'] !== $order->getUserId()) {
            error_log(sprintf('Billing: order #%d paid for listing #%d, which its payer no longer owns', $order->getId(), $itemId));

            return;
        }
        $reason = self::publishPaid($order, $itemId);
        if ($reason !== null) {
            self::noteUnpublished($order, $itemId, $reason);
        }
    }

    /**
     * An admin unblocked a listing that was not paid when it was blocked. A paid order for it publishes it now;
     * without one, or when the seller spent the credits elsewhere, it waits for payment again.
     */
    public static function onUnblocked(int $itemId): void
    {
        $row = ListingStore::find($itemId, array('fk_i_user_id', 'b_enabled', 'b_active', 'dt_first_pub_date'));
        if ($row === null || !ListingStatus::isHeld(Db::stringifyRow($row))) {
            return;
        }
        $userId = (int) $row['fk_i_user_id'];
        $order  = OrderStore::paidForListing($userId, $itemId);
        if ($order === null) {
            return;
        }
        $reason = self::publishPaid($order, $itemId);
        AdminNotices::getInstance()->clear('order_publish:' . $order->getId());
        if ($reason === 'insufficient_credits') {
            OrderStore::clearPublishFailed($order->getId());
        } elseif ($reason !== null) {
            self::noteUnpublished($order, $itemId, $reason);
        }
    }

    /**
     * A refunded order no longer waits for the admin to publish its listing. Runs on `billing_order_refunded`.
     *
     * @param int|string $orderId
     */
    public static function onOrderRefunded($orderId): void
    {
        AdminNotices::getInstance()->clear('order_publish:' . (int) $orderId);
        OrderStore::clearPublishFailed((int) $orderId);
    }

    /**
     * Publish the listing a paid order is for, with its owner's credits. The order row is locked first, as a refund
     * locks it, so an order refunded meanwhile publishes nothing.
     *
     * @return string|null why it did not publish, or null when it did or was no longer held
     */
    private static function publishPaid(Order $order, int $itemId): ?string
    {
        // The payment is already settled, so a failure here must not fail the gateway's callback.
        try {
            $result = Db::transaction(static function () use ($order, $itemId): ?array {
                $fresh = DocumentStore::lockOrder($order->getId());

                return $fresh === null || !$fresh->isPaid() || $fresh->meta(OrderStore::REFUND_REQUESTED) !== null
                    ? null
                    : self::publishHeld($itemId, Actor::user($fresh->getUserId()), true);
            });

            return $result === null || $result['published'] || $result['reason'] === 'not_held' ? null : (string) $result['reason'];
        } catch (Throwable $t) {
            return $t instanceof ForbiddenException && $t->reason() === ForbiddenException::LISTING_BLOCKED ? $t->reason() : get_class($t);
        }
    }

    /**
     * Tell the admin, on the order and in the bell, that a paid order's listing did not go live.
     */
    private static function noteUnpublished(Order $order, int $itemId, string $reason): void
    {
        error_log(sprintf('Billing: order #%d could not publish listing #%d: %s', $order->getId(), $itemId, $reason));
        OrderStore::notePublishFailed($order->getId(), $reason);
        AdminNotices::getInstance()->raise('error', sprintf(__('Order #%d was paid, but its listing did not publish.'), $order->getId()), array(
            'id'         => 'order_publish:' . $order->getId(),
            'detail'     => $reason === ForbiddenException::LISTING_BLOCKED
                ? __('The listing is blocked. Refund the order, or unblock the listing to publish it.')
                : __('The buyer paid and the listing is still waiting. Open the order to publish it.'),
            'link'       => '?page=billing&action=order&id=' . $order->getId(),
            'link_label' => __('Open the order'),
            'menu'       => 'billing',
            'submenu'    => 'billing_orders',
            'source'     => __('Orders'),
        ));
    }

    /**
     * @throws ForbiddenException when an admin blocked the listing before it was paid
     */
    private static function checkNotBlocked(int $itemId): void
    {
        if (ListingStore::blockedUnpaid($itemId)) {
            throw new ForbiddenException(_m('This listing is blocked. You cannot pay for it.'), ForbiddenException::LISTING_BLOCKED);
        }
    }

    /**
     * @param array<string,string|null> $row a held listing, with its id, owner and category
     *
     * @throws ConflictException when its category or its owner is off: paying now would lose run time
     */
    private static function checkWouldShow(array $row): void
    {
        $why = self::offWith($row);
        if ($why !== null) {
            throw new ConflictException($why === ListingOffReasons::CATEGORY
                ? _m('This listing cannot be published now: its category is switched off. You have not been charged.')
                : _m('This listing cannot be published now: your account is not active. You have not been charged.'));
        }
    }

    /**
     * @param array<string,string|null> $row a listing that is off, with its id, owner and category
     *
     * @return string|null ListingOffReasons::CATEGORY or ACCOUNT when that is off, the category first
     */
    private static function offWith(array $row): ?string
    {
        $parents = array_intersect(ListingOffReasons::of($row), ListingOffReasons::PARENTS);

        return in_array(ListingOffReasons::CATEGORY, $parents, true) ? ListingOffReasons::CATEGORY : (array_values($parents)[0] ?? null);
    }

    /**
     * A deleted listing drops its order link and cancels every order still waiting to pay for
     * it, whatever deleted it. Runs on `delete_item`, once the delete commits.
     *
     * @param int|string $itemId
     */
    public static function onListingDeleted($itemId): void
    {
        $itemId = (int) $itemId;
        Db::afterCommit(static function () use ($itemId): void {
            // The listing row is gone, so its linked order names the seller.
            self::closeOrders($itemId, OrderStore::listingOrder($itemId)?->getUserId() ?? 0);
        });
    }

    /**
     * The seller's open order for the listing through a gateway paid by hand (one that can
     * show its instructions again) for the same package, so choosing it twice places one order.
     *
     * @param array<string,mixed> $package
     */
    private static function openManualOrder(int $itemId, int $userId, string $gatewayId, array $package): ?Order
    {
        $registry = PaymentGatewayRegistry::getInstance();
        foreach (OrderStore::pendingForListing($userId, $itemId) as $order) {
            if ($order->getGateway() === $gatewayId
                && $order->getAmount() === (int) $package['i_amount']
                && $order->getCurrency() === (string) $package['s_currency']
                && $order->getCredits() === (int) $package['i_credits']
                && $registry->instructions($order) !== null
            ) {
                return $order;
            }
        }

        return null;
    }

    /**
     * Everything the pay step shows: the quote, the open order linked to the listing and the
     * note a paid order carries when its listing could not be published. `step` is one of
     * `published`, `validation` (waits for the seller's e-mail check), `moderation` (waits for
     * an admin), `closed` (expired, spam), `waiting` (order pending), `failed` (order paid,
     * listing still held), `paused` (cannot be paid for while its category or its owner is off)
     * or `pay`. `off_with` names the category or the owner that is off, for every held step. `blocked` is true, with `closed`, when an admin blocked it before it was
     * paid. `deadline` is when a held listing is deleted unless paid; with `off_with` set there is none.
     *
     * @return array{step: string, blocked: bool, off_with: ?string, quote: array{held: bool, live: bool, slots: int, credits: int, balance: int, shortfall: int}, order: ?Order, failed: ?array, deadline: ?string}
     *
     * @throws ForbiddenException when the listing is not the user's
     */
    public static function state(int $itemId, int $userId): array
    {
        $row    = self::ownedRow($itemId, $userId);
        $quote  = self::price($row, $userId);
        $order  = $quote['held'] ? OrderStore::listingOrder($itemId) : null;
        $order  = $order !== null && $order->getUserId() === $userId ? $order : null;
        $failed = $order === null ? null : $order->meta(OrderStore::PUBLISH_FAILED);
        $failed = is_array($failed) ? $failed : null;

        $blocked = !$quote['held'] && ListingStore::blockedUnpaid($itemId);
        if ($blocked) {
            $step = 'closed';
        } elseif (!$quote['held']) {
            $step = match (self::landing($row)) {
                self::LANDING_LIVE       => 'published',
                self::LANDING_VALIDATION => 'validation',
                self::LANDING_MODERATION => 'moderation',
                default                  => 'closed',
            };
        } elseif ($order !== null && $order->isPending()) {
            $step = 'waiting';
        } elseif ($order !== null && $order->isPaid() && $failed !== null) {
            $step = 'failed';
        } else {
            $step = 'pay';
        }

        // Paid for and off with its category or its owner: it waits for them, not for an admin.
        $offWith = $step === 'moderation' && ListingOffReasons::onlyParents(ListingOffReasons::of($row)) ? self::offWith($row) : null;
        if ($quote['held']) {
            // It cannot be paid for now. An order that is open or paid keeps its step.
            $offWith = self::offWith($row);
            $step    = $step === 'pay' && $offWith !== null ? 'paused' : $step;
        }

        $deadline = $quote['held'] && $offWith === null && !empty($row['dt_expiration']) ? (string) $row['dt_expiration'] : null;

        return array('step' => $step, 'blocked' => $blocked, 'off_with' => $offWith, 'quote' => $quote, 'order' => $order, 'failed' => $failed, 'deadline' => $deadline);
    }

    /**
     * Why a paid listing order could not publish its listing, in words, from the reason
     * notePublishFailed() stored.
     */
    public static function failureReason(string $reason): string
    {
        return match ($reason) {
            'insufficient_credits' => _m('the price went up before the payment arrived'),
            'refused'              => _m('this site does not allow it to be published'),
            'spam'                 => _m('the listing is marked as spam'),
            ForbiddenException::LISTING_BLOCKED => _m('an admin blocked the listing'),
            default                => _m('an error stopped it'),
        };
    }

    /**
     * Where a listing stands for its seller: `held`, `live`, `validation` (waits for the
     * e-mail check), `moderation` (waits for an admin) or `closed` (expired, spam).
     *
     * @param array<string,mixed> $row a t_item row with the status columns
     */
    public static function landing(array $row): string
    {
        return match (ListingStatus::of($row)) {
            ListingStatus::UNPAID   => self::LANDING_HELD,
            ListingStatus::ACTIVE   => self::LANDING_LIVE,
            ListingStatus::PENDING  => self::LANDING_VALIDATION,
            ListingStatus::DISABLED => self::LANDING_MODERATION,
            default                 => self::LANDING_CLOSED,
        };
    }

    /**
     * Whether a listing that landed there waits for the e-mail check or an admin.
     */
    public static function isPending(string $landing): bool
    {
        return $landing === self::LANDING_VALIDATION || $landing === self::LANDING_MODERATION;
    }

    /**
     * The payment methods a listing order can use. Cash on delivery is left out: there is nothing to deliver.
     *
     * @return array<string,PaymentGateway>
     */
    public static function gateways(?string $currency = null): array
    {
        $gateways = PaymentGatewayRegistry::getInstance()->available($currency);
        unset($gateways[CashOnDeliveryGateway::ID]);

        return $gateways;
    }

    /**
     * The enabled packages that cover $shortfall credits, smallest first.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function packagesFor(int $shortfall): array
    {
        $packages = array_values(array_filter(
            PackageStore::enabled(),
            static fn (array $p): bool => (int) $p['i_credits'] >= $shortfall
        ));
        usort($packages, static fn (array $a, array $b): int => array((int) $a['i_credits'], (int) $a['i_amount'])
            <=> array((int) $b['i_credits'], (int) $b['i_amount']));

        return $packages;
    }

    /**
     * After paying for a listing the buyer goes back to its pay step.
     */
    public static function onReturnUrl(OrderReturnUrlResolving $e): void
    {
        $itemId = OrderStore::find($e->orderId())?->listingId();
        if ($itemId !== null) {
            $e->setUrl(osc_billing_publish_url($itemId));
        }
    }

    /**
     * The listing's title in the user's language, else any title, else "Listing #N".
     */
    public static function title(int $itemId): string
    {
        $locale = function_exists('osc_current_user_locale') ? (string) osc_current_user_locale() : '';
        $title  = '';
        foreach ((new ListingQuery())->descriptions(array($itemId)) as $text) {
            $t = trim((string) $text['s_title']);
            if ($t !== '' && ($title === '' || $text['fk_c_locale_code'] === $locale)) {
                $title = $t;
            }
        }

        return $title !== '' ? $title : sprintf(_m('Listing #%d'), $itemId);
    }

    /**
     * What the seller's next listing costs: the slots it needs, their credits, the balance and
     * what the balance is short. A held listing is not counted, so its own price equals this.
     * With billing off it is free.
     *
     * @param bool $current count the seller's listings as committed now, under lockSeller()
     *
     * @return array{slots: int, credits: int, balance: int, shortfall: int}
     */
    public static function nextListing(int $userId, bool $current = false): array
    {
        $ceiling = osc_billing_enabled() ? EntitlementStore::listingCeiling($userId) : -1;
        $slots   = 0;
        if ($ceiling !== -1) {
            $over  = EntitlementStore::liveListings($userId, $current) - $ceiling + 1;
            $slots = max(0, (int) ceil($over / osc_billing_slot_quantity()));
        }
        $feature = FeatureRegistry::getInstance()->get(self::FEATURE);
        $credits = $feature === null ? 0 : $slots * $feature->price($userId);
        $balance = osc_user_credits($userId);

        return array(
            'slots'     => $slots,
            'credits'   => $credits,
            'balance'   => $balance,
            'shortfall' => max(0, $credits - $balance),
        );
    }

    /**
     * What happens to the seller's next listing: it goes live, it is held until paid for (over
     * the slot limit with pay at post on) or it is refused (the limit with pay at post off, or a
     * plugin's `billing_can_publish`). The post form and the submit both ask this.
     *
     * @param array<string,mixed> $ctx     passed to the billing_can_publish filter
     * @param bool                $current count the seller's listings under lockSeller()
     * @param bool                $mayHold false where a hold is never offered (an admin import)
     */
    public static function postingRule(int $userId, array $ctx = array(), bool $current = false, bool $mayHold = true): string
    {
        $within = !osc_billing_credits_enabled() || EntitlementStore::withinFreeQuota($userId, $current);
        if (EntitlementStore::canPublish($userId, $ctx, $within)) {
            return self::POST_PUBLISH;
        }
        // Only the slot limit may hold: a plugin that refuses even with the slots paid is final.
        if (!$within && $mayHold && osc_billing_pay_at_post() && EntitlementStore::canPublish($userId, $ctx, true)) {
            return self::POST_HOLD;
        }

        return self::POST_REFUSE;
    }

    /**
     * @return array<string,string|null> the listing's status columns
     *
     * @throws ForbiddenException when the listing is not the user's
     */
    private static function ownedRow(int $itemId, int $userId): array
    {
        $row = ListingStore::find($itemId, self::STATUS_COLUMNS);
        if ($row === null || (int) $row['fk_i_user_id'] !== $userId || $userId <= 0) {
            throw new ForbiddenException('', ForbiddenException::NOT_OWNER);
        }

        return Db::stringifyRow($row);
    }

    /**
     * @param array<string,string|null> $row
     * @param bool                      $current count the seller's listings as committed now, under lockSeller()
     *
     * @return array{held: bool, live: bool, slots: int, credits: int, balance: int, shortfall: int}
     */
    private static function price(array $row, int $userId, bool $current = false): array
    {
        $landing = self::landing($row);
        $held    = $landing === self::LANDING_HELD;
        $cost    = $held
            ? self::nextListing($userId, $current)
            : array('slots' => 0, 'credits' => 0, 'balance' => osc_user_credits($userId), 'shortfall' => 0);

        return array('held' => $held, 'live' => $landing === self::LANDING_LIVE) + $cost;
    }
}
