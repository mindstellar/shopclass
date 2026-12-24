<?php if (!defined('OC_ADMIN')) {
    exit('Direct access is not allowed.');
}
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2014 Osclass (original work, licensed under the Apache License 2.0)
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. The original
 * Osclass code it derives from was licensed under the Apache License 2.0.
 * See LICENSE (GPL-3.0) and LICENSE-APACHE (Apache-2.0).
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use mindstellar\listing\form\ListingForm;
use mindstellar\listing\form\ListingFormPrinter;

osc_enqueue_style('osc-ui-common');
osc_enqueue_script('osc-place-field');
osc_enqueue_script('tiny_mce');
osc_enqueue_script('admin-editor');
if (osc_is_shop_mode()) {
    osc_enqueue_script('admin-variants');
}

// The photo grid stages its uploads against this token, and the token is a cookie. Ask for
// it before the page prints: two photos chosen at once upload at the same time, and with no
// cookie yet each request would mint a token of its own and only one would survive.
if (osc_images_enabled_at_items()) {
    osc_upload_token();
}

$new_item = __get('new_item');

/**
 * One label from the listing form's copy, keyed by name.
 *
 * @param string $return One of 'title', 'subtitle', 'button', 'view' or 'back'
 *
 * @return string
 */
function customText($return = 'title')
{
    $product = osc_is_shop_mode();
    if ($return === 'button' && !__get('new_item')) {
        return __('Save changes');
    }

    return match ($return) {
        'view' => $product ? __('View product') : __('View listing'),
        'back' => $product ? __('Back to products') : __('Back to listings'),
        'subtitle', 'button' => __get('new_item')
            ? ($product ? __('Add product') : __('Add listing'))
            : ($product ? __('Edit product') : __('Edit listing')),
        default => $product ? _x('Product', 'item for sale') : __('Listing'),
    };
}

/**
 * Filter callback for `admin_title`: prefix the browser title with the form's subtitle.
 *
 * @param string $string
 *
 * @return string
 */
function customPageTitle($string)
{
    return sprintf('%s &raquo; %s', customText('subtitle'), $string);
}

osc_add_filter('admin_title', 'customPageTitle');

/**
 * Emit the listing form's scripts: the price the site's locale writes, plus the location
 * and photo widgets.
 *
 * @return void
 */
function customHead()
{
    if (osc_locale_thousands_sep() != '' || osc_locale_dec_point() != '') { ?>
    <script type="text/javascript">
        document.addEventListener('DOMContentLoaded', function () {
            var priceInput = document.getElementById('price');
            if (priceInput) {
                priceInput.addEventListener('blur', function () {
                    var price = priceInput.value;
                    <?php if (osc_locale_thousands_sep()) { ?>
                    while (price.indexOf('<?php echo osc_esc_js(osc_locale_thousands_sep());  ?>') !== -1) {
                        price = price.replace('<?php echo osc_esc_js(osc_locale_thousands_sep());  ?>', '');
                    }
                    <?php } ?>
                    <?php if (osc_locale_dec_point() != '') { ?>
                    var tmp = price.split('<?php echo osc_esc_js(osc_locale_dec_point())?>');
                    if (tmp.length > 2) {
                        price = tmp[0] + '<?php echo osc_esc_js(osc_locale_dec_point())?>' + tmp[1];
                    }
                    <?php } ?>
                    priceInput.value = price;
                });
            }
        });
    </script>
        <?php
    } ?>
    <?php ItemForm::location_javascript_new('admin'); ?>
    <?php
}

osc_add_hook('admin_header', 'customHead', 10);

$new_item = __get('new_item');
$actions  = __get('actions');

osc_add_filter('render-wrapper', 'render_offset');
/**
 * Filter callback for `render-wrapper`: the CSS class the page wrapper renders with.
 *
 * @return string
 */
function render_offset()
{
    return 'row-offset';
}

// What was typed wins over what is stored, so a rejected save comes back with the
// submission still in it. The keys are the posted names, as the form classes read them.
$itemErrors  = __get('editorErrors');
$itemErrors  = is_array($itemErrors) ? $itemErrors : array();
$itemRecord  = $new_item ? null : osc_item();
$itemSession = Session::getInstance()->_getForm();
$itemSession = is_array($itemSession) ? $itemSession : array();
/**
 * One field's value: what was submitted if a rejected save put it there, else what is stored.
 *
 * @param string $name  The posted name
 * @param mixed  $value The stored value
 *
 * @return string
 */
$itemTyped = static function ($name, $value) use ($itemSession) {
    if (array_key_exists($name, $itemSession) && (string)$itemSession[$name] !== '') {
        return (string)$itemSession[$name];
    }

    return $value === null ? '' : (string)$value;
};

$itemLocales = array();
$itemTitles  = array();
$itemBodies  = array();
$sessionTitles = Session::getInstance()->_getForm('title');
$sessionBodies = Session::getInstance()->_getForm('description');
// A language that is off but holds this listing's text gets a tab too, with a note.
$itemOffLocales  = \mindstellar\admin\ui\Field::offLocales((array)($itemRecord['locale'] ?? array()), \mindstellar\admin\ui\Field::LISTING_TEXT);
$itemEditLocales = \mindstellar\admin\ui\Field::siteLocales();
foreach ($itemOffLocales as $code => $name) {
    $itemEditLocales[] = array('pk_c_code' => $code, 's_name' => $name);
}
foreach ($itemEditLocales as $itemLocale) {
    $code               = $itemLocale['pk_c_code'];
    $itemLocales[$code] = $itemLocale['s_name'];
    // Named before the filter runs, because the hook reference is generated from these
    // call sites and a plugin author should read what it is given, not how it was found.
    $title              = $sessionTitles[$code] ?? $itemRecord['locale'][$code]['s_title'] ?? '';
    $description        = $sessionBodies[$code] ?? $itemRecord['locale'][$code]['s_description'] ?? '';
    $itemTitles[$code]  = osc_apply_filter('admin_item_title', $title, $itemRecord, $itemLocale);
    $itemBodies[$code]  = osc_apply_filter('admin_item_description', $description, $itemRecord, $itemLocale);
}
[$itemLocales, $itemNotes] = \mindstellar\admin\ui\Field::offLocaleTabs($itemLocales, $itemOffLocales, array('title[%s]', 'description[%s]'));

// Photos uploaded before the save and refused by it: they are still in uploads/temp/ and
// still posted, so the grid draws them again. Each name is checked the way the save checks
// it -- a bare file name, staged under this form's own upload token -- because a name from
// the request would otherwise become the src of an <img> and a value the next post carries.
$itemStaged = array();
$posted     = Params::getParam('ajax_photos');
if (is_array($posted) && $posted !== array()) {
    $stagedDir   = osc_content_path() . 'uploads/temp/';
    $stagedStore = ItemTmpUpload::getInstance();
    $stagedToken = osc_upload_token();
    // The same ceiling the save stops at, so the screen shows what would be attached and
    // a long list costs no more lookups here than it does there.
    $stagedRoom  = max(1, (int)osc_max_images_per_item());
    foreach ($posted as $stagedName) {
        if ($stagedRoom-- <= 0) {
            break;
        }
        if (!is_string($stagedName) || $stagedName === '' || basename($stagedName) !== $stagedName) {
            continue;
        }
        if ($stagedStore->belongsToToken($stagedToken, $stagedName) && is_file($stagedDir . $stagedName)) {
            $itemStaged[] = $stagedName;
        }
    }
}

// The chosen category: the record's, or the one a rejected save or a link carried.
$itemCatId = $itemTyped('catId', $itemRecord['fk_i_category_id'] ?? Params::getParam('catId'));

$itemBackUrl = osc_admin_base_url(true) . '?page=items';
$itemViewUrl = $new_item ? '' : osc_item_url();

// The record's state, its facts and the links that change it, all built by the controller:
// the view draws them, it does not decide them.
$itemStatus  = is_array(__get('itemStatus')) ? __get('itemStatus') : array();
$itemFacts   = is_array(__get('itemFacts')) ? __get('itemFacts') : array();
$itemMoves   = is_array(__get('itemActions')) ? __get('itemActions') : array();
$itemUser    = is_array(__get('itemUser')) ? __get('itemUser') : null;

$itemShop    = osc_is_shop_mode();
$listingEditor = AdminThemes::getInstance()->supports('listing-editor');

/** The help under a seller field: what the admin wrote for it, then the form's own note. */
$itemHelp = static fn (string $name, string $note): string => trim(ListingFormPrinter::words($name)['help'] . ' ' . $note);

// Sell online: one default row for a plain product, or option rows (Colour x Size ...).
$sellValues = (is_array(__get('itemProduct')) ? __get('itemProduct') : array()) + array_fill_keys(array('sku', 'price', 'compareAt', 'stock', 'weight', 'shippingClass'), '')
    + array('sell' => false, 'hasOptions' => false, 'options' => array(), 'variants' => array(), 'photos' => array(), 'errors' => array());

// How many refusals each section holds, so it can say "N to fix" and a folded one opens.
$itemFixKeys = array(
    'sec-product'  => array('title', 'description', 'catId'),
    'sec-price'    => array('price', 'currency', 'product'),
    'sec-seller'   => array('contactName', 'contactEmail', 'contactPhone', 'showEmail'),
    'sec-location' => array('countryId', 'country', 'region', 'regionId', 'city', 'cityId', 'cityArea', 'zip', 'address'),
);
// A refused save's lines name their field by pointer; a line naming none belongs to the product.
$itemFixPointers = array(
    'title' => 'sec-product', 'description' => 'sec-product', 'category_id' => 'sec-product', 'owner_id' => 'sec-seller',
    'photos' => 'sec-photos', 'price' => 'sec-price', 'currency' => 'sec-price', 'custom_fields' => 'sec-details',
    'contact_name' => 'sec-seller', 'contact_email' => 'sec-seller', 'contact_phone' => 'sec-seller',
    'country' => 'sec-location', 'region' => 'sec-location', 'region_id' => 'sec-location', 'city' => 'sec-location',
    'city_id' => 'sec-location', 'city_area' => 'sec-location', 'address' => 'sec-location', 'zip' => 'sec-location',
);
$itemErrorFields = is_array(__get('editorErrorFields')) ? __get('editorErrorFields') : array();
$itemFix         = array();
$itemFixAdd      = static function (string $sectionId) use (&$itemFix) {
    $itemFix[$sectionId] = ($itemFix[$sectionId] ?? 0) + 1;
};
foreach ($itemErrors as $errorKey => $errorText) {
    if (is_int($errorKey)) {
        if ($itemErrorFields === array()) {
            $itemFixAdd('sec-product');
        }
        continue;
    }
    if ($listingEditor && $itemShop && $errorKey === 'product') {
        $itemFixAdd('sec-product');
        continue;
    }
    $errorKey = strtok($errorKey, '[');
    $found    = 'sec-product';
    foreach ($itemFixKeys as $sectionId => $sectionKeys) {
        if (in_array($errorKey, $sectionKeys, true)) {
            $found = $sectionId;
        }
    }
    $itemFixAdd($found);
}
foreach ($itemErrorFields as $pointer) {
    $parts = explode('/', trim((string)$pointer, '/'));
    if ($parts[0] === 'product') {
        $itemFixAdd(in_array($parts[1] ?? '', array('options', 'variants', 'variant'), true) ? 'sec-options' : 'sec-price');
    } else {
        $itemFixAdd($itemFixPointers[$parts[0]] ?? 'sec-product');
    }
}
// A section this form does not draw hands its count to the first one, so the counts still add up.
$itemDrawn = array(
    'sec-photos'  => osc_images_enabled_at_items(),
    'sec-price'   => $itemShop || osc_price_enabled_at_items(),
    'sec-options' => $itemShop,
);
foreach ($itemDrawn as $sectionId => $drawn) {
    if (!$drawn && isset($itemFix[$sectionId])) {
        $itemFix['sec-product'] = ($itemFix['sec-product'] ?? 0) + $itemFix[$sectionId];
        unset($itemFix[$sectionId]);
    }
}
$itemToc = array();

/** One single-row product field: product[key], drawn stacked. */
$itemSellField = static function (string $key, string $label, string $inputmode, int $maxlength, string $help = '', string $suffix = '') use ($sellValues) {
    $attrs = array('autocomplete' => 'off');
    if ($inputmode !== '') {
        $attrs['inputmode'] = $inputmode;
    }
    if ($maxlength > 0) {
        $attrs['maxlength'] = (string)$maxlength;
    }
    osc_admin_field(array(
        'type'   => 'text',
        'id'     => 'product-' . $key,
        'name'   => 'product[' . $key . ']',
        'label'  => $label,
        'layout' => 'stacked',
        'width'  => $inputmode === '' ? 'text' : 'num',
        'value'  => $sellValues[$key],
        'help'   => $help,
        'suffix' => $suffix,
        'attrs'  => $attrs,
    ));
};

$headActions = array();
if ($itemViewUrl !== '') {
    $headActions[] = array(
        'label' => customText('view'),
        'url'   => $itemViewUrl,
        'icon'  => 'bi-box-arrow-up-right',
        'attrs' => array('target' => '_blank', 'rel' => 'noopener'),
    );
}
$headActions[] = array('label' => customText('back'), 'url' => $itemBackUrl, 'variant' => 'dim');

osc_admin_page(array(
    'section' => static fn () => customText('title'),
    'heading' => customText('subtitle') . ($listingEditor && !$new_item ? ' #' . (int)osc_item_id() : ''),
    'buttons' => $headActions,
));

osc_current_admin_theme_path('parts/header.php'); ?>
<?php osc_admin_body_open(array(
    'id'    => 'adminItemForm',
    'class' => trim(AdminThemes::getInstance()->classFor('editor')),
    'attrs' => array('data-osc-mode' => $itemShop ? 'shop' : 'classifieds', 'data-osc-new' => $new_item ? '1' : '0'),
)); ?>
    <?php
    // The surface the browser-side validator writes its refusals into. It is drawn only
    // when the server left it empty: a rejected save fills the same id from inside the
    // form, and two of them would be one id twice.
    if ($itemErrors === array()) {
        echo '<ul id="error_list"></ul>';
    }

    osc_admin_editor_open(array(
        'id'           => 'item-form',
        // The shipped validator finds this form by name, and so do plugins.
        'name'         => 'item',
        'page'         => 'items',
        'action'       => $new_item ? 'post_item' : 'item_edit_post',
        'fields'       => $new_item
            ? array()
            : array('id' => osc_item_id(), 'secret' => osc_item_secret()),
        'upload'       => true,
        'main_id'      => 'left-side',
        'errors'       => $itemErrors,
        'error_labels' => array(
            'title'       => ListingFormPrinter::label('title'),
            'description' => ListingFormPrinter::label('description'),
        ),
        'error_ids'    => array(
            'title'       => osc_admin_field_id(array('name' => 'title')),
            'description' => osc_admin_field_id(array('name' => 'description')),
        ),
    ));

    /** Open one form section, adding "N to fix" to its hint and listing it in "On this page". */
    $itemSection = static function (string $id, string $title, string $hint, array $opts = array()) use (&$itemFix, &$itemToc) {
        $hints = $hint === '' ? array() : array($hint);
        $fix   = $itemFix[$id] ?? 0;
        if ($fix > 0) {
            $hints[] = array('text' => sprintf(__('%d to fix'), $fix), 'state' => 'error');
            $opts['open'] = true;
        }
        $itemToc[] = array('id' => $id, 'title' => $title, 'fix' => $fix, 'attrs' => $opts['attrs'] ?? array());
        osc_admin_panel_open($title, $opts + array('id' => $id, 'class' => 'osc-editor-section', 'hint' => $hints));
    };

    // 1. What it is.
    $itemSection('sec-product', customText('title'), $listingEditor ? '' : __('Name, category and description'));

    // The posted names are the ones the save has always read; only what draws them is new.
    osc_admin_field(array(
        'type'           => 'text',
        'name'           => 'title',
        'translate_name' => 'title[%s]',
        'label'          => ListingFormPrinter::label('title'),
        'help'           => ListingFormPrinter::words('title')['help'],
        'layout'         => 'stacked',
        'required'       => true,
        'translate'      => true,
        'locales'        => $itemLocales,
        'locale_notes'   => $itemNotes,
        'value'          => $itemTitles,
        'error'          => $itemErrors['title'] ?? '',
        'class'          => 'osc-editor-title',
        'placeholder'    => ListingFormPrinter::words('title')['placeholder'] ?: __('Enter title here'),
        // The listing save decodes rather than escapes a title, so the browser's count is the stored one.
        'maxlength'      => osc_max_characters_per_title(),
        'purify'         => false,
    ));

    osc_admin_category_picker(array(
        'name'     => 'catId',
        'value'    => $itemCatId,
        'label'    => __('Category'),
        'required' => true,
        'error'    => $itemErrors['catId'] ?? '',
        'help'     => __('Changing the category changes which details apply below.'),
    ));

    $sellSwitch = static function () use ($itemErrors, $sellValues): void {
        echo '<div class="osc-sell-fields">';
        echo '<input type="hidden" name="product[sell]" value="0">';
        $sellError = (string)($itemErrors['product'] ?? '');
        echo '<div class="form-check form-switch osc-sell-switch">';
        echo '<input class="form-check-input' . AdminThemes::getInstance()->classFor('switch') . '" type="checkbox" role="switch" id="product-sell" name="product[sell]" value="1"'
            . ($sellValues['sell'] ? ' checked' : '')
            . ' aria-describedby="product-sell-help' . ($sellError === '' ? '' : ' product-sell-error') . '"'
            . ($sellError === '' ? '' : ' aria-invalid="true"') . '>';
        echo '<label class="form-check-label" for="product-sell">' . osc_esc_html(__('Sell online')) . '</label>';
        echo '<div class="form-text" id="product-sell-help">' . osc_esc_html(__('Buyers can add this product to a cart.')) . '</div>';
        \mindstellar\admin\ui\Field::errorText('product-sell', array('error' => $sellError));
        echo '</div>';
        echo '</div>';
    };
    if ($itemShop && $listingEditor) {
        $sellSwitch();
    }

    // Neither preset: a listing description wants tables and a colour picker but no
    // embedded image or media, so the pair is passed here rather than earning a preset of
    // its own for one caller.
    osc_admin_field(array(
        'type'           => 'richtext',
        'name'           => 'description',
        'translate_name' => 'description[%s]',
        'label'          => ListingFormPrinter::label('description'),
        'help'           => ListingFormPrinter::words('description')['help'],
        'layout'         => 'stacked',
        'required'       => true,
        'translate'      => true,
        // The title's strip above switches this field too; a second strip could disagree with it.
        'tabs'           => false,
        'locales'        => $itemLocales,
        'value'          => $itemBodies,
        'error'          => $itemErrors['description'] ?? '',
        'preset'         => 'basic',
        'height'         => 320,
        'config'         => array(
            'plugins' => 'advlist anchor autolink charmap code fullscreen insertdatetime'
                         . ' link lists preview searchreplace table',
            'toolbar' => 'undo redo | blocks | bold italic underline forecolor | bullist numlist'
                         . ' | link charmap table | removeformat | searchreplace code fullscreen preview',
        ),
    ));
    osc_admin_panel_close();

    // 2. Photos.
    if (osc_images_enabled_at_items()) {
        $itemSection('sec-photos', __('Photos'), '');
        osc_admin_photo_grid(array(
            'label'      => ListingFormPrinter::label('photos'),
            'help'       => ListingFormPrinter::words('photos')['help'],
            'resources'  => $new_item ? array() : osc_get_item_resources(),
            'staged'     => $itemStaged,
            'max'        => (int)osc_max_images_per_item(),
            'max_size'   => (int)osc_max_size_kb() * 1024,
            'upload_url' => osc_base_url(true) . '?page=ajax&action=ajax_upload',
            'delete_url' => osc_base_url(true) . '?page=ajax&action=delete_image',
            'temp_url'   => osc_base_url() . 'oc-content/uploads/temp/',
            'secret'     => $new_item ? '' : osc_item_secret(),
            'cover'      => true,
            'min'        => osc_item_photos_min(),
        ));
        osc_admin_panel_close();
    }

    // 3. Price, and in shop mode whether and how it sells. The [data-*] markers are what the
    // form script shows and hides; with no script everything stays visible.
    $hasOptions = (bool)$sellValues['hasOptions'];
    if ($itemShop || osc_price_enabled_at_items()) {
        $itemSection(
            'sec-price',
            osc_mode_text(__('Price'), __('Price and stock')),
            $itemShop ? __('What buyers pay and how many you have') : ''
        );

        if ($itemShop && !$listingEditor) {
            $sellSwitch();
        }

        echo '<div class="osc-editor-cols">';
        if (osc_price_enabled_at_items()) {
            $currencies = ListingFormPrinter::currencies($itemRecord);
            $itemPrice  = $itemTyped('price', $itemRecord['i_price'] ?? '');
            $currency   = $itemTyped(
                'currency',
                $itemRecord['fk_c_currency_code'] ?? Preference::getInstance()->get('currency')
            );
            $itemPrice  = $itemPrice === '' ? '' : osc_prepare_price($itemPrice, (string) $currency);
            // The category script hides this whole block for a category that takes no price, by
            // the wrapper the price input sits in -- so the label belongs inside it.
            echo '<div class="osc-field item-price osc-price-field">';
            echo '<label class="form-label' . (osc_item_price_required() ? ' osc-field-required' : '') . '" for="price">' . osc_esc_html(ListingFormPrinter::label('price')) . '</label>';
            // The amount and its currency are one field, so they share a row under one label.
            echo '<div class="field-group">';
            osc_admin_field(array(
                'type'        => 'text',
                'id'          => 'price',
                'name'        => 'price',
                'row'         => false,
                'width'       => 'num',
                'class'       => 'field-grow',
                // A rejected save put the price in the session the way the save stores it --
                // an integer in millionths -- so both sources take the same formatting.
                'value'       => $itemPrice,
                'placeholder' => ListingFormPrinter::words('price')['placeholder'] ?: __('Enter price'),
                'error'       => $itemErrors['price'] ?? '',
                'attrs'       => array('autocomplete' => 'off', 'inputmode' => 'decimal'),
            ));
            if (count($currencies) > 1) {
                $currencyOptions = array();
                foreach ($currencies as $one) {
                    $currencyOptions[$one['pk_c_code']] = $one['s_description'];
                }
                osc_admin_field(array(
                    'type'    => 'select',
                    'id'      => 'currency',
                    'name'    => 'currency',
                    'row'     => false,
                    'options' => $currencyOptions,
                    'value'   => $currency,
                    'attrs'   => array('aria-label' => __('Currency')),
                ));
            } elseif (count($currencies) === 1) {
                osc_admin_field(array(
                    'type'  => 'hidden',
                    'id'    => 'currency',
                    'name'  => 'currency',
                    'value' => $currencies[0]['pk_c_code'],
                ));
                echo '<span class="field-suffix">' . osc_esc_html($currencies[0]['s_description']) . '</span>';
            }
            echo '</div>';
            \mindstellar\admin\ui\Field::help(array('help' => ListingFormPrinter::words('price')['help']));
            echo '</div>';
        }

        if ($itemShop) {
            echo '<div data-osc-needs-sell><div data-variant-default' . ($hasOptions ? ' hidden' : '') . '>';
            $itemSellField('compareAt', __('Old price'), 'decimal', 0, __('Shown crossed out next to the price. Leave empty when not on sale.'));
            echo '</div></div>';
        }
        echo '</div>';

        if ($itemShop) {
            // Sell online hides the wrapper; the options switch alone hides what is inside it.
            echo '<div data-osc-needs-sell>';
            echo '<div class="osc-editor-cols" data-variant-default' . ($hasOptions ? ' hidden' : '') . '>';
            $itemSellField('sku', __('SKU'), '', 64);
            $itemSellField('stock', __('Stock'), 'numeric', 0, __('Leave empty to sell without counting.'));
            echo '</div>';
            echo '<p class="form-text" data-variant-with-options' . ($hasOptions ? '' : ' hidden') . '>'
                . osc_esc_html(__('Each option row below has its own SKU, price, old price and stock. A row with no price sells at this price.')) . '</p>';
            echo '</div>';
            echo '<p class="form-text" data-osc-not-selling' . ($sellValues['sell'] ? ' hidden' : '') . '>'
                . osc_esc_html(__('Not for sale online. Buyers see the price and contact you.')) . '</p>';
        }
        osc_admin_panel_close();
    }

    if ($itemShop) {
        // 4. Options: one row per combination (Colour x Size ...).
        $itemSection('sec-options', __('Options'), __('Sizes, colours and other choices'), array('attrs' => array('data-osc-needs-sell' => true)));
        echo '<input type="hidden" name="product[hasOptions]" value="0">';
        echo '<div class="form-check form-switch osc-variant-switch">';
        echo '<input class="form-check-input' . AdminThemes::getInstance()->classFor('switch') . '" type="checkbox" role="switch" id="product-has-options" name="product[hasOptions]" value="1" data-variant-switch'
            . ($hasOptions ? ' checked' : '') . '>';
        echo '<label class="form-check-label" for="product-has-options">' . osc_esc_html(__('This product comes in options')) . '</label>';
        echo '<div class="form-text">' . osc_esc_html(__('Like sizes or colours, each with its own stock.')) . '</div>';
        echo '</div>';

        $variantCols = array(
            'sku'           => __('SKU'),
            'price'         => __('Price'),
            'compareAt'     => __('Old price'),
            'stock'         => __('Stock'),
            'weight'        => osc_weight_unit() === 'imperial' ? __('Weight (oz)') : __('Weight (g)'),
            'shippingClass' => __('Shipping class'),
            'photoId'       => __('Photo'),
        );
        $variantI18n = array(
            'cols'        => $variantCols,
            'optionName'  => __('Option name, such as Colour'),
            'valueInput'  => __('Add a value, then press Enter'),
            'valueHint'   => __('Add a value'),
            'removeValue' => __('Remove %s'),
            'remove'      => __('Remove'),
            'removeOpt'   => __('Remove option'),
            'none'        => __('None'),
            'tooMany'     => sprintf(__('That makes %%d rows; an item has at most %d.'), \mindstellar\listing\VariantStore::MAX_ROWS),
            'noValues'    => __('Give each option a name and at least one value first.'),
        );
        echo '<div class="osc-variants" data-variant-editor' . ($hasOptions ? '' : ' hidden')
            . ' data-max-options="' . \mindstellar\listing\VariantStore::MAX_OPTIONS . '"'
            . ' data-max-values="' . \mindstellar\listing\VariantStore::MAX_VALUES . '"'
            . ' data-max-rows="' . \mindstellar\listing\VariantStore::MAX_ROWS . '"'
            . ' data-max-name="' . \mindstellar\listing\VariantStore::MAX_NAME . '"'
            . ' data-max-value="' . \mindstellar\listing\VariantStore::MAX_VALUE . '"'
            . ' data-photos="' . osc_esc_html((string) json_encode((object) $sellValues['photos'])) . '"'
            . ' data-i18n="' . osc_esc_html((string) json_encode($variantI18n)) . '">';
        if (!empty($sellValues['errors']['options'])) {
            echo '<ul class="osc-variant-errors" role="alert">';
            foreach ($sellValues['errors']['options'] as $variantError) {
                echo '<li>' . osc_esc_html($variantError) . '</li>';
            }
            echo '</ul>';
        }
        echo '<div class="osc-variant-options" data-variant-options>';
        foreach ($sellValues['options'] as $k => $variantOption) {
            echo '<div class="osc-variant-option" data-option>';
            echo '<input type="text" class="form-control" name="product[optionNames][' . (int) $k . ']" value="' . osc_esc_html($variantOption['name']) . '"'
                . ' maxlength="' . \mindstellar\listing\VariantStore::MAX_NAME . '" aria-label="' . osc_esc_html($variantI18n['optionName']) . '"'
                . ' placeholder="' . osc_esc_html($variantI18n['optionName']) . '" data-option-name>';
            echo '<div class="osc-variant-chips" data-chips>';
            foreach ($variantOption['values'] as $variantValue) {
                echo '<span class="osc-variant-chip" data-chip="' . osc_esc_html($variantValue) . '">' . osc_esc_html($variantValue)
                    . '<button type="button" class="osc-variant-chip-x" aria-label="' . osc_esc_html(sprintf($variantI18n['removeValue'], $variantValue)) . '" data-chip-remove>&times;</button></span>';
            }
            echo '<input type="text" class="osc-variant-chip-input" maxlength="' . \mindstellar\listing\VariantStore::MAX_VALUE . '"'
                . ' aria-label="' . osc_esc_html($variantI18n['valueInput']) . '" placeholder="' . osc_esc_html($variantI18n['valueHint']) . '" data-chip-input>';
            echo '</div>';
            echo '<button type="button" class="btn btn-dim btn-sm" data-option-remove>' . osc_esc_html($variantI18n['removeOpt']) . '</button>';
            echo '</div>';
        }
        echo '</div>';
        echo '<div class="osc-variant-actions">';
        echo '<button type="button" class="btn btn-dim btn-sm" data-option-add>' . osc_esc_html(__('Add option')) . '</button>';
        echo '<button type="button" class="btn btn-dim btn-sm" data-generate>' . osc_esc_html(__('Generate combinations')) . '</button>';
        echo '</div>';
        echo '<p class="form-text" data-variant-note>' . osc_esc_html(__('One row per combination. Generating again keeps the rows you filled in.'))
            . ' ' . osc_esc_html(__('A row with no price sells at the product price.'))
            . ($sellValues['photos'] === array() ? ' ' . osc_esc_html(__('Save the product with photos to pick a photo per row.')) : '') . '</p>';

        echo '<div class="osc-variant-frame" data-variant-frame><div class="table-responsive osc-variant-scroll" data-variant-scroll><table class="table osc-variant-table">';
        echo '<thead><tr data-variant-head>';
        foreach ($sellValues['options'] as $variantOption) {
            echo '<th scope="col" data-option-head>' . osc_esc_html($variantOption['name']) . '</th>';
        }
        foreach ($variantCols as $variantHead) {
            echo '<th scope="col">' . osc_esc_html($variantHead) . '</th>';
        }
        echo '<th scope="col"><span class="visually-hidden">' . osc_esc_html($variantI18n['remove']) . '</span></th>';
        echo '</tr></thead><tbody data-variant-rows>';
        foreach ($sellValues['variants'] as $n => $variantRow) {
            $variantBase = 'product[variants][' . (int) $n . ']';
            echo '<tr data-row>';
            foreach ($variantRow['values'] as $k => $variantValue) {
                echo '<td data-option-cell data-col-name="' . osc_esc_html($sellValues['options'][$k]['name'] ?? '') . '"><input type="hidden" name="' . $variantBase . '[options][' . (int) $k . ']" value="' . osc_esc_html($variantValue) . '" data-field="options">'
                    . '<span data-option-text>' . osc_esc_html($variantValue) . '</span></td>';
            }
            foreach (array('sku' => array('text', 64, ''), 'price' => array('text', 0, 'decimal'), 'compareAt' => array('text', 0, 'decimal'), 'stock' => array('text', 0, 'numeric'), 'weight' => array('text', 0, 'decimal'), 'shippingClass' => array('text', 40, '')) as $variantKey => $variantSpec) {
                echo '<td data-col-name="' . osc_esc_html($variantCols[$variantKey]) . '"><input type="text" class="form-control form-control-sm" name="' . $variantBase . '[' . $variantKey . ']" value="' . osc_esc_html($variantRow[$variantKey]) . '"'
                    . ' data-field="' . $variantKey . '" autocomplete="off" aria-label="' . osc_esc_html($variantCols[$variantKey]) . '"'
                    . ($variantSpec[1] > 0 ? ' maxlength="' . $variantSpec[1] . '"' : '')
                    . ($variantSpec[2] !== '' ? ' inputmode="' . $variantSpec[2] . '"' : '') . '></td>';
            }
            echo '<td data-col-name="' . osc_esc_html($variantCols['photoId']) . '"><select class="form-select form-select-sm" name="' . $variantBase . '[photoId]" data-field="photoId" aria-label="' . osc_esc_html($variantCols['photoId']) . '">';
            echo '<option value="">' . osc_esc_html($variantI18n['none']) . '</option>';
            foreach ($sellValues['photos'] as $photoId => $photoLabel) {
                echo '<option value="' . (int) $photoId . '"' . ((string) $photoId === $variantRow['photoId'] ? ' selected' : '') . '>' . osc_esc_html($photoLabel) . '</option>';
            }
            echo '</select></td>';
            echo '<td class="osc-variant-remove"><button type="button" class="btn btn-dim btn-sm" data-row-remove title="' . osc_esc_html($variantI18n['remove']) . '">'
                . '<i class="bi bi-x-lg" aria-hidden="true"></i><span class="osc-variant-remove-text">' . osc_esc_html($variantI18n['remove']) . '</span></button></td>';
            echo '</tr>';
            if (!empty($sellValues['errors'][$n])) {
                echo '<tr class="osc-variant-error" data-row-error><td colspan="' . (count($variantRow['values']) + 8) . '"><ul role="alert">';
                foreach ($sellValues['errors'][$n] as $variantError) {
                    echo '<li>' . osc_esc_html($variantError) . '</li>';
                }
                echo '</ul></td></tr>';
            }
        }
        echo '</tbody></table></div></div>';
        echo '</div>';
        osc_admin_panel_close();

        // 5. Shipping. A product in a digital category ships nothing; the plugin that
        // delivers it marks its output, and the form script swaps the fields for one line.
        // Only a plugin that asks for weight and class gets them; otherwise they stay hidden and kept.
        if (!osc_apply_filter('admin_item_shipping_fields', false)) {
            foreach (array('weight', 'shippingClass') as $shipKey) {
                echo '<input type="hidden" name="product[' . $shipKey . ']" value="' . osc_esc_html($sellValues[$shipKey]) . '">';
            }
        } else {
            $itemSection('sec-shipping', __('Shipping'), __('Used to work out delivery cost'), array('attrs' => array('data-osc-needs-sell' => true)));
            echo '<div data-osc-physical-only>';
            echo '<div class="osc-editor-cols" data-variant-default' . ($hasOptions ? ' hidden' : '') . '>';
            $itemSellField('weight', _x('Weight', 'product weight'), 'decimal', 0, '', osc_weight_unit() === 'imperial' ? _x('oz', 'unit: ounces') : _x('g', 'unit: grams'));
            $itemSellField('shippingClass', __('Shipping class'), '', 40, __('A name the Shipping plugin groups items by, such as bulky.'));
            echo '</div>';
            echo '<p class="form-text" data-variant-with-options' . ($hasOptions ? '' : ' hidden') . '>'
                . osc_esc_html(__('Weight and shipping class are set per row in Options.')) . '</p>';
            echo '</div>';
            echo '<p class="form-text" data-osc-digital-only hidden>'
                . osc_esc_html(__('No shipping. Products in a digital category are delivered as downloads.')) . '</p>';
            osc_admin_panel_close();
        }
    }

    // 6. The category's own fields, fetched after load by the item_form / item_edit hook.
    $itemSection('sec-details', __('Details'), __('Fields for this category'));
    if ($new_item) {
        ItemForm::plugin_post_item();
    } else {
        ItemForm::plugin_edit_item();
    }
    osc_admin_panel_close();

    // 7. Location. Optional in shop mode, where it folds away unless a refused save needs it.
    $itemSection(
        'sec-location',
        __('Location'),
        osc_mode_text(__('Where the item is'), __('Optional · empty uses the store address')),
        array('collapsible' => $itemShop)
    );
    // A refused place is told by pointer; the picker reads it by field name.
    $placeErrors = array();
    foreach ($itemErrorFields as $errorIndex => $errorPointer) {
        $placeKey = ltrim((string)$errorPointer, '/');
        if (in_array($placeKey, array('city', 'region', 'country'), true) && is_string($itemErrors[$errorIndex] ?? null)) {
            $placeErrors += array($placeKey => $itemErrors[$errorIndex]);
        }
    }
    osc_admin_location_picker(array(
        'place'       => true,
        'label_place' => ListingFormPrinter::label('location'),
        'item'  => $itemRecord,
        'value' => array(
            'cityArea'  => $itemTyped('cityArea', $itemRecord['s_city_area'] ?? ''),
            'zip'       => $itemTyped('zip', $itemRecord['s_zip'] ?? ''),
            'address'   => $itemTyped('address', $itemRecord['s_address'] ?? ''),
        ),
        'errors'   => $placeErrors + $itemErrors,
        // In shop mode an empty location takes the store address, so the browser asks for none.
        'required' => $itemShop ? array() : array_values(array_filter(array('country', 'region', 'city'), 'osc_item_location_required')),
    ));
    osc_admin_panel_close();

    // 8. Seller. A product the owner adds to their own shop is sold under the shop's name
    // and address, so in shop mode it folds to one line naming who it is.
    $shopOwned    = $new_item && $itemShop;
    $contactName  = $itemTyped('contactName', $shopOwned ? osc_page_title() : ($itemRecord['s_contact_name'] ?? ''));
    $contactEmail = $itemTyped('contactEmail', $shopOwned ? (osc_contact_email() ?: osc_logged_admin_email()) : ($itemRecord['s_contact_email'] ?? ''));
    $itemSection(
        'sec-seller',
        __('Seller and contact'),
        $itemShop
            ? implode(' · ', array_filter(array($contactName, $contactEmail), static fn (string $part): bool => $part !== ''))
            : __('Who posted it and how buyers reach them'),
        array('collapsible' => $itemShop)
    );

    osc_admin_user_picker(array(
        'user'   => $itemUser,
        'id'     => 'userPicker',
        'label'  => $itemUser === null ? __('Find a registered user') : __('Change the seller'),
        'help'   => osc_mode_text(
            __('Picking a user fills the contact fields below. The listing belongs to'
               . ' whichever account matches the contact email.'),
            __('Picking a user fills the contact fields below. The product belongs to'
               . ' whichever account matches the contact email.')
        ),
        'source' => osc_admin_base_url(true) . '?page=ajax&action=userajax',
        'fields' => array('name' => 'contactName', 'email' => 'contactEmail'),
    ));

    // The attributes of a contact field, or null to leave it out: an Off field is not asked,
    // but on an edit one that holds a value is shown read-only.
    $offFieldAttrs = static function (string $field, string $stored) use ($new_item): ?array {
        if (ListingForm::asked($field)) {
            return array();
        }

        return !$new_item && $stored !== '' ? array('readonly' => true) : null;
    };
    $nameAttrs  = $offFieldAttrs('contact_name', (string) ($itemRecord['s_contact_name'] ?? ''));
    $phoneAttrs = $offFieldAttrs('contact_phone', (string) ($itemRecord['s_contact_phone'] ?? ''));

    echo '<div class="osc-editor-cols osc-contact-cols">';
    if ($nameAttrs !== null) {
        osc_admin_field(array(
            'type'   => 'text',
            'attrs'  => $nameAttrs,
            // An old listing saved with no name can still be edited.
            'required' => ($new_item || trim((string) ($itemRecord['s_contact_name'] ?? '')) !== '') && ListingForm::contactNameRequired($itemUser !== null),
            'id'     => 'contactName',
            'name'   => 'contactName',
            'label'  => ListingFormPrinter::label('contact_name', __('Name')),
            'placeholder' => ListingFormPrinter::words('contact_name')['placeholder'],
            'layout' => 'stacked',
            'help'   => $itemHelp('contact_name', $shopOwned ? __('Filled with your shop name. You can change it.') : ''),
            'value'  => $contactName,
            'error'  => $itemErrors['contactName'] ?? '',
        ));
    }
    osc_admin_field(array(
        'type'   => 'text',
        'id'     => 'contactEmail',
        'name'   => 'contactEmail',
        'label'  => ListingFormPrinter::label('contact_email', __('Email')),
        'placeholder' => ListingFormPrinter::words('contact_email')['placeholder'],
        'layout' => 'stacked',
        'help'   => $itemHelp('contact_email', $shopOwned ? (osc_contact_email() !== '' ? __('Filled with your shop email. You can change it.') : __('No shop email is set, so yours is filled in. Set the shop email in General settings.')) : ''),
        'value'  => $contactEmail,
        'error'  => $itemErrors['contactEmail'] ?? '',
    ));
    if ($phoneAttrs !== null) {
        osc_admin_field(array(
            'type'   => 'text',
            'attrs'  => $phoneAttrs,
            'required' => ListingForm::required('contact_phone'),
            'id'     => 'contactPhone',
            'name'   => 'contactPhone',
            'label'  => ListingFormPrinter::label('contact_phone', __('Phone')),
            'placeholder' => ListingFormPrinter::words('contact_phone')['placeholder'],
            'help'   => ListingFormPrinter::words('contact_phone')['help'],
            'layout' => 'stacked',
            'value'  => $itemTyped('contactPhone', $itemRecord['s_contact_phone'] ?? ''),
            'error'  => $itemErrors['contactPhone'] ?? '',
        ));
    }
    echo '</div>';

    // A checkbox posts nothing when it is off, so the stored value may only be replaced
    // when a rejected submit actually put the key in the form session.
    $showEmail = array_key_exists('showEmail', $itemSession)
        ? !empty($itemSession['showEmail'])
        : !empty($itemRecord['b_show_email']);
    osc_admin_checkbox(array(
        'name'    => 'showEmail',
        'id'      => 'showEmail',
        'value'   => '1',
        'checked' => $showEmail,
        'label'   => osc_mode_text(__('Show the email address on the listing'), __('Show the email address on the product')),
    ));

    if (!$new_item) {
        osc_admin_disclosure_open(__('Advanced'), array('summary_hint' => __('IP address')));
        osc_admin_field(array(
            'type'   => 'text',
            'id'     => 'ipAddress',
            'name'   => 'ipAddress',
            'label'  => __('IP address'),
            'layout' => 'stacked',
            'value'  => osc_item_ip(),
            'attrs'  => array('readonly' => true),
        ));
        osc_admin_disclosure_close();
    }

    osc_admin_panel_close();

    osc_admin_editor_rail(array('id' => 'right-side'));

    // Status: the state, the dates behind it, the moves that change it, and the expiry.
    $publishRows = array();
    if (!empty($itemFacts['published'])) {
        $dateLabel = ($itemStatus[0][0] ?? '') === 'waiting' ? __('Date') : __('Published');
        $publishRows[] = array('label' => $dateLabel, 'value' => $itemFacts['published']);
    }
    if (!$new_item) {
        $publishRows[] = array(
            'label' => __('Expires'),
            'html'  => true,
            'value' => osc_esc_html((string)($itemFacts['expires'] ?? __('Never')))
                . ' &middot; <a href="#" data-osc-expiry-toggle aria-expanded="false">'
                . osc_esc_html(__('Change')) . '</a>',
        );
    }
    if (isset($itemFacts['views'])) {
        $publishRows[] = array('label' => __('Views'), 'value' => (string)$itemFacts['views']);
    }

    // The expiry field is the one the save reads: -1 leaves the date where it is, 0 never
    // expires, and a number of days or a date moves it.
    ob_start();
    echo '<div class="osc-publish-expiry" data-osc-expiry' . ($new_item ? '' : ' hidden') . '>';
    osc_admin_field(array(
        'type'        => 'text',
        'id'          => 'dt_expiration',
        'name'        => 'dt_expiration',
        'label'       => $new_item ? __('Expires after') : __('New expiry'),
        'layout'      => 'stacked',
        'value'       => $new_item ? '' : '-1',
        'placeholder' => $new_item ? '30' : 'yyyy-mm-dd HH:mm:ss',
        'help'        => __('Days from the publishing date, or a date like 2027-03-04. 0 never expires.'),
        'attrs'       => array('data-osc-expiry-field' => '1'),
    ));
    if (!$new_item) {
        osc_admin_checkbox(array(
            'name'  => 'update_expiration',
            'id'    => 'update_expiration',
            'value' => '',
            'label' => __('Never expires'),
            'attrs' => array('data-osc-expiry-never' => '1'),
        ));
    }
    echo '</div>';
    $expiryHtml = (string)ob_get_clean();

    if ($listingEditor && $itemShop && !$new_item && $sellValues['sell']) {
        $itemStatus[] = array('product', _x('Product', 'item for sale'));
    }
    osc_admin_publish_panel(array(
        'title'     => __('Publishing'),
        'status'    => $itemStatus !== array()
            ? $itemStatus
            : array(array('inactive', __('Not saved yet'))),
        'rows'      => $publishRows,
        'body_html' => $expiryHtml,
        'actions'   => $itemMoves['routine'] ?? array(),
        'danger'    => $itemMoves['danger'] ?? array(),
    ));

    // A controller that exports no structured moves still has the links it always built.
    if ($itemMoves === array() && is_array($actions) && $actions !== array()) {
        echo '<div id="item-action-list" class="btn-group btn-group-sm">';
        foreach ($actions as $aux) {
            echo $aux;
        }
        echo '</div>';
    }

    osc_admin_panel_open(__('On this page'), array('class' => 'osc-toc'));
    echo '<nav aria-label="' . osc_esc_html(__('On this page')) . '"><ul>';
    foreach ($itemToc as $tocEntry) {
        echo '<li' . osc_admin_field_attrs($tocEntry['attrs']) . '><a href="#' . osc_esc_html($tocEntry['id']) . '">'
            . osc_esc_html($tocEntry['title'])
            . ($tocEntry['fix'] > 0 ? osc_admin_count($tocEntry['fix']) : '') . '</a></li>';
    }
    echo '</ul></nav>';
    osc_admin_panel_close();

    $saveActions = array(
        array('label' => customText('button'), 'type' => 'submit', 'variant' => 'primary'),
        array('label' => __('Cancel'), 'url' => $itemBackUrl, 'variant' => 'dim'),
    );
    osc_admin_editor_close($listingEditor ? array_reverse($saveActions) : $saveActions);
    osc_admin_body_close(); ?>
<?php osc_current_admin_theme_path('parts/footer.php'); ?>
