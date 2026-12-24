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
| `canonical` | `<link rel="canonical">`, omitted when there is none. It is the page's address in the language shown, or in a language it has text in when it has none in this one |
| `hreflang` | One `<link rel="alternate" hreflang>` per language the page has text in, plus `x-default` for the default language. Omitted when fewer than two languages apply, and on search, account and login pages |
| `pagination` | `<link rel="prev">` / `<link rel="next">` on a search results page, omitted elsewhere |
| `feed` | `<link rel="alternate" type="application/rss+xml">`: the current search's feed on a results page, the site's elsewhere |
| `social` | Open Graph and Twitter card tags. `og:url` is the canonical; `og:image` is the listing's first photo, else the theme's `image` |
| `jsonld` | One `<script type="application/ld+json">` with an `@graph`. WebSite and Organization appear on the home page. Active and expired listings use the selected type. Expired Product offers use `OutOfStock`. Listing, single-category and static pages include BreadcrumbList. |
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
`social` and `jsonld` are the exception: they are opt-in, so an older theme's own tags
are not doubled.

### Share tags and structured data

From 7.3, core prints `social` and `jsonld` for a theme that asks for them, and only where they apply:

```php
osc_add_theme_support('head', array('social' => true, 'jsonld' => true));
```

Older versions ignore the two keys. One theme can serve them all: keep your own tags, and
print them only where core cannot.

```php
if (!class_exists(\mindstellar\seo\PageGraph::class)) {
    osc_current_web_theme_path('common/head-seo.php');
}
```

Pass the theme's logo as a raster URL (not SVG) with the `image` key. Core uses it
for `og:image` when a page has no photo, and as the Organization logo:

```php
osc_add_theme_support('head', array(
    'social' => true,
    'jsonld' => true,
    'image'  => fn () => osc_current_web_theme_url('img/logo.png'),
));
```

With `jsonld` on, `osc_breadcrumb()` prints its list without microdata, so
BreadcrumbList appears once. With it off, or on a page whose JSON-LD has no trail, it is unchanged.

The site owner can switch either part off in Listings, Settings, "Search engines",
and decides whether a listing's street, map point and phone go into the JSON-LD (off by default).

What a listing is comes from the admin (see [SEO settings](/docs/use/permalinks-and-seo/#what-a-listing-is-for-search-engines)).
A plugin adds its own type on the `seo_listing_types` event:

```php
osc_add_hook('seo_listing_types', function ($event) {
    $event->add('recipe', __('Recipe'), function (\mindstellar\seo\ListingFacts $f): ?array {
        return ['@type' => 'Recipe', 'name' => $f->title, 'url' => $f->url];
    });
});
```

The build callback returns one schema.org node without `@context`, or `null` to print nothing. It gets only
what the page shows publicly, and must not query: do the work once per request. Ids are lowercase letters,
digits and `_`; a core id cannot be replaced. The event fires once per request, and only when a type is needed.

A plugin that owns a listing (a course, a job) passes a fourth argument, `claims`, which gets the same facts
and returns `true` when the listing is its own. Order per listing page: a claiming plugin type, then the
category's type, then the site default. A claim beats a category set to "Nothing", but is not used when the
owner switched JSON-LD off. The first plugin added wins; a claim that throws or returns a non-bool is ignored.
Core types never claim, and a claim must not query beyond what it already cached.

A plugin that prints its own share tags or JSON-LD (an SEO plugin, say) cannot turn the theme's parts
off. Tell the owner to untick them in Listings, Settings, "Search engines", or store the setting
when the plugin is installed: `osc_set_preference('seo_social_tags', '0')` and
`osc_set_preference('seo_jsonld', '0')`.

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
holds the code. A level whose parent has no places is a text box when **Only accept places from the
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

When **Only accept places from the list** refuses a save, the error is one entry on
`/city` with the text "Pick your location from the list.". In `fields` and `dropdown` the
entry is on `/country`, `/region` or `/city`, whichever level failed, and shows under that
level as `{id}-{level}-error`. The helper prints it itself; a theme that prints its own errors reads it with `osc_form_error('/city')`.
A level the site has no places for takes typed text even with the option on.
With the option off, typed text is accepted and the field only suggests; the ids are then not checked against each other.

## The post form

:::note[New in 7.2]
`osc_item_form_fields()` prints the post form from the admin's Listing basics.
:::

Call `osc_item_form_fields()` between your category picker and your captcha and submit button, and style the classes below:

```php
osc_item_form_fields(['class' => 'sf-field', 'req_class' => 'sf-req', 'hint_class' => 'sf-field__hint']);
```

It prints every field the admin set up under Forms → Manage forms: the label, a Required mark, the control, help and
error, in the admin's words and order. A field that is Off prints nothing. The options are `class`, `label_class`,
`req_class`, `hint_class` and `item` (the row when editing).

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

City area and Address are Optional or Off; `ItemForm::city_area_text()` and `address_text()` print nothing when they are Off.
A value posted for an Off field is ignored, and an edit keeps what the listing had.

`osc_item_form_fields()` fires the custom-field and plugin hook once, right after Description.
Plugin output on the `item_form` and `item_edit` hooks therefore shows after Description, not
at the end of the form. Do not call `ItemForm::plugin_post_item()` or `plugin_edit_item()` as well. For a signed-in poster it skips
contact name and e-mail. The category, captcha and submit button stay in the theme. The `ItemForm` methods are unchanged,
so a theme that calls them directly keeps working.

Every field wrapper, built-in and custom, has the block class `oe-item-field` and carries `oe-item-field--full` or `oe-item-field--half`,
then the CSS classes the admin typed. The width is the admin's choice, else the field's declared default
(`'width'` on `osc_register_field_type()` for a custom field type; `full` or `half`, default `full`).
On admin screens a custom field's wrapper stays plain `meta`. A theme that ignores the classes
keeps one field per row, and Storefront lays half fields out in two columns on wide screens.

The `ItemForm` inputs a theme calls itself print the same placeholder and help, mark a Required field and print nothing
for an Off one. The help line is
`<p class="form-text osc-field-help" id="{control id}-help">` right after the control, and the control's
`aria-describedby` points to it, joined with the error line's id after a refused submit.
Photos help sits under the uploader with the id `osc-uploader-help`. Location help follows
the place field's own hint, with the id `{field id}-help`.
Style `.osc-field-help`.

The older helpers such as `osc_price_enabled_at_items()` still answer, and agree with the admin's choice. Setting the old
preferences alone changes nothing.
