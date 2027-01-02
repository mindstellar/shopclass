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
 * The admin Messages screen against a real database: the Held and Reported tabs, Release,
 * Remove, Close and Clear, the demo refusal, and both templates drawn.
 *
 * Usage:  php tests/models/messaging/messaging-admin-screen.php      (standalone, own scratch database)
 *         php tests/run-models.php messaging-admin-screen  (as part of the suite)
 */

// The runner has OC_ADMIN already, and starts this file in a process of its own.
defined('MODELS_RUNNER') || define('OC_ADMIN', true);
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

use mindstellar\auth\Actor;
use mindstellar\container\Container;
use mindstellar\event\DispatcherInterface;
use mindstellar\messaging\event\MessageSending;
use mindstellar\messaging\MessagingService;

$admin = api_admin_boot('osc_models_messaging_admin_screen');
$p = DB_TABLE_PREFIX;

$set = static function (string $key, string $value): void {
    Preference::getInstance()->replace($key, $value);
    scratchdb_forget_cache();
    osc_reset_preferences();
};
$col = static fn (string $sql) => $admin->query($sql)->fetch_row()[0];

seed_locale($admin);
$buyer  = seed_user($admin, 'bea', 'bea@example.test');
$seller = seed_user($admin, 'sam', 'sam@example.test');
$cat    = seed_category($admin);
$bike   = seed_item($admin, $cat, $seller, 'Bike');
$lamp   = seed_item($admin, $cat, $seller, 'Lamp');
$desk   = seed_item($admin, $cat, $seller, 'Desk');
$set('enabled_users', '1');
$set('enabled_messaging', '1');
$set('throttle_message_send', '0');
$set('throttle_message_start', '0');
$set('version', OSCLASS_VERSION);
$set('admin_theme', 'modern');
require_once __DIR__ . '/../../lib/admin-shell.php';
$boss = api_admin_seed_admin($admin, 'boss');
$mod  = api_admin_seed_admin($admin, 'mod', true);
test_sign_in_admin($boss);

/** One request to the screen: what test_request() returns. */
function drive(string $action, array $query = array(), bool $token = true): array
{
    return test_admin_request(static fn () => (new class () extends CAdminMessages {
        use StopsAtRedirect;
    })->doModel(), 'messages', $action, array(), $query, $token);
}

harness_reset_container();
$c      = Container::root();
$svc    = $c->get(MessagingService::class);
$events = $c->get(DispatcherInterface::class);
$hold   = static function (MessageSending $e): void {
    $e->hold('test');
};
$events->listen(MessageSending::class, $hold);
$held = $svc->start($bike, "Cheap <b>bike</b>?\nTomorrow", Actor::user($buyer, '10.0.0.1'));
$spare = $svc->start($lamp, 'Is the lamp new?', Actor::user($buyer, '10.0.0.1'));
$events->remove(MessageSending::class, $hold);
$sent = $svc->start($desk, 'Hello again', Actor::user($buyer, '10.0.0.1'));
$svc->report($sent->conversationId(), 'spam', Actor::user($seller, '10.0.0.2'));
$home  = 'http://localhost/oc-admin/index.php';
$state = static fn (string $table, int $id): string => (string) $col("SELECT s_state FROM {$p}t_$table WHERE pk_i_id = $id");
$admin->query("UPDATE {$p}t_user SET s_name = 'Bea <i>B</i>', s_email = 'bea+shop@example.test' WHERE pk_i_id = $buyer");
$admin->query("UPDATE {$p}t_item_description SET s_title = 'Bike <b>new</b>' WHERE fk_i_item_id = $bike");

harness_section('Held tab');
$r = drive('');
check('it draws', $r['html'] !== '');
check('it lists the message escaped', strpos($r['html'], 'Cheap &lt;b&gt;bike&lt;/b&gt;?') !== false && strpos($r['html'], '<b>bike</b>') === false);
check('it links the sender to the user editor', strpos($r['html'], 'page=users&amp;action=edit&amp;id=' . $buyer) !== false);
check('it links the listing to the admin editor', strpos($r['html'], 'page=items&amp;action=item_edit&amp;id=' . $bike) !== false);
check('it offers Ban sender with the address', strpos($r['html'], 'action=create_ban_rule&amp;email=bea%2Bshop%40example.test') !== false);
check('the sender name and the listing title are escaped', str_contains($r['html'], 'Bea &lt;i&gt;B&lt;/i&gt;') && str_contains($r['html'], 'Bike &lt;b&gt;new&lt;/b&gt;')
    && !str_contains($r['html'], '<i>B</i>') && !str_contains($r['html'], '<b>new</b>'));
check('both tabs carry a count', strpos($r['html'], 'Held') !== false && strpos($r['html'], 'Reported') !== false);
$r = test_admin_request(static fn () => (new class () extends CAdminUsers {
    use StopsAtRedirect;
})->doModel(), 'users', 'create_ban_rule', array(), array('email' => 'bea+shop@example.test'));
check('the new ban rule form takes the address from the link', str_contains($r['html'], 'value="bea+shop@example.test"'), substr($r['html'], 0, 200));

harness_section('Reported tab and thread');
$r = drive('reported');
check('it lists the reported thread with its reason', strpos($r['html'], 'Spam') !== false && strpos($r['html'], 'sam') !== false);
$r = drive('thread', array('id' => $sent->conversationId()));
check('the thread shows every message and the Close button', strpos($r['html'], 'Hello again') !== false && strpos($r['html'], 'closeModal') !== false);
$r = drive('thread', array('id' => 999999));
check('a missing thread flashes and goes back', $r['redirect'] !== '' && $r['messages'] !== array());

harness_section('every change checks the token first');
$before = $col("SELECT GROUP_CONCAT(s_state ORDER BY pk_i_id) FROM {$p}t_message") . '/' . $col("SELECT GROUP_CONCAT(s_state ORDER BY pk_i_id) FROM {$p}t_conversation");
$changes = array('release_post' => $held->messageId(), 'remove_post' => $spare->messageId(), 'close_post' => $sent->conversationId(), 'clear_post' => $sent->conversationId(), 'release_post ' => 999999);
foreach ($changes as $action => $id) {
    $r = drive(trim($action), array('id' => $id), false);
    pin(trim($action) . ($id === 999999 ? ' of a missing message' : '') . ' without a token is refused for it', array('error:Probable invalid request.'), $r['messages']);
}
pin('...and nothing changed', $before, $col("SELECT GROUP_CONCAT(s_state ORDER BY pk_i_id) FROM {$p}t_message") . '/' . $col("SELECT GROUP_CONCAT(s_state ORDER BY pk_i_id) FROM {$p}t_conversation"));

harness_section('changes');
$r = drive('release_post', array('id' => $held->messageId()));
pin('Release sends the message and opens the thread', array('sent', 'open'), array($state('message', $held->messageId()), $state('conversation', $held->conversationId())));
check('it flashes ok and goes back to Held', $r['messages'] !== array() && strpos($r['messages'][0], 'ok:') === 0 && $r['redirect'] === $home . '?page=messages');
$r = drive('release_post', array('id' => $held->messageId()));
check('releasing twice flashes an error', strpos($r['messages'][0] ?? '', 'error:') === 0);
$r = drive('remove_post', array('id' => $spare->messageId()));
pin('Remove drops the message and closes a lone held thread', array('removed', 'closed'), array($state('message', $spare->messageId()), $state('conversation', $spare->conversationId())));
$r = drive('clear_post', array('id' => $sent->conversationId()));
pin('Clear opens the thread again', 'open', $state('conversation', $sent->conversationId()));
$svc->report($sent->conversationId(), 'scam', Actor::user($seller, '10.0.0.2'));
$r = drive('close_post', array('id' => $sent->conversationId()));
pin('Close closes the thread', 'closed', $state('conversation', $sent->conversationId()));
pin('and returns to the Reported tab', $home . '?page=messages&action=reported', $r['redirect']);
$r = drive('close_post', array('id' => $sent->conversationId()));
check('closing a thread that is not reported flashes an error', strpos($r['messages'][0] ?? '', 'error:') === 0);

harness_section('empty tabs');
$r = drive('');
check('Held says so when empty', strpos($r['html'], 'No held messages') !== false);

harness_section('Settings tab');
$r = drive('settings');
check('it draws the message rules', strpos($r['html'], 'field-message_max_links') !== false
    && strpos($r['html'], 'field-message_report_days') !== false);
check('the form saves on this page', strpos($r['html'], 'name="page" value="messages"') !== false && strpos($r['html'], 'value="settings_post"') !== false);
check('the tab row has Settings, current', strpos($r['html'], 'page=messages&amp;action=settings" class="is-active"') !== false);
check('the report help points at Users, Ban rules', strpos($r['html'], 'Users → Ban rules') !== false && strpos($r['html'], 'Security → Ban rules') === false);
$r = drive('settings_post', array('message_max_links' => '3', 'message_max_length' => '100', 'message_report_link' => '1', 'message_report_days' => '5'));
pin('a save stores the rules, says so and comes back here',
    array('3', '5', array('ok:Message settings have been updated'), $home . '?page=messages&action=settings'),
    array((string) $col("SELECT s_value FROM {$p}t_preference WHERE s_name = 'message_max_links'"), (string) $col("SELECT s_value FROM {$p}t_preference WHERE s_name = 'message_report_days'"), $r['messages'], $r['redirect']));
$r = drive('messages_post', array('message_max_links' => '2', 'message_max_length' => '100', 'message_report_link' => '1', 'message_report_days' => '5'));
pin('the old messages_post action still saves', array('2', $home . '?page=messages&action=settings'),
    array((string) $col("SELECT s_value FROM {$p}t_preference WHERE s_name = 'message_max_links'"), $r['redirect']));
test_sign_in_admin($mod);
$r = drive('settings');
pin('a moderator is sent away from Settings', array('', 'http://localhost/oc-admin/'), array($r['html'], $r['redirect']));
$r = drive('');
check('and sees no Settings tab', strpos($r['html'], 'action=settings') === false);
$menu = html_of(static function (): void {
    $menu = new AdminMenu();
    $menu->init();
    $menu->renderAdminMenu();
});
check('the Messages entry is in a moderator\'s menu', str_contains($menu, '?page=messages'), $menu);
check('the menu markup carries no HTML comment', !str_contains($menu, '<!--'));
test_sign_in_admin($boss);

$r = drive('settings_post', array('message_max_links' => '9'), false);
pin('saving the message rules without a token is refused', array($home, array('error:Probable invalid request.'), '2'),
    array($r['redirect'], $r['messages'], (string) $col("SELECT s_value FROM {$p}t_preference WHERE s_name = 'message_max_links'")));

harness_section('demo site');
define('DEMO', true);
$r = drive('remove_post', array('id' => $held->messageId()));
check('an admin gets the demo refusal', strpos($r['messages'][0] ?? '', 'error:This action cannot be done because it is a demo site') === 0, implode('|', $r['messages']));

exit(harness_result());
