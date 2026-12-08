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
 * When the site address comes from the Host header, mail links move to OSC_CLI_URL. With
 * none set, only a mail that carries a secret link is refused.
 *
 * DB-free.  Usage:  php tests/unit/mail/mail-host-links.php
 */

// Constants cannot change within one run, so each set-up runs in its own process.
if (isset($argv[1])) {
    define('WEB_PATH', 'http://example.com/');
    if ($argv[1] !== 'config-file') {
        define('OSC_WEB_PATH_FROM_REQUEST', true);
    }
    if ($argv[1] === 'cli-url') {
        define('OSC_TRUSTED_WEB_PATH', 'https://shop.example.com/');
    }
    require_once __DIR__ . '/../../lib/boot.php';
    osc_set_preference('mailserver_mail_from', 'site@example.com');
    osc_set_preference('pageTitle', 'Example');
    $errors = array();
    set_error_handler(static function ($no, $str) use (&$errors) {
        $errors[] = $str;

        return true;
    });
    $out = array();
    foreach (array('secret' => true, 'plain' => false) as $kind => $secret) {
        TestMailer::$sent = array();
        $body = '<a href="http://example.com/user/recover/1/abc">reset</a> <a href="http://www.example.com/x">www</a>';
        osc_sendMail(array('to' => 'a@b.example', 'subject' => 's', 'body' => $body, 'secret_link' => $secret));
        $out[$kind] = TestMailer::$sent[0] ?? null;
    }
    $out['errors']  = $errors;
    $out['blocked'] = \mindstellar\mail\Mailer::secretLinksBlocked();
    echo json_encode($out);
    exit(0);
}

require_once __DIR__ . '/../../lib/harness.php';

$run = static function (string $setup): array {
    $json = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($setup));

    return (array) json_decode((string) $json, true);
};

harness_section('config.php install');
$r = $run('config-file');
check('a mail with a secret link goes out', is_array($r['secret'] ?? null));
check('...with its links unchanged', strpos($r['secret']['body'] ?? '', 'http://example.com/user/recover/1/abc') !== false);
pin('...and no warning', array(), $r['errors'] ?? null);
pin('secret-link mails are not blocked', false, $r['blocked'] ?? null);

harness_section('address from the Host header, no OSC_CLI_URL');
$r = $run('host-only');
pin('a mail with a secret link is not sent', null, array_key_exists('secret', $r) ? $r['secret'] : 'missing');
check('...and a warning is logged', count($r['errors'] ?? array()) === 1 && strpos($r['errors'][0], 'OSC_CLI_URL') !== false);
check('a mail without one still goes out, though it links to www.example.com', is_array($r['plain'] ?? null));
pin('the site can tell secret-link mails are blocked', true, $r['blocked'] ?? null);

harness_section('address from the Host header, OSC_CLI_URL set');
$r = $run('cli-url');
check('a mail with a secret link goes out', is_array($r['secret'] ?? null));
check('...linking to OSC_CLI_URL', strpos($r['secret']['body'] ?? '', 'https://shop.example.com/user/recover/1/abc') !== false);
check('...and no longer to the request address', strpos(($r['secret']['body'] ?? '') . ($r['secret']['text'] ?? ''), 'http://example.com/') === false);
check('a different host that contains it is left alone', strpos($r['secret']['body'] ?? '', 'http://www.example.com/x') !== false);
pin('no warning', array(), $r['errors'] ?? null);
pin('and they are not blocked', false, $r['blocked'] ?? null);

exit(harness_result());
