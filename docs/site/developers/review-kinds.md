---
title: Needs your review
description: "Add your own kind of waiting item to the admin's Needs your review bell, menu badge and e-mail with the admin_review_kinds event and osc_review_changed()."
sidebar:
  order: 37
since: "7.2"
---

**Needs your review** is the admin's list of things that wait for an answer: held listings, reported
messages, role requests. It shows in the bell, as a badge on the admin menu and, if the admin turned it on, in an
e-mail. A plugin adds its own kind, such as courses that wait for approval.

Plugin kinds are for full admins only: a moderator never sees them in the bell, the menu or the mail.

## Add a kind

Listen on `admin_review_kinds`. The callback gets a `ReviewKindsCollecting` event and calls `add()` once per kind.
It is not a filter: it returns nothing.

```php
use mindstellar\admin\review\event\ReviewKindsCollecting;
use mindstellar\admin\review\ReviewKind;

osc_add_hook('admin_review_kinds', function (ReviewKindsCollecting $event) {
    $event->add(new ReviewKind(
        id: 'lms.course',
        text: static fn (int $n): string => sprintf(_n('%d course waits for approval', '%d courses wait for approval', $n, 'lms'), $n),
        link: '?page=plugins&action=renderplugin&file=lms/admin/courses.php&waiting=1',
        menu: 'plugins',
        submenu: 'plugins_manage',
        page: 'plugins',
        source: 'LMS',
        type: ReviewKind::WARNING,
        count: static fn (): int => lms_count_waiting_courses(),
        mailPref: ['lms', 'notify_review_courses'],
        mailLabel: static fn (): string => __('Course approval', 'lms'),
    ));
});
```

Pass the arguments by name; their order may change.

| Argument | Meaning |
|---|---|
| `id` | `plugin.thing`: lowercase letters, digits or underscores either side of one dot. Not one of core's ids. |
| `text` | Closure from the count to the bell line. Use `_n()` so one and many read right. |
| `link` | Where the line goes, an admin URL part starting with `?`. |
| `menu`, `submenu` | The admin menu and submenu ids that get the count badge. |
| `page` | The admin `page` the link opens. |
| `source` | The section named on the bell row. |
| `type` | `ReviewKind::WARNING` or `ReviewKind::INFO`. |
| `count` | Closure that gives how many wait. It runs only when the counts are rebuilt, so a query is fine. |
| `live` | `true` to count on every read instead of keeping the count. Default `false`. |
| `mailPref` | `[section, name]` of the plugin's own preference that lets the kind send mail. Leave it out to never mail. |
| `mailLabel` | Closure that gives the kind's name in the mail and on its switch. The source name when left out. |

A kind with a bad id, no `?` link, an id core uses or a second add of the same id is left out and logged. A
`text` or `count` that throws gives the id as the line, or 0, and a log line, so one plugin cannot break the
bell or the other counts. The callback returns nothing; a typed listener on `ReviewKindsCollecting` works the same way.

## Say that something changed

The counts are kept for a short time. Call `osc_review_changed()` whenever something of your kind starts or stops
waiting, so the bell is right at once:

```php
osc_review_changed('lms.course');                                  // counts only
osc_review_changed('lms.course', $courseId, 'Algebra 101 waits for approval'); // counts, and mail the admins
```

`osc_review_changed(string $kind, int $subjectId = 0, ?string $text = null)`. With a `$text` the admins are also
mailed, as the kind's switch and the **Send admin e-mails** mode say, with at most one mail per subject a day. A kind
this site does not show does nothing. The helper needs Shopclass 7.2, so guard the call with `function_exists()`.

## Example for a plugin that collects applications

This plugin tracks new submissions to one form. Replace `42` with the form ID.
The bell opens the same list the count reads. The plugin calls `osc_review_changed()`
after a submission. Call it again if your plugin changes a submission's status.

```php
use mindstellar\admin\review\event\ReviewKindsCollecting;
use mindstellar\admin\review\ReviewKind;
use mindstellar\model\FormSubmission;

$formId = 42;
osc_add_hook('admin_review_kinds', static function (ReviewKindsCollecting $event) use ($formId) {
    $event->add(new ReviewKind(
        id: 'applications.new',
        text: static fn (int $n) => sprintf(_n('%d new application', '%d new applications', $n, 'applications'), $n),
        link: '?page=cfields&action=submissions&status=new&form_id=' . $formId,
        menu: 'forms',
        submenu: 'items_form_submissions',
        page: 'cfields',
        source: __('Applications', 'applications'),
        type: ReviewKind::INFO,
        count: static fn () => (new FormSubmission())->countByForm($formId, 'new'),
    ));
});
osc_add_hook('form_submitted', static function ($submissionId, $form) use ($formId) {
    if ((int) $form['pk_i_id'] === $formId && function_exists('osc_review_changed')) {
        osc_review_changed('applications.new');
    }
}, 10, 2);
```

## The admin's switch

A kind with a `mailPref` gets a switch under **Settings → General → Admin e-mail**, named by `mailLabel` with the
source after it, saved to your preference. Your plugin sets the default on install. Role requests have a switch there
too: "A user asks for a role".

## Role requests

Core adds the kind `role.request` while any role is registered: "N role requests wait", linking to
**Users → Requests**, with a badge on **Users → Manage users**. It is for full admins only. See
[user roles](/docs/developers/user-roles/).
