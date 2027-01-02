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

use mindstellar\fields\FieldTypeRegistry;
use mindstellar\pages\PageQuery;
use mindstellar\utility\DateInput;
use mindstellar\utility\Escape;
use mindstellar\utility\Sanitize;

/**
 * Class FieldForm
 */
class FieldForm extends Form
{
    private static $instance;

    /**
     * @param \mindstellar\utility\Escape|null   $escape   Defaults to a new Escape instance
     * @param \mindstellar\utility\Sanitize|null $sanitize Defaults to a new Sanitize instance
     */
    public function __construct(?Escape $escape = null, ?Sanitize $sanitize = null)
    {
        parent::__construct($escape, $sanitize);
    }

    /**
     * Retained for backward compatibility. Custom-field dates now use a native
     * <input type="date"> so no jQuery-UI datepicker
     * locale bootstrap is needed and this is a no-op.
     *
     * @return void
     * @deprecated since 6.4.3; a no-op, the native date input needs no locale bootstrap
     */
    public static function i18n_datePicker()
    {
    }

    /**
     * Echo the hidden input carrying the custom field id, when the field exists.
     *
     * @param array<string,mixed>|null $field
     *
     * @return void
     */
    public static function primary_input_hidden($field = null)
    {
        if (isset($field['pk_i_id'])) {
            echo self::getInstance()->hidden('id', $field['pk_i_id']);
        }
    }

    /**
     * This returns the instance of FieldForm class or creates a new one
     * for private use.
     *
     * @return \FieldForm
     */
    private static function getInstance()
    {
        if (!self::$instance) {
            return self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * Echo the custom field name input.
     *
     * @param array<string,mixed>|null $field
     *
     * @return void
     */
    public static function name_input_text($field = null)
    {
        $name                       = 's_name';
        $value                      = $field['s_name'] ?? '';
        $attributes['id']           = $name;
        $attributes['autocomplete'] = 'off';
        echo self::getInstance()->text($name, $value, $attributes);
    }

    /**
     * Echo the comma-separated options input for choice-type fields.
     *
     * @param array<string,mixed>|null $field
     *
     * @return void
     */
    public static function options_input_text($field = null)
    {
        $name             = 's_options';
        $value            = (isset($field['s_options'])) ? html_entity_decode($field['s_options']) : '';
        $attributes['id'] = $name;
        echo self::getInstance()->text($name, $value, $attributes);
    }

    /**
     * Echo the "required" checkbox for a custom field.
     *
     * @param array<string,mixed>|null $field
     *
     * @return void
     */
    public static function required_checkbox($field = null)
    {
        $name             = 'field_required';
        $attributes['id'] = $name;
        if (($field !== null && isset($field['b_required']) && $field['b_required'])) {
            $attributes['checked'] = true;
        }
        echo self::getInstance()->checkbox($name, 1, $attributes);
    }

    /**
     * Echo the "searchable" checkbox for a custom field.
     *
     * @param array<string,mixed>|null $field
     *
     * @return void
     */
    public static function searchable_checkbox($field = null)
    {
        $name             = 'field_searchable';
        $attributes['id'] = $name;
        if ($field !== null && isset($field['b_searchable']) && $field['b_searchable']) {
            $attributes['checked'] = true;
        }
        echo self::getInstance()->checkbox($name, 1, $attributes);
    }

    /**
     * Echo the "open in a new tab" checkbox, read from the field's s_meta JSON.
     *
     * @param array<string,mixed>|null $field
     *
     * @return void
     */
    public static function newtab_checkbox($field = null)
    {
        self::metaCheckbox('b_new_tab', $field);
    }

    /**
     * Echo the "hide from visitors" checkbox, read from the field's s_meta JSON.
     *
     * @param array<string,mixed>|null $field
     *
     * @return void
     */
    public static function hidden_checkbox($field = null)
    {
        self::metaCheckbox(\mindstellar\fields\FieldQuery::HIDDEN, $field);
    }

    /**
     * A checkbox named after an s_meta key, ticked when the field's s_meta sets it.
     *
     * @param array<string,mixed>|null $field
     */
    private static function metaCheckbox(string $name, $field): void
    {
        $attributes = array('id' => $name);
        $meta       = !empty($field['s_meta']) ? json_decode((string) $field['s_meta'], true) : null;
        if (!empty($meta[$name])) {
            $attributes['checked'] = true;
        }

        try {
            echo self::getInstance()->checkbox($name, 1, $attributes);
        } catch (Exception $e) {
            trigger_error($e->getMessage());
        }
    }

    /**
     * Echo the field-type select, built from the field-type registry.
     *
     * @param array<string,mixed>|null $field
     *
     * @return void
     */
    public static function type_select($field = null)
    {
        $name                         = 'field_type';
        $attributes['id']             = $name;
        $options['selectPlaceholder'] = false;

        // Build the option map from the field-type registry so plugins that register
        // their own types appear here. Falls back to the historical primitives if the
        // registry is somehow empty.
        $registered = osc_field_types();
        $selectOptions = array();
        foreach (array_keys($registered) as $id) {
            $selectOptions[$id] = FieldTypeRegistry::label((string) $id);
        }
        if (empty($selectOptions)) {
            $selectOptions = array(
                'TEXT' => 'TEXT', 'NUMBER' => 'NUMBER', 'TEXTAREA' => 'TEXTAREA',
                'DROPDOWN' => 'DROPDOWN', 'RADIO' => 'RADIO', 'CHECKBOX' => 'CHECKBOX',
                'URL' => 'URL', 'DATE' => 'DATE', 'DATEINTERVAL' => 'DATEINTERVAL',
            );
        }
        $options['selectOptions'] = $selectOptions;

        // The stored primitive is e_type; a plugin type persists its real id in
        // s_meta['type'] (surfaced as $field['type'] after extendField).
        $current = $field['type'] ?? ($field['e_type'] ?? '');
        echo self::getInstance()->select($name, $current, $attributes, $options);
    }

    /**
     * Echo the searchable custom fields of the given categories as a search fieldset.
     *
     * @param int[]|null $catId Category ids
     *
     * @return false|void false when no categories were given
     */
    public static function meta_fields_search($catId = null)
    {
        // we received the categoryID
        if ($catId === null) {
            return false;
        }

        // One list for all the categories, in form order, each field once.
        $aCustomFields = array();
        foreach ($catId as $id) {
            foreach (Field::getInstance()->findByCategory($id) as $field) {
                if ($field['b_searchable']) {
                    $aCustomFields[$field['pk_i_id']] ??= $field;
                }
            }
        }
        if (count($catId) > 1) {
            uasort($aCustomFields, array(\mindstellar\fields\FieldQuery::class, 'compareFormOrder'));
        }

        if (count($aCustomFields) > 0) {
            echo '<fieldset>';
            foreach ($aCustomFields as $field) {
                if ($field['e_type'] === 'DATEINTERVAL' || $field['e_type'] === 'NUMBER') {
                    echo '<div class="row two_input">';
                } elseif ($field['e_type'] === 'CHECKBOX') {
                    echo '<div class="row checkbox">';
                } elseif ($field['e_type'] === 'RADIO') {
                    echo '<div class="row radio">';
                } else {
                    echo '<div class="row one_input">';
                }
                self::meta($field, true);
                echo '</div>';
            }
            echo '</fieldset>';
        }
    }

    /**
     * The from/to pair a range field was searched with, read back off the request.
     *
     * Empty stays empty rather than becoming 0: a zero bound searches from the epoch and
     * then rides along in every later search URL.
     *
     * @param int|string $fieldId The field's primary key
     *
     * @return array{from:string,to:string}
     */
    public static function rangeFromRequest($fieldId): array
    {
        $meta = Params::getParam('meta');
        $pair = is_array($meta) && isset($meta[$fieldId]) && is_array($meta[$fieldId])
            ? $meta[$fieldId]
            : array();

        $range = array('from' => '', 'to' => '');
        foreach (array('from', 'to') as $end) {
            if (isset($pair[$end]) && is_scalar($pair[$end])) {
                $range[$end] = trim((string) $pair[$end]);
            }
        }

        return $range;
    }

    /**
     * Echo one custom field's input, resolving its value from the session, the request or the row.
     *
     * @param array<string,mixed>|null $field
     * @param bool                     $search    Render the search variant of the field
     * @param bool                     $fieldOnly Use only the value in $field, never the session or the request
     *
     * @return void
     */
    public static function meta($field = null, bool $search = false, bool $fieldOnly = false)
    {

        if ($field !== null) {
            // A date interval, and a number on the search form, render two inputs and carry
            // their value as a from/to pair. Both are resolved here: the generic fallback
            // below cannot do it, because the blank pair it would have to replace is a
            // non-empty array and reads as "already has a value".
            $isRange = $field['e_type'] === 'DATEINTERVAL' || ($field['e_type'] === 'NUMBER' && $search);
            if ($isRange) {
                $field['s_value'] = array('from' => '', 'to' => '');
            }

            if ($field['e_type'] === 'DATEINTERVAL' && !$search) {
                $aInterval = Field::getInstance()
                                  ->getDateIntervalByPrimaryKey($field['fk_i_item_id'], $field['pk_i_id']);

                if (is_array($aInterval) && $aInterval !== array()) {
                    $field['s_value'] = array(
                        'from' => isset($aInterval['from']) ? (string) $aInterval['from'] : '',
                        'to'   => isset($aInterval['to']) ? (string) $aInterval['to'] : '',
                    );
                }
            } elseif ($isRange && !$fieldOnly) {
                $field['s_value'] = self::rangeFromRequest($field['pk_i_id']);
            }

            if ($fieldOnly) {
                $field['s_value'] ??= '';
            } elseif (Session::getInstance()->_getForm('meta_' . $field['pk_i_id']) != '') {
                $field['s_value'] = Session::getInstance()->_getForm('meta_' . $field['pk_i_id']);
            } elseif (!isset($field['s_value']) || !$field['s_value']) {
                $s_value          = Params::getParam('meta');
                $field['s_value'] = '';
                if (isset($s_value[$field['pk_i_id']])) {
                    $field['s_value'] = $s_value[$field['pk_i_id']];
                }
                unset($s_value);
            }
            //switch using $field['e_type']
            $name             = 'meta[' . $field['pk_i_id'] . ']';
            $id               = 'meta_' . $field['s_slug'];
            $label            = $field['s_name'];
            $value            = $field['s_value'];
            $attributes['id'] = $id;
            $options = [];
            $required = !$search && !empty($field['b_required']);
            if ($required) {
                $options['required'] = true;
            }

            // Resolved field type (a registry type such as EMAIL maps its identity
            // here while e_type stays the storage primitive) and its per-field config
            // (placeholder/help text/bounds/…), merged into $field by extendField.
            // Config values are admin-entered and stored raw in s_meta; the form input
            // helper does not escape attribute or help-text values, and meta() renders
            // on the PUBLIC item and search forms, so escape here to avoid stored XSS.
            $type = osc_field_resolve_type($field);
            // Native input type declared by the field type (email, url, number, tel,
            // …). The browser then validates the value and offers the matching mobile
            // keyboard, and a theme styles a plain native input. Branches below that
            // need something else (date, number range) override it.
            // Not on the search form: a native email/url input would refuse to submit
            // a partial term, which is exactly what searching by one needs to allow.
            $typeSpec   = osc_field_type($type);
            $nativeType = $search ? '' : (string)($typeSpec['input_type'] ?? '');
            // url and email are the two the browser refuses to submit when it judges
            // the value malformed. A row saved before this existed can hold something
            // it rejects — a URL with no scheme is the common one, and the URL type
            // has no server-side validator — and blocking the whole listing's save
            // until that one field is corrected would be a regression on live data.
            // Such a value stays on a plain text input; valid ones get the native type.
            if ($nativeType !== '' && is_string($value) && $value !== '') {
                $strict = array('url' => FILTER_VALIDATE_URL, 'email' => FILTER_VALIDATE_EMAIL);
                if (isset($strict[$nativeType]) && !filter_var($value, $strict[$nativeType])) {
                    $nativeType = '';
                }
            }
            if ($nativeType !== '') {
                $attributes['type'] = $nativeType;
            }

            // The framework classes the control ships with. These render on public
            // theme markup, so a theme that would rather style bare native elements
            // can filter them to '' or to its own names. Radio and checkbox carry no
            // class today and are left alone. Default is unchanged, so existing
            // themes see exactly what they saw before.
            $defaultInputClass = null;
            if ($field['e_type'] === 'DROPDOWN') {
                $defaultInputClass = self::getInstance()->selectClass;
            } elseif ($field['e_type'] !== 'RADIO' && $field['e_type'] !== 'CHECKBOX') {
                $defaultInputClass = self::getInstance()->textClass;
            }
            $fieldInputClass = $defaultInputClass === null
                ? null
                : osc_apply_filter('custom_field_input_class', $defaultInputClass, $field, $type, $search);
            if ($fieldInputClass !== null && $fieldInputClass !== $defaultInputClass) {
                $attributes['class'] = $fieldInputClass;
            }
            if (!empty($field['placeholder'])) {
                $attributes['placeholder'] = osc_esc_html($field['placeholder']);
            }
            if (!empty($field['help_text'])) {
                $options['inputHelp'] = osc_esc_html($field['help_text']);
            }
            $link = !$search && $field['e_type'] === 'CHECKBOX' ? self::pageLink((int) ($field['link_page'] ?? 0)) : '';
            if ($link !== '') {
                $options['inputHelp'] = isset($options['inputHelp']) ? $options['inputHelp'] . '<br>' . $link : $link;
            }
            // Prefill a configured default only when editing a fresh value.
            if (!$search && ($value === '' || $value === null) && isset($field['default']) && $field['default'] !== '') {
                $value = $field['default'];
            }
            // Conditional rules drive client-side show/hide; carry them on the input.
            // The form input helper does not escape attribute values, and the JSON
            // contains double quotes, so pre-escape it to keep the attribute valid
            // (getAttribute decodes the entities back to parseable JSON).
            if (!$search && !empty($field['rules']) && is_array($field['rules'])) {
                $attributes['data-cf-rules'] = osc_esc_html(json_encode($field['rules']));
            }

            // Autocomplete: a text field wired to the shared oscAutocomplete widget,
            // sourced from the core custom-field suggestion endpoint. The full URL is
            // built here (the static widget needs no base-URL global) and the widget
            // appends &term=; only searchable fields expose values, enforced server
            // side. Enqueue the shared UI so it loads wherever the field renders.
            if ($type === 'AUTOCOMPLETE' && !empty($field['pk_i_id'])) {
                $attributes['data-osc-autocomplete'] = '1';
                $attributes['data-osc-ac-source']    = osc_esc_html(
                    osc_base_url(true) . '?page=ajax&action=custom_field_autocomplete&field=' . (int) $field['pk_i_id']
                );
                $min = (isset($field['min_length']) && (int) $field['min_length'] > 0) ? (int) $field['min_length'] : 2;
                $attributes['data-osc-ac-min'] = $min;
                osc_enqueue_script('osc-ui-common');
                osc_enqueue_style('osc-ui-common');
            }

            // Cascading options (small-set): a dropdown whose options are narrowed to
            // the parent field's value. Carry the parent slug and the parentValue ->
            // options map on the select; the select renders the union of all options
            // (so a stored value stays selectable) and JS narrows it on the client.
            $cascadeUnion = null;
            if (!$search && !empty($field['cascade_map']) && is_array($field['cascade_map'])
                && !empty($field['cascade_parent'])) {
                $attributes['data-cascade-parent'] = osc_esc_html($field['cascade_parent']);
                $attributes['data-cascade-map']    = osc_esc_html(json_encode($field['cascade_map']));
                $union = array();
                foreach ($field['cascade_map'] as $opts) {
                    foreach ((array)$opts as $opt) {
                        $union[$opt] = $opt;
                    }
                }
                $cascadeUnion = implode(',', array_keys($union));
            }

            switch ($field['e_type']) {
                case 'TEXTAREA':
                    if ($search) {
                        $options['sanitize'] = 'html';

                        echo '<h6 id="' . osc_esc_html($id) . '-label">' . osc_esc_html((string) $label) . '</h6>';
                        $attributes['aria-labelledby'] = $id . '-label';
                        echo self::getInstance()->text($name, $value, $attributes, $options);
                    } else {
                        $value              = osc_apply_filter(
                            'osc_item_edit_meta_textarea_value_filter',
                            $value,
                            $field
                        );
                        $attributes['rows'] = (isset($field['rows']) && (int)$field['rows'] > 0) ? (int)$field['rows'] : 10;
                        $options['label']   = $label;
                        echo self::getInstance()->textarea($name, $value, $attributes, $options);
                    }
                    break;
                case 'DROPDOWN':
                    if ($search) {
                        echo '<h6 id="' . osc_esc_html($id) . '-label">' . osc_esc_html((string) $label) . '</h6>';
                        $attributes['aria-labelledby'] = $id . '-label';
                    } else {
                        $options['label'] = $label;
                    }

                    if (isset($field['s_options']) || $cascadeUnion !== null) {
                        $options['selectOptions']     = $cascadeUnion !== null ? $cascadeUnion : $field['s_options'];
                        $options['selectPlaceholder'] = $search ? __('Any') : __('Select');
                        echo self::getInstance()->select($name, $value, $attributes, $options);
                    }
                    break;
                case 'RADIO':
                    if ($search) {
                        echo '<h6 id="' . osc_esc_html($id) . '-label">' . osc_esc_html((string) $label) . '</h6>';
                    } else {
                        $options['label'] = $label;
                    }
                    if (isset($field['s_options'])) {
                        $options['radioOptions'] = $field['s_options'];
                        $radios = self::getInstance()->radio($name, $value, $attributes, $options);
                        echo $search
                            ? '<div role="group" aria-labelledby="' . osc_esc_html($id) . '-label">' . $radios . '</div>'
                            : $radios;
                    }
                    break;
                case 'CHECKBOX':
                    $options['divClass'] = 'form-check';
                    $options['label']    = $label;
                    if ($value) {
                        $attributes['checked'] = true;
                    }
                    echo self::getInstance()->checkbox($name, 1, $attributes, $options);
                    break;
                case 'DATE':
                    if ($search) {
                        echo '<h6 id="' . osc_esc_html($id) . '-label">' . osc_esc_html((string) $label) . '</h6>';
                        $attributes['aria-labelledby'] = $id . '-label';
                    } else {
                        $options['label'] = $label;
                    }
                    // The hidden input holds the stored timestamp and posts the picked day; the visible one is a native date input.
                    $attributes['class'] = trim($fieldInputClass . ' cf_date ' . $id);
                    echo self::getInstance()->hidden($name, $value, ['id' => $id]);
                    echo self::getInstance()->text(
                        'datepicker-placeholder',
                        self::isoDate($value),
                        self::dateAttributes($attributes, $id),
                        $options
                    );
                    self::dateFieldScript();
                    break;
                case 'DATEINTERVAL':
                    $groupLabelId = osc_esc_html($id) . '-label';
                    if ($search) {
                        echo '<h6 id="' . $groupLabelId . '">' . osc_esc_html((string) $label) . '</h6>';
                    } else {
                        echo '<label id="' . $groupLabelId . '">' . osc_esc_html((string) $label)
                            . ($required ? \mindstellar\form\FormInputs::requiredMark() : '') . '</label>';
                    }
                    unset($attributes['id']);
                    echo self::getInstance()->hidden($name . '[from]', $value['from'], ['id' => $id . '_from']);
                    echo self::getInstance()->hidden($name . '[to]', $value['to'], ['id' => $id . '_to']);
                    echo '<div class="input-group input-group-sm" role="group" aria-labelledby="' . $groupLabelId . '">';
                    foreach (self::rangeEnds() as $end => [$endText, $endLabel]) {
                        $attributes['class']      = trim($fieldInputClass . ' cf_date_interval ' . $id . '_' . $end);
                        $attributes['aria-label'] = osc_esc_html($endLabel);
                        echo '<span class="input-group-text">' . $endText . ' </span>';
                        echo self::getInstance()->text(
                            'datepicker-placeholder-' . $end,
                            self::isoDate($value[$end]),
                            self::dateAttributes($attributes, $id . '_' . $end, $end === 'to')
                        );
                    }
                    echo '</div>';
                    self::dateFieldScript();
                    break;
                case 'NUMBER':
                    if ($search) {
                        echo '<h6 id="' . osc_esc_html($id) . '-label">' . osc_esc_html((string) $label) . '</h6>';

                        echo '<div class="input-group input-group-sm" role="group" aria-labelledby="' . osc_esc_html($id) . '-label">';
                        unset($attributes['id']);
                        foreach (self::rangeEnds() as $end => [$endText, $endLabel]) {
                            $attributes['aria-label'] = osc_esc_html($endLabel);
                            echo '<span class="input-group-text">' . $endText . ' </span>';
                            echo self::getInstance()->text($name . '[' . $end . ']', $value[$end], $attributes);
                        }
                        echo '</div>';
                    } else {
                        $options['label'] = $label;
                        $attributes['type'] = 'number';
                        foreach (array('min', 'max', 'step') as $numCfg) {
                            if (isset($field[$numCfg]) && $field[$numCfg] !== '') {
                                $attributes[$numCfg] = $field[$numCfg];
                            }
                        }
                        echo self::getInstance()->text($name, $value, $attributes, $options);
                    }
                    break;
                default:
                    if ($search) {
                        echo '<h6 id="' . osc_esc_html($id) . '-label">' . osc_esc_html((string) $label) . '</h6>';
                        $attributes['aria-labelledby'] = $id . '-label';
                    } else {
                        $options['label'] = $label;
                    }
                    if (isset($field['maxlength']) && (int)$field['maxlength'] > 0) {
                        $attributes['maxlength'] = (int)$field['maxlength'];
                    }
                    if (!empty($field['pattern'])) {
                        $attributes['pattern'] = osc_esc_html($field['pattern']);
                    }
                    echo self::getInstance()->text($name, $value, $attributes, $options);
                    break;
            }
        }
    }

    /**
     * A link to one of the site's pages under its title, in a new tab so that the form stays open. '' when the page is gone.
     */
    private static function pageLink(int $id): string
    {
        $page = $id > 0 ? Page::getInstance()->findByPrimaryKey($id) : array();
        if (empty($page) || (int) $page['b_indelible'] === 1) {
            return '';
        }
        $locale = osc_current_user_locale();
        $title  = (string) (osc_field($page, 's_title', $locale) ?: current(array_filter(array_column($page['locale'], 's_title'))));
        if ($title === '') {
            return '';
        }

        return '<a href="' . osc_esc_html(PageQuery::siteUrl($id, (string) $page['s_internal_name'], $title, $locale)) . '" target="_blank" rel="noopener">'
            . osc_esc_html($title) . '</a>';
    }

    /**
     * The two ends of a range field: the visible prefix text and the control's accessible name.
     *
     * @return array<string,array{0:string,1:string}>
     */
    private static function rangeEnds(): array
    {
        return array(
            'from' => array(ucfirst(__('from')), __('From')),
            'to'   => array(ucfirst(__('to')), __('To')),
        );
    }

    /**
     * A stored unix timestamp, or a posted day, as the yyyy-mm-dd a native date input shows.
     *
     * @param mixed $value
     *
     * @return string '' when there is no usable timestamp
     */
    private static function isoDate($value): string
    {
        if (is_string($value) && DateInput::siteDay($value) !== null) {
            return $value;
        }
        if (!is_numeric($value) || (int) $value <= 0) {
            return '';
        }

        return date('Y-m-d', (int) $value);
    }

    /**
     * Attributes for the visible date input that writes into the hidden timestamp input.
     *
     * @param array<string,mixed> $attributes
     * @param string              $hiddenId   Id of the hidden input the server reads
     * @param bool                $endOfDay   Store 23:59:59 of the day, for the end of a range
     *
     * @return array<string,mixed>
     */
    private static function dateAttributes(array $attributes, string $hiddenId, bool $endOfDay = false): array
    {
        $attributes['type']          = 'date';
        $attributes['id']            = $hiddenId . '_date';
        $attributes['data-osc-date'] = $hiddenId;
        if ($endOfDay) {
            $attributes['data-osc-date-end'] = 'day';
        }

        return $attributes;
    }

    /**
     * Echo, once per request, the script that copies each date input's day into its hidden input.
     * The server turns the day into Unix time on the site's clock; it is safe to run again after new fields load.
     *
     * @return void
     */
    public static function dateFieldScript()
    {
        static $printed = false;
        if ($printed) {
            return;
        }
        $printed = true;
        ?>
        <script>
            (() => {
                if (window.oscDateFields) {
                    window.oscDateFields.init(document);
                    return;
                }
                const hiddenFor = (input) => document.getElementById(input.dataset.oscDate);

                const init = (root) => {
                    root.querySelectorAll('input[data-osc-date]').forEach((input) => {
                        const hidden = hiddenFor(input);
                        if (hidden && input.value === '' && /^\d{4}-\d{2}-\d{2}$/.test(hidden.value)) {
                            input.value = hidden.value;
                        }
                    });
                };

                document.addEventListener('change', (e) => {
                    const input = e.target;
                    if (!(input instanceof HTMLInputElement) || !input.dataset.oscDate) {
                        return;
                    }
                    const hidden = hiddenFor(input);
                    if (!hidden) {
                        return;
                    }
                    hidden.value = /^\d{4}-\d{2}-\d{2}$/.test(input.value) ? input.value : '';
                    hidden.dispatchEvent(new Event('change', {bubbles: true}));
                });
                document.addEventListener('osc:item-fields-loaded', (e) => init(e.target));

                window.oscDateFields = {init};
                init(document);
                if (document.readyState === 'loading') {
                    document.addEventListener('DOMContentLoaded', () => init(document));
                }
            })();
        </script>
        <?php
    }

    /**
     * Wire a custom-field date input. The visible control is a native
     * <input type="date"> (ISO yyyy-mm-dd); the hidden field posts that day, and the
     * server stores it as a unix timestamp on the site's clock. Vanilla JS, no jQuery/jQuery-UI.
     *
     * @param string          $id_field   Id of the hidden timestamp input
     * @param string|null     $dateFormat kept for signature compatibility; unused now
     *                                    (the native input renders in the browser locale)
     * @param int|string|null $value      stored unix timestamp, or 0
     * @param string          $type       unused; the server sets the end of a range to the end of the day
     *
     * @return void
     * @deprecated since 6.4.3 meta() renders data-osc-date inputs handled by dateFieldScript()
     */
    public static function initDatePicker($id_field, $dateFormat, $value, $type = 'none')
    {
        if (!$value) {
            $value = 0;
        } ?>
        <script type="text/javascript">
            (function () {
                var id = <?php echo json_encode($id_field); ?>;
                var day = <?php echo json_encode(self::isoDate($value)); ?>;

                var hidden = document.getElementById(id);
                var visible = document.querySelector('.' + id);
                if (!hidden || !visible) {
                    return;
                }

                // The server turns the posted day into a unix timestamp on the site's clock.
                if (day) {
                    visible.value = day;
                }
                visible.addEventListener('change', function () {
                    hidden.value = /^\d{4}-\d{2}-\d{2}$/.test(visible.value) ? visible.value : '';
                });
            })();
        </script>
        <?php
    }

    /**
     * Echo the custom-field inputs resolved for a category and item.
     *
     * @param int|null $catId
     * @param int|null $itemId
     *
     * @return void
     */
    public static function meta_fields_input($catId = null, $itemId = null)
    {
        $fields = Field::getInstance()->findByCategoryItem($catId, $itemId);
        self::renderFieldList($fields, 'meta_list card-body');
    }

    /**
     * Render a list of resolved field rows as inputs, bucketed into sections. Shared
     * by the item form (meta_fields_input) and by standalone forms placed anywhere
     * (osc_render_form) so a field looks and behaves identically in both contexts.
     *
     * A field row carrying a non-empty cf_group_name renders under that section
     * heading; rows without one render flat. Emits the conditional-logic engine once.
     *
     * @param array<int,array<string,mixed>> $fields       resolved + extended field rows (each may carry
     *                                                     cf_group_name / s_value)
     * @param string                         $wrapperClass class for the outer container
     * @param bool                           $enqueueJs    Enqueue the conditional-logic script instead of echoing it
     *
     * @return void
     */
    public static function renderFieldList(array $fields, $wrapperClass = 'meta_list', $enqueueJs = false)
    {
        if (count($fields) === 0) {
            return;
        }
        // Bucket into sections in resolution order: grouped fields under their
        // section heading, loose fields under the default (no header) section.
        $sections = array();
        foreach ($fields as $field) {
            $gname = (isset($field['cf_group_name']) && $field['cf_group_name'] !== '') ? $field['cf_group_name'] : '';
            if (!isset($sections[$gname])) {
                $sections[$gname] = array();
            }
            $sections[$gname][] = $field;
        }

        echo '<div class="' . osc_esc_html($wrapperClass) . '">';
        foreach ($sections as $gname => $sectionFields) {
            if ($gname !== '') {
                echo '<div class="meta-section">';
                echo '<h5 class="meta-section-title">' . osc_esc_html($gname) . '</h5>';
            }
            foreach ($sectionFields as $field) {
                echo '<div class="' . osc_esc_html(FieldTypeRegistry::metaWrapperClass($field, defined('OC_ADMIN') && OC_ADMIN)) . '">';
                self::meta($field);
                echo '</div>';
            }
            if ($gname !== '') {
                echo '</div>';
            }
        }
        echo '</div>';
        self::conditionalLogicScript($enqueueJs);
    }

    /**
     * Emit the client-side conditional-logic engine once per request. It reads the
     * data-cf-rules JSON that meta() writes onto each rule-driven input and shows/
     * hides (show_when) or toggles required (required_when) the field as the value
     * of a sibling field changes. Vanilla JS, no jQuery. The server re-evaluates the
     * same rules on save, so this is UX only and never gates data integrity.
     *
     * @param bool $enqueue Buffer the script and hand it to Scripts::enqueueScriptCode
     *
     * @return void
     */
    public static function conditionalLogicScript($enqueue = false)
    {
        static $printed = false;
        if ($printed) {
            return;
        }
        $printed = true;
        if ($enqueue) {
            ob_start();
        }
        ?>
        <script type="text/javascript">
            (function () {
                // ---- Cascading option dropdowns (Make -> Model) -----------------
                document.querySelectorAll('select[data-cascade-parent]').forEach(function (child) {
                    var parentSlug = child.getAttribute('data-cascade-parent');
                    var parent = document.getElementById('meta_' + parentSlug);
                    var map;
                    try { map = JSON.parse(child.getAttribute('data-cascade-map')); } catch (e) { return; }
                    if (!parent) { return; }

                    var placeholder = child.querySelector('option[value=""]');
                    var placeholderHtml = placeholder ? placeholder.outerHTML : '';

                    function parentValue() {
                        var name = parent.getAttribute('name');
                        var checked = name ? document.querySelector('[name="' + name + '"]:checked') : null;
                        return checked ? checked.value : (parent.value || '');
                    }

                    function repopulate() {
                        var current = child.value;
                        var opts = map[parentValue()] || [];
                        child.innerHTML = placeholderHtml;
                        var keep = '';
                        opts.forEach(function (o) {
                            var opt = document.createElement('option');
                            opt.value = o;
                            opt.textContent = o;
                            if (o === current) { opt.selected = true; keep = o; }
                            child.appendChild(opt);
                        });
                        // if the previous value is no longer valid, fall back to the placeholder
                        if (!keep && placeholder) { child.value = ''; }
                    }

                    var pName = parent.getAttribute('name');
                    var group = pName ? document.querySelectorAll('[name="' + pName + '"]') : [parent];
                    group.forEach(function (m) { m.addEventListener('change', repopulate); });
                    repopulate();
                });

                // ---- Conditional visibility / requirement -----------------------
                var nodes = document.querySelectorAll('[data-cf-rules]');
                if (!nodes.length) { return; }

                // Read a controlling field's current value by slug. Inputs carry
                // id="meta_<slug>"; radios/checkboxes are read from the checked member.
                function controlValue(slug) {
                    var el = document.getElementById('meta_' + slug);
                    if (!el) { return ''; }
                    var name = el.getAttribute('name');
                    if (name) {
                        var checked = document.querySelector('[name="' + name + '"]:checked');
                        if (checked) { return checked.value; }
                        var anyRadio = document.querySelector('[name="' + name + '"][type="radio"]');
                        if (anyRadio) { return ''; }
                    }
                    if (el.type === 'checkbox') { return el.checked ? (el.value || '1') : ''; }
                    return el.value || '';
                }

                function test(cond) {
                    if (!cond || !cond.field) { return true; }
                    var actual = controlValue(cond.field);
                    var expected = (cond.value !== undefined && cond.value !== null) ? String(cond.value) : '';
                    switch (cond.op) {
                        case 'neq':    return String(actual) !== expected;
                        case 'filled': return String(actual).trim() !== '';
                        case 'gt':     return parseFloat(actual) > parseFloat(expected);
                        case 'lt':     return parseFloat(actual) < parseFloat(expected);
                        case 'eq':
                        default:       return String(actual) === expected;
                    }
                }

                var watched = {};
                var entries = [];
                nodes.forEach(function (node) {
                    var rules;
                    try { rules = JSON.parse(node.getAttribute('data-cf-rules')); } catch (e) { return; }
                    var wrapper = node.closest('.meta') || node.closest('.form-row') || node.parentNode;
                    entries.push({ node: node, wrapper: wrapper, rules: rules });
                    ['show_when', 'required_when'].forEach(function (k) {
                        if (rules[k] && rules[k].field) { watched[rules[k].field] = true; }
                    });
                });

                function apply() {
                    entries.forEach(function (entry) {
                        if (entry.rules.show_when) {
                            var visible = test(entry.rules.show_when);
                            if (entry.wrapper) { entry.wrapper.style.display = visible ? '' : 'none'; }
                            if (!visible) { entry.node.removeAttribute('required'); }
                        }
                        if (entry.rules.required_when) {
                            if (test(entry.rules.required_when)) {
                                entry.node.setAttribute('required', 'required');
                            } else {
                                entry.node.removeAttribute('required');
                            }
                        }
                    });
                }

                // Re-evaluate whenever a watched controlling field changes.
                Object.keys(watched).forEach(function (slug) {
                    var el = document.getElementById('meta_' + slug);
                    if (!el) { return; }
                    var name = el.getAttribute('name');
                    var group = name ? document.querySelectorAll('[name="' + name + '"]') : [el];
                    group.forEach(function (member) {
                        member.addEventListener('change', apply);
                        member.addEventListener('keyup', apply);
                    });
                });

                apply();
            })();
        </script>
        <?php
        if ($enqueue) {
            Scripts::enqueueScriptCode((string) ob_get_clean(), null, defined('OC_ADMIN') && OC_ADMIN, 'field_conditional_logic_js');
        }
    }
    /**
     * Generate MultiLanguage Title Description Fields for Item
     *
     * @param array<string,mixed>|null $field
     *
     * @return void
     */
    public static function multiLangTitle($field)
    {
        echo \mindstellar\admin\ui\Field::localeTabs(
            'meta_',
            static fn (array $locale) => self::getInstance()->printFieldTitle($locale, $field),
            array('id' => 'language-tab', 'class' => 'ui-osc-tabs osc-tab mt-3')
        );
    }

    /**
     * Print Multi language Field Name Input
     *
     * @param array<string,mixed>      $locale
     * @param array<string,mixed>|null $field
     *
     * @return void
     */
    private function printFieldTitle($locale, ?array $field = null)
    {
        $fieldTitleInputName         = 'meta_s_name' . '[' . $locale['pk_c_code'] . ']';
        $valueTitleInput        = $field['locale'][$locale['pk_c_code']]['s_name']
            ?? ($locale['pk_c_code'] === osc_language() ? (string) ($field['s_name'] ?? '') : '');
        $fieldTitleAttributes   = [
            'id'          => $fieldTitleInputName,
            'placeholder' => __('Enter field name'),
        ];
        $fieldTitleOptions      = [
            'sanitize' => 'html',
            'label'    => __('Name'),
            'inputDivClass' => 'form-controls',
            'divClass' => 'form-row meta-name-inputs'
        ];
        try {
            echo $this->text($fieldTitleInputName, $valueTitleInput, $fieldTitleAttributes, $fieldTitleOptions);
        } catch (Exception $e) {
            if (defined('OSC_DEBUG') && OSC_DEBUG) {
                trigger_error($e->getTraceAsString(), E_USER_WARNING);
            }
        }

    }
}
