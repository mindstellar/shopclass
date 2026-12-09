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
 * Rules for the admin Messages screen: no raw request value, no HTML comment and every value escaped
 * in its templates, moderators may open it, and the guide has its section. What the screen does is run
 * in tests/models/messaging/messaging-admin-screen.php.
 * Usage: php tests/unit/messaging/admin-messages-view.php
 */

require_once __DIR__ . '/../../lib/harness.php';

$root       = dirname(__DIR__, 3) . '/';
$controller = $root . 'oc-includes/osclass/classes/controller/admin/CAdminMessages.php';

check('no raw request value is read', strpos(file_get_contents($controller), 'Params::getParam(') === false);

harness_section('templates');
foreach (['index.php', 'thread.php'] as $file) {
    $source = file_get_contents($root . 'oc-admin/themes/modern/messages/' . $file);
    check("$file has no HTML comment", strpos($source, '<!--') === false);
    // Every echo that prints request-derived data goes through osc_esc_html, a cast or an escaping closure.
    preg_match_all('/echo\s+([^;]*);/', $source, $m);
    $raw = array_filter($m[1], static function (string $e): bool {
        $data = (bool) preg_match('/\$(row|message|names|older|itemTitle|senderName|reason|body)\b/', $e);

        return $data && strpos($e, 'osc_esc_html') === false && strpos($e, '(int)') === false
            && !preg_match('/\$(userLink|itemLink)\(/', $e);
    });
    check("$file escapes every value it prints", $raw === [], implode(' | ', $raw));
}

harness_section('moderator access');
require_once $root . 'oc-includes/classes/admin/ModeratorAccess.php';
check('moderators may open the messages page', in_array('messages', \mindstellar\admin\ModeratorAccess::DEFAULT_PAGES, true));

harness_section('docs');
check('the guide has an On-site messages section', strpos(file_get_contents($root . 'docs/site/use/spam-and-abuse.md'), "\n## On-site messages\n") !== false);

exit(harness_result());
