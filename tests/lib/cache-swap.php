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
 * Put another object in place of a class's shared one, such as the site's object cache, and
 * build a cache on a real Redis or Valkey.
 */

/**
 * Make $object what $class::getInstance() returns; null makes the next call build a new one.
 * It must extend the class, so PHP refuses a method with other parameters than the real one.
 *
 * @param class-string $class the class that has the shared object, not one that extends it
 *
 * @return object|null the object it replaced, to hand back when done
 */
function test_instance(string $class, ?object $object): ?object
{
    $shared = new ReflectionProperty($class, 'instance');
    $before = $shared->getValue();
    $shared->setValue(null, $object);

    return $before;
}

/**
 * Make $cache the site's object cache.
 *
 * @return object|null the cache it replaced, to hand back when done
 */
function test_cache_swap(?object $cache): ?object
{
    return test_instance(\mindstellar\cache\CacheManager::class, $cache);
}

/**
 * An empty RedisCache on $server (host:port), OSC_TEST_REDIS by default.
 *
 * @return \mindstellar\cache\RedisCache|null null when no server is named
 */
function test_redis_cache(?string $server = null): ?\mindstellar\cache\RedisCache
{
    $server = $server ?? (string) getenv('OSC_TEST_REDIS');
    if ($server === '') {
        return null;
    }
    [$host, $port]            = explode(':', $server) + [1 => '6379'];
    $before                   = $GLOBALS['_cache_config'] ?? null;
    $GLOBALS['_cache_config'] = [['default_host' => $host, 'default_port' => (int) $port]];
    $cache                    = new \mindstellar\cache\RedisCache();
    $GLOBALS['_cache_config'] = $before;
    $cache->flush();

    return $cache;
}
