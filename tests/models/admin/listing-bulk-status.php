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
 * The status bulk actions on Manage listings, sent the way the browser sends the form: the
 * fields are read from the rendered page, one row ticked and one action chosen.
 *
 * Usage:  php tests/models/admin/listing-bulk-status.php     (standalone, own scratch database)
 *         php tests/run-models.php listing-bulk-status        (as part of the suite)
 */

defined('MODELS_RUNNER') || define('OC_ADMIN', true);
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

$admin = api_admin_boot('osc_models_listing_bulk');
$p     = DB_TABLE_PREFIX;
$en    = seed_locale($admin);
seed_currency($admin);
seed_country($admin, 'US', 'United States');
$cat    = seed_category($admin, 'Cars', null, $en);
$seller = seed_user($admin, 'sue', 'sue@example.test');
$admin->query("DELETE FROM {$p}t_admin");
$bossId = api_admin_seed_admin($admin, 'boss');
foreach (['language' => 'en_US', 'currency' => 'USD', 'version' => OSCLASS_VERSION, 'admin_theme' => 'modern'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
$_SERVER['REMOTE_ADDR'] = '192.0.2.74';
require_once __DIR__ . '/../../lib/admin-shell.php';
test_sign_in_admin($bossId);

$items = static fn () => (new class () extends CAdminItems {
    use StopsAtRedirect;
})->doModel();
$_SERVER['HTTP_REFERER'] = osc_admin_base_url(true) . '?page=items';

/**
 * The fields the browser posts for #datatablesForm with $id ticked and $action chosen,
 * including the controls outside the form that name it with form="datatablesForm".
 *
 * @return array<string,mixed>
 */
$formFields = static function (string $html, int $id, string $action): array {
    $doc = new DOMDocument();
    @$doc->loadHTML($html);
    $xp   = new DOMXPath($doc);
    $form = "//form[@id='datatablesForm']";
    $post = [];
    foreach ($xp->query("$form//input[@name] | //*[@form='datatablesForm'][@name]") as $el) {
        /** @var DOMElement $el */
        $name = $el->getAttribute('name');
        if ($el->tagName === 'select') {
            $values = array_map(static fn (DOMElement $o) => $o->getAttribute('value'), iterator_to_array($el->getElementsByTagName('option')));
            check("the $name select offers $action", in_array($action, $values, true));
            $post[$name] = $action;
            continue;
        }
        if ($el->getAttribute('type') === 'checkbox') {
            if ($el->getAttribute('value') === (string) $id && $name === 'id[]') {
                $post['id'][] = (string) $id;
            }
            continue;
        }
        $post[$name] = $el->getAttribute('value');
    }

    return $post;
};

$flags = static fn (int $id): array => array_map('intval', $admin->query("SELECT b_enabled, b_active, b_spam FROM {$p}t_item WHERE pk_i_id = $id")->fetch_assoc());

$cases = [
    'enable_all'     => [['enabled' => 0, 'active' => 1], 'b_enabled', 1, 'ok:1 listing is live now'],
    'disable_all'    => [['enabled' => 1, 'active' => 1], 'b_enabled', 0, 'ok:1 listing has been blocked'],
    'activate_all'   => [['enabled' => 1, 'active' => 0], 'b_active', 1, 'ok:1 listing has been activated'],
    'deactivate_all' => [['enabled' => 1, 'active' => 1], 'b_active', 0, 'ok:1 listing has been deactivated'],
    'spam_all'       => [['enabled' => 1, 'active' => 1], 'b_spam', 1, 'ok:1 listing has been marked as spam'],
];
$ids = [];
foreach ($cases as $action => [$seed]) {
    $ids[$action] = seed_item($admin, $cat, $seller, 'Bulk ' . $action, active: $seed['active'], enabled: $seed['enabled']);
}
// The page declares functions, so it can be drawn once per run.
$page = test_admin_request($items, 'items', '', [], ['iDisplayLength' => '100']);
foreach ($cases as $action => [, $column, $want, $message]) {
    harness_section($action);
    $id = $ids[$action];
    check('the listing is on the page', str_contains($page['html'], 'Bulk ' . $action));
    $post = $formFields($page['html'], $id, $action);
    pin('the form posts the bulk action to the items page', ['items', 'bulk_actions', [(string) $id]], [$post['page'] ?? null, $post['action'] ?? null, $post['id'] ?? null]);
    $r = test_admin_request($items, (string) $post['page'], (string) $post['action'], $post);
    pin("$action says what it did", [$message], $r['messages']);
    pin("$action sets $column", $want, $flags($id)[$column]);
}

harness_section('a listing that is gone');
$r = test_admin_request($items, 'items', 'bulk_actions', ['bulk_actions' => 'enable_all', 'id' => ['999999999']]);
pin('the admin reads that none is live', ['ok:0 listings are live now'], $r['messages']);

harness_section('disable_all on live and waiting listings');
$live    = seed_item($admin, $cat, $seller, 'Mixed live');
$waiting = seed_item($admin, $cat, $seller, 'Mixed waiting', enabled: 0);
\mindstellar\moderation\ListingApproval::await($waiting);
$r = test_admin_request($items, 'items', 'bulk_actions', ['page' => 'items', 'action' => 'bulk_actions', 'bulk_actions' => 'disable_all', 'id' => [(string) $live, (string) $waiting]]);
pin('both are blocked and counted', ['ok:2 listings have been blocked'], $r['messages']);
pin('the waiting one waits no more', [0, null], [$flags($live)['b_enabled'], \mindstellar\moderation\ListingApproval::why($waiting)]);

harness_section('enable_all on listings that cannot go live');
$closed  = seed_category($admin, 'Closed', null, $en, 0);
$plain   = seed_item($admin, $cat, $seller, 'Blocked', enabled: 0);
$inOff   = seed_item($admin, $closed, $seller, 'Blocked in an off category', enabled: 0);
$ofGone  = seed_item($admin, $cat, seed_user($admin, 'gone', 'gone@example.test', 1, 0), 'Blocked, of a blocked owner', enabled: 0);
foreach ([$inOff, $ofGone] as $id) {
    \mindstellar\listing\ListingOffReasons::block($id);
}
$r = test_admin_request($items, 'items', 'bulk_actions', ['page' => 'items', 'action' => 'bulk_actions', 'bulk_actions' => 'enable_all', 'id' => [(string) $plain, (string) $inOff, (string) $ofGone]]);
pin('the message counts the ones that went live apart from the ones that stay off', ['ok:1 listing is live now', 'warning:2 listings stay off: the status of each says why.'], $r['messages']);
pin('and that is what happened', [1, 0, 0], [$flags($plain)['b_enabled'], $flags($inOff)['b_enabled'], $flags($ofGone)['b_enabled']]);
\mindstellar\listing\ListingOffReasons::block($ofGone);
$r = test_admin_request($items, 'items', 'status', ['page' => 'items', 'action' => 'status', 'id' => (string) $ofGone, 'value' => 'ENABLE']);
pin('one Unblock says the owner\'s account is not active', ['warning:The listing stays off: the owner\'s account is not active.'], $r['messages']);

harness_section('one Block, Unblock or Approve says the result');
$status = static fn (int $id, string $value): array => test_admin_request($items, 'items', 'status', ['page' => 'items', 'action' => 'status', 'id' => (string) $id, 'value' => $value])['messages'];
$queue = static function (string $title, int $category) use ($admin, $seller): int {
    $id = seed_item($admin, $category, $seller, $title, enabled: 0);
    \mindstellar\moderation\ListingApproval::await($id);

    return $id;
};
$one = seed_item($admin, $cat, $seller, 'One');
pin('Block', ['ok:The listing has been blocked'], $status($one, 'DISABLE'));
pin('Unblock', ['ok:The listing is live now'], $status($one, 'ENABLE'));
pin('Approve', ['ok:The listing is live now'], $status($queue('Waits', $cat), 'ENABLE'));
pin('Approve while its category is off', ['warning:The listing stays off: its category is switched off.'], $status($queue('Waits in an off category', $closed), 'ENABLE'));
$spam = $queue('Waits and is spam', $cat);
$admin->query("UPDATE {$p}t_item SET b_spam = 1 WHERE pk_i_id = $spam");
pin('Approve of a spam listing', ['warning:The listing stays off: it is marked as spam.'], $status($spam, 'ENABLE'));
pin('Unblock of an inactive listing', ['warning:The listing stays off: it is inactive.'], $status(seed_item($admin, $cat, $seller, 'Idle', active: 0, enabled: 0), 'ENABLE'));
$ended = seed_item($admin, $cat, $seller, 'Ended', enabled: 0);
$admin->query("UPDATE {$p}t_item SET dt_expiration = '2020-01-01 00:00:00' WHERE pk_i_id = $ended");
pin('Unblock of an expired listing', ['warning:The listing stays off: it has expired.'], $status($ended, 'ENABLE'));
$blocked = [seed_item($admin, $cat, $seller, 'B1', enabled: 0), seed_item($admin, $cat, $seller, 'B2', enabled: 0)];
$r = test_admin_request($items, 'items', 'bulk_actions', ['page' => 'items', 'action' => 'bulk_actions', 'bulk_actions' => 'enable_all', 'id' => array_map('strval', [...$blocked, $queue('W1', $cat), $queue('W2', $closed)])]);
pin('a mixed bulk counts the live ones and the ones that stay off', ['ok:3 listings are live now', 'warning:1 listing stays off: its status says why.'], $r['messages']);

$comments = static fn () => (new class () extends CAdminItemComments {
    use StopsAtRedirect;
})->doModel();
$comment = (string) seed_comment($admin, $one);
foreach (['DISABLE' => 'blocked', 'ENABLE' => 'unblocked'] as $value => $word) {
    pin("a comment is $word", ["ok:The comment has been $word"], test_admin_request($comments, 'comments', 'status', ['page' => 'comments', 'action' => 'status', 'id' => $comment, 'value' => $value])['messages']);
}

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}

/* file end: ./tests/models/admin/listing-bulk-status.php */
