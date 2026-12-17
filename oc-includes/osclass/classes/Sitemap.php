<?php

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use mindstellar\database\Db;
use mindstellar\language\LanguageAlternates;
use mindstellar\language\LanguagePrefixes;
use mindstellar\language\RequestLocale;
use mindstellar\seo\Hreflang;
use mindstellar\utility\Validate;

/**
 * Hookable XML sitemap generator.
 *
 * Builds a sitemap index plus a set of child sitemaps (paginated item sitemaps,
 * category, optional category x region / category x city / cities / regions /
 * countries, and pages) as DOMDocument trees, each cached in the object cache
 * for {@see Sitemap::$cacheTTL} seconds. Every document carries an
 * xml-stylesheet processing instruction pointing at a core-served XSL so the
 * output is human-readable in a browser.
 *
 * The item enumeration goes through three filters so a search backend (e.g. a
 * Manticore plugin) can power the sitemap from its own index instead of the SQL
 * default:
 *
 *   - `sitemap_items_source` (array $items, array{page:int,per_page:int} $args)
 *     returns an ordered list of live listings for one page. Each row is an
 *     associative array with the keys the DOM builder consumes:
 *       pk_i_id, s_title, fk_i_category_id, s_city, dt_pub_date, dt_mod_date.
 *   - `sitemap_items_total` (int $count) is the live-listing count the index uses
 *     to work out how many item sitemaps to reference.
 *   - `sitemap_url_entry` (array{loc:string,lastmod:string,changefreq:string} $entry,
 *     string $type) lets a plugin adjust any single URL entry before it is written.
 *
 * With more than one language enabled, each page is listed once per language it exists in, and
 * every entry carries the full set of `xhtml:link` alternates. Item rows may carry a `locales`
 * map (locale code => title) for this; a row without it is listed in the default language only.
 *
 * Routing is core-native: {@see Rewrite} maps sitemap.xml / sitemapindex.xml /
 * sitemap-index.xml / sitemap/*.xml / sitemap/item-sitemap_s{N}.xml to
 * page=sitemap, and index.php calls {@see Sitemap::serve()}.
 */
class Sitemap extends DAO
{
    use \mindstellar\base\SharedInstance;

    /** Object-cache TTL for every generated document, in seconds (6 hours). */
    public static $cacheTTL = 21600;

    /** The sitemaps.org per-file URL ceiling — also the safety cap on the location scans. */
    public const MAX_SITEMAP_URLS = 50000;

    /** Preference group (t_preference.s_section) that holds the sitemap settings. */
    public const PREF_GROUP = 'osclass';

    /** Default number of item URLs per child sitemap when the preference is unset. */
    private const DEFAULT_ITEMS_PER_SITEMAP = 5000;

    /** @var DOMDocument The document currently being built. */
    private $dom;

    /** @var DOMElement The root element (urlset or sitemapindex). */
    private $root;

    /** @var bool Whether the document being built declares the xhtml namespace for alternates. */
    private $alternates = false;

    /** @var int|null Memoised live-listing count. */
    private $total_results_table;

    /**
     * Set up the DAO this sitemap queries through.
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * @deprecated 7.0.0 Use getInstance(); it returns the shared instance, not a new one.
     */
    public static function newInstance()
    {
        return self::getInstance();
    }

    /**
     * The canonical "is this listing live" predicate, as a single grouped SQL
     * condition. The parentheses are load-bearing: premium bypasses expiry and
     * ONLY expiry — never b_enabled / b_active / b_spam — so the OR must be
     * grouped, otherwise every premium listing (including blocked, deactivated
     * and spam-flagged ones) would leak into the public sitemap.
     *
     * This must stay in step with Search::__construct(), which builds the same
     * predicate for the on-site search: b_enabled = 1 AND b_active = 1 AND
     * b_spam = 0 AND (b_premium = 1 OR dt_expiration >= now). Search assembles it
     * from separate conditions with `||`; keep the two semantically identical.
     *
     * @param string $alias optional table alias the caller's query uses
     *
     * @return string
     */
    public static function liveItemCondition($alias = '')
    {
        $p = ($alias === '') ? '' : $alias . '.';

        return $p . 'b_enabled = 1'
            . ' AND ' . $p . 'b_active = 1'
            . ' AND ' . $p . 'b_spam = 0'
            . ' AND (' . $p . 'b_premium = 1'
            . ' OR ' . $p . "dt_expiration >= '" . date('Y-m-d H:i:s') . "')";
    }

    /**
     * Front-controller entry point. Reads the document requested by the router
     * (Params 'sitemap_doc' / 'sitemap_page') and streams the matching XML.
     * Always terminates the request.
     *
     * @return void
     */
    public function serve()
    {
        $doc = Params::getParam('sitemap_doc');

        switch ($doc) {
            case 'index':
                $this->generateIndex();
                break;
            case 'item':
                $page = Params::getParamInt('sitemap_page');
                if ($page < 0 || $page > $this->lastItemPage()) {
                    $this->notFound();
                }
                $this->generateItemSitemap($page);
                break;
            case 'category':
                if (!$this->includeCategories()) {
                    $this->notFound();
                }
                $this->generateCategorySitemap();
                break;
            case 'pages':
                if (!$this->includePages()) {
                    $this->notFound();
                }
                $this->generatePageSitemap();
                break;
            case 'cities':
                $this->generateCitiesSitemap();
                break;
            case 'regions':
                $this->generateRegionsSitemap();
                break;
            case 'countries':
                $this->generateCountriesSitemap();
                break;
            case 'cat_regions':
                $this->generateCatRegionSitemap();
                break;
            case 'cat_cities':
                $this->generateCatCitySitemap();
                break;
            case 'robots':
                $this->serveRobots();
                break;
            default:
                $this->notFound();
        }

        if (class_exists('Session', false)) {
            Session::getInstance()->_clearVariables();
        }
        exit;
    }

    /* ------------------------------------------------------------------ *
     *  Document builders                                                  *
     * ------------------------------------------------------------------ */

    /**
     * Generate the sitemap index that references every child sitemap.
     *
     * @param bool $output whether to stream the result (false = warm cache only)
     *
     * @return string
     */
    public function generateIndex($output = true)
    {
        $xml = $this->render('sitemap_index_xml', true, function () {
            $perPage  = $this->itemsPerFile();
            $total    = (int) osc_apply_filter('sitemap_items_total', $this->countLiveItems());
            $numPages = ($perPage > 0) ? (int) ceil($total / $perPage) : 0;

            for ($i = 0; $i < $numPages; $i++) {
                $this->addSitemap(osc_base_url() . 'sitemap/item-sitemap_s' . $i . '.xml', date('Y-m-d'));
            }

            if ($this->includeCategories()) {
                $this->addSitemap(osc_base_url() . 'sitemap/category.xml', date('Y-m-d'));
            }

            if (osc_get_preference('sitemap_cat_regions', self::PREF_GROUP)) {
                $this->addSitemap(osc_base_url() . 'sitemap/categories-regions.xml', date('Y-m-d'));
            }
            if (osc_get_preference('sitemap_cat_city', self::PREF_GROUP)) {
                $this->addSitemap(osc_base_url() . 'sitemap/categories-cities.xml', date('Y-m-d'));
            }
            if (osc_get_preference('sitemap_cities', self::PREF_GROUP)) {
                $this->addSitemap(osc_base_url() . 'sitemap/cities.xml', date('Y-m-d'));
            }
            if (osc_get_preference('sitemap_regions', self::PREF_GROUP)) {
                $this->addSitemap(osc_base_url() . 'sitemap/regions.xml', date('Y-m-d'));
            }
            if (osc_get_preference('sitemap_countries', self::PREF_GROUP)) {
                $this->addSitemap(osc_base_url() . 'sitemap/countries.xml', date('Y-m-d'));
            }

            if ($this->includePages()) {
                $this->addSitemap(osc_base_url() . 'sitemap/pages.xml', $this->pagesModificationDate());
            }
        });

        return $this->deliver($xml, $output);
    }

    /**
     * Generate one paginated item sitemap.
     *
     * @param int  $page   zero-based page index
     * @param bool $output whether to stream the result
     *
     * @return string
     */
    public function generateItemSitemap($page, $output = true)
    {
        $page    = (int) $page;
        $perPage = $this->itemsPerFile();

        $xml = $this->render('sitemap_item_xml_' . $page, false, function () use ($page, $perPage) {
            @set_time_limit(180);
            $default = $this->defaultItemsSource($page, $perPage);
            $items   = osc_apply_filter(
                'sitemap_items_source',
                $default,
                array('page' => $page, 'per_page' => $perPage)
            );

            if (!is_array($items) && !($items instanceof Traversable)) {
                return;
            }

            foreach ($items as $row) {
                $city    = isset($row['s_city']) ? $row['s_city'] : '';
                $pubDate = isset($row['dt_pub_date']) ? $row['dt_pub_date'] : '';
                $modDate = isset($row['dt_mod_date']) ? $row['dt_mod_date'] : '';
                $stamp   = ($modDate > $pubDate) ? strtotime($modDate) : strtotime($pubDate);
                if (!$stamp) {
                    $stamp = time();
                }
                $titles = $this->itemTitles($row);
                $this->addLocalized(
                    date('Y-m-d', $stamp),
                    'weekly',
                    'item',
                    function (string $code) use ($row, $titles, $city): string {
                        return $this->itemUrl(
                            $row['pk_i_id'],
                            $titles[$code],
                            isset($row['fk_i_category_id']) ? $row['fk_i_category_id'] : '',
                            $city,
                            $code
                        );
                    },
                    array_keys($titles)
                );
            }
        });

        return $this->deliver($xml, $output);
    }

    /**
     * The category sitemap: one URL per category holding listings.
     *
     * @param bool $output Echo the document with its headers instead of only returning it
     *
     * @return string
     */
    public function generateCategorySitemap($output = true)
    {
        $xml = $this->render('sitemap_category_xml', false, function () {
            $categories = new Category();
            View::getInstance()->_exportVariableToView('categories', $categories->listWhere('i_num_items > 0'));

            if (osc_count_categories() > 0) {
                while (osc_has_categories()) {
                    $row = (array) osc_category();
                    $this->addLocalized(date('Y-m-d'), 'hourly', 'category', static fn (string $code): string => LanguageAlternates::categoryUrl($row, $code));
                }
            }
        });

        return $this->deliver($xml, $output);
    }

    /**
     * The page sitemap: home, search, the static pages and any custom URLs.
     *
     * @param bool $output Echo the document with its headers instead of only returning it
     *
     * @return string
     */
    public function generatePageSitemap($output = true)
    {
        $xml = $this->render('sitemap_page_xml', false, function () {
            $this->addLocalized(date('Y-m-d'), 'always', 'home', static fn (string $code): string => LanguagePrefixes::shared()->root($code));
            // Search results are not indexed per language, so they get one entry and no alternates.
            $this->addUrl(osc_search_url(), date('Y-m-d'), 'always', 'search');

            if (osc_count_static_pages() > 0) {
                while (osc_has_static_pages()) {
                    $lastmod = substr(
                        osc_static_page_mod_date() != '' ? osc_static_page_mod_date() : osc_static_page_pub_date(),
                        0,
                        10
                    );
                    $page = (array) osc_static_page();
                    $this->addLocalized(
                        $lastmod,
                        'monthly',
                        'page',
                        static fn (string $code): string => LanguageAlternates::pageUrl($page, $code),
                        Hreflang::withText((array) ($page['locale'] ?? array()))
                    );
                }
            }

            foreach ($this->customUrls() as $custom) {
                if (isset($custom['url'])) {
                    $this->addUrl(
                        $custom['url'],
                        isset($custom['lastmod']) ? $custom['lastmod'] : date('Y-m-d'),
                        isset($custom['freq']) ? $custom['freq'] : 'weekly',
                        'custom'
                    );
                }
            }
        });

        return $this->deliver($xml, $output);
    }

    /**
     * The cities sitemap: one URL per listed city.
     *
     * @param bool $output Echo the document with its headers instead of only returning it
     *
     * @return string
     */
    public function generateCitiesSitemap($output = true)
    {
        $xml = $this->render('sitemap_cities_xml', false, function () {
            if (osc_count_list_cities() > 0) {
                while (osc_has_list_cities()) {
                    $this->addLocalized(date('Y-m-d'), 'weekly', 'city', static fn (): string => osc_list_city_url());
                }
            }
        });

        return $this->deliver($xml, $output);
    }

    /**
     * The regions sitemap: one URL per listed region.
     *
     * @param bool $output Echo the document with its headers instead of only returning it
     *
     * @return string
     */
    public function generateRegionsSitemap($output = true)
    {
        $xml = $this->render('sitemap_regions_xml', false, function () {
            if (osc_count_list_regions() > 0) {
                while (osc_has_list_regions()) {
                    $this->addLocalized(date('Y-m-d'), 'weekly', 'region', static fn (): string => osc_list_region_url());
                }
            }
        });

        return $this->deliver($xml, $output);
    }

    /**
     * The countries sitemap: one URL per listed country.
     *
     * @param bool $output Echo the document with its headers instead of only returning it
     *
     * @return string
     */
    public function generateCountriesSitemap($output = true)
    {
        $xml = $this->render('sitemap_countries_xml', false, function () {
            if (osc_count_list_countries() > 0) {
                while (osc_has_list_countries()) {
                    $this->addLocalized(date('Y-m-d'), 'weekly', 'country', static fn (): string => osc_list_country_url());
                }
            }
        });

        return $this->deliver($xml, $output);
    }

    /**
     * The category x region sitemap: one URL per pair that has listings.
     *
     * @param bool $output Echo the document with its headers instead of only returning it
     *
     * @return string
     */
    public function generateCatRegionSitemap($output = true)
    {
        $xml = $this->render('sitemap_cat_region_xml', false, function () {
            @set_time_limit(160);
            $rows = $this->locationPairs('b.fk_i_region_id');

            foreach ($rows as $row) {
                // Not osc_update_search_url(): it merges the current request's params, so
                // the sitemap route's own sitemap_doc leaks in and defeats the pretty-URL
                // branch of osc_search_url().
                $this->addLocalized(date('Y-m-d'), 'weekly', 'cat_region', static fn (): string => osc_search_url(array(
                    'sCategory' => $row['fk_i_category_id'],
                    'sRegion'   => $row['fk_i_region_id'],
                )));
            }
        });

        return $this->deliver($xml, $output);
    }

    /**
     * The category x city sitemap: one URL per pair that has listings.
     *
     * @param bool $output Echo the document with its headers instead of only returning it
     *
     * @return string
     */
    public function generateCatCitySitemap($output = true)
    {
        $xml = $this->render('sitemap_cat_city_xml', false, function () {
            @set_time_limit(160);
            $rows = $this->locationPairs('b.fk_i_city_id');

            foreach ($rows as $row) {
                // Not osc_update_search_url(): it merges the current request's params, so
                // the sitemap route's own sitemap_doc leaks in and defeats the pretty-URL
                // branch of osc_search_url().
                $this->addLocalized(date('Y-m-d'), 'weekly', 'cat_city', static fn (): string => osc_search_url(array(
                    'sCategory' => $row['fk_i_category_id'],
                    'sCity'     => $row['fk_i_city_id'],
                )));
            }
        });

        return $this->deliver($xml, $output);
    }

    /* ------------------------------------------------------------------ *
     *  Item source (the swappable seam) + URL building                    *
     * ------------------------------------------------------------------ */

    /**
     * Default implementation behind the `sitemap_items_source` filter: the live
     * listings for one page, ordered by id, joined to their description and
     * location for title/city.
     *
     * One row per listing: t_item_description holds a row per locale, so a naive
     * join emits the same listing once per locale. Collapsing with MAX() (over an
     * arbitrary aggregate) is ONLY_FULL_GROUP_BY-safe, and requiring a non-empty
     * title drops untranslated locales that would otherwise yield a blank slug.
     *
     * @param int $page    zero-based page index
     * @param int $perPage rows per page
     *
     * @return array<int, array<string, mixed>>
     */
    public function defaultItemsSource($page, $perPage)
    {
        // Page window cast rather than bound: MySQL only accepts a placeholder in
        // LIMIT on a prepared statement. Both values are integers by this point --
        // $page is cast in serve() and again in generateItemSitemap().
        $offset  = (int)$page * (int)$perPage;
        $perPage = (int)$perPage;

        $subQuery = 'SELECT pk_i_id, fk_i_category_id, dt_pub_date, dt_mod_date'
            . ' FROM ' . DB_TABLE_PREFIX . 't_item'
            . ' WHERE ' . self::liveItemCondition()
            . ' ORDER BY pk_i_id ASC'
            . ' LIMIT ' . $offset . ', ' . $perPage;

        $sql = 'SELECT t.pk_i_id, t.fk_i_category_id, t.dt_pub_date, t.dt_mod_date,'
            . ' MAX(d.s_title) AS s_title, MAX(l.s_city) AS s_city'
            . ' FROM (' . $subQuery . ') AS t'
            . ' LEFT JOIN ' . DB_TABLE_PREFIX . 't_item_description AS d ON t.pk_i_id = d.fk_i_item_id'
            . ' LEFT JOIN ' . DB_TABLE_PREFIX . 't_item_location AS l ON d.fk_i_item_id = l.fk_i_item_id'
            . " WHERE d.s_title IS NOT NULL AND d.s_title != ''"
            . ' GROUP BY t.pk_i_id, t.fk_i_category_id, t.dt_pub_date, t.dt_mod_date';

        try {
            $rows = Db::stringifyRows(Db::select($sql));
        } catch (\mindstellar\database\DbException $e) {
            return array();
        }
        if (count(LanguagePrefixes::enabled()) < 2 || $rows === array()) {
            return $rows;
        }
        $titles = $this->titlesByLanguage(array_map('intval', array_column($rows, 'pk_i_id')));
        if ($titles !== null) {
            foreach ($rows as &$row) {
                $row['locales'] = $titles[$row['pk_i_id']] ?? array();
            }
            unset($row);
        }

        return $rows;
    }

    /**
     * The listings' titles by id and language code, or null when they cannot be read, in which
     * case the listings are listed without alternates.
     *
     * @param int[] $ids
     *
     * @return array<string,array<string,string>>|null
     */
    private function titlesByLanguage(array $ids)
    {
        try {
            $texts = Db::stringifyRows(Db::select(
                'SELECT fk_i_item_id, fk_c_locale_code, s_title FROM ' . DB_TABLE_PREFIX . 't_item_description'
                . ' WHERE fk_i_item_id IN (' . implode(',', $ids) . ") AND s_title != ''"
            ));
        } catch (\mindstellar\database\DbException $e) {
            trigger_error('Sitemap listing titles failed: ' . $e->getMessage(), E_USER_WARNING);

            return null;
        }
        $titles = array();
        foreach ($texts as $text) {
            $titles[$text['fk_i_item_id']][$text['fk_c_locale_code']] = $text['s_title'];
        }

        return $titles;
    }

    /**
     * Distinct (category, location) pairs across live listings — the shared body
     * of the category x region and category x city sitemaps.
     *
     * @param string $locationColumn qualified column on the joined location table
     *
     * @return array<int, array<string, mixed>>
     */
    private function locationPairs($locationColumn)
    {
        $sql = 'SELECT DISTINCT a.fk_i_category_id, ' . $locationColumn
            . ' FROM ' . DB_TABLE_PREFIX . 't_item AS a'
            . ' LEFT JOIN ' . DB_TABLE_PREFIX . 't_item_location AS b ON a.pk_i_id = b.fk_i_item_id'
            . ' WHERE ' . self::liveItemCondition('a')
            . ' AND a.fk_i_category_id IS NOT NULL'
            . ' AND ' . $locationColumn . ' IS NOT NULL'
            // Each pair is listed once per language, and a file holds at most MAX_SITEMAP_URLS.
            . ' LIMIT ' . intdiv(self::MAX_SITEMAP_URLS, count(LanguagePrefixes::enabled()));

        try {
            return Db::stringifyRows(Db::select($sql));
        } catch (\mindstellar\database\DbException $e) {
            return array();
        }
    }

    /**
     * Build the public URL for a single listing, honouring the friendly-URL
     * template when rewrite is enabled.
     *
     * @param int|string    $itemId
     * @param string        $itemTitle
     * @param int|string    $itemCategory
     * @param string        $itemCity
     * @param string        $locale
     *
     * @return string
     */
    public function itemUrl($itemId, $itemTitle, $itemCategory = '', $itemCity = '', $locale = '')
    {
        $row = array(
            'pk_i_id'          => $itemId,
            's_title'          => $itemTitle,
            's_city'           => $itemCity,
            'fk_i_category_id' => $itemCategory,
        );

        // Return the raw URL: addUrl() wraps it in a DOMDocument text node,
        // which is the single XML-escaping step. Pre-encoding here would
        // double-escape "&" in query-string (non-friendly) URLs.
        return osc_item_url_from_item($row, $locale);
    }

    /* ------------------------------------------------------------------ *
     *  Counts / dates                                                     *
     * ------------------------------------------------------------------ */

    /**
     * Live-listing count, memoised.
     *
     * @return int
     */
    public function countLiveItems()
    {
        if ($this->total_results_table === null) {
            try {
                $total = Db::scalar(
                    'SELECT COUNT(*) FROM ' . DB_TABLE_PREFIX . 't_item'
                    . ' WHERE ' . self::liveItemCondition()
                );
            } catch (\mindstellar\database\DbException $e) {
                $total = 0;
            }
            $this->total_results_table = (int) $total;
        }

        return $this->total_results_table;
    }

    /**
     * Zero-based index of the last item sitemap page.
     *
     * @return int
     */
    private function lastItemPage()
    {
        $perPage = $this->itemsPerFile();
        $total   = (int) osc_apply_filter('sitemap_items_total', $this->countLiveItems());
        if ($perPage <= 0 || $total <= 0) {
            return 0;
        }

        return (int) ceil($total / $perPage) - 1;
    }

    /**
     * Latest modification date across static pages and custom URLs, RFC-3339.
     *
     * @return string
     */
    private function pagesModificationDate()
    {
        try {
            $row = Db::selectOne(
                'SELECT MAX(dt_pub_date) AS max_pub_date, MAX(dt_mod_date) AS max_mod_date'
                . ' FROM ' . DB_TABLE_PREFIX . 't_pages WHERE b_indelible < 1'
            );
        } catch (\mindstellar\database\DbException $e) {
            $row = null;
        }
        if ($row === null) {
            $row = array('max_pub_date' => null, 'max_mod_date' => null);
        }
        $newdate = ($row['max_pub_date'] > $row['max_mod_date']) ? $row['max_pub_date'] : $row['max_mod_date'];

        foreach ($this->customUrls() as $custom) {
            if (isset($custom['lastmod']) && $custom['lastmod'] > $newdate) {
                $newdate = $custom['lastmod'];
            }
        }

        return date('c', $newdate ? strtotime($newdate) : time());
    }

    /* ------------------------------------------------------------------ *
     *  Cache warming / invalidation                                       *
     * ------------------------------------------------------------------ */

    /**
     * Pre-generate every enabled sitemap into the object cache. Wired to
     * cron_daily so the (potentially heavy) location scans run off the request
     * path rather than on the first bot to hit a cold route.
     *
     * @return array<string, bool> per-document success map
     */
    public function warmCache()
    {
        $done = array();

        $build = array(
            'items' => function () {
                for ($i = 0, $last = $this->lastItemPage(); $i <= $last; $i++) {
                    $this->generateItemSitemap($i, false);
                }
            },
        );

        if ($this->includeCategories()) {
            $build['category'] = function () {
                $this->generateCategorySitemap(false);
            };
        }
        if ($this->includePages()) {
            $build['pages'] = function () {
                $this->generatePageSitemap(false);
            };
        }

        if (osc_get_preference('sitemap_cities', self::PREF_GROUP)) {
            $build['cities'] = function () {
                $this->generateCitiesSitemap(false);
            };
        }
        if (osc_get_preference('sitemap_regions', self::PREF_GROUP)) {
            $build['regions'] = function () {
                $this->generateRegionsSitemap(false);
            };
        }
        if (osc_get_preference('sitemap_countries', self::PREF_GROUP)) {
            $build['countries'] = function () {
                $this->generateCountriesSitemap(false);
            };
        }
        if (osc_get_preference('sitemap_cat_regions', self::PREF_GROUP)) {
            $build['cat_regions'] = function () {
                $this->generateCatRegionSitemap(false);
            };
        }
        if (osc_get_preference('sitemap_cat_city', self::PREF_GROUP)) {
            $build['cat_cities'] = function () {
                $this->generateCatCitySitemap(false);
            };
        }

        // Index last: it depends on the same counts the children materialise.
        $build['index'] = function () {
            $this->generateIndex(false);
        };

        foreach ($build as $name => $fn) {
            try {
                $fn();
                $done[$name] = true;
            } catch (Throwable $e) {
                $done[$name] = false;
                error_log('Sitemap cache warming failed for ' . $name . ': ' . $e->getMessage());
            }
        }

        return $done;
    }

    /**
     * Drop every cached sitemap document so the next request rebuilds it. Called
     * from the admin "Regenerate / Clear cache" action.
     *
     * @return void
     */
    public function clearCache()
    {
        $keys = array(
            'sitemap_index_xml',
            'sitemap_category_xml',
            'sitemap_page_xml',
            'sitemap_cities_xml',
            'sitemap_regions_xml',
            'sitemap_countries_xml',
            'sitemap_cat_region_xml',
            'sitemap_cat_city_xml',
        );
        for ($i = 0, $last = $this->lastItemPage(); $i <= $last; $i++) {
            $keys[] = 'sitemap_item_xml_' . $i;
        }

        // Copies cached per language before 7.3 are dropped too, until they have all expired.
        $codes = array_unique(array_merge(array($this->defaultCode()), array_column(osc_get_locales(), 'pk_c_code')));
        foreach ($codes as $code) {
            RequestLocale::run((string) $code, static function () use ($keys): void {
                foreach ($keys as $key) {
                    osc_cache_delete($key);
                }
            });
        }
    }

    /* ------------------------------------------------------------------ *
     *  robots.txt                                                         *
     * ------------------------------------------------------------------ */

    /**
     * The `Sitemap:` directive advertising the index, as an absolute URL. Built
     * at runtime from osc_base_url() so no host is ever baked into a tracked file.
     *
     * @return string
     */
    public static function robotsLine()
    {
        return 'Sitemap: ' . self::indexUrl();
    }

    /**
     * Absolute URL of the sitemap index. The path is the same with friendly URLs on or off.
     *
     * @return string
     */
    public static function indexUrl()
    {
        return osc_base_url() . 'sitemapindex.xml';
    }

    /**
     * Default robots.txt body: disallow the admin panel and advertise the sitemap.
     *
     * @return string
     */
    public static function defaultRobotsTxt()
    {
        $adminPath = (string)parse_url(osc_admin_base_url(), PHP_URL_PATH);

        return "User-agent: *\n"
            . 'Disallow: ' . ($adminPath !== '' ? $adminPath : '/oc-admin/') . "\n"
            . self::robotsLine() . "\n";
    }

    /**
     * Serve a dynamic robots.txt (used when no static file shadows the route).
     *
     * @return void
     */
    private function serveRobots()
    {
        header('Content-Type: text/plain; charset=UTF-8');
        $this->sendCacheHeaders();
        echo self::defaultRobotsTxt();
    }

    /**
     * Public sitemap and robots.txt responses are cacheable like public pages.
     *
     * @return void
     */
    private function sendCacheHeaders()
    {
        osc_mark_response_cacheable();
        osc_send_response_cache_headers();
    }

    /* ------------------------------------------------------------------ *
     *  DOM helpers                                                         *
     * ------------------------------------------------------------------ */

    /**
     * Render (or fetch from cache) one document. Builds a fresh DOM, runs
     * $builder to populate it, caches the serialised XML and returns it.
     *
     * @param string   $cacheKey object-cache key
     * @param bool     $isIndex  true for a sitemapindex, false for a urlset
     * @param callable $builder  populates $this->root
     *
     * @return string
     */
    private function render($cacheKey, $isIndex, callable $builder)
    {
        // One document for every language: it is built and cached in the default language.
        return RequestLocale::run($this->defaultCode(), function () use ($cacheKey, $isIndex, $builder): string {
            $found  = false;
            $cached = osc_cache_get($cacheKey, $found);
            if ($found && is_string($cached) && $cached !== '') {
                return $cached;
            }

            $this->initDocument($isIndex);
            $builder();
            $xml = $this->dom->saveXML();
            osc_cache_set($cacheKey, $xml, self::$cacheTTL);

            return $xml;
        });
    }

    /**
     * Emit the XML with the correct content type, unless output is suppressed
     * (cache-warming). Always returns the XML string.
     *
     * @param string $xml
     * @param bool   $output
     *
     * @return string
     */
    private function deliver($xml, $output)
    {
        if ($output) {
            header('Content-Type: text/xml; charset=UTF-8');
            $this->sendCacheHeaders();
            echo $xml;
        }

        return $xml;
    }

    /**
     * Initialise a fresh DOMDocument with the stylesheet PI and root element.
     *
     * @param bool $isIndex
     *
     * @return void
     */
    private function initDocument($isIndex = false)
    {
        $style = $isIndex ? self::stylesheetUrl('xmlsitemapindex.xsl') : self::stylesheetUrl('xmlsitemap.xsl');

        $this->dom               = new DOMDocument('1.0', 'UTF-8');
        $this->dom->formatOutput = true;

        $pi = $this->dom->createProcessingInstruction(
            'xml-stylesheet',
            'type="text/xsl" href="' . $style . '"'
        );
        $this->dom->appendChild($pi);

        $tag        = $isIndex ? 'sitemapindex' : 'urlset';
        $this->root = $this->dom->createElement($tag);
        $this->root->setAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        $this->alternates = !$isIndex && count(LanguagePrefixes::enabled()) > 1;
        if ($this->alternates) {
            $this->root->setAttribute('xmlns:xhtml', 'http://www.w3.org/1999/xhtml');
        }
        $this->dom->appendChild($this->root);
    }

    /**
     * Core-served URL of a sitemap XSL stylesheet.
     *
     * @param string $file
     *
     * @return string
     */
    public static function stylesheetUrl($file)
    {
        return osc_assets_url('osclass/sitemap/' . $file);
    }

    /**
     * Append a <url> entry to a urlset, after passing it through the
     * `sitemap_url_entry` filter so a plugin can rewrite loc/lastmod/changefreq.
     *
     * @param string $loc
     * @param string $lastmod
     * @param string $changefreq
     * @param string $type context tag handed to the filter
     * @param array<int,array{locale:string,url:string}> $alternates hreflang entries of this URL
     *
     * @return void
     */
    private function addUrl($loc, $lastmod, $changefreq, $type = '', array $alternates = array())
    {
        $entry = osc_apply_filter(
            'sitemap_url_entry',
            array('loc' => $loc, 'lastmod' => $lastmod, 'changefreq' => $changefreq),
            $type
        );

        // Only http(s) locs: the bundled XSL viewer renders a javascript:/data: loc as a link.
        if (!isset($entry['loc']) || !Validate::httpUrl($entry['loc'])) {
            return;
        }

        $url = $this->dom->createElement('url');
        $this->root->appendChild($url);

        $locNode = $this->dom->createElement('loc');
        $locNode->appendChild($this->dom->createTextNode($entry['loc']));
        $url->appendChild($locNode);

        if (!empty($entry['lastmod'])) {
            $url->appendChild($this->dom->createElement('lastmod', $entry['lastmod']));
        }
        if (!empty($entry['changefreq'])) {
            $url->appendChild($this->dom->createElement('changefreq', $entry['changefreq']));
        }
        if ($this->alternates) {
            foreach ($alternates as $alternate) {
                $link = $this->dom->createElementNS('http://www.w3.org/1999/xhtml', 'xhtml:link');
                $link->setAttribute('rel', 'alternate');
                $link->setAttribute('hreflang', $alternate['locale']);
                $link->setAttribute('href', $alternate['url']);
                $url->appendChild($link);
            }
        }
    }

    /**
     * Adds one entry per language the page exists in, each with the whole set of alternates.
     * Place names have no translations, so a place URL differs per language only in its prefix.
     *
     * @param callable(string):string $urlIn the page's URL in a language code, built in that language
     * @param string[]|null           $codes languages it exists in; null for every enabled language
     */
    private function addLocalized($lastmod, $changefreq, $type, callable $urlIn, ?array $codes = null)
    {
        $enabled = LanguagePrefixes::enabled();
        $codes   = array_values(array_intersect($enabled, $codes ?? $enabled));
        if ($codes === array()) {
            $codes = array($this->defaultCode());
        }
        $urls = array();
        foreach ($codes as $code) {
            $urls[$code] = RequestLocale::run($code, static fn (): string => (string) $urlIn($code));
        }
        $links = Hreflang::entries($codes, $this->defaultCode(), static fn (string $code): string => $urls[$code]);
        foreach ($urls as $url) {
            $this->addUrl($url, $lastmod, $changefreq, $type, $links);
        }
    }

    /**
     * The title of a listing row per language code it is listed in. A row without a `locales`
     * map is listed in the default language only.
     *
     * @param array<string,mixed> $row
     *
     * @return array<string,string>
     */
    private function itemTitles(array $row)
    {
        $default = $this->defaultCode();
        $locales = isset($row['locales']) && is_array($row['locales']) ? $row['locales'] : null;
        if ($locales === null) {
            return array($default => isset($row['s_title']) ? (string) $row['s_title'] : '');
        }
        $titles = array();
        foreach (LanguagePrefixes::enabled() as $code) {
            if (isset($locales[$code]) && $locales[$code] !== '') {
                $titles[$code] = (string) $locales[$code];
            }
        }

        return $titles !== array() ? $titles : array($default => isset($row['s_title']) ? (string) $row['s_title'] : '');
    }

    /** The default language: sitemap documents are built in it. */
    private function defaultCode()
    {
        return LanguagePrefixes::shared()->defaultCode();
    }

    /**
     * Whether the category sitemap is included. Defaults to on (opt-out): only
     * an explicit '0' preference disables it, so existing installs that never
     * had the toggle keep emitting it.
     *
     * @return bool
     */
    private function includeCategories()
    {
        return osc_get_preference('sitemap_categories', self::PREF_GROUP) !== '0';
    }

    /**
     * Whether the static-pages sitemap is included. Defaults to on (opt-out).
     *
     * @return bool
     */
    private function includePages()
    {
        return osc_get_preference('sitemap_pages', self::PREF_GROUP) !== '0';
    }

    /**
     * Append a <sitemap> entry to a sitemapindex.
     *
     * @param string $loc
     * @param string $lastmod
     *
     * @return void
     */
    private function addSitemap($loc, $lastmod)
    {
        if (!Validate::httpUrl($loc)) {
            return;
        }

        $sitemap = $this->dom->createElement('sitemap');
        $this->root->appendChild($sitemap);

        $locNode = $this->dom->createElement('loc');
        $locNode->appendChild($this->dom->createTextNode($loc));
        $sitemap->appendChild($locNode);

        $sitemap->appendChild($this->dom->createElement('lastmod', $lastmod));
    }

    /* ------------------------------------------------------------------ *
     *  Small preference accessors                                         *
     * ------------------------------------------------------------------ */

    /**
     * URLs-per-item-sitemap, from the `sitemap_number` preference.
     *
     * @return int
     */
    private function itemsPerSitemap()
    {
        $n = (int) osc_get_preference('sitemap_number', self::PREF_GROUP);

        return ($n > 0) ? $n : self::DEFAULT_ITEMS_PER_SITEMAP;
    }

    /**
     * Listings per item file: the per-file setting shared between the languages, so a file
     * with every language of each listing stays within it.
     *
     * @return int
     */
    private function itemsPerFile()
    {
        $perPage   = $this->itemsPerSitemap();
        $languages = count(LanguagePrefixes::enabled());

        return $languages > 1 ? max(1, intdiv($perPage, $languages)) : $perPage;
    }

    /**
     * Decoded custom URL list (the `custom_urls` JSON preference).
     *
     * @return array<int, array<string, string>>
     */
    private function customUrls()
    {
        $raw = osc_get_preference('custom_urls', self::PREF_GROUP);
        if ($raw === '' || $raw === null) {
            return array();
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : array();
    }

    /**
     * Send a bare 404 and stop.
     *
     * @return void
     */
    private function notFound()
    {
        header('HTTP/1.1 404 Not Found');
        exit;
    }
}
