<?php if (!defined('OC_ADMIN')) {
    exit('Direct access is not allowed.');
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

osc_admin_page(array(
    'section' => osc_mode_text(__('Listings'), __('Products')),
    'heading' => __('Currencies'),
    'title'   => __('Currencies'),
    'docs'    => 'use/currencies-and-paid-listings/#currencies',
    'help'    => __("Add new currencies or edit existing currencies so users can publish listings in their country's currency."),
    'actions' => array(
        array(
            'icon'  => 'bi-plus-circle-fill',
            'url'   => osc_admin_base_url(true) . '?page=settings&action=currencies&type=add',
            'title' => __('Add'),
        ),
    ),
));

$aCurrencies = __get('aCurrencies');
$info        = (array) __get('currency_rows');
$moneyForm   = __get('money_form');
$shop        = osc_is_shop_mode();
$usedBy      = $shop ? __('Products') : __('Listings');
$adminUrl    = osc_admin_base_url(true);
$sep         = (string) osc_locale_thousands_sep();

$aData = array();
foreach ($aCurrencies as $currency) {
    $code = (string) $currency['pk_c_code'];
    $meta = (array) ($info[strtoupper($code)] ?? array());
    $url  = osc_esc_html($code);
    $row  = array();

    $row['bulkactions'] = \mindstellar\admin\ui\Form::bulkCell('code[]', $code, $code, !empty($meta['site']) ? array('disabled' => 'disabled') : array());

    $options   = array();
    $options[] = '<a href="' . $adminUrl . '?page=settings&amp;action=currencies&amp;type=edit&amp;code=' . $url . '">' . __('Edit') . '</a>';
    if (empty($meta['site'])) {
        $options[] = '<a onclick="return delete_dialog(\'' . osc_esc_js($code) . '\');" href="' . $adminUrl
            . '?page=settings&amp;action=currencies&amp;type=delete&amp;code=' . $url . '">' . __('Delete') . '</a>';
    }
    $tag = !empty($meta['site']) ? __('Site currency') : (!empty($meta['fees']) ? __('Site fees') : '');
    $title = '<strong>' . $url . '</strong>' . ($tag !== '' ? ' <span class="cur-tag">' . osc_esc_html($tag) . '</span>' : '');
    $name = osc_esc_html((string) $currency['s_name']);
    $actions = '<div class="actions"><ul><li>' . implode('</li><li>', $options) . '</li></ul></div>';
    $row['code'] = AdminThemes::getInstance()->supports('record-rows')
        ? ['record' => ['title' => $title, 'meta' => $name, 'after' => $actions]]
        : $title . '<div class="cur-name">' . $name . '</div>' . $actions;

    $row['symbol']   = osc_esc_html((string) $currency['s_description']);
    $row['decimals'] = (string) ($currency['i_decimals'] ?? \mindstellar\currency\CurrencyCode::decimals($code));

    $count = (int) ($meta['count'] ?? 0);
    $row['offered'] = '';
    if (!$shop) {
        $on  = !empty($meta['offered']);
        $sub = !empty($meta['site']) ? __('The site currency is always on.') : (!$on && $count > 0 ? sprintf(_n('%d listing keeps it.', '%d listings keep it.', $count), $count) : '');
        $row['offered'] = '<div class="form-check form-switch cur-switch"><input class="form-check-input" type="checkbox" role="switch" id="offer-' . $url . '" name="offered" value="1"'
            . ($on ? ' checked' : '') . (!empty($meta['site']) ? ' disabled' : ' form="offer-form-' . $url . '" data-offer-switch') . '>'
            . '<label class="form-check-label" for="offer-' . $url . '">' . ($on ? __('On') : __('Off')) . '</label>'
            . (empty($meta['site']) ? '<noscript><button type="submit" class="btn btn-sm btn-dim" form="offer-form-' . $url . '">' . __('Apply') . '</button></noscript>' : '')
            . '</div>' . ($sub !== '' ? '<span class="cur-sub">' . osc_esc_html($sub) . '</span>' : '');
    }

    $number = number_format($count, 0, '.', $sep);
    $row['used'] = $count > 0 ? '<a href="' . $adminUrl . '?page=items&amp;currency=' . $url . '">' . osc_esc_html($number) . '</a>' : '0';

    $online = (array) ($meta['online'] ?? array());
    $html   = '';
    if ($online !== array()) {
        $html .= '<ul class="cur-pay"><li>' . implode('</li><li>', array_map('osc_esc_html', $online)) . '</li></ul>';
    } elseif (!empty($meta['applies']) && osc_billing_enabled()) {
        $html .= '<span class="cur-none"><i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i>' . osc_esc_html(__('None online')) . '</span>';
    } else {
        $html .= '<span class="cur-sub">' . osc_esc_html(__('None online')) . '</span>';
    }
    foreach ((array) ($meta['refuses'] ?? array()) as $name) {
        $line  = $online !== array()
            ? /* translators: under a currency's payment methods, a method that cannot take it, e.g. "PayPal: no INR". */ __('%1$s: no %2$s')
            : __('%1$s cannot take %2$s.');
        $html .= '<span class="cur-sub">' . osc_esc_html(sprintf($line, $name, strtoupper($code))) . '</span>';
    }
    if ($shop && !empty($meta['site']) && !empty($meta['manual'])) {
        $line  = /* translators: under the site currency's online payment methods, the methods paid by hand, e.g. "Also Bank transfer, Cash on delivery". */ __('Also %s');
        $html .= '<span class="cur-sub">' . osc_esc_html(sprintf($line, implode(', ', (array) $meta['manual']))) . '</span>';
    }
    $row['methods'] = $html;
    $aData[] = $row;
}

osc_current_admin_theme_path('parts/header.php'); ?>
    <?php osc_admin_body_open(array('class' => 'relative')); ?>
        <?php $oldBilling = __get('one_currency_note');
        if (is_string($oldBilling) && $oldBilling !== '') {
            $siteCode = \mindstellar\currency\CurrencyService::siteCode(); ?>
            <div class="money-note is-info" role="status" id="one-currency-note">
                <i class="bi bi-info-circle-fill" aria-hidden="true"></i>
                <div>
                    <p class="money-note-title"><?php echo osc_esc_html(sprintf(__('Payments now use the site currency, %s'), $siteCode)); ?></p>
                    <p><?php echo osc_esc_html(sprintf(__('This shop had a separate billing currency, %s. Shop mode now has one currency.'), $oldBilling)); ?></p>
                    <ul>
                        <li><?php echo osc_esc_html(sprintf(__('Orders were already charged in %s. That does not change.'), $siteCode)); ?></li>
                        <li><?php echo osc_esc_html(sprintf(__('Payment methods with no currency list of their own now take %1$s, not %2$s.'), $siteCode, $oldBilling)); ?></li>
                    </ul>
                    <p><strong><?php _e('No prices change.'); ?></strong> <?php _e('Products, past orders and invoices keep their amounts and currency.'); ?></p>
                    <form class="money-note-actions" method="post" action="<?php echo osc_esc_html($adminUrl); ?>">
                        <input type="hidden" name="page" value="settings">
                        <input type="hidden" name="action" value="currencies">
                        <input type="hidden" name="type" value="note_seen">
                        <?php echo osc_csrf_token_form(); ?>
                        <button type="submit" class="btn btn-sm btn-dim"><?php _e('Got it'); ?></button>
                    </form>
                </div>
            </div>
        <?php } ?>
        <div class="money-form">
            <?php osc_admin_settings_form($moneyForm['id'], array('titles' => true) + $moneyForm); ?>
        </div>
        <section class="osc-section" id="currency-list">
            <h2 class="render-title osc-section-title"><?php _e('All currencies'); ?></h2>
            <div class="osc-section-body">
            <?php osc_current_admin_theme_path('parts/money-notes.php'); ?>
        <?php osc_admin_form_open(array(
            'id'         => 'datatablesForm',
            'page'   => 'settings',
            'action'     => 'currencies',
            'fields'     => array('type' => 'delete'),
            'horizontal' => false,
        )); ?>
            <?php osc_admin_bulk_actions(array('options_html' => static function () { ?>
                <select id="bulk_actions" name="bulk_actions" class="select-box-extra form-select">
                    <option value=""><?php _e('Bulk actions'); ?></option>
                    <option value="delete_all"
                            data-dialog-content="<?php printf(
                                __('Are you sure you want to %s the selected currencies?'),
                                strtolower(__('Delete'))
                            ); ?>"><?php _e('Delete'); ?>
                    </option>
                </select>
            <?php })); ?>
            <?php
            $columns = array(
                'bulkactions' => array(
                    'label_html' => \mindstellar\admin\ui\Form::bulkHeader(),
                    'class'      => 'col-bulkactions',
                    'col_name'   => false,
                ),
                'code'        => __('Currency'),
                'symbol'      => _x('Symbol', 'currency symbol'),
                'decimals'    => array('label' => __('Decimals'), 'numeric' => true),
            );
            if (!$shop) {
                $columns['offered'] = __('Offered to sellers');
            }
            $columns['used']    = array('label' => $usedBy, 'numeric' => true);
            $columns['methods'] = __('Payment methods');
            osc_admin_table($columns, array_map(static function ($row) use ($shop) {
                if ($shop) {
                    unset($row['offered']);
                }

                return array_map(static fn ($html) => is_array($html) ? $html : array('html' => $html), $row);
            }, $aData), array(
                'wrap' => 'actions',
                'class' => 'cur-table',
                'stack' => true,
                'fold' => array('into' => 'code', 'columns' => array('methods' => 1)),
            ));
            ?>
        <?php osc_admin_form_close(null, array('horizontal' => false)); ?>
            <?php if (!$shop) {
                foreach ($aCurrencies as $currency) {
                    $code = (string) $currency['pk_c_code'];
                    if (!empty($info[strtoupper($code)]['site'])) {
                        continue;
                    } ?>
                    <form id="offer-form-<?php echo osc_esc_html($code); ?>" method="post" action="<?php echo osc_esc_html($adminUrl); ?>" hidden>
                        <input type="hidden" name="page" value="settings">
                        <input type="hidden" name="action" value="currencies">
                        <input type="hidden" name="type" value="offer">
                        <input type="hidden" name="code" value="<?php echo osc_esc_html($code); ?>">
                        <?php echo osc_csrf_token_form(); ?>
                    </form>
                <?php }
            } ?>
            <p class="billing-summary"><?php echo osc_esc_html($shop
                ? __('New products take the site currency. A product in another currency keeps it, and its form shows the currency select.')
                : __('Switching a currency off removes it from the post form. Listings that use it keep it.')); ?></p>
            </div>
        </section>
    <?php osc_admin_body_close(); ?>
    <?php osc_admin_confirm_dialog(array(
        'id'         => 'deleteModal',
        'method'     => 'post',
        'fields'     => array('page' => 'settings', 'action' => 'currencies', 'type' => 'delete', 'code' => ''),
        'title'      => __('Delete currency'),
        'text'       => __('Listings priced in this currency keep their stored amount but lose a way to display it consistently.'),
        'confirm'    => __('Delete'),
        'confirm_id' => 'deleteSubmit',
    )); ?>
<?php osc_admin_bulk_confirm_dialog(); ?>
    <script>

        document.querySelectorAll('[data-offer-switch]').forEach(function (box) {
            box.addEventListener('change', function () { box.form.requestSubmit(); });
        });

        function delete_dialog(id) {
            var deleteModal = document.getElementById("deleteModal");
            var input = deleteModal.querySelector("input[name='code']");
            if (input) { input.value = id; }
            deleteModal.showModal();
            return false;
        }
    </script>
<?php osc_current_admin_theme_path('parts/footer.php'); ?>