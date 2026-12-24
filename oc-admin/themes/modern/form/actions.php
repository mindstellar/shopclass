<?php

if (!defined('OC_ADMIN')) {
    exit('Direct access is not allowed.');
}

/** @var array<string,mixed> $actions */
osc_admin_form_actions($actions['buttons'], $actions);
