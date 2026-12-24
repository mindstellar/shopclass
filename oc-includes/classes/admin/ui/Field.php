<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace mindstellar\admin\ui;

use mindstellar\admin\FormParts;
use mindstellar\admin\ThemeParts;

/**
 * The rendering behind the osc_admin_field() family. Those functions are the public,
 * plugin-facing API and stay procedural; this class is the implementation they delegate to,
 * so the field logic lives in one testable object instead of a spread of free functions.
 *
 * A Field is built from the same spec array the helpers take (see osc_admin_field()); the
 * static methods back the lower-level helpers that pass a type or id in explicitly.
 */
class Field
{
    /** The types a browser applies maxlength to; on the rest the attribute is ignored. */
    private const LENGTH_HINT_TYPES = array('text', 'email', 'url', 'tel', 'secret', 'textarea');

    /**
     * The types whose stored value is escaped on save, so its length is not the one the
     * browser counted. Mirrors SettingsPageRegistry::PURIFIED_TYPES, copied rather than
     * imported so a field primitive need not know about the settings registry.
     */
    private const PURIFIED_TYPES = array('text', 'textarea', 'tel', 'color', 'hidden', 'richtext');

    /** The types one value per locale can be spread over. */
    private const TRANSLATED_TYPES = array('text', 'textarea', 'richtext');

    /** Width names a declaration may ask for, with the class each draws. */
    private const WIDTHS = array(
        'num'    => 'field-num',
        'text'   => 'field-text',
        'key'    => 'field-key',
        'select' => 'field-select',
        'full'   => '',
    );

    /** @var array<string,mixed> */
    private $spec;

    /** @var string */
    private $type;

    /** @var string */
    private $id;

    /**
     * @param array<string,mixed> $spec
     */
    public function __construct(array $spec)
    {
        $this->spec = $spec;
        $this->type = $spec['type'] ?? 'text';
        $this->id   = self::idFor($spec);
    }

    /**
     * One labelled field, row and all. The body of osc_admin_field(): the echo path for every form
     * that does not go through admin theme parts; settings forms use data() and the parts.
     *
     * @return void
     */
    public function render()
    {
        $type    = $this->type;
        $id      = $this->id;
        $spec    = $this->spec;
        $locales = self::localesFor($spec);
        $stacked = self::isStacked($type, $spec);
        $row     = self::hasRow($type, $spec);

        if ($stacked && $locales === array()) {
            echo '<div class="osc-field' . \AdminThemes::getInstance()->classFor('field') . '">';
            self::stackedLabel($id, $spec);
        }

        if ($row) {
            $for  = self::labelFor($type, $id, $spec, $locales);
            $opts = $for === '' ? array() : array('for' => $for);
            // The marked-up form of the row label, for the label carrying an <em> or a
            // link. It is raw markup and so is the declaration's to get right.
            if ($type !== 'checkbox' && isset($spec['label_html']) && $spec['label_html'] !== '') {
                $opts['label_html'] = $spec['label_html'];
            }
            // The row is what the shared script shows and hides, so the relationship is
            // declared on it. The save decides it again: this is a convenience, not the rule.
            if (!empty($spec['depends'])) {
                $opts['data'] = array('osc-depends' => (string)$spec['depends']);
                $json         = self::dependsJson($spec);
                if ($json !== null) {
                    $opts['data']['osc-depends-value'] = $json;
                }
            }
            osc_admin_form_row_open(self::rowLabel($type, $spec), $opts);
        }

        if ($type === 'checkbox') {
            $spec['id'] = $id;
            osc_admin_checkbox($spec);
            self::errorText($id, $spec);
        } elseif ($locales !== array()) {
            self::translated($id, $spec, $locales);
            self::help($spec);
        } else {
            // The words either side of a field, and a secret's reveal button, sit on the
            // control's own line. The inputs are display:block, so without this they drop underneath.
            $prefix = (string)($spec['prefix'] ?? '');
            $suffix = (string)($spec['suffix'] ?? '');
            $inline = $prefix !== '' || $suffix !== ''
                || ($type === 'secret' && !empty($spec['reveal']));
            if ($inline) {
                echo '<div class="field-inline">';
            }
            // Neither a choice list nor a custom field has one control to name, so their
            // affixes stay plain text.
            $affixFor = in_array($type, array('radio', 'custom'), true)
                ? ''
                : ' for="' . osc_esc_html($id) . '"';
            if ($prefix !== '') {
                echo '<label class="field-prefix"' . $affixFor . '>' . osc_esc_html($prefix) . '</label>';
            }

            // The help explains the choices, so a category list reads it before its cards.
            if ($type === 'category_modes') {
                self::help($spec);
            }
            self::control($type, $id, $spec);

            if ($suffix !== '') {
                echo '<label class="field-suffix"' . $affixFor . '>' . osc_esc_html($suffix) . '</label>';
            }
            if ($inline) {
                echo '</div>';
            }

            if ($type !== 'hidden') {
                self::errorText($id, $spec);
                if ($type !== 'category_modes') {
                    self::help($spec);
                }
            }
        }

        if ($row) {
            osc_admin_form_row_close();
        }
        if ($stacked && $locales === array()) {
            echo '</div>';
        }
    }

    /**
     * The field as plain data for an admin theme's form parts: every value the markup needs,
     * raw, with core's rules already applied.
     *
     * @param bool $capture also run a custom field's render callback (or draw the category
     *                      picker) once and keep its output as 'html'
     *
     * @return array<string,mixed>
     */
    public function data(bool $capture = false): array
    {
        $spec    = $this->spec;
        $locales = self::localesFor($spec);
        $data    = self::fieldData($this->type, $this->id, $spec, $locales, $capture);
        if ($locales === array()) {
            return $data;
        }

        $values  = array();
        $entries = array();
        foreach (self::localeRows($this->id, $spec, $locales) as $row) {
            $sub     = $row['spec'];
            $control = self::fieldData($this->type, self::idFor($sub), $sub, array(), false);
            // The label still marks the field required; only the attribute follows the open tab.
            $control['required'] = !empty($spec['required']);

            $values[$row['code']] = $sub['value'];
            $entries[] = array(
                'code'         => $row['code'],
                'name'         => $row['name'],
                'panel_id'     => $row['panel_id'],
                'open'         => $row['open'],
                'mine'         => $row['mine'],
                'mine_label'   => $row['mine'] ? __('Your admin language') : '',
                'error'        => $row['error'],
                'note_html'    => $row['note_html'],
                'control'      => $control,
                'control_html' => '',
            );
        }

        return array(
            'value'   => $values,
            'tabs'    => count($locales) > 1,
            'strip'   => self::hasStrip($spec, $locales),
            'locales' => $entries,
        ) + $data;
    }

    /**
     * The keys every kind has, plus the kind's own.
     *
     * @param array<string,mixed>  $spec
     * @param array<string,string> $locales
     *
     * @return array<string,mixed>
     */
    private static function fieldData(string $type, string $id, array $spec, array $locales, bool $capture): array
    {
        $error    = self::errorFor($spec);
        $helpHtml = self::helpHtml($spec);
        $help     = (string)($spec['help'] ?? '');
        $attrs    = self::extraAttrs($spec);
        $declared = is_string($attrs['aria-describedby'] ?? null)
            ? preg_split('/\s+/', trim($attrs['aria-describedby']), -1, PREG_SPLIT_NO_EMPTY)
            : array();
        $width    = isset($spec['width']) ? (string)$spec['width'] : '';

        $data = array(
            'kind'          => self::kindOf($type),
            'name'          => (string)($spec['name'] ?? ''),
            'id'            => $id,
            'label'         => (string)($spec['label'] ?? ''),
            'label_html'    => (string)($spec['label_html'] ?? ''),
            'row_label'     => self::rowLabel($type, $spec),
            'label_for'     => self::labelFor($type, $id, $spec, $locales),
            'layout'        => self::isStacked($type, $spec) ? 'stacked' : 'row',
            'row'           => self::hasRow($type, $spec),
            'required'      => !empty($spec['required']),
            'required_attr' => self::requiredAttr($type, $spec),
            'disabled'      => !empty($spec['disabled']),
            'attrs'         => $attrs,
            'describedby'   => $declared === false ? array() : $declared,
            'placeholder'   => self::placeholderFor($type, $spec),
            'maxlength'     => self::maxlengthFor($type, $spec),
            'error'         => $error,
            'error_id'      => $error === '' ? '' : self::errorId($id),
            'help'          => $help,
            'help_html'     => $helpHtml,
            'help_id'       => empty($helpHtml) && empty($help) ? '' : $id . '-help',
            'help_tone'     => ($spec['help_tone'] ?? '') === 'warning' ? 'warning' : '',
            'prefix'        => (string)($spec['prefix'] ?? ''),
            'suffix'        => (string)($spec['suffix'] ?? ''),
            'width'         => $width === '' || array_key_exists($width, self::WIDTHS) ? $width : 'full',
            'class'         => (string)($spec['class'] ?? ''),
            'monospace'     => !empty($spec['monospace']),
            'depends'       => (string)($spec['depends'] ?? ''),
            'depends_json'  => empty($spec['depends']) ? '' : (string)self::dependsJson($spec),
        );

        return $data + self::kindData($type, $id, $spec, $capture);
    }

    /**
     * The keys only one kind has.
     *
     * @param array<string,mixed> $spec
     *
     * @return array<string,mixed>
     */
    private static function kindData(string $type, string $id, array $spec, bool $capture): array
    {
        $value = (string)(is_array(self::valueOf($spec)) ? '' : self::valueOf($spec));

        switch (self::kindOf($type)) {
            case 'number':
                return array('value' => $value) + self::numberLimits($spec);
            case 'color':
            case 'hidden':
                return array('value' => $value);
            case 'textarea':
                return array('value' => $value, 'rows' => (int)($spec['rows'] ?? 5));
            case 'richtext':
                return array(
                    'value'         => $value,
                    'rows'          => (int)($spec['rows'] ?? 12),
                    'editor_config' => self::richtextConfig($spec),
                );
            case 'secret':
                return array(
                    'saved'        => self::secretSaved($type, $spec),
                    'reveal'       => !empty($spec['reveal']),
                    'show_label'   => __('Show'),
                    'hide_label'   => __('Hide'),
                    'removable'    => self::secretRemovable($type, $spec),
                    'remove_name'  => self::removeName($spec),
                    'remove_id'    => self::removeId($id),
                    'remove_label' => __('Remove key'),
                    'remove_note'  => __('This key is removed when you save.'),
                );
            case 'select':
                return array('value' => $value, 'options' => self::selectOptions($spec));
            case 'radio':
                return array('value' => $value, 'options' => self::radioOptions($id, $value, $spec));
            case 'checkbox':
                return array('checked' => !empty($spec['checked']), 'value' => (string)($spec['value'] ?? '1'));
            case 'image':
                return array(
                    'value'        => $value,
                    'preview_url'  => (string)($spec['preview_url'] ?? ''),
                    'kept'         => self::imageKept($type, $spec),
                    'remove_name'  => self::removeName($spec),
                    'remove_id'    => self::removeId($id),
                    'accept'       => 'image/*',
                    'choose_label' => __('Choose image'),
                    'remove_label' => __('Remove image'),
                );
            case 'category_modes':
                return array('html' => $capture ? ThemeParts::capture(static function () use ($id, $spec) {
                    self::categoryModes($id, $spec);
                }) : '');
            case 'custom':
                return array('html' => $capture ? ThemeParts::capture(static function () use ($spec) {
                    self::customRender($spec);
                }) : '');
            default:
                return array('input_type' => self::inputType($type), 'value' => $value);
        }
    }

    /** The kind a type is drawn as: one of FormParts::KINDS, or 'text' for any other type. */
    private static function kindOf(string $type): string
    {
        return isset(FormParts::KINDS[$type]) ? $type : 'text';
    }

    /** The input type of a text-like control: email, url and tel keep theirs, anything else is text. */
    private static function inputType(string $type): string
    {
        return in_array($type, array('email', 'url', 'tel'), true) ? $type : 'text';
    }

    /**
     * The value a control shows: 'value', else the older 'selected'.
     *
     * @param array<string,mixed> $spec
     *
     * @return mixed
     */
    private static function valueOf(array $spec)
    {
        return $spec['value'] ?? ($spec['selected'] ?? '');
    }

    /**
     * The declaration's extra attributes. When 'maxlength' is declared, the attrs copy is
     * dropped: the declared one is what the save enforces.
     *
     * @param array<string,mixed> $spec
     *
     * @return array<string,mixed>
     */
    private static function extraAttrs(array $spec): array
    {
        $extra = (array)($spec['attrs'] ?? array());
        if (isset($spec['maxlength'], $extra['maxlength'])) {
            unset($extra['maxlength']);
        }

        return $extra;
    }

    /**
     * Whether the control itself carries 'required'. It is left off controls the browser cannot show or that already satisfy it, as a hidden required control blocks the submit silently.
     *
     * @param array<string,mixed> $spec
     */
    private static function requiredAttr(string $type, array $spec): bool
    {
        $lifted = empty($spec['depends']) || ($spec['row'] ?? true);

        return !empty($spec['required']) && $type !== 'hidden' && $lifted
            && !self::imageKept($type, $spec) && $type !== 'richtext';
    }

    /**
     * The maxlength to print, or null where it would not be honest. A purified value is escaped on save, so one typed "&" is five characters.
     *
     * @param array<string,mixed> $spec
     */
    private static function maxlengthFor(string $type, array $spec): ?int
    {
        $maxlength = isset($spec['maxlength']) ? (int)$spec['maxlength'] : 0;
        if ($maxlength <= 0
            || !in_array($type, self::LENGTH_HINT_TYPES, true)
            || (($spec['purify'] ?? true) && in_array($type, self::PURIFIED_TYPES, true))
        ) {
            return null;
        }

        return $maxlength;
    }

    /**
     * Whether a secret has a saved value, which then shows bullets over the caller's hint.
     *
     * @param array<string,mixed> $spec
     */
    private static function secretSaved(string $type, array $spec): bool
    {
        return $type === 'secret' && (!empty($spec['stored']) || (string)self::valueOf($spec) !== '');
    }

    /**
     * Whether a secret offers to remove what is saved.
     *
     * @param array<string,mixed> $spec
     */
    private static function secretRemovable(string $type, array $spec): bool
    {
        return !empty($spec['removable']) && self::secretSaved($type, $spec);
    }

    /**
     * The placeholder: the hint in the box, or a select's empty first option. None over a
     * saved secret.
     *
     * @param array<string,mixed> $spec
     */
    private static function placeholderFor(string $type, array $spec): ?string
    {
        if (!isset($spec['placeholder']) || self::secretSaved($type, $spec)) {
            return null;
        }

        return (string)$spec['placeholder'];
    }

    /** The id of the sentence under a rejected control. */
    private static function errorId(string $id): string
    {
        return $id . '-error';
    }

    /**
     * Whether an image field already has one stored.
     *
     * @param array<string,mixed> $spec
     */
    private static function imageKept(string $type, array $spec): bool
    {
        return $type === 'image' && (string)self::valueOf($spec) !== '';
    }

    /**
     * The posted name of the box that removes an image or a saved key.
     *
     * @param array<string,mixed> $spec
     */
    public static function removeName(array $spec): string
    {
        return (string)($spec['remove_name'] ?? ($spec['name'] ?? '') . '_remove');
    }

    /** The id of the box that removes an image or a saved key. */
    private static function removeId(string $id): string
    {
        return $id . '-remove';
    }

    /**
     * A number field's min, max and step, null when not declared.
     *
     * @param array<string,mixed> $spec
     *
     * @return array{min:?string,max:?string,step:?string}
     */
    private static function numberLimits(array $spec): array
    {
        $limits = array();
        foreach (array('min', 'max', 'step') as $key) {
            $limits[$key] = isset($spec[$key]) ? (string)$spec[$key] : null;
        }

        /** @var array{min:?string,max:?string,step:?string} $limits */
        return $limits;
    }

    /**
     * A select's options in order. A nested list is a group, its key the group label.
     *
     * @param array<string,mixed> $spec
     *
     * @return list<array<string,mixed>> {value, label, selected} or {group, options}
     */
    private static function selectOptions(array $spec): array
    {
        $current = (string)(is_array(self::valueOf($spec)) ? '' : self::valueOf($spec));
        $one     = static function ($value, $label) use ($current): array {
            return array(
                'value'    => (string)$value,
                'label'    => (string)$label,
                'selected' => (string)$value === $current,
            );
        };
        $options = array();
        foreach ((array)($spec['options'] ?? array()) as $optValue => $optLabel) {
            if (is_array($optLabel)) {
                $group = array();
                foreach ($optLabel as $subValue => $subLabel) {
                    $group[] = $one($subValue, $subLabel);
                }
                $options[] = array('group' => (string)$optValue, 'options' => $group);
                continue;
            }
            $options[] = $one($optValue, $optLabel);
        }

        return $options;
    }

    /**
     * A radio group's options. Ids count the options (field-x-1, -2) rather than slugging
     * the values, which are free text and may slug to the same string; an option's own 'id' wins.
     *
     * @param array<string,mixed> $spec
     *
     * @return list<array{value:string,label:string,id:string,checked:bool,disabled:bool,custom_html:string}>
     */
    private static function radioOptions(string $id, string $value, array $spec): array
    {
        $options = array();
        $i       = 0;
        foreach ((array)($spec['options'] ?? array()) as $optValue => $option) {
            $i++;
            $custom   = '';
            $optId    = $id . '-' . $i;
            $disabled = !empty($spec['disabled']);
            if (is_array($option)) {
                $custom   = (string)($option['custom_html'] ?? '');
                $optId    = (string)($option['id'] ?? $optId);
                $disabled = $disabled || !empty($option['disabled']);
                $option   = $option['label'] ?? '';
            }
            $options[] = array(
                'value'       => (string)$optValue,
                'label'       => (string)$option,
                'id'          => $optId,
                'checked'     => (string)$optValue === $value,
                'disabled'    => $disabled,
                'custom_html' => $custom,
            );
        }

        return $options;
    }

    /**
     * Whether the field stacks, label above control. Editors stack a body that fills the
     * column; a row is the settings shape and the default.
     *
     * @param array<string,mixed> $spec
     */
    private static function isStacked(string $type, array $spec): bool
    {
        return $type !== 'hidden' && ($spec['layout'] ?? '') === 'stacked';
    }

    /**
     * Whether the field draws its own row. A hidden input has nothing to label, so no row.
     *
     * @param array<string,mixed> $spec
     */
    private static function hasRow(string $type, array $spec): bool
    {
        return $type === 'hidden' || self::isStacked($type, $spec) ? false : (bool)($spec['row'] ?? true);
    }

    /**
     * The row's label text. A checkbox carries its own label beside the box, so its row says
     * only its 'row_label'; on any other type 'row_label' replaces the field label in the row.
     *
     * @param array<string,mixed> $spec
     */
    private static function rowLabel(string $type, array $spec): string
    {
        return (string)($type === 'checkbox'
            ? ($spec['row_label'] ?? '')
            : ($spec['row_label'] ?? $spec['label'] ?? ''));
    }

    /**
     * The id a field's label points at, '' for plain text. A radio group has no one control,
     * a custom field only when it names its id, and a translated field points at the control
     * of the open locale.
     *
     * @param array<string,mixed>  $spec
     * @param array<string,string> $locales
     */
    private static function labelFor(string $type, string $id, array $spec, array $locales): string
    {
        if ($type === 'radio' || ($type === 'custom' && empty($spec['id']))) {
            return '';
        }
        if ($type === 'custom') {
            return (string)$spec['id'];
        }

        return $locales === array() ? $id : self::idFor(array(
            'name' => self::translatedName($spec, self::openLocale($locales)),
        ));
    }

    /**
     * The JSON value list for data-osc-depends-value, null when none is declared. Hex-escaped
     * so no "&" reaches osc_esc_html(), which leaves an entity alone and would change the string.
     *
     * @param array<string,mixed> $spec
     */
    private static function dependsJson(array $spec): ?string
    {
        if (!isset($spec['depends_value'])) {
            return null;
        }

        return (string)json_encode(
            array_values(array_map('strval', (array)$spec['depends_value'])),
            JSON_HEX_AMP | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
        );
    }

    /**
     * The hint as ready markup. A closure is for help known only when the form is drawn.
     *
     * @param array<string,mixed> $spec
     */
    private static function helpHtml(array $spec): string
    {
        $html = $spec['help_html'] ?? '';

        return (string)($html instanceof \Closure ? $html() : $html);
    }

    /**
     * A custom field's own render callback.
     *
     * @param array<string,mixed> $spec
     */
    private static function customRender(array $spec): void
    {
        if (isset($spec['render']) && is_callable($spec['render'])) {
            call_user_func($spec['render'], $spec);
        }
    }

    /**
     * The shared category picker for a category_modes field.
     *
     * @param array<string,mixed> $spec
     */
    private static function categoryModes(string $id, array $spec): void
    {
        Picker::categoryModes(array(
            'id'    => $id,
            'name'  => (string)($spec['name'] ?? ''),
            'modes' => $spec['modes'] ?? array(),
            'value' => self::valueOf($spec),
        ) + (isset($spec['categories']) ? array('categories' => $spec['categories']) : array()));
    }

    /**
     * Whether a translated field draws its tab strip. 'tabs' => false leaves it to the strip
     * of another field on the same locales: two strips can disagree.
     *
     * @param array<string,mixed>  $spec
     * @param array<string,string> $locales
     */
    private static function hasStrip(array $spec, array $locales): bool
    {
        return count($locales) > 1 && ($spec['tabs'] ?? true);
    }

    /** Whether a locale is the signed-in admin's own. */
    private static function isMine(string $code): bool
    {
        return $code === self::adminLocale() && defined('OC_ADMIN') && OC_ADMIN;
    }

    /**
     * One row per locale, site default first, each with the spec its control is drawn from.
     * Only the open locale's control is required in the browser, as a required control in a hidden panel blocks the submit.
     *
     * @param array<string,mixed>  $spec
     * @param array<string,string> $locales code => locale name
     *
     * @return list<array{code:string,name:string,panel_id:string,open:bool,mine:bool,error:string,note_html:string,spec:array<string,mixed>}>
     */
    private static function localeRows(string $id, array $spec, array $locales): array
    {
        $stored  = is_array($spec['value'] ?? null) ? $spec['value'] : array();
        $label   = (string)($spec['label'] ?? '');
        $labeled = count($locales) > 1 && $label !== '' && ($spec['layout'] ?? '') !== 'stacked';
        $locales = self::siteFirst($locales);
        $open    = self::openLocale($locales);
        $rows    = array();
        foreach ($locales as $code => $localeName) {
            $code         = (string)$code;
            $sub          = $spec;
            $sub['name']  = self::translatedName($spec, $code);
            $sub['value'] = (string)($stored[$code] ?? '');
            $sub['error'] = self::errorFor($spec, $code);
            unset($sub['id']);
            if ($labeled) {
                // Only the tab strip says which locale a control belongs to, and a tab is not
                // the control's label. A caller's own aria-label still wins.
                $sub['attrs'] = (array)($spec['attrs'] ?? array())
                    + array('aria-label' => $label . ' (' . $localeName . ')');
            }
            $sub['required'] = $code === $open && !empty($spec['required']);
            $rows[] = array(
                'code'      => $code,
                'name'      => (string)$localeName,
                'panel_id'  => self::localePanelId($id, $code),
                'open'      => $code === $open,
                'mine'      => self::isMine($code),
                'error'     => $sub['error'],
                'note_html' => (string)($spec['locale_notes'][$code] ?? ''),
                'spec'      => $sub,
            );
        }

        return $rows;
    }

    /**
     * The label above a stacked field, marked when the field is required.
     *
     * @param string              $id
     * @param array<string,mixed> $spec
     *
     * @return void
     */
    private static function stackedLabel($id, array $spec)
    {
        $type = $spec['type'] ?? 'text';
        if ($type === 'checkbox') {
            // It carries its own label beside the control; a second one above would say
            // the same thing twice.
            return;
        }
        $label = (string)($spec['label'] ?? '');
        if ($label === '' && empty($spec['label_html'])) {
            return;
        }

        $class = 'form-label' . (empty($spec['required']) ? '' : ' osc-field-required');
        $for   = self::labelFor($type, $id, $spec, array());
        $for   = $for === '' ? '' : ' for="' . osc_esc_html($for) . '"';
        echo '<label class="' . $class . '"' . $for . '>'
            . (empty($spec['label_html']) ? osc_esc_html($label) : $spec['label_html'])
            . '</label>';
    }

    /**
     * The control alone, without its row, label or hint. One escaping path and one width
     * decision for every field type.
     *
     * @param string              $type
     * @param string              $id
     * @param array<string,mixed> $spec
     *
     * @return void
     */
    public static function control($type, $id, array $spec)
    {
        $name  = (string)($spec['name'] ?? '');
        $value = self::valueOf($spec);
        $extra = self::extraAttrs($spec);
        $attrs = self::attrsString($extra);
        if (self::requiredAttr($type, $spec)) {
            $attrs .= ' required';
        }
        if (!empty($spec['disabled'])) {
            $attrs .= ' disabled';
        }
        // The control says it is wrong and points at the sentence saying why, so a screen
        // reader announces the message with the field.
        if ($type !== 'hidden' && self::errorFor($spec) !== '') {
            $attrs .= ' aria-invalid="true" aria-describedby="' . osc_esc_html(self::errorId($id)) . '"';
        }
        $secretSaved = self::secretSaved($type, $spec);
        $placeholder = self::placeholderFor($type, $spec);
        if ($placeholder !== null && $type !== 'select') {
            $attrs .= ' placeholder="' . osc_esc_html($placeholder) . '"';
        }
        $maxlength = self::maxlengthFor($type, $spec);
        if ($maxlength !== null) {
            $attrs .= ' maxlength="' . $maxlength . '"';
        }

        // A control the page drives from script and never submits has no name; emitting an
        // empty one would put it in the request as a blank key.
        $common = ' id="' . osc_esc_html($id) . '"'
            . ($name === '' ? '' : ' name="' . osc_esc_html($name) . '"');

        switch ($type) {
            case 'custom':
                self::customRender($spec);
                break;

            case 'category_modes':
                self::categoryModes($id, $spec);
                break;

            case 'select':
                echo '<select' . $common . ' class="' . self::cssClass($type, $spec) . '"' . $attrs . '>';
                if ($placeholder !== null) {
                    echo '<option value="">' . osc_esc_html($placeholder) . '</option>';
                }
                foreach (self::selectOptions($spec) as $option) {
                    if (isset($option['group'])) {
                        echo '<optgroup label="' . osc_esc_html($option['group']) . '">';
                        foreach ($option['options'] as $sub) {
                            echo self::option($sub);
                        }
                        echo '</optgroup>';
                        continue;
                    }
                    echo self::option($option);
                }
                echo '</select>';
                break;

            case 'textarea':
                echo '<textarea' . $common . ' class="' . self::cssClass($type, $spec) . '"'
                    . ' rows="' . (int)($spec['rows'] ?? 5) . '"' . $attrs . '>'
                    . osc_esc_html((string)$value) . '</textarea>';
                break;

            case 'richtext':
                // A textarea carrying its editor's configuration. One shared script mounts
                // every one of them, so no screen writes an editor setup of its own and
                // nothing has to find its editors by a name pattern. With no JavaScript it
                // is the textarea, and the markup in it still posts.
                echo '<textarea' . $common . ' class="' . self::cssClass($type, $spec) . '"'
                    . ' rows="' . (int)($spec['rows'] ?? 12) . '"'
                    . ' data-osc-richtext="' . osc_esc_html(self::richtextConfig($spec)) . '"'
                    . $attrs . '>' . osc_esc_html((string)$value) . '</textarea>';
                break;

            case 'radio':
                self::choices($id, $name, (string)$value, $spec);
                break;

            case 'color':
                echo '<input type="color"' . $common . ' class="' . self::cssClass($type, $spec) . '"'
                    . ' value="' . osc_esc_html((string)$value) . '"' . $attrs . ' />';
                break;

            case 'hidden':
                // The value a page's own script computes from the controls beside it. It is
                // collected, validated and stored like any other field; it is simply not one
                // the administrator types into.
                echo '<input type="hidden"' . $common . ' value="' . osc_esc_html((string)$value) . '"'
                    . $attrs . ' />';
                break;

            case 'file':
                // No value: a file input's value cannot be set, and a browser would refuse it.
                echo '<input type="file"' . $common . ' class="' . self::cssClass($type, $spec) . '"'
                    . $attrs . ' />';
                break;

            case 'image':
                echo '<div class="field-image">';
                if (!empty($spec['preview_url'])) {
                    echo '<img class="field-image-preview" src="' . osc_esc_html($spec['preview_url']) . '"'
                        . ' alt="' . osc_esc_html($spec['label'] ?? '') . '" />';
                }
                // The native file box is hidden behind a Choose image button, the look of the
                // widget image field; it stays focusable and posts as before.
                echo '<span class="field-image-pick"><input type="file"' . $common
                    . ' class="' . trim(self::cssClass('file', $spec) . ' visually-hidden field-image-input') . '"'
                    . ' accept="image/*"' . $attrs . ' />'
                    . '<label class="btn btn-secondary btn-sm field-image-choose" for="' . osc_esc_html($id) . '">'
                    . osc_esc_html(__('Choose image')) . '</label>'
                    . '<span class="field-image-name" aria-live="polite"></span></span>';
                if (self::imageKept($type, $spec)) {
                    echo '<label class="field-choice"><input type="checkbox"'
                        . ' id="' . osc_esc_html(self::removeId($id)) . '"'
                        . ' name="' . osc_esc_html(self::removeName($spec)) . '" value="1"'
                        . (!empty($spec['disabled']) ? ' disabled' : '') . ' />'
                        . '<span>' . osc_esc_html(__('Remove image')) . '</span></label>';
                }
                echo '</div>';
                break;

            case 'number':
                foreach (self::numberLimits($spec) as $key => $limit) {
                    if ($limit !== null) {
                        $attrs .= ' ' . $key . '="' . osc_esc_html($limit) . '"';
                    }
                }
                echo '<input type="number"' . $common . ' class="' . self::cssClass($type, $spec) . '"'
                    . ' value="' . osc_esc_html((string)$value) . '"' . $attrs . ' />';
                break;

            case 'secret':
                // A secret is never echoed into the DOM: the box is empty over a bullet
                // placeholder when one is saved, and a blank submission means "unchanged".
                echo '<input type="password"' . $common . ' class="' . self::cssClass($type, $spec) . '"'
                    . ' value=""' . (isset($extra['autocomplete']) ? '' : ' autocomplete="off"')
                    . ' spellcheck="false"'
                    . ($secretSaved ? ' placeholder="••••••••"' : '')
                    . $attrs . ' />';
                if (!empty($spec['reveal'])) {
                    echo '<button type="button" class="btn btn-sm btn-secondary" data-osc-reveal="'
                        . osc_esc_html($id) . '" aria-controls="' . osc_esc_html($id) . '"'
                        . ' aria-pressed="false" data-label-show="' . osc_esc_html(__('Show')) . '"'
                        . ' data-label-hide="' . osc_esc_html(__('Hide')) . '">'
                        . osc_esc_html(__('Show')) . '</button>';
                }
                if (self::secretRemovable($type, $spec)) {
                    $removeId = osc_esc_html(self::removeId($id));
                    echo '<span class="field-secret-remove"><input type="checkbox" class="btn-check" id="' . $removeId . '"'
                        . ' name="' . osc_esc_html(self::removeName($spec)) . '" value="1"'
                        . ' aria-describedby="' . $removeId . '-note"' . (empty($spec['disabled']) ? '' : ' disabled') . ' />'
                        . '<label class="btn btn-sm btn-secondary" for="' . $removeId . '">' . osc_esc_html(__('Remove key'))
                        . '<span class="visually-hidden">: ' . osc_esc_html((string)($spec['label'] ?? '')) . '</span></label>'
                        . '<span class="field-secret-note" id="' . $removeId . '-note">'
                        . osc_esc_html(__('This key is removed when you save.')) . '</span></span>';
                }
                break;

            default:
                // email/url/tel are text fields wearing a keyboard and a validator. Anything
                // else falls back to text rather than emitting a type the caller invented.
                echo '<input type="' . self::inputType($type) . '"' . $common
                    . ' class="' . self::cssClass($type, $spec) . '"'
                    . ' value="' . osc_esc_html((string)$value) . '"' . $attrs . ' />';
                break;
        }
    }

    /**
     * The locales a field expands over: what 'locales' carries when 'translate' is set on
     * a text, textarea or richtext field, and nothing otherwise. The caller supplies the
     * list -- core's declared settings page from osc_settings_field_locales(), a plugin
     * from whatever it already has -- so drawing a field never queries anything.
     *
     * @param array<string,mixed> $spec
     *
     * @return array<string,string> code => locale name
     */
    public static function localesFor(array $spec)
    {
        if (empty($spec['translate'])
            || !in_array($spec['type'] ?? 'text', self::TRANSLATED_TYPES, true)
            || empty($spec['locales'])
            || !is_array($spec['locales'])
        ) {
            return array();
        }

        return $spec['locales'];
    }

    /**
     * One control per locale, in the tab widget the rest of the admin's multilang editors
     * use. Each control is named for its locale -- the field name with the locale code
     * appended, or the pattern 'translate_name' gives -- which is the key the value is
     * stored under.
     *
     * One enabled locale gets no tabs: a single tab is a label pretending to be a choice.
     *
     * @param string               $id      the field's own id, which the panels are named from
     * @param array<string,mixed>  $spec
     * @param array<string,string> $locales code => locale name
     *
     * @return void
     */
    public static function translated($id, array $spec, array $locales)
    {
        $type    = $spec['type'] ?? 'text';
        $label   = (string)($spec['label'] ?? '');
        $tabs    = count($locales) > 1;
        $stacked = ($spec['layout'] ?? '') === 'stacked';
        $rows    = self::localeRows($id, $spec, $locales);

        echo '<div class="field-translate">';
        if (self::hasStrip($spec, $locales)) {
            $tabItems = array();
            foreach ($rows as $row) {
                // A locale whose control was rejected says so on its tab, so the error is
                // findable without opening every one of them.
                $tabItems[] = self::localeTab(
                    $row['panel_id'],
                    $row['name'],
                    $row['code'],
                    $row['open'] ? $row['code'] : '',
                    $row['error'] === '' ? '' : ' data-osc-tab-error title="' . osc_esc_html($row['error']) . '"'
                );
            }
            echo self::localeStrip($tabItems);
        }

        foreach ($rows as $row) {
            $sub = $row['spec'];
            if ($tabs) {
                echo '<div class="field-translate-panel" id="' . osc_esc_html($row['panel_id']) . '"'
                    . ($row['open'] ? '' : ' hidden') . '>';
                // Caller-built markup at the top of one locale's panel, already escaped.
                echo $row['note_html'];
            }
            $subId = self::idFor($sub);
            if ($stacked) {
                // The label belongs inside the panel: one label above the strip would name
                // whichever locale happens to be open.
                echo '<div class="osc-field">';
                $shown = $tabs && $label !== '' ? $label . ' (' . $row['name'] . ')' : $label;
                self::stackedLabel($subId, array('label' => $shown, 'required' => !empty($spec['required'])) + $sub);
            }
            self::control($type, $subId, $sub);
            self::errorText($subId, $sub);
            if ($stacked) {
                echo '</div>';
            }
            if ($tabs) {
                echo '</div>';
            }
        }
        echo '</div>';
    }

    /**
     * One locale's posted name: the pattern 'translate_name' gives, with %s standing for
     * the locale code, or the field name with the code appended when there is none.
     *
     * The pattern exists because a screen's posted names are a contract with whatever
     * already reads them -- title[en_US], en_US#s_title -- and adopting the shared field
     * must not change a single one of them.
     *
     * @param array<string,mixed> $spec
     * @param string              $code
     *
     * @return string
     */
    public static function translatedName(array $spec, $code)
    {
        $name = (string)($spec['name'] ?? '');
        if (empty($spec['translate_name'])) {
            return $name . $code;
        }

        return sprintf((string)$spec['translate_name'], $code);
    }

    /**
     * A field's error message: the one it was given, or the one its locale was given when
     * 'error' is a map keyed by locale code.
     *
     * @param array<string,mixed> $spec
     * @param string|null         $code
     *
     * @return string Empty when the field was not rejected
     */
    public static function errorFor(array $spec, $code = null)
    {
        $error = $spec['error'] ?? '';
        if (is_array($error)) {
            $error = $code === null ? '' : ($error[$code] ?? '');
        }

        return (string)$error;
    }

    /**
     * The sentence under a rejected control. Mandatory where there is an error: a red
     * border says something is wrong and never says what.
     *
     * @param string              $id
     * @param array<string,mixed> $spec
     *
     * @return void
     */
    public static function errorText($id, array $spec)
    {
        $error = self::errorFor($spec);
        if ($error === '') {
            return;
        }

        echo '<p class="field-error' . \AdminThemes::getInstance()->classFor('error') . '" id="' . osc_esc_html($id . '-error') . '">'
            . osc_esc_html($error) . '</p>';
    }

    /**
     * One <option> from a selectOptions() entry.
     *
     * @param array{value:string,label:string,selected:bool} $option
     */
    private static function option(array $option): string
    {
        return '<option value="' . osc_esc_html($option['value']) . '"' . ($option['selected'] ? ' selected' : '') . '>'
            . osc_esc_html($option['label']) . '</option>';
    }

    /**
     * The editor configuration a richtext field carries, as JSON for its data attribute.
     * Built here rather than in the browser so the toolbar presets stay in one place and a
     * plugin's tinymce_config filter still reaches them.
     *
     * @param array<string,mixed> $spec
     *
     * @return string
     */
    public static function richtextConfig(array $spec)
    {
        $overrides = (array)($spec['config'] ?? array());
        if (!empty($spec['height'])) {
            $overrides['height'] = (int)$spec['height'];
        }
        if (!empty($spec['media'])) {
            // The library picker and the paste/drop upload are the script's to wire, since
            // both are callbacks; what it cannot invent is the signed endpoint.
            $overrides['osc_media']         = true;
            $overrides['osc_upload_url']    = (string)($spec['upload_url'] ?? '');
            $overrides['osc_image_label']   = __('Image');
            $overrides['osc_wrap_labels']   = array(
                'left'   => __('Wrap text, picture on the left'),
                'right'  => __('Wrap text, picture on the right'),
                'center' => __('Centre the picture, no wrap'),
                'none'   => __('No alignment'),
            );
        }

        if (!function_exists('osc_tinymce_config')) {
            return (string)json_encode($overrides);
        }
        $config = osc_tinymce_config((string)($spec['preset'] ?? 'basic'), $overrides);

        return is_string($config) ? $config : '{}';
    }

    /**
     * One tab of a locale strip. The site's default language opens by default, and the
     * admin's own language tab carries a marker saying so.
     *
     * @param string      $panel   the id of the panel the tab shows
     * @param string      $label   the locale's name
     * @param string      $code    the locale's code
     * @param string|null $current the locale that opens first; the site default (else the admin's own) by default
     * @param string      $attrs   extra attributes for the <li>, already escaped
     *
     * @return string
     */
    public static function localeTab($panel, $label, $code, $current = null, $attrs = '')
    {
        $site    = self::siteLocale();
        $current = $current ?? ($site !== '' ? $site : self::adminLocale());
        $opens   = (string)$code === (string)$current;
        $marker  = '';
        if (self::isMine((string)$code)) {
            $attrs  .= ' data-osc-tab-mine title="' . osc_esc_html(__('Your admin language')) . '"';
            $marker = ' <span class="visually-hidden">(' . osc_esc_html(__('Your admin language')) . ')</span>';
        }

        return '<li role="presentation"' . ($opens ? ' class="ui-tabs-active ui-state-active"' : '') . $attrs . '>'
            . '<a href="#' . osc_esc_html($panel) . '">' . osc_esc_html($label) . $marker . '</a></li>';
    }

    /**
     * The tab strip around localeTab() items: the one wrapper every language switcher shares.
     *
     * @param array<int,string>   $tabs localeTab() strings; none prints no list
     * @param array<string,mixed> $opts 'id', 'class' (default "ui-osc-tabs osc-tab"),
     *                                  'panels' (markup inside the wrapper, after the list)
     */
    public static function localeStrip(array $tabs, array $opts = array()): string
    {
        return '<div' . self::attrsString(array(
            'id'    => ($opts['id'] ?? '') ?: null,
            'class' => $opts['class'] ?? 'ui-osc-tabs osc-tab',
        )) . '>' . ($tabs !== array() ? '<ul>' . implode('', $tabs) . '</ul>' : '')
            . ($opts['panels'] ?? '') . '</div>';
    }

    /**
     * A locale strip with one panel per site language; $panel echoes one panel's body.
     *
     * @param string                              $prefix panel id prefix; the locale code is appended
     * @param callable(array<string,mixed>): void $panel  takes the locale row
     * @param array<string,mixed>                 $opts   as localeStrip()
     */
    public static function localeTabs(string $prefix, callable $panel, array $opts = array()): string
    {
        $locales = self::siteLocales();
        $open    = self::openLocaleOf($locales);
        $tabs    = array();
        ob_start();
        foreach ($locales as $locale) {
            $code   = (string)$locale['pk_c_code'];
            $tabs[] = self::localeTab($prefix . $code, $locale['s_name'], $code, $open);
            echo '<div id="' . osc_esc_html($prefix . $code) . '" role="tabpanel"' . ($code === $open ? '' : ' hidden') . '>';
            $panel($locale);
            echo '</div>';
        }
        $opts['panels'] = ob_get_clean();

        return self::localeStrip($tabs, $opts);
    }

    /**
     * The locale a translated field opens on: the site's default when the field offers it,
     * else the admin's own, else the first one.
     *
     * @param array<string,string> $locales code => locale name
     *
     * @return string
     */
    public static function openLocale(array $locales)
    {
        foreach (array(self::siteLocale(), self::adminLocale()) as $code) {
            if ($code !== '' && array_key_exists($code, $locales)) {
                return $code;
            }
        }

        return (string)array_key_first($locales);
    }

    /** openLocale() for a list of locale rows (with 'pk_c_code' and 's_name'). */
    public static function openLocaleOf(array $localeRows): string
    {
        return self::openLocale(array_column($localeRows, 's_name', 'pk_c_code'));
    }

    /** The text fields offLocales() reads for each record type; the editor and its save path both use them. */
    public const LISTING_TEXT = array('s_title', 's_description');

    public const PAGE_TEXT = array('s_title', 's_text');

    public const CATEGORY_TEXT = array('s_name', 's_description');

    /** The languages on for the website, site default first. */
    public static function siteLocales(): array
    {
        return self::siteFirst(osc_get_locales());
    }

    /**
     * The languages that are off on the site but hold a record's text. The website still
     * shows that text when the visitor's language has none, so an editor offers it too.
     *
     * @param array<string,mixed> $texts  locale code => that locale's stored row
     * @param array<int,string>   $fields the row's text fields
     * @param array<int,array<string,mixed>>|null $on the languages on, as locale rows; the site's when null
     *
     * @return array<string,string> locale code => locale name
     */
    public static function offLocales(array $texts, array $fields, ?array $on = null): array
    {
        $on  = array_flip(array_map('strval', array_column($on ?? self::siteLocales(), 'pk_c_code')));
        $off = array();
        foreach ($texts as $code => $row) {
            $code = (string)$code;
            if (isset($on[$code]) || !is_array($row)) {
                continue;
            }
            $text = '';
            foreach ($fields as $field) {
                $text .= (string)($row[$field] ?? '');
            }
            if (trim(\mindstellar\utility\Sanitize::stripTags($text, '<img>')) === '') {
                continue;
            }
            $found      = \OSCLocale::getInstance()->findByCode($code);
            $off[$code] = (string)($found[0]['s_name'] ?? $code);
        }

        return $off;
    }

    /**
     * Tab labels and panel notes for offLocales(): each is marked off and its panel gets a
     * note with a button that copies its controls into the main language.
     *
     * @param array<string,string> $locales code => name of the languages on, main language first
     * @param array<string,string> $off     from offLocales()
     * @param array<int,string>    $names   each control's posted name, %s standing for the code
     *
     * @return array{0:array<string,string>,1:array<string,string>} every label by code, and the notes by code
     */
    public static function offLocaleTabs(array $locales, array $off, array $names): array
    {
        $main  = (string)array_key_first($locales);
        $notes = array();
        foreach ($off as $code => $name) {
            $locales[$code] = sprintf(__('%s · off'), $name);
            $pairs          = array();
            foreach ($names as $pattern) {
                $pairs[] = array(sprintf($pattern, $code), sprintf($pattern, $main));
            }
            $notes[$code] = '<p class="form-text osc-off-locale">'
                . osc_esc_html(__('This language is off on the site. Visitors see this text when their language has none.'))
                . ' <button type="button" class="btn btn-dim btn-sm" data-osc-copy="' . osc_esc_html((string)json_encode($pairs)) . '">'
                . osc_esc_html(sprintf(__('Copy to %s'), $locales[$main] ?? $main)) . '</button></p>';
        }

        return array($locales, $notes);
    }

    /**
     * A locale list with the site's default language first and the rest in their order.
     * Takes a code => name map or a list of locale rows (with 'pk_c_code').
     *
     * @param array<int|string,mixed> $locales
     *
     * @return array<int|string,mixed>
     */
    public static function siteFirst(array $locales)
    {
        $site  = self::siteLocale();
        $first = array();
        $rest  = array();
        foreach ($locales as $key => $value) {
            $code = is_array($value) ? (string)($value['pk_c_code'] ?? $key) : (string)$key;
            if ($site !== '' && $code === $site) {
                $first[$key] = $value;
            } else {
                $rest[$key] = $value;
            }
        }
        if (array_is_list($locales)) {
            return array_merge($first, $rest);
        }

        return $first + $rest;
    }

    /** The site's default language, or '' when unknown. */
    private static function siteLocale()
    {
        return function_exists('osc_language') ? (string)osc_language() : '';
    }

    /** The admin's own language, or '' outside the admin. */
    private static function adminLocale()
    {
        return function_exists('osc_current_admin_locale') ? (string)osc_current_admin_locale() : '';
    }

    /**
     * The id of one locale's panel. Kept off the control's own id: they sit on different
     * elements and an id used twice is a tab that focuses the wrong thing.
     *
     * @param string $id
     * @param string $code
     *
     * @return string
     */
    public static function localePanelId($id, $code)
    {
        return $id . '-' . preg_replace('/[^A-Za-z0-9_-]+/', '-', (string)$code);
    }

    /**
     * The option list of a radio group. Each option is its own label wrapping its own
     * control, so the whole line is a hit target and no id can drift from its label.
     *
     * @param string              $id
     * @param string              $name
     * @param string              $value
     * @param array<string,mixed> $spec
     *
     * @return void
     */
    public static function choices($id, $name, $value, array $spec)
    {
        $label = (string)($spec['label'] ?? '');
        echo '<div class="field-choices"'
            . ($label === '' ? '' : ' role="group" aria-label="' . osc_esc_html($label) . '"')
            . '>';

        foreach (self::radioOptions((string)$id, (string)$value, $spec) as $option) {
            echo '<label class="field-choice">'
                . '<input type="radio" id="' . osc_esc_html($option['id']) . '"'
                . ' name="' . osc_esc_html($name) . '" value="' . osc_esc_html($option['value']) . '"'
                . ($option['checked'] ? ' checked' : '')
                . ($option['disabled'] ? ' disabled' : '') . ' />'
                . '<span>' . osc_esc_html($option['label']) . '</span>'
                . $option['custom_html']
                . '</label>';
        }
        echo '</div>';
    }

    /**
     * The width class a field gets. Width follows the field's meaning, not the page it
     * happens to sit on; 'width' overrides it when a screen genuinely needs something else.
     *
     * @param string              $type
     * @param array<string,mixed> $spec
     *
     * @return string
     */
    public static function cssClass($type, array $spec)
    {
        $byType = array(
            'number'   => 'field-num',
            'select'   => 'field-select',
            'secret'   => 'field-key',
            'textarea' => 'field-text',
            'richtext' => '',
            'color'    => 'field-color',
            'file'     => '',
        );

        $width = isset($spec['width'])
            ? (self::WIDTHS[$spec['width']] ?? '')
            : ($byType[$type] ?? 'field-text');

        // input-text is what the admin styles a text control with; a select, a colour well and
        // a file picker are not text controls and the class would fight their own sizing.
        $classes = in_array($type, array('select', 'color', 'file'), true) ? array() : array('input-text');

        // field-select is a select's appearance, not just its width, so it stays on even when
        // the caller asks for a different width -- the width classes carry !important and win
        // that part on their own.
        $input = trim(\AdminThemes::getInstance()->classFor('input'));
        if ($input !== '' && !in_array($type, ['color', 'file', 'richtext'], true)) {
            $classes[] = $input;
        }
        if ($type === 'select' && $width !== 'field-select') {
            $classes[] = 'field-select';
        }
        if ($width !== '') {
            $classes[] = $width;
        }
        if ($type === 'textarea' && !empty($spec['monospace'])) {
            $classes[] = 'field-mono';
        }
        if (!empty($spec['class'])) {
            $classes[] = $spec['class'];
        }

        return osc_esc_html(implode(' ', $classes));
    }

    /**
     * The hint under a field, in the same help-box the admin already uses.
     *
     * @param array<string,mixed> $spec
     *
     * @return void
     */
    public static function help(array $spec)
    {
        // 'help_tone' => 'warning' makes it a caution: warning ink and icon, same box.
        $warn  = ($spec['help_tone'] ?? '') === 'warning';
        $class = 'help-box' . ($warn ? ' help-box--warning' : \AdminThemes::getInstance()->classFor('hint'));
        $icon  = $warn ? '<i class="bi bi-exclamation-triangle" aria-hidden="true"></i> ' : '';
        $html = self::helpHtml($spec);
        if (!empty($html)) {
            echo '<div class="' . $class . '">' . $icon . $html . '</div>';
        } elseif (!empty($spec['help'])) {
            echo '<div class="' . $class . '">' . $icon . osc_esc_html((string)$spec['help']) . '</div>';
        }
    }

    /**
     * A field's DOM id: its own, or one derived from its name so the label is clickable
     * without every caller having to invent one.
     *
     * @param array<string,mixed> $spec
     *
     * @return string
     */
    public static function idFor(array $spec)
    {
        if (!empty($spec['id'])) {
            return (string)$spec['id'];
        }

        $name = (string)($spec['name'] ?? '');

        return $name === '' ? '' : 'field-' . preg_replace('/[^A-Za-z0-9_-]+/', '-', $name);
    }

    /**
     * The id a link to this field points at: its control, the first choice of a radio list, or the
     * open language's box. A field with no control of its own names one on the page as `link_id`.
     *
     * @param array<string,mixed> $spec
     *
     * @return string '' when the page has nothing to point at
     */
    public static function linkId(array $spec): string
    {
        if (isset($spec['link_id'])) {
            return (string)$spec['link_id'];
        }
        $type = (string)($spec['type'] ?? 'text');
        if ($type === 'hidden') {
            return '';
        }
        if ($type === 'radio') {
            return (string)(self::radioOptions(self::idFor($spec), '', $spec)[0]['id'] ?? '');
        }

        return self::labelFor($type, self::idFor($spec), $spec, self::localesFor($spec));
    }

    /**
     * Extra attributes as an escaped string. A value of true renders the attribute alone
     * (`readonly`), false and null drop it.
     *
     * @param array<string,mixed> $attrs name => value; true renders bare, false and null drop
     *
     * @return string
     */
    public static function attrsString(array $attrs)
    {
        $out = '';
        foreach ($attrs as $name => $value) {
            if ($value === false || $value === null) {
                continue;
            }
            $out .= $value === true
                ? ' ' . osc_esc_html($name)
                : ' ' . osc_esc_html($name) . '="' . osc_esc_html($value) . '"';
        }

        return $out;
    }
}
