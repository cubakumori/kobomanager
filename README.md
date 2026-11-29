# KoboManager

An intermediate layer between KoboToolbox accounts and a small group of users, letting
them view, edit and validate submissions without needing a KoboToolbox account.

- Changelog: [`CHANGELOG.md`](./CHANGELOG.md)
- Pending work and future ideas: [`ROADMAP.md`](./ROADMAP.md)
- Production deployment: [`DEPLOY.md`](./DEPLOY.md) — including how to run your own
  public **demo instance** (`DEMO_MODE`)
- Practical FAQs — the reasoning behind the app's less obvious features and how to
  interpret them (in Spanish): [`FAQs/`](./FAQs/README.md)

## Who it's for

KoboManager is aimed at organizations that need to give reviewers or field staff scoped
access to KoboToolbox submissions — view, edit and validate — **without spending Kobo
licenses/seats for every user and without exposing the API token**. The administrator
holds the Kobo credentials (stored encrypted); end users work through KoboManager with
per-form permissions — including multi-condition (AND/OR) row-level scoping and
column-level field hiding — and an internal review workflow synced with Kobo's
native validation status.

## Features

**Access & permissions**

- Your team signs in with app users — **no KoboToolbox account needed**, and the API
  token is never exposed to the browser (stored encrypted on the server). A **Test
  connection** button checks the server URL and token before saving an account.
- **Two-factor authentication (TOTP)**: any user can protect their account with an
  authenticator app (with single-use recovery codes), and a global policy can
  **require** it for admins or for everyone; admins can reset a user's 2FA from the
  Users page (lost phone).
- **Per-form submission retention** (data minimization): keep only the last N days in
  KoboManager's local cache — older submissions (and their local review history) are
  truly purged on every sync, reducing what a server seizure would take. KoboToolbox
  keeps the full archive, so widening the window brings the data back with a full sync.
- Per-form permissions (view / edit / validate / settings / sample). *Settings* lets a
  trusted user tune that form's team-breakdown fields and quality-control thresholds
  without being an admin; *Sample* additionally opens the sample-plan editor and is
  **hierarchical** (it implies *Settings*, enforced server-side).
- **Multi-condition row-level scoping** (AND/OR groups; `in`, `not in`, ranges, empty,
  and `has_any/all/none` for multi-selects) — each user sees only the rows that match.
- **Column-level permissions**: hide fields or mark them read-only, per user.

**Review**

- Internal **review workflow** (pending / approved / on hold / rejected), one-by-one or
  in batches, **synced both ways with Kobo's native validation status**: a decision made
  here is pushed to Kobo, and a change made directly in Kobo is pulled back on the next
  sync (Kobo wins on conflict).

**Sharing**

- **Public read-only links** — share a form without giving anyone an account, optionally
  with a password, an expiry date, and the same row/column scoping you apply to your
  team. Submission list, map, statistics, attachments, a **review summary**
  (aggregate review-status counts per team/enumerator — e.g. for a field coordinator
  without an account) and the **sample panel** (aggregate done/target compliance by
  team, with the same six presentation modes as the internal panel) are opt-in per
  link — a stats-only or sample-only link shows aggregates without exposing
  individual submissions. You can also **freeze a link to a subset** — only
  approved submissions, and/or specific teams — applied across every view it exposes.
  The public view shows the data's freshness ("data as of …").
- **Bulk link creation** — create one link per value of a single-choice (`select_one`)
  field in a single step (e.g. one link per province), each pinned to its value.

**Analysis**

- **Statistics**: totals, submissions per day/month, activity by hour and weekday
  (configurable timezone), 7/30-day trends, fill-in duration, distribution by review
  status and by question, **numeric-question summaries** (min/max/mean/median +
  histogram for `integer`/`decimal`/`range` questions), and a **most-skipped-questions**
  ranking. **Filterable** by **date range** (presets or custom from/to) and by review
  status (header cards) and by team (toggles on the team breakdown); the default review
  scope on open is configurable in *Settings* (all submissions or approved only). A
  **team → enumerator breakdown** (you pick the form's team and enumerator fields) adds
  volume, review mix, duration and completeness per team and per enumerator; an optional
  **team-grouping field** (a "meta-team": region, province…) adds a *Group teams* toggle
  that lifts the breakdown one level to **meta-team → teams**. When the team/enumerator
  field is **free text** (hand-typed initials), a per-form **normalization setting**
  merges spelling variants of the same person when grouping ("C. M. S." = "c m s";
  case, spaces and punctuation folded; enumerators merge **within their team** only),
  with an optional **alias table** for variants normalization can't join ("JLVH" →
  "JLHV") — applied consistently across Statistics, Quality control, Risk index and
  Sample; read-time only (submissions are never modified) and reversible.
- **Sample by team**: compares what's *received* against a *planned sample* — how many
  surveys each team must collect per value of a sampling `select_one` (e.g. age range).
  A panel shows done/target and % per team × value, highlights shortfall and over-sample,
  flags cells "out of plan", and projects a completion date per team at the current pace —
  with a **view-type selector** (linear bars, table, heat map, traffic light, grouped bars,
  summary doughnut; remembered per device), a **team-order selector** (target, % complete
  with the most behind first, done, review backlog, alphabetical; out-of-plan teams always
  last; also remembered per device) and an instance-wide **compliance palette**
  (classic, soft, colorblind-safe, or single-color where opacity encodes progress).
  The summary view adds aggregate stats under the doughnut: how many teams project to meet
  their target at the current pace, a progress-state breakdown (complete / in progress /
  behind / not started), best and worst team, and plan cells covered.
  You count either approved-only or approved-and-pending submissions — switchable on the
  fly from the panel itself (a transient toggle that never touches the plan setting) — and
  secondary fields (sex, race…) show their observed distribution. The plan is edited on its own page
  (gated by the hierarchical *Sample* permission) as a team × value matrix — per-team
  quick fill with even/proportional distribution (hideable: shortcuts are typing aids,
  not methodology — the sampling design is made outside the app), a clear-targets button —
  and keeps a history of changes across the campaign. Respects each user's row scoping
  (a team lead sees their own team). With a team-grouping field set, a **Group teams**
  toggle rolls the whole panel up by **meta-team** (presentation only — the plan stays per
  team; each team is assigned to the dominant value seen in its submissions), and the
  settings screen offers assisted detection: **Detect meta-teams** ranks candidate fields
  by how consistently each team maps to a single value, and **Detect issues** lists the
  teams split across several values as a data-quality warning.
- **Quality control**: flags interviews outside the form's admissible thresholds — too
  **short** or too **long**, per enumerator **overlapping** in time (real concurrency with
  the previous interview, a fabrication signal, told apart from the usually benign
  **overlap with a long record** — a form left open through a power cut that engulfs the
  surveys done meanwhile, with a link to the culprit)
  or with a suspiciously **short gap** between consecutive interviews, **duplicate** answers
  (identical content across submissions, with per-form sensitivity) and **fixed GPS** (the
  same exact point repeated by one enumerator) — grouped by team → enumerator with a
  drill-down to each offending submission, plus a **weekly trend** of the non-admissible
  rate. Per-form thresholds (with a one-click **suggestion** from the form's real p5/p95
  durations), a configurable review-status scope (by default only pending / on-hold
  submissions are reported; a toggle on the page — and its export — switches to *all*
  without touching the global setting, and the choice is **remembered per device**),
  and a one-click batch **"put the N
  non-admissible on hold"** over the normal review flow — like its symmetric counterpart,
  it only ever touches **pending** submissions: already-reviewed offenders (visible under
  the *all* scope) are never bulk-reverted. The same decisions also exist **per team**
  (two small buttons on each team block): *put on hold* keeps the pending-only rule,
  while *reject* additionally includes the team's **on-hold** offenders — parking them
  for calm review and then dispatching the batch is the intended flow — and still never
  touches approved/rejected ones. That counterpart, **"approve the N
  admissible"** (the pending submissions that pass *every* automatic threshold), is an
  opt-in shortcut (a global *"approve admissible in bulk"* setting places it on the
  submissions table, the QC page, both, or nowhere): approving is terminal, so it
  additionally excludes high-risk enumerators when the risk index is active. A companion **review-status summary** breaks down
  approved / pending / on-hold / rejected counts (and %) by team and enumerator. With a
  team-grouping field set, a card on the same page surfaces **team ↔ meta-team
  mismatches** (teams whose submissions point to more than one meta-team — a mistyped
  team code, since the meta-team is picked from a dropdown and is the reliable side) and
  **resolves them**: the team is corrected trusting the meta-team, with an **enumerator
  tie-break** (which team of that meta-team does the submission's enumerator belong to,
  folded with the normalization/alias setting). Five per-form modes — from best
  approximation to case-by-case confirmation (where the rare inverse fix, correcting the
  meta-team, is also offered); always triggered manually, automatic modes always show the
  batch summary before writing, and every correction goes through the real edit flow
  (written back to Kobo, audited, edit permission required). The
  flagged drill-down is **downloadable** (CSV or `.xlsx`) to take to the field-team meeting.
- **Risk index** (fabrication / "curbstoning" detection, opt-in per form): a heuristic
  index that aggregates **peer-relative** signals — answer similarity (*percentmatch*),
  skips/"don't know", straight-lining, answer distribution vs. peers and vs. the team
  pool, digit preference (Benford), productivity, GPS clustering and the **quality-control
  flag rate** (how much more of their work gets flagged than their peers', counting only
  the clean flags: short, real consecutive overlap, duplicate) — to **prioritise who
  to back-check**. Never an opaque score: every enumerator expands into its components
  with the real value, the team median and a plain-language explanation. It is a signal
  to prioritise verifications, **not proof**, and needs volume. Like quality control, the
  page carries a transient **scope toggle** (pending/on-hold vs. all, remembered per
  device): a form whose submissions are mostly already reviewed can still be scored over
  all of them.
- **Review comments panel**: all of a form's review comments (made in the app or imported
  from Kobo) on one page, grouped by team → enumerator, with date, status, author, text and
  a direct link to each submission — so you can see what's been commented without opening
  submissions one by one. Filter by status or comment text.
- **Map** of submission geopoints.

**Data**

- **Human-readable labels** from the XLSForm (codes → text, multilingual).
- **Attachments** (photo / audio / video / file) served through an authenticated proxy.
- **Search** and **advanced filters** — both persisted per form/device, alongside the
  sort, review-status and "admissible only" filters, so a reload or a trip to a
  submission and back keeps the view exactly as you left it.
- **Export to Excel (.xlsx) or CSV** — pick scope (all / approved only) and format in a
  dialog; honors each user's row/column scoping. The native `.xlsx` (no dependencies)
  gives real columns, sidestepping the CSV delimiter issue in European-locale Excel.
- **Submission editing** that writes back to Kobo.

**Operation**

- Bilingual UI (Spanish / English), light/dark theme, installable **PWA** with offline
  reads, **new-submission alerts** by email and **Web Push** (per-form frequency: daily,
  hourly or every sync; row-scoped, count-only), per-user **favorites** in "My forms"
  (star + filter, with the account/type/favorites view persisted server-side per user), a
  built-in **demo mode**, a one-command **CLI installer**, in-app **database backup &
  restore** (full or settings-only, no shell needed), and fully **themable** colors (below).

## Repository layout

The frontend lives at the repo root (same as in deployment); the backend in `/api`.

```
/            Vue 3 + Vite (SPA): index.html, src/, public/, vite.config.js
/api         PHP 8 backend (REST API)
/db          SQL schema (001 = all tables, 002 = settings defaults)
```

On deployment, the `dist/` build goes to the server root and `/api` is uploaded
as-is (see [`DEPLOY.md`](./DEPLOY.md)).

## Requirements

- PHP 8.1+ with the `sodium` and `pdo_mysql` extensions
- MySQL / MariaDB
- Node.js 22.12+ and npm (the build itself runs on 20.19+, but the dev runner and the tests need 22.12+)

## Getting started (development)

### 1. Database

```bash
mysql -e "CREATE DATABASE IF NOT EXISTS kobomanager CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
# Apply all schema files in order (they ARE the full schema — no incremental migrations)
for f in db/*.sql; do mysql kobomanager < "$f"; done
# The schema creates no user — add the first admin (needed to sign in):
#   php api/cli/create_user.php admin@example.org 'StrongPassword' 'Admin Name' admin
# …or let the installer do schema + first admin in one go (after filling api/config.php):
#   php api/cli/install.php
```

> In this repo `api/config.php` already exists with development keys. Do **not** commit
> that file (it's in `.gitignore`). For a fresh environment:
>
> ```bash
> cp api/config.example.php api/config.php   # then fill in the values
> php -r 'echo sodium_bin2hex(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));'   # CONFIG_TOKEN_KEY
> php -r 'echo bin2hex(random_bytes(32));'                                         # JWT_SECRET
> ```

### 2. Run the app (single command)

```bash
npm install
npm run dev
```

This starts **both at once** (via `concurrently`):

- **api** → `php -S 127.0.0.1:8787 api/index.php` (backend)
- **web** → `vite` at http://localhost:5173 (proxies `/api` → backend)

Open http://localhost:5173. The dashboard shows the result of `/api/v1/health`.

Standalone scripts if needed: `npm run dev:api`, `npm run dev:web`, `npm run build`.

> A `predev` step frees ports `8787`/`5173` automatically before starting (so a leftover
> server doesn't cause *"Address already in use"*), and `prepreview` does the same for
> `4173` before `npm run preview` (the production build, where the PWA service worker is
> testable). They use `lsof`/`kill` (macOS/Linux); on Windows, remove them or stop the
> previous process manually.

### 3. Create the first administrator

Creating users via the API requires being authenticated as an admin, so the first
admin is created from the CLI:

```bash
php api/cli/create_user.php <email> <password> <name> admin
```

## Theming (colors)

Brand colors are centralized as theme tokens in [`src/style.css`](./src/style.css), so
recoloring the whole app means editing one place — no find-and-replace across components.

Three semantic color scales drive the UI (Tailwind v4 `@theme`):

- **`primary`** — actions, links, buttons, focus rings (default: blue).
- **`accent`** — brand/secondary color: *My forms* cards and a form's table header
  (default: emerald green).
- **`success`** — success/approved states: *Saved ✓* messages, approved badges, the
  *approved* and *with location* chart slices (default: Tailwind `green`). It's a separate
  token from `accent` (also green) so "success" never gets tied to the brand color, and it's
  themable like the others.

### Dark mode

A **light / dark / auto** switch (header icon + a selector in *My profile*; "auto" follows
`prefers-color-scheme`, persists per device, and always wins over the site default — which
admins set in *Settings*). Dark mode only remaps the **neutral** colors (`white` + the
`slate` scale) under the `.dark` class in `src/style.css`, so brand and semantic tokens are
untouched and it composes freely with the alternate themes below.

### Change the default colors

Edit the `primary` / `accent` / `success` scales (50–900) inside the `@theme { … }` block in
`src/style.css`, then rebuild (`npm run build`). The utility classes (`bg-primary-600`,
`text-accent-700`, `ring-success-200`, …) resolve to these CSS variables automatically. Chart
colors set in JS read the same variables via `getComputedStyle`.

### Switch to a bundled alternate theme

`src/style.css` also ships two ready-made palettes as classes: **`theme-teal`**
(teal + amber) and **`theme-violet`** (violet + emerald). Activate one by adding the class
to the `<html>` element in [`index.html`](./index.html):

```html
<html lang="es" class="theme-teal">
```

…or at runtime: `document.documentElement.classList.add('theme-violet')`. With no class,
the default blue/green theme applies. To add your own, copy one of those classes and change
the values.

## Tests (backend)

Backend tests use **PHPUnit** (the only dev dependency — the runtime stays
dependency-free). They run against a **separate** database so your dev data is untouched.
Two layers: unit/DB tests (transaction-per-test) and **HTTP integration tests**
(`api/tests/http/`) that boot the real API in an ephemeral `php -S` server plus a Kobo
stub and make real HTTP requests. Both run with `composer test`.

```bash
# 1. One-time: create the test database and load the schema
mysql -e "CREATE DATABASE kobomanager_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
for f in db/*.sql; do mysql kobomanager_test < "$f"; done
# (grant your DB user access to kobomanager_test if it isn't the socket/admin user)

# 2. Install PHPUnit and run the suite
cd api
composer install
composer test         # or: ./vendor/bin/phpunit
composer analyse      # static analysis (PHPStan)
```

Each test runs inside a transaction that is rolled back, so the test DB stays clean.
Connection settings default to `kobomanager_test` on `127.0.0.1` and can be overridden
with `TEST_DB_*` environment variables (see `api/tests/bootstrap.php`). Current coverage:
auth/permissions and the JWT session lifecycle (including the sliding session and absolute
cap, and rejection of non-HS256 tokens), rate limiting (per-IP and bucketed), settings,
token encryption **and key rotation**, the geo parser, derived metrics, attachment
classification, the submission-search projection/clause (incl. the visible-fields variant),
row scoping, column-level permissions (`FieldScope`), share-link
resolution/tickets/attachment access, the stats/quality/risk computations, sample
monitoring (plan compliance, review context and the meta-team roll-up) and the
meta-team detection heuristics, TOTP against the official RFC vectors, submission
retention (purge + window-aware reconciliation), plus notifications/Web Push,
backup/demo-seed and the schema self-check. The HTTP layer adds end-to-end coverage of
login/JWT/logout/rate-limit, the two-step TOTP login (enrolment, recovery codes, policy
and admin reset), CSRF, password reset, single + batch review, list/detail/
export with scoping and field hiding, submission editing (against the Kobo stub),
per-form settings validation, the sample-plan editor, favorites/preferences,
notifications and the demo-mode lockdown.
A **column-permission contract test** sweeps every route looking for hidden-field data, so
new endpoints are covered automatically. The frontend has its own unit tests (Vitest):
`npm test` from the project root.

**Continuous integration** (GitHub Actions, no Docker) runs lint + static analysis, the
frontend tests + build, a production-dependency audit and the full PHPUnit suite against MariaDB — see `.github/workflows/ci.yml`.

## Offline / PWA

KoboManager is a **progressive web app**: it can be installed from the browser ("Install
app") and tolerates poor connectivity. The app shell is precached (it opens instantly even
without network) and API reads are cached with a network-first strategy — anything already
viewed (lists, details, stats) can be re-read offline or while the server is unreachable,
with a visible "offline" notice. Writes (editing, reviewing, syncing) require a connection.
On logout the cached data is wiped from the device; the strategy lives in
[`src/sw.js`](./src/sw.js).

## Languages

The interface is available in **Spanish** and **English**. The admin sets the default
language in *Settings*; each user can override it in their profile.

## Status

First complete functional version. See [`CHANGELOG.md`](./CHANGELOG.md) for what's shipped
and [`ROADMAP.md`](./ROADMAP.md) for what's pending.

## Contributing

See [`ARCHITECTURE.md`](./ARCHITECTURE.md) for the design overview and
[`CONTRIBUTING.md`](./CONTRIBUTING.md) for conventions and how to get set up.

Found a security issue? Please report it privately — see [`SECURITY.md`](./SECURITY.md).

---

## Support this project

If you've found this **KoboManager** app useful, please consider supporting me:

[![PayPal](https://img.shields.io/badge/PayPal-Donar-blue?style=for-the-badge&logo=paypal)](https://paypal.me/ernestortiz)

[![Ko-fi](https://img.shields.io/badge/BUY_ME_A-KO_FI-darkseagreen?style=for-the-badge&logo=ko-fi)](https://ko-fi.com/kumoricuba)

---

## License

Licensed under the **GNU Affero General Public License v3.0 or later** (AGPL-3.0-or-later) —
see [`LICENSE`](./LICENSE). In short: you may use, study, modify and redistribute it, but if
you run a modified version as a network service you must offer your users its source code.
The copyright holder may also offer the software under separate commercial terms.

## Disclaimer

KoboManager is an independent open-source project and is **not affiliated with, endorsed
by, or sponsored by** [KoboToolbox](https://www.kobotoolbox.org) or Rakuten Kobo.
"KoboToolbox" and "Kobo" are trademarks of their respective owners.

Copyright (C) 2026 Ernesto Ortiz and KoboManager contributors.
