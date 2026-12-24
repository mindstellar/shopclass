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
 * Language records keep the badges, folded text and actions together.
 *
 * DB-backed. Usage: php tests/unit/admin/admin-language-records.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/admin-shell.php';

$admin = scratchdb_session(scratchdb_name('osc_admin_language_records'));
seed_locale($admin, 'en_US', 'English');
osc_set_preference('version', OSCLASS_VERSION);
osc_set_preference('language', 'en_US');
test_sign_in_admin(seed_admin($admin, 'ada'));
AdminThemes::getInstance()->declare([
    'features' => ['record-rows', 'folded-columns'],
    'classes' => ['record' => 'entry', 'record-title' => 'subject', 'record-meta' => 'detail'],
]);
$list = test_html_xpath(test_admin_request(static fn () => (new CAdminLanguages())->doModel(), 'languages', '')['html']);
$main = "//tr[.//input[@value='en_US']]//span[@class='osc-record entry']";
$title = $main . "/span[@class='osc-record-title subject']";
pin('language title', 'English', trim($list->evaluate("string($title/text()[1])")));
pin('default badge inside the title', 1, $list->query("$title/span[.='Site default']")->length);
pin('actions follow the name', 1, $list->query($main . "/following-sibling::div[@class='actions']//ul")->length);
pin('short name folds into the second line', 'English', $list->evaluate("string($main/span[@class='osc-record-meta detail']/span[@data-column='short-name'])"));

exit(harness_result());
