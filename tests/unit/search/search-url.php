<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Characterization test for osc_search_url() -- the busiest URL builder in the app.
 *
 * Every filter link, facet, pagination link and canonical tag on the public site
 * comes out of this one function, and it answers five subdomain modes, four
 * canonical shapes and a query-string fallback. It pins the CURRENT output, quirks
 * and all, so the duplication inside it can be collapsed and proved unchanged.
 *
 * The lookups are inputs, so the five models are stubbed with fixed rows; the URL
 * assembly, the preference reads and osc_sanitizeString() run for real. A row that
 * is deliberately absent (id 99) exercises the does-not-exist fallbacks.
 *   php tests/unit/search/search-url.php
 */

define('WEB_PATH', 'http://example.com/');
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

$GLOBALS['okCount']    = 0;
$GLOBALS['failCount']  = 0;
$GLOBALS['failLabels'] = array();

$GLOBALS['__finds'] = array();
$GLOBALS['__loads'] = array();

/** One fixed catalogue for the five lookups: a row by id, and by the other field the URL asks by. */
trait Catalogue
{
    public function __construct()
    {
    }

    private function row(string $name, array $rows, $id)
    {
        $GLOBALS['__finds'][] = $name . ':' . $id;

        return $rows[(int) $id] ?? null;
    }

    private function by(array $rows, string $field, $value)
    {
        foreach ($rows as $row) {
            if (isset($row[$field]) && $row[$field] === $value) {
                return $row;
            }
        }

        return null;
    }
}

// 3 and 4 are roots. 20 > 21 > 22 is a three-level branch, so {CATEGORIES} has a
// real path to walk and a reversed walk shows up.
$categories = array(
    3  => array('pk_i_id' => 3, 's_slug' => 'cars', 'fk_i_parent_id' => null),
    4  => array('pk_i_id' => 4, 's_slug' => 'bikes', 'fk_i_parent_id' => null),
    20 => array('pk_i_id' => 20, 's_slug' => 'vehicles', 'fk_i_parent_id' => null),
    21 => array('pk_i_id' => 21, 's_slug' => 'trucks', 'fk_i_parent_id' => 20),
    22 => array('pk_i_id' => 22, 's_slug' => 'pickups', 'fk_i_parent_id' => 21),
);
test_instance(Category::class, new class ($categories) extends Category {
    use Catalogue;

    public function __construct(private array $rows)
    {
    }

    public function findByPrimaryKey($categoryID, $locale = '')
    {
        return $this->row('Category', $this->rows, $categoryID);
    }

    public function findBySlug($slug)
    {
        return $this->by($this->rows, 's_slug', $slug);
    }

    /** Leaf first, up to the root -- the order the real one hands back. */
    public function hierarchy($category_id)
    {
        $chain = array();
        $row   = $this->findByPrimaryKey($category_id);
        while ($row !== null) {
            $chain[] = $row;
            $row     = $row['fk_i_parent_id'] !== null ? $this->findByPrimaryKey($row['fk_i_parent_id']) : null;
        }

        return $chain;
    }
});
test_instance(Country::class, new class () extends Country {
    use Catalogue;

    private array $rows = array(1 => array('pk_i_id' => 1, 's_slug' => 'india', 's_code' => 'IN'));

    public function findByPrimaryKey($value)
    {
        return $this->row('Country', $this->rows, $value);
    }

    public function findByCode($code)
    {
        return $this->by($this->rows, 's_code', $code);
    }
});
test_instance(Region::class, new class () extends Region {
    use Catalogue;

    private array $rows = array(7 => array('pk_i_id' => 7, 's_slug' => 'gujarat', 's_name' => 'Gujarat'));

    public function findByPrimaryKey($value)
    {
        return $this->row('Region', $this->rows, $value);
    }

    public function findByName($name, $country = null)
    {
        return $this->by($this->rows, 's_name', $name);
    }
});
test_instance(City::class, new class () extends City {
    use Catalogue;

    private array $rows = array(11 => array('pk_i_id' => 11, 's_slug' => 'surat', 's_name' => 'Surat'));

    public function findByPrimaryKey($value)
    {
        return $this->row('City', $this->rows, $value);
    }

    public function findByName($cityName, $regionId = null)
    {
        return $this->by($this->rows, 's_name', $cityName);
    }
});
test_instance(User::class, new class () extends User {
    use Catalogue;

    private array $rows = array(5 => array('pk_i_id' => 5, 's_username' => 'jo'));

    public function findByPrimaryKey($id, $locale = null)
    {
        return $this->row('User', $this->rows, $id);
    }

    public function findByUsername($username, $locale = null)
    {
        return $this->by($this->rows, 's_username', $username);
    }
});

/** Counts of what each list loader was asked for, so a second load would show up. */
test_instance(CountryStats::class, new class () extends CountryStats {
    public function __construct()
    {
    }

    public function listCountries($zero = '>', $order = 'country_name ASC')
    {
        $GLOBALS['__loads'][] = 'countries';

        return array(
            array('country_name' => 'India', 'country_code' => 'IN', 'items' => 9),
            array('country_name' => 'Nepal', 'country_code' => 'NP', 'items' => 2),
        );
    }
});
test_instance(RegionStats::class, new class () extends RegionStats {
    public function __construct()
    {
    }

    public function listRegions($country = '%%%%', $zero = '>', $order = 'region_name ASC')
    {
        $GLOBALS['__loads'][] = 'regions:' . $country;

        return array(
            array('region_name' => 'Gujarat', 'region_slug' => 'gujarat', 'region_id' => 7, 'items' => 4),
        );
    }
});
test_instance(CityStats::class, new class () extends CityStats {
    public function __construct()
    {
    }

    public function listCities($region = null, $zero = '>', $order = 'city_name ASC')
    {
        $GLOBALS['__loads'][] = 'cities:' . $region;

        return array(
            array('city_name' => 'Surat', 'city_slug' => 'surat', 'city_id' => 11, 'items' => 3),
            array('city_name' => 'Rajkot', 'city_slug' => 'rajkot', 'city_id' => 12, 'items' => 1),
        );
    }
});

$searchNames = array(
    'rewrite_search_url'          => 'search',
    'rewrite_search_country'      => 'country',
    'rewrite_search_region'       => 'region',
    'rewrite_search_city'         => 'city',
    'rewrite_search_city_area'    => 'cityarea',
    'rewrite_search_category'     => 'category',
    'rewrite_search_user'         => 'user',
    'rewrite_search_pattern'      => 'pattern',
    'rewrite_cat_url'             => '{CATEGORIES}',
    'seo_url_search_prefix'       => '',
);
foreach ($searchNames as $k => $v) {
    osc_set_preference($k, $v);
}
osc_set_preference('subdomain_host', 'example.com');

/** Throw the shared View away, so each case starts with nothing exported. */
function viewReset()
{
    test_instance(View::class, null);
    $GLOBALS['__loads'] = array();
}

/** Build a search URL under a controlled request/view/subdomain state. */
function searchUrl($params, array $state = array())
{
    global $searchNames;
    osc_set_preference('rewriteEnabled', ($state['rewrite'] ?? false) ? '1' : '0');
    osc_set_preference('subdomain_type', $state['subdomain'] ?? '');
    $_GET = $state['request'] ?? array();
    Params::init();
    viewReset();
    foreach (($state['view'] ?? array()) as $key => $value) {
        View::getInstance()->_exportVariableToView($key, $value);
    }
    if ($state['onSubdomain'] ?? false) {
        View::getInstance()->_exportVariableToView('subdomain_slug', 'x');
    }
    foreach (($state['prefs'] ?? array()) as $k => $v) {
        osc_set_preference($k, $v);
    }
    $out = osc_search_url($params);
    if (isset($state['prefs'])) {
        foreach (array_keys($state['prefs']) as $k) {
            osc_set_preference($k, $k === 'rewrite_cat_url' ? '{CATEGORIES}' : '');
        }
        osc_set_preference('rewrite_search_url', 'search');
    }

    return $out;
}

require __DIR__ . '/../../fixtures/search-url-cases.php';

foreach (array('off' => $EXPECT_OFF, 'on' => $EXPECT_ON) as $mode => $expected) {
    $rw = ($mode === 'on');

    harness_section('search URLs, friendly URLs ' . $mode);
    foreach ($CASES as $label => $case) {
        $state            = $case[1];
        $state['rewrite'] = $rw;
        pin($label, $expected[$label], searchUrl($case[0], $state));
    }

    harness_section('subdomains, friendly URLs ' . $mode);
    foreach ($SUBDOMAIN as $label => $case) {
        $state            = $case[1];
        $state['rewrite'] = $rw;
        pin($label, $expected[$label], searchUrl($case[0], $state));
    }
}

/**
 * Walk a place list the way a theme does, but give up after $limit steps. A list
 * that is reloaded on every call never runs out, and a bare while() would hang
 * the run instead of failing it.
 */
function walk(callable $has, callable $read, $limit = 20)
{
    $out = array();
    while (count($out) < $limit && $has()) {
        $out[] = $read();
    }

    return $out;
}

harness_section('walking a place list');

// Each list is fetched once, on first use, and the walk resets itself at the end so
// a second loop over the same list starts again from the top.
viewReset();
$names = walk('osc_has_list_countries', static function () {
    return osc_list_country_name() . '/' . osc_list_country_code() . '/' . osc_list_country_items();
});
pin('every country, once', array('India/IN/9', 'Nepal/NP/2'), $names);
pin('the list was fetched once', array('countries'), $GLOBALS['__loads']);
$again = walk('osc_has_list_countries', 'osc_list_country_name');
pin('the walk starts again from the top', array('India', 'Nepal'), $again);
pin('and still only one fetch', array('countries'), $GLOBALS['__loads']);
pin('counting needs no second fetch', 2, osc_count_list_countries());

viewReset();
pin('counting on its own fetches the list', 2, osc_count_list_countries());
pin('that fetch happened', array('countries'), $GLOBALS['__loads']);

viewReset();
$regions = walk(static function () {
    return osc_has_list_regions('IN');
}, static function () {
    return osc_list_region_name() . '/' . osc_list_region_slug() . '/' . osc_list_region_id() . '/'
        . osc_list_region_items();
});
pin('every region of a country', array('Gujarat/gujarat/7/4'), $regions);
pin('the country was passed to the lookup', array('regions:IN'), $GLOBALS['__loads']);

viewReset();
pin('regions with no country asked use the wildcard', 1, osc_count_list_regions());
pin('and say so', array('regions:%%%%'), $GLOBALS['__loads']);

viewReset();
$cities = walk(static function () {
    return osc_has_list_cities(7);
}, static function () {
    return osc_list_city_name() . '/' . osc_list_city_slug() . '/' . osc_list_city_id() . '/'
        . osc_list_city_items();
});
pin('every city of a region', array('Surat/surat/11/3', 'Rajkot/rajkot/12/1'), $cities);
pin('the region was passed to the lookup', array('cities:7'), $GLOBALS['__loads']);
pin('counting cities needs no second fetch', 2, osc_count_list_cities(7));

viewReset();
pin('cities with no region asked use the wildcard', 2, osc_count_list_cities());
pin('and say so', array('cities:%%%%'), $GLOBALS['__loads']);

$GLOBALS['__finds'] = array();
$city = _aux_search_places()['sCity'];
_aux_search_find($city, 11, true);
_aux_search_find($city, 11, true);
pin('a web request looks a place up once', array('City:11'), $GLOBALS['__finds']);
$GLOBALS['__finds'] = array();
_aux_search_find($city, 11, false);
_aux_search_find($city, 11, false);
pin('the CLI worker asks every time', array('City:11', 'City:11'), $GLOBALS['__finds']);
$GLOBALS['__finds'] = array();
_aux_search_find($city, 11, true);
_aux_search_find(_aux_search_places()['sRegion'], 11, true);
_aux_search_find($city, 99, true);
_aux_search_find($city, 99, true);
pin(
    'a region is not taken for the city with its id, and a missing place is asked again',
    array('Region:11', 'City:99', 'City:99'),
    $GLOBALS['__finds']
);
$GLOBALS['__finds'] = array();
_aux_search_find($city, 13);
_aux_search_find($city, 13);
pin('on the command line nothing is remembered by default', array('City:13', 'City:13'), $GLOBALS['__finds']);

harness_section('a map area stays in the search URL');

pin('plain URL', 'http://example.com/index.php?page=search&sCategory=54&bbox=72.8,18.9,73.1,19.3', searchUrl(array('sCategory' => '54', 'bbox' => '72.8,18.9,73.1,19.3')));
pin('friendly URL', 'http://example.com/search/category,54/bbox,72.8,18.9,73.1,19.3', searchUrl(array('sCategory' => '54', 'bbox' => '72.8,18.9,73.1,19.3'), array('rewrite' => true)));

exit(harness_result());
