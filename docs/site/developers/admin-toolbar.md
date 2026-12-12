---
title: Admin toolbar
description: Add shortcuts to the ShopClass admin toolbar from a plugin using AdminToolbar and the add_admin_toolbar_menus hook.
sidebar:
  order: 8
---

The toolbar across the top of the admin panel holds shortcuts: publish a
listing, jump to the front end, see pending comments. Plugins can add their own
nodes to it.

## Adding a node

```php
AdminToolbar::getInstance()->add_menu(array(
    'id'    => 'my-node',
    'title' => 'My shortcut',
    'href'  => osc_admin_render_plugin_url('myplugin/admin/index.php'),
    'meta'  => array('class' => 'my-node', 'target' => '_blank'),
));
```

`getInstance()` needs Shopclass 7.0. A plugin that also supports 6.x calls `newInstance()`, which still works on 7.0.

| Key | Meaning |
|---|---|
| `id` | Unique identifier for the node. Prefix it with your plugin folder. |
| `title` | The visible label. HTML is accepted, so escape anything user-supplied. |
| `href` | Where it links. Optional: omit for a plain label. |
| `meta` | Extra attributes: `class`, `onclick`, `target`, `title`, `tabindex`. |

## Hooking it up

Add a node on the `add_admin_toolbar_menus` hook. It fires while the toolbar
is being built:

```php
function myplugin_toolbar()
{
    AdminToolbar::getInstance()->add_menu(array(
        'id'    => 'myplugin-home',
        'title' => osc_page_title(),
        'href'  => osc_base_url(),
        'meta'  => array('class' => 'user-profile', 'target' => '_blank'),
    ));
}

osc_add_hook('add_admin_toolbar_menus', 'myplugin_toolbar', 0);
```

The third argument is priority. Lower numbers run earlier, so `0` puts your
node near the front of the bar.

## Core counters

Core adds two counters to the toolbar, ids `comments` and `spam`. They read the review counts
that the admin bell and menu badges use, so they run no query of their own.

| Id | Counts | Links to |
|---|---|---|
| `comments` | Comments waiting for review: not yet approved, disabled or marked as spam. | `?page=comments` |
| `spam` | Reported listings not marked as spam, plus listings the keyword filter hid and that are still blocked. | `?page=items&action=items_reported` |

Each shows only while its number is above 0. The numbers can lag a change by up to a minute.
Before 7.2 the `spam` counter counted every listing marked as spam.

## Keep it to one

The toolbar is shared by every plugin on the install, and it is narrow. Add
one node per plugin, with a short label. Put everything else behind an
[admin menu entry](/docs/developers/admin-menus/).
