---
title: Admin notices
description: "Show a site problem or plugin warning in the admin bell with osc_add_admin_notice(), keep it as a standing check with osc_add_admin_check(), and clear it with osc_clear_admin_notice()."
sidebar:
  order: 35
since: "7.1"
---

The bell in the admin top bar lists what needs the owner's attention. A plugin adds a
notice with one call, and the bell and the Notices screen do the rest.

## The shortest complete example

```php
if (function_exists('osc_add_admin_notice')) {
    osc_add_admin_check('acme:no_key', 'warning', fn () => __('No API key is set.', 'acme'), static fn (): bool => osc_get_preference('api_key', 'acme') === '', array(
        'link'       => osc_admin_render_plugin_url('acme/admin/settings.php'),
        'link_label' => fn () => __('Acme settings', 'acme'),
        'menu'       => 'plugins',
        'source'     => 'Acme',
    ));
}
```

The notice shows while `when` returns true and goes away by itself when it returns false.

## Functions

All are in `oc-includes/osclass/helpers/hAdminNotices.php`. They need Shopclass 7.1, so
guard the call with `function_exists()`.

| Function | Does |
|---|---|
| `osc_add_admin_notice(string $type, string\|callable $text, array $options = []): void` | Adds a one-off notice. |
| `osc_add_admin_check(string $id, string $type, string\|callable $text, callable $when, array $options = []): void` | Adds a standing check. |
| `osc_clear_admin_notice(string $id): void` | Removes a notice for every admin. |
| `osc_admin_notices(): AdminNoticeView` | The notices of the signed-in admin: `active`, `hidden`, `count()`, `actionCount()`. |

`$type` is `error` (needs action) or `warning` and `info` (heads-up). A bad type or id is
logged and skipped. The call never throws on a page.

## Options

| Option | Meaning |
|---|---|
| `id` | Lowercase letters, digits and `_ . : -`, up to 101 characters, starting with a letter or digit. Prefix it with your plugin slug, as in `acme:no_key`. Hide and clear work on the id. |
| `detail` | The rest of the message. The panel shows only `$text`; the Notices screen shows both. |
| `link` | Empty, `?page=…`, or an http(s) address under the site URL. Anything else is dropped. |
| `link_label` | The link's words. |
| `menu`, `submenu` | The admin menu area the notice belongs to, such as `plugins` or `tools` and `tools_backup`. Default `dash`. |
| `source` | The area name on the Notices screen. |
| `moderator` | `true` to show it to moderators too. Default `false`. |
| `ttl` | Seconds a one-off notice lives. Default 30 days. |
| `when` | On `osc_add_admin_notice()`: the same as calling `osc_add_admin_check()`. |
| `title` | A short heading, up to 120 characters. The band and the dashboard show it in place of the text. |
| `level` | `headsup`, `action` or `critical`. Leave it out: an `error` notice is `action`, any other type is `headsup`. |

Use `critical` only when the site cannot work until the admin acts, such as a payment method that takes no orders. A critical notice shows in a band on every admin page and has no Hide button, so clear it with `osc_clear_admin_notice()` as soon as the fault is gone.

Text and detail are plain: tags are stripped and each is cut at 500 characters.

## Standing checks and one-off notices

`osc_add_admin_check()` adds a **standing check**. Nothing is stored. Core calls `$when` on each
admin page and shows the notice while it returns true. It is ignored outside the admin.

Register a check on every admin request: when the plugin loads or on `init_admin`, not on a
page-only hook. A check missing from a request counts as stopped, and every admin's hide of it ends.

`$when` runs on every admin page, so keep it cheap: read a preference or a value you already
hold. Do not query the database for lists, scan files or call another server. A `$when` that
throws counts as not firing.

`osc_add_admin_notice()` adds a **one-off**. It is stored until `ttl` ends, until
`osc_clear_admin_notice()` removes it, or until the same `id` replaces it. Raising it again
unchanged is harmless: it keeps its time. Give it an `id` when its text changes. Use it for an event
such as a failed export, and clear it when the cause is fixed. Core keeps at most 100 one-offs
and drops the oldest.

Hiding a notice lasts 7 days, per admin. When a notice is cleared or its check stops firing, every
admin's hide ends too, so a later return shows at once.

## Core's review rows

Core registers one standing check per kind of item that waits for the admin, with the id
`review:<kind>`. The `review:` prefix is core's: do not use it for your own ids.
A row shows only while its count is above 0. A moderator sees only the kinds whose page they may open.

| Kind | Row text | Links to |
|---|---|---|
| `listing.held` | N new or edited listings wait for approval | `?page=items&waiting=1` |
| `listing.flagged` | N listings hidden by the keyword filter | `?page=items&action=items_reported` |
| `listing.reported` | N reported listings | `?page=items&action=items_reported` |
| `comment.pending` | N comments wait for review | `?page=comments` |
| `message.held` | N messages held for review | `?page=messages` |
| `conversation.reported` | N reported conversations | `?page=messages&action=reported` |
| `order.return` | N returns to answer | `?page=billing&action=returns` |
| `order.to_ship` | N orders to ship | `?page=billing&toShip=1` |

The message kinds show while messaging is on. The two order kinds show in shop mode with billing on.
The counts come from one row in the [key-value store](/docs/developers/kv-store/) (group `review`, key `counts`),
rebuilt at most once a minute and when something changes. `order.to_ship` is counted on each read.

Core no longer raises the one-off `order_return:<id>` notice; the `order.return` row replaces it.
One raised before the update is cleared when its return is answered.

## Text that needs a translation

Plugins load before translations. A `__()` call at file load returns English. Pass a callable
for `text`, `detail` or `link_label` and core runs it when the notice is drawn, in the admin's
language:

```php
'detail' => fn () => __('Add a key under Settings.', 'acme'),
```

## Keeping the old banner

Older sites have no notice API. Keep the banner for them and use the API when it exists:

```php
if (function_exists('osc_add_admin_notice')) {
    osc_add_admin_notice('warning', fn () => __('No API key is set.', 'acme'), array(…));
} else {
    osc_add_hook('admin_page_header', 'acme_old_banner');
}
```

`admin_page_header` is unchanged, so banners that already use it keep printing. With the API,
print the full warning only on your own settings page.

## Payment methods in test mode

A gateway does not call `osc_add_admin_notice()`. Register the method on the
`PaymentTestModes` event (the older `admin_payment_test_modes` filter still works, name => settings URL). See
[Payment gateways](/docs/developers/payment-gateways/). Core makes one notice for each method,
with its own hide.

A gateway that is on but has no keys does the same on the `PaymentKeysMissing` event (the older
`admin_payment_keys_missing` filter still works), so the admin learns why checkout offers no payment method.

## Related

- [Key-value store](/docs/developers/kv-store/): stored notices live in the core group `admin_notice`.
- [Admin toolbar](/docs/developers/admin-toolbar/): shortcuts in the same top bar.
- [Notices for site owners](/docs/use/notices/).
