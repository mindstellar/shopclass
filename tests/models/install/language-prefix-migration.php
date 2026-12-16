<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * The 0109 migration gives enabled languages their URL prefixes and leaves stored ones alone.
 *
 * Usage: php tests/run-models.php language-prefix-migration
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\database\Connection;

$admin = scratchdb_session('osc_models_language_prefix_migration');
$p     = DB_TABLE_PREFIX;
$admin->query("DELETE FROM {$p}t_locale");
foreach (['en_US', 'en_GB', 'es_ES'] as $code) {
    $admin->query("INSERT INTO {$p}t_locale (pk_c_code, s_name, s_short_name, s_description, s_version, s_author_name, s_author_url, s_currency_format, s_dec_point, s_thousands_sep, i_num_dec, s_date_format, s_stop_words, b_enabled, b_enabled_bo)"
        . " VALUES ('$code', '$code', '$code', '', '1', '', '', '{NUMBER} {CURRENCY}', '.', ',', 2, 'Y-m-d', '', 1, 1)");
}
osc_set_preference('language', 'en_US');
osc_set_preference('language_prefixes', '');

$migration = require ABS_PATH . 'oc-includes/osclass/installer/migrations/0109_language_prefixes.php';
$read      = static fn (): array => json_decode((string) $admin->query("SELECT s_value FROM {$p}t_preference WHERE s_section = 'osclass' AND s_name = 'language_prefixes'")->fetch_row()[0], true);

$migration->up(Connection::getInstance());
$map = $read();
pin('en_GB shares a base with the default, so it takes the region form', 'en-gb', $map['en_GB']['p'] ?? null);
pin('es_ES is the only Spanish, so it takes the bare code', 'es', $map['es_ES']['p'] ?? null);
check('the default language has no entry', !isset($map['en_US']));

$migration->up(Connection::getInstance());
pin('a second run changes nothing', $map, $read());

$admin->query("UPDATE {$p}t_preference SET s_value = '" . json_encode(['es_ES' => ['p' => 'sp', 'old' => []]]) . "' WHERE s_name = 'language_prefixes'");
$migration->up(Connection::getInstance());
$map = $read();
pin('a stored prefix is kept', 'sp', $map['es_ES']['p']);
pin('the missing one is still added', 'en-gb', $map['en_GB']['p']);

harness_section('clashes and odd stored values');
seed_category($admin, 'Es', null);
osc_set_preference('language_prefixes', '');
$migration->up(Connection::getInstance());
pin('es_ES skips "es", a root category', 'es-es', $read()['es_ES']['p'] ?? null);

$admin->query("UPDATE {$p}t_preference SET s_value = 'not json' WHERE s_name = 'language_prefixes'");
$migration->up(Connection::getInstance());
pin('a value that is not a JSON map is left as it is', 'not json', (string) $admin->query("SELECT s_value FROM {$p}t_preference WHERE s_name = 'language_prefixes'")->fetch_row()[0]);

$admin->query("UPDATE {$p}t_locale SET b_enabled = 0 WHERE pk_c_code <> 'en_US'");
osc_set_preference('language_prefixes', '');
$migration->up(Connection::getInstance());
pin('one language stores an empty JSON object', '{}', (string) $admin->query("SELECT s_value FROM {$p}t_preference WHERE s_name = 'language_prefixes'")->fetch_row()[0]);

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
