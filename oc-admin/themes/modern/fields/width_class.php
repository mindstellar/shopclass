<?php

if (!defined('OC_ADMIN')) {
    exit('Direct access is not allowed.');
}
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// The Width and CSS class rows of a field panel. Set $widthSaved ('' is Auto), $widthAuto (its label) and $cssClass first.
osc_admin_form_row_open(__('Width'), array('for' => 'cf_width'));
osc_admin_select(array(
    'row'      => false,
    'id'       => 'cf_width',
    'name'     => 'width',
    'selected' => (string) ($widthSaved ?? ''),
    'options'  => array('' => (string) ($widthAuto ?? ''), 'full' => __('Full'), 'half' => __('Half')),
));
osc_admin_form_row_close();
osc_admin_form_row_open(__('CSS class'), array('for' => 'cf_class'));
osc_admin_text(array(
    'row'       => false,
    'id'        => 'cf_class',
    'name'      => 'class',
    'value'     => (string) ($cssClass ?? ''),
    'maxlength' => 100,
    'attrs'     => array('aria-describedby' => 'cf_class_hint'),
));
echo '<p class="help-inline" id="cf_class_hint">' . osc_esc_html(__('Class names separated by spaces; letters, digits, - and _.')) . '</p>';
osc_admin_form_row_close();
