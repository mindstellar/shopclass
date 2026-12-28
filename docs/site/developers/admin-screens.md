---
title: Admin screens
description: "Lay out a ShopClass admin screen from the shared page, body, section, panel, table and form helpers, so it spaces, stacks and themes like every core screen."
sidebar:
  order: 34
since: "7.1"
---

Every core admin screen is built the same way, from the same few helpers. A screen of your
own can use them too. It then spaces itself, stacks on a phone and follows light and dark
mode like the rest of the admin, and keeps doing so when the admin theme changes.

The helpers live in `oc-includes/osclass/helpers/hAdminUi.php` and
`oc-admin/themes/modern/parts/ui.php`. Most take one options array. The table below lists
the ones that take positional arguments first. Each escapes every value it is handed. Only a
key ending in `_html` is passed through raw.

## The shape of a screen

Page, then body, then sections, then the content of each section.

```php
osc_admin_page(array(
    'section' => __('Acme'),
    'heading' => __('Offers'),
));
osc_current_admin_theme_path('parts/header.php');

osc_admin_body_open(array('id' => 'acme-offers'));

osc_admin_section(__('Open offers'));
osc_admin_table(
    array('name' => __('Offer'), 'price' => array('label' => __('Price'), 'numeric' => true)),
    array(array('name' => 'Spring sale', 'price' => '20')),
    array('empty' => array('title' => __('No offers yet')))
);
osc_admin_section_close();

osc_admin_section(__('Settings'));
osc_admin_form_open(array(/* page, action */));
// fields
osc_admin_form_close();
osc_admin_section_close();

osc_admin_body_close();
```

- **`osc_admin_page()`** declares the screen once at the top: its `heading` (the `<h1>`),
  `buttons`, `help` and the rest. Every screen declares a heading. With `help`, `'docs' =>
  'configure/mail-server/'` adds a "Read the docs" link to that page of these docs, and
  `'help_title'` a heading. A theme with its own page header gets them as `docs_url` and `help_title`.
- **`osc_admin_body_open()` / `osc_admin_body_close()`** hold all the blocks of the screen
  as direct children. The body spaces them with a gap.
- **`osc_admin_section()` / `osc_admin_section_close()`** are a titled block. `'level' =>
  'subsection'` makes a smaller one, `'actions'` puts buttons at the end of the title row.
- Inside a section: `osc_admin_table()` or `osc_admin_data_table()` for rows,
  `osc_admin_form_open()` with `osc_admin_field()` for inputs, `osc_admin_action_section()`
  for a row of buttons.

## Body layouts

`osc_admin_body_open()` takes `'layout'`:

| Layout | Use it for |
|---|---|
| `stack` (default) | One column of blocks. |
| `split` | A record and a rail beside it. End the main column with `osc_admin_body_rail()`. On a phone the rail stacks under the record. |
| `grid` | Tiles, as on the dashboard and Statistics. |

`'id'`, `'class'` and `'attrs'` go on the body. Pass `'attrs'` raw: it is escaped for you.

## Which helper for which job

| Job | Helper | Signature |
|---|---|---|
| A card with a title | `osc_admin_panel_open()` / `osc_admin_panel_close()`. `'stack' => true` spaces its content by gap, `'count'` adds a count badge to the title. | `($title, $opts)` |
| A titled block | `osc_admin_section()` / `osc_admin_section_close()` | `($title, $opts)` |
| A table | `osc_admin_table()`. Options: `'caption'`, `'empty'`; per-cell `'colspan'` and `'th'`. | `($columns, $rows, $opts)` |
| A table with a bulk column, filters and paging | `osc_admin_data_table()` | `($aData, $opts)` |
| A row of filters or buttons above a table | `osc_admin_toolbar_open()` / `osc_admin_toolbar_close()` | `($opts)` |
| Tabs | `osc_admin_tab_nav()` | `($links, $class, $opts)` |
| Status filters for a list, as chips with counts (All, Active, …) | `osc_admin_filter_chips()`, or `'chips'` on `osc_admin_list_filter()` to put them in the table toolbar. Links take the same keys as tabs. | `($links, $class, $opts)` |
| A state next to a record | `osc_admin_status()` | `($state, $word, $title)` |
| A warning or a note | `osc_admin_callout()` | `($tone, $text, $opts)` |
| Nothing to show | `osc_admin_empty()` or a table's `'empty'` option | `($opts)` |
| Ask before deleting | `osc_admin_confirm_dialog()` | `($opts)` |

Do not write your own tabs, status pills, callouts, empty states or confirm dialogs. The
rules tests in core fail when a template does.

## Choosing between similar helpers

Some helpers look alike. Pick by what the content is.

| Job | Use | Not |
|---|---|---|
| A block of screen content with a heading | `osc_admin_section()` | |
| A card: a border and a title bar, such as a side box or a dashboard tile | `osc_admin_panel_open()` | `osc_admin_section()` |
| A heading and intro line between fields in one form | `osc_admin_form_section()`. It prints no wrapper and has no close. | `osc_admin_section()` |
| Any screen body | `osc_admin_body_open()` with `'layout'` `stack`, `split` or `grid` | |
| Editing one record, with a sticky rail for status and Save | `osc_admin_editor_open()` | `osc_admin_body_open()` with `split` |
| Paging under a list with DataTables-shaped `$aData` | `osc_admin_pagination()` | |
| Paging when you only have total, per-page size and page number | `osc_admin_pager()` | |
| One label and one control | `osc_admin_field()` | `osc_admin_form_row_open()` |
| A row holding your own markup | `osc_admin_form_row_open()` / `osc_admin_form_row_close()` | |
| One label over several controls | `osc_admin_field_row()` | |

No core screen calls `osc_admin_field_row()`, `osc_admin_secret()` or `osc_admin_page_titled()`. They stay for themes and plugins. `osc_admin_secret()` is `osc_admin_field()` with `'type' => 'secret'`.

## No icons, no margins

- **Icons** go on buttons, status marks, callouts and dialogs. Not on headings, intro or
  lead lines, empty states or dashboard tiles.
- **Spacing** comes from the gap of the body, section or stacked panel. Do not add `mt-*`,
  `mb-*`, `<hr>` or `<br>` between blocks. A block that needs space has the wrong parent.
- **A long form** ends in one right-aligned Save bar, sticky at the foot of the window.

## Installing an admin theme

Put the theme in `oc-admin/themes/<folder>/` with a `theme.json`. The folder name may hold letters, digits,
`-` and `_`, up to 64.

```json
{
    "name": "Slate",
    "version": "1.0",
    "parent": "modern",
    "requires": ["css/slate.css"]
}
```

| Key | Meaning |
|---|---|
| `name`, `version` | Required text, shown to the admin. |
| `parent` | Optional. `modern` takes each file the theme does not have from Modern. |
| `requires` | Optional. Files in the theme folder that it cannot work without, such as built CSS. |

With a wrong `theme.json` or a missing required file, the whole admin uses Modern. Otherwise each admin can
try the theme from a card on the dashboard or **My admin layout** in the account menu, and
**Settings → General → Admin theme** sets it for the site. "Not now" hides the card until `version` changes.
If a theme breaks the admin, open `/oc-admin/index.php?action=admin_layout`: it always uses Modern.

A theme without `theme.json` still works when it is the site's admin theme, but it is not offered, and an
update of ShopClass sets the site back to Modern.

An update to a new version line, such as 7.3 to 7.4, replaces `oc-admin`. Add your theme again after it.

`AdminThemes::themeInfo()` returns the `name` and `version` of the theme in use, or `null`.

In a theme with a parent:

- Start `functions.php`, if you have one, with `require_once AdminThemes::fallbackPath() . 'functions.php';`.
  Modern's templates need what it loads.
- Give the whole file name to `osc_current_admin_theme_url('css/slate.css')` and the other
  `osc_current_admin_theme_*` functions. Without a file name they return Modern's folder.

### The listing table

A theme's `items/index.php` can set these variables, then require Modern's file:

| Variable | Value |
|---|---|
| `$listingTable` | Options for `osc_admin_data_table()`. An option here replaces Modern's option of the same name. |
| `$listingDisplay` | A closure that gets the current tab and prints after the toolbar. |

## Admin theme markup

At the top of the admin theme's `functions.php`, declare the classes and features its templates use.

```php
AdminThemes::getInstance()->declare([
    'classes'  => ['panel' => 'my-panel', 'table' => 'my-table'],
    'features' => ['full-titles', 'folded-columns'],
]);
```

Each call replaces the previous declaration. Unknown names are ignored, and `supports()`
and `classFor()` answer `false` and `''` for them, so a theme can use a name from a newer
version. A class value may hold letters, digits, spaces, `-` and `_`; any other character
drops the whole value. The supported names are listed in `AdminThemes`. A shared part appends `classFor('panel')` to its
class list and checks `supports('full-titles')` when the markup differs. Leave a
feature out to keep the standard markup. For example, a theme that declares
`header-actions` must supply the Forms add buttons and the Messages settings link.

Use the `record`, `record-title` and `record-meta` parts for a list entry, its title
and its second line. `sort-links` holds the date sort controls when columns fold.
`progress` marks the line between order stages.

`menu-groups` prints the sidebar group headings, wraps each section name in
`.osc-nav-name`, and shows a count once: on the section, not again in its submenu.

With `empty-headings`, a list with nothing to show uses a heading. Add
`parts/empty-sign.php` to print a picture before it.

When a theme declares a class for `button` or `status`, those parts also carry
`data-tone` for their colour. A theme that sets
`--osc-reorder-duration` and `--osc-reorder-easing` changes the speed of moved rows.
Settings → Locations fires `osc:locations-updated` on each part it redraws.

### Folded columns

A list names the columns that move under the row title on narrow screens:

```php
osc_admin_data_table($data, [
    'fold' => ['into' => 'title', 'columns' => ['user' => 1, 'date' => 2]],
]);
```

The number says which columns go first: `1` before `2`. With `folded-columns` declared,
the header and cell get `data-fold`, and the title cell gets a text copy in
`data-folded`. The theme's CSS shows one or the other. A cell with a form control or row
actions stays in place. In `osc_admin_table()`, a cell can give its own text with `fold`.

A cell can also be a `record`, a title link with a second line:

```php
['record' => ['title' => osc_esc_html($name), 'url' => $url, 'meta' => osc_esc_html($email)]]
```

`title`, `meta`, `before` and `after` print as HTML. Escape every value a user typed.

### Statistics charts

Add `stats/chart.php` to draw the charts yourself. It returns a function:

```php
return static function (string $id, array $rows, string $label, array $series = []): void {
    // Print the chart.
};
```

`$id` names the chart, such as `placeholder` or `by_country`. `$rows` holds the numbers by
date, or the database rows for places. `$label` is the name of the numbers, and `$series`
the names of the lines when there are several. Escape place names; users type them.
Modern's Google Charts script does not load with your own file.

### Header slots

A theme using Modern's header can add `parts/header-slots.php`. It returns an array.
Every key is optional. The file can read `$oscAdminTheme` (`light` or `dark`).

| Key | Value |
|---|---|
| `html`, `body` | Extra attributes for the corresponding element. Supply raw values. Core escapes them. A `class` on `body` joins the plugins' classes. `lang`, `dir`, `data-bs-theme` and `data-osc-sidebar` on `html` are ignored. |
| `brand` | A closure that adds content inside the site link before its icon. |
| `sidebar_head` | A closure that adds content between the site link and the scrolling menu. |
| `topbar_start` | A closure that replaces the breadcrumb after the menu button. |

Each closure takes no arguments and prints its own markup. Escape text and URLs
with `osc_esc_html()`.

### Sidebar labels

The `admin_menu_items` filter changes sidebar labels, icons and group headings.
It receives a copy of the menu keyed by id. A plugin's own entry has `core` set to
`false`. Section order, destinations, access checks and the search index stay unchanged.
A heading appears when the group changes. An ungrouped section keeps the previous group open.

## Login screens

An admin theme owns the four logged-out screens. Put five files under `login/` in the
theme folder (`oc-admin/themes/<theme>/login/`):

| File | Screen | Posts action |
|---|---|---|
| `frame.php` | wraps all four | none |
| `sign-in.php` | sign in, `?page=login` | `login_post` |
| `forgot.php` | ask for a reset mail, `action=recover` | `recover_post` |
| `new-password.php` | set a password from the mail link, `action=forgot` | `forgot_post` |
| `two-factor.php` | code or backup code, `action=2fa` | `2fa_post` |

Core uses the site default admin theme (`osc_admin_theme()`) for these screens, signed in or
not. A per-admin theme choice never changes them. A theme with fewer than all five files
gives Modern's whole set, with no mixing. An unknown site default theme gives Modern for the
whole admin.

Each file runs in its own scope and reads one array, `$login`. Values are raw: escape what
you print with `osc_esc_html()`, or `osc_esc_js()` in scripts.

| Key | Where | Meaning |
|---|---|---|
| `screen` | all | `sign-in`, `forgot`, `new-password` or `two-factor` |
| `form` | frame | path of the form file; the frame does `require $login['form'];` once |
| `title`, `url`, `image` | all | logo text, link and image, after the `login_admin_title`, `login_admin_url` and `login_admin_image` filters |
| `screen_title` | all | Sign in, Lost your password, Change your password or Two-step sign-in |
| `theme_url` | all | URL of the theme whose set is used, with a trailing slash, for its own assets |
| `action` | all | form action |
| `sign_in_url`, `recover_url` | all | links to the sign-in and reset screens |
| `site_url`, `site_name` | all | for the "Back to" link |
| `demo` | sign-in | `true` to prefill `admin` / `admin` |
| `locales`, `locale` | sign-in | code => name of the admin languages, and the preselected code |
| `captcha` | sign-in, forgot | `true` to call `osc_show_captcha()` |
| `admin_id`, `code` | new-password | for the hidden `adminId` and `code` fields |

Keep this in the parts:

- **Frame order:** `admin_login_header` in `<head>`, then `osc_show_flash_message('admin')`,
  then the form, then `admin_login_footer` before `</body>`. Load
  `osc_assets_url('osclass/flash-dismiss.js')`, and set `lang` and `dir` from
  `osc_current_admin_locale()` and `osc_admin_locale_text_direction()`. Plugin flash
  messages with an `.ico-close` outside `.flashmessage` must still close.
- **Forms:** `method="post"` to `$login['action']`, hidden `page=login` and `action`, and
  these field names: `user`, `password`, `locale`, `remember`, `email`, `new_password`,
  `new_password2`, `adminId`, `code`. The two-factor input uses `id="two_factor_code"` and
  `name="code"` for both one-time and backup codes. Core adds the CSRF token to every POST form.
- **Form hooks, in order:** sign in `login_admin_form`, then `admin_login_form`, then the
  captcha (`osc_show_captcha('admin_login')`); forgot: the captcha
  (`osc_show_captcha()`), then `admin_forgot_password_form`; new password:
  `admin_forgot_form`; two-factor: none.
- **Ids:** sign in `loginform`, `user_login`, `user_pass`, `user_language`, `remember`,
  `submit`; forgot `recoverform`, `user_email`, `submit`, `nav`; new password
  `new_password`, `new_password2`, `submit`, `nav`; two-factor `twofactorform`,
  `two_factor_code`.

Core still owns sign-in, lockout, the two-factor cookie, the reset code check, CSRF, every
redirect and message, and the hooks `init_admin_login`, `before_admin_html` and
`after_admin_html` around the frame.

## Settings form parts

Settings forms (core settings screens and plugin or theme pages declared with the settings
API) are drawn by parts in `oc-admin/themes/<theme>/form/`. Core builds the data, calls the
parts, and prints no markup of its own. Item, page, e-mail and public forms do not use them.

Core uses the current admin theme's file (a per-admin choice applies), else Modern's. This is
per file: a theme writes only the parts it wants to change.

| File | Variable | Prints |
|---|---|---|
| `form/page.php` | `$form` | the `<form>`, the hidden route fields and the children |
| `form/section.php` | `$section` | one group: heading, intro, fields, after-group output |
| `form/section-links.php` | `$links` | "On this page" links; Modern prints nothing |
| `form/errors.php` | `$errors` | form-level error list; Modern prints nothing |
| `form/actions.php` | `$actions` | the submit row |
| `form/field/row.php` | `$field` | one field's row: label, control, affixes, error, help |
| `form/field/translated.php` | `$field` | locale tabs and one panel per locale |
| `form/field/<kind>.php` | `$field` | the control alone |

Kind files: `text.php` (text, email, url, tel), `number`, `color`, `secret`, `textarea`,
`richtext`, `select`, `radio`, `checkbox`, `hidden`, `image`, `category-modes`, `custom`.

Each file runs in its own scope and reads one array. Values are raw: escape what you print
with `osc_esc_html()`. Keys ending in `_html` are ready markup and print as given, so they must be
escaped by whoever builds them. Ignore keys you do not use; more may be added.

Output of a custom field's `render` callback and of `settings_page_after_group` is captured and
placed by the theme's row and section parts. Modern's control parts share `form/field/_attrs.php`;
a theme that copies a control part must ship that file or inline it. `describedby` holds the
declared ids: print them with `error_id` in one `aria-describedby`.

**Render order.** Children render first and reach the parent as `*_html`, so hooks fire as
they always did: section links, then per group each field (filter `admin_form_render_field`,
control, translated, row), then `settings_page_after_group`, then the section; then errors,
actions and the page. Core marks the page title as drawn when a section is it, so a theme
that never calls `osc_admin_page_head()` cannot get two titles.

**`$form`:** `page_id`, `url`, `method` (`post`), `name`, `upload`, `hidden` (name => value,
in order), `titled`, `sections`, and `section_links_html`, `errors_html`, `sections_html`,
`actions_html`. Print a `<form method="post">`, every hidden input and all four children. Do
not print a CSRF token; core adds it.

**`$section`:** `page_id`, `index`, `title`, `anchor` (print it as the section `id`; the
finder links to it), `intro`, `show_title`, `page_title` (this heading is the page title),
`heading_level` (2 or 3), `field_names`, `fields_html`, `after_html` (print both, in that
order).

**`$links`:** `page_id`, `titled`, and `sections`, each with `index`, `title`, `anchor`,
`show_title`, `field_names`. A theme that names an untitled group prints the same anchor
(`\mindstellar\admin\ui\Form::anchor($title)`) on its section.

**`$errors`:** `page_id`, `messages` (the refusals of this page's last rejected save, plain
text) and `fields`, each `{id, error_id, label, code, text}`, in form order.

**`$actions`:** `buttons`, each `{label, type, variant, url, icon, title, class, attrs}`
(`variant` is primary, secondary, danger, dim or outline-danger; a `url` makes it a link);
`dirty`, `dirty_one`, `dirty_many` (with `%d`) and `sticky`.

**`$field`, every kind:**

| Key | Meaning |
|---|---|
| `kind`, `name`, `id` | print `id` on the control: the finder links to `#field-<name>` |
| `label`, `label_html`, `row_label`, `label_for` | `label_html` wins when set; `label_for` empty means plain text |
| `layout` (`row`, `stacked`), `row` | `row` false: print the control alone |
| `required`, `required_attr`, `disabled` | `required` is the label marker, `required_attr` goes on the control |
| `attrs`, `placeholder`, `maxlength` | `attrs` value `true` is a bare attribute; null means none |
| `error`, `error_id` | when `error` is set, print it in an element with `error_id` and `aria-invalid="true"` on the control |
| `help`, `help_html`, `help_tone`, `help_id` | `help_html` wins; `help_tone` is `''` or `warning`; print `help_id` on the hint element |
| `describedby` | ids the declaration already put in `aria-describedby` |
| `prefix`, `suffix`, `width`, `class`, `monospace` | `width`: `''`, `text`, `num`, `key`, `select`, `full` |
| `depends`, `depends_json` | master field name and its JSON value list |
| `control_html` | `row.php` only: the control part's output |

`aria-describedby` can name the hint and the error together. Join `describedby`, `help_id`
and `error_id`, skipping empty ones, so an id the field already declares is kept.

Keys per kind:

| Kind | Keys |
|---|---|
| text, email, url, tel | `input_type`, `value` |
| number | `value`, `min`, `max`, `step` |
| color, hidden | `value` |
| textarea | `value`, `rows` |
| richtext | `value`, `rows`, `editor_config` |
| secret | `saved`, `reveal`, `show_label`, `hide_label`, `removable`, `remove_name`, `remove_id`, `remove_label`, `remove_note`; never a value |
| select | `value`, `options`: `{value, label, selected}` or `{group, options}` |
| radio | `value`, `options`: `{value, label, id, checked, disabled, custom_html}` |
| checkbox | `checked`, `value` |
| image | `value`, `preview_url`, `kept`, `remove_name`, `remove_id`, `accept`, `choose_label`, `remove_label` |
| category_modes, custom | `html`, ready markup from core's picker or the declaration's `render` |

A translated field (text, textarea, richtext with `translate`) also has `tabs`, `strip` and
`locales`, each `{code, name, panel_id, open, mine, mine_label, error, note_html, control,
control_html}`, site default first, and `value` is code => text.

When `removable` is true, `secret` draws a checkbox named `remove_name` with value `1`; without
it the admin cannot clear the key. Show `remove_note` only while the box is checked.

**Keep for Modern's scripts:** `data-osc-depends` and `data-osc-depends-value` on the element
around label and control; `data-osc-dirty-bar`, `data-osc-dirty-one`, `data-osc-dirty-many`
and an element with class `form-actions-status` in the actions row; `data-osc-reveal`;
`.field-image`, `.field-image-input`, `.field-image-name`; `.field-translate`, its
`.osc-tab > ul > li > a[href="#<panel_id>"]`, `.field-translate-panel#<panel_id>` and
`data-osc-tab-error`; `data-osc-richtext` on the textarea.

Core still owns names, ids, anchors, hidden route fields, CSRF, values, validation and error
text, the editor config, the depends JSON, and every hook call and its order.

A theme that only restyles the row copies Modern's `form/field/row.php` and edits it:

```php
<?php
/** @var array<string,mixed> $field */
echo '<div class="my-row"><label for="' . osc_esc_html($field['label_for']) . '">'
    . osc_esc_html($field['row_label']) . '</label>' . $field['control_html'] . '</div>';
```

## Dashboard

Plugins add panels to the dashboard and numbers to its chart. See [Dashboard widgets and statistics](/docs/developers/dashboard-widgets/).

## Plugin pages

A plugin page that does not open a body stays in plain block flow, as before: nothing about
it changes. Core's old classes (`.widget-box`, `.form-row`, `.render-title`, `.osc-panel`
and the rest) keep their look and their margins for those pages. Open a body to opt in to
gap spacing. Inside a body, those margins are zeroed so the gap is the only spacing.

See also [Admin editors](/docs/developers/admin-editors/) for add/edit screens and
[Settings pages](/docs/developers/settings-pages/) for screens core renders for you.
