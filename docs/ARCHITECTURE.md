---
goal: Repository Architecture and Structure Documentation
date_created: 2026-09-24
last_updated: 2026-12-05
status: 'Active'
---

<!-- markdownlint-disable -->

# Architecture Documentation

![Status: Active](https://img.shields.io/badge/status-active-green)

This document is the canonical architectural map of SAKIP. It records the repository structure, runtime and test toolchain, request flow, public test seams, and the constraints relevant to making safe changes.

## 1. Project Overview

SAKIP (Sistem Akuntabilitas Kinerja Instansi Pemerintah) is a Laravel 12 web application that operates the Indonesian government performance-accountability pipeline. It models the performance cascade `Instansi` → `SasaranStrategis` → `Program` → `Kegiatan` → `PerformanceIndicator` → `Target`, collects and validates
`PerformanceData` through a `draft → submitted → validated → approved` workflow, runs `Assessment` against criteria with linked `EvidenceDocument`s, and generates `Report`s exported to PDF, Excel, CSV, and JSON.

Its intended users are Indonesian government agency staff — Super Admin, Admin, Assessor, Auditor, and Data Collector — scoped to their own `Instansi` (agency). The repository is a single Laravel monolith with server-rendered Blade pages, a thin controller layer
over a service layer, policy-based authorization, Eloquent global scopes for tenancy and filtering, and a Vite-managed frontend asset pipeline. Business workflows are meaningful enough that the service layer (`app/Services/`) is the primary place where domain rules live;
the project is not organized as a strict Clean Architecture or a package-level modular monolith.

## 2. High-Level Architecture & Tech Stack

- **Primary Language:** PHP `^8.3` (CI matrix: 8.3 and 8.4); JavaScript ES modules for the Vite frontend pipeline.
- **Frameworks/Libraries:** Laravel 12, Blade, Eloquent, Spatie Laravel Permission, DOMPDF, PhpSpreadsheet, Vite 7 + Tailwind CSS 4 + Chart.js 4 (bundled), Bootstrap 5.3 + jQuery + DataTables loaded from CDN.
- **Architectural Pattern:** Laravel MVC monolith with a service layer for business logic (`app/Services/`), the strategy pattern for export formats (`app/Services/Export/`), policy classes for authorization (`app/Policies/`), and Eloquent global scopes for cross-cutting query constraints (`app/Models/Scopes/`).
- **Build/Tooling:** Composer, npm, Vite, Laravel Pint, PHPUnit 11, GitHub Actions, Docker Compose (app, queue, scheduler, nginx, MySQL 8.0, Redis 7).
- **Frontend reality check:** Bootstrap 5.3 via CDN styled by `public/css/modern-sakip.css` is what actually renders. Tailwind 4 and the Vite pipeline exist in the toolchain but are not loaded by the Bootstrap layouts.
- **PHP quality commands:** `php artisan test --profile` (the `--profile` flag lists the ten slowest tests beside the totals) and `./vendor/bin/pint --test --no-interaction`. The same gates run on the host without Docker through `make gates-local`, `make test-local`, `make test-unit-local`, `make lint-local`, and `make php-version`: the Makefile resolves the binary itself (`PHP ?= $(shell command -v php 2>/dev/null || echo /opt/homebrew/opt/php@8.3/bin/php)`), because non-interactive shells do not source `~/.zshrc` and may have no `php` on `PATH`.
- **Frontend commands:** `npm run dev` and `npm run build`. `package.json` defines no JavaScript test, lint, or format script.

## 3. Data Flow & Layer Dependencies

A typical request enters through `public/index.php` and `bootstrap/app.php`, matching a route in `routes/web.php` (which requires `routes/web_sakip.php`). It passes the global `SecurityHeadersMiddleware`, then the route's middleware stack
(`auth`, `verified`, and `role` / `permission` aliases, `secure.file.upload` for uploads, and named throttles). A controller in `app/Http/Controllers/{Admin,Sakip}` validates input through a Form Request in `app/Http/Requests/{Admin,Sakip}`,
authorizes through a policy or gate, delegates domain work to a service in `app/Services/`, and returns a Blade view, a redirect, or a generated export.

Eloquent models apply global scopes automatically: `InstansiScope` (tenant isolation), plus `ForYearScope`, `RecentScope`, `SearchScope`, and `WithStatusScope` for filtering. Multi-write workflows use the `WithDatabaseTransactions` trait and, where relevant, pessimistic or optimistic locking. Every state-changing action is expected to write an `AuditLog` row.

```mermaid
flowchart TD
    Browser[Browser] --> Entry[public/index.php + bootstrap/app.php]
    Entry --> MW[SecurityHeadersMiddleware (global)]
    MW --> Routes[Routes: web.php -> web_sakip.php]
    Routes --> AuthMW[auth / verified / role / permission / throttle]
    AuthMW --> Controller[Http Controller: Admin or Sakip]
    Controller --> FormRequest[Form Request validation]
    Controller --> Policy[Policy / Gate authorization]
    Controller --> Service[Service layer]
    Service --> Model[Eloquent models + global scopes]
    Model --> DB[(MySQL / SQLite)]
    Model --> Audit[AuditLog]
    Service --> Export[Export services: PDF / Excel / CSV / JSON]
    Controller --> View[Blade view or redirect]
```

## 4. Dependencies & External Services

- **MySQL 8.0 / MariaDB 10.3+:** primary datastore in production and Docker; tests run against in-memory SQLite configured in `phpunit.xml`.
- **Redis 7:** cache, queue, and session backend in the Docker Compose stack (`app`, `queue`, `scheduler`, `nginx` services).
- **MySQL + Redis containers and Nginx:** provisioned by `docker-compose.yml`; `Makefile` wraps the common operations.
- **DOMPDF (`dompdf/dompdf`):** PDF report and letter generation.
- **PhpSpreadsheet (`phpoffice/phpspreadsheet`):** Excel and CSV export.
- **Spatie Laravel Permission:** roles and permissions (`config/permission.php`); roles are Super Admin, Admin, Assessor, Auditor, and Data Collector.
- **Private filesystem disk:** evidence-document uploads (PDF/DOC/DOCX/XLS/XLSX/JPG/JPEG/PNG, max 10 MB) served through authorized routes rather than the public directory.
- **Laravel Telescope:** development-only request/query inspection (`config/telescope.php`), disabled during tests.
- **GitHub Actions:** the CI system of record (`.github/workflows/ci.yml`).

## 5. Directory Tree Map

```text
[SAKIP Project Root]
├── .agents/
│   ├── instructions/            # Agent instruction files (clean code, markdown, memory)
│   ├── rules/SDLCOrchestrator.md# SDLC orchestration rules
│   ├── skills/                  # 21 skills: tdd-* (20) + memory-manager
│   ├── skills/sakip/            # Project-specific SAKIP skill
│   ├── skills/standards/        # ADR / CONSTITUTION / CONSTRAINTS / CONTEXT templates
│   └── standards/               # Same standards set at the top level of .agents/
├── .claude/                     # Claude Code mirror of the .agents scaffolding
├── .github/workflows/ci.yml     # CI: lint-check, unit-feature-tests, security-audit, build-assets
├── app/                         # Application code (135 PHP files)
│   ├── Constants/               # Status, ReportStatus, AssessmentStatus, SystemRoles, ValidationRules, Pagination
│   ├── Console/Commands/        # AddSakipPermissions, CheckMissingClasses, RemoveTestUsers
│   ├── Exceptions/              # UnknownCommitOutcomeException for uncertain evidence updates
│   ├── Http/
│   │   ├── Controllers/         # 31 files: Admin/, Auth/, Sakip/, plus top-level utility controllers
│   │   ├── Middleware/          # SecurityHeadersMiddleware, SecureFileUploadMiddleware
│   │   └── Requests/            # 11 Form Requests under Admin/ and Sakip/
│   ├── Models/                  # 17 Eloquent models
│   │   └── Scopes/              # InstansiScope, ForYearTrait, RecentScope, SearchScope, WithStatusScope
│   ├── Policies/                # 15 authorization policies
│   ├── Providers/               # AppServiceProvider, RateLimitServiceProvider, TelescopeServiceProvider
│   ├── Services/                # Business logic (35 files): Export/, Import/, Sakip/, Validation/
│   ├── Support/                 # Read-model contracts (seam S1) + SakipAuthority: ReportingPeriod, TriageScope, AdminTriageSummary, SakipAuthority
│   ├── Traits/                  # ClearsCacheByKey, SortsSafely, WithDatabaseTransactions
│   └── View/                    # View composition
│       └── Composers/           # SidebarQueueBadgeComposer (layouts.modern queue badge, seam S4)
├── bootstrap/app.php            # Laravel 12 wiring: routing, global middleware, aliases, throttles
├── config/                      # sakip.php, sakip_templates.php, permission.php, telescope.php, ...
├── database/
│   ├── factories/               # 11 model factories
│   ├── migrations/              # 54 migrations (UUID PKs, soft deletes, index migrations)
│   └── seeders/                 # DatabaseSeeder, RolesAndPermissions, Instansi, SystemSettings, AdminUser, User
├── docs/                        # ARCHITECTURE.md + SDLC artifacts (discovery/, prd/, audit/, checklist/, review/, retro/) + the Diátaxis set (tutorials/, how-to/, reference/, explanation/) + plans/, history/, adr/ (ADRs), security/
├── public/                      # Web root, css/modern-sakip.css design system, js helpers, js/app bundles
├── resources/
│   ├── css/                     # app.css, sakip-styles.css (Vite inputs)
│   ├── js/ + js/sakip/          # Vite entry + SAKIP modules (dashboard, data-tables, notification, helpers)
│   └── views/                   # Blade: sakip/ (44), admin/ (15), layouts/ (2), auth/ (2), errors/ (1)
├── routes/
│   ├── web.php                  # Auth, profile, admin routes; requires web_sakip.php at the end
│   ├── web_sakip.php            # /sakip/* resource + workflow routes and /sakip/api/* AJAX endpoints
│   ├── api.php                  # /api/health and /api/csp-reports only (no CRUD API)
│   └── console.php              # Artisan command definitions
├── tests/
│   ├── Feature/                 # 14 HTTP/workflow tests (incl. AdminTriageLandingTest, SidebarQueueBadgeTest)
│   ├── Unit/                    # 10 tests: 5 guards at the root (incl. FloorGuardTest), 3 under Services/, 1 each under Scopes/ and Support/
│   │   ├── Scopes/              # ForYearTraitTest (the active-year seam, REQ-014)
│   │   ├── Services/            # PerformanceCalculationServiceTest, AdminTriageServiceTest, DashboardDateRangeAdapterTest
│   │   └── Support/             # ReportingPeriodTest (seam S1: pure unit, no DB, HTTP or auth)
│   └── TestCase.php             # RefreshDatabase + $seed = true + Spatie permission cache reset
├── AGENTS.md                    # Agent operating contract and SDLC map
├── CONSTITUTION.md              # Non-negotiable engineering principles
├── CONSTRAINTS.md               # Quality bars and floor-guard anti-cheat rules
├── phpunit.xml                  # Unit + Feature suites; SQLite in-memory testing environment
├── docker-compose.yml           # app, queue, scheduler, nginx, mysql:8.0, redis:7-alpine
├── Dockerfile, Makefile         # Container build and operator shortcuts
└── composer.json, package.json  # PHP and frontend dependency manifests
```

## 6. Directory Purposes & Responsibilities

| Directory/File | Primary Purpose | Contains | Rules / Constraints |
| --- | --- | --- | --- |
| `app/Http/Controllers/` | HTTP orchestration | `Admin/`, `Auth/`, `Sakip/`, plus Health/Docs/Feedback/Profile controllers | Keep thin: validate, authorize, delegate to services, return a view/redirect/export. No workflow business rules. |
| `app/Http/Requests/` | Input validation | Form Requests for `Admin/` and `Sakip/` operations | Validate here, not in controllers; authorization may live in the request's `authorize()`. |
| `app/Http/Middleware/` | Cross-cutting HTTP concerns | `SecurityHeadersMiddleware`, `SecureFileUploadMiddleware` | Registered in `bootstrap/app.php`; header middleware is global, the upload middleware is an alias. |
| `app/Services/` | Domain and workflow logic | 35 services, including `Export/`, `Import/`, `Sakip/`, `Validation/` | Performance-data transitions and calculations belong here. Wrap multi-write operations in `WithDatabaseTransactions`. |
| `app/Support/` | Period vocabulary, read-model contracts, and authority translation | `ReportingPeriod`, `TriageScope`, `AdminTriageSummary`, `SakipAuthority` | One source of truth for "what does this period mean" and for the agency-coverage labels. Keep the first three pure: no database, HTTP, or auth access, or the seam it exists to specify is hidden. `SakipAuthority` is the deliberate exception: it reads a `User`'s roles and permissions to translate the reserved dotted `sakip.*` vocabulary onto seeded roles and permissions for the four policies that probe it (`tests/Unit/SakipAuthorityTest.php`). Extend its mappings instead of seeding a reserved name. |
| `app/Models/` | Persistence and relationships | 17 Eloquent models | UUID primary keys, soft deletes on data-tracking models, `instansi_id`-bearing models keep `InstansiScope`. |
| `app/Models/Scopes/` | Query constraints | Tenancy, year, recent, search, and status scopes | Do not remove `InstansiScope` to make a test pass; bypassing it requires an authorized path plus a test. |
| `app/Policies/` | Authorization | 15 policies bound in `AppServiceProvider` | Authorization decisions live in policies, not in Blade conditionals alone. A policy the layout evaluates on every page (`viewAny` for a sidebar link) must fail closed on a missing permission row through `$user->can()`; `hasPermissionTo()` throws and turns every page into a 500. |
| `app/Constants/` | System-wide values | Status, ReportStatus, AssessmentStatus, SystemRoles, ValidationRules, Pagination | Prefer these constants over inline magic strings. |
| `app/Traits/` | Reusable behaviors | `ClearsCacheByKey`, `SortsSafely`, `WithDatabaseTransactions` | Use `SortsSafely` for any user-supplied sort parameter. |
| `app/View/Composers/` | Layout-owned view state | `SidebarQueueBadgeComposer` | Composes state that every page of a layout needs (the sidebar queue badge) from the request, so no controller owns it. Registered beside the global nonce composer in `AppServiceProvider`. |
| `config/` | Runtime configuration | `sakip.php`, `sakip_templates.php`, `permission.php`, `telescope.php`, and Laravel defaults | Performance thresholds and upload limits are configuration, not code; use `env()` only here. |
| `database/migrations/` | Schema evolution | 54 migrations, including index migrations for hot tables | Follow UUID PK and soft-delete conventions. |
| `database/seeders/` | Baseline data | Roles/permissions, instansi, system settings, admin user | Tests seed via `DatabaseSeeder` because `TestCase::$seed = true`. |
| `resources/views/` | Server-rendered UI | `sakip/`, `admin/`, `layouts/`, `auth/`, `errors/` Blade templates | Bootstrap CDN + `modern-sakip.css` components; user-facing strings in Bahasa Indonesia; WCAG AA. |
| `resources/js/` | Frontend assets | Vite entry plus `sakip/` modules | Vite bundles are not loaded by every Bootstrap layout today; verify at runtime before relying on them. |
| `routes/` | HTTP surface | `web.php`, `web_sakip.php`, `api.php`, `console.php` | `web_sakip.php` is required by `web.php`; SAKIP AJAX endpoints live under `/sakip/api/` with session auth. |
| `tests/Feature/` | End-to-end HTTP behavior | 14 tests covering auth, dashboards, data collection, isolation, rendering, rate limiting, and the triage landing | Assert HTTP status, redirects, rendered content, and persisted rows. |
| `tests/Unit/` | Guards and isolated logic | Root: `ArchitectureGuardTest`, `SecurityHeadersTest`, `FloorGuardTest`, the export-injection guard, `ExampleTest`. `Services/`: `PerformanceCalculationServiceTest`, `AdminTriageServiceTest` (seam S2 — real DB, no `actingAs()`), `DashboardDateRangeAdapterTest`. `Scopes/`: `ForYearTraitTest`. `Support/`: `ReportingPeriodTest` (seam S1) | `ArchitectureGuardTest` prevents duplicate class names and missing route names from recurring. `FloorGuardTest` statically forbids suppression tokens, skipped tests, and doc-comment test metadata across `app/`, `config/`, `resources/views/` and `tests/` (it excludes itself, whose string literals name the tokens). Seams S3 and S4 live in `tests/Feature/AdminTriageLandingTest.php` and `tests/Feature/SidebarQueueBadgeTest.php`. |
| `tests/Browser/` | Rendered-state evidence in a real browser | `evidence-integrity-edit-form.js` and `evidence-integrity-locked-detail.js`, run with `ego-browser nodejs` | Not a PHPUnit suite. Use an isolated `artisan serve` on a throwaway SQLite database. Ticket-008 writes its report under `/tmp`; Ticket-010 reads `/tmp/sakip-t010-fixture.json` and records the locked-detail evidence in `docs/evidence/evidence-integrity-phase2/locked-detail.json`. An upload made during a run lands in the dev tree's `storage/app/private/evidence_documents/` and must be deleted after the run. |
| `tests/Support/` | Test harnesses and shared test configuration | `EvidenceIntegrityTestCase` (level-zero throwaway SQLite), `EngineOrdering` and `EngineOrderingHarness` (disposable real-engine ordering runs) | `EngineOrdering*` read only `ORDERING_DB_*` variables, refuse any database not named `sakip_ordering_*`, and share a temporary storage root with the subprocess participants through `ORDERING_STORAGE_ROOT`. |
| `tests/Concurrency/` | Real-engine ordering qualification (AC-E17) | `EvidenceIntegrityOrderingTest.php`; `Support/put-once.php` (one real PUT through the HTTP kernel in its own process) and `Support/lock-parent-writer.php` (the qualifying fixture writer) | Not a PHPUnit suite: run by hand with `ORDERING_DB_*` set to a disposable MySQL 8.0 database. Barriers come from `performance_schema.data_lock_waits` and `data_locks`; without an engine every case fails as unverified evidence. Evidence is written to `/tmp/sakip-009-ordering-evidence.json`. |
| `docs/` | Project documentation | This map, plans, history, security notes, ADRs | ADRs follow `.agents/standards/ADR-FORMAT.md` and live in `docs/adr/`. |
| `.agents/`, `.claude/` | Agent governance scaffolding | Instructions, rules, 21 skills, standards | Governance artifacts only; never place application code here. |

## 7. Key Configuration Files

- `bootstrap/app.php`: registers routing files, appends `SecurityHeadersMiddleware` globally, defines the `role`, `permission`, `role_or_permission`, `secure.file.upload`, `throttle.login`, and `throttle.api.strict` aliases, and prepends the `api` throttle group.
- `config/sakip.php`: SAKIP domain configuration — performance thresholds (excellent 100, good 80, satisfactory 60; max achievement 200%), validation rules, upload limits (10 MB with MIME/extension allowlist), reporting options, assessment options (`require_evidence`, assessor bounds), export defaults, audit settings (`retention_days` 365), and dashboard caching (5 minutes).
- `config/sakip_templates.php`: built-in report template definitions.
- `config/permission.php`: Spatie permission tables, guards, and cache configuration.
- `phpunit.xml`: Unit and Feature suites, coverage source directory (`app`), and the testing environment (SQLite `:memory:`, array cache/mail/session, sync queue).
- `vite.config.js`: Vite inputs for `resources/css` and `resources/js`, including Tailwind and Chart.js.
- `docker-compose.yml` / `docker-compose.dev.yml` / `Dockerfile` / `Makefile`: container topology (app, queue, scheduler, MySQL 8.0, Redis 7) and operator shortcuts (`make test`, `make lint`, `make migrate`, `make fresh`). The default compose render is image-only and loopback-bound with explicit session hardening; host source bind mounts live in the `docker-compose.dev.yml` overlay (`docker compose -f docker-compose.yml -f docker-compose.dev.yml up`). The removed `with-nginx` profile was non-functional (see plan v2.0 DEC-108); `docker/nginx/*` is retained as reference for a future TLS design.
- `.github/workflows/ci.yml`: the authoritative quality gate — see section 9.

## 8. Entry Points

- **App Initialization:** `public/index.php` bootstraps the framework; `bootstrap/app.php` configures routing, middleware, and exception handling.
- **HTTP Routing:** `routes/web.php` (auth, profile, admin, utility pages) `require`s `routes/web_sakip.php` (all `/sakip/*` resources, workflow routes, and `/sakip/api/*` AJAX endpoints). `routes/api.php` exposes only `/api/health` and `/api/csp-reports`.
- **Authorization Entry:** `app/Providers/AppServiceProvider.php` binds model policies and registers the CSP nonce singleton.
- **Rate Limiting Entry:** `app/Providers/RateLimitServiceProvider.php` defines the `login`, `guest`, and `api_strict` limiters. The throttle aliases map `throttle.login` and `throttle.api.strict`; `throttle:guest` (30/min per IP, answering `Limit::none()` for a resolved user) guards the guest-facing routes `/`, `GET /login`, `POST /login` and `POST /logout`.
- **CLI Entry:** `artisan`, with commands defined in `app/Console/Commands/` and `routes/console.php`.
- **Navigation Entry:** `/` redirects guests to `login`, unverified users to `verification.notice`, and verified users to `sakip.dashboard`; `/admin/dashboard` is the admin landing surface.

## 9. Environment & Deployment

- **Environments:** local development (Docker Compose stack via `make up`, or a local PHP/MySQL setup), testing (SQLite `:memory:` plus array/sync drivers from `phpunit.xml`), and production (Nginx + PHP-FPM container with MySQL 8.0 and Redis 7).
- **CI/CD:** GitHub Actions (`.github/workflows/ci.yml`) with five jobs:
  1. `lint-check` — `composer validate --strict --no-check-all`, `npm ci`, `./vendor/bin/pint --test --no-interaction`.
  2. `unit-feature-tests` — PHP matrix 8.3/8.4, `php artisan config:clear`, `php artisan test`.
  3. `security-audit` — `composer audit --locked`, `npm audit --omit=dev`.
  4. `build-assets` — `npm ci`, `npm run build`.
  5. `deploy` — placeholder step on `main`.
- **Required configuration:** copy `.env.example` to `.env` and run `php artisan key:generate`. `AppServiceProvider` refuses to boot in production when `APP_KEY` is missing or shorter than 32 characters.
- **Domain environment variables:** `SAKIP_CALCULATION_METHOD`, `SAKIP_MAX_FILE_SIZE`, `SAKIP_AUDIT_ENABLED`, `SAKIP_DASHBOARD_CACHE`, plus standard `DB_*`, `REDIS_*`, `MAIL_*`, and `SESSION_*` settings.
- **Operational caveat:** per `PRODUCT.md`, as of 2026-08-29 the docker-compose stack is torn down and its MySQL instance is not volume-backed. Local verification therefore starts with `make up` (or an equivalent local MySQL/SQLite setup) rather than assuming a running database.

## 10. Testing Strategy

- **Framework:** PHPUnit 11 (`phpunit/phpunit ^11.5.3`) executed through Laravel's Artisan test runner. This repository has no JavaScript test runner in `package.json` and no Playwright configuration.
- **Location:** `tests/Unit` (guards and isolated logic) and `tests/Feature` (HTTP and workflow behavior), declared as two suites in `phpunit.xml`. `tests/Browser` holds ego-browser scripts that are run by hand and are not part of the suites. The coverage source directory is `app`.
- **Base test case:** `tests/TestCase.php` applies `RefreshDatabase`, sets `$seed = true` so `DatabaseSeeder` runs before each test, and clears Spatie's cached permissions after reseeding.
- **Commands:**

```bash
php artisan test --profile               # full suite + the ten slowest tests
php artisan test --testsuite=Unit        # unit runtime SLA check
php artisan test --filter=TestName       # focused seam during Red-Green-Refactor
composer test                            # config:clear + artisan test
make test                                # same command inside the Docker app container
make gates-local                         # pint + test --profile on the host (Makefile resolves PHP)
php artisan test --coverage              # line coverage (PCOV is installed; branch coverage needs Xdebug)
```

- **Coverage reality (measured 2026-09-26):** PCOV is installed, so line coverage is measurable — **8.8 %** over `app/` and **91.8–100 %** for the admin-triage slice. `CONSTRAINTS.md` §1 measures it in two scopes: the **changed files** against a >= 80 % target / >= 75 % floor, and the whole-`app/` total as a **ratchet** that may only be raised. Branch coverage requires Xdebug and is reported **unverified**.
- **Suite size (measured 2026-09-26):** **152 tests** — 89 named `test_*` plus 63 driven by the `#[Test]` attribute (doc-comment test metadata was migrated away, backlog F2) — with **732 assertions**, **0 skips** and **0 PHPUnit deprecations**. Unit: 57 tests in ~1.3 s (SLA < 10 s). Full suite: ~12.2–12.6 s (SLA < 15 s target / < 20 s hard).

- **Existing public test seams** (patterns to reuse when adding tests):
  - Evidence update commit outcome: `PerformanceDataUpdateService::update()`
    owns its transaction and raises `UnknownCommitOutcomeException` when the
    commit result cannot be confirmed. `EvidenceIntegrityTransactionsTest`
    exercises the HTTP response and connection reuse with a real SQLite commit
    and a separate observer connection.
  - Evidence update percentage: `PerformanceDataUpdateService::performancePercentage()`
    resolves the official annual target and projects a nullable percentage.
    `EvidenceIntegrityTransactionsTest` covers signed target values and the
    HTTP save result; the same projection can be used by authorized reads.
  - Protected administrative User mutations (Slice 1, 2026-10-11):
    `UserPolicy::manageProtectedAccount()` supplies the target-only restriction
    shared by active update, deletion, role-assignment and permission-assignment
    endpoints and all four corresponding `AdminService` mutators. It rejects
    non-Super-Admin actors targeting existing Super Admin accounts before
    validation or persistence. This does not replace route permissions or the
    separate delegation-authority contract. `AdminProtectedAccountTest` uses
    HTTP requests, real login, disposable SQLite fixtures, persisted outcomes,
    positive controls, and direct service checks. Its permission and role
    fixtures tolerate both seeded and unseeded suite baselines.
  - Administrative access delegation (Slice 2, 2026-10-11): active User role
    and permission endpoints use `UpdateRolesRequest` / `UpdatePermissionsRequest`
    and their `assignRoles` / `assignPermissions` UserPolicy abilities, plus
    the protected-target check. `UserPolicy::grantPermissions()` owns the
    effective permission ceiling, entered through Gate so the existing
    Super Admin bypass remains intact. `AdminService` checks it for direct
    permissions and the union of permissions conveyed by requested roles;
    role creation and role-permission edits use the same ability before writes.
    User creation and scalar/access updates retain their transaction boundary.
    `AdminAccessDelegationTest` checks authority, inherited permissions, atomic
    rejection, real HTTP access before/after grants, direct service calls,
    rollback, permitted lifecycle operations and validation responses. Ordinary
    account creation with a role requires an authorized role assigner; account
    creation without roles remains available to a user manager.
  - Reserved role identity (Slice 3, 2026-10-11):
    `RoleManagementController` uses `SystemRoles::SUPER_ADMIN` to block ordinary
    actors from reserved-name creation/claims and reserved-role mutations before
    validation. A direct invariant after authorized input validation forbids
    renaming the existing reserved role away even for Super Admin; it does not
    pass through the globally bypassed Gate. Existing reserved-role deletion
    refusal and authorized Super Admin permission edits remain supported.
    `AdminReservedRoleTest` drives the two-request release/reclaim attack and
    fresh HTTP Gate/tenant probes through the indicator performance-data JSON
    endpoint, asserting unchanged names, role IDs and explicit permission IDs.
    Gate and InstansiScope continue consuming the existing role name; no role-ID
    migration or consumer rewrite is introduced.
  - Named HTTP routes exercised with `actingAs()` — `tests/Feature/SakipDashboardAccessTest.php`, `tests/Feature/ReportIndexRendersTest.php`, `tests/Feature/RedirectFlowTest.php`.
  - Role/permission-gated endpoints — `tests/Feature/AdminRoleEscalationTest.php`, `tests/Feature/DataCollectionControllerTest.php`.
  - Tenant isolation — `tests/Feature/TargetTenantIsolationTest.php`, `tests/Feature/EvidenceUpdateIsolationTest.php` assert that cross-instansi access is denied or absent.
  - Service contracts — `tests/Unit/Services/PerformanceCalculationServiceTest.php` and `tests/Feature/PerformanceCalculationServiceTest.php` call services with factory-built models.
  - Architecture guards — `tests/Unit/ArchitectureGuardTest.php` walks `app_path()` to prevent duplicate short class names and missing route names.
  - Floor-guard scan — `tests/Unit/FloorGuardTest.php` walks `app/`, `config/`, `resources/views/` and `tests/` and fails on any suppression token, any skipped test, or any doc-comment test metadata (backlogs F1 and F2 are closed, so none of the three has an allow-list today).
  - Security invariants — `tests/Unit/SecurityHeadersTest.php`, `tests/Unit/ExportFormulaInjectionTest.php`, `tests/Feature/RateLimitingTest.php`.
  - **Security-audit remediation seams (plan v2.0, audit run-2, 2026-10-24):**
    - **Instansi tenant isolation** — `tests/Feature/KegiatanInstitutionIsolationTest.php` (Kegiatan reads bind through the program relation; no direct-column scope) and `tests/Feature/MasterDataInstitutionIsolationTest.php` (SasaranStrategis create/update and Program update reject foreign `instansi_id`; the Program strategic parent must belong to the destination instansi).
    - **Permission lifecycle** — `tests/Feature/AdminPermissionLifecycleTest.php`: reserved permission names come from `RolesAndPermissionsSeeder::permissionNames()` plus the route gate names (`view-audit-logs`, `debug`, `manage-system-maintenance`); reserved rows cannot be created into/renamed away from/deleted, in-use rows cannot be deleted, and a delegated manager can only mutate rows it holds (Spatie resolves gates by permission NAME while the delegation ceiling compares IDs).
    - **Evidence serving** — `tests/Feature/EvidenceDownloadLocalOnlyTest.php`: the routed download serves the private local disk only; a missing private file is a 404, never a public-disk fallback.
    - **Formula-cell neutralization** — `app/Services/Export/CellSanitizer::neutralize()` is the single owner of the `=+-@` literal-text invariant; both exporters and `ReportGenerationService::generateExcelFile` delegate to it, and `ExportFormulaInjectionTest` reloads the generated workbook to assert `TYPE_STRING` cells.
    - **Template catalogs** — `tests/Feature/ReportTemplateInstitutionIsolationTest.php`: `getAvailableTemplates` receives the authenticated instansi (index/create) and report store validates `template_id` via `isAvailableFor`.
    - **Dashboard gates** — `tests/Feature/SakipDashboardMetricsIsolationTest.php`: branch selectors use the registered gates `sakip.dashboard.executive`/`sakip.dashboard.data_collector` (no model argument), institutional metrics are instansi-bound (including Target/Assessment/Report counts), `AddSakipPermissions --fix-all` no longer mass-attaches `sakip.dashboard.view`, the four dashboard branch permissions are seeded with role grants (Data Collector/Collector → data-entry, Executive → executive), and `getSystemWideMetrics` lifts `InstansiScope` explicitly because the executive gate grants Semua Instansi authority on purpose.
    - **AJAX cascade guards** — `tests/Feature/AjaxCascadeIsolationTest.php`: `KegiatanController::byProgram`, `SasaranStrategisController::byInstansi` and `ProgramController::bySasaranStrategis` enforce instansi predicates mirroring the read paths (foreign → 403 explicit guard or 404 via `InstansiScope`-filtered binding; tenantless default-denied; Super Admin bypass).
  - **Admin triage landing seams S1–S4** (pre-agreed in `spec/spec-admin-triage-landing.md` §6.1):
    - **S1** `app/Support/ReportingPeriod` — pure value object, `tests/Unit/Support/ReportingPeriodTest.php`. No database, no HTTP, no auth: a query or an `actingAs()` here would hide the boundary the seam exists to specify.
    - **S2** `app/Services/AdminTriageService::summaryFor()` / `verificationCountFor()` — `tests/Unit/Services/AdminTriageServiceTest.php`, real database and factories but **no `actingAs()`**, because the service applies agency coverage explicitly. The ambient `InstansiScope` is a documented no-op without an authenticated user, so this seam can prove nothing about ambient auth; S3 owns that invariant.
    - **S3** `GET /admin/dashboard` — `tests/Feature/AdminTriageLandingTest.php` (`actingAs()`, seeded permissions, driven through the router). It owns the ambient-auth invariant: a `Super Admin` render must equal a direct `summaryFor()` call made with no authenticated user.
    - **S4** the sidebar queue badge on `layouts.modern` — `tests/Feature/SidebarQueueBadgeTest.php`, driven through two routes owned by two controllers. The badge sits inside the per-link gate `@can('viewAny', PerformanceData::class)` on the "Pengumpulan Data" link (the unseeded `manage-sakip` wrapper was removed on 2026-12-05), so it renders for every role that may open the data-collection index: never assert a badge without first establishing that the viewer may open its link.
  - **Workflow defect remediation seams (2026-12-03):**
    - Audit routes: `sakip.audit.changes` (`GET /sakip/audit/logs/{auditLog}/changes`) and `sakip.audit.download-export` (`GET /sakip/audit/download-export/{file}`) added in `routes/web_sakip.php` with `AuditLogPolicy` tenant isolation.
    - New Blade views: `sakip.assessments.{show,edit}`, `sakip.audit.show`, and `admin.maintenance.index` (`layouts.modern`, CSP-nonced scripts, DOM-safe rendering).
    - Regression test seams: `IndicatorPolicyAndInstansiAccessTest`, `ModernLayoutSidebarToggleTest`, `KegiatanWebFormFlowTest`, `IndicatorWebFormFlowTest`, `IndicatorShowRendersTest`, `ShowViewsWithoutSasaranStrategisTest`, `DataCollectionWebFlowTest`, `DataCollectionCreateSubmitContractTest`, `AssessmentWorkflowTest`, `ReportApproveAndDownloadLinkTest`, `SakipAuditWorkflowTest`, and `AdminMaintenanceViewTest`.
    - Test suite 128 MB CLI memory seam: `TelescopeServiceProvider` returns early when disabled in config and binds a static filter closure, PDF exporters (`ReportGenerationService`, `SakipAuditController`) release Dompdf circular graphs and Zend MM slabs after output, `PerformanceDataFactory` resolves indicators lazily, and `tests/TestCase.php` runs `gc_mem_caches()` after `gc_collect_cycles()` when real allocated memory exceeds 64 MB.
  - **Ego-browser audit remediation seams (plan `plan-fix-ego-browser-audit-findings-v1.0.md`, 2026-12-05):**
    - **F-01 missing permission rows** — `app/Support/SakipAuthority::allows()` / `allowsAny()` is the non-throwing permission probe for policies (`EvidenceDocumentPolicy`, `TargetPolicy`, `ReportPolicy`, `AssessmentCriterionPolicy`): Spatie's `hasPermissionTo()` / `hasAnyPermission()` throw `PermissionDoesNotExist` when a dotted row is absent, which surfaced as HTTP 500 on databases seeded without that row. `tests/Unit/SakipAuthorityTest.php` pins the fail-closed contract; `tests/Feature/EvidenceAuthorizationTest.php` drives the evidence policy through HTTP; `tests/Feature/SakipPolicyAbilityMatrixTest.php` probes every Gate-addressable ability of the four policies (role-less user denied without an exception, Executive role passes the pimpinan branches). `AuditLogPolicy::viewAny()` uses `$user->can()` for the same reason because the sidebar evaluates it on every page (`tests/Feature/SidebarNavigationVisibilityTest.php`). Dotted names consumed by Blade `@can` literals are listed in `PermissionManagementController::RESERVED_POLICY_PERMISSION_NAMES` and guarded by `tests/Unit/ReservedPermissionVocabularyTest.php`, which scans `resources/views/` too.
    - **F-02 status lock and read-only detail** — `PerformanceData::isEditable()` (`draft`, `rejected`) owns the write lock. `PerformanceDataPolicy::update()`, `DataCollectionController::edit()` / `update()` and `sakip/data-collection/show.blade.php` consume it, so the edit form, the PUT route and the "Edit"/"Kelola Bukti" links agree for every role including Super Admin, whose `Gate::before` bypass never reaches this rule. Locked detail uses status-neutral copy, preserves evidence names and links to the authorized download route, and hides edit, delete, validate and reject controls. The owner withdrawal action remains available only for a submitted record. Seams: `tests/Feature/PerformanceDataLockTest.php`, `tests/Feature/EvidenceIntegrityLockedDetailTest.php`, and `tests/Feature/PerformanceDataWithdrawTest.php`.
    - **Owner withdrawal (RISK-001, spec §4.8)** — `PerformanceData::canBeWithdrawnBy()` is the one owner-and-status rule for pulling a `submitted` record back to `draft`: `POST /sakip/data-collection/{id}/withdraw` checks it outside Gate before `authorize('withdraw')`, and the detail page renders "Tarik" from the model rule instead of `@can`, so the Super Admin bypass cannot reach it. The transition writes one `AuditLog` row (`WITHDRAW`). Seam: `tests/Feature/PerformanceDataWithdrawTest.php`.
    - **F-03 backup download and delete allowlist** — `MaintenanceController::allowedBackupFiles()` builds the list from `BackupService::BACKUP_EXTENSIONS` inside the backup disk; `downloadBackup()` and `deleteBackup()` both use it. Seam: `tests/Feature/AdminMaintenanceBackupAccessTest.php` (unknown names and unknown extensions → 403 for both download and delete; `.sqlite` and `.sql` download and delete).
    - **F-04 sidebar layout** — `layouts/modern.blade.php`, `layouts/app.blade.php` and `public/css/modern-sakip.css`: the logo and footer rows keep their height, the navigation row scrolls on its own (`overflow-y: auto`, `min-height: 0`). Seam: `tests/Feature/ModernLayoutSidebarLayoutTest.php` (DOM order in both layouts plus the CSS rules).
    - **F-05 sidebar visibility** — each "Manajemen Kinerja" link sits under its own `@can('viewAny', <Model>::class)` gate instead of one `manage-sakip` wrapper, in both layouts. Seam: `tests/Feature/SidebarNavigationVisibilityTest.php` (per-role link inventory; a missing `view-audit-trails` row hides the link instead of failing the page).
    - **F-06 account password form** — `sakip/settings/account.blade.php` posts `PUT /settings/password` from a real form. Seam: `tests/Feature/AccountPasswordFormTest.php`.
    - **F-07 read-only export** — the report list and show views send a stored `file_path` to the existing `download` route and label it "Unduh"; a row without a stored file offers an explicitly labelled "Buat berkas" action on the export route, so reading a report no longer regenerates it and `updated_at` stays unchanged on download. Seam: `tests/Feature/ReportExportIsReadOnlyTest.php`.
    - **F-08 evidence entry point** — the data-collection show view renders "Kelola Bukti" inside the editable gate, leading to the edit form that carries `evidence_files[]`. Seam: `tests/Feature/EvidenceManagementEntryPointTest.php`.
    - **F-09 report year** — `Report::getReportingYearAttribute()` derives the year from `period` (`YYYY`, `YYYY-Qn`, `YYYY-MM`, `YYYY-MM-DD`; `-` otherwise). Seam: `tests/Feature/ReportYearDisplayTest.php`.
    - **F-10 labels** — `config('sakip.frequency_labels')` and `PerformanceIndicator::getFrequencyLabelAttribute()` replace `ucfirst()` on the stored enum; indicator views and the profile view use the Indonesian labels and `d/m/Y` dates. Seam: `tests/Feature/LabelLocalizationTest.php`.
    - **F-11 filter contract** — the data-collection index applies `validation_status` as an exact `status` match; the bare `status` parameter keeps its four-value fallback. Seam: `tests/Feature/DataCollectionFilterContractTest.php`.
- **Fixtures:** 11 model factories exist (`User`, `Instansi`, `Program`, `Kegiatan`, `PerformanceIndicator`, `Target`, `PerformanceData`, `Assessment`, `AssessmentCriterion`, `EvidenceDocument`, `Report`). Seeders provide roles, permissions, instansi, and system settings. There is no factory for `SasaranStrategis`; create records explicitly or add a factory when a test needs one.

## 11. AI Agent Boundaries

- **Governance first:** before changing code, read `AGENTS.md`, `CONSTITUTION.md`, `CONSTRAINTS.md`, `.agents/instructions/`, and the active memory file (`.agents/instructions/memory.instructions.md`).
- **Test-first only:** no functional code without a failing test at an agreed public seam; tests assert state and outcomes, never private internals.
- **Layer discipline:** workflow and calculation logic belongs in `app/Services/`; controllers stay thin; authorization belongs in `app/Policies/`; system-wide values belong in `app/Constants/`.
- **Non-negotiable invariants:** UUID primary keys, soft deletes on data-tracking models, `InstansiScope` on `instansi_id`-bearing models, and `AuditLog` entries for state-changing actions.
- **Never cheat the floor:** do not weaken assertions, skip tests, suppress diagnostics, remove tenancy scoping, or silence audit logging to reach green (see `CONSTRAINTS.md` §3).
- **Language policy:** user-facing strings in Bahasa Indonesia; identifiers, code comments, commit messages, and SDLC documentation in English.
- **Upload safety:** evidence documents go to the private disk through the `secure.file.upload` middleware and `SecureFileUploadMiddleware`; never write uploads to `public/`. The middleware scans the whole file in overlapping windows for executable signatures; short server tags are checked only in `text/*` uploads because ZIP-based Office files contain them by chance.
- **Frontend discipline:** reuse `public/css/modern-sakip.css` components and the incumbent Bootstrap CDN pipeline; verify at runtime whether a Vite bundle is actually loaded on the layout you are touching. Every cross-origin `<script>` and stylesheet carries Subresource Integrity (`integrity` + `crossorigin="anonymous"`), enforced by `CspNonceGuardTest`; only the User-Agent-dependent font CSS endpoints are exempt.
- **Audit scope:** `AuditLogPolicy::viewAll` (permission `view-all-audit-logs`, Super Admin as fallback) decides cross-instansi audit visibility; exports are refused above `sakip.audit.export_row_limit`.
- **Container:** the image runs as `www-data` and listens on port 8080; host port mapping stays in `docker-compose.yml`.
- **Verification before claiming done:** `php artisan test` (or `make test`) plus `./vendor/bin/pint --test`; report any gate blocked by toolchain, database, or network availability as unverified rather than passed.
- **Out of bounds:** never edit `vendor/`, `node_modules/`, or generated build output; never run destructive database commands (`migrate:fresh`, `db:wipe`) against a non-testing database.
