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
 * Class CAdminItems
 */
use mindstellar\admin\BulkAction;
use mindstellar\admin\form\CoreSettings;
use mindstellar\admin\form\ItemSettingsScreen;
use mindstellar\admin\ListPaging;
use mindstellar\auth\Actor;
use mindstellar\billing\ListingCheckout;
use mindstellar\exception\ConflictException;
use mindstellar\exception\InvalidException;
use mindstellar\exception\RefusedException;
use mindstellar\install\SampleData;
use mindstellar\listing\ListingCounters;
use mindstellar\listing\ListingEnableVetoException;
use mindstellar\listing\ListingInput;
use mindstellar\listing\ListingOffReasons;
use mindstellar\listing\ListingQuery;
use mindstellar\listing\ListingService;
use mindstellar\listing\ListingStatus;
use mindstellar\listing\ListingStore;
use mindstellar\listing\PhotoService;
use mindstellar\listing\SavedListing;
use mindstellar\moderation\ListingApproval;
use mindstellar\moderation\ListingModeration;

class CAdminItems extends AdminSecBaseModel
{
    use \mindstellar\base\ActionMap;

    //specific for this class
    private Item $itemManager;

    /** Each action and the method that answers it; any other action shows the listings table. */
    private const ACTIONS = array(
        'bulk_actions'   => 'bulkActions',
        'delete'         => 'deleteListings',
        'status'         => 'setStatus',
        'publish_free'   => 'publishFree',
        'status_premium' => 'setFlag',
        'status_spam'    => 'setFlag',
        'clear_reports'  => 'clearReports',
        'clear_stat'     => 'clearStat',
        'item_edit'      => 'itemEdit',
        'item_edit_post' => 'itemEditPost',
        'deleteResource' => 'deleteResource',
        'post'           => 'newItem',
        'post_item'      => 'newItemPost',
        'settings'       => 'settings',
        'settings_post'  => 'settingsPost',
        'items_reported' => 'reported',
        'remove_sample'  => 'removeSample',
    );

    /**
     * Take the item manager for this request.
     */
    public function __construct()
    {
        parent::__construct();

        //specific things for this class
        $this->itemManager = Item::getInstance();
        osc_run_hook('init_admin_items');
    }

    //Business Layer...

    /**
     * Dispatch the requested listings action: bulk actions, the per-listing status,
     * premium, spam and stat toggles, the edit and post forms, item settings, and the
     * reported-listings screen.
     *
     * @return false|null false when a status action was given nothing usable to act on
     */
    public function doModel()
    {
        parent::doModel();

        if (osc_is_moderator() && ($this->action === 'settings' || $this->action === 'settings_post')) {
            osc_add_flash_error_message(_m("You don't have enough permissions"), 'admin');
            $this->redirectTo(osc_admin_base_url());
        }

        $method = $this->actionMethod('listings');

        return $this->$method() === false ? false : null;
    }

    /**
     * Apply a bulk action to the selected listings.
     */
    private function bulkActions(): void
    {
        osc_csrf_check();
        switch (Params::getParam('bulk_actions')) {
            case 'enable_all':
                $this->bulkEnable();
                break;
            case 'disable_all':
                $this->bulkModerate('disable', static fn (int $n) => _mn('%d listing has been blocked', '%d listings have been blocked', $n));
                break;
            case 'activate_all':
                $this->bulkModerate('activate', static fn (int $n) => _mn('%d listing has been activated', '%d listings have been activated', $n));
                break;
            case 'deactivate_all':
                $this->bulkModerate('deactivate', static fn (int $n) => _mn('%d listing has been deactivated', '%d listings have been deactivated', $n));
                break;
            case 'premium_all':
                $this->bulkModerate('premium', static fn (int $n) => _mn('%d listing has been marked as premium', '%d listings have been marked as premium', $n));
                break;
            case 'depremium_all':
                $this->bulkModerate('unpremium', static fn (int $n) => _mn('%d listing is no longer premium', '%d listings are no longer premium', $n));
                break;
            case 'spam_all':
                $this->bulkModerate('spam', static fn (int $n) => _mn('%d listing has been marked as spam', '%d listings have been marked as spam', $n));
                break;
            case 'despam_all':
                $this->bulkModerate('unspam', static fn (int $n) => _mn('%d listing is no longer marked as spam', '%d listings are no longer marked as spam', $n));
                break;
            case 'delete_all':
                $manager = $this->itemManager;
                BulkAction::apply(
                    static function ($id) use ($manager) {
                        $item = $manager->findByPrimaryKey($id);

                        return $item && (new ListingService())->delete((int) $item['pk_i_id'], (string) $item['s_secret'], Actor::fromSession(true));
                    },
                    '%d listing has been deleted',
                    '%d listings have been deleted'
                );
                break;
            case 'clear_spam_all':
                $this->bulkClearStat('spam', '%d listing has been unmarked as spam', '%d listings have been unmarked as spam');
                break;
            case 'clear_bad_all':
                $this->bulkClearStat('bad', '%d listing has been unmarked as missclassified', '%d listings have been unmarked as missclassified');
                break;
            case 'clear_dupl_all':
                $this->bulkClearStat('duplicated', '%d listing has been unmarked as duplicated', '%d listings have been unmarked as duplicated');
                break;
            case 'clear_expi_all':
                $this->bulkClearStat('expired', '%d listing has been unmarked as expired', '%d listings have been unmarked as expired');
                break;
            case 'clear_offe_all':
                $this->bulkClearStat('offensive', '%d listing has been unmarked as offensive', '%d listings have been unmarked as offensive');
                break;
            case 'clear_all':
                $this->bulkClearStat('all', '%d listing has been unmarked', '%d listings have been unmarked');
                break;
            case 'clear_reports_all':
                // 'clear_all' only resets the raw t_item_stats counters. This also
                // forgets the deduplicated report log, so the reports already on
                // file cannot immediately re-trigger the report-threshold auto-block.
                $manager = $this->itemManager;
                BulkAction::apply(
                    static function ($id) use ($manager) {
                        if (!$manager->findByPrimaryKey($id)) {
                            return false;
                        }
                        ListingCounters::clearAllReports((int) $id);

                        return true;
                    },
                    '%d listing has had its reports cleared',
                    '%d listings have had their reports cleared'
                );
                break;
            default:
                if (Params::getParam('bulk_actions') != '') {
                    osc_run_hook('item_bulk_' . Params::getParam('bulk_actions'), Params::getParam('id'));
                }
                break;
        }
        $this->redirectTo(Params::getServerParam('HTTP_REFERER', false, false));
    }

    /** @param \Closure(int):string $message */
    private function bulkModerate(string $action, \Closure $message): void
    {
        $ids = Params::getParamArray('id');
        if ($ids === []) {
            return;
        }

        $moderation = ListingModeration::make();
        $adminId = (int) osc_logged_admin_id();
        $count = BulkAction::countChanges($ids, static function ($id) use ($moderation, $action, $adminId): bool {
            try {
                return $moderation->apply($action, (int) $id, $adminId, '');
            } catch (RefusedException $e) {
                return false;
            }
        });
        osc_add_flash_ok_message(sprintf($message($count), $count), 'admin');
    }

    /**
     * Unblock or approve the selected listings, and say how many are live and how many stay off.
     */
    private function bulkEnable(): void
    {
        $ids = Params::getParamArray('id');
        if ($ids === []) {
            return;
        }

        $live = $off = 0;
        $warnings = [];
        $moderation = ListingModeration::make();
        $adminId = (int) osc_logged_admin_id();
        BulkAction::countChanges($ids, static function ($id) use ($moderation, $adminId, &$live, &$off, &$warnings): bool {
            $changed = false;
            try {
                $changed = $moderation->apply('enable', (int) $id, $adminId, '');
            } catch (ListingEnableVetoException $e) {
                $warnings[$e->getMessage() ?: _m('That change could not be applied.')] = true;

                return false;
            } catch (RefusedException $e) {
                // Counted below with the listings that stay off.
            }
            $row = ListingStore::find((int) $id, array('*'));
            if ($row !== null) {
                ListingOffReasons::of($row) === [] ? $live++ : $off++;
            }

            return $changed;
        });
        if ($live || (!$off && !$warnings)) {
            osc_add_flash_ok_message(sprintf(_mn('%d listing is live now', '%d listings are live now', $live), $live), 'admin');
        }
        if ($off) {
            osc_add_flash_warning_message(sprintf(_mn(
                '%d listing stays off: its status says why.',
                '%d listings stay off: the status of each says why.',
                $off
            ), $off), 'admin');
        }
        foreach (array_keys($warnings) as $message) {
            osc_add_flash_warning_message(osc_esc_html($message), 'admin');
        }
    }

    /**
     * Remove the sample data the installer added. Admins only.
     */
    private function removeSample(): void
    {
        osc_csrf_check();
        if (osc_is_moderator()) {
            osc_add_flash_error_message(_m("You don't have enough permissions"), 'admin');
            $this->redirectTo(osc_admin_base_url(true) . '?page=items');
        }
        (new SampleData())->remove(Actor::fromSession(true));
        osc_add_flash_ok_message(_m('The sample data has been removed'), 'admin');
        $this->redirectTo(osc_admin_base_url(true) . '?page=tools&action=cleanup');
    }

    /**
     * Delete the selected listings.
     */
    private function deleteListings(): void
    {
        osc_csrf_check();
        $id      = Params::getParam('id');
        $success = false;

        foreach ($id as $i) {
            if ($i) {
                $aItem   = $this->itemManager->findByPrimaryKey($i);
                $success = (new ListingService())->delete((int) $aItem['pk_i_id'], (string) $aItem['s_secret'], Actor::fromSession(true));
            }
        }

        if ($success) {
            osc_add_flash_ok_message(_m('The listing has been deleted'), 'admin');
        } else {
            osc_add_flash_error_message(_m("The listing couldn't be deleted"), 'admin');
        }

        $this->redirectTo(Params::getServerParam('HTTP_REFERER', false, false));
    }

    /**
     * Activate, deactivate, enable or disable one listing.
     *
     * @return false|null false when there was nothing usable to act on
     */
    private function setStatus(): ?bool
    {
        osc_csrf_check();
        $id     = Params::getParamInt('id');
        $value  = Params::getParamString('value');
        $action = array('ACTIVE' => 'activate', 'INACTIVE' => 'deactivate', 'ENABLE' => 'enable', 'DISABLE' => 'disable')[$value] ?? '';
        if ($id <= 0 || $action === '') {
            return false;
        }
        $done = array(
            'activate'   => _m('The listing has been activated'),
            'deactivate' => _m('The listing has been deactivated'),
            'enable'     => static fn () => self::enabledMessage($id),
            'disable'    => _m('The listing has been blocked'),
        );
        $this->moderate($action, $id, $done[$action], _m("The listing can't be activated because it's blocked"));
        $this->redirectTo(Params::getServerParam('HTTP_REFERER', false, false));

        return null;
    }

    /**
     * Say that the listing is live, or warn why it stays off. Read after the change: unblocked or
     * approved, it can still be off for another reason.
     */
    private static function enabledMessage(int $id): void
    {
        $stays = match (ListingOffReasons::of(ListingStore::find($id, array('*')) ?? array('pk_i_id' => $id))[0] ?? '') {
            ListingOffReasons::UNPAID   => _m('The listing is no longer blocked. It waits for payment again.'),
            ListingOffReasons::ACCOUNT  => _m('The listing stays off: the owner\'s account is not active.'),
            ListingOffReasons::CATEGORY => _m('The listing stays off: its category is switched off.'),
            ListingOffReasons::SPAM     => _m('The listing stays off: it is marked as spam.'),
            ListingOffReasons::PENDING  => _m('The listing stays off: it is inactive.'),
            ListingOffReasons::EXPIRED  => _m('The listing stays off: it has expired.'),
            default                     => '',
        };
        self::liveMessage(_m('The listing is live now'), $stays);
    }

    /** The success message, or the warning when the listing stays off. */
    private static function liveMessage(string $live, string $stays): void
    {
        if ($stays === '') {
            osc_add_flash_ok_message($live, 'admin');
        } else {
            osc_add_flash_warning_message($stays, 'admin');
        }
    }

    /**
     * Put a listing that waits for payment live without charging the seller.
     *
     * @return false|null false when there was nothing usable to act on
     */
    private function publishFree(): ?bool
    {
        osc_csrf_check();
        $id = Params::getParamInt('id');
        if ($id <= 0) {
            return false;
        }

        try {
            if (ListingCheckout::publishFree($id, Actor::admin((int) osc_logged_admin_id()))) {
                osc_add_flash_ok_message(_m('The listing is published; the seller was not charged'), 'admin');
            } else {
                osc_add_flash_error_message(_m('The listing is not waiting for payment'), 'admin');
            }
        } catch (ConflictException $e) {
            osc_add_flash_error_message(osc_esc_html($e->getMessage()), 'admin');
        }
        $back = (string) Params::getServerParam('HTTP_REFERER', false, false);
        $this->redirectTo($back !== '' ? $back : osc_admin_base_url(true) . '?page=items');

        return null;
    }

    /**
     * Mark one listing as premium or spam, or unmark it.
     *
     * @return false|null false when there was nothing usable to act on
     */
    private function setFlag(): ?bool
    {
        osc_csrf_check();
        $id    = Params::getParamInt('id');
        $value = Params::getParamString('value');
        if ($id <= 0 || !in_array($value, array('0', '1'), true)) {
            return false;
        }
        $action = ($value === '1' ? '' : 'un') . ($this->action === 'status_spam' ? 'spam' : 'premium');
        $this->moderate($action, $id, _m('Changes have been applied'), _m('That change could not be applied.'));
        $this->redirectTo(Params::getServerParam('HTTP_REFERER', false, false));

        return null;
    }

    /**
     * Clear one listing's reports and its report log.
     *
     * @return false|null false when there was nothing usable to act on
     */
    private function clearReports(): ?bool
    {
        // Row-level twin of the 'clear_reports_all' bulk action: resets the raw
        // t_item_stats counters AND forgets the deduplicated report log, so
        // reports already on file cannot immediately re-trigger the
        // report-threshold auto-block.
        osc_csrf_check();
        $id = Params::getParamInt('id');

        if ($id <= 0) {
            return false;
        }

        ListingCounters::clearAllReports($id);

        osc_add_flash_ok_message(_m('Reports have been cleared for this listing'), 'admin');
        $this->redirectTo(Params::getServerParam('HTTP_REFERER', false, false));

        return null;
    }

    /**
     * Clear one kind of report on a listing.
     *
     * @return false|null false when there was nothing usable to act on
     */
    private function clearStat(): ?bool
    {
        osc_csrf_check();
        $id   = Params::getParam('id');
        $stat = Params::getParam('stat');

        if (!$id) {
            return false;
        }

        if (!$stat) {
            return false;
        }

        $id = (int)$id;

        $success = is_string($stat) && ListingCounters::clearReport($id, $stat) > 0;

        if ($success) {
            osc_add_flash_ok_message(_m('The listing has been unmarked as') . " $stat", 'admin');
        } else {
            osc_add_flash_error_message(_m("The listing hasn't been unmarked as") . " $stat", 'admin');
        }

        $this->redirectTo(Params::getServerParam('HTTP_REFERER', false, false));

        return null;
    }

    /**
     * The listing editor.
     */
    private function itemEdit(): void
    {
        $id = Params::getParam('id');

        $item = Item::getInstance()->findByPrimaryKey((int) $id);
        if (count($item) <= 0) {
            $this->redirectTo(osc_admin_base_url(true) . '?page=items');
        }

        $this->exportItemState($item);

        $form     = count(Session::getInstance()->_getForm());
        $keepForm = count(Session::getInstance()->_getKeepForm());

        if ($form == 0 || $form == $keepForm) {
            Session::getInstance()->_dropKeepForm();
        }

        // save referer if belongs to manage items
        // redirect only if ManageItems or ReportedListngs
        if (Params::existServerParam('HTTP_REFERER')) {
            $referer = Params::getServerParam('HTTP_REFERER', false, false);
            if (preg_match('/page=items/', $referer)) {
                if (preg_match("/action=([\p{L}|_|-]+)/u", $referer, $matches)) {
                    if ($matches[1] === 'items_reported') {
                        Session::getInstance()->_set('osc_admin_referer', $referer);
                    }
                } else {
                    // no actions - Manage Listings
                    Session::getInstance()->_set('osc_admin_referer', $referer);
                }
            }
        }

        $this->_exportVariableToView('item', $item);
        $this->_exportVariableToView('new_item', false);

        osc_run_hook('before_item_edit', $item);
        $this->doView('items/frm.php');
    }

    /**
     * Say that the edit was saved. With after_save=approve, a listing that waits for approval is approved as well.
     */
    private function savedMessage(int $id, bool $mayApprove): void
    {
        // Read after the change: a listing whose owner or category is off is approved and stays off.
        $done = static fn () => self::liveMessage(
            osc_mode_text(_m('Changes saved and listing approved'), _m('Changes saved and product approved')),
            match (ListingOffReasons::of(ListingStore::find($id, array('*')) ?? array('pk_i_id' => $id))[0] ?? '') {
                ListingOffReasons::ACCOUNT  => _m('Changes saved and listing approved. It stays off: the owner\'s account is not active.'),
                ListingOffReasons::CATEGORY => _m('Changes saved and listing approved. It stays off: its category is switched off.'),
                default                     => '',
            }
        );
        if ($mayApprove && Params::getParamString('after_save') === 'approve' && ListingApproval::waits($id)
            && $this->moderate('enable', $id, $done, _m('That change could not be applied.'))
        ) {
            return;
        }
        osc_add_flash_ok_message(_m('Changes saved'), 'admin');
    }

    /**
     * Save the listing editor.
     */
    private function itemEditPost(): void
    {
        osc_csrf_check();
        // The editor shows a language that is off when it holds this listing's text, so an edit to it is kept.
        $stored   = $this->itemManager->findByPrimaryKey(Params::getParamInt('id'));
        $offCodes = array_keys(\mindstellar\admin\ui\Field::offLocales((array)($stored['locale'] ?? array()), \mindstellar\admin\ui\Field::LISTING_TEXT));
        $formData = ListingInput::read(true, false, null, $offCodes);
        $meta     = Params::getParam('meta');
        ListingInput::keep($formData, $meta);

        $saved = $this->saveListing($formData, false);

        // A save that changed nothing affected no rows and is still a save.
        if ($saved instanceof SavedListing && $saved->rows() !== false) {
            // A wrong secret leaves the listing's own row alone and is not refused, so it must not approve.
            $this->savedMessage(Params::getParamInt('id'), hash_equals((string) ($stored['s_secret'] ?? ''), Params::getParamString('secret')));
            $url = osc_admin_base_url(true) . '?page=items';
            // if Referer is saved that means referer is ManageListings or ReportListings
            if (Session::getInstance()->_get('osc_admin_referer') != '') {
                $url = Session::getInstance()->_get('osc_admin_referer');
            }
            Session::getInstance()->_clearVariables();
            ListingInput::dropKept($meta);

            $this->redirectTo($url);
        } else {
            // Drawn again with what was typed still in it, rather than thrown away
            // with a redirect. ListingInput::read() has already put the submission in the
            // session form, which is where the view reads the content fields from.
            $this->drawItemForm(false, $this->refusal($saved, $formData));

            return;
        }
    }

    /**
     * Delete one of a listing's photos.
     */
    private function deleteResource(): void
    {
        osc_csrf_check();
        $deleted = (new PhotoService())->delete(
            Params::getParamInt('id'),
            Params::getParamInt('fkid'),
            Actor::fromSession(true),
            Params::getParamString('name')
        );
        if (!$deleted) {
            osc_add_flash_error_message(_m('That photo could not be removed.'), 'admin');
        } else {
            osc_add_flash_ok_message(_m('Photo deleted'), 'admin');
        }
        $this->redirectTo(osc_admin_base_url(true) . '?page=items');
    }

    /**
     * The form for a new listing.
     */
    private function newItem(): void
    {
        $form     = count(Session::getInstance()->_getForm());
        $keepForm = count(Session::getInstance()->_getKeepForm());
        if ($form == 0 || $form == $keepForm) {
            Session::getInstance()->_dropKeepForm();
        }

        $this->_exportVariableToView('itemProduct', ListingInput::productForm(0));
        $this->_exportVariableToView('new_item', true);
        osc_run_hook('post_item');
        $this->doView('items/frm.php');
    }

    /**
     * Save a new listing.
     */
    private function newItemPost(): void
    {
        osc_csrf_check();
        $formData = ListingInput::read(true, true);
        $meta     = Params::getParam('meta');
        ListingInput::keep($formData, $meta);

        $saved = $this->saveListing($formData, true);

        if ($saved instanceof SavedListing) {
            $url = osc_admin_base_url(true) . '?page=items';
            // if Referer is saved that means referer is ManageListings or ReportListings
            if (Session::getInstance()->_get('osc_admin_referer') != '') {
                $url = Session::getInstance()->_get('osc_admin_referer');
                Session::getInstance()->_drop('osc_admin_referer');
            }
            Session::getInstance()->_clearVariables();
            ListingInput::dropKept($meta);
            osc_add_flash_ok_message(osc_is_shop_mode() ? _m('A new product has been added') : _m('A new listing has been added'), 'admin');

            $this->redirectTo($url);
        } else {
            $this->drawItemForm(true, $this->refusal($saved, $formData));

            return;
        }
    }

    /**
     * The listing settings page.
     */
    private function settings(): void
    {
        $this->drawSettings();
    }

    /**
     * Save the listing settings.
     */
    private function settingsPost(): void
    {
        osc_csrf_check();
        $result = CoreSettings::attempt(ItemSettingsScreen::register());
        if ($result['errors'] !== array()) {
            $this->drawSettings($result['values']);
            return;
        }
        osc_add_flash_ok_message(_m("Listings' settings have been updated"), 'admin');
        $this->redirectTo(osc_admin_base_url(true) . '?page=items&action=settings');
    }

    /**
     * The reported listings.
     */
    private function reported(): void
    {
        // set default iDisplayLength
        ListPaging::rememberedLength();
        $this->_exportVariableToView('iDisplayLength', Params::getParam('iDisplayLength'));

        // Table header order by related
        if (Params::getParam('sort') == '') {
            Params::setParam('sort', 'date');
        }
        if (Params::getParam('direction') == '') {
            Params::setParam('direction', 'desc');
        }

        $page = ListPaging::page();

        $params = Params::getParamsAsArray();

        $itemsDataTable = new ItemsDataTable();
        $aData = $itemsDataTable->tableReported($params);

        $pastEnd = ListPaging::pastEnd($aData, (int) $page);
        if ($pastEnd !== null) {
            $this->redirectTo($pastEnd);
        }

        $this->_exportVariableToView('aData', $aData);
        $this->_exportVariableToView('aRawRows', $itemsDataTable->rawRows());

        //calling the view...
        $this->doView('items/reported.php');
    }

    /**
     * The listings table.
     */
    private function listings(): void
    {
        // set default iDisplayLength
        ListPaging::rememberedLength();
        $this->_exportVariableToView('iDisplayLength', Params::getParam('iDisplayLength'));

        // Table header order by related
        if (Params::getParam('sort') == '') {
            Params::setParam('sort', 'date');
        }
        if (Params::getParam('direction') == '') {
            Params::setParam('direction', 'desc');
        }

        $page = ListPaging::page();

        $params = Params::getParamsAsArray();

        $itemsDataTable = new ItemsDataTable();
        $aData          = $itemsDataTable->table($params);

        $pastEnd = ListPaging::pastEnd($aData, (int) $page);
        if ($pastEnd !== null) {
            $this->redirectTo($pastEnd);
        }

        $this->_exportVariableToView('aData', $aData);
        $this->_exportVariableToView('countries', Country::getInstance()->listAll());
        $this->_exportVariableToView('withFilters', $itemsDataTable->withFilters());
        $this->_exportVariableToView('filterChips', ItemsDataTable::filterChips($params));
        $statusUrls = array('' => ItemsDataTable::statusUrl($params, ''));
        foreach (ListingQuery::ADMIN_TABS as $tab) {
            $statusUrls[$tab] = ItemsDataTable::statusUrl($params, $tab);
        }
        $this->_exportVariableToView('statusUrls', $statusUrls);
        $this->_exportVariableToView('statusCounts', $itemsDataTable->tabCounts());
        $this->_exportVariableToView('aRawRows', $itemsDataTable->rawRows());

        $bulk_options = BulkAction::options(
            array(
                'delete_all' => __('Delete'),
                'activate_all' => __('Activate'),
                'deactivate_all' => __('Deactivate'),
                'disable_all' => __('Block'),
                'enable_all' => __('Unblock'),
                'premium_all' => __('Mark as premium'),
                'depremium_all' => __('Unmark as premium'),
                'spam_all' => __('Mark as spam'),
                'despam_all' => __('Unmark as spam')
            ),
            __('Are you sure you want to %s the selected listings?')
        );
        $bulk_options = osc_apply_filter('item_bulk_filter', $bulk_options);
        $this->_exportVariableToView('bulk_options', $bulk_options);

        //calling the view...
        $this->doView('items/index.php');
    }

    /**
     * The moderation links the listing editor draws above the form: activate or
     * deactivate, block or unblock, premium and spam. Each is its own CSRF-signed GET, as
     * it has always been; this is only where they are built.
     *
     * @param array<string,mixed> $item
     * @param string[]            $reasons ListingOffReasons::of() for the listing
     *
     * @return array<int,string>
     */
    private function itemStateActions(array $item, array $reasons)
    {
        $actions    = array();
        $csrf_token = osc_csrf_token_url();
        $held       = ListingStatus::isHeld($item);
        if ($held) {
            $actions[] = '<a class="btn btn-outline-secondary" href="' . osc_admin_base_url(true)
                . '?page=items&amp;action=publish_free&amp;id=' . $item['pk_i_id'] . '&amp;' . $csrf_token
                . '">' . __('Publish without payment') . '</a>';
        } elseif (in_array(ListingOffReasons::UNPAID, $reasons, true)) {
            $actions = array();
        } elseif ($item['b_active']) {
            $actions[] = '<a class="btn btn-outline-danger" href="' . osc_admin_base_url(true)
                . '?page=items&amp;action=status&amp;id=' . $item['pk_i_id'] . '&amp;' . $csrf_token
                . '&amp;value=INACTIVE">' . __('Deactivate') . '</a>';
        } else {
            $actions[] = '<a class="btn btn-outline-secondary" href="' . osc_admin_base_url(true)
                . '?page=items&amp;action=status&amp;id=' . $item['pk_i_id'] . '&amp;' . $csrf_token
                . '&amp;value=ACTIVE">' . __('Activate') . '</a>';
        }
        // One a plugin refused gets both: an admin may also make that a block.
        $refused = in_array(ListingOffReasons::REFUSED, $reasons, true);
        if (!$held && !$item['b_enabled'] && !ListingOffReasons::onlyParents($reasons)) {
            $actions[] = '<a class="btn btn-outline-secondary" href="' . osc_admin_base_url(true)
                . '?page=items&amp;action=status&amp;id=' . $item['pk_i_id'] . '&amp;' . $csrf_token
                . '&amp;value=ENABLE">' . __('Unblock') . '</a>';
        }
        if ($held || $item['b_enabled'] || $refused || ListingOffReasons::onlyParents($reasons)) {
            $actions[] = '<a class="btn btn-outline-danger" href="' . osc_admin_base_url(true)
                . '?page=items&amp;action=status&amp;id=' . $item['pk_i_id'] . '&amp;' . $csrf_token
                . '&amp;value=DISABLE">' . __('Block') . '</a>';
        }
        if ($item['b_premium']) {
            $actions[] = '<a class="btn btn-outline-secondary" href="' . osc_admin_base_url(true)
                . '?page=items&amp;action=status_premium&amp;id=' . $item['pk_i_id'] . '&amp;' . $csrf_token
                . '&amp;value=0">' . __('Unmark as premium') . '</a>';
        } else {
            $actions[] = '<a class="btn btn-outline-secondary" href="' . osc_admin_base_url(true)
                . '?page=items&amp;action=status_premium&amp;id=' . $item['pk_i_id'] . '&amp;' . $csrf_token
                . '&amp;value=1">' . __('Mark as premium') . '</a>';
        }
        if ($item['b_spam']) {
            $actions[] = '<a class="btn btn-outline-secondary" href="' . osc_admin_base_url(true)
                . '?page=items&amp;action=status_spam&amp;id=' . $item['pk_i_id'] . '&amp;' . $csrf_token
                . '&amp;value=0">' . __('Unmark as spam') . '</a>';
        } else {
            $actions[] = '<a class="btn btn-outline-danger" href="' . osc_admin_base_url(true)
                . '?page=items&amp;action=status_spam&amp;id=' . $item['pk_i_id'] . '&amp;' . $csrf_token
                . '&amp;value=1">' . __('Mark as spam') . '</a>';
        }

        return $actions;
    }

    /**
     * Hand the listing editor everything it draws about the record's state: the badges, the
     * facts, the moves that change it, and the account it belongs to. The view lays them
     * out; what they are is decided here.
     *
     * The legacy `actions` list of ready-made links is exported alongside, because an admin
     * theme older than the rail still renders it.
     *
     * @param array<string,mixed> $item
     *
     * @return void
     */
    private function exportItemState(array $item)
    {
        $reasons = ListingOffReasons::of($item);
        $this->_exportVariableToView('actions', $this->itemStateActions($item, $reasons));
        $pills = $this->itemStatePills($item, $reasons);
        $waiting = ListingOffReasons::awaitsApproval($reasons);
        if ($waiting && $pills[0][0] === 'blocked') {
            $pills[0] = ['waiting', __('Waiting for approval')];
        }
        $this->_exportVariableToView('itemStatus', $pills);
        $this->_exportVariableToView('itemProduct', ListingInput::productForm((int) ($item['pk_i_id'] ?? 0), (string) ($item['fk_c_currency_code'] ?? '') ?: null));
        $this->_exportVariableToView('itemActions', $this->itemStateMoves($item, $waiting, $reasons));

        $expired = ListingStatus::isExpired($item);
        $this->_exportVariableToView('itemFacts', array(
            // A held listing was never published, whatever dt_pub_date says.
            'published' => ListingStatus::isHeld($item) ? __('Waiting for payment')
                : (empty($item['dt_pub_date']) ? '' : osc_format_date($item['dt_pub_date'])),
            // A listing that never expires carries the year-9999 sentinel, which is a date
            // nobody means to read.
            'expires'   => empty($item['dt_expiration']) || strpos((string)$item['dt_expiration'], '9999') === 0
                ? __('Never')
                : osc_format_date($item['dt_expiration']) . ($expired ? ' (' . __('expired') . ')' : ''),
            'views'     => $item['i_num_views'] ?? null,
        ));

        // The seller is whichever account matches the contact e-mail -- the rule the save
        // applies -- so the editor says so instead of leaving it to be guessed.
        $user = User::getInstance()->findByEmail($item['s_contact_email'] ?? '');
        $this->_exportVariableToView('itemUser', is_array($user) && isset($user['pk_i_id'])
            ? array(
                'id'    => $user['pk_i_id'],
                'name'  => $user['s_name'],
                'email' => $user['s_email'],
                'url'   => osc_admin_base_url(true) . '?page=users&action=edit&id=' . $user['pk_i_id'],
            )
            : null);
    }

    /**
     * The badges the status panel opens with: the state the listing is in, and whatever
     * else is true of it.
     *
     * @param array<string,mixed> $item
     * @param string[]            $reasons ListingOffReasons::of() for the listing
     *
     * @return array<int,array<int,string>>
     */
    private function itemStatePills(array $item, array $reasons)
    {
        if (ListingStatus::isHeld($item)) {
            $pills = array(array('unpaid', __('Waiting for payment')));
        } elseif (!empty($item['b_spam'])) {
            $pills = array(array('spam', __('Spam')));
        } elseif (empty($item['b_enabled'])) {
            $pills = array(array('blocked', ListingOffReasons::label(ListingOffReasons::shown($reasons))));
        } elseif (empty($item['b_active'])) {
            $pills = array(array('inactive', __('Inactive')));
        } else {
            $pills = array(array('active', __('Active')));
        }

        if (!empty($item['b_premium'])) {
            $pills[] = array('premium', __('Premium'));
        }
        if (ListingStatus::isExpired($item)) {
            $pills[] = array('expired', __('Expired'));
        }

        return $pills;
    }

    /**
     * The state changes the editor offers, as action specs: the routine ones, and the two
     * that hide a listing, which ask first.
     *
     * @param array<string,mixed> $item
     * @param string[]            $reasons ListingOffReasons::of() for the listing
     *
     * @return array{routine: array<int,array<string,mixed>>, danger: array<int,array<string,mixed>>}
     */
    private function itemStateMoves(array $item, bool $waiting, array $reasons)
    {
        // Plain ampersands: an action spec's url is escaped where it is drawn.
        $url = static function ($action, $value) use ($item) {
            return osc_admin_base_url(true) . '?page=items&action=' . $action
                . '&id=' . $item['pk_i_id'] . '&' . osc_csrf_token_url()
                . '&value=' . $value;
        };

        $block = array(
            'label' => osc_mode_text(__('Block listing'), __('Block product')),
            'url'   => $url('status', 'DISABLE'),
            'attrs' => array(
                'data-osc-confirm'        => osc_mode_text(
                    __('The listing is hidden from the site until it is unblocked. The seller still sees it as Blocked and can delete it, but not edit it.'),
                    __('The product is hidden from the shop until it is unblocked.')
                ),
                'data-osc-confirm-title'  => osc_mode_text(__('Block this listing?'), __('Block this product?')),
                'data-osc-confirm-label'  => osc_mode_text(__('Block listing'), __('Block product')),
                'data-osc-confirm-cancel' => __('Cancel'),
            ),
        );

        if (ListingStatus::isHeld($item)) {
            return array(
                'routine' => array(array('label' => __('Publish without payment'), 'url' => $url('publish_free', ''))),
                'danger'  => array($block, empty($item['b_spam'])
                    ? array('label' => __('Mark as spam'), 'url' => $url('status_spam', '1'))
                    : array('label' => __('Unmark as spam'), 'url' => $url('status_spam', '0'))),
            );
        }

        $routine = array(
            !empty($item['b_active'])
                ? array('label' => __('Deactivate'), 'url' => $url('status', 'INACTIVE'))
                : array('label' => __('Activate'), 'url' => $url('status', 'ACTIVE')),
            !empty($item['b_premium'])
                ? array('label' => __('Remove premium'), 'url' => $url('status_premium', '0'))
                : array('label' => __('Mark as premium'), 'url' => $url('status_premium', '1')),
        );
        if (in_array(ListingOffReasons::UNPAID, $reasons, true)) {
            array_shift($routine);
        }

        // Only the two that take a listing off the site ask: activating and premium are one
        // click to undo, and a confirm nobody needs is a confirm nobody reads.
        $danger = array(
            !empty($item['b_enabled']) || ListingOffReasons::onlyParents($reasons)
                ? $block
                : ($waiting
                    ? array('label' => __('Approve'), 'url' => $url('status', 'ENABLE'), 'attrs' => array('data-awaits-approval' => '1'))
                    : array('label' => osc_mode_text(__('Unblock listing'), __('Unblock product')), 'url' => $url('status', 'ENABLE'))),
            empty($item['b_spam'])
                ? array(
                    'label' => __('Mark as spam'),
                    'url'   => $url('status_spam', '1'),
                    'attrs' => array(
                        'data-osc-confirm'        => __('The listing is hidden from the site and counted'
                            . ' against the seller.'),
                        'data-osc-confirm-title'  => __('Mark this listing as spam?'),
                        'data-osc-confirm-label'  => __('Mark as spam'),
                        'data-osc-confirm-cancel' => __('Cancel'),
                    ),
                )
                : array('label' => __('Unmark as spam'), 'url' => $url('status_spam', '0')),
        );

        // One a plugin refused gets both: an admin may also make that a block.
        if (in_array(ListingOffReasons::REFUSED, $reasons, true)) {
            array_splice($danger, 1, 0, array($block));
        }

        return array('routine' => $routine, 'danger' => $danger);
    }

    /**
     * Draw the listing settings form.
     *
     * @param array|null $values values a rejected save is handing back
     */
    private function drawSettings(?array $values = null): void
    {
        $this->_exportVariableToView('item_form', ItemSettingsScreen::formVars($values));
        $this->doView('items/settings.php');
    }

    /**
     * Draw the listing form again over a rejected save, with what was typed still in it
     * rather than thrown away with a redirect.
     *
     * @param bool                    $isNew  The add form, not the edit form
     * @param array<array-key,mixed>  $errors field name => message, or a plain list
     *
     * @return void
     */
    private function drawItemForm($isNew, array $errors)
    {
        $this->_exportVariableToView('editorErrors', $errors);

        if ($isNew) {
            $this->_exportVariableToView('itemProduct', ListingInput::productForm(0));
            $this->_exportVariableToView('new_item', true);
            osc_run_hook('post_item');
            $this->doView('items/frm.php');

            return;
        }

        $item = Item::getInstance()->findByPrimaryKey(Params::getParamInt('id'));
        $this->exportItemState($item);
        $this->_exportVariableToView('item', $item);
        $this->_exportVariableToView('new_item', false);
        osc_run_hook('before_item_edit', $item);
        $this->doView('items/frm.php');
    }

    /**
     * Save the listing form as the admin: what was saved, or why it was refused.
     *
     * @param array<string,mixed> $data
     */
    private function saveListing(array $data, bool $isAdd): SavedListing|RefusedException
    {
        try {
            return (new ListingService())->save(ListingInput::withMeta($data), Actor::fromSession(true), $isAdd);
        } catch (RefusedException $e) {
            return $e;
        }
    }

    /**
     * The summary lines for a refused save; with none to show, flash the refusal instead.
     *
     * @param SavedListing|RefusedException $result what saveListing() gave
     * @param array<string,mixed>           $data   The submission
     *
     * @return array<array-key,mixed>
     */
    private function refusal(SavedListing|RefusedException $result, array $data): array
    {
        $errors = $result instanceof InvalidException ? $this->itemErrors($result->errors(), $data) : array();
        if ($errors === array()) {
            $message = $result instanceof RefusedException ? $result->getMessage() : '';
            osc_add_flash_error_message($message !== '' ? $message : _m('The listing could not be saved.'), 'admin');
        }

        return $errors;
    }

    /**
     * A refused save's errors as the form shows them: one summary line per error, with the
     * field it names beside it in editorErrorFields. With no title in any language, the
     * empty titles are named per locale under 'title' instead, as the tab strip points them out.
     *
     * @param array<int,array{pointer:string,code:string,message:string}> $refused
     * @param array<string,mixed>                                          $data The submission, as ListingInput::read() left it
     *
     * @return array<array-key,mixed>
     */
    private function itemErrors(array $refused, array $data): array
    {
        $titles  = array();
        $locales = osc_get_locales();
        // One language: the validator's own line already says it plainly.
        foreach (count($locales) > 1 ? $locales : array() as $locale) {
            $code = $locale['pk_c_code'];
            if (trim(\mindstellar\utility\Sanitize::stripTags((string)($data['title'][$code] ?? ''))) !== '') {
                $titles = array();
                break;
            }
            $titles[$code] = sprintf(_m('%s: this listing needs a title'), $locale['s_name']);
        }
        if ($titles !== array()) {
            $titles['summary'] = _m('Add a title in at least one language.');
        }

        $errors = array();
        $fields = array();
        foreach ($refused as $entry) {
            $message = trim($entry['message']);
            // The per-locale title lines say the same in the form's own words.
            $missingTitle = $titles !== array() && str_starts_with($entry['pointer'], '/title') && in_array($entry['code'], array('required', 'too_short'), true);
            if ($message !== '' && !$missingTitle) {
                $errors[] = $message;
                $fields[] = $entry['pointer'];
            }
        }
        $this->_exportVariableToView('editorErrorFields', $fields);

        if ($titles !== array()) {
            $errors['title'] = $titles;
        }

        return $errors;
    }

    //hopefully generic...

    /**
     * Run one moderation action on a listing and flash the outcome. A listing already in the
     * asked state counts as done.
     */
    private function moderate(string $action, int $id, string|\Closure $done, string $conflict): bool
    {
        try {
            ListingModeration::make()->apply($action, $id, (int) osc_logged_admin_id(), '');
            if (is_string($done)) {
                osc_add_flash_ok_message($done, 'admin');
            } else {
                $done();
            }

            return true;
        } catch (ConflictException $e) {
            osc_add_flash_error_message($e->getMessage() !== '' ? osc_esc_html($e->getMessage()) : $conflict, 'admin');
        } catch (RefusedException | RuntimeException $e) {
            osc_add_flash_error_message(_m('That change could not be applied.'), 'admin');
        }

        return false;
    }

    /**
     * Clear one moderation counter on the selected listings.
     *
     * Six bulk actions differ only in which counter they reset and what they say afterwards.
     * A listing that no longer exists is not counted: `clearReport()` reports nothing, so the
     * row has to be looked up for the number to mean what it says.
     *
     * @param string $stat
     * @param string $one  singular message, taking the count
     * @param string $many plural message, taking the count
     *
     * @return void
     */
    private function bulkClearStat($stat, $one, $many)
    {
        $manager = $this->itemManager;

        BulkAction::apply(
            static function ($id) use ($manager, $stat) {
                if (!$manager->findByPrimaryKey($id)) {
                    return false;
                }
                ListingCounters::clearReport((int) $id, $stat);

                return true;
            },
            $one,
            $many
        );
    }
}

/* file end: ./oc-admin/CAdminItems.php */
