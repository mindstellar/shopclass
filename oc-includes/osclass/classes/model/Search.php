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

use mindstellar\database\Db;
use mindstellar\database\DbException;
use mindstellar\search\query\SearchCompiler;
use mindstellar\search\query\SearchExecutor;
use mindstellar\search\query\SearchParts;
use mindstellar\search\query\SearchRecord;
use mindstellar\search\query\SqlValue;

/**
 * The listing search plugins and themes build on.
 *
 * It collects what is asked for; mindstellar\search\query builds the statements with
 * bound values and runs them. Fragments plugins pass in (addConditions(), addTable(),
 * addJoinTable(), addField(), addGroupBy(), addHaving(), $dao) are SQL and go in as
 * written.
 */
class Search extends DAO
{
    // Declares private static $instance; resetInstance() below replaces it.
    use \mindstellar\base\SharedInstance;

    /** The highest search count cap; a larger one is lowered to it. */
    public const COUNT_CAP_MAX = 100000;

    private SearchParts $parts;
    private $total_results;
    private bool $total_capped = false;
    private $total_results_table;
    private $primeResources = true;

    /**
     * @param bool $expired true includes listings the public cannot see
     */
    public function __construct($expired = false)
    {
        parent::__construct();
        $this->setTableName('t_item');
        $this->setFields(array('pk_i_id'));

        $this->parts = new SearchParts();
        // The rule for a public listing, shared with the category counts.
        $this->parts->liveConditions = Item::liveConditions(DB_TABLE_PREFIX . 't_item.');
        if (!$expired) {
            $this->addItemConditions($this->parts->liveConditions);
        }
        $this->total_results       = null;
        $this->total_results_table = null;
        $admin                     = defined('OC_ADMIN') && OC_ADMIN;
        $this->parts->userLocale   = osc_current_ui_locale();
        if ($admin) {
            $this->addField(sprintf('%st_item_location.*', DB_TABLE_PREFIX));
        }
    }

    /**
     * Establish the order of the search
     *
     * @param string      $o_c   column
     * @param string      $o_d   direction
     * @param string|null $table table qualifier, or a '%s'-style prefix format
     *
     * @return void
     */
    public function order($o_c = '', $o_d = 'DESC', $table = null)
    {
        $this->parts->ordering->order($o_c, $o_d, $table, $this->parts->pattern->active());
    }

    /**
     * Order by several t_item columns, each with its own direction, most significant first:
     * [['dt_pub_date', 'DESC'], ['pk_i_id', 'DESC']]. Replaces what order() set. To order by
     * relevance, use order().
     *
     * @param array<int,array{0:string,1:string}> $columns column => direction pairs
     *
     * @return void
     * @throws InvalidArgumentException for a column outside the allowed t_item columns or a
     *                                  direction other than ASC or DESC
     */
    public function orderBy(array $columns)
    {
        $this->parts->ordering->orderBy($columns);
    }

    /**
     * Limit the results of the search
     *
     * @param int      $l_i   offset
     * @param int|null $r_p_p results per page; null keeps the current value
     *
     * @return void
     */
    public function limit($l_i = 0, $r_p_p = null)
    {
        $this->parts->ordering->limit($l_i, $r_p_p);
    }

    /**
     * Constrain the search to an explicit set of item ids and page to its length.
     *
     * For hydrating a match set produced elsewhere (an external search engine, a
     * plugin's own query) through the core row fetch. The page is sized to the id
     * count, so the default page size of 10 cannot truncate it.
     *
     * @param array $ids           item primary keys; non-ints are dropped
     * @param bool  $preserveOrder keep the caller's order (its ranking) via FIND_IN_SET
     *
     * @return Search $this
     */
    public function fromPrimaryKeys(array $ids, $preserveOrder = true)
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

        if (empty($ids)) {
            // No ids is an empty result, not everything.
            $this->parts->addOnce('1 = 0');
            $this->limit(0, 0);

            return $this;
        }

        $this->parts->addOnce(DB_TABLE_PREFIX . 't_item.pk_i_id IN (' . SqlValue::placeholders(count($ids)) . ')', $ids);

        if ($preserveOrder) {
            $this->parts->leadOrder = array('FIND_IN_SET(' . DB_TABLE_PREFIX . "t_item.pk_i_id, '" . implode(',', $ids) . "')");
        }

        $this->limit(0, count($ids));

        return $this;
    }

    /**
     * Include listings the public cannot see — disabled, deactivated, spam or expired — in the
     * results. A default Search hides them; an admin table or an owner-facing view needs them.
     * This is the supported switch for that, instead of `new Search(true)` (which cannot be
     * undone, and which the newInstance() singleton can never be).
     *
     * @param bool $include
     *
     * @return $this
     */
    public function includeHidden($include = true)
    {
        if ($include) {
            $this->parts->plugin->removeItemConditions($this->parts->liveConditions);
        } else {
            $this->addItemConditions($this->parts->liveConditions);
        }

        return $this;
    }

    /**
     * Add item conditions to the search
     *
     * @param string|array<int,string> $conditions
     *
     * @return void
     */
    public function addItemConditions($conditions)
    {
        $this->parts->plugin->addItemConditions($conditions);
    }

    /**
     * Add new fields to the search
     *
     * @param string|array<int,string> $fields
     *
     * @return void
     */
    public function addField($fields)
    {
        $this->parts->plugin->addField($fields, (array)$this->getFields());
    }

    /**
     * @deprecated 7.0.0 Use getInstance(); it returns the shared instance, not a new one.
     */
    public static function newInstance()
    {
        return self::getInstance();
    }

    /**
     * Replace the shared Search instance; null clears it, so the next newInstance()
     * builds a fresh one.
     *
     * @param \Search|null $instance
     *
     * @return \Search|null the instance it replaced
     */
    public static function resetInstance($instance = null)
    {
        $previous       = self::$instance;
        self::$instance = $instance instanceof self ? $instance : null;

        return $previous;
    }

    /**
     * Return an array with columns allowed for sorting
     *
     * @return string[]
     */
    public static function getAllowedColumnsForSorting()
    {
        return array('i_price', 'dt_pub_date', 'dt_expiration', 'relevance', 'distance');
    }

    /**
     * Return an array with of sorting
     *
     * @return array<int,string>
     */
    public static function getAllowedTypesForSorting()
    {
        return array(0 => 'asc', 1 => 'desc');
    }

    /**
     * Filter by one custom field. $condition is the SQL MySQL runs; $filter is the same rule as
     * plain values, which filters() shows a search backend, so it must describe exactly what
     * $condition does. One filter per field: a second call replaces the typed rule but both
     * conditions apply, so filters() then reports raw SQL and a backend leaves the search to MySQL.
     *
     * $countCondition is the text the count runs instead, matching the same listings; null = the same.
     *
     * @param int                 $fieldId
     * @param array<string,mixed> $filter         type, op and its values; see SearchFilters::$meta
     * @param string              $condition
     * @param string|null         $countCondition
     *
     * @return void
     * @since 7.0.0
     */
    public function addFieldFilter(int $fieldId, array $filter, string $condition, ?string $countCondition = null): void
    {
        $condition                   = trim($condition);
        $this->parts->meta[$fieldId] = array('filter' => $filter, 'sql' => $condition);
        $this->addPair($condition, $countCondition);
    }

    /**
     * Add conditions to the search
     *
     * @param string|array<int,string> $conditions
     *
     * @return void
     */
    public function addConditions($conditions)
    {
        $this->parts->plugin->addConditions($conditions);
    }

    /**
     * Add one condition whose values come in $params, one per `?`.
     *
     * Plugin conditions are kept as SQL text (the sql_search_conditions filter and
     * toJson() show them), so each value is type-checked and inlined: ints and finite
     * floats as they are, booleans as 1/0, null as NULL, strings escaped and quoted.
     * The fragment itself may hold no quotes, so every `?` in it is a placeholder.
     * $countSql is the text the count runs instead, matching the same listings; its `?` are filled
     * from the same $params, so it has as many as $sql, or none; null = the same text.
     *
     * @param string                              $sql      e.g. 't_item.pk_i_id < ?'
     * @param array<int,int|float|string|bool|null> $params
     * @param string|null                         $countSql
     *
     * @return void
     * @throws InvalidArgumentException for a quote in $sql or $countSql, a count that does not match, or a value of another type
     */
    public function addCondition(string $sql, array $params = array(), ?string $countSql = null)
    {
        $params = array_values($params);
        $page   = self::inline($sql, $params);
        if ($countSql !== null && !str_contains($countSql, '?')) {
            $count = self::inline($countSql, array());
        } else {
            $count = $countSql === null ? null : self::inline($countSql, $params);
        }
        $this->addPair($page, $count);
    }

    /**
     * @param string      $page
     * @param string|null $count
     *
     * @return void
     */
    private function addPair(string $page, ?string $count): void
    {
        if ($count === null) {
            $this->addConditions($page);
        } else {
            $this->parts->plugin->addCondition($page, $count);
        }
    }

    /**
     * @param string                                $sql
     * @param array<int,int|float|string|bool|null> $params
     *
     * @return string
     * @throws InvalidArgumentException
     */
    private static function inline(string $sql, array $params): string
    {
        if (strpbrk($sql, "'\"\\`#") !== false || str_contains($sql, '--') || str_contains($sql, '/*')) {
            throw new InvalidArgumentException('Search::addCondition(): pass values in $params, not quoted in the SQL.');
        }
        $parts = explode('?', $sql);
        if (count($parts) - 1 !== count($params)) {
            throw new InvalidArgumentException('Search::addCondition(): ' . (count($parts) - 1) . ' placeholders, ' . count($params) . ' values.');
        }
        $out = $parts[0];
        foreach ($params as $i => $value) {
            $out .= match (true) {
                is_int($value)                        => (string)$value,
                is_float($value) && is_finite($value) => (string)$value,
                is_bool($value)                       => $value ? '1' : '0',
                $value === null                       => 'NULL',
                is_string($value)                     => "'" . SqlValue::escape($value) . "'",
                default                               => throw new InvalidArgumentException('Search::addCondition(): a value must be an int, a finite float, a string, a bool or null.'),
            };
            $out .= $parts[$i + 1];
        }

        return $out;
    }

    /**
     * Whether doSearch() primes the photo cache for the page, which the theme then reads per
     * listing. On by default; a caller that loads photos itself turns it off.
     *
     * @param bool $prime
     *
     * @return void
     */
    public function primeResources($prime = true)
    {
        $this->primeResources = (bool)$prime;
    }

    /**
     * Add locale conditions to the search
     *
     * @param string|array<int,string> $locales
     *
     * @return void
     * @since  3.2
     */
    public function addLocale($locales)
    {
        $this->parts->pattern->addLocale($locales);
    }

    /**
     * Add extra table to the search
     *
     * @param string|array<int,string> $tables
     *
     * @return void
     */
    public function addTable($tables)
    {
        $this->parts->plugin->addTable($tables);
    }

    /**
     * Add group by to the search
     *
     * @param string $groupBy
     *
     * @return void
     */
    public function addGroupBy($groupBy)
    {
        $this->parts->plugin->setGroupBy($groupBy);
    }

    /**
     * Select the page of the search
     *
     * @param int      $p     page
     * @param int|null $r_p_p results per page; null keeps the current value
     *
     * @return void
     */
    public function page($p = 0, $r_p_p = null)
    {
        $this->parts->ordering->page($p, $r_p_p);
    }

    /**
     * Add city areas to the search
     *
     * @param string|int|array<int,string|int> $city_area
     *
     * @return void
     */
    public function addCityArea($city_area = array())
    {
        $this->parts->locations->addCityArea($city_area);
    }

    /**
     * Establish max price
     *
     * @param int $price
     *
     * @return void
     */
    public function priceMax($price)
    {
        $this->priceRange(null, $price);
    }

    /**
     * Establish price range
     *
     * @param int|null $price_min
     * @param int|null $price_max
     *
     * @return void
     */
    public function priceRange($price_min = 0, $price_max = 0)
    {
        $this->parts->priceRange($price_min, $price_max);
    }

    /**
     * Establish min price
     *
     * @param int $price
     *
     * @return void
     */
    public function priceMin($price)
    {
        $this->priceRange($price, null);
    }

    /**
     * Set having sentence to sql
     *
     * @param string $having
     *
     * @return void
     */
    public function addHaving($having)
    {
        $this->parts->plugin->setHaving($having);
    }

    /**
     * Filter by email
     *
     * @param string $email
     *
     * @return void
     * @since  2.4
     */
    public function addContactEmail($email)
    {
        $this->parts->byContactEmail = true;
        $this->parts->contactEmail   = $email;
    }

    /**
     * Exclude one user's listings from the results.
     *
     * @param int $id
     *
     * @return void
     */
    public function notFromUser($id)
    {
        $p = DB_TABLE_PREFIX;
        $this->parts->addOnce('(' . $p . 't_item.fk_i_user_id != ? || ' . $p . 't_item.fk_i_user_id IS NULL) ', array((int)$id));
    }

    /**
     * Restrict the search to one listing id.
     *
     * @param int $id
     *
     * @return void
     */
    public function addItemId($id)
    {
        $this->parts->byItemId = true;
        $this->parts->itemId   = $id;
    }

    /**
     * Keep listings whose status flag is $value: b_active, b_enabled, b_spam or b_premium.
     *
     * @throws \InvalidArgumentException for any other column
     */
    public function addFlag(string $column, bool $value): void
    {
        if (!in_array($column, SearchParts::FLAGS, true)) {
            throw new \InvalidArgumentException('Not a listing flag: ' . $column);
        }
        $this->parts->flags[$column] = $value ? 1 : 0;
    }

    /**
     *  Add joins for future use
     *
     * @param string $key
     * @param string $table
     * @param string $condition
     * @param string $type
     *
     * @return void
     * @since 2.4
     */
    public function addJoinTable($key, $table, $condition, $type)
    {
        $this->parts->plugin->addJoin($key, $table, $condition, $type);
    }

    /**
     * Return number of ads selected
     *
     * @return int
     */
    public function count()
    {
        if (null === $this->total_results) {
            $this->countMatches();
        }

        return $this->total_results;
    }

    /**
     * Count the matches without reading the rows; count() then returns it too.
     * With $cached the total is kept apart from the page and the sort. With $cap above 0
     * it stops at $cap (at most COUNT_CAP_MAX) and totalCapped() says whether there were more.
     *
     * @return int
     */
    public function countMatches(bool $cached = false, int $cap = 0): int
    {
        $cap   = min($cap, self::COUNT_CAP_MAX);
        $limit = $cap > 0 ? $cap + 1 : 0;
        $total = fn (): int => SearchExecutor::total(SearchCompiler::count($this->matchesStatement(), $limit));
        if (!$cached) {
            $found = $total();
        } else {
            $key   = 'total|' . osc_current_user_locale() . '|' . ($limit > 0 ? 'cap' . $limit . '|' : '') . SearchRecord::encodeMatching($this->parts);
            $found = (int) \mindstellar\cache\CacheGroup::remember('search', $key, $total);
        }
        $this->total_capped = $cap > 0 && $found > $cap;

        return $this->total_results = $this->total_capped ? $cap : $found;
    }

    /**
     * The match list a count wraps, one row per match with `pk_i_id`, as SQL and its values.
     *
     * @internal
     * @return array{0:string,1:array<int,mixed>}
     */
    public function matchesStatement(): array
    {
        return SearchCompiler::results($this->parts, $this->pluginDao(), true);
    }

    /**
     * Whether the last countMatches() stopped at its cap, so there are more matches than it gave.
     */
    public function totalCapped(): bool
    {
        return $this->total_capped;
    }

    /**
     * The legacy builder only when a plugin has already read it; reading $this->dao would build one.
     */
    private function pluginDao(): ?\DBCommandClass
    {
        return array_key_exists('dao', get_object_vars($this)) ? $this->dao : null;
    }

    /**
     * Perform the search
     *
     * @param bool $extended if you want to extend ad's data
     *
     * @param bool $count
     *
     * @return array<int,array<string,mixed>> Empty when the query failed
     */
    public function doSearch($extended = true, $count = true)
    {
        $mainError = false;
        $dao = $this->pluginDao();
        try {
            $items = SearchExecutor::page($this->parts, $dao);
        } catch (DbException $e) {
            $items     = array();
            $mainError = true;
        }

        // COUNT(*) over the unlimited match list: exact, and one row on the wire.
        $this->total_results = $count ? $this->countMatches() : 0;

        if ($mainError) {
            return array();
        }

        if (($extended === true) && !empty($items)) {
            return $this->primeResources ? Item::getInstance()->extendData($items) : Item::getInstance()->extendRows($items);
        }

        return $items;
    }

    /**
     * The featured-block SQL, its values as `?` placeholders.
     *
     * @param int $num
     *
     * @return string
     */
    // @phpstan-ignore method.unused (called through reflection by the tests)
    private function makeSQLPremium($num = 2)
    {
        return SearchCompiler::premiums($this->parts, $num)[0];
    }

    /**
     * Return total items on t_item without any filter
     *
     * @return string|null The count as a string, null when the query failed
     */
    public function countAll()
    {
        if (null === $this->total_results_table) {
            try {
                $row                       = Db::selectOne('SELECT COUNT(*) AS total FROM ' . DB_TABLE_PREFIX . 't_item');
                $this->total_results_table = $row === null ? null : (string)$row['total'];
            } catch (DbException $e) {
                // A later call retries.
                $this->total_results_table = null;
            }
        }

        return $this->total_results_table;
    }

    /**
     * Premium listings matching only the keyword, location and category, in a random
     * order that holds for a few minutes.
     *
     * @param int $max
     *
     * @return array<int,array<string,mixed>> Empty when there are no premium listings
     */
    public function getPremiums($max = 2)
    {
        // The order holds for the rotation window, so the rows can be kept that long.
        $query = SearchCompiler::premiums($this->parts, $max);
        $items = \mindstellar\cache\CacheGroup::remember('search', 'premiums:' . md5(serialize($query)), static function () use ($query): ?array {
            try {
                return SearchExecutor::rows($query);
            } catch (DbException $e) {
                return null;
            }
        }, SearchCompiler::PREMIUM_ROTATION) ?? array();

        if (!empty($items)) {
            // This block shows on the home, category and search pages: one write for all
            // of it, and none for a crawler.
            if (osc_request_counts_as_view()) {
                \mindstellar\listing\ListingCounters::addPremiumViews(array_column($items, 'pk_i_id'));
            }

            return Item::getInstance()->extendData($items);
        }

        return array();
    }

    /**
     * Return latest posted items, you can filter by category and specify the
     * number of items returned.
     *
     * @param int                 $numItems
     * @param array<string,mixed> $options    sCategory / sCity / sRegion / sCountry filters
     * @param bool                $withPicture
     *
     * @return array<int,array<string,mixed>>
     */
    public function getLatestItems($numItems = 10, $options = array(), $withPicture = false)
    {
        $key = 'latest:' . osc_current_user_locale() . '|' . $numItems . json_encode($options) . (int)$withPicture;

        return \mindstellar\cache\CacheGroup::remember('search', $key, function () use ($numItems, $options, $withPicture): array {
            $this->set_rpp($numItems);
            if ($withPicture) {
                $this->withPicture(true);
            }
            if (isset($options['sCategory'])) {
                $this->addCategory($options['sCategory']);
            }
            if (isset($options['sCountry'])) {
                $this->addCountry($options['sCountry']);
            }
            if (isset($options['sRegion'])) {
                $this->addRegion($options['sRegion']);
            }
            if (isset($options['sCity'])) {
                $this->addCity($options['sCity']);
            }
            if (isset($options['sUser'])) {
                $this->fromUser($options['sUser']);
            }

            // Callers only list the rows, so skip the COUNT(*).
            return $this->doSearch(true, false);
        });
    }

    /**
     * Limit the results of the search
     *
     * @param int $r_p_p
     *
     * @return void
     */
    public function set_rpp($r_p_p)
    {
        $this->parts->ordering->setPerPage($r_p_p);
    }

    /**
     * Filter by ad with picture or not
     *
     * @param bool $pic
     *
     * @return void
     */
    public function withPicture($pic = false)
    {
        $this->parts->withPicture = $pic;
    }

    /**
     * Add categories to the search
     *
     * @param int|string|array<string,mixed>|null $category Category id, slug, or a category row
     *
     * @return bool False when $category is empty or unknown
     */
    public function addCategory($category = null)
    {
        return $this->parts->categories->add($category);
    }

    /**
     * Add countries to the search
     *
     * @param string|array<int,string> $country Country codes or names
     *
     * @return void
     */
    public function addCountry($country = array())
    {
        $this->parts->locations->addCountry($country);
    }

    /**
     * Add regions to the search
     *
     * @param string|int|array<int,string|int> $region Region ids or names
     *
     * @return void
     */
    public function addRegion($region = array())
    {
        $this->parts->locations->addRegion($region);
    }

    /**
     * Add cities to the search
     *
     * @param string|int|array<int,string|int> $city City ids or names
     *
     * @return void
     */
    public function addCity($city = array())
    {
        $this->parts->locations->addCity($city);
    }

    /**
     * Keep only listings within $km of a point, and give each row its distance in km, so
     * order('distance') lists the nearest first.
     */
    public function near(float $lat, float $lng, float $km): void
    {
        $this->parts->radius->near($lat, $lng, $km);
    }

    /**
     * The point and radius set by near(), or null.
     *
     * @return array{lat:float,lng:float,km:float}|null
     */
    public function nearPoint(): ?array
    {
        return $this->parts->radius->recorded();
    }

    /**
     * Keep only listings whose point is inside this box. West past east crosses the date line.
     */
    public function inBox(float $west, float $south, float $east, float $north): void
    {
        $this->parts->box->within($west, $south, $east, $north);
    }

    /**
     * The box set by inBox(), or null.
     *
     * @return array{west:float,south:float,east:float,north:float}|null
     */
    public function box(): ?array
    {
        return $this->parts->box->recorded();
    }

    /**
     * Return ads from specified users
     *
     * @param string|int|array<int,string|int>|null $id User ids or usernames
     *
     * @return void
     */
    public function fromUser($id = null)
    {
        $this->parts->users->from($id);
    }

    /**
     * Returns number of ads from each country
     *
     * @param string $zero if you want to include locations with zero results
     * @param string $order
     *
     * @return array<int,array<string,string|null>>
     *
     * @see        CountryStats::listCountries
     * @deprecated since 2.4 use CountryStats::listCountries() instead
     */
    public function listCountries($zero = '>', $order = 'items DESC')
    {
        return CountryStats::getInstance()->listCountries($zero, $order);
    }

    /**
     * Returns number of ads from each region
     * <code>
     *  Search::getInstance()->listRegions($country, ">=", "country_name ASC" )
     * </code>
     *
     * @param string $country
     * @param string $zero if you want to include locations with zero results
     * @param string $order
     *
     * @return array<int,array<string,string|null>>
     *
     * @see        RegionStats::listRegions
     * @deprecated since 2.4 use RegionStats::listRegions() instead
     */
    public function listRegions($country = '%%%%', $zero = '>', $order = 'items DESC')
    {
        return RegionStats::getInstance()->listRegions($country, $zero, $order);
    }

    /**
     * Returns number of ads from each city
     *
     * <code>
     *  Search::getInstance()->listCities($region, ">=", "city_name ASC" )
     * </code>
     *
     * @param int|string|null $region a region id, or %%%% for any
     * @param string $zero if you want to include locations with zero results
     * @param string $order
     *
     * @return array<int,array<string,string|null>>
     *
     * @see        CityStats::listCities
     * @deprecated since 2.4 use CityStats::listCities() instead
     */
    public function listCities($region = null, $zero = '>', $order = 'city_name ASC')
    {
        return CityStats::getInstance()->listCities($region, $zero, $order);
    }

    /**
     * Returns number of ads from each city area
     *
     * @param int|string|null $city a city id, or %%%% for any
     * @param string   $zero if you want to include locations with zero results
     * @param string   $order
     *
     * @return array<int,array<string,string|null>>
     */
    public function listCityAreas($city = null, $zero = '>', $order = 'items DESC')
    {
        // The sort column and the comparison come from fixed sets, never from caller text.
        $aOrder   = explode(' ', $order);
        $orderCol = preg_match('/^[A-Za-z0-9_.]+$/', $aOrder[0] ?? '') === 1 ? $aOrder[0] : 'items';
        $orderDir = (isset($aOrder[1]) && in_array(strtoupper($aOrder[1]), array('ASC', 'DESC'), true))
            ? strtoupper($aOrder[1]) : 'DESC';
        if (!in_array($zero, array('>', '>=', '<', '<=', '=', '<>', '!='), true)) {
            $zero = '>';
        }

        $p   = DB_TABLE_PREFIX;
        $sql = 'SELECT fk_i_city_area_id as city_area_id, s_city_area as city_area_name,'
            . ' fk_i_city_id, s_city as city_name, fk_i_region_id as region_id,'
            . ' s_region as region_name, fk_c_country_code as pk_c_code, s_country as country_name,'
            . ' count(*) as items'
            . ' FROM ' . $p . 't_item, ' . $p . 't_item_location, ' . $p . 't_category, ' . $p . 't_country'
            . ' WHERE ' . $p . 't_item.pk_i_id = ' . $p . 't_item_location.fk_i_item_id'
            . ' AND ' . $p . 't_item.b_enabled = 1'
            . ' AND ' . $p . 't_item.b_active = 1'
            . ' AND ' . $p . 't_item.b_spam = 0'
            . ' AND ' . $p . 't_category.b_enabled = 1'
            . ' AND ' . $p . 't_category.pk_i_id = ' . $p . 't_item.fk_i_category_id'
            . ' AND (' . $p . 't_item.b_premium = 1 || ' . $p . 't_category.i_expiration_days = 0'
            . ' || DATEDIFF(?, ' . $p . 't_item.dt_pub_date) < ' . $p . 't_category.i_expiration_days)'
            . ' AND fk_i_city_area_id IS NOT NULL'
            . ' AND ' . $p . 't_country.pk_c_code = fk_c_country_code';

        $params = array(date('Y-m-d H:i:s'));
        if ((int)$city !== 0) {
            $sql      .= ' AND fk_i_city_id = ?';
            $params[] = (int)$city;
        }

        $sql .= ' GROUP BY fk_i_city_area_id'
            . ' HAVING items ' . $zero . ' 0'
            . ' ORDER BY ' . $orderCol . ' ' . $orderDir;

        try {
            return Db::stringifyRows(Db::select($sql, $params));
        } catch (DbException $e) {
            return array();
        }
    }

    /**
     * The search's attributes as JSON. It is the key of core's result cache, and themes
     * and search backends read it; saved alerts no longer store it.
     *
     * @param bool $convert ignored since 6.4.0; kept so existing callers still work
     *
     * @return string
     */
    public function toJson($convert = false)
    {
        return SearchRecord::encode($this->parts);
    }

    /**
     * What this search filters by, as plain values. Search backends read this, not toJson().
     *
     * @return \mindstellar\search\SearchFilters
     * @since 7.0.0
     */
    public function filters(): \mindstellar\search\SearchFilters
    {
        return \mindstellar\search\SearchFilters::from($this->parts);
    }

    /**
     * Restore a whole search from a stored alert's decoded JSON.
     *
     * @param array<string,mixed> $aData
     *
     * @return void
     */
    public function setJsonAlert($aData)
    {
        SearchRecord::restore($this, $this->parts, $aData);
    }

    /**
     * Filter by search pattern
     *
     * @param string $pattern
     *
     * @return void
     * @since  2.4
     */
    public function addPattern($pattern)
    {
        $this->parts->pattern->set($pattern);
    }

    /**
     * Filter by premium ad status
     *
     * @param bool $premium
     *
     * @return void
     * @since  3.2
     */
    public function onlyPremium($premium = false)
    {
        $this->parts->onlyPremium = $premium;
    }
}

/* file end: ./oc-includes/osclass/model/Search.php */
