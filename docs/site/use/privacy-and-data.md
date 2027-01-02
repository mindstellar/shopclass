---
title: Privacy & user data
description: What personal data ShopClass holds, how a user downloads a copy of their own data, and what deleting an account removes.
sidebar:
  order: 15
---

Running a marketplace means holding personal data about the people using it:
profiles, listings, comments, saved searches and, if you sell credits, orders.
Privacy law gives a person two rights over data held about them: to have it
deleted, and to get a copy of it. ShopClass gives users both: **erasure**,
which has always existed, and **export**, added in **6.2.0**.

## Users can download their own data

A signed-in user follows the link on their account page and receives everything
the site holds about them as **JSON**: profile, listings, comments, saved
searches, orders, credit history, the roles they hold and any e-mail change still waiting for confirmation.
Data a plugin keeps is included only if that plugin supports the export.

Two details worth knowing:

- It is **streamed straight to the browser**, never written to disk on the
  server. There is no export file sitting in your web root waiting to be found.
- **Password hashes and account secrets are never included.** They authenticate
  a person rather than describe them, so they are not personal data an export
  should return.

You do not have to do anything to enable it, and you are not in the loop when
someone uses it.

## Deleting an account

Erasure removes the account and the personal data attached to it. Some records
are deliberately kept (the accounting records a sale leaves behind, for example)
because a business is required to retain them.

Which tables hold personal data, whether each is included in an export, and what
deleting an account does to each, are recorded together in core
(`mindstellar\privacy\PersonalData::map()`) with a reason attached to every
entry. A test fails if a table with a user column is added to the schema without
one, because the failure mode otherwise is silent: data nobody can see and
nobody knows to look for.

That map is the honest answer when somebody asks what you hold about them.

Browsers a user turned notifications on for are exported as `push_subscriptions` (the browser type and when it was last seen, not the push address) and deleted with the account.

Saved delivery addresses are exported as `addresses` and deleted with the account.

The roles a user holds, and the role requests they made with their note and your reason for a refusal, are exported and deleted with the account.

A guest order keeps the typed e-mail, name and phone in the order's data, and an index from the e-mail to the guest's order ids in the key-value store. There is no erase tool for a guest yet; once the guest makes an account, those orders join it and come with its export.

A return keeps the buyer's reason and note and your answer in the order's data, so they leave with the order's export and stay with the order when the account goes. A short index of open and closed returns, with order ids only, is in the key-value store; closed ones expire after a year.

## What this does and does not give you

It gives you the mechanics: export and erasure, working, without a plugin.

It does not give you a privacy policy, a lawful basis for processing, a data
processing agreement with your host, or a record of processing activities. Those
are yours to write, and no software can write them for you. If you operate in a
jurisdiction with a data protection regime, take advice rather than assuming the
software's features are compliance.

## Related settings worth reviewing

![The User Settings screen: options for registration, validating accounts and messaging, and a minimum password length.](../images/use/privacy-and-data.webp)

- **[Log retention](/docs/use/spam-and-abuse/).** Failed login attempts are kept
  for 7 days by default. That is a security record containing IP addresses.
- **[The activity log](/docs/use/backups-and-maintenance/#the-activity-log)**
  records admin actions with their originating IP, and can be cleared.
- **[Form submissions](/docs/use/forms-and-custom-fields/#form-submissions)**
  store what people sent you, with their IP. Delete what you no longer need.
- **[Backups](/docs/use/backups-and-maintenance/)** contain personal data too.
  Where you store them, and how long you keep them, is part of the same
  question.
- **Third-party scripts.** Anything you paste into a **Custom Code** widget runs
  on your visitors' browsers and may set its own cookies. Core no longer ships
  Google Analytics; whatever you add in its place is yours to disclose.
