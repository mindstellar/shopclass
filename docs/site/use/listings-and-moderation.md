---
title: Listings & moderation
description: "Manage published listings in ShopClass: the listing rules, moderation queue, reported listings, comments, and cleaning up expired and spam content."
sidebar:
  order: 4
---

**Listings** in the admin panel is where everything your users publish
appears, and where you post listings yourself.

## The listing rules

**Listings → Settings.** These decide how the site behaves for everyone.
Set them before you have users, not after.

| Setting | What it decides |
|---|---|
| **Only signed-in users can post listings** | Whether publishing needs an account. Off means anyone can post; on cuts spam sharply, and cuts volume too. |
| **Hold new listings for admin moderation** | New listings from users are disabled until an admin approves them. Listings an admin posts are never held. |
| **Hold edited listings for admin moderation** | The same, for edits to an existing listing. An admin's own edits are never held. |
| **Posters confirm new listings by email** | A new listing stays inactive until the user validates it, with a threshold: **Listings a user confirms before being trusted**. 0 means every listing needs confirmation. So regulars post freely while newcomers are checked. |
| **Signed-in posters skip the email confirmation** | Skips that e-mail step for anyone who is signed in. |
| **Email the owner when a listing is approved** | Shown while a moderation or confirmation switch above is on. When an admin activates or enables a listing that waited since it was posted, the owner gets the **Listing approved** e-mail, once. Re-activating a listing that was live before sends nothing. On by default. |
| **Warn about expiration** | Days of notice a seller gets before a listing expires. 0 sends no warning. |
| **Search count limit** | The most matches a search page or the API counts. Past it the total shows as "1,000+", which keeps big sites fast. 0 counts every match. New sites start at 1000; updated sites start at 0. |
| **Minimum photos** and **Maximum photos per listing** | The minimum is used when Photos is Required in Listing basics. It cannot be more than the maximum. A maximum of 0 means no limit. An edit counts the photos the listing keeps plus new uploads, so removing one counts down. |
| **Title length** and **Description length** | The most characters a seller may type. The page refuses a length outside the allowed range and shows why. |
| **Require a captcha to add or edit a listing** | A captcha on the posting form, once Turnstile or reCAPTCHA is set up. |
| **Allow attached files in contact publisher form** | Whether the contact form takes a file: a picture, PDF, text or office document, up to the size set in **Settings → General**. |
| **Wait between listings from one user** | Rate limit on posting: the cheapest defence against a bulk poster. 0 means no wait. |
| **Only allow registered users to contact publisher** | Whether the contact form needs an account. |
| **Enable the "send to a friend" form** | A sharing form on the listing page. |

Whether price, photos, location, contact name and phone are Required, Optional or Off
is set per field in **Forms → Manage forms → Listing basics**. The posting forms mark
a Required field, and the web form, the admin, the API and imports all refuse a listing
without it. Existing choices were moved there when you updated.

:::note
**Listings in the RSS feed** and **Latest listings on the home page** live under **Settings → General**, not here.
So do the site contact form's **Attachments** switch and **Largest attached file**
(5 MB unless you change it), which also limits files sent to a publisher.
:::

## Moderating

![The Manage listings screen: a table of listings with status, image, title, category and date, and a search box above it.](../images/use/listings-and-moderation.webp)

:::note[New in 7.2]
Manage listings has a Waiting for approval filter, and the bell counts everything waiting for you.
:::

The listings list filters by status, so the moderation queue is a filter
rather than a separate screen. Work through the ones awaiting validation,
then the reported ones.

**Listings → Manage listings** has a **Waiting for approval** filter, in the filter dialog. The bell
and the **Manage listings** badge open the list with it on. It shows the listings held by
**Hold new listings for admin moderation** or **Hold edited listings for admin moderation**.
An edited listing shows *Edited, waits for approval* as the reason it is hidden. A listing that
waits for its owner's e-mail confirmation is not in this filter.

When you approve a held edit, the owner gets the "Your listing is approved" e-mail, as for a new listing.

The bell, the Listings menu and the top bar count what waits for you:

| Count | Where |
|---|---|
| Listings waiting for approval | Bell, **Listings** menu, **Manage listings** sub-item |
| Listings hidden by the keyword filter, and reported listings not marked as spam | Bell, **Reported listings** sub-item, top bar **Spam** |
| Comments waiting for review | Bell, **Comments** sub-item, top bar **New comments** |
| Held messages and reported conversations | Bell, **Messages** sub-item (while messaging is on) |
| Returns to answer and orders to ship | Bell, **Billing** menu and **Orders** sub-item (shop mode) |

Listings, comments, messages and new users can also reach you by e-mail, each time or as one summary per hour. Set it in **Settings → General → Admin email**: see [e-mail templates and alerts](/docs/use/emails-and-alerts/).

Orders to ship is always current. The other numbers can lag a change by up to a minute. Moderators see only the counts for screens they can open.

A listing with an owner has a **Sign in as user** link in its row, for admins who can open **Users**.

A blocked listing is off until you unblock it. Its seller cannot edit it, change its photos or spend credits on it, only delete it. The same holds for a listing hidden after reports or by the keyword filter.

The status of a listing that is off says why: **Blocked**, **Hidden after reports**, **Hidden by the keyword filter**, **Off: the owner's account is not active** (blocked, deactivated or not confirmed) or **Off: its category is switched off**. A listing the keyword filter hid is also marked as spam, so its status reads **Spam** until you unmark it. A listing that is off only with its owner or its category has no Unblock: it comes back when they do. Its seller can still edit it when the category is off; a blocked owner cannot sign in. You can block it, and then it stays off. Unblock on a blocked listing whose owner or category is off removes the block; the listing stays off, and the message says why.

A listing that waits for payment cannot be paid for while its category or its owner is off. It is not deleted meanwhile, no reminder goes out, and the full time to pay starts again when they are back.

Sellers can bump, feature, highlight or mark a listing urgent only while it is live.

You can enable, disable, mark as spam or delete selected listings in bulk.
If a plugin blocks **Enable**, you see its reason. The success count includes
only the listings that changed.

:::danger[Delete is permanent]
The admin says so plainly: *this permanently deletes the listing and its
photos. This cannot be undone.* To take something down reversibly,
**disable** it instead.
:::

## Selling a listing

These fields exist in shop mode only. In a shop, the **Price and stock** section of the product form has a **Sell online** switch. Turn it
on so buyers can add the product to a cart, then set:

| Field | What it does |
|---|---|
| **SKU** | Your stock code, up to 64 characters. |
| **Compare-at price** | The price before a sale, shown crossed out next to the price; a higher old price marks the product as on sale. Blank: no sale. |
| **Stock** | How many you have. Each sale takes one; at 0 it is out of stock. Blank does not count stock. |
| **Weight in grams** | For shipping. |
| **Shipping class** | A name your shipping plugin groups items by, such as `bulky`. |

The item sells at the listing price; change that price to change what buyers pay. Turn on
**This product comes in options** for option rows (Colour x Size and so on): each row has its own
SKU, price and stock, and a row with no price sells at the listing price.

Switch **Sell online** off to stop selling. Only admins see these fields. When **Settings → General → Site type**
is set to shop, only admins can add listings at all.

## Reported listings

In shop mode the menu says "products" where this page says "listings".

**Listings → Reported listings** collects what visitors have flagged. Each
entry shows the listing and how many reports it has drawn.

Two things worth knowing:

- Reports are keyed by visitor IP. If your site sits behind a reverse proxy
  or CDN (a service that sits in front of your server), it must pass the
  real client IP through, or every report looks like it came from the same
  person. See [behind a proxy or Cloudflare](/docs/deploy/security/#behind-a-proxy-or-cloudflare).
- A high report count is a signal, not a verdict. Competitors report each
  other.

## Comments

**Settings → Comments** controls whether listings accept comments at all,
and on what terms:

- **Allow people to post comments on listings**: the master switch.
- **Users must sign in to comment**.
- **Require a captcha to post a comment**: see [spam and abuse](/docs/use/spam-and-abuse/).
- **Allow signed-in users to add a star rating (1 to 5) to a comment**: turns
  comments into reviews. Each user rates a listing once. Until you save this
  screen, it is on for a shop and off for a classifieds site.
- **Hold new comments for moderation**: turns moderation on, with a
  threshold next to it: **Approved comments before an author is trusted**.
  0 means an administrator approves every comment.
- **Comments per page**: 0 shows all comments.
- **Email the listing owner when**: **There's a new comment on their listing**. The mail to you about a new comment is set in **Settings →
  General → Admin email**; a held comment mails like any other.

Comments are moderated from the **Listings → Comments** screen, with the
same enable/disable/spam/delete actions as listings.

Unmoderated comments on a classifieds site become a spam channel quickly.
Either moderate them, require registration, or turn them off. Leaving them
open and unwatched is the one option that always ends badly.

## Users

**Users** lists everyone registered. From there you can activate an
account, enable or disable one, edit its details, or add a user yourself.

**Users → Settings** carries the registration rules:

- **Users enabled**: whether the site has user accounts at all.
- **Anyone can register**: the master switch for sign-up.
- **Users need to validate their account**: e-mail confirmation before the
  account works.
- **Users sign in with their email only**: off by default. When on, users can no
  longer sign in with a username, choose one at sign-up or change it. Admins keep
  theirs.
- **Username blacklist**: words a username may not contain, separated by commas.
- **Users can message sellers on the site**: off by default. When on, a
  signed-in visitor's contact-seller form starts a conversation instead of an
  e-mail. The seller gets an e-mail that says only "you have a new message",
  with a link. Both read and reply under **Messages** in their account, and
  either can block the other or report the conversation. Guests still get the
  e-mail form, and so do shoppers on a shop. Held and reported messages are
  covered in [spam and abuse](/docs/use/spam-and-abuse/).
- **Send browser notifications for new messages**: each user then turns them
  on per browser from their messages page. The site must use HTTPS.

Core draws one **My account** menu on every theme, in groups: the main pages, **Selling** and
**Settings**. Some entries show only when they apply: **Addresses** once an address is saved,
**Credits** for a user with a listing or credits, and a shopper's **Alerts** while they follow a
product. In a shop every signed-in user gets **Your orders**. The pages still open by their link.

### Roles

:::note[New in 7.2]
A plugin can add a role such as teacher. You give it on the user's page, and Users filters by role.
:::

A plugin can add roles, such as teacher. The Roles section, the filter, the Requests tab and the badges appear
only once a plugin has added a role.

- To give a role, open the user (**Users → Edit**), tick it under **Roles** and save. Untick it to take it away.
  Only a full admin can do this, not a moderator. A change works on the user's next page load, and only while the
  account is active and not blocked.
- The **Users** list has a role filter (any role, one role, or no role) and shows a badge for each role a user holds.
- **Users → Settings → Roles** lists each role, who added it and how many users hold it. Each role has a
  "how users get it" choice:
  - **Only the admin gives it**: you give it on the user's edit page.
  - **Users ask, admin approves**: users ask at sign-up or in My account, with an optional note of up to 500
    characters. You answer, and the user gets an e-mail either way.
  - **Open to everyone**: anyone can take it at sign-up or in My account, with no check.
- If a plugin is turned off, its roles give nothing and are marked "plugin is off" on the user's page. They come
  back when the plugin does. Untick one there to remove it for good.

#### Answering requests

A role request counts in **Needs your review** (the bell and a badge on **Users**), and in the Admin email
block, which has its own switch, "A user asks for a role". Only full admins see and answer requests, not moderators.

- **Users → Requests** lists who asks for what, with the note and the date. Filter by role, press **Approve**, or tick
  several rows and use the bulk **Approve**.
- **Refuse** opens the user's edit page. The reason is optional: the user sees it in My account and in the e-mail.
  They can ask again after 30 days.
- On the edit page the request shows above the role tick boxes. Ticking the role there and saving also approves it.
- A request from an account that is not confirmed yet shows only after the user confirms.
- If you switch a role back to "Only the admin gives it", requests already made stay and can still be answered.

### Ban rules

**Users → Ban rules** blocks registrations and posts matching a pattern: an
e-mail domain, an address, an IP range. This is how you stop a returning
abuser without watching for them. Rules marked *Messages only* come from a
member's report and only stop contact mail; see
[Spam and abuse](/docs/use/spam-and-abuse/#messages).

### Alerts

**Users → Alerts** lists saved searches. As the admin explains: *alerts
notify a user by email when a new listing matches their saved search.*

Alerts are sent by **cron**, once a day, or once a week for alerts set to
weekly. If your users say they never receive
them, check cron before anything else. See
[setting up cron](/docs/configure/cron/).

## Clearing out old content

**Tools → Cleanup** removes content in bulk by category:

| Group | What it removes |
|---|---|
| **Reported listings** | Listings visitors have flagged as spam, unchanged for the chosen number of days. |
| **Expired listings** | Listings past their expiration date. |
| **Unactivated listings** | Listings never activated from the confirmation email. |
| **Spam listings** | Listings marked as spam. |
| **Blocked listings** | Listings that are disabled or blocked. |
| **Unactivated users** | Accounts never activated from the confirmation email. |

You can run a cleanup on demand, or save settings so the **daily cron** does
it for you. On a site of any age, this is the difference between a fast
database and a slow one: dead rows still cost you on every search.

Take a [backup](/docs/use/backups-and-maintenance/) before the first run.
