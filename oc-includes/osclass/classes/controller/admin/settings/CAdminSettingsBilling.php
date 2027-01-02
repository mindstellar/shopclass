<?php

if (!defined('ABS_PATH')) {
    exit('ABS_PATH is not loaded. Direct access is not allowed.');
}

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use mindstellar\admin\form\BillingSettingsScreen;
use mindstellar\admin\form\CoreSettings;
use mindstellar\billing\PaymentGatewayRegistry;
use mindstellar\currency\CurrencyService;

/**
 * The billing switch, and the list of payment gateways installed on this site.
 *
 * This page stays reachable whether billing is on or off — it is where the switch lives,
 * so hiding it with the rest of the section would make the feature impossible to turn
 * back on.
 *
 * Class CAdminSettingsBilling
 */
class CAdminSettingsBilling extends AdminSecBaseModel
{
    /** The seven forms on the screen: the action each posts to, and the tab it sits on. */
    private const FORMS = array(
        'billing_post'          => 'switch',
        'billing_pricing_post'  => 'pricing',
        'billing_offline_post'  => 'offline',
        'billing_upgrades_post' => 'upgrades',
        'billing_limits_post'   => 'limits',
        'billing_receipts_post' => 'receipts',
        'billing_shop_post'     => 'shop',
    );

    /** Tabs for selling credits, which a shop does not do: hidden there, their values kept. */
    private const CREDIT_TABS = array('pricing', 'upgrades', 'limits');

    /**
     * Boots the admin controller and fires the init_admin_settings_billing hook.
     */
    public function __construct()
    {
        parent::__construct();
        osc_run_hook('init_admin_settings_billing');
    }

    //Business Layer...
    /**
     * Saves whichever of the seven billing forms was posted, otherwise draws the screen.
     *
     * @return void
     */
    public function doModel()
    {
        if (isset(self::FORMS[$this->action]) && in_array(self::FORMS[$this->action], self::tabs(), true)) {
            $this->save($this->action);

            return;
        }

        $this->drawForms();
    }

    /**
     * Save one of the seven forms. Which preferences are written, and what is re-registered
     * afterwards, is the declaration's; all that is left here is the CSRF check, the message
     * and where to go next.
     *
     * @param string $action the form action that was posted, one of self::FORMS
     *
     * @return void
     */
    private function save(string $action)
    {
        osc_csrf_check();
        if ($this->refuseOnDemo(self::tabUrl(self::FORMS[$action]))) {
            return;
        }

        $pageId = self::pageId($action);
        $result = CoreSettings::attempt($pageId);
        if ($result['errors'] !== array()) {
            // Redrawn with what was typed rather than thrown away with a redirect.
            $this->drawForms($pageId, $result['values'], self::FORMS[$action]);

            return;
        }

        osc_add_flash_ok_message(self::saved($action), 'admin');
        $this->redirectTo(self::tabUrl(self::FORMS[$action]));
    }

    /**
     * The tabs this site shows: every form's and the payment methods, without the credit tabs
     * in shop mode.
     *
     * @return string[]
     */
    private static function tabs(): array
    {
        $tabs = array_merge(array_values(self::FORMS), array('methods'));

        return osc_is_shop_mode() ? array_values(array_diff($tabs, self::CREDIT_TABS)) : $tabs;
    }

    /**
     * The screen opened on one tab.
     *
     * @param string $tab a value of FORMS, or 'methods'
     *
     * @return string
     */
    private static function tabUrl(string $tab): string
    {
        return osc_admin_base_url(true) . '?page=settings&action=billing&tab=' . $tab;
    }

    /**
     * What each form says once it has saved. Spelled out rather than looked up, because a
     * message built from a variable is one the translators never see.
     *
     * @param string $action
     *
     * @return string
     */
    private static function saved(string $action): string
    {
        switch ($action) {
            case 'billing_pricing_post':
                return _m('Pricing settings have been updated');
            case 'billing_offline_post':
                return _m('Bank transfer settings have been updated');
            case 'billing_upgrades_post':
                return _m('Upgrade settings have been updated');
            case 'billing_limits_post':
                return _m('Seller limit settings have been updated');
            case 'billing_receipts_post':
                return _m('Receipt settings have been updated');
            case 'billing_shop_post':
                return _m('Shop settings have been updated');
            default:
                return _m('Billing settings have been updated');
        }
    }

    /**
     * The declared page one action saves, registered on the way past.
     *
     * @param string $action
     *
     * @return string
     */
    private static function pageId(string $action): string
    {
        switch ($action) {
            case 'billing_pricing_post':
                return BillingSettingsScreen::registerPricing();
            case 'billing_offline_post':
                return BillingSettingsScreen::registerOffline();
            case 'billing_upgrades_post':
                return BillingSettingsScreen::registerUpgrades();
            case 'billing_limits_post':
                return BillingSettingsScreen::registerLimits();
            case 'billing_receipts_post':
                return BillingSettingsScreen::registerReceipts();
            case 'billing_shop_post':
                return BillingSettingsScreen::registerShop();
            default:
                return BillingSettingsScreen::registerSwitch();
        }
    }

    private function tabIsMethods(): bool
    {
        return Params::getParamString('tab') === 'methods';
    }

    /**
     * Exports the seven billing forms and the gateway list, then renders the billing view.
     *
     * @param string     $rejected the page id of the form that was refused, if any
     * @param array|null $values   that form's submitted values
     * @param string     $tab      the tab to open; the request's, when empty
     *
     * @return void
     */
    private function drawForms(string $rejected = '', ?array $values = null, string $tab = '')
    {
        if ($tab === '') {
            $tab = Params::getParamString('tab');
        }
        $this->_exportVariableToView('billing_tab', in_array($tab, self::tabs(), true) ? $tab : 'switch');
        $this->_exportVariableToView('billing_tabs', self::tabs());
        // Exported under the name it has always had as well: a replaced admin theme's own
        // view reads it, and View::_get() answers '' for a key nobody exported -- so the
        // switch would draw unticked and the next save would turn billing off.
        $this->_exportVariableToView('billing_enabled', osc_billing_enabled());
        $listed = PaymentGatewayRegistry::getInstance()->all();
        if (!osc_is_shop_mode()) {
            unset($listed[\mindstellar\billing\gateway\CashOnDeliveryGateway::ID]);
        }
        $this->_exportVariableToView('gateways', $listed);
        $this->_exportVariableToView('fees_code', CurrencyService::feesCode());
        $this->_exportVariableToView('money_gaps', $this->tabIsMethods() ? CurrencyService::make()->moneyGaps() : array());
        $this->_exportVariableToView('billing_forms', BillingSettingsScreen::formVars($rejected, $values));
        $this->doView('settings/billing.php');
    }
}

/* file end: ./oc-includes/osclass/classes/controller/admin/settings/CAdminSettingsBilling.php */
