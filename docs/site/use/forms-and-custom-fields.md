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

## The Forms screen

:::note[Changed in 7.2]
The Forms screen is redesigned: one list of forms, one editor for every field, an All fields tab and a Preview tab.
:::

**Forms → Manage forms** lists every form on your site. Built-in forms come first,
such as [Listing basics](#listing-basics) and any other form the site ships with,
each marked **Built in**. Your own forms follow.

![The Forms admin screen: a list of forms with their fields, and the editor for the selected field beside it.](../images/forms/forms-builder.png)

Each field is one row: its name, its type, and a mark that reads **Required**,
**Optional** or **Off**. Built-in and custom fields look and work the same way.

- Click a row to open its editor beside the list. On a phone the editor covers the
  screen, and **Back** returns to the list. **Esc** closes it.
- The editor has the same look for every field. A custom field has **Basics**,
  **Words posters see**, **When to show it**, **Layout and code** and **More**; a
  built-in field has **Basics**, **Words posters see** and **Layout and code**.
  Save, or Cancel to leave without changes. If you click another row with unsaved changes, you are asked first.
- On wide screens a menu on the left jumps between forms and the list shows one form at a time.
  Use the search box at the top to find a field or form by name. Choosing another form closes
  the editor of the old one and shows the new form's summary; unsaved changes are asked about first.
- Nothing selected? The side panel summarises the form: its field count and the
  categories it is **shown on**.
- Every panel has **Edit** and **Preview** tabs. **Preview** shows the form as the
  post-a-listing page asks for it, with the open field outlined. Your theme sets the
  final look. A field with a show or required rule is always shown, with its rule
  written under it. Switching back to **Edit** keeps what you had typed.

### Making a form

1. Press **New form**. Give it a name, which is the section heading on the listing
   form, and tick the categories it is shown on. Press **Create form**.
2. Press the form's **Add field**, then type in the search box.
   - To make a field, type its name and press the type you want: Text, Number,
     Dropdown and the rest. The new field opens in the editor.
   - To reuse a field, pick it from **Or reuse a field you already have**. Fields
     already in this form are not listed.
   - Press **Esc** to close the box. From the keyboard, press Down to move from the
     search box into the types and the list, use the arrow keys, then Enter.
3. Drag the grip to reorder: this is the order visitors see. From the keyboard,
   focus the grip and use the arrow keys, Home and End.
4. Open the form's settings (the **…** button, or **Change** next to **Shown on**)
   to change its categories. Delete the form there too.

The category list in New form and in the form's settings is the same. Use **Find a
category** to narrow it, fold a parent to hide its children, and tick a parent to tick
all of them.

### All fields

The **All fields** tab beside Forms is one table of every custom field: its type, the forms
that use it, and whether it is a search filter. Use the search box, or **Show** to
list only fields in no form or only search filters. Press a field's name to open its
editor; saving updates the row. A field in no form is marked, so you can reuse or
delete it.

Press **Add field** at the top right to make a field here: type its name and press the type
you want. It opens in the editor and stays **In no form** until you add it to a form.

## Listing basics

:::note[New in 7.2]
Set the label, help text, placeholder, Required or Off, order and width of each built-in post-form field, per language.
:::

The built-in form **Listing basics** in **Forms → Manage forms** covers the
fields every listing has: Title, Description, Price, Photos, Location, City area,
Address, and the contact Name, E-mail and Phone. They apply to every category and cannot
be removed.

Open a field to change its words, under **Words posters see**:

- **Label** replaces the field's name on the form.
- **Help text** is one short line under the field, such as "Say what it is and
  its condition."
- **Placeholder** is an example shown inside the empty box. Photos has no
  placeholder.

Each word is saved per language. Leave a box empty to use the default. A
language with no words of its own uses the site language's words.

The words show on the post form and on the admin's Add and Edit listing screen.
That screen always shows City area and Address, with their standard names, even when they are Off,
and saves what the admin types there.
Help text and placeholders reach every theme. Labels need a theme that reads
them: Storefront does; another theme keeps its own field names. On Location, the
help text is an extra line under the built-in hint, and the placeholder shows
only when the location is one search box.

### Order of the fields

Listing basics shows three groups: General information, Listing location and Your contact information. Drag a
field by its grip, or focus the grip and use the arrow keys, to move it inside its group. Fields do not move
between groups. The post form shows the same groups, each under its heading, in the same order. A group with
nothing to ask is left out.

From version 7.2.1 you can also:

- Drag a heading to move the whole group, for example Listing location above General information.
- Drag **Your own fields** to any place. This row marks where your custom fields and plugin fields show. They
  come right after Description until you move it.

### Width and CSS class

Every field's editor, built-in or custom, has a **Width** (Auto, Full or Half) and a **CSS class** box.
Auto means the default: built-in fields have their own (Price, Name, E-mail and Phone are Half), and a custom
field takes its width from its type (Text, Number, Dropdown and similar are Half; Text area, URL and Date range are Full).
Pick Full or Half to override it; pick Auto to go back.

The CSS class box takes class names separated by spaces. Letters, digits, `-` and `_` are allowed, and a name
must start with a letter. Anything else is dropped when you save, repeated names are removed, and the list is
cut to 100 characters. Your theme decides what the width means:
Storefront puts Half fields side by side on wide screens and stacks everything on phones. Themes that do not
read the width keep one field per row. Width and class apply to the post form, not to the admin's Add and Edit listing screen.

### Required, Optional or Off

Each built-in field's editor has **Show this field** under **Basics**. It offers only the choices that make
sense for that field:

| Field | Choices |
|---|---|
| Title, Description, E-mail | Always Required. |
| Price, Photos, Name, Phone | Required, Optional (the default) or Off. |
| Location | Required or Optional (the default). Required also asks how much: country, country and region, or country, region and city. **Location field** picks how the form asks for the place: one box that suggests places (default), separate country, region and city boxes, or dropdown lists (the admin form always uses one box; the theme must print the place field). **Only accept places from the list** refuses a place typed by hand: posters must pick their town or city from the suggestions, in the web form, admin, API and imports. A typed name is still taken where the site has no places to pick. Off by default; turn it on once your theme prints the place field. |
| City area, Address | Optional (the default) or Off. |

The row shows the choice on each field. Required refuses a listing without the
field from the web form, the admin, the API and imports. Two exceptions:

- A Required contact name applies to every listing with no owner: a guest's, one
  an admin adds, or an imported one. A listing with an owner takes the account name.
- A category set to take no price never needs one.

On Location, a city typed by hand counts as given, unless **Only accept places
from the list** is on for the Location field.

**Off** means the post form does not ask for it, and a value sent anyway, by an old
theme, the API or an import, is ignored. A new listing then has no phone, and its
contact name is saved as "Anonymous" unless it has an owner. Listings already
posted keep what they hold, also after an edit. The admin's Edit listing screen
shows a stored name or phone read-only. Price and Photos Off also hide those on the site, as the old Listings →
Settings choice did. Your own settings carry over when you update.

A theme with no phone box cannot collect a Required phone, so posting is
blocked until the theme prints one.

The photo minimum stays in **Listings → Settings**; it applies while Photos is
Required.

### In shop mode

A shop has no post form. Words, Required, Optional or Off, and **Only accept places from the list**
apply to the Add and Edit product screen, the API and imports. A product with no location takes the
store address. The order of the fields changes nothing, and Width, CSS class and **Location field** are not shown.

## Field types

| Type | Use for |
|---|---|
| **Text** | Short free text. Configurable placeholder, help text, default, max length, and a regex pattern (a text-matching rule). |
| **Text area** | Long text. Configurable rows. |
| **Number** | Numeric values, with min, max and step. |
| **Dropdown** | One choice from a list. |
| **Radio buttons** | One choice, all options visible. |
| **Checkbox** | A single yes/no, with an optional link to one of your pages. |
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

Editing a field opens its editor beside the list:

![A field's editor: Basics with the name, type and Required or Optional, Words posters see, and folds for When to show it and Layout and code.](../images/forms/forms-field-editor.png)

- **Basics** holds the **Name** (a box per active language; the site default
  language is required, see [languages](/docs/use/languages/)), the **Type**,
  any options, **Show this field** (Required or Optional) and **Offer as a
  search filter** (see [making fields searchable](#making-fields-searchable)).
- **Words posters see** holds **Help text**, **Placeholder** and **Default value**,
  which turn a bare input into one a seller can answer without guessing. A checkbox also has
  **Link to a page**: for terms, pick your terms page, set the field to Required and tick **Hide from visitors**.
- **When to show it** holds the [conditional logic](#conditional-logic).
- **Layout and code** holds the width, CSS class, identifier and, for text, a pattern.
- **More** holds **Hide from visitors** (for a private answer such as a terms
  checkbox: the poster and admins still see it, the listing page and the public
  API do not; a hidden field cannot also be searchable) and, for a URL field,
  **Tick to open links in new tab**. A URL field takes only `http` and `https` addresses.
- At the bottom, **Remove from** and the form's name keeps the field for other forms, and
  **Delete this field everywhere** removes it and its saved values.

## Reused fields change everywhere

The editor says so when you open one: it shows how many forms use the field.
A reused field's row says **Also in** and the other form.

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
work. The admin shows a notice with a **Move into forms** button; one click
gathers them into forms so you can manage them here.

They are live on those listings, just invisible to the forms interface until
moved. Moving one brings it under management without disturbing the
data already captured against it.

There is no deadline to do this, but doing it means one place to look.

## Form submissions

A form can also sit on a **page**, to collect enquiries rather than
describe a listing: a contact form, an application, a request form.
Tick **Available as a block** in the form's settings, then place it on a page
in the page builder.

**Forms → Submissions** shows what has come in. Its form filter lists only block
forms, plus any other form that still has submissions, marked *(not used as a
block)*. The entry shows in the Forms menu once a form is a block or a submission
exists.

![The Submissions screen, listing responses to a form with their status and the date received.](../images/forms/forms-submissions.png)

Each submission shows who sent it (if they were logged in), their IP, when
it arrived, and a status of **New**, **Read**, **Spam** or **Archived**.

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
field's **Basics**, tick **Offer as a search filter** for the fields you want visitors to narrow by (price ranges,
year, bedrooms) and leave descriptive fields unmarked. Every searchable
field adds a query cost and another control in the sidebar, so choose the
two or three that actually change what people find.
