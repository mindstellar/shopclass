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
 * The parts of Tools > Backup and restore that need no database: where old URLs go, a download
 * takes only a listed name, a folder that may not be used, the folder is closed on Apache 2.4 and
 * 2.2, and the OSC_DISABLE_WEB_RESTORE switch. The screen itself and its posts are
 * tests/models/backup/backup-screen.php.
 *
 * No database. Usage:  php tests/unit/backup/admin-backup-page.php
 */

error_reporting(E_ALL & ~E_DEPRECATED);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\backup\BackupStore;

harness_section('Old URLs');

pin('import lands on the restore part of the new page', '?page=tools&action=backup#restore', CAdminTools::movedTo('import'));
pin('backup has its own page again', null, CAdminTools::movedTo('backup'));

check('the status poll checks the token', (\mindstellar\admin\ajax\AjaxRegistry::route('backup_status')['csrf'] ?? false) === true);

harness_section('Downloads take listed names only');

$dir   = sys_get_temp_dir() . '/osc_backup_page_' . getmypid() . '/backups/';
$store = new BackupStore($dir);
@mkdir($dir . 'sub', 0700, true);
$name   = '2026-09-29-140213-everything-abcdefghijklmnop.zip';
// The same name one folder up and one folder down, where a path could reach.
file_put_contents($dir . '../' . $name, 'outside');
file_put_contents($dir . 'sub/' . $name, 'below');
$upload = 'upload-abcdefghijklmnop.sql';
file_put_contents($dir . $name, 'zip');
file_put_contents($dir . $upload, 'sql');
file_put_contents($dir . 'notes.zip', 'zip');
symlink('/etc/passwd', $dir . '2026-09-29-140213-database-abcdefghijklmnop.zip');
pin('a listed name', $dir . $name, $store->path($name));
foreach (array(
    '../' . $name                                            => 'a path before the name',
    'sub/' . $name                                           => 'a folder in the name',
    $dir . $name                                             => 'an absolute path',
    'notes.zip'                                              => 'a file that is not a backup',
    '.state.json'                                            => 'the state file',
    '2026-09-29-140213-everything-abcdefghijklmnoq.zip'      => 'a backup that is not there',
    '2026-09-29-140213-database-abcdefghijklmnop.zip'        => 'a link with a backup name',
    '2026-09-29-140213-everything-abcdefghijklmnop.zip.part' => 'an unfinished backup',
) as $bad => $what) {
    pin("refused: $what", null, $store->path($bad));
}
pin('a name carries 16 random characters', 1, preg_match(BackupStore::NAME, BackupStore::newName('database')));
check('...so two made in the same second differ', BackupStore::newName('files') !== BackupStore::newName('files'));
exec('rm -rf ' . escapeshellarg(dirname($dir)));

harness_section('One fixed folder');

$base = sys_get_temp_dir() . '/osc_backup_dir_' . getmypid();
$site = $base . '/site';
$out  = $base . '/private';
@mkdir($site . '/oc-content/downloads/backups', 0777, true);
@mkdir($out, 0777, true);
@symlink($site . '/oc-content', $base . '/link');
$refused = static function (string $dir) use ($site): bool {
    return BackupStore::checkFolder($dir, $site)['error'] !== '';
};
check('a path: the site folder is refused', $refused($site));
check('...a folder inside the site is refused', $refused($site . '/oc-content'));
check('...a /.. path that lands inside the site is refused', $refused($out . '/../site/oc-content'));
check('...a link pointing inside the site is refused', $refused($base . '/link'));
check('...a missing folder is refused', $refused($base . '/nowhere'));
check('...an empty value is refused', $refused(''));
check('...the site backups folder is accepted', !$refused($site . '/oc-content/downloads/backups'));
pin('...a folder outside the site is accepted, as its real path', array('dir' => realpath($out) . '/', 'error' => ''), BackupStore::checkFolder($out, $site));
if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
    chmod($out, 0500);
    check('...a folder that cannot be written is refused', $refused($out));
    chmod($out, 0700);
}
exec('rm -rf ' . escapeshellarg($base));

$store = new BackupStore(sys_get_temp_dir() . '/osc_backup_protect_' . getmypid());
pin('the folder is made and closed', true, $store->protect());
$htaccess = (string) file_get_contents($store->dir() . '.htaccess');
check('...with an .htaccess denying everyone on Apache 2.4, inside its module check', (bool) preg_match(
    '#<IfModule mod_authz_core\.c>\s*Require all denied\s*</IfModule>#',
    $htaccess
), $htaccess);
check('...and on Apache 2.2', (bool) preg_match('#<IfModule !mod_authz_core\.c>\s*Order allow,deny\s*Deny from all\s*</IfModule>#', $htaccess), $htaccess);
check('...with no bare Require line that breaks Apache 2.2', !preg_match('#^Require#m', $htaccess), $htaccess);
$plain = sys_get_temp_dir() . '/osc_protect_folder_' . getmypid();
@mkdir($plain);
\mindstellar\utility\FileSystem::protectFolder($plain);
pin('the purifier cache and the backups folder get the same .htaccess', $htaccess, (string) file_get_contents($plain . '/.htaccess'));
exec('rm -rf ' . escapeshellarg($plain));
pin('...and the purifier cache closes its folder the same way', $htaccess, (string) file_get_contents(\mindstellar\security\PurifierCache::dir() . '/.htaccess'));
check('...an empty index.php', is_file($store->dir() . 'index.php'));
check('...and the probe file', is_file($store->dir() . BackupStore::PROBE));
pin('...readable by the site only', '750', substr(sprintf('%o', fileperms($store->dir())), -3));
$store->saveState(array('status' => 'running'));
pin('the state file is private', '600', substr(sprintf('%o', fileperms($store->dir() . '.state.json')), -3));
exec('rm -rf ' . escapeshellarg($store->dir()));

harness_section('OSC_DISABLE_WEB_RESTORE');

$switch = static function (string $env, string $define = ''): string {
    $code = 'define("ABS_PATH", ' . var_export(ABS_PATH, true) . ');' . $define
        . 'require ABS_PATH . "oc-includes/osclass/utils.php"; echo var_export(osc_web_restore_disabled(), true);';

    return (string) shell_exec(($env !== '' ? 'OSC_DISABLE_WEB_RESTORE=' . escapeshellarg($env) . ' ' : 'env -u OSC_DISABLE_WEB_RESTORE ')
        . escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code));
};
pin('unset: restore is on', 'false', $switch(''));
pin('the environment turns it off', 'true', $switch('1'));
pin('the constant turns it off', 'true', $switch('', 'define("OSC_DISABLE_WEB_RESTORE", true);'));
pin('the constant wins over the environment', 'false', $switch('1', 'define("OSC_DISABLE_WEB_RESTORE", false);'));

$nginx = (string) file_get_contents(ABS_PATH . '.docker/prod/nginx.conf');
check('the production nginx closes the downloads folder', (bool) preg_match('#location \^~ /oc-content/downloads/ \{\s*deny all;#', $nginx));

exit(harness_result());

/* file end: ./tests/unit/backup/admin-backup-page.php */
