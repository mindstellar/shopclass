# Changelog

Older releases are archived in [ChangelogHistory.txt](ChangelogHistory.txt).

## Shopclass 7.3.0

Shopclass 7.3 is in development.

### New
- **Sharper photos**: pages load the photo size that fits the screen, and photos are never enlarged. New sites start with 480x360, 960x720 and 1600x1200.
- **Photo sizes from your theme**: Settings, Media shows the sizes the theme suggests, with a Use suggested sizes button; after a theme switch the bell tells you.
- **Structured data and share tags from core**: themes that ask for them get Open Graph, Twitter and JSON-LD, and you choose what a listing is, per category, with a site default. Each can be switched off in Listings, Settings.
- **Admin notices by level**: critical problems show in a band above every admin page and cannot be hidden; the dashboard lists what needs attention; plugin, theme and language updates show in the bell.
- **Login screens from the admin theme**: an admin theme can style sign in, forgot password, new password and two-step sign-in; Modern keeps today's screens.
- **Admin finder data**: admin themes can offer one search over pages, settings, actions and help; each admin sees only what they may open.
- **Admin themes draw settings forms**: a theme can restyle settings pages through parts under `form/`, falling back to Modern file by file.
- **Docs links in page help**: the help on admin pages links to the matching docs page, and the Dashboard and Notices have help text.
- **Dashboard widgets and chart series**: plugins add panels to the dashboard and daily numbers to its chart; each admin's layout and chart choice are saved, and moderators see only what they may open.
- **Paid orders are delivered by retried jobs**: what a plugin gives the buyer, such as course access, is tried again when it fails, and the order page shows each step with a Try again button. A refund takes it back the same way.
- **Job priorities**: order and sign-up emails no longer wait behind bulk jobs; plugins mark a job type `urgent` or `low` in `osc_job_register_handler()`.
- **Safer background jobs**: a job that crashes PHP gives up after 8 tries, and a mail server that is down no longer holds up other jobs. The cron warning comes after an hour when jobs wait.
- **Save and approve in one step**: an admin theme can add a button to the listing editor that saves a waiting listing and approves it (`after_save=approve`).
- **Choose an admin theme**: when another admin theme is installed, each admin can try it, and Settings, General sets it for the site.
- **Hidden secret keys**: Settings, Security no longer shows the Akismet, reCAPTCHA and Turnstile secret keys. An empty box keeps the saved key; Remove key clears it.
- **Email-only sign-in**: Users, Settings has a switch so that users sign in with their email and no username. Admins keep theirs.
- **Email template search**: Settings > Email templates finds a template by name or subject.
- **ARM servers**: the Docker image runs on 64-bit ARM as well as on Intel and AMD.
- **Signed Docker image**: check where an image comes from with `gh attestation verify`; it also carries the list of its packages.

### Breaking
- With core JSON-LD on, `osc_breadcrumb()` prints no microdata (`itemscope`, `itemprop`); its class names are unchanged.
- `oc-admin/gui/` and `oc-admin/style/` are removed; the login screens now live in `oc-admin/themes/<theme>/login/`, and the login view no longer has `login_admin_form`.
- The `oc_userLocale` cookie is gone: only the URL sets the language. Theme and plugin home links should use `osc_home_url()` instead of `osc_base_url()`, and their own forms to `index.php` should print `\mindstellar\language\RequestLocale::formField()`.
- Update checks and downloads no longer send your site's address or the admin's browser to the other server, only the ShopClass version. An update server that checked the site by its `Referer` needs a key in its address instead.

### Changed
- The admin, the installer and the built-in account pages say "Sign in" and "Sign out", not "Log in", "Login" or "Logout", and core says "email" instead of "e-mail".
- Settings labels are plainer: numbers have a label and a unit instead of a sentence around the box, and "Site is a" is now "Site type".
- **Remove sample data** moved from the Listings page to Tools, Cleanup.
- Block works on a listing that waits for approval: it moves to Blocked.
- Block works on a listing that waits for payment: it cannot be paid for or go live until you unblock it. A payment already on its way stays in the seller's wallet, and the order says why.
- A listing marked as spam takes no payment and no credits.
- A seller's list shows "Awaiting review" for a listing that waits for approval, not "Blocked". The admin list and editor show "Waiting for approval", with Approve.
- Sellers can no longer edit a blocked listing, change its photos or spend credits on it. They can still delete it.
- The listings table and the listing editor say why a listing is off: blocked, hidden after reports, or off with its owner's account or its category. One the keyword filter hid reads Spam until you unmark it. Only a blocked one shows Unblock, and the seller's list says when the category is off.
- Sellers can bump, feature, highlight or mark a listing urgent only while it is live. Plugin upgrades ask for the same with `'needs_live' => true`.
- Moderators no longer see System status or the Users total on the dashboard, because they cannot open those pages.
- Updates: a site updates to 7.3 from 7.1.0 or newer. An older site is offered the newest 7.1 first.
- New and updated sites default to Product unless you choose another listing type.
- Regenerate images always runs in the background, and changing photo sizes rebuilds photos on its own.
- Pages announce their other languages (hreflang) once, and each canonical is the page's address in the language shown; listings and pages list only languages they have text in.
- The sitemap has one entry per language, with alternates and `x-default`; an item file holds the per-file setting divided by the number of languages, so item file numbers change.
- `?lang=` (a language's URL prefix or its code) now sets the language on every public page, and a form post keeps the language of the page it was sent from.
- Admins stay signed in when the server restarts or gets a new version: until the browser closes, 8 hours after their last admin page, or a day after sign-in.
- The Docker image is about 35 MB smaller.

### Fixed
- A plugin that fails while it loads stays off and shows its error, and can always be turned off and uninstalled. Before, it could stop the whole site.
- An update no longer stops at a read-only file that it would not change.
- When an update cannot write a file, it shows the reason the server gave, and says when Imunify360 may be the cause.
- Caches no longer keep the admin sign-in page. Before, a cache that keeps HTML could show an old one, and signing in failed.
- System info says how to turn on OPcache on shared hosting.
- An admin's listing save with a wrong secret is refused, and no longer changes the text.
- Translators can translate the messages after a bulk action on listings, users, comments, alerts, ban rules and keywords.
- A blocked listing's messages say "Unblock", or "Approve" when it waits for approval.
- The user editor shows no wrong "Last seen" date or empty address.
- Plugins no longer get a typed secret when a refused settings form is drawn again.
- On a touch screen, a tap in the admin menu shows no scrollbar that can swallow it, and a quick second tap on the menu button no longer closes the menu.
- The admin top bar no longer pushes the account menu off the screen when several counts show; below 1800 pixels its tools show as icons.
- Listing counts stay right when one edit ends a listing and moves it, and when a guest edits a seller's listing with the edit link.
- On MariaDB 11.6 and newer, refunds, free orders, guest accounts, user blocks and the delete of unpaid listings no longer fail when another request changes the same rows.
- Two admins who release the same held message at once no longer count it twice for the seller.
- A price that is not a number, such as "ask me", is refused with a message instead of being saved as no price.
- The numbers on the listing tabs follow the search and the filters.
- Every result of the admin search opens at its field or section.
- A widget order that cannot be saved goes back to the last saved order.
- The image picker says when its list cannot be loaded, with a Try again button.
- Copy buttons in the admin say Copied only when the copy worked, and tell you when it did not.
- The photo uploader tells screen readers about progress, finished uploads and a new cover, and keeps the keyboard focus on the photos.
- Admin motion follows a change of the device's reduced motion setting at once.
- Deleting a user or a category now sends `listing.deleted` and fires `after_delete_item` for each of its listings.
- A premium listing renewed while the hourly clean-up runs keeps its premium.
- The username check on the sign-up form shows a name as taken while a sign-up from an app holds it.
- The email that confirms a new address has the user's name when the change comes from the API.
- With edits held for approval, a photo added to a live listing puts it on Waiting.
- A listing moved out of a switched-off category goes live again.
- A listing blocked while its category is off stays blocked when the category comes back.
- With edits held for approval, a photo added while the category is off no longer goes live unapproved when the category comes back.
- A Block no longer gets lost when another admin approves the listing at the same moment.
- A listing that waits for approval stays off when its owner or its category comes back, and a blocked one also when its owner does. One that is off only with them comes back with them, and does not go live before.
- A listing approved while its category or its owner is off, or before its owner confirmed it, stays approved. The approval email goes out when it is live.
- A listing cannot be paid for while its category or its owner is off, and is not deleted as unpaid meanwhile. The time to pay starts again when they are back.
- The listing totals stay right when categories and owners are switched off and on.
- On MariaDB 11.6 and later, a payment for a listing no longer fails to publish it when a background job or a page view touches the listing at the same moment.
- A bad or used admin password-reset link now shows its error on the login page.
- Storefront no longer duplicates Open Graph tags, Twitter cards or breadcrumb data.
- Expired listings keep their breadcrumbs and show product offers as out of stock.
- Listing metadata respects the photo setting and identifies company sellers as organizations.
- With friendly URLs off, an unknown address shows the 404 page instead of the homepage.
- After Unblock or Approve the admin says whether the listing is live now, or why it stays off.
- A form that core checks before it is sent now sends the name and value of the button you press, and its buttons work again when another script stops it.
- On MySQL, a search sorted by relevance no longer comes back empty when the server's row estimate for the listings is 0.

### Performance
- Listing cards fetch photos together and read uncached photos in one query.
- Listing pages read the custom field order in one join, not three lookups per field.
- Pages start faster by reusing settings and categories and skipping repeated hook checks.

### For developers
- `Item::deleteByPrimaryKey()` fires `after_delete_item` itself; a plugin that calls it should not fire the hook again. `hook_email_new_email` gets the user row as a third argument.
- Themes print photos with `osc_resource_image()` and `osc_resource_image_data()`, and suggest sizes with `osc_add_theme_support('image-sizes', ...)`. See [Listing photos](https://mindstellar.com/docs/developers/listing-photos/).
- REST API: each photo has a `sizes` list.
- `$call->kit()->signIn()` lets a plugin with its own sign-in, such as social login, answer with API tokens.
- The `listing_row_badges` and `listing_row_actions` filters carry why a seller's listing is off, and drop Edit on a blocked one, so themes that draw their own rows get both.
- `mindstellar\listing\ListingOffReasons` names why a listing is off, and the REST owner and admin views of a listing have `off_reasons`. `ListingService::enable()` answers false while the owner or the category is off, and `disable()` takes the reason as its third argument.
- `osc_head()` prints the hreflang links. A theme that prints its own turns this off with `osc_add_theme_support('head', ['hreflang' => false])`.
- `osc_head()` prints the `social` and `jsonld` parts for a theme that declares `osc_add_theme_support('head', ['social' => true, 'jsonld' => true])`; other themes keep their own tags. A theme passes its logo with the `image` key. Plugins add listing types on the `seo_listing_types` hook, and a plugin that owns a listing (a course, a job) can claim it with `claims`.
- The sitemap is built and cached once, in the default language: `sitemap_*` filters run in it, and custom URLs get no alternates.
- `osc_add_admin_notice()` takes a `level` (`headsup`, `action`, `critical`) and a `title`. Admin themes override the notice panel and band parts; the bell refresh uses the same parts.
- An admin theme takes over the login screens with five files in `login/` (`frame`, `sign-in`, `forgot`, `new-password`, `two-factor`); with any file missing, Modern's set is used. See [Admin screens](https://mindstellar.com/docs/developers/admin-screens/).
- An admin theme adds its own CSS classes and turns on layout features in Modern's templates with `AdminThemes::declare()`, fills places in the header with `parts/header-slots.php`, and can draw the statistics charts with `stats/chart.php`. See [Admin screens](https://mindstellar.com/docs/developers/admin-screens/).
- The `admin_menu_items` filter changes the titles, icons and group headings of the admin sidebar. See [Admin menus](https://mindstellar.com/docs/developers/admin-menus/).
- `osc_admin_table()` and `osc_admin_data_table()` take `fold`, which moves less important columns under the row title on narrow screens in themes that support it.
- Plugins add finder actions and help topics on the `admin_finder_rows` hook. See [Admin menus](https://mindstellar.com/docs/developers/admin-menus/).
- Settings forms render from admin theme parts (`form/page.php`, `form/section.php`, `form/field/<kind>.php` and others); a theme overrides only the files it needs. See [Admin screens](https://mindstellar.com/docs/developers/admin-screens/).
- `osc_admin_page()` takes `docs` (a docs page path) and `help_title` for the help box.
- Plugins add dashboard panels on the `admin_dashboard_widgets` hook and chart series on `admin_stat_series`. See [Dashboard widgets and statistics](https://mindstellar.com/docs/developers/dashboard-widgets/).
- The admin Listings list takes `status=live`, `waiting`, `blocked` or `unpaid`, and gives admin themes each tab's count in `statusCounts`.
- The admin Users list filters people or companies with `b_company=0` or `1`.
- Settings > Locations shows 1 to 100 rows per page with `iDisplayLength` (50 by default), and its links keep the choice.
- The Email templates screen takes `q` and gives admin themes the search text in `emailQuery`.
- Plugins register a fulfilment step with `mindstellar\billing\Fulfilment::register()`. It runs as a job for every paid order, must be safe to run twice, and throws to be tried again. Its fourth argument takes the delivery back when the order is refunded. `billing_order_paid` still fires.
- A dashboard widget that is hidden or `async` loads its body later, so queue its scripts and styles on `init_admin_main`, not inside `render`.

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
