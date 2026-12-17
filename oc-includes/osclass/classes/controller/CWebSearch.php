<?php

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2014 Osclass (original work, licensed under the Apache License 2.0)
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. The original
 * Osclass code it derives from was licensed under the Apache License 2.0.
 * See LICENSE (GPL-3.0) and LICENSE-APACHE (Apache-2.0).
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use mindstellar\language\RequestLocale;
use mindstellar\location\LocationNameStore;

/**
 * Class CWebSearch
 */
class CWebSearch extends BaseModel
{
    public $mSearch;
    public $uri;

    /**
     * Boots the base controller, opens the Search model, and resolves the friendly search
     * URI into request params (category slug, location, feed), 404ing when it matches nothing.
     */
    public function __construct()
    {
        parent::__construct();

        $this->mSearch = Search::getInstance();

        $request = array();
        foreach (array('sCategory', 'sFeed') as $key) {
            if (Params::existParam($key)) {
                $request[$key] = Params::getParam($key);
            }
        }
        $resolved  = $this->uriResolver()->resolve(
            (string)Params::getRequestURI(false, false, false),
            $request,
            osc_rewrite_enabled()
        );
        $this->uri = $resolved['uri'];
        if (isset($resolved['exports']['search_uri'])) {
            $this->_exportVariableToView('search_uri', $resolved['exports']['search_uri']);
        }
        foreach ($resolved['params'] as $op) {
            if ($op[0] === 'set') {
                Params::setParam($op[1], $op[2]);
            } else {
                Params::unsetParam($op[1]);
            }
        }
        if ($resolved['redirect'] !== null) {
            $this->redirectTo(RequestLocale::keepIn($resolved['redirect']['url']), $resolved['redirect']['code']);
        }
        if ($resolved['notFound']) {
            $this->do404();
        }
    }

    //Business Layer...
    /**
     * Runs the listing search, exports the results and paging/canonical data to the view,
     * and renders the search template or the requested feed.
     *
     * @return void
     */
    public function doModel()
    {
        $this->saveAlertIfPosted();
        osc_run_hook('before_search');

        if (osc_rewrite_enabled()) {
            $this->applyFriendlyParams();
        }

        $uriParams = Params::getParamsAsArray();
        // An admin's ?theme= preview is never redirected.
        $preview = isset($uriParams['theme']) && Session::getInstance()->_get('adminId') != '';
        // The language is not a search value: it stays in the query, never a path segment.
        unset($uriParams['theme'], $uriParams['lang']);
        // The URL carries the keyword as searched, so a bot's unfilled {query} redirects to the plain word.
        if (isset($uriParams['sPattern'])) {
            $uriParams['sPattern'] = \mindstellar\search\SearchCriteria::cleanPattern($uriParams['sPattern']);
            Params::setParam('sPattern', $uriParams['sPattern']);
        }
        $kept = self::canonicalParams($uriParams);
        $this->redirectToCanonical($uriParams, $kept, $preview);
        $this->announceCategory($kept);

        $criteria = $this->buildCriteria($uriParams);
        if (Params::existParam('sFeed')) {
            $type = $criteria->feed();
            if ($type !== '' && $type !== 'rss' && !(is_string($type) && Plugins::hasHook('feed_' . $type))) {
                $this->do404();
            }
        }
        $this->recordLatestSearch($criteria);

        $result = \mindstellar\search\SearchRunner::run($criteria, $this->mSearch, 'request', null, true, null, null, null, osc_search_count_cap());
        osc_run_hook('search', $this->mSearch);

        // A page past the last one, when there are results, is a 404 (page 1 still shows "no results").
        if ($criteria->page() > 0 && $result->total() > 0 && count($result->items()) === 0) {
            $this->do404();
        }

        $this->exportResults($criteria, $result);
        $this->exportAlert($criteria);
        $this->markEmptyResult($criteria, $result->items());

        osc_run_hook('after_search');

        if (Params::existParam('sFeed')) {
            $this->renderFeed($criteria->feed(), $result->items());
        } else {
            $this->renderPage($criteria->categories());
        }
    }

    /**
     * A page of one category and nothing else registers that category's slug in each language,
     * for the switcher and hreflang. Any other search announces none.
     *
     * @param array<string,mixed> $kept the page's canonical params
     *
     * @return void
     */
    private function announceCategory(array $kept)
    {
        if ($this->uri === 'feed' || Params::existParam('sFeed') || array_keys($kept) !== array('sCategory')) {
            return;
        }
        $value = is_array($kept['sCategory']) && count($kept['sCategory']) === 1 ? reset($kept['sCategory']) : $kept['sCategory'];
        if (!is_string($value) && !is_int($value)) {
            return;
        }
        $segments = explode('/', trim((string) $value, '/'));
        $category = self::findCategory(end($segments));
        if (!empty($category['pk_i_id'])) {
            // A row found by slug holds only that slug's texts; the held row by id has every language.
            \mindstellar\language\LanguageAlternates::forCategory(
                (array) Category::getInstance()->findByPrimaryKey((int) $category['pk_i_id'])
            );
        }
    }

    /**
     * The alert form posted without JavaScript.
     *
     * @return void
     */
    private function saveAlertIfPosted()
    {
        if ($this->action === 'alert_post') {
            $this->saveAlert();
        }
    }

    /**
     * 301 to the friendly URL of these params, then export this page's canonical.
     *
     * @param array<string,mixed> $uriParams
     * @param array<string,mixed> $kept      the params the canonical keeps
     * @param bool                $preview   a theme preview, which is never redirected
     *
     * @return void
     */
    private function redirectToCanonical(array $uriParams, array $kept, bool $preview = false)
    {
        // $this->uri has no language prefix, so compare against the URL without one, and without
        // the ?lang= it carries when friendly URLs are off.
        $plainUri  = _aux_search_url($uriParams);
        $requested = rtrim((string) preg_replace('/([?&])lang=[^&]*(?:&|$)/', '$1', $this->uri), '?&');
        if ($this->uri !== 'feed' && !$preview && !self::carriesLists($uriParams)) {
            $_base_url = WEB_PATH;
            if (str_replace('%20', '+', $plainUri) !== str_replace('%20', '+', $_base_url . $requested)
            ) {
                $inDefault = \mindstellar\language\LanguagePrefixes::prefixOf((string) osc_current_user_locale()) === '';
                $this->redirectTo($inDefault ? $plainUri : osc_search_url($uriParams), 301);
            }
        }

        // Self-referential canonical for every search/category page: this page of the result
        // set, unsorted, so sort and order permutations of the same page share one URL.
        if ($this->uri !== 'feed' && !Params::existParam('sFeed')) {
            $this->_exportVariableToView('canonical', osc_search_url($kept));
        }
    }

    /**
     * The search values, 404ing when every category asked for is missing.
     *
     * @param array<string,mixed> $uriParams
     *
     * @return \mindstellar\search\SearchCriteria
     */
    private function buildCriteria(array $uriParams)
    {
        $criteria = \mindstellar\search\SearchCriteria::fromRequest($uriParams, array(
            'orderField'  => osc_default_order_field_at_search(),
            'orderType'   => osc_default_order_type_at_search(),
            'showAs'      => osc_default_show_as_at_search(),
            'pageSize'    => osc_default_results_per_page_at_search(),
            'maxPageSize' => osc_max_results_per_page_at_search(),
            'rssItems'    => osc_num_rss_items(),
        ));

        $categories = $criteria->categories();
        // A category that does not exist is a missing page, not every listing on the site.
        if ($categories !== array()
            && array_filter($categories, static fn ($c) => self::findCategory((string)$c) !== array()) === array()
        ) {
            $this->do404();
        }

        return $criteria;
    }

    /**
     * Add the pattern to the latest searches, on the first page only.
     *
     * @param \mindstellar\search\SearchCriteria $criteria
     *
     * @return void
     */
    private function recordLatestSearch($criteria)
    {
        if (osc_save_latest_searches()
            && (!Params::existParam('iPage')
                || Params::getParam('iPage') == 1)
        ) {
            $p_sPattern  = $criteria->pattern();
            $savePattern = osc_apply_filter('save_latest_searches_pattern', $p_sPattern);
            if ($savePattern != '') {
                try {
                    \mindstellar\search\LatestSearchStore::record((string)$savePattern, date('Y-m-d H:i:s'));
                } catch (\mindstellar\database\DbException $e) {
                    // A search that was not recorded still shows its results.
                }
            }
        }
    }

    /**
     * Export the results, the paging and the search values to the view.
     *
     * @param \mindstellar\search\SearchCriteria $criteria
     * @param \mindstellar\search\SearchResult   $result
     *
     * @return void
     */
    private function exportResults($criteria, $result)
    {
        $page        = $criteria->page();
        $pageSize    = $criteria->pageSize();
        $iTotalItems = $result->total();

        $p_sCountry = implode(', ', $criteria->countries());
        $p_sRegion  = implode(', ', $criteria->regions());
        $p_sCity    = implode(', ', $criteria->cities());
        $country    = strlen($p_sCountry) == 2 ? Country::getInstance()->findByCode($p_sCountry) : null;
        $region     = is_numeric($p_sRegion) ? Region::getInstance()->findByPrimaryKey($p_sRegion) : null;
        $city       = is_numeric($p_sCity) ? City::getInstance()->findByPrimaryKey($p_sCity) : null;
        $countryName = $country ? osc_location_name(LocationNameStore::COUNTRY, $country['pk_c_code'], $country['s_name']) : $p_sCountry;
        $regionName  = $region ? osc_location_name(LocationNameStore::REGION, $region['pk_i_id'], $region['s_name']) : $p_sRegion;
        $cityName    = $city ? osc_location_name(LocationNameStore::CITY, $city['pk_i_id'], $city['s_name']) : $p_sCity;

        $this->_exportVariableToView('search_start', $page * $pageSize);
        $this->_exportVariableToView('search_end', $result->endOffset($page, $pageSize));
        $this->_exportVariableToView('search_category', $criteria->categories());
        $this->_exportVariableToView('search_order_type', $criteria->orderType());
        $this->_exportVariableToView('search_order', $criteria->order());
        $near = $this->mSearch->nearPoint();
        $this->_exportVariableToView('search_radius', $near !== null ? $criteria->radius() : 0);
        $this->_exportVariableToView('search_near', $near !== null ? array($near['lat'], $near['lng']) : null);
        $box = $this->mSearch->box();
        $this->_exportVariableToView('search_bbox', $box !== null ? array_values($box) : null);

        $this->_exportVariableToView('search_pattern', $criteria->pattern());
        $this->_exportVariableToView('search_from_user', $criteria->users());
        // A float, as ceil() gave before.
        $this->_exportVariableToView('search_total_pages', (float) $result->pageCount($page, $pageSize));
        $this->_exportVariableToView('search_page', $page);
        $this->_exportVariableToView('search_has_pic', $criteria->withPicture() ? 1 : 0);
        $this->_exportVariableToView('search_only_premium', $criteria->onlyPremium() ? 1 : 0);
        $this->_exportVariableToView('search_country', $countryName);
        $this->_exportVariableToView('search_region', $regionName);
        $this->_exportVariableToView('search_city', $cityName);
        $this->_exportVariableToView('search_price_min', $criteria->priceMin());
        $this->_exportVariableToView('search_price_max', $criteria->priceMax());
        $this->_exportVariableToView('search_total_items', $iTotalItems);
        $this->_exportVariableToView('search_total_capped', $result->totalCapped());
        $this->_exportVariableToView('items', $result->items());
        $this->_exportVariableToView('search_show_as', $criteria->showAs());

        // The model the page was built from, always: osc_get_premiums()/osc_search() read it,
        // and on a page a search_results backend answered it is that backend's model.
        $this->_exportVariableToView('search', $result->model());
        $this->_exportVariableToView('search_extras', $result->extras());
    }

    /**
     * Export the encrypted alert token and whether the visitor already has this alert.
     *
     * @param \mindstellar\search\SearchCriteria $criteria
     *
     * @return void
     */
    private function exportAlert($criteria)
    {
        // The alert stores the search values in canonical form, not the SQL of toJson().
        $json = \mindstellar\search\AlertEnvelope::build($criteria, Params::getParamsAsArray());
        // Encrypted with a persistent per-install key, so the later subscribe request can
        // verify it without the session (which would make every search page uncacheable).
        $encoded_alert = base64_encode(osc_encrypt_alert($json));

        $this->_exportVariableToView('search_alert', $encoded_alert);
        $alerts_sub = 0;
        if (osc_is_web_user_logged_in()) {
            $alerts = Alerts::getInstance()->findBySearchAndUser($json, osc_logged_user_id());
            if (count($alerts) > 0) {
                $alerts_sub = 1;
            }
        }
        $this->_exportVariableToView('search_alert_subscribed', $alerts_sub);
    }

    /**
     * No results: a refined search is a 404, a browse page stays 200 but is noindexed.
     *
     * @param \mindstellar\search\SearchCriteria $criteria
     * @param array<int,array<string,mixed>>     $items
     *
     * @return void
     */
    private function markEmptyResult($criteria, array $items)
    {
        if (count($items) !== 0) {
            return;
        }
        // A pattern, price range, custom-field facet or photo/premium filter with no match
        // is thin and unbounded, so it is not indexed. A valid category or location with no
        // listings yet is a stable URL: keep it 200, noindexed while empty.
        $p_sPriceMin     = $criteria->priceMin();
        $p_sPriceMax     = $criteria->priceMax();
        $metaFacets      = Params::getParam('meta');
        $isRefinedSearch = ($criteria->pattern() !== '')
            || ($p_sPriceMin !== '' && $p_sPriceMin !== null)
            || ($p_sPriceMax !== '' && $p_sPriceMax !== null)
            || (is_array($metaFacets) && count($metaFacets) > 0)
            || $criteria->withPicture()
            || $criteria->onlyPremium();

        if ($isRefinedSearch) {
            header('HTTP/1.1 404 Not Found');
        } else {
            $this->_exportVariableToView('meta_noindex', true);
            // noindex and a canonical on the same URL contradict each other.
            $this->_exportVariableToView('canonical', '');
        }
    }

    /**
     * The rss feed, or a plugin's feed through its feed_<name> hook.
     *
     * @param mixed                          $p_sFeed the sFeed value
     * @param array<int,array<string,mixed>> $aItems
     *
     * @return void
     */
    private function renderFeed($p_sFeed, array $aItems)
    {
        if ($p_sFeed == '' || $p_sFeed === 'rss') {
            header('Content-type: text/xml; charset=utf-8');
            osc_mark_response_cacheable();
            osc_send_response_cache_headers();

            $feed = new RSSFeed();
            $feed->setTitle(__('Latest listings added') . ' - ' . osc_page_title());
            $feed->setLink(osc_base_url());
            $feed->setDescription(__('Latest listings added in') . ' ' . osc_page_title());

            if (osc_count_items() > 0) {
                while (osc_has_items()) {
                    // Raw values: RSSFeed handles all XML/HTML escaping.
                    $itemArray = array(
                        'title'       => osc_item_title(),
                        'link'        => osc_item_url(),
                        'description' => osc_item_description(),
                        'country'     => osc_item_country(),
                        'region'      => osc_item_region(),
                        'city'        => osc_item_city(),
                        'city_area'   => osc_item_city_area(),
                        'category'    => osc_item_category(),
                        'dt_pub_date' => osc_item_pub_date()
                    );

                    if (osc_count_item_resources() > 0) {
                        osc_has_item_resources();

                        // Thumbnail rendered into the description (legacy behaviour).
                        $itemArray['image'] = array(
                            'url'   => osc_resource_thumbnail_url(),
                            'title' => osc_item_title(),
                            'link'  => osc_item_url()
                        );

                        // RSS enclosure for the first resource. No size is stored, so length is 0.
                        $itemArray['enclosure'] = array(
                            'url'    => osc_resource_url(),
                            'type'   => osc_resource_type(),
                            'length' => 0
                        );
                    }

                    // A plugin can adjust or drop feed entries.
                    $itemArray = osc_apply_filter('rss_feed_item', $itemArray, osc_item());

                    $feed->addItem($itemArray);
                }
            }

            osc_run_hook('feed', $feed);
            $feed->dumpXML();
        } else {
            osc_run_hook('feed_' . $p_sFeed, $aItems);
        }
    }

    /**
     * Render the results page; a theme may ship search-<category-slug>.php for one category.
     *
     * @param array<int,mixed> $categories
     *
     * @return void
     */
    private function renderPage(array $categories)
    {
        // Public search / category results: cacheable for anonymous visitors.
        osc_mark_response_cacheable();

        // The token comes from the request as it stands: resolving it to a row would cost a
        // query on every search, and a file that does not exist is not worth one.
        $viewCandidates = array();
        if (count($categories) === 1) {
            $viewCategory = reset($categories);
            if (is_string($viewCategory)) {
                $segments     = explode('/', trim($viewCategory, '/'));
                $viewCategory = end($segments);
                if (preg_match('/^[a-zA-Z0-9_-]+$/', $viewCategory)) {
                    $viewCandidates[] = 'search-' . $viewCategory . '.php';
                }
            }
        }
        $viewCandidates[] = 'search.php';

        $this->doView(osc_locate_template($viewCandidates, 'search'));
    }

    /**
     * The URI resolver, wired to the location and category models.
     *
     * @return \mindstellar\search\SearchUriResolver
     */
    private function uriResolver()
    {
        return new \mindstellar\search\SearchUriResolver(
            (string)osc_get_preference('rewrite_search_url'),
            osc_base_url(),
            static fn ($id) => Region::getInstance()->findByPrimaryKey($id),
            static fn ($id) => City::getInstance()->findByPrimaryKey($id),
            static fn ($value) => self::findCategory($value),
            static fn ($slug) => Category::getInstance()->findBySlug($slug),
            fn ($slug) => $this->categorySlugRedirectUrl($slug)
        );
    }

    /**
     * Decode the friendly search params ("/region,7/pattern,bike") into request params.
     *
     * @return void
     */
    private function applyFriendlyParams()
    {
        $names = array();
        foreach (array(
            'rewrite_search_country'   => 'sCountry',
            'rewrite_search_region'    => 'sRegion',
            'rewrite_search_city'      => 'sCity',
            'rewrite_search_city_area' => 'sCityArea',
            'rewrite_search_category'  => 'sCategory',
            'rewrite_search_user'      => 'sUser',
            'rewrite_search_pattern'   => 'sPattern',
        ) as $preference => $param) {
            $names[] = array(osc_get_preference($preference), $param);
        }
        $ops = \mindstellar\search\SearchUriResolver::decodeFriendlyParams(
            '/' . Params::getParam('sParams', false, false),
            $names,
            Params::getParam('meta', false, false, false),
            static fn ($value) => Params::purifyText($value)
        );
        foreach ($ops as $op) {
            Params::setParam($op[0], $op[1]);
        }
        if ($ops !== array()) {
            Params::unsetParam('sParams');
        }
    }

    //hopefully generic...

    /**
     * Renders the given theme template between the `before_html` and `after_html` hooks.
     *
     * @param string $file Absolute path to the located template
     *
     * @return void
     */
    public function doView($file)
    {
        osc_run_hook('before_html');
        osc_current_web_theme_path($file);
        Session::getInstance()->_clearVariables();
        osc_run_hook('after_html');
    }

    /**
     * The alert form without JavaScript: save the search, say how it went, and go back.
     *
     * @return void
     */
    private function saveAlert(): void
    {
        $code = osc_subscribe_alert(Params::getParamString('alert'), Params::getParamString('alert_email'));
        if ($code === 1) {
            osc_add_flash_ok_message(osc_is_web_user_logged_in()
                ? _m('You are subscribed to this search.')
                : _m('Check your email to confirm the alert.'));
        } else {
            $messages = array(
                -1 => _m('Enter a valid email address.'),
                -2 => _m('This search could not be saved. Search again and try once more.'),
                -4 => _m('Sign in to save a search.'),
                -5 => _m('No more alerts can be saved right now. Delete one you no longer need, or try again later.'),
            );
            osc_add_flash_error_message($messages[$code] ?? _m('This search could not be saved.'));
        }
        // Back to the search it came from; anything off-site goes to the search page.
        $this->redirectTo(osc_local_referer(osc_search_url()));
    }

    /**
     * Resolve an sCategory value, which may be either a slug or an id.
     *
     * Slug first, because that is what a friendly URL carries. An id is just as
     * legitimate — osc_search_url() emits ids and a category <select> submits
     * them — and resolving only by slug 404s a category that plainly exists.
     *
     * @param string $value
     *
     * @return array<string,mixed> The category row, or an empty array when there is no such category
     */
    public static function findCategory($value)
    {
        $category = Category::getInstance()->findBySlug($value);
        if (empty($category) && is_numeric($value)) {
            $byId = Category::getInstance()->findByPrimaryKey((int) $value);
            if (!empty($byId)) {
                return $byId;
            }
        }

        return is_array($category) ? $category : array();
    }

    /**
     * True when a param is a list the friendly URL cannot carry, such as a theme's
     * opt[Size][]=M; redirecting would drop the choice.
     *
     * @param array<string,mixed> $params
     *
     * @return bool
     */
    public static function carriesLists(array $params)
    {
        foreach ($params as $key => $value) {
            if (is_array($value) && $value !== array() && !in_array($key, array('sCategory', 'sUser', 'meta'), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The params that identify the result set a listing-index page is about,
     * from the ones the request happened to carry.
     *
     * What survives is what makes two URLs different pages: the category, the
     * place, a typed query, a seller. What is dropped either re-orders or
     * narrows the same set — paging, sort, and the price / photo / premium /
     * custom-field facets, each of which multiplies into its own crawlable URL
     * that would otherwise self-canonicalise as if it were a page of its own.
     *
     * @param array<string,mixed> $params
     *
     * @return array<string,mixed>
     */
    public static function canonicalParams(array $params)
    {
        // Each page of results is its own page to index, so a page after the first keeps its
        // number; pointing every page at page 1 hides the listings only deeper pages show.
        $page = isset($params['iPage']) && is_numeric($params['iPage']) ? (int) $params['iPage'] : 0;
        $drop = array(
            // routing
            'page', 'action', 'sParams', 'sFeed',
            // same set, different order or size
            'iPage', 'iPagesize', 'sOrder', 'iOrderType', 'sShowAs',
            // same set, narrowed
            'sPriceMin', 'sPriceMax', 'meta', 'bPic', 'bPremium',
            // the same place, by distance or map area
            'sLat', 'sLng', 'iRadius', 'bbox',
        );
        foreach ($drop as $key) {
            unset($params[$key]);
        }
        if ($page > 1) {
            $params['iPage'] = $page;
        }

        return $params;
    }

    /**
     * The current URL of a category whose former slug is $slug, or null when there is no
     * history row or the category is gone/disabled (the caller then 404s).
     *
     * @param string $slug
     *
     * @return string|null
     */
    private function categorySlugRedirectUrl($slug)
    {
        $slug = trim((string)$slug);
        if ($slug === '') {
            return null;
        }
        try {
            $oldId = \mindstellar\model\SlugHistory::ownerOf(\mindstellar\model\SlugHistory::CATEGORY, $slug);
        } catch (\mindstellar\database\DbException $e) {
            return null;
        }
        if ($oldId === null) {
            return null;
        }
        $category = Category::getInstance()->findByPrimaryKey($oldId);
        if (!$category || (int)$category['b_enabled'] === 0) {
            return null; // deleted/disabled -> let the caller 404
        }
        $currentSlug = $category['s_slug'];
        if ($currentSlug === '' || $currentSlug === $slug) {
            return null; // loop guard
        }
        return osc_search_url(array('sCategory' => $currentSlug));
    }
}
