---
title: E-mail templates & alerts
description: "Edit the e-mails ShopClass sends (activation, password reset, contact and alerts) and understand which ones depend on cron."
sidebar:
  order: 13
---

ShopClass sends e-mail at almost every meaningful moment: account activation,
listing validation, password resets, contact-form messages, comment
notifications and saved-search alerts. All of them are editable.

**Settings → Email templates.**

## Editing a template

![The Email templates screen: a list of templates with their subjects and an Edit link on each.](../images/use/emails-and-alerts.webp)

Click a template to open it. Two fields, per language:

- **Subject**: the e-mail's subject line.
- **Message**: the e-mail's body.

Core and installed plugins each register their own templates, so a plugin that
sends mail adds its own to this list.

### Language tabs

Each field has a tab per active language. The tab for your own admin language
opens first and is marked with a dot, so you always land where you can read what
you write.

### Placeholders

The **Placeholders** panel on the right lists the values ShopClass fills in when
it sends the e-mail: the user's name, the listing title, the confirmation link.
It is split in two:

- **In this email**: placeholders only this template uses.
- **In every email**: placeholders available on every template.

Click a placeholder to insert it at the cursor, in whichever field (Subject or
Message) you were last typing in.

**Keep the placeholders.** A template missing its link placeholder sends an
activation e-mail nobody can act on, and the send still looks successful.

### Sending a test

The **Send a test** panel sends the subject and message exactly as they are on
screen, placeholders are not filled in. The address is prefilled with your own
admin e-mail; change it, then click **Send test email**.

Use it after editing, especially on the activation and password-reset templates:
those two are the ones that lock people out when they are wrong.

### Internal name

The **Template** panel shows the template's **internal name**, read-only. This
is how core finds the template, so it cannot be changed.

## The templates that matter most

| Template | Why it matters |
|---|---|
| **Account activation** | A user who never gets this cannot register. |
| **Listing validation** | A seller who never gets this has an invisible listing. |
| **Listing approved** | Tells the owner an admin approved a listing that waited for moderation. Switch it off under **Listings → Settings**. |
| **Password reset** | The only self-service route back in. |
| **Contact publisher** | The message that makes the marketplace work at all. |
| **Alerts** | Saved-search notifications: the thing that brings users back. |

## Notifications to you

**Settings → General → Admin e-mail** decides when the admin hears about things that wait for review.

**Send admin e-mails**:

- **Each time**: one mail per item, as it happens. This is the default.
- **One summary per hour**: no single mails. One hour after the first item, you get one mail with the items since the last summary and what still waits. Summaries are a background job (`review.summary`), so they need **Automatic cron** or a [cron job](/docs/configure/cron/).
- **Off**: no review e-mails. The bell and the counts in the admin still work.

**Most e-mails per hour, per kind** (default 10, 0 sends every one). In Each time mode, a kind past the limit stops mailing one by one. The rest go into the next summary.

**E-mail admin whenever** has five switches, and a sixth while a plugin has added a role:

| Switch | Mails you when |
|---|---|
| Notify admin when a new listing is added | A listing is published, and when an edit is held for approval. |
| A new comment is posted | A comment is posted, held or not. |
| When a new user is registered | A new account is made or activated. |
| Reported listings and listings hidden by the keyword filter | A visitor reports a listing, or the keyword filter hides one. On for new sites, off after an upgrade. |
| Held messages and reported conversations | A message is held or a conversation is reported. On for new sites, off after an upgrade. The mail names the sender and the listing, never the message. |
| A user asks for a role | A user asks for a role that needs your approval. On for new sites, off after an upgrade. The mail names the user and the role, not the note; read the note under **Users → Requests**. |

Plugins can add more switches to this block, one for each kind of item they add to Needs your review.

A listing that is reported many times, or a message or conversation that waits, mails once a day at most.

Moderators only get mail about pages they can open. The new-user and role-request mails go to full administrators only.

New listings, edits, comments and users keep their own templates in Each time mode. Reports, keyword hits, held messages and role requests use `email_admin_review_item`. In a summary, every kind is one line of `email_admin_review_summary`.

Plugins on the old admin e-mail hooks still run for each item while its switch is on, in every mode. The mode only changes core's own mail.

The new e-mails are the templates `email_admin_review_item` and `email_admin_review_summary`. Besides the common placeholders, the item mail has `{REVIEW_KIND}`, `{REVIEW_TEXT}`, `{REVIEW_LINK}` and `{REVIEW_URL}`. The summary has `{REVIEW_LIST}`, `{REVIEW_COUNTS}` and `{REVIEW_COUNT}`.

All of this is useful in week one and unbearable at volume. Switch to the hourly summary when the site is busy.

## Role e-mails

:::note[New in 7.2]
Users get an e-mail when you approve or refuse a role request.
:::

When you answer a role request, the user gets one mail. A plain give on the edit page, a cancelled request and a role
taken at once from an open role send none, and there is no "we got your request" mail.

- **Role request approved** (`email_role_approved`): the role, and a link to where a holder starts, or to My account.
- **Role request refused** (`email_role_refused`): your reason if you gave one, and the date they can ask again.

Besides the common placeholders, they can use `{ROLE}`, `{ROLE_LINK}` (approved), and `{ROLE_ANSWER}`, `{ASK_AGAIN_DATE}` and
`{ACCOUNT_LINK}` (refused). `{ROLE_ANSWER}` is the whole "The site's answer" paragraph and is empty when you gave no reason. Both
templates are in **Settings → E-mail templates** and go out in the user's language.

## Order e-mails

A shop sends the buyer ten mails. Each goes once per order, except one per parcel and one per part refund, and a failed send is tried again later.

- **Order received**: a bank transfer or cash on delivery order was placed. You get a new-order mail too.
- **Order confirmation and receipt**: the order was paid. Turn it off with the **Receipt e-mail** setting under Billing.
- **Part shipped**: one per parcel that leaves items still to send, with its items and tracking link.
- **Shipped**: the last item went, with the carrier and tracking link.
- **Delivered**: with a "Rate it" link for each product.
- **Cancelled**: an unpaid order was cancelled.
- **Part refunded**: the amount and the credit note link.
- **Refunded**: the amount and how long it takes to show up.
- **Return accepted**: the items and your return instructions.
- **Return refused**: your answer.

You get a **Return asked** mail when a buyer asks to return items. Withdrawing sends none. A return refund sends the part refund mail, not a second one.

Besides the order words, the three return mails can use `{RETURN_LINES}` (the items, as a list), `{RETURN_REASON}`, `{RETURN_NOTE}` (the buyer's note), `{RETURN_INSTRUCTIONS}` (your return instructions) and `{RETURN_ANSWER}` (your answer to a refused return). The note, instructions and answer are plain text: they are escaped and keep their line breaks.

## New-message e-mail

When on-site messaging is on, a user gets one mail a minute at most per conversation, saying they have a new message about a listing. It holds a link to the conversation page and none of the message text.

A user with the conversation open sees new messages live, or within 15 seconds.

## Browser notifications

A user can get a notification on their phone or computer when a new message comes in, even with the site closed.

- **Switch.** Users → Settings → Send browser notifications for new messages. Off by default, and it needs on-site messaging and an HTTPS site (`localhost` also works).
- **Per browser.** Each user turns it on from their messages page with **Notify me on this device**, and off again with **Stop notifying this device**. The browser asks for permission first.
- **No text leaves your site.** The push service (Google, Apple or Mozilla) gets an empty wake-up. The browser then asks your site how many messages are unread and shows "3 new messages". Clicking it opens the inbox.
- **Timing.** Wake-ups wait 15 seconds so a burst of messages gives one notification. On the Docker image the worker sends it within seconds. On shared hosting it goes out with the next cron run, or the next site visit that runs the queue, so it can take minutes.

A browser is forgotten 90 days after the user last opened their messages page in it. System info → Server shows a "Web push" row and warns if the site is not on HTTPS or the push service cannot be reached.

## Alerts and cron

Saved-search alerts are **not** sent when a listing is published. They are sent
by **cron**, once a day, or once a week for alerts set to weekly.

That means the single most common report, "my users never get alerts", is
almost always a missing crontab entry, not a mail problem. Check it first:

```bash
php oc-cli.php doctor          # reports cron freshness
```

See [setting up cron](/docs/configure/cron/).

Alerts themselves are managed at **Users → Alerts**, where you can see,
enable, disable and delete users' saved searches.

## When e-mail does not arrive

Work through it in this order:

1. **Is it a cron e-mail?** Alerts and anything scheduled need cron running.
2. **Is SMTP configured?** PHP's default `mail()` usually lands in spam: see
   [mail server](/docs/configure/mail-server/).
3. **Is the domain authenticated?** SPF, DKIM and DMARC for the sending address.
4. **Is the template intact?** A broken template can produce mail that arrives
   but is useless.
5. **Check the spam folder** before concluding nothing was sent.
