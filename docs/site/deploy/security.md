---
title: Security & hardening
description: "Harden a ShopClass install: file permissions, HTTPS, admin access, login throttling, updates, backups and reporting vulnerabilities."
sidebar:
  order: 2
---

ShopClass ships with CSRF protection (stopping another site from tricking a
visitor's browser into taking an action on yours), hardened sessions, login
throttling and captcha support. What follows is the deployment side: the parts
that are your server's job rather than the application's.

## Keep it updated

The single most effective thing on this page. Most compromised PHP sites are
running a version with a published, patched vulnerability.

- Watch [releases](https://github.com/mindstellar/shopclass/releases).
- Apply core updates promptly: see [updating](/docs/updating/).
- Update plugins and themes too. An abandoned plugin is a liability regardless
  of how current core is.
- Remove packages you do not use. Disabled is better than installed; uninstalled
  is better than disabled.

## HTTPS everywhere

Serve the whole site over TLS, not just the login page. Session cookies sent
over plain HTTP can be captured and replayed, and an admin session is worth
capturing.

- Redirect HTTP to HTTPS at the web server.
- Set `WEB_PATH` to the `https://` URL so generated links and e-mails match.
- Consider HSTS (a header that tells browsers to always use HTTPS for this
  site) once you are confident TLS will not be turned off.

## File permissions

The web-server user needs to write `oc-content/` and its `uploads/` and
`downloads/` subdirectories. It does not need to write anything else.

```bash
find . -type d -exec chmod 755 {} \;
find . -type f -exec chmod 644 {} \;
chmod 640 config.php
```

:::danger[`777` is never the answer]
It is the most common "fix" in forum posts and it makes every file on the site
writable by every process on the server, including anything an attacker
manages to run. If permissions are genuinely the problem, fix the **owner**, not
the mode.
:::

`config.php` holds your database credentials. It should be readable by the web
server and by nobody else.

## Protect what is not meant to be public

`oc-content/` is served over HTTP, and several things that can appear there
should not be readable:

- `debug.log`, `queries.log`, `explain_queries.log`: see
  [debugging](/docs/developers/debug-php-errors/). Delete them when you are done
  and deny `*.log` in your server config. For nginx:

  ```nginx
  location ~* ^/oc-content/.*\.log$ {
      deny all;
  }
  ```

  The container image already does this.
- Database dumps. Never leave a backup in the web root, except in the backups
  folder below.

### The backups folder

**Tools → Backup and restore** saves backups in `oc-content/downloads/backups/`.
On Apache the `.htaccess` it writes there closes it. nginx ignores `.htaccess`, so
add this to your server block and reload nginx:

```nginx
location ^~ /oc-content/downloads/ {
    deny all;
}
location ^~ /oc-content/plugin-data/ {
    deny all;
}
```

Plugins keep their own files in `oc-content/plugin-data/`, which the second block closes.

The Backup and restore page checks once a day and warns when the folder answers
on the web.

### Backups in a bucket

Backups saved to S3 are uploaded without an ACL, so they are as private as the
bucket. Set a separate private **Backups bucket** in **Settings → Storage**; a
photo bucket is usually public, and a public bucket or a custom domain serves
every key in it. Give it no public access and no custom domain. Downloads use a
signed link that lasts 15 minutes and is never written into the page. After each
upload the site asks for the backup without signing; if the bucket answers, the
Backup page warns that anyone can read it.

Turn `OSC_DEBUG` **off** in production. Displayed errors leak file paths,
database structure and sometimes credentials to anyone who can trigger one.

## The admin panel

- **Use a real admin username.** Not `admin`, and not the site name.
- **Use a unique, long password**, from a password manager.
- **One account per person**, so the [activity log](/docs/use/backups-and-maintenance/#the-activity-log)
  attributes actions to someone.
- **Remove accounts when people leave.**
- **Sign out on a shared computer.** An admin stays signed in until the browser closes or for
  up to 8 hours after the last admin page, also when the server restarts or is updated in the
  first day after sign-in.
  "Remember me" makes that a year.

For a site where the admin panel has no reason to be publicly reachable, put it
behind an IP allow list, a VPN, or an identity proxy (a separate login wall in
front of the admin panel). Shopclass has an allow list built in.

### Allow the admin panel from your addresses only

List the addresses that may open `/oc-admin/` in `config.php`:

```php
define('OSC_ADMIN_IP_ALLOW', '203.0.113.7, 2001:db8::/32, 10.0.0.0/8');
```

Or set the `OSC_ADMIN_IP_ALLOW` environment variable to the same text (a value in
`config.php` wins). Entries are IPv4 or IPv6 addresses and CIDR ranges, separated
by commas or spaces. Any other address gets a plain 404 page, with no cookie set. A
wrong entry is left out; with `OSC_DEBUG` on, it is named in the PHP error log. If
every entry is wrong, only loopback gets in.

- It covers everything under `/oc-admin/`: sign-in, admin pages, AJAX and the
  upgrade screen. The public site, cron, `oc-cli.php` and the installer are not
  affected.
- It covers the `/oc-admin/` panel only. An admin who is already signed in keeps
  their admin abilities on the public site (editing or deleting listings) from any
  address, and admin API keys work from anywhere. Limit keys with their scopes.
- Loopback (`127.0.0.0/8` and `::1`) always gets in, so an SSH tunnel to the server works.
- The address checked is the visitor IP. Behind a proxy, set up the real client IP
  first (see [below](#behind-a-proxy-or-cloudflare)), or the list sees
  only the proxy. A proxy on the same server then arrives as `127.0.0.1`, so the
  list lets everyone in. `Tools → System info → Security` shows the list and warns
  about this.

**Locked yourself out?** Remove the line from `config.php` or unset the variable.
Or open an SSH tunnel and use the panel through it:
`ssh -L 8080:127.0.0.1:80 you@server`, then `http://localhost:8080/oc-admin/`.

### Lost the admin password?

Run `php oc-cli.php user:reset-password --user=<name>`: see the
[CLI reference](/docs/cli/).

## Login throttling and the real client IP

Failed logins are throttled per IP and per account by default: 20 attempts per
IP and 10 per account in a 15-minute window.

:::danger[Behind a proxy this needs configuring, or it protects nothing]
If your site sits behind Cloudflare, a tunnel, a load balancer or any reverse
proxy (a server in front of yours that passes requests through) and the real
client IP is not passed through, **every visitor arrives as the proxy**. The
per-IP limit then treats your entire audience as one person, and abuse reports
all key to the same address, and stored IPs and IP bans stop meaning anything.
:::

Set up the real client IP as shown in [Behind a proxy or Cloudflare](#behind-a-proxy-or-cloudflare).

Tune the limits in **Settings → Security → Sign-in**.

## Behind a proxy or Cloudflare

:::note[New in 7.2]
The visitor IP is read from forwarded headers only when the request comes from a proxy listed in `OSC_TRUSTED_PROXIES`.
:::

ShopClass takes the visitor IP from `REMOTE_ADDR`. It reads a forwarding header
only from a proxy you list, because any visitor can send one to fake an address.
`Tools → System info` warns when the address it sees looks like a proxy's.

There are two ways to fix it. Use one.

### List your proxies in config.php

```php
define('OSC_TRUSTED_PROXIES', 'cloudflare, 10.0.0.0/8');
```

Or set the `OSC_TRUSTED_PROXIES` environment variable to the same text (a value
in `config.php` wins). Entries are IPv4 or IPv6 addresses and CIDR ranges,
separated by commas or spaces. `cloudflare` stands for
[Cloudflare's published ranges](https://www.cloudflare.com/ips/). This works on
shared hosting.

- A request from a listed address is read through. The visitor IP is
  `CF-Connecting-IP` when the request comes from Cloudflare. Otherwise it is the
  rightmost address in `X-Forwarded-For` that is not listed; anything to its left
  was written by the visitor and is ignored.
- A request from any other address keeps `REMOTE_ADDR`, whatever headers it sends.
- List every proxy between the visitor and your server, for example Cloudflare and
  your load balancer. A hop you leave out is taken for the visitor.
- A wrong entry is left out; with `OSC_DEBUG` on, it is named in the PHP error log.

### Or fix it at the web server

Rewrite `REMOTE_ADDR` to the real client address, and only for connections that
actually come from your proxy.

**nginx** (the `ngx_http_realip_module`, built in on most distributions):

```nginx
# Only trust the header when the connection itself comes from the proxy.
set_real_ip_from 173.245.48.0/20;   # your proxy's / Cloudflare's IP range
real_ip_header    CF-Connecting-IP; # or X-Real-IP, X-Forwarded-For, ...
```

The container image does this for you: set `OSC_REAL_IP_HEADER` (and
`OSC_REAL_IP_TRUSTED` for the CIDR ranges) and it writes the block above; see
[Docker](/docs/deploy/docker/#putting-it-behind-tls).

**Apache** (`mod_remoteip`):

```apache
RemoteIPHeader CF-Connecting-IP
RemoteIPTrustedProxy 173.245.48.0/20
```

**Cloudflare**: use the `CF-Connecting-IP` header, and trust it only from
[Cloudflare's published IP ranges](https://www.cloudflare.com/ips/): list
every range in `set_real_ip_from` / `RemoteIPTrustedProxy`, not just one.

Whichever proxy you use, trust the narrowest set of peers that can actually
reach your server. A header anyone can send is worse than no header at all,
because it lets an attacker forge a different IP on every login attempt.

## Bots and abuse

Turn on a captcha (a check that tells a human from a bot) for publishing and
registration before the site is public, add a posting delay, and require
e-mail validation. See [spam and abuse](/docs/use/spam-and-abuse/).

## The database

- A dedicated user with privileges on **one** database. Never the MySQL root
  account.
- A strong, unique password.
- Not reachable from the internet: `localhost` or a private network only.

## Uploads

Uploaded images are user-controlled files. Make sure your web server will not
execute anything in the uploads directory: deny PHP execution under
`oc-content/uploads/` at the server level. A single file can be a valid image
and valid PHP at once (called a polyglot file). This is a real attack
technique, not a theoretical one.

If you have [offloaded uploads to S3](/docs/use/media-and-storage/), the bucket
should be public-read at most, never public-write.

## Backups are a security control

Ransomware and a bad `DELETE` look the same from the restore side. Keep offsite,
tested backups: see [backups](/docs/use/backups-and-maintenance/).

## Reporting a vulnerability

:::caution[Do not open a public issue for a security problem]
A public report is a disclosure: every unpatched site is exposed from the moment
you press submit.
:::

Follow the
[security policy](https://github.com/mindstellar/shopclass/blob/master/SECURITY.md),
which sets out how to report privately and which versions are supported.

## A hardening checklist

- [ ] Running the current release; plugins and themes current
- [ ] Unused plugins and themes removed
- [ ] HTTPS enforced, `WEB_PATH` set to the `https://` URL
- [ ] `config.php` not world-readable; no `777` anywhere
- [ ] `OSC_DEBUG` off; no log files or dumps in the web root
- [ ] PHP execution denied under `oc-content/uploads/`
- [ ] Admin username is not `admin`; one account per person
- [ ] Real client IP configured if behind a proxy
- [ ] Admin panel limited to your addresses with `OSC_ADMIN_IP_ALLOW`, if it has no reason to be public
- [ ] Captcha on publishing and registration
- [ ] Database user scoped to one database, not reachable publicly
- [ ] Offsite backups, and one of them restored successfully
- [ ] `OSC_DISABLE_WEB_RESTORE` set if restores should only happen from a shell ([backups](/docs/use/backups-and-maintenance/#turning-web-restore-off))
