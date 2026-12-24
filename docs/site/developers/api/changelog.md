---
title: API changelog
description: "Changes to the ShopClass REST API: what v1 promises, how endpoints are deprecated and retired, and a dated list of changes."
sidebar:
  order: 6
since: "7.0"
---

This page is the API's own log. The site's release notes link here for API changes.

## Versioning

The version is in the path: `/api/v1`. `GET /api/<version>/` reports the version asked for as `api_version`. Each
version has its own OpenAPI document at `/api/<version>/openapi.json`; its `info.version` is
that document's revision (`1.0` for v1), whose minor part goes up when the version gains
something.

Inside v1, a change only **adds**:

- a new endpoint
- a new member in an answer
- a new optional parameter
- a new value in a list of allowed values

Clients must ignore members they do not know, and must accept values they do not know in
any list of allowed values: a new listing `status`, `warnings` code, field error code or
webhook event can arrive inside v1. Treat an unknown error `code` by its status.

These need a new version, v2:

- removing or renaming a member, endpoint or parameter
- changing a member's type or meaning
- changing a status code, or the `code` of an existing error
- making an optional parameter required
- changing how authentication works

Core's tests compare the v1 OpenAPI document with a saved copy and fail when an endpoint, member, enum value or success status is removed, a type or auth rule changes, or a request member becomes required.

If v2 ships, it runs beside v1 for at least 12 months. A core endpoint that does not change
serves both; one that does keeps its v1 form under `/api/v1`. These stay on v1 until they
opt in:

- plugin endpoints that do not list `versions`
- webhook bodies
- `osc_api_url()`, unless given a version

A member is deprecated inside a version by marking it `deprecated: true` in the OpenAPI
document and listing it below. It keeps its type and meaning until the version is retired.

## Deprecation policy

1. **Announced.** The endpoint or member is marked deprecated in a release and listed
   below with its end date.
2. **Warned.** Every answer from a deprecated endpoint carries these headers:

   | Header | Value |
   |---|---|
   | `Deprecation` | `@<unix time>`: when it was deprecated ([RFC 9745](https://www.rfc-editor.org/rfc/rfc9745)) |
   | `Sunset` | An HTTP date: when it stops answering ([RFC 8594](https://www.rfc-editor.org/rfc/rfc8594)) |
   | `Link` | `<…/docs/developers/api/changelog/>; rel="deprecation"` |

   The OpenAPI document marks the operation `deprecated: true`.
3. **Removed.** Not before the next major release, and not sooner than six months after
   the `Sunset` header first shipped.

A route with a `deprecated` date but no `sunset` has no removal date yet.

Plugin endpoints can use the same headers: set `deprecated` and `sunset` in the route spec
([Plugin endpoints](/docs/developers/api/plugin-endpoints/#the-spec)).

To catch a deprecation early, log any answer that has a `Deprecation` header.

## Current deprecations

None.

## Changes

### v1: blocked listings

- `PATCH /listings/{id}`, `POST /listings/{id}/photos` and `DELETE /listings/{id}/photos/{photo}` answer `403 listing_blocked` for a blocked listing, whether an admin, reports or the keyword filter blocked it. Before, its owner could edit it.
- `POST /listings/{id}/publish` answers `403 listing_blocked` for a listing blocked before it was paid for. `PATCH /admin/listings/{id}` with `{"blocked": true}` now works on an unpaid listing.
- A listing's owner and admin views have `off_reasons`: why it is not live, most important first. The [admin page](/docs/developers/api/admin/) lists the values. `blocked: false` removes a block; the listing stays off while its owner or its category is off.
- `POST /listings/{id}/publish` answers `409` while the listing's category is off or its owner's account is not active. Nothing is spent and no order starts.

### v1: photo sizes

- Every photo has `sizes`: each file with its `name`, `url`, `width` and `height`, smallest first. Build `srcset` from it. The original is listed only when the site keeps originals and sets no watermark. The list is empty until the photo's size is recorded; older photos get it when they are regenerated.

### v1: user roles

Added to v1 on 2026-12-12.

- The user object has `roles`, a list of role ids the user holds (`[]` when none). It is read-only: no route writes it. The public view lists only roles a plugin marks public.
- In shop mode `PATCH /listings/{id}`, `DELETE /listings/{id}`, `POST /listings/{id}/photos` and `DELETE /listings/{id}/photos/{photo}` answer `403 feature_disabled` for a user. Before, the owner could call them.

### v1: returns

Added to v1 on 2026-12-11.

- Orders have `return_policy` (`allowed`, `until`, `lines` with `line_id` and `qty` still returnable) and `returns` (`n`, `state`, `reason`, `reason_label`, `note`, `answer`, `asked_at`, `decided_at`, `lines`, `instructions` while accepted, `refund`, `can_withdraw`).
- `POST /account/orders/{id}/returns` and `/returns/{n}/withdraw`, and the same under `/guest/orders/{id}` with the order key in the body. `404` for an order the caller may not act on, `409` for a second open return or a late withdraw, `422` with pointers `/lines`, `/reason` and `/note`.
- Webhook events `order.return_requested` and `order.return_updated`.
- There are no admin routes to accept, refuse or refund a return.

### v1: guest orders

Added to v1 on 2026-12-11.

- `POST /guest/orders` places an order with no account: `email` plus the `POST /account/orders` fields, with no `address.id` or `address.save`. No captcha; it is limited to 30 tries and 10 orders an hour per address and 3 an hour per e-mail, and `429` has `Retry-After`. `403` `feature_disabled` when the shop has guest checkout off. The answer adds `key` and `order_url`, and is never stored for replay. An `Idempotency-Key` must be 16 to 64 characters (else `400` `invalid_header`): the same key and e-mail return the same order, with the answer built again.
- `GET /guest/orders/{id}?key=`, `POST /guest/orders/{id}/pay` and `/cancel` take the order key and need no credential; a wrong key, a missing order and an order that joined an account are all `404`. Pay starts at most 20 payments an hour per order, counted with the guest order page.
- `GET /` (site) has `guest_checkout`.
- `GET /cart/quote` has `needs_account`: `{message}` for a guest cart that needs an account, else `null`; `POST /guest/orders` answers it with `422` `account_needed` on `/lines`.
- Every order has `buyer` (`email`, `name`, `guest`).

### v1: currencies offered to sellers

Added to v1 on 2026-12-10.

- `PATCH /admin/currencies/{code}` takes `offered` (boolean), and the admin currency answers carry it. `false` removes the currency from the post form and from `GET /currencies`; listings already in it keep it. Switching the site currency off is `409`.
- A listing write that starts a listing in a currency that is not offered, or changes a listing to one, is `422` on `/currency`. In a shop only the site currency is offered. An edit that keeps the listing's currency passes.

### v1: webhooks while paused

Added to v1 on 2026-12-10.

- A paused webhook endpoint keeps its events for 24 hours, at most 1000, and sends them in order when it is switched on. An endpoint switched off by hand keeps nothing.
- Deliveries are sent right after the response on PHP-FPM and LiteSpeed.

### v1: orders that cost nothing

Added to v1 on 2026-12-08.

- `GET /cart/quote` has `needs_payment`: `false` when there is something to order and the total is 0.
- On `POST /account/orders`, `gateway` is optional and ignored when the total is 0. The order comes back `paid` with the gateway id `none`. Above 0 a missing `gateway` is still `422` `required`.
- New field error code `too_many_free` on `/lines`: the buyer placed 20 orders with a total of 0 in 24 hours.
- A listing with the price 0 has its `price.currency`; it stays `null` for one saved before 7.1.7.

### v1: listing form

Added to v1 on 2026-12-07.

- `GET /forms/listing` returns the post form's built-in fields in the admin's order, each with its label, help, placeholder and mode (`required`, `optional` or `off`), plus `min` for photos, and `level` and `from_list` (`true` when a place typed by hand is refused) for location. `GET /` links it as `listing_form`.
- A listing write ignores a member for a field that is `off`, and an edit keeps the stored value.
- While photos are `off`, `POST /photos` and `POST /listings/{id}/photos` answer `422` on `/photo`.

### v1: category pictures

Added to v1 on 2026-12-05.

- `GET /categories?include=cover` returns the picture an admin chose for the category first, and the newest listing's photo only when there is none. A chosen picture has `original: null`, and `id: 0` when it is a link to an image elsewhere.

### v1: city search

Added to v1 on 2026-11-12.

- `GET /cities?q=` finds active cities in any region whose name starts with `q` (2 characters or more), in any language. Each row has the city's region and country and a `label` ("City, Region"). `country` keeps one country, `limit` is 8 by default and at most 20, and `meta.more` says how many more match, up to 100.

### v1: places from the list

Added to v1 on 2026-11-12.

- New field error code `not_listed`: with "Only accept places from the list" on, a listing write that sends a typed `city`, `region` or `country` that is not one of the site's places is refused on that pointer. An edit that sends no place member is not checked.
- A listing write that sends only `city_id` gets the city's region and country.

### v1: order parcels

Added to v1 on 2026-11-02.

- An order has `shipments`: one entry per parcel with its lines, carrier and tracking. `packed_at` is when the seller marked it packed, else `null`.
- An order `status` can be `processing`: paid and being prepared, or part sent.

### v1: currency decimals and country address format

Added to v1 on 2026-11-02.

- A currency has `decimals` (0 to 4), the digits after the point in its prices. `POST /admin/currencies` and `PATCH /admin/currencies/{code}` take it; left out on `POST`, the ISO 4217 value for the code is used.
- A country in `GET /countries` has `address_format`: `fields` (the address fields to ask for, in order), `required`, `labels` (`state`, `postcode`), `pattern` and `example`.
- On `POST /account/addresses` and `PUT /account/addresses/{id}`, `state` and `postcode` are no longer always required: the country decides.

### v1: no profile link in shop mode

Changed in v1 on 2026-10-28.

- In shop mode a user's and a listing seller's `url` is `""`, since a shop has no public profile.
- In shop mode `GET /users/{id}` and `GET /users/{id}/listings` answer `404` except to the user and to admin keys with `admin:users`.

### v1: order bank details and open-order limit

Added to v1 on 2026-10-27.

- An order has `pay_instructions`: the bank details and reference for a pending bank transfer order, else `null`.
- `GET /cart/quote` has `open_orders` (`count`, `limit`) for a signed-in buyer: their unpaid bank transfer orders and the most they may hold. `too_many_open` counts bank transfer orders only.

### v1: location names on admin routes

Added to v1 on 2026-10-26.

- `PATCH /admin/regions/{id}` and `/admin/cities/{id}` take `names`: locale => name in a site language. A blank name deletes it, a language left out keeps its name, a language the site lacks is `422`.
- `GET`, `POST` and `PATCH` on `/admin/regions` and `/admin/cities` answer with `names` (`{}` when none). Countries have no admin routes yet.

### v1: location names in the asked language

Added to v1 on 2026-10-26.

- `GET /countries`, `/countries/{code}/regions`, `/regions/{id}/cities` take `locale`: `name` is in that language when one is saved, else the stored name. The list stays in stored-name order. `q` also matches a name in any language.

### v1: map area

Added to v1 on 2026-10-26.

- `GET /listings` and `GET /users/{id}/listings` take `bbox=west,south,east,north`: only listings whose point is inside the box. West above east crosses the date line. With `lat`, `lng` and `radius` both apply.
- A box that is not four numbers in range, or with south above north, is `422`, as is any `bbox` while distance search is off.
- `POST /account/alerts` keeps `bbox` in a saved search's `filters`.

### v1: menus the owner builds

Added to v1 on 2026-10-24.

- `GET /menus`: a `main` or `footer` menu the owner built in Appearance → Menus replaces the automatic one; other saved menus follow them.
- A menu item may carry `children`, items of the same shape, up to three levels in all. The `api_menus` filter gets and returns them too.

### v1: conversations

Added to v1 on 2026-10-23.

- `GET` and `POST /account/conversations`, `GET /account/conversations/{id}`, `GET` and `POST /account/conversations/{id}/messages`, and `POST /account/conversations/{id}/read`, `/block` (`DELETE` lifts it) and `/report`. Scopes `conversations:read` and `conversations:write`.
- `GET /admin/conversations`, `GET /admin/conversations/{id}`, `POST /admin/conversations/{id}/close` and `/clear-report`, `GET /admin/messages`, `GET /admin/messages/{id}`, `POST /admin/messages/{id}/release` and `/remove`. Scope `admin:conversations`, also for moderator keys.
- New warning `message_held`.
- New webhook events `message.created` and `conversation.reported`; they carry ids only.

### v1: address book

Added to v1 on 2026-10-25.

- `GET /account/addresses`, `POST /account/addresses`, `PUT /account/addresses/{id}`, `DELETE /account/addresses/{id}` and `POST /account/addresses/{id}/default`, with the scopes `addresses:read` and `addresses:write`.
- `POST /account/orders` takes `address.id` (a saved address; needs `addresses:read`) and `address.save` (keep the typed one; needs `addresses:write`).
- `GET /cart/quote` takes `city`.

### v1: capped search count

Added to v1 on 2026-10-22.

- With `count=true`, a listing search's `meta` has `total_capped`. When true, counting stopped at the site's search count limit: `total` is that limit and more listings match.

### v1: pay at the end of posting

Added to v1 on 2026-10-19.

- A listing can be `unpaid`, in `Listing.status` and in the `status` filter of `GET /account/listings` and `GET /admin/listings`. `POST /listings` may answer `201` with that status, the `listing_unpaid` warning and a `payment` member.
- `POST /listings/{id}/publish` publishes it with credits, or with `{package, gateway}` starts an order and answers `order` and `next`. `POST /admin/listings/{id}/publish` publishes without payment.
- New error `insufficient_credits` (`422`, with `payment`) and new warning `listing_unpaid`.
- `listing.created` is sent when a listing that waited for payment goes live.
- The site document's `mode` is `classifieds` or `shop`; `both` is gone.

### v1: cart quote and orders

Added to v1.

- `GET /cart/quote?lines=variant:qty,…`: a cart priced on the server with delivery, fees, totals and the payment methods on offer. Needs no sign-in.
- `POST /account/orders`, `GET /account/orders`, `GET /account/orders/{id}`, `POST /account/orders/{id}/pay` and `POST /account/orders/{id}/cancel`, with the scopes `orders:read` and `orders:write`.
- `GET /account/cart` and `PUT /account/cart`: the signed-in shopper's saved cart, with the scopes `cart:read` and `cart:write`.
- New field error codes `out_of_stock`, `not_buyable`, `unavailable` and `too_many_open`.

### v1: pages, menus, SEO and products

Added to v1.

- `GET /pages`, `GET /pages/{id|name}` and `GET /menus`: linked pages, one page with its text, and the site menus (`main`, `footer`). A plugin adds or edits menus with the `api_menus` filter. All take `locale`.
- `GET /seo?for=home|listing|category|page|search`: canonical URL, title, description, robots, breadcrumbs, hreflang and Open Graph. A hidden or unknown target is a 404.
- The site document carries `mode` and `features.shop`. In shop mode `POST /listings` answers `403 feature_disabled`.
- A listing has a `product` member with its `variants` (SKU, price, stock, weight, shipping class) when it is for sale. Only an admin writes them.
- `product.options` lists the option names and values (Colour, Size); `variants[].photo` is the variant's photo. An admin sends option rows as `product.variants`.
- Reviews: a comment carries `rating` (1 to 5 or `null`), and `POST /listings/{id}/comments` takes `rating` (a comment may have text, a rating or both; a second rated comment is `409 already_reviewed`; while `features.ratings` is false a rating is `403 feature_disabled`). `GET /listings/{id}/comments` takes `sort=newest`. `include=rating` adds `rating: {average, count}` to a listing, with `distribution` on one listing.

### v1: search extras

Added to v1.

- `GET /listings/{id}/related`: live listings like one listing, best first. `limit` 1-20 (6);
  `same_category` (on by default), `same_country`, `same_region`, `with_photos`, `premium_only`.
- `GET /search/suggest?q=`: listings for a search box, as `{id, title, url, thumbnail, price, place}`,
  plus any `searches` a search plugin adds, each with a translated `count_label`. Titles only, all
  words first, then titles with some of them; `q` needs a word of three letters or more. `limit` 1-10 (5).
- `GET /search/categories?title=`: up to three categories for a new listing's title, from listings
  whose titles share the most words with it.
- On a keyword search each listing has `snippet`: its text with the searched words in `<mark>`.
- A listing search's `meta` may carry `facets.category`, `suggestion` and `relaxed` when a search
  plugin sent them.

### v1: distance search

Added to v1.

- `GET /listings` and `GET /users/{id}/listings` take `lat`, `lng` and `radius` (km), and
  `sort=distance` for nearest first. With no `radius`, nearest first keeps to 1000 km.
- They answer 422 when distance search is off on the site, and when `radius` or
  `sort=distance` comes without both `lat` and `lng`.
- Each listing's `location` has `distance_km`: whole km from `lat`/`lng`, even on a site
  that shows miles, or null outside a distance search.

### v1: admin and webhooks

Added to v1.

| Endpoint | Does |
|---|---|
| `/admin/listings`, with `bump` | Moderate and edit any listing |
| `/admin/comments`, with `approved` and `blocked` on `PATCH` | Moderate comments |
| `/admin/users`, with `confirmed` and `blocked` on `PATCH`, and `/admin/users/{id}/sessions` | Manage users and end their sign-ins |
| `GET /account/listings` | The user's own listings in any status |
| `/admin/categories`, `/admin/currencies`, `/admin/custom-fields` | Manage categories, currencies and custom fields |
| `/admin/regions`, `/admin/cities`, `/admin/areas` | Manage locations |
| `GET`, `PATCH /admin/settings`, `GET /admin/jobs` | Settings from a fixed list, and the job queue |
| `/admin/keys`, with `rotate` | Manage API keys |
| `/admin/webhooks`, with `rotate-secret`, `test`, `deliveries`, and `GET /admin/webhook-events` | Manage webhook endpoints |
| `GET /comments/{id}`, `GET /listings/{id}/photos/{photo}`, `GET /account/keys/{id}`, `GET /account/alerts/{id}` | Read one thing back, so every `Location` can be read |

Also added:

- Webhooks: signed deliveries in the Standard Webhooks layout for eleven events
  (`listing.created`, `listing.updated`, `listing.deleted`, `listing.activated`,
  `listing.deactivated`, `listing.spam`, `listing.reported`, `comment.created`, `user.registered`, `user.updated`,
  `user.deleted`), with retries, auto-pause and secret rotation. Plugins add events named
  `ext.<slug>.<name>`.
- Scopes: `admin:comments`, `admin:settings`, `admin:keys`, `admin:webhooks`.
  `admin:listings`, `admin:users` and `admin:taxonomy` also open their admin endpoints.
- An `api` member on `GET /`: `registration`, `personal_keys`, `photo_urls`.
- Hooks: `api_webhook_events`, `api_webhook_payload`, `api_webhook_delivered`. Function:
  `osc_webhook_emit()`.
- For plugins: `ApiKit::listingContext()`, `Scopes::PLUGIN_SCOPE` and the `Scopes::AUDIENCE_*`
  constants, `RouteSpec::auth()`, `scope()` and `plugin()`, and `osc_user_api_access_url()`.
- The `api_listing`, `api_user` and `api_category` filters get `$data, $context`; the database row
  is no longer passed.
- Settings: **Allow webhook addresses on a private network**.
- No new error codes. Admin actions the state refuses answer `409 conflict`.

See [Admin endpoints](/docs/developers/api/admin/) and [Webhooks](/docs/developers/api/webhooks/).

### v1: writes and sign-in

Added to v1.

| Endpoint | Does |
|---|---|
| `POST /auth/token` | Sign in with a password, or swap a refresh token for new tokens |
| `POST /auth/sign-out` | Sign out this sign-in |
| `GET`, `PATCH /account`, `POST /account/password` | The user's own profile and password |
| `GET /account/sessions`, `DELETE /account/sessions/{id}` | The user's sign-ins |
| `GET`, `POST /account/keys`, `DELETE /account/keys/{id}` | Personal API keys, when the site allows them |
| `POST /users` | Sign up, when the site allows it |
| `POST /listings`, `PATCH /listings/{id}`, `DELETE /listings/{id}` | Post, edit and delete the user's listings |
| `POST /photos`, `POST /listings/{id}/photos`, `DELETE /listings/{id}/photos/{photo}` | Upload, add and remove photos |
| `POST /listings/{id}/comments`, `DELETE /comments/{id}` | Comment, and delete one's own comment |
| `GET`, `POST /account/alerts`, `DELETE /account/alerts/{id}` | Saved searches |

Also added:

- Credentials: access tokens (`sca_`, 15 minutes), single-use refresh tokens
  (`scr_`) with reuse detection, and personal keys (`sck_`) that expire within a year and stop
  when the password changes.
- Scopes held by users: `listings:write`, `listings:delete`, `comments:write`,
  `alerts:read`, `alerts:write`, `account:read`, `account:write`.
- The `owner` view for a user's own listings and account.
- `Idempotency-Key` on writes, answered again with `Idempotency-Replayed: true`.
- `PATCH` takes `application/merge-patch+json` and answers `Accept-Patch`.
- `Location` on every `201`, and `warnings` next to `data`: `listing_pending`, `photo_skipped`,
  `comment_pending`, `email_confirmation_sent`.
- Error codes: `token_expired`, `not_owner`, `listing_limit`,
  `login_blocked`, `idempotency_key_reused`, `idempotency_in_flight`, `conflict`,
  `invalid_header`, and at `POST /auth/token` the OAuth 2 ones: `invalid_request`,
  `invalid_grant`, `invalid_scope`, `unsupported_grant_type`. The token endpoint also takes a form.
- Settings: personal keys, sign-up, photos by address, and new listings per user an hour.
- Hourly caps for new listings, comments, photo downloads, e-mail changes and sign-ups.

See [Writes](/docs/developers/api/writes/) and [Authentication](/docs/developers/api/authentication/#signing-in-as-a-user).

### v1: first release

Read-only endpoints, authenticated with keys.

| Endpoint | Returns |
|---|---|
| `GET /` | The site, its locales and links |
| `GET /openapi.json` | The OpenAPI 3.1 document, with the site's plugin endpoints. No credential needed. |
| `GET /listings`, `GET /listings/{id}` | Search, and one listing |
| `GET /listings/{id}/photos`, `GET /listings/{id}/comments` | A listing's photos and approved comments |
| `GET /categories`, `GET /categories/{category}`, `GET /custom-fields` | Categories (flat or tree) and custom fields |
| `GET /countries`, `/countries/{code}/regions`, `/regions/{id}/cities`, `/cities/{id}/areas` | Locations |
| `GET /currencies` | Currencies |
| `GET /users/{id}`, `GET /users/{id}/listings` | A public profile and the user's live listings |

Also in the first release:

- Public keys (`scp_`) and admin keys (`sck_`), made on **Admin → Settings → API** or with
  `api:key:create`.
- Cursor paging, sparse fieldsets (`fields`), `ETag` and `If-None-Match`.
- Rate limits with `RateLimit` and `X-RateLimit-*` headers, and a lockout after failed keys.
- CORS for origins the site owner lists.
- Errors as `application/problem+json`.
- For plugins: `ext/<slug>/` routes, `ext:<slug>:<verb>` scopes, and declared fields under `ext`.
