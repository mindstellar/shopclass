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
 * A blank mail server port leaves the mailer on its own port, and a given port is used.
 *
 * DB-free.  Usage: php tests/unit/mail/mail-server-port.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

$base     = array('to' => 'jo@example.com', 'subject' => 'Hi', 'body' => '<p>Hi</p>', 'layout' => false);
$standard = (new TestMailer(true))->Port;

osc_set_preference('mailserver_port', '');
osc_sendMail($base);
pin('a blank port setting keeps the mailer\'s own port', $standard, (int) TestMailer::$last?->Port);
osc_set_preference('mailserver_port', '587');
osc_sendMail($base);
pin('a stored port is used', 587, (int) TestMailer::$last?->Port);
osc_sendMail($base + array('port' => '465'));
pin('a port given with the mail wins', 465, (int) TestMailer::$last?->Port);
osc_sendMail($base + array('port' => ''));
pin('a blank port given with the mail keeps the mailer\'s own', $standard, (int) TestMailer::$last?->Port);

exit(harness_result());

/* file end: ./tests/unit/mail/mail-server-port.php */
