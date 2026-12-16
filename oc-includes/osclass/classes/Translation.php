<?php

use Gettext\Translator;
use mindstellar\boot\CoreServices;
use mindstellar\language\event\TranslationLoaded;
use mindstellar\language\LanguageService;
use mindstellar\language\RequestLocale;

if (!defined('ABS_PATH')) {
    exit('ABS_PATH is not loaded. Direct access is not allowed.');
}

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

/**
 * Class Translation
 */
class Translation
{
    private static $instance;
    private $translator;
    private string $locale = '';

    /** @var array<string,array<string,mixed>> compiled catalogues read this request, by cache path */
    private static array $compiled = array();

    /**
     * Translation constructor.
     *
     * @param bool $install
     * @param string|null $locale Explicit catalogue language, otherwise the current UI language
     */
    public function __construct($install = false, ?string $locale = null)
    {
        // gettext 4 looks up context-free strings with a null key, which PHP 8.5 deprecates.
        $this->translator = new class () extends Translator {
            protected function getTranslation($domain, $context, $original)
            {
                return parent::getTranslation($domain, $context ?? '', $original);
            }

            public function hasDomain(string $domain): bool
            {
                return isset($this->dictionary[$domain]);
            }
        };
        if (!$install) {
            if ($locale !== null && preg_match(LanguageService::LOCALE_PATTERN, $locale) !== 1) {
                throw new InvalidArgumentException('Invalid translation locale.');
            }
            $locale ??= osc_current_ui_locale();
            $this->locale = $locale;

            // load core
            $core_file = osc_apply_filter('mo_core_path', osc_translations_path() . $locale . '/core.mo', $locale);
            $this->_load($core_file, 'core');

            // The API sends no themed text, so it skips the theme's catalogues.
            $themed = !function_exists('osc_is_api_request') || !osc_is_api_request();

            // load messages
            $domain        = osc_apply_filter('theme', osc_theme());
            $messages_file = osc_apply_filter(
                'mo_theme_messages_path',
                osc_themes_path() . $domain . '/languages/' . $locale . '/messages.mo',
                $locale,
                $domain
            );

            if (!$themed || !file_exists($messages_file)) {
                $messages_file =
                    osc_apply_filter(
                        'mo_core_messages_path',
                        osc_translations_path() . $locale . '/messages.mo',
                        $locale
                    );
            }
            $this->_load($messages_file, 'messages');

            // load theme
            $theme_file =
                osc_apply_filter(
                    'mo_theme_path',
                    osc_themes_path() . $domain . '/languages/' . $locale . '/theme.mo',
                    $locale,
                    $domain
                );
            if (!file_exists($theme_file)) {
                if (!file_exists(osc_themes_path() . $domain)) {
                    $domain = osc_theme();
                }
                $theme_file = osc_translations_path() . $locale . '/theme.mo';
            }
            if ($themed) {
                $this->_load($theme_file, $domain);
                $this->loadParentTheme($locale);
            }

            // load plugins
            $aPlugins = Plugins::listEnabled();
            foreach ($aPlugins as $plugin) {
                $domain      = preg_replace('|/.*|', '', $plugin);
                $plugin_file = osc_apply_filter(
                    'mo_plugin_path',
                    osc_plugins_path() . $domain . '/languages/' . $locale . '/messages.mo',
                    $locale,
                    $domain
                );
                if (file_exists($plugin_file)) {
                    $this->_load($plugin_file, $domain);
                }
            }

            // Last, so a catalogue a plugin loads here replaces the texts above.
            CoreServices::dispatcher()->dispatch(new TranslationLoaded($this, $locale));
        } else {
            $core_file = osc_translations_path() . osc_current_admin_locale() . '/core.mo';
            $this->_load($core_file, 'core');
        }
    }

    /**
     * A child theme's templates fall back to its parent's, and those ask for the parent's texts.
     */
    private function loadParentTheme(string $locale): void
    {
        $parent = WebThemes::getInstance()->parentOf((string) osc_apply_filter('theme', osc_theme()));
        if ($parent === '') {
            return;
        }
        $file = osc_apply_filter(
            'mo_theme_path',
            osc_themes_path() . $parent . '/languages/' . $locale . '/theme.mo',
            $locale,
            $parent
        );
        if (file_exists($file)) {
            $this->_load($file, $parent);
        }
    }

    /**
     * Load one .mo catalogue into the translator, from the compiled cache when possible.
     *
     * @param string $file   Absolute path to the .mo file
     * @param string $domain Gettext domain to register it under
     *
     * @return $this|false false when the file does not exist
     */
    public function _load($file, $domain)
    {
        if (!file_exists($file)) {
            return false;
        }

        // Every catalogue this install uses -- core, theme, and one per enabled plugin --
        // was parsed out of its binary .mo on every single request, building one object
        // per translated string before any page logic ran. Compiling each one to a plain
        // array the first time and reading that back instead costs a fraction of the
        // same work, and leaves none of those objects resident. Anything that stops the
        // cache being read or written -- a read-only deploy, no uploads directory yet, a
        // truncated entry -- falls straight back to parsing, so the only thing ever at
        // stake here is the speed-up.
        $cache = $this->cachePath($file, $domain);

        // Start-up builds the translator twice (a theme's functions.php asks for a text first), so
        // a catalogue read once this request is not read again.
        if ($cache !== null && isset(self::$compiled[$cache])) {
            $this->loadCompiled(self::$compiled[$cache]);

            return $this;
        }

        if ($cache !== null && is_file($cache)) {
            $cached = @file_get_contents($cache);
            if ($cached !== false && $cached !== '') {
                $translations = @unserialize($cached, array('allowed_classes' => false));
                if (is_array($translations) && is_array($translations['messages'] ?? null)) {
                    self::$compiled[$cache] = $translations;
                    $this->loadCompiled($translations);

                    return $this;
                }
            }
        }

        //Create a Translations instance using a po file
        $translations = Gettext\Translations::fromMoFile($file);
        $translations->setDomain($domain);

        if ($cache !== null) {
            $this->writeCache($cache, $translations);
        }

        $this->translator->loadTranslations($translations);

        return $this;
    }

    /**
     * Where the compiled form of one .mo file lives, or null when it cannot be cached.
     *
     * The name carries the catalogue's size and modification time, so a replaced
     * language pack simply misses and recompiles rather than needing anything to
     * invalidate it. Stale entries are inert: nothing reads them again.
     *
     * @param string $file
     * @param string $domain
     *
     * @return string|null
     */
    private function cachePath($file, $domain)
    {
        if (!function_exists('osc_uploads_path')) {
            return null;
        }

        $uploads = osc_uploads_path();
        if ($uploads === '') {
            return null;
        }

        $dir = rtrim($uploads, '/\\') . DIRECTORY_SEPARATOR . 'translations-cache';
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return null;
        }

        // The trailing 2 is the cache format: entries compiled by older versions are left unread.
        $stamp = md5($file . '|' . $domain . '|' . filesize($file) . '|' . filemtime($file) . '|2');

        // Deliberately not a .php file. This directory is inside the web root and is
        // writable, and executable content is exactly what turns a stray file-write
        // into something worse. Serialised data is also the quicker of the two to
        // read back, so nothing is traded away for it.
        return $dir . DIRECTORY_SEPARATOR . $stamp . '.cache';
    }

    /**
     * Compile a catalogue to the cache, via a temporary file renamed into place so a
     * concurrent request never reads a half-written one.
     *
     * @param string                $cache
     * @param Gettext\Translations  $translations
     *
     * @return void
     */
    private function writeCache($cache, $translations)
    {
        \mindstellar\utility\FileSystem::writeAtomic($cache, serialize(self::splitUnchanged(Gettext\Generators\PhpArray::generate($translations))));
    }

    /**
     * Move the entries whose text is the original (an en_US catalogue is mostly these) into one
     * packed string, so reading the catalogue skips them. Only for English plural rules, where a
     * missing entry and such an entry give the same text.
     *
     * @param array<string,mixed> $compiled
     *
     * @return array<string,mixed>
     */
    private static function splitUnchanged(array $compiled): array
    {
        $rule = rtrim((string) preg_replace('/\s+/', '', (string) ($compiled['plural-forms'] ?? '')), ';');
        if (!is_array($compiled['messages'] ?? null) || !in_array($rule, array('', 'nplurals=2;plural=(n!=1)', 'nplurals=2;plural=n!=1'), true)) {
            return $compiled;
        }
        $same = array();
        foreach ($compiled['messages'] as $context => $messages) {
            foreach ((array) $messages as $original => $translation) {
                if ((string) $original !== '' && is_array($translation) && count($translation) === 1
                    && ($translation[0] ?? null) === (string) $original
                ) {
                    $same[$context][$original] = $translation;
                    unset($compiled['messages'][$context][$original]);
                }
            }
        }
        if ($same !== array()) {
            $compiled['unchanged'] = serialize($same);
        }

        return $compiled;
    }

    /**
     * Load a compiled catalogue. Its unchanged entries are needed only on top of another
     * catalogue of the same domain, where they replace that one's texts.
     *
     * @param array<string,mixed> $compiled
     */
    private function loadCompiled(array $compiled): void
    {
        if (isset($compiled['unchanged'])) {
            $domain = (string) ($compiled['domain'] ?? '');
            if (!method_exists($this->translator, 'hasDomain') || $this->translator->hasDomain($domain)) {
                $same = @unserialize((string) $compiled['unchanged'], array('allowed_classes' => false));
                if (is_array($same)) {
                    $compiled['messages'] = array_replace_recursive($same, $compiled['messages']);
                }
            }
            unset($compiled['unchanged']);
        }
        $this->translator->loadTranslations($compiled);
    }

    /**
     * The shared Translation instance, created on first call.
     *
     * @param bool $install Load only the core catalogue, for the installer
     *
     * @return \Translation
     */
    public static function getInstance($install = false)
    {
        if (!self::$instance instanceof self) {
            self::$instance = new self($install);
        }

        return self::$instance;
    }

    /**
     * Run $resolve in one language: its texts and the URLs built inside it. The earlier language
     * comes back after, also on an exception.
     *
     * @template T
     * @param callable(): T $resolve
     * @return T
     */
    public static function inLocale(string $locale, callable $resolve): mixed
    {
        $original = self::getInstance();
        if ($original->locale === $locale) {
            return RequestLocale::run($locale, $resolve);
        }

        try {
            return RequestLocale::run($locale, static function () use ($locale, $resolve) {
                self::$instance = new self(false, $locale);

                return $resolve();
            });
        } finally {
            self::$instance = $original;
        }
    }

    /**
     * @deprecated 7.0.0 Use getInstance(); it returns the shared instance, not a new one.
     */
    public static function newInstance($install = false)
    {
        return self::getInstance($install);
    }

    /**
     * Rebuild the shared instance, reloading every catalogue for the current locale.
     *
     * @return \Translation
     */
    public static function init()
    {
        self::$instance = new self();

        return self::$instance;
    }

    /**
     * The underlying gettext translator.
     *
     * @return \Gettext\Translator
     */
    public function _get()
    {
        return $this->translator;
    }
}
