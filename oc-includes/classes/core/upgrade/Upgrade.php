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

use mindstellar\utility\FileSystem;
use mindstellar\utility\Validate;
use mindstellar\utility\Zip;
use RuntimeException;

/**
 * Class upgrade
 *
 * @package mindstellar\osclass\classes
 */
class Upgrade
{
    /**
     * @var bool
     */
    private $packageInfoValid;

    /**
     * @var \mindstellar\utility\FileSystem
     */
    private $FileSystem;

    /**
     * @var \mindstellar\upgrade\UpgradePackage
     */
    private $objPackage;

    /**
     * Upgrade constructor.
     *
     * @param \mindstellar\upgrade\UpgradePackage $packageObj
     */
    public function __construct(UpgradePackage $packageObj)
    {
        $this->objPackage = $packageObj;
        $this->validatePackageInfo();
        $this->FileSystem = new FileSystem();
    }

    /**
     * Flag the package info as usable, and reject a checksum-carrying package from a host
     * that is not on the allowlist.
     *
     * @return void
     * @throws \RuntimeException when a verified download points outside the allowed hosts
     */
    private function validatePackageInfo()
    {
        $this->packageInfoValid = false;
        if (is_array($this->objPackage->getFilteredFiles())
            && Validate::httpUrl($this->objPackage->getSourceUrl())
        ) {
            $this->packageInfoValid = true;
        }

        // Only a checksum-carrying package (resolved through the Catalog, always a GitHub
        // release asset) is held to the host allowlist; a package resolved from a site's own
        // "Plugin/Theme update URI" never gets a checksum and is left free to point anywhere,
        // as it always has, so existing self-hosted update setups keep working.
        if ($this->packageInfoValid
            && $this->objPackage->getSha256() !== null
            && !FileSystem::isPackageDownloadUrl($this->objPackage->getSourceUrl())
        ) {
            throw new RuntimeException(
                __('Package source host is not on the allowed list for verified downloads.')
            );
        }
    }

    /**
     * Do an actual upgrade
     *
     * @return void
     * @throws \RuntimeException when the package info is invalid, incompatible or not upgradable
     * @throws \Exception
     */
    public function doUpgrade()
    {
        if ($this->packageInfoValid !== true) {
            throw new RuntimeException(__('Unable to follow upgrade, invalid package info'));
        }
        if ($this->objPackage->isCompatible() && $this->objPackage->isUpgradable()) {
            $this->processUpgrade();
        } else {
            throw new RuntimeException($this->objPackage->getTitle() . ' ' . 'is not compatible/upgradable.');
        }
    }

    /**
     * The folder holding the package's index.php: the zip root, or one of its allowed
     * top-level folders, or null when there is none.
     *
     * @param string        $extracted
     * @param array<string> $folders
     *
     * @return string|null
     */
    public static function packageRoot(string $extracted, array $folders): ?string
    {
        if (file_exists($extracted . '/index.php')) {
            return $extracted;
        }
        foreach ($folders as $folder) {
            if ($folder !== '' && file_exists($extracted . '/' . $folder . '/index.php')) {
                return $extracted . '/' . $folder;
            }
        }

        return null;
    }

    /**
     * The PHP version a package needs, when this server runs an older one. A release states it in
     * the Composer platform check it ships; a package without one needs nothing. Only the first
     * PHP_VERSION_ID floor is read, which is the one Composer writes for `require.php`.
     *
     * @param string $root package root, see packageRoot()
     * @param string $php  the server's PHP version
     *
     * @return string|null the version needed, or null when $php is new enough
     */
    public static function phpNeeded(string $root, string $php): ?string
    {
        $file = $root . '/oc-includes/vendor/composer/platform_check.php';
        $code = is_file($file) ? (string) file_get_contents($file) : '';
        if (!preg_match('/PHP_VERSION_ID\s*>=\s*(\d{5,6})\b/', $code, $m)) {
            return null;
        }
        $id    = (int) $m[1];
        $floor = intdiv($id, 10000) . '.' . intdiv($id % 10000, 100) . '.' . ($id % 100);

        return version_compare($php, $floor, '<') ? $floor : null;
    }

    /**
     * The version a site must reach before it takes this package, when $installed is older.
     * A core release states it as OSCLASS_UPDATE_FROM; any other package needs nothing.
     *
     * @param string $root      package root, see packageRoot()
     * @param string $installed the site's version
     *
     * @return string|null
     */
    public static function versionNeeded(string $root, string $installed): ?string
    {
        $file = $root . '/oc-includes/osclass/default-constants.php';
        $code = is_file($file) ? (string) file_get_contents($file) : '';
        if (!preg_match("/define\\('OSCLASS_UPDATE_FROM',\\s*'(\\d+\\.\\d+\\.\\d+)'\\)/", $code, $m)) {
            return null;
        }

        return version_compare($installed, $m[1], '<') ? $m[1] : null;
    }

    /**
     * Target paths the package would write but this PHP user cannot. A new file counts as
     * writable when its nearest existing parent folder is; one that would not change does not count.
     *
     * @param string        $originDir
     * @param string        $targetDir
     * @param array<string> $filter    names sync() skips
     * @param int           $limit     stop after this many
     *
     * @return array<string>
     */
    public static function unwritable(string $originDir, string $targetDir, array $filter = [], int $limit = 6): array
    {
        $originDir = rtrim($originDir, '/\\');
        $targetDir = rtrim($targetDir, '/\\');
        $iterator  = (new \mindstellar\utility\FileSystem())->filteredIterator($originDir, $filter, \RecursiveIteratorIterator::LEAVES_ONLY);

        $blocked = [];
        $checked = [];
        foreach ($iterator as $file) {
            $target = $targetDir . substr($file->getPathname(), strlen($originDir));
            $path   = $target;
            while (!file_exists($path) && dirname($path) !== $path) {
                $path = dirname($path);
            }
            if (isset($checked[$path])) {
                continue;
            }
            $checked[$path] = true;
            if (!is_writable($path) && !FileSystem::sameContent($file->getPathname(), $path)) {
                $blocked[] = $path;
                if (count($blocked) >= $limit) {
                    break;
                }
            }
        }

        return $blocked;
    }

    /**
     * Replace $targetDir/$name with $originDir/$name whole, or change nothing and return false.
     * On success the package folder is gone, so a later sync() does not copy it again.
     *
     * @param string $originDir the unpacked package
     * @param string $targetDir the site
     * @param string $name      a top-level folder, e.g. oc-includes
     *
     * @return bool true when the folder was swapped
     * @throws \Exception
     */
    public static function swapFolder(string $originDir, string $targetDir, string $name): bool
    {
        $source = rtrim($originDir, '/\\') . '/' . $name;
        $live   = rtrim($targetDir, '/\\') . '/' . $name;
        $staged = $live . '.new';
        $old    = $live . '.old';
        if (!is_dir($source) || is_link($source) || !is_dir($live) || is_link($live)) {
            return false;
        }

        // Spare folders from an earlier run that stopped; the live folder is whole.
        self::removeQuietly([$staged, $old]);

        // The package usually sits on the same disk, so a rename is enough; else copy it next to the site.
        $moved = @rename($source, $staged);
        try {
            if (!$moved) {
                (new FileSystem())->sync($source, $staged);
            }
        } catch (\Throwable $e) {
            return self::unstage($moved, $source, $staged);
        }
        if (!@rename($live, $old)) {
            return self::unstage($moved, $source, $staged);
        }
        if (!@rename($staged, $live)) {
            // Should this fail too, the sync after us builds the live folder from the package.
            @rename($old, $live);

            return self::unstage($moved, $source, $staged);
        }
        // The new folder is live; what cannot be removed now goes at the next update.
        self::removeQuietly([$old, $source]);

        return true;
    }

    /**
     * Put the package folder back whole after a failed swap, for the file-by-file copy.
     *
     * @param bool   $moved  whether the package folder was renamed to $staged
     * @param string $source
     * @param string $staged
     *
     * @return bool always false, for swapFolder() to return
     * @throws \Exception when the folder cannot be copied back either
     */
    private static function unstage(bool $moved, string $source, string $staged): bool
    {
        if ($moved && !@rename($staged, $source)) {
            (new FileSystem())->sync($staged, $source);
        }
        self::removeQuietly([$staged]);

        return false;
    }

    /**
     * Remove paths, logging instead of failing when one cannot go.
     *
     * @param array<string> $paths
     *
     * @return void
     */
    private static function removeQuietly(array $paths): void
    {
        try {
            (new FileSystem())->remove($paths);
        } catch (\Throwable $e) {
            error_log('upgrade: not removed: ' . implode(', ', $paths) . ': ' . $e->getMessage());
        }
    }

    /**
     * Make sure the downloads folder exists and this PHP user can write to it.
     *
     * @param string $path
     *
     * @return bool
     */
    public static function downloadsReady(string $path): bool
    {
        if (!is_dir($path)) {
            @mkdir($path, 0755, true);
        }

        return is_dir($path) && is_writable($path);
    }

    /**
     * Download a package zip, check it against $sha256 when given, and unzip it into a new
     * folder under $downloadsPath. The zip is always removed, and so is the folder on a failure.
     *
     * @param string      $url
     * @param string|null $sha256
     * @param string      $downloadsPath ends with a slash; see downloadsReady()
     * @param string      $prefix        start of the unique file name
     *
     * @return string|null the extracted folder, or null when the download failed or did not match
     * @throws \UnexpectedValueException when the zip cannot be unzipped
     * @throws \Exception
     */
    public static function stagePackage(string $url, ?string $sha256, string $downloadsPath, string $prefix): ?string
    {
        $fs          = new FileSystem();
        $uniqueId    = $fs->generateUniqueId($prefix);
        $zipFile     = $downloadsPath . $uniqueId . '.zip';
        $extractPath = $downloadsPath . $uniqueId;

        try {
            $downloaded = $fs->downloadFile($url, $zipFile, null, true, $sha256);
            if (!$downloaded) {
                return null;
            }
            if ((new Zip())->unzipFile($downloaded, $extractPath) !== 1) {
                throw new \UnexpectedValueException(__('Unable to unzip package file.'));
            }

            return $extractPath;
        } catch (\Throwable $e) {
            // A failed unzip can leave partial output behind.
            $fs->remove($extractPath);
            throw $e;
        } finally {
            $fs->remove($zipFile);
        }
    }

    /**
     * Explain which files block the upgrade and how to get past it.
     *
     * @param array<string> $paths
     *
     * @return string
     */
    private static function unwritableMessage(array $paths): string
    {
        $user = \mindstellar\admin\SystemChecks::userName(function_exists('posix_geteuid') ? posix_geteuid() : null);

        return sprintf(
            __('Nothing was changed. The web server user (%1$s) cannot write to: %2$s. Give that user write access, or run "php oc-cli.php core:update" as the owner of the files.'),
            $user !== '' ? $user : __('unknown'),
            implode(', ', array_map(static fn ($p) => str_replace(ABS_PATH, '', $p), $paths))
        );
    }

    /**
     * process package upgrade
     *
     * @return void
     * @throws \RuntimeException on a zip whose layout has no index.php at the expected root
     * @throws \Exception
     */
    private function processUpgrade()
    {
        $extracted_package_path = $this->downloadPackageAndExtract();
        if (!$extracted_package_path) {
            throw new RuntimeException(__('The download failed, or did not match its checksum. Nothing was changed.'));
        }

        $maintenanceWas = osc_maintenance_saved(ABS_PATH . '.maintenance');
        try {
            $originDir = self::packageRoot($extracted_package_path, $this->objPackage->getFolderNames());
            if ($originDir === null) {
                throw new RuntimeException(
                    __("Invalid Zip package, it's not in valid format.")
                );
            }

            $needs = self::phpNeeded($originDir, PHP_VERSION);
            if ($needs !== null) {
                throw new RuntimeException(sprintf(
                    __('Nothing was changed. This update needs PHP %1$s or newer, and this server runs PHP %2$s. Ask your host to upgrade PHP, then update again.'),
                    $needs,
                    PHP_VERSION
                ));
            }

            $first = self::versionNeeded($originDir, OSCLASS_VERSION);
            if ($first !== null) {
                throw new RuntimeException(sprintf(
                    __('Nothing was changed. This update needs ShopClass %1$s or newer first. Update to %1$s, then update again.'),
                    $first
                ));
            }

            $blocked = self::unwritable(
                $originDir,
                $this->objPackage->getTargetDirectory(),
                $this->objPackage->getFilteredFiles()
            );
            if ($blocked !== []) {
                throw new RuntimeException(self::unwritableMessage($blocked));
            }

            // Enable maintenance mode. The marker locks visitors out even when the admin
            // has chosen banner-only maintenance, since files are being replaced.
            $this->FileSystem->writeToFile(ABS_PATH . '.maintenance', OSC_MAINTENANCE_UPGRADE_MARKER);

            if ($this->FileSystem->exists($originDir)) {
                // A folder that cannot be swapped is copied file by file by the sync below.
                foreach ($this->objPackage->getSwapFolders() as $folder) {
                    self::swapFolder($originDir, $this->objPackage->getTargetDirectory(), $folder);
                }
                try {
                    $this->FileSystem->sync(
                        $originDir . '/',
                        $this->objPackage->getTargetDirectory(),
                        array(),
                        $this->objPackage->getFilteredFiles() //Don't overwrite these files or directory while upgrading
                    );
                } catch (RuntimeException $e) {
                    // The PHP extension of Imunify360, a security tool of many hosts.
                    throw extension_loaded('i360') ? new RuntimeException(
                        $e->getMessage() . ' ' . __('This server uses Imunify360, which can stop PHP from changing files. Try again, or ask your host to allow the update.'),
                        0,
                        $e
                    ) : $e;
                }
                // A server that caches compiled PHP would otherwise keep running the old files.
                if (function_exists('opcache_reset')) {
                    @opcache_reset();
                }
                self::loadNewAutoload($this->objPackage->getTargetDirectory());
            } else {
                throw new RuntimeException(
                    $originDir . ' '
                    . __("doesn't exists, unknown error occurred while downloading and extracting package.")
                );
            }

            $this->objPackage->afterProcessUpgrade();
        } finally {
            // Runs on a thrown error too: maintenance mode goes back to how the owner had it.
            $this->FileSystem->remove($extracted_package_path);
            osc_maintenance_put_back(ABS_PATH . '.maintenance', $maintenanceWas);
            osc_purge_page_cache('upgrade');
        }
    }

    /**
     * Register the new release's Composer class maps ahead of the old ones, so classes first
     * loaded after the file swap in this request resolve to the new files.
     *
     * @param string $root the swapped install root
     *
     * @return bool true when the new maps were registered
     */
    public static function loadNewAutoload(string $root): bool
    {
        $dir = rtrim($root, '/') . '/oc-includes/vendor/composer/';
        if (!is_file($dir . 'autoload_psr4.php') || !is_file($dir . 'autoload_classmap.php')
            || !class_exists(\Composer\Autoload\ClassLoader::class, false)
        ) {
            return false;
        }
        try {
            $read = static fn (string $file) => include $file;
            $psr4 = $read($dir . 'autoload_psr4.php');
            $classMap = $read($dir . 'autoload_classmap.php');
            if (!is_array($psr4) || !is_array($classMap)) {
                return false;
            }
            $loader = new \Composer\Autoload\ClassLoader();
            $loader->addClassMap($classMap);
            foreach ($psr4 as $prefix => $paths) {
                $loader->setPsr4($prefix, $paths);
            }
            $loader->register(true);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Download and extract upgrade package
     *
     * @return bool|string return extracted package path on success or false on failure.
     * @throws \Exception
     */
    private function downloadPackageAndExtract()
    {
        $download_path = CONTENT_PATH . 'downloads/';
        if (!self::downloadsReady($download_path)) {
            throw new RuntimeException(self::unwritableMessage([$download_path]));
        }

        return self::stagePackage(
            $this->objPackage->getSourceUrl(),
            $this->objPackage->getSha256(),
            $download_path,
            'package_'
        ) ?? false;
    }
}
