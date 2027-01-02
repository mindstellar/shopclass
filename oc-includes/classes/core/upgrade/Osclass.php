<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2014 Osclass (original work, licensed under the Apache License 2.0)
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. The original
 * Osclass code it derives from was licensed under the Apache License 2.0.
 * See LICENSE (GPL-3.0) and LICENSE-APACHE (Apache-2.0).
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace mindstellar\upgrade;

use mindstellar\migration\MigrationRunner;
use mindstellar\routing\ServerRules;
use mindstellar\utility\FileSystem;
use mindstellar\utility\Utils;
use Plugins;
use Rewrite;
use Throwable;

/**
 * Class Osclass
 *
 * @package mindstellar\upgrade
 */
class Osclass extends UpgradePackage
{
    /** @var array{version:string,from:string}|null */
    private static ?array $waiting = null;

    /**
     * Osclass constructor.
     *
     * @param array $package_info
     * @param bool  $force_upgrade
     */
    public function __construct(
        array $package_info,
        bool  $force_upgrade = false
    ) {
        parent::__construct($package_info, $force_upgrade, ReleaseChannel::current() !== ReleaseChannel::STABLE);
    }

    /**
     * Core never goes back to an older version, also not by force: its database cannot follow.
     */
    public function isUpgradable()
    {
        return parent::isUpgradable() && version_compare(OSCLASS_VERSION, $this->getNewVersion(), '<=');
    }

    /**
     * Releases ship shopclass_v*.zip wrapped in shopclass/, and osclass_v*.zip wrapped in
     * osclass/ for installs whose updater knows only that name.
     *
     * @return array<string>
     */
    public function getFolderNames(): array
    {
        return array('shopclass', 'osclass');
    }

    /**
     * Core owns these folders; nothing else may write in them. A patch release or a reinstall
     * copies file by file instead, since it often runs unattended.
     *
     * @return array<string>
     */
    public function getSwapFolders(): array
    {
        return self::newMinor(OSCLASS_VERSION, $this->getNewVersion()) ? ['oc-admin', 'oc-includes'] : [];
    }

    /**
     * Whether $to starts a new X.Y line: 7.1.4 to 7.2.0 does, 7.1.0 to 7.1.1 does not.
     *
     * @param string $from
     * @param string $to
     *
     * @return bool
     */
    public static function newMinor(string $from, string $to): bool
    {
        $line = static fn (string $v): string => implode('.', array_slice(explode('.', $v), 0, 2));

        return $line($from) !== $line($to);
    }

    /**
     * The core version the database records; a legacy three-digit one (390) reads as 3.9.0.
     *
     * @return string
     */
    public static function storedVersion(): string
    {
        $version = (string) osc_get_preference('version');

        return strlen($version) === 3 && ctype_digit($version) ? implode('.', str_split($version)) : $version;
    }

    /**
     * Whether the files are a newer release than the database and core migrations still wait to run.
     * A newer release with nothing to migrate has its version written here, so the check stops.
     *
     * @return bool true also when the migration ledger cannot be read
     */
    public static function databaseBehind(): bool
    {
        if (!Utils::versionCompare(OSCLASS_VERSION, self::storedVersion(), 'gt')) {
            return false;
        }
        if (!\mindstellar\admin\DatabaseTools::upToDate()) {
            return true;
        }
        Utils::changeOsclassVersionTo(OSCLASS_VERSION);

        return false;
    }

    /**
     * Upgrade Shopclass Database by running the pending migrations.
     *
     * Migrations alone build the schema; tests/schema-drift.php holds every release to that.
     * Repairing a drifted install is opt-in: `db:repair` or System info > Database.
     *
     * @param bool $skip_db        deprecated since 6.4.0, ignored
     * @param bool $skip_reconcile deprecated since 6.4.0, ignored
     *
     * @return false|string
     */
    public static function upgradeDB($skip_db = false, $skip_reconcile = false)
    {
        set_time_limit(0);
        // Rebuilding a foreign key or widening a column on a large table can outlast
        // the browser's patience, and a proxy in front of PHP will hand the owner a
        // gateway timeout long before the work is done. That much is survivable -- the
        // ledger records each migration as it succeeds and every migration is written
        // to be safe to replay, so an interrupted upgrade is finished by running it
        // again. What this prevents is the interruption in the first place: without it
        // PHP ends the request the moment it notices the browser has gone, which on a
        // tab closed halfway through leaves the schema mid-migration for no reason.
        ignore_user_abort(true);

        if (is_dir(MigrationRunner::coreDir())) {
            // Legacy installs store the version as an MMN integer (3.9.0 => 390); modern ones
            // store a dotted string (5.3.0.dev). Only the former can predate 3.9.0, so restrict
            // the numeric comparison to numeric values — a dotted string is always newer.
            $storedVersion = osc_version();
            if (is_numeric($storedVersion) && (int) $storedVersion < 390) {
                osc_delete_preference('marketAllowExternalSources');
                osc_delete_preference('marketURL');
                osc_delete_preference('marketAPIConnect');
                osc_delete_preference('marketCategories');
                osc_delete_preference('marketDataUpdate');
            }

            osc_set_preference('admin_theme', 'modern');

            $runner = MigrationRunner::forCore();
            $runner->ensureLedger();
            $migrated = $runner->run();
            if (!$migrated['ok']) {
                return json_encode([
                    'error'   => 3,
                    'message' => !empty($migrated['busy'])
                        ? __('Another upgrade is already running. Wait for it to finish, then try again.')
                        : sprintf(__('Migration failed: %s'), $migrated['failed']) . ' — ' . $migrated['error'],
                ]);
            }

            // Recompile the permalink table now that this release's migrations have seeded
            // whatever preferences they add. The cache rebuilds itself when its stamped
            // version no longer matches the code's -- which is true from the first request
            // after new files land, i.e. potentially before the migrations run. A request
            // that wins that race compiles the rules without the new preferences and stamps
            // the new version anyway, and since the versions then agree it never rebuilds:
            // the routes stay missing for good. Rebuilding here is the point at which the
            // preferences are known to be present.
            try {
                // Migrations seed preferences with raw SQL, so the in-memory snapshot this
                // request loaded still predates them; rebuilding off it would compile the
                // same missing routes all over again.
                osc_reset_preferences();
                Rewrite::getInstance()->rebuildAndPersistRules();
            } catch (Throwable $e) {
                // A rules rebuild is a repair, not the upgrade; never fail the upgrade on it.
            }

            // An .htaccess an older release wrote gains the line that passes the
            // Authorization header to PHP; a hand-edited one is left alone.
            if (osc_rewrite_enabled() && !osc_server_is_nginx()) {
                try {
                    ServerRules::refresh(osc_base_path() . '.htaccess', REL_WEB_URL);
                } catch (Throwable $e) {
                    error_log('upgrade: .htaccess was not refreshed: ' . $e->getMessage());
                }
            }

            Utils::changeOsclassVersionTo(self::newVersionOnDisk());

            return json_encode([
                'error'   => 0,
                'message' => __('Shopclass DB Upgraded Successfully'),
                // What the upgrade actually did, for the screen to report back. Empty on a
                // site that is already current.
                'applied' => array_values($migrated['applied']),
                'version' => self::newVersionOnDisk(),
            ]);
        }

        return json_encode(['error' => 1, 'message' => __('Unable to upgrade Database')]);
    }

    /**
     * The version from the freshly-synced code on disk, not the OSCLASS_VERSION
     * constant.
     *
     * The one-request upgrade (doUpgrade() then upgradeDB() in the same request)
     * has already replaced default-constants.php on disk, but OSCLASS_VERSION was
     * defined at the start of the request from the OLD code and cannot be
     * redefined — so recording it would write the pre-upgrade version into the
     * `version` preference, which then never catches up. This upgrade ran the
     * migrations already on disk, so the version it records must come from disk too. Falls back to the constant when
     * the file can't be read (e.g. a plain in-process db:upgrade, where they match).
     *
     * @return string
     */
    public static function newVersionOnDisk(): string
    {
        $file = osc_lib_path() . 'osclass/default-constants.php';
        if (is_readable($file)) {
            $contents = file_get_contents($file);
            if ($contents !== false
                && preg_match('/define\(\s*[\'"]OSCLASS_VERSION[\'"]\s*,\s*[\'"]([^\'"]+)[\'"]/', $contents, $m)
            ) {
                return $m[1];
            }
        }

        return OSCLASS_VERSION;
    }

    /**
     * prepare osclass upgrade package info
     *                           [
     *                           's_title' => package title,
     *                           's_source_url' => package source file,
     *                           's_new_version' => package new version, "PHP-standardized" version number string
     *                           's_installed_version' => package installed version, "PHP-standardized" version number
     *                           strings
     *                           's_short_name' => package short_name,
     *                           's_target_directory => installation target directory
     *                           'a_filtered_files => array of directory/files name which shouldn't overwrite
     *                           's_compatible' => csv of compatible osclass version (optional)
     *                           's_prerelease' => true or false (Optional)
     *                           ]
     *
     * @param bool      $force   fetch from GitHub even when the once-a-day check clock has not elapsed
     * @param bool|null $isFresh set to true when the payload came from a live fetch, false when it is
     *                           the cached last-known-good
     * @param string    $line    as ReleaseChannel::choose() takes it
     *
     * @return array<string,mixed>|null
     */
    public static function getPackageInfo($force = true, &$isFresh = null, string $line = '')
    {
        // Signals to the caller whether the returned payload came from a live GitHub
        // fetch this call ($isFresh = true) or is the last-known-good cache served
        // because the fetch produced nothing (rate limit, outage). Only a fresh result
        // should be allowed to reset the once-a-day check clock or claim "checked now".
        $isFresh    = false;
        $package_info = array();
        $saved      = osc_update_check_state('core');
        if ($force === true
            || (empty($saved['package']) && (time() - (int) $saved['checked']) > (24 * 3600))
        ) {
            // The whole list, not /releases/latest: that is the newest stable release only, and
            // the list is not in version order, so the channel picks the highest it allows. 100 is the most
            // GitHub gives; the default 30 can leave out a site's whole line.
            $json = (new FileSystem())->getContents('https://api.github.com/repos/mindstellar/shopclass/releases?per_page=100');
            $list = $json ? json_decode($json, true) : null;
            self::$waiting = null;
            $choice        = array('release' => null, 'newer' => array());
            if (is_array($list)) {
                $choice        = ReleaseChannel::choose($list, ReleaseChannel::current(), OSCLASS_VERSION, $line);
                self::$waiting = ReleaseChannel::waiting($list, ReleaseChannel::current(), OSCLASS_VERSION);
            }
            $aSelfPackage = $choice['release'];

            // Require a real release payload: a GitHub error body (404 "Not Found", a rate-limit
            // message) is a non-empty array too, but carries no tag_name. Treating it as a release
            // would build a versionless package and, worse, flag the check as a fresh success.
            if (!empty($aSelfPackage['tag_name']) && empty($aSelfPackage['draft'])) {
                if (isset($aSelfPackage['name'])) {
                    $package_info['s_title'] = $aSelfPackage['name'];
                }
                $asset = self::selectReleaseAsset($aSelfPackage['assets'] ?? array());
                if ($asset !== null) {
                    $package_info['s_source_url'] = $asset['browser_download_url'];
                    // GitHub's own digest of the file; the download is refused if it differs.
                    if (preg_match('/^sha256:([a-f0-9]{64})$/i', (string) ($asset['digest'] ?? ''), $digest)) {
                        $package_info['s_sha256'] = strtolower($digest[1]);
                    }
                }
                if (isset($aSelfPackage['tag_name'])) {
                    $package_info['s_new_version'] = ReleaseChannel::version($aSelfPackage);
                    $package_info['s_published_at'] = (string) ($aSelfPackage['published_at'] ?? '');
                }
                $package_info['s_installed_version'] = OSCLASS_VERSION;
                $package_info['s_short_name']        = 'osclass';
                $package_info['s_target_directory']  = ABS_PATH;
                $package_info['a_filtered_files']    = ['oc-content', 'config.php'];
                $package_info['s_prerelease']        = $aSelfPackage['prerelease'] ?? false;
                // The newer X.Y lines, which the screen offers below this one.
                $package_info['a_newer_lines']       = $choice['newer'];
                $isFresh                             = true;
            }
        }
        if (empty($package_info)) {
            $package_info = is_array($saved['package'] ?? null) ? $saved['package'] : null;
            // The saved package is the first choice, so it stands in for one exact version only when it
            // is that version and GitHub did not answer.
            $gotList = !empty($list) && is_array($list) && array_is_list($list);
            if (in_array($line, array(ReleaseChannel::ANY_LINE, ReleaseChannel::SAME_MAJOR), true)
                || (ReleaseChannel::isVersion($line) && ($gotList || ($package_info['s_new_version'] ?? '') !== $line))
            ) {
                $package_info = null;
            }
        }

        return Plugins::applyFilter('osclass_upgrade_package', $package_info);
    }

    /**
     * The newer X.Y lines of a saved or filtered package, without malformed entries, the package itself and versions the site is past.
     *
     * @param array<string,mixed>|null $info
     *
     * @return array<int,array{version:string,from:string}>
     */
    public static function newerLines(?array $info): array
    {
        $lines = array();
        foreach ((array) ($info['a_newer_lines'] ?? array()) as $next) {
            $version = is_array($next) ? ($next['version'] ?? '') : '';
            $from    = is_array($next) ? ($next['from'] ?? '') : '';
            if (is_string($version) && is_string($from) && ReleaseChannel::isVersion($version)
                && $version !== ($info['s_new_version'] ?? '') && version_compare($version, OSCLASS_VERSION, '>')
            ) {
                $lines[] = array('version' => $version, 'from' => $from);
            }
        }

        return $lines;
    }

    /**
     * The newer release the last live check found that needs this site on a newer version
     * first, also when no release can be taken now.
     *
     * @return array{version:string,from:string}|null
     */
    public static function lastWaiting(): ?array
    {
        return self::$waiting;
    }

    /**
     * Pick the Shopclass package asset from a GitHub release's assets list. Prefers
     * `shopclass_v*.zip`, then `osclass_v*.zip`, then any `.zip`, so extra release assets
     * do not break selection. Never take assets[0].
     *
     * @param array<int,array<string,mixed>> $assets GitHub release "assets" array
     *
     * @return array<string,mixed>|null the asset, or null if none suitable
     */
    public static function selectReleaseAsset($assets): ?array
    {
        if (!is_array($assets)) {
            return null;
        }
        $found = array();
        foreach ($assets as $asset) {
            if (!isset($asset['name'], $asset['browser_download_url'])) {
                continue;
            }
            $name = (string)$asset['name'];
            if (preg_match('/^shopclass_v.*\.zip$/i', $name)) {
                $rank = 0;
            } elseif (preg_match('/^osclass_v.*\.zip$/i', $name)) {
                $rank = 1;
            } elseif (substr(strtolower($name), -4) === '.zip') {
                $rank = 2;
            } else {
                continue;
            }
            $found[$rank] = $found[$rank] ?? $asset;
        }
        ksort($found);

        return $found === array() ? null : reset($found);
    }

    /**
     * Extra actions after upgradeProcess is done
     *
     * @return true
     */
    public function afterProcessUpgrade()
    {
        // Check again on the next admin page, so a release that needed this one first is offered.
        osc_update_check_save('core', array('checked' => 0));

        return true;
    }
}
