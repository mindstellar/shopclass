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
 * An object cache that prints "[cron-checked]" whenever auto-cron reads its throttle slot, so a
 * test of a page or an API answer can see where in the output the check happens. It never finds
 * a value that was not set, so the first check finds the slot free.
 */

require_once __DIR__ . '/cache-swap.php';

/**
 * Install the cache for this request.
 */
function test_throttle_cache(): void
{
    test_cache_swap(new class () implements \mindstellar\cache\CacheDriver {
        /** @var array<string,mixed> */
        private array $held = [];

        public static function is_supported()
        {
            return true;
        }

        public function add($key, $data, $expire = 0)
        {
            return true;
        }

        public function set($key, $data, $expire = 0)
        {
            $this->held[$key] = $data;

            return true;
        }

        public function get($key, &$found = null)
        {
            $found = isset($this->held[$key]);
            if (!$found && $key === 'osclass_autocron_jobs') {
                echo '[cron-checked]';
            }

            return $this->held[$key] ?? false;
        }

        public function delete($key)
        {
            return true;
        }

        public function flush()
        {
            return true;
        }

        public function stats()
        {
            return '';
        }

        public function _get_cache()
        {
            return [];
        }

        public function __destruct()
        {
        }
    });
}
