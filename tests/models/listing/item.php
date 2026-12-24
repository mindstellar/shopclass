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
 * Characterization pins for the Item model.
 *
 * Item is the hottest model in the system and everything joins to it, so its
 * observable contract — return shapes, row value types, result order, the
 * batched extendData() fan-out and the resource-cache prime it drives — is
 * pinned here against the legacy implementation and required to pass UNCHANGED
 * once the query-bearing methods move to the parameterized layer. Everything was
 * established by RUNNING the code, never by trusting a method name or comment.
 *
 * The load-bearing facts, all reproduced rather than "fixed":
 *
 *  - extendData() is a defended N+1. For a set of items it issues a FIXED small
 *    number of queries regardless of item count: one description fan-out, one
 *    category-name fan-out, one grouped stats+location join, and — only when more
 *    than one item is passed — one ItemResource::primeResourcesCache() that seeds
 *    the exact cache keys ItemResource::getAllResourcesFromItem() reads, so a
 *    following per-item resource read is a cache hit (zero queries). This flatness
 *    and the prime MUST survive the conversion; turning either into per-item would
 *    regress the hottest page. Measured flat at 2 and 5 items below.
 *  - The merged row carries: the item's own columns, the seven SUM(...) stat
 *    aggregates (DECIMAL, so string — C4), the joined t_item_location columns
 *    (l.*), a per-locale 'locale' sub-array, and a top-level s_category_name.
 *  - listWhere() is a public "comodin": single-argument form takes a RAW WHERE
 *    fragment the caller owns (it may embed ORDER BY / LIMIT, and listLatest()
 *    does exactly that), multi-argument form is a printf template whose values
 *    legacy escapes and vsprintf-substitutes. findByPhone()/findByEmail() reach
 *    it with %s.
 *  - Value typing (C4). Legacy rows are all strings/null. The finders that reach
 *    extendData() carry the SUM aggregates as strings and the l.* ints as strings.
 *  - DAO clause state is a per-instance SINGLETON shared by every model. Only one
 *    Item method leaks it: countByMarkas(null) returns 0 through an early branch
 *    that never runs get(), leaving select/from/where set for the next legacy
 *    call. The parameterized model does not use that state at all, so the pins
 *    reset the shared DAO after that call (and defensively before finder/count
 *    sections) — a no-op on the converted model, a de-pollution on the legacy one,
 *    green on both.
 *  - findByPhone()/findByEmail() compared a VARCHAR column with the legacy
 *    escape(), which returns a bare (unquoted) numeric string and so forced a
 *    NUMERIC comparison in which '00555' equals '555'. That coercion is dropped by
 *    the conversion (amendment T): the value binds as a string. The pins that
 *    record this are in a clearly-labelled section at the end; they are RED
 *    against the pre-conversion model by design and flip green once converted.
 *
 * Usage:  php tests/models/listing/item.php          (standalone, own scratch database)
 *         php tests/run-models.php item      (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';

$admin = scratchdb_session('osc_models_item');

// With its language set and installed, a site reads no table to know it, as the query counts expect.
osc_set_preference('language', 'en_US');
is_dir(osc_translations_path() . 'en_US') || mkdir(osc_translations_path() . 'en_US');

$cache        = \mindstellar\cache\CacheManager::getInstance();
$itemTable    = DB_TABLE_PREFIX . 't_item';
$descTable    = DB_TABLE_PREFIX . 't_item_description';
$locTable     = DB_TABLE_PREFIX . 't_item_location';
$statsTable   = DB_TABLE_PREFIX . 't_item_stats';
$resTable     = DB_TABLE_PREFIX . 't_resource';
$commentTable = DB_TABLE_PREFIX . 't_item_comment';
$metaTable    = DB_TABLE_PREFIX . 't_item_meta';
$fieldTable   = DB_TABLE_PREFIX . 't_meta_fields';
$locale       = 'en_US';
$country      = 'US';

$model = Item::getInstance();

/* ----------------------------------------------------------------------------
 * Local helpers.
 * ------------------------------------------------------------------------- */
$flush = static function () use ($cache): void {
    $cache->flush();
    ItemResource::getInstance()->forget();
};

// The shared DBCommandClass singleton keeps clause state per instance; only
// countByMarkas(null) leaks it in this model. Resetting it is a de-pollution on
// the legacy path and a harmless no-op on the converted one.
$resetDao = static function () use ($model): void {
    $model->dao->_resetSelect();
};

$countRows = static function (string $table, string $col, $val) use ($admin): int {
    $stmt = $admin->prepare("SELECT COUNT(*) c FROM $table WHERE $col = ?");
    $stmt->bind_param('s', $val);
    $stmt->execute();
    $c = (int) $stmt->get_result()->fetch_assoc()['c'];
    $stmt->close();

    return $c;
};
$itemExists = static function (int $id) use ($countRows, $itemTable): bool {
    return $countRows($itemTable, 'pk_i_id', $id) > 0;
};
// A minimal item row as callers hand it to extendData(): pk_i_id and
// fk_i_category_id as STRINGS, since extendData merges stats by a strict ===
// comparison of pk_i_id against the stats row's fk_i_item_id.
$stubRow = static function (int $id, int $catId): array {
    return array('pk_i_id' => (string) $id, 'fk_i_category_id' => (string) $catId);
};
$seedResource = static function (int $itemId, string $name, string $storage = 'local') use ($admin): int {
    return seed_photo($admin, $itemId, array('s_name' => $name, 's_storage' => $storage));
};
$countPhotos = static function (int $itemId) use ($admin, $resTable): int {
    return (int) $admin->query("SELECT COUNT(*) FROM $resTable WHERE s_owner_type = 'item' AND i_owner_id = $itemId")->fetch_row()[0];
};
$setItem = static function (int $id, string $assignments) use ($admin, $itemTable): void {
    $admin->query("UPDATE $itemTable SET $assignments WHERE pk_i_id = $id");
};
$setLocation = static function (int $id, string $assignments) use ($admin, $locTable): void {
    $admin->query("UPDATE $locTable SET $assignments WHERE fk_i_item_id = $id");
};

/* True when every SCALAR value in every row is a string or null; nested arrays
 * (the merged 'locale' sub-array) are ignored, since the legacy row carries it. */
$rowsScalarStrings = static function (array $rows): bool {
    foreach ($rows as $r) {
        if (!is_array($r)) {
            return false;
        }
        foreach ($r as $v) {
            if (!is_array($v) && $v !== null && !is_string($v)) {
                return false;
            }
        }
    }

    return true;
};
$scalarStrings = static function (array $row) use ($rowsScalarStrings): bool {
    return $rowsScalarStrings(array($row));
};

/* ----------------------------------------------------------------------------
 * Surface (C2): the public API must survive the conversion byte-identical.
 * ------------------------------------------------------------------------- */
harness_section('Item: public surface');

check('Item still extends DAO', is_subclass_of('Item', 'DAO'));
check('$model->dao is a live DBCommandClass (C5)', $model->dao instanceof DBCommandClass);
pin('table name is unchanged', $itemTable, $model->getTableName());
pin('primary key is unchanged', 'pk_i_id', $model->getPrimaryKey());
/* dt_premium_expiration joined the list when premium upgrades became sellable by
 * duration, and dt_first_pub_date joined it so ItemActions::add()'s insert (gated
 * by this same allowlist via DAO::checkFieldKeys()) can write it. Adding a column
 * is additive for consumers — every existing key keeps its meaning and every row
 * gains one — so it is a deliberate change to this pin rather than a regression it
 * caught. Removing or renaming one is not: themes and plugins read these keys
 * straight off the row. */
pin(
    'field allowlist is unchanged',
    array(
        'pk_i_id', 'fk_i_user_id', 'fk_i_category_id', 'dt_pub_date', 'dt_first_pub_date', 'dt_mod_date',
        'f_price', 'i_price',
        'fk_c_currency_code', 's_contact_name', 's_contact_email', 's_contact_phone', 'b_premium',
        'dt_premium_expiration', 's_ip',
        'b_enabled', 'b_active', 'b_spam', 's_secret', 'b_show_email', 'dt_expiration',
    ),
    $model->getFields()
);

pin('newInstance signature is unchanged', 'public static newInstance()', harness_method_signature('Item', 'newInstance'));
pin('__construct signature is unchanged', 'public __construct()', harness_method_signature('Item', '__construct'));
pin('extendData signature is unchanged', 'public extendData($items, $prefLocale = NULL)', harness_method_signature('Item', 'extendData'));
pin('extendDataSingle signature is unchanged', 'public extendDataSingle($item)', harness_method_signature('Item', 'extendDataSingle'));
pin('findByPrimaryKey signature is unchanged', 'public findByPrimaryKey($id)', harness_method_signature('Item', 'findByPrimaryKey'));
pin('listWhere signature is unchanged', 'public listWhere(...$args = <optional>)', harness_method_signature('Item', 'listWhere'));
pin(
    'findItemByTypes signature is unchanged',
    'public findItemByTypes($conditions = NULL, $itemType = false, $count = false, $limit = 0, $offset = NULL)',
    harness_method_signature('Item', 'findItemByTypes')
);
pin('totalItems signature is unchanged', 'public totalItems($categoryId = NULL, $options = NULL)', harness_method_signature('Item', 'totalItems'));
pin('numItems signature is unchanged', 'public numItems($category, $enabled = true, $active = true)', harness_method_signature('Item', 'numItems'));
pin('insertLocale signature is unchanged', 'public insertLocale($id, $locale, $title, $description)', harness_method_signature('Item', 'insertLocale'));
pin('updateLocaleForce signature is unchanged', 'public updateLocaleForce($id, $locale, $title, $text)', harness_method_signature('Item', 'updateLocaleForce'));
pin(
    'updateExpirationDate signature is unchanged',
    'public updateExpirationDate($id, $expiration_time, $do_stats = true)',
    harness_method_signature('Item', 'updateExpirationDate')
);
pin('clearStat signature is unchanged', 'public clearStat($id, $stat)', harness_method_signature('Item', 'clearStat'));
pin('enableByCategory signature is unchanged', 'public enableByCategory($enable, $aIds)', harness_method_signature('Item', 'enableByCategory'));
pin('deleteByPrimaryKey signature is unchanged', 'public deleteByPrimaryKey($id, ?mindstellar\\auth\\Actor $actor = NULL)', harness_method_signature('Item', 'deleteByPrimaryKey'));
pin('metaFields signature is unchanged', 'public metaFields($id)', harness_method_signature('Item', 'metaFields'));
pin('liveConditions signature is unchanged', 'public static liveConditions($alias = \'\')', harness_method_signature('Item', 'liveConditions'));

// Item::liveConditions — the single source of the "publicly live" predicate. Assert the exact
// fragments (aliased) so a drift here, which would desync search from the category counts, fails
// loudly. The expiry bound carries PHP's clock as a quoted literal.
$lc = Item::liveConditions('i.');
pin('liveConditions yields four AND fragments', '4', (string)count($lc));
pin(
    'liveConditions: enabled, active, non-spam fragments are exact',
    'i.b_enabled = 1|i.b_active = 1|i.b_spam = 0',
    implode('|', array_slice($lc, 0, 3))
);
pin(
    'liveConditions: premium-or-unexpired fragment shape',
    '1',
    (string)preg_match(
        "/^\\(i\\.b_premium = 1 \\|\\| i\\.dt_expiration >= '\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2}'\\)$/",
        $lc[3]
    )
);

pin(
    'the model declares exactly these public methods of its own, nothing added or removed',
    array(
        '__construct',
        'clearStat',
        'countByMarkas',
        'countByUserID',
        'countByUserIDEnabled',
        'countItemTypesByEmail',
        'countItemTypesByUserID',
        'deleteByCity',
        'deleteByCityArea',
        'deleteByCountry',
        'deleteByPrimaryKey',
        'deleteByRegion',
        'enableByCategory',
        'extendCategoryName',
        'extendData',
        'extendDataSingle',
        'extendRows',
        'findAdjacentLive',
        'findAdjacentLiveBoth',
        'findByCategoryID',
        'findByDayExpiration',
        'findByEmail',
        'findByHourExpiration',
        'findByPhone',
        'findByPrimaryKey',
        'findByUserID',
        'findByUserIDEnabled',
        'findItemByTypes',
        'findItemTypesByUserID',
        'findLocationByID',
        'findResourcesByID',
        'fitTitle',
        'getInstance',
        'insert',
        'insertGetId',
        'insertLocale',
        'listAllWithCategories',
        'listLatest',
        'listWhere',
        'liveConditions',
        'metaFields',
        'mostViewed',
        'newInstance',
        'numItems',
        'totalItems',
        'updateExpirationDate',
        'updateLocaleForce',
    ),
    (static function () {
        $own = array();
        foreach ((new ReflectionClass('Item'))->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
            if ($m->getDeclaringClass()->getName() === 'Item') {
                $own[] = $m->getName();
            }
        }
        sort($own);

        return $own;
    })()
);

/* ----------------------------------------------------------------------------
 * The primary read fixture. Item ids are captured for the pins below.
 *
 *   A: active, enabled, not-spam, not-expired, has an fr_FR locale + 2 resources
 *   B: active, DISABLED
 *   C: active, enabled, SPAM (with i_num_spam > 0)
 *   D: INACTIVE, enabled
 *   E: active, enabled, not-spam, EXPIRED (non-premium)
 * ------------------------------------------------------------------------- */
seed_locale($admin, $locale, 'English');
seed_locale($admin, 'fr_FR', 'French');
seed_country($admin, $country, 'United States');
$region   = seed_region($admin, $country, 'Alpha');
$city     = seed_city($admin, $region, 'Springfield', $country);
$cat      = seed_category($admin, 'Motors', null, $locale);
$sub      = seed_category($admin, 'Cars', $cat, $locale);
(new ReflectionProperty('Category', 'instance'))->setValue(null, null);
$user     = seed_user($admin);

$A = seed_item($admin, $cat, $user, 'Item A');
$B = seed_item($admin, $cat, $user, 'Item B');
$C = seed_item($admin, $cat, $user, 'Item C');
$D = seed_item($admin, $cat, $user, 'Item D');
$E = seed_item($admin, $cat, $user, 'Item E');

$setItem($B, 'b_enabled = 0');
$setItem($C, 'b_spam = 1');
$setItem($D, 'b_active = 0');
$setItem($E, "dt_expiration = '2000-01-01 00:00:00'");
$setItem($A, "dt_pub_date = '2026-01-01 00:00:00'");
$setItem($B, "dt_pub_date = '2026-01-02 00:00:00'");
$setItem($C, "dt_pub_date = '2026-01-03 00:00:00'");
$setItem($D, "dt_pub_date = '2026-01-04 00:00:00'");
$setItem($E, "dt_pub_date = '2026-01-05 00:00:00'");

// Location detail on A, so the merged l.* columns have real values to pin.
$setLocation($A, "fk_i_region_id = $region, s_region = 'Alpha', fk_i_city_id = $city, s_city = 'Springfield'");

// Stats: A has views, C has a spam count, B has the most views (for mostViewed).
$admin->query("UPDATE $statsTable SET i_num_views = 10, i_num_spam = 0 WHERE fk_i_item_id = $A");
$admin->query("UPDATE $statsTable SET i_num_views = 99 WHERE fk_i_item_id = $B");
$admin->query("UPDATE $statsTable SET i_num_spam = 3 WHERE fk_i_item_id = $C");

// A french description for A (so the locale merge has two locales).
seed_exec(
    $admin,
    "INSERT INTO $descTable (fk_i_item_id, fk_c_locale_code, s_title, s_description) VALUES (?, 'fr_FR', 'Titre A', 'Corps A')",
    'i',
    array($A)
);
$rA1 = $seedResource($A, 'a-res-1');
$rA2 = $seedResource($A, 'a-res-2');

/* ----------------------------------------------------------------------------
 * findByPrimaryKey — the return ledger, the merged row shape and C4.
 * ------------------------------------------------------------------------- */
harness_section('Item::findByPrimaryKey — the return ledger');

$flush();
pin('a null id returns an empty array without a query', array(), $model->findByPrimaryKey(null));
pin('a non-numeric id returns an empty array', array(), $model->findByPrimaryKey('abc'));
pin('an unknown id returns an empty array (no match)', array(), $model->findByPrimaryKey(999999));

$row = $model->findByPrimaryKey($A);
check('a match returns an array', is_array($row), describe($row));
pin('pk_i_id round-trips as a string (C4)', (string) $A, $row['pk_i_id']);
pin('b_active round-trips as a string (C4)', '1', $row['b_active']);
pin('the preferred-locale title is overlaid at the top level', 'Item A', $row['s_title']);
pin('the category name is overlaid at the top level', 'Motors', $row['s_category_name']);
check('every scalar value in the row is a string or null (C4)', $scalarStrings($row), describe($row));

harness_section('Item::findByPrimaryKey — the merged row carries stats sums, location cols, and the locale sub-array');

pin('a SUM stat aggregate is present and comes back as a string (DECIMAL, C4)', '10', $row['i_num_views']);
pin('a zeroed SUM stat is the string "0"', '0', $row['i_num_spam']);
pin('a joined location column (fk_c_country_code) is present', 'US', $row['fk_c_country_code']);
pin('a joined location column (s_region) is present', 'Alpha', $row['s_region']);
pin('a joined location int column round-trips as a string (C4)', (string) $region, $row['fk_i_region_id']);
check('the row carries a locale sub-array', isset($row['locale']) && is_array($row['locale']), describe($row));
check('the locale sub-array is keyed by locale code', isset($row['locale'][$locale]['s_title']), describe($row['locale']));
pin('the fr_FR locale is present in the sub-array too', 'Titre A', $row['locale']['fr_FR']['s_title']);
pin('the per-locale category name is folded into the locale sub-array', 'Motors', $row['locale'][$locale]['s_category_name']);

/* ----------------------------------------------------------------------------
 * extendData — the defended N+1: a fixed query count regardless of item count,
 * and the resource-cache prime it drives (C9).
 * ------------------------------------------------------------------------- */
harness_section('Item::extendData — the batch fan-out is flat in the item count');

// Five items, each with a description, a location, a stats row and one resource.
$batchIds = array();
for ($i = 0; $i < 5; $i++) {
    $id = seed_item($admin, $cat, $user, "Batch $i");
    $seedResource($id, "batch-$i");
    $batchIds[] = $id;
}
$two  = array($stubRow($batchIds[0], $cat), $stubRow($batchIds[1], $cat));
$five = array_map(static function ($id) use ($stubRow, $cat) {
    return $stubRow($id, $cat);
}, $batchIds);

$resetDao();
$flush();
$qTwo = harness_query_count(static function () use ($model, $two) {
    $model->extendData($two);
});
$flush();
$qFive = harness_query_count(static function () use ($model, $five) {
    $model->extendData($five);
});
pin('extendData over 2 items issues a fixed 3 queries (desc + stats/location + prime; names come from the loaded categories)', 3, $qTwo);
pin('extendData over 5 items issues the SAME 3 queries — the batch is flat, not per-item', 3, $qFive);

harness_section('Item::extendData — a single item skips the prime (no >1 fan-out)');

$flush();
$qOne = harness_query_count(static function () use ($model, $stubRow, $batchIds, $cat) {
    $model->extendData(array($stubRow($batchIds[0], $cat)));
});
pin('extendData over 1 item issues 2 queries — the prime only fires for >1 item', 2, $qOne);

pin('extendData over an empty set issues no query and returns it unchanged', 0, harness_query_count(static function () use ($model) {
    $model->extendData(array());
}));
pin('extendData returns an empty array for empty input', array(), $model->extendData(array()));

harness_section('Item::extendData — it primes the resource cache so a following per-item read is free (C9)');

$flush();
$model->extendData($five);
$primedCost = harness_query_count(static function () use ($batchIds) {
    ItemResource::getInstance()->getAllResourcesFromItem($batchIds[0]);
});
pin('after extendData over the set, a per-item resource read costs zero queries — the prime seeded it', 0, $primedCost);
pin('...and returns that item\'s one seeded resource', 1, count(ItemResource::getInstance()->getAllResourcesFromItem($batchIds[0])));

harness_section('Item::findByPrimaryKey / extendDataSingle — the single-row path');

$flush();
$single = $model->extendDataSingle(array('pk_i_id' => (string) $A, 'fk_i_category_id' => (string) $cat));
pin('extendDataSingle returns one merged row (the [0] of a one-element extendData)', 'Item A', $single['s_title']);
$flush();
$qFbpk = harness_query_count(static function () use ($model, $A) {
    $model->findByPrimaryKey($A);
});
pin('findByPrimaryKey costs a fixed 3 queries (own read + the 2-query single-item extendData)', 3, $qFbpk);

/* ----------------------------------------------------------------------------
 * extendCategoryName — names come from the loaded category tree; only ids
 * missing from it (a disabled category) are read. Output is pinned against the
 * old one-query implementation, reproduced here.
 * ------------------------------------------------------------------------- */
harness_section('Item::extendCategoryName — names from the loaded categories, same output');

$catDescTable = DB_TABLE_PREFIX . 't_category_description';
$oldCategoryName = static function (array $items, string $prefLocale) use ($admin, $catDescTable): array {
    $ids  = array_map('intval', array_unique(array_column($items, 'fk_i_category_id')));
    $rows = $admin->query("SELECT fk_i_category_id, fk_c_locale_code, s_name FROM $catDescTable WHERE fk_i_category_id IN (" . implode(',', $ids) . ") AND s_name != ''")->fetch_all(MYSQLI_ASSOC);
    $aCategories = array();
    foreach ($rows as $c) {
        $aCategories[$c['fk_i_category_id']]['locale'][$c['fk_c_locale_code']]['s_category_name'] = $c['s_name'];
    }
    $out = array();
    foreach ($items as $item) {
        $names = $aCategories[$item['fk_i_category_id']]['locale'] ?? array();
        foreach ($item['locale'] ?? array() as $code => $unused) {
            if (isset($names[$code])) {
                $item['locale'][$code]['s_category_name'] = $names[$code]['s_category_name'];
            }
        }
        $item['s_category_name'] = $names[$prefLocale]['s_category_name'] ?? (reset($names)['s_category_name'] ?? '');
        $out[] = $item;
    }

    return $out;
};
$addCategoryName = static function (int $catId, string $code, string $name) use ($admin, $catDescTable): void {
    seed_exec($admin, "INSERT INTO $catDescTable (fk_i_category_id, fk_c_locale_code, s_name, s_description, s_slug) VALUES (?, ?, ?, '', ?)", 'isss', array($catId, $code, $name, $name));
};

// Enabled: two names; French only (no name in the preferred locale); an empty English name beside a French one.
$twoNames = seed_category($admin, 'Boats', null, $locale);
$addCategoryName($twoNames, 'fr_FR', 'Bateaux');
$frOnly = seed_category($admin, 'Velos', null, 'fr_FR');
$emptyEn = seed_category($admin, '', null, $locale);
$admin->query("UPDATE $catDescTable SET s_name = '' WHERE fk_i_category_id = $emptyEn");
$addCategoryName($emptyEn, 'fr_FR', 'Jardin');
// Disabled: not in the loaded tree, so it is read.
$offCat = seed_category($admin, 'Archived', null, $locale, 0);
$addCategoryName($offCat, 'fr_FR', 'Archive');

$flush();
(new ReflectionProperty('Category', 'instance'))->setValue(null, null);
Category::getInstance($locale);

$withLocales = static function (int $catId) use ($A): array {
    return array('pk_i_id' => (string) $A, 'fk_i_category_id' => (string) $catId, 'locale' => array('en_US' => array('s_title' => 't'), 'fr_FR' => array('s_title' => 't')));
};
$enabledSet = array($withLocales($cat), $withLocales($twoNames), $withLocales($frOnly), $withLocales($emptyEn), $withLocales($sub));

pin('enabled categories: names cost no query', 0, harness_query_count(static function () use ($model, $enabledSet, $locale) {
    $model->extendCategoryName($enabledSet, $locale);
}));
pin('enabled categories: same output as the old query (en_US preferred)', $oldCategoryName($enabledSet, $locale), $model->extendCategoryName($enabledSet, $locale));
pin('enabled categories: same output as the old query (fr_FR preferred)', $oldCategoryName($enabledSet, 'fr_FR'), $model->extendCategoryName($enabledSet, 'fr_FR'));
pin('no name in the preferred locale falls back to another locale', 'Velos', $model->extendCategoryName(array($withLocales($frOnly)), $locale)[0]['s_category_name']);
pin('an empty preferred name falls back too', 'Jardin', $model->extendCategoryName(array($withLocales($emptyEn)), $locale)[0]['s_category_name']);

$mixedSet = array($withLocales($offCat), $withLocales($cat), $withLocales($offCat));
pin('a disabled category costs one query', 1, harness_query_count(static function () use ($model, $mixedSet, $locale) {
    $model->extendCategoryName($mixedSet, $locale);
}));
pin('a disabled category: same output as the old query', $oldCategoryName($mixedSet, 'fr_FR'), $model->extendCategoryName($mixedSet, 'fr_FR'));
pin('...and its name is read', 'Archived', $model->extendCategoryName($mixedSet, $locale)[0]['s_category_name']);

harness_section('ListingQuery::statusRow — the view beacon\'s owner check');

$flush();
pin('statusRow costs one query', 1, harness_query_count(static function () use ($A) {
    (new \mindstellar\listing\ListingQuery())->statusRow($A);
}));
pin('...and gives the same owner as findByPrimaryKey', $model->findByPrimaryKey($A)['fk_i_user_id'], (new \mindstellar\listing\ListingQuery())->statusRow($A)['fk_i_user_id']);
pin('...and null for an unknown listing', null, (new \mindstellar\listing\ListingQuery())->statusRow(999999));

/* ----------------------------------------------------------------------------
 * listWhere / findByCategoryID — the comodin and its printf form.
 * ------------------------------------------------------------------------- */
harness_section('Item::listWhere / findByCategoryID');

$resetDao();
$flush();
pin('listWhere() with no argument returns an empty array', array(), $model->listWhere());

$byCat = $model->findByCategoryID($cat);
check('findByCategoryID returns extended rows', is_array($byCat) && isset($byCat[0]['s_title']), describe($byCat));
pin('every item in the category comes back (A-E + 5 batch)', 10, count($byCat));
check('the joined l.*/i.* rows are all strings or null (C4)', $rowsScalarStrings($byCat), describe($byCat[0]));

$rawWhere = $model->listWhere('i.pk_i_id = ' . (int) $A);
pin('the single-argument raw form filters to the one item', 1, count($rawWhere));
pin('...and returns the extended row', 'Item A', $rawWhere[0]['s_title']);
pin('a raw fragment that matches nothing returns an empty array', array(), $model->listWhere('i.pk_i_id = 999999'));

/* ----------------------------------------------------------------------------
 * listLatest / mostViewed / listAllWithCategories — ordering.
 * ------------------------------------------------------------------------- */
harness_section('Item::listLatest — ORDER BY dt_pub_date DESC embedded in the raw fragment');

$resetDao();
$latest = $model->listLatest(3);
pin('listLatest returns the requested count', 3, count($latest));
// Every item defaults to dt_expiration NOW()+30d; the batch items have the most
// recent pub dates, so they lead. Only b_active=1 AND b_enabled=1 qualify.
pin('rows are ordered newest pub date first', true, ($latest[0]['dt_pub_date'] >= $latest[1]['dt_pub_date']) && ($latest[1]['dt_pub_date'] >= $latest[2]['dt_pub_date']));

harness_section('Item::mostViewed — ORDER BY i_num_views DESC, visible listings only');

$resetDao();
$mv = $model->mostViewed(3);
pin('mostViewed returns the requested count', 3, count($mv));
// B has the highest count (99 views) but is disabled, and this list used to be
// led by it: the query carried no visibility filter, so a blocked listing was
// advertised as the site's most popular. A (10 views) is the most-viewed listing
// a visitor is actually allowed to see.
pin('the most-viewed VISIBLE listing (A, 10 views) leads', 'Item A', $mv[0]['s_title']);
$mvTitles = array_column($mv, 's_title');
check(
    'the disabled listing with the highest count is excluded',
    !in_array('Item B', $mvTitles, true),
    describe($mvTitles)
);
check(
    'so are the spam, unactivated and expired ones',
    !array_intersect(array('Item C', 'Item D', 'Item E'), $mvTitles),
    describe($mvTitles)
);
pin(
    'rows are ordered by view count descending',
    true,
    ((int)$mv[0]['i_num_views'] >= (int)$mv[1]['i_num_views'])
    && ((int)$mv[1]['i_num_views'] >= (int)$mv[2]['i_num_views'])
);

harness_section('Item::listAllWithCategories');

$resetDao();
$allCat = $model->listAllWithCategories();
pin('listAllWithCategories returns a row per item-category description', 10, count($allCat));
check('each row carries the joined category name', isset($allCat[0]['s_category_name']), describe($allCat[0]));

/* ----------------------------------------------------------------------------
 * findItemByTypes and the user finders — list, count, order, paging.
 * ------------------------------------------------------------------------- */
harness_section('Item::findItemByTypes — list vs count');

$resetDao();
pin('the count form of all items returns a string total', '10', $model->findItemByTypes(null, 'all', true));
$listAll = $model->findItemByTypes(null, 'all');
pin('the list form of all items returns every row', 10, count($listAll));
check('the list rows are extended and all-strings (C4)', $rowsScalarStrings($listAll) && isset($listAll[0]['s_title']), describe($listAll[0]));
pin('the list is ordered dt_pub_date DESC', true, $listAll[0]['dt_pub_date'] >= $listAll[1]['dt_pub_date']);

harness_section('Item::findItemByTypes — LIMIT/OFFSET (count and offset are not swapped)');

$resetDao();
// Two-argument limit($limit, $offset) compiles LIMIT offset, count -> $offset is
// the offset. Order is dt_pub_date DESC, so the batch items lead.
$page0 = $model->findItemByTypes(null, 'all', false, 2, 0);
$page1 = $model->findItemByTypes(null, 'all', false, 2, 2);
pin('offset 0 returns the first 2', 2, count($page0));
pin('offset 2 returns the next 2', 2, count($page1));
check('the two pages do not overlap', $page0[0]['pk_i_id'] !== $page1[0]['pk_i_id'], describe(array($page0[0]['pk_i_id'], $page1[0]['pk_i_id'])));

harness_section('Item::findItemByTypes — the itemType filters (the orWhere-precedence structure)');

$resetDao();
// These exercise addWhereByType()/addWhereByOptions(). NOTEXPIRED used to push its
// premium test with an OR connector, which broke out of the AND chain: the clause read
// `(active AND enabled) OR (premium AND unexpired)`, so with no premium row in this
// fixture the expiry and spam tests were not reached at all and E (expired) and C (spam)
// counted as live. Grouping the alternation is what drops them.
pin('active-type count (E is expired, so 7: A + C + 5 batch)', '7', $model->findItemByTypes(null, 'active', true));
pin('blocked-type count (disabled items)', '1', $model->findItemByTypes(null, 'blocked', true));
pin('expired-type count', '1', $model->findItemByTypes(null, 'expired', true));
pin('premium-type count', '0', $model->findItemByTypes(null, 'premium', true));
pin('pending-type count (inactive)', '1', $model->findItemByTypes(null, 'pending', true));
// 'nospam' asked addWhereByOptions() for 'NOSPAM', which matched no case and fell through
// its default -- so the one filter the type exists for was never applied and C (spam) was
// counted. Note this type tests active and not-expired but NOT enabled, so B (disabled)
// legitimately counts: A + B + 5 batch, with C dropped.
pin('nospam-type count drops C (spam), so 7: A + B + 5 batch', '7', $model->findItemByTypes(null, 'nospam', true));
pin('default-type also drops C (spam), so 6: A + 5 batch', '6', $model->findItemByTypes(null, false, true));

harness_section('Item::findByUserID / findByUserIDEnabled / findItemTypesByUserID');

$resetDao();
pin('findByUserID lists all the user\'s items', 10, count($model->findByUserID($user)));
pin('findByUserID for an unknown user is empty', array(), $model->findByUserID(999999));
pin('countByUserIDEnabled (enabled itemType, same options as the default)', '6', $model->countByUserIDEnabled($user));

/* ----------------------------------------------------------------------------
 * The count family. Counts come back as strings; the null/error branches as int 0.
 * ------------------------------------------------------------------------- */
harness_section('Item::countByUserID / countByUserIDEnabled / countItemTypesByUserID / countItemTypesByEmail');

$resetDao();
pin('countByUserID returns a string total of all the user\'s items', '10', $model->countByUserID($user));
pin('countByUserID for an unknown user is the string "0"', '0', $model->countByUserID(999999));
pin('countItemTypesByUserID with an extra literal condition narrows the count', '1', $model->countItemTypesByUserID($user, 'all', 'b_spam = 1'));
pin('countItemTypesByEmail counts a contact-email match', '10', $model->countItemTypesByEmail('contact@example.test', 'all'));
pin('countItemTypesByEmail for an unknown email is the string "0"', '0', $model->countItemTypesByEmail('nobody@example.test', 'all'));

harness_section('Item::countByMarkas — string counts, and the null-type int-0 leak branch');

$resetDao();
pin('countByMarkas(spam) counts items with a spam stat and b_spam=0, as a string', '0', $model->countByMarkas('spam'));
// C has i_num_spam>0 but b_spam=1, so it is excluded from the "spam" moderation
// count; give A a spam stat with b_spam=0 to prove a positive match.
$admin->query("UPDATE $statsTable SET i_num_spam = 4 WHERE fk_i_item_id = $A");
$resetDao();
pin('an item with a spam stat and b_spam=0 is counted', '1', $model->countByMarkas('spam'));
$admin->query("UPDATE $statsTable SET i_num_spam = 0 WHERE fk_i_item_id = $A");
$resetDao();
pin('countByMarkas(null) returns int 0 through the early branch that never runs a query', 0, $model->countByMarkas(null));
$resetDao(); // that branch leaks clause state on the legacy path; clear it

/* ----------------------------------------------------------------------------
 * totalItems — the options filter.
 * ------------------------------------------------------------------------- */
harness_section('Item::totalItems');

$resetDao();
pin('totalItems() counts every item as a string', '10', $model->totalItems());
pin('totalItems(cat, ACTIVE) counts active items', '9', $model->totalItems($cat, 'ACTIVE'));
pin('totalItems(cat, INACTIVE) counts inactive items', '1', $model->totalItems($cat, 'INACTIVE'));
pin('totalItems(cat, DISABLED) counts disabled items', '1', $model->totalItems($cat, 'DISABLED'));
pin('totalItems(cat, SPAM) counts spam items', '1', $model->totalItems($cat, 'SPAM'));
pin('totalItems(cat, PREMIUM) counts premium items', '0', $model->totalItems($cat, 'PREMIUM'));
pin('totalItems(cat, EXPIRED) counts non-premium expired items', '1', $model->totalItems($cat, 'EXPIRED'));
pin('a category with no items counts the string "0"', '0', $model->totalItems($sub));

/* ----------------------------------------------------------------------------
 * numItems — the sitemap counter with the unparenthesised || premium clause,
 * preserved verbatim.
 * ------------------------------------------------------------------------- */
harness_section('Item::numItems');

$resetDao();
// Enabled AND active AND not-spam AND (b_premium = 1 || dt_expiration >= now):
// only A qualifies (B disabled, C spam, D inactive, E expired non-premium, batch
// items all qualify too -> 6). Count them precisely from the fixture.
pin('numItems counts enabled, active, non-spam, unexpired-or-premium items', '6', $model->numItems(array('pk_i_id' => $cat)));

/* ----------------------------------------------------------------------------
 * findByHourExpiration / findByDayExpiration — PHP's clock, not MySQL's.
 * PHP runs in a zone hours behind the database here, so a query that used
 * MySQL NOW() would pick the wrong rows.
 * ------------------------------------------------------------------------- */
harness_section('Item::findByHourExpiration / findByDayExpiration');

$dbOffset = (int)$admin->query('SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), NOW()) AS o')->fetch_assoc()['o'];
$phpZone  = date_default_timezone_get();
date_default_timezone_set($dbOffset <= -8 * 3600 ? 'Asia/Kolkata' : 'Pacific/Honolulu');
$at = static fn (int $seconds): string => "dt_expiration = '" . date('Y-m-d H:i:s', time() + $seconds) . "'";

$newFinderIds = static function (array $rows, array $ids): array {
    $ours = array_map(static fn ($r) => (int)$r['pk_i_id'], $rows);
    $out  = array_values(array_intersect($ours, $ids));
    sort($out);

    return $out;
};

// Items sit a few seconds off the edges so a slow run can't flip a side.
$resetDao();
$hb1 = seed_item($admin, $cat, $user, 'Hour boundary -5s under 24h');
$hb2 = seed_item($admin, $cat, $user, 'Hour boundary +5s over 24h');
$hb3 = seed_item($admin, $cat, $user, 'Hour boundary -5s under 25h');
$hb4 = seed_item($admin, $cat, $user, 'Hour boundary +5s over 25h');
$setItem($hb1, $at(24 * 3600 - 5));
$setItem($hb2, $at(24 * 3600 + 5));
$setItem($hb3, $at(25 * 3600 - 5));
$setItem($hb4, $at(25 * 3600 + 5));
$hourBoundaryIds = array($hb1, $hb2, $hb3, $hb4);
$flush();
$newHour24 = $newFinderIds($model->findByHourExpiration(24), $hourBoundaryIds);
pin('findByHourExpiration(24) is exactly the two rows inside [24h, 25h) by PHP time', array($hb2, $hb3), $newHour24);
$resetDao();
pin('findByHourExpiration(1) matches none of them', array(), $newFinderIds($model->findByHourExpiration(1), $hourBoundaryIds));

$resetDao();
$db1 = seed_item($admin, $cat, $user, 'Day boundary -5s under 1d');
$db2 = seed_item($admin, $cat, $user, 'Day boundary +5s over 1d');
$db3 = seed_item($admin, $cat, $user, 'Day boundary -5s under 2d');
$db4 = seed_item($admin, $cat, $user, 'Day boundary +5s over 2d');
$setItem($db1, "dt_expiration = '" . date('Y-m-d H:i:s', strtotime('+1 day') - 5) . "'");
$setItem($db2, "dt_expiration = '" . date('Y-m-d H:i:s', strtotime('+1 day') + 5) . "'");
$setItem($db3, "dt_expiration = '" . date('Y-m-d H:i:s', strtotime('+2 day') - 5) . "'");
$setItem($db4, "dt_expiration = '" . date('Y-m-d H:i:s', strtotime('+2 day') + 5) . "'");
$dayBoundaryIds = array($db1, $db2, $db3, $db4);
$flush();
$newDay1 = $newFinderIds($model->findByDayExpiration(1), $dayBoundaryIds);
pin('findByDayExpiration(1) is exactly the two rows inside [1d, 2d) by PHP time', array($db2, $db3), $newDay1);

harness_section('Item::mostViewed — PHP clock and premium');

$resetDao();
$mvFresh   = seed_item($admin, $cat, $user, 'Viewed, ends in 1h');
$mvPremium = seed_item($admin, $cat, $user, 'Viewed, premium, past its date');
$setItem($mvFresh, $at(3600));
$setItem($mvPremium, "dt_expiration = '2000-01-01 00:00:00', b_premium = 1");
$admin->query("UPDATE $statsTable SET i_num_views = 500 WHERE fk_i_item_id IN ($mvFresh, $mvPremium)");
$flush();
$mvIds = array_map(static fn ($r) => (int)$r['pk_i_id'], $model->mostViewed(10));
check('a listing live for another hour by PHP time is listed', in_array($mvFresh, $mvIds, true), describe($mvIds));
check('a premium listing past its date is listed (premium never expires)', in_array($mvPremium, $mvIds, true), describe($mvIds));
$admin->query("UPDATE $statsTable SET i_num_views = 0 WHERE fk_i_item_id IN ($mvFresh, $mvPremium)");
$admin->query("UPDATE $itemTable SET b_premium = 0, dt_expiration = '2000-01-01 00:00:00' WHERE pk_i_id IN ($mvFresh, $mvPremium)");

date_default_timezone_set($phpZone);

/* ----------------------------------------------------------------------------
 * metaFields.
 * ------------------------------------------------------------------------- */
harness_section('Item::metaFields');

$resetDao();
pin('metaFields for an item with no meta returns an empty array', array(), $model->metaFields($A));
pin('metaFields for an unknown item returns an empty array', array(), $model->metaFields(999999));

$fieldId = seed_exec(
    $admin,
    "INSERT INTO $fieldTable (s_name, e_type, b_required, b_searchable, s_slug, i_position, s_meta)
     VALUES ('Color', 'TEXT', 0, 1, 'color', 0, '')",
    '',
    array()
);
seed_exec(
    $admin,
    "INSERT INTO $metaTable (fk_i_item_id, fk_i_field_id, s_value, s_multi) VALUES (?, ?, 'Red', '')",
    'ii',
    array($A, $fieldId)
);
$meta = $model->metaFields($A);
pin('metaFields is keyed by the field primary key', array($fieldId), array_map('intval', array_keys($meta)));
pin('...and carries the field name and value', 'Red', $meta[$fieldId]['s_value']);

/* ----------------------------------------------------------------------------
 * findResourcesByID / findLocationByID — thin delegations.
 * ------------------------------------------------------------------------- */
harness_section('Item::findResourcesByID / findLocationByID');

$flush();
pin('findResourcesByID returns the item\'s resources', 2, count($model->findResourcesByID($A)));
$loc = $model->findLocationByID($A);
check('findLocationByID returns the location row', is_array($loc) && $loc['fk_c_country_code'] === 'US', describe($loc));

/* ----------------------------------------------------------------------------
 * Writes: insertLocale / updateLocaleForce / clearStat.
 * ------------------------------------------------------------------------- */
harness_section('Item::insertLocale / updateLocaleForce');

$resetDao();
$writeItem = seed_item($admin, $cat, $user, 'Write target');
$descLocaleCount = static function (int $itemId, string $loc) use ($admin, $descTable): int {
    $stmt = $admin->prepare("SELECT COUNT(*) c FROM $descTable WHERE fk_i_item_id = ? AND fk_c_locale_code = ?");
    $stmt->bind_param('is', $itemId, $loc);
    $stmt->execute();
    $c = (int) $stmt->get_result()->fetch_assoc()['c'];
    $stmt->close();

    return $c;
};
pin('insertLocale returns bool true on success', true, $model->insertLocale($writeItem, 'fr_FR', 'FR titre', 'FR corps'));
pin('the description row was written', 1, $descLocaleCount($writeItem, 'fr_FR'));
pin('updateLocaleForce (REPLACE) returns bool true on success', true, $model->updateLocaleForce($writeItem, 'fr_FR', 'FR titre 2', 'FR corps 2'));
pin('...and the REPLACE overwrote the title', 'FR titre 2', (static function () use ($admin, $descTable, $writeItem) {
    $stmt = $admin->prepare("SELECT s_title FROM $descTable WHERE fk_i_item_id = ? AND fk_c_locale_code = 'fr_FR'");
    $stmt->bind_param('i', $writeItem);
    $stmt->execute();
    $v = $stmt->get_result()->fetch_assoc()['s_title'];
    $stmt->close();

    return $v;
})());
$localeHook = array();
osc_add_hook('item_content_updated', static function ($id, $loc) use (&$localeHook) {
    $localeHook = array('id' => $id, 'locale' => $loc);
});
$model->updateLocaleForce($writeItem, 'fr_FR', 'FR titre 3', 'FR corps 3');
pin('updateLocaleForce fires item_content_updated with the int id', (int) $writeItem, $localeHook['id']);
pin('...and the locale that changed', 'fr_FR', $localeHook['locale']);

harness_section('Item::clearStat');

$resetDao();
$statItem = seed_item($admin, $cat, $user, 'Stat target');
$admin->query("UPDATE $statsTable SET i_num_spam = 5, i_num_repeated = 5, i_num_bad_classified = 5, i_num_offensive = 5, i_num_expired = 5 WHERE fk_i_item_id = $statItem");
$statValue = static function (string $col) use ($admin, $statsTable, $statItem): int {
    return (int) $admin->query("SELECT $col FROM $statsTable WHERE fk_i_item_id = $statItem")->fetch_assoc()[$col];
};
$ret = $model->clearStat($statItem, 'spam');
check('clearStat returns the affected-row count (int)', is_int($ret), describe($ret));
pin('clearStat(spam) zeroed i_num_spam', 0, $statValue('i_num_spam'));
pin('...and left i_num_repeated untouched', 5, $statValue('i_num_repeated'));
pin('clearStat with an unknown stat returns null and writes nothing', null, $model->clearStat($statItem, 'nope'));
pin('...leaving i_num_repeated untouched', 5, $statValue('i_num_repeated'));
$model->clearStat($statItem, 'all');
pin('clearStat(all) zeroes every counter', 0, $statValue('i_num_repeated') + $statValue('i_num_bad_classified') + $statValue('i_num_offensive') + $statValue('i_num_expired'));

/* ----------------------------------------------------------------------------
 * updateExpirationDate — both SET branches and the stats side effects.
 * ------------------------------------------------------------------------- */
harness_section('Item::updateExpirationDate — the guard and the two write branches');

$resetDao();
$expItem = seed_item($admin, $cat, $user, 'Expiration target');
$expHook = array();
osc_add_hook('item_expiration_updated', static function ($id, $date) use (&$expHook) {
    $expHook = array('id' => $id, 'date' => $date);
});
pin('a falsy expiration_time returns false without touching the row', false, $model->updateExpirationDate($expItem, false));
check('a rejected update fires no item_expiration_updated hook', $expHook === array());
pin('a "0" expiration_time means the listing never ends', '9999-12-31 23:59:59', $model->updateExpirationDate($expItem, '0'));

// Numeric string > 0: the DATE_ADD(dt_pub_date, INTERVAL n DAY) expression branch,
// written UNescaped. Returns the freshly computed dt_expiration string.
$expDays = $model->updateExpirationDate($expItem, '7', false);
check('the DATE_ADD branch returns a datetime string', is_string($expDays) && strlen($expDays) === 19, describe($expDays));
pin('...and the row now holds it', $expDays, (static function () use ($admin, $itemTable, $expItem) {
    return $admin->query("SELECT dt_expiration FROM $itemTable WHERE pk_i_id = $expItem")->fetch_assoc()['dt_expiration'];
})());
pin('a successful update fires item_expiration_updated with the int id', (int) $expItem, $expHook['id']);
pin('...carrying the new dt_expiration', $expDays, $expHook['date']);

// A literal datetime: the escaped/bound branch.
$expLiteral = $model->updateExpirationDate($expItem, '2030-06-15 12:00:00', false);
pin('a literal datetime is written verbatim through the escaped branch', '2030-06-15 12:00:00', $expLiteral);

// The <= 0 numeric branch (non-falsy '00') writes the 9999 sentinel literal.
$expSentinel = $model->updateExpirationDate($expItem, '00', false);
pin('a non-falsy zero-ish numeric writes the 9999 sentinel', '9999-12-31 23:59:59', $expSentinel);

// A listing with no t_item_location row still reports its new date and moves the seller's total.
$resetDao();
$noLocItem = seed_item($admin, $cat, $user, 'Location-less');
$admin->query("DELETE FROM $locTable WHERE fk_i_item_id = $noLocItem");
$noLocHook = array();
osc_add_hook('item_expiration_updated', static function ($id, $date) use (&$noLocHook) {
    $noLocHook = array($id, $date);
});
$sellerTotal = static fn (): int => (int) $admin->query('SELECT i_items FROM ' . DB_TABLE_PREFIX . "t_user WHERE pk_i_id = $user")->fetch_row()[0];
$admin->query('UPDATE ' . DB_TABLE_PREFIX . "t_user SET i_items = 5 WHERE pk_i_id = $user");
$admin->query('UPDATE ' . DB_TABLE_PREFIX . "t_item SET b_enabled = 1, b_active = 1, b_spam = 0, b_premium = 0, dt_expiration = '9999-12-31 23:59:59' WHERE pk_i_id = $noLocItem");
pin('a listing with no place returns its new date', '2020-01-02 03:04:05', $model->updateExpirationDate($noLocItem, '2020-01-02 03:04:05', true));
pin('...fires item_expiration_updated with it', array($noLocItem, '2020-01-02 03:04:05'), $noLocHook);
pin('...and leaves the total of its seller', 4, $sellerTotal());

harness_section('Item::updateExpirationDate — the stats side effects on an expiry transition');

$resetDao();
// A fresh live item (active, enabled, not-spam, not-expired) counts toward the
// user/category/country/region/city stats. Expiring it (transition unexpired ->
// expired) must decrement them; the return is the new dt_expiration.
$txItem = seed_item($admin, $cat, $user, 'Transition target');
$setLocation($txItem, "fk_i_region_id = $region, fk_i_city_id = $city");
// Give the user a known positive item count so the decrement is observable (a
// raw-seeded item never incremented the stats, so start it deterministically).
$admin->query("UPDATE " . DB_TABLE_PREFIX . "t_user SET i_items = 5 WHERE pk_i_id = $user");
$expired = $model->updateExpirationDate($txItem, '2000-01-01 00:00:00', true);
pin('expiring a live item returns the new (past) dt_expiration', '2000-01-01 00:00:00', $expired);
$userItemsAfter = (int) $admin->query("SELECT i_items FROM " . DB_TABLE_PREFIX . "t_user WHERE pk_i_id = $user")->fetch_assoc()['i_items'];
pin('the unexpired->expired transition decremented the user item count by one', 4, $userItemsAfter);

/* ----------------------------------------------------------------------------
 * enableByCategory — the bulk update and its announce hook.
 * ------------------------------------------------------------------------- */
harness_section('Item::enableByCategory');

$resetDao();
$bulkCat  = seed_category($admin, 'BulkCat', null, $locale);
$bulk1    = seed_item($admin, $bulkCat, $user, 'Bulk 1');
$bulk2    = seed_item($admin, $bulkCat, $user, 'Bulk 2');
$hookSeen = array();
osc_add_hook('items_bulk_enabled_by_category', static function ($ids, $enable) use (&$hookSeen) {
    $hookSeen = array('ids' => $ids, 'enable' => $enable);
});
$enRet = $model->enableByCategory(0, array($bulkCat));
check('enableByCategory returns a truthy result on success', $enRet !== false, describe($enRet));
pin('both items in the category were disabled', 0, (int) $admin->query("SELECT SUM(b_enabled) s FROM $itemTable WHERE fk_i_category_id = $bulkCat")->fetch_assoc()['s']);
pin('the announce hook fired with the int category ids', array((int) $bulkCat), $hookSeen['ids']);
pin('...and the new enable value', 0, $hookSeen['enable']);
// Published and active, so they are off only with the category and not waiting for payment.
$extra = array_fill(0, 499, "($bulkCat, NOW(), NOW(), 'bulk@example.test', 0, 1)");
$admin->query("INSERT INTO $itemTable (fk_i_category_id, dt_pub_date, dt_first_pub_date, s_contact_email, b_enabled, b_active) VALUES " . implode(',', $extra));
$seenIds = [];
$pending = [$bulk1 => true];
$hold = static function (\mindstellar\listing\event\ListingEnabling $event) use (&$seenIds, &$pending): void {
    $seenIds[] = $event->itemId();
    if (isset($pending[$event->itemId()])) {
        $event->veto('Approval required.');
    }
};
\mindstellar\boot\CoreServices::dispatcher()->listen(\mindstellar\listing\event\ListingEnabling::class, $hold);
$model->enableByCategory(1, [$bulkCat]);
pin('each listing is checked across both pages', [501, 501], [count($seenIds), count(array_unique($seenIds))]);
pin('category enable honours each veto', [(string) $bulk1], array_column($admin->query("SELECT pk_i_id FROM $itemTable WHERE fk_i_category_id = $bulkCat AND b_enabled = 0")->fetch_all(MYSQLI_ASSOC), 'pk_i_id'));
$pending = [];
check('an approval takes effect in the same request', (new \mindstellar\listing\ListingService())->enable($bulk1));
pin('a single enable checks the same id again', $bulk1, end($seenIds));
\mindstellar\boot\CoreServices::dispatcher()->remove(\mindstellar\listing\event\ListingEnabling::class, $hold);
pin('an empty id list short-circuits to false without a query', false, $model->enableByCategory(1, array()));

/* ----------------------------------------------------------------------------
 * The delete cascade — a survivor city proves it is scoped, and the per-item
 * before/after_delete_item hooks fire. Destructive, so late and isolated.
 * ------------------------------------------------------------------------- */
harness_section('Item::deleteByCity — cascade, survivor, and the per-item hooks');

$resetDao();
$flush();
$cityX = seed_city($admin, $region, 'CityX', $country);
$cityY = seed_city($admin, $region, 'CityY', $country);

$doom1 = seed_item($admin, $cat, $user, 'Doomed 1');
$doom2 = seed_item($admin, $cat, $user, 'Doomed 2');
$setLocation($doom1, "fk_i_city_id = $cityX");
$setLocation($doom2, "fk_i_city_id = $cityX");
$seedResource($doom1, 'doom-res');
seed_exec($admin, "INSERT INTO $commentTable (fk_i_item_id, fk_i_user_id, s_title, s_body, s_author_name, s_author_email, b_active, b_enabled, dt_pub_date) VALUES (?, ?, 't', 'b', 'n', 'e@x.test', 1, 1, NOW())", 'ii', array($doom1, $user));
seed_exec($admin, "INSERT INTO $metaTable (fk_i_item_id, fk_i_field_id, s_value, s_multi) VALUES (?, ?, 'v', '')", 'ii', array($doom1, $fieldId));

$survivor = seed_item($admin, $cat, $user, 'Survivor');
$setLocation($survivor, "fk_i_city_id = $cityY");

$before = 0;
$after  = 0;
osc_add_hook('before_delete_item', static function ($id) use (&$before) {
    $before++;
});
osc_add_hook('after_delete_item', static function ($id, $item) use (&$after) {
    $after++;
});

$flush();
$deleted = $model->deleteByCity($cityX);
check('deleteByCity returns the accumulated affected-row count', is_int($deleted) && $deleted >= 2, describe($deleted));
pin('before_delete_item fired once per doomed item', 2, $before);
pin('after_delete_item fired once per doomed item', 2, $after);

check('the first doomed item is gone', !$itemExists($doom1));
check('the second doomed item is gone', !$itemExists($doom2));
pin('the doomed description rows are gone', 0, $countRows($descTable, 'fk_i_item_id', $doom1) + $countRows($descTable, 'fk_i_item_id', $doom2));
pin('the doomed location rows are gone', 0, $countRows($locTable, 'fk_i_item_id', $doom1) + $countRows($locTable, 'fk_i_item_id', $doom2));
pin('the doomed stats rows are gone', 0, $countRows($statsTable, 'fk_i_item_id', $doom1) + $countRows($statsTable, 'fk_i_item_id', $doom2));
pin('the doomed resource row is gone', 0, $countPhotos($doom1));
pin('the doomed comment row is gone', 0, $countRows($commentTable, 'fk_i_item_id', $doom1));
pin('the doomed meta row is gone', 0, $countRows($metaTable, 'fk_i_item_id', $doom1));

check('the survivor in the other city is untouched', $itemExists($survivor));
pin('the survivor keeps its description row', 1, $countRows($descTable, 'fk_i_item_id', $survivor));

harness_section('Item::deleteByPrimaryKey — direct delete of a single item');

$resetDao();
$flush();
$directDoom = seed_item($admin, $cat, $user, 'Direct doom');
$seedResource($directDoom, 'direct-res');
$directRet = $model->deleteByPrimaryKey($directDoom);
check('deleteByPrimaryKey returns the affected-row count', is_int($directRet) || $directRet === false, describe($directRet));
check('the item is gone', !$itemExists($directDoom));
pin('its resource rows are gone', 0, $countPhotos($directDoom));
// findByPrimaryKey(unknown) returns array() (not null), so the null-guard is not
// taken; the cascade runs over zero rows and the delete reports int 0 affected.
// Zero rows matched is not a failure, so it does not roll the transaction back.
pin('deleting an unknown id returns int 0 (the null-guard sees array(), not null)', 0, $model->deleteByPrimaryKey(999999));

harness_section('after_delete_item fires once for every way a listing goes');

$resetDao();
$flush();
$gone    = array();
$onGone  = static function ($id, $item) use (&$gone): void {
    $gone[] = array((int) $id, (int) ($item['pk_i_id'] ?? 0));
};
osc_add_hook('after_delete_item', $onGone);
$goneIn = static function (callable $delete) use (&$gone): array {
    $gone = array();
    $delete();

    return $gone;
};
$directItem = seed_item($admin, $cat, $user, 'Gone directly');
pin('a direct delete', array(array($directItem, $directItem)), $goneIn(static fn () => $model->deleteByPrimaryKey($directItem)));
pin('an unknown id fires nothing', array(), $goneIn(static fn () => $model->deleteByPrimaryKey(999999)));
$leaver     = seed_user($admin, 'leaver', 'leaver@example.test');
$leaverItem = seed_item($admin, $cat, $leaver, 'Gone with its seller');
pin('its seller is deleted', array(array($leaverItem, $leaverItem)), $goneIn(static fn () => User::getInstance()->deleteUser($leaver)));
$doomedCat  = seed_category($admin);
$doomedItem = seed_item($admin, $doomedCat, $user, 'Gone with its category');
pin('its category is deleted', array(array($doomedItem, $doomedItem)), $goneIn(static fn () => Category::getInstance()->deleteByPrimaryKey($doomedCat)));
osc_remove_hook('after_delete_item', $onGone);

harness_section('Item::deleteByCity / deleteByRegion / deleteByCountry / deleteByCityArea — empty scopes');

$resetDao();
$flush();
pin('deleteByCity on a city with no items returns int 0', 0, $model->deleteByCity(888881));
pin('deleteByRegion on a region with no items returns int 0', 0, $model->deleteByRegion(888882));
pin('deleteByCountry on a country with no items returns int 0', 0, $model->deleteByCountry('ZZ'));
pin('deleteByCityArea on a city area with no items returns int 0', 0, $model->deleteByCityArea(888883));

/* ----------------------------------------------------------------------------
 * Amendment T — the deliberate coercion drop. These pins assert the CONVERTED
 * behaviour (a VARCHAR column bound as a string), so they are RED against the
 * pre-conversion model, which compiled a bare numeric comparison in which
 * '00555' equals '555'. They flip green once findByPhone()/findByEmail() bind
 * their value as a string. Nothing above depends on these fixtures.
 * ------------------------------------------------------------------------- */
harness_section('Item::findByPhone / findByEmail — amendment T (RED until converted)');

$resetDao();
$flush();
$phoneA = seed_item($admin, $cat, $user, 'Phone 555');
$phoneB = seed_item($admin, $cat, $user, 'Phone 00555');
$setItem($phoneA, "s_contact_phone = '555'");
$setItem($phoneB, "s_contact_phone = '00555'");
pin(
    '[amendment T] findByPhone("555") binds a string, so only the exact "555" matches (legacy coerced and matched "00555" too)',
    1,
    count($model->findByPhone('555'))
);

$resetDao();
$flush();
$mailA = seed_item($admin, $cat, $user, 'Mail 123');
$mailB = seed_item($admin, $cat, $user, 'Mail 00123');
$setItem($mailA, "s_contact_email = '123'");
$setItem($mailB, "s_contact_email = '00123'");
pin(
    '[amendment T] findByEmail("123") binds a string, so only the exact "123" matches (legacy coerced and matched "00123" too)',
    1,
    count($model->findByEmail('123'))
);

/* ----------------------------------------------------------------------------
 * Leave a clean slate for the next file under the runner: the shared DAO
 * clause state and the object cache.
 * ------------------------------------------------------------------------- */
$resetDao();
$flush();

/* ----------------------------------------------------------------------------
 * The bug the primary fixture could not see: with no premium row anywhere, NOTEXPIRED's
 * stray OR matched nothing and the broken clause looked correct. One premium listing
 * owned by SOMEONE ELSE is what exposes it -- ungrouped, it reads
 * `(mine AND live) OR (any premium listing)` and a seller's own listing page fills up
 * with the whole site's premium rows, count and pager included.
 * ------------------------------------------------------------------------- */
harness_section('Item::findItemTypesByUserID — a stranger\'s premium listing stays out');

$resetDao();
$stranger     = seed_user($admin, 'stranger', 'stranger@example.test');
$strangerItem = seed_item($admin, $cat, $stranger, 'Stranger premium');
$setItem($strangerItem, 'b_premium = 1');

$ownRows = $model->findItemTypesByUserID($user, 0, 100, false);
$ownIds  = array_map(static function ($row) {
    return (int) $row['pk_i_id'];
}, $ownRows);
$owners  = array_unique(array_map(static function ($row) {
    return (int) $row['fk_i_user_id'];
}, $ownRows));

check(
    'the stranger\'s premium listing is absent from this user\'s rows',
    !in_array((int) $strangerItem, $ownIds, true)
);
pin('...and every row returned belongs to exactly one owner', 1, count($owners));
pin('...who is the user asked about', (int) $user, (int) reset($owners));
pin(
    'the count agrees with the rows, so the pager is not inflated either',
    (string) count($ownRows),
    $model->countItemTypesByUserID($user, false)
);

/* The premium row is still reachable where it should be -- this is a grouping fix,
   not a filter that drops premium listings. */
pin('the stranger sees their own premium listing', 1, count($model->findItemTypesByUserID($stranger, 0, 100, false)));
pin('...and it still counts as premium site-wide', '1', $model->findItemByTypes(null, 'premium', true));

/* ----------------------------------------------------------------------------
 * A title wider than t_item_description.s_title. Strict SQL mode refused the row,
 * leaving a live listing with no title or description; the model now cuts it.
 * ------------------------------------------------------------------------- */
harness_section('Item::insertLocale / updateLocaleForce — over-long titles under strict SQL');

$longTitle = str_repeat('é', 50) . str_repeat('t', 100);
$titleOf   = static function (int $id) use ($admin, $descTable): ?string {
    $row = $admin->query(
        "SELECT s_title FROM $descTable WHERE fk_i_item_id = $id AND fk_c_locale_code = 'en_US'"
    )->fetch_assoc();

    return $row['s_title'] ?? null;
};

$titled = seed_item($admin, $cat, $user, 'Long title');
$admin->query("DELETE FROM $descTable WHERE fk_i_item_id = $titled");

$mode = osc_db_scalar('SELECT @@SESSION.sql_mode');
osc_db_execute("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");
$inserted = $model->insertLocale($titled, 'en_US', $longTitle, 'A description');
$afterInsert = $titleOf($titled);
$replaced = $model->updateLocaleForce($titled, 'en_US', str_repeat('ü', 150), 'Another description');
$afterReplace = $titleOf($titled);
osc_db_execute('SET SESSION sql_mode = ?', array((string) $mode));

pin('a 150-character title is still written', true, $inserted);
pin('cut to the column width, in characters', mb_substr($longTitle, 0, 100, 'UTF-8'), $afterInsert);
pin('updateLocaleForce writes it too', true, $replaced);
pin('and cuts it the same way', str_repeat('ü', 100), $afterReplace);

harness_section('osc_max_characters_per_title — never wider than the column');

$titlePref = static function ($value): int {
    Preference::getInstance()->set('title_character_length', $value);

    return osc_max_characters_per_title();
};
pin('an unset preference falls back to the column width', 100, $titlePref(''));
pin('a stored 200 is capped at 100', 100, $titlePref('200'));
pin('a stored 60 is kept', 60, $titlePref('60'));
pin('a stored 0 falls back to the column width', 100, $titlePref('0'));

/* ----------------------------------------------------------------------------
 * My listings tabs with a held listing: it has its own tab and no other tab shows it.
 * ------------------------------------------------------------------------- */
harness_section('Item::findItemByTypes — held listings and the unpaid tab');

$resetDao();
$holder  = seed_user($admin, 'holder', 'holder@example.test');
$heldId  = seed_item($admin, $cat, $holder, 'Held', 5.0, 0, 0);
$setItem($heldId, 'dt_first_pub_date = NULL');
$blockId = seed_item($admin, $cat, $holder, 'Blocked', 5.0, 1, 0);
$pendId  = seed_item($admin, $cat, $holder, 'Pending', 5.0, 0, 1);
$liveId  = seed_item($admin, $cat, $holder, 'Live', 5.0);
$mine    = 'fk_i_user_id = ' . (int) $holder;
$idsOf   = static function (string $type) use ($model, $holder): array {
    $ids = array_map(static fn ($row) => (int) $row['pk_i_id'], $model->findItemTypesByUserID($holder, 0, 100, $type));
    sort($ids);

    return $ids;
};

pin('unpaid counts the held row only', '1', $model->findItemByTypes($mine, 'unpaid', true));
pin('blocked does not count the held row', '1', $model->findItemByTypes($mine, 'blocked', true));
pin('pending does not count the held row', '1', $model->findItemByTypes($mine, 'pending', true));
pin('all counts every row', '4', $model->findItemByTypes($mine, 'all', true));
pin('the unpaid tab lists the held id', array((int) $heldId), $idsOf('unpaid'));
pin('the blocked tab lists the blocked id', array((int) $blockId), $idsOf('blocked'));
pin('the pending tab lists the pending id', array((int) $pendId), $idsOf('pending'));
pin('the unpaid count agrees', '1', $model->countItemTypesByUserID($holder, 'unpaid'));

// Rows a plugin wrote without dt_first_pub_date: only a hidden and inactive one can read as held.
$legacyPend  = seed_item($admin, $cat, $holder, 'Legacy pending', 5.0, 0, 1);
$legacyBlock = seed_item($admin, $cat, $holder, 'Legacy blocked', 5.0, 1, 0);
$setItem($legacyPend, 'dt_first_pub_date = NULL');
$setItem($legacyBlock, 'dt_first_pub_date = NULL');
pin('a legacy row waiting for validation stays in the pending tab', array((int) $pendId, (int) $legacyPend), $idsOf('pending'));
pin('a legacy blocked row that is active stays in the blocked tab', array((int) $blockId, (int) $legacyBlock), $idsOf('blocked'));
pin('and neither reads as unpaid', array((int) $heldId), $idsOf('unpaid'));

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}

/* file end: ./tests/models/listing/item.php */
