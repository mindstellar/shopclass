<?php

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

use mindstellar\admin\form\CoreSettings;
use mindstellar\admin\form\MainSettingsScreen;
use mindstellar\currency\CurrencyCode;
use mindstellar\currency\CurrencyService;
use mindstellar\exception\ConflictException;
use mindstellar\exception\InvalidException;
use mindstellar\exception\NotFoundException;
use mindstellar\exception\RefusedException;

/**
 * Class CAdminSettingsCurrencies
 */
class CAdminSettingsCurrencies extends AdminSecBaseModel
{
    /**
     * Boots the admin controller and fires the init_admin_settings_currencies hook.
     */
    public function __construct()
    {
        parent::__construct();
        osc_run_hook('init_admin_settings_currencies');
    }

    //Business Layer...
    /**
     * Routes the currency actions (add, edit, delete) and their views, keyed off the type param.
     *
     * @return void
     */
    public function doModel()
    {
        $type = Params::getParam('type');
        if (in_array($type, array('add_post', 'edit_post', 'delete', 'money', 'offer', 'note_seen'), true)) {
            osc_csrf_check();
            if ($this->refuseOnDemo(osc_admin_base_url(true) . '?page=settings&action=currencies')) {
                return;
            }
        }

        switch ($type) {
            case ('money'):
                $result = CoreSettings::attempt(MainSettingsScreen::registerMoney());
                if ($result['errors'] !== array()) {
                    $this->drawList($result['values']);
                    break;
                }
                osc_add_flash_ok_message(_m('Currency settings have been updated'), 'admin');
                $this->redirectTo(osc_admin_base_url(true) . '?page=settings&action=currencies');
                break;
            case ('offer'):
                $code = Params::getParamString('code');
                $on   = Params::getParamString('offered') === '1';
                try {
                    if ($this->service()->setOffered($code, $on)) {
                        osc_add_flash_ok_message($on ? _m('The currency is offered to sellers') : _m('The currency is no longer offered to sellers'), 'admin');
                    } else {
                        osc_add_flash_info_message(_m('No changes were made'), 'admin');
                    }
                } catch (ConflictException $e) {
                    osc_add_flash_error_message($e->getMessage(), 'admin');
                } catch (NotFoundException $e) {
                    osc_add_flash_warning_message(sprintf(_m("The currency code '%s' doesn't exist"), osc_esc_html($code)), 'admin');
                }
                $this->redirectTo(osc_admin_base_url(true) . '?page=settings&action=currencies');
                break;
            case ('note_seen'):
                $this->service()->dismissOneCurrencyNote();
                $this->redirectTo(osc_admin_base_url(true) . '?page=settings&action=currencies');
                break;
            case ('add'):
                // calling add currency view
                $newCode   = CurrencyCode::normalize(Params::getParamString('code')) ?? '';
                $aCurrency = array(
                    'pk_c_code'     => $newCode,
                    's_name'        => '',
                    's_description' => '',
                    'i_decimals'    => CurrencyCode::decimals($newCode),
                );
                $this->_exportVariableToView('aCurrency', $aCurrency);
                $this->_exportVariableToView('typeForm', 'add_post');

                $this->doView('settings/currency_form.php');
                break;
            case ('add_post'):
                try {
                    $this->service()->create(
                        Params::getParamString('pk_c_code'),
                        Params::getParamString('s_name'),
                        Params::getParamString('s_description'),
                        $this->postedDecimals()
                    );
                    osc_add_flash_ok_message(_m('Currency added'), 'admin');
                } catch (InvalidException $e) {
                    osc_add_flash_error_message($e->getMessage(), 'admin');
                } catch (RefusedException | RuntimeException $e) {
                    osc_add_flash_error_message(_m("Currency couldn't be added"), 'admin');
                }
                $this->redirectTo(osc_admin_base_url(true) . '?page=settings&action=currencies');
                break;
            case ('edit'):
                // calling edit currency view
                $currencyCode = Params::getParam('code');
                $currencyCode = trim(\mindstellar\utility\Sanitize::stripTags($currencyCode));

                if ($currencyCode == '') {
                    osc_add_flash_warning_message(
                        sprintf(_m("The currency code '%s' doesn't exist"), $currencyCode),
                        'admin'
                    );
                    $this->redirectTo(osc_admin_base_url(true) . '?page=settings&action=currencies');
                }

                $aCurrency = Currency::getInstance()->findByPrimaryKey($currencyCode);

                if (!$aCurrency) {
                    osc_add_flash_warning_message(
                        sprintf(_m("The currency code '%s' doesn't exist"), $currencyCode),
                        'admin'
                    );
                    $this->redirectTo(osc_admin_base_url(true) . '?page=settings&action=currencies');
                }

                $this->_exportVariableToView('aCurrency', $aCurrency);
                $this->_exportVariableToView('typeForm', 'edit_post');

                $this->doView('settings/currency_form.php');
                break;
            case ('edit_post'):
                $currencyCode = trim(Params::getParamString('pk_c_code'));
                try {
                    if ($this->service()->update(
                        $currencyCode,
                        Params::getParamString('s_name'),
                        Params::getParamString('s_description'),
                        $this->postedDecimals()
                    )) {
                        osc_add_flash_ok_message(_m('Currency updated'), 'admin');
                    } else {
                        osc_add_flash_info_message(_m('No changes were made'), 'admin');
                    }
                } catch (InvalidException $e) {
                    osc_add_flash_error_message($e->getMessage(), 'admin');
                } catch (NotFoundException $e) {
                    osc_add_flash_warning_message(sprintf(_m("The currency code '%s' doesn't exist"), $currencyCode), 'admin');
                }
                $this->redirectTo(osc_admin_base_url(true) . '?page=settings&action=currencies');
                break;
            case ('delete'):
                // deleting a currency
                $rowChanged    = 0;
                $aCurrencyCode = Params::getParam('code');

                if (!is_array($aCurrencyCode)) {
                    $aCurrencyCode = array($aCurrencyCode);
                }

                $msg_current = '';
                foreach ($aCurrencyCode as $currencyCode) {
                    $currencyCode = is_string($currencyCode) ? trim($currencyCode) : '';
                    try {
                        $this->service()->delete($currencyCode);
                        $rowChanged++;
                    } catch (ConflictException $e) {
                        $msg_current .= '</p><p>' . osc_esc_html($currencyCode . ': ' . $e->getMessage());
                    } catch (RefusedException | RuntimeException $e) {
                        continue;
                    }
                }

                $msg    = '';
                $status = '';
                switch ($rowChanged) {
                    case ('0'):
                        $msg    = _m('No currencies have been deleted');
                        $status = 'error';
                        break;
                    case ('1'):
                        $msg    = _m('One currency has been deleted');
                        $status = 'ok';
                        break;
                    default:
                        $msg    = sprintf(_m('%s currencies have been deleted'), $rowChanged);
                        $status = 'ok';
                        break;
                }

                if ($status == 'ok' && $msg_current != '') {
                    $status = 'warning';
                }

                switch ($status) {
                    case ('error'):
                        osc_add_flash_error_message($msg . $msg_current, 'admin');
                        break;
                    case ('warning'):
                        osc_add_flash_warning_message($msg . $msg_current, 'admin');
                        break;
                    case ('ok'):
                        osc_add_flash_ok_message($msg, 'admin');
                        break;
                }

                $this->redirectTo(osc_admin_base_url(true) . '?page=settings&action=currencies');
                break;
            default:
                $this->drawList();
                break;
        }
    }

    /**
     * The list with the money form on top.
     *
     * @param array<string,mixed>|null $values what a refused money save is handing back
     */
    private function drawList(?array $values = null): void
    {
        $service = $this->service();
        $usage   = $service->usage();
        $site    = CurrencyService::siteCode();
        $listed  = Currency::getInstance()->listAll();
        // The site currency first, then the most used.
        usort($listed, static fn (array $a, array $b): int => array(strtoupper($a['pk_c_code']) !== $site, -($usage[strtoupper($a['pk_c_code'])] ?? 0), $a['pk_c_code'])
            <=> array(strtoupper($b['pk_c_code']) !== $site, -($usage[strtoupper($b['pk_c_code'])] ?? 0), $b['pk_c_code']));
        $this->_exportVariableToView('aCurrencies', $listed);
        $this->_exportVariableToView('money_form', MainSettingsScreen::moneyVars($values));
        $this->_exportVariableToView('money_gaps', $service->moneyGaps());
        $this->_exportVariableToView('one_currency_note', $service->oneCurrencyNote());
        $this->_exportVariableToView('currency_rows', $this->rows($listed, $service, $usage));
        $this->doView('settings/currencies.php');
    }

    /**
     * What each row shows beyond the stored columns: whether it is the site or fees currency,
     * whether sellers are offered it, how many listings use it, and the methods that take it.
     *
     * @param array<int,array<string,mixed>> $listed
     * @param array<string,int>              $usage  listings per currency
     *
     * @return array<string,array<string,mixed>> by upper-cased code
     */
    private function rows(array $listed, CurrencyService $service, array $usage): array
    {
        $site   = CurrencyService::siteCode();
        $fees   = CurrencyService::feesCode();
        $names  = static fn (array $gateways): array => array_values(array_map(static fn ($gateway): string => $gateway->getName(), $gateways));
        $online = CurrencyService::paymentMethods()['online'];
        $rows   = array();
        foreach ($listed as $currency) {
            $code        = strtoupper((string) $currency['pk_c_code']);
            $taking      = CurrencyService::paymentMethods($code);
            $applies     = $code === $fees;
            $rows[$code] = array(
                'site'    => $code === $site,
                'fees'    => $applies && $code !== $site,
                'offered' => $service->isOffered($code),
                'count'   => $usage[$code] ?? 0,
                'online'  => $names($taking['online']),
                'manual'  => $names($taking['manual']),
                // Only the rows money is charged in name the methods that cannot take them.
                'refuses' => $applies || $code === $site ? $names(array_diff_key($online, $taking['online'])) : array(),
                'applies' => $applies,
            );
        }

        return $rows;
    }

    /** The Decimals box as a number, or null when it was left empty. */
    private function postedDecimals(): ?int
    {
        return trim(Params::getParamString('i_decimals')) === '' ? null : Params::getParamInt('i_decimals');
    }

    private function service(): CurrencyService
    {
        return CurrencyService::make();
    }
}

// EOF: ./oc-admin/controller/settings/CAdminSettingsCurrencies.php
