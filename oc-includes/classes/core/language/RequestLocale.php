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

use mindstellar\routing\ReservedSlugs;
use mindstellar\utility\Escape;

/**
 * The front-end language of this request, decided once from the URL: a path prefix (`/es/…`),
 * then `?lang=<prefix>`, then for a POST the `lang` field or a same-host Referer.
 *
 * With nothing in the URL it is the default language, whatever cookies or the session say. Old
 * forms (a locale code, a renamed or disabled prefix) are recorded as redirects, which
 * redirectTarget() turns into an address.
 */
final class RequestLocale
{
    /** A locale code, the old `xx_YY/` path prefix of item and page permalinks. */
    private const LEGACY_PATH = '/^[a-z]{2}_[A-Z]{2}$/D';

    /** A first segment that may name a language: a prefix's shape or an old code. */
    private const MAYBE_LANGUAGE = '/^(?:[a-z]{2,3}(?:-[a-z0-9]{2,8})?|[a-z]{2}_[A-Z]{2})$/D';

    /** The code decided by the URL, or null when the URL says nothing. */
    private static ?string $fromUrl = null;

    /** A code set by an explicit switch; it wins over the URL. */
    private static ?string $explicit = null;

    /** The language when the URL says nothing, found on first use and kept for the request. */
    private static ?string $fallback = null;

    private static ?string $originalUri = null;

    /** @var array{code: string, reason: string}|null */
    private static ?array $redirect = null;

    /**
     * Resolves the request from the superglobals and strips a live prefix from REQUEST_URI.
     * Call it before Params::init(), so routing reads the stripped path. Front end only.
     */
    public static function init(): void
    {
        self::reset();
        if ((defined('OC_ADMIN') && OC_ADMIN) || !isset($_SERVER['REQUEST_URI']) || !is_string($_SERVER['REQUEST_URI'])) {
            return;
        }
        $uri      = $_SERVER['REQUEST_URI'];
        $method   = is_string($_SERVER['REQUEST_METHOD'] ?? null) ? strtoupper($_SERVER['REQUEST_METHOD']) : 'GET';
        $base     = defined('REL_WEB_URL') ? (string) REL_WEB_URL : '/';
        $referer  = is_string($_SERVER['HTTP_REFERER'] ?? null) ? $_SERVER['HTTP_REFERER'] : '';
        $first    = str_starts_with($uri, $base) ? self::split(substr($uri, strlen($base)))[0] : '';
        $posted   = $method === 'POST' && (($_POST['lang'] ?? '') !== '' || $referer !== '');
        // Most requests carry no language: skip them before anything else is read.
        $maybe    = $first !== '' && preg_match(self::MAYBE_LANGUAGE, $first) === 1;
        if (!$maybe && !isset($_GET['lang']) && !$posted) {
            return;
        }
        $prefixes = LanguagePrefixes::shared();
        $named    = $maybe && ($prefixes->knows($first) || preg_match(self::LEGACY_PATH, $first));
        if (!$named && !isset($_GET['lang']) && !$posted) {
            return;
        }

        $result = self::resolve(
            [
                'method'   => $method,
                'uri'      => $uri,
                'base'     => $base,
                'get'      => $_GET,
                'post'     => $_POST,
                'referer'  => $referer,
                'baseUrl'  => (string) osc_base_url(),
                'friendly' => LanguagePrefixes::inPath(),
                'rewrite'  => (bool) osc_rewrite_enabled(),
            ],
            $prefixes,
            static fn (): array => LanguagePrefixes::enabled()
        );
        self::$fromUrl     = $result['code'];
        self::$originalUri = $uri;
        self::$redirect    = $result['redirect'] !== null && $result['reason'] !== null
            ? ['code' => $result['redirect'], 'reason' => $result['reason']]
            : null;
        if ($result['uri'] !== null) {
            $_SERVER['REQUEST_URI'] = $result['uri'];
        }
    }

    /**
     * Decides the language of one request. Pure: it reads only what it is given.
     *
     * @param array{method: string, uri: string, base: string, get: array<mixed>, post: array<mixed>,
     *              referer: string, baseUrl: string, friendly: bool, rewrite?: bool} $request friendly:
     *              whether a path prefix is read; rewrite: friendly URLs are on, so an old code path is read
     * @param callable(): list<string> $enabled the enabled web language codes, asked only when needed
     *
     * @return array{code: ?string, uri: ?string, redirect: ?string, reason: ?string}
     *         code: the language the URL asks for; uri: REQUEST_URI with the prefix removed;
     *         redirect: the language to send the visitor to, and why
     */
    public static function resolve(array $request, LanguagePrefixes $prefixes, callable $enabled): array
    {
        $none = ['code' => null, 'uri' => null, 'redirect' => null, 'reason' => null];
        $base = $request['base'];
        $uri  = $request['uri'];

        if (($request['friendly'] || ($request['rewrite'] ?? false)) && str_starts_with($uri, $base)) {
            [$first, $rest] = self::split(substr($uri, strlen($base)));
            // Without path prefixes only an old code is read, so its links still redirect.
            $read           = $first !== '' && self::servable($rest) && ($request['friendly'] || preg_match(self::LEGACY_PATH, $first));
            $found          = $read ? self::lookup($first, $prefixes, $enabled, false) : null;
            if ($found !== null) {
                return [
                    'code'     => $found['code'],
                    'uri'      => $found['strip'] ? $base . $rest : null,
                    'redirect' => $found['reason'] !== null ? $found['code'] : null,
                    'reason'   => $found['reason'],
                ];
            }
        }

        $lang  = $request['get']['lang'] ?? null;
        $found = is_string($lang) && $lang !== '' ? self::lookup($lang, $prefixes, $enabled, true) : null;
        if ($found !== null) {
            return [
                'code'     => $found['code'],
                'uri'      => null,
                'redirect' => $found['reason'] !== null ? $found['code'] : null,
                'reason'   => $found['reason'],
            ];
        }

        if (strtoupper($request['method']) !== 'POST') {
            return $none;
        }
        $lang  = $request['post']['lang'] ?? null;
        $found = is_string($lang) && $lang !== '' ? self::lookup($lang, $prefixes, $enabled, true) : null;
        $code  = $found['code'] ?? self::fromReferer($request, $prefixes, $enabled);

        return ['code' => $code] + $none;
    }

    /**
     * The language of this request: an explicit switch, then the URL, then the default language.
     */
    public static function current(): string
    {
        return self::$explicit ?? self::$fromUrl ?? (self::$fallback ??= (string) osc_language());
    }

    /** The language the URL asked for, or null when it said nothing. */
    public static function fromUrl(): ?string
    {
        return self::$fromUrl;
    }

    /**
     * $url with `lang=` set to the language the URL asked for, so a redirect keeps it: the
     * prefix, or the code for the default language. Unchanged when the URL named none.
     */
    public static function keepIn(string $url): string
    {
        $code = self::$fromUrl;
        if ($code === null) {
            return $url;
        }
        $lang = LanguagePrefixes::prefixOf($code);

        return LanguagePrefixes::withLang($url, $lang === '' ? $code : $lang);
    }

    /**
     * The hidden `lang` input for a front-end POST form, so the next request keeps this
     * language. Empty for the default language and in the admin.
     */
    public static function formField(): string
    {
        if (defined('OC_ADMIN') && OC_ADMIN) {
            return '';
        }
        $prefix = LanguagePrefixes::prefixOf(self::current());

        return $prefix === ''
            ? ''
            : '<input type="hidden" name="lang" value="' . Escape::text($prefix) . '" />';
    }

    /** REQUEST_URI as it arrived, before a prefix was removed. */
    public static function originalUri(): ?string
    {
        return self::$originalUri;
    }

    /**
     * Where an old language URL should go: the target language and why (`code`, `renamed`,
     * `disabled` or `default`). Null when the URL is current.
     *
     * @return array{code: string, reason: string}|null
     */
    public static function redirect(): ?array
    {
        return self::$redirect;
    }

    /**
     * Switches the language for the rest of the request, over the URL. It trusts the caller and
     * checks only the shape of the code, so never pass request data unchecked.
     */
    public static function set(string $code): void
    {
        if (preg_match(LanguageService::LOCALE_PATTERN, $code)) {
            self::$explicit = $code;
        }
    }

    /**
     * Sets the language used when the URL names none; a language in the URL still wins.
     * Like set(), it checks only the shape of the code.
     */
    public static function prefer(string $code): void
    {
        if (preg_match(LanguageService::LOCALE_PATTERN, $code)) {
            self::$fallback = $code;
        }
    }

    /**
     * Runs $fn in $code and restores the language after, also on an exception. Like set(), it
     * trusts the caller.
     *
     * @template T
     *
     * @param callable(): T $fn
     *
     * @return T
     */
    public static function run(string $code, callable $fn): mixed
    {
        $before = self::$explicit;
        self::set($code);
        try {
            return $fn();
        } finally {
            self::$explicit = $before;
        }
    }

    /** Forgets the request's language; init() and the tests start from here. */
    public static function reset(): void
    {
        self::$fromUrl     = null;
        self::$explicit    = null;
        self::$fallback    = null;
        self::$originalUri = null;
        self::$redirect    = null;
    }

    /**
     * Where a GET for an old language address goes, as a path under $base. Pure; null when
     * nothing is to be redirected or the request is not a GET.
     *
     * @param array{code: string, reason: string}|null $redirect what redirect() found
     */
    public static function redirectTarget(string $method, string $uri, string $base, ?array $redirect, LanguagePrefixes $prefixes, bool $inPath): ?string
    {
        if ($redirect === null || !in_array(strtoupper($method), ['GET', 'HEAD'], true)) {
            return null;
        }
        $target = self::languageUri($uri, $base, $redirect['code'], $prefixes, $inPath);

        return $target !== null && $target !== $uri ? $target : null;
    }

    /**
     * $uri (a path under $base, with its query) in the language $code: a language prefix, old
     * code or `lang=` is removed, then the prefix of $code is added. Pure; null when $uri is not
     * under $base, and the front page for an address never served in a language.
     */
    public static function languageUri(string $uri, string $base, string $code, LanguagePrefixes $prefixes, bool $inPath): ?string
    {
        if (!str_starts_with($uri, $base)) {
            return null;
        }
        $relative       = substr($uri, strlen($base));
        $cut            = strcspn($relative, '?');
        $path           = substr($relative, 0, $cut);
        $query          = substr($relative, $cut);
        [$first, $rest] = self::split($path);
        if ($first !== '' && (preg_match(self::LEGACY_PATH, $first) || ($inPath && $prefixes->knows($first)))) {
            $path = $rest;
        }
        $script = str_starts_with($path, 'index.php');
        if (!$script && !self::servable($path)) {
            [$path, $query] = ['', ''];
        }

        $pairs = array_values(array_filter(
            $query === '' ? [] : explode('&', substr($query, 1)),
            static fn (string $pair): bool => $pair !== '' && urldecode(explode('=', $pair, 2)[0]) !== 'lang'
        ));
        $prefix = $prefixes->prefixFor($code) ?? '';
        if ($prefix !== '') {
            if ($inPath && !$script) {
                $path = $prefix . '/' . $path;
            } else {
                $pairs[] = 'lang=' . rawurlencode($prefix);
            }
        }

        return $base . self::encode($path . ($pairs !== [] ? '?' . implode('&', $pairs) : ''));
    }

    /**
     * Percent-encodes what a URL must not carry raw (quotes, angle brackets, spaces, non-ASCII),
     * so an address built from the request is safe to print.
     */
    private static function encode(string $url): string
    {
        return (string) preg_replace_callback(
            '/[^A-Za-z0-9\-._~!$&()*+,;=:@\/?%\[\]]/',
            static fn (array $m): string => rawurlencode($m[0]),
            $url
        );
    }

    /**
     * What a prefix or code in the URL means.
     *
     * @param callable(): list<string> $enabled
     *
     * @return array{code: string, reason: ?string, strip: bool}|null
     */
    private static function lookup(string $value, LanguagePrefixes $prefixes, callable $enabled, bool $query): ?array
    {
        $default = $prefixes->defaultCode();
        $code    = $prefixes->codeFor($value);
        if ($code !== null) {
            return in_array($code, $enabled(), true)
                ? ['code' => $code, 'reason' => null, 'strip' => true]
                : ['code' => $default, 'reason' => 'disabled', 'strip' => true];
        }

        $code = $prefixes->formerCodeFor($value);
        if ($code !== null) {
            if ($code === $default) {
                return ['code' => $default, 'reason' => 'default', 'strip' => true];
            }

            return in_array($code, $enabled(), true)
                ? ['code' => $code, 'reason' => 'renamed', 'strip' => true]
                : ['code' => $default, 'reason' => 'disabled', 'strip' => true];
        }

        // An old code of a language that is gone, or never was, goes to the default language.
        if (preg_match(self::LEGACY_PATH, $value)) {
            return in_array($value, $enabled(), true)
                ? ['code' => $value, 'reason' => 'code', 'strip' => true]
                : ['code' => $default, 'reason' => 'disabled', 'strip' => true];
        }
        if ($query && in_array($value, $enabled(), true)) {
            return ['code' => $value, 'reason' => 'code', 'strip' => true];
        }

        return null;
    }

    /**
     * The language of a page on this site that a form was posted from.
     *
     * @param array{base: string, referer: string, baseUrl: string, friendly: bool} $request
     * @param callable(): list<string> $enabled
     */
    private static function fromReferer(array $request, LanguagePrefixes $prefixes, callable $enabled): ?string
    {
        $base = $request['base'];
        $from = parse_url($request['referer']);
        $site = parse_url($request['baseUrl']);
        if (!is_array($from) || !is_array($site) || !isset($from['host'], $site['host'])
            || strcasecmp($from['host'], $site['host']) !== 0
        ) {
            return null;
        }
        $path = $from['path'] ?? '/';
        if ($request['friendly'] && str_starts_with($path, $base)) {
            [$first, $rest] = self::split(substr($path, strlen($base)));
            $found          = $first !== '' && self::servable($rest) ? self::lookup($first, $prefixes, $enabled, false) : null;
            if ($found !== null) {
                return $found['code'];
            }
        }
        parse_str($from['query'] ?? '', $query);
        $lang  = $query['lang'] ?? null;
        $found = is_string($lang) && $lang !== '' ? self::lookup($lang, $prefixes, $enabled, true) : null;

        return $found['code'] ?? null;
    }

    /**
     * Whether the path after a prefix may be served in a language: never the API, admin, sitemap
     * or other fixed addresses.
     */
    private static function servable(string $rest): bool
    {
        $next = self::split($rest)[0];

        return !in_array($next, ReservedSlugs::FIXED, true) && !str_starts_with($next, 'sitemap');
    }

    /**
     * The first path segment of an install-relative URI, and the rest after its slash.
     *
     * @return array{0: string, 1: string}
     */
    private static function split(string $relative): array
    {
        $cut   = strcspn($relative, '/?');
        $first = substr($relative, 0, $cut);
        $rest  = substr($relative, $cut);

        return [$first, str_starts_with($rest, '/') ? substr($rest, 1) : $rest];
    }
}
