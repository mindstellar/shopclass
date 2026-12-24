<?php

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use mindstellar\billing\Billing;
use mindstellar\billing\CartPricer;
use mindstellar\billing\EntitlementStore;
use mindstellar\billing\Feature;
use mindstellar\billing\FeatureRegistry;
use mindstellar\billing\gateway\CashOnDeliveryGateway;
use mindstellar\billing\gateway\OfflineGateway;
use mindstellar\billing\ItemUpgradeStore;
use mindstellar\billing\OrderLineStore;
use mindstellar\billing\OrderStore;
use mindstellar\billing\PackageStore;
use mindstellar\billing\PaymentGatewayRegistry;
use mindstellar\billing\Wallet;
use mindstellar\listing\ListingService;
use mindstellar\listing\ListingStatus;

/**
 * Register a feature so credits can be spent on it. Thin wrapper over
 * FeatureRegistry::register() -- see that method for the $spec shape.
 *
 * @param string $id   Namespaced slug, [a-z0-9_.-]{1,64}.
 * @param array  $spec Feature specification.
 */
function osc_register_billing_feature(string $id, array $spec): void
{
    FeatureRegistry::getInstance()->register($id, $spec);
}

/**
 * A registered billing feature by id, or null when nothing is registered under it.
 *
 * @param string $id
 *
 * @return Feature|null
 */
function osc_billing_feature(string $id): ?Feature
{
    return FeatureRegistry::getInstance()->get($id);
}

/**
 * Every registered billing feature, keyed by id.
 *
 * @return array<string,Feature>
 */
function osc_billing_features(): array
{
    return FeatureRegistry::getInstance()->all();
}

/**
 * Free listing slots: how many of a seller's listings may be live (published, not
 * yet expired -- see EntitlementStore::liveListings()) at once before a listing.slot
 * entitlement is needed. 0 = unlimited, which is also what an unset preference
 * reads as -- an upgraded install stays unlimited.
 *
 * @return int
 */
function osc_billing_free_live_listings(): int
{
    return osc_get_int_preference('billing_free_live_listings', 0);
}

/**
 * Whether buying an extra listing slot is registered as a purchasable feature at all.
 *
 * @return bool
 */
function osc_billing_slot_enabled(): bool
{
    return osc_get_bool_preference('billing_slot_enabled', 'osclass');
}

/**
 * Whether credits are in use: billing is on and the site is not a shop. Shoppers cannot post,
 * so a shop hides packages, credits and paying to publish; their data stays.
 *
 * @return bool
 * @since 7.1.0
 */
function osc_billing_credits_enabled(): bool
{
    return osc_billing_enabled() && !osc_is_shop_mode();
}

/**
 * Whether a listing over the free limit is held until its slot is paid, instead of refused.
 * Needs credits (billing on, not a shop) and slot sales on; the billing_pay_at_post preference defaults to on.
 * Set on the admin Billing > Pricing screen.
 *
 * @return bool
 */
function osc_billing_pay_at_post(): bool
{
    if (!osc_billing_credits_enabled() || !osc_billing_slot_enabled()) {
        return false;
    }
    $v = osc_get_preference('billing_pay_at_post', 'osclass');

    return $v === '' || $v === null ? true : (bool) (int) $v;
}

/**
 * Credit price of one listing.slot purchase. 0 with billing_slot_enabled on means free.
 *
 * @return int
 */
function osc_billing_slot_credits(): int
{
    return osc_get_int_preference('billing_slot_credits', 0);
}

/**
 * Slots granted per listing.slot purchase.
 *
 * @return int
 */
function osc_billing_slot_quantity(): int
{
    return osc_get_int_preference('billing_slot_quantity', 1, 1);
}

/**
 * Whether featuring a listing is registered as a purchasable feature at all.
 *
 * @return bool
 */
function osc_billing_premium_enabled(): bool
{
    return osc_get_bool_preference('billing_premium_enabled', 'osclass');
}

/**
 * Credit price of featuring a listing. 0 with billing_premium_enabled on means free, not off.
 *
 * @return int
 */
function osc_billing_premium_credits(): int
{
    return osc_get_int_preference('billing_premium_credits', 0);
}

/**
 * Days a featured listing runs for. (int) '' is 0, so an unset preference defaults to 30.
 *
 * @return int
 */
function osc_billing_premium_days(): int
{
    return osc_get_int_preference('billing_premium_days', 30, 1);
}

/**
 * ISO 4217 code fees and credits are charged in, always upper-case. A shop has one currency, so
 * there it is the site currency; a classifieds site uses its fees currency, else the site currency.
 *
 * @return string
 */
function osc_billing_currency(): string
{
    return \mindstellar\currency\CurrencyService::feesCode();
}

/**
 * Whether the bundled bank-transfer gateway is switched on.
 *
 * @return bool
 */
function osc_billing_offline_enabled(): bool
{
    return osc_get_bool_preference('billing_offline_enabled', 'osclass');
}

/**
 * Admin-authored payment instructions shown on the offline checkout screen.
 *
 * @return string
 */
function osc_billing_offline_instructions(): string
{
    $v = osc_get_preference('billing_offline_instructions', 'osclass');

    return $v === null ? '' : (string) $v;
}

/**
 * Core's flat delivery charge for goods orders, in micros. 0 = free.
 *
 * @return int
 */
function osc_billing_shipping_flat(): int
{
    return osc_get_int_preference('billing_shipping_flat', 0, 0);
}

/**
 * Subtotal from which delivery is free, in micros. 0 = never.
 *
 * @return int
 */
function osc_billing_free_over(): int
{
    return osc_get_int_preference('billing_free_over', 0, 0);
}

/**
 * Whether cash on delivery is offered at checkout.
 *
 * @return bool
 */
function osc_billing_cod_enabled(): bool
{
    return osc_get_bool_preference('billing_cod_enabled', 'osclass');
}

/**
 * The fee added to a cash on delivery order, in micros.
 *
 * @return int
 */
function osc_billing_cod_fee(): int
{
    return osc_get_int_preference('billing_cod_fee', 0, 0);
}

/**
 * Days an unpaid bank transfer or cash on delivery order holds its stock before it is cancelled,
 * and days a listing saved over the limit waits for payment before it is deleted.
 *
 * @return int
 */
function osc_billing_hold_days(): int
{
    return osc_get_int_preference('billing_hold_days', 7, 1);
}

/**
 * Minutes an unpaid card order keeps its stock before it is cancelled, 5 to 120.
 *
 * @return int
 */
function osc_billing_card_hold_minutes(): int
{
    return min(120, osc_get_int_preference('billing_card_hold_minutes', 15, 5));
}

/**
 * Most unpaid goods orders one buyer may hold at once, every gateway together. 0 means no limit.
 *
 * @return int
 */
function osc_billing_open_hold_orders(): int
{
    return osc_get_int_preference('billing_open_hold_orders', 3, 0);
}

/**
 * Text printed before an order's id in its number, e.g. "KC-". Empty by default.
 *
 * @return string
 */
function osc_billing_order_prefix(): string
{
    return (string) preg_replace('/[^A-Za-z0-9-]/', '', (string) osc_get_preference('billing_order_prefix', 'osclass'));
}

/**
 * An order's number as buyers see it: "#1042", or "#KC-1042" with a prefix.
 *
 * @param int         $orderId
 * @param string|null $prefix  the prefix the order was placed with; null takes today's setting
 *
 * @return string
 */
function osc_billing_order_number(int $orderId, ?string $prefix = null): string
{
    return '#' . ($prefix ?? osc_billing_order_prefix()) . $orderId;
}

/**
 * The gateway's display name for an order list, falling back to the stored id when
 * the plugin that took the payment is no longer installed. An order that cost 0 has
 * "No payment needed".
 *
 * @param string $gatewayId
 *
 * @return string
 */
function osc_billing_gateway_name(string $gatewayId): string
{
    if ($gatewayId === \mindstellar\billing\Order::NO_PAYMENT) {
        return _m('No payment needed');
    }
    $gateway = PaymentGatewayRegistry::getInstance()->get($gatewayId);

    return $gateway !== null ? $gateway->getName() : $gatewayId;
}

/*
 * Item upgrades: bump, highlight, urgent. Every one of the three ships disabled --
 * *_enabled and *_credits are deliberately separate preferences, because an enabled
 * upgrade priced at 0 credits is free to every seller, not switched off.
 */

/**
 * Whether bump-to-top is registered as a purchasable upgrade at all.
 *
 * @return bool
 */
function osc_billing_bump_enabled(): bool
{
    return osc_get_bool_preference('billing_bump_enabled', 'osclass');
}

/**
 * Credit price of a bump. 0 with billing_bump_enabled on means free, not off.
 *
 * @return int
 */
function osc_billing_bump_credits(): int
{
    return osc_get_int_preference('billing_bump_credits', 0);
}

/**
 * Hours a listing must wait between bumps -- the row ItemUpgrades grants IS the cooldown.
 *
 * @return int
 */
function osc_billing_bump_cooldown_hours(): int
{
    return osc_get_int_preference('billing_bump_cooldown_hours', 24, 1);
}

/**
 * Whether highlighting is registered as a purchasable upgrade at all.
 *
 * @return bool
 */
function osc_billing_highlight_enabled(): bool
{
    return osc_get_bool_preference('billing_highlight_enabled', 'osclass');
}

/**
 * Credit price of highlighting a listing.
 *
 * @return int
 */
function osc_billing_highlight_credits(): int
{
    return osc_get_int_preference('billing_highlight_credits', 0);
}

/**
 * Days a highlight runs for.
 *
 * @return int
 */
function osc_billing_highlight_days(): int
{
    return osc_get_int_preference('billing_highlight_days', 30, 1);
}

/**
 * Whether marking a listing urgent is registered as a purchasable upgrade at all.
 *
 * @return bool
 */
function osc_billing_urgent_enabled(): bool
{
    return osc_get_bool_preference('billing_urgent_enabled', 'osclass');
}

/**
 * Credit price of marking a listing urgent.
 *
 * @return int
 */
function osc_billing_urgent_credits(): int
{
    return osc_get_int_preference('billing_urgent_credits', 0);
}

/**
 * Days an urgent mark runs for.
 *
 * @return int
 */
function osc_billing_urgent_days(): int
{
    return osc_get_int_preference('billing_urgent_days', 7, 1);
}

/*
 * Seller limits: an optional entitlement raising an otherwise-global posting limit.
 * Same enabled/credits split as the item upgrades above, for the same reason -- an
 * enabled limit priced at 0 credits is free to every seller, not switched off. See
 * osc_max_images_for_user()/osc_items_wait_time_for_user()/osc_item_extra_runtime_days()
 * below for the read side third-party code should call.
 */

/**
 * Whether raising a seller's photo cap is registered as a purchasable limit at all.
 *
 * @return bool
 */
function osc_billing_photos_enabled(): bool
{
    return osc_get_bool_preference('billing_photos_enabled', 'osclass');
}

/**
 * Credit price of the raised photo cap.
 *
 * @return int
 */
function osc_billing_photos_credits(): int
{
    return osc_get_int_preference('billing_photos_credits', 0);
}

/**
 * Photo cap granted while the entitlement is held.
 *
 * @return int
 */
function osc_billing_photos_quantity(): int
{
    return osc_get_int_preference('billing_photos_quantity', 10, 1);
}

/**
 * Whether waiving the flood wait is registered as a purchasable limit at all.
 *
 * @return bool
 */
function osc_billing_no_wait_enabled(): bool
{
    return osc_get_bool_preference('billing_no_wait_enabled', 'osclass');
}

/**
 * Credit price of waiving the flood wait.
 *
 * @return int
 */
function osc_billing_no_wait_credits(): int
{
    return osc_get_int_preference('billing_no_wait_credits', 0);
}

/**
 * Days the waiver holds once bought.
 *
 * @return int
 */
function osc_billing_no_wait_days(): int
{
    return osc_get_int_preference('billing_no_wait_days', 30, 1);
}

/**
 * Whether extra listing runtime is registered as a purchasable limit at all.
 *
 * @return bool
 */
function osc_billing_runtime_enabled(): bool
{
    return osc_get_bool_preference('billing_runtime_enabled', 'osclass');
}

/**
 * Credit price of the extra runtime.
 *
 * @return int
 */
function osc_billing_runtime_credits(): int
{
    return osc_get_int_preference('billing_runtime_credits', 0);
}

/**
 * Extra days over the category ceiling granted while the entitlement is held.
 *
 * @return int
 */
function osc_billing_runtime_days(): int
{
    return osc_get_int_preference('billing_runtime_days', 30, 1);
}

/*
 * Entitlement-aware siblings of osc_max_images_per_item()/osc_items_wait_time(), the
 * two preference helpers that raw-read a global limit and are called by third-party
 * themes and plugins we cannot see -- their return values must never change. Each
 * sibling here falls back to the plain preference value when billing is off or no
 * user (or an entitlement-less one) is given, so on a site selling none of this the
 * new helper and the old one always agree.
 */

/**
 * The photo cap in force for $userId, raised by a listing.photos entitlement.
 * Defaults to osc_logged_user_id(). -1 means unlimited -- treat it that way, never
 * compare it numerically. Falls back to osc_max_images_per_item() (where 0, not -1,
 * is that helper's own "unlimited") whenever billing is off, no user is known, or
 * the user holds nothing.
 *
 * @param int|null $userId
 *
 * @return int
 */
function osc_max_images_for_user(?int $userId = null): int
{
    $default = osc_max_images_per_item();
    if (!osc_billing_enabled()) {
        return $default;
    }

    // 0 is osc_max_images_per_item()'s own "unlimited" -- the ItemActions::
    // uploadItemResources() enforcement site already treats it that way, and it is
    // already the most permissive cap that site understands, so no entitlement can
    // raise it further. Consulting capacity() here would do the opposite: a finite
    // entitlement would read back as a NEW, lower cap for a seller who currently has
    // none at all.
    if ($default === 0) {
        return 0;
    }

    $userId = $userId ?? osc_logged_user_id();
    if (empty($userId)) {
        return $default;
    }

    return EntitlementStore::capacity((int) $userId, 'listing.photos', $default);
}

/**
 * How many listings $userId may hold live at once. -1 means unlimited -- treat it that
 * way, never compare it numerically -- which is what billing being off, an unknown user,
 * or a site that never set a cap all read back. Defaults to osc_logged_user_id().
 *
 * Reads EntitlementStore::listingCeiling(), the same number the post-time gate is measured
 * against, so a theme can show a seller their limit without it drifting from the one
 * they are actually held to.
 *
 * @param int|null $userId
 *
 * @return int
 */
function osc_user_listing_limit(?int $userId = null): int
{
    if (!osc_billing_enabled()) {
        return -1;
    }

    $userId = $userId ?? osc_logged_user_id();
    if (empty($userId)) {
        return -1;
    }

    return EntitlementStore::listingCeiling((int) $userId);
}

/**
 * How many live listings $userId currently holds -- what osc_user_listing_limit() is
 * spent against. Counts listings awaiting moderation and admin-disabled ones too (see
 * EntitlementStore::liveListings()), so it matches the gate rather than what is publicly
 * visible. Held (unpaid) listings are not counted. 0 while billing is off or no user is known.
 *
 * @param int|null $userId
 *
 * @return int
 */
function osc_user_listings_used(?int $userId = null): int
{
    if (!osc_billing_enabled()) {
        return 0;
    }

    $userId = $userId ?? osc_logged_user_id();
    if (empty($userId)) {
        return 0;
    }

    return EntitlementStore::liveListings((int) $userId);
}

/**
 * What the next listing costs $userId when it goes live: the extra slots it needs, their
 * credits, the balance and the shortfall. All zeros when billing is off or nobody is signed in.
 * The post form, the slot box and the listing rows read it.
 *
 * @param int|null $userId
 *
 * @return array{slots: int, credits: int, balance: int, shortfall: int}
 */
function osc_billing_next_listing_quote(?int $userId = null): array
{
    $userId = $userId ?? osc_logged_user_id();
    if (!osc_billing_enabled() || empty($userId)) {
        return array('slots' => 0, 'credits' => 0, 'balance' => 0, 'shortfall' => 0);
    }

    return \mindstellar\billing\ListingCheckout::nextListing((int) $userId);
}

/**
 * Whether the listing on the post form will be held until paid for, as core decided when it
 * opened the form. False on the edit form.
 *
 * @return bool
 */
function osc_item_post_held(): bool
{
    return View::getInstance()->_exists('listingPostQuote');
}

/**
 * The post form's submit label: "Save and pay" when the listing is held for payment, else "Publish".
 *
 * @return string
 */
function osc_item_post_submit_label(): string
{
    $quote = osc_item_post_held() ? (array) View::getInstance()->_get('listingPostQuote') : array();

    return (int) ($quote['credits'] ?? 0) > 0 ? _m('Save and pay') : _m('Publish');
}

/**
 * Listings $userId may still publish before hitting the ceiling. -1 means unlimited,
 * the same sentinel osc_user_listing_limit() uses; otherwise never below 0, so a seller
 * already over the line reads back 0 rather than a negative.
 *
 * @param int|null $userId
 *
 * @return int
 */
function osc_user_listings_remaining(?int $userId = null): int
{
    $limit = osc_user_listing_limit($userId);
    if ($limit === -1) {
        return -1;
    }

    return max(0, $limit - osc_user_listings_used($userId));
}

/**
 * Whether $userId may publish another listing right now -- the same answer the post
 * route enforces, filter included, so a theme that hides its "post a listing" button on
 * false is hiding it exactly when the form would refuse. There is no listing yet at this
 * point, so a plugin filtering billing_can_publish on $ctx['item'] sees none here.
 *
 * @param int|null $userId
 *
 * @return bool
 */
function osc_user_can_publish(?int $userId = null): bool
{
    $userId = $userId ?? osc_logged_user_id();
    if (empty($userId)) {
        return true; // guests are not metered; the post route does not check them either
    }

    return EntitlementStore::canPublish((int) $userId);
}

/**
 * The message a seller is shown at their listing limit, in the one wording the post form
 * and the submit path both use. $item carries the listing being posted where there is one
 * (the submit path), and is empty where there is not (opening the form).
 *
 * When extra slots are on sale the default names that remedy too. Filterable.
 * Shown only when the post is refused (pay at post off, or a billing_can_publish veto).
 *
 * @param int|null            $userId
 * @param array<string,mixed> $item
 *
 * @return string
 */
function osc_listing_limit_message(?int $userId = null, array $item = array()): string
{
    return (string) osc_apply_filter(
        'billing_listing_limit_message',
        osc_billing_slot_enabled()
            ? _m('You are at your listing limit. Buy an extra listing slot on your credits page, or free up a listing -- delete one or let one expire -- to post again.')
            : _m('You are at your listing limit. Free up a listing -- delete one or let one expire -- to post again.'),
        $userId ?? osc_logged_user_id(),
        $item
    );
}

/**
 * Seconds $userId must wait between posts -- 0 while a listing.no_wait entitlement is
 * held, osc_items_wait_time() otherwise. Defaults to osc_logged_user_id(). Guests
 * (no user id) always read the global wait: this is an anti-flood control and
 * anonymous posting has no entitlements to check.
 *
 * @param int|null $userId
 *
 * @return int
 */
function osc_items_wait_time_for_user(?int $userId = null): int
{
    $default = osc_items_wait_time();
    if (!osc_billing_enabled()) {
        return $default;
    }

    $userId = $userId ?? osc_logged_user_id();
    if (empty($userId)) {
        return $default;
    }

    return EntitlementStore::has((int) $userId, 'listing.no_wait') ? 0 : $default;
}

/**
 * Extra days $userId may run a listing beyond its category's expiration ceiling,
 * raised by a listing.runtime entitlement. 0 (not osc_items_wait_time_for_user()'s
 * "no preference to fall back to") when billing is off, no user is known, or the
 * user holds nothing -- there is no old global preference this one overrides, so 0
 * is simply "no extra". -1 means unlimited extra runtime; treat it that way, never
 * compare it numerically.
 *
 * @param int|null $userId
 *
 * @return int
 */
function osc_item_extra_runtime_days(?int $userId = null): int
{
    if (!osc_billing_enabled()) {
        return 0;
    }

    $userId = $userId ?? osc_logged_user_id();
    if (empty($userId)) {
        return 0;
    }

    return EntitlementStore::capacity((int) $userId, 'listing.runtime', 0);
}

/**
 * A user's credit balance -- the logged-in buyer's own by default. Callers that pass
 * $userId explicitly must own that decision themselves; the wallet page never does,
 * so it can only ever read osc_logged_user_id()'s balance.
 *
 * @param int|null $userId
 *
 * @return int
 */
function osc_user_credits(?int $userId = null): int
{
    return Wallet::balance($userId ?? osc_logged_user_id());
}

/**
 * The packages a buyer can choose from at checkout.
 *
 * @return array[]
 */
function osc_billing_packages(): array
{
    return PackageStore::enabled();
}

/**
 * The payment methods that take the billing currency, the one credit packages are charged in.
 *
 * @return array<string,\mindstellar\billing\PaymentGateway>
 */
function osc_billing_gateways(): array
{
    return PaymentGatewayRegistry::getInstance()->available(osc_billing_currency());
}

/**
 * Whether buying credits leads anywhere: a payment method is on and a package is for sale.
 * Gateways are preference reads, so they gate the packages query.
 *
 * @return bool
 */
function osc_billing_can_buy(): bool
{
    return osc_billing_credits_enabled()
        && osc_billing_gateways() !== array()
        && osc_billing_packages() !== array();
}

/**
 * Balance and ledger history. Rewritten like every other account route when the site
 * has rewriting on (rewrite_billing_wallet, 'user/credits' by default); the
 * query-string form still resolves either way, so links already out there keep working.
 *
 * @return string
 */
function osc_billing_wallet_url(): string
{
    return osc_core_url('billing_wallet');
}

/**
 * Buy credits: packages plus the configured payment methods.
 *
 * @return string
 */
function osc_billing_buy_url(): string
{
    return osc_core_url('billing_buy');
}

/**
 * The buyer's own past orders.
 *
 * @return string
 */
function osc_billing_orders_url(): string
{
    return osc_core_url('billing_orders');
}

/**
 * Where a payment gateway sends the buyer back after paying for an order. The orders list by
 * default; a theme with its own order page returns that page through the filter. A guest order
 * goes to its own page, with its key only when this request placed it or holds its key.
 *
 * @param int $orderId
 *
 * @return string
 */
function osc_billing_order_return_url(int $orderId): string
{
    $order = \mindstellar\billing\OrderStore::find($orderId);
    if ($order !== null && $order->isGuest()) {
        return \mindstellar\billing\OrderLink::page($order, \mindstellar\billing\OrderLink::held($order, (string) Params::getParamString('key', false, false, false)), true);
    }
    $event = new \mindstellar\billing\event\OrderReturnUrlResolving($orderId, osc_billing_orders_url());
    \mindstellar\boot\CoreServices::dispatcher()->dispatch($event);

    return $event->url();
}

/**
 * The buyer's page for one order, as order e-mails link it. The `order_url` in the active
 * theme's shopclass.json when it has one (its `order_url_friendly` when friendly URLs are on),
 * else the order on the orders list; a theme can still return its own page through the filter.
 * A guest order's URL carries its key only when this request placed the order or holds its key.
 *
 * @param int $orderId
 *
 * @return string
 */
function osc_billing_order_url(int $orderId): string
{
    $order = \mindstellar\billing\OrderStore::find($orderId);
    if ($order !== null && $order->isGuest()) {
        return \mindstellar\billing\OrderLink::page($order, \mindstellar\billing\OrderLink::held($order, (string) Params::getParamString('key', false, false, false)));
    }
    $event = new \mindstellar\billing\event\OrderUrlResolving($orderId, \mindstellar\billing\OrderLink::themePage($orderId) ?? osc_billing_orders_url() . '#order-' . $orderId);
    \mindstellar\boot\CoreServices::dispatcher()->dispatch($event);

    return $event->url();
}

/**
 * Whether the visitor may see an order: the signed-in user who owns it, or the holder of its key
 * (the `key` parameter). False for an unknown order. For a gateway's own return and pay pages.
 *
 * @param int $orderId
 *
 * @return bool
 * @since 7.2.0
 */
function osc_billing_can_view_order(int $orderId): bool
{
    $order = \mindstellar\billing\OrderStore::find($orderId);

    return $order !== null
        && \mindstellar\billing\OrderAccess::of($order, (int) osc_logged_user_id(), false, (string) Params::getParamString('key', false, false, false))->canView();
}

/**
 * The key that opens a guest order without a sign-in, for the return URL a gateway builds in
 * createCheckout(). '' for an account order, an unknown one, or one this request did not place or open with its key.
 *
 * @param int $orderId
 *
 * @return string
 * @since 7.2.0
 */
function osc_billing_order_key(int $orderId): string
{
    $order = \mindstellar\billing\OrderStore::find($orderId);

    return $order === null ? '' : \mindstellar\billing\OrderLink::held($order, (string) Params::getParamString('key', false, false, false));
}

/**
 * Print core's "Create an account" block on a guest order page, for a theme to place: a form that
 * mails the buyer a link to make an account or add the order to theirs. Prints nothing unless the
 * request holds the order's key, the order is a guest order and the site takes sign-ups.
 *
 * @param int $orderId
 *
 * @return void
 * @since 7.2.0
 */
function osc_billing_guest_account_offer(int $orderId): void
{
    $offerOrder = \mindstellar\billing\OrderStore::find($orderId);
    $offerKey   = (string) Params::getParamString('key', false, false, false);
    if ($offerOrder === null || !\mindstellar\billing\GuestAccount::offered($offerOrder) || !\mindstellar\billing\OrderLink::opens($offerOrder, $offerKey)) {
        return;
    }
    $offerSent = Params::getParamString('account') === 'sent';
    require ABS_PATH . 'oc-includes/osclass/gui/billing/parts/guest-account-offer.php';
}

/**
 * Whether this visitor may check out with no account: guest checkout is on and nobody is signed in.
 *
 * @return bool
 * @since 7.2.0
 */
function osc_billing_guest_checkout_enabled(): bool
{
    return \mindstellar\billing\GuestOrders::enabled() && !osc_is_web_user_logged_in();
}

/**
 * Print core's guest checkout fields inside a theme's checkout form: the sign-in line, the Email
 * field, the "needs an account" notice and the security check, and enqueue the script behind them
 * (osc-guest-checkout, window.oscGuestCheckout). Prints nothing unless osc_billing_guest_checkout_enabled().
 *
 * @param array<string,mixed> $opts `part`: '' for all, or one of 'signin', 'email', 'notice' (the
 *                                  account notice and the security check) to place each piece apart;
 *                                  `return`: where Sign in comes back to, this page by default
 *
 * @return void
 * @since 7.2.0
 */
function osc_billing_guest_checkout_fields(array $opts = array()): void
{
    $guestPart = (string) ($opts['part'] ?? '');
    if (!osc_billing_guest_checkout_enabled() || !in_array($guestPart, array('', 'signin', 'email', 'notice'), true)) {
        return;
    }
    osc_enqueue_script('osc-guest-checkout');
    $guestReturn  = (string) ($opts['return'] ?? Params::getServerParam('REQUEST_URI', false, false));
    $guestCaptcha = in_array($guestPart, array('', 'notice'), true) ? (string) osc_captcha_widget_html('checkout') : '';
    require ABS_PATH . 'oc-includes/osclass/gui/billing/parts/checkout-guest.php';
}

/**
 * Print core's return status block for an order: the newest return asked, accepted with the shop's
 * instructions, refused with the shop's answer, or refunded with its credit note, and Withdraw while
 * the shop has not answered. Prints nothing unless returns are on, or that return is still open, and
 * the visitor owns the order or holds its key (the `key` parameter).
 *
 * @param int $orderId
 *
 * @return void
 * @since 7.2.0
 */
function osc_billing_return_status(int $orderId): void
{
    $returnKey    = Params::getParamString('key', false, false, false);
    $returnAccess = \mindstellar\billing\OrderAccess::resolve($orderId, (int) osc_logged_user_id(), $returnKey);
    $returnOrder  = $returnAccess?->order();
    $return       = $returnOrder?->newestReturn();
    if ($returnOrder === null || $return === null || $return->state === \mindstellar\billing\ReturnRequest::WITHDRAWN || !\mindstellar\billing\ReturnPolicy::shown($returnOrder)) {
        return;
    }
    if ($returnAccess->byLink()) {
        \mindstellar\billing\OrderLink::grant($returnOrder, $returnKey);
    }
    require ABS_PATH . 'oc-includes/osclass/gui/billing/parts/return-status.php';
}

/**
 * Print core's "Ask to return" form for an order: the lines with how many to return, the reason
 * and a note. Prints nothing unless the visitor owns the order or holds its key and the order may
 * be returned now.
 *
 * @param int $orderId
 *
 * @return void
 * @since 7.2.0
 */
function osc_billing_return_form(int $orderId): void
{
    $returnKey    = Params::getParamString('key', false, false, false);
    $returnAccess = \mindstellar\billing\OrderAccess::resolve($orderId, (int) osc_logged_user_id(), $returnKey);
    $returnOrder  = $returnAccess?->order();
    $policy       = $returnOrder === null ? null : \mindstellar\billing\ReturnPolicy::of($returnOrder);
    if ($returnOrder === null || $policy === null || !$policy->allowed()) {
        return;
    }
    if ($returnAccess->byLink()) {
        \mindstellar\billing\OrderLink::grant($returnOrder, $returnKey);
    }
    require ABS_PATH . 'oc-includes/osclass/gui/billing/parts/return-form.php';
}

/**
 * The admin page of one order.
 *
 * @param int $orderId
 *
 * @return string
 * @since 7.1.0
 */
function osc_admin_billing_order_url(int $orderId): string
{
    return osc_admin_base_url(true) . '?page=billing&action=order&id=' . $orderId;
}

/**
 * Whether the user has a paid, processing, shipped or delivered order with this listing on it.
 *
 * @param int $userId
 * @param int $itemId
 *
 * @return bool
 */
function osc_order_bought(int $userId, int $itemId): bool
{
    return OrderLineStore::bought($userId, $itemId);
}

/**
 * How many goods orders the user has in these statuses, e.g. a promotion's first-order check
 * with array('pending', 'paid', 'processing', 'shipped', 'delivered'). Credits orders are not counted.
 *
 * @param int      $userId
 * @param string[] $statuses Order::STATUS_* values
 *
 * @return int
 */
function osc_billing_user_order_count(int $userId, array $statuses): int
{
    return OrderStore::countForUser($userId, $statuses);
}

/**
 * The lines of one order: {id, order_id, kind, item_id, variant_id, title, options, sku, qty,
 * unit, amount, meta}, amounts in micros. Empty for a credits order.
 *
 * @param int $orderId
 *
 * @return array<int,array<string,mixed>>
 */
function osc_order_lines(int $orderId): array
{
    return OrderLineStore::ofOrder($orderId);
}

/**
 * The POST target for featuring one of the user's own listings. The item id travels in
 * the URL so a theme's "feature this listing" form needs no hidden field beyond the
 * CSRF token the shutdown injector already adds.
 *
 * @param int $itemId
 *
 * @return string
 */
function osc_billing_upgrade_url(int $itemId): string
{
    return osc_core_url('billing_upgrade', array('itemId' => $itemId));
}

/**
 * The pay step for a held listing: the page where the seller pays for it and it goes live.
 *
 * @param int $itemId
 *
 * @return string
 */
function osc_billing_publish_url(int $itemId): string
{
    return osc_core_url('billing_publish', array('itemId' => $itemId));
}

/**
 * Raw expiration datetime of a featured listing, or null when it is not currently
 * featured. Defaults to the item currently in view, the same convention osc_item_field()
 * uses, so it drops straight into an item loop.
 *
 * @param array<string,mixed>|null $item
 *
 * @return string|null
 */
function osc_item_premium_expiration(?array $item = null): ?string
{
    $item = $item ?? osc_item();
    if (!is_array($item) || empty($item['dt_premium_expiration'])) {
        return null;
    }

    return (string) $item['dt_premium_expiration'];
}

/**
 * Whether a listing is eligible to be featured for credits: credits in use (billing on, not a shop),
 * featuring itself switched on, and the listing not already featured. A price of 0
 * with billing_premium_enabled on means every seller can feature for free -- it does
 * not mean unavailable.
 *
 * @param array<string,mixed>|null $item
 *
 * @return bool
 */
function osc_item_can_be_featured(?array $item = null): bool
{
    if (!osc_billing_credits_enabled() || !osc_billing_premium_enabled()) {
        return false;
    }

    $item = $item ?? osc_item();

    return is_array($item) && empty($item['b_premium']);
}

/*
 * Item upgrades, read side. Themes are external repositories and cannot be edited
 * from here, so this is the whole surface core exposes: state only, no markup, no
 * CSS class, no template. All five default to the current loop item, the same
 * convention osc_item_field() and osc_item_premium_expiration() follow.
 */

/**
 * Batch-load item-upgrade state for $items into the request cache
 * ItemUpgradeStore::prime() fills, so osc_item_upgrades()/osc_item_is_highlighted()/
 * osc_item_is_urgent() called inside a listing loop cost one query for the whole
 * page rather than one per card. Call this where a result set is built (core
 * already does, for search/category/home); a theme working a custom loop can
 * call it too.
 *
 * $items may be item rows (as a search returns) or bare ids, since a caller has
 * whichever is already to hand -- a row's 'pk_i_id' is read when present,
 * otherwise the value itself is taken as the id. It runs with billing off too: upgrades
 * granted while billing was on still show, and themes read them on every card.
 *
 * @param array $items item rows and/or int ids, mixed within one call is fine
 */
function osc_prime_item_upgrades(array $items): void
{
    if ($items === array()) {
        return;
    }

    $ids = array();
    foreach ($items as $item) {
        if (is_array($item)) {
            if (!empty($item['pk_i_id'])) {
                $ids[] = (int) $item['pk_i_id'];
            }
        } elseif (is_numeric($item)) {
            $ids[] = (int) $item;
        }
    }

    ItemUpgradeStore::prime($ids);
}

/**
 * Upgrade ids currently in force on an item.
 *
 * @param array<string,mixed>|null $item
 *
 * @return string[]
 */
function osc_item_upgrades(?array $item = null): array
{
    $item = $item ?? osc_item();
    if (!is_array($item) || empty($item['pk_i_id'])) {
        return array();
    }

    return ItemUpgradeStore::active((int) $item['pk_i_id']);
}

/**
 * Whether an item currently holds $upgrade. Defaults to the item in view.
 *
 * @param string                   $upgrade
 * @param array<string,mixed>|null $item
 *
 * @return bool
 */
function osc_item_has_upgrade(string $upgrade, ?array $item = null): bool
{
    return in_array($upgrade, osc_item_upgrades($item), true);
}

/**
 * Whether an item currently holds the item.highlight upgrade. Defaults to the item in view.
 *
 * @param array<string,mixed>|null $item
 *
 * @return bool
 */
function osc_item_is_highlighted(?array $item = null): bool
{
    return osc_item_has_upgrade('item.highlight', $item);
}

/**
 * Whether an item currently holds the item.urgent upgrade. Defaults to the item in view.
 *
 * @param array<string,mixed>|null $item
 *
 * @return bool
 */
function osc_item_is_urgent(?array $item = null): bool
{
    return osc_item_has_upgrade('item.urgent', $item);
}

/**
 * Whether an item may be bumped right now: credits are in use, bump is switched on, the item belongs to
 * the logged-in user, and there is no live cooldown row. Bump has no state of its
 * own beyond that row -- the cooldown IS the row's expiry, not a second concept.
 *
 * @param array<string,mixed>|null $item
 *
 * @return bool
 */
function osc_item_can_bump(?array $item = null): bool
{
    if (!osc_billing_credits_enabled() || !osc_billing_bump_enabled()) {
        return false;
    }

    $item = $item ?? osc_item();
    if (!is_array($item) || empty($item['pk_i_id'])) {
        return false;
    }

    $userId = osc_logged_user_id();
    if (empty($userId) || (int) ($item['fk_i_user_id'] ?? 0) !== (int) $userId) {
        return false;
    }

    return !ItemUpgradeStore::has((int) $item['pk_i_id'], 'item.bump') && !osc_billing_bump_paused((int) $userId);
}

/**
 * Whether free bumps are paused for $userId: a bump costs them nothing and they hold
 * more live listings than their ceiling. A paid bump is never paused.
 *
 * Remembered per user for the request, so a list of listings costs one check. Pass
 * $fresh to recompute, as the bump itself does.
 *
 * @param int|null $userId Defaults to the logged-in user
 * @param bool     $fresh  Ignore the remembered answer
 *
 * @return bool
 */
function osc_billing_bump_paused(?int $userId = null, bool $fresh = false): bool
{
    return _osc_billing_bump_pause((int) ($userId ?? osc_logged_user_id()), $fresh)['paused'];
}

/**
 * Why a seller cannot bump for free, or '' when they can.
 *
 * @param int|null $userId Defaults to the logged-in user
 *
 * @return string
 */
function osc_billing_bump_paused_message(?int $userId = null): string
{
    $state = _osc_billing_bump_pause((int) ($userId ?? osc_logged_user_id()), false);
    if (!$state['paused']) {
        return '';
    }

    return sprintf(
        _m('Free bumps are paused: you have %1$d live listings and your limit is %2$d.'),
        $state['live'],
        $state['ceiling']
    );
}

/**
 * Forget the remembered free-bump answers, so the next check reads the database.
 *
 * @return void
 */
function osc_billing_bump_paused_reset(): void
{
    $memo = &_osc_billing_bump_pause_memo();
    $memo = array();
}

/**
 * The free-bump state for one user: paused, live count and ceiling.
 *
 * @param int  $userId
 * @param bool $fresh
 *
 * @return array{paused:bool,live:int,ceiling:int}
 */
function _osc_billing_bump_pause(int $userId, bool $fresh): array
{
    $none = array('paused' => false, 'live' => 0, 'ceiling' => -1);
    if ($userId === 0 || !osc_billing_enabled() || !osc_billing_bump_enabled()) {
        return $none;
    }

    $memo = &_osc_billing_bump_pause_memo();
    if (!$fresh && isset($memo[$userId])) {
        return $memo[$userId];
    }

    $feature = FeatureRegistry::getInstance()->get('item.bump');
    $price   = $feature !== null ? $feature->price($userId) : osc_billing_bump_credits();
    $state   = $none;
    if ($price <= 0) {
        $ceiling = EntitlementStore::listingCeiling($userId);
        if ($ceiling !== -1) {
            $live  = EntitlementStore::liveListings($userId);
            $state = array('paused' => $live > $ceiling, 'live' => $live, 'ceiling' => $ceiling);
        }
    }

    return $memo[$userId] = $state;
}

/**
 * The per-request store behind _osc_billing_bump_pause().
 *
 * @return array<int,array{paused:bool,live:int,ceiling:int}>
 */
function &_osc_billing_bump_pause_memo(): array
{
    static $memo = array();

    return $memo;
}

/**
 * The paid upgrades the logged-in owner can buy for an item right now, as data:
 * each entry is ['feature', 'label', 'credits']. Empty unless the item is the
 * owner's own and is live (enabled, active, not expired).
 *
 * @param array<string,mixed>|null $item
 *
 * @return array<int,array{feature:string,label:string,credits:int}>
 */
function osc_item_upgrade_offers(?array $item = null): array
{
    $item   = $item ?? osc_item();
    $userId = (int) osc_logged_user_id();
    if (!osc_billing_enabled() || !is_array($item) || empty($item['pk_i_id']) || $userId === 0
        || (int) ($item['fk_i_user_id'] ?? 0) !== $userId
        || !ListingStatus::isLive($item)
    ) {
        return array();
    }

    $offers = array();
    if (osc_item_can_bump($item)) {
        $offers[] = array('feature' => 'item.bump', 'label' => _m('Bump'), 'credits' => osc_billing_bump_credits());
    }
    if (osc_item_can_be_featured($item)) {
        $offers[] = array('feature' => 'listing.premium', 'label' => _m('Feature'), 'credits' => osc_billing_premium_credits());
    }
    if (osc_billing_highlight_enabled() && !osc_item_is_highlighted($item)) {
        $offers[] = array('feature' => 'item.highlight', 'label' => _m('Highlight'), 'credits' => osc_billing_highlight_credits());
    }
    if (osc_billing_urgent_enabled() && !osc_item_is_urgent($item)) {
        $offers[] = array('feature' => 'item.urgent', 'label' => _m('Urgent'), 'credits' => osc_billing_urgent_credits());
    }

    return $offers;
}

/**
 * The POST target for applying $feature to $itemId. Generalises
 * osc_billing_upgrade_url() to any item-scoped feature; that one is kept, unchanged,
 * for the listing.premium links already out there.
 *
 * @param int    $itemId
 * @param string $feature
 *
 * @return string
 */
function osc_item_upgrade_url(int $itemId, string $feature): string
{
    return osc_core_url('billing_upgrade', array('itemId' => $itemId, 'feature' => $feature));
}

/**
 * Upgrades a seller can buy for their account with credits: each is
 * ['feature', 'label', 'detail', 'credits']. A plugin adds its own through `account_upgrade_offers`.
 * With $userId, extra photos and runtime that seller already holds are left out: they raise a
 * limit to a level, so buying them again would only stack it.
 *
 * @return array<int,array<string,mixed>>
 * @since 6.4.8
 */
function osc_account_upgrade_offers(?int $userId = null): array
{
    if (!osc_billing_enabled()) {
        return array();
    }

    $offers = array();
    if (osc_billing_slot_enabled()) {
        $offers[] = array(
            'feature' => 'listing.slot',
            'label'   => _m('Extra listing slot'),
            'detail'  => sprintf(_mn('%d more listing live at once', '%d more listings live at once', osc_billing_slot_quantity()), osc_billing_slot_quantity()),
            'credits' => osc_billing_slot_credits(),
        );
    }
    if (osc_billing_photos_enabled()) {
        $offers[] = array(
            'feature' => 'listing.photos',
            'label'   => _m('Extra photos'),
            'detail'  => sprintf(_mn('Up to %d photo per listing', 'Up to %d photos per listing', osc_billing_photos_quantity()), osc_billing_photos_quantity()),
            'credits' => osc_billing_photos_credits(),
        );
    }
    if (osc_billing_no_wait_enabled()) {
        $offers[] = array(
            'feature' => 'listing.no_wait',
            'label'   => _m('Skip the posting wait'),
            'detail'  => sprintf(_mn('For %d day', 'For %d days', osc_billing_no_wait_days()), osc_billing_no_wait_days()),
            'credits' => osc_billing_no_wait_credits(),
        );
    }
    if (osc_billing_runtime_enabled()) {
        $offers[] = array(
            'feature' => 'listing.runtime',
            'label'   => _m('Longer listings'),
            'detail'  => sprintf(_mn('%d more day before a listing expires', '%d more days before a listing expires', osc_billing_runtime_days()), osc_billing_runtime_days()),
            'credits' => osc_billing_runtime_credits(),
        );
    }

    if ($userId !== null && $userId > 0) {
        $offers = array_values(array_filter($offers, static fn (array $offer): bool => !in_array($offer['feature'], array('listing.photos', 'listing.runtime'), true)
            || EntitlementStore::capacity($userId, $offer['feature'], 0) === 0));
    }

    // Show the price the spend will charge, after billing_feature_price.
    foreach ($offers as &$offer) {
        $feature = osc_billing_feature($offer['feature']);
        if ($feature !== null) {
            $offer['credits'] = $feature->price($userId);
        }
    }
    unset($offer);

    return (array) osc_apply_filter('account_upgrade_offers', $offers, $userId);
}

/**
 * The POST target for buying the account upgrade $feature.
 *
 * @since 6.4.8
 */
function osc_account_upgrade_url(string $feature): string
{
    return osc_core_url('billing_account_upgrade', array('feature' => $feature));
}

/**
 * Raw expiration datetime of an item's $upgrade row, or null when there is no row
 * at all -- the same "raw value regardless of active state" convention
 * osc_item_premium_expiration() follows.
 *
 * @param string                   $upgrade
 * @param array<string,mixed>|null $item
 *
 * @return string|null
 */
function osc_item_upgrade_expiration(string $upgrade, ?array $item = null): ?string
{
    $item = $item ?? osc_item();
    if (!is_array($item) || empty($item['pk_i_id'])) {
        return null;
    }

    return ItemUpgradeStore::expiresAt((int) $item['pk_i_id'], $upgrade);
}

/**
 * Register listing.slot -- the feature that raises a seller's listing-slot ceiling
 * -- only while billing_slot_enabled is on, the same conditional-registration
 * pattern osc_register_billing_seller_limits() uses: a disabled feature is absent
 * from the registry entirely, not merely free or unpriced. CONSUMES_CAPACITY
 * because it raises the seller's slot ceiling while held and is never spent --
 * EntitlementStore::withinFreeQuota() reads it back through capacity(), the same way
 * listing.photos raises osc_max_images_for_user(). Called once below, and callable
 * again by the admin Pricing save.
 */
function osc_register_billing_slot(): void
{
    if (!osc_billing_slot_enabled()) {
        return;
    }

    osc_register_billing_feature('listing.slot', array(
        'label'    => 'Extra listing slot',
        'consumes' => Feature::CONSUMES_CAPACITY,
        'price'    => static function () {
            return osc_billing_slot_credits();
        },
        // Capacity is granted, not deducted -- same reasoning as listing.photos'
        // apply() in osc_register_billing_seller_limits() below.
        'apply'    => static function (int $userId, array $ctx): bool {
            return EntitlementStore::grant($userId, 'listing.slot', osc_billing_slot_quantity(), null);
        },
    ));
}
osc_register_billing_slot();

/**
 * Register listing.premium, gated on its own billing_premium_enabled preference --
 * the same split every newer feature below uses, so a disabled premium feature is
 * absent from the registry entirely, not merely priced at 0. Called once below, and
 * callable again by the admin Pricing save so a toggle takes effect without a fresh
 * request.
 */
function osc_register_billing_premium(): void
{
    if (!osc_billing_premium_enabled()) {
        return;
    }

    osc_register_billing_feature('listing.premium', array(
        'label'      => 'Featured listing',
        'consumes'   => Feature::CONSUMES_DURATION,
        'scope'      => Feature::SCOPE_ITEM,
        'needs_live' => true,
        'price'      => static function () {
            return osc_billing_premium_credits();
        },
        'duration'   => static function () {
            return osc_billing_premium_days();
        },
        // Ownership is the caller's job (the public "feature this listing" action), not
        // this feature's -- it only knows how to apply itself once asked to.
        'apply'      => static function (int $userId, array $ctx): bool {
            $itemId = $ctx['itemId'] ?? null;
            if (empty($itemId)) {
                return false;
            }
            // Billing::spend() resolves the duration (billing_feature_duration
            // included) and threads it through $ctx; a plugin calling apply()
            // directly with no context still gets the preference's own answer.
            $days = $ctx['days'] ?? osc_billing_premium_days();

            // The write stays here, inside spend()'s transaction; item_premium_on is
            // deferred (see Billing::deferHook()) so it fires once that transaction
            // has committed, not while it still holds the wallet row's lock.
            if (!(new \mindstellar\listing\ListingService())->premium((int) $itemId, true, (int) $days, false)) {
                return false;
            }
            Billing::deferHook('item_premium_on', array((int) $itemId));

            return true;
        },
    ));
}
osc_register_billing_premium();

/**
 * Register the three built-in item upgrades, each gated on its own *_enabled
 * preference so a disabled upgrade is not merely unpriced but absent from the
 * registry entirely. Called once below, and callable again by anything that
 * changes those preferences without a fresh request (the admin settings save).
 */
function osc_register_billing_item_upgrades(): void
{
    if (osc_billing_bump_enabled()) {
        osc_register_billing_feature('item.bump', array(
            'label'      => 'Bump to top',
            'consumes'   => Feature::CONSUMES_QUANTITY,
            'scope'      => Feature::SCOPE_ITEM,
            'needs_live' => true,
            'price'      => static function () {
                return osc_billing_bump_credits();
            },
            // No ownership check here either, for the same reason as listing.premium.
            'apply'      => static function (int $userId, array $ctx): bool {
                $itemId = $ctx['itemId'] ?? null;
                if (empty($itemId)) {
                    return false;
                }
                $itemId = (int) $itemId;

                // A free bump is not a way past the listing limit; a paid one is.
                if (osc_billing_bump_paused($userId, true)) {
                    return false;
                }

                // Bump re-sorts the listing by moving the date every "newest first"
                // query already orders by. The grant row exists so the cooldown is
                // enforceable. item_bumped is deferred (see Billing::deferHook()) so it
                // fires once spend()'s transaction has committed, not while it still holds
                // the wallet row's lock -- same reasoning as listing.premium's apply() above.
                return (new ListingService())->bump($itemId, null, static function () use ($itemId): void {
                    ItemUpgradeStore::grant($itemId, 'item.bump', null, osc_billing_bump_cooldown_hours());
                    Billing::deferHook('item_bumped', array($itemId));
                });
            },
        ));
    }

    if (osc_billing_highlight_enabled()) {
        osc_register_billing_feature('item.highlight', array(
            'label'      => 'Highlighted listing',
            'consumes'   => Feature::CONSUMES_DURATION,
            'scope'      => Feature::SCOPE_ITEM,
            'needs_live' => true,
            'price'      => static function () {
                return osc_billing_highlight_credits();
            },
            'duration'   => static function () {
                return osc_billing_highlight_days();
            },
            'apply'      => static function (int $userId, array $ctx): bool {
                $itemId = $ctx['itemId'] ?? null;
                if (empty($itemId)) {
                    return false;
                }
                // Same fallback convention as listing.premium's apply() above.
                $days = $ctx['days'] ?? osc_billing_highlight_days();

                return ItemUpgradeStore::grant((int) $itemId, 'item.highlight', $days);
            },
        ));
    }

    if (osc_billing_urgent_enabled()) {
        osc_register_billing_feature('item.urgent', array(
            'label'      => 'Urgent listing',
            'consumes'   => Feature::CONSUMES_DURATION,
            'scope'      => Feature::SCOPE_ITEM,
            'needs_live' => true,
            'price'      => static function () {
                return osc_billing_urgent_credits();
            },
            'duration'   => static function () {
                return osc_billing_urgent_days();
            },
            'apply'      => static function (int $userId, array $ctx): bool {
                $itemId = $ctx['itemId'] ?? null;
                if (empty($itemId)) {
                    return false;
                }
                // Same fallback convention as listing.premium's apply() above.
                $days = $ctx['days'] ?? osc_billing_urgent_days();

                return ItemUpgradeStore::grant((int) $itemId, 'item.urgent', $days);
            },
        ));
    }
}
osc_register_billing_item_upgrades();

/**
 * Register the three optional seller-limit entitlements, each gated on its own
 * *_enabled preference for the same reason as osc_register_billing_item_upgrades():
 * a disabled limit is absent from the registry entirely, not merely unpriced. Called
 * once below, and callable again by the admin Seller limits save.
 */
function osc_register_billing_seller_limits(): void
{
    if (osc_billing_photos_enabled()) {
        osc_register_billing_feature('listing.photos', array(
            'label'    => 'Extra photo capacity',
            'consumes' => Feature::CONSUMES_CAPACITY,
            'price'    => static function () {
                return osc_billing_photos_credits();
            },
            // Capacity is granted, not deducted -- the wallet debit above this
            // callable already happened once; this only mints the entitlement
            // EntitlementStore::capacity() will read back as the raised cap.
            'apply'    => static function (int $userId, array $ctx): bool {
                return EntitlementStore::grantOnce($userId, 'listing.photos', osc_billing_photos_quantity());
            },
        ));
    }

    if (osc_billing_no_wait_enabled()) {
        osc_register_billing_feature('listing.no_wait', array(
            'label'    => 'Skip the posting wait',
            'consumes' => Feature::CONSUMES_DURATION,
            'price'    => static function () {
                return osc_billing_no_wait_credits();
            },
            'duration' => static function () {
                return osc_billing_no_wait_days();
            },
            'apply'    => static function (int $userId, array $ctx): bool {
                // Same fallback convention as listing.premium's apply() above.
                $days = $ctx['days'] ?? osc_billing_no_wait_days();

                return EntitlementStore::grant($userId, 'listing.no_wait', null, $days);
            },
        ));
    }

    if (osc_billing_runtime_enabled()) {
        osc_register_billing_feature('listing.runtime', array(
            'label'    => 'Extra listing runtime',
            'consumes' => Feature::CONSUMES_CAPACITY,
            'price'    => static function () {
                return osc_billing_runtime_credits();
            },
            // Capacity again: the granted quantity IS the number of extra days
            // over the category ceiling, read by osc_item_extra_runtime_days().
            'apply'    => static function (int $userId, array $ctx): bool {
                return EntitlementStore::grantOnce($userId, 'listing.runtime', osc_billing_runtime_days());
            },
        ));
    }
}
osc_register_billing_seller_limits();

/*
 * Core's own gateways -- bank transfer and cash on delivery, settled by hand from the admin
 * order screen. Registered only once billing is switched on. Cash on delivery is registered in
 * classifieds mode too, so old orders keep their method, but checkout does not offer it there.
 */
osc_add_hook(PaymentGatewayRegistry::HOOK, static function (PaymentGatewayRegistry $registry) {
    if (osc_billing_enabled()) {
        $registry->register(new OfflineGateway());
        $registry->register(new CashOnDeliveryGateway());
    }
});
osc_add_filter('cart_totals', array(CashOnDeliveryGateway::class, 'feeLine'), 5);

/*
 * Bank transfer and cash on delivery orders hold stock; a daily job cancels those left unpaid.
 */
// Why a seller's listing is off, before the held rows below take over.
osc_add_filter('listing_row_badges', array(\mindstellar\listing\SellerRow::class, 'badges'));
osc_add_filter('listing_row_actions', array(\mindstellar\listing\SellerRow::class, 'actions'));
// The My listings rows of a held listing (listeners live in hItems.php, which loads first).
osc_add_filter('listing_row_badges', 'osc_listing_row_unpaid_badge');
osc_add_filter('listing_row_actions', 'osc_listing_row_unpaid_actions');
osc_add_hook('delete_item', array(\mindstellar\billing\ListingCheckout::class, 'onListingDeleted'));
osc_add_hook('billing_order_refunded', array(\mindstellar\billing\ListingCheckout::class, 'onOrderRefunded'));
osc_add_hook('register_jobs', array(Billing::class, 'registerJobs'));
osc_add_hook('cron_daily', array(Billing::class, 'queueRelease'));

/*
 * Core's own delivery method, "Standard delivery" at the flat amount from the billing settings.
 */
osc_add_filter('cart_shipping_methods', array(CartPricer::class, 'standardMethod'), 5);

/*
 * The content of the wallet/buy/orders pages, registered as render targets so a
 * theme's user-custom.php can include them (see CWebBilling::doView()) and so
 * they are reachable, by id only, through ?page=custom&file=billing/<page>.
 */
osc_register_render_target('billing/wallet', ABS_PATH . 'oc-includes/osclass/gui/billing/wallet-content.php');
osc_register_render_target('billing/buy', ABS_PATH . 'oc-includes/osclass/gui/billing/buy-content.php');
osc_register_render_target('billing/orders', ABS_PATH . 'oc-includes/osclass/gui/billing/orders-content.php');
osc_register_render_target('billing/publish', ABS_PATH . 'oc-includes/osclass/gui/billing/publish-content.php');
osc_register_render_target('billing/return', ABS_PATH . 'oc-includes/osclass/gui/billing/return-content.php');

/**
 * A signed-in shopper's saved cart: `{variant, qty}` lines, no prices. Empty for a guest.
 *
 * @return array<int,array{variant:int,qty:int}>
 */
function osc_cart_saved(int $userId): array
{
    return \mindstellar\billing\CartStore::read($userId)['lines'];
}

if (!function_exists('osc_billing_gateway_setup_url')) {
    /**
     * Where an admin sets a payment method up, or '' when the gateway does not say. A gateway
     * names it with an optional settingsUrl(): ?string method; one without it has no link.
     *
     * @param \mindstellar\billing\PaymentGateway $gateway
     *
     * @return string
     * @since 7.1.0
     */
    function osc_billing_gateway_setup_url($gateway): string
    {
        if (!is_object($gateway) || !method_exists($gateway, 'settingsUrl')) {
            return '';
        }
        $url = $gateway->settingsUrl();

        return is_string($url) ? $url : '';
    }
}

/*
 * Credits links on the account menu, for a seller: a user with a listing or with credits held or
 * owed. Upgrade offers are site-wide, so they do not make a buyer a seller.
 */
osc_add_hook('user_menu_filter', static function (array $options): array {
    if (!osc_billing_credits_enabled() || osc_is_shopper()) {
        return $options;
    }
    $userId = (int) osc_logged_user_id();
    $held   = osc_user_credits() !== 0;
    if (!$held && ($userId <= 0 || (int) \Item::getInstance()->countByUserID($userId) === 0)) {
        return $options;
    }

    $entry  = array('group' => 'selling', 'icon' => 'card', 'audience' => 'seller');
    $wallet = array('name' => _m('Credits'), 'url' => osc_billing_wallet_url(), 'class' => 'opt_billing_wallet', 'order' => 30);
    // Buying is offered only where it leads somewhere; held credits or a free upgrade still need the wallet.
    if (osc_billing_can_buy()) {
        $options[] = $wallet + $entry;
        $options[] = array('name' => _m('Buy credits'), 'url' => osc_billing_buy_url(), 'class' => 'opt_billing_buy', 'order' => 31) + $entry;
    } elseif ($held || osc_account_upgrade_offers($userId) !== array()) {
        $options[] = $wallet + $entry;
    }

    return $options;
});

/** The cookie that hides the payment test-mode notice for one admin browser. */
const OSC_PAY_TEST_COOKIE = 'osc_pay_test_hidden';

/**
 * One notice naming every payment method still in test mode, on those methods' own settings
 * pages, unless the admin hid it for this set of methods. Plugins add themselves through the
 * PaymentTestModes event or the `admin_payment_test_modes` filter.
 *
 * @param array<string,mixed> $query  the request's page, action and id
 * @param string              $hidden the hide cookie's value
 *
 * @return string
 * @since 7.1.0
 */
function osc_admin_payment_test_notice(array $query, string $hidden = ''): string
{
    $page   = (string) ($query['page'] ?? '');
    $action = (string) ($query['action'] ?? '');
    $modes  = \mindstellar\boot\CoreServices::dispatcher()->dispatch(new \mindstellar\billing\event\PaymentTestModes())->all();
    if ($modes === array()) {
        return '';
    }

    $here = false;
    foreach ($modes as $url) {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $own);
        if ($own !== array() && $page === ($own['page'] ?? null) && $action === ($own['action'] ?? '')
            && (string) ($query['id'] ?? '') === (string) ($own['id'] ?? '')) {
            $here = true;
        }
    }
    $key = substr(hash('sha256', implode("\0", array_keys($modes))), 0, 16);
    if (!$here || hash_equals($key, $hidden)) {
        return '';
    }

    $names = array_keys($modes);
    $links = array();
    foreach ($modes as $name => $url) {
        if ($url !== '') {
            $links[] = '<a href="' . osc_esc_html($url) . '">' . osc_esc_html(sprintf(__('%s settings'), $name)) . '</a>';
        }
    }

    return '<div class="flashmessage flashmessage-warning osc-pay-test-notice" role="status"'
        . ' data-osc-hide-cookie="' . OSC_PAY_TEST_COOKIE . '" data-osc-hide-value="' . $key . '">'
        . '<a class="btn ico btn-mini ico-close" data-oc-close-label="' . osc_esc_html(__('Hide for 7 days')) . '">x</a>'
        . '<span class="osc-pay-test-text">' . osc_esc_html(sprintf(
            _n(
                '%s is in test mode: no real money is taken. Switch it to live mode before the site takes payments.',
                '%s are in test mode: no real money is taken. Switch them to live mode before the site takes payments.',
                count($names)
            ),
            implode(', ', $names)
        ))
        . ($links === array() ? '' : ' <span class="osc-pay-test-links">' . implode(' · ', $links) . '</span>')
        . '</span></div>';
}

/* file end: ./oc-includes/osclass/helpers/hBilling.php */
