<?php

return [
    'html'         => ['data-look' => $oscAdminTheme, 'data-bs-theme' => 'none', 'lang' => 'xx'],
    'body'         => ['data-note' => '"quoted"', 'class' => 'my-body'],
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
