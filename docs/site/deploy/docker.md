---
title: Docker & the production image
description: "Run ShopClass from the published container image: environment configuration, persistent volumes, and how core and packages update differently."
sidebar:
  order: 1
---

ShopClass publishes a self-contained image: Nginx (the web server), PHP-FPM
(the process that runs the PHP code), the background job worker and Supervisor
(the tool that keeps them running), all in one container, with the Storefront theme baked in. It
provisions itself on first boot.

```bash
docker pull ghcr.io/mindstellar/shopclass:latest
```

Tags are published per release, with `:latest` tracking the newest **stable**
release. The published image runs **PHP 8.5**. The same tag works on amd64 (Intel
and AMD) and arm64 (64-bit ARM) servers; Docker picks the right one.

To check that an image comes from the ShopClass repository, use the
[GitHub CLI](https://cli.github.com/), signed in to any GitHub account. Images from
7.3 on are signed:

```bash
gh attestation verify oci://ghcr.io/mindstellar/shopclass:latest --repo mindstellar/shopclass
```

Each image also carries the list of its packages (SBOM):
`docker buildx imagetools inspect ghcr.io/mindstellar/shopclass:latest --format '{{ json .SBOM }}'`.

To build the image from a clone instead, run `composer install --no-dev` and
`npm ci && npm run build` first, then `docker build`. Otherwise use the published image.

## One-command install

On a Linux server, one command sets up a site with its own database. If Docker is
missing, it offers to install it with Docker's official script:

```bash
curl -fsSL https://github.com/mindstellar/shopclass/releases/latest/download/install.sh | sh
```

It asks for a domain and an admin e-mail, writes a stack into `./shopclass`, starts
it, and prints the admin password. With a domain, the site gets a free HTTPS
certificate, see [built-in HTTPS](#built-in-https). The domain must point at the
server, and ports 80 and 443 must be open. It can also send `www.` to the bare
domain, or the other way round.

To skip the questions:

```bash
curl -fsSL https://github.com/mindstellar/shopclass/releases/latest/download/install.sh \
  | sh -s -- --domain=shop.example.com --email=you@example.com --yes
```

Run `sh install.sh --help` for every option. To read the script before you run it,
download it, check it against `install.sh.sha256` on the same release, then run it.

**Upgrade:** run the command again in the same place. It moves the stack to the new
release, and keeps `.env` and the passwords in it. Settings such as mail (`SMTP_*`)
are in `shopclass/.env`; after you change them, run `docker compose up -d` in that
folder.

## Bringing it up

`docker-compose.prod.yml` in the repository brings up the image with a database:

```bash
docker compose -f docker-compose.prod.yml up -d
```

It comes up **already installed** at `http://localhost:8080`, admin at
`/oc-admin/`. There is no installer to click through: the container installs
itself from the environment when it first starts.

## Configuration

Everything is set from environment variables:

| Variable | Purpose |
|---|---|
| `DB_HOST` / `DB_NAME` / `DB_USER` / `DB_PASSWORD` | Database connection |
| `OSC_DB_PERSISTENT` | Set to `1` so each PHP worker keeps its database connection between pages instead of opening one per page. Make sure the database allows one connection per worker. Outside Docker, `define('OSC_DB_PERSISTENT', true);` in `config.php` does the same |
| `OSC_DEBUG` / `OSC_DEBUG_LOG` | Set to `1` to show PHP errors on screen (`OSC_DEBUG`) or write them to `oc-content/debug.log` (`OSC_DEBUG_LOG`, which turns debug on too): see [debugging PHP errors](/docs/developers/debug-php-errors/). The image blocks `*.log` files in its nginx config |
| `WEB_PATH` | The site's public base URL |
| `OSC_CLI_URL` | The site's address for `oc-cli.php`, when `WEB_PATH` is left unset so web pages keep the address they were opened on. Also the address e-mail links use in that case. Use the exact address visitors use |
| `OSC_ADMIN_USER` / `OSC_ADMIN_EMAIL` / `OSC_ADMIN_PASSWORD` | The first admin account. Leave the password unset and a strong one is generated and printed to the logs |
| `OSC_SITE_TITLE` | Site title at provisioning time |
| `OSC_SITE_TYPE` | `classifieds` (default) or `shop`, at provisioning time. `shop` also downloads the Aisle theme and the default shop plugins, and needs internet |
| `OSC_COUNTRY` | Two-letter code, such as `US`, of the country whose places to add at provisioning time. A shop needs one before buyers can enter a delivery address |
| `OSC_SAMPLE_DATA` | Set to `1` to add the sample listings and custom fields at provisioning time. Remove them later under **Listings** |
| `OSC_IGNORE_CONFIG_FILE` | Set to `1` so the image configures itself from the environment rather than a `config.php` |
| `OSC_DISABLE_WEB_RESTORE` | Set to `1` to turn off restoring backups from the admin. Backups still work: see [backups](/docs/use/backups-and-maintenance/#turning-web-restore-off) |
| `OSC_DISABLE_PACKAGE_INSTALLS` | Set to `1` to turn off installing and updating plugins and themes from the admin market and `oc-cli.php market:*` |
| `OSC_ADMIN_IP_ALLOW` | Addresses and CIDR ranges, split by commas or spaces, that may open `/oc-admin/`; any other address gets a 404. Unset is off. Set `OSC_REAL_IP_HEADER` too when behind a proxy: see [the admin allow list](/docs/deploy/security/#allow-the-admin-panel-from-your-addresses-only) |
| `OSC_REAL_IP_HEADER` / `OSC_REAL_IP_TRUSTED` | The header carrying the real client IP behind a proxy, e.g. `X-Real-IP` or `CF-Connecting-IP`, and the address ranges to trust it from (in CIDR notation, e.g. `172.16.0.0/12`): see [putting it behind TLS](#putting-it-behind-tls) |
| `OSC_TRUSTED_PROXIES` | The other way to get the real client IP: the proxies, in CIDR notation or `cloudflare`, whose `X-Forwarded-For` / `CF-Connecting-IP` the app reads. Use this or `OSC_REAL_IP_HEADER`: see [behind a proxy or Cloudflare](/docs/deploy/security/#behind-a-proxy-or-cloudflare) |
| `OSC_CACHE` / `OSC_CACHE_HOST` / `OSC_CACHE_PORT` | [Object cache](/docs/configure/cache/); for Redis also `OSC_CACHE_PASSWORD`, `OSC_CACHE_USERNAME` and `OSC_CACHE_DB` |
| `OSC_CACHE_PREFIX` | Optional text put before every cache key, for a Redis server whose user may only touch [one prefix](/docs/configure/cache/#a-host-that-allows-one-key-prefix). Live messages use it too |
| `OSC_CACHE_LOCAL` | `1` by default in the image: each PHP worker keeps a [copy of the cached values](/docs/configure/cache/#a-copy-in-each-php-worker) for up to 15 seconds. Set to `0` to turn it off |
| `OSC_MICROCACHE` | Set to `1` to cache public pages in nginx: see [page caching](/docs/configure/page-cache/). The image already carries the purge module (lets a cached page be removed early), so the nginx Cache plugin works with nothing further to configure |
| `OSC_PAGE_CACHE_PURGE_URL` | Where core sends one `PURGE` to clear the whole cache after a theme, settings or plugin change. When `OSC_MICROCACHE` is on it defaults to `http://127.0.0.1:8089/` (a server that listens only inside the container), also for `docker exec`, cron and the job worker. Set it only to override that |
| `OSC_LIVE` | `nchan` by default in the image: new messages are streamed to the browser (see [Live messages](#live-messages)). Set to `off` to turn it off. Unset outside the image |
| `OSC_LIVE_PUBLISH_URL` | Where core posts a note. Defaults to `http://127.0.0.1:8090/live/pub/`, a server that listens only inside the container. Set it only to override that |
| `OSC_LIVE_SUBSCRIBE_URL` | The address browsers open for the stream. Defaults to `/live/sub/`. Set it only to override that |
| `OSC_RATE_LIMIT` / `OSC_RATE_LIMIT_BURST` | Requests per second per client IP, e.g. `10r/s`. Unset is off |
| `OSC_FPM_MAX_CHILDREN` | How many pages PHP builds at once. Unset is three per CPU, at least 5, and no more than the container's memory holds at about 64 MB each |
| `OSC_TLS_DOMAIN` / `OSC_TLS_REDIRECT_FROM` / `OSC_TLS_EMAIL` | [Built-in HTTPS](#built-in-https): the domain, other names to send to it (comma-separated), and the e-mail for expiry notices (default `OSC_ADMIN_EMAIL`) |

With no `WEB_PATH`, the address is taken from the request's `Host` header, which a visitor can fake. E-mail links then use `OSC_CLI_URL`. With neither set, mails with a secret link (password reset, e-mail change, account and listing activation) are not sent and a warning is logged; other mails still go out.

For a real deployment: point `DB_HOST` at a managed database, set `WEB_PATH` to
the public URL, set a strong admin password, and
[offload uploads to S3](/docs/use/media-and-storage/) so more than one instance
can run.

## Volumes

These paths must survive a redeploy:

| Path | Holds |
|---|---|
| `oc-content` | Everything below that has no volume of its own, such as downloaded languages |
| `oc-content/uploads` | Listing photos |
| `oc-content/downloads` | Files served by download-type plugins |
| `oc-content/plugins` | Plugins installed through the market |
| `oc-content/themes` | Themes installed through the market |

The last two matter more than they look. Without them, a package installed from
the admin lives in the container's writable layer and is discarded on the next
redeploy.

The other four volumes sit inside the `oc-content` volume and keep their data. A
language downloaded before the `oc-content` volume existed is lost on the first
redeploy; download it again in Settings › Languages.
On each start the image also refreshes the language files it ships, such as `en_US`,
unless the site changed them.

:::caution[Upgrading from an image released before the plugin/theme volumes existed]
Copy `oc-content/plugins` and `oc-content/themes` out of the running container
**before** you redeploy. Those directories used to live in the writable layer;
the new volumes are seeded from the image, so packages from the old container
are not carried across and cannot be recovered once it is gone. Reinstall them
afterwards. Zip installs are unaffected.
:::

## Live messages

The image carries [nchan](https://nchan.io), an nginx module, and streams new on-site messages to the browser. A note holds ids only, never message text. When the object cache is Valkey or Redis, nchan shares notes through it, so more than one instance works. Set `OSC_LIVE=off` to turn it off.

If nchan is off or its stream fails, nothing breaks: pages check for new messages every 15 seconds while the tab is open, the same as on shared hosting. While the stream is open, pages still check once a minute, so a lost note delays a message by a minute at most. System info → Server shows the mode and the last publish. The same stream carries "typing" and "Seen" notes; with it off, those are not shown.

## Web push

Nothing to configure. The worker loop sends browser notifications for new messages in about 15 seconds. Switch them on in Users → Settings; the site must be on HTTPS (`OSC_TLS_DOMAIN` does that).

## Core and packages update differently

This is the part that surprises people.

**Core ships baked into the image.** A core update is a redeploy with a newer
image tag. The container migrates its own schema on start, and the in-app core
updater is switched off (`OSC_DISABLE_SELF_UPDATE=1`), otherwise it would write
over itself, only to lose the write on the next redeploy.

**Plugins and themes live in volumes.** A package installed or updated through
the admin market, or through `oc-cli.php market:install` / `market:update`,
survives a redeploy.

On every start, the entrypoint (the script the container runs on startup)
compares the volume against the packages baked into the new image: it installs
any that are missing and refreshes any the image ships a newer version of,
**without ever touching a package installed through the market**. It treats the
language files the image ships the same way, and keeps any the site changed. You can run
that step yourself:

```bash
docker compose exec app php oc-cli.php package:reconcile
```

## Edge builds

`:edge` is built from the `develop` branch: the next release, before it is
released. It is rebuilt each night when `develop` has a new commit that passed
its tests, and sometimes in between. There is no zip and no GitHub release for
it, and the in-app updater stays off.

Its version is the develop version plus the build time in UTC, for example
`6.4.0.202610030200` or `6.4.0.rc6.202610022159`. **Tools → System info** and
`php oc-cli.php version` show it with the commit, for example
`6.4.0.202610030200 (edge, a65dcfe)`.

To switch, set the image to `ghcr.io/mindstellar/shopclass:edge` and redeploy.
To update, pull `:edge` again and redeploy; the database upgrade runs on start.

:::caution
There is no way back from edge to stable on the same database. Edge runs
migrations a stable release may not have yet. Use it on a test copy only.
:::

## Running commands

Every [CLI command](/docs/cli/) works inside the container:

```bash
docker compose exec app php oc-cli.php doctor
docker compose exec app php oc-cli.php cron
docker compose exec app php oc-cli.php user:reset-password --user=admin
```

## Cron in a container

The container runs background jobs for you (`oc-cli.php jobs:work --listen`), so
do not add a `jobs:work` line. With the Valkey service that `docker-compose.prod.yml`
and the one-command installer add, a job starts the moment it is queued; without
it, within five seconds.

The same worker runs the scheduled tasks (alerts, cleanup, the sitemap) when they
are due, so the container needs no cron line either.

## Built-in HTTPS

For a single server, the image can serve HTTPS itself. Set the domain, publish
ports 80 and 443, and keep the certificate on a volume:

```yaml
services:
  app:
    ports:
      - "80:80"
      - "443:443"
    environment:
      WEB_PATH: https://example.com/
      OSC_TLS_DOMAIN: example.com
      OSC_TLS_REDIRECT_FROM: www.example.com
    volumes:
      - tls:/var/lib/shopclass-tls
```

On first start the site answers on port 80 while [acme.sh](https://github.com/acmesh-official/acme.sh)
gets a Let's Encrypt certificate. Then port 80 sends visitors to HTTPS, and
`OSC_TLS_REDIRECT_FROM` names are sent to the domain. The certificate renews by
itself 30 days before it runs out. If a redirect name does not point at the server
yet, the domain still gets HTTPS and the log says which name failed. Follow it with
`docker compose logs -f app | grep tls:`.

Without the `tls` volume, every new container asks for a new certificate, and Let's
Encrypt limits how many you can get in a week.

## Putting it behind TLS

With more than one instance, or a proxy you already run, leave `OSC_TLS_DOMAIN`
unset. The image then speaks plain HTTP on port 80 and sits behind something that
terminates TLS. Terminate on the host with nginx, and let certbot own the
certificate.

Start by taking the container off the public interface, so the only way in is
through the proxy:

```yaml
services:
  app:
    ports:
      - "127.0.0.1:8080:80"   # loopback only
```

Then a server block on the host. This is the plain-HTTP form: certbot rewrites
it in the next step:

```nginx
server {
    listen 80;
    server_name example.com;

    # Must be at least as large as the app's own limit, or uploads fail at the
    # proxy with a 413 before ShopClass ever sees them.
    client_max_body_size 108M;

    location / {
        proxy_pass http://127.0.0.1:8080;
        proxy_set_header Host              $host;
        proxy_set_header X-Real-IP         $remote_addr;
        proxy_set_header X-Forwarded-For   $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
    }
}
```

Then get the certificate:

```bash
certbot --nginx -d example.com
```

That obtains it, rewrites the block to listen on 443, and adds the redirect from
port 80.

### How renewal is handled

**Nothing about renewal touches the container.** The certificate lives on the
host, the host's nginx is what serves it, and certbot's nginx installer reloads
that nginx after a successful renewal. There is no mounted certificate, no
deploy hook to write, and no container restart in the loop. That is the main
reason to terminate here rather than inside the image.

Installing certbot from your distribution's package (or snap) also installs the
renewal job, so this is already running:

```bash
systemctl list-timers | grep certbot     # twice-daily check
certbot renew --dry-run                  # prove the whole path works
```

`certbot renew` does nothing until a certificate is within 30 days of expiry, so
running it often is free and expected. Two things keep it working:

- **Leave port 80 open on the host.** The HTTP-01 challenge (Let's Encrypt's way
  of confirming you control the domain) arrives there. The redirect certbot adds
  is fine, since Let's Encrypt follows it, but a firewall that drops :80 entirely
  will fail every renewal, silently, until the certificate expires.
- **Do not hand-edit the `managed by Certbot` lines** in the server block. That
  is how certbot finds what to update.

Run the dry run once after setup. If it passes, renewal is genuinely unattended.

### What the app needs to be told

TLS is invisible to ShopClass unless these are set:

| Setting | Value |
|---|---|
| `WEB_PATH` | `https://example.com/`: the app builds every URL and cookie path from this |
| `OSC_REAL_IP_HEADER` | `X-Real-IP`, matching the `proxy_set_header` above |
| `OSC_REAL_IP_TRUSTED` | `172.16.0.0/12`: see below |

`X-Forwarded-Proto` is what makes the app treat the request as secure: it sets
`HTTPS=on` for PHP, so `osc_is_ssl()` is true and the login cookie is issued with
the `Secure` flag. Without it, a visitor on HTTPS gets cookies that are not
marked secure, and the app generates `http://` links.

`OSC_REAL_IP_TRUSTED` is the one people get wrong. When the host proxies into a
published port, the container does not see `127.0.0.1`. It sees the Docker
bridge gateway (the address Docker's internal network uses to reach the host),
something like `172.19.0.1`. Trusting loopback there restores nothing, and every
visitor arrives as the gateway, which collapses login throttling and abuse-report
keying onto a single identity. `172.16.0.0/12` covers Docker's default pools;
narrow it to your own gateway with `docker network inspect`.

### Other terminators

An ALB (a cloud load balancer), a Kubernetes ingress (the routing rules for a
Kubernetes cluster), Cloudflare or a managed platform all work the same way:
the contract is the three settings above plus a proxy that sends
`X-Forwarded-Proto`. Only the certificate's owner changes. See
[security](/docs/deploy/security/) and the
[caching contract](/docs/developers/caching/).

### Compression and browser caching

nginx compresses pages, CSS, JavaScript, JSON and SVG with gzip. Browsers keep CSS and JavaScript
for an hour and images and fonts for a week; a URL with `?v=` changes with its file and keeps for a
year. A static file that does not exist still reaches PHP, so a plugin can answer it.

### With page caching on

Nothing changes. The container's cache key does not include the scheme, so the
nginx Cache plugin's purge endpoint stays `http://127.0.0.1/purge`, with or without
built-in HTTPS. The
plugin's host list is the **public** hostname, because that is the `Host`
visitors send and therefore what the cache is keyed on. See
[page caching](/docs/configure/page-cache/).

The `/purge` address is allowed only from `127.0.0.1` and `::1`. With
`OSC_REAL_IP_HEADER` set, nginx takes the client address from the header it
names for anyone in `OSC_REAL_IP_TRUSTED`. The default trusts every address, so
anyone who can reach the container directly can put `127.0.0.1` in that header
and purge pages. Narrow `OSC_REAL_IP_TRUSTED` to your proxy whenever the
container's port is reachable from outside. The whole-cache purge does not have
this problem: its server listens only on the container's loopback (port 8089)
and ignores that header.

## Running more than one instance

Two things have to be true before a second instance is safe:

1. **Uploads are offloaded to S3**, otherwise each instance has its own photos.
2. **The object cache is memcached or Redis, not APCu**: APCu lives inside one PHP
   process, so two instances never see the same cache.

Each instance runs its own job worker and scheduled tasks. That is safe: one worker
claims each job, and one instance claims each scheduled run.

## Local development

For working on ShopClass itself there is a separate development stack (PHP-FPM,
MariaDB, Nginx, Valkey, Mailhog and phpMyAdmin) in `docker-compose.dev.yml`.
See the [developer documentation](/docs/developers/).
