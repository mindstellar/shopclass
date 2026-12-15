# Changelog

Older releases are archived in [ChangelogHistory.txt](ChangelogHistory.txt).

## Shopclass 7.2.0

### New
- Plugins can prevent a listing from going live before approval with the `ListingEnabling` event.
- Themes can set one layout for account and billing pages, with responsive menus, role-based views and sidebar widgets.
- Sites behind Cloudflare, a load balancer or nginx can list their proxies in `OSC_TRUSTED_PROXIES` to get the real visitor IP.
- Categories can have a picture, chosen in the edit panel with the media picker; themes show it with `osc_category_picture_url()` and the REST API's `include=cover` returns it first.
- When moderation is on, the owner gets a "Your listing is approved" e-mail once an admin approves the listing; switch it off under Listings → Settings, edit it under Settings → E-mail templates.
- Forms → Manage forms has a Listing basics form: change the label, help text and placeholder of each built-in listing field, per language.
- Price, Photos, contact name and phone can be Required, Optional or Off in Listing basics; Location can be Required or Optional, City area and Address Optional or Off.
- Drag the fields in Listing basics, or use the arrow keys, to set the order of the post form.
- Each post-form field, built-in or custom, has a Width (Auto, Full or Half) and a CSS class box.
- Forms → Manage forms has an Add field box: type a name and pick a type, or reuse a field you already have.
- New form asks for the form's categories in the same dialog.
- Forms has an All fields tab: every custom field, its type and the forms that use it.
- The Forms side pane has a Preview tab that shows the form as posters see it.
- Settings → API has a "Sign-ups, per address" limit; it was fixed at 5 an hour.
- Listings → Currencies shows, for each currency, the payment methods that take it and the listings priced in it, and has an "Offered to sellers" switch.
- Warnings on Currencies and Billing → Settings when no online payment method takes your currency, or products are priced outside the site currency.
- Guest checkout: shoppers can order without an account. Switch it under Billing → Settings → Shop; new shops have it on.
- Order e-mails to a guest carry a private link to the order: pay again, cancel, open the invoice.
- A guest can make an account from the order page; the orders placed with that e-mail join it once the e-mail is confirmed.
- Billing → Orders shows guest orders as "Guest", finds them by the full e-mail, and can e-mail the order link again.
- Returns: shoppers ask to return items from their order within a set number of days. Set the days under Billing → Settings → Shop; 0 keeps it off.
- The admin accepts or refuses a return on the order and refunds it with a credit note; Orders has a Returns tab.
- Guests ask for a return from their order link.
- Settings → General has an Admin e-mail block: mail the admin each time, once an hour in one summary, or not at all, with a limit per kind each hour.
- The admin can be e-mailed about reported listings, keyword-hidden listings, held messages and reported conversations; on for new sites, off after an update.
- Place names in other languages: press "Fill names" beside a language under Locations → Data, or run `location:names`. Installing or updating a country fills them too, and names you typed are kept.
- Two new e-mail templates, "Admin review item" and "Admin review summary", in English until translated.
- User roles: a plugin can add a role such as teacher. You give it on the user's edit page, and the Users list can filter by role.
- Each role is set to "Only the admin gives it", "Users ask, admin approves" or "Open to everyone" under Users → Settings → Roles.
- Users ask for a role at sign-up or in My account → Your roles, with an optional note. You answer in Users → Requests or on the user's edit page, and the user gets an e-mail.
- Role requests show in Needs your review, with an admin e-mail switch, "A user asks for a role", under Settings → General → Admin e-mail.
- In a shop, users holding a role a plugin marks as allowed to post products can post products.
- Two new e-mail templates, "Role request approved" and "Role request refused", in English until translated.
- My account has one grouped menu on every theme: Menu, Selling and Settings, with an icon on each entry and a Menu row on phones.

### Breaking
- While Photos is Off, no save adds photos: not the admin, an import, a plugin or the REST API. Set Photos to Optional to keep adding them.
- While Price is Off, a price from an import, a plugin or the REST API is not saved, except an admin's price for a product. Set Price to Optional to keep saving it.
- In a shop, `osc_billing_currency()` returns the site currency, not the stored billing currency, so payment plugins that read it charge in the site currency.
- In a shop, only admins, and role holders for products they posted as that role, can edit or delete a product or its photos. A seller who owned a product no longer can, on the site or over the REST API (`403 feature_disabled`).

### Changed
- The top bar's Spam count now counts reported and keyword-hidden listings, as the bell does, not every listing marked as spam.
- Forms → Manage forms is redesigned: one list of forms, and one row and one editor for built-in and custom fields.
- The Price, Photos, Location and "Name is required" choices moved from Listings → Settings to Listing basics; your settings carry over.
- "Only places from the list" is now called "Only accept places from the list".
- A Required name applies to every listing without an owner, imports included.
- The new listing, new comment and new user admin e-mail switches moved to Settings → General → Admin e-mail; your settings carry over.
- Moderators get admin e-mail only about pages they can open; the new-user e-mail goes to administrators only.
- A value sent for a field that is Off is ignored, and an edit keeps the stored one.
- Storefront's post form asks for a phone number unless Phone is Off in Listing basics.
- The post form in Storefront, Folio and Glance follows Listing basics: its groups, headings and order, with custom fields right after Description.
- Storefront's post form puts half-width fields side by side on wide screens, such as Price, Name, E-mail and Phone.
- Webhooks are sent right after the page or API answer on PHP-FPM and LiteSpeed, not up to a minute later.
- A paused webhook endpoint keeps its events for 24 hours, up to 1,000, and sends them when you switch it on.
- The site currency and the fees currency are set on Listings → Currencies; Main settings and Pricing link there.
- A shop has one currency: the billing currency follows the site currency. Orders, packages and prices keep theirs.
- In a shop the product form shows the currency choice only for a product already priced in another currency, and a save in any currency but the site one or the product's own is refused.
- After the update every currency is offered to sellers, and an empty fees currency is saved as USD, the currency it was charged in.
- A free order needs an account, and a guest can hold one unpaid bank transfer order per e-mail.
- Core's account pages follow dark mode.
- Listings screen: each listing with an owner has a "Log in as user" link in its row actions.
- Appearance menu: Customise comes right after Manage themes and names the active theme; the theme settings page it edits has no separate entry when Customise covers every field.
- My account menu: Addresses shows once an address is saved, Credits only for a user with a listing or credits, and a shopper's Alerts only while they follow a product. The pages still open by their URL.
- My account menu: in a shop, every signed-in user gets Your orders.
- Messages, a conversation and API access have their own page titles.

### Fixed
- A listing save refused for a too-long description (or any other reason) keeps the title and description the poster typed (#630).
- A description written in the rich editor no longer shows an extra blank line between paragraphs on the listing page (#630).
- The admin login page no longer ticks "Remember me" by default (#629).
- A listing held for approval no longer shows two "waiting for the admin" messages when its page opens after the save, in any language.
- The Language updates link in the admin toolbar opens a note on the Languages screen with an Update button for each language, and a deleted language no longer stays in the count (#627).
- On a site with one language, listing title and description messages no longer add the language name, such as "(English (United Kingdom))" (#627).
- Unblocking a seller keeps moderated listings and products awaiting approval hidden.
- Account and role changes take effect immediately, including during a listing submission.
- Sign-up keeps the selected role’s note when JavaScript is off.
- The role request queue and place name imports handle large datasets more efficiently.
- The page, e-mail template, listing and category editors show text written in a language that is now off, with a button to copy it to the main language (#626).
- "Only accept places from the list" no longer refuses a typed place when the site has no places to pick.
- A place name with HTML in it is shown as text in the admin listings page.
- Listings posted in the same second no longer show twice or go missing between search pages sorted by date.
- On LiteSpeed, clearing the page cache after a change no longer delays the page.
- The change e-mail page no longer shows which addresses have an account.
- E-mail goes out when the SMTP port box is blank.
- On Customise, sections and blocks can be reordered by dragging, with a mouse or by touch.
- Page links on a public profile work with friendly URLs off.
- A member's edit held for admin moderation now e-mails the admin, and the member sees one message after saving it (#626).
- Plugins → Disable says when a plugin was off already instead of counting it.
- Stripe and Razorpay with an empty currency list were not offered in a shop whose currency was not USD.
- With a shared object cache, a change rolled back by the database (such as a custom field group) is no longer served from the cache.

### For developers
- Themes print the whole post form with `osc_item_form_fields()` and style its classes; custom fields and the `item_form` and `item_edit` hooks come right after Description. See [Theme head](https://mindstellar.com/docs/developers/theme-head/).
- `ListingInput::withPrivatePhotos($data, $count)` lets server code count photos it keeps outside the listing toward the photo minimum.
- Core now reads Listing basics and only writes the old preference keys, except `item_place_style` and `item_place_from_list`, which are read until Location is saved in Listing basics.
- Post-form field wrappers carry `oe-item-field--full` or `oe-item-field--half` plus the admin's CSS classes; `osc_register_field_type()` takes a default `width`.
- Custom-field help lines now have an id, and the field's `aria-describedby` points to it.
- REST API: `GET /forms/listing` returns the post form's built-in fields in order, with their words and mode; `GET /` links it as `listing_form`.
- REST API: `POST /photos` and `POST /listings/{id}/photos` answer `422` while Photos is Off.
- Translators: the Forms screens have about 125 new or changed strings.
- REST API: `PATCH admin/currencies/{code}` takes `offered`, and the admin currency answers carry it.
- Translators: "Default currency" is now "Site currency".
- A payment gateway is offered to guests when it implements `GuestGateway`; `osc_billing_can_view_order()` and `osc_billing_order_key()` serve its return page.
- REST API: `POST /guest/orders` places a guest order (limited per address and per e-mail, no captcha); `GET /guest/orders/{id}`, `POST /guest/orders/{id}/pay` and `/cancel` take the order key; `GET /` has `guest_checkout`; orders have `buyer`.
- Themes: `osc_add_theme_support('guest-checkout')` and `osc_billing_guest_account_offer()`.
- Themes: `osc_billing_guest_checkout_fields()` and `window.oscGuestCheckout` place the guest checkout, the `osc-order-actions` script does pay and cancel, and a guest's link always opens core's order page; `OrderUrlResolving` no longer changes it, `OrderReturnUrlResolving` still does. See [Account pages](https://mindstellar.com/docs/developers/account-pages/).
- A plugin calls `CartProblems::needAccount()` to make a guest cart need an account; `GET /cart/quote` has `needs_account`.
- REST API: orders have `return_policy` and `returns`.
- REST API: `POST account/orders/{id}/returns` and `/returns/{n}/withdraw`, and the same under `guest/orders/{id}` with the order key.
- Webhook events `order.return_requested` and `order.return_updated`.
- Typed events `ReturnRequested` and `ReturnDecided`. See [Hooks](https://mindstellar.com/docs/developers/hooks/#typed-events).
- Themes: `osc_billing_return_status()` and `osc_billing_return_form()` print core's return block for an order.
- Theme catalogue: `index.json` and package files carry `parent_theme` (null when none).
- `hook_email_admin_new_item`, `hook_email_admin_edited_item`, `hook_email_new_comment_admin` and `hook_email_admin_new_user` still fire for each item while their switch is on; core's own mail on them follows the Admin e-mail mode.
- New job `review.summary` sends the hourly admin summary.
- Register a role with `osc_register_user_role()` in the `register_user_roles` hook, check it with `osc_user_has_role()`, and set `posts_products`, `link`, `link_label` and `note_hint`. See [User roles](https://mindstellar.com/docs/developers/user-roles/).
- Typed events `RoleRequested`, `RoleRequestDecided` and `UserRoleChanged`. See [Hooks](https://mindstellar.com/docs/developers/hooks/#typed-events).
- `Actor::postingAs($role)` lets server code post a product as a role holder in a shop; the product is saved disabled until the plugin calls `ListingService::enable()`.
- A post made as a role keeps sanitised HTML in its description.
- Plugins add Needs your review kinds on the `admin_review_kinds` event and call `osc_review_changed()` when one changes. See [Needs your review](https://mindstellar.com/docs/developers/review-kinds/).
- Themes with their own sign-up or profile pages include the role parts and style the `oe-role*` classes. See [Account pages](https://mindstellar.com/docs/developers/account-pages/).
- Themes print the account menu with `osc_account_nav()` and style its `oe-account-nav*` classes. Its markup is now a `<details>` with one `<ul>` per group, so `.oe-account-nav > ul` rules need updating. See [Account pages](https://mindstellar.com/docs/developers/account-pages/#extending-the-account-nav).
- `user_menu_filter` entries take optional `group`, `group_label`, `order`, `icon`, `badge`, `contexts`, `roles` and `match` keys.
- The account menu drops an entry with the same class and url as an earlier one, sorts entries by group and `order`, and draws no link whose url is not http, https or relative. `osc_account_nav_items()` returns the same list.
- The `user_menu` hook prints in the last list before log out.
- `OSC_SHOPPER_HIDDEN_MENU` still hides its account menu entries from a shopper when they have no `audience` key.
- Translators: "Emails when a product you follow is back in stock or drops in price." is now "Emails about products you follow."
- Translators: the role screens and the two role e-mail templates are new strings.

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
