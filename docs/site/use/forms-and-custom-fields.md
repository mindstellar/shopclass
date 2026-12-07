---
title: Forms & custom fields
description: "Model any category in ShopClass with typed custom fields: reusable fields, forms attached to categories, conditional logic, and form submissions."
sidebar:
  order: 3
---

A car listing needs Make, Model, Year and Mileage. A flat needs Bedrooms,
Floor and Furnished. A job needs Salary and Contract type. ShopClass models
all of that without code, through **fields** grouped into **forms**.

**Forms** in the admin panel.

## The model, in three parts

**Fields** are the individual inputs: *Make*, *Year*, *Fuel type*. A field
is defined once and is **reusable**: the same *Year* field can sit in your
Cars form and your Motorbikes form.

**Forms** are ordered groups of fields: *Vehicle details*, *Property
details*.

**Listings → Categories** are what a form is attached to. A form applies to
one or more categories. Its fields then appear when publishing in those
categories, and as filters when browsing them.

:::caution[A form attached to no category does nothing]
The admin marks it as not attached to a category, and it won't appear on
listings yet. Creating the form is only half the job.
:::

## Creating a form

**Forms → Manage forms** is a two-panel builder: your forms on the left,
your reusable fields on the right. The first card on the left is
[Listing basics](#listing-basics), the built-in fields; your own forms follow it.

![The Forms admin screen: a Vehicle Details form on the left holding Make, Model, Year, Mileage, Fuel Type, Transmission and Condition, beside a panel of reusable fields on the right.](../images/forms/forms-builder.png)

1. Press **+ New form** and name it.
2. Drag fields in from the **Fields** panel on the right, or use the
   form's own **+ Add field** to make a new one.
3. Drag to reorder: this is the order visitors see. You can also reorder
   from the keyboard: focus the grip and use the arrow keys.
4. Open the form's **settings** (the gear icon) to attach it to the
   categories it applies to. Each form shows its **Applies to:** line
   underneath.

## Listing basics

The first card in **Forms → Manage forms** is **Listing basics**. It covers the
fields every listing has: Title, Description, Price, Photos, Location, City area,
Address, and the contact Name, E-mail and Phone. They apply to every category and cannot
be removed.

Press the edit button on a field to change its words:

- **Label** replaces the field's name on the form.
- **Help text** is one short line under the field, such as "Say what it is and
  its condition."
- **Placeholder** is an example shown inside the empty box. Photos has no
  placeholder.

Each word is saved per language. Leave a box empty to use the default. A
language with no words of its own uses the site language's words.

The words show on the post form and on the admin's Add and Edit listing screen.
Help text and placeholders reach every theme. Labels need a theme that reads
them: Storefront does; another theme keeps its own field names. On Location, the
help text is an extra line under the built-in hint, and the placeholder shows
only when the location is one search box.

### Order of the fields

Listing basics shows three groups: General information, Listing location and Your contact information. Drag a
field by its grip, or focus the grip and use the arrow keys, to move it inside its group. Fields do not move
between groups. The post form shows the same three groups, each under its heading, in this order. A group with
nothing to ask is left out. Your custom fields come right after Description.

### Width and CSS class

Every field's panel, built-in or custom, has a **Width** (Auto, Full or Half) and a **CSS class** box.
Auto means the default: built-in fields have their own (Price, Name, E-mail and Phone are Half), and a custom
field takes its width from its type (Text, Number, Dropdown and similar are Half; Text area, URL and Date range are Full).
Pick Full or Half to override it; pick Auto to go back.

The CSS class box takes class names separated by spaces. Letters, digits, `-` and `_` are allowed, and a name
must start with a letter. Anything else is dropped when you save, repeated names are removed, and the list is
cut to 100 characters. Your theme decides what the width means:
Storefront puts Half fields side by side on wide screens and stacks everything on phones. Themes that do not
read the width keep one field per row. Width and class apply to the post form, not to the admin's Add and Edit listing screen.

### Required, Optional or Off

Each field's panel has **Show this field**. It offers only the choices that make
sense for that field:

| Field | Choices |
|---|---|
| Title, Description, E-mail | Always Required. |
| Price, Photos, Name, Phone | Required, Optional (the default) or Off. |
| Location | Required or Optional (the default). Required also asks how much: country, country and region, or country, region and city. **Location field** picks how the form asks for the place: one box that suggests places (default), separate country, region and city boxes, or dropdown lists (the admin form always uses one box; the theme must print the place field). **Only places from the list** refuses a place typed by hand: posters must pick their town or city from the suggestions, in the web form, admin, API and imports. Off by default; turn it on once your theme prints the place field. |
| City area, Address | Optional (the default) or Off. |

The card shows the choice on each field. Required refuses a listing without the
field from the web form, the admin, the API and imports. Two exceptions:

- A Required contact name applies only to a listing with no owner, such as a
  guest's. A signed-in poster's listing takes the account name.
- A category set to take no price never needs one.

On Location, a city typed by hand counts as given, unless **Only places from the
list** is on for the Location field.

**Off** means the post form does not ask for it. A new listing then has no phone,
and its contact name is saved as "Anonymous" unless it has an owner. Listings
already posted keep what they hold, and an admin editing one still sees the
value. Price and Photos Off also hide those on the site, as the old Listings →
Settings choice did. Your own settings carry over when you update.

A theme with no phone box cannot collect a Required phone, so posting is
blocked until the theme prints one.

The photo minimum stays in **Listings → Settings**; it applies while Photos is
Required.

## Field types

| Type | Use for |
|---|---|
| **Text** | Short free text. Configurable placeholder, help text, default, max length, and a regex pattern (a text-matching rule). |
| **Text area** | Long text. Configurable rows. |
| **Number** | Numeric values, with min, max and step. |
| **Dropdown** | One choice from a list. |
| **Radio buttons** | One choice, all options visible. |
| **Checkbox** | A single yes/no. |
| **URL** | A link, optionally opening in a new tab. |
| **Date** | A single date. |
| **Date range** | A period with a start and an end. |
| **Email** | An address, validated as one. |
| **Phone** | A telephone number. |
| **Autocomplete** | Text with suggestions, with a configurable minimum length before suggesting. |

Plugins can register further types, which appear in the picker alongside
these.

Choose the narrowest type that fits. A **Number** for Year gives you
numeric filtering and sorting; the same thing as **Text** gives you
neither, and sorts `1998` after `10000`.

Editing a field opens its settings beside the form:

![A field's editor: locale tabs for its name, a type picker, a required checkbox, placeholder, help text, default value, a conditional-logic selector and an advanced options section.](../images/forms/forms-field-editor.png)

- **Name** has a tab per active language. The site default language
  is required; see [languages](/docs/use/languages/).
- **This field is required** makes it mandatory on the publish form.
- **Placeholder**, **Help text** and **Default value** turn a bare input
  into one a seller can answer without guessing.
- **Advanced options** holds the rest, including *Tick to allow searches by
  this field* (see [making fields searchable](#making-fields-searchable)),
  *Tick to hide this field from visitors* (for a private answer such as a
  terms checkbox: the poster and admins still see it, the listing page and
  the public API do not; a hidden field cannot also be searchable), and,
  for a URL field, *Tick to open links in new tab*. A URL field takes only
  `http` and `https` addresses.

## Reused fields change everywhere

The admin says so when you edit one: *"Editing this field changes it in
every form that uses it."* A field's card shows how many forms it appears
in.

That is the point: one *Year* field means one consistent set of values
across every vehicle category. But rename it or change its options, and
every form using it changes at once.

If you need a variation, create a separate field rather than editing the
shared one.

## Conditional logic

Every field carries a **Conditional logic** setting with three modes:

| Mode | Effect |
|---|---|
| **Always show** | The default. The field is on the form for everyone. |
| **Show only when…** | The field appears only when another field matches a condition: show *Engine size* only when *Fuel type* is not *Electric*. |
| **Required only when…** | The field is always visible, but only mandatory when the condition matches: make *Registration number* required only when *Condition* is *Used*. |

The available conditions are **is**, **is not**, **is greater than**, **is
less than** and **is filled**.

*Required only when* is the one people miss. It lets you demand the detail
that matters for one kind of listing, without blocking every other kind.

This is how you keep a publish form short. A form with forty fields, most
irrelevant to any given listing, gets abandoned. A form that reveals the
next question based on the last one does not.

## Inheritance down the category tree

A form attached to a parent category applies to its children too. Attach
*Vehicle details* to **Vehicles** and it covers Cars, Motorbikes and Vans
without attaching it three times.

Attach shared fields high in the tree, and specific ones low.

## Legacy fields from before Forms

Fields attached directly to categories (the older Osclass model) still
work. The admin marks them with a **"n cats · no form"** badge and
explains: *attached directly to n categories, outside any form. Drag it
into a form to manage it here.*

They are live on those listings, just invisible to the forms interface.
Dragging one into a form brings it under management without disturbing the
data already captured against it.

There is no deadline to do this, but doing it means one place to look.

## Form submissions

A form can also sit on a **page**, to collect enquiries rather than
describe a listing: a contact form, an application, a request form.
Tick **Available as a block** in the form's settings, then place it on a page
in the page builder.

**Forms → Submissions** shows what has come in. Its form filter lists only block
forms, plus any other form that still has submissions, marked *(not used as a
block)*. The **Submissions** menu entry appears once a form is a block or a
submission exists.

![The Submissions screen, listing responses to a form with their status and the date received.](../images/forms/forms-submissions.png)

Each submission shows who sent it (if they were logged in), their IP, when
it arrived, and a status of **New**, **Read** or **Spam**.

Submissions are stored in the database, not e-mailed away and forgotten, so
nothing is lost if mail delivery fails.

Deleting a form deletes the submissions made through it. Export anything
you need to keep first.

## Changing a field after listings use it

Existing values are kept, but the consequences differ by change:

- **Renaming a field** is safe: the stored values are untouched.
- **Removing an option** from a dropdown leaves listings holding a value
  that is no longer offered. They keep it and display it; nobody can
  select it again.
- **Changing a field's type** may make existing values unreadable by the
  new type. Add a new field instead and retire the old one.
- **Deleting a field** deletes its values from every listing. There is no
  undo.

## Making fields searchable

A field is only useful as a filter if search knows about it. In the
field's **Advanced options**, tick **"Tick to allow searches by this
field"** for the fields you want visitors to narrow by (price ranges,
year, bedrooms) and leave descriptive fields unmarked. Every searchable
field adds a query cost and another control in the sidebar, so choose the
two or three that actually change what people find.
