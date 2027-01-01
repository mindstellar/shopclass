<?php

declare(strict_types=1);

/**
 * The admin update takes only the version that was confirmed. core:update takes small updates only; --minor and --major take the bigger ones. The command
 * runs in a child with pretend releases and a package that cannot be downloaded, so nothing is installed.
 *
 * Usage: php tests/unit/upgrade/update-which-version.php
 */

define('OSCLASS_VERSION', '7.2.1');

require_once __DIR__ . '/../../lib/fake-key-value.php';
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\cli\Cli;
use mindstellar\upgrade\Osclass;
use mindstellar\upgrade\ReleaseChannel;

if (($confirmed = getenv('OSC_TEST_CONFIRMED')) !== false) {
    osc_add_filter('osclass_upgrade_package', static fn (): array => array(
        's_title' => 'x', 's_source_url' => 'https://example.invalid/x.zip', 's_target_directory' => ABS_PATH,
        's_new_version' => '7.2.3', 's_installed_version' => OSCLASS_VERSION,
    ));
    $_GET = array('version' => $confirmed);
    Params::init();
    echo (new ReflectionMethod(mindstellar\admin\ajax\UpdateAjax::class, 'replaceFiles'))->invoke(null)['message'];
    exit;
}
if (($case = getenv('OSC_TEST_CLI_UPDATE')) !== false) {
    [$tags, $flags] = array_map(static fn (string $part): array => array_filter(explode(',', $part)), explode('|', $case));
    osc_add_filter('osclass_upgrade_package', static function (?array $package) use (&$tags): ?array {
        if (in_array('saved', $tags, true)) {
            return $package;
        }
        // The line the command itself asked getPackageInfo() for.
        $line = null;
        foreach (debug_backtrace() as $frame) {
            $line ??= $frame['function'] === 'getPackageInfo' ? $frame['args'][2] : null;
        }
        $list = array_map(static function (string $tag): array {
            [$version, $from] = explode('<', $tag) + array('', '');

            return array('tag_name' => $version, 'body' => $from === '' ? '' : "Update from $from or newer.");
        }, $tags);
        $choice = ReleaseChannel::choose($list, ReleaseChannel::STABLE, OSCLASS_VERSION, $line);
        (new ReflectionProperty(Osclass::class, 'waiting'))->setValue(null, ReleaseChannel::waiting($list, ReleaseChannel::STABLE, OSCLASS_VERSION));
        if ($choice['release'] === null) {
            return null;
        }

        return array(
            's_title' => 'x', 's_source_url' => 'https://example.invalid/x.zip', 's_target_directory' => ABS_PATH,
            's_new_version' => ReleaseChannel::version($choice['release']), 's_installed_version' => OSCLASS_VERSION, 'a_newer_lines' => $choice['newer'],
        );
    });
    if (in_array('saved', $tags, true)) {
        osc_update_check_save('core', array('checked' => time(), 'package' => array('s_title' => 'x', 's_source_url' => 'https://example.invalid/x.zip', 's_target_directory' => ABS_PATH, 's_new_version' => '7.2.1', 's_installed_version' => '7.2.1')));
    }
    if (in_array('stopped', $tags, true)) {
        file_put_contents(ABS_PATH . '.maintenance', OSC_MAINTENANCE_UPGRADE_MARKER);
        $tags = array('7.2.1');
    }
    try {
        exit(Cli::run(array('core:update', ...$flags)));
    } catch (RuntimeException $e) {
        exit(9);
    }
}

$run = static function (array $tags, string ...$flags): string {
    $case = implode(',', $tags) . '|' . implode(',', $flags);

    // The dead proxy keeps the release check and the download off the internet.
    return (string) shell_exec('https_proxy=http://127.0.0.1:9 OSC_TEST_CLI_UPDATE=' . escapeshellarg($case) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' 2>&1');
};
$all   = array('7.2.3', '7.4.0', '7.3.1', '8.0.0');
$takes = static fn (string $out): string => preg_match('/Updating \w+ \S+ to (\S+)\.\.\./', $out, $m) === 1 ? $m[1] : 'nothing';
$hints = static fn (string $out): array => preg_match_all('/(\S+) is available\. .* (--\w+)$/m', $out, $m) > 0 ? array_combine($m[1], $m[2]) : array();

$own = $run($all);
pin('without a flag it takes the small update', '7.2.3', $takes($own));
pin('...and names the flag for each bigger one', array('7.4.0' => '--minor', '8.0.0' => '--major'), $hints($own));
$out = $run($all, '--minor');
pin('--minor takes the newest with the same first number', '7.4.0', $takes($out));
pin('...and names --major for the rest', array('8.0.0' => '--major'), $hints($out));
pin('--major takes the newest of all', '8.0.0', $takes($run($all, '--major')));
$out = $run(array('7.4.0', '8.0.0'));
pin('with no small update, no flag installs nothing and names both', array('nothing', array('7.4.0' => '--minor', '8.0.0' => '--major')), array($takes($out), $hints($out)));
$out = $run(array('8.0.0'), '--minor');
pin('--minor never takes a higher first number', array('nothing', array('8.0.0' => '--major')), array($takes($out), $hints($out)));
pin('both flags at once are refused', array('nothing', true), array($takes($both = $run($all, '--minor', '--major')), str_contains($both, 'not both')));

$out = $run(array('7.2.1', '7.4.0<7.3.5'), '--major');
pin('a release that waits is named, and the site is not called newest', array('nothing', true, false), array($takes($out), str_contains($out, '7.4.0 needs version 7.3.5 or newer first.'), str_contains($out, 'already the newest')));
pin('...also when nothing can be taken', array(true, false), array(str_contains($out = $run(array('7.4.0<7.3.5')), 'needs version 7.3.5'), str_contains($out, 'Could not read')));
pin('with no answer from GitHub, the site is not called newest', array(true, false), array(str_contains($out = $run(array('saved')), 'Could not read'), str_contains($out, 'already the newest')));
pin('...but a package from a filter counts as an answer', true, str_contains($run(array('7.2.1')), 'already the newest'));
pin('after an update that stopped in the middle, it names the way out', true, str_contains($run(array('stopped')), 'core:update --reinstall'));
pin('--reinstall never goes back', 'nothing', $takes($run(array('7.2.0'), '--reinstall')));
pin('--reinstall takes the same version again', '7.2.1', $takes($run(array('7.2.1', '7.4.0'), '--reinstall')));
$confirm = static fn (string $version): string => (string) shell_exec('https_proxy=http://127.0.0.1:9 OSC_TEST_CONFIRMED=' . $version . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' 2>&1');
pin('the admin update starts the download of the confirmed version', true, str_contains($confirm('7.2.3'), 'The download failed'));
pin('...and stops when it is given another version', true, str_contains($confirm('7.4.0'), '7.4.0 could not be fetched'));

exit(harness_result());
