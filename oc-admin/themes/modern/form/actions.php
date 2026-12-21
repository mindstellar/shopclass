<?php

if (!defined('OC_ADMIN')) {
    exit('Direct access is not allowed.');
}

/** @var array<string,mixed> $actions */
$oscDirty = !empty($actions['dirty'])
    ? ' data-osc-dirty-bar data-osc-dirty-one="' . osc_esc_html($actions['dirty_one']) . '"'
      . ' data-osc-dirty-many="' . osc_esc_html($actions['dirty_many']) . '"'
    : '';

echo '<div class="form-actions' . (!empty($actions['sticky']) ? '' : ' is-static') . '"' . $oscDirty . '>';
if ($oscDirty !== '') {
    echo '<p class="form-actions-status" role="status" aria-live="polite"></p>';
}
foreach ($actions['buttons'] as $oscButton) {
    $oscVariant = (string)($oscButton['variant'] ?? 'secondary');
    $oscVariantClass = 'btn-' . $oscVariant;
    if ($oscVariant === 'primary') {
        $oscVariantClass = 'btn-submit';
    } elseif ($oscVariant === 'outline-danger') {
        $oscVariantClass = 'osc-btn-danger';
    }
    $oscClasses = 'btn btn-sm ' . $oscVariantClass
        . (!empty($oscButton['class']) ? ' ' . $oscButton['class'] : '');
    $oscAttrs = osc_admin_field_attrs($oscButton['attrs'] ?? array());
    if (!empty($oscButton['title'])) {
        $oscAttrs .= ' title="' . osc_esc_html($oscButton['title']) . '"';
    }
    $oscInner = '';
    if (!empty($oscButton['icon'])) {
        $oscInner .= '<i class="bi ' . osc_esc_html($oscButton['icon']) . '" aria-hidden="true"></i> ';
    }
    $oscInner .= osc_esc_html($oscButton['label'] ?? '');

    if (!empty($oscButton['url'])) {
        echo '<a class="' . osc_esc_html($oscClasses) . '" href="' . osc_esc_html($oscButton['url']) . '"'
            . $oscAttrs . '>' . $oscInner . '</a>';
    } else {
        echo '<button type="' . osc_esc_html($oscButton['type'] ?? 'button') . '"'
            . ' class="' . osc_esc_html($oscClasses) . '"' . $oscAttrs . '>' . $oscInner . '</button>';
    }
}
echo '</div>';
