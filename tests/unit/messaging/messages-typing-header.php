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
 * The headers of the messages and push AJAX answers: messages_typing and messages_live_auth are never
 * stored, and a GET to a POST-only action names POST in Allow. Headers only exist under a web server,
 * so it runs PHP's built-in one.
 *
 * DB-free.  Usage:  php tests/unit/messaging/messages-typing-header.php
 */

if (PHP_SAPI === 'cli-server') {
    require_once __DIR__ . '/../../lib/boot.php';
    $as = $_GET['as'] ?? '';
    if ($as !== '') {
        osc_set_preference('enabled_users', '1');
        osc_set_preference('enabled_messaging', '1');
        osc_set_preference('enabled_push', '1');
        test_sign_in_user(array('pk_i_id' => $as));
    }
    if (($_GET['live'] ?? '') === 'nchan') {
        \mindstellar\container\Container::root()->instance(\mindstellar\live\LivePublisher::class, new class () implements \mindstellar\live\LivePublisher {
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
        });
    }
    $token = $_GET['token'] ?? 'none';
    $_GET  = array('page' => 'ajax', 'action' => $_GET['action']);
    $_POST = array('id' => '1') + test_csrf_fields_for($token);
    Params::init();
    (new CWebAjax())->doModel();

    return;
}

require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/wait-port.php';
require_once __DIR__ . '/../../../oc-includes/vendor/autoload.php';

use mindstellar\exception\ForbiddenException;

$port   = test_free_port();
$server = proc_open(
    array(PHP_BINARY, '-S', '127.0.0.1:' . $port, __FILE__),
    array(array('file', '/dev/null', 'r'), array('file', '/dev/null', 'w'), array('file', '/dev/null', 'w')),
    $pipes
);

/**
 * One served request.
 *
 * @param array<string,string> $query action, as (a user id), token (good or bad), live (nchan)
 *
 * @return array{0:int,1:array<string,string>,2:string} the status, the lower-cased headers and the body
 */
$ask = static function (string $method, array $query, string $channel = '') use ($port): array {
    $context = stream_context_create(array('http' => array(
        'ignore_errors'   => true,
        'follow_location' => 0,
        'method'          => $method,
        'header'          => "Host: localhost\r\nContent-Type: application/x-www-form-urlencoded" . ($channel === '' ? '' : "\r\nX-Channel-Id: $channel"),
        'content'         => '',
    )));
    for ($try = 0; $try < 50; $try++) {
        $stream = @fopen('http://127.0.0.1:' . $port . '/?' . http_build_query($query), 'rb', false, $context);
        if ($stream !== false) {
            $status  = 0;
            $headers = array();
            foreach (stream_get_meta_data($stream)['wrapper_data'] ?? array() as $line) {
                if (preg_match('~^HTTP/\S+ (\d+)~', $line, $m)) {
                    $status = (int) $m[1];
                } elseif (str_contains($line, ':')) {
                    [$k, $v] = explode(':', $line, 2);
                    $headers[strtolower($k)] = trim($v);
                }
            }
            $body = (string) stream_get_contents($stream);
            fclose($stream);

            return array($status, $headers, $body);
        }
        usleep(100000);
    }

    return array(0, array(), 'server did not start');
};

harness_section('messages_typing');
$asks = array(
    'a GET'                   => array('GET', array(), 405, 'error', 'method_not_allowed'),
    'a guest\'s post'         => array('POST', array(), 401, 'error', ForbiddenException::SIGN_IN),
    'a post with a bad token' => array('POST', array('as' => '1', 'token' => 'bad'), 200, 'msg', 'Invalid CSRF token.'),
);
foreach ($asks as $label => [$method, $query, $code, $key, $refusal]) {
    [$status, $headers, $body] = $ask($method, array('action' => 'messages_typing') + $query);
    pin("$label is refused: $refusal", array($code, $refusal), array($status, json_decode($body, true)[$key] ?? $body));
    check('...and is not stored', str_contains($headers['cache-control'] ?? '', 'no-store'), $headers['cache-control'] ?? '');
}
[, $headers] = $ask('GET', array('action' => 'messages_typing'));
pin('a GET is told to POST', 'POST', $headers['allow'] ?? null);
[$status, $headers, $body] = $ask('POST', array('action' => 'messages_typing', 'as' => '1', 'token' => 'good'));
pin('a good post is answered with an empty 204', array(204, ''), array($status, $body));
pin('...and is not stored', 'no-store', $headers['cache-control'] ?? null);

harness_section('messages_live_auth');
$asks = array(
    'live off'              => array(array('as' => '1'), 'user-1', 404),
    'the own channel'       => array(array('as' => '1', 'live' => 'nchan'), 'user-1', 200),
    'another user\'s channel' => array(array('as' => '1', 'live' => 'nchan'), 'user-2', 403),
    'a guest'               => array(array('live' => 'nchan'), 'user-1', 401),
);
foreach ($asks as $label => [$query, $channel, $code]) {
    [$status, $headers, $body] = $ask('GET', array('action' => 'messages_live_auth') + $query, $channel);
    pin("$label is an empty $code", array($code, ''), array($status, $body));
    pin('...and is not stored', 'no-store', $headers['cache-control'] ?? null);
}

harness_section('push');
[$status, $headers] = $ask('GET', array('action' => 'push_subscribe', 'as' => '1'));
pin('a GET to subscribe is 405 and told to POST', array(405, 'POST'), array($status, $headers['allow'] ?? null));
proc_terminate($server);
proc_close($server);

exit(harness_result());
