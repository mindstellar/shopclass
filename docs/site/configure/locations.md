---
title: Install location data
description: "Add countries, regions and cities to ShopClass so visitors can find listings near them: from the admin panel or the command line."
sidebar:
  order: 3
---

"For sale near me" only works if your site knows the places near your visitors.
ShopClass ships with no places at all. A site that serves one country does not
need 1.6 million place names, so you install only the countries you serve.

## From the admin panel

**Admin → Listings → Locations** has two tabs.

### Data: install and update countries

![The Data tab of Locations: a catalog of countries, each with its city count and an Install link.](../images/configure/locations.webp)

**Data** lists all 255 countries in the published catalog. Filter them by **All**,
**Installed**, **Updates** or **Not installed**. Install a country, and its
regions and cities come with it.

An import never deletes a place that has listings.

Large countries are fine. Germany's 91,385 places import in well under a minute.
The import works in small batches, so no single request runs long enough to time
out.

The tab also shows the date of the catalog, and a **Check for updates** button.

#### Place names per language

:::note[Changed in 7.2]
Press Fill names under Locations → Data, or run `location:names`. Installing a country fills the names, and names you typed are kept.
:::

The **Place names per language** section appears when the catalog offers names
for at least one enabled site language.
Press **Fill names** beside a language, and ShopClass fills the names of your
installed places in it: visitors who read Greek see *Αθήνα* instead of *Athens*.
Installing or updating a country fills its names in all supported site languages.
If you install without JavaScript, the site queues this step as a background job.

- Your spelling stays in use while it differs from the catalog, including case and accents. Matching the catalog spelling resumes automatic updates. The report flags changes to catalog spellings behind your edits.
- A name that came from the catalog is corrected, or removed, when a later release does so.
- A name is skipped when another place in the same region already shows it. That
  place keeps its stored name, for example *Aach (Konstanz)*.
- Slugs do not change.
- If you clear a name that came from the catalog, the next fill adds it again. To
  keep the stored name, type it in the field.

There are no files for English: the stored names are the English ones.

#### Listing counts

The number of listings shown for each place can go wrong after an import or a
bulk change. **Recalculate** counts them again. It shows its progress, for
example *27% counted: 24,198 of 88,301 locations*. The site stays online while it
runs.

Shopclass also recounts every place once a week, as background jobs.

### Browse: edit what you have

**Browse** shows your installed places: countries, then regions, then cities. The
breadcrumb at the top takes you back up a level.

Each row shows the name, the slug (the name as it appears in web addresses), how
many places sit under it, how many listings it has, and whether it is shown or
hidden.

| Tool | What it does |
|---|---|
| **Search** | Type a name. Choose **This level**, or **Everywhere** to search all places. |
| **A–Z strip** | Jump to a letter. It appears when a level has many entries. |
| **Paging** | 50 rows a page, for example *Showing 1–50 of 17,505 cities*. |
| **Edit** | Opens a panel beside the list. Rename, change the slug, set names in other languages, hide or show. |
| **Add** | **Add country**, **Add region** or **Add city**, depending on the level. |
| **Bulk actions** | Tick rows, then apply one action to all of them. |

#### Names per language

Add or edit a country, region or city to see a **Names per language** section. It has one field per
enabled site language, with the site's default language first. Visitors reading
the site in a language see that language's name. A blank field uses the stored
name. The section is hidden when English is the site's only language.

Deleting a language and adding it again wipes the place names saved in it.

The slug does not change: a place has one slug, whatever the language. The
lists in the admin panel keep showing the stored name. To add a language, see
[Languages](/docs/use/languages/).

### Deleting a location

Before you delete, ShopClass shows what goes with it: the places under it, how
many listings it deletes, and how many users keep their account but lose their
location.

If any listing will be deleted, you must type something before the button
works. For one place, type its name. For several, type the number of listings.
If no listing is affected, you only confirm.

You cannot undo a delete.

:::caution[Editing locations affects your statistics]
The listing counts do not change until you recalculate them on the **Data** tab.
:::

## How visitors pick a place

The place field suggests cities as you type, with the region beside each
("Pune, Maharashtra"). Picking one fills in the city, region and country. So a
city needs a region, and a region needs a country, or it can never be
suggested. Hidden places are not suggested.

Choose how the post and edit forms ask in **Forms → Manage forms → Listing basics → Location → Location field**:

- **One box that suggests places** (the default).
- **Separate country, region and city boxes**: a country list, then region and city boxes that suggest places.
- **Dropdown lists**: country, region and city lists, each filled from the one before.

The admin listing form always has the one box. The public posting form has the field
only when the theme prints `osc_place_field()`; other themes keep their own
location boxes.

With **Forms → Manage forms → Listing basics → Location → Only accept places from the list** on, a place
typed by hand is refused. Turn it on only once your theme prints the place
field: an older theme's typed city has no id, so every post from it is refused.
Where the site has no places loaded for a level, such as no cities, a typed name is taken.
With it off, the field still suggests places, but typed text is kept as it was
typed.

## From the command line

```bash
php oc-cli.php location:status                    # what is installed, and whether it is current
php oc-cli.php location:update --country=IN       # install or update one country
php oc-cli.php location:update --all              # update every country already installed
php oc-cli.php location:update --country=IN --dry-run
php oc-cli.php location:names --locale=el_GR      # fill place names in one language
```

:::note[`--all` does not mean "all countries"]
It updates **every country already installed on this site**. It never adds a
country. To add one, always name it with `--country=`.
:::

`--dry-run` works out every change and then undoes it. Use it to see how big an
update is before you run it for real.

## Keeping it current

Place names change. Towns merge, cities get new names, spellings get fixed.

ShopClass checks whether your data is current with one small request. It does not
download anything to find out. `location:status` shows the answer, and the admin
screen shows an update prompt.

Nothing downloads until you ask. If the catalog is rebuilt but nothing in it
changed, you get no prompt.

## Where the data comes from

The data is [**mindstellar/location-data**](https://github.com/mindstellar/location-data):
countries, regions and more than 1.6 million towns and cities, built from
Wikidata. It is published under **CC0**, so you owe no credit and no conditions
for the data your site imports.

The catalog lives at `https://geo.mindstellar.com/releases/latest.json`.
ShopClass always reads the latest release. So a fixed place name reaches your site
without waiting for a new ShopClass version.

Prefer an API to a local copy? The same data is served free at [placedb](https://placedb.org):
plain JSON, no key, no account, for example `https://api.placedb.org/v1/countries.json`.

### Using another source

To use a local mirror, a test copy or one fixed release, set this environment
variable:

```bash
OSC_LOCATIONS_JSON_URL=https://mirror.example.com/locations/latest.json
```

Or set it from a plugin:

```php
osc_add_filter('locations_json_url', function () {
    return 'https://mirror.example.com/locations/latest.json';
});
```

For safety, the address can only point to a catalog on the same site. Whoever
serves it cannot send your install to another site.

## Importing your own data

You may have places of your own: a country the catalog covers badly, or your own
service areas. Import them as SQL through **Admin → Tools → Backup and restore**,
under **Restore from a file**, or with any MySQL program.

Two rules:

- Replace `/*TABLE_PREFIX*/` with your table prefix (`oc_` by default). The admin
  import does this for you.
- Do not import a country or region twice. A second import adds duplicates. It
  does not update the rows you have. Delete the old rows first.
