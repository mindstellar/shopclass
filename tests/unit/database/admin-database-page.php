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
 * System info > Database: Repair only offers and runs when something is fixable, and the
 * old Tools URLs (upgrade, backup, database) still resolve.
 *
 * No database. Usage:  php tests/unit/database/admin-database-page.php
 */

error_reporting(E_ALL & ~E_DEPRECATED);

define('OC_ADMIN', true);
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/admin-shell.php';

use mindstellar\admin\DatabaseTools;
use mindstellar\backup\RestoreUpload;
use mindstellar\database\SchemaDoctor;
use mindstellar\utility\Formatting;

$finding = static function (string $kind, string $name = 'idx_x'): array {
    return array('table' => 'oc_t_x', 'kind' => $kind, 'name' => $name, 'declared' => '', 'found' => '');
};

harness_section('What Repair can fix');

pin('nothing found: nothing to repair', array(), DatabaseTools::repairable(array()));
pin('extra items only: nothing to repair', array(), DatabaseTools::repairable(array(
    $finding(SchemaDoctor::EXTRA_COLUMN),
    $finding(SchemaDoctor::EXTRA_INDEX),
    $finding(SchemaDoctor::INDEX_COLUMNS),
    $finding(SchemaDoctor::NULLABILITY),
)));
pin('a missing index is repairable', 1, count(DatabaseTools::repairable(array(
    $finding(SchemaDoctor::EXTRA_INDEX),
    $finding(SchemaDoctor::MISSING_INDEX),
))));
foreach (array(SchemaDoctor::MISSING_TABLE, SchemaDoctor::MISSING_COLUMN, SchemaDoctor::MISSING_INDEX, SchemaDoctor::COLUMN_TYPE) as $kind) {
    check("'$kind' is repairable", count(DatabaseTools::repairable(array($finding($kind)))) === 1);
}

pin('Repair allowed: something fixable, nothing waiting', true, DatabaseTools::repairAllowed(array($finding(SchemaDoctor::MISSING_INDEX)), array()));
pin('Repair refused: nothing found', false, DatabaseTools::repairAllowed(array(), array()));
pin('Repair refused: only extra items', false, DatabaseTools::repairAllowed(array($finding(SchemaDoctor::EXTRA_INDEX)), array()));
pin('Repair refused: an update is waiting', false, DatabaseTools::repairAllowed(array($finding(SchemaDoctor::MISSING_INDEX)), array('0099_x.php')));

harness_section('The Database tab');
/** The tab as drawn for these findings and waiting updates: [Repair dialogs, Repair buttons, html]. */
$tab = static function (array $findings, array $pending): array {
    $env  = array('findings' => $findings, 'findings_error' => '', 'pending' => $pending);
    $html = html_of(static function () use ($env): void {
        include ABS_PATH . 'oc-admin/themes/modern/tools/system-info/database.php';
    });

    return array(substr_count($html, '<dialog id="db-repair-dialog"'), substr_count($html, 'data-osc-dialog-open="#db-repair-dialog"'), $html);
};
pin('something fixable: one Repair dialog and one Repair button', array(1, 1), array_slice($tab(array($finding(SchemaDoctor::MISSING_INDEX)), array()), 0, 2));
pin('only extra items: neither', array(0, 0), array_slice($tab(array($finding(SchemaDoctor::EXTRA_INDEX)), array()), 0, 2));
pin('an update waiting: neither, the update comes first', array(0, 0), array_slice($tab(array($finding(SchemaDoctor::MISSING_INDEX)), array('0099_x.php')), 0, 2));
$html = $tab(array($finding(SchemaDoctor::MISSING_INDEX)), array())[2];
check('the Database tab does not back up or restore', !str_contains($html, 'import_post') && !str_contains($html, 'id="backup"') && !str_contains($html, 'backup_'));

harness_section('Old URLs');

pin('import lands on the Backup and restore page', '?page=tools&action=backup#restore', CAdminTools::movedTo('import'));
pin('upgrade keeps its own screen', null, CAdminTools::movedTo('upgrade'));
pin('database lands on the System info Database tab', '?page=tools&action=system-info&tab=database', CAdminTools::movedTo('database'));

// The old addresses, the Tools menu and the restore path run in tests/models/database/admin-database-tab.php.
$controller = (string) file_get_contents(ABS_PATH . 'oc-includes/osclass/classes/controller/admin/CAdminTools.php');
check('the controller runs no SQL script itself', strpos($controller, 'executeScript(') === false);

harness_section('Restore upload');

pin('no file field', 'No file was uploaded', RestoreUpload::error(array()));
pin('an array-shaped sql[] field is refused, not a TypeError', 'No file was uploaded', RestoreUpload::error(array(
    'name' => array('a.sql'), 'type' => array(''), 'tmp_name' => array('/tmp/x'), 'error' => array(0), 'size' => array(10),
)));
pin('no file chosen', 'No file was uploaded', RestoreUpload::error(array('tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0)));
foreach (array(UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE) as $code) {
    check("error $code says the file is too large", strpos(RestoreUpload::error(array('tmp_name' => '', 'error' => $code, 'size' => 0)), 'larger than this server accepts') !== false);
}
pin('a partial upload fails plainly', 'The upload failed. Try again.', RestoreUpload::error(array('tmp_name' => '/tmp/x', 'error' => UPLOAD_ERR_PARTIAL, 'size' => 5)));
pin('a good upload passes', '', RestoreUpload::error(array('tmp_name' => '/tmp/x', 'error' => UPLOAD_ERR_OK, 'size' => 5)));

if (!defined('OSCLASS_VERSION')) {
    define('OSCLASS_VERSION', '7.0.0');
}
if (!defined('DB_TABLE_PREFIX')) {
    define('DB_TABLE_PREFIX', 'oc_');
}
$restoreDir = sys_get_temp_dir() . '/osc_restore_upload_' . getmypid() . '/';
$upload     = static function (string $body) use ($restoreDir): array {
    @mkdir($restoreDir . 'in', 0700, true);
    $tmp = $restoreDir . 'in/' . bin2hex(random_bytes(4));
    file_put_contents($tmp, $body);

    return array('tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen($body));
};
$store = new mindstellar\backup\BackupStore($restoreDir . 'backups');
$moved = static fn (string $from, string $to): bool => rename($from, $to);
/** store() past its is_uploaded_file() check, which no CLI file passes, with the move given. */
$save = static function ($file, callable $move) use ($store): array {
    $save = new ReflectionMethod(RestoreUpload::class, 'save');
    $save->setAccessible(true);

    return $save->invoke(null, $file, RestoreUpload::error($file), $store, $move);
};
pin('a file that was not uploaded through the form is refused first', array('name' => '', 'error' => 'No file was uploaded'), RestoreUpload::store($upload('SELECT 1;'), $store));
pin('a file that is neither zip nor sql is refused', 'Choose a .zip or .sql backup file.', $save($upload("\0\1binary"), $moved)['error']);
pin('a move that fails is reported', 'The upload failed. Try again.', $save($upload('SELECT 1;'), static fn (): bool => false)['error']);
$kept = $save($upload('SELECT 1;'), $moved);
check('a file that passes is kept under the name it is given', $kept['error'] === '' && is_file($restoreDir . 'backups/' . $kept['name']));
@unlink($restoreDir . 'backups/' . $kept['name']);
$refused = $save($upload("PK\x03\x04not an archive"), $moved);
pin('a file that fails the restore check is refused with its reason', array('name' => '', 'error' => 'This file is not a Shopclass backup.'), $refused);
pin('...and removed from the backup folder', array(), glob($restoreDir . 'backups/upload-*') ?: array());
pin('the type is read from the first bytes', array('zip', 'sql', ''), array(
    RestoreUpload::type($upload("PK\x03\x04rest")['tmp_name']), RestoreUpload::type($upload('CREATE TABLE t (id int);')['tmp_name']), RestoreUpload::type($upload("a\0b")['tmp_name']),
));
array_map('unlink', array_merge(glob($restoreDir . 'in/*') ?: array(), glob($restoreDir . 'backups/{,.}[!.]*', GLOB_BRACE) ?: array()));
@rmdir($restoreDir . 'in');
@rmdir($restoreDir . 'backups');
@rmdir($restoreDir);

harness_section('Waiting updates in plain words');

pin('number and extension dropped', 'Job queue', DatabaseTools::label('0042_job_queue.php'));
pin('an SQL migration too', 'Initial schema', DatabaseTools::label('0001_initial_schema.sql'));
pin('an unexpected name is kept', '0001.php', DatabaseTools::label('0001.php'));

$dir = sys_get_temp_dir() . '/osc_migration_titles_' . getmypid();
@mkdir($dir);
file_put_contents($dir . '/0099_link_things.php', "<?php\n/**\n * Long explanation.\n *\n * @title Link things to their owner\n */\nreturn null;\n");
file_put_contents($dir . '/0100_no_title.php', "<?php\n/**\n * No title here.\n */\nreturn null;\n");
file_put_contents($dir . '/0101_sql_step.sql', "-- @title Add a column\nALTER TABLE t ADD c INT;\n");
pin('the @title line is used', 'Link things to their owner', DatabaseTools::title($dir, '0099_link_things.php'));
pin('an SQL migration can carry one too', 'Add a column', DatabaseTools::title($dir, '0101_sql_step.sql'));
pin('no @title: the file name in words', 'No title', DatabaseTools::title($dir, '0100_no_title.php'));
pin('a plugin migration name is kept', 'listing-import_0001_tables.php', DatabaseTools::title($dir, 'listing-import_0001_tables.php'));
array_map('unlink', glob($dir . '/*'));
rmdir($dir);

$core = ABS_PATH . 'oc-includes/osclass/installer/migrations';
pin('0057 reads in plain words', 'Link form submissions to their user', DatabaseTools::title($core, '0057_form_submission_user_fk.php'));
// Runs: DatabaseTools::title() on each of these migration files.
foreach (glob($core . '/005[1-7]_*.php') as $file) {
    check(basename($file) . ' has a title', DatabaseTools::title($core, basename($file)) !== DatabaseTools::label(basename($file)));
}

harness_section('Status facts');

pin('MariaDB is named, its build suffix dropped', array('label' => 'MariaDB 11.8.8', 'supported' => true), DatabaseTools::server('11.8.8-MariaDB-ubu2404'));
pin('the old MariaDB 5.5.5- prefix is skipped', array('label' => 'MariaDB 10.6.12', 'supported' => true), DatabaseTools::server('5.5.5-10.6.12-MariaDB-log'));
pin('MySQL is named', array('label' => 'MySQL 8.0.36', 'supported' => true), DatabaseTools::server('8.0.36'));
pin('below the MySQL floor', false, DatabaseTools::server('5.7.4')['supported']);
pin('below the MariaDB floor', false, DatabaseTools::server('10.1.48-MariaDB')['supported']);
pin('an empty server string says nothing', array('label' => '', 'supported' => true), DatabaseTools::server(''));
pin('sizes read in words', array('0 B', '1.5 KB', '63.9 MB'), array(Formatting::bytes(0), Formatting::bytes(1536), Formatting::bytes(67003187)));

exit(harness_result());

/* file end: ./tests/unit/database/admin-database-page.php */
