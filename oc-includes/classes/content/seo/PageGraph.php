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
 */
final class PageGraph
{
    private static int $typeResolves = 0;

    private static bool $crumbsPrinted = false;

    /** Whether this page's JSON-LD already carries the breadcrumb trail, so the markup need not. */
    public static function breadcrumbsInJsonLd(): bool
    {
        return self::$crumbsPrinted;
    }

    /** How many times a listing's type has been resolved in this process. */
    public static function typeResolves(): int
    {
        return self::$typeResolves;
    }

    /**
     * @return array{social:string,jsonld:string}
     */
    public static function render(bool $social, bool $jsonld): array
    {
        $out                 = ['social' => '', 'jsonld' => ''];
        self::$crumbsPrinted = false;
        if (!$social && !$jsonld) {
            return $out;
        }
        $page = self::page();
        if ($page === null) {
            return $out;
        }
        if ($social) {
            $out['social'] = self::tags($page);
        }
        if ($jsonld && $page['graph']) {
            $data          = new StructuredData(ListingTypes::forRequest());
            $out['jsonld'] = $data->script($data->graph($page['typeId'], $page['facts'], $page['crumbs'], $page['site']));
            self::$crumbsPrinted = $out['jsonld'] !== '' && count($page['crumbs']) > 1;
        }

        return $out;
    }

    /**
     * What the page is: its names, image, type and breadcrumbs. Null when it has no share tags.
     *
     * @return array{kind:string,title:string,image:string,ogType:string,graph:bool,typeId:?string,facts:?ListingFacts,crumbs:array<int,array{label:string,url:string}>,site:?array<string,string>}|null
     */
    private static function page(): ?array
    {
        $theme = self::themeImage();
        $page  = [
            'kind' => 'other', 'title' => '', 'image' => $theme, 'ogType' => 'website', 'graph' => false,
            'typeId' => null, 'facts' => null, 'crumbs' => [], 'site' => null,
        ];
        if (osc_is_home_page()) {
            $page['kind']  = 'home';
            $page['title'] = self::plain((string) osc_page_title());
            $page['graph'] = true;
            $page['site']  = self::site($theme);
        } elseif (osc_is_ad_page() && \Params::getParamString('action') === '') {
            return self::listing($page);
        } elseif (osc_is_static_page()) {
            $title         = self::plain((string) osc_static_page_title());
            $page['kind']  = 'page';
            $page['title'] = $title;
            $page['ogType'] = 'article';
            $page['graph'] = true;
            $page['crumbs'] = [self::homeCrumb(), ['label' => $title, 'url' => (string) osc_get_canonical()]];
        } elseif (osc_is_search_page()) {
            $page['kind']  = 'search';
            $page['title'] = self::searchTitle();
            if (osc_is_search_category_page()) {
                $ids = osc_search_category_id();
                if (count($ids) === 1) {
                    $page['graph']  = true;
                    $page['crumbs'] = self::categoryTrail((int) $ids[0], (string) osc_get_canonical());
                }
            }
        } else {
            $page['title'] = self::plain((string) meta_title());
        }
        if ($page['title'] === '') {
            $page['title'] = self::plain((string) osc_page_title());
        }

        return $page;
    }

    /**
     * @param array<string,mixed> $page
     *
     * @return array<string,mixed>|null
     */
    private static function listing(array $page): ?array
    {
        $item   = osc_item();
        $status = is_array($item) ? ListingStatus::of($item) : '';
        if ($status !== ListingStatus::ACTIVE && $status !== ListingStatus::EXPIRED) {
            return null;
        }
        $canonical = (string) osc_get_canonical();
        $title     = self::plain((string) osc_item_title());
        $photos    = self::photos();
        $categoryId = (int) osc_item_category_id();

        $page['kind']   = 'listing';
        $page['title']  = $title;
        $page['image']  = $photos[0] ?? $page['image'];
        $page['crumbs'] = array_merge(self::categoryTrail($categoryId, ''), [['label' => $title, 'url' => $canonical]]);
        $page['ogType'] = 'website';

        $map     = ListingTypeMap::load();
        $types   = ListingTypes::forRequest();
        $known   = $types->options();
        self::$typeResolves++;
        $typeId  = $map->typeFor($categoryId, self::tree($categoryId), $known);
        $page['typeId'] = $typeId;
        if ($typeId === 'product') {
            $page['ogType'] = 'product';
        }
        if ($status === ListingStatus::ACTIVE) {
            $page['graph'] = true;
            if ($typeId !== ListingTypeMap::NONE) {
                $page['facts'] = self::facts($item, $status, $canonical, $title, $photos, $typeId);
            }
        }

        return $page;
    }

    /**
     * @param array<string,mixed> $item
     * @param list<string>        $photos
     */
    private static function facts(array $item, string $status, string $canonical, string $title, array $photos, string $typeId): ListingFacts
    {
        $id         = (int) osc_item_id();
        $categoryId = (int) osc_item_category_id();
        $currency   = strtoupper((string) osc_item_currency());
        $decimals   = \mindstellar\currency\Money::decimals($currency === '' ? null : $currency);
        $shows      = osc_price_enabled_at_items() && osc_item_category_price_enabled($categoryId);
        $price      = $shows ? self::minor(osc_item_field('i_price'), $decimals) : null;

        $variants = null;
        $rating   = null;
        if ($typeId === 'product' || $typeId === 'event') {
            $variants = $shows && osc_is_shop_mode() ? self::variants($id, $price, $decimals) : null;
        }
        if ($typeId === 'product' && osc_comment_ratings_enabled()) {
            $summary = CommentQuery::summaryOf((new CommentQuery())->ratingCounts($id));
            $rating  = $summary['average'] === null ? null : ['value' => (float) $summary['average'], 'count' => $summary['count']];
        }
        $phone = ListingPolicy::phoneIsPublic(
            $item,
            (string) osc_get_preference('api_hide_phone') === '1',
            (string) osc_reg_user_can_contact() === '1',
            false
        ) ? trim((string) osc_item_contact_phone()) : '';

        $lat = osc_item_field('d_coord_lat');
        $lng = osc_item_field('d_coord_long');

        return new ListingFacts(
            id: $id,
            categoryId: $categoryId,
            title: $title,
            description: self::plain((string) meta_description()),
            url: $canonical,
            photos: $photos,
            priceMinor: $price,
            currency: $currency,
            decimals: $decimals,
            categoryName: self::plain((string) osc_item_category()),
            sellerName: self::plain((string) osc_item_contact_name()),
            street: self::plain((string) osc_item_address()),
            city: self::plain((string) osc_item_city()),
            region: self::plain((string) osc_item_region()),
            zip: self::plain((string) osc_item_zip()),
            country: strtoupper((string) osc_item_country_code()),
            lat: is_numeric($lat) && is_numeric($lng) && ($lat != 0 || $lng != 0) ? (float) $lat : null,
            lng: is_numeric($lat) && is_numeric($lng) && ($lat != 0 || $lng != 0) ? (float) $lng : null,
            telephone: $phone,
            published: (string) osc_item_pub_date(),
            expires: (string) osc_item_dt_expiration(),
            status: $status,
            variants: $variants,
            rating: $rating,
            customDates: $typeId === 'event' ? static fn (): array => self::dates($id) : null
        );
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
     * @return array<int,array{label:string,url:string}>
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
     * @return array{label:string,url:string}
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
     * @return array{name:string,url:string,language:string,search:string,logo?:string}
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
     * @param array<string,mixed> $page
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
