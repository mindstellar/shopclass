<?php

if (!defined('OC_ADMIN')) {
    exit('Direct access is not allowed.');
}

/** @var array<string,mixed> $field */
$oscKind       = (string)$field['kind'];
$oscId         = (string)$field['id'];
$oscTranslated = !empty($field['locales']);
$oscStacked    = $field['layout'] === 'stacked';
$oscRow        = !empty($field['row']);

$oscHelp = static function (array $field): string {
    $icon = $field['help_tone'] === 'warning' ? '<i class="bi bi-exclamation-triangle" aria-hidden="true"></i> ' : '';
    $box  = 'help-box' . ($field['help_tone'] === 'warning' ? ' help-box--warning' : '');
    if (!empty($field['help_html'])) {
        return '<div class="' . $box . '">' . $icon . $field['help_html'] . '</div>';
    }

    return !empty($field['help'])
        ? '<div class="' . $box . '">' . $icon . osc_esc_html($field['help']) . '</div>'
        : '';
};
$oscError = static function (array $field): string {
    return $field['error'] === ''
        ? ''
        : '<p class="field-error" id="' . osc_esc_html($field['error_id']) . '">' . osc_esc_html($field['error']) . '</p>';
};

if ($oscStacked && !$oscTranslated) {
    echo '<div class="osc-field">';
    if ($oscKind !== 'checkbox' && ($field['label'] !== '' || !empty($field['label_html']))) {
        echo '<label class="form-label' . (empty($field['required']) ? '' : ' osc-field-required') . '"'
            . ($field['label_for'] === '' ? '' : ' for="' . osc_esc_html($field['label_for']) . '"') . '>'
            . (empty($field['label_html']) ? osc_esc_html($field['label']) : $field['label_html'])
            . '</label>';
    }
}

if ($oscRow) {
    echo '<div class="form-row"';
    if ($field['depends'] !== '') {
        echo ' data-osc-depends="' . osc_esc_html($field['depends']) . '"';
        if ($field['depends_json'] !== '') {
            echo ' data-osc-depends-value="' . osc_esc_html($field['depends_json']) . '"';
        }
    }
    echo '>';
    $oscLabelHtml = $oscKind !== 'checkbox' ? (string)$field['label_html'] : '';
    if ($field['row_label'] !== '' || $oscLabelHtml !== '') {
        $oscLabelFor = $field['label_for'];
        echo '<div class="form-label">';
        if ($oscLabelHtml !== '') {
            echo $oscLabelFor !== ''
                ? '<label for="' . osc_esc_html($oscLabelFor) . '">' . $oscLabelHtml . '</label>'
                : $oscLabelHtml;
        } else {
            echo $oscLabelFor !== ''
                ? '<label for="' . osc_esc_html($oscLabelFor) . '">' . osc_esc_html($field['row_label']) . '</label>'
                : osc_esc_html($field['row_label']);
        }
        echo '</div>';
    }
    echo '<div class="form-controls">';
}

if ($oscKind === 'checkbox') {
    echo $field['control_html'] . $oscError($field);
} elseif ($oscTranslated) {
    echo $field['control_html'] . $oscHelp($field);
} else {
    $oscInline = $field['prefix'] !== '' || $field['suffix'] !== ''
        || ($oscKind === 'secret' && !empty($field['reveal']));
    $oscAffixFor = in_array($oscKind, array('radio', 'custom'), true) ? '' : ' for="' . osc_esc_html($oscId) . '"';
    if ($oscInline) {
        echo '<div class="field-inline">';
    }
    if ($field['prefix'] !== '') {
        echo '<label class="field-prefix"' . $oscAffixFor . '>' . osc_esc_html($field['prefix']) . '</label>';
    }
    if ($oscKind === 'category_modes') {
        echo $oscHelp($field);
    }
    echo $field['control_html'];
    if ($field['suffix'] !== '') {
        echo '<label class="field-suffix"' . $oscAffixFor . '>' . osc_esc_html($field['suffix']) . '</label>';
    }
    if ($oscInline) {
        echo '</div>';
    }
    if ($oscKind !== 'hidden') {
        echo $oscError($field);
        if ($oscKind !== 'category_modes') {
            echo $oscHelp($field);
        }
    }
}

if ($oscRow) {
    echo '</div></div>';
}
if ($oscStacked && !$oscTranslated) {
    echo '</div>';
}
