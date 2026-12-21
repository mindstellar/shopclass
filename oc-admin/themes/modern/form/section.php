<?php

if (!defined('OC_ADMIN')) {
    exit('Direct access is not allowed.');
}

/** @var array<string,mixed> $section */
if (!empty($section['page_title'])) {
    osc_admin_section('', array('id' => $section['anchor']));
    osc_admin_page_head($section['title']);
    if ($section['intro'] !== '') {
        echo '<p class="form-intro osc-section-intro">' . osc_esc_html($section['intro']) . '</p>';
    }
} else {
    osc_admin_section(
        !empty($section['show_title']) ? $section['title'] : '',
        array('id' => $section['anchor'], 'intro' => $section['intro'])
    );
}
echo $section['fields_html'] . $section['after_html'];
osc_admin_section_close();
