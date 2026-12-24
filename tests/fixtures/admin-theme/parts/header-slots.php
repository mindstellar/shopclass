<?php

return [
    'html'         => ['data-look' => $oscAdminTheme],
    'body'         => ['data-note' => '"quoted"'],
    'brand'        => static function (): void {
        echo '<b id="my-brand"></b>';
    },
    'sidebar_head' => static function (): void {
        echo '<b id="my-sidebar-head"></b>';
    },
    'topbar_start' => static function (): void {
        echo '<b id="my-topbar"></b>';
    },
];
