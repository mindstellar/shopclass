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
 * Tools > Backup and restore against a real database: every action is routed, refuses on a demo
 * site before the token is checked, and changes nothing without a token; a plain visit forgets
 * no finished run; a download takes only a listed backup; a restore asks for the password first
 * and is off when OSC_DISABLE_WEB_RESTORE says so; the page draws the bucket backups, its
 * warnings and no link; a bucket delete and a bucket restore take the same checks.
 *
 * Usage: php tests/models/backup/backup-screen.php      (standalone, own scratch database)
 *        php tests/run-models.php backup-screen         (as part of the suite)
 */

// The runner has OC_ADMIN already, and starts this file in a process of its own: it defines DEMO.
defined('MODELS_RUNNER') || define('OC_ADMIN', true);
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/fake-s3.php';
require_once __DIR__ . '/../../lib/builtin-server.php';

use mindstellar\backup\BackupBucket;
use mindstellar\backup\BackupService;
use mindstellar\backup\BackupStore;
use mindstellar\job\JobWorker;
use mindstellar\security\Demo;
use mindstellar\storage\S3Storage;

$admin = api_admin_boot('osc_models_backup_screen');
seed_locale($admin);
osc_set_preference('version', OSCLASS_VERSION);
osc_set_preference('admin_theme', 'modern');
require_once __DIR__ . '/../../lib/admin-shell.php';
$adminId = api_admin_seed_admin($admin, 'root');
$password = 'right horse battery';
$admin->query("UPDATE " . DB_TABLE_PREFIX . "t_admin SET s_password = '" . $admin->real_escape_string(osc_hash_password($password)) . "' WHERE pk_i_id = $adminId");
test_sign_in_admin($adminId);
// The restore refusal keeps its reason in the session, which cannot start once output has begun.
Session::getInstance()->session_start();

/** One request to Tools; a post when $post is not empty. */
function backup_drive(string $action, array $query = array(), array $post = array(), bool $token = true): array
{
    return test_admin_request(static fn () => (new CAdminTools())->doModel(), 'tools', $action, $post, $query, $token);
}

/** The forms of a page that post $action, each as its field names and values. */
function backup_forms(string $html, string $action): array
{
    $found = array();
    foreach (test_html_xpath($html)->query('//form[.//input[@name="action"][@value="' . $action . '"]]') as $form) {
        $fields = array();
        foreach ($form->getElementsByTagName('input') as $input) {
            if (!in_array($input->getAttribute('name'), array('CSRFName', 'CSRFToken', 'action', 'page'), true)) {
                $fields[$input->getAttribute('name')] = $input->getAttribute('value');
            }
        }
        $found[] = $fields;
    }

    return $found;
}

/** A finished server backup of the database, made by the real job. */
function backup_make(): string
{
    $error = BackupService::startBackup('database', 'server');
    for ($i = 0; $i < 30 && BackupService::busy(); $i++) {
        JobWorker::run(50);
    }

    return $error !== '' ? '' : (string) (BackupService::current()['name'] ?? '');
}

$base   = osc_admin_base_url(true);
$back   = $base . '?page=tools&action=backup';
$csrf   = array('error:Probable invalid request.');
$store  = BackupStore::site();
$name   = backup_make();
check('a real backup is made to work with', $name !== '' && $store->path($name) !== null, $name);
BackupService::dismiss();
$state  = static fn (): array => BackupService::current();
$reset  = static function () use ($store, $admin): void {
    $admin->query('DELETE FROM ' . DB_TABLE_PREFIX . 't_job_queue');
    $store->clearState();
};
$listed = static fn (): array => array_column($store->all(), 'name');

harness_section('Every action is routed');

$fallback = backup_drive('no_such_action')['html'];
check('an unknown action falls back to System info', str_contains($fallback, 'sysinfo-tabs'));
foreach (array('backup', 'import', 'backup_start', 'backup_cancel', 'backup_download', 'backup_delete', 'backup_restore', 'backup_upload', 'backup_dismiss', 'backup_reopen') as $action) {
    $r = backup_drive($action, array(), $action === 'backup' ? array() : array('x' => '1'));
    check("the controller routes action=$action", !str_contains($r['html'], 'sysinfo-tabs') && ($r['redirect'] !== '' || str_contains($r['html'], 'backup')), $r['redirect']);
}
foreach (array('backup_post', 'backup-sql', 'backup-sql_file', 'backup-zip', 'backup-zip_file', 'import_post') as $action) {
    check("action=$action is no longer routed", str_contains(backup_drive($action, array(), array('x' => '1'))['html'], 'sysinfo-tabs'));
}
pin('the old import page lands on the restore part of the new one', $back . '#restore', backup_drive('import')['redirect']);

harness_section('Every write on the Tools screen checks the token');

$jobs = static fn (): int => (int) $admin->query('SELECT COUNT(*) c FROM ' . DB_TABLE_PREFIX . 't_job_queue')->fetch_assoc()['c'];
$jobsBefore = $jobs();
foreach (array(
    'logs_clear', 'logs_settings_post', 'cleanup_post', 'cleanup_run', 'jobs_run', 'jobs_retry', 'jobs_forget', 'cache_clear',
    'category_post', 'locations_post', 'backup_cancel', 'backup_delete', 'backup_restore', 'backup_dismiss', 'backup_reopen', 'backup_start', 'backup_upload',
) as $action) {
    $r = backup_drive($action, array(), array('name' => $name, 'what' => 'database', 'where' => 'server', 'password' => $password), false);
    check("$action checks the CSRF token", $r['messages'] === $csrf, json_encode($r['messages']));
}
check('...and the refused posts changed nothing: no backup started, none deleted, none restored', $state() === array() && $listed() === array($name) && $jobs() === $jobsBefore);

harness_section('A plain visit forgets nothing');

BackupService::startBackup('database', 'server');
for ($i = 0; $i < 30 && BackupService::busy(); $i++) {
    JobWorker::run(50);
}
$finished = array(
    'a finished backup' => $state(),
    'a cancelled one'   => array('status' => 'cancelled', 'kind' => 'backup', 'where' => 'server', 'what' => 'database', 'name' => '', 'started' => time(), 'updated' => time()),
    'a failed one'      => array('status' => 'failed', 'kind' => 'backup', 'where' => 'server', 'what' => 'database', 'name' => '', 'stage' => 'dump', 'started' => time(), 'updated' => time(), 'error' => 'disk full'),
);
foreach ($finished as $what => $run) {
    $store->saveState($run);
    $kept = $state();
    $page = backup_drive('backup');
    pin("a visit leaves $what as it was, with a Dismiss button that posts", array($kept, 1), array($state(), count(backup_forms($page['html'], 'backup_dismiss'))));
}
$r = backup_drive('backup_dismiss', array(), array('x' => '1'), false);
check('Dismiss without the token forgets nothing', $r['messages'] === $csrf && $state() === $kept);
$r = backup_drive('backup_dismiss', array(), array('x' => '1'));
pin('Dismiss posted with the token forgets it', array(array(), $back), array($state(), $r['redirect']));
$name = (string) ($listed()[0] ?? $name);

harness_section('Downloads take listed names only');

$upload = 'upload-abcdefghijklmnop.sql';
file_put_contents($store->dir() . $upload, 'sql');
$noManifest = '2026-09-29-140213-everything-abcdefghijklmnop.zip';
file_put_contents($store->dir() . $noManifest, 'zip');
foreach (array($upload => 'an upload', $noManifest => 'a zip with no manifest', '../' . $name => 'a path', 'nothing.zip' => 'a name that is not there') as $bad => $what) {
    $r = backup_drive('backup_download', array(), array('name' => $bad));
    pin("a download of $what is refused", array(array('error:That backup is not in the list any more.'), $back), array($r['messages'], $r['redirect']));
}
unlink($store->dir() . $upload);
unlink($store->dir() . $noManifest);
$posted = 'bck_dir';
$r      = backup_drive('backup_start', array(), array('what' => 'database', 'where' => 'server', $posted => sys_get_temp_dir() . '/osc_evil_' . getmypid()));
check('the browser can no longer name a folder: the posted one is not made and not used', !is_dir(sys_get_temp_dir() . '/osc_evil_' . getmypid()) && str_starts_with($store->dir(), ABS_PATH));
for ($i = 0; $i < 30 && BackupService::busy(); $i++) {
    JobWorker::run(50);
}
BackupService::dismiss();
$page = backup_drive('backup')['html'];
check('...the page has no folder field', !str_contains($page, 'bck_dir'));
check('the page names the fixed folder', str_contains($page, BackupStore::FOLDER));

harness_section('A restore asks for the password again');

$restore = static fn (array $post, string $query = ''): array => backup_drive('backup_restore', array(), $post + array('name' => $name, 'choose' => '0'));
$r = $restore(array('password' => 'wrong'));
pin('a wrong password sends the browser back to the dialog, with nothing started', array($back . '&confirm=' . rawurlencode($name), array(), array()), array($r['redirect'], $r['messages'], $state()));
$r = $restore(array());
pin('...so does no password at all', $back . '&confirm=' . rawurlencode($name), $r['redirect']);
$r = $restore(array('password' => $password), '');
check('the right password starts the restore', ($state()['kind'] ?? '') === 'restore' && ($state()['status'] ?? '') === 'queued' && $r['redirect'] === $back, json_encode(array($r, $state(), $listed(), $name)));
$reset();
$page = backup_drive('backup', array('confirm' => $name))['html'];
$dialog = test_html_xpath($page)->query('//input[@name="password"]');
check('the dialog has a password field', $dialog->length === 1);
check('...and no code field while two-step sign-in is off', test_html_xpath($page)->query('//input[@name="code"]')->length === 0);
$secret = \mindstellar\security\Totp::newSecret();
\mindstellar\security\AdminTwoFactor::enable($adminId, $secret, \mindstellar\security\Totp::code($secret));
$page = backup_drive('backup', array('confirm' => $name))['html'];
check('...and a code field when it is on', test_html_xpath($page)->query('//input[@name="code"]')->length === 1);
$r = $restore(array('password' => $password));
pin('a right password with no code is still refused when it is on', array($back . '&confirm=' . rawurlencode($name), array()), array($r['redirect'], $state()));
$admin->query('UPDATE ' . DB_TABLE_PREFIX . "t_admin SET s_2fa = NULL WHERE pk_i_id = $adminId");
Session::getInstance()->_set('backupReauthError', 'The password is not right.');
$page = backup_drive('backup', array('confirm' => $name))['html'];
check('a refusal is shown inside the dialog', str_contains($page, 'The password is not right.'));

harness_section('OSC_DISABLE_WEB_RESTORE');

putenv('OSC_DISABLE_WEB_RESTORE=1');
$r = $restore(array('password' => 'wrong'));
pin('a restore is refused before the password is checked, with the owner\'s words', array(array('error:Restore is turned off on this site. Use the command line.'), $back, array()), array($r['messages'], $r['redirect'], $state()));
$r = backup_drive('backup_upload', array(), array('x' => '1'));
pin('an upload is refused too', array(array('error:Restore is turned off on this site. Use the command line.'), $back), array($r['messages'], $r['redirect']));
$page = backup_drive('backup', array('confirm' => $name))['html'];
check('no confirm dialog is built', test_html_xpath($page)->query('//input[@name="password"]')->length === 0);
check('the page hides the Restore buttons and the upload form, and says why', backup_forms($page, 'backup_upload') === array() && str_contains($page, 'Restore is turned off on this site. Use the command line.')
    && !str_contains($page, 'Restore…'));
$r = backup_drive('backup_start', array(), array('what' => 'database', 'where' => 'server'));
check('backups still start when restore is off', $r['messages'] === array() && BackupService::busy());
for ($i = 0; $i < 30 && BackupService::busy(); $i++) {
    JobWorker::run(50);
}
BackupService::dismiss();
putenv('OSC_DISABLE_WEB_RESTORE');
$page = backup_drive('backup')['html'];
check('with the switch off again the page offers Restore', str_contains($page, 'Restore…') || test_html_xpath($page)->query('//button[contains(., "Restore")]')->length > 0);

harness_section('Bucket backups');

$s3     = new FakeS3Client();
$http   = new Symfony\Component\HttpClient\MockHttpClient(static fn () => new Symfony\Component\HttpClient\Response\MockResponse('', array('http_code' => 403)));
$bucket = new S3Storage(array('endpoint' => 'https://s3.example', 'bucket' => 'shop-backups', 'access_key' => 'k', 'secret_key' => 's', 'client' => $s3, 'http' => $http));
osc_set_preference('storage_s3_bucket', 'shop-backups');
BackupBucket::useBase('https://shop.example/');
BackupBucket::use($bucket);
$remote = date('Y-m-d-His', time() - 3600) . '-database-' . BackupStore::random(16) . '.zip';
$s3->objects[BackupBucket::key($remote)]        = 'zip';
$s3->objects[BackupBucket::sidecarKey($remote)] = json_encode(array('format' => 1, 'what' => 'database', 'kind' => 'backup', 'shopclass_version' => OSCLASS_VERSION, 'created' => date('c', time() - 3600)));
$store->forgetBucketList();
$page = backup_drive('backup')['html'];
check('the page says Bucket for a bucket backup and Server for the other', str_contains($page, '>Bucket<') && str_contains($page, '>Server<'));
$rows = backup_forms($page, 'backup_download');
check('a bucket row downloads by posting its name, not by a link', in_array(array('name' => $remote, 'from' => 'bucket'), $rows, true));
check('the page never makes a link to the bucket', !preg_match('/X-Amz|presign|shop-backups\.s3|s3\.example/i', $page));
$sent = test_builtin_get(__DIR__ . '/../../lib/backup-bucket-child.php');
check('a bucket download sends the browser on with a 303 to a short-lived link', $sent['status'] === 303 && !empty(preg_grep('#^Location: https://bucket\.example/backups/#', $sent['headers'])), json_encode($sent['headers']));
check('...that is not cached and sends no referrer', in_array('Cache-Control: no-store', $sent['headers'], true) && in_array('Referrer-Policy: no-referrer', $sent['headers'], true));
check('...and writes nothing into a page', $sent['body'] === '');
$r = backup_drive('backup_download', array(), array('name' => $remote, 'from' => 'bucket'), false);
check('...after the token', $r['messages'] === $csrf);
$r = backup_drive('backup_download', array(), array('name' => 'nothing.zip', 'from' => 'bucket'));
pin('a name that is not in the bucket is refused', array(array('error:That backup is not in the list any more.'), $back), array($r['messages'], $r['redirect']));
$r = backup_drive('backup_restore', array(), array('name' => $remote, 'from' => 'bucket', 'password' => 'wrong'));
pin('a bucket restore goes through the same password check, and a refusal reopens the bucket dialog', $back . '&confirm=' . rawurlencode($remote) . '&from=bucket', $r['redirect']);
$here = $listed();
$r = backup_drive('backup_delete', array(), array('name' => $remote, 'from' => 'bucket'), false);
check('a bucket delete comes after the token', $r['messages'] === $csrf && isset($s3->objects[BackupBucket::key($remote)]));
$r = backup_drive('backup_delete', array(), array('name' => $remote, 'from' => 'bucket'));
check('...and removes it from the bucket only', !isset($s3->objects[BackupBucket::key($remote)]) && $listed() === $here, json_encode($r['messages']));
$gone = array_pop($here);
$r    = backup_drive('backup_delete', array(), array('name' => $gone));
check('a delete with no bucket named deletes here, and only here', !in_array($gone, $listed(), true) && $listed() === $here && $r['messages'] === array('ok:The backup is deleted.'), json_encode($r['messages']));

/** A bucket that cannot be read, for what the page says about it. */
$unreadable = static fn (bool $timedOut): S3Storage => new class ($timedOut) extends S3Storage {
    public function __construct(private bool $late)
    {
        parent::__construct(array('endpoint' => 'https://s3.example', 'bucket' => 'shop-backups', 'access_key' => 'k', 'secret_key' => 's', 'client' => new FakeS3Client()));
    }

    public function list(string $prefix): array|false
    {
        return false;
    }

    public function withTimeout(float $seconds): static
    {
        return $this;
    }

    public function timedOut(): bool
    {
        return $this->late;
    }
};
foreach (array(true => 'The bucket did not answer; its backups are not listed right now.', false => 'The bucket could not be read, so backups saved there are not listed.') as $late => $line) {
    BackupBucket::use($unreadable((bool) $late));
    $store->forgetBucketList();
    $page = backup_drive('backup')['html'];
    check('a bucket that ' . ($late ? 'timed out' : 'failed') . ' gets its own quiet line, escaped', str_contains($page, $line) && test_html_xpath($page)->query('//p[@id="backup-bucket-unread"]')->length === 1);
}
BackupBucket::use($bucket);
$store->forgetBucketList();
Preference::getInstance()->set(BackupBucket::PUBLIC_FLAG, BackupBucket::label());
$page = backup_drive('backup')['html'];
check('a bucket anyone can read is warned about in the one verdict', str_contains($page, 'Anyone can read your backups in this bucket. Make the bucket private.') && substr_count($page, 'osc-verdict') >= 1);
Preference::getInstance()->set(BackupBucket::PUBLIC_FLAG, '');
BackupBucket::useBase(null);
BackupBucket::use(false);

harness_section('On a demo site');

// A request with no token: the demo refusal must come first, and nothing may change.
$demoAnswer = array('warning:' . Demo::message());
define('DEMO', true);
$made = backup_make();
$kept = array($listed(), $state(), $jobs());
foreach (array('backup_start', 'backup_download', 'backup_upload', 'backup_cancel', 'backup_delete', 'backup_restore', 'backup_reopen') as $action) {
    $r = backup_drive($action, array(), array('name' => $made, 'what' => 'database', 'where' => 'server', 'password' => $password), false);
    check("$action refuses on the demo, then checks the token", $r['messages'] === $demoAnswer && $r['redirect'] !== '' && array($listed(), $state(), $jobs()) === $kept, json_encode($r['messages']));
}

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
