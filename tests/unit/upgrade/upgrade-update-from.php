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
 * A release can need a newer site first (OSCLASS_UPDATE_FROM). The updater then offers a
 * release in between, says which version to reach, and refuses the zip of the newer one.
 *
 * Usage: php tests/unit/upgrade/upgrade-update-from.php
 */

define('ABS_PATH', dirname(__DIR__, 3) . '/');

require ABS_PATH . 'oc-includes/vendor/autoload.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\upgrade\ReleaseChannel;
use mindstellar\upgrade\Upgrade;

$release = static fn (string $tag, string $from = '') => array(
    'tag_name' => $tag,
    'body'     => "Notes.\n" . ($from !== '' ? "\nUpdate from $from or newer.\n" : '') . "\nFull changelog: x\n",
);
$list = array($release('7.0.9'), $release('7.1.5'), $release('7.2.0', '7.1.0'), $release('7.1.0'));

pin('the line is read', '7.1.0', ReleaseChannel::updateFrom($release('7.2.0', '7.1.0')));
pin('no line means any version', '', ReleaseChannel::updateFrom($release('7.1.5')));
pin('a line that is not exact is not read', '', ReleaseChannel::updateFrom(array('body' => 'Update from 7.1 or newer.')));

pin('a 7.0 site is offered 7.1 first', '7.1.5', ReleaseChannel::pick($list, ReleaseChannel::STABLE, '7.0.8')['tag_name'] ?? null);
pin('and told 7.2 needs 7.1.0 first', array('version' => '7.2.0', 'from' => '7.1.0'), ReleaseChannel::waiting($list, ReleaseChannel::STABLE, '7.0.8'));
pin('a 7.1 site is offered 7.2', '7.2.0', ReleaseChannel::pick($list, ReleaseChannel::STABLE, '7.1.0')['tag_name'] ?? null);
pin('and nothing waits', null, ReleaseChannel::waiting($list, ReleaseChannel::STABLE, '7.1.0'));
pin('a 7.1 dev build is not 7.1.0 yet', '7.1.5', ReleaseChannel::pick($list, ReleaseChannel::STABLE, '7.1.0.dev2')['tag_name'] ?? null);
pin('without a site version the rule is off', '7.2.0', ReleaseChannel::pick($list, ReleaseChannel::STABLE)['tag_name'] ?? null);
pin('a site that can take nothing yet is told why', array('version' => '7.2.0', 'from' => '7.1.0'), ReleaseChannel::waiting(array($release('7.2.0', '7.1.0')), ReleaseChannel::STABLE, '7.0.8'));

harness_section('the own line comes first');

$lines = array_merge($list, array($release('7.1.6'), $release('7.0.10')));
$choose = static function (string $installed, string $line = '') use ($lines): array {
    $choice = ReleaseChannel::choose($lines, ReleaseChannel::STABLE, $installed, $line);

    return array($choice['release']['tag_name'] ?? null, $choice['newer']);
};
pin('a 7.1 site gets the 7.1 update, and 7.2 as a second choice', array('7.1.6', '7.2.0'), $choose('7.1.5'));
pin('a 7.0 site gets the 7.0 update, and the newest it can take', array('7.0.10', '7.1.6'), $choose('7.0.9'));
pin('a site at the end of its line gets the newer line', array('7.2.0', ''), $choose('7.1.6'));
pin('a site on the newest line has one choice', array('7.2.0', ''), $choose('7.2.0'));
pin('asked for any line, it gets the newest', array('7.2.0', ''), $choose('7.1.5', ReleaseChannel::ANY_LINE));
pin('asked for its own line, it stays there at the end of it', array('7.1.6', '7.2.0'), $choose('7.1.6', ReleaseChannel::OWN_LINE));
pin('a line with no release gets the newest', array('7.2.0', ''), $choose('7.3.0.dev', ReleaseChannel::OWN_LINE));
pin('asked for one version, it gets that one', array('7.1.6', ''), $choose('7.1.5', '7.1.6'));
pin('...and nothing when it is no longer listed', array(null, ''), $choose('7.1.5', '7.1.7'));
pin('...or when the site needs another one first', array(null, ''), $choose('7.0.9', '7.2.0'));
pin('a GitHub error body offers nothing', array('release' => null, 'newer' => ''), ReleaseChannel::choose(array('message' => 'API rate limit exceeded'), ReleaseChannel::STABLE, '7.1.5'));

$info = array(
    's_new_version'  => ReleaseChannel::version(ReleaseChannel::choose($lines, ReleaseChannel::STABLE, '7.1.5')['release']),
    's_sha256'       => str_repeat('a', 64),
    's_published_at' => '2026-12-30T00:00:00Z',
);
pin('an automatic security update takes it while a newer line is out', null, mindstellar\upgrade\AutoSecurityUpdate::refusal($info, '7.1.5', '', strtotime('2027-01-02')));

$base = sys_get_temp_dir() . '/osc-update-from-' . bin2hex(random_bytes(4));
mkdir($base . '/oc-includes/osclass', 0755, true);
$constants = static fn (string $from) => file_put_contents(
    $base . '/oc-includes/osclass/default-constants.php',
    "<?php\nif (!defined('OSCLASS_UPDATE_FROM')) {\n    define('OSCLASS_UPDATE_FROM', '$from');\n}\n"
);
$constants('7.1.0');
pin('the zip refuses a 7.0 site', '7.1.0', Upgrade::versionNeeded($base, '7.0.8'));
pin('the zip takes a 7.1 site', null, Upgrade::versionNeeded($base, '7.1.0'));
$constants('');
pin('an empty value takes any site', null, Upgrade::versionNeeded($base, '6.0.0'));
unlink($base . '/oc-includes/osclass/default-constants.php');
pin('a plugin or theme package needs nothing', null, Upgrade::versionNeeded($base, '6.0.0'));
(new mindstellar\utility\FileSystem())->remove($base);

require_once ABS_PATH . 'oc-includes/osclass/default-constants.php';
pin('core defines the constant, as a version or empty', 1, defined('OSCLASS_UPDATE_FROM') ? preg_match('/^(\\d+\\.\\d+\\.\\d+)?$/', OSCLASS_UPDATE_FROM) : 0);
$ci = (string) file_get_contents(ABS_PATH . '.github/workflows/build.yml');
pin('the release build writes the line the updater reads', true, str_contains($ci, "printf '\\n\\nUpdate from %s or newer.\\n' \"\$FROM\""));

exit(harness_result());
