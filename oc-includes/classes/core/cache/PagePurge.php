<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace mindstellar\cache;

use mindstellar\http\CurlHttpClient;
use mindstellar\http\HttpClient;

/**
 * Clears a local nginx page cache with one PURGE request, as the Docker image's
 * `fastcgi_cache_purge PURGE purge_all` line expects. Failures are logged, never thrown.
 */
final class PagePurge
{
    private ?HttpClient $http;

    public function __construct(?HttpClient $http = null)
    {
        $this->http = $http;
    }

    /**
     * Send PURGE to $url with the site's host.
     *
     * 200 means cleared; 404 and 412 mean nothing was cached. Anything else is logged.
     *
     * @param string $url  e.g. http://127.0.0.1/index.php
     * @param string $host the site's host name; empty keeps the URL's own
     *
     * @return bool whether the cache is now empty
     */
    public function purge(string $url, string $host): bool
    {
        // Never through a proxy: the purge address is on this machine.
        $options = array('timeout' => 2, 'allow_http' => true, 'no_proxy' => true, 'max_bytes' => 65536);
        $headers = $host !== '' ? array('Host' => $host) : array();
        try {
            $status = ($this->http ??= new CurlHttpClient())->send('PURGE', $url, $headers, null, $options)['status'];
        } catch (\Throwable $e) {
            error_log('Page cache purge to ' . $url . ' failed: ' . $e->getMessage());

            return false;
        }
        if ($status === 200 || $status === 404 || $status === 412) {
            return true;
        }
        error_log('Page cache purge to ' . $url . ' answered HTTP ' . $status);

        return false;
    }
}
