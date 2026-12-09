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
 * Tools > System info without a database: the tab names, the addresses old URLs move to, the
 * tab files, and the cache probe. The drawn screen and its posts are tests/models/admin/system-info-screen.php.
 *
 * DB-free.  Usage:  php tests/unit/admin/admin-system-info-page.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\admin\SystemChecks;
use mindstellar\admin\SystemEnvironment;
use mindstellar\cache\CacheManager;
use mindstellar\cache\MemoryCache;

$theme = ABS_PATH . 'oc-admin/themes/modern/';

harness_section('Tabs');

pin('the page has six tabs', array('overview', 'database', 'server', 'jobs', 'security', 'cache'), SystemChecks::TABS);
pin('info-type=php-info opens Server', 'server', SystemChecks::tab('', 'php-info'));
foreach (array('database', 'server', 'jobs', 'security', 'cache') as $tab) {
    check("tools/system-info/$tab.php exists", is_file($theme . "tools/system-info/$tab.php"));
}

harness_section('Old URLs');

pin('...at this address', '?page=tools&action=system-info&tab=database', CAdminTools::movedTo('database'));
check('the old Database page file is gone', !is_file($theme . 'tools/database.php'));
pin('...to the Jobs tab', '?page=tools&action=system-info&tab=jobs', CAdminTools::movedTo('jobs'));
pin('...and the Cache tab', '?page=tools&action=system-info&tab=cache', CAdminTools::movedTo('cache'));
check('the old Background jobs and Cache page files are gone', !is_file($theme . 'tools/jobs.php') && !is_file($theme . 'tools/cache.php'));

harness_section('The cache probe');

// A driver may serve the read from its in-request copy, so a write that failed must count.
$probe = static function (MemoryCache $cache): bool {
    (new ReflectionProperty(CacheManager::class, 'instance'))->setValue(null, $cache);

    return (new ReflectionMethod(SystemEnvironment::class, 'cacheAnswers'))->invoke(null);
};
pin('the cache probe trusts the write, not only the read', array(true, false), array(
    $probe(new MemoryCache()),
    $probe(new class () extends MemoryCache {
        public function set($key, $data, $expire = 0)
        {
            parent::set($key, $data, $expire);

            return false;
        }
    }),
));

exit(harness_result());

/* file end: ./tests/unit/admin/admin-system-info-page.php */
