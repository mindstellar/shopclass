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

namespace mindstellar\form;

use mindstellar\fields\FieldTypeRegistry;
use mindstellar\utility\Sanitize;

/**
 * Where a form's admin-typed words live: one preference row per form, "form_<id>",
 * holding {"v":1,"order":["<name>",…],"groups":["<group>",…],"fields":{"<name>":{"mode":"optional","level":"city","min":1,"locale":{"en_US":{"label":"","help":"","placeholder":""}}}}}.
 * Every write goes through write(), which also keeps the field's old preferences equal.
 */
final class FormSettings
{
    /** The highest minimum a field can ask for; the lowest is 1. */
    public const MIN_LIMIT = 100;

    private const MAX = array('label' => 100, 'help' => 300, 'placeholder' => 100);

    /**
     * The words of one field in one locale. Each falls back to the site language, else ''.
     *
     * @return array{label:string,help:string,placeholder:string}
     */
    public function words(string $form, string $field, string $locale): array
    {
        $locales = $this->saved($form, $field)['locale'] ?? array();
        $site    = (string) osc_language();
        $out     = array();
        foreach (FormRegistry::WORDS as $word) {
            $out[$word] = (string) (($locales[$locale][$word] ?? '') ?: ($locales[$site][$word] ?? ''));
        }

        return $out;
    }

    /** The label a field shows: the saved one, else the declared one. */
    public function label(string $form, string $field, string $locale): string
    {
        return $this->words($form, $field, $locale)['label']
            ?: (string) (FormRegistry::getInstance()->field($form, $field)['label'] ?? '');
    }

    /**
     * What an admin saved for one field, with no fallbacks: mode, width, class, level, min, choices and
     * locale (locale code => word => text), each only when saved.
     *
     * @return array<string,mixed>
     */
    public function saved(string $form, string $field): array
    {
        return $this->load($form)['fields'][$field] ?? array();
    }

    /**
     * How a field is shown: required, optional or off. The saved one, else the old preferences' one, else the declared default.
     * Before the form is declared (the CLI and cron fire no init) the saved one still answers.
     */
    public function mode(string $form, string $field): string
    {
        $declared = FormRegistry::getInstance()->field($form, $field);
        $saved    = $this->current($form, $field)['mode'] ?? null;

        return in_array($saved, $declared['modes'] ?? FormRegistry::MODES, true) ? (string) $saved : (string) ($declared['default'] ?? 'optional');
    }

    /**
     * What a field is set to: its mode, width and class, plus level, min and choices when it declares them.
     * With no saved level the last declared one (the most asked) applies.
     *
     * @return array<string,mixed>
     */
    public function rules(string $form, string $field): array
    {
        $declared = FormRegistry::getInstance()->field($form, $field);
        $saved    = $this->current($form, $field);
        $rules    = array(
            'mode'  => $this->mode($form, $field),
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
        foreach ($declared['choices'] ?? array() as $name => $allowed) {
            $rules[$name] = in_array($saved[$name] ?? null, $allowed, true) ? $saved[$name] : $allowed[0];
        }

        return $rules;
    }

    /** The small line under a field's name in the card, from its rules. */
    public function sub(string $form, string $field): string
    {
        $sub = FormRegistry::getInstance()->field($form, $field)['sub'] ?? null;

        return $sub === null ? '' : (string) $sub($this->rules($form, $field));
    }

    /**
     * Save a field's mode, level or min, and its words when given, in one write. Nothing is
     * saved unless every given rule is allowed.
     *
     * @param array<string,mixed>                     $rules mode, width and class ('' resets either), and level, min or a choice for a field that declares it
     * @param array<string,array<string,mixed>>|null $words locale code => word => text; null keeps the saved words
     *
     * @return string|null null when saved, else why it was refused
     */
    public function saveRules(string $form, string $field, array $rules, ?array $words = null): ?string
    {
        $declared = FormRegistry::getInstance()->field($form, $field);
        if ($declared === null) {
            return 'This field does not exist.';
        }
        $row    = $this->load($form);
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
        $declares = $this->rules($form, $field);
        foreach (array_diff_key($rules, $layout) as $name => $value) {
            $min  = filter_var($value, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1, 'max_range' => self::MIN_LIMIT)));
            $fits = array_key_exists($name, $declares) && match ($name) {
                'mode'  => in_array($value, $declared['modes'], true),
                'level' => is_string($value) && isset($declared['levels'][$value]),
                'min'   => $min !== false,
                default => in_array($value, $declared['choices'][$name] ?? array(), true),
            };
            if (!$fits) {
                return $name === 'min' && isset($declared['min']) ? sprintf(__('The minimum must be a number from 1 to %d.'), self::MIN_LIMIT) : 'This field cannot be set that way.';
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

        return $this->write($form, $row, $field) ? null : __('Could not save.');
    }

    /**
     * The field names by group, in the order the form shows them: the saved order for groups and names
     * still declared, then newly declared ones. No saved order = declared order.
     *
     * @return array<string,string[]> group => names
     */
    public function orderByGroup(string $form): array
    {
        $spec   = FormRegistry::getInstance()->get($form) ?? array('groups' => array(), 'fields' => array());
        $saved  = array_filter((array) ($this->load($form)['order'] ?? array()), fn ($name): bool => is_string($name) && isset($spec['fields'][$name]));
        $moved  = array_filter((array) ($this->load($form)['groups'] ?? array()), fn ($group): bool => is_string($group) && isset($spec['groups'][$group]));
        $groups = array_fill_keys(array_merge($moved, array_keys($spec['groups'])), array());
        foreach (array_unique(array_merge($saved, array_keys($spec['fields']))) as $name) {
            $groups[$spec['fields'][$name]['group']][] = $name;
        }

        return $groups;
    }

    /**
     * orderByGroup() with the form's slot in it: the place where the site's own fields print. Until an
     * admin moves it, it follows the field the form declares for it.
     *
     * @return array<string,string[]> group => names
     */
    public function layout(string $form): array
    {
        $groups = $this->orderByGroup($form);
        $slot   = FormRegistry::getInstance()->get($form)['slot'] ?? null;
        if ($slot === null || $groups === array()) {
            return $groups;
        }
        $saved = array_values(array_filter((array) ($this->load($form)['order'] ?? array()), 'is_string'));
        $at    = array_search($slot['name'], $saved, true);
        $after = $slot['after'];
        if ($at !== false) {
            $before = array_intersect(array_slice($saved, 0, $at), $this->order($form));
            $after  = end($before);
        }
        foreach ($groups as $group => $names) {
            $index = $after === false ? 0 : array_search($after, $names, true);
            if ($index !== false) {
                array_splice($groups[$group], $after === false ? 0 : $index + 1, 0, array($slot['name']));
                break;
            }
        }

        return $groups;
    }

    /**
     * The field names in the order the form shows them, group after group.
     *
     * @return string[]
     */
    public function order(string $form): array
    {
        return array_merge(...array_values($this->orderByGroup($form)));
    }

    /**
     * Save the order of the fields, the groups and the slot. Refused unless it names every declared
     * field once and keeps each group's fields together. The slot may be anywhere, or left out.
     *
     * @param string[] $names
     *
     * @return string|null null when saved, else why it was refused
     */
    public function saveOrder(string $form, array $names): ?string
    {
        $spec   = FormRegistry::getInstance()->get($form) ?? array('fields' => array());
        $names  = array_values($names);
        $slots  = isset($spec['slot']) ? array_keys($names, $spec['slot']['name'], true) : array();
        $fields = array_values(array_diff_key($names, array_flip(array_slice($slots, 0, 1))));
        $sorted = $fields;
        $known  = array_keys($spec['fields']);
        sort($sorted);
        sort($known);
        if ($known === array() || $sorted !== $known) {
            return __('The order could not be saved. Reload and try again.');
        }
        $groups = array();
        foreach ($fields as $name) {
            $group = $spec['fields'][$name]['group'];
            if (end($groups) !== $group) {
                $groups[] = $group;
            }
        }
        if ($groups !== array_unique($groups)) {
            return __('The order could not be saved. Reload and try again.');
        }
        $row           = $this->load($form);
        $row['order']  = $names;
        $row['groups'] = $groups;

        return $this->write($form, $row) ? null : __('Could not save.');
    }

    /**
     * What a client needs to print one field: its words in a locale (placeholder null when the
     * field takes none) and its rules.
     *
     * @return array<string,mixed>
     */
    public function describe(string $form, string $field, string $locale): array
    {
        $words = $this->words($form, $field, $locale);

        return array(
            'name'        => $field,
            'label'       => $this->label($form, $field, $locale),
            'help'        => $words['help'],
            'placeholder' => in_array('placeholder', FormRegistry::getInstance()->field($form, $field)['words'] ?? array(), true) ? $words['placeholder'] : null,
        ) + $this->rules($form, $field);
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
     * The one place a form is saved: the row, then the changed field's old preferences. Core no longer
     * reads them; they are kept for plugins that do, and for sites that have not saved a rule yet.
     *
     * @param array<string,mixed> $row   the whole form row
     * @param string|null         $field the field whose rules changed, if any
     */
    private function write(string $form, array $row, ?string $field = null): bool
    {
        $row['v'] = 1;
        if (!osc_set_preference('form_' . $form, (string) json_encode($row, JSON_UNESCAPED_UNICODE))) {
            return false;
        }

        $legacy = $field === null ? null : FormRegistry::getInstance()->field($form, $field)['legacy'] ?? null;
        if ($legacy !== null && array_diff_key($row['fields'][$field] ?? array(), array('width' => 1, 'class' => 1, 'locale' => 1)) !== array()) {
            foreach ($legacy($this->rules($form, $field)) as $key => $value) {
                osc_set_preference($key, (string) $value);
            }
        }

        return true;
    }

    /**
     * What an admin saved for one field, each rule not saved yet read from the form's old preferences.
     *
     * @return array<string,mixed>
     */
    private function current(string $form, string $field): array
    {
        $old = FormRegistry::getInstance()->get($form)['old'] ?? null;

        return ($this->load($form)['fields'][$field] ?? array()) + ($old === null ? array() : ($old()[$field] ?? array()));
    }

    /**
     * The decoded row, decoded once per request for each saved value.
     *
     * @return array<string,mixed>
     */
    private function load(string $form): array
    {
        static $rows = array();
        $raw = (string) osc_get_preference('form_' . $form);
        if (!isset($rows[$form]) || $rows[$form][0] !== $raw) {
            $row         = json_decode($raw, true);
            $rows[$form] = array($raw, is_array($row) ? $row : array('v' => 1, 'fields' => array()));
        }

        return $rows[$form][1];
    }
}
