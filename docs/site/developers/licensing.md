---
title: Plugin and theme licensing
description: "Your own plugins and themes can be commercial or closed source: what the ShopClass Plugin and Theme Exception covers, and what it does not."
sidebar:
  order: 3
---

ShopClass supports commercial and proprietary plugins and themes.

A plugin or theme that you write yourself, and that works with ShopClass only through its public hooks, helper functions, widgets and APIs, is your own work. You choose its licence and keep full ownership. You may sell it, keep its source closed, or publish it as open source.

This is granted in the **ShopClass Plugin and Theme Exception** ([LICENSE-EXCEPTION](https://github.com/mindstellar/shopclass/blob/master/LICENSE-EXCEPTION)), an additional permission under section 7 of the GNU GPL v3. ShopClass itself stays under the GPL v3 or later.

## What counts as your own add-on

Your add-on is covered when it:

- uses ShopClass through its **public interface**: action and filter hooks, `osc_*` helper functions, theme templates and template tags, widgets and home sections, documented classes and services, and the REST API;
- contains **only your own work**: your PHP, JavaScript, CSS, images, fonts and text, or material you have the right to use.

Apps that talk to ShopClass only over the REST API are separate programs in any case; no exception is needed for them.

## What is not covered

- **Copied code.** Code, markup or styles copied or adapted from ShopClass, or from a GPL plugin or theme, keep their GPL licence. For example, a theme made by copying Storefront's or Aisle's files stays GPL for those parts.
- **Changes to ShopClass itself.** A modified ShopClass is still under the GPL.

To build on a bundled theme without copying it, make a [child theme](/docs/developers/child-themes/): your child theme's own files are yours.

## Third-party material

Libraries, fonts, images and icons you include keep their own licences. Check that each allows the way you distribute your add-on.

## The ShopClass market

The market lists add-ons published as GitHub releases, under any licence, with a `LICENSE` file. Paid or closed-source add-ons can be sold anywhere you like.

## Questions

This page explains the exception; the text of LICENSE-EXCEPTION is what applies. If you are unsure whether your add-on is covered, ask in [Discussions](https://github.com/mindstellar/shopclass/discussions).
