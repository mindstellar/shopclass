---
title: Package specification
description: "The contract a ShopClass plugin or theme must satisfy: header fields, compatibility metadata, versioning and artwork."
sidebar:
  order: 2
---

Every ShopClass plugin and theme declares itself in a comment block at the top
of its `index.php`. Core parses that block to show the package in the admin
list; the registry parses the same block to publish it. One declaration, two
readers, no way for them to disagree.

This page is the practical summary. The normative version (with the parser's
exact behaviour, the manifest schema and the PR validation rules) is
[`docs/PACKAGE-SPEC.md`](https://github.com/mindstellar/shopclass/blob/master/docs/PACKAGE-SPEC.md)
in the repository.

## The header block

A plain PHP comment, immediately after `<?php`:

```php
<?php
/*
Plugin Name: Digital Goods
Plugin URI: https://github.com/mindstellar/shopclass-plugin-digital-goods
Description: Attach downloadable files to a listing and deliver them to buyers.
Version: 2.0.0
Author: Mindstellar
Author URI: https://github.com/mindstellar
Short Name: digital-goods
Requires Shopclass: 6.0.0
Tested up to: 6.4
Requires PHP: 8.0
Support URI: https://github.com/mindstellar/shopclass-plugin-digital-goods/issues
*/
```

:::danger[Keep the block at the very top, and nowhere else]
Core matches each field with a case-insensitive substring search over the whole
file, not a parse of the comment. **The first occurrence anywhere in
`index.php` wins**, and a longer field name contains a shorter one: a line
reading `API Version: 2` placed above `Version: 1.4.0` makes your package report
version `2`. Values also end at the end of the line; they cannot wrap.
:::

### Plugin fields

| Field | Required | Notes |
|---|---|---|
| `Plugin Name` | yes | Human-readable. Falls back to the filename. |
| `Description` | yes | One line. Long prose belongs in `README.md`. |
| `Version` | yes | See [versioning](#versioning). |
| `Author` | yes | |
| `Short Name` | recommended | Should equal your slug. Defaults to `Plugin Name`. |
| `Plugin URI` | recommended | Homepage. |
| `Support URI` | recommended | Rendered as the support icon in the admin list. |
| `Requires Shopclass` | recommended | Minimum core version. |
| `Tested up to` | recommended | Highest core version you have verified. |
| `Requires PHP` | recommended | Minimum PHP version. |
| `Author URI` | optional | |
| `Plugin update URI` | optional | Legacy self-hosted updates: see [auto-update](/docs/developers/auto-update/). |

### Theme fields

Same idea, different names, because theme parsing is a separate function:

| Field | Required | Notes |
|---|---|---|
| `Theme Name` | yes | |
| `Description` | yes | |
| `Version` | yes | |
| `Author` | yes | |
| `Theme URI` | recommended | |
| `Requires Shopclass` | recommended | |
| `Tested up to` | recommended | |
| `Parent Theme` | optional | Slug of the theme this one extends. See [Child themes](/docs/developers/child-themes/). |
| `Widgets` | optional | Comma-separated widget location ids. |
| `Author URI` | optional | |
| `Theme update URI` | optional | Legacy self-hosted updates. |

## Versioning

Use `MAJOR.MINOR.PATCH`. Core compares versions to decide whether an update is
available, so a version that does not sort meaningfully will not update
correctly on people's sites.

`Requires Shopclass` and `Tested up to` decide whether an install offers your
package at all. Set `Requires Shopclass` to the oldest core version you actually
support, not the newest one you happen to run.

### The compatibility badge

Every package card in the admin carries one short verdict about *that* install.
These are the four, and what earns each:

The checks run in this order, and the first one that matches wins:

| Badge | When | What to do |
|---|---|---|
| **Needs 6.5 or newer** | `Requires Shopclass` is above this install | nothing: the site must upgrade first |
| **Needs PHP 8.2** | Core is fine, but `Requires PHP` is above this server | nothing: the server must upgrade first |
| **Tested up to 6.3** | It runs here, but your `Tested up to` minor is behind core's | check it on the new release, then raise `Tested up to` |
| **Works with 6.4** | It runs here and nothing is behind | nothing: this is the goal |
| **No version declared** | You declared none of the three headers | declare at least `Requires Shopclass` |

Two details worth knowing:

- `Tested up to` is compared by **minor line only**. `6.3` and `6.3.7` are the
  same answer, so you do not re-release for a patch.
- Declaring `Requires Shopclass` or `Requires PHP` and **no** `Tested up to`
  still reads as *Works with*. `Tested up to` is what lets a site see that you
  have fallen behind, so declare it.

The catalog uses the same first two checks when it picks which of your releases
an install is offered: the newest one whose `Requires Shopclass` and
`Requires PHP` that site satisfies. So an old release stays reachable for old sites.

## Language packs

A language pack declares itself in its `locale.json`, and the repository's
`locale_list.json` carries one entry per pack with the same fields. Two of them
are checked the way plugin headers are:

| Field | Meaning |
|---|---|
| `requires` | Oldest Shopclass the pack works with, e.g. `"7.1.0"`. A 7.1.0 rc or beta counts as 7.1.0. |
| `requires_php` | Oldest PHP it works with. |

A pack with neither is offered everywhere. One that does not fit is shown
greyed out on **Settings → Languages** with the reason, is left out of the
update count, and is refused if someone tries to install it anyway.

A `locale_list.json` entry may also carry `versions`: older or newer builds of
the same pack, each with its own `version`, `requires`, `requires_php` and
`path` (the repository folder holding its files; `src/translations/<code>/` when
left out). A site takes the newest of the entry and its `versions` that fits.
Cores before 7.0.24 and 7.1.2 ignore `versions` and use the plain entry, so keep
it working for them.

```json
{
  "locale_code": "fr_FR",
  "name": "French (France)",
  "version": "1.0.154",
  "versions": [
    {
      "version": "2.0.3",
      "requires": "7.1.0",
      "requires_php": "8.2",
      "path": "src/7.1/translations/fr_FR/"
    }
  ]
}
```

## Artwork

| Asset | Plugin | Theme | Spec |
|---|---|---|---|
| Icon | `assets/icon.svg` or `assets/icon.png` | None | Square. SVG preferred; PNG at 256×256. |
| Screenshot | `assets/screenshot-1.png`, … | `screenshot.png` **at the package root** | 4:3, minimum 1200×900. |

The theme screenshot sits at the package root because that is where a decade of
themes already put it, and where core looks.

**Artwork is optional.** Core renders a built-in placeholder for any package
without it (a neutral, theme-aware tile tinted from a hash of the slug), so a
grid of unillustrated packages still reads as distinct tiles rather than broken
images. Do not ship a blank or a "no image" graphic of your own; the fallback is
better than one.

Screenshots must show the package's real interface. No marketing copy, no
logos-on-gradients, no before/after collages.

## Getting listed

Publishing to every install goes through the registries: see
[the market](/docs/developers/market/).
