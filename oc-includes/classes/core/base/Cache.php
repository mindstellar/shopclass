<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace mindstellar\base;

/**
 * What every object-cache driver shares: the in-request copy of each value, hit and miss
 * counts, a key prefix per site and the default time a value lives. A driver adds the calls
 * to its own store. A driver from a plugin may still implement CacheDriver directly.
 */
abstract class Cache implements \mindstellar\cache\CacheDriver
{
    /**
     * Values already read or written in this request, by caller key.
     *
     * @var array<int|string,mixed>
     */
    public $cache = array();

    /** @var int */
    public $cache_hits = 0;

    /** @var int */
    public $cache_misses = 0;

    /**
     * Put before every key in a shared store, so several sites can use one server.
     * It holds the release too, so an upgrade never reads what the old code cached.
     *
     * @var string
     */
    public $site_prefix;

    /** This site's part of the prefix, for every release: a flush clears from here. */
    public $site_root;

    /** A key that starts with this is one per database, not per address, e.g. a group's generation. */
    public const SHARED = 'shared:';

    /**
     * Prefix of SHARED keys: the database, since the web and the command line may see different addresses.
     *
     * @var string
     */
    protected $shared_prefix;

    /** @var int Seconds a value lives when the caller gives none. */
    public $default_expiration = 60;

    /** Longest key prefix a site may set, so keys stay well inside memcached's 250 bytes. */
    public const PREFIX_MAX = 64;

    public function __construct()
    {
        $own               = (string) self::keyPrefix();
        $site              = 'osc_' . substr(md5(defined('WEB_PATH') ? WEB_PATH : __DIR__), 0, 12) . '_';
        $this->site_root   = $own . $site;
        $this->site_prefix = $this->site_root . substr(md5(defined('OSCLASS_VERSION') ? OSCLASS_VERSION : ''), 0, 6) . '_';
        $database = defined('DB_NAME') ? (defined('DB_HOST') ? DB_HOST : '') . '|' . DB_NAME . '|' . (defined('DB_TABLE_PREFIX') ? DB_TABLE_PREFIX : '') : $site;
        $this->shared_prefix = $own . 'osc_' . substr(md5($database), 0, 12) . '_db_';
    }

    /**
     * The site's own prefix for every key: OSC_CACHE_PREFIX, else 'prefix' in the first $_cache_config entry.
     * Empty when neither is set; null when the value set is not a valid prefix.
     */
    public static function keyPrefix(): ?string
    {
        if (defined('OSC_CACHE_PREFIX')) {
            $prefix = OSC_CACHE_PREFIX;
        } else {
            $config = $GLOBALS['_cache_config'][0] ?? null;
            $prefix = is_array($config) ? ($config['prefix'] ?? '') : '';
        }
        if ($prefix === '') {
            return '';
        }

        return is_string($prefix) && self::validPrefix($prefix) ? $prefix : null;
    }

    /**
     * Whether $prefix may start every key: printable ASCII, no spaces, at most PREFIX_MAX bytes.
     * Glob characters are refused too, since a flush matches keys by pattern.
     */
    public static function validPrefix(string $prefix): bool
    {
        return preg_match('/^[\x21-\x7E]{1,' . self::PREFIX_MAX . '}$/', $prefix) === 1
            && strpbrk($prefix, '*?[]\\') === false;
    }

    /**
     * The value this request already holds for $key, counted as a hit; false when it holds none.
     *
     * @param int|string $key
     * @param bool|null  $found set to whether this request held the key
     *
     * @return mixed
     */
    protected function local($key, &$found)
    {
        $found = isset($this->cache[$key]);
        if (!$found) {
            return false;
        }
        ++$this->cache_hits;

        return self::copy($this->cache[$key]);
    }

    /**
     * The cached value for $key: this request's copy first, then the store.
     *
     * @param int|string $key
     * @param bool|null  $found set to whether the key was found
     *
     * @return mixed The value, or false on a miss.
     */
    public function get($key, &$found = null)
    {
        $value = $this->local($key, $found);
        if ($found) {
            return $value;
        }
        $value = $this->fetch($this->_key($key), $found);
        if (!$found) {
            ++$this->cache_misses;

            return false;
        }
        $this->cache[$key] = self::copy($value);
        ++$this->cache_hits;

        return $value;
    }

    /**
     * Read one key from the store.
     *
     * @param string    $storeKey the key with the site prefix
     * @param bool|null $found    set to whether the store held it
     *
     * @return mixed
     */
    abstract protected function fetch(string $storeKey, &$found);

    /**
     * A copy a caller may change without changing the cached value: objects are cloned.
     *
     * @param mixed $value
     *
     * @return mixed
     */
    protected static function copy($value)
    {
        return is_object($value) ? clone $value : $value;
    }

    /**
     * The key in the shared store.
     *
     * @param int|string $key
     *
     * @return string
     */
    protected function _key($key)
    {
        return (str_starts_with((string) $key, self::SHARED) ? $this->shared_prefix : $this->site_prefix) . $key;
    }

    /**
     * Seconds a value lives: $expire, or the default when none is given.
     *
     * @param int|string $expire
     *
     * @return int
     */
    protected function ttl($expire)
    {
        return (int) $expire > 0 ? (int) $expire : (int) $this->default_expiration;
    }

    /**
     * The name the debug panel shows.
     *
     * @return string
     */
    abstract protected function statsTitle(): string;

    /**
     * Echoes this request's hits and misses as a debug panel.
     *
     * @return void
     */
    public function stats()
    {
        echo "<div style='position:absolute;width:200px;top:0px;'><div style='float:right;margin-right:30px;"
            . "margin-top:15px;border: 1px red solid;border-radius: 17px;padding: 1em;'><h2>"
            . $this->statsTitle() . '</h2>';
        echo '<p>';
        echo "<strong>Cache Hits:</strong> {$this->cache_hits}<br />";
        echo "<strong>Cache Misses:</strong> {$this->cache_misses}<br />";
        echo '</p>';
        echo '</div></div>';
    }

    /**
     * Nothing to release: connections close with the request.
     *
     * @return void
     */
    public function __destruct()
    {
    }
}
