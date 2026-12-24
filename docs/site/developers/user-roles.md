---
title: User roles
description: "Register a role such as teacher or employer from a plugin, let users ask for it, check it with osc_user_has_role(), and post products as a role holder in shop mode."
sidebar:
  order: 36
since: "7.2"
---

A role is a label a plugin adds to a user, such as `teacher` or `employer`. Core stores who holds
which role in `t_user_role`. The plugin decides what a role is for.

An admin gives and takes roles. Depending on the role's mode, users can also ask for it, or take it, at
sign-up or in My account.

## Register a role

Register inside the `register_user_roles` hook. Core fires it once, the first time roles are read, after
plugins are loaded. A nested read during
registration returns the roles collected so far.

```php
osc_add_hook('register_user_roles', function () {
    osc_register_user_role('teacher', array(
        'label'          => __('Teacher', 'lms'),
        'about'          => __('Teachers can post courses.', 'lms'),
        'plugin'         => 'LMS',
        'public'         => true,
    ));
});
```

The callback gets no arguments. It registers through `osc_register_user_role(string $id, array $spec)`, which
logs and does nothing when called outside that hook, so do not call it on activation. A bad id is logged and
skipped. When two plugins register the same id, the first one keeps it, so give your role an id of its own,
such as `lms_teacher`. The `RolesCollecting` event behind the hook is internal.

| Key | Meaning |
|---|---|
| id | 2 to 32 lowercase letters, digits or underscores, starting with a letter. `member` is reserved for normal signups. |
| `label` | The name shown to admins. A string, or a closure that gives one (read when shown, so it follows the locale). |
| `about` | One line on what the role gives. String or closure. |
| `plugin` | Shown as "From LMS" next to the role. |
| `public` | `true` to show the role to everyone in the API. Default `false`. |
| `posts_products` | `true` when holders may post products in shop mode. See [Post as a role](#post-as-a-role). Default `false`. |
| `link` | Where a holder starts, such as the plugin's page. A URL string, or a closure that gives one. Without a URL, My account omits the link and the approval mail links to My account. |
| `link_label` | The text of that link. String or closure. Default "Open". |
| `note_hint` | The line under the request's note box, such as "What you teach and for how long." String or closure. |

All keys except the id are optional. Keep `label` and `about` generic enough to read on their own: core adds
no wording about what the role is for.

## Check a role

```php
if (osc_user_has_role('teacher')) {            // the signed-in user
    // show the teacher menu
}
osc_user_has_role('teacher', $userId);         // any user
```

`osc_user_has_role(string $role, ?int $userId = null)` checks whether a confirmed, enabled user holds a
registered role. Users can receive a grant, have a request approved or take an open role.
With no user ID it checks the current session and returns `false` for guests.

## In core code

Core classes live in `oc-includes/classes/user/role/` (`mindstellar\user\role`). They are not public API;
plugins use the two helpers above.

- `UserRoles` holds the registered roles.
- `RolePolicy::holds()`, `rolesOf()` and `rolesOfMany()` read held roles. `rolesOfMany()` reads a page of users
  in one query.
- `RoleService::give()`, `take()` and `setHeld()` require a full admin. `takeOpen()` lets a user
  take an open role. The editor saves all checkbox changes in one transaction. Listeners
  receive `UserRoleChanged` after commit.

## React to a role change

`UserRoleChanged` has no `osc_add_hook` name. Listen on the dispatcher:

```php
use mindstellar\boot\CoreServices;
use mindstellar\user\role\event\UserRoleChanged;

CoreServices::dispatcher()->listen(UserRoleChanged::class, function (UserRoleChanged $e) {
    // $e->userId(), $e->roleId(), $e->held() (true when given), $e->adminId()
});
```

## How users get a role

Each role has a mode, set under **Users → Settings → Roles** and stored as preference `mode_<role id>` in
section `user_roles`. Core reads it on the server for every request, so a form cannot pick a mode.

- `admin` (the default): only an admin gives it, on the user's edit page.
- `ask`: users ask and a full admin approves or refuses.
- `open`: anyone can take it, with no check.

### Asking

At sign-up, send the selected ID in `signup_role` and its note in `signup_role_note[role_id]`.
For example, use `signup_role_note[teacher]` for the `teacher` role. Themes with a single
`signup_role_note` field still work. Users can request additional roles from **My account → Your roles**.

- The note is optional, plain text, at most 500 characters. A longer note is refused, not cut.
- A request waits as a `t_user_role` row with state `asked`. Asked at sign-up, it counts only once the account is
  confirmed and enabled. A sign-up with an e-mail that is already taken writes nothing.
- The user can cancel an asked request. A refused user can ask again after 30 days.
- An admin approves or refuses in **Users → Requests** or on the user's edit page. A refusal may carry a reason,
  which the user sees in My account and in the mail. Giving the role on the edit page also approves an open request.
- Approving mails the user the templates `email_role_approved`, refusing `email_role_refused`. Cancelling, a plain
  give and taking an open role send nothing.

`RoleService` has `ask()`, `cancel()`, `takeOpen()`, `approve()` and `refuse()`. A user acts only for
themself, in the mode the role has now. `approve()` and `refuse()` need a full admin. Every change is one
transaction, logged as `role_ask`, `role_cancel`, `role_open`, `role_approve` or `role_refuse`.

### Events

Both events are typed, with no `osc_add_hook` name. Listen on the dispatcher, as shown above.

| Event | When | Methods |
|---|---|---|
| `RoleRequested` | A confirmed, enabled user asks for a role or a pending signup first meets both conditions. | `userId()`, `roleId()`, `note()` |
| `RoleRequestDecided` | An admin answered, or the user cancelled. `cancelled` also covers a request closed when the user took the role in open mode; `adminId()` is 0 then. | `userId()`, `roleId()`, `outcome()` (`approved`, `refused`, `cancelled`), `reason()`, `adminId()` |

`UserRoleChanged` still fires whenever a role becomes held, by approval, a give or taking an open role.

### Show it in your own theme

Core's profile page prints the "Your roles" block with `gui/account/parts/roles.php`, and the sign-up form
prints its choice and note box inline, with `gui/account/parts/role-note.php`. A theme with its own
`user-profile.php` includes `parts/roles.php` where the block should go. A theme with its own
`user-register.php` copies the `.oe-role-pick` fieldset from core's `user-register-content.php`. The class names
are listed in [account pages](/docs/developers/account-pages/#records).

## Review kinds

Role requests appear in **Needs your review** (the bell and the Users menu badge) and, when the admin's switch is
on, by e-mail. Plugins can add their own kinds: see [Needs your review](/docs/developers/review-kinds/).

## Post as a role

In shop mode only admins post products. A role registered with `posts_products` lets a holder post too, but only
through server code that names the role:

```php
use mindstellar\auth\Actor;
use mindstellar\listing\ListingService;

$actor = Actor::user($userId)->postingAs('lms_teacher');
$saved = (new ListingService())->create($data, $actor);
```

- `Actor::postingAs(string $roleId)` returns a copy of a signed-in user actor; `postingRole()` reads it back. A
  guest or admin actor keeps no role. No request value ever builds one, so a form cannot claim a role.
- The post is allowed only while the user holds the role now, read from the database. In classifieds mode the role
  makes no difference.
- The product is saved disabled, outside core's approval list, with no new-listing mail and no hold. Your plugin
  puts it live with `ListingService::enable()` when it approves. Unblocking a seller restores
  every listing of theirs that has no block of its own and waits for no approval or payment. One whose category
  is off, or that a plugin refuses, is not restored then. `enable()` answers
  false, and removes the block, when the owner or the category is still off.
- A role post takes the price and the default sell row from `product`. Options and stock stay admin-only.
- The description of a role post keeps sanitised HTML, as an admin's does, so a plugin can offer a rich text editor.
- In shop mode only an admin, or the owner posting as the held role the product was posted as, edits or deletes a
  product or its photos. The public edit form, `PATCH /listings/{id}`, `DELETE /listings/{id}` and the photo routes
  refuse everyone else. Your plugin must build the actor in the same way for its own edits.
- When an admin takes the role back, core sends no mail. The user's products stay live, and the user can no longer
  change or delete them.
- An edit as the role keeps the product live; core does not hold it. To review edits, disable the product on
  `edited_item` and enable it again when you approve.

To keep a product off until approval, [veto an enable request](/docs/developers/hooks/#keep-a-listing-disabled)
while your plugin still has it under review.

Credits and paying to publish are off in shop mode, so a role post is not metered.

## When the plugin is off

The stored role stays. While the plugin is off the role is not registered, so it gives nothing, and it is left
out of the Users filter, the Roles settings and the API. The user's edit page still lists it, ticked and
marked "plugin is off"; an admin can untick it to take it away. Turning the plugin on again brings it back.

## Where it shows

- **Users → edit a user**: a Roles section with a tick box per role, and the user's role requests above it. It is
  saved only when the form carries `roles_shown`, so a form from an older or customised page never clears roles.
- **Users list**: a role filter ("Any role", each role, "No role") and a badge per held role. The **Requests** tab
  lists the asked requests, with a role filter, Approve and Refuse, and a bulk Approve.
- **My account → Your roles** and the sign-up form: where users ask.
- **Users → Settings → Roles**: one row per role with its mode and how many hold it.
- **API**: `roles` on the user object, read-only. See the [API changelog](/docs/developers/api/changelog/).
- **Privacy**: role rows are in a user's data export and are deleted with the account.
