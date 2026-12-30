# Changelog

Older releases are archived in [ChangelogHistory.txt](ChangelogHistory.txt).

## Shopclass 7.2.0.rc4

This release has a security fix. Please update soon. We give the details later.

### Security
- A security fix. Please update soon.

### Fixed
- After an upgrade straight from Osclass 3.9, new listings are saved again.
- When an update cannot write a file, it shows the reason the server gave, and says when Imunify360 may be the cause.
- Caches no longer keep the admin sign-in page. Before, a cache that keeps HTML could show an old one, and signing in failed.

## Shopclass 7.2.0.rc3

A search sorted by relevance works again on MySQL, and an update no longer stops at a read-only file that it would not change.

### Fixed
- On MySQL, a search sorted by relevance no longer comes back empty when the server's row estimate for the listings is 0.
- An update no longer stops at a read-only file that it would not change.

## Shopclass 7.2.0.rc2

Refunds and orders stay safe when two requests clash on a new MariaDB, and a shop installed from the command line can take orders.

### Fixed
- A shop installed from the command line can take orders: `--country=US` (`OSC_COUNTRY` in Docker) adds the places of a country, and the admin shows a notice when a shop has none.
- The installer picks the main time zone of a country with several, such as New York for the United States.
- On MariaDB 11.6 and newer, refunds, free orders, guest accounts, user blocks and the delete of unpaid listings no longer fail when another request changes the same rows.
- Two admins who release the same held message at once no longer count it twice for the seller.

## Shopclass 7.2.0.rc1

The first release candidate of 7.2. Try it on a copy of your site. Update from 7.1.0 or newer, then update your theme.

### Changed
- Plugins and themes show Alpha, Beta or RC next to a pre-release version.
- The account menu has proper spacing in themes made before 7.2.

## Shopclass 7.2.0.beta7

Plugin settings show saved keys again, and payment plugins can add rows to the admin order page. Update Stripe to 0.3.0-beta.1 with it to see VAT details there.

### Fixed
- A saved key in plugin settings, such as Stripe's secret key, now shows as `••••••••` instead of an empty box (#640).

### For developers
- Payment plugins can add their own rows to the admin order page with the `admin_billing_order_details` filter.

## Shopclass 7.2.0.beta6

The admin shows the new site title, and the product form shows weight and shipping class only with a shipping plugin. Update Shipping to 0.3.5 with it.

### Fixed
- The admin sidebar and a new product's seller name show the new site title when the admin's language is not offered to visitors (#638).
- Products: the Shipping section shows only when a shipping plugin asks for it (#639). Update the Shipping plugin to 0.3.5 to keep setting weight and shipping class; saved values are kept.

### For developers
- A shipping plugin returns true from the `admin_item_shipping_fields` filter to show the product form's weight and shipping class. Other plugins return the value they get.

## Shopclass 7.2.0.beta5

### Changed
- Updates: a site updates to 7.2 from 7.1.0 or newer. An older site is offered the newest 7.1 first.

### Fixed
- Settings, General: the Automatic cron process row shows its own name again, not the checkbox text twice.
- Change username: a name with spaces or symbols is refused, not saved changed, so the user can still sign in with it.

### For developers
- `tools/package-lint.php` no longer reports every "Tested up to" value as invalid.

## Shopclass 7.2.0.beta4

### New
- Users → Settings: set the minimum password length (5 to 64, 5 by default).

### Changed
- Languages: a language with an update shows an "Update ready" badge in its row, in place of the note at the top of the page.

### Fixed
- Categories keep the same link in every language that does not translate their name; adding a language no longer gives them `_1`, `_2` endings.

## Shopclass 7.2.0.beta3

Fixes found while testing the course and job plugins on 7.2.

### Fixed
- Orders: a paid order with nothing to ship, such as a course, no longer shows under To ship.
- Guest checkout no longer shows "No account needed" when the cart needs an account.
- The dashboard no longer shows a script error when the Google Charts script is blocked.

### For developers
- `oc-cli.php theme:activate` refuses a theme made for the other site mode, as the admin does.

## Shopclass 7.2.0.beta2

The search form shows custom fields in the listing form's order, and themes get two helpers that keep the visitor's language in links and forms.

### Fixed
- Search form: custom fields from forms at the same position no longer mix, so they show in the same order as on the listing form (#632).

### For developers
- `osc_home_url()` returns the front page link and `osc_language_field()` returns the hidden language field to echo in a theme's own forms. Both are plain in 7.2 and carry the language from 7.3.

## Shopclass 7.2.0.beta1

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
- Update your theme after core: older themes keep working, but only releases made for 7.2 style the new account menu fully.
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
- Custom fields from forms that share a position no longer mix in the search sidebar; each form's fields stay together, in the listing form's order (#632).
- A listing held for approval no longer shows two "waiting for the admin" messages after the save, in any language.
- Unblocking a seller no longer puts back online the listings you had switched off yourself.
- Listings posted in the same second no longer show twice or go missing between search pages sorted by date.
- "Only accept places from the list" no longer refuses a typed place when the site has no places to pick.
- A place name with HTML in it shows as text on the admin listings page.
- On LiteSpeed, clearing the page cache after a change no longer delays the page.
- Stripe and Razorpay with an empty currency list are offered in a shop whose currency is not USD.
- Plugins → Disable says when a plugin was off already instead of counting it.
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
- New helper `osc_category_picture_url()`; the `review.summary` job sends the hourly admin summary.
- Translators: about 340 new strings in core.pot and 140 in messages.pot.
