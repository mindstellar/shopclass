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
 * Rules for the site messages controller and its query: typed request reads only, the service from
 * the container, and InboxQuery only reads. What the page does is run in
 * tests/models/messaging/messages-page.php and messaging-web.php.
 *
 * DB-free and source-level.  Usage: php tests/unit/messaging/messages-controller.php
 */

require_once __DIR__ . '/../../lib/harness.php';

$file   = __DIR__ . '/../../../oc-includes/osclass/classes/controller/CWebMessages.php';
$source = (string) file_get_contents($file);

check('InboxQuery only reads', (bool) !preg_match('/->(?:insert|update|delete|upsert)\(|Db::(?:insert|update|delete|transaction)/', (string) file_get_contents(__DIR__ . '/../../../oc-includes/classes/messaging/InboxQuery.php')));
check('no untyped Params::getParam(', strpos($source, 'Params::getParam(') === false);
check('no getInstance() of a service', strpos($source, 'MessagingService::getInstance') === false);

exit(harness_result());
