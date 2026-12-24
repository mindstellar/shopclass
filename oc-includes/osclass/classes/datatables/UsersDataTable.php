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
 * UsersDataTable class
 *
 * @since      3.1
 * @package    Shopclass
 * @subpackage classes
 * @author     Shopclass
 */
use mindstellar\admin\ListPaging;
use mindstellar\admin\ui\Form;
use mindstellar\container\Container;
use mindstellar\user\role\RolePolicy;
use mindstellar\user\role\UserRoles;

class UsersDataTable extends DataTable
{
    public const NO_ROLE = '-';

    /**
     * Header column id => the t_user column it sorts by.
     *
     * @var array<string,string>
     */
    private $sortable = array(
        'email'       => 's_email',
        'username'    => 's_username',
        'name'        => 's_name',
        'date'        => 'dt_reg_date',
        'items'       => 'i_items',
        'update_date' => 'dt_mod_date',
    );
    public $order_by;
    public $conditions;
    public $withFilters = false;

    /**
     * Registers the row_class() filter so blocked/inactive users get a status class.
     */
    public function __construct()
    {
        parent::__construct();
        osc_add_filter('datatable_user_class', array(&$this, 'row_class'));
    }

    /**
     * Builds the user listing for the admin datatable, after letting plugins amend the
     * search conditions through manage_user_search_conditions.
     *
     * @param array<string,mixed> $params Datatable request params plus the user search filters
     *
     * @return array<string,mixed> The getData() payload
     */
    public function table($params)
    {

        $this->addTableHeader();
        $this->getDBParams($params);

        $dummy = &$this;
        osc_run_hook('manage_user_search_conditions', $dummy);

        $list_users = User::getInstance()->search(
            $this->start,
            $this->limit,
            $this->order_by['column_name'],
            $this->order_by['type'],
            $this->conditions
        );

        $this->processData($list_users['users']);
        $this->totalFiltered = $list_users['total_results'];
        $this->total         = $list_users['rows'];

        return $this->getData();
    }

    public function getData()
    {
        $data = parent::getData();
        $columns = $data['aColumns'];
        if (isset($columns['name'], $columns['email'], $columns['username']) && $this->recordCells && count($this->recordCells) === count($data['aRows'])) {
            unset($columns['email'], $columns['username']);
            if (!array_filter(array_column($data['aRows'], 'update_date'), static fn ($value) => (string) $value !== '')) {
                unset($columns['update_date']);
            }
            $order = array_flip(['status-border', 'bulkactions', 'name']);
            $data['aColumns'] = array_replace(array_intersect_key($order, $columns), $columns);
        } else {
            unset($data['records']);
        }

        return $data;
    }

    /**
     * Registers the user columns and lets plugins extend them via admin_users_table.
     *
     * @return void
     */
    private function addTableHeader()
    {

        $this->addColumn('status-border', '');
        $this->addColumn('bulkactions', $this->bulkHeader());
        $this->addColumn('status', __('Status'));
        $this->addColumn('email', __('Email'));
        $this->addColumn('username', __('Username'));
        $this->addColumn('name', __('Name'));
        $this->addColumn('date', __('Date'));
        $this->addColumn('items', __('Items'));
        $this->addColumn('update_date', __('Update date'));

        $dummy = &$this;
        osc_run_hook('admin_users_table', $dummy);
    }

    /**
     * A contains-search over one or more columns, as a condition User::search() binds.
     *
     * A bare word matches anywhere in the value, which is what somebody typing half an
     * address expects. `*` stays the explicit wildcard it has always been, and a `%` or
     * `_` the admin actually typed is escaped so it matches itself.
     *
     * @param array<int,string> $columns
     * @param string            $term
     *
     * @return array{columns:array<int,string>,op:string,value:string}
     */
    private function like(array $columns, $term)
    {
        $value = \mindstellar\database\QueryBuilder::escapeLike((string)$term);
        $value = strpos($value, '*') === false
            ? '%' . $value . '%'
            : str_replace('*', '%', $value);

        return array('columns' => $columns, 'op' => 'LIKE', 'value' => $value);
    }

    /** Accept older "none" links when no plugin uses that role ID. */
    public static function roleFilter(string $role): string
    {
        return $role === 'none' && !self::roles()->has($role) ? self::NO_ROLE : $role;
    }

    private static function roles(): UserRoles
    {
        return Container::root()->get(UserRoles::class);
    }

    /**
     * Derives page, start, limit, ordering and the search conditions from the request params.
     *
     * @param array<string,mixed> $_get
     *
     * @return void
     */
    private function getDBParams($_get)
    {
        # Display length
        if (!isset($_get['iDisplayStart']) || !is_numeric($_get['iDisplayStart']) || $_get['iDisplayStart'] < 0) {
            $_get['iDisplayStart'] = 0;
        }
        # Paging
        $this->iPage = ListPaging::page();
        # Sorting column and order
        $this->order_by = $this->resolveOrder($_get, $this->sortable, 'pk_i_id');

        $this->conditions = array();
        # condition for userId
        if (isset($_get['userId']) && is_numeric($_get['userId'])) {
            $this->conditions['pk_i_id'] = str_replace('*', '%', $_get['userId']);
            $this->withFilters           = true;
        }
        # condition for s_email
        if (isset($_get['s_email']) && $_get['s_email']) {
            $this->conditions[] = $this->like(array('s_email'), $_get['s_email']);
            $this->withFilters  = true;
        }
        # condition for s_name
        if (isset($_get['s_name']) && $_get['s_name']) {
            $this->conditions[] = $this->like(array('s_name'), $_get['s_name']);
            $this->withFilters  = true;
        } elseif (isset($_get['user']) && $_get['user']) {
            // The one search box on the screen. With a user already pinned by id the
            // name is all that is left to narrow by; otherwise it looks in both.
            $columns = (!isset($_get['userId']) || $_get['userId'] === '')
                ? array('s_email', 's_name')
                : array('s_name');
            $this->conditions[] = $this->like($columns, $_get['user']);
            $this->withFilters  = true;
        }
        # condition for s_username
        if (isset($_get['s_username']) && $_get['s_username'] != '') {
            $this->conditions[] = $this->like(array('s_username'), $_get['s_username']);
            $this->withFilters  = true;
        }
        # condition for countryId
        if (isset($_get['countryId']) && $_get['countryId'] != '') {
            $this->conditions['fk_c_country_code'] = $_get['countryId'];
            $this->withFilters                     = true;
        } elseif (isset($_get['countryName']) && $_get['countryName'] != '') {
            $this->conditions['s_country'] = $_get['countryName'];
            $this->withFilters             = true;
        }
        # condition for regionId
        if (isset($_get['regionId']) && $_get['regionId'] != '') {
            $this->conditions['fk_i_region_id'] = $_get['regionId'];
            $this->withFilters                  = true;
        } elseif (isset($_get['region']) && $_get['region'] != '') {
            $this->conditions['s_region'] = $_get['region'];
            $this->withFilters            = true;
        }
        # condition for cityId
        if (isset($_get['cityId']) && $_get['cityId'] != '') {
            $this->conditions['fk_i_city_id'] = $_get['cityId'];
            $this->withFilters                = true;
        } elseif (isset($_get['city']) && $_get['city'] != '') {
            $this->conditions['s_city'] = $_get['city'];
            $this->withFilters          = true;
        }

        $role = isset($_get['role']) && is_string($_get['role']) ? self::roleFilter($_get['role']) : '';
        if ($role === self::NO_ROLE && self::roles()->any()) {
            $this->conditions['role_none'] = array_keys(self::roles()->all());
            $this->withFilters             = true;
        } elseif ($role !== '' && self::roles()->has($role)) {
            $this->conditions['role'] = $role;
            $this->withFilters        = true;
        }

        # condition enabled
        if (isset($_get['b_enabled']) && $_get['b_enabled'] != '') {
            $this->conditions['b_enabled'] = $_get['b_enabled'];
            $this->withFilters             = true;
        }
        # condition active
        if (isset($_get['b_active']) && $_get['b_active'] != '') {
            $this->conditions['b_active'] = $_get['b_active'];
            $this->withFilters            = true;
        }
        if (in_array($_get['b_company'] ?? null, array('0', '1'), true)) {
            $this->conditions['b_company'] = (int) $_get['b_company'];
            $this->withFilters             = true;
        }

        // set start and limit using iPage param
        $this->limit = ListPaging::length();
        $this->start = ListPaging::start($this->iPage, $this->limit);
    }

    /**
     * Formats each user into table cells and keeps the raw row.
     *
     * @param array<int,array<string,mixed>> $users
     *
     * @return void
     */
    private function processData($users)
    {
        if (!empty($users)) {
            $csrf_token_url = osc_csrf_token_url();
            $held           = array();
            $policy         = Container::root()->get(RolePolicy::class);
            if (self::roles()->any()) {
                $held = $policy->rolesOfMany(array_map('intval', array_column($users, 'pk_i_id')));
            }
            foreach ($users as $aRow) {
                $row          = array();
                $options      = array();
                $options_more = array();
                // first column

                $options[] =
                    '<a href="' . osc_admin_base_url(true) . '?page=users&action=edit&amp;id=' . $aRow['pk_i_id'] . '">'
                    . __('Edit') . '</a>';
                $options[] =
                    '<a onclick="return delete_dialog(\'' . $aRow['pk_i_id'] . '\');" href="' . osc_admin_base_url(true)
                    . '?page=users&action=delete&amp;id[]=' . $aRow['pk_i_id'] . '">' . __('Delete') . '</a>';
                $profileUrl = (string) osc_user_public_profile_url($aRow['pk_i_id']);
                if ($profileUrl !== '') {
                    $options[] = '<a href="' . osc_esc_html($profileUrl) . '" target="_blank">'
                        . __('Public profile') . '</a>';
                }

                $options[] = '<a href="' . osc_admin_base_url(true) . '?page=users&action=user_login&id='
                    . $aRow['pk_i_id'] . '&' . $csrf_token_url . '" target="_blank">' . __('Sign in as user') . '</a>';

                if ($aRow['b_active'] == 1) {
                    $options_more[] = '<a href="' . osc_admin_base_url(true) . '?page=users&action=deactivate&amp;id[]='
                        . $aRow['pk_i_id'] . '&amp;' . $csrf_token_url . '">' . __('Deactivate') . '</a>';
                } else {
                    $options_more[] = '<a href="' . osc_admin_base_url(true) . '?page=users&action=activate&amp;id[]='
                        . $aRow['pk_i_id'] . '&amp;' . $csrf_token_url . '">' . __('Activate') . '</a>';
                }
                if ($aRow['b_enabled'] == 1) {
                    $options_more[] = '<a href="' . osc_admin_base_url(true) . '?page=users&action=disable&amp;id[]='
                        . $aRow['pk_i_id'] . '&amp;' . $csrf_token_url . '">' . __('Block') . '</a>';
                } else {
                    $options_more[] = '<a href="' . osc_admin_base_url(true) . '?page=users&action=enable&amp;id[]='
                        . $aRow['pk_i_id'] . '&amp;' . $csrf_token_url . '">' . __('Unblock') . '</a>';
                }
                $options_more[] = '<a href="' . osc_admin_base_url(true) . '?page=users&action=sign_out_all&amp;id[]='
                    . $aRow['pk_i_id'] . '&amp;' . $csrf_token_url . '">' . __('Sign out of all devices') . '</a>';
                if (osc_user_validation_enabled() && ($aRow['b_active'] == 0)) {
                    $options_more[] =
                        '<a href="' . osc_admin_base_url(true) . '?page=users&action=resend_activation&amp;id[]='
                        . $aRow['pk_i_id'] . '&amp;' . $csrf_token_url . '">' . __('Re-send activation email') . '</a>';
                }

                $options_more = osc_apply_filter('more_actions_manage_users', $options_more, $aRow);
                // more actions
                $moreOptions =
                    '<li class="show-more">' . PHP_EOL
                    . '<a href="#" class="show-more-trigger" aria-label="' . osc_esc_html(__('More actions'))
                    . '" title="' . osc_esc_html(__('More actions')) . '">'
                    . '<span class="show-more-icon" aria-hidden="true"></span></a>' . PHP_EOL . '<ul>' . PHP_EOL;
                foreach ($options_more as $actual) {
                    $moreOptions .= '<li>' . $actual . '</li>' . PHP_EOL;
                }
                $moreOptions .= '</ul>' . PHP_EOL . '</li>' . PHP_EOL;

                $edit = $options[0];
                $options = osc_apply_filter('actions_manage_users', $options, $aRow);
                // create list of actions
                $auxOptions = '<ul>' . PHP_EOL;
                foreach ($options as $actual) {
                    $auxOptions .= '<li>' . $actual . '</li>' . PHP_EOL;
                }
                $auxOptions .= $moreOptions;
                $auxOptions .= '</ul>' . PHP_EOL;

                $actions = '<div class="actions">' . $auxOptions . '</div>' . PHP_EOL;

                $status               = $this->get_row_status($aRow);
                $row['status-border'] = '';
                $row['bulkactions']   = $this->bulkCheckbox($aRow['pk_i_id'], $aRow['s_email']);
                $row['status']        = $status['text'];
                $itemsUrl = osc_admin_base_url(true) . '?page=items&userId=' . $aRow['pk_i_id'] . '&user=' . rawurlencode($aRow['s_name']);
                $badges = Form::roleBadges(array_values($policy->labelsFor($held[(int) $aRow['pk_i_id']] ?? array())));
                $email = osc_esc_html($aRow['s_email']);
                $row['email']         = '<a href="' . $itemsUrl . '">' . $email . '</a>' . $badges . $actions;
                $row['username']      = osc_esc_html($aRow['s_username']);
                $row['name']          = osc_esc_html($aRow['s_name']);
                $row['date']          = osc_admin_date($aRow['dt_reg_date'], AdminThemes::getInstance()->supports('record-rows'));
                $row['items']         = $aRow['i_items'];
                $row['update_date']   = osc_admin_date($aRow['dt_mod_date']);

                $stockEmail = $row['email'];
                $row = osc_apply_filter('users_processing_row', $row, $aRow);
                if (AdminThemes::getInstance()->supports('record-rows') && ($row['email'] ?? null) === $stockEmail
                    && !str_contains(($row['name'] ?? '') . ($row['username'] ?? ''), '<a ')) {
                    $username = $row['username'] ?? '';
                    $name = $row['name'] ?? '';
                    $this->recordCells[count($this->aRows)]['name'] = [
                        'title' => (trim($name) !== '' ? $name : (trim($username) !== '' ? $username : $email)) . $badges,
                        'url' => in_array($edit, $options, true) ? osc_admin_base_url(true) . '?page=users&action=edit&id=' . (int) $aRow['pk_i_id'] : '',
                        'meta' => $email . (trim($username) !== '' ? ' · ' . $username : ''),
                        'after' => $actions,
                    ];
                    if (isset($row['items']) && !str_contains((string) $row['items'], '<a ')) {
                        $row['items'] = '<a class="osc-item-link' . AdminThemes::getInstance()->classFor('link') . '" href="' . osc_esc_html($itemsUrl) . '">' . $row['items'] . '</a>';
                    }
                }

                $this->addRow($row);
                $this->rawRows[] = $aRow;
            }
        }
    }

    /**
     * Get the status of the row. There are three status:
     *     - blocked
     *     - inactive
     *     - active
     *
     * @param array<string,mixed> $user The raw user row
     *
     * @return array{class:string,text:string} Array with the class and text of the status of the listing in this row. Example:
     *     array(
     *         'class' => '',
     *         'text'  => ''
     *     )
     * @since 3.3
     *
     */
    private function get_row_status($user)
    {
        return $this->flagStatus($user);
    }

    /**
     * Whether any search filter was applied, after the manage_user_search_with_filters filter.
     *
     * @return bool
     */
    public function withFilters()
    {
        return osc_apply_filter('manage_user_search_with_filters', $this->withFilters);
    }

    /**
     * datatable_user_class filter: appends the status class for a user row.
     *
     * @param string[]            $class
     * @param array<string,mixed> $rawRow The raw user row
     * @param array<string,mixed> $row    The formatted row
     *
     * @return string[]
     */
    public function row_class($class, $rawRow, $row)
    {
        $status  = $this->get_row_status($rawRow);
        $class[] = $status['class'];

        return $class;
    }
}
