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
 * Captcha::passes() asks for a captcha only when the form's own switch and the global captcha
 * are both on, and then only a right answer passes. Each feature reads its own switch.
 *
 * DB-free.  Usage: php tests/unit/core/captcha-passes.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\security\Captcha;

/** Google's answer to the check, so that nothing goes over the network. */
final class CaptchaAnswer
{
    public static bool $right = false;

    /** @var resource|null */
    public $context;

    private string $body = '';

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        $this->body = $path === \ReCaptcha\ReCaptcha::SITE_VERIFY_URL ? (string) json_encode(array('success' => self::$right)) : '';

        return $this->body !== '';
    }

    public function stream_read(int $count): string
    {
        $part       = substr($this->body, 0, $count);
        $this->body = substr($this->body, $count);

        return $part;
    }

    public function stream_eof(): bool
    {
        return $this->body === '';
    }

    public function stream_stat(): array
    {
        return array();
    }
}
stream_wrapper_unregister('https');
stream_wrapper_register('https', CaptchaAnswer::class);

/** Run passes() on a posted form with only $switch on (null: no feature switch) and an answer. */
$passes = static function (?string $feature, ?string $switch, bool $right): bool {
    foreach (array('items', 'comments', 'reports') as $one) {
        osc_set_preference('enabled_recaptcha_' . $one, $one === $switch ? '1' : '0');
    }
    CaptchaAnswer::$right      = $right;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST                     = array('g-recaptcha-response' => 'token');
    Params::init();

    return Captcha::passes($feature);
};

// A request works out its captcha once, so a site without one is another process.
if (($argv[1] ?? '') === 'no-captcha') {
    foreach (array(null, 'items', 'comments', 'reports') as $feature) {
        echo $passes($feature, $feature, false) ? 'passes ' : 'fails ';
    }
    exit;
}
$without = explode(' ', (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' no-captcha'));
osc_set_preference('recaptchaPrivKey', 'secret');

harness_section('Forms that always ask');
check('wrong answer fails', !$passes(null, null, false));
check('right answer passes', $passes(null, null, true));
check('captcha disabled passes', $without[0] === 'passes');

foreach (array('items', 'comments', 'reports') as $i => $feature) {
    harness_section("Feature '$feature'");
    check('own switch on, wrong answer fails', !$passes($feature, $feature, false));
    check('own switch on, right answer passes', $passes($feature, $feature, true));
    check('own switch on, captcha disabled passes', $without[$i + 1] === 'passes');
    check('own switch off passes', $passes($feature, null, false));
    foreach (array('items', 'comments', 'reports') as $other) {
        if ($other !== $feature) {
            check("only '$other' switch on passes", $passes($feature, $other, false));
        }
    }
}

harness_section('Unknown feature');
$thrown = null;
try {
    Captcha::passes('signup');
} catch (\InvalidArgumentException $e) {
    $thrown = $e;
}
check('an unknown feature throws InvalidArgumentException', $thrown !== null);

harness_section('failMessage');
pin('names the security check', 'Please complete the security check.', Captcha::failMessage());

exit(harness_result());
