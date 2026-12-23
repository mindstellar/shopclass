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
 * One worker run whose test.die job hits the memory limit, for tests/models/core/jobqueue.php.
 * Usage: php tests/lib/job-crash-child.php <database>
 */

require_once __DIR__ . '/boot.php';
require_once __DIR__ . '/scratchdb.php';

use mindstellar\job\JobRegistry;
use mindstellar\job\JobWorker;

scratchdb_bootstrap($argv[1])->select_db($argv[1]);
scratchdb_register_services();
JobRegistry::register('test.die', static function (): void {
    ini_set('memory_limit', (string) (memory_get_usage(true) + 4 * 1024 * 1024));
    str_repeat('x', 64 * 1024 * 1024);
});
JobRegistry::register('test.fine', static function (): void {
});
JobWorker::run(5);
