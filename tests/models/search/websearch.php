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
 * Characterization pins for the search page controller (CWebSearch).
 *
 * Runs the real constructor and doModel() against a seeded site, one request per
 * scenario, and records every view export and every hook/filter in the order they
 * happen. The recorded lists are compared with tests/fixtures/websearch-events.php, so a
 * refactor that changes an exported value, a hook argument or the order of either fails.
 *
 * A subclass records what the controller exports; a redirect or a 404 ends the scenario
 * instead of the process.
 *
 * Usage:  php tests/models/search/websearch.php [--write]   (standalone, own scratch database)
 *         php tests/run-models.php websearch         (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

// Held until the end, so the cache headers of a feed can still be sent.
ob_start();

$admin = scratchdb_session('osc_models_websearch');
harness_reset_container();

$GLOBALS['ws_events'] = array();

/** The real controller, recording its exports and how the request ended. */
final class WsSearch extends CWebSearch
{
    use StopsAtRedirect;

    public function redirectTo($url, $code = null)
    {
        $GLOBALS['ws_events'][] = 'redirect ' . ($code === null ? '302' : $code) . ' ' . $url;
        throw new TestRedirect((string) $url, (int) $code);
    }

    public function _exportVariableToView($key, $value)
    {
        $GLOBALS['ws_events'][] = 'export ' . $key . ' = ' . ws_describe($key, $value);
        parent::_exportVariableToView($key, $value);
    }

    public function do404()
    {
        $GLOBALS['ws_events'][] = '404';
        throw new TestRedirect('404', 404);
    }
}

// A theme with one page, which says when it is drawn.
mkdir(osc_themes_path() . 'wstheme');
file_put_contents(osc_themes_path() . 'wstheme/index.php', '');
file_put_contents(osc_themes_path() . 'wstheme/search.php', '<?php $GLOBALS["ws_events"][] = "render search.php";');

/**
 * A short, stable rendering of an exported value or hook argument.
 *
 * @param string $key
 * @param mixed  $value
 *
 * @return string
 */
function ws_describe(string $key, $value): string
{
    if ($key === 'items' && is_array($value)) {
        return 'items[' . implode(',', array_map(static fn ($r) => (int)($r['pk_i_id'] ?? 0), $value)) . ']';
    }
    if ($key === 'search_alert') {
        return is_string($value) && $value !== '' ? 'string(encrypted)' : describe($value);
    }
    if (is_object($value)) {
        return 'object(' . get_class($value) . ')';
    }

    return describe($value);
}

/**
 * The criteria, sort and paging a Search holds, from its toJson().
 *
 * @param \Search $search
 *
 * @return string
 */
function ws_search_state(\Search $search): string
{
    $j = json_decode($search->toJson(), true);

    return 'state(cats=' . implode(',', (array)$j['aCategories'])
        . ' pattern=' . ($j['withPattern'] ? $j['sPattern'] : '-')
        . ' conditions=' . count((array)$j['no_catched_conditions'])
        . ' order=' . $j['order_column'] . ' ' . $j['order_direction']
        . ' page=' . $j['limit_init'] . '+' . $j['results_per_page'] . ')';
}

/* ----------------------------------------------------------------------------
 * Hook spy: every name the search page fires, plus the ones its collaborators fire.
 * ------------------------------------------------------------------------- */
$GLOBALS['ws_backend'] = null;
foreach (array('before_search', 'search', 'after_search', 'feed', 'feed_atom', 'before_html', 'after_html', 'search_conditions') as $hookName) {
    osc_add_hook($hookName, static function (...$args) use ($hookName) {
        $parts = array();
        foreach ($args as $i => $arg) {
            if ($hookName === 'search_conditions' && $i === 0) {
                $arg = array_keys($arg);
            }
            $parts[] = ws_describe($hookName === 'feed_atom' ? 'items' : '', $arg);
        }
        if ($hookName === 'search_conditions') {
            // What the Search holds when listeners run: criteria, sort and page already set.
            $parts[] = ws_search_state($args[1]);
        }
        $GLOBALS['ws_events'][] = 'hook ' . $hookName . '(' . implode(', ', $parts) . ')';
    }, 1);
}
foreach (array('search_pattern', 'save_latest_searches_pattern', 'search_results', 'pre_show_items', 'rss_feed_item', 'template_candidates', 'response_cache_control') as $filterName) {
    osc_add_filter($filterName, static function ($content, ...$args) use ($filterName) {
        $parts = array(ws_describe($filterName === 'pre_show_items' ? 'items' : '', $content));
        foreach ($args as $i => $arg) {
            if ($filterName === 'search_results' && $i === 1) {
                $arg = array_keys($arg);
            }
            if ($filterName === 'rss_feed_item' && is_array($arg)) {
                $arg = (int)$arg['pk_i_id'];
            }
            $parts[] = ws_describe('', $arg);
        }
        if ($filterName === 'rss_feed_item') {
            $parts[0] = describe($content['title'] ?? null);
        }
        $GLOBALS['ws_events'][] = 'filter ' . $filterName . '(' . implode(', ', $parts) . ')';
        if ($filterName === 'search_results' && $GLOBALS['ws_backend'] !== null) {
            return $GLOBALS['ws_backend'];
        }

        return $content;
    }, 1);
}

// One entry per SQL statement the search builds, so a result served from the cache shows
// up as a request with no queries.
osc_add_filter('sql_search_conditions', static function ($conditions) {
    $GLOBALS['ws_events'][] = 'sql query';

    return $conditions;
}, 1);

/* ----------------------------------------------------------------------------
 * Fixture: three categories (one empty), a region and city, four items.
 * ------------------------------------------------------------------------- */
$prefix   = DB_TABLE_PREFIX;
$locale   = seed_locale($admin);
seed_currency($admin);
$country  = seed_country($admin, 'US', 'United States');
$region   = seed_region($admin, $country, 'Alpha');
$city     = seed_city($admin, $region, 'Aville', $country);
$catCars  = seed_category($admin, 'Cars', null, $locale);
$catBikes = seed_category($admin, 'Bikes', null, $locale);
$catEmpty = seed_category($admin, 'Boats', null, $locale);
$user     = seed_user($admin, 'seller', 'seller@example.test');

$items = array(
    seed_item($admin, $catCars, $user, 'Vintage Roadster', 5000.0, 1, 1, $locale, $country),
    seed_item($admin, $catCars, $user, 'Family Sedan', 12000.0, 1, 1, $locale, $country),
    seed_item($admin, $catCars, $user, 'Vintage Coupe', 9000.0, 1, 1, $locale, $country),
    seed_item($admin, $catBikes, $user, 'Racing Bike', 800.0, 1, 1, $locale, $country),
);
foreach ($items as $n => $id) {
    // Distinct dates, so date sorts are deterministic.
    $admin->query("UPDATE {$prefix}t_item SET dt_pub_date = DATE_SUB(NOW(), INTERVAL " . (10 - $n)
        . " DAY) WHERE pk_i_id = " . (int)$id);
    $admin->query("UPDATE {$prefix}t_item_location SET fk_i_region_id = $region, s_region = 'Alpha',"
        . " fk_i_city_id = $city, s_city = 'Aville' WHERE fk_i_item_id = " . (int)$id);
}
$admin->query("INSERT INTO {$prefix}t_slug_history (e_type, fk_i_id, fk_c_locale_code, s_slug, dt_date)"
    . " VALUES ('CATEGORY', $catCars, '$locale', 'old-cars', NOW())");

scratchdb_forget_cache();
test_instance(Category::class, null);

$basePrefs = array(
    'rewrite_cat_url'              => '{CATEGORIES}',
    'rewrite_search_url'           => 'search',
    'rewrite_search_country'       => 'country',
    'rewrite_search_region'        => 'region',
    'rewrite_search_city'          => 'city',
    'rewrite_search_city_area'     => 'cityarea',
    'rewrite_search_category'      => 'category',
    'rewrite_search_user'          => 'user',
    'rewrite_search_pattern'       => 'pattern',
    'seo_url_search_prefix'        => '',
    'defaultResultsPerPage@search' => '12',
    'maxResultsPerPage@search'     => '50',
    'defaultShowAs@search'         => 'list',
    'defaultOrderField@search'     => 'dt_pub_date',
    'defaultOrderType@search'      => '1',
    'save_latest_searches'         => '0',
    'num_rss_items'                => '50',
    'pageTitle'                    => 'Test site',
    'search_count_cap'             => '0',
    'theme'                        => 'wstheme',
    // The pattern path filters on the visitor's locale; the fixture is en_US.
    'language'                     => 'en_US',
);

/**
 * Run one request through CWebSearch and return what it did.
 *
 * @param string               $uri     REQUEST_URI without the leading slash
 * @param array<string,mixed>  $get     the request params the router would have set
 * @param array<string,string> $prefs   preference overrides
 *
 * @return string[]
 */
$run = static function (string $uri, array $get, array $prefs = array()) use ($basePrefs): array {
    foreach (array_merge($basePrefs, array('rewriteEnabled' => '0'), $prefs) as $k => $v) {
        Preference::getInstance()->set($k, $v);
    }
    test_instance(Search::class, null);
    test_instance(View::class, null);
    $upgrades = new ReflectionProperty(\mindstellar\billing\ItemUpgradeStore::class, 'primed');
    $upgrades->setValue(null, array());
    unset($GLOBALS['osc_response_cacheable']);
    header_remove();

    $_GET                    = $get;
    $_POST                   = array();
    $_SERVER['REQUEST_URI']  = '/' . $uri;
    $_SERVER['HTTP_HOST']    = 'localhost';
    Params::init();
    test_instance(WebThemes::class, null);
    WebThemes::init();

    $GLOBALS['ws_events'] = array();
    ob_start();
    try {
        (new WsSearch())->doModel();
        $GLOBALS['ws_events'][] = 'end';
    } catch (TestRedirect $e) {
        // recorded where it was thrown
    } finally {
        $out = ob_get_clean();
    }
    if ($out !== '') {
        $GLOBALS['ws_events'][] = 'output ' . (strpos($out, '<rss') !== false
                ? 'rss items=' . substr_count($out, '<item>')
                : strlen($out) . ' bytes');
    }
    if (!empty($GLOBALS['osc_response_cacheable'])) {
        $GLOBALS['ws_events'][] = 'marked cacheable';
    }
    if ($upgrades->getValue() !== array()) {
        $GLOBALS['ws_events'][] = 'upgrades read in one go: items[' . implode(',', array_keys($upgrades->getValue())) . ']';
    }

    return $GLOBALS['ws_events'];
};

$scenarios = array(
    // rewrite off: the constructor leaves index.php URLs alone
    'category, rewrite off'              => array('index.php?page=search&sCategory=' . $catCars, array('page' => 'search', 'sCategory' => (string)$catCars)),
    'pattern, sort, page, show-as'       => array(
        'index.php?page=search&sPattern=vintage&sOrder=i_price&iOrderType=asc&iPage=1&iPagesize=1&sShowAs=gallery',
        array('page' => 'search', 'sPattern' => 'vintage', 'sOrder' => 'i_price', 'iOrderType' => 'asc', 'iPage' => '1', 'iPagesize' => '1', 'sShowAs' => 'gallery'),
    ),
    'page 2 of 2'                        => array(
        'index.php?page=search&sCategory=' . $catCars . '&iPage=2&iPagesize=2',
        array('page' => 'search', 'sCategory' => (string)$catCars, 'iPage' => '2', 'iPagesize' => '2'),
    ),
    'page size over the cap'             => array(
        'index.php?page=search&iPagesize=99',
        array('page' => 'search', 'iPagesize' => '99'),
    ),
    'page past the end'                  => array(
        'index.php?page=search&sCategory=' . $catCars . '&iPage=5',
        array('page' => 'search', 'sCategory' => (string)$catCars, 'iPage' => '5'),
    ),
    'relevance without a pattern'        => array(
        'index.php?page=search&sOrder=relevance&iOrderType=desc&sShowAs=bogus',
        array('page' => 'search', 'sOrder' => 'relevance', 'iOrderType' => 'desc', 'sShowAs' => 'bogus'),
    ),
    'bad order, bad order type'          => array(
        'index.php?page=search&sOrder=s_secret&iOrderType=sideways',
        array('page' => 'search', 'sOrder' => 's_secret', 'iOrderType' => 'sideways'),
    ),
    'location names, price, pic'         => array(
        'index.php?page=search&sCountry=US&sRegion=' . $region . '&sCity=' . $city . '&sPriceMin=100&sPriceMax=20000',
        array('page' => 'search', 'sCountry' => 'US', 'sRegion' => (string)$region, 'sCity' => (string)$city, 'sPriceMin' => '100', 'sPriceMax' => '20000'),
    ),
    'empty refined search'               => array('index.php?page=search&sPattern=zzznomatch', array('page' => 'search', 'sPattern' => 'zzznomatch')),
    'empty browse page'                  => array('index.php?page=search&sCategory=' . $catEmpty, array('page' => 'search', 'sCategory' => (string)$catEmpty)),
    'unknown category'                   => array('index.php?page=search&sCategory=nosuch', array('page' => 'search', 'sCategory' => 'nosuch')),
    'non-canonical URL redirects'        => array('index.php?page=search&sPattern=bike&sCategory=' . $catBikes, array('page' => 'search', 'sCategory' => (string)$catBikes, 'sPattern' => 'bike')),
    'rss feed'                           => array('index.php?page=search&sCategory=' . $catCars . '&sFeed=rss', array('page' => 'search', 'sCategory' => (string)$catCars, 'sFeed' => 'rss')),
    'named feed'                         => array('index.php?page=search&sFeed=atom', array('page' => 'search', 'sFeed' => 'atom')),
    'unknown feed type is a 404'         => array('index.php?page=search&sFeed=bogus', array('page' => 'search', 'sFeed' => 'bogus')),
    'latest searches saved on page 1'    => array('index.php?page=search&sPattern=bike', array('page' => 'search', 'sPattern' => 'bike'), array('save_latest_searches' => '1')),
    // rewrite on: the constructor parses the friendly URI
    'friendly search params'             => array('search/pattern,vintage/category,' . $catCars, array('page' => 'search', 'sParams' => 'pattern,vintage/category,' . $catCars), array('rewriteEnabled' => '1')),
    'friendly custom-field params'       => array('search/meta7,red/meta8-from,3', array('page' => 'search', 'sParams' => 'meta7,red/meta8-from,3'), array('rewriteEnabled' => '1')),
    'friendly category'                  => array('cars', array('page' => 'search', 'sCategory' => 'cars'), array('rewriteEnabled' => '1')),
    'friendly category page 2'           => array('cars/2', array('page' => 'search', 'sCategory' => 'cars'), array('rewriteEnabled' => '1')),
    'friendly category page 1 redirects' => array('cars/1', array('page' => 'search', 'sCategory' => 'cars'), array('rewriteEnabled' => '1')),
    'friendly nested category path'      => array('vehicles/cars', array('page' => 'search', 'sCategory' => 'vehicles/cars'), array('rewriteEnabled' => '1')),
    'bare slug, no sCategory'            => array('bikes', array('page' => 'search'), array('rewriteEnabled' => '1')),
    'unknown slug'                       => array('nosuch', array('page' => 'search'), array('rewriteEnabled' => '1')),
    'old category slug'                  => array('old-cars', array('page' => 'search', 'sCategory' => 'old-cars'), array('rewriteEnabled' => '1')),
    'friendly region'                    => array('cars_alpha-r' . $region, array('page' => 'search'), array('rewriteEnabled' => '1')),
    'friendly city'                      => array('aville-c' . $city, array('page' => 'search', 'sCategory' => 'x'), array('rewriteEnabled' => '1')),
    'unknown region id'                  => array('alpha-r99999', array('page' => 'search'), array('rewriteEnabled' => '1')),
    'unknown city id'                    => array('aville-c99999', array('page' => 'search'), array('rewriteEnabled' => '1')),
    'numeric uri'                        => array('2', array('page' => 'search'), array('rewriteEnabled' => '1')),
    'feed uri'                           => array('feed', array('page' => 'search', 'sFeed' => ''), array('rewriteEnabled' => '1')),
    'bare search with query string'      => array('search?sPattern=x', array('page' => 'search', 'sPattern' => 'x'), array('rewriteEnabled' => '1')),
    'braces in the keyword redirect'     => array('search/pattern,{bike}', array('page' => 'search', 'sParams' => 'pattern,{bike}'), array('rewriteEnabled' => '1')),
    'braces only redirect to search'     => array('search/pattern,{}', array('page' => 'search', 'sParams' => 'pattern,{}'), array('rewriteEnabled' => '1')),
    'a slash in the keyword redirects'   => array('search?sPattern=road/bike', array('page' => 'search', 'sPattern' => 'road/bike'), array('rewriteEnabled' => '1')),
    'braces, rewrite off'                => array('index.php?page=search&sPattern={bike}', array('page' => 'search', 'sPattern' => '{bike}')),
    'count capped: total is the cap'     => array(
        'index.php?page=search&sCategory=' . $catCars . '&iPagesize=1',
        array('page' => 'search', 'sCategory' => (string)$catCars, 'iPagesize' => '1'),
        array('search_count_cap' => '2'),
    ),
    'count capped: a page past the cap shows its rows' => array(
        'index.php?page=search&sCategory=' . $catCars . '&iPage=3&iPagesize=1',
        array('page' => 'search', 'sCategory' => (string)$catCars, 'iPage' => '3', 'iPagesize' => '1'),
        array('search_count_cap' => '2'),
    ),
    'theme param from a visitor redirects' => array('search/pattern,bike?theme=bender', array('page' => 'search', 'sParams' => 'pattern,bike', 'theme' => 'bender'), array('rewriteEnabled' => '1')),
);

$actual = array();
foreach ($scenarios as $label => $s) {
    $actual[$label] = $run($s[0], $s[1], $s[2] ?? array());
}

// An admin's ?theme= preview is not redirected; Session keeps writes in memory, unstarted.
$sessionStarted = new ReflectionProperty('Session', 'started');
if (PHP_VERSION_ID < 80100) {
    $sessionStarted->setAccessible(true);
}
$wasStarted = $sessionStarted->getValue(Session::getInstance());
$sessionStarted->setValue(Session::getInstance(), true);
Session::getInstance()->_set('adminId', '1');
$actual['theme preview by an admin is not redirected'] = $run('search/pattern,bike?theme=bender', array('page' => 'search', 'sParams' => 'pattern,bike', 'theme' => 'bender'), array('rewriteEnabled' => '1'));
Session::getInstance()->_drop('adminId');
$sessionStarted->setValue(Session::getInstance(), $wasStarted);

// A backend answering search_results takes over: core's search and cache are skipped.
$GLOBALS['ws_backend'] = array('items' => array(array('pk_i_id' => $items[3])), 'total' => 7);
$actual['search_results backend answers'] = $run('index.php?page=search&sPattern=bike', array('page' => 'search', 'sPattern' => 'bike'));
$GLOBALS['ws_backend'] = null;

// The same search twice is answered from the cache; a bumped search generation recomputes it.
$cacheUri = 'index.php?page=search&sCategory=' . $catBikes . '&iPagesize=3';
$cacheGet = array('page' => 'search', 'sCategory' => (string)$catBikes, 'iPagesize' => '3');
$actual['cache: first run queries']        = $run($cacheUri, $cacheGet);
$actual['cache: repeat is served cached']  = $run($cacheUri, $cacheGet);
osc_invalidate_search_cache();
$actual['cache: new generation recomputes'] = $run($cacheUri, $cacheGet);

$latest = (int)$admin->query("SELECT COUNT(*) AS n FROM {$prefix}t_latest_searches")->fetch_assoc()['n'];

$fixture = __DIR__ . '/../../fixtures/websearch-events.php';
$ids     = array('cars' => $catCars, 'bikes' => $catBikes, 'boats' => $catEmpty, 'region' => $region, 'city' => $city, 'items' => $items);

if (in_array('--write', $argv ?? array(), true)) {
    file_put_contents($fixture, "<?php\n\n// Generated by: php tests/models/search/websearch.php --write\nreturn "
        . var_export(array('ids' => $ids, 'events' => $actual, 'latest_searches' => $latest), true) . ";\n");
    echo "wrote tests/fixtures/websearch-events.php\n";
}

$expected = require $fixture;

harness_section('websearch: fixture ids');
pin('the seeded ids are the ones the fixture was written with', $expected['ids'], $ids);

harness_section('websearch: exports and hooks per request');
foreach ($actual as $label => $events) {
    pin($label, $expected['events'][$label] ?? null, $events);
    if (($expected['events'][$label] ?? null) !== $events) {
        $want = $expected['events'][$label] ?? array();
        foreach (array_keys($want + $events) as $i) {
            if (($want[$i] ?? null) !== ($events[$i] ?? null)) {
                echo '        first difference at #' . $i . ': expected ' . describe($want[$i] ?? null)
                    . "\n                                 got " . describe($events[$i] ?? null) . "\n";
                break;
            }
        }
    }
}
pin('no scenario was added or dropped', array_keys($expected['events']), array_keys($actual));

harness_section('websearch: result cache');
$queries = static fn (array $events): int => count(array_keys($events, 'sql query', true));
check('the first run queries the database', $queries($actual['cache: first run queries']) > 0);
pin('the repeat runs no query', 0, $queries($actual['cache: repeat is served cached']));
check(
    'the repeat exports the same items',
    in_array('export items = items[4]', $actual['cache: repeat is served cached'], true)
);
pin(
    'after osc_invalidate_search_cache() the search runs again: the rows and the total',
    2,
    $queries($actual['cache: new generation recomputes'])
);

pin('page 2 reuses the total page 1 counted: only its rows are read', 1, $queries($actual['page 2 of 2']));

harness_section('websearch: side effects');
pin('latest searches: one row from the page-1 pattern search', $expected['latest_searches'], $latest);

exit(harness_result());

/* file end: ./tests/models/search/websearch.php */
