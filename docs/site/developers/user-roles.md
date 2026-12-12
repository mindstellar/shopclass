---
title: User roles
description: "Register a role such as teacher or employer from a plugin, check it with osc_user_has_role(), and know what an admin does with it."
sidebar:
  order: 36
---

A role is a label a plugin adds to a user, such as `teacher` or `employer`. Core stores who holds
which role in `t_user_role`. The plugin decides what a role is for.

In this version an admin gives and takes roles. Nothing else writes one.

## Register a role

Register inside the `register_user_roles` hook. Core fires it once, the first time roles are read, after
plugins are loaded.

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
| id | 2 to 32 lowercase letters, digits or underscores, starting with a letter. |
| `label` | The name shown to admins. A string, or a closure that gives one (read when shown, so it follows the locale). |
| `about` | One line on what the role gives. String or closure. |
| `plugin` | Shown as "From LMS" next to the role. |
| `public` | `true` to show the role to everyone in the API. Default `false`. |

## Check a role

```php
if (osc_user_has_role('teacher')) {            // the signed-in user
    // show the teacher menu
}
osc_user_has_role('teacher', $userId);         // any user
```

`osc_user_has_role(string $role, ?int $userId = null)` is `true` only when the role is registered, an admin
gave it, and the account is confirmed and not blocked. It is `false` for a visitor who is not signed in.

## In core code

Core classes live in `oc-includes/classes/user/role/` (`mindstellar\user\role`). They are not public API;
plugins use the two helpers above.

- `UserRoles` holds the registered roles.
- `RolePolicy::holds()`, `rolesOf()` and `rolesOfMany()` read held roles. `rolesOfMany()` reads a page of users
  in one query.
- `RoleService::give()`, `take()` and `setHeld()` are the only writers. They take an `Actor` and refuse anyone
  who is not a full admin (a moderator is refused). Each change is logged and fires the `UserRoleChanged` event.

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
section `user_roles`:

- `admin` (the default): only an admin gives it.
- `ask`: users ask and an admin approves.
- `open`: anyone can take it.

Core does not act on `ask` or `open` yet. Users cannot ask for or take a role in this version, so a plugin that
wants that has to read the mode itself.

## When the plugin is off

The stored role stays. While the plugin is off the role is not registered, so it gives nothing, and it is left
out of the Users filter, the Roles settings and the API. The user's edit page still lists it, ticked and
marked "plugin is off"; an admin can untick it to take it away. Turning the plugin on again brings it back.

## Where it shows

- **Users → edit a user**: a Roles section with a tick box per role. It is saved only when the form carries
  `roles_shown`, so a form from an older or customised page never clears roles.
- **Users list**: a role filter ("Any role", each role, "No role") and a badge per held role.
- **Users → Settings → Roles**: one row per role with its mode and how many hold it.
- **API**: `roles` on the user object, read-only. See the [API changelog](/docs/developers/api/changelog/).
- **Privacy**: role rows are in a user's data export and are deleted with the account.
