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
 * The site's real e-mails, kept instead of sent. boot.php loads it and starts it; call
 * test_record_mail() to empty the list.
 */

final class TestMailer extends PHPMailer\PHPMailer\PHPMailer
{
    /** @var list<array{to:string, to_name:string, from:string, subject:string, body:string, text:string}> */
    public static array $sent = [];

    /** The mailer of the last e-mail, for its server settings. */
    public static ?self $last = null;

    /** When true every e-mail fails, as with the mail server down. */
    public static bool $down = false;

    /** Runs once while the next e-mail is being sent, as a second sender would. */
    public static ?Closure $during = null;

    public function send()
    {
        if (self::$during !== null) {
            $during       = self::$during;
            self::$during = null;
            $during();
        }
        if (self::$down) {
            throw new PHPMailer\PHPMailer\Exception('mail server down');
        }
        self::$last   = $this;
        self::$sent[] = [
            'to'      => (string) ($this->getToAddresses()[0][0] ?? ''),
            'to_name' => (string) ($this->getToAddresses()[0][1] ?? ''),
            'from'    => $this->FromName,
            'subject' => $this->Subject,
            'body'    => $this->Body,
            'text'    => $this->AltBody,
        ];

        return true;
    }
}

/** From here every e-mail goes to TestMailer::$sent, which starts empty. */
function test_record_mail(): void
{
    TestMailer::$sent   = [];
    TestMailer::$last   = null;
    TestMailer::$down   = false;
    TestMailer::$during = null;
    osc_remove_filter('init_send_mail', 'test_mailer');
    osc_add_filter('init_send_mail', 'test_mailer');
}

/** The init_send_mail callback of test_record_mail(). */
function test_mailer(): TestMailer
{
    return new TestMailer(true);
}

/* file end: ./tests/lib/mail-recorder.php */
