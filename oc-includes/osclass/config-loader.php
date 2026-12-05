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
 * Resolve Shopclass configuration.
 *
 * config.php in the web root is OPTIONAL. When it exists it is loaded and its
 * values win. When it is absent, the database configuration is read from
 * environment variables instead, so Shopclass can run entirely from the
 * environment (containers, platform config, 12-factor deploys). Because
 * config.php itself may use `getenv('X') ?: 'default'`, an environment variable
 * can also override a value baked into config.php.
 *
 * Crucially, when NOTHING is configured (no config.php and no DB_NAME in the
 * environment) this defines no database constants at all — leaving the
 * installer free to define them from its form. It never invents placeholder
 * defaults.
 *
 * Recognised variables: DB_HOST (accepts "host:port"), DB_PORT, DB_NAME,
 * DB_USER, DB_PASSWORD, DB_TABLE_PREFIX, OSC_DB_STRICT_MODE, OSC_DEBUG, OSC_DEBUG_LOG, optionally
 * REL_WEB_URL / WEB_PATH (or OSC_CLI_URL, the address for the command line
 * only), and the object cache — OSC_CACHE (driver name) plus
 * OSC_CACHE_HOST / OSC_CACHE_PORT for the memcached or redis server, and
 * OSC_CACHE_PASSWORD / OSC_CACHE_USERNAME / OSC_CACHE_DB for redis, and
 * OSC_ADMIN_IP_ALLOW, the addresses the admin panel answers, and OSC_TRUSTED_PROXIES, the
 * proxies whose forwarding headers carry the visitor IP.
 *
 * Safe to include more than once.
 */

if (!defined('ABS_PATH')) {
    exit('Direct access is not allowed.');
}

// config.php location and opt-out, both driven by the environment:
//   OSC_IGNORE_CONFIG_FILE=1   ignore any config.php and use the environment
//                              only (handy in containers, where a config.php
//                              from a bind mount would otherwise be read).
//   OSC_CONFIG_FILE=/path      load configuration from an alternate path
//                              (e.g. outside the web root).
$oscIgnoreFile = filter_var((string)getenv('OSC_IGNORE_CONFIG_FILE'), FILTER_VALIDATE_BOOLEAN);
$oscConfigFile = getenv('OSC_CONFIG_FILE');
if ($oscConfigFile === false || $oscConfigFile === '') {
    $oscConfigFile = ABS_PATH . 'config.php';
}

$oscHasConfigFile = false;
if (!$oscIgnoreFile && is_file($oscConfigFile)) {
    require_once $oscConfigFile;
    $oscHasConfigFile = true;
}

/**
 * Read an environment variable, treating unset and empty-string as "not set".
 *
 * @param string $name
 *
 * @return string|null
 */
$oscEnv = static function ($name) {
    $value = getenv($name);

    return ($value === false || $value === '') ? null : $value;
};

// The database name is the marker of a real configuration: it comes from
// config.php if that defined it, otherwise from the environment.
$oscDbName = defined('DB_NAME') ? DB_NAME : $oscEnv('DB_NAME');

if ($oscDbName !== null && $oscDbName !== '') {
    // A real configuration exists — make sure every DB constant is defined,
    // filling any that config.php left unset from the environment.
    defined('DB_NAME')         or define('DB_NAME', $oscDbName);
    defined('DB_HOST')         or define('DB_HOST', $oscEnv('DB_HOST') ?? 'localhost');
    defined('DB_USER')         or define('DB_USER', $oscEnv('DB_USER') ?? '');
    defined('DB_PASSWORD')     or define('DB_PASSWORD', $oscEnv('DB_PASSWORD') ?? '');
    defined('DB_TABLE_PREFIX') or define('DB_TABLE_PREFIX', $oscEnv('DB_TABLE_PREFIX') ?? 'oc_');

    $oscDbPort = $oscEnv('DB_PORT');
    if (!defined('DB_PORT') && $oscDbPort !== null) {
        define('DB_PORT', $oscDbPort);
    }
}

// Site URLs may also be supplied by the environment (independent of the DB).
if (!defined('REL_WEB_URL') && $oscEnv('REL_WEB_URL') !== null) {
    define('REL_WEB_URL', $oscEnv('REL_WEB_URL'));
}
if (!defined('WEB_PATH') && $oscEnv('WEB_PATH') !== null) {
    define('WEB_PATH', $oscEnv('WEB_PATH'));
}

// Demo mode (optional). Lets a container enable the read-only public-demo lockdown
// without a config.php, which OSC_IGNORE_CONFIG_FILE would otherwise skip. A value
// in config.php still wins; anything falsy or unset leaves DEMO undefined.
if (!defined('DEMO') && filter_var((string)getenv('OSC_DEMO'), FILTER_VALIDATE_BOOLEAN)) {
    define('DEMO', true);
}

// Admin panel address allow list (optional): see AdminIpAllowlist. A value in config.php still wins.
if (!defined('OSC_ADMIN_IP_ALLOW') && $oscEnv('OSC_ADMIN_IP_ALLOW') !== null) {
    define('OSC_ADMIN_IP_ALLOW', $oscEnv('OSC_ADMIN_IP_ALLOW'));
}

// Proxies whose forwarding headers carry the visitor IP (optional): see TrustedProxies. A value in config.php still wins.
if (!defined('OSC_TRUSTED_PROXIES') && $oscEnv('OSC_TRUSTED_PROXIES') !== null) {
    define('OSC_TRUSTED_PROXIES', $oscEnv('OSC_TRUSTED_PROXIES'));
}

// Strict SQL modes (optional). Lets an env-only deploy keep the server's own strict
// modes without a config.php, the same opt-in the installer writes for a new install.
// A value in config.php still wins; anything falsy or unset leaves the constant
// undefined, so an existing deploy is unaffected.
//
// Higher stakes than the OSC_DEMO/OSC_CACHE bridges below, which only change a UI
// lockdown or swap a cache backend: this one can turn a plugin's silently truncated
// write into a hard failure mid-request. In a shared base image or a PaaS where one
// environment serves several apps, set it per-app rather than globally.
if (!defined('OSC_DB_STRICT_MODE') && filter_var((string)getenv('OSC_DB_STRICT_MODE'), FILTER_VALIDATE_BOOLEAN)) {
    define('OSC_DB_STRICT_MODE', true);
}

// Debug mode and the debug log (optional). OSC_DEBUG_LOG writes notices, warnings and
// deprecations to oc-content/debug.log and keeps them off the page. It turns OSC_DEBUG on too.
foreach (array('OSC_DEBUG', 'OSC_DEBUG_LOG') as $oscDebugName) {
    if (!defined($oscDebugName) && filter_var((string)getenv($oscDebugName), FILTER_VALIDATE_BOOLEAN)) {
        define($oscDebugName, true);
    }
}
if (defined('OSC_DEBUG_LOG') && OSC_DEBUG_LOG && !defined('OSC_DEBUG')) {
    define('OSC_DEBUG', true);
}

// Persistent database connections (optional): each PHP worker keeps its connection for
// the next request. Off by default, since on shared hosting each idle worker would hold one.
if (!defined('OSC_DB_PERSISTENT') && filter_var((string)getenv('OSC_DB_PERSISTENT'), FILTER_VALIDATE_BOOLEAN)) {
    define('OSC_DB_PERSISTENT', true);
}

// Per-worker APCu copies of cached values (optional). Off by default, since on shared
// hosting other sites under the same PHP can read and write APCu.
if (!defined('OSC_CACHE_LOCAL') && filter_var((string)getenv('OSC_CACHE_LOCAL'), FILTER_VALIDATE_BOOLEAN)) {
    define('OSC_CACHE_LOCAL', true);
}

// Object-cache backend (optional). OSC_CACHE names the driver — 'apcu', 'memcached',
// 'redis' ('memcache' now means memcached) — and the memcached and redis drivers read their server from the
// $_cache_config global. Bridge both from the environment so a containerised deploy can
// enable a persistent cache without a config.php. A value set in config.php (the constant,
// or the $_cache_config global) still wins; when OSC_CACHE is unset the app keeps its
// per-request default cache, so existing installs are unaffected.
if (!defined('OSC_CACHE') && $oscEnv('OSC_CACHE') !== null) {
    define('OSC_CACHE', $oscEnv('OSC_CACHE'));
}
// Put before every cache key, for a Redis host that lets each app use only one prefix.
if (!defined('OSC_CACHE_PREFIX') && $oscEnv('OSC_CACHE_PREFIX') !== null) {
    define('OSC_CACHE_PREFIX', (string)$oscEnv('OSC_CACHE_PREFIX'));
}
if (defined('OSC_CACHE')
    && in_array(OSC_CACHE, array('memcached', 'memcache', 'redis'), true)
    && !isset($GLOBALS['_cache_config'])
    && $oscEnv('OSC_CACHE_HOST') !== null
) {
    $GLOBALS['_cache_config'] = array(
        array(
            'default_host'   => $oscEnv('OSC_CACHE_HOST'),
            'default_port'   => (int)($oscEnv('OSC_CACHE_PORT') ?? (OSC_CACHE === 'redis' ? 6379 : 11211)),
            'default_weight' => 1,
            // Redis and Valkey only.
            'password'       => (string)($oscEnv('OSC_CACHE_PASSWORD') ?? ''),
            'username'       => (string)($oscEnv('OSC_CACHE_USERNAME') ?? ''),
            'database'       => (int)($oscEnv('OSC_CACHE_DB') ?? 0),
        ),
    );
}

// OSC_CLI_URL as a validated [WEB_PATH, REL_WEB_URL] pair, or null when unset or malformed.
$oscCliAddress = static function () use ($oscEnv) {
    if ($oscEnv('OSC_CLI_URL') === null) {
        return null;
    }
    $url = parse_url((string)$oscEnv('OSC_CLI_URL'));
    if (is_array($url) && isset($url['scheme'], $url['host'])
        && in_array(strtolower($url['scheme']), array('http', 'https'), true)
        && preg_match('/^[A-Za-z0-9.\-]+$/', $url['host'])
        && preg_match('#^[A-Za-z0-9._~/\-]*$#', $url['path'] ?? '')
        && strpos($url['path'] ?? '', '..') === false
    ) {
        $path = '/' . trim((string)($url['path'] ?? ''), '/') . '/';
        $path = $path === '//' ? '/' : $path;

        return array(
            strtolower($url['scheme']) . '://' . $url['host'] . (isset($url['port']) ? ':' . $url['port'] : '') . $path,
            $path,
        );
    }

    return null;
};

// Last-resort fallback for env-only deploys (no config.php): when the site URLs
// were supplied by neither config.php nor the environment, derive them from the
// current HTTP request so the app can still boot instead of fataling on an
// undefined WEB_PATH. Setting WEB_PATH explicitly is still recommended for
// production — the host used here comes from the request Host header, which a
// client can spoof.
if (!$oscHasConfigFile && defined('DB_NAME')
    && (!defined('WEB_PATH') || !defined('REL_WEB_URL'))
    && PHP_SAPI !== 'cli'
) {
    $oscHost = isset($_SERVER['HTTP_HOST']) ? (string)$_SERVER['HTTP_HOST'] : '';
    // Only trust a syntactically valid host[:port]; a missing or malformed Host
    // header (CLI, some proxies) yields no definition rather than a broken URL.
    if ($oscHost !== '' && preg_match('/^[A-Za-z0-9.\-]+(:\d+)?$/', $oscHost)) {
        $oscScheme = ((isset($_SERVER['HTTPS']) && ($_SERVER['HTTPS'] === 'on' || $_SERVER['HTTPS'] == 1))
            || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https'))
            ? 'https' : 'http';

        // Base URL path to the app root: strip the running script's path
        // (relative to ABS_PATH) off the end of its request URL. Handles
        // subdirectory installs and any entry point (root index.php, oc-admin/…).
        $oscBasePath   = '/';
        $oscScriptName = isset($_SERVER['SCRIPT_NAME']) ? (string)$_SERVER['SCRIPT_NAME'] : '';
        $oscScriptFile = isset($_SERVER['SCRIPT_FILENAME'])
            ? str_replace('\\', '/', (string)$_SERVER['SCRIPT_FILENAME']) : '';
        $oscAppRoot    = rtrim(str_replace('\\', '/', ABS_PATH), '/');
        if ($oscScriptName !== '' && $oscScriptFile !== '' && $oscAppRoot !== ''
            && strpos($oscScriptFile, $oscAppRoot) === 0
        ) {
            $oscRelScript = ltrim(substr($oscScriptFile, strlen($oscAppRoot)), '/');
            if ($oscRelScript !== '' && str_ends_with($oscScriptName, $oscRelScript)) {
                $oscBasePath = substr($oscScriptName, 0, -strlen($oscRelScript));
            } else {
                $oscBasePath = rtrim(dirname($oscScriptName), '/\\') . '/';
            }
            unset($oscRelScript);
        } elseif ($oscScriptName !== '') {
            $oscBasePath = rtrim(dirname($oscScriptName), '/\\') . '/';
        }
        $oscBasePath = '/' . ltrim($oscBasePath, '/');
        if (substr($oscBasePath, -1) !== '/') {
            $oscBasePath .= '/';
        }

        defined('REL_WEB_URL') or define('REL_WEB_URL', $oscBasePath);
        if (!defined('WEB_PATH')) {
            define('WEB_PATH', $oscScheme . '://' . $oscHost . $oscBasePath);
            // Code that must not trust the Host header, such as backups in a bucket, checks this.
            define('OSC_WEB_PATH_FROM_REQUEST', true);
            // E-mail links use this address instead, since the Host header is the visitor's.
            if (($oscTrusted = $oscCliAddress()) !== null) {
                define('OSC_TRUSTED_WEB_PATH', $oscTrusted[0]);
            }
            unset($oscTrusted);
        }

        unset($oscScheme, $oscBasePath, $oscScriptName, $oscScriptFile, $oscAppRoot);
    }
    unset($oscHost);
}

// A command line has no request to take the address from. OSC_CLI_URL gives it
// one without fixing the address for web requests, which WEB_PATH would do.
if (PHP_SAPI === 'cli' && !defined('WEB_PATH') && ($oscCli = $oscCliAddress()) !== null) {
    defined('REL_WEB_URL') or define('REL_WEB_URL', $oscCli[1]);
    defined('WEB_PATH') or define('WEB_PATH', $oscCli[0]);
    defined('OSC_WEB_PATH_FROM_CLI_URL') or define('OSC_WEB_PATH_FROM_CLI_URL', true);
    unset($oscCli);
}

// WEB_PATH alone is enough: its path is the site's base path.
if (defined('WEB_PATH') && !defined('REL_WEB_URL')) {
    define('REL_WEB_URL', '/' . ltrim(rtrim((string)parse_url(WEB_PATH, PHP_URL_PATH), '/') . '/', '/'));
}

// True when the database configuration came from the environment (no config.php
// file). The installer reads this to know it must NOT write a config.php.
defined('OSC_CONFIG_FROM_ENV') or define('OSC_CONFIG_FROM_ENV', !$oscHasConfigFile && defined('DB_NAME'));

unset($oscHasConfigFile, $oscEnv, $oscDbName, $oscDbPort, $oscIgnoreFile, $oscConfigFile);

if (!function_exists('osc_is_configured')) {
    /**
     * Whether Shopclass has a database to connect to — from config.php or from
     * the environment. False means the app has not been set up yet.
     *
     * @return bool
     */
    function osc_is_configured(): bool
    {
        return defined('DB_NAME') && DB_NAME !== '';
    }
}

/* file end: ./oc-includes/osclass/config-loader.php */
