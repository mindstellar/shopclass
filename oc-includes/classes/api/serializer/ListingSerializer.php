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

namespace mindstellar\api\serializer;

use mindstellar\api\read\ListingRelations;
use mindstellar\api\read\ListingText;
use mindstellar\fields\FieldQuery;
use mindstellar\listing\ListingOffReasons;
use mindstellar\listing\ListingPolicy;
use mindstellar\listing\ListingStatus;
use mindstellar\listing\PhotoSizes;
use mindstellar\listing\VariantStore;
use mindstellar\utility\Clock;
use mindstellar\utility\SystemClock;

/**
 * A listing in the caller's view, ending with the `api_listing` filter. The public view shows
 * what the theme shows: the e-mail only when the seller shows it, the phone unless the site
 * hides it, never the IP or the edit secret.
 */
final class ListingSerializer
{
    /** The most units left that a variant still reports as `low_stock`. */
    private const LOW_STOCK = 5;

    public const PUBLIC_MEMBERS = [
        'id', 'url', 'status', 'title', 'description', 'snippet', 'locale', 'category', 'price', 'location', 'contact', 'seller',
        'photos', 'custom_fields', 'translations', 'product', 'rating', 'premium', 'views', 'published_at', 'updated_at', 'expires_at',
    ];

    /** Sent to the owner and admins. */
    public const OWNER_MEMBERS = ['show_email', 'off_reasons'];

    /** Sent to admins only. */
    public const ADMIN_MEMBERS = ['approved', 'blocked', 'spam', 'ip', 'stats'];

    public const MEMBERS = [...self::PUBLIC_MEMBERS, ...self::OWNER_MEMBERS, ...self::ADMIN_MEMBERS, 'ext'];

    /** The members `?include=` switches on. */
    public const INCLUDES = ['custom_fields', 'translations', 'rating'];

    public function __construct(
        private Links $links,
        private Extensions $extensions,
        private CustomFieldSerializer $fields,
        private bool $hidePhone = false,
        private bool $originals = false,
        private bool $contactNeedsSignIn = false,
        private ?Clock $clock = null
    ) {
        $this->clock ??= new SystemClock();
    }

    /**
     * A page of listings. `api_listings_prefetch` runs once, with every id, before the rows
     * are shaped, so a plugin loads its data for the page in one query.
     *
     * @param array<int,array<string,mixed>> $items extended listing rows
     *
     * @return array<int,array<string,mixed>>
     */
    public function many(array $items, ListingRelations $relations, ViewContext $context): array
    {
        if ($items === []) {
            return [];
        }
        $ids = array_map(static fn (array $item): int => Format::int($item['pk_i_id'] ?? 0), $items);
        osc_run_hook('api_listings_prefetch', $ids, $context);
        $now = $this->clock->now();

        return array_map(fn (array $item): array => $this->one($item, $relations, $context, $now), array_values($items));
    }

    /**
     * @param array<string,mixed> $item an extended listing row (ListingRows::extend())
     * @param int|null            $now  the time status is judged at; now when null
     *
     * @return array<string,mixed>
     */
    public function one(array $item, ListingRelations $relations, ViewContext $context, ?int $now = null): array
    {
        $id      = Format::int($item['pk_i_id'] ?? 0);
        $context = $context->withView($context->viewFor(Format::id($item['fk_i_user_id'] ?? null), ViewContext::LISTINGS_SCOPE));
        $view    = $context->view();
        $locale  = $context->locale();
        [$textLocale, $title, $description] = self::text($item, $locale);

        // Members the fieldset leaves out are not built, so their lookups and formatting are skipped.
        $build = [
            'url'          => fn () => $this->links->listing($item),
            'status'       => fn () => ListingStatus::of($item, $now ?? $this->clock->now()),
            'title'        => static fn () => Format::plain($title),
            'description'  => static fn () => $description,
            'snippet'      => isset($item['s_snippet']) ? static fn () => (string) $item['s_snippet'] : null,
            'locale'       => static fn () => $textLocale,
            'category'     => fn () => $this->category($item, $relations, $locale),
            'price'        => fn () => $this->price($item, $relations),
            'location'     => static fn () => self::location($item),
            'contact'      => fn () => $this->contact($item, $context, $now ?? $this->clock->now()),
            'seller'       => fn () => $this->seller($item, $relations),
            'photos'       => fn () => $this->photos($relations->photos($id)),
            'custom_fields' => $context->includes('custom_fields') ? fn () => $this->customFields($relations->fields($id), $view, $locale) : null,
            'translations' => $context->includes('translations') ? static fn () => self::translations($item) : null,
            'product'      => fn () => $this->product($relations->variants($id), $relations->photos($id), $view !== ViewContext::PUBLIC, $item['i_price'] ?? null),
            'rating'       => $context->includes('rating') ? fn () => self::rating($relations, $id) : null,
            'premium'      => static fn () => Format::bool($item['b_premium'] ?? 0),
            'views'        => static fn () => Format::int($item['i_num_views'] ?? 0),
            'published_at' => static fn () => Format::time($item['dt_pub_date'] ?? null),
            'updated_at'   => static fn () => Format::time($item['dt_mod_date'] ?? null),
            'expires_at'   => static fn () => Format::time($item['dt_expiration'] ?? null),
            'show_email'   => $view !== ViewContext::PUBLIC ? static fn () => Format::bool($item['b_show_email'] ?? 0) : null,
            'off_reasons'  => $view !== ViewContext::PUBLIC ? static fn () => self::offReasons($relations->offReasons($id), $view === ViewContext::ADMIN) : null,
            'approved'     => $view === ViewContext::ADMIN ? static fn () => Format::bool($item['b_active'] ?? 0) : null,
            'blocked'      => $view === ViewContext::ADMIN ? static fn () => !Format::bool($item['b_enabled'] ?? 0) : null,
            'spam'         => $view === ViewContext::ADMIN ? static fn () => Format::bool($item['b_spam'] ?? 0) : null,
            'ip'           => $view === ViewContext::ADMIN ? static fn () => Format::text($item['s_ip'] ?? null) : null,
            'stats'        => $view === ViewContext::ADMIN ? static fn () => self::stats($item) : null,
        ];
        $data = ['id' => $id];
        foreach ($build as $member => $make) {
            if ($make !== null && $context->wants($member)) {
                $value = $make();
                // A listing nobody can buy has no `product`.
                if ($member !== 'product' || $value !== null) {
                    $data[$member] = $value;
                }
            }
        }
        $filtered = osc_apply_filter('api_listing', $data, $context);

        return $this->extensions->finish('api_listing', 'listing', self::MEMBERS, $data, $filtered, [$context], $context);
    }

    /**
     * The members a page needs looked up: sellers, photos, custom field values, variants.
     * Variant photos come from the listing's photos, so `product` loads those too.
     *
     * @return array{seller:bool,photos:bool,fields:bool,product:bool,rating:bool,off_reasons:bool}
     */
    public static function lookups(ViewContext $context): array
    {
        return [
            'seller' => $context->wants('seller'),
            'photos' => $context->wants('photos') || $context->wants('product'),
            'fields' => $context->includes('custom_fields') && $context->wants('custom_fields'),
            'product' => $context->wants('product'),
            'rating' => $context->includes('rating') && $context->wants('rating'),
            // A live listing costs no query.
            'off_reasons' => $context->wants('off_reasons'),
        ];
    }

    /**
     * Why the listing is not live, in the documented values. The owner reads `admin` for any block
     * and no `spam`, so the keyword filter cannot be probed.
     *
     * @param string[] $reasons as ListingOffReasons gives them
     *
     * @return string[]
     */
    private static function offReasons(array $reasons, bool $admin): array
    {
        $reasons = array_values(array_intersect($reasons, ListingOffReasons::ALL));
        if ($admin) {
            return $reasons;
        }
        $reasons = array_map(static fn (string $reason): string => in_array($reason, ListingOffReasons::BLOCKS, true) ? ListingOffReasons::ADMIN : $reason, $reasons);

        return array_values(array_unique(array_diff($reasons, [ListingOffReasons::SPAM])));
    }

    /**
     * The listing's approved ratings: how many, their average to one decimal, and on a single
     * listing how many gave each star.
     *
     * @return array<string,mixed>
     */
    private static function rating(ListingRelations $relations, int $id): array
    {
        $rating = $relations->rating($id);
        $stars  = $relations->stars($id);
        $out    = ['average' => $rating['average'], 'count' => $rating['count']];
        if ($stars !== null) {
            $out['distribution'] = array_combine(array_map('strval', array_keys($stars)), array_values($stars));
        }

        return $out;
    }

    /**
     * What makes the listing buyable, or null when it has no variant. The stock count is for the
     * owner and admins; everyone sees whether a variant is in stock and, from 1 to 5 left, the count as `low_stock`.
     *
     * @param array<int,array<string,mixed>> $rows         t_item_variant rows
     * @param array<int,array<string,mixed>> $photos       the listing's photo rows, which a variant's photo is one of
     * @param mixed                          $listingPrice the listing's own price, which a variant with none sells at
     *
     * @return array{buyable:bool,options:array<int,array{name:string,values:array<int,string>}>,variants:array<int,array<string,mixed>>}|null
     */
    private function product(array $rows, array $photos, bool $withStock, mixed $listingPrice = null): ?array
    {
        if ($rows === []) {
            return null;
        }
        $photoById = [];
        foreach ($photos as $photo) {
            $photoById[Format::int($photo['pk_i_id'] ?? 0)] = $photo;
        }
        $variants = [];
        foreach ($rows as $row) {
            $options  = is_string($row['s_options'] ?? null) ? json_decode($row['s_options'], true) : null;
            $stock    = is_numeric($row['i_stock'] ?? null) ? (int) $row['i_stock'] : null;
            $sells    = $row['i_price'] ?? $listingPrice;
            $was      = $row['i_compare_price'] ?? null;
            $photoId  = is_numeric($row['fk_i_resource_id'] ?? null) ? (int) $row['fk_i_resource_id'] : null;
            $variant  = [
                'id'             => Format::int($row['pk_i_id'] ?? 0),
                'sku'            => Format::text($row['s_sku'] ?? null),
                'options'        => is_array($options) && $options !== [] ? $options : null,
                'price'          => Format::amount($row['i_price'] ?? null),
                'compare_at'     => Format::amount($was),
                'on_sale'        => is_numeric($was) && is_numeric($sells) && (int) $was > (int) $sells,
                'in_stock'       => $stock === null || $stock > 0,
                'low_stock'      => $stock !== null && $stock >= 1 && $stock <= self::LOW_STOCK ? $stock : null,
                'weight'         => is_numeric($row['i_weight'] ?? null) ? (int) $row['i_weight'] : null,
                'shipping_class' => Format::text($row['s_shipping_class'] ?? null),
                'photo_id'       => $photoId,
                'photo'          => $photoId !== null && isset($photoById[$photoId]) ? $this->photos([$photoById[$photoId]])[0] : null,
                'position'       => Format::int($row['i_position'] ?? 0),
            ];
            if ($withStock) {
                $variant['stock'] = $stock;
            }
            $variants[] = $variant;
        }

        return ['buyable' => true, 'options' => VariantStore::optionsOf($rows), 'variants' => $variants];
    }

    /**
     * The locale the text is in, the title and the description; the row's own title and
     * description when no language has a title.
     *
     * @param array<string,mixed> $item
     *
     * @return array{0:?string,1:string,2:string}
     */
    private static function text(array $item, string $locale): array
    {
        $text = ListingText::pick(is_array($item['locale'] ?? null) ? $item['locale'] : [], $locale);

        return $text[0] !== null ? $text : [null, (string) ($item['s_title'] ?? ''), (string) ($item['s_description'] ?? '')];
    }

    /**
     * @param array<string,mixed> $item
     *
     * @return array<string,mixed>
     */
    private function category(array $item, ListingRelations $relations, string $locale): array
    {
        $id       = Format::int($item['fk_i_category_id'] ?? 0);
        $catalog  = $relations->categories();
        $category = $catalog->find($id);
        if ($category === null) {
            return ['id' => $id, 'slug' => null, 'name' => Format::text($item['s_category_name'] ?? null), 'path' => []];
        }

        return CategorySerializer::reference($category, $locale) + [
            'path' => array_map(static fn (array $c): array => CategorySerializer::reference($c, $locale), $catalog->ancestors($id)),
        ];
    }

    /**
     * @param array<string,mixed> $item
     *
     * @return array{amount:string,currency:?string,formatted:string}|null
     */
    private function price(array $item, ListingRelations $relations): ?array
    {
        $category = $relations->categories()->find(Format::int($item['fk_i_category_id'] ?? 0));
        if (!is_numeric($item['i_price'] ?? null) || ($category !== null && !Format::bool($category['b_price_enabled'] ?? 1))) {
            return null;
        }
        $code     = Format::text($item['fk_c_currency_code'] ?? null);
        $currency = $code === null ? null : $relations->currency($code);
        $symbol   = Format::text($currency['s_description'] ?? null) ?? (string) $code;

        return [
            'amount'    => (string) Format::amount($item['i_price']),
            'currency'  => $code === null ? null : strtoupper($code),
            'formatted' => $this->links->price((int) $item['i_price'], $symbol, $code),
        ];
    }

    /**
     * @param array<string,mixed> $item
     *
     * @return array<string,mixed>
     */
    private static function location(array $item): array
    {
        return [
            'country'   => Format::place($item['fk_c_country_code'] ?? null, $item['s_country'] ?? null, 'code'),
            'region'    => Format::place($item['fk_i_region_id'] ?? null, $item['s_region'] ?? null, 'id'),
            'city'      => Format::place($item['fk_i_city_id'] ?? null, $item['s_city'] ?? null, 'id'),
            'city_area' => Format::place($item['fk_i_city_area_id'] ?? null, $item['s_city_area'] ?? null, 'id'),
            'address'   => Format::text($item['s_address'] ?? null),
            'zip'       => Format::text($item['s_zip'] ?? null),
            'lat'       => Format::float($item['d_coord_lat'] ?? null),
            'lng'       => Format::float($item['d_coord_long'] ?? null),
            'distance_km' => is_numeric($item['distance'] ?? null) ? (int) round((float) $item['distance']) : null,
        ];
    }

    /**
     * The public view hides the e-mail and phone as the listing page does: on an expired
     * listing, and from guests when only signed-in users may contact sellers.
     *
     * @param array<string,mixed> $item
     *
     * @return array{name:?string,email:?string,phone:?string}
     */
    private function contact(array $item, ViewContext $context, int $now): array
    {
        $public = $context->view() === ViewContext::PUBLIC;
        $user   = $context->viewerIsUser();
        $open   = !$public || ListingPolicy::contactIsOpen($item, $this->contactNeedsSignIn, $user, $now);
        $phone  = !$public || ListingPolicy::phoneIsPublic($item, $this->hidePhone, $this->contactNeedsSignIn, $user, $now);

        return [
            'name'  => Format::text($item['s_contact_name'] ?? null),
            'email' => !$open || ($public && !Format::bool($item['b_show_email'] ?? 0)) ? null : Format::text($item['s_contact_email'] ?? null),
            'phone' => $phone ? Format::text($item['s_contact_phone'] ?? null) : null,
        ];
    }

    /**
     * Report counters, for the admin view.
     *
     * @param array<string,mixed> $item
     *
     * @return array<string,int>
     */
    private static function stats(array $item): array
    {
        return [
            'spam'           => Format::int($item['i_num_spam'] ?? 0),
            'bad_classified' => Format::int($item['i_num_bad_classified'] ?? 0),
            'repeated'       => Format::int($item['i_num_repeated'] ?? 0),
            'offensive'      => Format::int($item['i_num_offensive'] ?? 0),
            'expired'        => Format::int($item['i_num_expired'] ?? 0),
            'premium_views'  => Format::int($item['i_num_premium_views'] ?? 0),
        ];
    }

    /**
     * The listing's custom field values; a field hidden from visitors goes only to the owner and admins.
     *
     * @param array<int,array<string,mixed>> $rows value rows joined to their field
     *
     * @return array<int,array<string,mixed>>
     */
    private function customFields(array $rows, string $view, string $locale): array
    {
        return $this->fields->values($view === ViewContext::PUBLIC ? FieldQuery::visibleToPublic($rows) : $rows, $locale);
    }

    /**
     * @param array<string,mixed> $item
     *
     * @return array<string,mixed>|null
     */
    private function seller(array $item, ListingRelations $relations): ?array
    {
        $userId = Format::id($item['fk_i_user_id'] ?? null);
        $user   = $userId === null ? null : $relations->user($userId);
        if ($user === null) {
            return null;
        }
        $username = (string) ($user['s_username'] ?? '');

        return [
            'id'       => $userId,
            'name'     => Format::plain($user['s_name'] ?? ''),
            'username' => Format::text($username),
            'url'      => $this->links->user($userId, $username),
        ];
    }

    /**
     * @param array<int,array<string,mixed>> $resources
     *
     * @return array<int,array<string,mixed>>
     */
    public function photos(array $resources): array
    {
        $out = [];
        foreach ($resources as $resource) {
            $out[] = [
                'id'        => Format::int($resource['pk_i_id'] ?? 0),
                'thumbnail' => $this->links->photo($resource, 'thumbnail'),
                'preview'   => $this->links->photo($resource, 'preview'),
                'normal'    => $this->links->photo($resource, ''),
                'original'  => $this->originals ? $this->links->photo($resource, 'original') : null,
                'sizes'     => $this->sizes($resource),
            ];
        }

        return $out;
    }

    /**
     * Every file of a photo with its real width, smallest first.
     *
     * @param array<string,mixed> $resource
     *
     * @return list<array{name:string,url:string,width:int,height:int}>
     */
    private function sizes(array $resource): array
    {
        $sizes = PhotoSizes::candidates($resource, fn (array $row, string $variant): string => $this->links->photo($row, $variant));

        return $this->originals ? $sizes : array_values(array_filter($sizes, static fn (array $size): bool => $size['name'] !== 'original'));
    }

    /**
     * @param array<string,mixed> $item
     *
     * @return array<string,array{title:string,description:string}>|null
     */
    private static function translations(array $item): ?array
    {
        $out = [];
        foreach ((array) ($item['locale'] ?? []) as $code => $text) {
            if (is_array($text) && (($text['s_title'] ?? '') !== '' || ($text['s_description'] ?? '') !== '')) {
                $out[(string) $code] = ['title' => Format::plain($text['s_title'] ?? ''), 'description' => (string) ($text['s_description'] ?? '')];
            }
        }

        return $out === [] ? null : $out;
    }
}
