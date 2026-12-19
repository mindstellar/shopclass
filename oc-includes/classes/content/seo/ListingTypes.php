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

namespace mindstellar\seo;

use mindstellar\boot\CoreServices;
use mindstellar\seo\event\ListingTypesCollecting;

/**
 * What a listing can be for search engines: the core types and the ones plugins add through
 * the `seo_listing_types` event. build() gives one schema.org node for a listing.
 */
final class ListingTypes
{
    private const ID_PATTERN = '/^[a-z][a-z0-9_]{1,39}$/';

    private static ?self $shared = null;

    /**
     * @param array<string,array{label:string,build:callable(ListingFacts):?array<string,mixed>,claims?:callable(ListingFacts):bool}> $extra plugin types
     */
    public function __construct(private array $extra = [])
    {
    }

    /**
     * The types for this request. The event runs once, and only after the plugins are loaded.
     */
    public static function forRequest(): self
    {
        if (self::$shared !== null) {
            return self::$shared;
        }
        $event = CoreServices::dispatcher()->dispatch(new ListingTypesCollecting());
        $types = new self($event->types());
        if (\Plugins::loaded()) {
            self::$shared = $types;
        }

        return $types;
    }

    /**
     * Drop the kept instance, for tests and for a plugin that turns on late.
     */
    public static function forget(): void
    {
        self::$shared = null;
    }

    /** Whether a plugin may add $id: well formed and not a core id. */
    public static function isFreeId(string $id): bool
    {
        return preg_match(self::ID_PATTERN, $id) === 1 && !isset(self::core()[$id]);
    }

    /**
     * @return array<string,string> id => label, core first then plugins
     */
    public function options(): array
    {
        $options = array_map(static fn (array $type): string => $type[0], self::core());
        foreach ($this->extra as $id => $type) {
            $options[$id] = $type['label'];
        }

        return $options;
    }

    public function has(string $id): bool
    {
        return isset(self::core()[$id]) || isset($this->extra[$id]);
    }

    /** Whether any plugin type can claim a listing. */
    public function hasClaims(): bool
    {
        foreach ($this->extra as $type) {
            if (isset($type['claims'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The first plugin type, in the order added, whose claim says it owns the listing; null when none.
     * A claim that throws or does not return true or false is ignored.
     */
    public function claimedBy(ListingFacts $f): ?string
    {
        foreach ($this->extra as $id => $type) {
            if (!isset($type['claims'])) {
                continue;
            }
            try {
                if (($type['claims'])($f) === true) {
                    return (string) $id;
                }
            } catch (\Throwable $e) {
                error_log('The listing type "' . $id . '" claim failed: ' . $e->getMessage());
            }
        }

        return null;
    }

    /**
     * The listing's node, or null when the type prints nothing for it or is unknown.
     *
     * @return array<string,mixed>|null
     */
    public function build(string $id, ListingFacts $f): ?array
    {
        if (!isset($this->extra[$id])) {
            $build = self::core()[$id][1] ?? null;

            return $build === null ? null : $build($f);
        }
        try {
            $node = ($this->extra[$id]['build'])($f);
        } catch (\Throwable $e) {
            error_log('The listing type "' . $id . '" failed: ' . $e->getMessage());

            return null;
        }
        if (!is_array($node) || $node === []) {
            return null;
        }
        unset($node['@context']);

        return $node;
    }

    /**
     * The core types in list order: id => label and node builder (null prints nothing).
     *
     * @return array<string,array{0:string,1:?\Closure(ListingFacts):?array<string,mixed>}>
     */
    private static function core(): array
    {
        return [
            'product'                  => [__('Shop product'), self::product(...)],
            'local_business'           => [__('Business or club'), static fn (ListingFacts $f): array => self::place($f, 'LocalBusiness')],
            'sports_activity_location' => [__('Sports place'), static fn (ListingFacts $f): array => self::place($f, 'SportsActivityLocation')],
            'place'                    => [__('Place'), static fn (ListingFacts $f): array => self::place($f, 'Place')],
            'event'                    => [__('Event'), self::event(...)],
            'organization'             => [__('Organisation'), self::organization(...)],
            'none'                     => [__('Nothing'), null],
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private static function common(ListingFacts $f, string $type): array
    {
        return self::clean([
            '@type'       => $type,
            'name'        => $f->title,
            'description' => $f->description,
            'url'         => $f->url,
            'image'       => array_slice($f->photos, 0, 6),
        ]);
    }

    /**
     * @return array<string,mixed>|null
     */
    private static function product(ListingFacts $f): ?array
    {
        $offers = self::offers($f);
        $rating = $f->rating !== null && $f->rating['count'] >= 1
            ? [
                '@type'       => 'AggregateRating',
                'ratingValue' => round($f->rating['value'], 2),
                'ratingCount' => $f->rating['count'],
                'bestRating'  => 5,
                'worstRating' => 1,
            ]
            : null;
        if ($offers === null && $rating === null) {
            return null;
        }
        $sku = $f->variants !== null && $f->variants['count'] === 1 ? ($f->variants['sku'] ?? null) : null;

        return self::clean([
            ...self::common($f, 'Product'),
            'category'        => $f->categoryName,
            'sku'             => $sku,
            'offers'          => $offers,
            'aggregateRating' => $rating,
        ]);
    }

    /**
     * @return array<string,mixed>|null
     */
    private static function offers(ListingFacts $f): ?array
    {
        $low = $high = null;
        $count = 1;
        if ($f->variants !== null && $f->variants['lowMinor'] !== null) {
            $low   = $f->variants['lowMinor'];
            $high  = $f->variants['highMinor'] ?? $low;
            $count = max(1, $f->variants['count']);
        } elseif ($f->priceMinor !== null) {
            $low = $high = $f->priceMinor;
        }
        if ($low === null || $f->currency === '') {
            return null;
        }
        $soldOut      = $f->status === 'expired' || ($f->variants !== null && !$f->variants['inStock']);
        $availability = $soldOut ? 'https://schema.org/OutOfStock' : 'https://schema.org/InStock';
        if ($high !== $low && $count > 1) {
            return [
                '@type'         => 'AggregateOffer',
                'lowPrice'      => self::price($low, $f->decimals),
                'highPrice'     => self::price((int) $high, $f->decimals),
                'priceCurrency' => $f->currency,
                'offerCount'    => $count,
                'availability'  => $availability,
                'url'           => $f->url,
            ];
        }

        return self::clean([
            '@type'         => 'Offer',
            'url'           => $f->url,
            'price'         => self::price($low, $f->decimals),
            'priceCurrency' => $f->currency,
            'availability'  => $availability,
            'seller'        => $f->sellerName === '' ? null : [
                '@type' => $f->sellerIsCompany ? 'Organization' : 'Person',
                'name'  => $f->sellerName,
            ],
        ]);
    }

    private static function price(int $minor, int $decimals): string
    {
        $decimals = max(0, min(6, $decimals));

        return number_format($minor / (10 ** $decimals), $decimals, '.', '');
    }

    /**
     * @return array<string,mixed>
     */
    private static function organization(ListingFacts $f): array
    {
        return self::clean([
            ...self::common($f, 'Organization'),
            'logo'      => $f->photos[0] ?? null,
            'address'   => self::address($f),
            'telephone' => $f->telephone,
        ]);
    }

    /**
     * @return array<string,mixed>
     */
    private static function place(ListingFacts $f, string $type): array
    {
        return self::clean([
            ...self::common($f, $type),
            'address'   => self::address($f),
            'geo'       => self::geo($f),
            'telephone' => $f->telephone,
        ]);
    }

    /**
     * @return array<string,mixed>|null
     */
    private static function event(ListingFacts $f): ?array
    {
        $when = null;
        foreach ($f->dates as $date) {
            if ($date['from'] !== null) {
                $when = $date;
                break;
            }
        }
        if ($when === null) {
            return null;
        }
        $address  = self::address($f);
        $location = $f->city === '' && $address === null
            ? null
            : self::clean(['@type' => 'Place', 'name' => $f->city, 'address' => $address]);

        return self::clean([
            ...self::common($f, 'Event'),
            'startDate'            => gmdate('Y-m-d', (int) $when['from']),
            'endDate'              => $when['type'] === 'DATEINTERVAL' && $when['to'] !== null ? gmdate('Y-m-d', $when['to']) : null,
            'eventAttendanceMode'  => 'https://schema.org/OfflineEventAttendanceMode',
            'location'             => $location,
            'offers'               => self::offers($f),
        ]);
    }

    /**
     * @return array<string,mixed>|null
     */
    private static function address(ListingFacts $f): ?array
    {
        $address = self::clean([
            '@type'           => 'PostalAddress',
            'streetAddress'   => $f->street,
            'addressLocality' => $f->city,
            'addressRegion'   => $f->region,
            'postalCode'      => $f->zip,
            'addressCountry'  => $f->country,
        ]);

        return count($address) > 1 ? $address : null;
    }

    /**
     * @return array<string,mixed>|null
     */
    private static function geo(ListingFacts $f): ?array
    {
        if ($f->lat === null || $f->lng === null) {
            return null;
        }

        return ['@type' => 'GeoCoordinates', 'latitude' => $f->lat, 'longitude' => $f->lng];
    }

    /**
     * Drop null, empty strings and empty lists.
     *
     * @param array<string,mixed> $node
     *
     * @return array<string,mixed>
     */
    private static function clean(array $node): array
    {
        return array_filter($node, static fn ($v): bool => $v !== null && $v !== '' && $v !== []);
    }
}
