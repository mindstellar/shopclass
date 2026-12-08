<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * The Listing basics edit panel and its save: admin only, CSRF on the save, words round-trip,
 * markup is escaped, unknown fields are refused, only enabled languages and supported words show.
 * Usage: php tests/models/form/forms-builtin-admin.php
 */

require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\admin\ajax\AjaxRegistry;
use mindstellar\admin\ajax\FormBuilderAjax;
use mindstellar\form\FormSettings;

$admin = api_admin_boot('osc_models_forms_builtin');
foreach (array('hSettings', 'hAdminUi', 'hPlugins', 'hWidgets', 'hFields', 'hForms', 'hItems') as $helper) {
    require_once ABS_PATH . 'oc-includes/osclass/helpers/' . $helper . '.php';
}

$p = DB_TABLE_PREFIX;
seed_locale($admin);
seed_locale($admin, 'fr_FR', 'French');
seed_locale($admin, 'de_DE', 'German');
$admin->query("UPDATE {$p}t_locale SET b_enabled = 0 WHERE pk_c_code = 'de_DE'");
scratchdb_forget_cache();
osc_reset_preferences();
osc_set_preference('language', 'en_US');
osc_set_preference('admin_language', 'en_US');
osc_set_preference('enableField#images@items', '1');
osc_set_preference('item_photos_min', '0');
\mindstellar\listing\form\ListingForm::declare();
scratchdb_pin_site_mode($admin, 'classifieds');

if (!function_exists('osc_admin_base_url')) {
    function osc_admin_base_url($index = false)
    {
        return 'http://test.example/oc-admin/' . ($index ? 'index.php' : '');
    }
}
if (!function_exists('osc_current_admin_theme_path')) {
    function osc_current_admin_theme_path($file = '')
    {
        require ABS_PATH . 'oc-admin/themes/modern/' . $file;
    }
}
if (!function_exists('_e')) {
    function _e($text)
    {
        echo __($text);
    }
}

/** A controller that records the view instead of printing a page. */
final class BuiltinFormRecorder extends CAdminAjax
{
    public string $file = '';

    public function __construct()
    {
    }

    public function _exportVariableToView($key, $value)
    {
        View::getInstance()->_exportVariableToView($key, $value);
    }

    public function doView($file)
    {
        $this->file = $file;
    }
}

$params = static function (array $post): void {
    foreach (array('builtin', 'field', 'words', 'mode', 'level', 'width', 'class', 'place_style', 'from_list') as $k) {
        Params::setParam($k, null);
    }
    foreach ($post as $k => $v) {
        Params::setParam($k, $v);
    }
};
$save = static function (array $post) use ($params): array {
    $params($post);
    ob_start();
    (new FormBuilderAjax(new BuiltinFormRecorder()))->builtinFieldPost();

    return json_decode((string) ob_get_clean(), true) ?? array('unparsed' => true);
};
$panel = static function (array $post) use ($params): string {
    $params($post);
    $rec = new BuiltinFormRecorder();
    (new FormBuilderAjax($rec))->builtinField();
    ob_start();
    include ABS_PATH . 'oc-admin/themes/modern/' . $rec->file;

    return (string) ob_get_clean();
};

harness_section('routes');
$get  = AjaxRegistry::route('form_builtin_field');
$post = AjaxRegistry::route('form_builtin_field_post');
pin('the panel and the save are routed to the builder', array(FormBuilderAjax::class, FormBuilderAjax::class), array($get['handler'] ?? null, $post['handler'] ?? null));
pin('the save needs a CSRF token', true, $post['csrf'] ?? null);
pin('a moderator reaches neither', array(false, false), array(AjaxRegistry::moderatorMay('form_builtin_field'), AjaxRegistry::moderatorMay('form_builtin_field_post')));
pin('the order save is routed to the builder, needs a CSRF token and is closed to moderators', array(FormBuilderAjax::class, true, false), array(
    AjaxRegistry::route('form_builtin_order')['handler'] ?? null,
    AjaxRegistry::route('form_builtin_order')['csrf'] ?? null,
    AjaxRegistry::moderatorMay('form_builtin_order'),
));

harness_section('save');
$r = $save(array('builtin' => 'listing', 'field' => 'description', 'words' => array(
    'en_US' => array('label' => 'About it', 'help' => 'Say what it is.', 'placeholder' => 'e.g. blue bike'),
)));
pin('a save answers ok with the row to show', array(true, true), array(isset($r['ok']), str_contains($r['chip'] ?? '', '<b>About it</b>')));
pin('the words round-trip through the store', array('About it', 'Say what it is.', 'e.g. blue bike'), array_values((new FormSettings())->words('listing', 'description', 'en_US')));
$r = $save(array('builtin' => 'listing', 'field' => 'description', 'words' => array('en_US' => array('label' => ''))));
pin('an empty label answers the declared one', true, str_contains($r['chip'] ?? '', '<b>Description</b>'));
$r = $save(array('builtin' => 'listing', 'field' => 'nope', 'words' => array('en_US' => array('label' => 'x'))));
pin('an unknown field is refused', true, isset($r['error']));
$r = $save(array('builtin' => 'nope', 'field' => 'title', 'words' => array('en_US' => array('label' => 'x'))));
pin('an unknown form is refused', true, isset($r['error']));
$r = $save(array('builtin' => 'listing', 'field' => 'title', 'words' => array('en_US' => array('label' => array('a'), 'help' => 'ok'))));
pin('a word posted as an array is ignored, not a crash', array(true, '', 'ok'), array(isset($r['ok']), (new FormSettings())->words('listing', 'title', 'en_US')['label'], (new FormSettings())->words('listing', 'title', 'en_US')['help']));

harness_section('order');
$sendOrder = static function (string $order) use ($params): array {
    $params(array('builtin' => 'listing', 'order' => $order));
    ob_start();
    (new FormBuilderAjax(new BuiltinFormRecorder()))->builtinOrder();

    return json_decode((string) ob_get_clean(), true) ?? array('unparsed' => true);
};
pin('a good order saves and shows in the store', array(true, 'description'), array(
    isset($sendOrder('["description","title","price","photos","location","city_area","address","contact_name","contact_email","contact_phone"]')['ok']),
    (new FormSettings())->order('listing')[0],
));
pin('a bad order, a body that is not a list, and a list with a non-text name are refused', array(true, true, true), array(
    isset($sendOrder('["title"]')['error']), isset($sendOrder('nope')['error']),
    isset($sendOrder('[["title"],"description","price","photos","location","city_area","address","contact_name","contact_email","contact_phone"]')['error']),
));
$params(array('builtin' => 'listing', 'order' => array('x')));
ob_start();
(new FormBuilderAjax(new BuiltinFormRecorder()))->builtinOrder();
pin('an order posted as an array is refused', true, isset(json_decode((string) ob_get_clean(), true)['error']));

harness_section('show this field');
osc_set_preference('form_listing', '');
$r = $save(array('builtin' => 'listing', 'field' => 'price', 'mode' => 'required', 'words' => array('en_US' => array('label' => 'Cost'))));
pin('mode and words save in one request', array(true, 'required', 'Cost'), array(isset($r['ok']), (new FormSettings())->mode('listing', 'price'), (new FormSettings())->label('listing', 'price', 'en_US')));
pin('the row in the reply shows the new mode', true, str_contains($r['chip'] ?? '', 'status-new'));
pin('the old price key follows', '1', osc_get_preference('item_price_required'));
$r = $save(array('builtin' => 'listing', 'field' => 'location', 'mode' => 'required', 'level' => 'region'));
pin('level saves with the mode and the chip the row carries the sub line', array('region', true), array((new FormSettings())->rules('listing', 'location')['level'], str_contains($r['chip'] ?? '', '<small>Country and region</small>')));
$r = $save(array('builtin' => 'listing', 'field' => 'contact_phone', 'mode' => 'off'));
pin('an Off row is marked off', true, str_contains($r['chip'] ?? '', 'fb-row is-off'));
$r = $save(array('builtin' => 'listing', 'field' => 'title', 'mode' => 'off', 'words' => array('en_US' => array('label' => 'Nope'))));
pin('a mode the field does not allow is refused and nothing is saved', array(true, 'Title', 'required'), array(isset($r['error']), (new FormSettings())->label('listing', 'title', 'en_US'), (new FormSettings())->mode('listing', 'title')));
foreach (array(array('contact_email', 'optional'), array('location', 'off'), array('price', 'maybe')) as [$field, $mode]) {
    $r = $save(array('builtin' => 'listing', 'field' => $field, 'mode' => $mode));
    pin("{$field} cannot be set to {$mode}", true, isset($r['error']));
}
$r = $save(array('builtin' => 'listing', 'field' => 'location', 'mode' => 'required', 'level' => 'planet'));
pin('a bad level is refused', array(true, 'region'), array(isset($r['error']), (new FormSettings())->rules('listing', 'location')['level']));
$save(array('builtin' => 'listing', 'field' => 'price', 'level' => 'city'));
pin('a rule the field does not have is not saved', false, isset((new FormSettings())->saved('listing', 'price')['level']));
$r = $save(array('builtin' => 'listing', 'field' => 'phone_none', 'mode' => 'off'));
pin('an unknown field with a mode is refused', true, isset($r['error']));
$radios = static fn (string $html): array => preg_match_all('/name="mode" value="(\w+)"/', $html, $m) ? $m[1] : array();
pin('the panel offers only the modes the field allows', array(array('required', 'optional', 'off'), array('required', 'optional'), array()), array(
    $radios($panel(array('builtin' => 'listing', 'field' => 'contact_phone'))),
    $radios($panel(array('builtin' => 'listing', 'field' => 'location'))),
    $radios($panel(array('builtin' => 'listing', 'field' => 'title'))),
));
$html = $panel(array('builtin' => 'listing', 'field' => 'contact_email'));
pin('e-mail shows the locked line and no show-this-field choice', array(true, false), array(str_contains($html, 'cannot be turned off'), str_contains($html, 'name="mode"')));
$html = $panel(array('builtin' => 'listing', 'field' => 'location'));
pin('location shows the level select with the saved level', true, str_contains($html, '<option value="region" selected>'));
$html = $panel(array('builtin' => 'listing', 'field' => 'photos'));
pin('photos shows the minimum line with a link to Settings, no input', array(true, true, false), array(str_contains($html, 'At least 1, set in <a'), str_contains($html, 'action=settings'), str_contains($html, 'type="number"')));
pin('the saved mode is the checked radio', 1, preg_match('/value="optional"[^>]*checked/', $html));

harness_section('width and CSS class');
osc_set_preference('form_listing', '');
$r = $save(array('builtin' => 'listing', 'field' => 'price', 'width' => 'full', 'class' => 'big "x" onclick=y <b>'));
pin('width and a cleaned class save from the panel', array(true, 'full', 'big'), array(isset($r['ok']), (new FormSettings())->rules('listing', 'price')['width'], (new FormSettings())->rules('listing', 'price')['class']));
$html = $panel(array('builtin' => 'listing', 'field' => 'price'));
pin('the panel shows the saved width and class', array(1, 1), array(preg_match('/name="width" value="full" checked/', $html), preg_match('/name="class"[^>]*value="big"/', $html)));
pin('and the declared width as the Auto choice', true, str_contains($html, 'Auto (Half)'));
$r = $save(array('builtin' => 'listing', 'field' => 'price', 'width' => '', 'class' => ''));
pin('Auto and an empty class clear both', array(true, 'half', ''), array(isset($r['ok']), (new FormSettings())->rules('listing', 'price')['width'], (new FormSettings())->rules('listing', 'price')['class']));
pin('an unset saved value shows Auto selected', true, str_contains($panel(array('builtin' => 'listing', 'field' => 'price')), 'name="width" value="" checked'));
$save(array('builtin' => 'listing', 'field' => 'price', 'width' => 'half'));
pin('a saved Half on a Half field shows Half, not Auto', true, str_contains($panel(array('builtin' => 'listing', 'field' => 'price')), 'name="width" value="half" checked'));
$r = $save(array('builtin' => 'listing', 'field' => 'price', 'width' => 'wide'));
pin('a bad width is refused', true, isset($r['error']));

harness_section('escaping');
osc_set_preference('form_listing', (string) json_encode(array('v' => 1, 'fields' => array('title' => array('locale' => array('en_US' => array(
    'label' => '<script>alert(1)</script>',
    'help' => '<script>alert(2)</script>',
    'placeholder' => '"><script>alert(3)</script>',
)))))));
$html = $panel(array('builtin' => 'listing', 'field' => 'title'));
pin('raw script tags from the words never reach the panel', false, str_contains($html, '<script>alert'));
pin('they come back escaped', true, str_contains($html, '&lt;script&gt;alert(1)'));

harness_section('panel');
osc_set_preference('form_listing', (string) json_encode(array('v' => 1, 'fields' => array('description' => array('locale' => array('fr_FR' => array('help' => 'Dites-le.')))))));
$html = $panel(array('builtin' => 'listing', 'field' => 'description'));
pin('site languages are tabs, a language off for the site is not', array(true, true, false), array(str_contains($html, 'English'), str_contains($html, 'French'), str_contains($html, 'German')));
pin('a saved word fills its box', true, str_contains($html, 'Dites-le.'));
pin('title shows label, help and placeholder boxes in each language', 6, preg_match_all('/name="words\[\w+\]\[\w+\]"/', $panel(array('builtin' => 'listing', 'field' => 'title'))));
$photos = $panel(array('builtin' => 'listing', 'field' => 'photos'));
pin('photos shows no placeholder box', array(false, true), array(str_contains($photos, '[placeholder]"'), str_contains($photos, '[help]"')));
pin('the default label is named', true, str_contains($photos, 'Photos'));
$params(array('builtin' => 'listing', 'field' => 'nope'));
$rec = new BuiltinFormRecorder();
ob_start();
(new FormBuilderAjax($rec))->builtinField();
ob_end_clean();
pin('an unknown field opens no panel', '', $rec->file);

harness_section('location panel: place style and only places from the list');
osc_set_preference('form_listing', '');
osc_set_preference('item_place_style', 'dropdown');
osc_set_preference('item_place_from_list', '1');
$loc = $panel(array('builtin' => 'listing', 'field' => 'location'));
pin('the panel shows the current values from the old keys', array(true, true), array(
    (bool) preg_match('~name="place_style" value="dropdown" checked~', $loc),
    (bool) preg_match('~name="from_list" value="1"[^>]*checked~', $loc),
));
pin('only the Location panel has them', false, str_contains($panel(array('builtin' => 'listing', 'field' => 'price')), 'place_style'));
$ret = $save(array('builtin' => 'listing', 'field' => 'location', 'mode' => 'optional', 'place_style' => 'fields', 'from_list' => '0'));
pin('saving writes the form row and the old keys', array('Saved', 'fields', '0', 'fields', '0'), array(
    $ret['ok'] ?? null,
    osc_get_preference('item_place_style'),
    osc_get_preference('item_place_from_list'),
    (new FormSettings())->saved('listing', 'location')['place_style'] ?? null,
    (new FormSettings())->saved('listing', 'location')['from_list'] ?? null,
));
$ret = $save(array('builtin' => 'listing', 'field' => 'location', 'mode' => 'optional', 'place_style' => 'grid', 'from_list' => '1'));
pin('a style that does not exist is refused', array(true, 'fields'), array(isset($ret['error']), osc_get_preference('item_place_style')));

harness_section('card');
$card = static function (): string {
    ob_start();
    include ABS_PATH . 'oc-admin/themes/modern/fields/builtin_card.php';

    return (string) ob_get_clean();
};
osc_set_preference('form_listing', (string) json_encode(array('v' => 1, 'fields' => array('title' => array('locale' => array('en_US' => array('label' => '<b>Name</b>"x')))))));
$html = $card();
pin('the card has a row for each declared field', 10, substr_count($html, 'data-fb-field="'));
pin('a saved label shows on its row, escaped', array(true, false), array(str_contains($html, '&lt;b&gt;Name&lt;/b&gt;&quot;x'), str_contains($html, '<b>Name</b>"x')));
pin('rows can be dragged but not removed', array(10, false), array(substr_count($html, 'class="fb-grip"'), str_contains($html, 'fb-remove')));
pin('the card has the three group headings, each with its own list', array(3, 3), array(substr_count($html, 'class="fb-group"'), substr_count($html, '<ul class="fb-rows"')));
osc_set_preference('form_listing', (string) json_encode(array('v' => 1, 'order' => array('description', 'title'))));
$html = $card();
pin('the card draws the saved order', true, strpos($html, 'data-fb-field="description"') < strpos($html, 'data-fb-field="title"'));
pin('each row says Required, Optional or Off', 10, preg_match_all('/osc-status status-(new|read|inactive)/', $html));
pin('the card says it is built in and cannot lose fields', array(true, true), array(str_contains($html, 'Built in'), str_contains($html, 'cannot be removed')));
pin('outside a shop the card says nothing about the order having no effect', false, str_contains($html, 'the order changes nothing'));
pin('the save answers with the same row', true, str_contains($save(array('builtin' => 'listing', 'field' => 'title', 'mode' => 'required'))['chip'] ?? '', 'class="fb-row'));

harness_section('phone');
osc_set_preference('form_listing', '');
$hint = static fn (string $html): int => preg_match('/<p class="fb-hint" data-fb-when="required"( hidden)?>Your theme must show a phone box/', $html, $m) ? (isset($m[1]) ? 1 : 2) : 0;
pin('the theme hint waits for Required', 1, $hint($panel(array('builtin' => 'listing', 'field' => 'contact_phone'))));
$save(array('builtin' => 'listing', 'field' => 'contact_phone', 'mode' => 'required'));
pin('and shows with it, on Phone only', array(2, 0), array($hint($panel(array('builtin' => 'listing', 'field' => 'contact_phone'))), $hint($panel(array('builtin' => 'listing', 'field' => 'price')))));

harness_section('shop mode: there is no post form');
$save(array('builtin' => 'listing', 'field' => 'location', 'mode' => 'optional', 'place_style' => 'dropdown', 'from_list' => '1', 'width' => 'half', 'class' => 'spot'));
osc_set_preference('site_mode', 'shop');
$html = $panel(array('builtin' => 'listing', 'field' => 'location'));
pin('the panel has no width, class or place style, but keeps mode, words and places from the list', array(0, 0, 0, 1, 1, 1), array_map(
    static fn (string $name): int => (int) str_contains($html, 'name="' . $name),
    array('width"', 'class"', 'place_style"', 'mode"', 'words[', 'from_list"')
));
$save(array('builtin' => 'listing', 'field' => 'location', 'mode' => 'required', 'from_list' => '0'));
$now = (new FormSettings())->saved('listing', 'location');
pin('saving that panel keeps the hidden values', array('required', 'half', 'spot', 'dropdown', '0'), array($now['mode'], $now['width'] ?? null, $now['class'] ?? null, $now['place_style'] ?? null, $now['from_list']));
pin('Phone has no theme hint', 0, $hint($panel(array('builtin' => 'listing', 'field' => 'contact_phone'))));
pin('the card says the order has no effect', true, str_contains($card(), 'the order changes nothing'));
\mindstellar\form\FormRegistry::getInstance()->register('signup', array('title' => 'Sign up', 'groups' => array('main' => 'Main'), 'fields' => array(array('name' => 'nick', 'label' => 'Nick', 'group' => 'main', 'modes' => array('required'), 'default' => 'required'))));
pin('another form keeps its layout choices', true, str_contains($panel(array('builtin' => 'signup', 'field' => 'nick')), 'name="width"'));
osc_set_preference('site_mode', 'classifieds');

exit(harness_result());
