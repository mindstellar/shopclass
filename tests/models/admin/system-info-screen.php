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
 * Tools > System info against a real database: the tabs drawn, the old URLs, the menu, the
 * database update and Repair posts, the jobs, cache and sign-in actions, each refused on a demo
 * site before the token is checked.
 *
 * Usage:  php tests/models/admin/system-info-screen.php      (standalone, own scratch database)
 *         php tests/run-models.php system-info-screen  (as part of the suite)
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

use mindstellar\admin\SystemChecks;
use mindstellar\admin\SystemEnvironment;
use mindstellar\database\StrictRefusals;
use mindstellar\job\JobQueue;
use mindstellar\migration\MigrationRunner;
use mindstellar\security\Demo;

$admin = api_admin_boot('osc_models_system_info_screen');
$p     = DB_TABLE_PREFIX;
seed_locale($admin);
osc_set_preference('version', OSCLASS_VERSION);
osc_set_preference('admin_theme', 'modern');
require_once __DIR__ . '/../../lib/admin-shell.php';
test_sign_in_admin(api_admin_seed_admin($admin, 'root'));
$ledger = MigrationRunner::forCore();
$ledger->ensureLedger();
$ledger->baseline();

/** One request to Tools; a post when $post is not empty. */
function tools_drive(string $action, array $query = array(), array $post = array(), bool $token = true, string $controller = 'CAdminTools', string $page = 'tools'): array
{
    return test_admin_request(static fn () => (new $controller())->doModel(), $page, $action, $post, $query, $token);
}

/** A System info tab, drawn. */
function tab(string $tab): string
{
    return tools_drive('system-info', array('tab' => $tab))['html'];
}

/** How many verdict boxes and status pills a page draws. */
function boxes(string $html): array
{
    $q = test_html_xpath($html);

    return array(
        $q->query('//*[contains(concat(" ", @class, " "), " osc-verdict ")]')->length,
        $q->query('//*[contains(concat(" ", @class, " "), " osc-status ")]')->length,
    );
}

/** The action and fields of each form on a page that posts $action, keyed by nothing. */
function posts(string $html, string $action): array
{
    $found = array();
    foreach (test_html_xpath($html)->query('//form[.//input[@name="action"][@value="' . $action . '"]]') as $form) {
        $fields = array();
        foreach ($form->getElementsByTagName('input') as $input) {
            if ($input->getAttribute('type') === 'hidden' && !in_array($input->getAttribute('name'), array('CSRFName', 'CSRFToken'), true)) {
                $fields[$input->getAttribute('name')] = $input->getAttribute('value');
            }
        }
        $found[] = array('url' => $form->getAttribute('action'), 'fields' => $fields);
    }

    return $found;
}

/** The form inside a dialog, as posts() reads it, or null. */
function dialog_form(string $html, string $id): ?array
{
    $form = test_html_xpath($html)->query('//dialog[@id="' . $id . '"]//form')->item(0);
    if (!$form instanceof DOMElement) {
        return null;
    }
    $fields = array();
    foreach ($form->getElementsByTagName('input') as $input) {
        if (!in_array($input->getAttribute('name'), array('CSRFName', 'CSRFToken'), true)) {
            $fields[$input->getAttribute('name')] = $input->getAttribute('value');
        }
    }

    return array('url' => $form->getAttribute('action'), 'fields' => $fields);
}

$base     = osc_admin_base_url(true);
$tabUrl   = static fn (string $tab, string $anchor = ''): string => $base . '?page=tools&action=system-info&tab=' . $tab . ($anchor !== '' ? '#' . $anchor : '');
$security = $tabUrl('security', 'signin-activity');

harness_section('Tabs');

$overview = tab('overview');
$labels   = array_map(static fn (DOMNode $a): string => trim($a->textContent), iterator_to_array(test_html_xpath($overview)->query('//ul[contains(@class,"sysinfo-tabs")]//a')));
pin('the tab strip reads its names from SystemChecks', array_values(SystemChecks::labels()), $labels);
$current = static function (array $query): string {
    $a = test_html_xpath(tools_drive('system-info', $query)['html'])->query('//ul[contains(@class,"sysinfo-tabs")]//a[@aria-current="page"]')->item(0);

    return $a === null ? '' : trim($a->textContent);
};
pin('the page reads ?tab= and the old info-type', array(SystemChecks::labels()['jobs'], SystemChecks::labels()['server']), array($current(array('tab' => 'jobs')), $current(array('info-type' => 'php-info'))));
pin('the tab partial is chosen from the checked tab only', SystemChecks::labels()['overview'], $current(array('tab' => '../../../index')));
$server = tab('server');
check('the shell draws one verdict and no status pill', boxes($overview) === array(1, 0) && boxes($server) === array(1, 0), json_encode(array(boxes($overview), boxes($server))));
foreach (array('jobs', 'security', 'cache') as $name) {
    pin("the $name tab has no verdict box or status pill of its own", array(1, 0), boxes(tab($name)));
}
check('the masonry grid is gone from the page', !str_contains($overview, 'sysinfo-grid') && !str_contains($server, 'sysinfo-grid'));
check('oscsi_row() stays defined for plugins', function_exists('oscsi_row'));
check('...and the page no longer calls it', !str_contains($overview . $server, 'sysinfo-row'));
check('the Server tab links its help from the verdict', test_html_xpath($server)->query('//*[@id="server-help"]')->length === 1);

harness_section('Old URLs');

$systemInfo = static fn (array $r): bool => $r['redirect'] === '' && str_contains($r['html'], 'id="system-info"');
$answers    = array(
    'database'    => $tabUrl('database'),
    'system-info' => 'drawn',
    'upgrade'     => 'other',
    'backup'      => 'other',
    'import'      => $base . '?page=tools&action=backup#restore',
    'jobs'        => $tabUrl('jobs'),
    'cache'       => $tabUrl('cache'),
    'jobs_run'    => $tabUrl('jobs'),
    'jobs_retry'  => $tabUrl('jobs'),
    'jobs_forget' => $tabUrl('jobs'),
    'cache_clear' => $tabUrl('cache'),
);
foreach ($answers as $action => $expected) {
    $r   = tools_drive($action, array(), str_contains($action, '_') ? array('id' => '0') : array());
    $got = $r['redirect'] !== '' ? $r['redirect'] : ($systemInfo($r) ? 'drawn' : 'other');
    pin("the controller routes action=$action", $expected, $got);
}
pin('action=database redirects to the Database tab', $tabUrl('database'), tools_drive('database')['redirect']);
pin('...which is System info > Database', $base . CAdminTools::movedTo('database'), tools_drive('database')['redirect']);
check('no action lands on System info', $systemInfo(tools_drive('not-an-action')) && $systemInfo(tools_drive('system-info')));
foreach (array('system_info', 'import_post') as $action) {
    check("action=$action is no longer routed", $systemInfo(tools_drive($action, array(), array('x' => '1'))));
}
pin('action=jobs and action=cache redirect through movedTo', array($base . CAdminTools::movedTo('jobs'), $base . CAdminTools::movedTo('cache')), array(tools_drive('jobs')['redirect'], tools_drive('cache')['redirect']));
file_put_contents(ABS_PATH . '.maintenance', OSC_MAINTENANCE_RESTORE_MARKER);
$reopen = tools_drive('backup_reopen', array(), array('x' => '1'));
pin('reopening after a restore lands on the Database tab', array($tabUrl('database'), false), array($reopen['redirect'], is_file(ABS_PATH . '.maintenance')));

harness_section('Menu');

$menu  = new AdminMenu();
$menu->init();
$tools = $menu->get_array_menu()['tools'] ?? array();
$subs  = array_keys($tools['sub'] ?? array());
check('tools_database is gone', !in_array('tools_database', $subs, true));
check('tools_system_info stays', in_array('tools_system_info', $subs, true));
pin('Tools opens on System info', $base . '?page=tools&action=system-info', $tools[1] ?? null);
pin('System info is the first Tools entry', 'tools_system_info', $subs[0] ?? null);
foreach (array('tools_backup', 'tools_upgrade', 'tools_cleanup', 'tools_maintenance', 'tools_logs') as $id) {
    check("the menu keeps $id", in_array($id, $subs, true));
}
foreach (array('tools_cache', 'tools_jobs') as $id) {
    check("$id is gone", !in_array($id, $subs, true));
}

harness_section('Posts');

// A missing index is a finding Repair fixes; a forgotten migration is an update waiting.
$dropIndex = static fn () => $admin->query("ALTER TABLE {$p}t_item DROP INDEX fk_i_user_id");
$hasIndex  = static fn (): bool => $admin->query("SHOW INDEX FROM {$p}t_item WHERE Key_name = 'fk_i_user_id'")->num_rows > 0;
$waiting   = static fn (): int => count(\mindstellar\admin\DatabaseTools::pending());
$last      = (string) $admin->query("SELECT s_migration FROM {$p}t_migration ORDER BY s_migration DESC LIMIT 1")->fetch_row()[0];
$forget    = static fn () => $admin->query("DELETE FROM {$p}t_migration WHERE s_migration = '$last'");
$csrf      = array('error:Probable invalid request.');

$dropIndex();
$forget();
$noToken = array(
    'upgrade' => tools_drive('system-info', array('tab' => 'database'), array('upgrade' => '1'), false),
    'repair'  => tools_drive('system-info', array('tab' => 'database'), array('repair' => '1'), false),
);
$untouched = array($waiting(), $hasIndex());

$overviewPost = tools_drive('system-info', array('tab' => 'overview'), array('repair' => '1'));
pin('posts are read only on the Database tab', array(array(), '', false), array($overviewPost['messages'], $overviewPost['redirect'], $hasIndex()));

$withUpdate = tab('database');
check('the Database tab offers no backup or import form, and no folder field', str_contains($withUpdate, 'db-update-dialog') && !str_contains($withUpdate, 'backup_form') && !str_contains($withUpdate, 'import_post') && !str_contains($withUpdate, 'bck_dir'));
$r          = tools_drive('system-info', array('tab' => 'database'), array('repair' => '1'));
pin('Repair is refused while an update waits', array(array('error:An update is waiting. Run it first: it fixes most of these safely.'), $tabUrl('database'), false), array($r['messages'], $r['redirect'], $hasIndex()));
pin('the update dialog posts to the Database tab', array($tabUrl('database', 'db-update'), '1'), array(dialog_form($withUpdate, 'db-update-dialog')['url'] ?? null, dialog_form($withUpdate, 'db-update-dialog')['fields']['upgrade'] ?? null));
$ledger->baseline();
$withFinding = tab('database');
$admin->query("SELECT GET_LOCK('" . $ledger->lockName() . "', 0)");
$r = tools_drive('system-info', array('tab' => 'database'), array('repair' => '1'));
$admin->query("SELECT RELEASE_LOCK('" . $ledger->lockName() . "')");
pin('Repair waits for a running upgrade', array(array('error:An upgrade is running. Try again when it has finished.'), false), array($r['messages'], $hasIndex()));
$r = tools_drive('system-info', array('tab' => 'database'), array('repair' => '1'));
pin('...and runs once it has finished', array('', true), array($r['redirect'], $hasIndex()));
$r = tools_drive('system-info', array('tab' => 'database'), array('repair' => '1'));
pin('Repair is refused when nothing is fixable', array(array('info:Nothing needs repairing.'), $tabUrl('database')), array($r['messages'], $r['redirect']));
$clean = tab('database');

pin('the Repair dialog posts to the Database tab', array($tabUrl('database'), '1'), array(dialog_form($withFinding, 'db-repair-dialog')['url'] ?? null, dialog_form($withFinding, 'db-repair-dialog')['fields']['repair'] ?? null));
pin('the Repair dialog renders only when Repair may run', array(false, true, false), array(
    dialog_form($withUpdate, 'db-repair-dialog') !== null,
    dialog_form($withFinding, 'db-repair-dialog') !== null,
    dialog_form($clean, 'db-repair-dialog') !== null,
));
$repairButtons = static fn (string $html): int => test_html_xpath($html)->query('//*[@data-osc-dialog-open="#db-repair-dialog"]')->length;
pin('the Repair button sits in the "Repair can fix these" group only', array(0, 1), array($repairButtons($withUpdate), $repairButtons($withFinding)));

harness_section('Strict SQL mode');

$admin->query("INSERT INTO {$p}t_log (dt_date, s_section, s_action, fk_i_id, s_data, s_ip, s_who, fk_i_who_id) VALUES (NOW(), '" . StrictRefusals::SECTION . "', 'too_long', 0, 't_item.s_contact_name', '1.1.1.1', 'admin', 1)");
$strict = static function (string $tab): ?array {
    tools_drive('system-info', array('tab' => $tab));
    $env = View::getInstance()->_get('sysinfo_env');

    return isset($env['strict']) ? array('zero_dates' => $env['strict']['zero_dates'] !== null) : null;
};
pin('the report is read for the Overview and the Database tab only', array(
    'overview' => array('zero_dates' => false), 'database' => array('zero_dates' => true), 'server' => null, 'jobs' => null, 'security' => null, 'cache' => null,
), array_combine(SystemChecks::TABS, array_map($strict, SystemChecks::TABS)));
$overview = tab('overview');
$database = tab('database');
check('a fact group can carry the anchor See which points at', test_html_xpath($database)->query('//*[@id="db-strict"]')->length === 1
    && test_html_xpath($database)->query('//*[contains(@class,"osc-verdict")]//a[@href="#db-strict"]')->length === 1, $database);
pin('the Database tab partial adds no verdict box for it', 1, boxes($database)[0]);

harness_section('Actions on the new tabs');

// A failed job and one waiting to run; a refused action leaves both as they were.
$seedJobs = static function (): array {
    $queue  = JobQueue::getInstance();
    $failed = $queue->enqueue('test.noop');
    $queue->fail($failed, 'broke', null, 1);

    return array($failed, $queue->enqueue('test.noop'));
};
$jobState = static fn (array $ids): array => array_map(static fn (int $id): string => (string) ($admin->query("SELECT s_status FROM {$p}t_job_queue WHERE pk_i_id = $id")->fetch_row()[0] ?? 'gone'), $ids);
$jobsWere = array(JobQueue::STATUS_ERROR, JobQueue::STATUS_PENDING);
$jobs     = $seedJobs();
$jobsTab  = tab('jobs');
$cacheTab = tab('cache');
$refusals = array();
foreach (array('jobs_run' => array(), 'jobs_retry' => array('id' => (string) $jobs[0]), 'jobs_forget' => array('id' => (string) $jobs[0]), 'cache_clear' => array()) as $action => $fields) {
    $r                 = tools_drive($action, array(), $fields + array('x' => '1'), false);
    $refusals[$action] = array($r['messages'], $jobState($jobs));
}
osc_cache_set('probe', 'kept');
$r = tools_drive('cache_clear', array(), array('x' => '1'), false);
pin('a refused cache_clear keeps the cache', 'kept', osc_cache_get('probe', $found));

foreach (array('jobs_run', 'jobs_retry', 'jobs_forget') as $action) {
    pin("$action lands back on the Jobs tab", $tabUrl('jobs'), tools_drive($action, array(), array('id' => '0'))['redirect']);
}
pin('cache_clear lands back on the Cache tab', $tabUrl('cache'), tools_drive('cache_clear', array(), array('x' => '1'))['redirect']);
pin('the Jobs tab posts run, retry and forget', array(1, 2, 1), array(
    count(posts($jobsTab, 'jobs_run')),
    count(posts($jobsTab, 'jobs_retry')),
    count(array_filter(array(dialog_form($jobsTab, 'jobs-forget-dialog')), static fn ($f): bool => ($f['fields']['action'] ?? '') === 'jobs_forget')),
));
pin('...and throwing away asks first', 1, test_html_xpath($jobsTab)->query('//*[@data-osc-dialog-open="#jobs-forget-dialog"]')->length);
pin('the Cache tab posts cache_clear', 1, count(posts($cacheTab, 'cache_clear')));

harness_section('Sign-in activity');

$attempts = static fn (): int => (int) $admin->query("SELECT COUNT(*) FROM {$p}t_login_attempt")->fetch_row()[0];
for ($i = 0; $i < 6; $i++) {
    seed_exec($admin, "INSERT INTO {$p}t_login_attempt (s_context, s_account, s_ip, dt_date) VALUES ('web', ?, '203.0.113.9', ?)", 'ss', array('u' . $i . '@example.test', date('Y-m-d H:i:s', time() - 60)));
}
$securityTab = tab('security');
$spam        = static fn (string $action, array $fields, bool $token): array => tools_drive($action, array(), $fields, $token, 'CAdminSettingsSpamnBots', 'settings');
$throttle    = array();
foreach (array('login_throttle_unblock' => array('ip' => '203.0.113.9'), 'login_throttle_reset' => array('x' => '1')) as $action => $fields) {
    $r                 = $spam($action, $fields, false);
    $throttle[$action] = array($r['messages'], $attempts());
}
$posted = array('login_throttle_unblock' => array('ip' => '203.0.113.9'), 'login_throttle_reset' => array());
foreach ($posted as $action => $fields) {
    $forms = array_map(static fn (array $f): array => array_diff_key($f['fields'], array('page' => 1, 'action' => 1)), posts($securityTab, $action));
    check("$action: ...which the Security tab posts to", in_array($fields, $forms, true), json_encode($forms));
    pin("$action: ...and lands on the Security tab", array($security, 0), array($spam($action, $fields + array('x' => '1'), true)['redirect'], $attempts()));
    for ($i = 0; $i < 6; $i++) {
        seed_exec($admin, "INSERT INTO {$p}t_login_attempt (s_context, s_account, s_ip, dt_date) VALUES ('web', ?, '203.0.113.9', ?)", 'ss', array('u' . $i . '@example.test', date('Y-m-d H:i:s', time() - 60)));
    }
}
pin('Security tab URL', $security, $spam('login_throttle_reset', array('x' => '1'), true)['redirect']);

$signin = tools_drive('spamNbots', array('tab' => 'signin'), array(), true, 'CAdminSettingsSpamnBots', 'settings')['html'];
check('Settings › Security › Sign-in keeps its settings form', count(posts($signin, 'login_throttle_post')) === 1);
check('...but no longer lists who is blocked', posts($signin, 'login_throttle_unblock') === array() && !str_contains($signin, '203.0.113.9'));
check('...and links to the Security tab instead', test_html_xpath($signin)->query('//a[@href="' . $security . '"]')->length === 1);

harness_section('On a demo site');

// A request with no token: the demo refusal must come first, and nothing may change.
$demoAnswer = array('warning:' . Demo::message());
define('DEMO', true);
$dropIndex();
$forget();
foreach (array('upgrade', 'repair') as $what) {
    $r = tools_drive('system-info', array('tab' => 'database'), array($what => '1'), false);
    check(
        "Params::getParam('$what') refuses on the demo, then checks the token",
        $noToken[$what]['messages'] === $csrf && $untouched === array(1, false)
            && array($r['messages'], $r['redirect'], $waiting(), $hasIndex()) === array($demoAnswer, $tabUrl('database'), 1, false),
        json_encode(array($noToken[$what]['messages'], $r['messages'], $r['redirect'], $waiting(), $hasIndex()))
    );
}
$jobs = $seedJobs();
foreach (array('jobs_run' => array(), 'jobs_retry' => array('id' => (string) $jobs[0]), 'jobs_forget' => array('id' => (string) $jobs[0]), 'cache_clear' => array()) as $action => $fields) {
    $r = tools_drive($action, array(), $fields + array('x' => '1'), false);
    check(
        "$action refuses on the demo, then checks the token",
        $refusals[$action] === array($csrf, $jobsWere) && array($r['messages'], $jobState($jobs)) === array($demoAnswer, $jobsWere),
        json_encode(array($refusals[$action], $r['messages'], $jobState($jobs)))
    );
}
for ($i = 0; $i < 6; $i++) {
    seed_exec($admin, "INSERT INTO {$p}t_login_attempt (s_context, s_account, s_ip, dt_date) VALUES ('web', ?, '203.0.113.9', ?)", 'ss', array('u' . $i . '@example.test', date('Y-m-d H:i:s', time() - 60)));
}
foreach (array('login_throttle_unblock' => array('ip' => '203.0.113.9'), 'login_throttle_reset' => array('x' => '1')) as $action => $fields) {
    $r = $spam($action, $fields, false);
    check(
        "$action refuses on the demo, then checks the token",
        $throttle[$action] === array($csrf, 6) && array($r['messages'], $r['redirect'], $attempts()) === array($demoAnswer, $security, 6),
        json_encode(array($throttle[$action], $r['messages'], $r['redirect'], $attempts()))
    );
}

harness_section('Admin address allow list');

// Last: with the allow list set, this process would refuse its own admin requests.
$off = SystemEnvironment::read(true, true)['admin_ip_allow'];
define('OSC_ADMIN_IP_ALLOW', '10.0.0.0/8, 192.0.2.1');
pin('the Security tab is told how many entries OSC_ADMIN_IP_ALLOW has, or null when it is off', array(null, 2), array($off, SystemEnvironment::read(true, true)['admin_ip_allow']));

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
