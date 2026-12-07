---
title: Head and body
description: Hand the document head to ShopClass with osc_head(), and let core name the page for you with osc_body_class() and osc_language_attributes().
sidebar:
  order: 21
---

The `<head>` used to belong entirely to the theme. Core could not put a title, a
description or a canonical on a page, not even on a page core rendered itself,
unless the theme happened to print one. Every theme therefore reimplemented the
same block, and a theme that got it slightly wrong got it wrong on every page.

## `osc_head()`

Call it as the first thing inside `<head>`:

```php
<head>
<?php osc_head(); ?>
<meta name="theme-color" content="#1b2c5e">
</head>
```

It prints, in order:

| Part | What |
|---|---|
| `charset` | `<meta charset="utf-8">` |
| `viewport` | `<meta name="viewport" content="width=device-width, initial-scale=1">` |
| `title` | `<title>` from `meta_title()`, escaped |
| `description` | `<meta name="description">`, omitted when there is none |
| `keywords` | `<meta name="keywords">`, omitted when there is none |
| `canonical` | `<link rel="canonical">`, omitted when there is none |
| `pagination` | `<link rel="prev">` / `<link rel="next">` on a search results page, omitted elsewhere |
| `feed` | `<link rel="alternate" type="application/rss+xml">`: the current search's feed on a results page, the site's elsewhere |
| `api` | `<meta name="shopclass-api">`: the REST API address and this page's [page token](/docs/developers/api/authentication/#same-site-session-theme-javascript) |

and then runs the `header` hook, which is where enqueued styles and scripts, the
robots meta, and everything plugins add come from.

**Do not also call `osc_run_hook('header')`.** `osc_head()` runs it, and a second
call prints every enqueued asset twice.

### Keeping a part for yourself

Every part is opt-out. Declare only what you want to keep:

```php
osc_add_theme_support('head', array('feed' => false));
```

Anything not named stays on, so `osc_add_theme_support('head')` on its own means
"core owns all of it". The declaration is also how core knows your head is
core-managed; `osc_head()` itself works whether or not you declared anything.

A theme that does not call `osc_head()` still gets the `api` tag from the `header` hook, unless it
declares `'api' => false`.

### A theme with no comments

A theme that never shows listing comments says so:

```php
osc_add_theme_support('comments', false);
```

**Settings → Comments** then tells the owner the active theme shows no comments.

## `osc_body_class()`

```php
<body <?php osc_body_class(); ?>>
```

Prints the whole attribute, so a page with no classes prints nothing rather than
an empty `class=""`. Core names the page for you:

- the page itself: `home`, `search`, `search-category`, `item`, `item-post`,
  `item-edit`, `item-contact`, `contact`, `custom`, `login`, `register`,
  `recover`, `forgot-password`, `user-public-profile`, `error-404`
- an account view: its own class *and* a shared `user`, so one selector reaches
  the whole signed-in area: `user-dashboard`, `user-profile`, `user-items`,
  `user-alerts`, `user-change-email`, `user-change-password`,
  `user-change-username`
- a static page: `page` and `page-{internal name}`
- the visitor: `logged-in` or `logged-out`
- the context: `lang-{locale}`, `theme-{theme}`, and `rtl` on a right-to-left
  locale

Pass your own alongside them, as a string or a list:

```php
<body <?php osc_body_class('has-sidebar'); ?>>
```

`osc_body_class_list()` returns the same classes as an array. Both pass through
the `body_class` filter, which receives the computed list and whatever the caller
passed. That is where a plugin adds one.

Every class is lowercased and reduced to `[a-z0-9_-]`; a static page's internal
name is typed by an admin and lands in an attribute, so it is not trusted.

## `osc_language_attributes()`

```php
<html <?php osc_language_attributes(); ?>>
```

Prints `lang="en-US" dir="ltr"`, with `dir="rtl"` on a right-to-left locale.
Filterable through `language_attributes`. Pass `false` to get the string back
instead of printing it.

## None of this is required

A theme that calls none of these behaves exactly as it did. They exist so a theme
stops reimplementing them, and so core can describe a page it renders itself.

## The place field

```php
<?php osc_place_field(); ?>
```

Prints the Location field in the style the site chose (see below). Core owns the markup and the script; the
theme only places and styles it. On an edit page pass the listing:
`osc_place_field(['item' => osc_item()])`. Other keys: `id`, `label`, `required`,
`class`, `part_class`, `hint_class`, `error_class`, `req_class`, `saved`, `account`, `style`, `error`, `errors` and `plain_ids` (admin only).
`required` defaults to the Required location setting.

`style` is `single`, `fields` or `dropdown`. It defaults to the **Location field**
setting (`osc_item_place_style()`), and to `single` in the admin. `part_class` goes on each
level block of `fields` and `dropdown`. `errors` is a message per level (`country`, `region`,
`city`); the default is the form's own. `error` wins over `errors` and shows under City.

- `single`: one box that suggests cities from `GET /api/v1/cities` and sets the place when one is picked.
- `fields`: a country select, then a region box and a city box that suggest places.
- `dropdown`: country, region and city selects; each fills from the one before.

A theme that styles only the one box passes `'style' => 'single'`, so the site's setting cannot
switch it to markup the theme has no CSS for.

On a one-country site `fields` and `dropdown` have no country control; a hidden `countryId`
holds the code. A level whose parent has no places is a text box when **Only places from the
list** is off, and an empty disabled select when it is on.

The form posts `city` (the text), `cityId`, `regionId` and `countryId`. An old
listing with a typed place also posts `region` and `country` as text. Read them
as before; nothing changes for the listing input.

`fields` and `dropdown` post `countryId`, `regionId` and `cityId`. `region` and `city` text are posted by `fields`, and by `dropdown` for a level that falls back to a text box. Their controls have ids `{id}-country`, `{id}-region` and `{id}-city`, never the bare
`countryId`, `regionId` or `cityId`.

Style these classes: `oe-place` (with `oe-place--single`, `--fields` or `--dropdown`, and `is-picked`), `oe-place__part` (one per level, with `data-level`), `oe-place__legend`, `oe-place__select`, `oe-place__text` (a dropdown level drawn as a text box), `oe-place__live`, `oe-place__req`, `oe-place__box`,
`oe-place__input`, `oe-place__pin`, `oe-place__clear`, `oe-place__spin`,
`oe-place__hint`, `oe-place__note` (and `oe-place__note--picked`),
`oe-place__end`, `oe-place__saved`, `oe-field-error`, and in the list
`osc-ac-list`, `osc-ac-option`, `is-active`, `oe-place__name`,
`oe-place__region`, `oe-place__cc`, `oe-place__tick`, `oe-place__status` (with
`--more` and `--error`) and the **Try again** button `oe-place__retry`. The list sits inside
the box at the input's width.

When **Only places from the list** refuses a save, the error is one entry on
`/city` with the text "Pick your location from the list.". In `fields` and `dropdown` the
entry is on `/country`, `/region` or `/city`, whichever level failed, and shows under that
level as `{id}-{level}-error`. The helper prints it itself; a theme that prints its own errors reads it with `osc_form_error('/city')`.
With the option off, typed text is accepted and the field only suggests; the ids are then not checked against each other.

## Words for the post form

An admin can set a label, help text and placeholder for each built-in listing field
(Forms → Manage forms → Listing basics). The field names are `title`, `description`, `price`,
`photos`, `location`, `contact_name`, `contact_email` and `contact_phone`.

```php
<label for="title"><?php echo osc_esc_html(osc_item_form_label('title', __('Title', 'mytheme'))); ?></label>
```

- `osc_item_form_label($name, $default = '')` returns the saved label, else `$default`, else core's own label.
- `osc_item_form_help($name)` and `osc_item_form_placeholder($name)` return the saved text, or `''`.

All three return plain text in the page language. Escape it on output.

`ItemForm` prints the placeholder and the help line itself, so a theme that uses its
inputs and `osc_place_field()` needs no extra markup. The help line is
`<p class="form-text osc-field-help" id="{control id}-help">` right after the control, and the control's
`aria-describedby` points to it, joined with the error line's id after a refused submit.
Photos help sits under the uploader with the id `osc-uploader-help`. Location help follows
the place field's own hint, with the id `{field id}-help`.
Style `.osc-field-help`. With nothing saved the markup is unchanged, so a theme
that never calls these helpers works as before.

### Required, optional or off

`osc_item_form_mode($name)` returns `'required'`, `'optional'` or `'off'` for a built-in
field (Forms → Manage forms → Listing basics). `ItemForm` prints nothing for an Off
field and marks a Required one, so a theme that uses its inputs needs no change. A theme
that prints its own label or markup around an input should skip it when the mode is `off`:

```php
<?php if (osc_item_form_mode('contact_phone') !== 'off') { ?>
    <label for="contactPhone"><?php echo osc_esc_html(osc_item_form_label('contact_phone', __('Phone', 'mytheme'))); ?></label>
    <?php ItemForm::contact_phone_text(); ?>
<?php } ?>
```

Title, description and contact e-mail are always `required`. The older helpers such as
`osc_price_enabled_at_items()` still answer, and agree with the mode: saving a mode
also writes their old settings. A plugin that changes a mode should do the same through
`(new \mindstellar\form\slot\FormSlotStore())->saveRules('listing', $name, ['mode' => $mode])`;
setting the old preferences alone leaves the two out of step.

### Printing the fields

Print the whole post form with one call, between your category picker and your captcha and submit button:

```php
osc_item_form_fields([], ['class' => 'sf-field', 'req_class' => 'sf-req', 'hint_class' => 'sf-field__hint']);
```

Core prints each group in a fieldset with its legend, in the declared order, and the fields inside in the admin's order:

```html
<fieldset class="oe-item-form__group oe-item-form__group--general">
    <legend class="oe-item-form__legend">General information</legend>
    <!-- title, description, custom fields, price, photos -->
</fieldset>
<fieldset class="oe-item-form__group oe-item-form__group--location">…</fieldset>
<fieldset class="oe-item-form__group oe-item-form__group--contact">…</fieldset>
```

The groups are General information (title, description, price, photos), Listing location (location, city area,
address) and Your contact information (contact name, e-mail, phone). A group with nothing to show prints nothing,
legend included: for example the contact group for a signed-in poster when Phone is Off. The theme only styles
`.oe-item-form__group` and `.oe-item-form__legend`; it writes no section headings and no field markup of its own.

For finer control, `osc_item_form_fields($names, $args)` prints only the named fields, in the admin's order and
without fieldsets, and `osc_item_form_field($name, $args)` prints one field: its wrapper, label (with a Required
mark), the control, help and error. Both print nothing for a field that is Off.

`$args` takes `class`, `label_class`, `req_class`, `hint_class` and `item` (the row when editing).
Price and Photos also stay hidden while they are turned off in the site settings. City area and Address are
Optional or Off; `ItemForm::city_area_text()` and `address_text()` print nothing when they are Off, and a
poster's edit then keeps what the listing had.

`osc_item_form_fields()` fires the custom-field and plugin hook once, right after Description, when Description is
printed. A `$names` list without `description` prints no custom or plugin fields, so put Description in the section
that should hold them. Plugin output on the `item_form` and `item_edit` hooks therefore shows after Description, not
at the end of the form. Do not call `ItemForm::plugin_post_item()` or `plugin_edit_item()` as well. For a signed-in poster it skips
contact name and e-mail. The category, captcha and submit button stay in the theme. The `ItemForm` methods are unchanged,
so a theme that calls them directly keeps working.

Every field wrapper, built-in and custom, has the block class `oe-item-field` and carries `oe-item-field--full` or `oe-item-field--half`,
then the CSS classes the admin typed. The width is the admin's choice, else the field's declared default
(`'width'` in the slot declaration, or `'width'` on `osc_register_field_type()`; one of `full` or `half`, default `full`;
a type with any other width gets `full`). A slot may also declare a default `'class'`. On admin screens a custom field's
wrapper stays plain `meta`, and `osc_item_form_field()` is for the front-end post form only. A theme that ignores the classes
keeps one field per row, and Storefront lays half fields out in two columns on wide screens.

`osc_register_form_slot()` declares the built-in fields. It is core only in 7.2; a call from a plugin or theme is logged and ignored.
