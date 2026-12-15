# Changelog

Older releases are archived in [ChangelogHistory.txt](ChangelogHistory.txt).

## Shopclass 7.2.0

**Shopclass 7.2 puts everything that waits for you in one place.** Needs your review gathers listings, comments, messages, reports, returns and role requests; shops gain guest checkout and returns; plugins can add user roles such as teacher; and the listing form is set up under Forms.

### New
- **Needs your review**: everything waiting for you is counted in the bell, the sidebar badges, the top bar and the dashboard, and Listings has a Waiting for approval filter.
- **Admin e-mail** (Settings → General): mail each time, one summary an hour, or not at all, now also for reported listings, keyword hits, held messages and reported conversations.
- **User roles**: a plugin adds a role such as teacher; you give it on the user's page, and Users filters by role.
- **Role requests**: users ask for a role at sign-up or in My account, and you approve or refuse it from Needs your review or Users → Requests; the user gets an e-mail.
- **One account menu**: My account has the same grouped menu on every theme (Menu, Selling, Settings), with icons, a Menu button on phones, and entries that show only when they apply.
- **Guest checkout**: shoppers buy with an e-mail address, pay, cancel or open the invoice from a private order link, and can make an account later. Turn it on under Billing → Settings → Shop; new shops have it on.
- **Returns**: shoppers and guests ask to return delivered items within the days you set, and you accept, refuse or refund them from the order. Orders has a Returns tab.
- **Currencies in one place**: Listings → Currencies sets the site and fees currency, shows which payment methods take each currency, and has an Offered to sellers switch.
- **Listing basics** (Forms → Manage forms): set each built-in post-form field's label, help text, placeholder, Required/Optional/Off, order, width and CSS class, per language.
- **Forms screen redesigned**: one list of forms, one editor for every field, Add field with search, an All fields tab and a Preview tab.
- **Place names in other languages**: press Fill names under Locations → Data or run `location:names`; installing a country fills them, and names you typed are kept.
- **Listing approved e-mail**: the owner is told when you approve a listing that waited for moderation (Listings → Settings).
- **Category pictures**, chosen with the media picker in the category panel.
- **Trusted proxies**: list Cloudflare, a load balancer or nginx in `OSC_TRUSTED_PROXIES` to get the real visitor IP.

### Breaking
- Shopclass 7.2 needs PHP 8.2 or newer, as 7.1 did.
- The new account menu needs theme releases made for 7.2: update Aisle, Campus and Storefront together with core.
- While Photos is Off in Listing basics, no save adds photos, also from imports, plugins and the REST API.
- While Price is Off, no price is saved from imports, plugins or the REST API, except an admin's price for a product.
- In a shop, `osc_billing_currency()` returns the site currency, so payment plugins charge in it.
- In a shop, only admins and role holders, for products they posted as that role, can edit or delete a product; its old seller no longer can (REST API `403 feature_disabled`).
- Themes that style `.oe-account-nav > ul` must update: the account menu is now a `<details>` with one `<ul>` per group.

### Security
- The visitor IP is read from forwarded headers only when the request comes from a proxy listed in `OSC_TRUSTED_PROXIES`; behind Cloudflare only `CF-Connecting-IP` is read.

### Changed
- The Price, Photos, Location and "Name is required" choices moved from Listings → Settings to Listing basics, and the new listing, comment and user admin e-mail switches to Settings → General → Admin e-mail; your settings carry over.
- Moderators get admin e-mail only about pages they can open, and the new-user e-mail goes to administrators only.
- The top bar's Spam count now counts reported and keyword-hidden listings.
- The post form in Storefront, Folio and Glance follows Listing basics: its groups, headings and order.
- A shop has one currency: payments follow the site currency. After the update every currency is offered to sellers, and an empty fees currency is saved as USD.
- Webhooks are sent right after the page or API answer, and a paused endpoint keeps its events for 24 hours (up to 1,000).
- Settings → API has a "Sign-ups, per address" limit; it was fixed at 5 an hour.
- Appearance: Customise comes right after Manage themes and names the active theme, and sections and blocks can be dragged with a mouse or by touch.
- The Listings screen has a "Log in as user" link for each listing with an owner.
- Core's account pages follow dark mode.

### Performance
- The admin bell, badges, top bar and dashboard read cached review counts instead of counting on every page.
- Place name and city lookups use their indexes on any database collation.

### Fixed
- A listing held for approval no longer shows two "waiting for the admin" messages after the save, in any language.
- Unblocking a seller keeps listings and products awaiting approval hidden.
- Listings posted in the same second no longer show twice or go missing between search pages sorted by date.
- "Only accept places from the list" no longer refuses a typed place when the site has no places to pick.
- A place name with HTML in it shows as text on the admin listings page.
- On LiteSpeed, clearing the page cache after a change no longer delays the page.
- Stripe and Razorpay with an empty currency list are offered in a shop whose currency is not USD.
- Plugins → Disable says when a plugin was off already instead of counting it.
- Command-line runs no longer log "parent menu does not exist" for theme or plugin admin pages.
- An empty flash message no longer prints "Array", and an empty end of a custom-field range adds no URL segment.
- Every fix from 7.1.1 to 7.1.11 is included.

### For developers
- Typed events `ListingEnabling` (veto a listing going live), `ReturnRequested`, `ReturnDecided`, `RoleRequested`, `RoleRequestDecided`, `UserRoleChanged` and `AccountLayoutResolving`. See [Hooks](https://mindstellar.com/docs/developers/hooks/#typed-events).
- Plugins add Needs your review kinds on `admin_review_kinds` and call `osc_review_changed()`. See [Needs your review](https://mindstellar.com/docs/developers/review-kinds/).
- Register roles with `osc_register_user_role()`, check them with `osc_user_has_role()`, and post as a role with `Actor::postingAs()`. See [User roles](https://mindstellar.com/docs/developers/user-roles/).
- Themes print the account menu with `osc_account_nav()`, may add one `account-layout.php`, and place guest checkout with `osc_billing_guest_checkout_fields()` and returns with `osc_billing_return_form()`. See [Account pages](https://mindstellar.com/docs/developers/account-pages/).
- Payment gateways serve guests by implementing `GuestGateway`. See [Payment gateways](https://mindstellar.com/docs/developers/payment-gateways/).
- Themes print the post form with `osc_item_form_fields()`. See [Theme head](https://mindstellar.com/docs/developers/theme-head/).
- `ListingInput::withPrivatePhotos()` counts photos a plugin keeps outside the listing. See [Importing listings](https://mindstellar.com/docs/developers/importing-listings/).
- REST API: guest orders, returns, `GET /forms/listing`, offered currencies and category covers. See the [API changelog](https://mindstellar.com/docs/developers/api/changelog/).
- New helper `osc_category_picture_url()`; the theme catalogue carries `parent_theme`; the `review.summary` job sends the hourly admin summary.
- Translators: about 380 new strings in core.pot and 150 in messages.pot.

## Shopclass 7.1.7

Free products can be bought, and an order that costs 0 needs no payment method.

### Fixed
- A product with the price 0 can be put in the cart and bought, including products saved before this release.
- An order with a total of 0, such as free products or a 100% coupon, asks for no payment method and is paid as soon as it is placed.
- One account can place at most 20 free orders in 24 hours (API error `too_many_free`).

### For developers
- `GET /cart/quote` has `needs_payment`, and `POST /account/orders` takes no `gateway` when it is `false`; an order that cost 0 has the gateway id `none`, which a payment plugin cannot register.
- A listing saved with the price 0 keeps its currency; one with no price still has none.

## Shopclass 7.1.6

A setting for how guests send messages through the contact forms.

### New
- Settings → General → Contact Settings has a switch for guests confirming their e-mail before a message is sent; it stays on by default because it stops most spam (#621).

## Shopclass 7.1.5

A security update for a bundled library.

### Security
- Updated symfony/http-client, the library Shopclass uses for outgoing web requests, to a release with security fixes.

### Fixed
- The release zip and Docker image include TinyMCE's licence file again.

## Shopclass 7.1.4

Plugins and themes you write yourself may now use any licence, and US English shows prices as $25.

### New
- Plugins and themes you write yourself may use any licence, including commercial and closed-source ones (see LICENSE-EXCEPTION).

### Fixed
- English (US) shows prices as "$25" instead of "25 $" on new sites; an existing site can change it under Settings → Languages.

## Shopclass 7.1.3

A small fix release: guest messages through the contact forms are confirmed reliably.

### Fixed
- A guest who writes again before confirming now has the newer message sent, and a failed confirm e-mail shows an error instead of "Check your inbox" (#621).

## Shopclass 7.1.2

Language packs now say which Shopclass they fit, and demo sites lock shop settings.

### New
- Language packs can say which Shopclass and PHP they need; a pack that does not fit is shown with the reason and is not installed.

### Security
- A demo site (OSC_DEMO) no longer lets visitors change billing, shop and payment settings, plugin settings, currencies or e-mail templates.

### Fixed
- Test payments says a shop order is paid instead of "Credits added".

## Shopclass 7.1.1

A small fix release: updates keep maintenance mode on, and the contact form explains an unverified or disabled account.

### Fixed
- An update no longer turns maintenance mode off when the owner had it on (#620).
- The contact form tells you plainly when your e-mail has an unverified or disabled account, instead of saying it is not allowed (#621).

## Shopclass 7.1.0

**Shopclass 7.1 brings Shop mode: your site can now be a real online shop.** Add products with sizes and colours, take orders through a cart and checkout, and ship them with tracking, all on your own hosting. Classifieds sites get pay at the end of posting, messaging between buyers and sellers, map area search, place names in each language and faster filters. Shopclass now needs PHP 8.2 or newer.

### New
- **Shop mode**: Settings → General → Site is a sets classifieds or shop. In a shop only admins post, and visitors see buyer pages only. The installer asks for the site type and can add sample data.
- **Aisle**, a new shop theme, ships in the release zip, and the shop plugins (Shipping, Tax, Tax GST, Promotions, Shop emails, Digital Goods) are in the plugin catalogue.
- **Products with options**: Colour × Size and so on, each with its own SKU, price, stock, weight and shipping class, an old price shown crossed out, and a low-stock note.
- **Cart and checkout**: pay by card (Stripe, PayPal, Razorpay), bank transfer or cash on delivery. Stock is taken on order and given back on refund or cancel; unpaid card orders are cancelled after the stock hold time.
- **Orders**: Billing → Orders shows a To ship list, ships in parcels with tracking, and marks orders processing, delivered or cancelled, with a history of each change.
- **Invoices, credit notes and partial refunds**: every paid order gets a numbered invoice and every refund a credit note, with tax per line. Refund part of an order by amount or units; card refunds go through the provider.
- **Shop settings** (Settings → Billing → Shop): delivery charge, free delivery, cash on delivery, stock hold time, order number prefix and weight units.
- **Buyer account**: up to 10 saved addresses, a wishlist, back-in-stock and price-drop alerts, and order e-mails for every step (placed, paid, shipped, delivered, cancelled, refunded).
- **Star ratings** on comments (Settings → Comments).
- **Addresses and money for any country**: address forms follow the country, and each currency has its own number of decimals.
- **Instant messaging** between buyers and sellers: messages arrive live without a reload, with Seen marks, a typing indicator and browser notifications. Each user has an inbox in their account, and admins review messages under Listings → Messages. Turn it on under Users → Settings. Works on shared hosting; the Docker image delivers messages instantly through nchan.
- **Pay at the end of posting**: a listing over the free limit is saved and paid for on the last step, with a reminder before an unpaid listing is deleted.
- **Map area search**, and the free **Map search** plugin to use it.
- **Place names in each language** for countries, regions and cities.
- **Location field**: one box with city suggestions, separate boxes, or dropdowns; Only places from the list refuses a place typed by hand.
- **Faster option and custom-field filters**, and a search count limit that shows "1,000+".
- **Appearance → Menus** builds the main, footer and extra menus from categories, pages and links.
- **Appearance → Customise** edits a theme beside a live preview, saved as a draft until Publish.
- **Page builder** layout blocks (Image and text, Columns, Heading, Button) and an Edit blocks screen with a live preview.
- **Per-language text**: site title and description, theme settings, Customise fields and widget texts can differ per language.
- **Notices bell** in the admin top bar lists site problems and plugin warnings.
- **Plugins**: each plugin's pages are grouped under its name in the Plugins menu, a pending update has an "Update to version X" button, and a theme installs the plugins it needs from one screen.
- **Categories** screen rebuilt: a tree table with search, bulk actions, Add subcategory, Move to… and Undo.
- **Installer** redesigned, with Stripe and PayPal beside Razorpay.
- **Activity log** with plain names, a date filter and one row per action.
- **Right-to-left admin** for right-to-left languages, and a Default admin language setting.
- Cache keys can carry your own prefix (`OSC_CACHE_PREFIX`), for Redis hosts that limit each app to one prefix.

### Breaking
- Shopclass now needs PHP 8.2 or newer; the updater refuses a release the server's PHP cannot run.
- Sites update to 7.1 from 7.0.12; an older 7.0 site is offered 7.0.12 first.
- Releases ship only `shopclass_v*.zip`; `osclass_v*.zip` is no longer built.
- Namespaced core classes moved from `oc-includes/osclass/classes/` to `oc-includes/classes/`. Class names do not change; code that loads a class file by path must use the new path.
- Plugin admin links are shown only under Plugins → the plugin's name, also when the plugin adds them to Billing, Users or Tools.
- In shop mode there is no public user profile, and credit packages are hidden.
- Money uses the currency's decimals, not the language's: JPY prints with none and KWD with three.
- `billing_order_shipped` fires only when the last item ships; a paid order may now be `processing`, so test `Order::isPaid()` rather than `'paid'`.
- `posted_item` and the `listing.created` webhook fire when a held listing is published, not when it is saved.
- Core bundles symfony/http-client 7.4 (was 5.4); a plugin that implements its interfaces needs the 7.x signatures.
- Unused admin actions are removed, and 21 unused helpers, methods and classes are deprecated for removal in 8.0.

### Security
- Code acting as an admin with no admin signed in gets admin rights only in the admin area, cron, jobs and the CLI.
- A plugin download link from the catalogue is shown only when it is an https address.
- An IP ban rule can be an IPv6 address or a CIDR range.

### Changed
- The admin is easier to scan: Settings is grouped by area with a "Find a setting" box, every form ends in one Save bar under its fields, and list screens share one table with Bulk actions first.
- Admin messages say what happened and what to do next. Reworded messages lose their old translations until retranslated.
- With Automatic cron on, background jobs such as order e-mails run within a minute of a visit, not five.
- An update to a new X.Y release replaces `oc-admin` and `oc-includes` whole, so files the release dropped are removed.
- Listing photos are turned upright and saved once.
- Disabling a category disables every subcategory below it, and saving a category no longer changes its listings' end dates.

### Performance
- Option filter counts on 232,000 listings: 446 to 53 ms on MariaDB, 526 to 208 ms on MySQL.
- A theme's API calls on one page share their work, so a home page runs about half the queries.
- Deep admin order pages load in about 2 ms instead of 100 ms.

### Fixed
- A shop always takes payments, even when billing was stored off; Settings → Billing shows the switch on and locked.
- A shop install no longer stops at "install theme Aisle" on a slow link: the zip now ships Aisle, and package steps get more time.
- Adding a large country's places at install or under Settings → Locations no longer times out on shared hosting; it now runs in short batches (#605).
- A plugin or theme that needs a newer Shopclass or PHP can no longer be installed, enabled or activated.
- A language that shares its short name with another, such as English (Australia), can be installed again.
- Installing or updating a language keeps e-mail templates the admin edited.
- The Edit language screen has its Save changes button again.
- Custom date fields no longer save the day before when the visitor's time zone differs from the site's.
- Portrait phone photos no longer get white bars, and GIF and upper-case image formats save correctly.
- Static pages, custom fields and e-mail templates get a language tab for every site language.
- A title or description with "&", "<" or ">" is no longer refused as too long.
- Listings with no price sort last by price.
- New installs show currency symbols next to listing prices.
- Sign-up no longer says an activation mail was sent when mail is blocked.
- The memory limit at start-up is only raised, never cut.
- Two first upgrade grants for one listing no longer deadlock.
- Admin forms, list checkboxes, search and photo upload work with screen readers and the keyboard.

### For developers
- `tests/page-budget.php` fails when a public page includes more files, or sends more queries or cache commands, than `tests/page-budget.json` allows.
- Shop, messaging, pages, menus and SEO API endpoints; `GET /listings` filters by option, map area, stock and sale.
- `osc_api_get()` and `osc_api_call()` call the API from PHP with no key.
- Typed cart and order hooks for shipping, tax, promotion and payment plugins. See [Hooks](https://mindstellar.com/docs/developers/hooks/).
- `shopclass.json` and the `Modes:` and `Requires Plugins:` headers declare site modes and required plugins. See [Package spec](https://mindstellar.com/docs/developers/package-spec/).
- New helpers: `osc_site_mode()`, `osc_menu()`, `osc_place_field()`, `osc_settings_text_value()`, `osc_admin_filter_chips()`, `osc_search_bbox()`, `osc_address_formats()`, `osc_weight_display()` and more. See [Helpers](https://mindstellar.com/docs/developers/helpers/).
- `OSC_DEBUG` and `OSC_DEBUG_LOG` can be set as environment variables.
- `ImageProcessing` and `ImageResizer` are deprecated; use `mindstellar\image\Processor`. `Field::findByItem()` is deprecated; use `FieldQuery::forItem()`.
- The full list of hook, API and helper changes is in the developer docs.
