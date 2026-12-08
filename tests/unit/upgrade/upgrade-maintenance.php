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
 * An update closes the site while it swaps files, then puts maintenance mode back as the
 * owner had it: on with the owner's own file, or off. A failed update does the same.
 *
 * Usage: php tests/unit/upgrade/upgrade-maintenance.php
 */

$site = sys_get_temp_dir() . '/osc-upgrade-maint-site-' . bin2hex(random_bytes(4));
define('ABS_PATH', $site . '/');
define('CONTENT_PATH', $site . '/oc-content/');
define('OSCLASS_VERSION', '7.1.0');

require_once __DIR__ . '/../../lib/harness.php';
require_once dirname(__DIR__, 3) . '/oc-includes/osclass/helpers/hMaintenance.php';
require_once dirname(__DIR__, 3) . '/oc-includes/vendor/autoload.php';

use mindstellar\upgrade\Upgrade;
use mindstellar\upgrade\UpgradePackage;

function __($s)
{
    return $s;
}
function osc_base_url()
{
    return 'http://127.0.0.1/';
}
function osc_purge_page_cache($why)
{
}

$serve = sys_get_temp_dir() . '/osc-upgrade-maint-serve-' . bin2hex(random_bytes(4));
mkdir($serve . '/shopclass', 0755, true);
file_put_contents($serve . '/shopclass/index.php', 'new');
$zip = new ZipArchive();
$zip->open($serve . '/release.zip', ZipArchive::CREATE);
$zip->addFile($serve . '/shopclass/index.php', 'shopclass/index.php');
$zip->close();

$port   = 18000 + random_int(0, 999);
$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $serve], [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(100000);
}

mkdir($site . '/oc-content', 0755, true);
$flag = $site . '/.maintenance';

// Runs one update; $fail makes the last step throw. Returns what .maintenance held mid-update.
function upgrade_maintenance_run(bool $fail, int $port, string $site): array
{
    file_put_contents($site . '/index.php', 'old');
    touch($site . '/index.php', time() - 3600);
    $seen    = array(null);
    $package = new class (array(
        's_title'             => 'Shopclass 7.1.1',
        's_source_url'        => 'http://127.0.0.1:' . $port . '/release.zip',
        's_new_version'       => '7.1.1',
        's_installed_version' => '7.1.0',
        's_short_name'        => 'shopclass',
        's_target_directory'  => $site . '/',
    )) extends UpgradePackage {
        /** @var array<int,mixed> */
        public array $seen = array();
        public bool $fail = false;

        public function afterProcessUpgrade()
        {
            $this->seen[] = @file_get_contents(ABS_PATH . '.maintenance');
            if ($this->fail) {
                throw new RuntimeException('the last step failed');
            }

            return true;
        }
    };
    $package->fail = $fail;
    $error         = '';
    try {
        (new Upgrade($package))->doUpgrade();
    } catch (RuntimeException $e) {
        $error = $e->getMessage();
    }

    return array($package->seen[0] ?? null, $error);
}

harness_section('maintenance on before the update');
file_put_contents($flag, 'Back at noon');
list($during, $error) = upgrade_maintenance_run(false, $port, $site);
pin('the update ran', array('', 'new'), array($error, file_get_contents($site . '/index.php')));
pin('...with the site closed for everyone meanwhile', OSC_MAINTENANCE_UPGRADE_MARKER, $during);
pin('...and maintenance is still on after, with the owner\'s file', 'Back at noon', @file_get_contents($flag));

harness_section('an empty maintenance file is put back too');
file_put_contents($flag, '');
upgrade_maintenance_run(false, $port, $site);
pin('maintenance is still on', array(true, ''), array(is_file($flag), @file_get_contents($flag)));

harness_section('maintenance off before the update');
@unlink($flag);
list($during) = upgrade_maintenance_run(false, $port, $site);
pin('the site was closed meanwhile', OSC_MAINTENANCE_UPGRADE_MARKER, $during);
pin('...and is open again after', false, file_exists($flag));

harness_section('a failed update');
file_put_contents($flag, 'Back at noon');
list(, $error) = upgrade_maintenance_run(true, $port, $site);
pin('the error is passed on', 'the last step failed', $error);
pin('maintenance stays on with the owner\'s file', 'Back at noon', @file_get_contents($flag));
@unlink($flag);
upgrade_maintenance_run(true, $port, $site);
pin('a site that was open is open again', false, file_exists($flag));

harness_section('a marker left by a crashed update');
file_put_contents($flag, OSC_MAINTENANCE_UPGRADE_MARKER);
upgrade_maintenance_run(false, $port, $site);
pin('is cleared, not put back', false, file_exists($flag));

proc_terminate($server);
(new mindstellar\utility\FileSystem())->remove($serve);
(new mindstellar\utility\FileSystem())->remove($site);

exit(harness_result());
