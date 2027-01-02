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
 * Every core class with getInstance() and the deprecated newInstance() or instance() answers
 * the same shared object through all of them, so plugins on the old names keep working.
 *
 * Usage:  php tests/models/core/shared-instance.php        (standalone, own scratch database)
 *         php tests/run-models.php shared-instance    (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';

$admin = scratchdb_session('osc_models_shared_instance');

harness_section('deprecated accessors answer the shared instance');

$classes = array();
// Runs: each class found here is loaded and called below.
foreach (harness_class_files() as $src) {
    if ((strpos($src, 'function getInstance(') === false && strpos($src, 'SharedInstance;') === false)
        || !preg_match('/function (newInstance|instance)\(/', $src)
        || !preg_match('/^(?:final |abstract )?class (\w+)/m', $src, $m)
    ) {
        continue;
    }
    $ns        = preg_match('/^namespace ([^;]+);/m', $src, $n) ? $n[1] . '\\' : '';
    $classes[] = $ns . $m[1];
}
sort($classes);
check('found the shared classes', count($classes) >= 60);

$skipped = array();
foreach ($classes as $class) {
    $ref = new ReflectionClass($class);
    if ($ref->isAbstract() || !$ref->getMethod('getInstance')->isPublic()) {
        continue;
    }
    try {
        $shared = $class::getInstance();
    } catch (\Throwable $e) {
        $skipped[] = $class;
        continue;
    }
    foreach (array('newInstance', 'instance') as $old) {
        if (method_exists($class, $old) && $ref->getMethod($old)->getNumberOfRequiredParameters() === 0) {
            check($class . '::' . $old . '() is the shared instance', $class::$old() === $shared);
        }
    }
}
pin('every one of them can start', array(), $skipped);

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
