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

/**
 * Class CAdminLanguages
 */
use mindstellar\admin\BulkAction;
use mindstellar\admin\ListPaging;
use mindstellar\exception\ConflictException;
use mindstellar\language\LanguageService;
use mindstellar\language\LocaleStore;
use mindstellar\utility\AjaxResponse;

class CAdminLanguages extends AdminSecBaseModel
{
    use \mindstellar\base\ActionMap;

    /** Each action and the method that answers it; any other action goes to languages(). */
    private const ACTIONS = array(
        'add'                 => 'addForm',
        'add_post'            => 'addPost',
        'import_locations'    => 'importLocations',
        'published'           => 'publishedList',
        'edit'                => 'editForm',
        'edit_post'           => 'editPost',
        'enable_selected'     => 'enableSelected',
        'disable_selected'    => 'disableSelected',
        'enable_bo_selected'  => 'enableAdminSelected',
        'disable_bo_selected' => 'disableAdminSelected',
        'delete'              => 'deleteSelected',
        'make_default'        => 'makeDefault',
        'make_admin_default'  => 'makeAdminDefault',
    );

    private OSCLocale $localeManager;

    private LanguageService $languages;

    /**
     * Take the locale manager and the language service for this request.
     */
    public function __construct()
    {
        parent::__construct();

        $this->localeManager = OSCLocale::getInstance();
        $this->languages     = LanguageService::make();
        osc_run_hook('init_admin_languages');
    }

    /**
     * Business Layer...
     *
     * Dispatch the requested languages action: add, import from the translation
     * repository, edit, enable/disable, delete, otherwise the list.
     *
     * @return null
     */
    public function doModel()
    {
        $method = $this->actionMethod('languages');

        $this->$method();

        return null;
    }

    /**
     * The form to upload a language package.
     */
    private function addForm(): void
    {
        $this->doView('languages/add.php');
    }

    /**
     * Install an uploaded language package.
     */
    private function addPost(): void
    {
        if ($this->refuseOnDemo(osc_admin_base_url(true) . '?page=languages')) {
            return;
        }
        osc_csrf_check();
        $filePackage = Params::getFiles('package');
        $installed   = false;

        $refused = isset($filePackage['tmp_name']) && is_string($filePackage['tmp_name'])
            ? \mindstellar\language\LanguageService::packageRefusal($filePackage['tmp_name']) : null;
        if ($refused !== null) {
            @unlink($filePackage['tmp_name']);
            osc_add_flash_error_message(osc_esc_html($refused), 'admin');
            $this->redirectTo(osc_admin_base_url(true) . '?page=languages&action=add');
        }
        if (isset($filePackage['size']) && $filePackage['size'] !== 0) {
            $path      = osc_translations_path();
            $installed = \mindstellar\language\LanguageService::make()->packageInstalled($filePackage['tmp_name']);
            $status    = osc_unzip_file($filePackage['tmp_name'], $path);
            @unlink($filePackage['tmp_name']);
        } else {
            $status = 3;
        }

        switch ($status) {
            case (0):
                $msg = _m('The translation folder is not writable');
                osc_add_flash_error_message($msg, 'admin');
                break;
            case (1):
                $kept = osc_importNewLocales();
                if ($kept !== null) {
                    $msg = $installed ? _m('This language was already installed. It has been updated.')
                        : _m('Language installed');
                    osc_add_flash_ok_message($msg, 'admin');
                    $this->flashKeptMails($kept);
                } else {
                    $msg = _m('File uploaded but unable to activate the language');
                    osc_add_flash_error_message($msg, 'admin');
                }
                break;
            case (2):
                $msg = _m('The zip file is not valid');
                osc_add_flash_error_message($msg, 'admin');
                break;
            case (3):
                $msg = _m('No file was uploaded');
                osc_add_flash_warning_message($msg, 'admin');
                $this->redirectTo(osc_admin_base_url(true) . '?page=languages&action=add');
                break;
            case (-1):
            default:
                $msg = _m('The language could not be added.');
                osc_add_flash_error_message($msg, 'admin');
                break;
        }

        osc_invalidate_locale_cache();
        $this->redirectTo(osc_admin_base_url(true) . '?page=languages');
    }

    /**
     * Name the e-mail templates that kept their own text over the language's, and link to them.
     *
     * @param array<int,string> $kept internal names
     */
    private function flashKeptMails(array $kept): void
    {
        if ($kept) {
            $titles = array_map(static fn (string $name): string => osc_esc_html(EmailVariables::label($name)), $kept);
            osc_add_flash_info_message(
                sprintf(
                    _mn('Kept your changes in %1$d e-mail: %2$s.', 'Kept your changes in %1$d e-mails: %2$s.', count($kept)),
                    count($kept),
                    implode(', ', $titles)
                ) . ' <a href="' . osc_admin_base_url(true) . '?page=emails">' . _m('Review e-mails') . '</a>',
                'admin'
            );
        }
    }

    /**
     * The languages the translation repository publishes, as JSON in name order, for the import dialog.
     */
    private function publishedList(): void
    {
        $published = LanguageService::published();
        AjaxResponse::json($published === null ? array() : LanguageService::sortedByName($published), $published === null ? 502 : 200);
        exit;
    }

    /**
     * Install a language from the translation repository.
     */
    private function importLocations(): void
    {
        osc_csrf_check();
        $languageToImport = Params::getParam('language');
        if ($languageToImport != '') {
            if ($this->refuseOnDemo(osc_admin_base_url(true) . '?page=languages')) {
                return;
            }

            $published = LanguageService::published();
            // Without this the button looked broken wherever the server cannot reach
            // the translation repository: the page just came back unchanged.
            if ($published === null) {
                osc_add_flash_error_message(
                    sprintf(
                        _m('Could not read the list of translations at %s. This server has to be able to reach it.'),
                        osc_get_i18n_repository_url()
                    ),
                    'admin'
                );
                $this->redirectTo(osc_admin_base_url(true) . '?page=languages');
            }

            if (isset($published[$languageToImport])) {
                $result = $this->languages->importPublished($languageToImport, $published[$languageToImport]);
                if ($result['refused'] !== null) {
                    osc_add_flash_error_message(osc_esc_html($result['refused']), 'admin');
                    $this->redirectTo(osc_admin_base_url(true) . '?page=languages');
                }
                if (!$result['saved']) {
                    osc_add_flash_error_message(_m('The language could not be added.'), 'admin');
                    $this->redirectTo(osc_admin_base_url(true) . '?page=languages');
                }
                if (!$result['mail']) {
                    osc_add_flash_error_message(_m('The email templates could not be imported.'), 'admin');
                }
                $failed = $result['failed'];
                if ($failed === null) {
                    osc_add_flash_error_message(sprintf(_m('Directory "%s" was not created'), osc_translations_path() . $languageToImport . '/'), 'admin');
                    $this->redirectTo(osc_admin_base_url(true) . '?page=languages');
                }
                osc_invalidate_locale_cache();
                if ($failed > 0) {
                    osc_add_flash_warning_message(
                        sprintf(_m('Language imported, but %d file(s) could not be downloaded.'), $failed),
                        'admin'
                    );
                } else {
                    osc_add_flash_ok_message(_m('Language imported'), 'admin');
                }
                $this->flashKeptMails($result['kept']);
                $this->redirectTo(osc_admin_base_url(true) . '?page=languages');

                return;
            }

            osc_add_flash_error_message(
                sprintf(_m('No published translation was found for %s.'), $languageToImport),
                'admin'
            );
        }
        $this->redirectTo(osc_admin_base_url(true) . '?page=languages');
    }

    /**
     * The language editor.
     */
    private function editForm(): void
    {
        $sLocale = Params::getParamString('id');
        if (!preg_match('/.{2}_.{2}/', $sLocale)) {
            osc_add_flash_error_message(_m('Language id isn\'t in the correct format'), 'admin');
            $this->redirectTo(osc_admin_base_url(true) . '?page=languages');
        }

        $aLocale = $this->localeManager->findByPrimaryKey($sLocale);

        if (count($aLocale) == 0) {
            osc_add_flash_error_message(_m('Language id doesn\'t exist'), 'admin');
            $this->redirectTo(osc_admin_base_url(true) . '?page=languages');
        }

        $this->_exportVariableToView('aLocale', $aLocale);
        $this->_exportVariableToView('sPrefix', $this->languages->prefixes()->prefixFor($sLocale));
        $this->doView('languages/frm.php');
    }

    /**
     * Save the language editor.
     */
    private function editPost(): void
    {
        osc_csrf_check();
        $iUpdated               = 0;
        $languageCode           = Params::getParamString('pk_c_code');
        $enabledWebstie         = Params::getParam('b_enabled');
        $enabledBackoffice      = Params::getParam('b_enabled_bo');
        $languageDirection      = Params::getParam('s_direction');
        $languageName           = Params::getParam('s_name');
        $languageShortName      = Params::getParam('s_short_name');
        $languageDescription    = Params::getParam('s_description');
        $languageCurrencyFormat = Params::getParam('s_currency_format');
        $languageDecPoint       = Params::getParam('s_dec_point');
        $languageNumDec         = Params::getParam('i_num_dec');
        $languageThousandsSep   = Params::getParam('s_thousands_sep');
        $languageDateFormat     = Params::getParam('s_date_format');
        $languageStopWords      = Params::getParam('s_stop_words');
        $languagePrefix         = Params::getParamString('s_prefix');

        // formatting variables
        if (!preg_match('/.{2}_.{2}/', $languageCode)) {
            osc_add_flash_error_message(_m('Language id isn\'t in the correct format'), 'admin');
            $this->redirectTo(osc_admin_base_url(true) . '?page=languages');
        }
        $enabledWebstie    = ($enabledWebstie != '');
        $enabledBackoffice = ($enabledBackoffice != '');
        $languageName      = \mindstellar\utility\Sanitize::stripTags($languageName);
        $languageName      = trim($languageName);

        $languageShortName = \mindstellar\utility\Sanitize::stripTags($languageShortName);
        $languageShortName = trim($languageShortName);

        $languageDescription = \mindstellar\utility\Sanitize::stripTags($languageDescription);
        $languageDescription = trim($languageDescription);

        $languageCurrencyFormat = \mindstellar\utility\Sanitize::stripTags($languageCurrencyFormat);
        $languageCurrencyFormat = trim($languageCurrencyFormat);
        $languageDateFormat     = \mindstellar\utility\Sanitize::stripTags($languageDateFormat);
        $languageDateFormat     = trim($languageDateFormat);
        $languageStopWords      = \mindstellar\utility\Sanitize::stripTags($languageStopWords);
        $languageStopWords      = trim($languageStopWords);

        $msg = '';
        if (!osc_validate_text($languageName)) {
            $msg .= _m('Language name field is required') . '<br/>';
        }
        if ($languageDirection !== 'ltr' && $languageDirection !== 'rtl') {
            $msg .= _m('Language direction field is required') . '<br/>';
        }
        if (!osc_validate_text($languageShortName)) {
            $msg .= _m('Language short name field is required') . '<br/>';
        }
        if (!osc_validate_text($languageDescription)) {
            $msg .= _m('Language description field is required') . '<br/>';
        }
        if (!osc_validate_text($languageCurrencyFormat)) {
            $msg .= _m('Currency format field is required') . '<br/>';
        }
        if (!osc_validate_int($languageNumDec)) {
            $msg .= _m('Number of decimals must only contain numeric characters') . '<br/>';
        }
        $renamed = false;
        if ($msg === '') {
            try {
                $renamed = $this->languages->setPrefix($languageCode, $languagePrefix);
            } catch (ConflictException $e) {
                $msg .= osc_esc_html($e->getMessage()) . '<br/>';
            }
        }
        if ($msg != '') {
            osc_add_flash_error_message($msg, 'admin');
            $this->redirectTo(osc_admin_base_url(true) . '?page=languages&action=edit&id=' . $languageCode);
        }

        $array = array(
            'b_enabled'         => $enabledWebstie,
            'b_enabled_bo'      => $enabledBackoffice,
            's_name'            => $languageName,
            's_direction'       => $languageDirection,
            's_short_name'      => $languageShortName,
            's_description'     => $languageDescription,
            's_currency_format' => $languageCurrencyFormat,
            's_dec_point'       => $languageDecPoint,
            'i_num_dec'         => $languageNumDec,
            's_thousands_sep'   => $languageThousandsSep,
            's_date_format'     => $languageDateFormat,
            's_stop_words'      => $languageStopWords
        );

        $iUpdated = LocaleStore::update($languageCode, $array) + ($renamed ? 1 : 0);
        $this->languages->syncPrefixes();
        osc_invalidate_locale_cache();
        if ($iUpdated > 0) {
            $this->prefixesChanged();
            osc_add_flash_ok_message(sprintf(_m('%s has been updated'), $languageName), 'admin');
        }
        $this->redirectTo(osc_admin_base_url(true) . '?page=languages');
    }

    /**
     * After a change to languages or their prefixes: empty the page cache and rebuild the rules.
     */
    private function prefixesChanged(): void
    {
        osc_purge_page_cache('language');
        Rewrite::getInstance()->rebuildAndPersistRules();
    }

    /**
     * The ticked language codes. With none ticked, or ids in the wrong shape, it says so and goes
     * back to the list.
     *
     * @return array<int,string>
     */
    private function selectedIds(): array
    {
        $id = Params::getParam('id');
        if ($id === '' || $id === array()) {
            osc_add_flash_warning_message(_m('No language selected.'), 'admin');
            $this->redirectTo(osc_admin_base_url(true) . '?page=languages');

            return array();
        }
        if (!is_array($id)) {
            osc_add_flash_warning_message(_m("The language ids aren't in the correct format"), 'admin');
            $this->redirectTo(osc_admin_base_url(true) . '?page=languages');

            return array();
        }

        return array_values(array_filter($id, 'is_string'));
    }

    /**
     * Turn the selected languages on for the site.
     */
    private function enableSelected(): void
    {
        osc_csrf_check();
        $msg      = _m('Selected languages have been enabled for the website');
        $iUpdated = 0;

        foreach ($this->selectedIds() as $i) {
            $iUpdated += $this->languages->enable($i);
        }
        osc_invalidate_locale_cache();

        if ($iUpdated > 0) {
            $this->prefixesChanged();
            osc_add_flash_ok_message($msg, 'admin');
        }

        $this->redirectTo(osc_admin_base_url(true) . '?page=languages');
    }

    /**
     * Turn the selected languages off for the site.
     */
    private function disableSelected(): void
    {
        osc_csrf_check();
        $msg         = _m('Selected languages have been disabled for the website');
        $msg_warning = '';
        $iUpdated    = 0;

        foreach ($this->selectedIds() as $i) {
            try {
                $iUpdated += $this->languages->disable($i);
            } catch (ConflictException $e) {
                $msg_warning = $e->getMessage();
            }
        }
        osc_invalidate_locale_cache();
        if ($iUpdated > 0) {
            $this->prefixesChanged();
        }

        if ($msg_warning != '') {
            if ($iUpdated > 0) {
                osc_add_flash_warning_message($msg . '</p><p>' . $msg_warning, 'admin');
            } else {
                osc_add_flash_warning_message($msg_warning, 'admin');
            }
        } else {
            osc_add_flash_ok_message($msg, 'admin');
        }

        $this->redirectTo(osc_admin_base_url(true) . '?page=languages');
    }

    /**
     * Make one language the website's default, the same setting as General settings.
     */
    private function makeDefault(): void
    {
        $this->setDefault(false);
    }

    /**
     * Make one language the default for oc-admin: the language the login screen offers first.
     */
    private function makeAdminDefault(): void
    {
        $this->setDefault(true);
    }

    private function setDefault(bool $admin): void
    {
        osc_csrf_check();
        try {
            $this->languages->makeDefault(Params::getParamString('id'), $admin);
            if (!$admin) {
                $this->prefixesChanged();
            }
            osc_add_flash_ok_message($admin ? _m('The admin default language has been changed')
                : _m('The default language has been changed'), 'admin');
        } catch (ConflictException $e) {
            osc_add_flash_error_message($e->getMessage(), 'admin');
        }
        $this->redirectTo(osc_admin_base_url(true) . '?page=languages');
    }

    /**
     * Turn the selected languages on for the admin.
     */
    private function enableAdminSelected(): void
    {
        osc_csrf_check();
        $msg      = _m('Selected languages have been enabled for the backoffice (oc-admin)');
        $iUpdated = 0;

        foreach ($this->selectedIds() as $i) {
            $iUpdated += $this->languages->enable($i, true);
        }
        osc_invalidate_locale_cache();

        if ($iUpdated > 0) {
            osc_add_flash_ok_message($msg, 'admin');
        }

        $this->redirectTo(osc_admin_base_url(true) . '?page=languages');
    }

    /**
     * Turn the selected languages off for the admin.
     */
    private function disableAdminSelected(): void
    {
        osc_csrf_check();
        $msg         = _m('Selected languages have been disabled for the backoffice (oc-admin)');
        $msg_warning = '';
        $iUpdated    = 0;

        foreach ($this->selectedIds() as $i) {
            try {
                $iUpdated += $this->languages->disable($i, true);
            } catch (ConflictException $e) {
                $msg_warning = $e->getMessage();
            }
        }
        osc_invalidate_locale_cache();

        if ($msg_warning != '') {
            if ($iUpdated > 0) {
                osc_add_flash_warning_message($msg . '</p><p>' . $msg_warning, 'admin');
            } else {
                osc_add_flash_warning_message($msg_warning, 'admin');
            }
        } else {
            osc_add_flash_ok_message($msg, 'admin');
        }

        $this->redirectTo(osc_admin_base_url(true) . '?page=languages');
    }

    /**
     * Delete the selected languages.
     */
    private function deleteSelected(): void
    {
        osc_csrf_check();
        $ids = $this->selectedIds();
        if ($ids !== array()) {
            $adminLocale = (string) osc_current_admin_locale();
            foreach ($ids as $code) {
                switch ($this->languages->delete($code, $adminLocale)) {
                    case LanguageService::IS_CURRENT:
                        osc_add_flash_warning_message(
                            _m('This is the language you are using. Sign in with another language to delete it.'),
                            'admin'
                        );
                        break;
                    case LanguageService::IS_DEFAULT:
                        osc_add_flash_error_message(
                            sprintf(
                                _m(
                                    "Directory '%s' couldn't be removed because it's the default language. <a href=\"%s\">Set another language</a> as default first and try again"
                                ),
                                $code,
                                osc_admin_base_url(true) . '?page=settings'
                            ),
                            'admin'
                        );
                        break;
                    case LanguageService::DIR_KEPT:
                        osc_add_flash_error_message(sprintf(
                            _m('The language was removed, but its folder "%s" could not be deleted. Delete it yourself.'),
                            $code
                        ), 'admin');
                        break;
                    case LanguageService::DELETED:
                        osc_add_flash_ok_message(
                            sprintf(_m('Language "%s" removed'), $code),
                            'admin'
                        );
                        break;
                    default:
                        osc_add_flash_error_message(
                            sprintf(_m('Language "%s" could not be removed.'), $code),
                            'admin'
                        );
                }
            }
        }
        osc_invalidate_locale_cache();
        $this->redirectTo(osc_admin_base_url(true) . '?page=languages');
    }

    /**
     * One page of the languages table and its counts. Nothing filters this list, so both totals
     * are the number of languages.
     *
     * @param array<int,array<string,mixed>> $locales every t_locale row
     *
     * @return array{iTotalRecords:int,iTotalDisplayRecords:int,iDisplayLength:int,aaData:array<int,array<string,mixed>>}
     */
    public static function tablePage(array $locales, int $start, int $limit): array
    {
        return array(
            'iTotalRecords'        => count($locales),
            'iTotalDisplayRecords' => count($locales),
            'iDisplayLength'       => $limit,
            'aaData'               => array_slice(array_values($locales), $start, $limit),
        );
    }

    /**
     * The URL prefix column: the prefix, "No prefix" for the default language, a dash before one is set.
     */
    public static function prefixCell(?string $prefix): string
    {
        return match (true) {
            $prefix === null => '<span class="text-muted">&mdash;</span>',
            $prefix === ''   => '<span class="text-muted">' . osc_esc_html(__('No prefix')) . '</span>',
            default          => '<code>' . osc_esc_html($prefix) . '</code>',
        };
    }

    /**
     * The link that installs a language's update from the translation repository.
     */
    private static function updateUrl(string $code): string
    {
        return osc_admin_base_url(true) . '?page=languages&amp;action=import_locations&amp;language='
            . osc_esc_html(urlencode($code)) . '&amp;' . osc_csrf_token_url();
    }

    /**
     * The note above the languages table naming each installed language with an update, each with
     * its Update button; empty when there is none. The toolbar's language count links here.
     *
     * @param array<int,array<string,mixed>> $locales  t_locale rows
     * @param mixed                          $toUpdate the saved pending-update list of locale codes
     */
    public static function updateNotice(array $locales, $toUpdate): string
    {
        $ready = array();
        foreach ($locales as $locale) {
            $code = (string) ($locale['pk_c_code'] ?? '');
            if (is_array($toUpdate) && in_array($code, $toUpdate, true)) {
                $ready[$code] = osc_esc_html((string) ($locale['s_name'] ?? $code));
            }
        }
        if ($ready === array()) {
            return '';
        }

        $button = static fn (string $code): string => '<a class="btn btn-primary btn-sm" href="' . self::updateUrl($code) . '">'
            . __('Update') . '</a>';
        if (count($ready) === 1) {
            $body = '<p>' . sprintf(__('An update is ready for %s.'), reset($ready)) . ' ' . $button((string) key($ready)) . '</p>';
        } else {
            $body = '<p>' . sprintf(_n('An update is ready for %d language.', 'Updates are ready for %d languages.', count($ready)), count($ready)) . '</p><ul class="language-update-list">';
            foreach ($ready as $code => $name) {
                $body .= '<li><span>' . $name . '</span>' . $button((string) $code) . '</li>';
            }
            $body .= '</ul>';
        }

        return \mindstellar\admin\ui\Form::callout('info', '<div class="language-updates-body">' . $body . '</div>', array(
            'html' => true,
            'id'   => 'language-updates',
        ));
    }

    /**
     * The languages table.
     */
    private function languages(): void
    {
        if (Params::getParam('checkUpdated') != '') {
            osc_admin_toolbar_update_languages(true);
        }

        if (Params::getParam('action') != '') {
            osc_run_hook('language_bulk_' . Params::getParam('action'), Params::getParam('id'));
        }

        // -----
        $limit = ListPaging::length();
        Params::setParam('iDisplayLength', $limit);
        $this->_exportVariableToView('iDisplayLength', $limit);

        $p_iPage = ListPaging::page();

        $locales  = OSCLocale::getInstance()->listAll();
        $prefixes = $this->languages->prefixes();
        $array    = self::tablePage($locales, ListPaging::start($p_iPage, $limit), $limit);
        // ----
        $aLanguagesToUpdate = osc_update_check_state('languages')['to_update'];
        $this->_exportVariableToView('sLanguageUpdates', self::updateNotice($locales, $aLanguagesToUpdate));
        $bLanguagesToUpdate = is_array($aLanguagesToUpdate);
        // ----
        $aData = array();
        foreach ($array['aaData'] as $l) {
            $row   = array();
            $row[] = '<input type="checkbox" name="id[]" value="' . $l['pk_c_code'] . '"'
                . ' aria-label="' . osc_esc_html(sprintf(__('Select %s'), $l['s_name'])) . '" />';

            $options   = array();
            if ($bLanguagesToUpdate && in_array($l['pk_c_code'], $aLanguagesToUpdate)) {
                $options[] = '<a class="strong" href="' . self::updateUrl($l['pk_c_code']) . '">' . __('Update') . '</a>';
            }
            $options[] = '<a href="' . osc_admin_base_url(true) . '?page=languages&amp;action=edit&amp;id='
                         . $l['pk_c_code']
                         . '">' . __('Edit') . '</a>';
            $isDefault      = $l['pk_c_code'] === osc_language();
            $isAdminDefault = $l['pk_c_code'] === osc_admin_language();
            $defaultLink    = static function (string $action, string $label) use ($l): string {
                return '<a href="' . osc_admin_base_url(true) . '?page=languages&amp;action=' . $action . '&amp;id='
                    . osc_esc_html(urlencode($l['pk_c_code'])) . '&amp;' . osc_csrf_token_url() . '">' . $label . '</a>';
            };
            if (!$isDefault && $l['b_enabled'] == 1) {
                $options[] = $defaultLink('make_default', __('Make site default'));
            }
            if (!$isAdminDefault && $l['b_enabled_bo'] == 1) {
                $options[] = $defaultLink('make_admin_default', __('Make admin default'));
            }
            $options[] =
                '<a href="' . osc_admin_base_url(true) . '?page=languages&amp;action=' . ($l['b_enabled'] == 1
                    ? 'disable_selected' : 'enable_selected') . '&amp;id[]=' . $l['pk_c_code'] . '&amp;'
                . osc_csrf_token_url()
                . '">' . ($l['b_enabled'] == 1 ? __('Disable (website)') : __('Enable (website)')) . '</a> ';
            $options[] =
                '<a href="' . osc_admin_base_url(true) . '?page=languages&amp;action=' . ($l['b_enabled_bo']
                                                                                          == 1
                    ? 'disable_bo_selected' : 'enable_bo_selected') . '&amp;id[]=' . $l['pk_c_code'] . '&amp;'
                . osc_csrf_token_url() . '">' . ($l['b_enabled_bo'] == 1 ? __('Disable (oc-admin)')
                    : __('Enable (oc-admin)'))
                . '</a>';
            $options[] = '<a onclick="return delete_dialog(\'' . $l['pk_c_code'] . '\');"  href="'
                         . osc_admin_base_url(true)
                         . '?page=languages&amp;action=delete&amp;id[]=' . $l['pk_c_code'] . '&amp;'
                         . osc_csrf_token_url() . '">' . __(
                             'Delete'
                         ) . '</a>';

            $auxOptions = '<ul>' . PHP_EOL;
            foreach ($options as $actual) {
                $auxOptions .= '<li>' . $actual . '</li>' . PHP_EOL;
            }
            $actions = '<div class="actions">' . $auxOptions . '</div>' . PHP_EOL;

            ob_start();
            if ($isDefault) {
                echo ' ';
                osc_admin_status('active', __('Site default'));
            }
            if ($isAdminDefault) {
                echo ' ';
                osc_admin_status('active', __('Admin default'));
            }
            $badge = (string) ob_get_clean();
            $row[] = osc_esc_html($l['s_name']) . $badge . $actions;
            $row[] = osc_esc_html($l['s_short_name']);
            $row[] = self::prefixCell($prefixes->prefixFor((string) $l['pk_c_code']));
            $row[] = osc_esc_html($l['s_description']);
            $row[] = \mindstellar\admin\ui\Form::statusBadge(
                $l['b_enabled'] ? 'active' : 'inactive',
                osc_esc_html($l['b_enabled'] ? __('Yes') : __('No'))
            );
            $row[] = \mindstellar\admin\ui\Form::statusBadge(
                $l['b_enabled_bo'] ? 'active' : 'inactive',
                osc_esc_html($l['b_enabled_bo'] ? __('Yes') : __('No'))
            );

            $aData[] = $row;
        }
        // ----
        $array['aaData'] = $aData;

        $pastEnd = ListPaging::pastEnd($array, $p_iPage);
        if ($pastEnd !== null) {
            $this->redirectTo($pastEnd);
        }

        $this->_exportVariableToView('aLanguages', $array);

        $bulk_options = BulkAction::options(
            array(
                'enable_selected' => __('Enable (Website)'),
                'disable_selected' => __('Disable (Website)'),
                'enable_bo_selected' => __('Enable (oc-admin)'),
                'disable_bo_selected' => __('Disable (oc-admin)'),
                'delete' => __('Delete')
            ),
            __('Are you sure you want to %s the selected languages?')
        );
        $bulk_options = osc_apply_filter('language_bulk_filter', $bulk_options);
        $this->_exportVariableToView('bulk_options', $bulk_options);

        $this->doView('languages/index.php');
    }
}

/* file end: ./oc-admin/CAdminLanguages.php */
