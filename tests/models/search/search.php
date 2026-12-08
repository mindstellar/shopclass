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
 * Characterization pins for the Search model (P6 step S1).
 *
 * Search is a stateful SQL-string assembler, and the migration keeps it that way
 * — the conversion parameterizes the values it inlines rather than rewriting it
 * onto the query builder. This file captures the observable contract that
 * conversion must preserve: what a search returns for a matrix of realistic
 * filters, the total counts, the sort orders, and the serialized-alert
 * round-trip that lets an old t_alerts row keep working.
 *
 * The bootstrap mirrors tests/models/listing/item.php: doSearch reaches
 * Item::extendData, which pulls in the cache, locale and hook helpers, so the
 * real helper files are required (idempotent) with guarded stand-ins for the
 * hDefines helpers that a model test cannot load.
 *
 * Usage:  php tests/models/search/search.php          (standalone, own scratch database)
 *         php tests/run-models.php search      (as part of the suite)
 */

require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';

$admin = scratchdb_session('osc_models_search');

if (!defined('OSC_CACHE_TTL')) {
    define('OSC_CACHE_TTL', 60);
}
if (!defined('WEB_PATH')) {
    define('WEB_PATH', 'http://localhost/');
}
if (!defined('PLUGINS_PATH')) {
    define('PLUGINS_PATH', ABS_PATH . 'oc-content/plugins/');
}
if (!defined('OC_ADMIN')) {
    define('OC_ADMIN', false);
}
if (!defined('DEMO')) {
    define('DEMO', true);
}
if (!function_exists('osc_base_url')) {
    function osc_base_url($with_index = false)
    {
        return WEB_PATH . ($with_index ? 'index.php' : '');
    }
}
if (!function_exists('osc_plugins_path')) {
    function osc_plugins_path()
    {
        return PLUGINS_PATH;
    }
}
require_once ABS_PATH . 'oc-includes/osclass/helpers/hPlugins.php';
// After hPlugins.php, so stubs.php's guarded osc_run_hook()/osc_apply_filter() stand-ins
// stay out of the way and only __() (hTranslations.php is never loaded here) is filled in.
require_once __DIR__ . '/../../lib/stubs.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hPreference.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hLocale.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hCache.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hUsers.php';
require_once ABS_PATH . 'oc-includes/osclass/utils.php';

$prefix = DB_TABLE_PREFIX;

/* ----------------------------------------------------------------------------
 * Fixture: two categories, two locations, five items with a range of prices,
 * premium flags and a searchable pattern in their descriptions.
 * ------------------------------------------------------------------------- */
$locale   = seed_locale($admin);
$country  = seed_country($admin, 'US', 'United States');
$regionA  = seed_region($admin, $country, 'Alpha');
$regionB  = seed_region($admin, $country, 'Beta');
$cityA    = seed_city($admin, $regionA, 'Aville');
$cityB    = seed_city($admin, $regionB, 'Bville');
seed_currency($admin);
$catCars  = seed_category($admin, 'Cars', null, $locale);
$catBikes = seed_category($admin, 'Bikes', null, $locale);
$user     = seed_user($admin, 'seller', 'seller@example.test');

/**
 * Seed an active, enabled item with a title/description, price, category and a
 * location that matches its region/city, plus a stats row. Returns the id.
 */
$mkItem = static function (
    string $title,
    int $category,
    float $price,
    int $premium,
    int $regionId,
    int $cityId,
    string $regionName,
    string $cityName
) use ($admin, $prefix, $locale, $country, $user): int {
    $id = seed_exec(
        $admin,
        "INSERT INTO {$prefix}t_item
         (fk_i_user_id, fk_i_category_id, dt_pub_date, dt_mod_date, f_price, i_price,
          fk_c_currency_code, s_contact_name, s_contact_email, s_ip, b_premium,
          b_enabled, b_active, b_spam, s_secret, dt_expiration)
         VALUES (?, ?, NOW(), NOW(), ?, ?, 'USD', 'Seller', 'seller@example.test',
                 '127.0.0.1', ?, 1, 1, 0, ?, DATE_ADD(NOW(), INTERVAL 30 DAY))",
        'iidiis',
        array($user, $category, $price, (int)round($price * 1000000), $premium, 'sec' . $title)
    );
    seed_exec(
        $admin,
        "INSERT INTO {$prefix}t_item_description (fk_i_item_id, fk_c_locale_code, s_title, s_description)
         VALUES (?, ?, ?, ?)",
        'isss',
        array($id, $locale, $title, $title . ' body vintage collectible')
    );
    seed_exec(
        $admin,
        "INSERT INTO {$prefix}t_item_location
         (fk_i_item_id, fk_c_country_code, s_country, fk_i_region_id, s_region, fk_i_city_id, s_city)
         VALUES (?, ?, 'United States', ?, ?, ?, ?)",
        'isisss',
        array($id, $country, $regionId, $regionName, $cityId, $cityName)
    );
    seed_exec(
        $admin,
        "INSERT INTO {$prefix}t_item_stats (fk_i_item_id, dt_date) VALUES (?, CURDATE())",
        'i',
        array($id)
    );

    return $id;
};

$car1 = $mkItem('Red Roadster', $catCars, 5000.0, 0, $regionA, $cityA, 'Alpha', 'Aville');
$car2 = $mkItem('Blue Sedan', $catCars, 12000.0, 1, $regionA, $cityA, 'Alpha', 'Aville');
$bike1 = $mkItem('Mountain Bike', $catBikes, 800.0, 0, $regionB, $cityB, 'Beta', 'Bville');
$bike2 = $mkItem('Racing Bike', $catBikes, 2500.0, 1, $regionB, $cityB, 'Beta', 'Bville');
$car3 = $mkItem('Green Coupe', $catCars, 9000.0, 0, $regionB, $cityB, 'Beta', 'Bville');

/*
 * addCategory() resolves through the Category singleton's in-memory tree, which
 * is built once per process. Under the suite runner an earlier model file has
 * already built it against a different fixture, so reset the singleton and flush
 * the request cache here — standalone this is a harmless no-op, but it lets the
 * category-filtered pins below see this file's own categories.
 */
if (class_exists('mindstellar\\cache\\CacheManager')) {
    \mindstellar\cache\CacheManager::getInstance()->flush();
}
$searchCategoryReset = new ReflectionProperty('Category', 'instance');
if (PHP_VERSION_ID < 80100) {
    $searchCategoryReset->setAccessible(true);
}
$searchCategoryReset->setValue(null, null);

/** Collect the pk_i_id column from a doSearch result. */
$ids = static function (array $rows): array {
    return array_map('intval', array_column($rows, 'pk_i_id'));
};
$sorted = static function (array $a): array {
    sort($a);
    return $a;
};

/* ----------------------------------------------------------------------------
 * Surface (C2).
 * ------------------------------------------------------------------------- */
harness_section('Search: public surface');

$s = Search::getInstance();
check('Search still extends DAO', is_subclass_of('Search', 'DAO'));
check('$s->dao is a live DBCommandClass (C5)', $s->dao instanceof DBCommandClass);
pin('table name is unchanged', $prefix . 't_item', $s->getTableName());
pin('doSearch signature is unchanged', 'public doSearch($extended = true, $count = true)', harness_method_signature('Search', 'doSearch'));
pin('addPattern signature is unchanged', 'public addPattern($pattern)', harness_method_signature('Search', 'addPattern'));
pin('setJsonAlert signature is unchanged', 'public setJsonAlert($aData)', harness_method_signature('Search', 'setJsonAlert'));
pin(
    'the sort-column allowlist only gained distance',
    array('i_price', 'dt_pub_date', 'dt_expiration', 'relevance', 'distance'),
    Search::getAllowedColumnsForSorting()
);

/* ----------------------------------------------------------------------------
 * Unfiltered search — every active item.
 * ------------------------------------------------------------------------- */
harness_section('Search: unfiltered');

$s = new Search();
$all = $s->doSearch();
pin('an unfiltered search returns all five active items', 5, count($all));
check('every row is all-strings (C4)', all_values_string(array_diff_key($all[0], array('locale' => 1, 'category' => 1))));

$s = new Search();
$s->doSearch();
pin('total_results counts every match', 5, (int)$s->count());

/* ----------------------------------------------------------------------------
 * Filter by category.
 * ------------------------------------------------------------------------- */
harness_section('Search: by category');

$s = new Search();
$s->addCategory($catCars);
$cars = $s->doSearch();
pin('a category filter returns only its items', $sorted(array($car1, $car2, $car3)), $sorted($ids($cars)));

$s = new Search();
$s->addCategory($catBikes);
pin('the other category returns its own', $sorted(array($bike1, $bike2)), $sorted($ids($s->doSearch())));

/* ----------------------------------------------------------------------------
 * Filter by price range.
 * ------------------------------------------------------------------------- */
harness_section('Search: by price range');

$s = new Search();
$s->priceRange(1000, 6000);
pin('a price range returns only items inside it', $sorted(array($car1, $bike2)), $sorted($ids($s->doSearch())));

$s = new Search();
$s->priceRange(10000, null);
pin('an open-topped range returns the dear items', $sorted(array($car2)), $sorted($ids($s->doSearch())));

/* ----------------------------------------------------------------------------
 * Filter by pattern (this is the LIKE path — wildcard behaviour matters).
 * ------------------------------------------------------------------------- */
harness_section('Search: by pattern');

/* The pattern path runs a FULLTEXT MATCH ... AGAINST. Whether a given word
 * matches depends on the server's FULLTEXT index and token settings, so this
 * pins the behaviour the conversion must preserve — the path is exercised, is
 * safe against a quote in the pattern, and returns a well-formed result — rather
 * than an exact match count that would over-fit one MySQL build. The conversion
 * changes how the pattern value reaches the SQL, not what MATCH matches. */
$s = new Search();
$s->addPattern('collectible');
$patResult = $s->doSearch();
check('a pattern search returns a well-formed array', is_array($patResult));

$s = new Search();
$s->addPattern("qu'ote");
check('a pattern containing a quote is safe and returns an array', is_array($s->doSearch()));

$s = new Search();
$s->addPattern('%wild_card%');
check('a pattern with SQL wildcard characters is safe', is_array($s->doSearch()));

/* The pattern path joins t_item_description and filters on the current user
 * locale; the fixtures are en_US, so pin that locale for the content assertions
 * below (osc_current_user_locale() reads this cookie). */
$_COOKIE['oc_userLocale'] = 'en_US';

/* Query preprocessing: a multi-word pattern requires every term (AND), not any
 * term (MySQL's default OR). "Mountain Bike" must not drag in "Racing Bike". */
$s = new Search();
$s->addPattern('Mountain Bike');
pin('a multi-word pattern requires all terms', array($bike1), $sorted($ids($s->doSearch())));

/* Prefix recall: a partial word matches by prefix (+word*). */
$s = new Search();
$s->addPattern('Roadst');
pin('a partial word matches by prefix', array($car1), $sorted($ids($s->doSearch())));

/* Exclusion: a -term removes matches. */
$s = new Search();
$s->addPattern('Bike -Racing');
pin('a -term excludes its matches', array($bike1), $sorted($ids($s->doSearch())));

/* Quoted phrase: "two words" matches the phrase, not the two words apart. */
$s = new Search();
$s->addPattern('"Racing Bike"');
pin('a quoted phrase matches the phrase', array($bike2), $sorted($ids($s->doSearch())));

/* Short-term fallback: a term below the FULLTEXT min token size (3) would match
 * nothing in InnoDB, so it routes to a substring LIKE — "se" finds "Sedan". */
$s = new Search();
$s->addPattern('se');
pin('a below-min-length term falls back to substring match', array($car2), $sorted($ids($s->doSearch())));

/* ----------------------------------------------------------------------------
 * With photos: each listing once, however many photos or joined rows it has.
 * ------------------------------------------------------------------------- */
harness_section('Search: with photos');

seed_photo($admin, $car1, array('s_name' => 'a', 's_path' => '/a.jpg'));
seed_photo($admin, $car1, array('s_name' => 'b', 's_path' => '/b.jpg'));
seed_photo($admin, $car3, array('s_name' => 'c', 's_extension' => 'png', 's_content_type' => 'image/png', 's_path' => '/c.png'));
seed_photo($admin, $bike1, array('s_name' => 'd', 's_extension' => 'pdf', 's_content_type' => 'application/pdf', 's_path' => '/d.pdf'));
// An image of another owner type whose id matches a listing without photos.
$admin->query("INSERT INTO {$prefix}t_resource (s_owner_type, i_owner_id, s_name, s_extension, s_content_type, s_path, dt_created) VALUES ('user', $car2, 'u', 'jpg', 'image/jpeg', '/u.jpg', NOW())");
$s = new Search();
$s->withPicture(true);
pin('only listings with an image, each once', array($car1, $car3), $sorted($ids($s->doSearch())));
pin('and the count agrees', 2, $s->count());
$s = new Search();
$s->withPicture(true);
$s->addJoinTable('photos', $prefix . 't_resource AS r2', "r2.s_owner_type = 'item' AND r2.i_owner_id = " . $prefix . 't_item.pk_i_id', 'LEFT');
pin('a plugin join that repeats a listing still lists it once', array($car1, $car3), $sorted($ids($s->doSearch())));

/* ----------------------------------------------------------------------------
 * Premium only.
 * ------------------------------------------------------------------------- */
harness_section('Search: count() reads only the total');
$s = new Search();
$s->addCategory($catCars);
pin('count() before a search runs the COUNT alone, not the rows as well', 1, harness_query_count(static fn () => $s->count()));
\mindstellar\cache\CacheGroup::invalidate('search');
$cached = static function (string $order, ?array $price = null): Search {
    $s = new Search();
    $s->addCategory($GLOBALS['catCarsForCount']);
    $s->order($order, 'ASC');
    if ($price !== null) {
        $s->priceRange(...$price);
    }

    return $s;
};
$GLOBALS['catCarsForCount'] = $catCars;
$first = $cached('dt_pub_date')->countMatches(true);
$priceTotal = null;
pin('another sort reuses the cached total, with no query', array($first, 0), array(
    &$priceTotal,
    harness_query_count(static function () use ($cached, &$priceTotal): void {
        $priceTotal = $cached('i_price')->countMatches(true);
    }),
));
check('another price range gets its own total', $cached('dt_pub_date', array(1000, 6000))->countMatches(true) !== $first);

harness_section('Search: premium');

$s = new Search();
$premiums = $s->getPremiums(10);
pin('getPremiums returns the premium items', $sorted(array($car2, $bike2)), $sorted($ids($premiums)));
$premiumSql = new ReflectionMethod(Search::class, 'makeSQLPremium');
if (PHP_VERSION_ID < 80100) {
    $premiumSql->setAccessible(true);
}
check('the order is a seeded RAND(), not a fresh one', (bool) preg_match('/ORDER BY RAND\(\d+\)/', (string) $premiumSql->invoke(new Search(), 2)));
pin('and holds between calls, so the page can be cached', $ids($premiums), $ids((new Search())->getPremiums(10)));
\mindstellar\cache\CacheGroup::invalidate('search');
$coldPremiums = harness_query_count(static fn () => (new Search())->getPremiums(10));
$warmPremiums = harness_query_count(static fn () => (new Search())->getPremiums(10));
pin('within the rotation the rows come from the cache: one query fewer', 1, $coldPremiums - $warmPremiums);
foreach (array('activate_item', 'deactivate_item', 'item_premium_on', 'item_premium_off') as $statusHook) {
    osc_run_hook($statusHook, $car2);
    pin('a listing change through ' . $statusHook . ' reads the featured rows again', $coldPremiums, harness_query_count(static fn () => (new Search())->getPremiums(10)));
}

/* ----------------------------------------------------------------------------
 * Sorting.
 * ------------------------------------------------------------------------- */
harness_section('Search: sorting');

$s = new Search();
$s->order('i_price', 'ASC');
$byPriceAsc = $ids($s->doSearch());
pin('sort by price ascending puts the cheapest first', $bike1, $byPriceAsc[0]);
pin('and the dearest last', $car2, $byPriceAsc[count($byPriceAsc) - 1]);

$s = new Search();
$s->order('i_price', 'DESC');
pin('sort by price descending puts the dearest first', $car2, $ids($s->doSearch())[0]);

harness_section('Search: orderBy and addCondition');

$s = new Search();
$s->orderBy(array(array('i_price', 'DESC'), array('pk_i_id', 'ASC')));
pin('orderBy orders by several columns, each in its direction', $car2, $ids($s->doSearch())[0]);
$rec = json_decode($s->toJson(), true);
pin('and records the order as order() would', array($prefix . 't_item.i_price DESC, ' . $prefix . 't_item.pk_i_id', 'ASC'), array($rec['order_column'], $rec['order_direction']));
$refused = static function (callable $fn): string {
    try {
        $fn();
    } catch (InvalidArgumentException $e) {
        return 'refused';
    }

    return 'accepted';
};
pin('orderBy refuses a column outside its list, a bad direction and nothing at all', array('refused', 'refused', 'refused'), array(
    $refused(static fn () => (new Search())->orderBy(array(array('s_secret', 'ASC')))),
    $refused(static fn () => (new Search())->orderBy(array(array('pk_i_id', 'ASC; DROP')))),
    $refused(static fn () => (new Search())->orderBy(array())),
));

$s = new Search();
$s->addCondition($prefix . 't_item.i_price >= ? AND ' . $prefix . 't_item.pk_i_id <> ?', array(0, $bike1));
$found = $ids($s->doSearch());
pin('addCondition inlines its values', array(4, false), array(count($found), in_array((int)$bike1, $found, true)));
$rec = json_decode($s->toJson(), true);
pin('as typed SQL text', array($prefix . 't_item.i_price >= 0 AND ' . $prefix . 't_item.pk_i_id <> ' . $bike1), $rec['no_catched_conditions']);
$s = new Search();
$s->addCondition($prefix . 't_item.dt_pub_date < ?', array("2026-01-01' OR '1'='1"));
pin('a string is escaped and quoted', 0, count($s->doSearch()));
pin('addCondition refuses quotes in the SQL, a count that does not match, and an array value', array('refused', 'refused', 'refused'), array(
    $refused(static fn () => (new Search())->addCondition("pk_i_id = '1'")),
    $refused(static fn () => (new Search())->addCondition('pk_i_id = ? AND pk_i_id = ?', array(1))),
    $refused(static fn () => (new Search())->addCondition('pk_i_id IN (?)', array(array(1, 2)))),
));
pin('addCondition refuses backticks and comment markers in the SQL', array('refused', 'refused', 'refused', 'refused'), array(
    $refused(static fn () => (new Search())->addCondition('`pk_i_id` = ?', array(1))),
    $refused(static fn () => (new Search())->addCondition('pk_i_id = ? -- ?', array(1, 2))),
    $refused(static fn () => (new Search())->addCondition('pk_i_id = ? # ?', array(1, 2))),
    $refused(static fn () => (new Search())->addCondition('pk_i_id = ? /* ? */', array(1, 2))),
));

/* ----------------------------------------------------------------------------
 * Pagination (offset and count differ so a swap would fail).
 * ------------------------------------------------------------------------- */
harness_section('Search: pagination');

$s = new Search();
$s->order('i_price', 'ASC');
$s->page(0, 2);
$firstPage = $ids($s->doSearch());
pin('the first page holds the two cheapest', array($bike1, $bike2), $firstPage);

$s = new Search();
$s->order('i_price', 'ASC');
$s->page(1, 2);
$secondPage = $ids($s->doSearch());
pin('the second page holds the next two', array($car1, $car3), $secondPage);

/* ----------------------------------------------------------------------------
 * The serialized-alert round-trip (the compat boundary with t_alerts).
 * ------------------------------------------------------------------------- */
harness_section('Search: toJson / setJsonAlert round-trip');

$src = new Search();
$src->addCategory($catCars);
$src->priceRange(1000, 20000);
$src->order('i_price', 'ASC');
$blob = $src->toJson();
check('toJson produces a non-empty JSON string', is_string($blob) && strlen($blob) > 0);

$decoded = json_decode($blob, true);
check('the JSON decodes to an array', is_array($decoded));

$revived = new Search();
$revived->setJsonAlert($decoded);
$revivedIds = $sorted($ids($revived->doSearch()));
pin('a search revived from its own serialized form returns the same items', $sorted(array($car1, $car2, $car3)), $revivedIds);

/* toJson serialises the raw pattern, not the escaped/quoted sPattern: an alert is
 * a criteria record and setJsonAlert() re-escapes on replay, so the escaped form
 * escaped it twice and shifted the matched set. "se" routes to the LIKE fallback,
 * where the stray quotes would otherwise survive into LIKE '%…%'. */
$patSrc  = new Search();
$patSrc->addPattern('se');
$patBlob = json_decode($patSrc->toJson(), true);
pin('toJson serialises the unescaped pattern', 'se', $patBlob['sPattern']);

$patRevived = new Search();
$patRevived->setJsonAlert($patBlob);
pin(
    'a replayed pattern alert matches the same items as when saved',
    $sorted($ids($patSrc->doSearch())),
    $sorted($ids($patRevived->doSearch()))
);

// A pre-fix alert stored its pattern escaped ("'se'"); reviving it must strip the
// legacy layer instead of double-escaping, so it matches the same items as the raw
// pattern. Same blob, only sPattern swapped to the old escaped form.
$legacyPatBlob             = $patBlob;
$legacyPatBlob['sPattern'] = "'se'";
$legacyPatRevived          = new Search();
$legacyPatRevived->setJsonAlert($legacyPatBlob);
pin(
    'a legacy escaped alert pattern revives to the same items as the raw pattern',
    $sorted($ids($patSrc->doSearch())),
    $sorted($ids($legacyPatRevived->doSearch()))
);

/* C1: the alert cron reuses ONE Search (newInstance is a singleton) and replays each
 * stored alert through setJsonAlert(). A keyword-less alert restored after a keyword
 * one must not inherit its pattern — otherwise it silently matches nothing. */
$kwSrc = new Search();
$kwSrc->addPattern('zzz-no-such-keyword');
$kwBlob = json_decode($kwSrc->toJson(), true);

$catSrc = new Search();
$catSrc->addCategory($catCars);
$catBlob = json_decode($catSrc->toJson(), true);
pin('a category-only alert serialises a null pattern', null, $catBlob['sPattern']);

$shared = new Search();
$shared->setJsonAlert($kwBlob);
$shared->doSearch();
$shared->setJsonAlert($catBlob);
pin(
    'a keyword-less alert replayed after a keyword alert on the same Search is not poisoned',
    $sorted(array($car1, $car2, $car3)),
    $sorted($ids($shared->doSearch()))
);

/* ----------------------------------------------------------------------------
 * Secondary execution paths that were routed off the legacy query layer.
 * ------------------------------------------------------------------------- */
harness_section('Search: countAll and listCityAreas');

$s = new Search();
pin('countAll returns the unfiltered total as a string', '5', (string)$s->countAll());

$s = new Search();
check('listCityAreas returns a well-formed array', is_array($s->listCityAreas(null, '>=', 'items DESC')));

/* ----------------------------------------------------------------------------
 * getLatestItems (the F4 cache path) — baseline.
 * ------------------------------------------------------------------------- */
harness_section('Search: getLatestItems');

$s = new Search();
$latest = $s->getLatestItems(10);
check('getLatestItems returns the recent items', is_array($latest) && count($latest) === 5);

// Nothing reads the total of the latest list, so it skips the COUNT(*).
\mindstellar\cache\CacheManager::getInstance()->flush();
$latestQ = harness_query_count(static function () {
    (new Search())->getLatestItems(10);
});
$countedQ = harness_query_count(static function () {
    $s = new Search();
    $s->set_rpp(10);
    $s->doSearch();
});
pin('getLatestItems runs one statement fewer than a counted search', $countedQ - 1, $latestQ);

/* ----------------------------------------------------------------------------
 * Old-format alert compat: a blob whose location fragments and pattern were
 * serialized in the legacy inlined form must still revive and run, because the
 * conversion left that value format untouched.
 * ------------------------------------------------------------------------- */
harness_section('Search: legacy alert blob still revives');

$legacyBlob = array(
    'price_min'             => 0,
    'price_max'             => 0,
    'aCategories'           => array($catCars),
    'city_areas'            => array(),
    'cities'                => array(),
    'regions'               => array(),
    'countries'             => array(),
    'user_ids'              => null,
    'tables_join'           => array(),
    'no_catched_tables'     => array(),
    'no_catched_conditions' => array(),
    'order_column'          => 'i_price',
    'order_direction'       => 'ASC',
    'limit_init'            => 0,
    'results_per_page'      => 20,
);
$legacyRevived = new Search();
$legacyRevived->setJsonAlert($legacyBlob);
pin(
    'a legacy-shaped alert blob revives and returns its category items',
    $sorted(array($car1, $car2, $car3)),
    $sorted($ids($legacyRevived->doSearch()))
);

/* ----------------------------------------------------------------------------
 * Conditions added straight onto $this->dao — the legacy way a theme or plugin
 * filters a search (a Manticore theme hydrating an id list via
 * $oSearch->dao->where('... IN (...)'), for one). The builder no longer reads the
 * dao on its own, so mergeDaoConditions() folds them back in; without it these
 * were silently dropped and the search came back unfiltered.
 * ------------------------------------------------------------------------- */
harness_section('Search: conditions added on $this->dao are honoured');

$s = new Search();
$s->dao->where(sprintf('%st_item.pk_i_id IN (%d, %d)', $prefix, $car1, $car3));
pin(
    'a raw dao->where() filters the result set',
    $sorted(array($car1, $car3)),
    $sorted($ids($s->doSearch()))
);

$s = new Search();
$s->dao->where(sprintf('%st_item.pk_i_id IN (%d, %d, %d)', $prefix, $car1, $car2, $car3));
$s->dao->orderBy(sprintf("FIND_IN_SET(%st_item.pk_i_id, '%d,%d,%d')", $prefix, $car3, $car1, $car2));
pin(
    'a raw dao->orderBy() decides the order — caller ordering is primary',
    array($car3, $car1, $car2),
    $ids($s->doSearch())
);

/*
 * includeHidden() — the supported switch for an admin/owner view to see listings
 * the public cannot. Added last so the extra disabled item does not disturb the
 * "5 live items" pins above.
 */
harness_section('Search: includeHidden');

pin(
    'includeHidden signature is unchanged',
    'public includeHidden($include = true)',
    harness_method_signature('Search', 'includeHidden')
);

$hidden = $mkItem('Hidden Wagon', $catCars, 3000.0, 0, $regionA, $cityA, 'Alpha', 'Aville');
$admin->query("UPDATE {$prefix}t_item SET b_enabled = 0 WHERE pk_i_id = " . (int)$hidden);

$s = new Search();
check('a disabled listing is hidden from a default search', !in_array($hidden, $ids($s->doSearch()), true));

$s = new Search();
$s->includeHidden();
check('includeHidden() surfaces the disabled listing', in_array($hidden, $ids($s->doSearch()), true));

$s = new Search();
$s->includeHidden();
$s->doSearch();
pin('includeHidden() count includes the hidden listing', 6, (int)$s->count());

$s = new Search();
$s->includeHidden();
$s->includeHidden(false);
check('includeHidden(false) restores the visibility filter', !in_array($hidden, $ids($s->doSearch()), true));

$s = new Search(true);
check('new Search(true) surfaces it too — parity with includeHidden', in_array($hidden, $ids($s->doSearch()), true));

/* ----------------------------------------------------------------------------
 * fromPrimaryKeys — hydrate a match set produced elsewhere, paged to its length.
 * ------------------------------------------------------------------------- */
harness_section('Search: fromPrimaryKeys (id hydration)');

pin(
    'fromPrimaryKeys signature is unchanged',
    'public fromPrimaryKeys(array $ids, $preserveOrder = true)',
    harness_method_signature('Search', 'fromPrimaryKeys')
);

// Seed more than the constructor's default page size (10) so a truncation shows.
$hydIds = array();
for ($i = 1; $i <= 12; $i++) {
    $hydIds[] = $mkItem('Hydrate ' . $i, $catCars, 100.0 + $i, 0, $regionA, $cityA, 'Alpha', 'Aville');
}

// The trap: a raw id-constrained search still carries the default page size of 10.
$listSql = implode(',', array_map('intval', $hydIds));
$s = new Search();
$s->dao->where($prefix . 't_item.pk_i_id IN (' . $listSql . ')');
pin('a plain id-constrained search truncates to the default 10', 10, count($ids($s->doSearch())));

// fromPrimaryKeys pages to the id count, so every hydrated row comes back.
$s = new Search();
$got = $ids($s->fromPrimaryKeys($hydIds)->doSearch());
pin('fromPrimaryKeys returns every hydrated row, not just 10', 12, count($got));
pin('...and drops none of them', $sorted($hydIds), $sorted($got));

// The caller's ranking is preserved as the result order.
$ranked = array($hydIds[4], $hydIds[0], $hydIds[9], $hydIds[2]);
$s = new Search();
pin('fromPrimaryKeys preserves the caller order', $ranked, $ids($s->fromPrimaryKeys($ranked)->doSearch()));

// Empty and non-int input yield a deterministic empty set, never "everything".
$s = new Search();
pin('an empty id set returns no rows', array(), $ids($s->fromPrimaryKeys(array())->doSearch()));
$s = new Search();
pin('non-int ids are dropped, only real ids hydrate', array($hydIds[0]), $ids($s->fromPrimaryKeys(array('x', 0, null, $hydIds[0]))->doSearch()));

$s = new Search();
check('fromPrimaryKeys returns $this (chainable)', $s->fromPrimaryKeys($hydIds) instanceof Search);

harness_section('Search: setJsonAlert applies only the plain-value fields of an old-format blob');

// Read the search's state through its toJson() record.
$prop = static function (Search $search, string $name) {
    $record = json_decode($search->toJson(), true);

    return match ($name) {
        'categories'             => $record['aCategories'],
        'conditions'             => $record['no_catched_conditions'],
        'price_min', 'price_max' => $record[$name] * 1000000,
        'locale_code'            => $record['locale_code'] ?? array(),
        default                  => $record[$name],
    };
};
$hostile                          = $decoded;
$hostile['aCategories']           = array($catCars, '1) OR SLEEP(1) -- ', 'x');
$hostile['order_column']          = 'dt_pub_date, SLEEP(1)';
$hostile['order_direction']       = 'ASC; DROP TABLE x';
$hostile['limit_init']            = '0 UNION SELECT 1';
$hostile['results_per_page']      = '3';
$hostile['cities']                = array('1=1 ');
$hostile['user_ids']              = array('1=1 ');
$hostile['tables_join']           = array(array('oc_t_user u', '1=1', 'LEFT'));
$hostile['no_catched_tables']     = array('oc_t_user');
$hostile['no_catched_conditions'] = array('SLEEP(1)');
$safe = new Search();
$safe->setJsonAlert($hostile);
pin('categories become whole numbers only', array((int)$catCars, 1), $prop($safe, 'categories'));
pin(
    'no SQL-bearing field is taken: locations, users, tables, joins, conditions',
    array(array(), null, array(), array(), array()),
    array(
        $prop($safe, 'cities'),
        $prop($safe, 'user_ids'),
        $prop($safe, 'tables_join'),
        $prop($safe, 'tables'),
        $prop($safe, 'conditions'),
    )
);
pin(
    'nor sort or paging: the Search keeps its own',
    array('dt_pub_date', 'DESC', 0, 10),
    array(
        $prop($safe, 'order_column'),
        $prop($safe, 'order_direction'),
        $prop($safe, 'limit_init'),
        $prop($safe, 'results_per_page'),
    )
);
pin(
    'the price range still applies',
    array(1000 * 1000000, 20000 * 1000000),
    array($prop($safe, 'price_min'), $prop($safe, 'price_max'))
);
$reused = new Search();
$reused->addCity('Aville');
$reused->addConditions('1 = 1');
$reused->setJsonAlert($decoded);
pin(
    'restoring onto a used Search clears what it carried',
    array(array(), array()),
    array($prop($reused, 'cities'), $prop($reused, 'conditions'))
);

harness_section('Search: locale codes never reach SQL unchecked');

$loc = new Search();
$loc->addLocale(array("zz_ZZ' OR 'a'='a", 'en_US', array('x')));
pin('only a locale-code shape is kept', array('en_US'), $prop($loc, 'locale_code'));
$twoLocales = new Search();
$twoLocales->addPattern('se');
$twoLocales->addLocale(array('en_US', 'es_ES'));
check('two locales build valid SQL (they used to lack an OR)', count($twoLocales->doSearch()) > 0);

harness_section('Search: toJson() names the locale filter');
$plain = new Search();
$en    = new Search();
$en->addLocale('en_US');
$es = new Search();
$es->addLocale('es_ES');
$both = new Search();
$both->addLocale(array('es_ES', 'en_US'));
$bothReversed = new Search();
$bothReversed->addLocale(array('en_US', 'es_ES'));
check('a search with no locale filter keeps its old record', !array_key_exists('locale_code', json_decode($plain->toJson(), true)));
pin('a locale filter is in the record', array('en_US'), json_decode($en->toJson(), true)['locale_code'] ?? null);
check('so two locales give two result cache keys', md5($en->toJson()) !== md5($es->toJson()));
pin('the same locales in another order give the same key', $both->toJson(), $bothReversed->toJson());

harness_section('Search: FULLTEXT settings come from the server');
$ftServer = new ReflectionProperty(\mindstellar\search\query\PatternFilter::class, 'server');
if (PHP_VERSION_ID < 80100) {
    $ftServer->setAccessible(true);
}
$ftServer->setValue(null, null);
\mindstellar\cache\CacheManager::getInstance()->flush();
$s = new Search();
$s->addPattern('Mountain');
$s->doSearch();
$ftRead = $ftServer->getValue();
pin('the minimum token size is the server value', (int)$admin->query('SELECT @@innodb_ft_min_token_size')->fetch_row()[0], $ftRead['min']);
check('the InnoDB default stopwords are read', isset($ftRead['stop']['with']));

/* "with" is an InnoDB stopword, so FULLTEXT finds nothing; the substring fallback finds it. */
$lamp = $mkItem('Lamp with shade', $catCars, 40.0, 0, $regionA, $cityA, 'Alpha', 'Aville');
$s = new Search();
$s->addPattern('with');
pin('a stopword-only search falls back and finds the listing', array($lamp), $sorted($ids($s->doSearch())));
$s = new Search();
$s->addPattern('about lamp');
pin('a stopword next to a real word does not empty the search', array($lamp), $sorted($ids($s->doSearch())));

/* "tv" is below the minimum token size, so it is matched by substring next to the FULLTEXT word. */
$tvLamp = $mkItem('Lamp for the TV', $catCars, 45.0, 0, $regionA, $cityA, 'Alpha', 'Aville');
$s = new Search();
$s->addPattern('tv lamp');
pin('a short word next to a real word must still appear', array($tvLamp), $sorted($ids($s->doSearch())));
$s = new Search();
$s->addPattern('tv lamp');
$s->order('relevance');
pin('so must it when sorted by relevance', array($tvLamp), $sorted($ids($s->doSearch())));
$relParts = new ReflectionProperty(Search::class, 'parts');
if (PHP_VERSION_ID < 80100) {
    $relParts->setAccessible(true);
}
$relSql = \mindstellar\search\query\SearchCompiler::results($relParts->getValue($s), null)[0];
check('a relevance search filters by MATCH in WHERE, so the full-text index picks the rows', (bool)preg_match('/WHERE .*MATCH\(d\.s_description, d\.s_title\)/s', $relSql), $relSql);

/* A custom stopword table replaces the default list. */
$stopDb = (string)$admin->query('SELECT DATABASE()')->fetch_row()[0];
$admin->query('DROP TABLE IF EXISTS ft_custom_stop');
$admin->query('CREATE TABLE ft_custom_stop (value VARCHAR(18) NOT NULL) ENGINE=InnoDB');
$admin->query("INSERT INTO ft_custom_stop (value) VALUES ('zebra')");
$ftServer->setValue(null, null);
\mindstellar\cache\CacheManager::getInstance()->flush();
try {
    $admin->query("SET GLOBAL innodb_ft_server_stopword_table = '" . $stopDb . "/ft_custom_stop'");
    $s = new Search();
    $s->addPattern('Mountain');
    $s->doSearch();
    $ftCustom = $ftServer->getValue();
} finally {
    $admin->query('SET GLOBAL innodb_ft_server_stopword_table = NULL');
    $admin->query('DROP TABLE ft_custom_stop');
    $ftServer->setValue(null, null);
    \mindstellar\cache\CacheManager::getInstance()->flush();
}
check('a custom stopword table is read', isset($ftCustom['stop']['zebra']) && !isset($ftCustom['stop']['with']));

harness_section('Search: filters() gives plain values');

$f = (new Search())->filters();
pin('an empty search filters by nothing', array(array(), null, null, null, array(), false, null, array(), false), array(
    $f->categories, $f->priceMin, $f->priceMax, $f->pattern, $f->locations['cities'], $f->withPicture, $f->radius, $f->userIds, $f->rawSql,
));
pin('and is newest first, 10 a page', array(array(array('table' => null, 'column' => 'dt_pub_date', 'direction' => 'DESC')), 0, 10), array($f->order, $f->offset, $f->perPage));

$s = new Search();
$s->addCategory($catCars);
$s->priceRange(100, 2500);
$s->addPattern('  red bike ');
$s->addCity(array('7', 'Pune'));
$s->addCountry(array('IN', 'India'));
$s->fromUser(array(3, '5'));
$s->withPicture(true);
$s->near(18.5, 73.8, 25.0);
$s->order('i_price', 'ASC', '%st_item');
$s->page(2, 20);
$f = $s->filters();
pin('the category', true, in_array((int)$catCars, $f->categories, true));
pin('the price in the site currency', array(100.0, 2500.0), array($f->priceMin, $f->priceMax));
pin('the keywords, trimmed', 'red bike', $f->pattern);
pin('a city id and a city name', array(array('by' => 'id', 'value' => 7), array('by' => 'name', 'value' => 'Pune')), $f->locations['cities']);
pin('a country code and a country name', array(array('by' => 'code', 'value' => 'in'), array('by' => 'name', 'value' => 'India')), $f->locations['countries']);
pin('user ids as ints', array(3, 5), $f->userIds);
pin('the switches', array(true, false), array($f->withPicture, $f->onlyPremium));
pin('the radius', array('lat' => 18.5, 'lng' => 73.8, 'km' => 25.0), $f->radius);
pin('the order without the table prefix', array(array('table' => 't_item', 'column' => 'i_price', 'direction' => 'ASC')), $f->order);
pin('the window', array(40, 20), array($f->offset, $f->perPage));
pin('no raw SQL', false, $f->rawSql);

$s = new Search(true);
$s->addFlag('b_spam', false);
$s->addFlag('b_active', true);
$s->addContactEmail('anon@example.test');
$f = $s->filters();
pin('status flags as 0 or 1', array('b_spam' => 0, 'b_active' => 1), $f->flags);
pin('the contact e-mail, and no listing id', array('anon@example.test', null), array($f->contactEmail, $f->itemId));
pin('typed flags are not raw SQL, and an admin search is not live-only', array(false, false), array($f->rawSql, $f->liveOnly));
$s = new Search(true);
$s->addItemId(42);
pin('the listing id', 42, $s->filters()->itemId);
$threw = false;
try {
    (new Search(true))->addFlag('b_premium = 1 OR 1', true);
} catch (InvalidArgumentException $e) {
    $threw = true;
}
check('a column that is not a flag is refused', $threw);

$spamId = (int)$admin->query("SELECT pk_i_id FROM {$prefix}t_item ORDER BY pk_i_id LIMIT 1")->fetch_row()[0];
$admin->query("UPDATE {$prefix}t_item SET b_spam = 1 WHERE pk_i_id = {$spamId}");
$all  = (int)$admin->query("SELECT COUNT(*) FROM {$prefix}t_item")->fetch_row()[0];
$spam = new Search(true);
$spam->addFlag('b_spam', true);
$clean = new Search(true);
$clean->addFlag('b_spam', false);
pin('a flag filters the rows', array(1, $all - 1), array((int)$spam->count(), (int)$clean->count()));
$copy = new Search(true);
$copy->setJsonAlert(json_decode($spam->toJson(), true));
pin('and survives a stored search', 1, (int)$copy->count());
$admin->query("UPDATE {$prefix}t_item SET b_spam = 0 WHERE pk_i_id = {$spamId}");

harness_section('the admin Listings table asks a search backend first');
if (!function_exists('osc_admin_base_url')) {
    function osc_admin_base_url($index = false)
    {
        return 'http://localhost/oc-admin/' . ($index ? 'index.php' : '');
    }
}
require_once ABS_PATH . 'oc-includes/osclass/helpers/hSecurity.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hAdminUi.php';
$asked = array();
osc_add_filter('search_results', $adminBackend = static function ($answer, $search, $params, $context, $bare) use (&$asked) {
    $asked[] = array($context, $bare, $search->filters()->flags);

    return $context === 'admin' ? array('items' => array(), 'total' => 99) : $answer;
});
$table = (new ItemsDataTable())->table(array('b_spam' => '0'));
osc_remove_filter('search_results', $adminBackend);
pin('it is asked with context admin, for full rows, with the typed flags', array(array('admin', false, array('b_spam' => 0))), $asked);
pin('and its total fills the table', 99, (int)$table['iTotalDisplayRecords']);
pin('a junk answer is no answer', null, \mindstellar\search\SearchRunner::answer(new Search(true), 'admin', false, array('x' => 1)));

$s = new Search();
$s->orderBy(array(array('b_premium', 'DESC'), array('dt_pub_date', 'asc')));
pin('orderBy gives each term', array(
    array('table' => 't_item', 'column' => 'b_premium', 'direction' => 'DESC'),
    array('table' => 't_item', 'column' => 'dt_pub_date', 'direction' => 'ASC'),
), $s->filters()->order);

$s = new Search();
$s->order('s_name', 'ASC', '%st_user');
pin('a t_user order names its table', array(array('table' => 't_user', 'column' => 's_name', 'direction' => 'ASC')), $s->filters()->order);

foreach (array(
    'a condition'      => static fn (Search $s) => $s->addConditions($prefix . 't_item.i_price > 0'),
    'a table'          => static fn (Search $s) => $s->addTable($prefix . 't_item_meta'),
    'a listing filter' => static fn (Search $s) => $s->addItemConditions($prefix . 't_item.b_premium = 1'),
    'a GROUP BY'       => static fn (Search $s) => $s->addGroupBy($prefix . 't_item.pk_i_id'),
) as $label => $add) {
    $s = new Search();
    $add($s);
    pin($label . ' is raw SQL', true, $s->filters()->rawSql);
}
$s = new Search();
$s->addField($prefix . 't_item.i_price AS p');
pin('an extra field is not', false, $s->filters()->rawSql);

pin('a search is of live listings', true, (new Search())->filters()->liveOnly);
$f = (new Search())->includeHidden()->filters();
pin('includeHidden() says it is not', array(false, false), array($f->liveOnly, $f->rawSql));
pin('nor is an expired-listings search', false, (new Search(true))->filters()->liveOnly);

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}

/* file end: ./tests/models/search/search.php */
