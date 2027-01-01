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
 * Edge builds: the build marker and its label, the version order that makes each upgrade run,
 * plugin compatibility on a stamped version, and the built-in updater staying off.
 *
 * No database. Usage: php tests/unit/upgrade/edge-build.php
 */

error_reporting(E_ALL & ~E_DEPRECATED);

define('OSCLASS_VERSION', '6.4.0.202610030200');
define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/fake-key-value.php';
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/admin-shell.php';

use mindstellar\market\Compatibility;
use mindstellar\upgrade\BuildInfo;
use mindstellar\utility\Utils;

// The upgrade screen declares a function, so it is drawn once per process: each case draws it in a child.
if (($scenario = getenv('OSC_TEST_UPGRADE_SCREEN')) !== false) {
    if ($scenario === 'edge') {
        $file = (string) tempnam(sys_get_temp_dir(), 'edge');
        file_put_contents($file, "<?php return array('channel' => 'edge', 'revision' => 'a65dcfea6b1c2d3e4f5a6b7c8d9e0f1a2b3c4d5e', 'built' => '202610030200');");
        BuildInfo::load($file);
        unlink($file);
    } elseif ($scenario === 'image') {
        putenv('OSC_DISABLE_SELF_UPDATE=1');
    }
    osc_remove_hook('init_admin', '_osc_admin_toolbar_init');
    test_sign_in_admin(1);
    if (str_starts_with($scenario, 'confirm-')) {
        osc_update_check_save('core', array('checked' => time(), 'available' => true, 'package' => array(
            's_title' => 'x', 's_source_url' => 'https://example.test/x.zip', 's_target_directory' => ABS_PATH, 's_installed_version' => OSCLASS_VERSION,
            's_new_version' => '6.4.2', 'a_newer_lines' => array(array('version' => '6.5.0', 'from' => ''), array('version' => '7.1.0', 'from' => '6.5.0'), array('version' => '<b>8</b>', 'from' => '<i>')),
        )));
        $_GET = array('version' => substr($scenario, 8));
        Params::init();
        View::getInstance()->_exportVariableToView('upgrade_start', $scenario !== 'confirm-none');
        // The script that starts the run is printed in the footer.
        echo test_request(static function (): void {
            osc_current_admin_theme_path('tools/upgrade.php');
            osc_run_hook('admin_footer');
        })['html'];
        exit;
    }
    echo test_admin_request(static fn () => (new CAdminTools())->doModel(), 'tools', 'upgrade')['html'];
    exit;
}

$dir = sys_get_temp_dir() . '/osc-edge-build-' . getmypid();
@mkdir($dir);
$marker = static function (string $name, string $php) use ($dir): string {
    file_put_contents($dir . '/' . $name, $php);

    return $dir . '/' . $name;
};
$edge = $marker('edge.php', "<?php\n\nreturn array('channel' => 'edge', 'revision' => 'a65dcfea6b1c2d3e4f5a6b7c8d9e0f1a2b3c4d5e', 'built' => '202610030200');\n");

harness_section('the build marker');

pin('a release ships without the marker', false, is_file(BuildInfo::file()));
pin('no marker: no build info', null, BuildInfo::load($dir . '/missing.php'));
pin('no marker: the version stays as it is', '6.4.0', BuildInfo::label('6.4.0'));
pin('no marker: not edge', false, BuildInfo::isEdge());
BuildInfo::load($edge);
pin('the marker is read', array('channel' => 'edge', 'revision' => 'a65dcfea6b1c2d3e4f5a6b7c8d9e0f1a2b3c4d5e', 'built' => '202610030200'), BuildInfo::current());
pin('the label names the channel and the short commit', '6.4.0.202610030200 (edge, a65dcfe)', BuildInfo::label(OSCLASS_VERSION));
pin('edge', true, BuildInfo::isEdge());
BuildInfo::load($marker('bad-rev.php', "<?php return array('channel' => 'edge', 'revision' => '<b>x</b>', 'built' => 'soon');"));
pin('a bad commit or time is dropped, the channel kept', '6.4.0.1 (edge)', BuildInfo::label('6.4.0.1'));
pin('a marker that returns nothing is no marker', null, BuildInfo::load($marker('junk.php', "<?php\n")));
pin('a channel other than edge is no marker', null, BuildInfo::load($marker('chan.php', "<?php return array('channel' => 'nightly');")));
pin('a corrupt marker is no marker', null, BuildInfo::load($marker('corrupt.php', "<?php\n\nreturn array('channel' => 'edge', 'revis")));
pin('and not edge', false, BuildInfo::isEdge());

harness_section('the admin upgrade runs: code version above the stored one');

// AdminSecBaseModel sends the admin to the upgrade when this is true; db:upgrade in the
// container runs whatever the migration ledger lacks either way.
foreach (array(
    'edge to a later edge'             => array('6.4.0.202610030200', '6.4.0.202610020200'),
    'stable to edge'                   => array('6.4.0.202610030200', '6.4.0'),
    'rc to edge'                       => array('6.4.0.rc6.202610022159', '6.4.0.rc6'),
    'edge to the next rc'              => array('6.4.0.rc7', '6.4.0.rc6.202610022159'),
    'edge to its stable release'       => array('6.4.0', '6.4.0.rc6.202610022159'),
    'stable-based edge to next rc'     => array('6.4.1.rc1', '6.4.0.202610030200'),
    'stable-based edge to next stable' => array('6.4.1', '6.4.0.202610030200'),
    'stable to a dev-based edge'       => array('6.4.1.dev.202610030200', '6.4.0'),
    'dev-based edge to a later one'    => array('6.4.1.dev.202610040000', '6.4.1.dev.202610030200'),
    'dev-based edge to the first beta' => array('6.4.1.beta1', '6.4.1.dev.202610030200'),
    'edge across a year'               => array('6.4.0.202701010000', '6.4.0.202612312359'),
) as $label => [$code, $stored]) {
    pin($label . " ($stored -> $code)", true, Utils::versionCompare($code, $stored, 'gt'));
}
pin('stable-based edge back to its own stable is no upgrade: there is no way back', false, Utils::versionCompare('6.4.0', '6.4.0.202610030200', 'gt'));
pin('a word before the stamp would sort below the release, which is why it is digits only', true, Utils::versionCompare('6.4.0.dev.202610030200', '6.4.0', 'lt'));

harness_section('plugin compatibility on an edge build');

$status = static fn (array $info, string $core) => Compatibility::evaluate($info, $core, '8.3.0')['status'];
pin('Requires 6.4.0 works on a stable-based edge', Compatibility::OK, $status(array('requires' => '6.4.0'), '6.4.0.202610030200'));
pin('Requires 6.4.0 works on an rc-based edge', Compatibility::OK, $status(array('requires' => '6.4.0'), '6.4.0.rc6.202610022159'));
pin('Requires 6.4.1 works on a dev-based edge of 6.4.1', Compatibility::OK, $status(array('requires' => '6.4.1'), '6.4.1.dev.202610030200'));
pin('Requires 6.4.1 is still refused on a 6.4.0 edge', Compatibility::INCOMPATIBLE, $status(array('requires' => '6.4.1'), '6.4.0.202610030200'));
pin('stable 6.4.0 is untouched', Compatibility::OK, $status(array('requires' => '6.4.0'), '6.4.0'));
pin('stable 6.4.0 still refuses 6.4.1', Compatibility::INCOMPATIBLE, $status(array('requires' => '6.4.1'), '6.4.0'));
pin('rc6 still works for 6.4.0', Compatibility::OK, $status(array('requires' => '6.4.0'), '6.4.0.rc6'));
pin('only a 12-digit stamp counts', Compatibility::INCOMPATIBLE, $status(array('requires' => '6.4.0'), '6.4.0.rc6.20261003'));
pin('Tested up to 6.4 covers an edge of 6.4', Compatibility::OK, $status(array('requires' => '6.0.0', 'tested_up_to' => '6.4'), '6.4.0.rc6.202610022159'));

harness_section('the built-in updater is off on edge');

putenv('OSC_DISABLE_SELF_UPDATE');
BuildInfo::load($dir . '/missing.php');
pin('a release keeps the updater', false, osc_self_update_disabled());
BuildInfo::load($edge);
pin('an edge build turns it off', true, osc_self_update_disabled());
putenv('OSC_DISABLE_SELF_UPDATE=0');
pin('even when the environment says otherwise', true, osc_self_update_disabled());
putenv('OSC_DISABLE_SELF_UPDATE');

// Anything that asks for the newest release goes through this filter, so a count of zero is proof
// that nothing was asked. It answers with no package, so broken code finds nothing to install.
$asked = 0;
osc_add_filter('osclass_upgrade_package', static function () use (&$asked) {
    $asked++;

    return null;
});
$ajax   = (new ReflectionClass(\mindstellar\admin\ajax\UpdateAjax::class))->newInstanceWithoutConstructor();
$answer = static function (string $method) use ($ajax): array {
    ob_start();
    try {
        @$ajax->$method();
    } finally {
        $out = (string) ob_get_clean();
    }

    return (array) json_decode((string) substr($out, (int) strpos($out, '{')), true);
};
$toolbar = static function (): bool {
    osc_update_check_save('core', array('checked' => time(), 'available' => true, 'package' => array('s_new_version' => '9.9.9')));
    osc_admin_toolbar_update_core(true);

    ob_start();
    AdminToolbar::getInstance()->render();

    return str_contains((string) ob_get_clean(), 'Shopclass 9.9.9 is available');
};

BuildInfo::load($dir . '/missing.php');
pin('on a release the toolbar offers the new version', true, $toolbar());
AdminToolbar::getInstance()->remove_menu('update_core');
BuildInfo::load($edge);
pin('the version check says there is nothing, and asks GitHub nothing, on edge', array(array('error' => 0, 'msg' => 'No update available'), 0), array($answer('checkVersion'), $asked));
pin('the toolbar offers no new version on edge', false, $toolbar());
osc_update_check_save('core', array('checked' => time()));

$footer = static function (): string {
    ob_start();
    check_version_admin_footer();

    return (string) ob_get_clean();
};
osc_update_check_save('core', array('checked' => time() - 2 * 86400));
BuildInfo::load($dir . '/missing.php');
check('on a release the admin footer polls for a new version', str_contains($footer(), 'action=check_version'));
BuildInfo::load($edge);
pin('the admin footer does not poll on edge', '', $footer());

osc_set_preference('auto_security_updates', '1');
\mindstellar\upgrade\AutoSecurityUpdate::run();
pin('the automatic security install asks nothing when updates are off', 0, $asked);
pin('the in-app upgrade refuses when updates are off, and asks nothing', array(6, 'In-app updates are disabled on this installation. Update by deploying a newer container image; the database is migrated automatically on start.', 0), (static function () use ($answer, &$asked): array {
    $r = $answer('upgrade');

    return array($r['error'] ?? null, $r['message'] ?? null, $asked);
})());

harness_section('the update screen on a container image');

$screen = static fn (string $case): string => (string) shell_exec('OSC_TEST_UPGRADE_SCREEN=' . $case . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' 2>&1');
$plain  = $screen('plain');
$edgeUi = $screen('edge');
$image  = $screen('image');
check('a site that updates itself offers the auto-upgrade', str_contains($plain, 'can be auto-upgraded') && !str_contains($plain, 'container image'));
check('the Upgrade page offers no files backup and no folder field', str_contains($plain, 'can be auto-upgraded') && !str_contains($plain, 'backup-zip') && !str_contains($plain, 'bck_dir'));
check('an edge build says how it updates, ahead of the container message', str_contains($edgeUi, 'This is an edge build. Update it by pulling the :edge image.') && !str_contains($edgeUi, 'This installation runs from a container image.'));
check('with updates off the screen does not offer the auto-upgrade, and uses the image wording', str_contains($image, 'This site runs from a container image.') && !str_contains($image, 'can be auto-upgraded')
    && str_contains($image, 'Update by deploying a newer image tag; the database is migrated automatically when the container starts.') && str_contains($image, 'Shopclass is up to date.'), substr($image, 0, 400));

$starts = static function (string $version) use ($screen): string {
    $html = $screen('confirm-' . $version);

    return preg_match('/action=upgrade&version=([^&"]*)/', stripslashes($html), $m) === 1 ? $m[1] : (str_contains($html, 'class="upgrade-pick"') ? 'offers again' : $html);
};
pin('the update starts with the version that was confirmed', array('6.4.2', '6.5.0'), array($starts('6.4.2'), $starts('6.5.0')));
pin('...and a version no longer on offer starts nothing', array('offers again', 'offers again'), array($starts('6.4.1'), $starts('')));

pin('a newer release names the image tag to deploy',
    'Shopclass 7.1.0 is available. You have 7.0.9. Deploy the image ghcr.io/mindstellar/shopclass:7.1.0.',
    BuildInfo::imageUpdateText('7.0.9', '7.1.0'));
pin('no newer release: up to date', 'Shopclass is up to date. You have version 7.1.0.', BuildInfo::imageUpdateText('7.1.0', ''));

array_map('unlink', glob($dir . '/*.php'));
@rmdir($dir);

harness_section('the offer');

$html = $screen('confirm-none');
$pick = substr($html, (int) strpos($html, 'class="upgrade-pick"'), (int) strpos($html, '</details>') - (int) strpos($html, 'class="upgrade-pick"'));
[$top, $fold] = explode('<details>', $pick) + array('', '');
pin('one main button, for the own line, above the fold', array(1, true, 0), array(substr_count($top, '<button'), str_contains($top, 'Upgrade to 6.4.2'), substr_count($fold, 'btn-primary')));
pin('a newer line has its button in the fold; one that needs another version first has none', array(1, true, true), array(
    substr_count($fold, '<button'), str_contains($fold, 'Upgrade to 6.5.0'), str_contains($fold, 'It needs version 6.5.0 or newer first.'),
));
pin('each version links to its release notes', 3, substr_count($pick, '/releases/tag/'));
pin('a malformed version is not listed', false, str_contains($pick, '<b>8</b>') || str_contains($pick, '&lt;b&gt;8'));
pin('each button has its own confirm dialog, which posts that version', array(true, true, false), array_map(
    static fn (string $v): bool => (bool) preg_match('/name="version"[^>]*value="' . preg_quote($v, '/') . '"/', $html), array('6.4.2', '6.5.0', '7.1.0')
));
exit(harness_result());
