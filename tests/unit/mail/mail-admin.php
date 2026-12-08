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
 * osc_mail_admin(): one escaped paragraph per line, sent to the contact address, and false
 * instead of an exception when it cannot be sent.
 * DB-free. Sending is caught by DeferredMail. Usage:  php tests/unit/mail/mail-admin.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\mail\Mailer;
use mindstellar\utility\DeferredMail;

osc_set_preference('contactEmail', 'admin@example.com');
osc_set_preference('mailserver_mail_from', 'noreply@example.com');
osc_set_preference('pageTitle', 'Acme');
// The admin list core falls back to when the site has no contact address.
$admins = new class () extends Admin {
    /** @var array<int,array<string,string>> */
    public array $list = [];

    public function __construct()
    {
    }

    public function listAll()
    {
        return $this->list;
    }
};
test_instance(Admin::class, $admins);
/** The settings, failing on a read of the contact address when asked to. */
$settings = new class (Preference::getInstance()) extends Preference {
    public ?Throwable $contactFails = null;

    public function __construct(private readonly Preference $inner)
    {
    }

    public function replace($key, $value, $section = 'osclass', $type = 'STRING')
    {
        return $this->inner->replace($key, $value, $section, $type);
    }

    public function get($key, $section = 'osclass')
    {
        if ($key === 'contactEmail' && $this->contactFails !== null) {
            throw $this->contactFails;
        }

        return $this->inner->get($key, $section);
    }
};
test_instance(Preference::class, $settings);
/** Set the contact address the site has. */
$contact = static function (string $address) use ($settings): void {
    $settings->contactFails = null;
    osc_set_preference('contactEmail', $address);
};

$sent = [];
$send = static function (array $params) use (&$sent): void {
    $sent[] = $params;
};

$result = DeferredMail::during(static fn () => Mailer::admin('Paid after close', ['Order #5 <b>paid</b>', 42, ['skipped'], 'Refund it & check']), $send);
pin('reports it as sent', true, $result);
pin('one mail to the contact address, from the site sender', [1, 'admin@example.com', 'noreply@example.com', 'Paid after close'], [count($sent), $sent[0]['to'] ?? null, $sent[0]['from'] ?? null, $sent[0]['subject'] ?? null]);
pin('each line escaped in its own paragraph, arrays left out', '<p>Order #5 &lt;b&gt;paid&lt;/b&gt;</p><p>42</p><p>Refund it &amp; check</p>', $sent[0]['body'] ?? null);

$sent               = [];
$contact('');
pin('no contact address and no admin e-mail: false and nothing sent', [false, []], [DeferredMail::during(static fn () => Mailer::admin('x', ['y']), $send), $sent]);
$admins->list = [['s_email' => ''], ['s_email' => 'owner@example.com']];
pin('no contact address: it goes to the first admin with an e-mail', [true, 'owner@example.com'], [DeferredMail::during(static fn () => Mailer::admin('x', ['y']), $send), $sent[0]['to'] ?? null]);
$sent = [];

$settings->contactFails = new RuntimeException('preferences unavailable');
$logged             = ini_set('error_log', '/dev/null');
$threw              = false;
try {
    $result = Mailer::admin('x', ['y']);
} catch (Throwable $e) {
    $threw = true;
}
ini_set('error_log', (string) $logged);
pin('a failure returns false and does not throw', [false, false], [$result, $threw]);

foreach (['Error' => new Error('undefined thing'), 'TypeError' => new TypeError('wrong type')] as $label => $error) {
    $settings->contactFails = $error;
    $logged             = ini_set('error_log', '/dev/null');
    $threw              = false;
    try {
        $result = Mailer::admin('x', ['y']);
    } catch (Throwable $e) {
        $threw = true;
    }
    ini_set('error_log', (string) $logged);
    pin($label . ' from the contact lookup is caught too', [false, false], [$result, $threw]);
}

$contact('admin@example.com');
$sent               = [];
pin('osc_mail_admin() sends through the same path', [true, 1], [DeferredMail::during(static fn () => osc_mail_admin('s', ['l']), $send), count($sent)]);

$sent     = [];
$endpoint = new mindstellar\webhook\Endpoint('ep1', 'https://hooks.example.com/in?token=T', [], '', false, 's', failures: 5, lastStatus: 'HTTP 500 <x>');
DeferredMail::during(static fn () => mindstellar\webhook\Delivery::mailPaused($endpoint), $send);
pin('a paused webhook mails the contact address through the same path', [1, 'admin@example.com', '[Acme] A webhook endpoint was paused'], [count($sent), $sent[0]['to'] ?? null, $sent[0]['subject'] ?? null]);
check('with its one line escaped', str_starts_with($sent[0]['body'] ?? '', '<p>Deliveries to ep1 (hooks.example.com) failed 5 times') && str_contains($sent[0]['body'], 'HTTP 500 &lt;x&gt;.'));

$sent   = [];
$notice = new ReflectionMethod(mindstellar\upgrade\AutoSecurityUpdate::class, 'mail');
$notice->setAccessible(true);
DeferredMail::during(static fn () => $notice->invoke(null, 'files', '6.4.1', '6.4.2', 'disk <full>.'), $send);
pin('a security update notice goes the same way', [1, 'admin@example.com', '[Acme] Security update 6.4.2 could not be installed'], [count($sent), $sent[0]['to'] ?? null, $sent[0]['subject'] ?? null]);
check('with its reason escaped', str_contains($sent[0]['body'] ?? '', 'stopped: disk &lt;full&gt;. Open Tools'));

// A demo install refuses every send, which is the send failing.
define('DEMO', true);
pin('osc_mail_admin() is false when the send fails', false, osc_mail_admin('s', ['l']));

exit(harness_result());
