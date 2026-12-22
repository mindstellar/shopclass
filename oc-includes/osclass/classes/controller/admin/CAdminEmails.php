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
 * Class CAdminEmails
 */
use mindstellar\admin\ListPaging;
use mindstellar\utility\Sanitize;

class CAdminEmails extends AdminSecBaseModel
{
    //specific for this class
    private Page $emailManager;

    /**
     * Take the page manager the email templates are stored through.
     */
    public function __construct()
    {
        parent::__construct();

        //specific things for this class
        $this->emailManager = Page::getInstance();
        osc_run_hook('init_admin_emails');
    }

    //Business Layer...

    /**
     * Draw or save one email template, otherwise list them all.
     *
     * @return void
     */
    public function doModel()
    {
        parent::doModel();

        //specific things for this class
        switch ($this->action) {
            case 'edit':
                if (Params::getParam('id') == '') {
                    $this->redirectTo(osc_admin_base_url(true) . '?page=emails');
                }

                $form     = count(Session::getInstance()->_getForm());
                $keepForm = count(Session::getInstance()->_getKeepForm());
                if ($form == 0 || $form == $keepForm) {
                    Session::getInstance()->_dropKeepForm();
                }

                $this->_exportVariableToView('email', $this->emailManager->findByPrimaryKey(Params::getParamInt('id')));
                $this->doView('emails/frm.php');
                break;
            case 'edit_post':
                osc_csrf_check();
                if ($this->refuseOnDemo(osc_admin_base_url(true) . '?page=emails')) {
                    return;
                }
                $id = Params::getParamInt('id');

                $aFieldsDescription = self::descriptions(Params::getParamsAsArray('', false));
                Session::getInstance()->_setForm('aFieldsDescription', $aFieldsDescription);

                if (!self::save($id, $aFieldsDescription, $this->emailManager)) {
                    $error = _m('The email couldn\'t be updated, at least one title should not be empty');
                    osc_add_flash_error_message($error, 'admin');
                    $this->_exportVariableToView('editorErrors', array('s_title' => $error));
                    $this->_exportVariableToView('email', $this->emailManager->findByPrimaryKey($id));
                    $this->doView('emails/frm.php');
                    break;
                }

                Session::getInstance()->_clearVariables();
                osc_add_flash_ok_message(_m('The email/alert has been updated'), 'admin');
                $this->redirectTo(osc_admin_base_url(true) . '?page=emails');
                break;
            default:
                //-
                $limit = ListPaging::length();
                Params::setParam('iDisplayLength', $limit);
                $p_iPage = ListPaging::page();

                $prefLocale = osc_current_admin_locale();
                $query      = mb_substr(trim(Params::getParamString('q')), 0, 100);
                $emails     = $this->emailManager->listAll(1);
                if ($query !== '') {
                    $emails = array_values(array_filter($emails, static fn (array $email): bool => self::matches($email, $query, $prefLocale)));
                }

                // pagination
                $start = ListPaging::start($p_iPage, $limit);
                $count = count($emails);

                $displayRecords = $limit;
                if (($start + $limit) > $count) {
                    $displayRecords = ($start + $limit) - $count;
                }
                // ----
                $aData = array();
                $max   = ($start + $limit);
                if ($max > $count) {
                    $max = $count;
                }
                for ($i = $start; $i < $max; $i++) {
                    $email = $emails[$i];
                    $options   = array();
                    $options[] = '<a href="' . osc_admin_base_url(true) . '?page=emails&amp;action=edit&amp;id='
                        . $email['pk_i_id'] . '">' . __('Edit') . '</a>';

                    $auxOptions = '<ul>' . PHP_EOL;
                    foreach ($options as $actual) {
                        $auxOptions .= '<li>' . $actual . '</li>' . PHP_EOL;
                    }
                    $actions = '<div class="actions">' . $auxOptions . '</div>' . PHP_EOL;

                    $row     = array();
                    $row[]   = '<strong>' . osc_esc_html(EmailVariables::label((string)$email['s_internal_name'])) . '</strong>' . $actions;
                    $row[]   = EmailVariables::plainSubjectHtml(self::subject($email, $prefLocale));
                    $aData[] = $row;
                }
                // ----
                $array['iTotalRecords']        = $displayRecords;
                $array['iTotalDisplayRecords'] = count($emails);
                $array['iDisplayLength']       = $limit;
                $array['aaData']               = $aData;

                $pastEnd = ListPaging::pastEnd($array, $p_iPage);
                if ($pastEnd !== null) {
                    $this->redirectTo($pastEnd);
                }

                $this->_exportVariableToView('aEmails', $array);
                $this->_exportVariableToView('emailQuery', $query);

                $this->doView('emails/index.php');
        }
    }

    /**
     * The posted subject and message of each locale, from fields named '<locale>#<field>'.
     *
     * @param array<string,mixed> $post the request parameters
     *
     * @return array<string,array<string,string>> locale code => field => value
     */
    public static function descriptions(array $post): array
    {
        $descriptions = array();
        foreach ($post as $key => $value) {
            if (is_string($value) && preg_match('|(.+?)#(.+)|', (string)$key, $m)) {
                $descriptions[$m[1]][$m[2]] = $value;
            }
        }

        return $descriptions;
    }

    /**
     * Write a template's subject and message in every locale posted.
     *
     * Nothing is written unless one locale has a subject. The internal name is how core finds
     * a template to send, so it is never changed here.
     *
     * @param int|string                         $id
     * @param array<string,array<string,string>> $descriptions from descriptions()
     * @param Page                               $pages
     *
     * @return bool false when the save was refused
     */
    public static function save($id, array $descriptions, Page $pages): bool
    {
        $titled = false;
        foreach ($descriptions as $fields) {
            if (($fields['s_title'] ?? '') !== '') {
                $titled = true;
            }
        }
        if (!$titled) {
            return false;
        }

        foreach ($descriptions as $locale => $fields) {
            $pages->updateDescription($id, $locale, $fields['s_title'] ?? '', $fields['s_text'] ?? '');
        }

        return true;
    }

    /**
     * The subject the list shows: the admin's language, else the first one with a title.
     *
     * @param array<string,mixed> $email a listAll() row
     */
    private static function subject(array $email, string $locale): string
    {
        $locales = (array) ($email['locale'] ?? array());
        if (!empty($locales[$locale]['s_title'])) {
            return (string) $locales[$locale]['s_title'];
        }
        $first = current($locales);

        return is_array($first) ? (string) ($first['s_title'] ?? '') : '';
    }

    /**
     * Whether a template's label, internal name or shown subject contains $query, ignoring case.
     *
     * @param array<string,mixed> $email a listAll() row
     */
    private static function matches(array $email, string $query, string $locale): bool
    {
        $name    = (string) ($email['s_internal_name'] ?? '');
        $subject = html_entity_decode(Sanitize::stripTags(EmailVariables::plainSubjectHtml(self::subject($email, $locale))), ENT_QUOTES, 'UTF-8');
        foreach (array(EmailVariables::label($name), $name, $subject) as $text) {
            if (mb_stripos($text, $query, 0, 'UTF-8') !== false) {
                return true;
            }
        }

        return false;
    }

    //hopefully generic...

}

/* file end: ./oc-admin/CAdminEmails.php */
