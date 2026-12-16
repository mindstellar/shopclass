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

/**
 * Helper Plugins
 *
 * @package    Shopclass
 * @subpackage Helpers
 * @author     Shopclass
 */

/**
 * Run a hook
 *
 * @param string $hook
 * @param mixed  ...$args
 *
 * @return void
 */
function osc_run_hook($hook, ...$args)
{
    Plugins::runHook($hook, ...$args);
}

/**
 * Apply a filter to a text
 *
 * @param string $hook
 * @param mixed  $content
 * @param mixed  ...$args
 *
 * @return mixed
 */
function osc_apply_filter($hook, $content, ...$args)
{
    return Plugins::applyFilter($hook, $content, ...$args);
}

/**
 * Add a hook
 *
 * @param string   $hook
 * @param callable $function
 * @param int      $priority
 *
 * @return void
 */
function osc_add_hook($hook, $function, $priority = 5)
{
    Plugins::addHook($hook, $function, $priority);
}

/**
 * Add a filter
 *
 * @param string   $hook
 * @param callable $function
 * @param int      $priority
 *
 * @return void
 */
function osc_add_filter($hook, $function, $priority = 5)
{
    Plugins::addHook($hook, $function, $priority);
}

/**
 * Remove a hook's function
 *
 * @param string   $hook
 * @param callable $function
 *
 * @return void
 */
function osc_remove_hook($hook, $function)
{
    Plugins::removeHook($hook, $function);
}

/**
 * Remove a filter's function
 *
 * @param string   $hook
 * @param callable $function
 *
 * @return void
 */
function osc_remove_filter($hook, $function)
{
    Plugins::removeHook($hook, $function);
}

/**
 * If the plugin is attached to the category
 *
 * @param string $name Plugin name
 * @param int    $id   Category id
 *
 * @return bool
 */
function osc_is_this_category($name, $id)
{
    return Plugins::isThisCategory($name, $id);
}

/**
 * Returns plugin's information
 *
 * @param string $plugin 'dir/index.php' path
 *
 * @return array<string,string>
 */
function osc_plugin_get_info($plugin)
{
    return Plugins::getInfo($plugin);
}

/**
 * Check if there's a new version of the plugin
 *
 * A single-plugin convenience over the package index; core reads the index directly.
 *
 * @param string $plugin 'dir/index.php' path
 *
 * @return bool
 * @deprecated since 6.3.0 use mindstellar\market\PackageIndex::forPlugins()->pendingUpdates() instead
 * @see \mindstellar\market\PackageIndex::pendingUpdates()
 */
function osc_plugin_check_update($plugin)
{
    return Plugins::checkUpdate($plugin);
}

/**
 * Register a plugin file to be loaded
 *
 * @param string   $path
 * @param callable $function
 *
 * @return void
 */
function osc_register_plugin($path, $function)
{
    Plugins::register($path, $function);
}

/**
 * Get list of the plugins
 *
 * @return array<string,array<int,array<int,callable>>>
 */
function osc_get_plugins()
{
    return Plugins::getActive();
}

/**
 * Gets if a plugin is installed or not
 *
 * @param string $plugin
 *
 * @return bool
 */
function osc_plugin_is_installed($plugin)
{
    return Plugins::isInstalled($plugin);
}

/**
 * Gets if a plugin is enabled or not
 *
 * @param string $plugin
 *
 * @return bool
 */
function osc_plugin_is_enabled($plugin)
{
    return Plugins::isEnabled($plugin);
}

/**
 * Show the default configure view for plugins (attach them to categories)
 *
 * @param string $plugin
 *
 * @return void
 */
function osc_plugin_configure_view($plugin)
{
    Plugins::configureView($plugin);
}

/**
 * Gets the path to a plugin's resource
 *
 * @param string $file Path relative to PLUGINS_PATH
 *
 * @return string|false False when the file does not exist
 */
function osc_plugin_resource($file)
{
    return Plugins::resource($file);
}

/**
 * Gets plugin's configure url
 *
 * @param string $plugin
 *
 * @return string
 */
function osc_plugin_configure_url($plugin)
{
    return osc_admin_base_url(true) . '?page=plugins&action=configure&plugin=' . $plugin;
}

/**
 * Gets the ajax url
 *
 * @param string               $hook
 * @param array<string,string> $params
 *
 * @return string
 * @since 3.1
 */
function osc_admin_ajax_hook_url($hook = '', $params = array())
{
    return _osc_ajax_hook_url(true, $hook, $params);
}

/**
 * Gets the ajax url
 *
 * @param string               $hook
 * @param array<string,string> $params
 *
 * @return string
 * @since 3.0
 */
function osc_ajax_hook_url($hook = '', $params = array())
{
    return _osc_ajax_hook_url(false, $hook, $params);
}

/**
 * The public index.php address with $query, led by `lang=` when the page is in a language with
 * a prefix. The language always travels in the query here: an ajax answer is cached by its URL.
 *
 * @param string $query e.g. `page=ajax&action=runhook`
 *
 * @return string
 */
function _osc_ajax_base($query = '')
{
    $locale = (string) osc_current_user_locale();
    $prefix = $locale === (string) osc_language()
        ? ''
        : (string) \mindstellar\language\LanguagePrefixes::load()->prefixFor($locale);

    return osc_base_url(true) . '?' . ($prefix === '' ? '' : 'lang=' . rawurlencode($prefix) . '&') . $query;
}

/**
 * Gets the ajax url
 *
 * @param bool                 $admin  Build the admin URL instead of the public one
 * @param string               $hook
 * @param array<string,string> $params
 *
 * @return string
 * @since 3.1
 */
function _osc_ajax_hook_url($admin, $hook, $params)
{
    $url = $admin ? osc_admin_base_url(true) . '?page=ajax&action=runhook' : _osc_ajax_base('page=ajax&action=runhook');

    if ($hook != '') {
        $url .= '&hook=' . $hook;
    }

    if (is_array($params)) {
        $url_params = array();
        foreach ($params as $k => $v) {
            $url_params[] = sprintf('%s=%s', $k, $v);
        }
        $url .= '&' . implode('&', $url_params);
    }

    return $url;
}

/**
 * Gets the path for ajax
 *
 * @param string $file
 *
 * @return string
 */
function osc_ajax_plugin_url($file = '')
{
    $file        = preg_replace('|/+|', '/', str_replace('\\', '/', $file));
    $plugin_path = str_replace('\\', '/', osc_plugins_path());
    $file        = str_replace($plugin_path, '', $file);

    return _osc_ajax_base('page=ajax&action=custom&ajaxfile=' . $file);
}

/**
 * Gets the configure admin's url
 *
 * @param string $file
 *
 * @return string
 */
function osc_admin_configure_plugin_url($file = '')
{
    $file        = preg_replace('|/+|', '/', str_replace('\\', '/', $file));
    $plugin_path = str_replace('\\', '/', osc_plugins_path());
    $file        = str_replace($plugin_path, '', $file);

    return osc_admin_base_url(true) . '?page=plugins&action=configure&plugin=' . $file;
}

/**
 * Say what a plugin's own admin screen is, for the page header core draws around it: the
 * browser title, the help behind the "?" and the icon actions beside the heading. Call it
 * when the plugin loads; the screen's file runs after the header is drawn.
 *
 * Keys: 'title' (browser title, and the page title in the header row), 'heading' (a header
 * title other than 'title'), 'help' (string or callable printing the help box),
 * 'actions' (icon, url, title each; see osc_admin_page_header()).
 *
 * @param string              $route the admin route the screen is drawn on
 * @param array<string,mixed> $opts
 *
 * @return array<string,mixed> what the route declared; with no $opts, only reads it
 */
function osc_admin_plugin_page($route, array $opts = array())
{
    static $pages = array();
    if ($opts !== array()) {
        $pages[(string) $route] = $opts;
    }

    return $pages[(string) $route] ?? array();
}

/**
 * Gets urls for custom plugin administrations options
 *
 * @param string $file
 *
 * @return string
 */
function osc_admin_render_plugin_url($file = '')
{
    $file        = preg_replace('|/+|', '/', str_replace('\\', '/', $file));
    $plugin_path = str_replace('\\', '/', osc_plugins_path());
    $file        = str_replace($plugin_path, '', $file);

    return osc_admin_base_url(true) . '?page=plugins&action=renderplugin&file=' . $file;
}

/**
 * Show custom plugin administrationfile
 *
 * @param string $file
 *
 * @return void
 */
function osc_admin_render_plugin($file = '')
{
    osc_redirect_to(osc_admin_render_plugin_url($file));
}

/**
 * Public URL of a plugin's icon, or a bundled placeholder when it has none.
 * Checks assets/icon.svg, then assets/icon.png, then assets/icon-256.png on
 * disk, in that order.
 *
 * @param string|null $plugin bare directory slug ('better-s3') or the
 *                             filename form Plugins::getInfo() returns
 *                             ('better-s3/index.php'); anything that fails
 *                             slug validation falls back to the placeholder
 *
 * @return string
 */
function osc_plugin_icon_url($plugin = null)
{
    $asset = _osc_plugin_icon_asset($plugin);
    $url   = $asset !== null
        ? osc_base_url() . 'oc-content/plugins/' . $asset
        : osc_base_url() . 'oc-admin/themes/modern/images/placeholder-plugin.svg';

    return osc_apply_filter('plugin_icon_url', $url, $plugin);
}

/**
 * Whether a plugin has an icon asset on disk, as opposed to the fallback
 * placeholder osc_plugin_icon_url() returns.
 *
 * @param string|null $plugin bare slug or filename form; see osc_plugin_icon_url()
 *
 * @return bool
 */
function osc_plugin_has_icon($plugin = null)
{
    return _osc_plugin_icon_asset($plugin) !== null;
}

/**
 * Normalises a plugin identifier down to its directory slug and finds its
 * icon asset on disk. Never interpolates unvalidated input into a filesystem
 * path: a slug that fails the pattern check is treated as not found.
 *
 * @param mixed $plugin bare slug or filename form; see osc_plugin_icon_url()
 *
 * @return string|null the icon path relative to PLUGINS_PATH, or null
 */
function _osc_plugin_icon_asset($plugin)
{
    if (!is_string($plugin) || $plugin === '') {
        return null;
    }

    $slug = strpos($plugin, '/') !== false ? dirname($plugin) : $plugin;
    if (!\mindstellar\utility\Validate::packageName($slug)) {
        return null;
    }

    foreach (array('assets/icon.svg', 'assets/icon.png', 'assets/icon-256.png') as $icon) {
        if (file_exists(osc_plugins_path() . $slug . '/' . $icon)) {
            return $slug . '/' . $icon;
        }
    }

    return null;
}

/**
 * Fix the problem of symbolics links in the path of the file
 *
 * @param string $file The filename of plugin.
 *
 * @return string The fixed path of a plugin.
 */
function osc_plugin_path($file)
{
    $plugin_path = preg_replace('|/+|', '/', str_replace('\\', '/', osc_plugins_path()));

    return $plugin_path . osc_plugin_relative_path($file);
}

/**
 * A plugin file's path inside the plugins folder, e.g. `my-plugin/index.php`.
 *
 * `__FILE__` in a plugin symlinked in from elsewhere is its real path, outside the plugins
 * folder; that is mapped back through the link, so the plugin keeps its own name.
 *
 * @param string $file
 *
 * @return string
 */
function osc_plugin_relative_path($file)
{
    // Sanitize windows paths and duplicated slashes
    $file = preg_replace('|/+|', '/', str_replace('\\', '/', $file));
    if (preg_match('#^.*oc-content/plugins/(.*)$#', $file, $m)) {
        return $m[1];
    }

    static $links = null;
    if ($links === null) {
        $links = array();
        $entries = is_dir(osc_plugins_path()) ? scandir(osc_plugins_path()) : false;
        foreach ($entries ?: array() as $entry) {
            $real = $entry[0] === '.' ? false : realpath(osc_plugins_path() . $entry);
            if ($real !== false && is_link(osc_plugins_path() . $entry)) {
                $links[str_replace('\\', '/', $real) . '/'] = $entry . '/';
            }
        }
    }
    foreach ($links as $real => $entry) {
        if (strpos($file, $real) === 0) {
            return $entry . substr($file, strlen($real));
        }
    }

    return $file;
}

/**
 * Fix the problem of symbolics links in the path of the file
 *
 * @param string $file The filename of plugin.
 *
 * @return string The fixed path of a plugin.
 */
function osc_plugin_url($file)
{
    return osc_base_url() . 'oc-content/plugins/' . dirname(osc_plugin_relative_path($file)) . '/';
}

/**
 * Fix the problem of symbolics links in the path of the file
 *
 * @param string $file The filename of plugin.
 *
 * @return string The fixed path of a plugin.
 */
function osc_plugin_folder($file)
{
    return dirname(osc_plugin_relative_path($file)) . '/';
}

/**
 * A plugin's own folder for files it writes, `oc-content/plugin-data/<slug>/`. It is made on
 * first use and closed to the web, and it survives plugin updates.
 *
 * @param string $slug The plugin's folder name, e.g. `translator`
 *
 * @return string The path with a trailing slash, or '' for a bad slug or a folder that cannot be made
 */
function osc_plugin_data_path(string $slug): string
{
    if (preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/iD', $slug) !== 1) {
        return '';
    }
    $root = CONTENT_PATH . 'plugin-data/';
    $dir  = $root . $slug . '/';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    if (!is_dir($dir) || !is_writable($dir)) {
        return '';
    }
    // One .htaccess on plugin-data/ closes every plugin folder under it.
    \mindstellar\utility\FileSystem::protectFolder($root);

    return $dir;
}
