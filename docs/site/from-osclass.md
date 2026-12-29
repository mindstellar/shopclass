---
title: Upgrade an Osclass site
description: "Upgrade path from Osclass 3.9 or 5.x to ShopClass: what carries over, what to check, and how to roll back."
sidebar:
  order: 3
---

ShopClass is Osclass, continued under its own name. Upgrading is **not** a
migration: there is no export, no re-import and no rebuild. It is the same
application continuing at a higher version number, against the same database.

For the history of why the rename happened and what became of the old project,
see [what happened to Osclass](/osclass/). This page is the mechanical upgrade.

## Which path is yours

| You are on | What to do |
|---|---|
| **Osclass 5.0 – 5.2.2** | Go straight to the newest ShopClass, [by hand](#upgrade-by-hand). |
| **Osclass 3.9** | The same: straight to the newest ShopClass, [by hand](#upgrade-by-hand). |
| **Osclass 3.8 or older** | Update to 3.9.0 first, then go on as above. |
| **Nothing yet** | Skip Osclass entirely: [install ShopClass](/docs/install/). |

:::caution[Do not use the Update button of Osclass 5.x]
It does not work with ShopClass releases. It stops with "Unable to unzip package file" and
changes nothing, so your site keeps running. Upgrade by hand instead.
:::

## Upgrade by hand

1. Copy the **database** and the **whole site folder**, and keep the copy.
2. Set the site to **PHP 8.2 or newer** in your hosting panel. Osclass 3.9 does not run on
   PHP 8, so do this right before the next step.
3. Download `shopclass_v*.zip` from the
   [latest release](https://github.com/mindstellar/shopclass/releases/latest) and unpack it.
4. Delete the folders `oc-admin` and `oc-includes` on the site. Keep `config.php` and
   `oc-content`.
5. Copy everything inside the unpacked `shopclass` folder over the site. Copy only what is
   inside its `oc-content` into yours: your uploads, themes and plugins are in that folder.
6. Open `/oc-admin`, sign in and press **Upgrade now**.

   **Large site** (100,000 listings or more): run this from a shell instead. The button can stop
   halfway when the server's time limit is short. If that happened, run the command to finish.

   ```bash
   php oc-cli.php db:upgrade
   ```

7. Open **Tools → System info → Database**. Press **Repair** if the screen offers it.

Step 7 matters on old sites: a plugin may have added or dropped a column. From a shell, check
with `php oc-cli.php db:doctor` and repair with `db:repair`.

## What carries over untouched

- **Your database**: listings, users, categories, comments, custom fields and
  preferences all stay where they are. The table prefix does not change.
- **Your uploads**: everything under `oc-content/uploads/`.
- **The extension API**: the `osc_*` helper functions, hook names, admin CSS
  class names and `oc-includes/assets/` paths are treated as a public API and
  were deliberately not renamed.
- **Your URLs**: permalink structure is unchanged, so your search rankings are
  not affected by the upgrade.

## What is worth testing

Extensions that reach past the public API into legacy internals may need
attention. So do ones that assume jQuery is loaded in the admin panel: the
admin theme is now Bootstrap 5, and the front end no longer loads jQuery at
all.

Test on a copy of the site first:

1. Clone the database and files to a staging URL.
2. Upgrade the copy.
3. Walk the paths that matter to you: publish a listing, register a user, run a
   search, open each admin screen a plugin adds.
4. Note anything that breaks, then upgrade production.

If a third-party theme is the problem, switch to the bundled one to confirm:

```bash
php oc-cli.php theme:list
php oc-cli.php theme:activate --theme=storefront
```

## Rolling back

Restore the database dump and the file copy you took at the start. Because the
upgrade never rewrites your content, a rollback is a plain restore. There is no
data to un-migrate.

## Frequently asked

**Do I need a new licence or account?**
No. ShopClass is GPLv3 and free, the same as Osclass was, with no account and no
paid tier.

**Will my Osclass plugins keep working?**
Most do, since the extension API was kept deliberately. Plugins that used
undocumented internals are the exception. Test on a copy.

**Does my site have to change domain or URLs?**
No. Only the software's name changed.
