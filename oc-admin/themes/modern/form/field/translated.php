<?php

if (!defined('OC_ADMIN')) {
    exit('Direct access is not allowed.');
}

/** @var array<string,mixed> $field */
$oscTabs    = !empty($field['tabs']);
$oscStacked = $field['layout'] === 'stacked';

echo '<div class="field-translate">';
if (!empty($field['strip'])) {
    echo '<div class="ui-osc-tabs osc-tab"><ul>';
    foreach ($field['locales'] as $oscLocale) {
        $oscAttrs = $oscLocale['error'] === ''
            ? ''
            : ' data-osc-tab-error title="' . osc_esc_html($oscLocale['error']) . '"';
        $oscMark = '';
        if (!empty($oscLocale['mine'])) {
            $oscAttrs .= ' data-osc-tab-mine title="' . osc_esc_html($oscLocale['mine_label']) . '"';
            $oscMark   = ' <span class="visually-hidden">(' . osc_esc_html($oscLocale['mine_label']) . ')</span>';
        }
        echo '<li role="presentation"' . (!empty($oscLocale['open']) ? ' class="ui-tabs-active ui-state-active"' : '')
            . $oscAttrs . '><a href="#' . osc_esc_html($oscLocale['panel_id']) . '">'
            . osc_esc_html($oscLocale['name']) . $oscMark . '</a></li>';
    }
    echo '</ul></div>';
}

foreach ($field['locales'] as $oscLocale) {
    $oscControl = $oscLocale['control'];
    if ($oscTabs) {
        echo '<div class="field-translate-panel" id="' . osc_esc_html($oscLocale['panel_id']) . '"'
            . (!empty($oscLocale['open']) ? '' : ' hidden') . '>' . $oscLocale['note_html'];
    }
    if ($oscStacked) {
        echo '<div class="osc-field">';
        $oscShown = $oscTabs && $field['label'] !== '' ? $field['label'] . ' (' . $oscLocale['name'] . ')' : $field['label'];
        if ($oscShown !== '' || !empty($oscControl['label_html'])) {
            echo '<label class="form-label' . (empty($field['required']) ? '' : ' osc-field-required') . '"'
                . ($oscControl['label_for'] === '' ? '' : ' for="' . osc_esc_html($oscControl['label_for']) . '"') . '>'
                . (empty($oscControl['label_html']) ? osc_esc_html($oscShown) : $oscControl['label_html'])
                . '</label>';
        }
    }
    echo $oscLocale['control_html'];
    if ($oscLocale['error'] !== '') {
        echo '<p class="field-error" id="' . osc_esc_html($oscControl['error_id']) . '">'
            . osc_esc_html($oscLocale['error']) . '</p>';
    }
    if ($oscStacked) {
        echo '</div>';
    }
    if ($oscTabs) {
        echo '</div>';
    }
}
echo '</div>';
