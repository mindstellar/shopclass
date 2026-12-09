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
 * The messages pages as they print: the forms and their targets, escaping, the live and push
 * hooks, the classes the stylesheet and messages.js use, and the hue. The rules part reads the
 * partials and the script: no HTML comment, no bare echo, no jQuery, no English fallback.
 *
 * DB-free.  Usage:  php tests/unit/messaging/messages-views.php
 */

require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/push-optin-render.php';
require_once ABS_PATH . 'oc-includes/osclass/gui/page-fn.php';

use mindstellar\container\Container;
use mindstellar\live\LivePublisher;
use mindstellar\messaging\InboxQuery;
use mindstellar\messaging\MessagePolicy;
use mindstellar\security\MessageGuard;

$guiDir = ABS_PATH . 'oc-includes/osclass/gui/';
$files  = array(
    'inbox'  => $guiDir . 'account/user-messages-content.php',
    'thread' => $guiDir . 'account/user-conversation-content.php',
    'list'   => $guiDir . 'account/parts/messenger-list.php',
    'chat'   => $guiDir . 'account/parts/messenger-chat.php',
);

harness_section('rules: the partials and the script');
foreach ($files as $name => $file) {
    $src = (string) file_get_contents($file);
    check("the {$name} partial has no HTML comment", strpos($src, '<!--') === false);
    // A bare variable echoed with no escape: ints are cast, strings go through osc_esc_html().
    preg_match_all('/echo\s+\$\w+(?:\[[^\]]*\])*\s*;/', $src, $bare);
    pin("the {$name} partial echoes no unescaped value", array(), $bare[0]);
}
check('the push partial has no HTML comment', strpos((string) file_get_contents($guiDir . 'account/parts/push-optin.php'), '<!--') === false);
$js = (string) file_get_contents(ABS_PATH . 'oc-includes/assets/osclass/messages.js');
check('the script uses no jQuery', strpos($js, 'jQuery') === false && strpos($js, '$(') === false);
check('the script never writes innerHTML', strpos($js, 'innerHTML') === false);
check('every label in the script comes from the markup, with no English fallback', preg_match("/\\|\\|\\s*'[A-Z][a-z]/", $js) === 0);

/** A live publisher that reports nchan, so the pages print their live hooks. */
final class ViewsNchan implements LivePublisher
{
    public function publish(string $channel, array $note): bool
    {
        return true;
    }

    public function subscribeUrl(string $channel): ?string
    {
        return '/live/sub/' . $channel;
    }

    public function mode(): string
    {
        return 'nchan';
    }
}

$me    = 7;
$other = 8;
$row   = static fn (int $id, array $more = array()): array => $more + array(
    'pk_i_id' => $id, 's_state' => 'open', 'unread' => 0, 'b_buyer_blocked' => 0, 'b_seller_blocked' => 0, 'listing_live' => true,
    'preview' => 'Is it free?', 'preview_mine' => false, 'other_name' => 'Sam', 'title' => 'Bike', 'url' => 'https://example.test/sub/index.php?page=messages&id=' . $id,
    'photo_url' => '', 'other_hue' => 210, 'initial' => 'S', 'dt_last_message' => '2026-06-01 10:00:00', 'short_time' => '10:00', 'is_current' => false,
);
$message = static fn (int $id, int $sender, string $at, string $body, string $state = 'sent'): array => array(
    'pk_i_id' => $id, 'fk_i_sender_id' => $sender, 'dt_created' => $at, 's_body' => $body, 's_state' => $state,
);

/** Export the view variables of one page: the list, and the open thread when $thread is set. */
$show = static function (array $rows, ?array $thread = null) use ($me, $other): void {
    $view = View::getInstance();
    foreach (array('conversations' => $rows, 'older' => null, 'current_id' => $thread['id'] ?? 0) as $key => $value) {
        $view->_exportVariableToView($key, $value);
    }
    if ($thread === null) {
        return;
    }
    $thread += array('state' => 'open', 'can_send' => MessagePolicy::ALLOWED, 'my_block' => false, 'their_block' => false, 'live' => true, 'seen_at' => -1, 'messages' => array());
    foreach (array(
        'conversation'  => array('pk_i_id' => $thread['id'], 's_state' => $thread['state'], 'fk_i_buyer_id' => $me, 'fk_i_seller_id' => $other),
        'messages'      => $thread['messages'],
        'names'         => array($me => 'Bea', $other => 'Sam <i>S</i>'),
        'other_name'    => 'Sam <i>S</i>',
        'other_initial' => 'S',
        'other_hue'     => 140,
        'seen_at'       => $thread['seen_at'],
        'title'         => 'Bike <b>new</b>',
        'item_url'      => $thread['live'] ? 'https://example.test/sub/bike' : null,
        'listing_live'  => $thread['live'],
        'listing_photo' => '',
        'listing_price' => '$19.50',
        'role'          => 'Seller',
        'their_unread'  => 0,
        'server_now'    => strtotime('2026-06-02 12:00:00'),
        'can_send'      => $thread['can_send'],
        'my_block'      => $thread['my_block'],
        'their_block'   => $thread['their_block'],
    ) as $key => $value) {
        $view->_exportVariableToView($key, $value);
    }
};
// The whole pages add the account menu, which counts unread messages in the database: messaging-web draws them.
$render = static fn (string $page): string => html_of(static function () use ($files, $page): void {
    require $files['list'];
    if ($page === 'thread') {
        require $files['chat'];
    }
});

osc_set_preference('enabled_push', '1');
Container::root()->instance(LivePublisher::class, new ViewsNchan());
$threadMessages = array(
    $message(1, $other, '2026-06-01 09:00:00', 'Is it <b>free</b>?' . "\n" . 'Asking twice'),
    $message(2, $me, '2026-06-02 10:00:00', 'Yes.'),
    $message(3, $me, '2026-06-02 10:01:00', 'Come by.'),
    $message(4, $me, '2026-06-02 10:02:00', 'Held one', 'held'),
);
$listRows = array(
    $row(5, array('is_current' => true, 'unread' => 2, 'other_name' => 'Sam <i>S</i>', 'title' => 'Bike <b>new</b>', 'preview' => 'See <u>you</u>', 'preview_mine' => true)),
    $row(6, array('s_state' => 'closed')),
);
$show($listRows, array('id' => 5, 'messages' => $threadMessages, 'seen_at' => 2));
$thread = $render('thread');
$show(array());
$empty = $render('inbox');
$show($listRows);
$inbox = $render('inbox');
$show($listRows, array('id' => 6, 'state' => 'closed', 'can_send' => MessagePolicy::CLOSED, 'live' => false));
$closed = $render('thread');
$show($listRows, array('id' => 5, 'my_block' => true, 'messages' => $threadMessages));
$blocked = $render('thread');
Container::root()->instance(LivePublisher::class, new \mindstellar\live\NullPublisher());
osc_set_preference('enabled_push', '0');
$show($listRows, array('id' => 5, 'messages' => $threadMessages));
$quiet = $render('thread');
$all   = $thread . $empty . $inbox . $closed . $blocked;

/** The form in $html that posts $action, or ''. */
$form = static function (string $html, string $action): string {
    foreach (explode('</form>', $html) as $part) {
        $start = strrpos($part, '<form');
        if ($start !== false && str_contains(substr($part, $start), 'name="action" value="' . $action . '"')) {
            return substr($part, $start);
        }
    }

    return '';
};

harness_section('the forms');
$compose = $form($thread, 'send_post');
check('the compose form posts send_post', preg_match('/^<form class="oe-compose" method="post"/', $compose) === 1, substr($compose, 0, 120));
check('the compose box is capped by MessageGuard::maxLength()', str_contains($compose, 'maxlength="' . MessageGuard::maxLength() . '"'));
$report = $form($thread, 'report_post');
check('the report form is a POST', str_contains($report, 'method="post"'));
pin('a report offers the reasons the policy accepts', MessagePolicy::REPORT_REASONS, preg_match_all('/name="reason" value="([a-z]+)"/', $report, $m) ? $m[1] : array());
$csrf = new \mindstellar\security\Csrf();
foreach (array('block_post' => $thread, 'unblock_post' => $blocked) as $action => $html) {
    $post = $form($html, $action);
    check("$action is a POST form with the CSRF token", str_contains($post, 'method="post"') && str_contains($post, "value='" . $csrf->getCsrfTokenValue() . "'"), substr($post, 0, 200));
}
check('a message body is escaped, its line break kept for the stylesheet', str_contains($thread, '<div class="oe-message-body">Is it &lt;b&gt;free&lt;/b&gt;?' . "\n" . 'Asking twice</div>'));

harness_section('live delivery');
$pane = static fn (string $html, string $class): string => (string) strstr((string) strstr($html, 'class="' . $class . '"'), '</section>', true);
foreach (array('chat' => array('oe-messenger-chat', 'data-osc-messages'), 'list' => array('oe-messenger-list', 'data-osc-inbox')) as $name => [$class, $marker]) {
    $part = $pane($thread, $class);
    check("the {$name} pane prints the live URL", str_contains($part, 'data-live-url="/live/sub/user-' . $me . '"'));
    check("the {$name} pane prints the check URL", str_contains($part, 'data-check-url="https://example.test/sub/index.php?page=ajax&amp;action=messages_check"'));
    check("the {$name} pane has the {$marker} hook", str_contains($part, $marker));
}
check('the typing URL prints only while live delivery is on', str_contains($thread, 'data-typing-url=') && !str_contains($quiet, 'data-typing-url='));
check('the typing bubble prints only while live delivery is on', str_contains($thread, '<div class="oe-typing" hidden>') && !str_contains($quiet, 'oe-typing'));

harness_section('web push');
$list = $pane($inbox, 'oe-messenger-list');
check('the list pane holds the push partial as the bell, outside the refreshed inbox list', str_contains($list, 'class="oe-push')
    && strpos($list, 'class="oe-push') < strpos($list, 'data-osc-inbox'));
check('the Notify menu item is the push toggle', str_contains($thread, 'class="oe-menu-item" data-osc-push-toggle') && !str_contains($quiet, 'data-osc-push-toggle'));
$optin = push_optin_render(true);
check('the push partial prints the public key into data-key', strpos($optin, 'data-key="' . push_test_key() . '"') !== false);
check('the push form starts hidden', (bool) preg_match('/<form class="oe-push[^>]*\shidden\s/', $optin));
check('the push form carries the CSRF fields', strpos($optin, "name='CSRFName' value='" . $csrf->getCsrfTokenName() . "'") !== false
    && strpos($optin, "name='CSRFToken' value='" . $csrf->getCsrfTokenValue() . "'") !== false);
check('and is not stamped twice by the response filter', strpos($optin, 'class="oe-push nocsrf"') !== false);
foreach (array('push_worker', 'push_subscribe', 'push_unsubscribe', 'push_status') as $pushAction) {
    check("the push form names the {$pushAction} URL", strpos($optin, 'https://example.test/sub/index.php?page=ajax&amp;action=' . $pushAction) !== false);
}
check('the push form names the inbox', strpos($optin, 'data-inbox-url="https://example.test/sub/index.php?page=messages"') !== false);
check('the site name is escaped into the worker URL', strpos($optin, 'title=Shop%20%26%20Co') !== false);
pin('the push partial prints nothing while push is off', '', trim(push_optin_render(false)));
pin('nor when the site has no push key (OpenSSL without EC)', '', trim(push_optin_render(true, false)));

harness_section('the avatar hue');
pin('the same user always gets the same hue', InboxQuery::hue(41), InboxQuery::hue(41));
check('every hue is from the palette', in_array(InboxQuery::hue(7), InboxQuery::HUES, true) && in_array(InboxQuery::hue(0), InboxQuery::HUES, true));
check('different users spread over the palette', count(array_unique(array_map(InboxQuery::hue(...), range(1, 8)))) === 8);
$lum = static function (array $rgb): float {
    $c = array_map(static fn (float $v): float => $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, $rgb);

    return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
};
$hslToRgb = static function (int $h, float $s, float $l): array {
    $a = $s * min($l, 1 - $l);
    $f = static function (int $n) use ($h, $l, $a): float {
        $k = fmod($n + $h / 30, 12);

        return $l - $a * max(-1, min($k - 3, 9 - $k, 1));
    };

    return array($f(0), $f(8), $f(4));
};
foreach (InboxQuery::HUES as $hue) {
    $ratio = 1.05 / ($lum($hslToRgb($hue, 0.45, 0.34)) + 0.05);
    check("white on hue {$hue} is readable (4.5:1)", $ratio >= 4.5, (string) round($ratio, 2));
}
check('the list prints the hue on the initial', str_contains($list, '<span class="oe-thread-initial" style="--oe-hue:210"'));
check('the chat head prints the hue on the initial', str_contains($thread, '<span class="oe-thread-initial" style="--oe-hue:140"'));
check('the search box carries a hidden search icon', (bool) preg_match('/oe-list-filter" hidden>\s*<svg class="oe-list-filter-icon"[^>]*aria-hidden="true"/', $list));

harness_section('the messenger markup');
foreach (array(
    'oe-messenger-list', 'oe-messenger-chat', 'oe-list-head', 'oe-list-filter', 'oe-list-tabs', 'is-unread',
    'is-current', 'oe-thread-link', 'oe-thread-photo', 'oe-thread-initial', 'oe-thread-name', 'oe-thread-time', 'oe-thread-preview',
    'oe-thread-flag', 'oe-chat-head', 'oe-chat-back', 'oe-chat-name', 'oe-chat-role', 'oe-menu', 'oe-menu-panel', 'oe-menu-item',
    'oe-listing-card', 'oe-listing-photo', 'oe-listing-title', 'oe-listing-price', 'oe-listing-link', 'is-removed', 'oe-day',
    'is-first', 'is-last', 'oe-seen', 'oe-held', 'oe-typing', 'oe-compose-row', 'oe-compose-send', 'oe-compose-foot',
    'oe-compose-hint', 'oe-compose-counter', 'oe-stopbar',
    'oe-threads', 'oe-thread-title', 'oe-unread', 'oe-messages', 'oe-message', 'oe-message-body', 'oe-message-meta',
    'oe-compose', 'oe-thread-actions',
) as $class) {
    check("the markup uses .{$class}", preg_match('/class="[^"]*(?<![\w-])' . preg_quote($class, '/') . '(?![\w-])/', $all) === 1);
}
foreach (array('data-osc-inbox', 'data-osc-messages', 'data-server-now', 'data-their-unread', 'data-typing-url', 'data-check-url',
    'data-since-url', 'data-send-url', 'data-last-id', 'data-me=', 'data-conversation', 'id="oe-list-filter"', 'id="oe-compose-body"',
    'name="body"', 'data-filter="all"', 'data-filter="unread"', 'aria-current="page"') as $attr) {
    check("the markup carries {$attr}", strpos($all, $attr) !== false);
}
pin('and those the script reads its labels from', array(), array_values(array_filter(
    array('data-seen-label=', 'data-error-text=', 'data-dialog-close=', 'data-dialog-cancel=', 'data-held-label=', 'data-typing-label='),
    static fn (string $attr): bool => strpos($all, $attr) === false
)));
check('the filter and the tabs start hidden', str_contains($list, 'class="oe-list-filter" hidden') && preg_match('/class="oe-list-tabs"[^>]*\shidden>/', $list) === 1);
check('a preview, a name and a title are escaped', str_contains($list, 'See &lt;u&gt;you&lt;/u&gt;') && str_contains($list, 'Sam &lt;i&gt;S&lt;/i&gt;</span>')
    && str_contains($list, 'Bike &lt;b&gt;new&lt;/b&gt;</span>') && !preg_match('~<(u|i|b)>~', $list));
check('"You: " prefixes my own last message', str_contains($list, '<span class="oe-thread-preview">' . _m('You') . ': See'));

harness_section('Seen');
$seenMsgs = static fn (array $rows): array => array_map(
    static fn (array $r): array => array('fk_i_sender_id' => $r[0], 's_state' => $r[1]),
    $rows
);
pin('Seen goes under my last delivered message', 1, InboxQuery::seenAt($seenMsgs(array(array(2, 'sent'), array(1, 'sent'), array(1, 'held'))), 1, 0));
pin('Seen needs their unread count at 0', -1, InboxQuery::seenAt($seenMsgs(array(array(2, 'sent'), array(1, 'sent'))), 1, 1));
pin('no Seen when they wrote after me', -1, InboxQuery::seenAt($seenMsgs(array(array(1, 'sent'), array(2, 'sent'))), 1, 0));
pin('no Seen when all mine are held', -1, InboxQuery::seenAt($seenMsgs(array(array(1, 'held'))), 1, 0));
preg_match_all('~<li class="oe-message[^"]*"\s+data-id="(\d+)">(?:(?!</li>).)*class="oe-seen"~s', $thread, $seen);
pin('the chat puts Seen where the view says, not where its own loop would', array('3'), $seen[1]);
check('and nowhere without it', !str_contains($quiet, 'oe-seen'));

harness_section('the stylesheet');
$style = html_of(static fn () => osc_gui_print_style());
foreach (array(
    'oe-threads', 'oe-thread', 'oe-thread-title', 'oe-thread-last', 'oe-unread', 'oe-messages', 'oe-message',
    'is-mine', 'is-held', 'oe-message-body', 'oe-message-meta', 'oe-compose', 'oe-thread-actions',
) as $class) {
    check("the page stylesheet styles .{$class}", preg_match('/\.' . preg_quote($class, '/') . '(?![\w-])/', $style) === 1);
}
check('a message body keeps its line breaks', preg_match('/\.oe-message-body\{[^}]*white-space:pre-wrap/', $style) === 1);

exit(harness_result());
