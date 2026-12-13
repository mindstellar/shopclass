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

namespace mindstellar\theme;

use mindstellar\boot\CoreServices;
use mindstellar\theme\event\AccountLayoutResolving;
use mindstellar\user\AccountNav;
use WebThemes;

/** The signed-in page passed to the theme's account-layout.php or core's default layout. */
final class AccountLayout
{
    private bool $rendered = false;

    private function __construct(
        public readonly string $page,
        public readonly array $options,
        private readonly string $file,
        private readonly string $title,
        private readonly string $intro
    ) {
    }

    /** Whether the theme opted into a shared account layout. */
    public static function enabled(): bool
    {
        $support = osc_theme_supports('account-layout');

        return $support === true || is_array($support);
    }

    /** Full theme views have already won by the time core asks for a layout. */
    public static function prepare(string $file, array $opts): ?self
    {
        if (empty($opts['account']) || !self::enabled() || !osc_is_web_user_logged_in()) {
            return null;
        }
        $page    = $opts['account'];
        $support = osc_theme_supports('account-layout');
        $event   = new AccountLayoutResolving($page, is_array($support) ? $support : []);
        CoreServices::dispatcher()->dispatch($event);
        $options = self::resolve($event->options(), $page);
        osc_enqueue_style('osc-account-layout', osc_asset_url_versioned(osc_assets_url('osclass/account-layout.css')));
        osc_register_script('osc-account-layout', osc_asset_url_versioned(osc_assets_url('osclass/account-layout.js')));
        osc_enqueue_script('osc-account-layout');

        return new self($page, $options, $file, $opts['heading'] ?? '', $opts['intro'] ?? '');
    }

    /** Resolve the selected context first. Page-specific choices take precedence. */
    private static function resolve(array $options, string $page): array
    {
        $contexts = [];
        foreach ((array) ($options['contexts'] ?? []) as $id => $entry) {
            if (!is_string($id) || !is_array($entry) || !self::validLink($entry)) {
                continue;
            }
            $role = $entry['role'] ?? '';
            if ($role !== '' && (!is_string($role) || !osc_user_has_role($role))) {
                continue;
            }
            $contexts[$id] = $entry;
        }
        $requested = $options['context'] ?? '';
        $context   = is_string($requested) && isset($contexts[$requested]) ? $requested : '';
        $overrides = $options['pages'][$page] ?? [];
        if ($context !== '') {
            $options = array_replace($options, $contexts[$context]);
        }
        if (is_array($overrides)) {
            $options = array_replace($options, $overrides);
        }
        $options['context']  = $context;
        $options['contexts'] = $contexts;
        foreach ([
            'navigation' => ['sidebar', 'tabs', 'dropdown', 'none'],
            'position'   => ['left', 'right'],
            'mobile'     => ['dropdown', 'tabs', 'drawer'],
            'width'      => ['normal', 'wide', 'full'],
        ] as $key => $choices) {
            if (!in_array($options[$key] ?? null, $choices, true)) {
                $options[$key] = $choices[0];
            }
        }

        return $options;
    }

    /** Wrap one signed-in view in the selected theme or core layout. */
    public function render(): void
    {
        $account = $this;
        $options = $this->options;
        echo '<div class="oe-page"><div class="oe-doc oe-account-layout"';
        foreach (['navigation', 'position', 'mobile', 'width'] as $key) {
            echo ' data-' . $key . '="' . osc_esc_html($options[$key]) . '"';
        }
        foreach (['sticky', 'collapse'] as $key) {
            echo ' data-' . $key . '="' . (int) !empty($options[$key]) . '"';
        }
        echo '>';
        $layout = WebThemes::getInstance()->viewPath('account-layout.php');
        require $layout ?? ABS_PATH . 'oc-includes/osclass/gui/account/layout.php';
        // A missing content call must not swallow a form or its validation errors.
        $this->content();
        echo '</div></div>';
    }

    /** Show the signed-in user and optional subtitle when enabled. */
    public function identity(): void
    {
        if (empty($this->options['identity'])) {
            return;
        }
        echo '<div class="oe-account-identity">';
        if (osc_get_preference('enabled_user_avatars') && osc_has_user_avatar()) {
            echo '<img alt="" width="40" height="40" src="' . osc_esc_html(osc_user_avatar_url()) . '">';
        }
        echo '<div><strong>' . osc_esc_html(osc_logged_user_name()) . '</strong>';
        $subtitle = $this->options['subtitle'] ?? $this->options['contexts'][$this->options['context']]['label'] ?? '';
        if (is_string($subtitle) && $subtitle !== '') {
            echo '<small>' . osc_esc_html($subtitle) . '</small>';
        }
        echo '</div></div>';
    }

    /** Show eligible contexts and the account menu unless navigation is hidden. */
    public function navigation(): void
    {
        if ($this->options['navigation'] === 'none') {
            return;
        }
        if (count($this->options['contexts']) > 1) {
            echo '<nav class="oe-account-switch" aria-label="' . osc_esc_html(_m('Switch view')) . '">';
            foreach ($this->options['contexts'] as $id => $link) {
                self::link($link, $id === $this->options['context']);
            }
            echo '</nav>';
        }
        echo (new AccountNav())->render($this->options);
    }

    /** Render the configured widget location if registered. */
    public function widgets(): void
    {
        $location = $this->options['widgets'] ?? '';
        if (is_string($location) && $location !== '' && isset(osc_widget_locations()[$location])) {
            echo '<div class="oe-account-widgets">';
            osc_show_widgets($location);
            echo '</div>';
        }
    }

    private static function validLink(mixed $link): bool
    {
        return is_array($link) && is_string($link['url'] ?? null) && trim($link['url']) !== ''
            && AccountNav::safeUrl($link['url']) && is_string($link['label'] ?? null) && trim($link['label']) !== '';
    }

    private static function link(array $link, bool $current = false): void
    {
        echo '<a href="' . osc_esc_html($link['url']) . '"' . ($current ? ' aria-current="true"' : '') . '>'
            . osc_esc_html($link['label']) . '</a>';
    }

    /** Render the title and links unless the theme supplies its own heading. */
    public function heading(): void
    {
        $heading = $this->options['heading'] ?? true;
        if ($heading === false) {
            return;
        }
        $title = is_string($heading) ? $heading : $this->title;
        $crumbs = array_filter((array) ($this->options['breadcrumbs'] ?? []), self::validLink(...));
        if ($crumbs) {
            echo '<nav class="oe-account-crumbs" aria-label="' . osc_esc_html(_m('Breadcrumbs')) . '">';
            foreach ($crumbs as $link) {
                self::link($link);
            }
            echo '</nav>';
        }
        echo '<div class="oe-account-heading"><h1 class="oe-h1">' . osc_esc_html($title) . '</h1>';
        $actions = array_filter((array) ($this->options['actions'] ?? []), self::validLink(...));
        if ($actions) {
            echo '<div class="oe-account-actions">';
            foreach ($actions as $link) {
                self::link($link);
            }
            echo '</div>';
        }
        echo '</div>';
    }

    /** Print the controller's content once, including any required warning. */
    public function content(): void
    {
        if ($this->rendered) {
            return;
        }
        $this->rendered = true;
        if ($this->intro !== '') {
            echo '<p>' . osc_esc_html($this->intro) . '</p>';
        }
        $oscAccountBodyOnly = true;
        require $this->file;
    }
}
