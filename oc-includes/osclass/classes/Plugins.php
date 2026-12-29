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

use mindstellar\event\HookBridge;

/**
 * Class Plugins
 */
class Plugins
{
    public static $plugins_infos = array();
    private static $used_hooks = array();
    private static $hooks;
    private static $installed;
    private static $enabled;
    /** @var list<array{0:string,1:string}> */
    private static array $owners = array();

    private static bool $loaded = false;

    /** @var array<string,array<int,array<int|string,array{0:string,1:string}>>> */
    private static array $hookOwners = array();

    /**
     * Nothing to set up; every member of this class is static.
     */
    public function __construct()
    {
    }

    /**
     * Run every callback registered on a filter hook, threading $content through them.
     *
     * @param string $hook
     * @param mixed  $content Value to filter; returned unchanged when nothing is registered
     * @param mixed  ...$args Extra arguments passed to each callback
     *
     * @return mixed
     */
    public static function applyFilter($hook, $content = '', ...$args)
    {
        if (isset(self::$hooks[$hook])) {
            self::$used_hooks[$hook] = true;
            foreach (self::$hooks[$hook] as $priority => $bucket) {
                if (!is_array($bucket)) {
                    continue;
                }
                foreach ($bucket as $k => $fxName) {
                    if (is_callable($fxName)) {
                        $owner = self::$hookOwners[$hook][$priority][$k] ?? null;
                        if ($owner === null) {
                            $content = $fxName($content, ...$args);
                        } else {
                            self::$owners[] = $owner;
                            try {
                                $content = $fxName($content, ...$args);
                            } finally {
                                array_pop(self::$owners);
                            }
                        }
                    } else {
                        trigger_error('Unknown filter ' . $fxName, E_USER_WARNING);
                    }
                }
            }
        }

        return $content;
    }

    /**
     * Whether a plugin (as 'dir/index.php') is in the installed list.
     *
     * @param string $plugin
     *
     * @return bool
     */
    public static function isInstalled($plugin)
    {
        if (!isset(self::$installed)) {
            self::$installed = self::listInstalled();
        }
        if (in_array($plugin, self::$installed)) {
            return true;
        }

        return false;
    }

    /**
     * The installed plugins, as 'dir/index.php' paths.
     *
     * @return string[]
     */
    public static function listInstalled()
    {
        if (isset(self::$installed)) {
            return self::$installed;
        }
        $plugins_list = self::storedList(osc_installed_plugins());
        if (is_array($plugins_list)) {
            self::$installed = $plugins_list;

            return self::$installed;
        }

        return array();
    }

    /**
     * Whether a plugin (as 'dir/index.php') is in the active list.
     *
     * @param string $plugin
     *
     * @return bool
     */
    public static function isEnabled($plugin)
    {
        if (!isset(self::$enabled)) {
            self::$enabled = self::listEnabled();
        }
        if (in_array($plugin, self::$enabled)) {
            return true;
        }

        return false;
    }

    /**
     * The active plugins, as 'dir/index.php' paths.
     *
     * @return string[]
     */
    public static function listEnabled()
    {
        if (isset(self::$enabled)) {
            return self::$enabled;
        }
        $plugins_list = self::storedList(osc_active_plugins());
        if (is_array($plugins_list)) {
            self::$enabled = $plugins_list;

            return self::$enabled;
        }

        return array();
    }

    /**
     * Case-insensitive natural comparison of two plugin info arrays by name.
     *
     * @param array<string,string> $a
     * @param array<string,string> $b
     *
     * @return int
     * @deprecated since 7.1.0, removed in 8.0
     */
    public static function strnatcmpCustom($a, $b)
    {
        return strnatcasecmp($a['plugin_name'], $b['plugin_name']);
    }

    /**
     * The plugin declaring this update URI, as 'dir/index.php'.
     *
     * @param string $uri
     *
     * @return string|false false when no plugin declares it
     * @deprecated since 7.1.0, removed in 8.0
     */
    public static function findByUpdateURI($uri)
    {
        $plugins = self::listAll();
        foreach ($plugins as $p) {
            $info = self::getInfo($p);
            if ($info['plugin_update_uri'] === $uri) {
                return $p;
            }
        }

        return false;
    }

    /**
     * Every plugin found on disk, as 'dir/index.php' paths.
     *
     * @param bool $sort Order them enabled, then installed, then the rest — each by name
     *
     * @return string[]
     */
    public static function listAll($sort = true)
    {
        $plugins     = array();
        $pluginsPath = osc_plugins_path();
        $dir         = opendir($pluginsPath);
        while ($file = readdir($dir)) {
            if (preg_match('/^[a-zA-Z0-9-_]+$/', $file, $matches)) {
                // This has to change in order to catch any .php file
                $pluginPath = $pluginsPath . "$file/index.php";
                if (file_exists($pluginPath)) {
                    $plugins[] = $file . '/index.php';
                } else {
                    trigger_error(sprintf(__('Plugin %s is missing the index.php file %s'), $file, $pluginPath), E_USER_WARNING);
                }
            }
        }
        closedir($dir);

        if ($sort) {
            $enabled       = self::listEnabled();
            $installed     = self::listInstalled();
            $extended_list = array();
            foreach ($plugins as $p) {
                $extended_list[$p] = self::getInfo($p);
            }
            uasort($extended_list, function ($a, $b) {
                return strnatcmp($a['plugin_name'], $b['plugin_name']);
            });
            $plugins = array();
            // Enabled
            foreach ($extended_list as $k => $v) {
                if (in_array($k, $enabled)) {
                    $plugins[] = $k;
                    unset($extended_list[$k]);
                }
            }
            // Installed but disabled
            foreach ($extended_list as $k => $v) {
                if (in_array($k, $installed)) {
                    $plugins[] = $k;
                    unset($extended_list[$k]);
                }
            }
            // Not installed
            foreach ($extended_list as $k => $v) {
                $plugins[] = $k;
            }
        }

        return $plugins;
    }

    /**
     * The header fields declared in a plugin's index.php, parsed once and cached.
     *
     * @param string $plugin 'dir/index.php' path
     *
     * @return array<string,mixed> header strings, plus modes and requires_plugins arrays
     */
    public static function getInfo($plugin)
    {
        if (isset(self::$plugins_infos[$plugin])) {
            return self::$plugins_infos[$plugin];
        }
        $s_info = file_get_contents(osc_plugins_path() . $plugin);
        $info   = array();
        if (preg_match('|Plugin Name:([^\\r\\t\\n]*)|i', $s_info, $match)) {
            $info['plugin_name'] = trim($match[1]);
        } else {
            $info['plugin_name'] = $plugin;
        }

        if (preg_match('|Plugin URI:([^\\r\\t\\n]*)|i', $s_info, $match)) {
            $info['plugin_uri'] = trim($match[1]);
        } else {
            $info['plugin_uri'] = '';
        }

        if (preg_match('|Plugin update URI:([^\\r\\t\\n]*)|i', $s_info, $match)) {
            $info['plugin_update_uri'] = trim($match[1]);
        } else {
            $info['plugin_update_uri'] = '';
        }

        if (preg_match('|Support URI:([^\\r\\t\\n]*)|i', $s_info, $match)) {
            $info['support_uri'] = trim($match[1]);
        } else {
            $info['support_uri'] = '';
        }

        if (preg_match('|Description:([^\\r\\t\\n]*)|i', $s_info, $match)) {
            $info['description'] = trim($match[1]);
        } else {
            $info['description'] = '';
        }

        if (preg_match('|Version:([^\\r\\t\\n]*)|i', $s_info, $match)) {
            $info['version'] = trim($match[1]);
        } else {
            $info['version'] = '';
        }

        if (preg_match('|Author:([^\\r\\t\\n]*)|i', $s_info, $match)) {
            $info['author'] = trim($match[1]);
        } else {
            $info['author'] = '';
        }

        if (preg_match('|Author URI:([^\\r\\t\\n]*)|i', $s_info, $match)) {
            $info['author_uri'] = trim($match[1]);
        } else {
            $info['author_uri'] = '';
        }

        if (preg_match('|Short Name:([^\\r\\t\\n]*)|i', $s_info, $match)) {
            $info['short_name'] = trim($match[1]);
        } else {
            $info['short_name'] = $info['plugin_name'];
        }

        if (preg_match('|Requires Shopclass:([^\\r\\t\\n]*)|i', $s_info, $match)) {
            $info['requires'] = trim($match[1]);
        } else {
            $info['requires'] = '';
        }

        if (preg_match('|Tested up to:([^\\r\\t\\n]*)|i', $s_info, $match)) {
            $info['tested_up_to'] = trim($match[1]);
        } else {
            $info['tested_up_to'] = '';
        }

        if (preg_match('|Requires PHP:([^\\r\\t\\n]*)|i', $s_info, $match)) {
            $info['requires_php'] = trim($match[1]);
        } else {
            $info['requires_php'] = '';
        }

        $manifest                 = \mindstellar\market\PackageManifest::read(dirname(osc_plugins_path() . $plugin), $s_info);
        $info['modes']            = $manifest['modes'];
        $info['requires_plugins'] = $manifest['plugins'];

        $info['filename']             = $plugin;
        self::$plugins_infos[$plugin] = $info;

        return $info;
    }

    /**
     * Absolute path to a file inside the plugins directory, if it exists.
     *
     * @param string $path Path relative to the plugins directory
     *
     * @return string|false
     */
    public static function resource($path)
    {
        $fullPath = PLUGINS_PATH . $path;

        return file_exists($fullPath) ? $fullPath : false;
    }

    /**
     * Register the callback that runs when this plugin is installed.
     *
     * @param string   $path     The plugin's own __FILE__
     * @param callable $function
     *
     * @return void
     */
    public static function register($path, $function)
    {
        $path = str_replace(PLUGINS_PATH, '', $path);
        $tmp  = explode('oc-content/plugins/', $path);
        if (count($tmp) == 2) {
            $path = $tmp[1];
        }
        self::addHook('install_' . $path, $function);
    }

    /**
     * Register a callback on a hook, unless that exact callback is already on it. On a name a typed
     * event owns, the callback becomes a listener of that event instead.
     *
     * @param string   $hook
     * @param callable $function
     * @param int      $priority Any integer, negative included; lower runs first
     *
     * @return void
     */
    public static function addHook($hook, $function, $priority = 5)
    {
        $hook = (string) $hook;
        // Only a name holding a path, such as a plugin's install hook, needs cleaning.
        if (strpbrk($hook, '/\\') !== false) {
            $hook        = preg_replace('|/+|', '/', str_replace('\\', '/', $hook));
            $plugin_path = str_replace('\\', '/', osc_plugins_path());
            $hook        = str_replace($plugin_path, '', $hook);
        }
        $priority    = (int)$priority;
        $bridge      = HookBridge::claims($hook) ? HookBridge::active() : null;
        if ($bridge !== null && $bridge->eventFor($hook) !== null) {
            $bridge->add($hook, $function, $priority);

            return;
        }
        if (!isset(self::$hooks[$hook])) {
            self::$hooks[$hook] = [$priority => [$function]];
        } else {
            foreach (self::$hooks[$hook] as $bucket) {
                if (in_array($function, $bucket, true)) {
                    return;
                }
            }
            self::$hooks[$hook][$priority][] = $function;
            ksort(self::$hooks[$hook], SORT_NUMERIC);
        }
        if (self::$owners !== []) {
            self::$hookOwners[$hook][$priority][array_key_last(self::$hooks[$hook][$priority])] = self::currentOwner();
        }
    }

    /**
     * Install and activate a plugin.
     *
     * @param string $path 'dir/index.php' path
     *
     * @return true|array<string,string> true on success, else an array carrying error_code
     */
    public static function install($path)
    {
        osc_run_hook('before_plugin_install');
        self::resetOpcache();

        $plugins_list = self::storedList(osc_installed_plugins());

        if (is_array($plugins_list) && in_array($path, $plugins_list)) {
            return array('error_code' => 'error_installed');
        }

        if (!file_exists(PLUGINS_PATH . $path)) {
            return array('error_code' => 'error_file');
        }

        try {
            self::includeAs('plugin', self::slug($path), PLUGINS_PATH . $path);

            self::runHook('install_' . $path);

            // A crash in an earlier install can leave the plugin active but not installed; finish that install.
            $active = self::storedList(osc_active_plugins());
            if (!(is_array($active) && in_array($path, $active, true)) && !self::activate($path)) {
                return array('error_code' => '');
            }
        } catch (Throwable $e) {
            return array('error_code' => 'custom_error', 'msg' => $e->getMessage());
        }

        $plugins_list[] = $path;
        osc_set_preference('installed_plugins', serialize($plugins_list));

        // Check if something failed
        if (ob_get_length() > 0) {
            return array('error_code' => 'error_output', 'output' => ob_get_clean());
        }

        osc_run_hook('after_plugin_install');

        return true;
    }

    /**
     * What went wrong in an install() result, or null when it worked. An install that printed
     * output is installed and on, but still reported.
     *
     * @param true|array<string,string> $result what install() returned
     */
    public static function installError($result): ?string
    {
        if ($result === true) {
            return null;
        }

        return match (is_array($result) ? (string) ($result['error_code'] ?? '') : '') {
            'error_installed' => __('Plugin is already installed'),
            'error_file'      => __("Plugin couldn't be installed because their files are missing"),
            'custom_error'    => sprintf(__("Plugin couldn't be installed because of: %s"), (string) ($result['msg'] ?? '')),
            'error_output'    => sprintf(__('Plugin was installed, but printed this output while installing: %s'), (string) ($result['output'] ?? '')),
            default           => __("Plugin couldn't be installed"),
        };
    }

    /**
     * Run every callback registered on an action hook, in priority order.
     *
     * @param string $hook
     * @param mixed  ...$args Arguments passed to each callback
     *
     * @return void
     */
    public static function runHook($hook, ...$args)
    {
        if (isset(self::$hooks[$hook])) {
            self::$used_hooks[$hook] = true;
            foreach (self::$hooks[$hook] as $priority => $bucket) {
                if (!is_array($bucket)) {
                    continue;
                }
                foreach ($bucket as $k => $fxName) {
                    if (is_callable($fxName)) {
                        $owner = self::$hookOwners[$hook][$priority][$k] ?? null;
                        if ($owner === null) {
                            $fxName(...$args);
                        } else {
                            self::$owners[] = $owner;
                            try {
                                $fxName(...$args);
                            } finally {
                                array_pop(self::$owners);
                            }
                        }
                    } else {
                        trigger_error('Invalid callable ' . $fxName . ' on hook ' . $hook, E_USER_WARNING);
                    }
                }
            }
        }
    }

    /**
     * Add a plugin to the active list and fire its enable hook.
     *
     * @param string $path 'dir/index.php' path
     *
     * @return bool false when it was already active
     * @throws Throwable what the plugin's own code threw; the plugin stays off
     */
    public static function activate($path)
    {
        osc_run_hook('before_plugin_activate');
        self::resetOpcache();

        $plugins_list = self::storedList(osc_active_plugins());

        if (is_array($plugins_list) && in_array($path, $plugins_list)) {
            return false;
        }

        // Load it before it is saved as on, so a plugin that cannot load never stops the site.
        if (file_exists(PLUGINS_PATH . $path)) {
            self::includeAs('plugin', self::slug($path), PLUGINS_PATH . $path);
        }

        $before         = $plugins_list;
        $plugins_list[] = $path;
        osc_set_preference('active_plugins', serialize($plugins_list));

        try {
            self::reload();
            self::runHook($path . '_enable');
        } catch (Throwable $e) {
            osc_set_preference('active_plugins', serialize($before));
            throw $e;
        }

        osc_run_hook('after_plugin_activate');

        return true;
    }

    /**
     * Re-read the preferences and load the active plugins again.
     *
     * @return void
     */
    public static function reload()
    {
        osc_reset_preferences();
        self::init();
    }

    /**
     * Load the active plugins.
     *
     * @return void
     */
    public static function init()
    {
        self::loadActive();
    }

    /**
     * Include every active plugin's entry file, which is what registers its hooks.
     *
     * @return void
     */
    public static function loadActive()
    {

        $plugins_list = self::listEnabled();

        if (is_array($plugins_list) && count($plugins_list) > 0) {
            foreach ($plugins_list as $plugin_name) {
                $pluginPath = PLUGINS_PATH . $plugin_name;
                if (file_exists($pluginPath)) {
                    self::includeAs('plugin', self::slug($plugin_name), $pluginPath);
                }
            }
        }
        self::$loaded = true;
    }

    /**
     * Whether the active plugins have been loaded in this request.
     */
    public static function loaded(): bool
    {
        return self::$loaded;
    }

    /**
     * The plugin or theme whose code is running, as array(kind, slug) with kind 'plugin' or
     * 'theme'; null for core. Set while its entry file is included and while a hook callback it
     * added runs, so the slug is the folder name core loaded it by, symlink or not.
     *
     * @return array{0:string,1:string}|null
     */
    public static function currentOwner(): ?array
    {
        return self::$owners === array() ? null : self::$owners[array_key_last(self::$owners)];
    }

    /**
     * The folder name of the plugin whose code is running; null for core or a theme.
     */
    public static function currentPluginSlug(): ?string
    {
        $owner = self::currentOwner();

        return $owner !== null && $owner[0] === 'plugin' ? $owner[1] : null;
    }

    /**
     * Run $fn as code of the plugin or theme $slug. Nests: the previous owner is back afterwards.
     *
     * @return mixed what $fn returns
     */
    public static function runAs(string $kind, string $slug, callable $fn)
    {
        self::$owners[] = array($kind, $slug);
        try {
            return $fn();
        } finally {
            array_pop(self::$owners);
        }
    }

    /**
     * include_once $file as code of the plugin or theme $slug.
     */
    public static function includeAs(string $kind, string $slug, string $file): void
    {
        self::runAs($kind, $slug, static function () use ($file): void {
            include_once $file;
        });
    }

    /**
     * Reads a stored plugin list; an empty preference is an empty list, not an unserialize warning.
     *
     * @return array|false
     */
    private static function storedList($stored)
    {
        $stored = (string) $stored;

        return $stored === '' ? array() : unserialize($stored, array('allowed_classes' => false));
    }

    /**
     * The plugin folder in a 'dir/index.php' path.
     */
    public static function slug(string $path): string
    {
        return explode('/', ltrim(str_replace('\\', '/', $path), '/'), 2)[0];
    }

    /**
     * Drop the compiled-bytecode (opcache) cache so a plugin's code change takes
     * effect immediately. With opcache.validate_timestamps=Off (the usual production
     * setting) a just-installed, updated, activated or deactivated plugin would keep
     * running the OLD bytecode until php-fpm restarts — which looks like the change
     * "not taking", or worse, runs a stale class against new state and fatals. Called
     * from a web request (the normal admin flow) this clears the FPM pool's cache so
     * the next request recompiles from disk. Public so theme activation can reuse it.
     *
     * @return void
     */
    public static function resetOpcache()
    {
        if (function_exists('opcache_reset') && ini_get('opcache.enable')) {
            @opcache_reset();
        }
    }

    /**
     * Check if hook had run previously
     *
     * @param string $hook
     *
     * @return bool
     * @since 4.0.0
     */
    public static function hadRun($hook)
    {
        return isset(self::$used_hooks[$hook]);
    }

    /**
     * Check if hook is registered
     *
     * @param string $hook
     *
     * @return bool
     * @since 4.0.0
     */
    public static function hasHook($hook)
    {
        $bridge = HookBridge::claims($hook) ? HookBridge::active() : null;
        if ($bridge !== null && $bridge->eventFor($hook) !== null) {
            return $bridge->has($hook);
        }
        if (!isset(self::$hooks[$hook])) {
            return false;
        }
        // removeHook() unsets individual callbacks but leaves the (now empty) priority
        // buckets behind, so a bare isset() reports true forever once a hook has ever been
        // registered. Answer the question the name asks: is anything still listening?
        foreach (self::$hooks[$hook] as $callbacks) {
            if (!empty($callbacks)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The callbacks registered on a hook, in the order they run.
     *
     * @return array<int,callable|string>
     */
    public static function callbacks(string $hook): array
    {
        $bridge = HookBridge::claims($hook) ? HookBridge::active() : null;
        if ($bridge !== null && $bridge->eventFor($hook) !== null) {
            return $bridge->callbacks($hook);
        }
        $callbacks = array();
        foreach (self::$hooks[$hook] ?? array() as $bucket) {
            foreach ((array)$bucket as $callback) {
                $callbacks[] = $callback;
            }
        }

        return $callbacks;
    }

    /**
     * Deactivate a plugin, run its uninstall hook and drop it from the installed list.
     *
     * @param string $path 'dir/index.php' path
     *
     * @return bool false when the installed list could not be read
     * @throws Throwable what the plugin's own code threw; the plugin is uninstalled all the same
     */
    public static function uninstall($path)
    {
        osc_run_hook('before_plugin_uninstall');
        self::resetOpcache();

        $plugins_list = self::storedList(osc_installed_plugins());

        $path = str_replace(PLUGINS_PATH, '', $path);
        if (!is_array($plugins_list) || $plugins_list === array()) {
            return false;
        }

        // Drop it from the list before its code runs: a plugin that cannot load must still be removable.
        foreach ($plugins_list as $k => $v) {
            if ($v == $path) {
                unset($plugins_list[$k]);
            }
        }
        osc_set_preference('installed_plugins', serialize($plugins_list));

        $error = null;
        foreach (array(
            static fn () => self::includeAs('plugin', self::slug($path), PLUGINS_PATH . $path),
            static fn () => self::deactivate($path),
            static fn () => self::runHook($path . '_uninstall'),
        ) as $step) {
            try {
                $step();
            } catch (Throwable $e) {
                $error ??= $e;
            }
        }

        $plugin = self::getInfo($path);
        self::cleanCategoryFromPlugin($plugin['short_name']);

        osc_run_hook('after_plugin_uninstall');

        if ($error !== null) {
            throw $error;
        }

        return true;
    }

    /**
     * Remove a plugin from the active list and fire its disable hook.
     *
     * @param string $path 'dir/index.php' path
     *
     * @return bool false when the active list could not be read
     * @throws Throwable what the plugin's own code threw; the plugin is off all the same
     */
    public static function deactivate($path)
    {
        osc_run_hook('before_plugin_deactivate');
        self::resetOpcache();

        $plugins_list = self::storedList(osc_active_plugins());

        $path = str_replace(osc_plugins_path(), '', $path);
        // check if there is some plugin enabled
        if (!is_array($plugins_list)) {
            return false;
        }

        // remove $path from the active plugins list
        foreach ($plugins_list as $k => $v) {
            if ($v == $path) {
                unset($plugins_list[$k]);
            }
        }

        // Saved before its own code runs, so it is off even when that code fails.
        osc_set_preference('active_plugins', serialize($plugins_list));

        $error = null;
        try {
            self::runHook($path . '_disable');
        } catch (Throwable $e) {
            $error = $e;
        }

        self::reload();

        osc_run_hook('after_plugin_deactivate');

        if ($error !== null) {
            throw $error;
        }

        return true;
    }

    /**
     * Drop every category association held by a plugin.
     *
     * @param string $plugin The plugin's short name
     *
     * @return void
     */
    public static function cleanCategoryFromPlugin($plugin)
    {
        (new PluginCategory())->clear($plugin);
    }

    /**
     * Whether a plugin is associated with a category.
     *
     * @param string $name The plugin's short name
     * @param int    $id   Category id
     *
     * @return bool
     */
    public static function isThisCategory($name, $id)
    {
        return (new PluginCategory())->isThisCategory($name, $id);
    }

    /**
     * Whether the catalogue offers this plugin a version it can safely move to.
     *
     * Reads the same PackageIndex the admin list and the toolbar counter read, so one
     * plugin's answer can never disagree with the count beside it. A catalogue failure
     * is absorbed as "no update", exactly as _osc_check_plugins_update() does -- a
     * network problem must not surface as an update prompt.
     *
     * @param string $plugin 'dir/index.php' path
     *
     * @return bool
     * @deprecated since 6.3.0 use mindstellar\market\PackageIndex::forPlugins()->pendingUpdates() instead
     * @see \mindstellar\market\PackageIndex::pendingUpdates()
     */
    public static function checkUpdate($plugin)
    {
        try {
            $pending = \mindstellar\market\PackageIndex::forPlugins()->pendingUpdates();
        } catch (\Throwable $e) {
            return false;
        }

        return isset($pending[dirname($plugin)]);
    }

    /**
     * Redirect to a plugin's configuration screen, resolving a plugin name to its path.
     *
     * @param string $path 'dir/index.php' path, or the plugin's declared name
     *
     * @return void
     */
    public static function configureView($path)
    {
        $plugin = str_replace(PLUGINS_PATH, '', $path);
        if (stripos($plugin, '.php') === false) {
            $plugins_list = self::storedList(osc_active_plugins());
            if (is_array($plugins_list)) {
                foreach ($plugins_list as $p) {
                    $data = self::getInfo($p);
                    if ($plugin == $data['plugin_name']) {
                        $plugin = $p;
                        break;
                    }
                }
            }
        }
        osc_redirect_to(osc_plugin_configure_url($plugin));
    }

    /**
     * Associate a plugin with the given categories, and their subcategories.
     *
     * @param int[]  $categories
     * @param string $plugin     The plugin's short name
     *
     * @return void
     */
    public static function addToCategoryPlugin($categories, $plugin)
    {
        if (empty($categories)) {
            return;
        }
        $dao_category = new Category();
        $ids          = array();
        $todo         = array_map('intval', (array) $categories);
        while ($todo !== array()) {
            $catId = array_shift($todo);
            if (isset($ids[$catId])) {
                continue;
            }
            $ids[$catId] = $catId;
            $subs        = $dao_category->findSubcategories($catId);
            foreach (is_array($subs) ? $subs : array() as $sub) {
                $todo[] = (int) $sub['pk_i_id'];
            }
        }
        (new PluginCategory())->add($plugin, array_values($ids));
    }

    /**
     * Unregister a callback from a hook, whatever priority it was added at.
     *
     * @param string   $hook
     * @param callable $function
     *
     * @return void
     */
    public static function removeHook($hook, $function)
    {
        $bridge = HookBridge::claims($hook) ? HookBridge::active() : null;
        if ($bridge !== null && $bridge->eventFor($hook) !== null) {
            $bridge->remove($hook, $function);

            return;
        }
        if (!isset(self::$hooks[$hook])) {
            return;
        }
        foreach (self::$hooks[$hook] as $priority => $bucket) {
            foreach ($bucket as $k => $v) {
                if ($v == $function) {
                    unset(self::$hooks[$hook][$priority][$k], self::$hookOwners[$hook][$priority][$k]);
                }
            }
        }
    }

    /**
     * Take every callback off a hook and return them, as priority => list of callbacks. Used when a
     * typed event starts owning the name, so callbacks added before that move over to it.
     *
     * @return array<int,array<int,callable|string>>
     */
    public static function detach(string $hook): array
    {
        $callbacks = self::$hooks[$hook] ?? array();
        unset(self::$hooks[$hook], self::$hookOwners[$hook]);

        return $callbacks;
    }

    /**
     * Every registered hook, as hook name => priority => list of callbacks.
     *
     * @return array<string,array<int,array<int,callable>>>
     */
    public static function getActive()
    {
        return self::$hooks;
    }
}
