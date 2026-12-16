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

namespace mindstellar\language;

use mindstellar\exception\ConflictException;
use mindstellar\market\Compatibility;
use mindstellar\routing\ReservedSlugs;
use OSCLocale;
use Page;

/**
 * Language writes for the languages screen: edit, enable or disable for the website or
 * oc-admin, delete, and install from a translation manifest.
 */
final class LanguageService
{
    /** delete() outcomes. */
    public const DELETED    = 'deleted';
    public const DIR_KEPT   = 'dir_kept';
    public const FAILED     = 'failed';
    public const IS_DEFAULT = 'default';
    public const IS_CURRENT = 'current';

    /** Translation files a language is installed with, fetched from the i18n repository. */
    public const FILES = array('locale.json', 'mail.json', 'theme.po', 'core.po', 'messages.po', 'theme.mo', 'core.mo', 'messages.mo');

    /** Locale codes accepted for downloads and catalogue paths. */
    public const LOCALE_PATTERN = '/^[a-z]{2,3}(_[A-Z]{2})?$/D';

    public function __construct(private OSCLocale $locales, private Page $pages)
    {
    }

    public static function make(): self
    {
        return new self(OSCLocale::getInstance(), Page::getInstance());
    }

    /**
     * The languages the i18n repository publishes, keyed by locale code, each resolved for this
     * core and PHP by resolve(). Static, as the installer calls it before there is a database.
     *
     * @param (callable(string): (string|false))|null $fetch reads a URL; osc_file_get_contents() when null
     * @param string|null                             $core  defaults to OSCLASS_VERSION
     * @param string|null                             $php   defaults to PHP_VERSION
     *
     * @return array<string,array<string,mixed>>|null null when the list could not be read
     */
    public static function published(?callable $fetch = null, ?string $core = null, ?string $php = null): ?array
    {
        $list = json_decode((string) ($fetch ?? 'osc_file_get_contents')(osc_get_i18n_repository_url()), true);
        if (!is_array($list)) {
            return null;
        }
        $published = array();
        foreach ($list as $entry) {
            if (is_array($entry) && isset($entry['locale_code'])) {
                $published[(string) $entry['locale_code']] = self::resolve($entry, $core, $php);
            }
        }

        return $published;
    }

    /**
     * A locale_list.json entry as this site sees it: the newest of the entry and its `versions` items
     * whose `requires` and `requires_php` fit, with `blocked` and `reason` set when none fits.
     *
     * @param array<string,mixed> $entry
     *
     * @return array<string,mixed>
     */
    public static function resolve(array $entry, ?string $core = null, ?string $php = null): array
    {
        $plain = $entry;
        unset($plain['versions'], $plain['blocked'], $plain['reason']);
        $shared = $plain;
        unset($shared['version'], $shared['requires'], $shared['requires_php'], $shared['path']);
        $candidates = array($plain);
        foreach (is_array($entry['versions'] ?? null) ? $entry['versions'] : array() as $item) {
            if (is_array($item)) {
                unset($item['versions'], $item['blocked'], $item['reason']);
                $candidates[] = array('locale_code' => $plain['locale_code'] ?? '') + $item + $shared;
            }
        }
        $picked  = Compatibility::pickBestVersion($candidates, $core, $php) ?? $plain;
        $verdict = Compatibility::evaluate($picked, $core, $php);

        return $picked + array('blocked' => $verdict['blocked'], 'reason' => $verdict['blocked'] ? $verdict['reason'] : '');
    }

    /**
     * Why a language package's locale.json, or a published entry, cannot be installed on this
     * core and PHP; null when it fits or declares nothing.
     *
     * @param array<string,mixed> $manifest
     */
    public static function refusal(array $manifest, ?string $core = null, ?string $php = null): ?string
    {
        $verdict = Compatibility::evaluate($manifest, $core, $php);

        return $verdict['blocked'] ? $verdict['reason'] : null;
    }

    /**
     * The published languages in alphabetical order of their display name, locale-aware when
     * the intl extension is there.
     *
     * @param array<string,array<string,mixed>> $published published()'s answer
     *
     * @return array<int,array<string,mixed>>
     */
    public static function sortedByName(array $published): array
    {
        $collator = class_exists(\Collator::class) ? new \Collator('root') : null;
        $list     = array_values($published);
        usort($list, static function (array $a, array $b) use ($collator): int {
            $left  = (string) ($a['name'] ?? $a['locale_code'] ?? '');
            $right = (string) ($b['name'] ?? $b['locale_code'] ?? '');

            return $collator !== null ? (int) $collator->compare($left, $right) : strnatcasecmp($left, $right);
        });

        return $list;
    }

    /**
     * Download a language's translation files into its folder. Static, as the installer
     * calls it before there is a database.
     *
     * @param (callable(string): (string|false))|null $fetch reads a URL; osc_file_get_contents() when null
     * @param string                                  $path  the entry's `path`, a repository folder; src/translations/<code>/ when empty
     *
     * @return int|null files that could not be downloaded, or null when the code is not a locale code,
     *                  the path is not a plain repository folder, or the folder could not be made
     */
    public static function downloadFiles(string $code, ?callable $fetch = null, string $path = ''): ?int
    {
        $source = self::sourceFolder($code, $path);
        // The code names a folder, so only a locale code such as "en" or "en_US" is taken.
        if (!preg_match(self::LOCALE_PATTERN, $code) || $source === null) {
            return null;
        }
        $fetch ??= 'osc_file_get_contents';
        $dir     = osc_translations_path() . $code . '/';
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return null;
        }
        $failed = 0;
        foreach (self::FILES as $file) {
            $body = $fetch(osc_get_i18n_repository_url($source . $file));
            if ($body && file_put_contents($dir . $file, $body) !== false) {
                continue;
            }
            $failed++;
        }

        return $failed;
    }

    /**
     * Install a language from the translation repository: its manifest entry and e-mail
     * templates, then its files. A language installed this way leaves the pending-update list,
     * and one that needs a newer Shopclass or PHP is refused with refusal()'s reason.
     *
     * @param array<string,mixed>                     $manifest its entry in published()
     * @param (callable(string): (string|false))|null $fetch    reads a URL; osc_file_get_contents() when null
     *
     * @return array{saved:bool,mail:bool,failed:?int,kept:array<int,string>,refused:?string} whether the
     *         language's row was saved (nothing else is done when it was not), whether the e-mail templates
     *         were imported, downloadFiles()'s answer, the e-mails that kept the admin's changes, and why it was refused
     */
    public function importPublished(string $code, array $manifest, ?callable $fetch = null): array
    {
        $path    = (string) ($manifest['path'] ?? '');
        $refused = self::refusal($manifest) ?? (self::sourceFolder($code, $path) === null ? __('The translation repository lists an invalid folder for this language.') : null);
        if ($refused !== null || !$this->saveLocale($manifest, $code)) {
            return array('saved' => false, 'mail' => false, 'failed' => 0, 'kept' => array(), 'refused' => $refused);
        }
        $fetch ??= 'osc_file_get_contents';
        $mails   = $this->importMails($fetch(osc_get_i18n_repository_url(self::sourceFolder($code, $path) . 'mail.json')));
        $failed  = self::downloadFiles($code, $fetch, $path);
        if ($failed !== null) {
            self::dropPendingUpdate($code);
        }

        return array('saved' => true, 'mail' => $mails !== null, 'failed' => $failed, 'kept' => $mails['kept'] ?? array(), 'refused' => null);
    }

    /**
     * Whether every language folder in a package zip is installed already; false for a zip
     * with none.
     */
    public function packageInstalled(string $zipFile): bool
    {
        $codes = array();
        $zip   = class_exists(\ZipArchive::class) ? new \ZipArchive() : null;
        if ($zip !== null && $zip->open($zipFile) === true) {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $top = strstr((string) $zip->getNameIndex($i), '/', true);
                if (is_string($top) && preg_match('/^[a-z]{2,3}_[A-Za-z]{2,4}$/', $top) === 1) {
                    $codes[$top] = true;
                }
            }
            $zip->close();
        }
        foreach (array_keys($codes) as $code) {
            if (!is_array($this->locales->findByPrimaryKey((string) $code))) {
                return false;
            }
        }

        return $codes !== array();
    }

    /**
     * Why a package zip cannot be installed here: refusal() of the first locale.json that needs a
     * newer Shopclass or PHP; null when every one fits.
     */
    public static function packageRefusal(string $zipFile): ?string
    {
        $zip = class_exists(\ZipArchive::class) ? new \ZipArchive() : null;
        if ($zip === null || $zip->open($zipFile) !== true) {
            return null;
        }
        $refused = null;
        for ($i = 0; $i < $zip->numFiles && $refused === null; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (basename($name) === 'locale.json') {
                $manifest = json_decode((string) $zip->getFromIndex($i), true);
                $refused  = is_array($manifest) ? self::refusal($manifest) : null;
            }
        }
        $zip->close();

        return $refused;
    }

    /**
     * The language the admin login offers: the admin default when it is on for oc-admin, else the
     * first language on for oc-admin.
     */
    public static function adminLoginLocale(): string
    {
        $enabled = array_column(osc_all_enabled_locales_for_admin(), 'pk_c_code');
        $default = (string) osc_admin_language();

        return in_array($default, $enabled, true) ? $default : (string) ($enabled[0] ?? $default);
    }

    /**
     * Turn a language on for the website, or for oc-admin. Its category names are filled in first.
     *
     * @return int rows changed
     */
    public function enable(string $code, bool $admin = false): int
    {
        osc_translate_categories($code);
        $changed = LocaleStore::update($code, array($admin ? 'b_enabled_bo' : 'b_enabled' => 1));
        if (!$admin && $changed > 0) {
            $this->syncPrefixes();
        }

        return $changed;
    }

    /**
     * The saved URL prefixes, checked against routes, root categories and pages.
     */
    public function prefixes(): LanguagePrefixes
    {
        return LanguagePrefixes::load(ReservedSlugs::prefixClash(...));
    }

    /**
     * Renames the URL prefix of an installed language and saves it; the old prefix is kept for
     * redirects. An empty or unchanged prefix, or the default language, changes nothing.
     *
     * @return bool whether a new prefix was saved
     * @throws ConflictException when the language is not installed or the prefix is refused
     */
    public function setPrefix(string $code, string $prefix): bool
    {
        $prefix   = strtolower(trim($prefix));
        $prefixes = $this->prefixes();
        if ($prefix === '' || $code === $prefixes->defaultCode() || $prefix === ($prefixes->prefixFor($code) ?? '')) {
            return false;
        }
        if ($this->locales->findByCode($code) === array()) {
            throw new ConflictException(_m('Language id isn\'t in the correct format'));
        }
        $error = $prefixes->rename($code, $prefix);
        if ($error !== null) {
            throw new ConflictException($error);
        }

        return $prefixes->save();
    }

    /**
     * Bring the saved prefixes in line with the languages: each enabled language gets one if it
     * has none, and the default language gives up its own (kept for redirects). Stored prefixes
     * are never renamed, and a disabled language keeps its prefix.
     *
     * @return bool whether anything was saved
     */
    public function syncPrefixes(): bool
    {
        $prefixes = $this->prefixes();
        $before   = $prefixes->toJson();
        $enabled  = array_values(array_map('strval', array_column($this->locales->listAllEnabled(), 'pk_c_code')));
        $prefixes->setDefault($prefixes->defaultCode(), $enabled);
        $prefixes->seed($enabled);

        return $prefixes->toJson() !== $before && $prefixes->save();
    }

    /**
     * Make a language the default for the website, or for oc-admin. It must be on there.
     *
     * @throws ConflictException for a language that is missing or off where it would be the default
     */
    public function makeDefault(string $code, bool $admin = false): void
    {
        $locale = $this->locales->findByCode($code)[0] ?? null;
        if ($locale === null || (int) $locale[$admin ? 'b_enabled_bo' : 'b_enabled'] !== 1) {
            throw new ConflictException($admin
                ? _m('Turn the language on for oc-admin before you make it the admin default')
                : _m('Turn the language on for the website before you make it the default'));
        }
        osc_set_preference($admin ? 'admin_language' : 'language', $code);
        if (!$admin) {
            $this->syncPrefixes();
        }
    }

    /**
     * Turn a language off for the website, or for oc-admin.
     *
     * @return int rows changed
     * @throws ConflictException for the default language of the website or of oc-admin
     */
    public function disable(string $code, bool $admin = false): int
    {
        $default = $admin ? osc_admin_language() : osc_language();
        if ($default == $code) {
            throw new ConflictException(sprintf($admin
                ? _m("%s can't be disabled for oc-admin because it's the admin default language")
                : _m("%s can't be disabled because it's the default language"), $code));
        }

        return LocaleStore::update($code, array($admin ? 'b_enabled_bo' : 'b_enabled' => 0));
    }

    /**
     * Delete a language's rows and its translation folder. The language this admin is using
     * and the default language of the website or of oc-admin are refused.
     *
     * @return string one of the outcome constants
     */
    public function delete(string $code, string $adminLocale): string
    {
        if ($code === $adminLocale) {
            return self::IS_CURRENT;
        }
        if ($code === osc_language() || $code === osc_admin_language()) {
            return self::IS_DEFAULT;
        }
        if (!$this->locales->deleteLocale($code)) {
            return self::FAILED;
        }
        osc_purge_page_cache('language');
        self::dropPendingUpdate($code);

        return osc_deleteDir(osc_translations_path() . $code) ? self::DELETED : self::DIR_KEPT;
    }

    /**
     * Add or refresh a language from its manifest entry, with its e-mail templates.
     *
     * @param array<string,mixed> $manifest one entry of the translation repository's list
     * @param string|false        $mailJson the language's mail.json, or false when it was not fetched
     *
     * @return array{written:array<int,string>,kept:array<int,string>}|null the e-mails written and the
     *         ones that kept the admin's changes; null when the language's row could not be saved or its
     *         e-mail templates could not be imported
     */
    public function install(array $manifest, string $code, $mailJson): ?array
    {
        return $this->saveLocale($manifest, $code) ? $this->importMails($mailJson) : null;
    }

    /**
     * Add or refresh a language's t_locale row. A failed save goes to the activity log with the
     * database error, as the admin is only told that it failed.
     *
     * @param array<string,mixed> $manifest the language's locale.json, or its entry in published()
     */
    public function saveLocale(array $manifest, string $code = ''): bool
    {
        if ($this->locales->insertLocaleInfo($manifest, $code) !== false) {
            return true;
        }
        $code = $code !== '' ? $code : (string) ($manifest['locale_code'] ?? '');
        \Log::getInstance()->insertLog('language', 'save_failed', 0, $code . ': ' . $this->locales->getErrorDesc(), 'admin', 0);

        return false;
    }

    /**
     * Take a language off the saved pending-update list, so the toolbar count matches the languages screen.
     */
    private static function dropPendingUpdate(string $code): void
    {
        $pending = osc_update_check_state('languages');
        if (($k = array_search($code, $pending['to_update'], true)) !== false) {
            unset($pending['to_update'][$k]);
            $pending['to_update'] = array_values($pending['to_update']);
            $pending['count']     = count($pending['to_update']);
            osc_update_check_save('languages', $pending);
        }
    }

    /**
     * The repository folder a language's files are read from, or null when `path` is not a plain
     * relative folder.
     */
    private static function sourceFolder(string $code, string $path): ?string
    {
        if ($path === '') {
            return 'src/translations/' . $code . '/';
        }
        $path = trim($path, '/');

        return preg_match('#^(?!.*(?:^|/)\.{1,2}(?:/|$))[A-Za-z0-9._-]+(?:/[A-Za-z0-9._-]+)*$#D', $path) ? $path . '/' : null;
    }

    /**
     * @param string|false $mailJson the language's mail.json, or false when there is none
     *
     * @return array{written:array<int,string>,kept:array<int,string>}|null
     */
    private function importMails($mailJson): ?array
    {
        return $mailJson ? $this->pages->importEmailTemplates($mailJson) : array('written' => array(), 'kept' => array());
    }
}
