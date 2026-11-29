# Deployment — KoboManager

Deploy to a VPS or shared hosting with **Apache + PHP 8.1+ + MySQL/MariaDB**.

## 1. Server requirements

- PHP 8.1+ with the `sodium`, `pdo_mysql` and `curl` extensions.
- MySQL 5.7+ / MariaDB 10.4+.
- Apache with `mod_rewrite` (or Nginx with the equivalent rules — see §6).
- HTTPS (Let's Encrypt). **Required**: the session cookie is `Secure`.

## 2. Layout on the server

### Domain or subdomain (not a subfolder)

KoboManager must be served from the **root of an origin** — a domain
(`https://kobomanager.example`) or a subdomain (`https://demo.example.org`). Both use the
exact procedure in this guide; only the DNS record, the vhost
`DocumentRoot`/`server_name`, the HTTPS certificate and the values of
`APP_URL` / `CORS_ALLOWED_ORIGINS` (§5) differ.

A **subfolder** (`https://example.org/km/`) is **not supported**: the SPA build, the
router, the API client (`/api/v1/...`) and the PWA service-worker scope all assume the
site root. Neither config constant rescues it:

- `CORS_ALLOWED_ORIGINS` takes *origins* (`scheme://host[:port]`) — **no path** — so it
  literally cannot say "under `/km`".
- `APP_URL` would *form* email links like `…/km/reset-password`, but they wouldn't
  resolve (the SPA isn't built with `base=/km` and the API lives at the root). The value
  looks right while the site stays broken.

If you only have one domain, use a subdomain — also cleaner to move or retire later.

### File tree

The compiled frontend goes in the public root, the backend under `/api`:

```
/public_html            (or /var/www/html)
  index.html            ← Vue build (dist/)
  assets/               ← Vue build (dist/assets), content-hashed
  sw.js, registerSW.js, manifest.webmanifest   ← PWA
  .htaccess             ← SPA rewrite, shipped inside dist/ (Apache; §6)
  /api                  ← PHP backend (pruned — no vendor/, tests/, composer.*; see §3 Option B)
    config.php          ← create on the server, NOT committed (§5)
    .htaccess
    index.php, lib/, v1/, cron/, cli/
```

> **PWA:** the build ships a service worker (`sw.js`) that precaches the app shell and
> caches API GETs so the app survives flaky connections. It must be served with
> `Cache-Control: no-cache` so updates roll out promptly — the shipped root `.htaccess`
> does this on Apache; on Nginx add the `location = /sw.js` block from §6. Everything
> under `assets/` is content-hashed and safe to cache hard.

## 3. Build and upload

Two ways to get the files that go on the server.

### Option A — deploy-ready zip (recommended)

```bash
npm install
npm run package        # → release/kobomanager-<version>.zip
```

The zip already contains the exact server layout of §2: the `dist/` contents at the
root, a **pruned** `api/` (no `vendor/`, `tests/`, `phpunit.xml`, `composer.*`, and
**never** your `config.php`), and `db/`. Unzip it and upload the contents of the
resulting `kobomanager-<version>/` folder to the public root. *(Tagged releases on
GitHub attach this same zip automatically — see §3.1.)* Then continue with §4–§5.

### Option B — build and copy by hand

Build locally:

```bash
npm install
npm run build          # generates dist/
```

Upload:

1. **Contents of `dist/`** → the public root (`index.html`, `assets/`, `sw.js`,
   manifest, and the root **`.htaccess`**). Dotfiles are easy to miss when copying —
   verify with `ls -a` (without `.htaccess`, internal routes 404 on reload; §6).
2. **`api/`** → under the public root. Skip the dev-only baggage (`vendor/`, `tests/`,
   `.phpunit.cache/`, `phpunit.xml`, `composer.json`/`composer.lock`): the runtime has
   **no** PHP dependencies. Uploading them anyway is harmless (the `api/.htaccess`
   blocks them) — just dead weight.
3. **`db/`** → only if you'll apply the schema *on the server* (§4). The app never reads
   it at runtime; deletable afterwards. Skip it if you pipe the SQL over SSH instead.

> Never upload `node_modules/`, `src/`, or your dev `api/config.php`.

### 3.1 Automating the zip (optional CI)

`npm run package` is the single source of truth for the build. A GitHub Actions
workflow (`.github/workflows/release.yml`) runs that same command and, **on a `v*`
tag push**, attaches the resulting zip to the GitHub Release (it can also be run
manually, uploading the zip as a run artifact). It does **not** run on normal pushes,
so it stays inert until you tag a version. Enable it by adding the workflow file;
disable it by removing it. Either way, local `npm run package` keeps working.

## 4. Database

Create an empty database and a dedicated MySQL user with privileges only on it.

**Installer (recommended).** With `api/config.php` filled in (§5) and `db/` uploaded, one
command checks requirements, applies the schema and creates the first admin:

```bash
php api/cli/install.php
# or non-interactively:
php api/cli/install.php --admin admin@yourdomain.com 'StrongPassword' 'Admin Name'
```

Re-running is safe (an installed schema is left untouched). If you **already applied the
schema by hand** (below), the installer detects it and just creates the admin — `db/`
need not even be present. `--clean` removes the no-longer-needed `db/` afterwards.

**Manual schema.** `db/*.sql` is the complete schema, applied **once, in filename
order**, to an empty database (no incremental migrations). On the server:

```bash
mysql -e "CREATE DATABASE kobomanager CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
for f in db/*.sql; do mysql kobomanager < "$f"; done
```

…or from your machine over SSH, without uploading `db/`:

```bash
ssh user@server 'mysql -e "CREATE DATABASE kobomanager CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"'
for f in db/*.sql; do ssh user@server mysql kobomanager < "$f"; done
```

Then create the first admin with the installer (it'll skip the schema) or directly:

```bash
php api/cli/create_user.php admin@yourdomain.com 'StrongPassword' 'Admin Name' admin
```

## 5. Configuration (`api/config.php`)

Copy `api/config.example.php` to `api/config.php` and set it for **production**:

```php
define('DB_HOST', '127.0.0.1');
define('DB_NAME', 'kobomanager');
define('DB_USER', 'kobomanager');
define('DB_PASS', '••••••');

// Generate once. Rotating CONFIG_TOKEN_KEY is supported (§12); changing JWT_SECRET
// logs everyone out.
define('CONFIG_TOKEN_KEY',     '<64 hex>'); // php -r 'echo sodium_bin2hex(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));'
define('CONFIG_TOKEN_KEY_NEW', '');         // only during key rotation (§12); empty otherwise
define('JWT_SECRET',           '<64 hex>'); // php -r 'echo bin2hex(random_bytes(32));'

// Sliding session: renews on activity (idle TTL) up to an absolute cap, then re-login.
define('JWT_TTL',               8 * 60 * 60);      // max idle time
define('SESSION_ABSOLUTE_TTL',  7 * 24 * 60 * 60); // max lifetime since login
define('SESSION_REFRESH_THRESHOLD', JWT_TTL / 2);  // renew the cookie below this

define('COOKIE_SECURE', true);          // ← true in production (HTTPS)
define('TRUSTED_PROXIES', []);          // reverse proxy IPs/CIDRs (see note below); [] = none
define('APP_ENV', 'prod');              // hides error details

// APP_URL is used ONLY for absolute links emailed out of the app (password reset, daily
// summary). A wrong value doesn't break browsing — it breaks those links.
define('APP_URL', 'https://yourdomain.com');

// CORS_ALLOWED_ORIGINS: your public HTTPS origin(s). See the CSRF/CORS note below.
define('CORS_ALLOWED_ORIGINS', ['https://yourdomain.com']);

define('RESEND_API_KEY', 're_••••••');  // email (§8); leave '' to disable
define('MAIL_FROM', 'KoboManager <noreply@yourdomain.com>');

// Web Push (§8, optional): generate with `php api/cli/vapid_keys.php`; leave '' to disable.
define('VAPID_PUBLIC_KEY',  '');
define('VAPID_PRIVATE_KEY', '');            // secret
define('VAPID_SUBJECT',     '');            // 'mailto:you@yourdomain.com'; '' falls back to APP_URL

define('APP_TIMEZONE', 'America/Havana');  // stats hour/weekday in local time (IANA; default 'UTC')
define('APP_TIMEZONE_LABEL', 'La Habana'); // UI label; '' falls back to the IANA id

// Public links shown on the landing / "Support" page. Empty = the link/button is
// hidden (a fresh clone shows no dead buttons and no one else's donation accounts).
define('REPO_URL',          'https://github.com/you/kobomanager');
define('DONATE_PAYPAL_URL', '');  // e.g. 'https://paypal.me/you'
define('DONATE_KOFI_URL',   '');  // e.g. 'https://ko-fi.com/you'

// Optional — public demo (DEMO_MODE, DEMO_RESET_MINUTES, DEMO_LOGIN_ADMIN/VIEWER,
// DEMO_SEED_PATH): see DEMO.md.
```

> **Behind a reverse proxy (Cloudflare, an nginx/Apache TLS terminator, the hosting's
> own proxy)?** Add its IP(s) or CIDR range(s) to `TRUSTED_PROXIES`, e.g.
> `define('TRUSTED_PROXIES', ['127.0.0.1', '10.0.0.0/8']);` (Cloudflare publishes its
> ranges). Without it PHP sees the proxy's IP for every visitor: the per-IP limits
> (5 failed logins/min, share-link unlock, public throttle) apply to your whole
> organisation at once, the audit log records the proxy, and HSTS is skipped because the
> request looks like plain HTTP. With the list set, `X-Forwarded-For` / `X-Forwarded-Proto`
> are honoured **only** from those addresses. `/health` (admin block) warns when a
> forwarded request arrives from an undeclared proxy.

> The public "Support" page and the homepage's closing call-to-action can also be
> turned off from **Settings** (`support_page_enabled` / `landing_cta_enabled`, both on
> by default) — handy when self-hosting for internal use only.

> **Keep `CONFIG_TOKEN_KEY` safe.** If it's lost or changed, the encrypted Kobo tokens
> can no longer be decrypted.

> **CSRF / CORS.** State-changing requests (POST/PUT/DELETE) are rejected unless their
> `Origin`/`Referer` matches an allowed origin — `CORS_ALLOWED_ORIGINS` plus the server's
> own host. In a single-domain install (frontend and `/api` on the same origin) the
> browser never does CORS and this works out of the box; the list still matters as part
> of the CSRF check, so set it to your **public HTTPS origin**. Served from several
> hostnames (e.g. with and without `www`)? Add each one.

## 6. SPA rewrite (`.htaccess`) and Nginx

The build **ships** the root `.htaccess` inside `dist/` (source: `public/.htaccess`), so
on Apache there's nothing to create — just confirm the dotfile got copied (§3). Without
it the landing loads but reloading any internal route (e.g. `/dashboard`) 404s, and SW
updates lag. For reference, in case you edit it:

```apache
<IfModule mod_rewrite.c>
  RewriteEngine On
  RewriteRule ^api/ - [L]                  # leave /api alone (own .htaccess)
  RewriteCond %{REQUEST_FILENAME} !-f
  RewriteCond %{REQUEST_FILENAME} !-d
  RewriteRule ^ index.html [L]             # otherwise serve the SPA
</IfModule>

<IfModule mod_headers.c>
  <Files "sw.js">
    Header set Cache-Control "no-cache"    # SW must revalidate; assets/ are hashed
  </Files>

  # Security headers for the SPA document (the API sets its own in api/v1/index.php).
  Header set X-Content-Type-Options "nosniff"
  Header set Referrer-Policy "no-referrer"
  Header set X-Frame-Options "DENY"
  # HSTS on HTTPS responses only. No includeSubDomains on purpose: your instance
  # may live on an apex whose other subdomains you don't control.
  Header set Strict-Transport-Security "max-age=31536000" env=HTTPS
  # CSP only on text/html (the SPA) — never on /assets, the JSON API, or the
  # attachment proxy's own CSP. script-src carries the HASH of the inline theme
  # <script> in index.html; if you edit that script, recompute it (the command is
  # in public/.htaccess) or dark mode will break the CSP.
  Header set Content-Security-Policy "default-src 'self'; script-src 'self' 'sha256-nS2wamlqdrnjlfj1B+BpaG9K5aXijY/Kz6SQsvM0Le8='; style-src 'self' 'unsafe-inline'; img-src 'self' data: https://*.tile.openstreetmap.org; font-src 'self'; connect-src 'self'; manifest-src 'self'; worker-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'; object-src 'none'" "expr=%{CONTENT_TYPE} =~ m#text/html#"
</IfModule>
```

This headers block ships inside `dist/.htaccess` (copied from `public/.htaccess`), so on
Apache it is already in place after a build. The `/api/.htaccess` ships with the repo
(routes through `index.php`, blocks `config.php` and the internal `lib/`, `cron/`, `cli/`,
`tests/`, `vendor/`).

### Nginx (no `.htaccess`)

`.htaccess` is Apache-only. On Nginx replicate the same two protections — SPA fallback to
`index.html`, every `/api/v1/...` through the front controller, and **block direct access
to internal code and config**:

```nginx
location / {
    try_files $uri $uri/ /index.html;

    # Security headers for the SPA document (the API sets its own in PHP).
    add_header X-Content-Type-Options "nosniff" always;
    add_header Referrer-Policy "no-referrer" always;
    add_header X-Frame-Options "DENY" always;
    # HSTS (serve only over HTTPS; drop the header if this block also answers HTTP).
    add_header Strict-Transport-Security "max-age=31536000" always;
    # CSP for the SPA. script-src carries the hash of the inline theme <script>
    # in index.html — recompute it (command in public/.htaccess) if you edit it.
    add_header Content-Security-Policy "default-src 'self'; script-src 'self' 'sha256-nS2wamlqdrnjlfj1B+BpaG9K5aXijY/Kz6SQsvM0Le8='; style-src 'self' 'unsafe-inline'; img-src 'self' data: https://*.tile.openstreetmap.org; font-src 'self'; connect-src 'self'; manifest-src 'self'; worker-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'; object-src 'none'" always;
}

location = /sw.js { add_header Cache-Control "no-cache"; }   # PWA: revalidate promptly

location /api/ {
    location ~ ^/api/(lib|cron|cli|tests|vendor)/ { deny all; }
    location ~ ^/api/config.*\.php$            { deny all; }
    # Endpoint scripts only run through the front controller (index.php: CSRF,
    # security headers, schema check, router). Requested by file name they would
    # otherwise be executed directly by the nested `\.php$` block below.
    location ~ ^/api/v1/.*\.php$               { deny all; }

    try_files $uri /api/index.php$is_args$args;

    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;   # adjust to your PHP-FPM socket
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    }
}
```

> Without the `deny` blocks, Nginx serves `api/lib/*.php` and `api/config.php` as plain
> text. Verify after deploy: `curl https://yourdomain.com/api/config.php` must **not**
> return the file (expect 403/404), and `…/api/lib/DB.php` likewise;
> `…/api/v1/health.php` must also be 403/404 while `…/api/v1/health` answers.

## 7. Cron jobs

```cron
*/15 * * * *  php /path/api/cron/sync_submissions.php   # Kobo submissions → cache (+ email alerts)
0    7 * * *  php /path/api/cron/daily_summary.php       # daily email summary
```

The sync cron also delivers the **near-immediate alerts** (per-user "hourly" /
"every sync" frequencies, since 1.29.0; by email and — since 1.30.0 — Web Push, §8)
right after each pass — no extra cron entry needed, but the alert latency is your sync
cadence: with `*/15` an "every sync" alert arrives within ~15 minutes of the submission
reaching Kobo.

(A **demo instance** adds a third cron, the periodic DB reset — see §13 / [DEMO.md](DEMO.md).)

**No cron available?** Users can always refresh a form by hand ("Update"/"Resync"), and
since 1.28.0 the admin can enable **"Sync on login"** (Settings → Sync): after each sign-in
the app refreshes, in the background, the user's visible forms that are more than 10 minutes
stale. It's a freshness safety net, not a replacement — email summaries and truly idle
periods still need the cron, so schedule it whenever the hosting allows.

Both run only from the CLI (they reject web requests), so trigger them with the **PHP
CLI binary on the file path** — not a URL/`wget`/`curl` job (that would hit the web
front controller and get a 403). On panels like cPanel/DirectAdmin, cron jobs are
**account-wide**, not per-domain/subdomain: there is no subdomain to pick — just point
the command at the script's absolute path (e.g. `/usr/local/bin/php
/home/<user>/domains/<domain>/public_html/api/cron/daily_summary.php`). Email
notifications (daily summary and near-immediate alerts) need `RESEND_API_KEY` and
`MAIL_FROM` (§8), and only report what's already in the cache — so keep
`sync_submissions.php` scheduled too, or there's nothing new to send.

**Cron output / notifications.** Cron mails the command's output to the account on
**every** run, which gets noisy (especially the 15-min sync). Append a redirection to
control it — pick by how much you want to hear from it:

```cron
… daily_summary.php                          # (no redirection) emails you every run — verbose, but you see everything
… daily_summary.php >/dev/null               # discards normal output, still emails on errors (stderr) — recommended
… daily_summary.php >/dev/null 2>&1           # fully silent — no mail even on failure
… daily_summary.php >> /home/<user>/km-cron.log 2>&1   # append everything to a log you check on demand
```

Tip: run with no redirection at first to confirm it works (and pass a date —
`daily_summary.php 2026-06-23` — to summarize a specific day), then switch to
`>/dev/null` once it's stable. Cron uses the **server timezone**, independent of
`APP_TIMEZONE` (which only affects how stats are displayed).

## 8. Email (Resend)

KoboManager sends email through the **Resend HTTP API** (`api/lib/Mailer.php`) — no SDK,
no SMTP server/port. Email powers:

- the **new-submission alerts** (daily summary, hourly, or every-sync — per-user
  frequency; cron, §7),
- **password recovery** (when enabled), and
- the **contact form** on the public `/apoyar` page (sends to `CONTACT_TO`; messages are
  also stored in `contact_messages`, so nothing is lost if delivery fails — admins read
  them at `/admin/messages`).

Setup:

1. Create an account at [resend.com](https://resend.com) and generate an **API key**.
2. **Verify your sending domain** (DNS records); until then delivery is limited/blocked.
3. In `api/config.php`:
   ```php
   define('RESEND_API_KEY', 're_••••••');
   define('MAIL_FROM', 'KoboManager <noreply@yourdomain.com>'); // at the verified domain
   define('CONTACT_TO', 'contact@yourdomain.com');              // inbox for /apoyar
   ```

If `RESEND_API_KEY` is empty, sending is **skipped gracefully** (logged, no error) — the
app keeps working but email-dependent features don't send. Handy for staging.

> The secret lives only in `config.php` — never in the database or exposed to the frontend.

### Web Push (optional)

Since 1.30.0 the near-immediate alerts can also arrive as **system notifications** (Web
Push over the PWA) — no extra service or dependency: the protocol is implemented in
`api/lib/WebPush.php` and delivery rides the same sync cron. To enable it:

1. Generate the VAPID key pair **once**: `php api/cli/vapid_keys.php`. It only prints the
   three constants (no file or DB is touched).
2. Paste them into `api/config.php` (`VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY`,
   `VAPID_SUBJECT` — your `mailto:` contact; empty falls back to `APP_URL`). The private
   key is a secret: don't version it.
3. Serve the app over **HTTPS** — browsers refuse push on plain HTTP.
4. **Make sure the sync cron (§7) is scheduled.** This is the step most easily missed:
   push is **not** sent when a device subscribes — it's delivered by
   `cron/sync_submissions.php` at the end of each pass, so with no cron running **nothing
   is ever pushed**. The alert latency is your sync cadence.
5. Each user opts in **per device** from their profile ("Push notifications"), granting the
   browser permission.
6. Each user also picks a **live frequency** for the form(s) they care about (the
   *Notifications* page): push only fires for **"hourly"** or **"every sync"**. Subscribing
   a device is necessary but **not sufficient** — with the frequency at "off" nothing
   arrives, and **"daily summary" is email-only** (it rides a separate cron,
   `daily_summary.php`, not Web Push).

Requirements and caveats: on iPhone/iPad the PWA must be **installed to the home screen**
(iOS 16.4+); changing the VAPID keys later invalidates every existing subscription (each
device must re-enable). With the constants empty the feature is simply absent from the UI.
Works independently of Resend — push and email are separate channels sharing the same
per-user frequency.

## 9. Post-deployment checks

- `https://yourdomain.com/api/v1/health` → `status: ok` (php, sodium, pdo_mysql, database).
- Sign in with your admin; the cookie must travel as `Secure` + `HttpOnly`.
- Add a real Kobo account and click **Sync** under *Forms*.
- Run `sync_submissions.php` manually once and check `submissions_cache`.
- The internal review status is synced with Kobo's native **validation status** (push on
  review, pull on every sync). For the **push** to work, the connected account's API token
  must have the **Validate Submissions** permission on the form:
  - **Forms the account owns** → automatic (the owner has every permission). Nothing to do.
  - **Forms shared with the account** → the *owner* must grant it in KoboToolbox: open the
    project → **Settings → Sharing** → on the row of the shared-with user, enable
    **Validate Submissions** → save. (It sits next to *View* / *Edit submissions*.)
  - If it's missing, a review attempt fails with **`KOBO_VALIDATE_FORBIDDEN`** ("the Kobo
    account isn't allowed to validate submissions on this form") and nothing is saved — the
    token itself is fine, only that permission is absent. The **pull** (reading the status
    Kobo already has) needs no special permission.

## 10. Subsequent updates

1. Build the artifact. **Recommended: `npm run package`** (as in §3, Option A) — it's the
   fastest and most precise path: one command produces `release/kobomanager-<version>.zip`
   with the exact server layout and the pruned `api/` (no `vendor/`, `tests/`, and **never**
   your `config.php`). *(Or `npm run build` and copy `dist/` + `api/` by hand — §3, Option B.)*
2. Upload replacing the **contents of `dist/`** (`index.html`, `assets/`, `sw.js`, manifest,
   and the root `.htaccess` if it changed) and the `api/` folder — **without touching
   `config.php`** (the zip never includes it).
3. **Schema changes — always run the migrator after uploading new code:**

   ```
   php api/cli/migrate.php
   ```

   It's idempotent: it adds only the columns the new code expects and that your DB is
   missing (nothing if you're already up to date), and never touches data. `php
   api/cli/doctor.php` reports the same without changing anything (exit 1 if behind). This
   is the safe path — skipping it means new code over an old DB fails with errors, and
   admins see a red **"Database out of date"** banner in the app telling them to run it.

   **No shell access (phpMyAdmin / Adminer)?** You can't run the CLI, so instead apply the
   per-version `ALTER`s by hand: each version's **«Nota de actualización (esquema)»** in
   `CHANGELOG.md` lists the exact statements — paste them into the SQL tab, skipping any
   column your DB already has (MySQL errors harmlessly on an existing one). The admin banner
   names the missing columns too. Alternatively, recreate the DB from `db/*.sql` and re-sync
   from Kobo. (Schema changes ship only as edits to the canonical `CREATE TABLE`s in
   `db/001_schema.sql`; there are no migration files.)

   **Beyond the migrator.** Some versions ship a one-off step that is *not* a schema
   change — it appears in that version's **«Nota de actualización»** in `CHANGELOG.md`
   (e.g. 1.27.1 asks to run `php api/cli/fix_field_filters.php` once, after the next sync
   re-normalizes the form schemas). When jumping several versions at once, skim the
   upgrade notes of each version you skipped.
4. PWA: the **first** load after an update still serves the previous version from the SW
   precache (the new one activates in the background) — reload once before judging.

## 11. Backups

Two things need backing up; **everything else is in git** and rebuilds with
`npm run build` + re-uploading `api/`.

1. **Database** (`kobomanager`) — users, permissions, Kobo accounts (encrypted tokens),
   submissions cache, settings, audit log, share links.
2. **`api/config.php`** — the only secret outside git: `CONFIG_TOKEN_KEY` (without it the
   encrypted tokens are unrecoverable), `JWT_SECRET`, the DB password, the Resend key.
   Keep a copy separate from the DB dump.

No uploaded files on disk: attachments are streamed from Kobo on demand, never stored
locally.

**From the app (no shell needed): Settings → Database.** *Backup* downloads an
app-generated, data-only SQL snapshot (full instance, or settings-only to replicate the
configuration elsewhere; sessions, login attempts and password-reset tokens are never
included), and *Restore* uploads one back — validated before touching anything and
applied in a single transaction (a mid-restore failure rolls back). Restoring uploads
is capped by PHP's `upload_max_filesize`/`post_max_size` (often 2–8 MB by default —
raise them in `php.ini` or the hosting panel if your backup is bigger). The Kobo tokens
inside a backup are only decryptable by an instance with the **same
`CONFIG_TOKEN_KEY`**, hence point 2 above. For *scheduled* backups, use the cron below
(or download from the app on your own cadence).

**Nightly dump (cron), 14-day retention:**

```cron
30 3 * * *  mysqldump --single-transaction --quick kobomanager | gzip > /var/backups/km/km-$(date +\%F).sql.gz && find /var/backups/km -name 'km-*.sql.gz' -mtime +14 -delete
```

(Put the password in `~/.my.cnf` (a `[mysqldump]` block), not on the command line.
`--single-transaction` gives a consistent dump without locking InnoDB.)

**Restore:**

```bash
gunzip < km-2026-01-31.sql.gz | mysql kobomanager
# then put back api/config.php (same CONFIG_TOKEN_KEY as when the tokens were encrypted)
```

> Test a restore into a scratch database now and then — a backup you've never restored is
> a guess, not a backup.

## 12. Rotating `CONFIG_TOKEN_KEY`

`CONFIG_TOKEN_KEY` encrypts the Kobo API tokens (`kobo_accounts.api_token`, libSodium).
The CLI rotates it without losing the tokens, re-encrypting every account from the **old**
key to a **new** one in a single transaction.

1. **Back up** the database and `api/config.php` first (§11).
2. Generate the new key:
   ```bash
   php -r 'echo sodium_bin2hex(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));'
   ```
3. In `api/config.php` keep `CONFIG_TOKEN_KEY` as the **current (old)** key and set
   `CONFIG_TOKEN_KEY_NEW` to the **new** key.
4. Dry run (reads + verifies, writes nothing):
   ```bash
   php api/cli/rotate_token_key.php --dry-run
   ```
5. Rotate for real (transactional; rolls back on any error):
   ```bash
   php api/cli/rotate_token_key.php
   ```
6. **Promote** the new key: set `CONFIG_TOKEN_KEY` to the new key and `CONFIG_TOKEN_KEY_NEW`
   back to `''`.
7. Verify: open *Kobo accounts* and **Sync** (forces a decrypt with the new key), or check
   `/api/v1/health`.

**Rollback.** If something looks wrong *before* step 6 (config still on the old key), the
DB is already on the new key — finish step 6 to match them. To go back to the old key,
swap the two keys (`CONFIG_TOKEN_KEY` = new, `CONFIG_TOKEN_KEY_NEW` = old), run the CLI
again, then promote the old key. Last resort: restore the DB + `config.php` from step 1.

## 13. Running a demo instance

KoboManager ships a built-in **demo mode** for running a public sandbox — a throwaway
instance where visitors log in with shared credentials and click around real features
without breaking anything or reading your secrets.

It's a specialized deployment with its own runbook (what the flag blocks, setup order,
seeding synthetic submissions, the reset cron, hardening). See **[DEMO.md](DEMO.md)**.
