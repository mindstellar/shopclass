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

use mindstellar\security\SignedPayload;
use mindstellar\security\SigningKey;

/**
 * The signed key that opens one guest order without a sign-in. It names the order and a short
 * hash of its e-mail and date, so it stops working when either changes or the order joins an account.
 */
final class OrderLink
{
    public const PURPOSE = 'order-link';

    /** Headers for every page and answer that holds a buyer's details or the key, so nothing keeps or passes it on. */
    public const PRIVATE_HEADERS = ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex'];

    /** How long a key lives, counted from the mail or answer that made it. */
    public const TTL = 180 * 86400;

    /** @var array<int,string> order id => the key this request placed the order with or opened it by */
    private static array $held = [];

    private function __construct()
    {
    }

    /**
     * Note that this request placed $order or opened it with $key, so the order's URLs on this
     * request carry that key. An empty $key makes a new one, for the request that placed the order.
     *
     * @return string the key now held
     */
    public static function grant(Order $order, string $key = ''): string
    {
        $key = $key !== '' ? $key : self::key($order);
        if ($key !== '') {
            self::$held[$order->getId()] = $key;
        }

        return $key;
    }

    /**
     * The key this request holds for $order: the one it was granted, else $requestKey when that
     * opens the order. '' when neither does. Read by the order URL helpers and DocumentPage::url().
     */
    public static function held(Order $order, string $requestKey = ''): string
    {
        if (isset(self::$held[$order->getId()]) && $order->isGuest()) {
            return self::$held[$order->getId()];
        }

        return self::opens($order, $requestKey) ? self::grant($order, $requestKey) : '';
    }

    /**
     * A new key for the order, or '' for an order that is not a guest order. Only mails and the
     * placing answer make one; pages pass on the key the visitor brought.
     */
    public static function key(Order $order, ?int $now = null): string
    {
        if (!$order->isGuest()) {
            return '';
        }

        return SignedPayload::pack(self::PURPOSE, ['o' => $order->getId(), 'h' => self::hash($order)], self::TTL, 0, $now);
    }

    /**
     * Whether $key opens $order: signed for this purpose, not expired, made for this order and its
     * e-mail and date, and the order is still a guest order.
     */
    public static function opens(Order $order, string $key, ?int $now = null): bool
    {
        if ($key === '' || !$order->isGuest()) {
            return false;
        }
        $data = SignedPayload::unpack(self::PURPOSE, $key, $now);

        return $data !== null
            && is_int($data['o'] ?? null) && $data['o'] === $order->getId()
            && is_string($data['h'] ?? null) && hash_equals(self::hash($order), $data['h']);
    }

    /**
     * A guest order's page with $key ('' for none). The theme's page and URL events count only
     * when the theme declares `guest-orders`, since an older theme's page asks a guest to sign in.
     *
     * @param bool $return true to run the return URL event a gateway's return uses
     */
    public static function page(Order $order, string $key, bool $return = false): string
    {
        $core = osc_core_url('billing_guest_order', ['id' => $order->getId()]);
        if (!osc_theme_supports('guest-orders')) {
            return self::withQuery($core, $key === '' ? '' : 'key=' . rawurlencode($key));
        }
        $url   = self::themePage($order->getId()) ?? $core;
        $event = $return
            ? new event\OrderReturnUrlResolving($order->getId(), $url)
            : new event\OrderUrlResolving($order->getId(), $url);
        \mindstellar\boot\CoreServices::dispatcher()->dispatch($event);

        return self::withQuery($event->url(), $key === '' ? '' : 'key=' . rawurlencode($key));
    }

    /**
     * The order's page for a mail to its buyer: a guest order's with a new key.
     */
    public static function mailPage(Order $order): string
    {
        return $order->isGuest() ? self::page($order, self::key($order)) : osc_billing_order_url($order->getId());
    }

    /**
     * The order page named in the active theme's shopclass.json, or null when it names none.
     */
    public static function themePage(int $orderId): ?string
    {
        $pattern = defined('THEMES_PATH')
            ? \mindstellar\market\PackageManifest::orderUrl(\mindstellar\market\PackageManifest::json(THEMES_PATH . osc_theme()), (bool) osc_rewrite_enabled())
            : '';
        if ($pattern === '') {
            return null;
        }
        $url = str_replace('{id}', (string) $orderId, $pattern);

        return preg_match('#^https?://#i', $url) === 1 ? $url : osc_base_url() . ltrim($url, '/');
    }

    /**
     * $url with $query added before any fragment; $url as it is for an empty $query.
     */
    public static function withQuery(string $url, string $query): string
    {
        if ($query === '') {
            return $url;
        }
        [$url, $tail] = array_pad(explode('#', $url, 2), 2, null);

        return $url . (str_contains($url, '?') ? '&' : '?') . $query . ($tail === null ? '' : '#' . $tail);
    }

    private static function hash(Order $order): string
    {
        return substr(hash_hmac('sha256', Buyer::normalise($order->buyerEmail()) . '|' . $order->getDate(), (string) SigningKey::get()), 0, 16);
    }
}
