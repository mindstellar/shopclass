<?php

if (!defined('OC_ADMIN')) {
    exit('Direct access is not allowed.');
}

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Shared admin UI components.
 *
 * Every admin screen was assembling the same shapes by hand -- a page title, a panel, a
 * status pill, a toolbar, an "empty" message -- and each copy drifted a little from the
 * last. The result reads as several applications sharing a stylesheet, which is the exact
 * failure mode the design system exists to prevent.
 *
 * These functions are that vocabulary, written once. They emit the classes the theme
 * already styles, so a screen built from them is indistinguishable from a correct
 * hand-built one, and a screen built by hand is not broken by their existence. Nothing
 * here is required; it is the shortest path to the standard rather than a gate in front
 * of it.
 *
 * ESCAPING CONTRACT. Every value is escaped by the partial that prints it, except keys
 * whose name ends in `_html` and the two documented markup slots below. If you add a
 * parameter that must accept markup, name it `*_html` -- the suffix is the whole warning
 * system, and a raw sink without one is a bug waiting for a caller who assumes otherwise.
 *
 * The two exceptions, both deliberate:
 *   osc_admin_page()'s `help` -- the help-box body is a prose slot; a dozen of them carry
 *       <strong> or <p>, and translators supply markup there too.
 *   osc_admin_definition()'s `value` when the row sets `html => true` -- opt-in per row.
 *
 * Which helper for which job: see docs/site/developers/admin-screens.md.
 */

if (!function_exists('osc_admin_page')) {
    /**
     * Declare what this screen is, once, at the top of the file.
     *
     * Keys:
     *   'section' => string|callable  The area name (Users, Listings, ...). It leads the
     *                        path in the top bar, and is the header <h1> on a screen
     *                        with no 'heading'. A callable is resolved when the header
     *                        renders, so a plugin filter added later still applies.
     *   'heading' => string|callable  The page title. The header then draws one title row:
     *                        this as the <h1>, then 'buttons', 'buttons_html' and the icon
     *                        actions. The screen must not call osc_admin_page_head() for it.
     *   'buttons' => array|callable   Title-row buttons; each an osc_admin_action_button() spec.
     *   'buttons_html' => callable    Prints a control that is not a button (a segmented
     *                        toggle), after 'buttons'.
     *   'title'   => string  Browser-title prefix, rendered as "Prefix » Site title".
     *   'help'    => string|callable  Help-box body. Its presence is what puts the "?"
     *                        in the header -- the toggle can no longer exist without it.
     *   'help_title' => string  Heading of the help box.
     *   'docs'    => string  Path of the docs page on this screen, such as
     *                        'configure/mail-server/'. The help box ends with a link to it.
     *   'actions' => array   Header icon actions; see osc_admin_page_header().
     *   'icons_first' => bool  Draw Help and the icon actions before the buttons.
     *
     * Callables are resolved when the header is drawn, so they may read data the screen
     * computes before including parts/header.php.
     *
     * @param array<string,mixed> $opts
     *
     * @return void
     */
    function osc_admin_page(array $opts)
    {
        \mindstellar\admin\ui\PageState::register($opts);
    }
}

if (!function_exists('osc_admin_page_declared')) {
    /**
     * What this request's osc_admin_page() declared; passing an array records it.
     *
     * @param array<string,mixed>|null $opts
     *
     * @return array<string,mixed>
     */
    function osc_admin_page_declared(?array $opts = null)
    {
        static $declared = array();
        if ($opts !== null) {
            $declared = $opts;
        }

        return $declared;
    }
}

if (!function_exists('osc_admin_page_resolve')) {
    /**
     * A declared value, with a callable called.
     *
     * @param mixed $value
     *
     * @return mixed
     */
    function osc_admin_page_resolve($value)
    {
        return !is_string($value) && is_callable($value) ? $value() : $value;
    }
}

if (!function_exists('osc_admin_section_label')) {
    /**
     * The name of the area a screen belongs to. A "Settings" screen that belongs to a section
     * (Listings, Users, Media, Billing) shows that section's name instead.
     *
     * @param string $section
     *
     * @return string
     */
    function osc_admin_section_label($section)
    {
        if ($section === '' || !function_exists('osc_is_moderator')) {
            return $section;
        }
        $menu = AdminMenu::getInstance();
        [$lit] = $menu->currentIds();
        // A link a plugin added to another section shows under Plugins, so the path says so.
        if ($lit === 'plugins') {
            $titles = array();
            foreach ($menu->get_array_menu() as $id => $item) {
                $titles[$id] = is_array($item) ? ($item[0] ?? '') : '';
            }
            unset($titles['plugins']);

            return in_array($section, $titles, true) ? (string) ($menu->get_array_menu()['plugins'][0] ?? $section) : $section;
        }
        if (!in_array($section, array(__('Settings'), __('Plugins')), true)) {
            return $section;
        }

        return in_array($lit, array('items', 'users', 'media', 'billing'), true)
            ? (string) ($menu->get_array_menu()[$lit][0] ?? $section)
            : $section;
    }
}

if (!function_exists('osc_admin_breadcrumb')) {
    /**
     * The path on the left of the top bar: the section, linked to its main screen, then the
     * declared heading. A screen with no heading shows only the section.
     *
     * @return void
     */
    function osc_admin_breadcrumb()
    {
        $declared = osc_admin_page_declared();
        $section  = osc_admin_section_label((string) osc_admin_page_resolve($declared['section'] ?? ''));
        $heading  = (string) osc_admin_page_resolve($declared['heading'] ?? '');
        if ($section === '') {
            return;
        }
        $url    = '';
        $plugin = null;
        if (function_exists('osc_is_moderator')) {
            $menu  = AdminMenu::getInstance();
            [$lit] = $menu->currentIds();
            $url   = (string) ($menu->get_array_menu()[$lit][1] ?? '');
            // A plugin's screen reads Plugins > plugin name > page, whatever the plugin declared.
            $plugin = $lit === 'plugins' ? $menu->pluginCrumb() : null;
            if ($plugin !== null) {
                $section = (string) ($menu->get_array_menu()['plugins'][0] ?? $section);
                $heading = $heading !== '' && strcasecmp($heading, $plugin['name']) !== 0 ? $heading : $plugin['page'];
                $heading = strcasecmp($heading, $plugin['name']) === 0 ? '' : $heading;
            }
        }
        echo '<nav class="admin-breadcrumb" aria-label="' . osc_esc_html(__('Breadcrumb')) . '"><ol>';
        echo '<li class="admin-breadcrumb-section">'
            . ($url !== '' ? '<a href="' . osc_esc_html($url) . '">' . osc_esc_html($section) . '</a>' : osc_esc_html($section))
            . '</li>';
        if ($plugin !== null) {
            echo '<li class="admin-breadcrumb-section">' . osc_esc_html($plugin['name']) . '</li>';
        }
        if ($heading !== '' && $heading !== $section) {
            echo '<li class="admin-breadcrumb-page" aria-current="page">' . osc_esc_html($heading) . '</li>';
        }
        echo '</ol></nav>';
    }
}

if (!function_exists('osc_admin_page_header')) {
    /**
     * The header row of a screen: its title and the actions that belong beside it.
     *
     * With a 'heading' this is one title row: the heading as the <h1>, then the buttons,
     * then the icon actions (help last). Without one it is the section name as the <h1>,
     * with the icon actions inside it, as it always was.
     *
     * Actions are emitted in one order everywhere: what the page is for first (add,
     * upload), then where to configure it, then help last.
     *
     * Each action: icon (bootstrap-icon name), url, title, and optionally onclick or
     * attrs (associative, escaped). An action with a plus icon shows its title as text. The title is both the tooltip and the accessible name
     * -- an icon with neither is a button that a screen reader announces as nothing.
     * `attrs` is how a header action keeps the id its page's JavaScript binds to.
     *
     * @param string|callable     $section
     * @param array<string,mixed> $opts    'actions' => array, 'help' => bool, 'heading' =>
     *                                     string|callable, 'buttons' => array|callable,
     *                                     'buttons_html' => callable, 'help_title' and
     *                                     'docs_url' => string, for a theme that prints
     *                                     the help in its header
     *
     * @return void
     */
    function osc_admin_page_header($section, array $opts = array())
    {
        $first = !empty($opts['icons_first']);
        $button = AdminThemes::getInstance()->classFor('button');
        $help = static function () use ($opts, $button) {
            if (!empty($opts['help'])) { ?>
                <a class="osc-head-action bi bi-question-circle<?php echo $button; ?>"<?php if ($button !== '') { ?> data-tone="icon"<?php } ?> data-osc-collapse="#help-box" href="#help-box"
                   aria-controls="help-box" aria-expanded="false" role="button"
                   title="<?php echo osc_esc_html(__('Help')); ?>"
                   aria-label="<?php echo osc_esc_html(__('Help')); ?>"></a>
            <?php }
        };
        $icons = static function () use ($opts, $first, $help, $button) {
            if ($first) {
                $help();
            }
            foreach (($opts['actions'] ?? array()) as $action) {
                // `label` is what osc_admin_action_button() calls the visible text, so a
                // caller who builds an action spec there and reuses it here would
                // otherwise render an icon with no accessible name at all.
                $label = (string) ($action['title'] ?? $action['label'] ?? '');
                $attrs = '';
                foreach (($action['attrs'] ?? array()) as $name => $value) {
                    $attrs .= ' ' . osc_esc_html($name) . '="' . osc_esc_html($value) . '"';
                }
                // A plus icon marks the page's add action, which shows its title as text.
                $isAdd     = !empty($action['show_title']) || in_array($action['icon'] ?? '', array('bi-plus', 'bi-plus-lg', 'bi-plus-circle', 'bi-plus-circle-fill'), true);
                $headClass = trim('osc-head-action ' . ($isAdd ? 'osc-head-add ' : '') . (string) ($action['class'] ?? '')) . $button;
                if ($button !== '' && !isset($action['attrs']['data-tone'])) {
                    $attrs .= $isAdd ? ' data-tone="primary"' : ' data-tone="icon"';
                } ?>
                <a href="<?php echo osc_esc_html($action['url'] ?? '#'); ?>" class="<?php echo osc_esc_html($headClass); ?>"
                   <?php if (!empty($action['onclick'])) { ?>onclick="<?php echo osc_esc_html($action['onclick']); ?>"<?php } ?>
                   title="<?php echo osc_esc_html($label); ?>"
                   <?php if (!$isAdd || ($button !== '' && !isset($action['attrs']['aria-label']))) { ?>aria-label="<?php echo osc_esc_html($label); ?>"<?php } ?><?php echo $attrs; ?>>
                    <i class="bi <?php echo osc_esc_html($action['icon'] ?? 'bi-circle'); ?>" aria-hidden="true"></i>
                    <?php if ($isAdd) { ?><span><?php echo osc_esc_html($label); ?></span><?php } ?>
                </a>
            <?php }
            if (!$first) {
                $help();
            }
        };

        $heading = (string) osc_admin_page_resolve($opts['heading'] ?? '');
        if ($heading !== '') {
            $buttons     = osc_admin_page_resolve($opts['buttons'] ?? array());
            $buttonsHtml = $opts['buttons_html'] ?? null;
            osc_admin_page_head($heading, is_array($buttons) ? $buttons : array(), array(
                'level'               => 1,
                'before_actions_html' => $first ? $icons : null,
                'actions_html'        => static function () use ($buttonsHtml, $icons, $first) {
                    if (is_callable($buttonsHtml)) {
                        $buttonsHtml();
                    }
                    if (!$first) {
                        $icons();
                    }
                },
            ));

            return;
        }

        $section = osc_admin_section_label((string) osc_admin_page_resolve($section));
        $class   = trim(AdminThemes::getInstance()->classFor('title')); ?>
        <h1<?php if ($class !== '') { ?> class="<?php echo $class; ?>"<?php } ?>><?php echo osc_esc_html($section); ?>
            <?php $icons(); ?>
        </h1>
        <?php
    }
}

if (!function_exists('osc_admin_page_titled')) {
    /**
     * Whether this request has drawn its page title yet. Passing true records that it has.
     * A screen whose first section heading is also its title asks this to pick the level.
     *
     * @param bool $drawn
     *
     * @return bool
     */
    function osc_admin_page_titled($drawn = false)
    {
        if ($drawn) {
            \mindstellar\admin\ui\PageState::markTitled();
        }

        return \mindstellar\admin\ui\PageState::titled();
    }
}

if (!function_exists('osc_admin_settings_group_tabs')) {
    /**
     * On a Settings screen, the row of tabs for its group (Site, Content, Email, ...).
     * Drawn once per page, by osc_admin_page_head(); a screen's own tabs sit under it.
     *
     * @return void
     */
    function osc_admin_settings_group_tabs()
    {
        static $drawn = false;
        if ($drawn || !function_exists('osc_is_moderator')) {
            return;
        }
        $menu = AdminMenu::getInstance();
        [$section, $entry] = $menu->currentIds();
        if ($section !== 'settings') {
            return;
        }
        // A declared page with no menu entry is in no group; the lookup would land on General.
        $declared = in_array(Params::getParam('action'), array('custom', 'custom_post'), true) ? osc_settings_page(Params::getParamString('id')) : null;
        if ($declared !== null && $declared['menu'] === '') {
            return;
        }
        $tabs = $menu->settingsGroupTabs($entry, osc_is_moderator());
        if ($tabs !== array()) {
            $drawn = true;
            osc_admin_tab_nav($tabs, 'osc-tabnav-group');
        }
    }
}

if (!function_exists('osc_admin_tab_nav')) {
    /**
     * A row of page tabs, each a link with one current; it scrolls sideways on a phone.
     * Each link: label, url, active (bool), and optionally count, drawn as a badge,
     * count_id (id of that badge), attrs (name => value on the <a>).
     *
     * $opts: nav_class (added to the nav), aria_label (on the nav), panels (true draws
     * the in-page tabs oscInitTabs() wires: url is '#panel-id', $class goes on the
     * .osc-tab wrapper, the first or 'active' link opens, nav_class and aria_label are unused).
     *
     * @param array<int,array<string,mixed>> $links
     * @param string                         $class an extra class on the list
     * @param array<string,mixed>            $opts
     *
     * @return void
     */
    function osc_admin_tab_nav(array $links, $class = '', array $opts = array())
    {
        $panels = !empty($opts['panels']);
        $extra  = $class !== '' ? ' ' . osc_esc_html($class) : '';

        if ($panels) {
            ob_start();
        } else {
            $navClass = (string)($opts['nav_class'] ?? '');
            echo '<nav class="osc-tabnav-scroll' . ($navClass !== '' ? ' ' . osc_esc_html($navClass) : '') . '"'
                . (!empty($opts['aria_label']) ? ' aria-label="' . osc_esc_html((string)$opts['aria_label']) . '"' : '')
                . '><ul class="osc-tabnav' . $extra . '">';
        }

        foreach ($links as $link) {
            $active = !empty($link['active']);
            $attrs  = $link['attrs'] ?? array();
            if ($active && !$panels) {
                $attrs = array(
                    'class'        => trim('is-active ' . ($attrs['class'] ?? '')),
                    'aria-current' => 'page',
                ) + $attrs;
            }
            echo '<li' . ($active && $panels ? ' class="ui-tabs-active"' : '') . '><a href="' . osc_esc_html($link['url'] ?? '#') . '"'
                . \mindstellar\admin\ui\Field::attrsString($attrs) . '>'
                . osc_esc_html($link['label'] ?? '')
                . (isset($link['count']) ? osc_admin_count((int)$link['count'], (string)($link['count_id'] ?? '')) : '') . '</a></li>';
        }

        if ($panels) {
            echo \mindstellar\admin\ui\Field::localeStrip(array((string)ob_get_clean()), array('class' => 'ui-osc-tabs osc-tab' . $extra));

            return;
        }

        echo '</ul></nav>';
    }
}

if (!function_exists('osc_admin_filter_chips')) {
    /**
     * Status filters for a list: a row of chips, each a link with its count, the selected one filled.
     * Links take the same keys as osc_admin_tab_nav(); page tabs stay on that helper.
     *
     * $opts: aria_label (the group's name, default "Filter").
     *
     * @param array<int,array<string,mixed>> $links
     * @param string                         $class an extra class on the group
     * @param array<string,mixed>            $opts
     *
     * @return void
     */
    function osc_admin_filter_chips(array $links, $class = '', array $opts = array())
    {
        $theme = AdminThemes::getInstance();
        $tabs = $theme->supports('filter-tabs');
        echo '<div class="osc-chips' . $theme->classFor('views') . ($class !== '' ? ' ' . osc_esc_html($class) : '') . '" role="group" aria-label="'
            . osc_esc_html((string)($opts['aria_label'] ?? __('Filter'))) . '">';

        foreach ($links as $link) {
            $active = !empty($link['active']);
            $attrs  = $link['attrs'] ?? array();
            $classes = 'osc-chip' . $theme->classFor('view');
            if ($active) {
                $classes .= ' is-active' . $theme->classFor('current-view');
            }
            $state = $tabs
                ? ($active ? ['aria-current' => 'page'] : [])
                : ['role' => 'button', 'aria-pressed' => $active ? 'true' : 'false'];
            $attrs = ['class' => trim($classes . ' ' . ($attrs['class'] ?? ''))] + $state + $attrs;
            $label = osc_esc_html($link['label'] ?? '');
            echo '<a href="' . osc_esc_html($link['url'] ?? '#') . '"' . \mindstellar\admin\ui\Field::attrsString($attrs) . '>'
                . ($tabs ? '<span>' . $label . '</span>' : $label)
                . (isset($link['count']) ? \mindstellar\admin\ui\Form::countBadge((int)$link['count'], (string)($link['count_id'] ?? ''), '', $tabs) : '') . '</a>';
        }

        echo '</div>';
    }
}

if (!function_exists('osc_admin_link_group')) {
    /**
     * A segmented group of links where exactly one is current -- a range switch, a view
     * switch. Each link: label, url, active (bool), and optionally count, drawn as a badge;
     * a group with counts is drawn as filter chips.
     *
     * The four statistics screens each rebuilt this loop verbatim, inside their own
     * hand-written two-column grid. The grid is `osc_admin_page_head()`'s job; this is the
     * control that sat in it.
     *
     * @param array<int,array<string,mixed>> $links
     *
     * @return void
     */
    function osc_admin_link_group(array $links)
    {
        if (array_filter($links, static fn ($link) => isset($link['count'])) !== array()) {
            osc_admin_filter_chips($links);

            return;
        }

        echo '<div class="btn-group btn-group-sm" role="group">';
        foreach ($links as $link) {
            $classes = 'btn btn-outline-primary' . (!empty($link['active']) ? ' active' : '');
            echo '<a class="' . $classes . '" href="' . osc_esc_html($link['url'] ?? '#') . '"'
                 . (!empty($link['active']) ? ' aria-current="page"' : '') . '>'
                 . osc_esc_html($link['label'] ?? '') . '</a>';
        }
        echo '</div>';
    }
}

if (!function_exists('osc_admin_empty')) {
    /**
     * The state a screen is in before it has been used: one quiet line, and the action that
     * fills it when there is one.
     *
     * Keys: title, text, action (a single action spec), id, class and tag ('div' or 'li').
     * icon is accepted and ignored.
     * Themes with empty-headings can supply parts/empty-sign.php before the heading.
     *
     * @param array<string,mixed> $opts
     *
     * @return void
     */
    function osc_admin_empty(array $opts)
    {
        $tag   = ($opts['tag'] ?? 'div') === 'li' ? 'li' : 'div';
        $theme = AdminThemes::getInstance();
        $heading = $theme->supports('empty-headings');
        $title = $heading ? (\mindstellar\admin\ui\PageState::headerTitle() !== null ? 'h2' : 'h3') : 'p';
        $class = trim('osc-empty' . $theme->classFor('empty') . ' ' . (string)($opts['class'] ?? ''));
        $link = trim($theme->classFor('link'));
        if ($link !== '' && !empty($opts['action'])) {
            $opts['action']['link_class'] = $link;
        }
        $attrs = array(
            'id'     => ($opts['id'] ?? '') ?: null,
            'class'  => $class,
        ); ?>
        <<?php echo $tag . \mindstellar\admin\ui\Field::attrsString($attrs); ?>>
            <?php if ($heading && ($sign = AdminThemes::partPath('parts/empty-sign.php')) !== null) {
                require $sign;
            } ?><<?php echo $title; ?> class="osc-empty-title"><?php echo osc_esc_html($opts['title'] ?? ''); ?></<?php echo $title; ?>>
            <?php if (!empty($opts['text'])) { ?>
                <p class="osc-empty-text"><?php echo osc_esc_html($opts['text']); ?></p>
            <?php } ?>
            <?php if (!empty($opts['action'])) { ?>
                <div class="osc-empty-action"><?php osc_admin_action_button($opts['action']); ?></div>
            <?php } ?>
        </<?php echo $tag; ?>>
        <?php
    }
}

if (!function_exists('osc_admin_verdict')) {
    /**
     * One box that says whether anything needs doing: one line per issue, each with its
     * own button, the worst tone for the box, red lines first. With no issues it says
     * $healthyText, or nothing when that is empty.
     *
     * Each issue: 'tone' (danger|warning|info), 'text', and an optional 'action' spec
     * (see osc_admin_action_button()).
     *
     * @param array<int,array<string,mixed>> $issues
     * @param string                         $healthyText
     *
     * @return void
     */
    function osc_admin_verdict(array $issues, $healthyText = '')
    {
        if ($issues === array()) {
            if ($healthyText !== '') {
                echo '<div class="callout-success callout-block osc-verdict"><ul class="osc-verdict-list"><li class="osc-verdict-line">'
                    . '<span class="osc-verdict-text">' . osc_esc_html($healthyText) . '</span></li></ul></div>';
            }

            return;
        }
        $issues = \mindstellar\admin\SystemChecks::rank($issues);
        $tone   = \mindstellar\admin\SystemChecks::tone($issues); ?>
        <div class="callout-<?php echo $tone; ?> callout-block osc-verdict">
            <ul class="osc-verdict-list">
                <?php foreach ($issues as $issue) { ?>
                    <li class="osc-verdict-line">
                        <span class="osc-verdict-text"><?php echo osc_esc_html($issue['text'] ?? ''); ?></span>
                        <?php if (!empty($issue['action'])) {
                            osc_admin_action_button($issue['action']);
                        } ?>
                    </li>
                <?php } ?>
            </ul>
        </div>
        <?php
    }
}

if (!function_exists('osc_admin_progress')) {
    /**
     * Work running in the background: a bar, a line saying where it is (read out by
     * screen readers as it changes), and an optional cancel button.
     *
     * Keys: id, value (0-100, or null when the end is not known), label (names the bar),
     * status (the line), cancel (an action spec).
     *
     * @param array<string,mixed> $opts
     *
     * @return void
     */
    function osc_admin_progress(array $opts)
    {
        $value = $opts['value'] ?? null; ?>
        <div class="osc-progress"<?php echo !empty($opts['id']) ? ' id="' . osc_esc_html($opts['id']) . '"' : ''; ?>>
            <div class="osc-progress-main">
                <progress max="100"<?php echo $value === null ? '' : ' value="' . (int) $value . '"'; ?>
                          aria-label="<?php echo osc_esc_html($opts['label'] ?? ''); ?>"></progress>
                <p class="osc-progress-status" aria-live="polite"><?php echo osc_esc_html($opts['status'] ?? ''); ?></p>
            </div>
            <?php if (!empty($opts['cancel'])) { ?>
                <div class="osc-progress-cancel"><?php osc_admin_action_button($opts['cancel']); ?></div>
            <?php } ?>
        </div>
        <?php
    }
}

if (!function_exists('osc_admin_toolbar_open')) {
    /**
     * The filter/search strip above a table.
     *
     * Deliberately NOT the legacy `.table-toolbar`, which is a float with a hard-coded
     * 44px height: anything taller than one line escapes it, and the float narrows the
     * panel beside it. The listing screens are built around that behaviour, so it stays
     * where it is — but new work gets a toolbar that is simply a row.
     *
     * @param array<string,mixed> $opts 'align' => 'start'|'between'|'end' (default 'between');
     *                                  'class', added to the toolbar
     *
     * @return void
     */
    function osc_admin_toolbar_open(array $opts = array())
    {
        $align = $opts['align'] ?? 'between';
        echo '<div class="osc-toolbar osc-toolbar-' . osc_esc_html($align)
            . AdminThemes::getInstance()->classFor('toolbar')
            . (!empty($opts['class']) ? ' ' . osc_esc_html($opts['class']) : '') . '">';
    }
}

if (!function_exists('osc_admin_toolbar_close')) {
    /**
     * Close the strip opened by osc_admin_toolbar_open().
     *
     * @return void
     */
    function osc_admin_toolbar_close()
    {
        echo '</div>';
    }
}

if (!function_exists('osc_admin_pager')) {
    /**
     * Page through a list given its numbers; draws the same pager as osc_admin_pagination(), and nothing for a single page.
     *
     * @param array<string,mixed> $opts 'total', 'per_page', 'page' (1-based), 'base_url', 'params'
     *
     * @return void
     */
    function osc_admin_pager(array $opts)
    {
        $total   = max(0, (int) ($opts['total'] ?? 0));
        $perPage = max(1, (int) ($opts['per_page'] ?? 25));
        $page    = max(1, (int) ($opts['page'] ?? 1));
        $params  = $opts['params'] ?? array();

        if ($total === 0 || ($total <= $perPage && !AdminThemes::getInstance()->supports('single-page-counts')
            && !AdminThemes::getInstance()->supports('footer-page-size'))) {
            \mindstellar\admin\ui\PageState::takePageSize();
            return;
        }

        osc_admin_pagination(array(
            'iTotalDisplayRecords' => $total,
            'iDisplayLength'       => $perPage,
            'iPage'                => $page,
            'iShown'               => max(0, min($perPage, $total - (($page - 1) * $perPage))),
            'base_url'             => ($opts['base_url'] ?? '') . ($params === array() ? '' : '&' . http_build_query($params)),
        ));
    }
}

if (!function_exists('osc_admin_money')) {
    /**
     * Format a micros amount for display, with the currency code rather than a symbol:
     * an admin reconciling against a gateway needs to know it was EUR, not just "$".
     *
     * @param int    $micros
     * @param string $currency ISO 4217
     *
     * @return string
     */
    function osc_admin_money($micros, $currency)
    {
        return \mindstellar\currency\Money::format((int) $micros, (string) $currency);
    }
}

if (!function_exists('osc_admin_col_name')) {
    /**
     * A list column's header as plain text, escaped for a data-col-name attribute. The phone
     * layout prints it before a date or count; a header can hold a sort link.
     *
     * @param array<string,string> $columns the datatable's aColumns
     * @param string               $key     the column id
     *
     * @return string
     */
    function osc_admin_col_name(array $columns, $key)
    {
        $name = trim(html_entity_decode(\mindstellar\utility\Sanitize::stripTags((string) ($columns[$key] ?? '')), ENT_QUOTES, 'UTF-8'));

        return osc_esc_html($name !== '' ? $name : ucfirst(str_replace('_', ' ', (string) $key)));
    }
}

if (!function_exists('osc_admin_table_empty')) {
    /**
     * The "nothing here" row inside a table that has already drawn its header.
     *
     * Replaces the bare "No data available in table" the list screens shared, which told
     * an admin nothing about whether the feature was empty, filtered, or broken. Takes the
     * same keys as osc_admin_empty().
     *
     * @param int                 $colspan Must match the header, or the row will not span the table
     * @param array<string,mixed> $opts
     *
     * @return void
     */
    function osc_admin_table_empty($colspan, array $opts = array())
    {
        echo '<tr class="osc-table-empty-row"><td colspan="' . (int) $colspan . '">';
        osc_admin_empty($opts + array('title' => __('Nothing here yet')));
        echo '</td></tr>';
    }
}

if (!function_exists('osc_admin_bulk_actions')) {
    /**
     * The select-plus-Apply group above a table of selectable rows.
     *
     * Apply takes the theme's own primary, not `.btn-primary`: Bootstrap compiles that
     * to a fixed light-mode fill that stays light under `data-bs-theme="dark"`.
     *
     * Keys: name (select name), options (osc_print_bulk_actions format), id, label.
     * A screen whose options carry per-option markup can pass 'options_html' => callable
     * and print its own <select> instead, keeping the group and its button standard.
     *
     * @param array<string,mixed> $opts
     *
     * @return void
     */
    function osc_admin_bulk_actions(array $opts)
    {
        // 'form' lets the group sit in the toolbar row while still submitting the table's
        // POST form below it. Forms cannot nest, and the row wants the filter beside it.
        $form = isset($opts['form'])
            ? ' form="' . osc_esc_html((string) $opts['form']) . '"'
            : ''; ?>
        <div id="bulk-actions">
            <?php // Outside the group: a visually-hidden label still counts as its first
                  // child, and Bootstrap strips the start radius off everything that is not.?>
            <label class="visually-hidden" for="<?php echo osc_esc_html($opts['id'] ?? 'bulk_actions'); ?>">
                <?php echo osc_esc_html($opts['label'] ?? __('Bulk actions')); ?>
            </label>
            <div class="input-group input-group-sm">
                <?php if (!empty($opts['options_html'])) {
                    ($opts['options_html'])($form);
                } else {
                    osc_print_bulk_actions(
                        $opts['id'] ?? 'bulk_actions',
                        $opts['name'] ?? 'action',
                        $opts['options'] ?? array(),
                        'select-box-extra',
                        $form
                    );
                } ?>
                <button type="submit" id="bulk_apply" class="btn btn-submit"<?php
                    echo $form; ?>><?php _e('Apply'); ?></button>
            </div>
        </div>
        <?php
    }
}

if (!function_exists('osc_admin_bulk_confirm_dialog')) {
    /**
     * The confirm shown before a bulk action runs.
     *
     * Its body is deliberately empty: `osc.js` copies the selected option's
     * `data-dialog-content` into it, so the question matches the action chosen. It cannot
     * go through osc_admin_confirm_dialog(), which owns its own title and text.
     *
     * @param array<string,mixed> $opts 'id' (default 'bulkActionsModal'), 'confirm' (button label),
     *                                 'empty' (warning shown instead when no row is ticked)
     *
     * @return void
     */
    function osc_admin_bulk_confirm_dialog(array $opts = array())
    { ?>
        <dialog id="<?php echo osc_esc_html($opts['id'] ?? 'bulkActionsModal'); ?>"
                class="osc-dialog osc-dialog-danger<?php echo AdminThemes::getInstance()->classFor('dialog'); ?>"<?php
                if (!empty($opts['empty'])) {
                    echo ' data-empty-message="' . osc_esc_html($opts['empty']) . '"';
                } ?>>
            <div class="osc-dialog-body">
                <p class="osc-dialog-title"><?php _e('Bulk actions'); ?></p>
                <p class="osc-dialog-text"></p>
            </div>
            <div class="osc-dialog-actions">
                <button type="button" class="btn btn-dim btn-sm" data-osc-dialog-close><?php _e('Cancel'); ?></button>
                <button type="button" id="bulkActionsSubmit" onclick="bulkActionsSubmit()"
                        class="btn btn-danger btn-sm"><?php echo osc_esc_html($opts['confirm'] ?? __('Delete')); ?></button>
            </div>
        </dialog>
        <?php
    }
}

if (!function_exists('osc_admin_list_filter')) {
    /**
     * The filter strip above a list.
     *
     * Every list screen had written its own: four different wrappers, the page-size select
     * before the form on one screen and after it on the next, and the same "which field am
     * I searching" select rebuilt with its own inline script. The names and ids are the
     * contract with the controllers and with the CSS, so they are passed in rather than
     * generated -- this unifies the shape, not the parameters.
     *
     * Keys: 'page' (the screen's page parameter), 'fields', 'hidden' => name => value,
     *       'advanced' => a dialog selector, 'active' => bool, 'reset' => url,
     *       'id' => form id, 'submit' => the find button's title, 'class' => extra form class,
     *       'tools_html' => trusted controls before the search form.
     *       'chips' => status filter links for osc_admin_filter_chips(), drawn after the bulk actions.
     *
     * A field is one of:
     *   search  name, value, placeholder, id
     *   select  name, value, options (value => word), placeholder (the "any" row), label, id
     *   switch  name, value, id, options (value => array(label, name, id, placeholder))
     *           -- one select choosing which of its own inputs is in play
     *   hidden  name, value, id
     *   date    name, value, label (shown beside the input), id
     *
     * @param array<string,mixed> $opts
     *
     * @return void
     */
    function osc_admin_list_filter(array $opts = array())
    {
        $fields = $opts['fields'] ?? array();
        $active = !empty($opts['active']);
        $chips  = $opts['chips'] ?? array();
        $row    = isset($opts['bulk']) || isset($opts['per_page']) || $chips !== array() || !empty($opts['tools_html']);

        if ($row) {
            osc_admin_toolbar_open(array('align' => isset($opts['bulk']) || $chips !== array() ? 'between' : 'end'));
            if (isset($opts['bulk'])) {
                osc_admin_bulk_actions($opts['bulk']);
            }
            if ($chips !== array()) {
                osc_admin_filter_chips($chips);
            }
            echo '<div class="osc-toolbar-group">';
            echo $opts['tools_html'] ?? '';
        } ?>
        <form method="get" action="<?php echo osc_esc_html(osc_admin_base_url(true)); ?>"
              class="osc-filter nocsrf<?php echo !empty($opts['class']) ? ' ' . osc_esc_html($opts['class']) : ''; ?>"<?php echo isset($opts['id'])
                  ? ' id="' . osc_esc_html($opts['id']) . '"' : ''; ?>>
            <?php if (isset($opts['page'])) { ?>
                <input type="hidden" name="page" value="<?php echo osc_esc_html($opts['page']); ?>"/>
            <?php } ?>
            <?php foreach (($opts['hidden'] ?? array()) as $name => $value) { ?>
                <input type="hidden" name="<?php echo osc_esc_html($name); ?>"
                       value="<?php echo osc_esc_html((string) $value); ?>"/>
            <?php } ?>

            <?php foreach ($fields as $field) {
                osc_admin_list_filter_field($field);
            } ?>

            <?php if (!empty($opts['advanced'])) { ?>
                <?php // One class or the other, never both. Red is for destructive actions;
                      // "a filter is applied" is a state, so it takes the accent.?>
                <a href="#" data-osc-dialog-open="<?php echo osc_esc_html($opts['advanced']); ?>"
                   class="btn btn-sm <?php echo $active ? 'btn-primary' : 'btn-dim'; ?>"
                   title="<?php echo osc_esc_html(__('Show filters')); ?>"><i class="bi bi-filter"></i></a>
            <?php } ?>

            <button type="submit" class="btn btn-sm btn-primary"
                    title="<?php echo osc_esc_html($opts['submit'] ?? __('Find')); ?>">
                <i class="bi bi-search"></i>
            </button>

            <?php if ($active && !empty($opts['reset'])) { ?>
                <a class="btn btn-sm btn-dim osc-filter-reset"
                   href="<?php echo osc_esc_html($opts['reset']); ?>"><?php _e('Reset'); ?></a>
            <?php } ?>
        </form>
        <?php
        if ($row) {
            if (isset($opts['per_page'])) {
                osc_admin_per_page($opts['per_page']);
            }
            echo '</div>';
            osc_admin_toolbar_close();
        }
    }
}

if (!function_exists('osc_admin_list_filter_field')) {
    /**
     * One control inside osc_admin_list_filter(). Split out so a screen with a control
     * nothing else has can render the rest through the component and print that one itself.
     *
     * @param array<string,mixed> $field
     *
     * @return void
     */
    function osc_admin_list_filter_field(array $field)
    {
        $type  = $field['type'] ?? 'search';
        $name  = (string) ($field['name'] ?? '');
        $id    = (string) ($field['id'] ?? ('osc-filter-' . $name));
        $value = (string) ($field['value'] ?? '');

        if ($type === 'hidden') { ?>
            <input type="hidden" id="<?php echo osc_esc_html($id); ?>"
                   name="<?php echo osc_esc_html($name); ?>"
                   value="<?php echo osc_esc_html($value); ?>"/>
            <?php
            return;
        }

        if ($type === 'date') { ?>
            <span class="osc-filter-field">
                <label for="<?php echo osc_esc_html($id); ?>"><?php echo osc_esc_html($field['label'] ?? $name); ?></label>
                <input type="date" id="<?php echo osc_esc_html($id); ?>"
                       name="<?php echo osc_esc_html($name); ?>" class="form-control form-control-sm"
                       value="<?php echo osc_esc_html($value); ?>"/>
            </span>
            <?php
            return;
        }

        if ($type === 'select') { ?>
            <label class="visually-hidden" for="<?php echo osc_esc_html($id); ?>">
                <?php echo osc_esc_html($field['label'] ?? $name); ?>
            </label>
            <select id="<?php echo osc_esc_html($id); ?>" name="<?php echo osc_esc_html($name); ?>"
                    class="form-select form-select-sm">
                <?php if (isset($field['placeholder'])) { ?>
                    <option value=""><?php echo osc_esc_html($field['placeholder']); ?></option>
                <?php } ?>
                <?php foreach (($field['options'] ?? array()) as $optValue => $word) { ?>
                    <option value="<?php echo osc_esc_html((string) $optValue); ?>"
                        <?php echo (string) $optValue === $value ? ' selected' : ''; ?>>
                        <?php echo osc_esc_html((string) $word); ?>
                    </option>
                <?php } ?>
            </select>
            <?php
            return;
        }

        if ($type === 'switch') {
            $options = $field['options'] ?? array();
            $current = isset($options[$value]) ? $value : (string) array_key_first($options); ?>
            <label class="visually-hidden" for="<?php echo osc_esc_html($id); ?>">
                <?php echo osc_esc_html($field['label'] ?? __('Search by')); ?>
            </label>
            <select id="<?php echo osc_esc_html($id); ?>" name="<?php echo osc_esc_html($name); ?>"
                    class="form-select form-select-sm" data-osc-filter-switch>
                <?php foreach ($options as $optValue => $spec) { ?>
                    <option value="<?php echo osc_esc_html((string) $optValue); ?>"
                        <?php echo (string) $optValue === $current ? ' selected' : ''; ?>>
                        <?php echo osc_esc_html((string) ($spec['label'] ?? $optValue)); ?>
                    </option>
                <?php } ?>
            </select>
            <?php foreach ($options as $optValue => $spec) { ?>
                <input type="text" data-osc-filter-for="<?php echo osc_esc_html((string) $optValue); ?>"
                       id="<?php echo osc_esc_html((string) ($spec['id'] ?? ('osc-filter-' . $optValue))); ?>"
                       name="<?php echo osc_esc_html((string) ($spec['name'] ?? '')); ?>"
                       class="form-control form-control-sm<?php
                           echo (string) $optValue === $current ? '' : ' hide'; ?>"
                       placeholder="<?php echo osc_esc_html((string) ($spec['placeholder'] ?? '')); ?>"
                       aria-label="<?php echo osc_esc_html((string) ($spec['label'] ?? $optValue)); ?>"
                       value="<?php echo osc_esc_html((string) ($spec['value'] ?? '')); ?>"/>
            <?php }
            return;
        } ?>

        <label class="visually-hidden" for="<?php echo osc_esc_html($id); ?>">
            <?php echo osc_esc_html($field['label'] ?? $field['placeholder'] ?? $name); ?>
        </label>
        <input type="search" id="<?php echo osc_esc_html($id); ?>"
               name="<?php echo osc_esc_html($name); ?>" class="form-control form-control-sm"
               placeholder="<?php echo osc_esc_html((string) ($field['placeholder'] ?? '')); ?>"
               value="<?php echo osc_esc_html($value); ?>"/>
        <?php
    }
}

if (!function_exists('osc_admin_per_page')) {
    /**
     * The "how many rows" select that sits above a list.
     *
     * Submits on change and carries every other GET parameter through as hidden inputs, so
     * changing the page size keeps the filter, sort and search the admin already set. The
     * form is marked `nocsrf`: it is a GET navigation, and the shutdown injector would
     * otherwise put a token in the query string of every link.
     *
     * Keys: 'label' => a printf format taking the count (e.g. "%d listings"),
     *       'options' => int[], 'name' => query parameter (default iDisplayLength),
     *       'current' => the page size actually in effect.
     *
     * Pass `current`. Without it the select falls back to the request parameter, which is
     * absent on a first visit -- so the browser shows the first option while the
     * controller is using its own default, and the control states a number that is not
     * the one on screen.
     *
     * @param array<string,mixed> $opts
     *
     * @return void
     */
    function osc_admin_per_page(array $opts = array())
    {
        if (empty($opts['footer']) && AdminThemes::getInstance()->supports('footer-page-size')) {
            \mindstellar\admin\ui\PageState::deferPageSize(['footer' => true] + $opts);

            return;
        }
        $name    = $opts['name'] ?? 'iDisplayLength';
        $options = $opts['options'] ?? array(10, 25, 50, 100, 250, 500);
        $label   = $opts['label'] ?? __('%d per page');
        $current = (int) ($opts['current'] ?? Params::getParam($name) ?: 0);
        if (!empty($opts['footer']) && $current > 0 && !in_array($current, $options, true)) {
            $options[] = $current;
            sort($options);
        } ?>
        <form method="get" action="<?php echo osc_esc_html(osc_admin_base_url(true)); ?>" class="inline nocsrf">
            <?php foreach (Params::getParamsAsArray('get') as $key => $value) {
                if ($key === $name || is_array($value) || (!empty($opts['footer']) && in_array($key, ['iPage', 'pageNum', 'partial'], true))) {
                    continue;
                } ?>
                <input type="hidden" name="<?php echo osc_esc_html($key); ?>"
                       value="<?php echo osc_esc_html($value); ?>"/>
            <?php } ?>
            <label class="visually-hidden" for="osc-per-page"><?php _e('Rows per page'); ?></label>
            <select id="osc-per-page" name="<?php echo osc_esc_html($name); ?>"
                    class="form-select form-select-sm" onchange="this.form.submit();">
                <?php foreach ($options as $n) { ?>
                    <option value="<?php echo (int) $n; ?>"<?php echo $current === (int) $n ? ' selected' : ''; ?>>
                        <?php printf($label, (int) $n); ?>
                    </option>
                <?php } ?>
            </select>
        </form>
        <?php
    }
}

if (!function_exists('osc_admin_pagination')) {
    /**
     * The range line and page controls under a DataTables-shaped list.
     *
     * Rows come under `aaData` or `aRows`; a filtered count may sit beside an unfiltered
     * `iTotalRecords`, which adds the "filtered from N total" part of the range line.
     *
     * @param array<string,mixed> $aData The controller's row set plus its display/total counts
     *
     * @return void
     */
    function osc_admin_pagination(array $aData)
    {
        osc_show_pagination_admin(array('show_range' => true) + $aData);
    }
}

if (!function_exists('osc_admin_confirm_dialog')) {
    /**
     * A modal that asks before something irreversible happens.
     *
     * The title says what will happen and the text says what it affects, because "Are you
     * sure? This is permanent" tells an owner nothing they can act on. Destructive by
     * default -- pass 'tone' => 'plain' for a confirm that only interrupts.
     *
     * No CSRF field is emitted. Csrf::init() registers a shutdown filter that injects the
     * token into every <form> on the page that is not marked `nocsrf`, so writing one here
     * would put two identical pairs of hidden inputs in the same form.
     *
     * Keys: id, title, text, confirm (label), confirm_id, method ('get'|'post'), url,
     * fields (name => value hidden inputs), body_html (extra markup, printed as given),
     * confirm_form (the id of a form on the page that the confirm button submits instead,
     * for a form the dialog cannot hold, such as a file upload), form (false for a dialog a
     * script drives: no <form>, the confirm button is type="button", and url, method and fields
     * are unused), attrs (on the <dialog>), title_id, cancel (its label), cancel_id, text_slot
     * (an empty text line for a script to fill).
     *
     * `text` is escaped, exactly as osc_admin_empty()'s `text` is. Pass `text_html` for
     * the rare sentence that needs a <strong>.
     *
     * @param array<string,mixed> $opts
     *
     * @return void
     */
    function osc_admin_confirm_dialog(array $opts)
    {
        $danger = ($opts['tone'] ?? 'danger') === 'danger';
        $form   = ($opts['form'] ?? true) !== false; ?>
        <dialog id="<?php echo osc_esc_html($opts['id'] ?? 'confirmDialog'); ?>"
                class="osc-dialog<?php echo $danger ? ' osc-dialog-danger' : ''; ?><?php echo AdminThemes::getInstance()->classFor('dialog'); ?>"<?php echo \mindstellar\admin\ui\Field::attrsString($opts['attrs'] ?? array()); ?>>
            <?php if ($form) { ?>
            <form method="<?php echo osc_esc_html($opts['method'] ?? 'post'); ?>"
                  action="<?php echo osc_esc_html($opts['url'] ?? osc_admin_base_url(true)); ?>">
                <?php foreach (($opts['fields'] ?? array()) as $name => $value) { ?>
                    <input type="hidden" name="<?php echo osc_esc_html($name); ?>"
                           value="<?php echo osc_esc_html($value); ?>" />
                <?php } ?>
            <?php } ?>
                <div class="osc-dialog-body">
                    <p class="osc-dialog-title"<?php echo !empty($opts['title_id']) ? ' id="' . osc_esc_html($opts['title_id']) . '"' : ''; ?>>
                        <?php if ($danger) { ?>
                            <i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i>
                        <?php } ?>
                        <?php echo osc_esc_html($opts['title'] ?? ''); ?>
                    </p>
                    <?php if (!empty($opts['text']) || !empty($opts['text_html'])) { ?>
                        <p class="osc-dialog-text"><?php
                            echo !empty($opts['text_html'])
                                ? $opts['text_html']
                                : osc_esc_html((string) $opts['text']); ?></p>
                    <?php } elseif (!empty($opts['text_slot'])) { ?>
                        <p class="osc-dialog-text"></p>
                    <?php }
                    if (!empty($opts['body_html'])) {
                        echo $opts['body_html'];
                    } ?>
                </div>
                <div class="osc-dialog-actions">
                    <button type="button" class="btn btn-dim btn-sm"<?php echo !empty($opts['cancel_id']) ? ' id="' . osc_esc_html($opts['cancel_id']) . '"' : ''; ?> data-osc-dialog-close><?php echo osc_esc_html($opts['cancel'] ?? __('Cancel')); ?></button>
                    <button type="<?php echo $form ? 'submit' : 'button'; ?>"
                            <?php if (!empty($opts['confirm_id'])) { ?>id="<?php echo osc_esc_html($opts['confirm_id']); ?>"<?php } ?>
                            <?php if (!empty($opts['confirm_form'])) { ?>form="<?php echo osc_esc_html($opts['confirm_form']); ?>"<?php } ?>
                            class="btn btn-<?php echo $danger ? 'danger' : 'submit'; ?> btn-sm">
                        <?php echo osc_esc_html($opts['confirm'] ?? __('Delete')); ?>
                    </button>
                </div>
            <?php if ($form) { ?>
            </form>
            <?php } ?>
        </dialog>
        <?php
    }
}

if (!function_exists('osc_admin_media_image_field')) {
    /**
     * An image chosen through the media picker (parts/media-picker.php): a hidden input holding the
     * address, a preview, and Choose image / Remove buttons. The page must include the picker.
     */
    function osc_admin_media_image_field(string $id, string $name, string $value, bool $disabled = false): void
    {
        ?>
        <div class="widget-image-field">
            <input type="hidden" id="<?php echo osc_esc_html($id); ?>" class="widget-image-input"
                   name="<?php echo osc_esc_html($name); ?>"
                   value="<?php echo osc_esc_html($value); ?>" <?php echo $disabled ? 'disabled="disabled"' : ''; ?>/>
            <div class="widget-image-preview"<?php echo $value !== '' ? '' : ' hidden'; ?>>
                <img src="<?php echo osc_esc_html($value); ?>" alt=""/>
            </div>
            <div class="widget-image-side">
                <div class="widget-image-actions">
                    <button type="button" class="btn btn-secondary btn-sm widget-image-choose">
                        <?php _e('Choose image'); ?>
                    </button>
                    <button type="button" class="btn btn-link btn-sm widget-image-clear"
                        <?php echo $value !== '' ? '' : 'hidden'; ?>><?php _e('Remove'); ?></button>
                </div>
                <p class="widget-image-meta" hidden></p>
            </div>
        </div>
        <?php
    }
}

/* file end: ./oc-admin/themes/modern/parts/ui.php */
