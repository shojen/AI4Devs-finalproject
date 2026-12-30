# Architecture Overview

## Table of Contents

- [What this application is](#what-this-application-is)
- [Request lifecycle](#request-lifecycle)
- [Runtime dependencies](#runtime-dependencies)
- [Cross-cutting concerns](#cross-cutting-concerns)
- [Deployment note](#deployment-note)
- [Where things live](#where-things-live)

## What this application is

`arospe` (Composer package `laravel/livewire-starter-kit`) is a Laravel 13 + Livewire 4 monolith built on the official Laravel Livewire starter kit. There is no separate frontend SPA and no REST API yet — Livewire components render server-driven UI directly.

Two concerns are layered on top of the starter kit baseline:

- **Authentication** via `laravel/fortify` (registration, login, password reset, email verification, 2FA, passkeys). See [Authentication](authentication.md).
- **Authorization** via `spatie/laravel-permission` (roles & permissions): two seeded roles, a 49-permission catalog, the `role`/`permission`/`role_or_permission` middleware aliases registered in [`bootstrap/app.php`](../../bootstrap/app.php), a `Gate::before` Super Admin bypass installed by `AppServiceProvider`, three permission-gated module routes (`users.index`, `roles.index`, `sales-regions.index`) and **four** policies (`UserPolicy`, `RolePolicy`, `SalesRegionPolicy`, `MediaPolicy` — the fourth defends a component with no route at all, see below), plus — as of task 0008 — the `Super Admin` role's own immutability/invisibility invariants on `App\Models\Role`. See [Authorization](authorization.md).

**The domain layer has started.** `app/Models/` holds four classes and they are three different kinds of thing: `User` (Epic 1's domain model), `SalesRegion` and `Media` (tasks 0016 and 0019 — the first two Epic 2 domain models), and `Role`, which is not a domain model at all but a `spatie/laravel-permission` subclass carrying the Super Admin role's invariants (see [Authorization](authorization/super-admin.md#the-super-admin-roles-invariants)). The layering the rest of the app follows was established around `User` and is now on its fourth area: single-purpose invokable **domain actions** — [`app/Actions/Users/`](../../app/Actions/Users), [`app/Actions/Roles/`](../../app/Actions/Roles), [`app/Actions/SalesRegions/`](../../app/Actions/SalesRegions), [`app/Actions/Media/`](../../app/Actions/Media) — that own the write logic and authorize their own operation, with Livewire components and controllers as thin callers, and a **policy** per model deciding who may invoke them.

**One entry point does not start at a route, and it is the first.** `App\Livewire\Media\Gallery` (story 0019) is a **modal** that Products and Blog will embed rather than a page ([PRD §2.3](../PRD/PRD.md)), so it has no route, no `can:` middleware and no sidebar entry — it is reached only over Livewire's own `/livewire/update` endpoint after some *other* page renders it. That is a **shorter** path through the diagram below, not a new one: it simply enters at the `Livewire 4 components` node instead of at `Routes`, and every layer after that is unchanged. The consequence is an authorization one and is documented as such — with no route middleware in front of it, the component's own `Gate::authorize()` calls are the entire perimeter (see [Authorization](authorization/policies-sales-media-categories.md#mediapolicy--the-fourth-policy-and-the-first-behind-no-route-at-all)). This document will grow a `architecture/<module>.md` file per module as the domain layer gets big enough to need one; nothing yet does.

## Request lifecycle

```mermaid
flowchart LR
    Browser["Browser"]

    subgraph Laravel["Laravel 13 app"]
        Routes["routes/web.php\n+ one file per area\n(settings, users, roles, sales-regions)"]
        Livewire["Livewire 4 components\napp/Livewire/**"]
        Controllers["Domain controllers\napp/Http/Controllers/**"]
        Gate["Gate + policies\napp/Policies/**"]
        StepUp["Step-up guard\napp/Actions/Auth/EnsureRecentPasswordConfirmation.php"]
        Fortify["Fortify actions\napp/Actions/Fortify/**"]
        Actions["Domain actions\napp/Actions/{Users,Roles,SalesRegions}/**"]
        Models["Eloquent models\napp/Models/**"]
    end

    DB[("MySQL\nmysql:8.4 (compose.yaml)")]
    Queue[("database queue\njobs table")]
    Session[("database sessions\nsessions table")]
    Cache[("database cache\ncache table")]
    Mail["Mail (log driver)"]

    Browser -->|"HTTP GET/POST"| Routes
    Routes -->|"Route::livewire(...)"| Livewire
    Routes -->|"signed link"| Controllers
    Livewire -->|"Gate::authorize(...)"| Gate
    Livewire -->|"delegates create/reset/2FA"| Fortify
    Livewire -->|"delegates domain writes"| Actions
    Livewire -->|"privileged write: after Gate"| StepUp
    Actions -->|"privileged write: after Gate"| StepUp
    StepUp --> Session
    Controllers --> Actions
    Fortify --> Models
    Actions --> Models
    Livewire --> Models
    Models --> DB
    Gate --> DB
    Livewire --> Session
    Livewire --> Cache
    Fortify -.->|"email verification, password reset"| Mail
    Actions -.->|"invitation, pending-email link"| Mail
    Laravel -.->|"queued jobs"| Queue
```

- Web entry points are declared in [`routes/web.php`](../../routes/web.php), which itself holds only `home` and `dashboard` and `require`s one file per functional area — [`routes/settings.php`](../../routes/settings.php), [`routes/users.php`](../../routes/users.php), [`routes/roles.php`](../../routes/roles.php) and [`routes/sales-regions.php`](../../routes/sales-regions.php); there is no `routes/api.php` in this app yet.
- **A Livewire action is a second entry point that skips most route middleware.** `POST /livewire/update` does not re-run the component's route middleware except for an allow-listed subset, which is why `users.index` gates with `can:` (on the allow-list) rather than `permission:` (not), and why the component re-authorizes through the Gate on every mutating method rather than trusting the route. See [security/livewire-authorization.md](../security/livewire-authorization.md).
- **Since task 0015a, five privileged Users writes pass a third check after the Gate.** `App\Actions\Auth\EnsureRecentPasswordConfirmation` reads the session for a password confirmation no older than `config('auth.password_timeout')` and refuses with a 423 (or, on the dashboard path, a redirect to `password.confirm`). It answers a question neither middleware nor a policy asks — *is the person at the keyboard still the account holder* — and it is an in-method check for the same allow-list reason as the bullet above: `password.confirm` does not follow a component to `/livewire/update`. See [authorization.md](authorization/step-up-and-refusal-logging.md#step-up-authentication--the-third-layer).
- Fortify-owned routes (login, register, password reset, 2FA challenge, `.well-known/passkey-endpoints`) are registered by the `FortifyServiceProvider` from `config/fortify.php`, not by hand-written controllers.
- Session, cache, and queue all use the `database` driver (`SESSION_DRIVER`, `CACHE_STORE`, `QUEUE_CONNECTION` in `.env`), backed by the `sessions`, `cache`, and `jobs` tables created in `database/migrations/0001_01_01_000000_create_users_table.php` and `0001_01_01_000001_create_cache_table.php` / `0001_01_01_000002_create_jobs_table.php`.
- `MAIL_MAILER=log` in `.env` — outgoing mail (email verification, password reset) is written to the log, not actually delivered, in this environment.
- **Since story 0066, a locale-resolution step runs in the `web` middleware group on every request**, appended after the existing site-password gate (`EnsureSitePasswordIsProvided`, prepended — see above). `App\Http\Middleware\SetUiLocale` resolves the authenticated user's stored `ui_locale` — falling back to `App\Models\LocaleSetting::defaultUiLocale()` for a guest, a user who never chose, or a stale/unsupported stored value — into `App::setLocale()`. It runs on the initial `GET` and on every Livewire `/livewire/update` round-trip alike, since both go through the `web` group. See [Authentication](authentication.md) for how the same preference also decides a user's notification language.

## Runtime dependencies

| Concern | Driver (from `.env`) |
| --- | --- |
| Database | `mysql` |
| Session | `database` |
| Cache | `database` |
| Queue | `database` |
| Broadcasting | `log` |
| Mail | `log` |

No external services (S3, Redis, third-party APIs) are configured in this environment. When one is added, add it to this table and to the flowchart above.

## Cross-cutting concerns

Documented once, linked everywhere else — do not duplicate these explanations in other files:

- **Authentication, 2FA, passkeys** → [architecture/authentication.md](authentication.md)
- **Roles & permissions** → [architecture/authorization.md](authorization.md)
- **Database schema** → [database/schema.md](../database/schema.md)
- **Route/component contracts** → [api/routes.md](../api/routes.md)
- **Security rules from audits** → [security/README.md](../security/README.md)

## Deployment note

`php artisan db:seed --class=RolePermissionSeeder` is a **required** step on every deploy, not a developer convenience: `RolePermissionSeeder` is the only source of the roles and permissions the app authorizes against. Prefer that targeted form over a bare `db:seed` — see [authorization.md](authorization/overview-catalog-seeding.md#seeding).

**The scheduler needs a cron entry on the server — a required one-time setup step, not a per-deploy step (story 0064).** The app's scheduled jobs (today only `blog:publish-scheduled-posts`, every minute) run only if something calls Laravel's scheduler every minute. Do **not** add one cron line per command; add exactly one for the whole scheduler, as the user that runs the app (inside the container when the app runs in one):

```cron
* * * * * cd /path/to/arospe && php artisan schedule:run >> /dev/null 2>&1
```

Check it with `php artisan schedule:list`, which must show `* * * * * php artisan blog:publish-scheduled-posts`. **Nothing in the app detects a missing cron:** posts scheduled for the future simply never go live, with no error anywhere, so it is the first thing to check when someone reports that scheduling "does not work". Queued notifications need a `queue:work` process, because `QUEUE_CONNECTION=database`: story 0104's invoice e-mail is the first, and without a worker its delivery rows stay `queued`. Schedule `queue:prune-failed` and never use `MAIL_MAILER=log` in production; see [operations and known limitations](../api/invoices.md#operations-and-known-limitations).

**Invoice PDF rendering needs a headless Chrome on every host that renders — web and any queue worker (story 0102).** Rendering (`RenderInvoicePdf`, the download route, the queued invoice e-mail attachment of story 0104) runs spatie/laravel-pdf's Browsershot driver, which shells out to Node and puppeteer's Chrome. Required on the host:

- **Node 22 or newer** and npm, reachable at the paths in `LARAVEL_PDF_NODE_BINARY` / `LARAVEL_PDF_NPM_BINARY` when not on `PATH`.
- **puppeteer and its browser.** `puppeteer` is a **`devDependency`** in `package.json`, so a production `npm ci --omit=dev` installs **no renderer**: install it there deliberately, run `npx puppeteer browsers install chrome-headless-shell` after every puppeteer upgrade, and keep puppeteer current, because Chromium security patches arrive only through it. Point `LARAVEL_PDF_CHROME_PATH` / `LARAVEL_PDF_NODE_MODULES_PATH` at them when they are not in the defaults.
- **A private temp directory.** `LARAVEL_PDF_TEMP_PATH` defaults to `storage/app/private/pdf-temp` (gitignored, outside the web root). It holds customer PII for the length of a render, so create it with mode `0700` on deploy; the app does not re-chmod an existing directory. A render killed by the OS can leave a file behind, so prune files older than a few minutes if that matters.
- **Sandbox.** `LARAVEL_PDF_NO_SANDBOX=true` only in containers that run as root (Sail, CI); production renders as an unprivileged user with the sandbox on. The default is `false`.
- **Sail.** `compose.yaml` sets `PUPPETEER_CACHE_DIR=/var/www/html/node_modules/.cache/puppeteer`, so the Chrome that `npx puppeteer browsers install chrome-headless-shell` downloads lives in the bind-mounted project and survives a container rebuild (the default `~/.cache/puppeteer` is inside the container and is lost). `php artisan serve` passes only a fixed list of variables to its web workers, so set the same `PUPPETEER_CACHE_DIR` in `.env` too, or the browser preview and download still look in the old path; set `LARAVEL_PDF_NO_SANDBOX=true` there as well. Sail also runs a `mailpit` service for outgoing mail: inside the Sail network the app always uses `MAIL_HOST=mailpit` and `MAIL_PORT=1025`, and `FORWARD_MAILPIT_PORT` / `FORWARD_MAILPIT_DASHBOARD_PORT` only move the ports published on the host (defaults 1025 and 8025).
- **Env keys.** `LARAVEL_PDF_DRIVER` (leave `browsershot`; `RenderInvoicePdf` pins the driver anyway), `LARAVEL_PDF_NODE_BINARY`, `_NPM_BINARY`, `_CHROME_PATH`, `_NODE_MODULES_PATH`, `_TEMP_PATH`, `_NO_SANDBOX`, and the paper/limit keys `INVOICE_PDF_FORMAT`, `INVOICE_PDF_MARGIN_MM`, `INVOICE_PDF_TIMEOUT_SECONDS`, `INVOICE_PDF_LOGO_MAX_BYTES`, all listed in `.env.example`.

A missing Chrome surfaces as a failed render (a 500 on `invoices.download`), not a startup error. Hardening rules: [security/headless-pdf-rendering.md](../security/headless-pdf-rendering.md).

## Where things live

| Layer | Path |
| --- | --- |
| Routes | `routes/web.php`, plus the per-area files it requires: `routes/settings.php`, `routes/users.php`, `routes/roles.php`, `routes/sales-regions.php` |
| Livewire components | `app/Livewire/**` |
| Domain controllers | `app/Http/Controllers/**` (HTTP boundary in front of an action) |
| Global `web`-group middleware | `app/Http/Middleware/**` — `EnsureSitePasswordIsProvided` (prepended) and, since story 0066, `SetUiLocale` (appended); see the lifecycle note below and [`bootstrap/app.php`](../../bootstrap/app.php) for the registration |
| Fortify actions | `app/Actions/Fortify/**` |
| Domain actions | `app/Actions/Users/**`, `app/Actions/Roles/**`, `app/Actions/SalesRegions/**`, `app/Actions/Media/**` |
| Cross-cutting auth-state actions | `app/Actions/Auth/**` — the step-up freshness guard and the refusal audit line; not a module area and not Fortify's, see [conventions/base-standards.md](../conventions/directory-structure.md#directory-structure) |
| Dashboard read-side actions | `app/Actions/Dashboard/**` (story 0082) — read-only, one action per widget, the first cross-module action folder. The `dashboard` route stays ungated and each widget is gated by its own action; a caller must check the ability before calling a refusal-logging action so unprivileged page loads write no warnings. `ResolveSalesBuckets` there is a non-authorizing collaborator for four actions: the two series actions and the two customer-report actions (story 0111). See [Dashboard actions](../api/dashboard.md#read-side-actions) and [authorization](authorization/step-up-and-refusal-logging.md#the-dashboard-read-side-actions--one-no-throw-exception-five-refusal-logging-actions) |
| Dashboard UI | `app/Livewire/Dashboard/**` (story 0083) — `Overview` (hero and counters) plus three read-only widgets (`BlogWidget`, `LowStockWidget`, `LatestOrdersWidget`), each mounted only for its module's view ability and re-gated inside. Views in `resources/views/livewire/dashboard/`; the card shell `<x-dashboard.widget>` and the shared `<x-order-status-badge>` / `<x-payment-status-badge>` / `<x-blog-status-badge>` live in `resources/views/components/`. See [Dashboard page](../api/dashboard.md#the-page-overview-and-its-widgets) and [authorization](authorization/policies-variants-and-routeless.md#an-ungated-page-with-per-module-widgets--three-layers) |
| Policies | `app/Policies/**` (auto-discovered by name) |
| Domain exceptions that render their own response | `app/Exceptions/**` (`ImmutableRoleException` → 403, `RoleInUseException` → 409, `PasswordConfirmationRequiredException` → 423, `OrderNotEditableException` → 409 since story 0048 — four, not three; see [authorization.md](authorization/domain-invariants.md#order-editability--the-second-state-based-refusal-and-the-shape-three-more-stories-copy)) |
| Domain events and listeners | `app/Events/**` (story 0052's `OrderFullyRefunded` — the app's first domain event, dispatched by an action after its transaction commits; story 0064's `App\Events\Blog\ScheduledBlogPostPublished`, dispatched with no actor by a scheduled command; story 0112's `OrderSaved`, raised by the `Order` model after commit, see [customers.md](../api/customers.md)) and `app/Listeners/**` |
| Scheduled commands and the schedule | `app/Console/Commands/**` (auto-discovered — story 0064's `PublishScheduledBlogPosts` is the first) and `routes/console.php`, which holds the `Schedule::` entries. Not an HTTP route file and not a contract surface — see [routes.md](../api/routes.md#app-owned-routes) |
| Notifications | `app/Notifications/**` |
| Shared validation rules and behavioural traits | `app/Concerns/**` (validation rules, e.g. [`ProfileValidationRules`](../../app/Concerns/ProfileValidationRules.php), [`PasswordValidationRules`](../../app/Concerns/PasswordValidationRules.php), [`UserValidationRules`](../../app/Concerns/UserValidationRules.php), [`RoleValidationRules`](../../app/Concerns/RoleValidationRules.php), [`SalesRegionValidationRules`](../../app/Concerns/SalesRegionValidationRules.php), [`MediaValidationRules`](../../app/Concerns/MediaValidationRules.php); behavioural traits, e.g. [`ChecksAbilitiesSafely`](../../app/Concerns/ChecksAbilitiesSafely.php), a `Gate::allows()` that treats a missing permission row as a deny) |
| Models | `app/Models/**` |
| Views | `resources/views/livewire/**`, `resources/views/layouts/**`, `resources/views/components/**` (all anonymous — this repo has no `app/View/`) |
| Declarative UI registry | `config/modules.php` — the permission-gated sidebar, read by `resources/views/components/sidebar-nav.blade.php`; see [authorization.md](authorization/how-to-gate.md#the-second-half-of-a-module-gate-the-sidebar-registry) |
| Uploaded files | `storage/app/public/media/**`, served through the `public/storage` symlink `composer.json`'s `setup` script creates (`storage:link`, added by story 0019 — the first story to put user-visible files there). Paths are recorded on `media` rows; see [database/schema.md](../database/schema-products/sales-regions-and-media.md#media) |
| Migrations | `database/migrations/**` |
| Seeders | `database/seeders/**` (`RolePermissionSeeder` is deploy-critical — see above) |
| Middleware aliases & exception rendering | `bootstrap/app.php` |

> **A scheduled command is a second entry point, not a node on the request-lifecycle diagram above.** Story 0064's `blog:publish-scheduled-posts` enters through `php artisan schedule:run` (a cron tick), so there is no request, no middleware, no session and no authenticated user: the lifecycle diagram is deliberately left unchanged rather than stretched to cover it, and a second diagram waits for a second scheduled job to earn one. What a reader needs instead is the rule for its writes — [a system-triggered write may be ungated](authorization/domain-invariants.md#a-system-triggered-write-may-be-ungated--autocancelfullyrefundedorder-and-the-three-conditions-that-make-it-safe) — and the testing guide, [scheduled-commands.md](../testing/backend/scheduled-commands.md). The scheduler itself must be on a cron in the deployment (`* * * * * php artisan schedule:run`); nothing in the app detects that it is not.

_Last updated: 2026-12-17 — Invoice PDF hosting gained the Sail note (persistent `PUPPETEER_CACHE_DIR`, the `artisan serve` variable passthrough, the `mailpit` service and its host ports). Still current from story 0106: the authorization catalog count is 49; revision history lives in `docs/history/`._
