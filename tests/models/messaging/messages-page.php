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
 * The messages page and the contact form, posted as forms: every change checks the CSRF token
 * before anything else, the switch and the shopper rule send the visitor away, a signed-out GET
 * is remembered for after login, and the contact form checks the token, then the captcha.
 *
 * No AJAX controller is loaded here: it makes a refused token end the whole request.
 *
 * Usage:  php tests/models/messaging/messages-page.php      (standalone, own scratch database)
 *         php tests/run-models.php messages-page  (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}
ob_start();
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

use mindstellar\auth\Actor;
use mindstellar\container\Container;
use mindstellar\messaging\MessagingService;

$child = ($argv[1] ?? '') === 'captcha';
if ($child) {
    require_once __DIR__ . '/../../lib/scratchdb.php';
    $admin = scratchdb_bootstrap(scratchdb_name('osc_models_messages_page'));
    $admin->select_db(scratchdb_name('osc_models_messages_page'));
    scratchdb_register_services();
    api_admin_env();
} else {
    $admin = api_admin_boot('osc_models_messages_page');
    scratchdb_pin_site_mode($admin, 'classifieds');
}
$p = DB_TABLE_PREFIX;

$set = static function (string $key, string $value): void {
    Preference::getInstance()->replace($key, $value);
    scratchdb_forget_cache();
    osc_reset_preferences();
};
$col = static fn (string $sql) => $admin->query($sql)->fetch_row()[0];

/** The real messages controller with the template only named. */
final class PageMessages extends CWebMessages
{
    use StopsAtRedirect;

    public function doView($file)
    {
        $GLOBALS['view'] = $file;
    }
}

/**
 * One form post or page visit as $userId (null: signed out), with a good CSRF token, a bad one or none.
 *
 * @return array{redirect:string, messages:list<string>}
 */
function page_request(?int $userId, string $method, array $get, array $post, callable $make, string $token = 'good'): array
{
    test_sign_in_user($userId === null ? null : User::getInstance()->findByPrimaryKey($userId));
    $_SERVER['REMOTE_ADDR'] = '10.0.0.9';
    $GLOBALS['view']        = null;
    $done                   = test_public_request(static fn () => $make()->doModel(), $get, $method === 'POST' ? $post : null, $token);

    return array('redirect' => $done['redirect'], 'messages' => $done['messages']);
}

if ($child) {
    // A thread for this listing would show the captcha did not stop the form.
    [, , $buyer, $desk] = $argv;
    $set('captchaProvider', 'turnstile');
    $set('turnstileSiteKey', 'site-key');
    $set('turnstileSecretKey', 'secret-key');
    $answers = array();
    foreach (array('bad', 'good') as $token) {
        $r = page_request((int) $buyer, 'POST', array('page' => 'item', 'action' => 'contact_post'), array(
            'id' => (int) $desk, 'yourName' => 'Bea', 'yourEmail' => 'bea@example.test', 'message' => 'Still there?',
        ), static fn () => new class () extends CWebItem {
            use StopsAtRedirect;
        }, $token);
        $made            = (int) $col('SELECT COUNT(*) FROM ' . DB_TABLE_PREFIX . 't_conversation WHERE fk_i_item_id = ' . (int) $desk);
        $answers[$token] = $token === 'bad' ? array($r['messages'][0] ?? '', $made, count(TestMailer::$sent)) : array($r['redirect'], $r['messages'][0] ?? '', $made);
    }
    ob_end_clean();
    echo json_encode($answers), "\n";
    exit(0);
}

seed_locale($admin);
$buyer  = seed_user($admin, 'bea', 'bea@example.test');
$seller = seed_user($admin, 'sam', 'sam@example.test');
$third  = seed_user($admin, 'ola', 'ola@example.test');
$cat    = seed_category($admin);
$bike   = seed_item($admin, $cat, $seller, 'Bike');
$desk   = seed_item($admin, $cat, $seller, 'Desk');
$set('enabled_users', '1');
$set('enabled_messaging', '1');
$set('throttle_message_send', '0');
$set('throttle_message_start', '0');
$set('reg_user_can_contact', '0');

harness_reset_container();
$svc  = Container::root()->get(MessagingService::class);
$open = $svc->start($bike, 'Is it for sale?', Actor::user($buyer, '10.0.0.1'))->conversationId();
$svc->reply($open, 'Yes.', Actor::user($seller, '10.0.0.2'));
$state    = static fn (): string => json_encode(array(
    $admin->query("SELECT * FROM {$p}t_conversation WHERE pk_i_id = $open")->fetch_assoc(),
    $col("SELECT COUNT(*) FROM {$p}t_message"),
));
$messages = static fn (): PageMessages => new PageMessages();
$csrf     = 'error:' . _m('Invalid CSRF token.');

harness_section('every change checks the token first');
$posts = array(
    'send_post'    => array('body' => 'Sent with a bad token'),
    'block_post'   => array(),
    'unblock_post' => array(),
    'report_post'  => array('reason' => 'spam'),
);
foreach ($posts as $action => $fields) {
    $before = $state();
    $r      = page_request($buyer, 'POST', array('page' => 'messages', 'action' => $action), array('id' => $open) + $fields, $messages, 'bad');
    pin("$action with a bad token is refused for the token", $csrf, $r['messages'][0] ?? '');
    pin('...and changes nothing', $before, $state());
    $r = page_request($third, 'POST', array('page' => 'messages', 'action' => $action), array('id' => $open) + $fields, $messages, 'bad');
    pin('...also in a thread the visitor is not in', $csrf, $r['messages'][0] ?? '');
}
$r = page_request($buyer, 'POST', array('page' => 'messages', 'action' => 'block_post'), array('id' => $open), $messages);
pin('with the token the block is made', array(osc_messaging_thread_url($open), '1'), array($r['redirect'], $col("SELECT b_buyer_blocked FROM {$p}t_conversation WHERE pk_i_id = $open")));
$before = $state();
page_request($buyer, 'POST', array('page' => 'messages', 'action' => 'unblock_post'), array('id' => $open), $messages, 'bad');
pin('unblock with a bad token keeps the block', $before, $state());
page_request($buyer, 'POST', array('page' => 'messages', 'action' => 'unblock_post'), array('id' => $open), $messages);
pin('...and with the token lifts it', '0', $col("SELECT b_buyer_blocked FROM {$p}t_conversation WHERE pk_i_id = $open"));

harness_section('send');
$r = page_request($buyer, 'POST', array('page' => 'messages', 'action' => 'send_post'), array('id' => $open, 'body' => 'Fish & <chips>'), $messages);
pin('the reply is stored as typed', array(osc_messaging_thread_url($open), 'Fish & <chips>'), array($r['redirect'], $col("SELECT s_body FROM {$p}t_message ORDER BY pk_i_id DESC LIMIT 1")));
$set('throttle_message_send', '1');
page_request($buyer, 'POST', array('page' => 'messages', 'action' => 'send_post'), array('id' => $open, 'body' => 'One'), $messages);
$r = page_request($buyer, 'POST', array('page' => 'messages', 'action' => 'send_post'), array('id' => $open, 'body' => 'Two'), $messages);
$wordings = array_map(static fn (int $minutes): string => 'error:' . osc_message_throttle_message($minutes * 60), range(1, 60));
check('a rate limit uses the shared wording', in_array($r['messages'][0] ?? '', $wordings, true), implode('|', $r['messages']));
$set('throttle_message_send', '0');

harness_section('who may open the page');
$set('enabled_messaging', '0');
$r = page_request($buyer, 'GET', array('page' => 'messages', 'id' => $open), array(), $messages);
pin('with messages off a thread link goes to the dashboard', osc_user_dashboard_url(), $r['redirect']);
$set('enabled_messaging', '1');
unset($_COOKIE['oc_login_redirect']);
$signedOut = static fn (): CWebMessages => new class () extends CWebMessages {
};
$r         = page_request(null, 'GET', array('page' => 'messages', 'id' => $open), array(), $signedOut, 'none');
pin('a signed-out visitor goes to the login', osc_user_login_url(), $r['redirect']);
pin('...and the thread is kept for after it', osc_base_url() . 'index.php?page=messages&id=' . $open, osc_signed_redirect_verify($_COOKIE['oc_login_redirect'] ?? ''));
unset($_COOKIE['oc_login_redirect']);
page_request(null, 'POST', array('page' => 'messages', 'action' => 'send_post'), array('id' => $open, 'body' => 'x'), $signedOut, 'none');
pin('a signed-out post is not kept', '', osc_signed_redirect_verify($_COOKIE['oc_login_redirect'] ?? ''));
scratchdb_pin_site_mode($admin, 'shop');
$r = page_request($buyer, 'GET', array('page' => 'messages'), array(), $messages);
pin('in shop mode a shopper goes to the dashboard', osc_user_dashboard_url(), $r['redirect']);
scratchdb_pin_site_mode($admin, 'classifieds');

harness_section('the contact form by e-mail');
$threads = static fn (): int => (int) $col("SELECT COUNT(*) FROM {$p}t_conversation WHERE fk_i_item_id = $desk");
$contact = static fn (string $token, ?int $as = 0, string $message = 'Still there?', ?int $item = null): array => page_request($as === 0 ? $buyer : $as, 'POST', array('page' => 'item', 'action' => 'contact_post'), array(
    'id' => $item ?? $desk, 'yourName' => 'Bea', 'yourEmail' => 'bea@example.test', 'message' => $message,
), static fn () => new class () extends CWebItem {
    use StopsAtRedirect;
}, $token);
test_record_mail();
$r = $contact('good', null, '');
pin('an empty message goes back to the form', array(osc_item_url_ns($desk), 0), array($r['redirect'], count(TestMailer::$sent)));
$r = $contact('good', null);
pin('a message is sent to the seller', array(osc_item_url_ns($desk), 1), array($r['redirect'], count(TestMailer::$sent)));
$set('throttle_item_contact', '1');
$r = $contact('good', null);
pin('past the hourly limit it goes back to the form', array(osc_item_url_ns($desk), 'error:' . _m("You've sent too many messages recently. Please try again later."), 1), array($r['redirect'], $r['messages'][0] ?? '', count(TestMailer::$sent)));
$set('throttle_item_contact', '0');
$old = seed_item($admin, $cat, $seller, 'Old chair');
$admin->query("UPDATE {$p}t_item SET dt_expiration = '2001-01-01 00:00:00' WHERE pk_i_id = $old");
Session::getInstance()->_setForm('yourName', '');
$r = $contact('good', null, 'Still there?', $old);
pin(
    'an expired listing says so on the listing, with no form to fill again',
    array(osc_item_url_ns($old), 'error:' . _m("We're sorry, but the listing has expired. You can't contact the seller"), 1, ''),
    array($r['redirect'], $r['messages'][0] ?? '', count(TestMailer::$sent), Session::getInstance()->_getForm('yourName'))
);

harness_section('the contact form as a conversation');
$hooks = array();
osc_add_hook('pre_item_contact_post', static function () use (&$hooks, $threads): void {
    $hooks[] = 'pre:' . $threads();
});
osc_add_hook('post_item_contact_post', static function () use (&$hooks, $threads): void {
    $hooks[] = 'post:' . $threads();
});
$r = $contact('good', 0, '');
pin('an empty message goes back to the form with no thread', array(osc_item_url_ns($desk), 0), array($r['redirect'], $threads()));
pin('...and both contact hooks still ran', array('pre:0', 'post:0'), $hooks);
$hooks = array();
$r     = $contact('good');
pin('a message starts the thread', osc_messaging_thread_url((int) $col("SELECT pk_i_id FROM {$p}t_conversation WHERE fk_i_item_id = $desk")), $r['redirect']);
pin('...the first hook before it, the second after', array('pre:0', 'post:1'), $hooks);
$set('throttle_message_start', '1');
$contact('good', 0, 'Still there?', seed_item($admin, $cat, $seller, 'Lamp'));
$rug   = seed_item($admin, $cat, $seller, 'Rug');
$hooks = array();
$r     = $contact('good', 0, 'Still there?', $rug);
pin('past the hourly limit it goes back to the form', osc_item_url_ns($rug), $r['redirect']);
check('...with the shared wording', in_array($r['messages'][0] ?? '', $wordings, true), implode('|', $r['messages']));
pin('...and the second hook still ran', 2, count($hooks));
$set('throttle_message_start', '0');

harness_section('the contact form checks the token, then the captcha');
// The captcha provider is read once a process, so the captcha half runs in a process of its own.
$shelf = seed_item($admin, $cat, $seller, 'Shelf');
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' captcha ' . (int) $buyer . ' ' . $shelf . ' 2>&1', $out);
$captcha = json_decode((string) end($out), true) ?: array();
pin('a bad token with no captcha answer is refused for the token', array($csrf, 0, 0), $captcha['bad'] ?? $out);
pin(
    'with the token, a missing captcha answer goes back to the form before any thread starts',
    array(osc_item_url_ns($shelf), 'error:' . \mindstellar\security\Captcha::failMessage(), 0),
    $captcha['good'] ?? $out
);

$result = harness_result();
ob_end_flush();
exit($result);
