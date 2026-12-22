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
 * The command-line install on a database of its own: oc_install() writes the tables and no
 * content, and `oc-cli.php install` stores the site title, then seeds the site type and example
 * listings it was given.
 *
 * Usage:  php tests/models/install/cli-install.php
 *         php tests/run-models.php cli-install
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';

$scratch = scratchdb_name('osc_models_cli_install');
$admin   = scratchdb_bootstrap($scratch);
$pass    = getenv('DRIFT_DB_PASS');
$env     = array(
    'OSC_IGNORE_CONFIG_FILE' => '1',
    'DB_HOST'                => (getenv('DRIFT_DB_HOST') ?: '127.0.0.1') . ':' . (int) (getenv('DRIFT_DB_PORT') ?: 33061),
    'DB_NAME'                => $scratch,
    'DB_USER'                => getenv('DRIFT_DB_USER') ?: 'root',
    'DB_PASSWORD'            => $pass === false ? 'root' : $pass,
    'DB_TABLE_PREFIX'        => 'oc_',
    'WEB_PATH'               => 'http://127.0.0.1:9/',
    'OSC_CACHE'              => '',
    'OSC_ADMIN_EMAIL'        => 'owner@example.test',
    'OSC_ADMIN_PASSWORD'     => 'cli-install-1',
    'PATH'                   => (string) getenv('PATH'),
);
scratchdb_drop_on_exit($admin, $scratch);

/** An empty database. */
$fresh = static function () use ($admin, $scratch): void {
    $admin->query("DROP DATABASE IF EXISTS `$scratch`");
    $admin->query("CREATE DATABASE `$scratch` CHARACTER SET utf8mb4");
};
/** Runs PHP with $args on the install's settings; returns the exit code and what it printed. */
$run = static function (array $args) use ($env): array {
    $proc = proc_open(array_merge(array(PHP_BINARY), $args), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, ABS_PATH, $env);
    $out  = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);

    return array(proc_close($proc), $out);
};
$count = static fn (string $table): int => (int) $admin->query("SELECT COUNT(*) FROM `$scratch`.oc_$table")->fetch_row()[0];

harness_section('oc_install');
$fresh();
[$code, $out] = $run(array('-r', 'require ' . var_export(ABS_PATH . 'oc-includes/osclass/cli-install-bootstrap.php', true) . ';'
    . ' Session::getInstance()->_set("userLocale", "en_US"); Session::getInstance()->_set("adminLocale", "en_US");'
    . ' foreach (array("dbhost" => DB_HOST, "dbname" => DB_NAME, "username" => DB_USER, "password" => DB_PASSWORD, "tableprefix" => DB_TABLE_PREFIX) as $k => $v) { Params::setParam($k, $v); }'
    . ' echo json_encode(oc_install());'));
pin('writes the tables', 'false', trim($out));
pin('...and no category or listing', array(0, 0), array($count('t_category'), $count('t_item')));

harness_section('oc-cli.php install');
$fresh();
[$code, $out] = $run(array(ABS_PATH . 'oc-cli.php', 'install', '--unattended', '--site-type=nonsense'));
pin('refuses a site type it does not know', 2, $code);
[$code, $out] = $run(array(ABS_PATH . 'oc-cli.php', 'install', '--unattended', '--country=United States'));
pin('refuses a country that is not a two-letter code', 2, $code);
[$code, $out] = $run(array(ABS_PATH . 'oc-cli.php', 'install', '--unattended', '--site-type=classifieds', '--site-title=Tienda'));
check('installs', $code === 0, $out);
$titles = array();
foreach ($admin->query("SELECT s_name, s_value FROM `$scratch`.oc_t_preference WHERE s_name LIKE 'pageTitle%' ORDER BY s_name") as $row) {
    $titles[$row['s_name']] = $row['s_value'];
}
pin('stores the title for the install language and as the fallback, under no other', array('pageTitle' => 'Tienda', 'pageTitleen_US' => 'Tienda'), $titles);
check('seeds the starter categories of the site type', $count('t_category') > 0);
pin('...and no example listings without --sample-data', 0, $count('t_item'));
$fresh();
// A photo archive that is not there: the listings come without photos, and nothing is downloaded.
[$code, $out] = $run(array(ABS_PATH . 'oc-cli.php', 'install', '--unattended', '--site-type=classifieds', '--sample-data', '--sample-photos=' . ABS_PATH . 'no-such-photos.zip'));
check('with --sample-data it adds example listings', $code === 0 && $count('t_item') > 0, $out);

harness_section('places');
// The import's last step queues a job, so the installer has to load the job helpers itself.
[$code, $out] = $run(array('-r', 'require ' . var_export(ABS_PATH . 'oc-includes/osclass/cli-install-bootstrap.php', true) . ';'
    . ' \mindstellar\listing\ListingPointJobs::queue();'));
check('the bootstrap can finish a country import', $code === 0, $out);

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
