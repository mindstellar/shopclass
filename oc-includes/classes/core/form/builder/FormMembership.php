<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace mindstellar\form\builder;

/**
 * Which forms hold each field, for the Forms screen's "Also in ..." line and Add field menu.
 */
final class FormMembership
{
    /** @var array<int,string> */
    private array $names = array();
    /** @var array<int,int[]> */
    private array $inForms = array();

    /**
     * @param array<int,array<string,mixed>> $forms rows with pk_i_id, s_name and field_ids
     */
    public function __construct(array $forms)
    {
        foreach ($forms as $form) {
            $formId               = (int) $form['pk_i_id'];
            $this->names[$formId] = (string) $form['s_name'];
            foreach ((array) $form['field_ids'] as $fieldId) {
                $this->inForms[(int) $fieldId][] = $formId;
            }
        }
    }

    /**
     * @return array<int,string> form name by form id
     */
    public function names(): array
    {
        return $this->names;
    }

    /**
     * @return int[] ids of the forms holding the field
     */
    public function formsOf(int $fieldId): array
    {
        return $this->inForms[$fieldId] ?? array();
    }

    /**
     * @return string[] names of the forms holding the field, except the one being shown
     */
    public function namesOf(int $fieldId, int $except = 0): array
    {
        return array_map(
            fn (int $id): string => $this->names[$id],
            array_values(array_diff($this->formsOf($fieldId), array($except)))
        );
    }
}
