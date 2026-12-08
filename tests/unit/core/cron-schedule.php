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
 * oc-includes/osclass/cron.php: each schedule's period, the CLI cron-type match and the order
 * its jobs and hooks run in, read from the queries the real jobs make.
 *
 * Needs a database (the scratch container by default).  Usage:  php tests/unit/core/cron-schedule.php
 */

define('CLI', true);
define('OSC_DEBUG_DB', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/seeds.php';

$admin = scratchdb_session('osc_cron_schedule_' . getmypid());

// Less than the 30 days the seller recount looks back.
define('CRON_LAST', date('Y-m-d 12:00:00', time() - 10 * 86400));
seed_category($admin);
foreach (Alerts::TYPES as $type) {
    seed_alert($admin, strtolower($type) . '@example.test', array('e_type' => $type, 's_search' => '{"v":2,"params":{"sPattern":"bike"}}'));
}

/** What a query is part of; a query of no listed job has no name. */
const CRON_STEPS = array(
    '/^UPDATE `oc_t_key_value` .*`s_key` = \'([A-Z]+)\'/'                     => 'claim $1',
    '/FROM `oc_t_alerts` .*e_type = \'([A-Z]+)\'/'                            => 'alerts $1',
    '/dt_pub_date > \'([^\']+)\'/'                                            => 'new listings since $1',
    '/^DELETE FROM `oc_t_latest_searches` WHERE `d_date` <= \'([^\']+)\'/'    => 'searches to $1',
    '/FROM oc_t_latest_searches GROUP BY s_search .*LIMIT (\d+), 1/'          => 'searches but $1',
    '/^DELETE FROM oc_t_rate_counter/'                                        => 'rate limits',
    '/^UPDATE oc_t_category SET i_num_items/'                                  => 'category counts',
    '/^DELETE FROM oc_t_ban_rule WHERE dt_expires/'                           => 'ban rules',
    '/dt_expiration >= \'([^\']+)\' AND dt_expiration <= \'([^\']+)\' AND fk_i_user_id/' => 'sellers from $1 to $2',
    '/^DELETE FROM `oc_t_login_attempt`/'                                     => 'sign-in attempts',
    '/^DELETE FROM oc_t_key_value WHERE dt_expires/'                          => 'key-value rows',
    '/^DELETE FROM oc_t_api_credential .*dt_revoked/'                         => 'refresh tokens',
    '/FROM oc_t_pages WHERE b_indelible/'                                     => 'sitemap',
    '/^INSERT INTO oc_t_job_queue .*\'location\.recount\'.*country/'          => 'location counts',
);

/** A time of the product as the last run, now, or seconds ago. */
$when = static fn (string $time): string => match (true) {
    $time === CRON_LAST                  => 'the last run',
    !str_contains($time, ':')            => $time,
    abs(strtotime($time) - time()) < 5   => 'now',
    default                              => (int) round((time() - strtotime($time)) / 60) * 60 . ' s ago',
};

$ran  = array();
$read = 0;
/** Add the steps of the queries made since the last call to $ran. */
$note = static function () use (&$ran, &$read, $when): void {
    $log = LogDatabase::getInstance()->messages;
    foreach (array_slice($log, $read) as $message) {
        $sql = (string) preg_replace('/\s+/', ' ', trim($message['query']));
        foreach (CRON_STEPS as $pattern => $step) {
            if (preg_match($pattern, $sql, $m) === 1) {
                $step = str_replace(array('$1', '$2'), array_map($when, array($m[1] ?? '', $m[2] ?? '')), $step);
                if (end($ran) !== $step) {
                    $ran[] = $step;
                }
                break;
            }
        }
    }
    $read = count($log);
};
foreach (array('cron_hourly', 'cron_daily', 'cron_weekly', 'cron') as $hook) {
    osc_add_hook($hook, static function () use ($hook, $note, &$ran): void {
        $note();
        $ran[] = 'hook ' . $hook;
    }, 1);
}

/** What one CLI run of cron.php does for this cron-type and latest-searches setting, when the next run was due at $next. */
$run = static function (string $cronType, string $purge, string $next = '2000-01-01 00:00:00') use ($admin, $note, &$ran): array {
    foreach (array('HOURLY', 'DAILY', 'WEEKLY') as $type) {
        seed_cron($admin, $type, CRON_LAST, $next);
    }
    osc_set_preference('purge_latest_searches', $purge);
    $_GET = array('cron-type' => $cronType);
    Params::init();
    $note();
    $ran = array();
    include LIB_PATH . 'osclass/cron.php';
    $note();

    return $ran;
};
/** How far the run that just ended moved a schedule on. */
$moved = static function (string $type): int {
    $row = Cron::getInstance()->getCronByType($type);

    return strtotime($row['d_next_exec']) - intdiv((int) strtotime($row['d_last_exec']), 60) * 60;
};
$periods = array();

harness_section('the hourly schedule');
pin('HOURLY in capitals runs the hourly jobs, the purge first, then its hook', array(
    'claim HOURLY', 'searches to 3600 s ago', 'rate limits', 'hook cron_hourly', 'hook cron',
), $run('HOURLY', 'hour'));
$periods['HOURLY'] = $moved('HOURLY');
pin('a numeric setting keeps that many searches instead', array(
    'claim HOURLY', 'searches but 1000', 'rate limits', 'hook cron_hourly', 'hook cron',
), $run('hourly', '1000'));
pin('a daily purge is not run hourly', array('claim HOURLY', 'rate limits', 'hook cron_hourly', 'hook cron'), $run('hourly', 'day'));

harness_section('the daily schedule');
pin('daily runs alerts, the day purge, the stats and prunes, then its hook', array(
    'claim DAILY', 'alerts DAILY', 'new listings since the last run', 'searches to 86400 s ago', 'category counts', 'ban rules',
    'sellers from the last run to now', 'sign-in attempts', 'key-value rows', 'refresh tokens',
    'sitemap', 'hook cron_daily', 'hook cron',
), $run('Daily', 'day'));
$periods['DAILY'] = $moved('DAILY');

harness_section('the weekly schedule');
pin('weekly runs alerts, the week purge, the location recount, then its hook', array(
    'claim WEEKLY', 'alerts WEEKLY', 'new listings since the last run', 'searches to 604800 s ago', 'location counts', 'hook cron_weekly', 'hook cron',
), $run('weekly', 'week'));
$periods['WEEKLY'] = $moved('WEEKLY');

harness_section('periods and other types');
pin('each schedule moves its next run on by its period', array('HOURLY' => 3600, 'DAILY' => 86400, 'WEEKLY' => 604800), $periods);
pin('an unknown cron-type runs only the cron hook', array('hook cron'), $run('monthly', 'hour'));

harness_section('no cron-type: only what is due');
$claims = static fn (array $ran): array => array_values(array_filter($ran, static fn (string $r): bool => str_starts_with($r, 'claim ')));
pin('every overdue schedule runs', array('claim HOURLY', 'claim DAILY', 'claim WEEKLY'), $claims($run('', 'forever')));
pin('none that is not due yet: only the cron hook', array('hook cron'), $run('', 'forever', date('Y-m-d H:i:s', time() + 3600)));

exit(harness_result());
