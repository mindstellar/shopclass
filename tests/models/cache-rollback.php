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
 * A shared cache never keeps rows read inside a transaction that is then rolled back, at the
 * outermost level or a savepoint, and a commit still shows the new rows. Runs over a cache kept
 * in memory across reads, and over Redis or Valkey when OSC_TEST_REDIS names one.
 *
 * Usage:  php tests/models/cache-rollback.php       (standalone, own scratch database)
 *         php tests/run-models.php cache-rollback   (as part of the suite)
 */

require_once __DIR__ . '/../lib/scratchdb.php';
require_once __DIR__ . '/../lib/harness.php';
require_once __DIR__ . '/../lib/cache-swap.php';

use mindstellar\cache\CacheGroup;
use mindstellar\database\Db;

$admin = scratchdb_session('osc_models_cache_rollback');

/** A cache that outlives the request, as memcached or APCu would. */
$kept = new class () implements \mindstellar\cache\CacheDriver {
    /** @var array<string,mixed> */
    private array $data = [];

    public static function is_supported()
    {
        return true;
    }
    public function add($key, $data, $expire = 0)
    {
        return !array_key_exists($key, $this->data) && $this->set($key, $data, $expire);
    }
    public function set($key, $data, $expire = 0)
    {
        $this->data[$key] = $data;

        return true;
    }
    public function get($key, &$found = null)
    {
        $found = array_key_exists($key, $this->data);

        return $found ? $this->data[$key] : false;
    }
    public function delete($key)
    {
        unset($this->data[$key]);

        return true;
    }
    public function flush()
    {
        $this->data = [];

        return true;
    }
    public function stats()
    {
    }
    public function _get_cache()
    {
        return 'kept';
    }
    public function __destruct()
    {
    }
};

$caches = ['a kept cache' => $kept];
if ($redis = test_redis_cache()) {
    $caches['Redis'] = $redis;
}

$groups = FieldGroup::getInstance();
$name   = static fn (int $id): ?string => $groups->findByPrimaryKey($id)['s_name'] ?? null;

foreach ($caches as $label => $cache) {
    $before = test_cache_swap($cache);
    CacheGroup::forgetGenerations();

    harness_section("$label: a rolled-back write is not cached");
    $id = (int) $groups->insertGroup('Before', 'rb_' . md5($label));
    pin('the group reads as saved', 'Before', $name($id));

    Db::beginTransaction();
    $groups->update(['s_name' => 'Rolled back'], ['pk_i_id' => $id]);
    $newId = (int) $groups->insertGroup('Never saved', 'rb_new_' . md5($label));
    pin('inside the transaction the change shows', 'Rolled back', $name($id));
    check('and so does the new group', $name($newId) === 'Never saved');
    Db::rollBack();
    pin('after the rollback the group reads as before', 'Before', $name($id));
    pin('and the new group is gone', null, $name($newId));

    harness_section("$label: a savepoint rollback");
    Db::beginTransaction();
    Db::beginTransaction();
    $groups->update(['s_name' => 'Inner'], ['pk_i_id' => $id]);
    pin('inside the savepoint the change shows', 'Inner', $name($id));
    Db::rollBack();
    pin('after the savepoint rollback the group reads as before', 'Before', $name($id));
    Db::commit();
    pin('and still after the outer commit', 'Before', $name($id));

    harness_section("$label: a commit");
    Db::beginTransaction();
    $groups->update(['s_name' => 'Committed'], ['pk_i_id' => $id]);
    pin('inside the transaction the change shows', 'Committed', $name($id));
    Db::commit();
    pin('after the commit the new name stays', 'Committed', $name($id));

    $groups->deleteByPrimaryKey($id);
    test_cache_swap($before);
    CacheGroup::forgetGenerations();
}

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
