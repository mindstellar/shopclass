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

use mindstellar\language\LanguagePrefixes;
use mindstellar\routing\ReservedSlugs;

/**
 * Class CWebLanguage
 */
class CWebLanguage extends BaseModel
{
    /**
     * Boots the base controller and fires the `init_language` hook.
     */
    public function __construct()
    {
        parent::__construct();
        osc_run_hook('init_language');
    }

    // business layer...
    /**
     * Sends the visitor back to the referring page in the language `locale` names (a code or a
     * URL prefix) with a 302, or to the front page when the Referer is not this site.
     *
     * @return void
     */
    public function doModel()
    {
        $value    = Params::getParamString('locale');
        $prefixes = LanguagePrefixes::load();
        $enabled  = array_column(osc_get_locales(), 'pk_c_code');
        $code     = in_array($value, $enabled, true) ? $value : $prefixes->codeFor($value);
        $base     = (string) REL_WEB_URL;
        $uri      = $this->refererUri($base) ?? $base;
        if ($code !== null && in_array($code, $enabled, true)) {
            $friendly = osc_rewrite_enabled() && ReservedSlugs::pathPrefixesSafe();
            $uri      = Rewrite::languageUri($uri, $base, $code, $prefixes, $enabled, $friendly) ?? $base;
        }

        $this->redirectTo(osc_base_url() . substr($uri, strlen($base)), 302);
    }

    /**
     * The path and query of a Referer on this site, or null for none or another host.
     */
    private function refererUri(string $base): ?string
    {
        $from = parse_url((string) Params::getServerParam('HTTP_REFERER', false, false));
        $site = parse_url((string) osc_base_url());
        if (!is_array($from) || !is_array($site) || !isset($from['host'], $site['host'])
            || strcasecmp($from['host'], $site['host']) !== 0 || ($from['port'] ?? null) !== ($site['port'] ?? null)
        ) {
            return null;
        }
        $path = $from['path'] ?? '/';
        if (!str_starts_with($path, $base)) {
            return null;
        }

        return $path . (isset($from['query']) ? '?' . $from['query'] : '');
    }

    // hopefully generic...

    /**
     * No-op: this controller always redirects and never renders a template.
     *
     * @param string $file
     *
     * @return void
     */
    public function doView($file)
    {
    }
}

/* file end: ./CWebLanguage.php */
