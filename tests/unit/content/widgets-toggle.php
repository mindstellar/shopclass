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
 * The widgets screen's eye: widget_toggle_post flips the reserved _enabled key of a typed row,
 * needs the CSRF check, skips legacy rows, and lets a moderator hide a normal row but not
 * a super_admin one.
 *
 * DB-backed.  Usage:  php tests/unit/content/widgets-toggle.php
 */

// Buffered from the start, so the JSON answers can still set their status code.
ob_start();

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/customiser-kit.php';

define('SCRATCH', scratchdb_name('osc_widgets_toggle'));

$admin = scratchdb_session(SCRATCH);
customiser_kit_declare();

use mindstellar\widgets\WidgetStore;

$table  = DB_TABLE_PREFIX . 't_widget';
$adminA = seed_admin($admin, 'ada');
osc_set_preference('version', OSCLASS_VERSION);
osc_set_preference('theme', 'aisle');
test_sign_in_admin($adminA);
$moderator = seed_admin($admin, 'mo', array('b_moderator' => 1));
// A moderator reaches the appearance screen only when a plugin opens it to them.
osc_add_filter('moderator_access', static fn (array $pages): array => array_merge($pages, array('appearance')));

osc_register_widget('test.secret', array(
    'label'      => 'Secret',
    'capability' => 'super_admin',
    'fields'     => array(array('name' => 'text', 'label' => 'Text', 'type' => 'text')),
    'render'     => static function () {
        echo '<secret>';
    },
));

/** One admin request to the appearance controller; the JSON it answered and its status. */
function drive(string $action, array $post = array()): array
{
    $_FILES = array();
    unset($GLOBALS['osc_page_cache_purge']);
    $r = test_admin_request(static function (): void {
        (new class () extends CAdminAppearance {
            use StopsAtRedirect;
        })->doModel();
    }, 'appearance', $action, $post);

    return array('status' => $r['status'], 'json' => json_decode($r['html'], true), 'redirect' => $r['redirect'], 'purges' => $GLOBALS['osc_page_cache_purge'] ?? array());
}

$add = static fn (string $type, string $config): int => WidgetStore::add(array('s_location' => 'home', 'e_kind' => 'html', 's_description' => 'W', 's_content' => '', 's_type' => $type, 's_config' => $config, 'i_order' => 0));
$cfg = static fn (int $id): string => (string) WidgetStore::find($id)['s_config'];
$render = static function (int $id): string {
    ob_start();
    osc_render_widget(WidgetStore::find($id));

    return (string) ob_get_clean();
};

harness_section('widget_toggle_post');

$id = $add('aisle.promise', '{"text":"a"}');
$r = drive('widget_toggle_post', array('id' => (string) $id));
pin('a visible row is hidden', array(200, 0, false), array($r['status'], $r['json']['error'] ?? null, $r['json']['enabled'] ?? null));
pin('...and stored', '{"text":"a","_enabled":false}', $cfg($id));
pin('...and renders nothing', '', $render($id));
pin('...and the page cache was purged', array('widget'), $r['purges']);
// In its own process, because the real check ends the request.
$refused = shell_exec(implode(' ', array_map('escapeshellarg', array(PHP_BINARY, __DIR__ . '/../../lib/page-blocks-refused-child.php', SCRATCH, (string) $adminA, 'appearance', 'widget_toggle_post', (string) $id))) . ' 2>&1');
pin('without the token it is refused and the row stays', array('Probable invalid request.', '{"text":"a","_enabled":false}'), array(json_decode((string) $refused, true)['msg'] ?? $refused, $cfg($id)));
test_sign_in_admin(0);
$r = drive('widget_toggle_post', array('id' => (string) $id));
pin('a visitor who is not signed in is sent to the login and changes nothing', array('http://localhost/oc-admin/index.php?page=login', '{"text":"a","_enabled":false}'), array($r['redirect'], $cfg($id)));
test_sign_in_admin($adminA);
$r = drive('widget_toggle_post', array('id' => (string) $id));
pin('a second toggle shows it again', true, $r['json']['enabled'] ?? null);
pin('...and the config is as before hiding', '{"text":"a"}', $cfg($id));
check('...and renders', $render($id) !== '');

$legacy = WidgetStore::add(array('s_location' => 'home', 'e_kind' => 'html', 's_description' => 'Raw', 's_content' => '<p>x</p>', 'i_order' => 1));
pin('a legacy row is refused', 404, drive('widget_toggle_post', array('id' => (string) $legacy))['status']);
pin('...and left alone', '', $cfg($legacy));
pin('an unknown id is refused', 404, drive('widget_toggle_post', array('id' => '999999'))['status']);

harness_section('moderators');

$secret = $add('test.secret', '{"text":"s"}');
test_sign_in_admin($moderator, moderator: true);
pin('a moderator can hide a normal row', 200, drive('widget_toggle_post', array('id' => (string) $id))['status']);
pin('...but not a super_admin row', 403, drive('widget_toggle_post', array('id' => (string) $secret))['status']);
pin('...which stays as it was', '{"text":"s"}', $cfg($secret));
test_sign_in_admin($adminA);
pin('an administrator can hide a super_admin row', 200, drive('widget_toggle_post', array('id' => (string) $secret))['status']);

$code = harness_result();
ob_end_flush();
exit($code);
