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
 * The admin marks a pre-release package version with Alpha, Beta or RC. A dev build has no level.
 *
 * DB-free.  Usage: php tests/unit/market/package-prerelease-level.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\admin\ui\Form;
use mindstellar\market\Compatibility;

harness_section('level of a version');

$cases = array(
    '0.3.0-beta.1' => 'beta',
    '0.3.0-beta1'  => 'beta',
    '7.2.0.beta7'  => 'beta',
    '1.0.0-RC2'    => 'rc',
    '1.0.0-rc.1'   => 'rc',
    '2.0.0-alpha'  => 'alpha',
    '1.2.3'        => null,
    '7.3.0.dev4'   => null,
);
foreach ($cases as $version => $level) {
    pin('"' . $version . '"', $level, Compatibility::prereleaseLevel((string) $version));
}

harness_section('badge');

$labels = array('0.3.0-beta.1' => 'Beta', '1.0.0-rc.1' => 'RC', '2.0.0-alpha' => 'Alpha');
foreach ($labels as $version => $label) {
    $badge = Form::prereleaseBadge((string) $version);
    pin('"' . $version . '" label', $label, Form::prereleaseLabel((string) $version));
    pin('"' . $version . '" pill holds the label', true, str_contains($badge, 'osc-status') && str_contains($badge, '>' . $label . '<'));
    pin('"' . $version . '" pill does not print the version', false, str_contains($badge, (string) $version));
}
foreach (array('1.2.3', '7.3.0.dev4') as $version) {
    pin('"' . $version . '" has no label', '', Form::prereleaseLabel($version));
    pin('"' . $version . '" has no pill', '', Form::prereleaseBadge($version));
}

exit(harness_result());
