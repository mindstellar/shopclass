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
 * The market catalogue cache lives in the `market` key-value group, not in t_preference,
 * which every request loads. Migration 0065 moves an old cache over and can be re-run.
 *
 * Usage:  php tests/models/core/market-cache.php        (standalone, own scratch database)
 *         php tests/run-models.php market-cache    (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\database\Connection;

$admin = scratchdb_session('osc_models_market_cache');
$prefs = DB_TABLE_PREFIX . 't_preference';
$kv    = DB_TABLE_PREFIX . 't_key_value';
$conn  = Connection::getInstance();
$count = static fn (string $sql): int => (int) $admin->query($sql)->fetch_row()[0];
$migrate = static function () use ($conn): void {
    (require ABS_PATH . 'oc-includes/osclass/installer/migrations/0065_market_cache_to_key_value.php')->up($conn);
};

harness_section('migration 0065');
$admin->query("DELETE FROM $prefs WHERE s_name LIKE 'market\\_%'");
$admin->query("INSERT INTO $prefs VALUES ('osclass', 'market_plugins_index_json', '{\"a\":1}', 'STRING'), ('osclass', 'market_themes_etag', 'W/\"x\"', 'STRING'), ('osclass', 'market_place', 'keep', 'STRING')");
$migrate();
pin('the cache rows leave preferences', 0, $count("SELECT COUNT(*) FROM $prefs WHERE s_name IN ('market_plugins_index_json', 'market_themes_etag')"));
pin('a preference that only starts with market stays', 1, $count("SELECT COUNT(*) FROM $prefs WHERE s_name = 'market_place'"));
pin('the cache reads back from the market group', '{"a":1}', osc_kv_get('market', 'market_plugins_index_json'));
pin('and so does a header value', 'W/"x"', osc_kv_get('market', 'market_themes_etag'));
$migrate();
pin('a second run changes nothing', 2, $count("SELECT COUNT(*) FROM $kv WHERE s_group = 'market'"));

harness_section('Catalog');
// A local server holds the catalog files, so a forced check writes everything it keeps.
$web = test_temp_dir('market-cache');
file_put_contents($web . 'updates.json', '{}');
file_put_contents($web . 'index.json', '{}');
$sock = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr((string) stream_socket_get_name($sock, false), strrpos((string) stream_socket_get_name($sock, false), ':') + 1);
fclose($sock);
$server = proc_open(array(PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $web), array(0 => array('file', '/dev/null', 'r'), 1 => array('file', '/dev/null', 'a'), 2 => array('file', '/dev/null', 'a')), $pipes);
for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1); $i++) {
    usleep(30000);
}
$base = static fn (): string => 'http://127.0.0.1:' . $port . '/';
osc_add_filter('market_catalog_primary_base', $base);
osc_add_filter('market_catalog_mirror_base', $base);

$admin->query("DELETE FROM $kv WHERE s_group = 'market'");
$admin->query("INSERT INTO $prefs VALUES ('osclass', 'market_plugins_updates_json', '{\"from\":\"preferences\"}', 'STRING')");
osc_kv_set('market', 'market_plugins_updates_json', '{"from":"key-value"}');
osc_kv_set('market', 'market_plugins_updates_checked_at', (string) time());
scratchdb_forget_cache();
osc_reset_preferences();
$rows   = static fn (): array => $admin->query("SELECT s_section, s_name, s_value FROM $prefs ORDER BY s_section, s_name")->fetch_all();
$before = $rows();
$read   = \mindstellar\market\Catalog::forPlugins()->updates();
\mindstellar\market\Catalog::forPlugins()->updates(true);
\mindstellar\market\Catalog::forThemes()->index(true);
proc_terminate($server);
proc_close($server);
osc_remove_filter('market_catalog_primary_base', $base);
osc_remove_filter('market_catalog_mirror_base', $base);
pin('Catalog no longer reads or writes preferences', array(array('from' => 'key-value'), $before, 'primary', 'primary'), array(
    $read, $rows(), osc_kv_get('market', 'market_plugins_updates_source'), osc_kv_get('market', 'market_themes_index_source'),
));

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
