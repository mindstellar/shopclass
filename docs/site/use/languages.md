---
title: Languages
description: "Add and manage languages in a ShopClass site, and translate the content (categories, pages, form labels and e-mail templates) yourself."
sidebar:
  order: 12
---

ShopClass is multilingual throughout: categories, static pages, custom
fields and e-mail templates all carry a value per active language.

**Settings → Languages.**

## Adding a language

![The Manage Languages screen: a table of installed languages with Site default and Admin default labels and an Upload language button.](../images/use/languages.webp)

**Add language** installs from the official translations. What is
available comes from
[**mindstellar/shopclass-i18n**](https://github.com/mindstellar/shopclass-i18n),
which is where translations are maintained and where you contribute a fix.

If the language you want is not offered (the screen says *no official
languages available* when it cannot reach the list), you can **upload** a
translation file directly.

Each language has two separate switches:

- **Enabled (website)**: visitors can see the site in this language.
- **Enabled (oc-admin)**: admins can use the admin panel in this language.

Turn one on without the other to prepare a language before showing it to
visitors, or to give your team an admin language your visitors don't have.

## Setting the default

The site default language is set in **Settings → General**. It is what visitors
see before they choose, and what content falls back to.

**Settings › Languages** marks the **Site default** and the **Admin default**.
Use **Make site default** or **Make admin default** on a language's row to
change them. The admin default is the language the admin sign-in page offers first. You can also set it in **Settings → General** under **Default admin language**. The title and description of the site can be set per language there too.

Content language tabs list the site default first and open on it. Pages,
e-mail templates and custom fields get a tab for each language that is on for
the website.

Text saved in a language that is now off still shows in the page, e-mail
template, listing and category editors, on a tab marked **· off**. **Copy to**
puts it in the main language's tab.

If the default is empty or its language folder is missing, Shopclass uses
en_US, else the first language that is on.

## What you have to translate yourself

Installing a language translates the **interface**. Your own content is
not translated by anyone but you:

| Content | Where |
|---|---|
| Category names | **Listings → Categories**: one name per active language |
| Static pages | **Pages**: title and body per language |
| Field and form labels | **Forms**: the admin requires a name for the site default language |
| E-mail templates | **Settings → Email templates**: per language |

:::caution[An empty translation shows as empty]
A category or page with no text for an active language renders blank to
visitors using it. Either translate everything, or do not enable the
language yet.
:::

## Changing or translating a text

The Translator plugin changes any text of the interface, your theme or a
plugin, one language at a time. Install it from **Plugins → Browse** or
upload the zip (see [plugins](/docs/use/plugins/)). It needs Shopclass 7.0.6
or later. The screen is **Tools → Translator**.

Your changes are saved in `oc-content/plugin-data/translator/`. They survive
core, theme and plugin updates. Keep that folder in your backups (see
[backups and maintenance](/docs/use/backups-and-maintenance/)).

**Import and export** on that screen uploads a `.po` file: **Add** merges it
into your changes, **Replace** keeps only the texts in the file. **Undo last
upload** puts your texts back once, also after **Remove all my changes**.
**Export full** downloads the whole translation as `.po`; **Export all**
gives every source as one `.zip`.

Category names, pages, form labels and e-mail templates are content. They
keep their own screens, as in the table above.

:::tip
A mistake in an official translation is best fixed in
[shopclass-i18n](https://github.com/mindstellar/shopclass-i18n), so everyone
gets it. See [contributing](/docs/developers/contributing/). Use the plugin
for wording that is only yours. Its
[README](https://github.com/mindstellar/shopclass-plugin-translator) has the details.
:::

## Deciding how many to run

Each active language multiplies the content you maintain: every new
category and every new page needs another translation, forever.

Two languages done properly beat five done half-way. On a local
marketplace, one language done well usually beats both.

## Searching places by name

A search can match a place by its name in any language. Only the first 10 typed names per level (country, region, city) are matched this way; any more match the stored name only.

## Contributing a translation

Translations live in
[shopclass-i18n](https://github.com/mindstellar/shopclass-i18n). Fixing an
awkward string in a language you speak takes minutes, and is one of the
most useful contributions to the project: see
[contributing](/docs/developers/contributing/).
