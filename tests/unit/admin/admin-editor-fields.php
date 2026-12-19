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
 * Every request key the two editors post, pinned control by control.
 *
 * The listing editor (items/frm.php) and the page editor (pages/frm.php) are hand-built
 * screens whose fields are read back by name in ItemActions and CAdminPages. Nothing
 * declares that contract, so a field renamed, dropped, or turned into a different kind of
 * control while the screens are rebuilt is silent: the form still draws, the save still
 * runs, and the column it fed is quietly left at its old value.
 *
 * For each screen the add form and the edit form are rendered, and for every posted name
 * three things are pinned: exactly one control carries it, it is the control type the save
 * path expects, and it is drawn with the fixture's value. The plugin surfaces are pinned
 * too -- the listing's #plugin-hook container and the page's page_meta output both have to
 * land inside the <form>, or what a plugin renders is never submitted.
 *
 * DB-backed: the fixture listing and page are handed to the view the way a controller hands
 * them over; categories, currencies, places and settings come from the database. Each screen
 * renders in its own subprocess, because both views declare global functions of the same names
 * and a second include would fatal.
 *
 * Usage: php tests/unit/admin/admin-editor-fields.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/editor-screens.php';
require_once __DIR__ . '/../../lib/page-in-chrome.php';

define('EDITOR_DB', scratchdb_name('osc_admin_editor_fields'));
editor_database(EDITOR_DB);

/* ----------------------------------------------------------------------------
 * Render each screen once and read the markup.
 * ------------------------------------------------------------------------- */

/**
 * The rendered markup for one screen, drawn once.
 *
 * @param string $screen
 *
 * @return string
 */
function screen(string $screen): string
{
    static $cache = array();

    return $cache[$screen] ??= editor_screen(EDITOR_DB, $screen);
}

/**
 * An XPath over one screen's markup, with the document wrapped so a fragment parses.
 *
 * @param string $screen
 *
 * @return DOMXPath
 */
function dom(string $screen): DOMXPath
{
    static $cache = array();
    if (isset($cache[$screen])) {
        return $cache[$screen];
    }

    return $cache[$screen] = test_html_xpath(screen($screen));
}

/**
 * Every control on a screen carrying one posted name.
 *
 * @param string $screen
 * @param string $name
 *
 * @return DOMElement[]
 */
function controls(string $screen, string $name): array
{
    $found = array();
    foreach (dom($screen)->query('//input[@name] | //select[@name] | //textarea[@name]') as $node) {
        if ($node instanceof DOMElement && $node->getAttribute('name') === $name) {
            $found[] = $node;
        }
    }

    return $found;
}

/**
 * How a control reads for a pin: the kind of control it is, whether it is inside the
 * form, and what value it was drawn with.
 *
 * @param DOMElement $node
 *
 * @return array{type: string, in_form: bool, value: string}
 */
function control_shape(DOMElement $node): array
{
    $tag  = strtolower($node->tagName);
    $type = $tag === 'input' ? strtolower($node->getAttribute('type') ?: 'text') : $tag;

    if ($tag === 'textarea') {
        // What a browser would hand back as .value. Serialised rather than read as text,
        // because this parser turns a body's markup into real child nodes and textContent
        // would strip the tags; then decoded, because a browser reads a textarea's body as
        // raw text either way -- "<p>" and "&lt;p&gt;" in the source are the same value to
        // it, and only one of the two is safe to write.
        $value = '';
        foreach ($node->childNodes as $child) {
            $value .= $node->ownerDocument->saveHTML($child);
        }
        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    } elseif ($tag === 'select') {
        $value = '';
        foreach ($node->getElementsByTagName('option') as $option) {
            if ($option->hasAttribute('selected')) {
                $value = $option->getAttribute('value');
                break;
            }
        }
    } elseif ($type === 'checkbox') {
        $value = ($node->hasAttribute('checked') ? 'checked:' : 'unchecked:') . $node->getAttribute('value');
    } else {
        $value = $node->getAttribute('value');
    }

    return array('type' => $type, 'in_form' => in_form($node), 'value' => $value);
}

/**
 * Whether a node has a <form> ancestor. A control outside the form is never submitted.
 *
 * @param DOMNode $node
 *
 * @return bool
 */
function in_form(DOMNode $node): bool
{
    for ($p = $node->parentNode; $p !== null; $p = $p->parentNode) {
        if ($p instanceof DOMElement && strtolower($p->tagName) === 'form') {
            return true;
        }
    }

    return false;
}

/**
 * The one control carrying a name, or null. Keeps a suite that has already gone red on a
 * missing field reporting rather than fataling on the next assertion about it.
 *
 * @param string $screen
 * @param string $name
 *
 * @return DOMElement|null
 */
function first_control(string $screen, string $name): ?DOMElement
{
    $nodes = controls($screen, $name);

    return $nodes === array() ? null : $nodes[0];
}

/**
 * Pin one control's kind, place and value, by name.
 *
 * @param string $label
 * @param string $screen
 * @param string $name
 * @param array  $expected
 */
function pin_shape(string $label, string $screen, string $name, array $expected): void
{
    $node = first_control($screen, $name);
    pin($label, $expected, $node === null ? null : control_shape($node));
}

/**
 * Pin one posted name: one control, of the expected kind, inside the form, carrying the
 * fixture's value.
 *
 * @param string $screen
 * @param string $name
 * @param string $type
 * @param string $value
 */
function pin_field(string $screen, string $name, string $type, string $value): void
{
    $nodes = controls($screen, $name);
    pin("$screen: one control named $name", 1, count($nodes));
    if (count($nodes) !== 1) {
        return;
    }
    pin_shape(
        "$screen: $name is a $type inside the form, carrying its value",
        $screen,
        $name,
        array('type' => $type, 'in_form' => true, 'value' => $value)
    );
}

/** Whether an element with this id is present on the screen and sits inside the form. */
function id_in_form(string $screen, string $id): bool
{
    $nodes = dom($screen)->query('//*[@id="' . $id . '"]');

    return $nodes->length === 1 && in_form($nodes->item(0));
}

/* ----------------------------------------------------------------------------
 * The listing editor.
 * ------------------------------------------------------------------------- */

// Every name the edit form posts. The add form is the same list without the four the
// route and the record supply, which is asserted rather than assumed further down.
$itemEdit = array(
    // Route
    'page'                 => array('hidden', 'items'),
    'action'               => array('hidden', 'item_edit_post'),
    'id'                   => array('hidden', '42'),
    'secret'               => array('hidden', 'sekrit42'),
    // Content
    'title[en_US]'         => array('text', 'A red bicycle'),
    'title[es_ES]'         => array('text', 'Una bici roja'),
    'description[en_US]'   => array('textarea', '<p>Barely used.</p>'),
    'description[es_ES]'   => array('textarea', '<p>Casi nueva.</p>'),
    // Category
    'catId'                => array('hidden', '7'),
    // Price
    'price'                => array('text', '19.90'),
    'currency'             => array('select', 'EUR'),
    // Photos
    'photos[]'             => array('file', ''),
    // Seller
    'contactName'          => array('text', 'Ada Lovelace'),
    'contactEmail'         => array('text', 'ada@example.test'),
    'contactPhone'         => array('text', '555-0100'),
    'showEmail'            => array('checkbox', 'checked:1'),
    'ipAddress'            => array('text', '203.0.113.7'),
    // Location
    'countryId'            => array('hidden', 'US'),
    'region'               => array('hidden', ''),
    'regionId'             => array('hidden', '12'),
    'city'                 => array('text', 'San Jose, California'),
    'cityId'               => array('hidden', '340'),
    'cityArea'             => array('text', 'Downtown'),
    'zip'                  => array('text', '95110'),
    'address'              => array('text', '1 Market Street'),
    // Expiry
    'dt_expiration'        => array('text', '-1'),
    'update_expiration'    => array('checkbox', 'unchecked:'),
);

harness_section('the listing editor posts every name the save path reads');

foreach ($itemEdit as $name => $spec) {
    pin_field('item-edit', $name, $spec[0], $spec[1]);
}

// The city-area id was drawn beside the city-area name and read by nothing: not
// ItemActions::prepareData(), not a model, not a theme. It is pinned absent so it does not
// come back with the next field that copies its neighbour.
foreach (array('item-edit', 'item-add') as $screen) {
    pin("$screen: no control named cityAreaId", 0, count(controls($screen, 'cityAreaId')));
}

harness_section('the listing add form is the same form without the record');

// These four exist only once there is a listing to edit: its id and secret, the address
// it was posted from, and the choice to move its expiry.
$addOnlyMissing = array('id', 'secret', 'ipAddress', 'update_expiration');
foreach ($itemEdit as $name => $spec) {
    if (in_array($name, $addOnlyMissing, true)) {
        pin("item-add: no control named $name", 0, count(controls('item-add', $name)));
        continue;
    }
    if ($name === 'action') {
        pin_field('item-add', 'action', 'hidden', 'post_item');
        continue;
    }
    // An unsaved listing draws the same controls, empty.
    pin("item-add: one control named $name", 1, count(controls('item-add', $name)));
}

pin_shape(
    'item-add: the expiry box is the add form\'s, not the edit form\'s',
    'item-add',
    'dt_expiration',
    array('type' => 'text', 'in_form' => true, 'value' => '')
);

harness_section('the listing editor keeps its plugin surfaces inside the form');

check('item-edit: #plugin-hook is inside the form', id_in_form('item-edit', 'plugin-hook'));
check('item-add: #plugin-hook is inside the form', id_in_form('item-add', 'plugin-hook'));
// The category is chosen through the picker now, not the cascading selects the inline
// script used to write into #select_holder. What has to hold is that the control the
// administrator operates is the one sitting over the hidden field the save reads.
check('item-edit: the category picker is inside the form', id_in_form('item-edit', 'catId-picker'));
check('item-add: the category picker is inside the form', id_in_form('item-add', 'catId-picker'));

harness_section('the listing editor draws the photos it already has');

// One tile per attached photo, the first of them marked as the cover, and the file input
// still inside the drop target so a browser with no JavaScript uploads the ordinary way.
pin('item-edit: one tile per existing photo', 3, dom('item-edit')->query('//div[@data-osc-photo]')->length);
pin('item-edit: the add form has none', 0, dom('item-add')->query('//div[@data-osc-photo]')->length);
pin('item-edit: exactly one tile is the cover', 1, dom('item-edit')->query('//span[@class="osc-photo-cover"]')->length);
pin(
    'item-edit: the cover is the first photo',
    '101.jpg',
    dom('item-edit')->query('//div[@data-osc-photo][1]/@data-label')->item(0)->nodeValue
);
check('item-edit: the photo grid is inside the form', id_in_form('item-edit', 'photos-label'));
check('item-add: the photo grid is inside the form', id_in_form('item-add', 'photos-label'));

// The save attaches photos in the order it is handed them and stores no order, so the
// cover can only be chosen while every tile is still staged.
pin(
    'item-edit: an attached photo offers no cover control',
    0,
    dom('item-edit')->query('//button[@data-osc-photo-cover]')->length
);
pin('item-add: but the empty grid may still choose one', '1',
    dom('item-add')->query('//div[@data-osc-photos]/@data-cover')->item(0)->nodeValue);

/* ----------------------------------------------------------------------------
 * The page editor.
 * ------------------------------------------------------------------------- */

$pageEdit = array(
    'page'             => array('hidden', 'pages'),
    'action'           => array('hidden', 'edit_post'),
    'id'               => array('hidden', '9'),
    'en_US#s_title'    => array('text', 'About us'),
    'en_US#s_text'     => array('textarea', '<p>Who we are.</p>'),
    'es_ES#s_title'    => array('text', 'Sobre nosotros'),
    'es_ES#s_text'     => array('textarea', '<p>Quienes somos.</p>'),
    'meta[template]'   => array('select', 'landing'),
    's_internal_name'  => array('text', 'about-us'),
    'b_link'           => array('checkbox', 'checked:1'),
);

harness_section('the page editor posts every name the save path reads');

foreach ($pageEdit as $name => $spec) {
    pin_field('page-edit', $name, $spec[0], $spec[1]);
}

harness_section('the page add form is the same form without the record');

foreach ($pageEdit as $name => $spec) {
    if ($name === 'id') {
        pin('page-add: no control named id', 0, count(controls('page-add', 'id')));
        continue;
    }
    if ($name === 'action') {
        pin_field('page-add', 'action', 'hidden', 'add_post');
        continue;
    }
    pin("page-add: one control named $name", 1, count(controls('page-add', $name)));
}

pin_shape(
    'page-add: the footer-link box starts unticked',
    'page-add',
    'b_link',
    array('type' => 'checkbox', 'in_form' => true, 'value' => 'unchecked:1')
);

harness_section('the page editor keeps the plugin hook inside the form');

foreach (array('page-edit', 'page-add') as $screen) {
    pin_field($screen, 'plugin_meta_probe', 'text', 'from-a-plugin');
    $probeParent = dom($screen)->query('//input[@name="plugin_meta_probe"]')->item(0)?->parentNode;
    pin("$screen: page_meta output sits in a plain block div", array('div', ''), array($probeParent?->nodeName, $probeParent instanceof DOMElement ? $probeParent->getAttribute('class') : null));
}

harness_section('a language that is off but holds the text gets a tab');

// Its own database: English (UK) is the only language on, English (US) and Spanish are off.
define('OFF_DB', scratchdb_name('osc_admin_editor_fields_off'));
$offAdmin = editor_database(OFF_DB);
seed_locale($offAdmin, 'en_GB', 'English (UK)');
$offAdmin->query('UPDATE ' . DB_TABLE_PREFIX . "t_locale SET b_enabled = 0 WHERE pk_c_code IN ('en_US', 'es_ES')");
osc_set_preference('language', 'en_GB');

// Per editor: the off language's controls and their values, then the main language's names.
$offEditors = array(
    'page-edit-off'     => array(array('en_US#s_title' => 'About us', 'en_US#s_text' => '<p>Who we are.</p>'), array('en_GB#s_title', 'en_GB#s_text')),
    'item-edit-off'     => array(array('title[en_US]' => 'A red bicycle', 'description[en_US]' => '<p>Barely used.</p>'), array('title[en_GB]', 'description[en_GB]')),
    'email-edit-off'    => array(array('en_US#s_title' => 'Your alert', 'en_US#s_text' => '<p>Confirm it.</p>'), array('en_GB#s_title', 'en_GB#s_text')),
    'category-edit-off' => array(array('en_US#s_name' => 'Bikes', 'en_US#s_description' => 'Two wheels.'), array('en_GB#s_name', 'en_GB#s_description')),
);
$offScreens = array();
foreach ($offEditors as $screen => [$offFields, $mainNames]) {
    $offHtml = $offScreens[$screen] = editor_screen(OFF_DB, $screen);
    $off     = test_html_xpath($offHtml);
    $valueOf = static function (string $name) use ($off): array {
        return array_map(
            static fn ($n) => $n->nodeName === 'textarea' ? $n->textContent : $n->getAttribute('value'),
            iterator_to_array($off->query('//*[@name="' . $name . '"]'))
        );
    };
    pin(
        "$screen: the tabs are the main language, then the off one marked off",
        array('English (UK)', 'English · off'),
        array_map(
            static fn ($a) => trim(preg_replace('/\s*\(Your admin language\)/', '', $a->textContent)),
            iterator_to_array($off->query('//*[contains(@class,"osc-tab")][ul/li/a[contains(., "· off")]]/ul/li/a'))
        )
    );
    foreach ($offFields as $name => $value) {
        pin("$screen: $name is drawn with its text", array($value), $valueOf($name));
    }
    pin("$screen: the main language starts empty", array(''), $valueOf($mainNames[0]));
    pin("$screen: an off language with no text gets no control", array(), $valueOf(str_replace('en_GB', 'es_ES', $mainNames[0])));
    $note = $off->query('//p[contains(@class,"osc-off-locale")]');
    pin("$screen: one note", 1, $note->length);
    check(
        "$screen: it sits in the English (US) panel and says the language is off",
        $note->length === 1 && str_contains($note->item(0)->parentNode->getAttribute('id'), 'en_US')
            && str_contains($offHtml, 'This language is off on the site. Visitors see this text when their language has none.')
    );
    $copy = $off->query('//button[@data-osc-copy]');
    pin(
        "$screen: the copy button names the main language and copies each field into it",
        array('Copy to English (UK)', array_map(null, array_keys($offFields), $mainNames)),
        $copy->length === 1
            ? array(trim($copy->item(0)->textContent), json_decode($copy->item(0)->getAttribute('data-osc-copy'), true))
            : null
    );
}
foreach (array('page-edit', 'item-edit', 'email-edit', 'category-edit') as $screen) {
    $onHtml = in_array($screen, array('page-edit', 'item-edit'), true) ? screen($screen) : editor_screen(EDITOR_DB, $screen);
    pin("$screen: no note when every language with text is on", 0, test_html_xpath($onHtml)->query('//p[contains(@class,"osc-off-locale")]')->length);
}
$offHtml = $offScreens['page-edit-off'];

// In Chrome with the rich-text editor: the button fills the main language and shows its tab.
$copied = chrome_page_reading(
    (string) preg_replace('~<script\b.*?</script>~s', '', $offHtml),
    array('../../../../oc-includes/assets/tinymce/tinymce.min.js', 'ui-osc.js', 'editor.js'),
    <<<'JS'
window.addEventListener('load', function () {
    var tries = 0;
    function field(name) { return document.querySelector('[name="' + name + '"]'); }
    function run() {
        var body = field('en_GB#s_text');
        var dest = window.tinymce ? window.tinymce.get(body.id) : null;
        var source = window.tinymce ? window.tinymce.get(field('en_US#s_text').id) : null;
        if (!(dest && dest.initialized && source && source.initialized) && tries++ < 40) {
            setTimeout(run, 100);
            return;
        }
        document.querySelector('[data-osc-copy]').click();
        document.getElementById('osc-out').textContent = JSON.stringify({
            editor: !!dest,
            title: field('en_GB#s_title').value,
            body: dest ? dest.getContent() : '',
            textarea: body.value,
            shown: Array.prototype.slice.call(document.querySelectorAll('.field-translate-panel'))
                .filter(function (panel) { return !panel.hidden; })
                .map(function (panel) { return panel.id.indexOf('en_GB') !== -1; })
        });
    }
    run();
});
JS
);
if ($copied !== null) {
    pin(
        'clicking Copy fills the main language through the rich-text editor and shows that tab',
        array('editor' => true, 'title' => 'About us', 'body' => '<p>Who we are.</p>', 'textarea' => '<p>Who we are.</p>', 'shown' => array(true, true)),
        $copied
    );
}

harness_section('no field is disabled, on any screen');

// A disabled control is left out of the POST entirely, so a field marked read-only that
// way arrives empty and the save either refuses it or stores nothing. The system-page
// editor was unsavable for exactly this reason. Read-only is the attribute that posts.
foreach (array('item-edit', 'item-add', 'page-edit', 'page-add') as $screen) {
    $disabled = array();
    foreach (dom($screen)->query('//input[@name] | //select[@name] | //textarea[@name]') as $node) {
        if ($node instanceof DOMElement && $node->hasAttribute('disabled')) {
            $disabled[] = $node->getAttribute('name');
        }
    }
    sort($disabled);
    pin($screen . ': no named control is disabled', array(), $disabled);
}

harness_section('shop mode and classifieds mode on the listing form');
pin('classifieds: no sell fields', 0, dom('item-add')->query('//*[contains(@class,"osc-sell-fields")]')->length);
pin('classifieds: no product controls', 0, count(controls('item-add', 'product[sell]')));
pin('shop: the sell fields are there, in Price and stock', 1, dom('item-add-shop')->query('//*[@id="sec-price"]//*[contains(@class,"osc-sell-fields")]')->length);
$sell = controls('item-add-shop', 'product[sell]');
pin('shop: a new product starts ticked as sellable', true, $sell !== array() && $sell[count($sell) - 1]->hasAttribute('checked'));
pin('shop: the contact name defaults to the shop', 'Demo shop', controls('item-add-shop', 'contactName')[0]->getAttribute('value'));
pin('shop: the contact e-mail defaults to the shop e-mail', 'shop@example.test', controls('item-add-shop', 'contactEmail')[0]->getAttribute('value'));
pin('classifieds: the contact fields start empty', '', controls('item-add', 'contactName')[0]->getAttribute('value'));
check('shop: the form says product', strpos(screen('item-add-shop'), 'Add product') !== false);

harness_section('the listing form is drawn as sections, in order');

/**
 * The ids of the sections drawn in the main column, in document order.
 *
 * @param string $screen
 *
 * @return string[]
 */
function section_ids(string $screen): array
{
    $ids = array();
    foreach (dom($screen)->query('//*[@id="left-side"]//*[starts-with(@id,"sec-")]') as $node) {
        $ids[] = $node->getAttribute('id');
    }

    return $ids;
}

$classifiedsOrder = array('sec-product', 'sec-photos', 'sec-price', 'sec-details', 'sec-location', 'sec-seller');
$shopOrder        = array('sec-product', 'sec-photos', 'sec-price', 'sec-options', 'sec-details', 'sec-location', 'sec-seller');
$shippingOrder    = array('sec-product', 'sec-photos', 'sec-price', 'sec-options', 'sec-shipping', 'sec-details', 'sec-location', 'sec-seller');
foreach (array('item-add' => $classifiedsOrder, 'item-edit' => $classifiedsOrder, 'item-add-shop' => $shopOrder, 'item-edit-shop' => $shopOrder, 'item-add-shop-shipping' => $shippingOrder) as $screen => $order) {
    pin("$screen: the sections, in order", $order, section_ids($screen));
    check("$screen: #plugin-hook sits in Details", dom($screen)->query('//*[@id="sec-details"]//*[@id="plugin-hook"]')->length === 1);
    check("$screen: and is still inside the form", id_in_form($screen, 'plugin-hook'));
    check("$screen: the price sits in its section", dom($screen)->query('//*[@id="sec-price"]//input[@id="price"]')->length === 1);
    check("$screen: the contact e-mail sits in Seller", dom($screen)->query('//*[@id="sec-seller"]//input[@id="contactEmail"]')->length === 1);
    check("$screen: the place field sits in Location", dom($screen)->query('//*[@id="sec-location"]//input[@name="city"][@role="combobox"]')->length === 1);

    $rail = array();
    foreach (dom($screen)->query('//*[@id="right-side"]/*') as $node) {
        $rail[] = $node->getAttribute('class');
    }
    pin("$screen: the rail holds Publishing and the section list", 2, count($rail));
    check("$screen: Publishing comes first", isset($rail[0]) && str_contains($rail[0], 'osc-publish'));
    check("$screen: then the section list", isset($rail[1]) && str_contains($rail[1], 'osc-toc'));
    pin("$screen: Publishing is titled so", 'Publishing', trim((string)dom($screen)->query('//*[@id="right-side"]//*[contains(@class,"osc-publish")]//h3')->item(0)?->textContent));

    $links = array();
    foreach (dom($screen)->query('//*[contains(@class,"osc-toc")]//a') as $node) {
        $links[] = ltrim($node->getAttribute('href'), '#');
    }
    pin("$screen: the section list links every section drawn", $order, $links);

    check("$screen: the save bar offers Cancel back to the list",
        dom($screen)->query('//*[contains(@class,"form-actions")]//a[normalize-space(.)="Cancel"][@href="http://localhost/oc-admin/index.php?page=items"]')->length === 1);
}

foreach (array('item-add', 'item-edit') as $screen) {
    pin("$screen: classifieds posts no product field", 0, dom($screen)->query('//*[starts-with(@name,"product[")]')->length);
    pin("$screen: classifieds draws Location open, not folded", 0, dom($screen)->query('//details[@id="sec-location" or @id="sec-seller"]')->length);
    pin("$screen: the form says which mode it is in", 'classifieds', dom($screen)->query('//*[@id="adminItemForm"]/@data-osc-mode')->item(0)?->nodeValue);
}
pin('item-add-shop: the form says which mode it is in', 'shop', dom('item-add-shop')->query('//*[@id="adminItemForm"]/@data-osc-mode')->item(0)?->nodeValue);
pin('item-add: the form says it is new', '1', dom('item-add')->query('//*[@id="adminItemForm"]/@data-osc-new')->item(0)?->nodeValue);
pin('item-edit: the form says it is not', '0', dom('item-edit')->query('//*[@id="adminItemForm"]/@data-osc-new')->item(0)?->nodeValue);

harness_section('shop mode folds Location and Seller until they hold an error');

foreach (array('sec-location', 'sec-seller') as $id) {
    $node = dom('item-add-shop')->query('//*[@id="' . $id . '"]')->item(0);
    pin("item-add-shop: #$id is a details", 'details', $node?->nodeName);
    check("item-add-shop: #$id starts closed", $node instanceof DOMElement && !$node->hasAttribute('open'));
}
$seller   = dom('item-add-shop-err')->query('//*[@id="sec-seller"]')->item(0);
$location = dom('item-add-shop-err')->query('//*[@id="sec-location"]')->item(0);
check('item-add-shop-err: Seller holds an error, so it is open', $seller instanceof DOMElement && $seller->hasAttribute('open'));
check('item-add-shop-err: Location holds none, so it stays closed', $location instanceof DOMElement && !$location->hasAttribute('open'));
pin('item-add-shop-err: Seller says how many to fix', '1 to fix',
    trim((string)dom('item-add-shop-err')->query('//*[@id="sec-seller"]//*[contains(@class,"osc-panel-hint") and contains(@class,"is-error")]')->item(0)?->textContent));
pin('item-add-shop-err: so does Product', '1 to fix',
    trim((string)dom('item-add-shop-err')->query('//*[@id="sec-product"]//*[contains(@class,"osc-panel-hint") and contains(@class,"is-error")]')->item(0)?->textContent));
pin('item-add-shop-err: Price has nothing to fix', 0,
    dom('item-add-shop-err')->query('//*[@id="sec-price"]//*[contains(@class,"is-error")]')->length);

$fixOf = static fn (string $screen, string $id): string => trim((string)dom($screen)->query('//*[@id="' . $id . '"]//*[contains(@class,"osc-panel-hint") and contains(@class,"is-error")]')->item(0)?->textContent);
check('item-add-shop-refused: the banner counts five', str_contains((string)dom('item-add-shop-refused')->query('//*[@id="error_list"]//strong')->item(0)?->textContent, '5 things'));
pin('item-add-shop-refused: Product holds the title, both descriptions and the category', '4 to fix', $fixOf('item-add-shop-refused', 'sec-product'));
pin('item-add-shop-refused: Location holds the city', '1 to fix', $fixOf('item-add-shop-refused', 'sec-location'));
$location = dom('item-add-shop-refused')->query('//*[@id="sec-location"]')->item(0);
pin('item-add-shop-refused: the city refusal shows under the place field', 'City too short.', trim((string)dom('item-add-shop-refused')->query('//*[@id="sec-location"]//p[@id="city-error"]')->item(0)?->textContent));
check('item-add-shop-refused: so the folded Location opens', $location instanceof DOMElement && $location->hasAttribute('open'));

harness_section('Sell online is a switch that still posts product[sell]');

foreach (array('item-add-shop-shipping', 'item-edit-shop-shipping') as $screen) {
    $sell = controls($screen, 'product[sell]');
    pin("$screen: two controls carry product[sell]", 2, count($sell));
    pin("$screen: the hidden 0 comes first", array('hidden', '0'), isset($sell[0]) ? array($sell[0]->getAttribute('type'), $sell[0]->getAttribute('value')) : null);
    pin("$screen: then the switch", array('checkbox', 'product-sell', 'switch', '1'), isset($sell[1])
        ? array($sell[1]->getAttribute('type'), $sell[1]->getAttribute('id'), $sell[1]->getAttribute('role'), $sell[1]->getAttribute('value'))
        : null);
    check("$screen: Sell online is drawn as the same switch as the options one",
        dom($screen)->query('//div[contains(@class,"form-check") and contains(@class,"form-switch")]/input[@id="product-sell"][contains(@class,"form-check-input")]/following-sibling::label[@for="product-sell"][@class="form-check-label"]/following-sibling::div[@class="form-text"]')->length === 1);
    foreach (array('product-compareAt', 'product-sku', 'product-stock') as $id) {
        check("$screen: #$id sits in Price and stock, shown only for a plain sellable product",
            dom($screen)->query('//*[@id="sec-price"]//*[@data-osc-needs-sell]//*[@data-variant-default]//input[@id="' . $id . '"]')->length === 1);
    }
    check("$screen: no node is toggled by both Sell online and the options switch",
        dom($screen)->query('//*[@data-osc-needs-sell][@data-variant-default or @data-variant-with-options]')->length === 0);
    check("$screen: the weight sits in Shipping, for a plain physical product",
        dom($screen)->query('//*[@id="sec-shipping"]//*[@data-osc-physical-only]//*[@data-variant-default]//input[@id="product-weight"]')->length === 1);
    check("$screen: the shipping class sits in Shipping",
        dom($screen)->query('//*[@id="sec-shipping"]//*[@data-osc-physical-only]//input[@id="product-shippingClass"]')->length === 1);
    check("$screen: the options switch and editor sit in Options",
        dom($screen)->query('//*[@id="sec-options"]//input[@id="product-has-options"]')->length === 1
        && dom($screen)->query('//*[@id="sec-options"]//*[@data-variant-editor]')->length === 1);
    foreach (array('sec-options', 'sec-shipping') as $id) {
        check("$screen: #$id needs Sell online", dom($screen)->query('//*[@id="' . $id . '"][@data-osc-needs-sell]')->length === 1);
    }
    check("$screen: a quiet line for a product not sold online", dom($screen)->query('//*[@id="sec-price"]//*[@data-osc-not-selling]')->length === 1);
    check("$screen: a line for a digital product", dom($screen)->query('//*[@id="sec-shipping"]//*[@data-osc-digital-only]')->length === 1);
    check("$screen: notes for a product with options", dom($screen)->query('//*[@data-variant-with-options]')->length === 2);
}

harness_section('no Shipping section without a shipping plugin');
$weighed = static fn (string $name): array => array_map(
    static fn (DOMElement $n): array => array($n->getAttribute('type'), $n->getAttribute('value'), in_form($n)),
    controls('item-add-shop-weighed', $name)
);
pin('core\'s Standard delivery alone draws no Shipping section', 0, dom('item-add-shop-weighed')->query('//*[@id="sec-shipping"]')->length);
pin('a plugin that only says the cart ships nothing draws none either', 0, dom('item-add-shop-noship')->query('//*[@id="sec-shipping"]')->length);
pin('a shipping plugin on the typed event draws it', 1, dom('item-add-shop-typedship')->query('//*[@id="sec-shipping"]')->length);
pin('the saved weight is kept in a hidden field', array(array('hidden', '250', true)), $weighed('product[weight]'));
pin('and the saved shipping class', array(array('hidden', 'bulky', true)), $weighed('product[shippingClass]'));

harness_section('each option row has its own shipping class');

$ship = controls('item-add-shop-variants', 'product[variants][0][shippingClass]');
pin('item-add-shop-variants: a visible text box holds the row\'s class', array(1, 'text', 'bulky', '40'), array(
    count($ship), $ship[0]?->getAttribute('type'), $ship[0]?->getAttribute('value'), $ship[0]?->getAttribute('maxlength'),
));
check('item-add-shop-variants: the rows have a Shipping class column',
    dom('item-add-shop-variants')->query('//table[contains(@class,"osc-variant-table")]//th[.="Shipping class"]')->length === 1);
// In Chrome with variants.js: add the value M to the first option and generate the rows.
$added = chrome_page_reading((string) preg_replace('~<script\b.*?</script>~s', '', screen('item-add-shop-variants')), array('variants.js'), <<<'JS'
document.addEventListener('DOMContentLoaded', function () {
    var editor = document.querySelector('[data-variant-editor]');
    var input = editor.querySelector('[data-option] [data-chip-input]');
    input.value = 'M';
    input.dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', bubbles: true}));
    editor.querySelector('[data-generate]').click();
    var box = editor.querySelectorAll('[data-row]')[1].querySelector('input[data-field="shippingClass"]');
    document.getElementById('osc-out').textContent = JSON.stringify(box ? [box.name, box.type, box.maxLength] : 'no box');
});
JS);
if ($added !== null) {
    pin('a row added in the browser gets the same box', array('product[variants][1][shippingClass]', 'text', 40), $added);
}

harness_section('page form: the Blocks card is a summary');

$editUrl = 'http://localhost/oc-admin/index.php?page=pages&action=blocks&id=9';
$q       = dom('page-builder');
check('page-builder: Edit blocks links to the blocks screen',
    $q->query('//a[@id="page-blocks-edit"][@href="' . $editUrl . '"]')->length === 1);
check('page-builder: the count line says how many blocks',
    str_contains((string) $q->query('//*[contains(@class,"page-blocks-line")]')->item(0)?->textContent, '2 blocks'));
check('page-builder: one chip per block', $q->query('//ul[contains(@class,"page-blocks-chips")]/li')->length === 2);
check('page-builder: a block name is escaped',
    str_contains(screen('page-builder'), 'Intro &lt;b&gt;one&lt;/b&gt;') && !str_contains(screen('page-builder'), 'Intro <b>one'));
check('page-builder: a hidden block says so',
    str_contains((string) $q->query('//ul[contains(@class,"page-blocks-chips")]/li')->item(1)?->textContent, '(hidden)')
    && !str_contains((string) $q->query('//ul[contains(@class,"page-blocks-chips")]/li')->item(0)?->textContent, '(hidden)'));
check('page-builder: no draft note without a draft', $q->query('//*[@id="page-blocks-draft"]')->length === 0);
check('page-builder-draft: the draft note shows',
    dom('page-builder-draft')->query('//*[@id="page-blocks-draft"][@role="status"]')->length === 1);
check('page-builder-empty: a quiet line, still an Edit blocks button',
    str_contains(screen('page-builder-empty'), 'No blocks yet.')
    && dom('page-builder-empty')->query('//a[@id="page-blocks-edit"]')->length === 1
    && dom('page-builder-empty')->query('//ul[contains(@class,"page-blocks-chips")]/li')->length === 0);
check('page-builder-new: blocks are edited after the first save, with no Edit blocks',
    str_contains(screen('page-builder-new'), 'Blocks are edited after you save the page with the Page builder template.')
    && dom('page-builder-new')->query('//*[@id="page-blocks-edit"]')->length === 0);

foreach (array('page-builder', 'page-builder-draft', 'page-builder-empty', 'page-builder-new') as $screen) {
    foreach (array('pageBlockDialog', 'pageBlockForm', 'page_block_', 'page_builder_id', 'js-page-block') as $gone) {
        check("$screen: no $gone", !str_contains(screen($screen), $gone));
    }
}

exit(harness_result());

/* file end: ./tests/unit/admin/admin-editor-fields.php */
