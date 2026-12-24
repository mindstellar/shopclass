---
title: Administrator menus
description: Add and remove admin panel menu entries from a ShopClass plugin or theme with the osc_add_admin_menu_page helpers.
sidebar:
  order: 5
---

Plugins and themes usually need somewhere in the admin panel for their own
screens. The menu helpers add sections and entries to the administration menu.

## Adding a top-level section

```php
osc_add_admin_menu_page(
    $menu_title,
    $url,
    $menu_id,
    $capability = 'administrator',
    $icon_url   = null,
    $position   = null
);
```

:::caution[Argument order]
`$capability` comes **before** `$icon_url`. Older Osclass documentation had
these two the other way round. Passing an icon where a capability is expected
silently hides your menu from every user.
:::

## Adding an entry under it

```php
osc_add_admin_submenu_page(
    $menu_id,
    $submenu_title,
    $url,
    $submenu_id,
    $capability = 'administrator',
    $group = null,
    $match = array()
);
```

`$group` names a heading inside the section, such as `content` or its full id
`settings_group_content`. Settings has these headings: `general`, `content`, `email`,
`security` and `system`. The entry goes at the end of that group. `$match` lists other admin
URLs that should light this entry, for the tabs of one screen. A declared settings page
takes the same placement with `'group' => 'content'` and can draw tabs with `'tabs'`.
A page with `'menu' => ''` that is reached only through its tabs lights the entry of its
first tab whose link is in the menu.

A section keeps its own settings: Listings, Users, Media and Billing each end with a
Settings entry, and those screens draw no group tabs. Core's selling pages go into Billing with
`'menu' => 'billing'` and no group. With billing switched off there is no Billing section, and
such a page goes to the "Other" group of Settings. A plugin's page placed in Billing, Settings or
any other section moves to the plugin's group under Plugins (see below).

The Settings sidebar lists the groups, not the entries. Each Settings screen draws a tab
row of its group's entries, so a plugin entry placed by `$group` appears as a tab. An entry
added to Settings with no group, or an unknown one, goes to an "Other" group. The "Find a setting" box in the top bar searches every entry, and the sections and fields of every declared settings page. To keep a second tab row off a
screen, draw the page's form inside it with `osc_admin_settings_form($page, array('titles' => false))`
and set `'return_url'` on the page so a save comes back to that screen.

## Add your page to a settings tab

A page in a group appears as a tab of that group on every screen of the group, with no further code. Group names are `general`, `content`, `email`, `security` and `system`. This is for core screens: a plugin's page here moves to its group under Plugins, so a plugin registers with `'menu' => 'plugins'`.

```php
osc_register_settings_page('reports', array(
    'title' => __('Reports', 'reports'),
    'menu'  => 'settings',
    'group' => 'content',
));

osc_add_admin_submenu_page(
    'settings', __('Reports', 'reports'), $listUrl, 'reports-list',
    'administrator', 'content', array($settingsUrl)  // $match: other URLs that light this entry
);
```

## Sidebar labels and groups

Since 7.3, `admin_menu_items` filters a copy of the menu once per sidebar render.
Each section has a `title`, `icon`, `core` flag, `group` and `sub` entries keyed by id.
A child has a `title` and `core`. Replacing an entry during `admin_menu_init` clears its
`core` flag. Check this flag before renaming a core entry.

```php
osc_add_filter('admin_menu_items', static function (array $items): array {
    if (!empty($items['pages']['core'])) {
        $items['pages']['group'] = __('Content', 'mytheme');
        $items['pages']['icon'] = 'bi bi-book';
    }

    return $items;
});
```

Core accepts plain text for titles and group headings, and CSS classes for icons.
A heading appears when the group changes. An ungrouped section does not end the
current group. Without groups, the sidebar keeps its usual dividers.
Links, order, permissions, breadcrumbs, tabs and search results stay the same.
Typed listeners use `mindstellar\admin\event\MenuItemsResolving`
with `items()` and `setItems()`.

## Search admin

The admin finder (opened with `/` in themes that offer it) searches one list with five kinds of row.

| Type | Holds | Comes from |
|---|---|---|
| 0 | Pages | The admin menu, so your own entries show with no extra code |
| 1, 2 | Settings sections and fields | Declared settings pages |
| 3 | Actions that open a form or a confirm screen, such as "New page" | A core list and `admin_finder_rows` |
| 4 | Help links | A core list of docs topics and `admin_finder_rows` |

An admin never sees a row for a screen they cannot open. A moderator gets only entries marked `moderator` whose `page` is one a moderator may open. A URL outside the admin base is dropped. The finder is off for moderators for now.

Keep your menu links stable. A count, token or time in a link changes the list's cache key on every visit.

### For theme authors

`mindstellar\admin\finder\AdminFinder::url()` gives the address of the list, or `null` when this admin may not use the finder. The reply is `{"rows": [...]}`, each row `[type, label, path, url, aliases, priority]` with the types above. A `priority` of `null` means the row is not suggested when the box is empty. Every value is plain text, so set it with `textContent`, never `innerHTML`.

### Add your own actions and help

Use the `admin_finder_rows` hook. It runs once when the list is built and gets an object with two methods.

```php
use mindstellar\admin\finder\event\FinderRowsCollecting;

osc_add_filter('admin_finder_rows', function ($event) {
    if ($event instanceof FinderRowsCollecting) {
        $event->addAction(
            __('New record', 'myplugin'),
            osc_route_admin_url('myplugin-records-edit'),
            path: __('My plugin', 'myplugin'),
            aliases: 'add create',
            priority: 1
        );
        $event->addHelp(__('My plugin guide', 'myplugin'), 'https://example.com/docs/guide/', aliases: 'manual');
    }
    return $event;
});
```

Pass the label and URL first, and the rest by name. Only those names are kept stable.

- `addAction($label, $url, path:, aliases:, priority:, moderator:)`: the URL must be on the admin base and must open a form or a confirm screen. A link that changes data when opened is not an action. Pass `moderator: true` only for a screen a moderator may open.
- `addHelp($label, $url, aliases:, priority:, path:)`: the URL must start with `https://`. The path shows after "Help ›".
- `priority` suggests the row when the box is empty, lower first. Core renumbers suggested rows 1, 2, 3 within each group, and core rows win a tie.

A row with an empty label, a bad URL or a priority below 1 is refused and logged. Tags are stripped from labels.

The browser keeps the list for up to a day. It fetches it again when the menu, the active plugins or a plugin's main file change. So add the same rows every time; do not make them depend on your plugin's settings or data.

## Removing entries

```php
osc_remove_admin_menu_page($menu_id);
osc_remove_admin_submenu_page($menu_id, $submenu_id);
osc_remove_admin_menu();                              // clears the lot
```

Removing core entries is a blunt instrument: another plugin may be linking to
what you just deleted. Use capabilities to hide a menu instead.

## Adding to an existing core section

Most plugins belong under a section that already exists, not one of their
own. There is a helper for each core section:

```php
osc_admin_menu_items($submenu_title, $url, $submenu_id, $capability = null, $icon_url = null);
osc_admin_menu_categories(…);
osc_admin_menu_pages(…);
osc_admin_menu_appearance(…);
osc_admin_menu_plugins(…);
osc_admin_menu_settings(…);
osc_admin_menu_tools(…);
osc_admin_menu_users(…);
osc_admin_menu_stats(…);
```

They cover Listings, Categories, Pages, Appearance, Plugins, Settings, Tools,
Users and Statistics.

## Example

```php
function myplugin_admin_menu()
{
    osc_add_admin_menu_page(
        __('My plugin', 'myplugin'),
        osc_admin_render_plugin_url('myplugin/admin/settings.php'),
        'myplugin',
        'administrator'
    );

    osc_add_admin_submenu_page(
        'myplugin',
        __('Settings', 'myplugin'),
        osc_admin_render_plugin_url('myplugin/admin/settings.php'),
        'myplugin_settings',
        'administrator'
    );
}

osc_add_hook('admin_menu_init', 'myplugin_admin_menu');
```

Use a **unique** `$menu_id`. Prefix it with your plugin folder: two plugins
claiming the same id overwrite each other's menus.

:::caution[Settings screens]
Pointing a menu at a hand-written `admin/settings.php` is deprecated for
settings. [Declare a settings page](/docs/developers/settings-pages/) instead.
Core adds its menu entry for you. For a screen that edits one record, build
it from the [editor components](/docs/developers/admin-editors/).
:::

## The header of your own screen

Core draws the page header before your screen's file runs, so the file cannot add to it.
Declare it when the plugin loads instead, for a screen on an admin route:

```php
osc_add_hook('init_admin', function () {
    osc_admin_plugin_page('myplugin-records', array(
        'title'   => __('Records', 'myplugin'),
        'help'    => __('What this screen is for, in a sentence or two.', 'myplugin'),
        'actions' => array(
            array('icon' => 'bi-plus-circle-fill', 'url' => osc_route_admin_url('myplugin-records-edit'), 'title' => __('Add', 'myplugin')),
        ),
    ));
});
```

`title` is the browser title and the page title in the header row. Set `heading` for a
header title other than `title`. If your screen's file prints the same title with
`osc_admin_page_head()`, that call prints nothing. `help` puts the **?** beside the heading,
as core screens have; it may be a callable that prints the help. `actions` are the buttons
beside it.

The top bar shows the path to the screen: the section your entry sits under, linked to its
main screen, then the header title. On a plugin's screen it reads Plugins › plugin name › page,
where the page is the header title or, with none, the entry's label. `osc_admin_breadcrumb()`
draws it; a theme that replaces the top bar calls it in the same place.

Core groups the Plugins section by plugin: each active plugin's entries sit under a heading
with its name. That heading replaces plugin dividers: one you add with
`osc_add_admin_submenu_divider()` is not drawn. An entry you add to another section, such as
Billing or Tools, shows in your group instead, with the same URL and id. Its label stays, except
a declared settings page's entry, which is labelled Settings. The menu data keeps it under the
section you chose.

:::note[For plugin authors]
Register your links under Plugins (`osc_admin_menu_plugins()`, or `'menu' => 'plugins'` for a
settings page). Links in other sections are moved there anyway. On Shopclass 7.0 there are no
groups, so the same links show as a flat list under Plugins.
:::

Core tells which plugin an entry belongs to by the plugin code that is running when it is added.
A `renderplugin` link is also matched to its plugin by its `file` or by the file of its `route`.
An entry keeps its capability, so a link marked `moderator` shows to moderators in its group.

