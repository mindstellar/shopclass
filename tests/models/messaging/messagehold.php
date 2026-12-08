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
 * MessageHold: mail to a member leaves only from a confirmed address. A guest's message
 * waits in the job queue until the link mailed to them is used, once.
 *
 * Usage:  php tests/models/messaging/messagehold.php          (standalone, own scratch database)
 *         php tests/run-models.php messagehold      (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/mail-recorder.php';

$admin = scratchdb_session('osc_models_messagehold');

$messages = static function (): array {
    return array_column(Session::getInstance()->_getMessage('pubMessages') ?: array(), 'msg');
};
/** The mails with the confirm link, not those to the member. */
$confirmMails = static function (): array {
    return array_values(array_filter(TestMailer::$sent, static fn (array $mail): bool => str_contains($mail['body'], 'action=confirm')));
};
test_record_mail();

use mindstellar\security\MessageHold;
use mindstellar\security\SignedPayload;

$jobs = static function () use ($admin): int {
    return (int) $admin->query(
        'SELECT COUNT(*) c FROM ' . DB_TABLE_PREFIX . "t_job_queue WHERE s_type = '" . MessageHold::JOB . "'"
    )->fetch_assoc()['c'];
};
$sent = array();
osc_add_hook('hook_email_contact_user', static function ($id, $email, $name, $phone, $message) use (&$sent) {
    $sent[] = array($id, $email, $message);
});
$memberId = seed_user($admin, 'member', 'member@example.test');
$args     = array(
    'id'          => $memberId,
    'yourEmail'   => 'guest@example.test',
    'yourName'    => 'Guest',
    'phoneNumber' => '',
    'message'     => 'Is it still for sale?',
);

harness_section('MessageHold: who counts as confirmed');

pin('nobody without an address', false, MessageHold::verified(''));
pin('a guest with no trust cookie is not', false, MessageHold::verified('guest@example.test'));
$_COOKIE['osc_msg_trust'] = SignedPayload::pack('message-trust', array('h' => hash('sha256', 'other@example.test')), 60);
pin('a trust cookie for another address does not count', false, MessageHold::verified('guest@example.test'));
$_COOKIE['osc_msg_trust'] = 'forged.cookie';
pin('a forged cookie does not count', false, MessageHold::verified('guest@example.test'));
unset($_COOKIE['osc_msg_trust']);

harness_section('MessageHold: a guest message waits');

pin('it is not sent', false, MessageHold::deliver('user_contact', 'Guest@Example.test', $args));
pin('the member got nothing', array(), $sent);
pin('one message waits in the queue', 1, $jobs());
pin('one confirm mail went to the typed address', 'Guest@Example.test', $confirmMails()[0]['to'] ?? null);
check(
    'the confirm mail carries the link and none of the typed text',
    strpos((string) ($confirmMails()[0]['body'] ?? ''), 'action=confirm') !== false
    && strpos((string) ($confirmMails()[0]['body'] ?? ''), 'still for sale') === false
);

$heldId = static function () use ($admin): int {
    return (int) $admin->query(
        'SELECT MAX(pk_i_id) i FROM ' . DB_TABLE_PREFIX . "t_job_queue WHERE s_type = '" . MessageHold::JOB . "'"
    )->fetch_assoc()['i'];
};
$tokenOf = static function (string $url): string {
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

    return (string) ($q['t'] ?? '');
};
$firstId = $heldId();
pin(
    'the first message says to check the inbox',
    'Check your inbox at Guest@Example.test. A message is sent only when you click the link we e-mailed.',
    $messages()[array_key_last($messages())]
);

harness_section('MessageHold: a second message from the same address');

MessageHold::deliver('user_contact', 'guest@example.test', array('message' => 'Second try') + $args);
pin('does not queue a second job', 1, $jobs());
pin('the waiting job keeps its id', $firstId, $heldId());
pin(
    'and now holds the newer text',
    'Second try',
    MessageHold::preview($tokenOf(MessageHold::confirmUrl($firstId, 'guest@example.test')))['message'] ?? null
);
pin('within the cooldown no second confirm mail', 1, count($confirmMails()));
pin(
    'and the notice says the earlier link still works',
    'We already e-mailed a link to guest@example.test. That link still works and sends your latest message.',
    $messages()[array_key_last($messages())]
);

// The cooldown has passed.
$admin->query('DELETE FROM ' . DB_TABLE_PREFIX . "t_key_value WHERE s_group = '" . MessageHold::COOLDOWN_GROUP . "'");
$args['message'] = 'Third try';
MessageHold::deliver('user_contact', 'guest@example.test', $args);
pin('a later message still keeps one job', 1, $jobs());
pin('after the cooldown the link is mailed again', 2, count($confirmMails()));
check(
    'and that mail carries the link',
    strpos((string) ($confirmMails()[1]['body'] ?? ''), 'action=confirm') !== false
);

harness_section('MessageHold: the link sends it, once');

$token = $tokenOf(MessageHold::confirmUrl($heldId(), 'guest@example.test'));
pin('the link page shows the latest text', 'Third try', MessageHold::preview($token)['message'] ?? null);
pin('and who it goes to', 'member', MessageHold::preview($token)['to'] ?? null);
pin('a forged link shows nothing', null, MessageHold::preview('forged.token'));
pin('a forged link is refused', 'invalid', MessageHold::confirm('forged.token'));
pin(
    'a link naming another address takes nothing',
    'gone',
    MessageHold::confirm($tokenOf(MessageHold::confirmUrl($heldId(), 'someone@else.test')))
);
pin('and leaves the message waiting', 1, $jobs());
pin('the link sends the message', 'done', MessageHold::confirm($token));
pin('the member got the latest message', array(array($memberId, 'guest@example.test', 'Third try')), $sent);
pin('the queue is empty again', 0, $jobs());
pin('the same link again sends nothing', 'gone', MessageHold::confirm($token));
pin('still one mail to the member', 1, count($sent));

harness_section('MessageHold: a confirmed browser sends at once');

pin('the address is now confirmed here', true, MessageHold::verified('GUEST@example.test'));
pin('the next message goes straight out', true, MessageHold::deliver('user_contact', 'guest@example.test', $args));
pin('the member got it', 2, count($sent));
pin('no new confirm mail', 2, count($confirmMails()));

harness_section('MessageHold: a message for a member who is gone');

unset($_COOKIE['osc_msg_trust']);
$goneId = seed_user($admin, 'gone', 'gone@example.test', 1, 0);
MessageHold::deliver('user_contact', 'late@example.test', array('id' => $goneId) + $args);
pin('is dropped, not sent', 'failed', MessageHold::confirm($tokenOf(MessageHold::confirmUrl($heldId(), 'late@example.test'))));
pin('the member got nothing more', 2, count($sent));

harness_section('MessageHold: someone who never wrote it deletes it');

unset($_COOKIE['osc_msg_trust']);
$before = count($sent);
MessageHold::deliver('user_contact', 'framed@example.test', array('message' => 'Planted text') + $args);
$planted = $tokenOf(MessageHold::confirmUrl($heldId(), 'framed@example.test'));
pin('the owner sees the planted text', 'Planted text', MessageHold::preview($planted)['message'] ?? null);
pin('deleting it succeeds', 'done', MessageHold::confirm($planted, true));
pin('nothing was sent', $before, count($sent));
pin('the browser is not trusted for that address', false, MessageHold::verified('framed@example.test'));
pin('the link is used up', 'gone', MessageHold::confirm($planted));

harness_section('MessageHold: a confirm mail that fails');

unset($_COOKIE['osc_msg_trust']);
TestMailer::$down = true;
set_error_handler(static fn () => true, E_USER_WARNING);
MessageHold::deliver('user_contact', 'down@example.test', $args);
restore_error_handler();
TestMailer::$down = false;
pin(
    'shows an error, not the inbox notice',
    array('We could not send the confirmation e-mail. Please try again later.'),
    array_slice($messages(), -1)
);
$mails = count($confirmMails());
MessageHold::deliver('user_contact', 'down@example.test', $args);
pin('a retry mails the link at once', $mails + 1, count($confirmMails()));

harness_section('MessageHold: guest confirmation switched off');

unset($_COOKIE['osc_msg_trust']);
$guestDefault = osc_guest_message_confirm();
pin('confirmation is on until it is saved off', true, $guestDefault);
$offBefore = array(count($sent), $jobs(), count($confirmMails()));
osc_set_preference('guest_message_confirm', '0', 'osclass', 'BOOLEAN');
osc_reset_preferences();
pin('the helper reads off', false, osc_guest_message_confirm());
pin('a guest user message is sent at once', true, MessageHold::deliver('user_contact', 'nobody@example.test', array('message' => 'Straight out') + $args));
pin('the member got it', $offBefore[0] + 1, count($sent));
pin('no job was held', $offBefore[1], $jobs());
pin('no confirm mail went out', $offBefore[2], count($confirmMails()));
pin(
    'a guest message to the site is sent at once too',
    true,
    MessageHold::deliver('site_contact', 'nobody@example.test', array('params' => array('to' => 'owner@example.test', 'subject' => 'Hi', 'body' => 'Hello')))
);
pin('and held nothing', $offBefore[1], $jobs());
pin('a file from a guest is allowed', null, MessageHold::attachmentError('nobody@example.test', array('path' => '/x')));
pin('a refused file is still refused', true, MessageHold::attachmentError('nobody@example.test', false) !== null);
pin('sharing a listing still waits: it mails any address the visitor types', false, MessageHold::deliver('send_friend', 'sharer@example.test', $args));
pin('the share is held', $offBefore[1] + 1, $jobs());
osc_set_preference('guest_message_confirm', '1', 'osclass', 'BOOLEAN');
osc_reset_preferences();
pin('switched back on, a guest message waits again', false, MessageHold::deliver('user_contact', 'nobody@example.test', $args));
pin('one more job is held', $offBefore[1] + 2, $jobs());
pin('and a guest file is refused', true, MessageHold::attachmentError('nobody@example.test', array('path' => '/x')) !== null);

harness_section('JobQueue: keep_existing leaves a waiting job alone');

$queue = \mindstellar\job\JobQueue::getInstance();
$first = $queue->enqueue('test.keep', array('v' => 1), array('unique_key' => 'k1', 'keep_existing' => true, 'delay' => 60));
check('the first job is queued', $first > 0);
$log = tempnam(sys_get_temp_dir(), 'keeplog');
$oldLog = ini_set('error_log', $log);
pin('a second one with the same key is not', 0, $queue->enqueue('test.keep', array('v' => 2), array('unique_key' => 'k1', 'keep_existing' => true)));
ini_set('error_log', (string) $oldLog);
check('and the clash logs no failed query', !str_contains((string) file_get_contents($log), 'Db query failed'));
unlink($log);
pin('and the first keeps its payload', array('v' => 1), $queue->peek($first, 'test.keep', 'k1'));

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}

/* file end: ./tests/models/messaging/messagehold.php */
