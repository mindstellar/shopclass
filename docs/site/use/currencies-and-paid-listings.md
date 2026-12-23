---
title: Currencies & paid listings
description: Set up currencies in ShopClass and sell featured listings, bumps, extra photos and listing slots through the built-in billing layer.
sidebar:
  order: 11
---

## Currencies

![The Currencies screen: the site currency, the currency for site fees, and a table of currencies with On switches.](../images/use/currencies-and-paid-listings.webp)

:::note[Changed in 7.2]
Site currency, fees currency and the Offered to sellers switch are now on one screen. In a shop, payments follow the site currency.
:::

**Listings → Currencies** (**Products → Currencies** in a shop) holds the money settings.

At the top, **Site currency** is the currency new listings start in. On a classifieds site,
**Site fees are charged in** sets the currency of posting fees, promotions and packages;
"Same as the site currency" follows the site currency. Both used to live on Main settings and
Billing → Settings → Pricing, which now link here.

A shop has one currency: orders, invoices and fees all use the site currency. Prices already
saved, and orders already placed, keep theirs.

The list has one row per currency, with a code, name, symbol and **Decimals**. Each row also shows:

- **Payment methods**: the online methods that take the currency, and "None online" when there is
  none. Bank transfer and cash on delivery take any currency and are listed after.
- **Listings** (**Products** in a shop): how many are priced in it, linking to them.
- **Offered to sellers** (classifieds only): switch a currency **Off** and it leaves the post form.
  Listings already in it keep it and can be edited, but nobody can start a new one in it.
  The site currency is always on. Switch it back **On** and it returns to the form.

Two warnings appear here and on **Billing → Settings → Payment methods**:

- No online payment method takes the currency that applies. Buyers or sellers can then pay only by
  hand, or not at all.
- In a shop, some products are priced outside the site currency. A cart cannot mix currencies, so
  those products can only be bought on their own. Nothing is converted. Change their currency or
  the site currency.

In a shop the product form has no currency choice: new products take the site currency, shown
beside the price. A product already in another currency keeps it, and can change only to the site
currency. The admin form, imports and the API follow the same rule.

Deleting a currency that listings are priced in leaves those listings
without a valid one. Check the count first, or switch the currency off instead.

Each currency has a **Decimals** number (0 to 4), filled in from the ISO 4217 list when you add
it: 0 for yen or won, 3 for dinar, 2 for most others. Prices in that currency show and save with
that many decimals everywhere: listings, cart, orders, receipts, e-mails and the API. A whole
amount still drops its decimals ("$12", not "$12.00"). The language's own decimal setting no
longer changes money.

Changing Decimals on a currency in use changes how its prices show at once. Saved prices keep
their full value; a price saved after the change is rounded to the new number of decimals.

A single-country site should offer exactly one. Every extra currency is another
decision on the publish form and another thing to compare in search results.

## Paid listings

**New in 6.2.0.** ShopClass can sell credits and charge for listings without a
payment gateway in core. It is **off by default**. Nothing changes until you
turn it on.

The settings move once you switch it on: while billing is **off** they live at
**Settings → Billing**; enabling it promotes **Billing** to a top-level menu with
**Orders**, **Packages**, **Credits** and **Settings** under it, and removes the
entry from Settings. If you cannot find the screen you were just on, that is why.

The split matters: **core owns entitlements, plugins own money.** Core decides
what a seller is entitled to (a featured listing for fourteen days, three extra
photos, a bump) and a payment plugin decides how they paid for it. Core never
sees a card number or a gateway API key.

That is why upgrades are priced in **credits**: an abstract unit a payment
plugin sells, rather than a currency core would have to charge in.

### Turning it on

**Settings → Billing → Enable billing** is the master switch. Until a payment method is installed,
the screen tells you plainly: *No payment methods installed*, with **Browse
plugins** to find one. Each installed method shows as **Ready** or **Needs
setting up**.

**Bank transfer / cash** is built in and needs no plugin: you write your own
payment instructions and settle each order by hand once the money arrives, with
no card processor or API keys involved. Right for a local site with a handful of
paying sellers.

**Cash on delivery** is built in too. Switch it on under **Settings → Billing → Shop**,
with an optional fee added to the order. The buyer pays the courier: ship the order
unpaid, and marking it delivered marks it paid. An unshipped order left unpaid is
cancelled after **Cancel unpaid orders after (days)** (Settings → Billing → Shop).

### Selling goods

In shop mode the **Shop** tab holds the settings a goods checkout needs. On a classifieds
site the same tab is called **Orders** and shows only **Cancel unpaid orders after (days)**
and **Order number prefix**.

- **Delivery charge** and **Free delivery from**: one "Standard delivery" method at a
  flat charge, free once the order reaches the amount (0 means never).
- **Cash on delivery** and its fee.
- **Store address**: country, region and city used for a product that has no location of its own.
- **Cancel unpaid orders after (days)**: bank transfer and cash on delivery orders keep
  their stock from the moment they are placed. Left unpaid this long (7 days by default),
  they are cancelled once a day and the stock goes back on sale.
- **Hold stock for card payments (minutes)**: a card order keeps its stock this long while
  the buyer pays (15 by default, 5 to 120). Still unpaid then, it is cancelled with no mail
  to the buyer and the stock goes back on sale. On shared hosting the job queue runs on page
  visits, so the cancel may come a little late.
- **Open unpaid orders per buyer**: the most unpaid bank transfer orders one buyer may hold
  at once (3 by default, 0 for no limit). Cash on delivery and card orders are not limited.
  Past it, checkout asks them to pay for or cancel an open order first.
- **Order number prefix**: `KC-` makes order 1042 read `#KC-1042`. Orders already placed keep their number.

Every order takes its stock when placed, so two buyers cannot both order the last one. A
card payment that arrives after its order was cancelled is refunded by the payment plugin.

**Test Payments** is a bundled plugin for trying the flow out. Its checkout page
lets you choose **Pay**, **Decline**, **Leave pending** or **Fail**, and each one
drives the real billing callback, so you can see an order succeed, hang or fail
without moving any money. Install it from **Plugins**, then enable it.

:::caution[Take it off a live site]
Test Payments hands out credits for nothing. It is for testing only.
:::

### What you can sell

| Upgrade | What the seller gets |
|---|---|
| **Featured listings** | Promoted placement, for a set number of days |
| **Highlight** | Visual emphasis in listing results, for a set number of days |
| **Urgent** | An urgency marker, for a set number of days |
| **Bump to top** | Back to the top of results, with a cooldown between bumps |
| **Sell extra photos** | A raised photo cap on one listing |
| **Extra listing runtime** | More days than the category's limit allows |
| **Sell extra listing places** | More listings than the free allowance |
| **Skip the posting wait** | Waives the flood-control delay between posts |

Each is sold independently (turn on only what you actually want to sell) and
each has its own price in credits and, where relevant, its own duration.

Sellers buy listing upgrades from **My listings**, next to each listing. They buy account
upgrades (extra listing places, extra photos, longer listings, skip the posting wait) from their
**Credits** page, under "Upgrades for your account". That box shows only the upgrades you turn on.

### Credit bundles

**Billing → Packages** defines the bundles buyers choose from at checkout: how
much credit each contains and what it costs. Without at least one package there
is nothing for a buyer to purchase.

### What buyers see

Sellers get a **wallet** page with their credit balance and history, a page to
buy bundles, and a list of their past orders. On their own listings they get an
action to spend credits on an upgrade, featuring the listing for a set number
of days, for example.

Orders are visible to you at **Billing → Orders**, and balances at
**Billing → Credits**.

A **paid after close** entry in **Tools → Activity log** means the provider took
the money for an order that had already failed. The order stays failed. Open it and
click **Mark as paid** to give the buyer their credits, or refund the payment in the
provider's dashboard.

### Receipts

When an order is paid, the buyer gets a receipt by e-mail, whatever the payment
method. Each paid or refunded order also has a **Receipt** link on the buyer's
orders page: a page they can print or save as PDF. You open the same page from
**View receipt** on the order in **Billing → Orders**.

Under **Settings → Billing → Receipts** you can switch the e-mail off and add your
business name, address and tax number to every receipt. A receipt is not a tax
invoice.

If the e-mail cannot be sent, it waits on the background queue and is tried again.
A buyer gets one receipt per order.

### Selling goods: order mails and fulfilment

A paid goods order sends the buyer one confirmation with every item, the delivery
address and the delivery method, and sends you a "New order" mail. A bank transfer or
cash on delivery order sends both at once, before payment, and the confirmation when you
mark it paid. If a mail cannot be sent, it waits on the background queue and is tried
again.

Open an order in **Billing → Orders** to see its items, address and buyer. If stock ran
out after the order was paid, an **Oversold** note lists the short items. Use **Mark
shipped** (carrier, tracking number and an optional https tracking link) and **Mark
delivered** to move it along; the buyer is e-mailed when it ships. **Cancel order** closes
a pending order, and a cash on delivery order that has not shipped. **Edit tracking** changes the carrier or tracking of a shipped order. Shipping with no tracking number asks you to confirm first. **To ship** at the top of the list shows paid orders that
have not shipped.

### Seller limits

**Free listings per seller** and **Photos allowed** set what sellers get for
nothing. These are what make the upgrades worth buying: with unlimited free
listings and no photo limit, nobody needs extra places or extra photos.

Set the free allowance to what a casual seller needs and a dealer does not.

**Take payment at the end of posting** (Settings → Billing → Pricing, on by default
when **Sell extra listing places** is on). A seller over the limit fills in the whole form, the
listing is saved hidden as **Waiting for payment**, and they pay on the last step with
credits or a package. It is deleted after **Cancel unpaid orders after (days)** (Settings → Billing → Shop) if they never pay, and they
get a reminder e-mail a day before (edit it in Settings → Emails). Turn the switch off
and an over-limit seller is stopped at the form. In **Listings**, filter by Waiting for
payment, and use **Publish without payment** to put one live free.

**Block** stops a listing that waits for payment: its seller cannot pay for it, gets no reminder,
and it is not deleted as unpaid. If a payment was already on its way, the credits go to the seller's wallet, the
listing stays blocked and the order shows a note: refund the order or unblock the listing. **Unblock**
publishes a listing with a paid order. Otherwise it waits for payment again, with the full time to pay.

### Before charging anyone

- Take a [backup](/docs/use/backups-and-maintenance/).
- Test the whole flow end to end with bank transfer first, including what a
  seller sees when their upgrade expires.
- Write your refund terms into your [Terms page](/docs/use/pages/): the payment
  plugin will not do it for you.
- Confirm that expiry actually runs: entitlements expire on the **hourly cron**.
  Without [cron](/docs/configure/cron/), a featured listing stays featured
  forever and you have sold something you cannot take back.

### For developers

The contract between core and a payment plugin (what an entitlement is, how a
plugin grants one, and what core guarantees about it) is specified in
[`docs/BILLING.md`](https://github.com/mindstellar/shopclass/blob/master/docs/BILLING.md).
