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
use mindstellar\utility\Utils;

/**
 * User DAO
 */
class User extends DAO
{
    use \mindstellar\base\SharedInstance;

    /** Seconds an s_pass_code stays valid, for both password reset and e-mail change. */
    public const PASS_CODE_TTL = 86400;

    /** Purposes an s_pass_code is bound to, so a code issued for one never passes as the other. */
    public const PASS_CODE_RESET = 'reset';
    public const PASS_CODE_EMAIL = 'email';

    /**
     * The stored form of an account code: its purpose plus a SHA-256 of the code.
     *
     * @param string $purpose self::PASS_CODE_RESET or self::PASS_CODE_EMAIL
     * @param string $code    the code as sent in the link
     *
     * @return string
     */
    public static function passCodeHash(string $purpose, string $code): string
    {
        return $purpose . ':' . hash('sha256', $code);
    }

    /**
     * Issue a fresh account code for one purpose, replacing any pending one.
     *
     * @param int    $userId
     * @param string $purpose self::PASS_CODE_RESET or self::PASS_CODE_EMAIL
     *
     * @return string the plain code for the link; only its hash is stored
     */
    public function issuePassCode(int $userId, string $purpose): string
    {
        $code = osc_genRandomPassword(30);
        $this->update(
            array(
                's_pass_code' => self::passCodeHash($purpose, $code),
                's_pass_date' => date('Y-m-d H:i:s'),
                's_pass_ip'   => Utils::getClientIp(),
            ),
            array('pk_i_id' => $userId)
        );

        return $code;
    }

    /**
     * User constructor.
     */
    public function __construct()
    {
        parent::__construct();
        $this->setTableName('t_user');
        $this->setPrimaryKey('pk_i_id');
        $array_fields = array(
            'pk_i_id',
            'dt_reg_date',
            'dt_mod_date',
            's_name',
            's_password',
            's_secret',
            's_username',
            's_email',
            's_website',
            's_phone_land',
            's_phone_mobile',
            'b_enabled',
            'b_active',
            's_pass_code',
            's_pass_date',
            's_pass_ip',
            'fk_c_country_code',
            's_country',
            's_address',
            's_zip',
            'fk_i_region_id',
            's_region',
            'fk_i_city_id',
            's_city',
            'fk_i_city_area_id',
            's_city_area',
            'd_coord_lat',
            'd_coord_long',
            'b_company',
            'i_items',
            'i_comments',
            'dt_access_date',
            's_access_ip'
        );
        $this->setFields($array_fields);
    }

    /**
     * @deprecated 7.0.0 Use getInstance(); it returns the shared instance, not a new one.
     */
    public static function newInstance()
    {
        return self::getInstance();
    }

    /**
     * Autocomplete users by a name or email prefix.
     *
     * @param string $query
     *
     * @return array<int,array{id:string,label:string,value:string}>
     * @since  2.3.2
     */
    public function ajax($query = '')
    {
        // Aliased projection and an OR of two prefix LIKEs are beyond the
        // builder's identifier allowlist, so this is hand-written. The search
        // term is bound; legacy like(..., 'after') matched a prefix and escaped
        // %/_ in the payload, reproduced here. LIMIT 0, 10 is offset 0, count 10.
        $pattern = \mindstellar\database\QueryBuilder::escapeLike((string)$query) . '%';
        // The e-mail is its own key as well as part of the label: the admin listing editor
        // resolves a seller by e-mail, and reading it back out of a label is guesswork.
        $sql     = 'SELECT pk_i_id as id, CONCAT(s_name, \' (\', s_email, \')\') as label, s_name as value,'
            . ' s_email as email'
            . ' FROM ' . $this->getTableName()
            . ' WHERE s_name LIKE ? OR s_email LIKE ? LIMIT 10';

        try {
            $rows = Db::select($sql, array($pattern, $pattern));
        } catch (\mindstellar\database\DbException $e) {
            return array();
        }

        return Db::stringifyRows($rows);
    }

    /**
     * Find an user by its primary key
     *
     * @param int         $id
     * @param string|null $locale
     *
     * @return array<string,mixed> Empty when the id matches no single row
     */
    public function findByPrimaryKey($id, $locale = null)
    {
        $key   = md5(osc_base_url() . 'User:findByPrimaryKey:' . $id . $locale);
        $found = false;
        $cache = osc_cache_get($key, $found);
        if ($cache !== false) {
            return $cache;
        }

        try {
            $rows = Db::table($this->getTableName())
                ->where($this->getPrimaryKey(), $id)
                ->limit(2)
                ->get();
        } catch (\mindstellar\database\DbException $e) {
            return array();
        }

        if (count($rows) != 1) {
            return array();
        }

        $user = $this->extendData(Db::stringifyRow($rows[0]), $locale);
        if (\mindstellar\cache\CacheManager::mayStore()) {
            osc_cache_set($key, $user, OSC_CACHE_TTL);
        }

        return $user;
    }

    /**
     * Update user rows, dropping the cached row for the user written.
     *
     * findByPrimaryKey() caches the whole row, so with a persistent object cache every write
     * is invisible until the entry's TTL lapses: a newly activated account cannot sign in, a
     * banned one keeps working, and a changed s_password goes on authenticating old remember-me
     * cookies. Only pk-targeted updates carry an id to invalidate.
     *
     * @param array<string,mixed> $values
     * @param array<string,mixed> $where
     *
     * @return int|false rows changed, or false on a rejected/failed update (as DAO::update)
     */
    public function update($values, $where)
    {
        $result = parent::update($values, $where);

        if (is_array($where) && isset($where['pk_i_id'])
            && function_exists('osc_invalidate_user_cache')
        ) {
            osc_invalidate_user_cache($where['pk_i_id']);
        }

        return $result;
    }

    /**
     * Add description to user array
     *
     * @param array<string,mixed> $user
     * @param string|null         $locale
     *
     * @return array<string,mixed>
     * @throws \mindstellar\database\DbException on a query failure
     * @since 3.1.1
     */
    private function extendData($user, $locale = null)
    {
        $query = Db::table(DB_TABLE_PREFIX . 't_user_description')
            ->where('fk_i_user_id', $user['pk_i_id']);
        if (null !== $locale) {
            $query = $query->where('fk_c_locale_code', $locale);
        }
        $descriptions = Db::stringifyRows($query->get());

        $user['locale'] = array();
        foreach ($descriptions as $sub_row) {
            $user['locale'][$sub_row['fk_c_locale_code']] = $sub_row;
        }

        return $user;
    }

    /**
     * Find an user by its username
     *
     * @param string      $username
     * @param string|null $locale
     *
     * @return array<string,mixed>|false Empty array when no single row matches, false on a query failure
     * @since  3.1
     */
    public function findByUsername($username, $locale = null)
    {
        try {
            $rows = Db::table($this->getTableName())
                ->where('s_username', $username)
                ->limit(2)
                ->get();
        } catch (\mindstellar\database\DbException $e) {
            return false;
        }

        if (count($rows) == 1) {
            return $this->extendData(Db::stringifyRow($rows[0]), $locale);
        }

        return array();
    }

    /**
     * Find an user by its email and password
     *
     * @param string      $email
     * @param string      $password
     * @param string|null $locale
     *
     * @return array<string,mixed> Empty when the credentials do not match
     */
    public function findByCredentials($email, $password, $locale = null)
    {
        $user = $this->findByEmail($email);
        if (isset($user['s_password']) && osc_verify_password($password, $user['s_password'])) {
            return $this->extendData($user, $locale);
        }

        return array();
    }

    /**
     * Find an user by its email
     *
     * @param string      $email
     * @param string|null $locale
     *
     * @return array<string,mixed>|false Empty array when no single row matches, false on a query failure
     */
    public function findByEmail($email, $locale = null)
    {
        try {
            $rows = Db::table($this->getTableName())
                ->where('s_email', $email)
                ->limit(2)
                ->get();
        } catch (\mindstellar\database\DbException $e) {
            return false;
        }

        if (count($rows) == 1) {
            return $this->extendData(Db::stringifyRow($rows[0]), $locale);
        }

        return array();
    }

    /**
     * Find an user by its id and secret
     *
     * @param int         $id
     * @param string      $secret
     * @param string|null $locale
     *
     * @return array<string,mixed>|false Empty array when no single row matches, false on a query failure
     */
    public function findByIdSecret($id, $secret, $locale = null)
    {
        // The secret must be compared as a string. Passed through the legacy
        // escape(), a value such as "0" reached MySQL unquoted, which turned this
        // into a numeric comparison against a VARCHAR column -- and any secret
        // beginning with a letter evaluates to 0, so the cookie value "0" matched
        // almost every account.
        try {
            $row = Db::table($this->getTableName())
                ->where('pk_i_id', $id)
                ->where('s_secret', (string)$secret)
                ->limit(2)
                ->get();
        } catch (\mindstellar\database\DbException $e) {
            return false;
        }

        if (count($row) === 1) {
            return $this->extendData(Db::stringifyRow($row[0]), $locale);
        }

        return array();
    }

    /**
     * Find a user by its id and an unexpired password-reset code.
     *
     * @param int         $id
     * @param string      $secret Reset code
     * @param string|null $locale
     *
     * @return array<string,mixed>|false|null Null for an empty code, empty array when no single
     *         row matches, false on a query failure
     */
    public function findByIdPasswordSecret($id, $secret, $locale = null)
    {
        if ($secret == '') {
            return null;
        }
        $date = date('Y-m-d H:i:s', time() - self::PASS_CODE_TTL);

        // Same string comparison as findByIdSecret: the reset code is a VARCHAR,
        // and comparing it numerically let "0" match any code beginning with a
        // letter. The cut-off date is bound rather than interpolated.
        try {
            $row = Db::table($this->getTableName())
                ->where('pk_i_id', $id)
                ->where('s_pass_code', self::passCodeHash(self::PASS_CODE_RESET, (string)$secret))
                ->where('s_pass_date', '>=', $date)
                ->limit(2)
                ->get();
        } catch (\mindstellar\database\DbException $e) {
            return false;
        }

        if (count($row) === 1) {
            return $this->extendData(Db::stringifyRow($row[0]), $locale);
        }

        return array();
    }

    /**
     * Delete an user given its id
     *
     * @param int|null $id
     *
     * @return bool True only when exactly one user row was removed
     */
    public function deleteUser($id = null)
    {
        if ($id != null) {
            osc_run_hook('delete_user', $id);

            try {
                $items = Db::table(DB_TABLE_PREFIX . 't_item')
                    ->select('pk_i_id', 'fk_i_category_id')
                    ->where('fk_i_user_id', $id)
                    ->get();
            } catch (\mindstellar\database\DbException $e) {
                $items = array();
            }

            $itemManager = Item::getInstance();
            foreach ($items as $item) {
                $itemManager->deleteByPrimaryKey($item['pk_i_id']);
            }

            ItemComment::getInstance()->delete(array('fk_i_user_id' => $id));

            // All four cascade, and stay listed for installs whose foreign keys were
            // never created. t_billing_ledger and t_billing_order are deliberately left
            // alone: the accounting record has to outlive the account, so neither has a
            // foreign key.
            $dependents = array('t_user_description', 't_alerts', 't_form_submission', 't_user_role');

            // The user's own t_resource rows (avatars) go in the same transaction; their
            // stored files are removed only after the outermost transaction commits.
            $ownerType = \mindstellar\model\Resource::OWNER_USER;
            try {
                $resources = Db::table(DB_TABLE_PREFIX . 't_resource')
                    ->where('s_owner_type', $ownerType)
                    ->where('i_owner_id', (int)$id)
                    ->get();
            } catch (\mindstellar\database\DbException $e) {
                $resources = array();
            }

            try {
                $deleted = Db::transaction(function () use ($id, $dependents, $ownerType) {
                    foreach ($dependents as $depTable) {
                        Db::table(DB_TABLE_PREFIX . $depTable)->where('fk_i_user_id', $id)->delete();
                    }
                    \UserEmailTmp::getInstance()->deleteByUser($id);
                    Db::table(DB_TABLE_PREFIX . 't_resource')
                        ->where('s_owner_type', $ownerType)
                        ->where('i_owner_id', (int)$id)
                        ->delete();

                    return Db::table($this->getTableName())->where('pk_i_id', $id)->delete();
                });
            } catch (\Throwable $e) {
                // Rolled back together, so a user who cannot be removed keeps their
                // profile and alerts rather than being left as a bare login row.
                $deleted = 0;
            }

            if ($deleted === 1) {
                Db::afterCommit(static function () use ($resources, $id): void {
                    try {
                        (new \mindstellar\storage\ResourceUploader())->purgeDeleted($resources);
                    } catch (\Throwable $e) {
                        error_log('deleteUser: stored files of user ' . (int)$id . ' not removed: ' . $e->getMessage());
                    }
                });
                osc_run_hook('after_delete_user', $id);

                return true;
            }
        }

        return false;
    }

    /**
     * Update users' description
     *
     * @param int    $id
     * @param string $locale
     * @param string $info
     *
     * @return int|bool Number of affected rows on an update, the insert's own
     *                  boolean when the row did not exist yet, false on failure
     */
    public function updateDescription($id, $locale, $info)
    {
        $conditions = array('fk_c_locale_code' => $locale, 'fk_i_user_id' => $id);
        $exist      = $this->existDescription($conditions);

        if (!$exist) {
            $inserted = $this->insertDescription($id, $locale, $info);
            $this->dropCachedUser($id);

            return $inserted;
        }

        $array_where = array(
            'fk_c_locale_code' => $locale,
            'fk_i_user_id'     => $id
        );

        try {
            $result = Db::table(DB_TABLE_PREFIX . 't_user_description')
                ->where('fk_c_locale_code', $locale)
                ->where('fk_i_user_id', $id)
                ->update(array('s_info' => $info));
        } catch (\mindstellar\database\DbException $e) {
            return false;
        }
        $this->dropCachedUser($id);

        return $result;
    }

    /**
     * Drop the cached user row (it holds the description).
     *
     * @param int|string $id
     *
     * @return void
     */
    private function dropCachedUser($id): void
    {
        if (function_exists('osc_invalidate_user_cache')) {
            osc_invalidate_user_cache($id);
        }
    }

    /**
     * Check if a description exists
     *
     * @param array<string,mixed> $conditions
     *
     * @return bool False when nothing matches or the query failed
     */
    private function existDescription($conditions)
    {
        $query = Db::table(DB_TABLE_PREFIX . 't_user_description');
        foreach ($conditions as $column => $value) {
            $query = $query->where($column, $value);
        }

        try {
            return $query->count() > 0;
        } catch (\mindstellar\database\DbException $e) {
            return false;
        }
    }

    /**
     * Insert users' description
     *
     * @param int    $id
     * @param string $locale
     * @param string $info
     *
     * @return bool
     */
    private function insertDescription($id, $locale, $info)
    {
        try {
            Db::table(DB_TABLE_PREFIX . 't_user_description')->insert(array(
                'fk_i_user_id'     => $id,
                'fk_c_locale_code' => $locale,
                's_info'           => $info
            ));
        } catch (\mindstellar\database\DbException $e) {
            return false;
        }

        return true;
    }

    /**
     * Return list of users
     *
     * @param int    $start
     * @param int    $end
     * @param string $order_column
     * @param string                   $order_direction
     * @param array<string,mixed>|null $conditions Column => value equality filters
     *
     * @return array{rows:int|string,total_results:int|string,users:array<int,array<string,string|null>>}
     *         The two counts stay int 0 on failure and are strings otherwise
     * @since  2.4
     */
    /** The comparisons a structured search condition may ask for. */
    private const SEARCH_OPERATORS = array('=', '!=', '<>', '<', '<=', '>', '>=', 'LIKE', 'NOT LIKE');

    public function search(
        $start = 0,
        $end = 10,
        $order_column = 'pk_i_id',
        $order_direction = 'DESC',
        $conditions = null
    ) {
        return $this->_search($conditions, $start, $end, $order_column, $order_direction);
    }

    /**
     * Paginated user list, optionally filtered by exact column matches.
     *
     * @param array<string,mixed>|null $fields Column => value equality filters
     * @param int                      $start  offset
     * @param int                      $end    row count
     * @param string                   $order_column
     * @param string                   $order_direction
     *
     * @return array{rows:int|string,total_results:int|string,users:array<int,array<string,string|null>>}
     *         The two counts stay int 0 on failure and are strings otherwise
     */
    private function _search($fields, $start = 0, $end = 10, $order_column = 'pk_i_id', $order_direction = 'DESC')
    {
        // SET data, so we always return a valid object
        $users                  = array();
        $users['rows']          = 0;
        $users['total_results'] = 0;
        $users['users']         = array();

        // $order_column is allowlisted; $order_direction reproduces the legacy
        // ASC/DESC/RAND() handling. The where values are bound. LIMIT $start,$end
        // is offset $start, count $end (the emitted comma form).
        if (!preg_match('/^[A-Za-z0-9_.]+$/', (string)$order_column)) {
            $order_column = 'pk_i_id';
        }
        $direction = (string)$order_direction;
        if (strtolower($direction) === 'random') {
            $orderSql = $order_column . ' RAND()';
        } elseif (trim($direction) !== '' && trim($direction) !== '0') {
            $orderSql = $order_column
                . (in_array(strtoupper(trim($direction)), array('ASC', 'DESC'), true) ? ' ' . $direction : ' ASC');
        } else {
            $orderSql = $order_column . $direction;
        }
        $orderSql .= $this->idTieBreak($order_column, $direction);

        $params = array();
        $where  = '';
        if (is_array($fields) && count($fields) > 0) {
            $clauses = array();
            foreach ($fields as $k => $v) {
                // Role filters: users holding one role, or holding none of a list of roles.
                if ($k === 'role' && is_string($v)) {
                    [$sql, $values] = \mindstellar\user\role\UserRoleStore::heldClause($v);
                    $clauses[]      = $sql;
                    array_push($params, ...$values);
                    continue;
                }
                if ($k === 'role_none' && is_array($v)) {
                    $none = \mindstellar\user\role\UserRoleStore::noneClause(array_values(array_filter($v, 'is_string')));
                    if ($none !== null) {
                        $clauses[] = $none[0];
                        array_push($params, ...$none[1]);
                    }
                    continue;
                }
                // A structured condition: one bound value tested against one or more
                // columns. Anything beyond equality has to arrive this way -- the admin
                // search used to pass whole SQL fragments as the array key, which the
                // column allowlist below then dropped without a word, so every search
                // quietly returned the unfiltered list.
                if (is_array($v) && isset($v['columns'])) {
                    $columns = array();
                    foreach ((array)$v['columns'] as $column) {
                        if (preg_match('/^[A-Za-z0-9_.]+$/', (string)$column)) {
                            $columns[] = (string)$column;
                        }
                    }
                    if ($columns === array()) {
                        continue;
                    }
                    $operator = strtoupper(trim((string)($v['op'] ?? '=')));
                    if (!in_array($operator, self::SEARCH_OPERATORS, true)) {
                        $operator = '=';
                    }
                    $parts = array();
                    foreach ($columns as $column) {
                        $parts[]  = $column . ' ' . $operator . ' ?';
                        $params[] = $v['value'] ?? null;
                    }
                    $clauses[] = count($parts) > 1 ? '(' . implode(' OR ', $parts) . ')' : $parts[0];
                    continue;
                }
                // Each key is a fixed column name supplied by the wrapper methods,
                // validated against the same allowlist as the sort column; each
                // value is bound.
                if (!preg_match('/^[A-Za-z0-9_.]+$/', (string)$k)) {
                    continue;
                }
                $clauses[] = $k . ' = ?';
                $params[]  = $v;
            }
            if (count($clauses) > 0) {
                $where = implode(' AND ', $clauses);
            }
        }
        $sql = 'SELECT * FROM ' . $this->getTableName() . ($where !== '' ? ' WHERE ' . $where : '')
            . ' ORDER BY ' . $orderSql
            . ' LIMIT ' . (int)$start . ', ' . (int)$end;

        try {
            $users['users'] = Db::stringifyRows(Db::select($sql, $params));
        } catch (\mindstellar\database\DbException $e) {
            return $users;
        }

        $counts = $this->pagedCounts($where, $params);
        if ($counts === null) {
            return $users;
        }
        [$users['total_results'], $users['rows']] = $counts;

        return $users;
    }

    /**
     * Return list of users
     *
     * @param int    $start
     * @param int    $end
     * @param string $order_column
     * @param string $order_direction
     * @param string $name
     *
     * @return array{rows:int|string,total_results:int|string,users:array<int,array<string,string|null>>}
     *         The two counts stay int 0 on failure and are strings otherwise
     * @since  2.4
     */
    public function searchByName(
        $start = 0,
        $end = 10,
        $order_column = 'pk_i_id',
        $order_direction = 'DESC',
        $name = ''
    ) {
        return $this->_search(array('s_name' => $name), $start, $end, $order_column, $order_direction);
    }

    /**
     * Return list of users by email
     *
     * @param int    $start
     * @param int    $end
     * @param string $order_column
     * @param string $order_direction
     * @param string $email
     *
     * @return array{rows:int|string,total_results:int|string,users:array<int,array<string,string|null>>}
     *         The two counts stay int 0 on failure and are strings otherwise
     * @since  2.4
     */
    public function searchByEmail(
        $start = 0,
        $end = 10,
        $order_column = 'pk_i_id',
        $order_direction = 'DESC',
        $email = ''
    ) {
        return $this->_search(array('s_email' => $email), $start, $end, $order_column, $order_direction);
    }

    /**
     * Return number of users
     *
     * @param string $condition Raw SQL fragment the caller owns
     *
     * @return int|string The count as a string, int 0 on a query failure
     * @since 2.3.6
     */
    public function countUsers($condition = 'b_enabled = 1 AND b_active = 1')
    {
        // $condition is a raw SQL fragment: this is a public API and every caller
        // passes a fixed literal such as 'b_enabled = 1 AND b_active = 1'. It is
        // trusted SQL the caller owns, so it goes through whereRaw unchanged --
        // parameterizing an arbitrary fragment is not possible without breaking
        // the contract. The count is cast back to a string, as the row value was.
        try {
            return (string)Db::table(DB_TABLE_PREFIX . 't_user')
                ->whereRaw($condition)
                ->count();
        } catch (\mindstellar\database\DbException $e) {
            return 0;
        }
    }

    /**
     * Insert last access data
     *
     * @param int      $userId
     * @param string   $date
     * @param string   $ip
     * @param int|null $time Only write when the last access is at least this many seconds old
     *
     * @return int|false Rows changed, or false when the write was skipped or failed
     */
    public function lastAccess($userId, $date, $ip, $time = null)
    {
        if ($time != null) {
            try {
                return \mindstellar\user\UserStore::touchAccess((int) $userId, (string) $date, (string) $ip, (int) $time) ? 1 : false;
            } catch (\mindstellar\database\DbException $e) {
                return false;
            }
        }

        return $this->update(array('dt_access_date' => $date, 's_access_ip' => $ip), array('pk_i_id' => $userId));
    }

    /**
     * Increase number of items, given a user id
     *
     * @param int $id    user id
     * @param int $items number of items to add (default 1)
     *
     * @return int|false number of affected rows, false on a non-numeric id or a failure
     */
    public function increaseNumItems($id, $items = 1)
    {
        if (!is_numeric($id)) {
            return false;
        }

        // Self-referential SET; the amount and id were %d-formatted, so they are
        // int-cast before binding to reproduce that truncation. Returns the
        // affected-row count, as the legacy write did.
        try {
            return Db::execute(
                'UPDATE ' . $this->getTableName() . ' SET i_items = i_items + ? WHERE pk_i_id = ?',
                array((int)$items, (int)$id)
            );
        } catch (\mindstellar\database\DbException $e) {
            return false;
        }
    }

    /**
     * Decrease number of items, given a user id
     *
     * @param int $id user id
     *
     * @return int|false number of affected rows, false on a non-numeric id or a failure
     */
    public function decreaseNumItems($id)
    {
        if (!is_numeric($id)) {
            return false;
        }

        try {
            return Db::execute(
                'UPDATE ' . $this->getTableName()
                . ' SET i_items = IF(i_items > 0, i_items - 1, i_items) WHERE pk_i_id = ?',
                array((int)$id)
            );
        } catch (\mindstellar\database\DbException $e) {
            return false;
        }
    }
}

/* file end: ./oc-includes/osclass/model/User.php */
