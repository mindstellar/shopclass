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

use mindstellar\utility\Deprecate;

/**
 * Scripts enqueue class.
 *
 * @since 3.1.1
 */
class Scripts extends Dependencies
{
    use \mindstellar\base\SharedInstance;

    /**
     * Keep an array of loaded scripts
     *
     * @var array
     */
    private $scriptsLoaded;
    /**
     * Ids of inline code blocks already enqueued this request, for dedup.
     *
     * @var array
     */
    private $inlineLoaded = array();

    /**
     * Start with an empty registry, queue and loaded-script list.
     */
    public function __construct()
    {
        parent::__construct();
        $this->scriptsLoaded = array();
    }

    /**
     * Enqueue a block of inline JavaScript into the footer, after the file scripts.
     *
     * Prints on the footer hook at priority 9 — after printScripts() (priority 8) so
     * declared dependencies are already parsed, and before the scripts_loaded event
     * (priority 10). Footer-only by design: deferred inline code that waits for
     * DOMContentLoaded needs its dependencies in the document first.
     *
     * @param string      $code         JavaScript wrapped in its own <script> tag
     * @param array|null  $dependencies registered script ids this code needs enqueued alongside it
     * @param bool        $admin        target the admin document instead of the front
     * @param string|null $id           optional id; a repeated id is enqueued only once
     *
     * @return void
     */
    public static function enqueueScriptCode($code, $dependencies = null, $admin = false, $id = null)
    {
        $self   = self::getInstance();
        $prefix = $admin === true ? 'admin_' : '';

        if ($id !== null) {
            if (isset($self->inlineLoaded[$id])) {
                return;
            }
            $self->inlineLoaded[$id] = true;
        }

        $print_code = static function () use ($code) {
            echo $code . PHP_EOL;
        };
        Plugins::addHook($prefix . 'footer', $print_code, 9);

        if (is_array($dependencies)) {
            foreach ($dependencies as $script) {
                $self->enqueueScript($script);
            }
        }
    }

    /**
     * Enqueue script to be loaded
     *
     * @param string $id
     *
     * @return void
     */
    public function enqueueScript($id)
    {
        $this->queue[$id] = $id;
    }

    /**
     * @deprecated 7.0.0 Use getInstance(); it returns the shared instance, not a new one.
     */
    public static function newInstance()
    {
        return self::getInstance();
    }

    /**
     * Initialize Scripts
     *
     * @return void
     */
    public static function init()
    {
        if (defined('OC_ADMIN') && OC_ADMIN) {
            self::initPrintScripts(true);
        } else {
            self::initPrintScripts();
        }

        // Core's scripts; their styles are registered in Styles::init(). Needs the helpers loaded.
        osc_register_script('tiny_mce', osc_asset_url_versioned(osc_assets_url('tinymce/tinymce.min.js')));
        osc_register_script('osc-ui-common', osc_asset_url_versioned(osc_assets_url('osclass/ui-common.js')));
        osc_register_script('osc-flash-dismiss', osc_asset_url_versioned(osc_assets_url('osclass/flash-dismiss.js')));
        osc_register_script('osc-place-field', osc_asset_url_versioned(osc_assets_url('osclass/place-field.js')), 'osc-ui-common');
        osc_register_script('osc-uploader', osc_asset_url_versioned(osc_assets_url('osclass/osc-uploader.js')));
        osc_register_script('osc-order-actions', osc_asset_url_versioned(osc_assets_url('osclass/order-actions.js')));
        osc_register_script('osc-guest-checkout', osc_asset_url_versioned(osc_assets_url('osclass/guest-checkout.js')));
    }

    /**
     *  Print the HTML tags to load the scripts
     *
     * @return void
     */
    public function printScripts()
    {
        // Emit scripts with `defer` (parallel download, non-blocking, executed in order
        // after parsing) — the modern default. It is enabled by default in the admin,
        // which is fully vanilla and whose inline scripts wait for DOMContentLoaded; it is
        // left off on the public front by default, because a legacy theme's inline
        // `$(document).ready(...)` cannot run before a deferred jQuery. Any theme or plugin
        // can force it either way with the `scripts_defer` filter, e.g. a modern front
        // theme opting in:  osc_add_filter('scripts_defer', static function () { return true; });
        $defer = Plugins::applyFilter('scripts_defer', defined('OC_ADMIN') && OC_ADMIN) ? ' defer' : '';
        foreach ($this->getScripts() as $script) {
            if ($script && !in_array($script, $this->scriptsLoaded, false)) {
                echo '<script src="' . Plugins::applyFilter('theme_url', $script) . '"' . $defer . '></script>' . PHP_EOL;
                $this->scriptsLoaded[] = $script;
            }
        }
    }

    /**
     *  Get the scripts urls
     *
     * @return string[]
     */
    public function getScripts()
    {
        $scripts = array();
        $this->order();
        foreach ($this->resolved as $id) {
            if (isset($this->registered[$id]['url'])) {
                $scripts[] = $this->registered[$id]['url'];
            }
        }

        return $scripts;
    }

    /**
     * Init Scripts enqueue hooks
     *
     * Also fires the deprecated header_scripts_loaded / footer_scripts_loaded hooks;
     * both were deprecated in 5.1.0 in favour of scripts_loaded.
     *
     * @param bool $admin Register the admin_* hooks instead of the front ones
     *
     * @return void
     */
    private static function initPrintScripts(bool $admin = false)
    {
        $prefix = '';
        if ($admin === true) {
            $prefix = 'admin_';
        }
        $printScript = function () {
            Scripts::getInstance()->printScripts();
        };
        if (!Preference::getInstance()->get($prefix.'enqueue_scripts_in_footer')) {
            Plugins::addHook($prefix.'header', $printScript, 8);
            Deprecate::deprecatedRunHook($prefix.'header_scripts_loaded', '5.1.0', $prefix.'scripts_loaded');
        }
        Plugins::addHook($prefix.'footer', $printScript, 8);
        $scriptsLoaded = static function () use ($prefix) {
            Plugins::runHook($prefix.'scripts_loaded');
            Deprecate::deprecatedRunHook($prefix.'footer_scripts_loaded', '5.1.0', $prefix.'scripts_loaded');
        };
        Plugins::addHook($prefix.'footer', $scriptsLoaded, 10);
    }

    /**
     * Add script to be loaded
     *
     * @param string               $id
     * @param string               $url
     * @param string|string[]|null $dependencies One id, a list of ids, or null for none
     *
     * @return void
     */
    public function registerScript($id, $url, $dependencies = null)
    {
        $this->register($id, $url, $dependencies);
    }

    /**
     * Remove script to not be loaded
     *
     * @param string $id
     *
     * @return void
     */
    public function unregisterScript($id)
    {
        $this->unregister($id);
    }

    /**
     * Enqueu script to be loaded
     *
     * @param string $id
     *
     * @return void
     * @deprecated since 4.0.0
     * @see Scripts::enqueueScript()
     */
    public function enqueuScript($id)
    {
        Deprecate::deprecatedFunction(__METHOD__, '4.0.0', 'Scripts::enqueueScript()');
        $this->enqueueScript($id);
    }

    /**
     * Remove script from the queue.
     *
     * @param string $id
     *
     * @return void
     */
    public function removeScript($id)
    {
        unset($this->queue[$id]);
    }
}
