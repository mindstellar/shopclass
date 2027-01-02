<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

/**
 * scripts/theme-release.sh picks the theme release that the zip and the images bundle. A fake curl
 * answers for GitHub.  Usage: php tests/unit/market/theme-release-pick.php
 */

require_once __DIR__ . '/../../lib/harness.php';

$dir = sys_get_temp_dir() . '/osc-theme-release-' . bin2hex(random_bytes(4));
mkdir($dir, 0755);

$releases = array();
foreach (array('v1.4.0' => '7.1.0', 'v1.5.0' => '7.2.0.beta2', 'v1.6.0' => '7.3.0-rc.1', 'v1.3.0' => '') as $tag => $requires) {
    $releases[] = array(
        'tag_name' => $tag, 'draft' => false, 'prerelease' => false,
        'assets'   => array(array('browser_download_url' => "https://example.test/$tag.zip")),
    );
    file_put_contents("$dir/$tag", "<?php\n/*\nTheme Name: Demo\n" . ($requires === '' ? '' : "Requires Shopclass: $requires\n") . "*/\n");
}
file_put_contents("$dir/releases", json_encode($releases));
file_put_contents("$dir/curl", <<<'SH'
#!/bin/bash
url="${!#}"
case "$url" in
  *api.github.com*) cat "$(dirname "$0")/releases" ;;
  *) tag="${url%/index.php}"; cat "$(dirname "$0")/${tag##*/}" ;;
esac
SH);
chmod("$dir/curl", 0755);

/** The tag the script picks for a core version. */
$pick = static function (string $core) use ($dir): string {
    $script = dirname(__DIR__, 3) . '/scripts/theme-release.sh';
    $line   = shell_exec('PATH=' . escapeshellarg($dir . ':' . getenv('PATH')) . ' bash ' . escapeshellarg($script) . ' demo ' . escapeshellarg($core) . ' 2>/dev/null');

    return explode("\t", (string) $line)[0];
};

pin('a stable core takes a theme that needs a beta of it', 'v1.5.0', $pick('7.2.0'));
pin('a release candidate takes it too', 'v1.5.0', $pick('7.2.0.rc4'));
pin('an older core keeps the older theme', 'v1.4.0', $pick('7.1.16'));
pin('a prerelease written with a dash is read too', 'v1.6.0', $pick('7.3.0'));
pin('a theme with no line fits any core', 'v1.3.0', $pick('7.0.0'));

array_map('unlink', glob("$dir/*"));
rmdir($dir);

exit(harness_result());
