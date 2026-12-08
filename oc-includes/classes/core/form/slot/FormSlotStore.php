<?php

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace mindstellar\form\slot;

use mindstellar\fields\FieldTypeRegistry;
use mindstellar\location\PlaceField;
use mindstellar\utility\Sanitize;

/**
 * Where a slot's admin-typed words live: one preference row per slot, "form_slot_<id>",
 * holding {"v":1,"order":["<name>",…],"fields":{"<name>":{"mode":"optional","level":"city","min":1,"locale":{"en_US":{"label":"","help":"","placeholder":""}}}}}.
 * Every write goes through write(), which also keeps the field's old preferences equal.
 */
final class FormSlotStore
{
    private const MAX = array('label' => 100, 'help' => 300, 'placeholder' => 100);

    /**
     * The words of one field in one locale. Each falls back to the site language, else ''.
     *
     * @return array{label:string,help:string,placeholder:string}
     */
    public function words(string $slot, string $field, string $locale): array
    {
        $locales = $this->saved($slot, $field)['locale'] ?? array();
        $site    = (string) osc_language();
        $out     = array();
        foreach (FormSlotRegistry::WORDS as $word) {
            $out[$word] = (string) (($locales[$locale][$word] ?? '') ?: ($locales[$site][$word] ?? ''));
        }

        return $out;
    }

    /** The label a field shows: the saved one, else the declared one. */
    public function label(string $slot, string $field, string $locale): string
    {
        return $this->words($slot, $field, $locale)['label']
            ?: (string) (FormSlotRegistry::getInstance()->field($slot, $field)['label'] ?? '');
    }

    /**
     * What an admin saved for one field, with no fallbacks: mode, width, class, level, min and
     * locale (locale code => word => text), each only when saved.
     *
     * @return array<string,mixed>
     */
    public function saved(string $slot, string $field): array
    {
        return $this->load($slot)['fields'][$field] ?? array();
    }

    /**
     * How a field is shown: required, optional or off. The saved one, else the old preferences' one, else the declared default.
     * Before the slot is declared (the CLI and cron fire no init) the saved one still answers.
     */
    public function mode(string $slot, string $field): string
    {
        $declared = FormSlotRegistry::getInstance()->field($slot, $field);
        $saved    = $this->current($slot, $field)['mode'] ?? null;

        return in_array($saved, $declared['modes'] ?? FormSlotRegistry::MODES, true) ? (string) $saved : (string) ($declared['default'] ?? 'optional');
    }

    /**
     * What a field is set to: its mode, width and class, plus level and min when it declares them. With no
     * saved level the last declared one (the most asked) applies.
     *
     * @return array<string,mixed>
     */
    public function rules(string $slot, string $field): array
    {
        $declared = FormSlotRegistry::getInstance()->field($slot, $field);
        $saved    = $this->current($slot, $field);
        $rules    = array(
            'mode'  => $this->mode($slot, $field),
            'width' => FieldTypeRegistry::width($saved['width'] ?? $declared['width'] ?? null),
            'class' => (string) ($saved['class'] ?? $declared['class'] ?? ''),
        );
        if (isset($declared['levels'])) {
            $level          = $saved['level'] ?? null;
            $rules['level'] = is_string($level) && isset($declared['levels'][$level]) ? $level : array_key_last($declared['levels']);
        }
        if (isset($declared['min'])) {
            $rules['min'] = max(1, (int) ($saved['min'] ?? $declared['min']));
        }
        if (!empty($declared['place'])) {
            $rules['place_style'] = PlaceField::style((string) ($saved['place_style'] ?? ''));
            $rules['from_list']   = (string) ($saved['from_list'] ?? '0');
        }

        return $rules;
    }

    /** The small line under a field's name in the card, from its rules. */
    public function sub(string $slot, string $field): string
    {
        $sub = FormSlotRegistry::getInstance()->field($slot, $field)['sub'] ?? null;

        return $sub === null ? '' : (string) $sub($this->rules($slot, $field));
    }

    /**
     * Save a field's mode, level or min, and its words when given, in one write. Nothing is
     * saved unless every given rule is allowed.
     *
     * @param array<string,mixed>                     $rules mode, width and class ('' resets either), and level, min, place_style or from_list for a field that declares them
     * @param array<string,array<string,mixed>>|null $words locale code => word => text; null keeps the saved words
     *
     * @return string|null null when saved, else why it was refused
     */
    public function saveRules(string $slot, string $field, array $rules, ?array $words = null): ?string
    {
        $declared = FormSlotRegistry::getInstance()->field($slot, $field);
        if ($declared === null) {
            return 'This field does not exist.';
        }
        $row    = $this->load($slot);
        $entry  = $row['fields'][$field] ?? array();
        $layout = FieldTypeRegistry::layoutRules((string) ($rules['width'] ?? ''), (string) ($rules['class'] ?? ''));
        if ($layout['width'] === '' && ($rules['width'] ?? '') !== '') {
            return 'This field cannot be set that way.';
        }
        foreach (array_intersect_key($layout, $rules) as $name => $value) {
            if ($value === '') {
                unset($entry[$name]);
            } else {
                $entry[$name] = $value;
            }
        }
        $declares = $this->rules($slot, $field);
        foreach (array_diff_key($rules, $layout) as $name => $value) {
            $min  = filter_var($value, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1, 'max_range' => 100)));
            $fits = array_key_exists($name, $declares) && match ($name) {
                'mode'        => in_array($value, $declared['modes'], true),
                'level'       => is_string($value) && isset($declared['levels'][$value]),
                'min'         => $min !== false,
                'place_style' => is_string($value) && PlaceField::style($value) === $value,
                'from_list'   => in_array($value, array('0', '1'), true),
                default       => false,
            };
            if (!$fits) {
                return $name === 'min' && isset($declared['min']) ? __('The minimum must be a number from 1 to 100.') : 'This field cannot be set that way.';
            }
            $entry[$name] = $name === 'min' ? $min : $value;
        }
        if ($words !== null) {
            $clean = $this->cleanWords($declared['words'], $words);
            if ($clean === array()) {
                unset($entry['locale']);
            } else {
                $entry['locale'] = $clean;
            }
        }

        if ($entry === array()) {
            unset($row['fields'][$field]);
        } else {
            $row['fields'][$field] = $entry;
        }

        return $this->write($slot, $row, $field) ? null : __('Could not save.');
    }

    /**
     * Save a field's words only; its rules stay as they are.
     *
     * @param array<string,array<string,mixed>> $words locale code => word => text
     *
     * @return string|null null when saved, else why it was refused
     */
    public function saveWords(string $slot, string $field, array $words): ?string
    {
        return $this->saveRules($slot, $field, array(), $words);
    }

    /**
     * The field names by group, in the order the form shows them: the saved order for names still
     * declared, then newly declared ones. No saved order = declared order.
     *
     * @return array<string,string[]> group => names
     */
    public function orderByGroup(string $slot): array
    {
        $spec   = FormSlotRegistry::getInstance()->get($slot) ?? array('groups' => array(), 'fields' => array());
        $saved  = array_filter((array) ($this->load($slot)['order'] ?? array()), fn ($name): bool => is_string($name) && isset($spec['fields'][$name]));
        $groups = array_fill_keys(array_keys($spec['groups']), array());
        foreach (array_unique(array_merge($saved, array_keys($spec['fields']))) as $name) {
            $groups[$spec['fields'][$name]['group']][] = $name;
        }

        return $groups;
    }

    /**
     * The field names in the order the form shows them, group after group.
     *
     * @return string[]
     */
    public function order(string $slot): array
    {
        return array_merge(...array_values($this->orderByGroup($slot)));
    }

    /**
     * Save the order. Refused unless it names every declared field once and keeps each group's
     * fields together, in the declared group order.
     *
     * @param string[] $names
     *
     * @return string|null null when saved, else why it was refused
     */
    public function saveOrder(string $slot, array $names): ?string
    {
        $groupOf = array();
        foreach ($this->orderByGroup($slot) as $group => $list) {
            $groupOf += array_fill_keys($list, $group);
        }
        $names  = array_values($names);
        $sorted = $names;
        $known  = array_keys($groupOf);
        sort($sorted);
        sort($known);
        $groups = array_map(fn (string $name): string => $groupOf[$name] ?? '', $names);
        if ($known === array() || $sorted !== $known || $groups !== array_values($groupOf)) {
            return __('The order could not be saved. Reload and try again.');
        }
        $row          = $this->load($slot);
        $row['order'] = $names;

        return $this->write($slot, $row) ? null : __('Could not save.');
    }

    /**
     * What a client needs to print one field: its words in a locale (placeholder null when the
     * field takes none) and its rules.
     *
     * @return array<string,mixed>
     */
    public function describe(string $slot, string $field, string $locale): array
    {
        $words = $this->words($slot, $field, $locale);

        return array(
            'name'        => $field,
            'label'       => $this->label($slot, $field, $locale),
            'help'        => $words['help'],
            'placeholder' => in_array('placeholder', FormSlotRegistry::getInstance()->field($slot, $field)['words'] ?? array(), true) ? $words['placeholder'] : null,
        ) + $this->rules($slot, $field);
    }

    /**
     * Plain text of the supported words, in the site's languages, cut to their caps.
     *
     * @param string[]                            $supported
     * @param array<string,array<string,mixed>> $wordsByLocale
     *
     * @return array<string,array<string,string>>
     */
    private function cleanWords(array $supported, array $wordsByLocale): array
    {
        $enabled = array_column(osc_get_locales(), 'pk_c_code');
        $clean   = array();
        foreach ($wordsByLocale as $locale => $words) {
            if (!in_array((string) $locale, $enabled, true) || !is_array($words)) {
                continue;
            }
            foreach ($supported as $word) {
                $text = is_string($words[$word] ?? null) ? html_entity_decode((string) osc_sanitize_text($words[$word]), ENT_QUOTES) : '';
                $text = trim((string) preg_replace('/\s+/u', ' ', Sanitize::stripTags($text)));
                if ($text !== '') {
                    $clean[(string) $locale][$word] = mb_substr($text, 0, self::MAX[$word]);
                }
            }
        }

        return $clean;
    }

    /**
     * The one place a slot is saved: the row, then the changed field's old preferences. Core no longer
     * reads them; they are kept for plugins that do, and for sites that have not saved a rule yet.
     *
     * @param array<string,mixed> $row   the whole slot row
     * @param string|null         $field the field whose rules changed, if any
     */
    private function write(string $slot, array $row, ?string $field = null): bool
    {
        $row['v'] = 1;
        if (!osc_set_preference('form_slot_' . $slot, (string) json_encode($row, JSON_UNESCAPED_UNICODE))) {
            return false;
        }

        $legacy = $field === null ? null : FormSlotRegistry::getInstance()->field($slot, $field)['legacy'] ?? null;
        if ($legacy !== null && array_intersect(array('mode', 'level', 'min', 'place_style', 'from_list'), array_keys($row['fields'][$field] ?? array())) !== array()) {
            foreach ($legacy($this->rules($slot, $field)) as $key => $value) {
                osc_set_preference($key, (string) $value);
            }
        }

        return true;
    }

    /**
     * What an admin saved for one field, each rule not saved yet read from the slot's old preferences.
     *
     * @return array<string,mixed>
     */
    private function current(string $slot, string $field): array
    {
        $old = FormSlotRegistry::getInstance()->get($slot)['old'] ?? null;

        return ($this->load($slot)['fields'][$field] ?? array()) + ($old === null ? array() : ($old()[$field] ?? array()));
    }

    /**
     * The decoded row, decoded once per request for each saved value.
     *
     * @return array<string,mixed>
     */
    private function load(string $slot): array
    {
        static $rows = array();
        $raw = (string) osc_get_preference('form_slot_' . $slot);
        if (!isset($rows[$slot]) || $rows[$slot][0] !== $raw) {
            $row          = json_decode($raw, true);
            $rows[$slot] = array($raw, is_array($row) ? $row : array('v' => 1, 'fields' => array()));
        }

        return $rows[$slot][1];
    }
}
