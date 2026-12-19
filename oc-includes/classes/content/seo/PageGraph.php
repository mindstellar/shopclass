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

use mindstellar\category\CategoryTree;
use mindstellar\comment\CommentQuery;
use mindstellar\listing\ListingPolicy;
use mindstellar\listing\ListingStatus;
use mindstellar\listing\VariantStore;
use mindstellar\utility\Sanitize;

/**
 * The share tags and the JSON-LD script of the page being drawn, built once from what the
 * controller already exported. Read by osc_head() for the `social` and `jsonld` parts.
 *
 * @phpstan-import-type Site from StructuredData
 * @phpstan-import-type Crumb from StructuredData
 */
final class PageGraph
{
    /** Stored '0' when the owner switched the share tags off. */
    public const SOCIAL_PREFERENCE = 'seo_social_tags';

    /** Stored '0' when the owner switched the JSON-LD off. */
    public const JSONLD_PREFERENCE = 'seo_jsonld';

    /** Stored '1' when the owner lets the street, map point and phone into the JSON-LD. */
    public const CONTACT_PREFERENCE = 'listing_type_contact';

    /**
     * Whether core prints the `social` or `jsonld` part: the theme declared `head` support without
     * declining it, and the owner has not switched it off. A theme that declared nothing keeps its own tags.
     */
    public static function prints(string $part): bool
    {
        $head = osc_theme_supports('head');
        if ($head === false || (is_array($head) && ($head[$part] ?? null) === false)) {
            return false;
        }

        return (string) osc_get_preference($part === 'social' ? self::SOCIAL_PREFERENCE : self::JSONLD_PREFERENCE) !== '0';
    }

    /** Whether this page's JSON-LD carries the breadcrumb trail, so the markup need not. */
    public static function breadcrumbsInJsonLd(): bool
    {
        return self::prints('jsonld') && count(self::trail()) > 1;
    }

    /**
     * @return array{social:string,jsonld:string}
     */
    public static function render(bool $social, bool $jsonld): array
    {
        $out = ['social' => '', 'jsonld' => ''];
        if (!$social && !$jsonld) {
            return $out;
        }
        $page = self::page($jsonld);
        if ($page === null) {
            return $out;
        }
        if ($social) {
            $out['social'] = self::tags($page);
        }
        if ($jsonld && $page['graph']) {
            $data          = new StructuredData();
            $out['jsonld'] = $data->script($data->graph($page['node'], self::trail(), $page['site']));
        }

        return $out;
    }

    /**
     * What the page is: its title, image, type and graph nodes. Null when it has no share tags.
     *
     * @return array{title:string,image:string,ogType:string,graph:bool,node:?array<string,mixed>,site:?Site}|null
     */
    private static function page(bool $jsonld): ?array
    {
        $theme = self::themeImage();
        $page  = ['title' => '', 'image' => $theme, 'ogType' => 'website', 'graph' => false, 'node' => null, 'site' => null];
        if (osc_is_home_page()) {
            $page['title'] = self::plain((string) osc_page_title());
            $page['graph'] = true;
            $page['site']  = $jsonld ? self::site($theme) : null;
        } elseif (self::isListingPage()) {
            return self::listing($page, $jsonld);
        } elseif (osc_is_static_page()) {
            $page['title']  = self::plain((string) osc_static_page_title());
            $page['ogType'] = 'article';
            $page['graph']  = true;
        } elseif (osc_is_search_page()) {
            $page['title'] = self::searchTitle();
            $page['graph'] = self::searchCategory() !== null;
        } else {
            $page['title'] = self::plain((string) meta_title());
        }
        if ($page['title'] === '') {
            $page['title'] = self::plain((string) osc_page_title());
        }

        return $page;
    }

    /**
     * @param array{title:string,image:string,ogType:string,graph:bool,node:?array<string,mixed>,site:?Site} $page
     *
     * @return array{title:string,image:string,ogType:string,graph:bool,node:?array<string,mixed>,site:?Site}|null
     */
    private static function listing(array $page, bool $jsonld): ?array
    {
        $item   = osc_item();
        $status = is_array($item) ? self::publicListingStatus($item) : null;
        if ($status === null) {
            return null;
        }
        $title      = self::plain((string) osc_item_title());
        $photos     = self::photos();
        $categoryId = (int) osc_item_category_id();
        $types      = ListingTypes::forRequest();
        $facts      = null;
        $claimed    = null;
        // A plugin that owns the listing decides its type, unless the owner switched the JSON-LD off.
        if ($types->hasClaims() && (string) osc_get_preference(self::JSONLD_PREFERENCE) !== '0') {
            $facts   = self::facts($item, $status, $title, $photos, '');
            $claimed = $types->claimedBy($facts);
        }
        $typeId = $claimed ?? ListingTypeMap::load()->typeFor($categoryId, self::tree($categoryId), $types->options());

        $page['title']  = $title;
        $page['image']  = $photos[0] ?? $page['image'];
        $page['ogType'] = $typeId === 'product' ? 'product' : 'website';
        $page['graph']  = true;
        if ($jsonld && $typeId !== ListingTypeMap::NONE) {
            $facts = $facts !== null && !in_array($typeId, ['product', 'event'], true)
                ? $facts
                : self::facts($item, $status, $title, $photos, $typeId);
            $page['node'] = $types->build($typeId, $facts);
        }

        return $page;
    }

    private static function isListingPage(): bool
    {
        return osc_is_ad_page() && \Params::getParamString('action') === '';
    }

    /** @param array<string,mixed> $item */
    private static function publicListingStatus(array $item): ?string
    {
        $status = ListingStatus::of($item);

        return $status === ListingStatus::ACTIVE || $status === ListingStatus::EXPIRED ? $status : null;
    }

    /** The single category a search page is for, or null. */
    private static function searchCategory(): ?int
    {
        if (!osc_is_search_category_page()) {
            return null;
        }
        $ids = osc_search_category_id();

        return count($ids) === 1 ? (int) $ids[0] : null;
    }

    /**
     * The breadcrumb trail the page's JSON-LD carries: on an active or expired listing, a static page and a
     * one-category search; empty elsewhere. Steps without a name or address are left out.
     *
     * @return list<Crumb>
     */
    private static function trail(): array
    {
        $trail = [];
        if (osc_is_home_page()) {
            return [];
        } elseif (self::isListingPage()) {
            $item = osc_item();
            if (is_array($item) && self::publicListingStatus($item) !== null) {
                $trail = array_merge(
                    self::categoryTrail((int) osc_item_category_id(), ''),
                    [['label' => self::plain((string) osc_item_title()), 'url' => (string) osc_get_canonical()]]
                );
            }
        } elseif (osc_is_static_page()) {
            $trail = [self::homeCrumb(), ['label' => self::plain((string) osc_static_page_title()), 'url' => (string) osc_get_canonical()]];
        } elseif (osc_is_search_page()) {
            $category = self::searchCategory();
            $trail    = $category === null ? [] : self::categoryTrail($category, (string) osc_get_canonical());
        }

        return array_values(array_filter($trail, static fn (array $crumb): bool => $crumb['label'] !== '' && $crumb['url'] !== ''));
    }

    /**
     * @param array<string,mixed> $item
     * @param list<string>        $photos
     */
    private static function facts(array $item, string $status, string $title, array $photos, string $typeId): ListingFacts
    {
        $id         = (int) osc_item_id();
        $categoryId = (int) osc_item_category_id();
        $currency   = strtoupper((string) osc_item_currency());
        $decimals   = \mindstellar\currency\Money::decimals($currency === '' ? null : $currency);
        $shows      = osc_price_enabled_at_items() && osc_item_category_price_enabled($categoryId);
        $price      = $shows ? self::minor(osc_item_field('i_price'), $decimals) : null;

        $variants = null;
        $rating   = null;
        if (($typeId === 'product' || $typeId === 'event') && $shows && osc_is_shop_mode()) {
            $variants = self::variants($id, $price, $decimals);
        }
        if ($typeId === 'product' && osc_comment_ratings_enabled()) {
            $summary = CommentQuery::summaryOf((new CommentQuery())->ratingCounts($id));
            $rating  = $summary['average'] === null ? null : ['value' => (float) $summary['average'], 'count' => $summary['count']];
        }
        // The street, map point and phone go in only when the owner allows it.
        $contact = (string) osc_get_preference(self::CONTACT_PREFERENCE) === '1';
        $point   = $contact ? self::point() : null;

        return new ListingFacts(
            id: $id,
            categoryId: $categoryId,
            title: $title,
            description: self::plain((string) meta_description()),
            url: (string) osc_get_canonical(),
            photos: $photos,
            priceMinor: $price,
            currency: $currency,
            decimals: $decimals,
            categoryName: self::plain((string) osc_item_category()),
            sellerName: self::plain((string) osc_item_contact_name()),
            street: $contact ? self::plain((string) osc_item_address()) : '',
            city: self::plain((string) osc_item_city()),
            region: self::plain((string) osc_item_region()),
            zip: self::plain((string) osc_item_zip()),
            country: strtoupper((string) osc_item_country_code()),
            lat: $point[0] ?? null,
            lng: $point[1] ?? null,
            telephone: $contact ? self::phone($item) : '',
            published: (string) osc_item_pub_date(),
            expires: (string) osc_item_dt_expiration(),
            status: $status,
            variants: $variants,
            rating: $rating,
            dates: $typeId === 'event' ? self::dates($id) : [],
            sellerIsCompany: !empty($item['fk_i_user_id']) && (int) $item['fk_i_user_id'] === osc_user_id() && osc_user_is_company()
        );
    }

    /**
     * The listing's own map point, or null when it has none.
     *
     * @return ?array{0:float,1:float}
     */
    private static function point(): ?array
    {
        $lat = osc_item_field('d_coord_lat');
        $lng = osc_item_field('d_coord_long');
        if (!is_numeric($lat) || !is_numeric($lng) || ((float) $lat === 0.0 && (float) $lng === 0.0)) {
            return null;
        }

        return [(float) $lat, (float) $lng];
    }

    /**
     * The contact phone when a guest may see it, else ''.
     *
     * @param array<string,mixed> $item
     */
    private static function phone(array $item): string
    {
        $public = ListingPolicy::phoneIsPublic(
            $item,
            (string) osc_get_preference('api_hide_phone') === '1',
            (string) osc_reg_user_can_contact() === '1',
            false
        );

        return $public ? trim((string) osc_item_contact_phone()) : '';
    }

    /**
     * @return ?array{count:int,lowMinor:?int,highMinor:?int,sku:?string,inStock:bool}
     */
    private static function variants(int $id, ?int $listingPrice, int $decimals): ?array
    {
        $rows = VariantStore::ofItem($id);
        if ($rows === []) {
            return null;
        }
        $prices  = [];
        $inStock = false;
        foreach ($rows as $row) {
            $minor = is_numeric($row['i_price'] ?? null) ? self::minor($row['i_price'], $decimals) : $listingPrice;
            if ($minor !== null) {
                $prices[] = $minor;
            }
            $inStock = $inStock || !is_numeric($row['i_stock'] ?? null) || (int) $row['i_stock'] > 0;
        }
        $sku = count($rows) === 1 && trim((string) ($rows[0]['s_sku'] ?? '')) !== '' ? trim((string) $rows[0]['s_sku']) : null;

        return [
            'count'    => count($rows),
            'lowMinor' => $prices === [] ? null : min($prices),
            'highMinor' => $prices === [] ? null : max($prices),
            'sku'      => $sku,
            'inStock'  => $inStock,
        ];
    }

    /**
     * The filled DATE and DATEINTERVAL custom fields the page shows, in field order.
     *
     * @return list<array{type:string,from:?int,to:?int}>
     */
    private static function dates(int $id): array
    {
        $out = [];
        foreach (\mindstellar\fields\FieldQuery::forItem($id) as $field) {
            $type  = (string) ($field['e_type'] ?? '');
            $value = $field['s_value'] ?? null;
            if ($type === 'DATE' && is_scalar($value) && ctype_digit((string) $value)) {
                $out[] = ['type' => 'DATE', 'from' => (int) $value, 'to' => null];
            } elseif ($type === 'DATEINTERVAL' && is_array($value)) {
                $from = isset($value['from']) && ctype_digit((string) $value['from']) ? (int) $value['from'] : null;
                $to   = isset($value['to']) && ctype_digit((string) $value['to']) ? (int) $value['to'] : null;
                if ($from !== null) {
                    $out[] = ['type' => 'DATEINTERVAL', 'from' => $from, 'to' => $to];
                }
            }
        }

        return $out;
    }

    /** A stored price (millionths) in the currency's smallest unit; null when the listing has none. */
    private static function minor(mixed $micros, int $decimals): ?int
    {
        if (!is_numeric($micros)) {
            return null;
        }
        $decimals = max(0, min(6, $decimals));

        return (int) round((float) $micros / (10 ** (6 - $decimals)));
    }

    /**
     * @return list<string> the listing's image URLs at normal size, at most six
     */
    private static function photos(): array
    {
        if (!osc_images_enabled_at_items()) {
            return [];
        }
        $out = [];
        foreach ((array) osc_get_item_resources() as $row) {
            if (count($out) >= 6) {
                break;
            }
            if (is_array($row) && str_starts_with((string) ($row['s_content_type'] ?? ''), 'image/')) {
                $out[] = (string) osc_get_resource_url($row);
            }
        }

        return $out;
    }

    /** The in-memory chain of one category, which is all the type map needs. */
    private static function tree(int $categoryId): CategoryTree
    {
        $map = [];
        foreach (self::chain($categoryId) as $row) {
            $parent = $row['fk_i_parent_id'] ?? null;
            $map[(int) $row['pk_i_id']] = $parent === null || $parent === '' ? null : (int) $parent;
        }

        return new CategoryTree($map);
    }

    /**
     * The category and its parents, root last.
     *
     * @return list<array<string,mixed>>
     */
    private static function chain(int $categoryId): array
    {
        $out  = [];
        $seen = [];
        $id   = $categoryId;
        while ($id > 0 && !isset($seen[$id])) {
            $seen[$id] = true;
            $row       = \Category::getInstance()->findByPrimaryKey($id);
            if (!is_array($row) || !isset($row['pk_i_id'])) {
                break;
            }
            $out[] = $row;
            $id    = (int) ($row['fk_i_parent_id'] ?? 0);
        }

        return $out;
    }

    /**
     * Home, the category's parents, then the category; $lastUrl is the page's own address.
     *
     * @return list<Crumb>
     */
    private static function categoryTrail(int $categoryId, string $lastUrl): array
    {
        $trail = [self::homeCrumb()];
        $rows  = array_reverse(self::chain($categoryId));
        foreach ($rows as $i => $row) {
            $url     = $lastUrl !== '' && $i === array_key_last($rows)
                ? $lastUrl
                : (string) osc_search_url(['sCategory' => (string) $row['pk_i_id']]);
            $trail[] = ['label' => self::plain((string) ($row['s_name'] ?? '')), 'url' => $url];
        }

        return $trail;
    }

    /**
     * @return Crumb
     */
    private static function homeCrumb(): array
    {
        return ['label' => __('Home'), 'url' => (string) osc_home_url(osc_current_user_locale())];
    }

    private static function searchTitle(): string
    {
        $name = self::plain((string) osc_search_category_name());

        return $name !== '' ? $name : self::plain((string) meta_title());
    }

    /**
     * @return Site
     */
    private static function site(string $logo): array
    {
        $site = [
            'name'     => self::plain((string) osc_page_title()),
            'url'      => (string) osc_home_url(osc_current_user_locale()),
            'language' => str_replace('_', '-', (string) osc_current_user_locale()),
            'search'   => str_replace(['%7B', '%7D'], ['{', '}'], (string) osc_search_url(['sPattern' => '{search_term_string}'])),
        ];
        if ($logo !== '') {
            $site['logo'] = $logo;
        }

        return $site;
    }

    /** The theme's share image: the `image` key of its `head` support, a raster URL. */
    private static function themeImage(): string
    {
        $head = osc_theme_supports('head');
        $make = is_array($head) ? ($head['image'] ?? null) : null;
        if (!is_callable($make)) {
            return '';
        }
        $url = $make();

        return is_string($url) && preg_match('#^https?://#i', $url) === 1 ? $url : '';
    }

    /**
     * @param array{title:string,image:string,ogType:string,graph:bool,node:?array<string,mixed>,site:?Site} $page
     */
    private static function tags(array $page): string
    {
        $meta = [
            ['property', 'og:type', $page['ogType']],
            ['property', 'og:site_name', self::plain((string) osc_page_title())],
            ['property', 'og:locale', (string) osc_current_user_locale()],
            ['property', 'og:url', (string) osc_get_canonical()],
            ['property', 'og:title', $page['title']],
            ['property', 'og:description', self::plain((string) meta_description())],
            ['property', 'og:image', $page['image']],
            ['name', 'twitter:card', $page['image'] !== '' ? 'summary_large_image' : 'summary'],
        ];
        $out = '';
        foreach ($meta as [$attr, $name, $value]) {
            if ((string) $value !== '') {
                $out .= '<meta ' . $attr . '="' . $name . '" content="' . osc_esc_html((string) $value) . '">' . PHP_EOL;
            }
        }

        return $out;
    }

    private static function plain(string $text): string
    {
        $text = html_entity_decode(Sanitize::stripTags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}

/* file end: ./oc-includes/classes/content/seo/PageGraph.php */
