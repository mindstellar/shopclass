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

use mindstellar\cache\CacheGroup;
use mindstellar\routing\ReservedSlugs;

/**
 * The URL prefix of each web language (`es` for es_ES, `en-gb` for en_GB) and the prefixes it
 * used before, kept for redirects. The default language has no prefix.
 *
 * Stored as the `language_prefixes` preference: `{"es_ES": {"p": "es", "old": ["sp"]}}`.
 */
final class LanguagePrefixes
{
    public const PREFERENCE = 'language_prefixes';

    /** A prefix: a 2-3 letter language, then an optional `-` part. */
    public const PATTERN = '/^[a-z]{2,3}(-[a-z0-9]{2,8})?$/D';

    public const MAX_LENGTH = 12;

    /** @var array{0: string, 1: array<mixed>} the last stored value and its decoded map */
    private static array $decoded = ['', []];

    /** @var array{key: array{0: int, 1: int}, map: self, inPath: bool}|null what links read, kept until a preference or the languages change */
    private static ?array $request = null;

    /** @var array<string, array{p: string, old: list<string>}> */
    private array $map = [];

    /** @var (callable(string): ?string)|null */
    private $clash;

    /**
     * @param array<mixed>                     $map     the stored map; bad entries are dropped
     * @param string                           $default the default language code, which has no prefix
     * @param (callable(string): ?string)|null $clash   what a prefix clashes with ('route',
     *                                                  'category', 'page'), or null when free
     */
    public function __construct(array $map, private string $default, ?callable $clash = null)
    {
        $this->clash = $clash;
        foreach ($map as $code => $entry) {
            if (!is_string($code) || !is_array($entry)) {
                continue;
            }
            $prefix = is_string($entry['p'] ?? null) ? $entry['p'] : '';
            $old    = array_values(array_filter(
                is_array($entry['old'] ?? null) ? $entry['old'] : [],
                static fn ($o): bool => is_string($o) && $o !== '' && $o !== $prefix
            ));
            $this->map[$code] = ['p' => $prefix, 'old' => array_values(array_unique($old))];
        }
    }

    /**
     * The map as saved in the preferences; the stored JSON is decoded once per value.
     *
     * @param (callable(string): ?string)|null $clash
     */
    public static function load(?callable $clash = null): self
    {
        return new self(self::stored(), (string) osc_language(), $clash);
    }

    /**
     * The saved map, read once and shared until a preference or the languages change. Read only:
     * an edit starts from load().
     */
    public static function shared(): self
    {
        return self::request()['map'];
    }

    /**
     * Whether a language goes in the path (`/es/…`): friendly URLs are on and no permalink starts
     * with a placeholder a prefix could be mistaken for. Otherwise it goes in the query as `lang=`.
     */
    public static function inPath(): bool
    {
        return self::request()['inPath'];
    }

    /**
     * The live prefix of $code, or '' for the default language and one with no prefix stored.
     */
    public static function prefixOf(string $code): string
    {
        return self::shared()->prefixFor($code) ?? '';
    }

    /**
     * The one place a language joins a URL: $path (relative to the site root, with its query)
     * under $base with $prefix in the path, or `lang=$prefix` in the query when $inPath is false.
     */
    public static function url(string $path, string $prefix, ?bool $inPath = null, ?string $base = null): string
    {
        $base ??= (string) osc_base_url();
        if ($prefix === '') {
            return $base . $path;
        }

        return ($inPath ?? self::inPath()) ? $base . $prefix . '/' . $path : self::withLang($base . $path, $prefix);
    }

    /** $url with `lang=$prefix` added to its query. */
    public static function withLang(string $url, string $prefix): string
    {
        return $url . (str_contains($url, '?') ? '&' : '?') . 'lang=' . rawurlencode($prefix);
    }

    /**
     * The enabled web language codes, the default first.
     *
     * @return list<string>
     */
    public static function enabled(): array
    {
        $codes = [(string) osc_language()];
        foreach (osc_get_locales() as $locale) {
            $code = (string) ($locale['pk_c_code'] ?? '');
            if ($code !== '' && !in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    /**
     * @return array{key: array{0: int, 1: int}, map: self, inPath: bool}
     */
    private static function request(): array
    {
        $key = [\Preference::revision(), CacheGroup::generation('locale')];
        if (self::$request === null || self::$request['key'] !== $key) {
            self::$request = [
                'key'    => $key,
                'map'    => self::load(),
                'inPath' => osc_rewrite_enabled() && ReservedSlugs::pathPrefixesSafe(),
            ];
        }

        return self::$request;
    }

    /**
     * Every prefix in the saved map, live or kept for redirects, lowercase.
     *
     * @return list<string>
     */
    public static function inUse(): array
    {
        $prefixes = [];
        foreach ((new self(self::stored(), ''))->map as $entry) {
            $prefixes[] = $entry['p'];
            array_push($prefixes, ...$entry['old']);
        }

        return array_values(array_unique(array_filter(array_map('strtolower', $prefixes), static fn (string $p): bool => $p !== '')));
    }

    /**
     * @return array<mixed>
     */
    private static function stored(): array
    {
        $raw = (string) osc_get_preference(self::PREFERENCE);
        if ($raw !== self::$decoded[0]) {
            $map           = json_decode($raw, true);
            self::$decoded = [$raw, is_array($map) ? $map : []];
        }

        return self::$decoded[1];
    }

    public function save(): bool
    {
        return (bool) osc_set_preference(self::PREFERENCE, $this->toJson());
    }

    public function toJson(): string
    {
        return (string) json_encode($this->map ?: new \stdClass(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @return array<string, array{p: string, old: list<string>}>
     */
    public function all(): array
    {
        return $this->map;
    }

    public function defaultCode(): string
    {
        return $this->default;
    }

    /**
     * The live prefix of $code: '' for the default language, null when none is stored yet.
     */
    public function prefixFor(string $code): ?string
    {
        if ($code === $this->default) {
            return '';
        }
        $prefix = $this->map[$code]['p'] ?? '';

        return $prefix === '' ? null : $prefix;
    }

    /**
     * The language whose live prefix is $prefix, enabled or not. Never the default language.
     */
    public function codeFor(string $prefix): ?string
    {
        if ($prefix === '') {
            return null;
        }
        foreach ($this->map as $code => $entry) {
            if ($entry['p'] === $prefix && $code !== $this->default) {
                return $code;
            }
        }

        return null;
    }

    /** Whether $prefix is a live or old prefix of any language. */
    public function knows(string $prefix): bool
    {
        return $this->codeFor($prefix) !== null || $this->formerCodeFor($prefix) !== null;
    }

    /**
     * The language that used $prefix before: an old prefix, or a prefix still stored for the
     * default language. Requests for it are redirected.
     */
    public function formerCodeFor(string $prefix): ?string
    {
        if ($prefix === '') {
            return null;
        }
        foreach ($this->map as $code => $entry) {
            if (in_array($prefix, $entry['old'], true) || ($code === $this->default && $entry['p'] === $prefix)) {
                return $code;
            }
        }

        return null;
    }

    /**
     * The front-page URL of $code (null: the current language): the base URL plus `prefix/`,
     * or `?lang=prefix` when the language goes in the query.
     */
    public function root(?string $code = null, ?string $base = null, ?bool $inPath = null): string
    {
        return self::url('', $this->prefixFor($code ?? (string) osc_current_user_locale()) ?? '', $inPath, $base);
    }

    /**
     * Why $prefix cannot be the prefix of $code, or null when it can.
     */
    public function invalid(string $code, string $prefix): ?string
    {
        if ($code === $this->default) {
            return __('The default language has no URL prefix.');
        }
        if (strlen($prefix) > self::MAX_LENGTH || !preg_match(self::PATTERN, $prefix)) {
            return __('A URL prefix is 2 or 3 lowercase letters, optionally followed by a dash and 2 to 8 letters or digits, such as "es" or "en-gb".');
        }
        foreach ($this->map as $other => $entry) {
            if ($other !== $code && ($entry['p'] === $prefix || in_array($prefix, $entry['old'], true))) {
                return sprintf(__('The URL prefix "%s" is already used by another language.'), $prefix);
            }
        }
        $clash = in_array($prefix, ReservedSlugs::FIXED, true) ? 'fixed' : ($this->clash !== null ? ($this->clash)($prefix) : null);
        if ($clash !== null) {
            return ReservedSlugs::prefixMessage($prefix, $clash);
        }

        return null;
    }

    /**
     * Sets the prefix of $code; its current prefix is kept as an old one for redirects.
     *
     * @return string|null why it was refused, or null when set
     */
    public function rename(string $code, string $prefix): ?string
    {
        $error = $this->invalid($code, $prefix);
        if ($error !== null) {
            return $error;
        }
        $this->put($code, $prefix);

        return null;
    }

    /**
     * Gives $code a generated prefix when it has none stored; a stored one is kept.
     *
     * @param list<string> $enabled the enabled web language codes, the default included
     */
    public function assign(string $code, array $enabled): string
    {
        $prefix = $this->prefixFor($code);
        if ($prefix !== null) {
            return $prefix;
        }
        $prefix = $this->generate($code, $enabled);
        $this->put($code, $prefix);

        return $prefix;
    }

    /**
     * Assigns a prefix to every enabled language that has none, in the given order. A language
     * no free prefix can be made for is left without one, so it never stops the rest.
     *
     * @param list<string> $enabled
     */
    public function seed(array $enabled): void
    {
        foreach ($enabled as $code) {
            if ($code === $this->default) {
                continue;
            }
            $this->tryAssign($code, $enabled);
        }
    }

    /**
     * Makes $code the default: its prefix becomes an old one and the former default is given
     * a generated prefix.
     *
     * @param list<string> $enabled
     */
    public function setDefault(string $code, array $enabled): void
    {
        $former        = $this->default;
        $this->default = $code;
        if (isset($this->map[$code]) && $this->map[$code]['p'] !== '') {
            $this->put($code, '');
        }
        if ($former !== $code && in_array($former, $enabled, true)) {
            $this->tryAssign($former, $enabled);
        }
    }

    /**
     * @param list<string> $enabled
     */
    private function tryAssign(string $code, array $enabled): void
    {
        try {
            $this->assign($code, $enabled);
        } catch (\InvalidArgumentException) {
            return;
        }
    }

    /**
     * The prefix rule: the language part when no other enabled language shares it, else the
     * region form `ll-rr`; a taken result gets the region, then a number.
     *
     * @param list<string> $enabled
     */
    private function generate(string $code, array $enabled): string
    {
        $parts  = explode('_', strtolower($code), 2);
        $lang   = $parts[0];
        $region = isset($parts[1]) ? $lang . '-' . $parts[1] : null;
        $shared = false;
        foreach ($enabled as $other) {
            if ($other !== $code && strtolower(explode('_', $other, 2)[0]) === $lang) {
                $shared = true;
                break;
            }
        }

        $base = ($shared && $region !== null) ? $region : $lang;
        if ($this->invalid($code, $base) === null) {
            return $base;
        }
        if ($region !== null && $base !== $region && $this->invalid($code, $region) === null) {
            return $region;
        }
        $base = $region ?? $lang;
        // The pattern allows one dash, so a number joins the region part or starts it.
        for ($n = 2; $n < 100; $n++) {
            $candidate = str_contains($base, '-') ? $base . $n : $base . '-' . sprintf('%02d', $n);
            if ($this->invalid($code, $candidate) === null) {
                return $candidate;
            }
        }

        throw new \InvalidArgumentException(sprintf('No URL prefix can be made for "%s".', $code));
    }

    private function put(string $code, string $prefix): void
    {
        $entry = $this->map[$code] ?? ['p' => '', 'old' => []];
        if ($entry['p'] !== '' && $entry['p'] !== $prefix && !in_array($entry['p'], $entry['old'], true)) {
            $entry['old'][] = $entry['p'];
        }
        $entry['old'] = array_values(array_diff($entry['old'], [$prefix]));
        $entry['p']   = $prefix;
        $this->map[$code] = $entry;
    }
}
