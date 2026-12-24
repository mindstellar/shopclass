<?php

return static function (string $id, array $rows, string $label, array $series = []): void {
    echo '<table data-chart="' . osc_esc_html($id) . '" data-label="' . osc_esc_html($label) . '" data-series="' . osc_esc_html(implode(',', array_keys($series))) . '" data-rows="' . count($rows) . '"></table>';
};
