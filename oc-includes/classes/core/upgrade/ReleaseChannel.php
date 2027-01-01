<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace mindstellar\upgrade;

/**
 * Which core releases a site is offered: stable only, or also release candidates, or also betas.
 * Read from the release tag (6.4.0, 6.4.0.rc1, 6.4.0.beta2); the stable channel also skips GitHub prereleases.
 */
final class ReleaseChannel
{
    public const STABLE = 'stable';
    public const RC     = 'rc';
    public const BETA   = 'beta';

    /** For choose(): stay in the site's own X.Y line, keep its first number, or take the newest release of all. */
    public const OWN_LINE = 'own';
    public const SAME_MAJOR = 'major';
    public const ANY_LINE = 'any';

    /**
     * The site's channel. ENABLE_PRERELEASE in config.php still means beta.
     *
     * @return string
     */
    public static function current(): string
    {
        if (defined('ENABLE_PRERELEASE') && ENABLE_PRERELEASE === true) {
            return self::BETA;
        }
        $channel = (string) osc_get_preference('update_channel');

        return in_array($channel, array(self::RC, self::BETA), true) ? $channel : self::STABLE;
    }

    /**
     * Whether a release tag belongs to a channel. Any other tag, such as a .dev build, belongs
     * to none.
     *
     * @param string $channel
     * @param string $tag
     *
     * @return bool
     */
    public static function allows(string $channel, string $tag): bool
    {
        if (!preg_match('/^v?\d+\.\d+\.\d+(?:\.(rc|beta)\d+)?$/i', trim($tag), $m)) {
            return false;
        }
        $kind = strtolower($m[1] ?? '');
        if ($kind === '') {
            return true;
        }

        return $kind === self::RC ? $channel !== self::STABLE : $channel === self::BETA;
    }

    /**
     * The newest release a channel allows, from a GitHub /releases list in any order.
     * With $installed, a release that needs a newer site first (see updateFrom()) is skipped.
     *
     * @param array<int,mixed> $releases
     * @param string           $channel
     * @param string           $installed the site's version, or '' to skip that rule
     *
     * @return array<string,mixed>|null
     */
    public static function pick(array $releases, string $channel, string $installed = ''): ?array
    {
        $best = null;
        foreach (self::offered($releases, $channel) as $release) {
            if (self::needsFirst($release, $installed) === null
                && ($best === null || version_compare(self::version($release), self::version($best), '>'))
            ) {
                $best = $release;
            }
        }

        return $best;
    }

    /**
     * The release to offer a site, and the newer X.Y lines it can take instead.
     *
     * @param array<int,mixed> $releases
     * @param string           $channel
     * @param string           $installed
     * @param string           $line      OWN_LINE, SAME_MAJOR, ANY_LINE, one exact version, or '' for the own line
     *                                    while it has an update and the nearest newer line after that
     *
     * @return array{release:array<string,mixed>|null,newer:array<int,array{version:string,from:string}>}
     */
    public static function choose(array $releases, string $channel, string $installed, string $line = ''): array
    {
        if (self::isVersion($line)) {
            $exact = array_filter(self::offered($releases, $channel), static fn (array $release): bool => self::version($release) === $line);

            return array('release' => self::pick($exact, $channel, $installed), 'newer' => array());
        }
        $newest = self::pick($releases, $channel, $installed);
        $own    = self::pick(
            array_filter(self::offered($releases, $channel), static fn (array $release): bool => !Osclass::newMinor($installed, self::version($release))),
            $channel,
            $installed
        );
        if ($line === self::ANY_LINE) {
            return array('release' => $newest, 'newer' => array());
        }
        $newer = self::newerLines($releases, $channel, $installed);
        if ($line === self::SAME_MAJOR) {
            $same = self::pick(
                array_filter(self::offered($releases, $channel), static fn (array $release): bool => (int) self::version($release) === (int) $installed),
                $channel,
                $installed
            );

            return array(
                'release' => $same ?? $newest,
                'newer'   => $same === null ? array() : array_values(array_filter($newer, static fn (array $next): bool => (int) $next['version'] !== (int) $installed)),
            );
        }
        if ($own !== null && ($line === self::OWN_LINE || version_compare($installed, self::version($own), '<'))) {
            return array('release' => $own, 'newer' => $newer);
        }
        foreach ($newer as $i => $next) {
            if ($next['from'] === '') {
                unset($newer[$i]);

                return array('release' => self::choose($releases, $channel, $installed, $next['version'])['release'], 'newer' => array_values($newer));
            }
        }

        return array('release' => $newest, 'newer' => array());
    }

    /**
     * The newest release with the site's first number, then the newest with a higher one. `from` names
     * the version the site must reach first, or is empty; the newest it can take now then comes before it.
     *
     * @param array<int,mixed> $releases
     * @param string           $channel
     * @param string           $installed
     *
     * @return array<int,array{version:string,from:string}>
     */
    public static function newerLines(array $releases, string $channel, string $installed): array
    {
        $lines = array();
        foreach (array(true, false) as $sameMajor) {
            $group = array_filter(self::offered($releases, $channel), static function (array $release) use ($installed, $sameMajor): bool {
                $version = self::version($release);

                return Osclass::newMinor($installed, $version) && version_compare($version, $installed, '>')
                    && ((int) $version === (int) $installed) === $sameMajor;
            });
            $open = self::pick($group, $channel, $installed);
            if ($open !== null) {
                $lines[] = array('version' => self::version($open), 'from' => '');
            }
            $waiting = self::waiting($group, $channel, $installed);
            if ($waiting !== null) {
                $lines[] = $waiting;
            }
        }

        return $lines;
    }

    /** Whether choose() reads $line as one exact version. */
    public static function isVersion(string $line): bool
    {
        return preg_match('/^\d/', $line) === 1;
    }

    /**
     * The newest release the channel allows, when the site cannot take it yet, so the screen
     * can say which version to update to first.
     *
     * @param array<int,mixed> $releases
     * @param string           $channel
     * @param string           $installed
     *
     * @return array{version:string,from:string}|null
     */
    public static function waiting(array $releases, string $channel, string $installed): ?array
    {
        $newest = null;
        foreach (self::offered($releases, $channel) as $release) {
            if ($newest === null || version_compare(self::version($release), self::version($newest), '>')) {
                $newest = $release;
            }
        }
        // Only the newest can wait: were it free to take, pick() would give it.
        $from = $newest === null ? null : self::needsFirst($newest, $installed);

        return $from === null ? null : array('version' => self::version($newest), 'from' => $from);
    }

    /**
     * The oldest version a release takes an update from, read from the line the release build
     * writes into its notes; '' when there is none.
     *
     * @param array<string,mixed> $release
     *
     * @return string
     */
    public static function updateFrom(array $release): string
    {
        return preg_match('/^Update from (\d+\.\d+\.\d+) or newer\.\s*$/m', (string) ($release['body'] ?? ''), $m) ? $m[1] : '';
    }

    /**
     * Releases in the list that the channel allows: no drafts, no junk, no prereleases on stable.
     *
     * @param array<int,mixed> $releases
     * @param string           $channel
     *
     * @return array<int,array<string,mixed>>
     */
    private static function offered(array $releases, string $channel): array
    {
        return array_values(array_filter($releases, static fn ($release) => is_array($release)
            && empty($release['draft']) && !empty($release['tag_name'])
            && self::allows($channel, (string) $release['tag_name'])
            // GitHub's prerelease flag also keeps a release off the stable channel.
            && !($channel === self::STABLE && !empty($release['prerelease']))));
    }

    /**
     * The version a site must reach before it may take this release, or null when it may now.
     *
     * @param array<string,mixed> $release
     * @param string              $installed '' never blocks
     *
     * @return string|null
     */
    private static function needsFirst(array $release, string $installed): ?string
    {
        $from = self::updateFrom($release);

        return $installed !== '' && $from !== '' && version_compare($installed, $from, '<') ? $from : null;
    }

    /**
     * @param array<string,mixed> $release
     *
     * @return string
     */
    public static function version(array $release): string
    {
        return ltrim(trim((string) $release['tag_name']), 'vV');
    }
}
