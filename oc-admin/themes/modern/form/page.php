<?php

if (!defined('OC_ADMIN')) {
    exit('Direct access is not allowed.');
}

/** @var array<string,mixed> $form */
echo '<form action="' . osc_esc_html($form['url']) . '"'
    . ' method="' . osc_esc_html($form['method']) . '"'
    . ($form['name'] !== '' ? ' name="' . osc_esc_html($form['name']) . '"' : '')
    . (!empty($form['upload']) ? ' enctype="multipart/form-data"' : '')
    . '>';
foreach ($form['hidden'] as $oscHiddenName => $oscHiddenValue) {
    echo '<input type="hidden" name="' . osc_esc_html($oscHiddenName) . '"'
        . ' value="' . osc_esc_html($oscHiddenValue) . '"/>';
}
echo '<fieldset><div class="form-horizontal osc-stack">'
    . $form['section_links_html'] . $form['errors_html'] . $form['sections_html'] . $form['actions_html']
    . '</div></fieldset></form>';
