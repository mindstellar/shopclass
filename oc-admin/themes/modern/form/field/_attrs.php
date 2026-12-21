<?php

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * Shared by Modern's control parts: the attribute string and width class every control gets.
 * Not a part itself; a theme that copies a control part must ship it or inline it.
 */

return array(
    'attrs' => static function (array $field): string {
        $extra = $field['attrs'] ?? array();
        $fails = $field['kind'] !== 'hidden' && $field['error'] !== '';
        if ($fails) {
            unset($extra['aria-describedby']);
        }
        $attrs = osc_admin_field_attrs($extra);
        if (!empty($field['required_attr'])) {
            $attrs .= ' required';
        }
        if (!empty($field['disabled'])) {
            $attrs .= ' disabled';
        }
        if ($fails) {
            $ids = array_merge($field['describedby'], array($field['error_id']));
            $attrs .= ' aria-invalid="true" aria-describedby="' . osc_esc_html(implode(' ', $ids)) . '"';
        }
        if ($field['placeholder'] !== null && $field['kind'] !== 'select') {
            $attrs .= ' placeholder="' . osc_esc_html($field['placeholder']) . '"';
        }
        if ($field['maxlength'] !== null) {
            $attrs .= ' maxlength="' . (int) $field['maxlength'] . '"';
        }

        return $attrs;
    },
    'common' => static function (array $field): string {
        return ' id="' . osc_esc_html($field['id']) . '"'
            . ($field['name'] === '' ? '' : ' name="' . osc_esc_html($field['name']) . '"');
    },
    'class' => static function (array $field, string $type): string {
        $spec = array('class' => $field['class'], 'monospace' => $field['monospace']);
        if ($field['width'] !== '') {
            $spec['width'] = $field['width'];
        }

        return osc_admin_field_class($type, $spec);
    },
);
