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
 * The messaging markup core hands a theme: osc_messaging_link() for the header, and the shared
 * contact form's 'messaging' option (message only, no e-mail fields).
 *
 * DB-free.  Usage: php tests/unit/messaging/messaging-theme-parts.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

foreach (array('enabled_users' => '1', 'message_max_length' => '2000', 'turnstileSiteKey' => 'site', 'turnstileSecretKey' => 'secret') as $name => $value) {
    osc_set_preference($name, $value);
}
Session::getInstance()->_setForm('message_body', 'kept text');

// The count is a query; user 3 has 3 unread messages. Each user is asked for once per request.
\mindstellar\container\Container::root()->instance(\mindstellar\messaging\MessagingService::class, new class () {
    public function unreadCount(int $userId): int
    {
        return $userId === 3 ? 3 : 0;
    }
});

$link = static function (array $state, array $args = array()): string {
    $state += array('messaging' => '1', 'user' => 1, 'mode' => 'classifieds', 'location' => 'item');
    osc_set_preference('enabled_messaging', $state['messaging']);
    osc_set_preference('site_mode', $state['mode']);
    test_sign_in_user($state['user'] === 0 ? null : array('pk_i_id' => (string) $state['user'], 's_name' => 'Sam <b>', 's_email' => 'sam@example.test'));
    Rewrite::getInstance()->set_location($state['location']);

    return osc_messaging_link($args);
};

harness_section('osc_messaging_link()');
pin('messaging off: nothing', '', $link(array('messaging' => '0')));
pin('a guest: nothing', '', $link(array('user' => 0)));
pin('a shopper: nothing', '', $link(array('mode' => 'shop')));
pin(
    'no unread: the link with a hidden badge',
    '<a class="oe-msg-link" href="http://localhost/index.php?page=messages" aria-label="Messages"'
    . ' data-osc-messages-link data-label="Messages" data-label-unread="Messages, %d unread"'
    . ' data-check-url="http://localhost/index.php?page=ajax&amp;action=messages_check" data-live-url="">'
    . '<span class="oe-msg-label">Messages</span><span class="oe-badge oe-unread" data-osc-unread hidden>0</span></a>'
    . '<script src="http://localhost/oc-includes/assets/osclass/messages.js?v=' . filemtime(ABS_PATH . 'oc-includes/assets/osclass/messages.js') . '" defer></script>',
    $link(array())
);
$three = $link(array('user' => 3), array('class' => 'sf-icon-btn "x"', 'icon' => '<svg class="i"></svg>'));
check('three unread: the badge shows 3', strpos($three, '<span class="oe-badge oe-unread" data-osc-unread>3</span>') !== false);
check('...and the label says so', strpos($three, 'aria-label="Messages, 3 unread"') !== false);
check('extra classes are added and escaped', strpos($three, 'class="oe-msg-link sf-icon-btn &quot;x&quot;"') !== false);
check('the second link on the page does not load the script again', strpos($three, '<script') === false);
check('away from the messages pages the link is not marked current', strpos($three, 'aria-current') === false);
check('on the messages pages the link is marked current', strpos($link(array('location' => 'messages')), ' aria-current="page">') !== false);
check('the icon is printed as given, before the label', strpos($three, '><svg class="i"></svg><span class="oe-msg-label">') !== false);

osc_set_preference('rewriteEnabled', '1');
osc_set_preference('rewrite_messages', 'user/messages');
check('with friendly URLs it goes to the friendly address', strpos($link(array()), ' href="http://localhost/user/messages"') !== false);
osc_set_preference('rewriteEnabled', '0');

harness_section('the contact form');
$form = static function (bool $messaging): string {
    $contactForm = array(
        'hidden'     => array('page' => 'item', 'action' => 'contact_post', 'id' => 5),
        'prefix'     => 'oe-your',
        'hint'       => 'The seller replies to this address.',
        'phone'      => true,
        'subject'    => true,
        'attachment' => true,
        'captcha'    => 'contact_seller',
        'top'        => static function (): void {
            echo '<p class="top-hook"></p>';
        },
        'hooks'      => static function (): void {
            echo '<p class="item-contact-hook"></p>';
        },
        'messaging'  => $messaging,
    );
    ob_start();
    require ABS_PATH . 'oc-includes/osclass/gui/parts/contact-form.php';

    return (string) ob_get_clean();
};
$mail = $form(false);
$msg  = $form(true);
foreach (array('name="yourName"', 'name="yourEmail"', 'name="phoneNumber"', 'name="subject"', 'name="attachment"', 'enctype=', 'top-hook') as $part) {
    check("the e-mail form has {$part}", strpos($mail, $part) !== false);
    check("the messaging form has no {$part}", strpos($msg, $part) === false);
}
check('the e-mail form has no "writing as" line', strpos($mail, 'You are writing as') === false);
check('the messaging form says who is writing, escaped', strpos($msg, '<p class="oe-muted">You are writing as Sam &lt;b&gt;. The seller answers in your messages.</p>') !== false);
foreach (array(
    'the hidden fields'          => '<input type="hidden" name="action" value="contact_post" />',
    'the kept message'           => '>kept text</textarea>',
    'the length cap'             => 'minlength="10" maxlength="2000"',
    'the captcha'                => 'data-action="contact_seller"',
    'the item_contact_form hook' => 'item-contact-hook',
    'the Send button'            => '<button class="oe-btn oe-btn--primary" type="submit">Send message</button>',
) as $what => $needle) {
    check("the messaging form keeps {$what}", strpos($msg, $needle) !== false);
}
pin('the messaging form has the message and captcha fields only', 2, substr_count($msg, 'class="oe-field"'));

exit(harness_result());
