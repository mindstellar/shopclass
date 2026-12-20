<?php

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace mindstellar\market;

/**
 * Class Compatibility
 *
 * Decides whether a plugin or theme is safe to install, update, or keep
 * running against the current core and PHP versions, from the
 * `Requires Shopclass` / `Requires PHP` header fields (or a catalog entry carrying
 * the same keys). `Tested up to` is read but never judged: an older one does not
 * mean the package fails on a newer core.
 *
 * @package mindstellar\market
 */
final class Compatibility
{
    /** Declared and compatible with the running core/PHP. */
    public const OK = 'ok';

    /** Neither `requires` nor `requires_php` is declared. */
    public const UNDECLARED = 'undeclared';

    /** @deprecated 7.1.0 `evaluate()` no longer returns it; `tested_up_to` is not judged. */
    public const UNTESTED = 'untested';

    /** `requires` is above the running core, or `requires_php` is above the running PHP. */
    public const INCOMPATIBLE = 'incompatible';

    /** Plugin versions older than these break on this core, though their header allows it. */
    private const BROKEN_BELOW = [
        'listing-import' => '0.3.0',
    ];

    /**
     * Not instantiable: every entry point on this class is static.
     */
    private function __construct()
    {
    }

    /**
     * Verdict on whether a package may be installed or kept running here.
     *
     * @param array<string,mixed> $info        a Plugins::getInfo() / WebThemes::loadThemeInfo() array,
     *                                         or a catalog entry carrying the same 'requires' /
     *                                         'requires_php' keys
     * @param string|null         $coreVersion defaults to OSCLASS_VERSION
     * @param string|null         $phpVersion  defaults to PHP_VERSION
     *
     * @return array{status:string, blocked:bool, reason:string} `reason` is a
     *               translated, human-readable sentence ('' when status is OK)
     */
    public static function evaluate(array $info, ?string $coreVersion = null, ?string $phpVersion = null): array
    {
        $coreVersion = $coreVersion ?? OSCLASS_VERSION;
        $phpVersion  = $phpVersion ?? PHP_VERSION;

        $requires    = self::normalize((string) ($info['requires'] ?? ''));
        $requiresPhp = self::normalize((string) ($info['requires_php'] ?? ''));

        if ($requires !== null && version_compare($requires, self::releaseVersion($coreVersion), '>')) {
            return [
                'status'  => self::INCOMPATIBLE,
                'blocked' => true,
                'reason'  => sprintf(
                    __('Requires Shopclass %1$s or newer (you have %2$s).'),
                    $requires,
                    $coreVersion
                ),
            ];
        }

        if ($requiresPhp !== null && version_compare($requiresPhp, $phpVersion, '>')) {
            return [
                'status'  => self::INCOMPATIBLE,
                'blocked' => true,
                'reason'  => sprintf(__('Requires PHP %1$s (you have %2$s).'), $requiresPhp, $phpVersion),
            ];
        }

        if ($requires !== null || $requiresPhp !== null) {
            return ['status' => self::OK, 'blocked' => false, 'reason' => ''];
        }

        return [
            'status'  => self::UNDECLARED,
            'blocked' => false,
            'reason'  => __('Compatibility with this Shopclass version has not been declared.'),
        ];
    }

    /**
     * The version a plugin must reach to work on this core, when the installed one is known to break here.
     *
     * @param string $slug    the plugin's folder name
     * @param string $version its installed version
     *
     * @return string|null the version to update to, or null when this one is fine
     */
    public static function brokenBelow(string $slug, string $version): ?string
    {
        $minimum = self::BROKEN_BELOW[$slug] ?? null;

        return $minimum !== null && $version !== '' && version_compare($version, $minimum, '<') ? $minimum : null;
    }

    /**
     * Why a plugin or theme header needs a newer Shopclass or PHP than this site runs, or null when it fits.
     *
     * @param array<string,mixed> $info
     */
    public static function reason(array $info): ?string
    {
        $verdict = self::evaluate($info);

        return $verdict['blocked'] ? $verdict['reason'] : null;
    }

    /**
     * Highest entry whose `requires` <= core and `requires_php` <= PHP.
     *
     * @param array<int,array<string,mixed>> $versions    list of arrays each having at least 'version' and
     *                                                     optionally 'requires' / 'requires_php'
     * @param string|null                     $coreVersion defaults to OSCLASS_VERSION
     * @param string|null                     $phpVersion  defaults to PHP_VERSION
     *
     * @return array<string,mixed>|null the winning entry, or null when none qualifies
     */
    public static function pickBestVersion(
        array $versions,
        ?string $coreVersion = null,
        ?string $phpVersion = null
    ): ?array {
        $coreVersion = $coreVersion ?? OSCLASS_VERSION;
        $phpVersion  = $phpVersion ?? PHP_VERSION;

        $best = null;
        foreach ($versions as $entry) {
            if (!isset($entry['version']) || $entry['version'] === '') {
                continue;
            }

            $requires    = self::normalize((string) ($entry['requires'] ?? ''));
            $requiresPhp = self::normalize((string) ($entry['requires_php'] ?? ''));

            if ($requires !== null && version_compare($requires, self::releaseVersion($coreVersion), '>')) {
                continue;
            }
            if ($requiresPhp !== null && version_compare($requiresPhp, $phpVersion, '>')) {
                continue;
            }

            if ($best === null || version_compare((string) $entry['version'], (string) $best['version'], '>')) {
                $best = $entry;
            }
        }

        return $best;
    }

    /**
     * Short badge label for the admin UI, e.g. "Works with 7.1" / "Needs 7.2 or newer".
     *
     * @param array<string,mixed> $info        the package header / catalog entry
     * @param string|null         $coreVersion defaults to OSCLASS_VERSION
     *
     * @return string
     */
    public static function badgeLabel(array $info, ?string $coreVersion = null): string
    {
        $coreVersion = $coreVersion ?? OSCLASS_VERSION;

        return self::verdictLabel(self::evaluate($info, $coreVersion)['status'], $info, $coreVersion);
    }

    /**
     * The same label for a verdict already decided elsewhere, so a screen that carries a
     * status does not re-evaluate it and risk disagreeing with itself.
     *
     * One fact per state, each about *this* install: what it needs when it cannot run here,
     * and the version it works with otherwise.
     *
     * @param string              $status      self::OK / INCOMPATIBLE / UNDECLARED
     * @param array<string,mixed> $info        the package header / catalog entry
     * @param string|null         $coreVersion defaults to OSCLASS_VERSION
     *
     * @return string
     */
    public static function verdictLabel(string $status, array $info, ?string $coreVersion = null): string
    {
        $coreVersion = $coreVersion ?? OSCLASS_VERSION;

        switch ($status) {
            case self::INCOMPATIBLE:
                $requires = self::normalize((string) ($info['requires'] ?? ''));
                if ($requires !== null && version_compare($requires, self::releaseVersion($coreVersion), '>')) {
                    return sprintf(__('Needs %s or newer'), self::minor($requires));
                }

                $requiresPhp = self::normalize((string) ($info['requires_php'] ?? ''));

                return $requiresPhp !== null
                    ? sprintf(__('Needs PHP %s'), self::minor($requiresPhp))
                    : __('Not compatible');
            case self::UNDECLARED:
                return __('No version declared');
            default:
                return sprintf(__('Works with %s'), self::minor($coreVersion));
        }
    }

    /**
     * The supported-range label a catalog listing shows instead of a baked verdict, e.g.
     * "Works with 6.0 – 6.1" or "6.0 and newer". Takes the package's own published
     * `requires_min` / `tested_max` (docs/MARKET.md §5) — never a core version — so unlike
     * `badgeLabel()` this does no `version_compare()` against the running install and is
     * exactly the same string on every site regardless of what core version reads it. It
     * says what the package supports; `evaluate()` is still what decides whether *this*
     * install may act on it.
     *
     * @param string|null $requiresMin the package's published `requires_min`
     * @param string|null $testedMax   the package's published `tested_max`
     *
     * @return string
     */
    public static function rangeLabel(?string $requiresMin, ?string $testedMax): string
    {
        $requiresMin = $requiresMin !== null ? self::normalize($requiresMin) : null;
        $testedMax   = $testedMax !== null ? self::normalize($testedMax) : null;

        if ($requiresMin === null && $testedMax === null) {
            return __('Compatibility not declared');
        }

        if ($requiresMin === null) {
            return sprintf(__('Up to %s'), self::minor($testedMax));
        }

        if ($testedMax === null) {
            return sprintf(__('%s and newer'), self::minor($requiresMin));
        }

        if (self::minor($requiresMin) === self::minor($testedMax)) {
            return sprintf(__('Works with %s'), self::minor($requiresMin));
        }

        return sprintf(__('Works with %1$s – %2$s'), self::minor($requiresMin), self::minor($testedMax));
    }

    /**
     * The pre-release level in a package version: 'alpha', 'beta' or 'rc', else null. A dev build ("7.3.0.dev4") is not a level and gives null.
     *
     * @param string $version e.g. "0.3.0-beta.1", "7.2.0.beta7", "1.0.0-RC2"
     *
     * @return string|null
     */
    public static function prereleaseLevel(string $version): ?string
    {
        return preg_match('/\d[.-]?(alpha|beta|rc)(?![a-z])/i', $version, $m) === 1 ? strtolower($m[1]) : null;
    }

    /**
     * A small "Alpha", "Beta" or "RC" badge for a pre-release version; empty for a stable one.
     *
     * @param string $version
     *
     * @return string HTML
     */
    public static function prereleaseBadge(string $version): string
    {
        $words = array('alpha' => __('Alpha'), 'beta' => __('Beta'), 'rc' => __('RC'));
        $level = self::prereleaseLevel($version);

        return $level === null ? '' : \mindstellar\admin\ui\Form::statusBadge('unmarked', osc_esc_html($words[$level]));
    }

    /**
     * The release a prerelease core belongs to: "6.1.0.beta2" -> "6.1.0". A site running the
     * 6.1 beta already has 6.1's code, so a package declaring `Requires Shopclass: 6.1.0` must
     * install there rather than being refused for the whole prerelease series. An edge build's
     * 12-digit build time goes too: "6.4.0.rc6.202610022159" -> "6.4.0".
     *
     * @param string $version
     *
     * @return string
     */
    private static function releaseVersion(string $version): string
    {
        $version = (string) preg_replace('/^(\d+\.\d+\.\d+(?:[.-](?:dev|beta|rc|alpha)\d*)?)\.\d{12}$/i', '$1', trim($version));

        return (string) preg_replace('/[.-](dev|beta|rc|alpha)\\d*$/i', '', $version);
    }

    /**
     * Treats blank strings, a leading "v", and non-version junk (e.g. "n/a") as
     * "not declared" so callers never compare garbage as a version.
     *
     * @param string $value
     *
     * @return string|null null when nothing usable was declared
     */
    private static function normalize(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        $value = trim(ltrim($value, 'vV'));

        if ($value === '' || !preg_match('/^\d+(\.\d+)*/', $value)) {
            return null;
        }

        return $value;
    }

    /**
     * First two dot-separated segments of a version string, e.g. "6.0.3.beta1" -> "6.0".
     *
     * @param string $version
     *
     * @return string
     */
    private static function minor(string $version): string
    {
        $parts = explode('.', $version);

        return $parts[0] . '.' . ($parts[1] ?? '0');
    }
}
