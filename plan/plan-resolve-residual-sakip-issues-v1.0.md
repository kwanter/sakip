---
goal: Close the six residual SAKIP issues left after the 4-bug UI remediation (commit e29ee25), separating real defects from false positives and pre-existing debt
version: 1.0
date_created: 2026-12-02
status: "Draft"
tags: ["bug-fix", "remediation", "sakip", "pint", "tdd"]
---

# Introduction

Commit `e29ee25` ("fix(sakip): repair browser-found form, schema, JSON and duplicate-alert bugs") landed the four browser-found bugs. Six items were left open in its handoff. This plan resolves them.

The handoff report is partly inaccurate. Two of the six claims do not survive inspection, and one of them is the only item that can block CI today. Every claim below was re-verified against the working tree at `e29ee25` before planning.

## 0. Verified state of the six items

| # | Reported item | Verified finding | Severity |
|---|---------------|------------------|----------|
| 1 | `sakip.reports.show` 404, needs a new large view | **CONFIRMED.** `resources/views/sakip/reports/show.blade.php` does not exist and never existed in git history (`git log --all -- resources/views/sakip/reports/show.blade.php` is empty). The route and the `Lihat` link both exist; `ReportController::show()` catches the `InvalidArgumentException` and redirects back with the flash "Terjadi kesalahan saat memuat detail laporan." — so the user sees a silent redirect, not a 404. | **Blocking** |
| 2 | `collection_method` enum mismatch between Store and Update requests | **CONFIRMED.** `StorePerformanceIndicatorRequest` restricts the field to six canonical values (`manual`, `automated`, `survey`, `interview`, `observation`, `document_review`); `UpdatePerformanceIndicatorRequest` accepts any free text up to 100 chars. The two Blade forms (`sakip/indicators/create.blade.php`, `edit.blade.php`) both offer exactly the six Store values. Update therefore accepts values the form cannot produce, and rejects nothing the Store allows. | Medium |
| 3 | Legacy JSON create without `tahun` now normalized | **ALREADY DONE, not outstanding.** `ProgramFormRequest::prepareForValidation()` merges `tahun` from `tahun_mulai` on POST only; `tests/Feature/ProgramWebFormFlowTest.php` pins it (`a_legacy_json_create_with_only_the_year_range_derives_tahun`). Covered by `MasterDataInstitutionIsolationTest`. | **Closed** |
| 4 | Pint baseline red on 64 other files (pre-existing) | **CONFIRMED, and it is the real CI blocker.** CI run `45586418245` (2026-11-25) failed at exactly this step: `Run ./vendor/bin/pint --test --no-interaction` → exit 1, with every other job skipped. Root cause is a dependency bump, not code debt: `ef70046` ("clear 21 published dependency advisories") raised `laravel/pint` v1.27.0 → v1.32.3. Pint 1.27.0 flags **1** file on this tree; Pint 1.32.3 flags **64**. The 4 files our own diff touched were fixed by `e29ee25` (68 → 64). | **Blocking** |
| 5 | 1 flaky test `AdminProtectedAccountTest` | **CONFIRMED but not flaky-by-fluke.** `Str::password(16)` does not guarantee both cases; measured failure rate is **219/20000 = 1.095% (1 in 91)** for the `Password::defaults()` `mixedCase()` rule. 20 consecutive runs of the file passed 20/20, so it is rare rather than constant. The file is not in our diff. | Low |
| 6 | pi-lens / intelephense blockers | **CONFIRMED as false positives, with one exception.** See §6. | Informational |

## 1. Requirements & Constraints

- **REQ-001**: `GET /sakip/reports/{report}` must render a report detail page for an authorized user instead of redirecting back with an error flash. It must show what the controller already loads: report metadata, indicator breakdown, summary, trends, benchmarks, and the related reports list.
- **REQ-002**: `UpdatePerformanceIndicatorRequest` must reject a `collection_method` outside the canonical six-value vocabulary, with the same `Rule::in(...)` list the Store request and both Blade forms use, and the same Indonesian/English message contract as the Store request.
- **REQ-003**: The repository-wide `pint --test` gate must pass, so `ci.yml`'s `lint-check` job — and therefore `unit-feature-tests`, `security-audit`, `build-assets` — can run again.
- **REQ-004**: `AdminProtectedAccountTest` must not depend on the random case distribution of `Str::password(16)`.
- **CON-001**: The full suite must stay green at **389 tests / 2 699 assertions** (measured at `e29ee25`: `Tests: 389 passed (2699 assertions)`, duration 29.34 s, exit 0). No test may be skipped, and no assertion may be deleted.
- **CON-002**: Tenant isolation (`InstansiScope`, `TenantRule::ownInstansi`) and Super Admin cross-instansi authority must remain enforced. `ReportPolicy::view()` already gates the report by agency and report-type permission; the new view must not widen that.
- **CON-003**: `CONSTRAINTS.md` §1 requires "0 violations in changed PHP files" and the `ArchitectureGuardTest` must stay green.
- **CON-004**: Repository content (code, comments, tests, this plan) stays in English; user-facing copy stays in Bahasa Indonesia.
- **CON-005**: Any `pi-lens-ignore` comment, lint suppression, or skipped test is forbidden by `CONSTRAINTS.md` §2 rule 1 and by the Floor-Guard. There is no "suppress the linter" path in this plan.

## 2. Findings that change the plan

### 2.1 The missing view is one file, not a rewrite

`ReportController::show()` already prepares everything a detail page needs:

```php
$report->load(['creator', 'approver', 'indicators']);
$reportData = $this->getReportData($report);      // summary, trends, benchmarks
$relatedReports = Report::where('id', '!=', $report->id)
    ->where('instansi_id', $report->instansi_id)
    ->where('report_type', $report->report_type)
    ->orderBy('period', 'desc')->limit(5)->get();
return view('sakip.reports.show', compact('report', 'reportData', 'relatedReports'));
```

`ReportCalculationService::getReportData()` returns `['report', 'summary', 'trends', 'benchmarks']`. The export view `resources/views/sakip/reports/export/pdf.blade.php` already renders exactly this shape (summary grid + indicator table, reading `$data['summary']`, `$report->indicators`, `$report->instansi`, `$year`). The new page therefore reuses a proven layout instead of inventing one — it renders the same summary keys and the same indicator columns in the app's `layouts.modern` shell.

The "big view, out of scope" framing in the handoff was correct about effort but wrong about shape: the data contract already exists, so the view is a translation of `export/pdf.blade.php` into the modern layout.

### 2.2 The report data path has latent defects that the new view would expose

`ReportCalculationService` contains two query bugs that are currently masked because no page renders the result:

1. **`getReportTrends()`** (line 130) queries `PerformanceData::whereIn('indicator_id', ...)` — the column is `performance_indicator_id` (`database/migrations/2025_10_14_080002_create_performance_data_table.php`). On MySQL this is `Unknown column 'indicator_id'`; the `show()` catch block would swallow it and redirect back with the same error flash the missing view produces now. On SQLite it does not throw, because SQLite treats a double-quoted unknown identifier as a string literal — verified directly:

   ```text
   select count(*) c from performance_data where indicator_id in ("x")
   => SQLSTATE[HY000]: General error: 1 no such column: indicator_id   (raw PDO)
   => count 0                                                  (Laravel builder)
   ```

   The Laravel builder silently returns `0` because it quotes the identifier as `"indicator_id"`. So the unit test suite (SQLite, `:memory:`) cannot catch this; only MySQL/production can.

2. **`getReportTrends()`** (line 141) averages `performance_percentage` — **that column does not exist** on `performance_data`. `PerformanceMeasurementController::calculate()` (line 267) writes to it via `\DB::table('performance_data')->upsert(...)`, which fails on this schema with `table performance_data has no column named performance_percentage` (verified). `ReportCalculationService` already documents this at line 71 ("performance_data has no performance_percentage column") and works around it in `achievementAverage()` — but `getReportTrends()` was not given the same treatment.

   `performance_data.period` is stored as `YYYY-MM` by `PerformanceDataFactory` but as `Y-m-d` by `DataCollectionController` (line 831). `whereYear('period', $year)` compiles to `strftime('%Y', period)`, which returns `NULL` for the `YYYY-MM` form — so trends would silently show zero data points for factory/legacy rows.

3. **`generateReportContent()`** (line 918) filters `performanceData` on `status = 'approved'`, but the `performance_data.status` enum is `draft|submitted|validated|rejected` (`2025_10_14_080002_create_performance_data_table.php`). No row can ever have status `approved`, so `report.content` is always generated from an empty indicator set. The related `PerformanceDataService` uses a `validation_status` column (`pending|validated`) that **also does not exist** on the table.

These are separate from the missing view but the new page renders `summary` and `trends`, so shipping the view without fixing them ships a page full of zeros — or, on MySQL, a page that redirects back with an error.

### 2.3 The Pint red is a dependency regression, not pre-existing debt

The handoff calls the 64 files "pre-existing". They are pre-existing *relative to our diff*, but CI has been red since 2026-11-25 and the cause is measurable:

| Pint version | Files flagged on this tree |
|---|---|
| v1.27.0 (pre-`ef70046`) | **1** (`app/Providers/AppServiceProvider.php`, `ordered_imports`) |
| v1.32.3 (current lock) | **64** |

The fixers are `fully_qualified_strict_types`, `ordered_imports`, `unary_operator_spaces`, `not_operator_with_successor_space`, `class_definition`, `braces_position`, `blank_line_after_namespace`, `single_line_after_imports` — all formatting-only. Pint's `fully_qualified_strict_types` fixer rewrites `\App\Models\AuditLog::create(...)` to an imported `AuditLog::create(...)`, which is exactly the change that resolves the "12× `\Log`/`\DB` root facade" lint noise. Running Pint is therefore not a cosmetic chore here; it is the fix for item 6 as well.

A blind `pint` run touches 40 files under `app/` (177 insertions, 116 deletions) plus `bootstrap/`, `config/`, `database/`, `routes/`, `tests/`. It was executed once during planning and reverted; the tree is clean.

## 3. Implementation Steps (Prove-It Sequence)

### Phase 1 — Regression tests (must fail first)

| Task | Description | Ref | Status |
|------|-------------|-----|--------|
| TASK-001 | New `tests/Feature/ReportShowViewTest.php`: authorized user with `sakip.reports.view` gets `200` from `route('sakip.reports.show', $report)` and the body contains the report title, the summary keys, and the indicator code. Must FAIL today (302 + error flash). | REQ-001 | [ ] |
| TASK-002 | Same file: a user without `sakip.reports.view` gets `403`; a user of another agency gets `403`. Pins that the new view does not widen `ReportPolicy::view()`. | CON-002 | [ ] |
| TASK-003 | New `tests/Feature/ReportCalculationQueryTest.php`: with a `performance_data` row attached to an indicator of the report, `ReportCalculationService::getReportTrends()` returns a non-zero `data_points` for the row's month, and `getReportData()['summary']['indicators_with_data']` is `>= 1`. Must FAIL today (`indicator_id` typo + `performance_percentage` typo + `YYYY-MM` period). | REQ-001, §2.2 | [ ] |
| TASK-004 | New `tests/Feature/IndicatorCollectionMethodTest.php`: `PUT sakip.indicators.update` with `collection_method = 'automatique'` returns `422` with an error on `collection_method`; with `document_review` returns `200`. Must FAIL today (free-text rule accepts anything). | REQ-002 | [ ] |
| TASK-005 | **VERIFY**: run the four new tests. All MUST fail for the stated reason, not for setup reasons. | — | [ ] |
| TASK-006 | **APPROVAL**: wait for explicit user confirmation before Phase 2. | — | [ ] |

### Phase 2 — Minimal root-cause remediation

| Task | Description | Ref | Status |
|------|-------------|-----|--------|
| TASK-010 | Create `resources/views/sakip/reports/show.blade.php` extending `layouts.modern`, mirroring `resources/views/sakip/reports/export/pdf.blade.php`: header (title, agency, period, creator, approver, status badge), summary grid (`total_indicators`, `indicators_with_data`, `average_performance`, `achieved_indicators`), indicator table (code, name, unit, target, realization, achievement), trend list, benchmark list, and the related-reports list. Reuse `$reportData['summary']`, `$reportData['trends']`, `$reportData['benchmarks']`, `$report->indicators`, `$relatedReports`. No new controller method, no new service call. | REQ-001 | [ ] |
| TASK-011 | `app/Services/ReportCalculationService.php`: fix `getReportTrends()` — `whereIn('indicator_id', ...)` → `whereIn('performance_indicator_id', ...)`; replace `$monthlyData->avg('performance_percentage')` with the existing `achievementAverage($monthlyData)` helper (same computation as the summary, which already handles the missing column); make the month filter tolerate both `YYYY-MM` and `Y-m-d` period formats. | §2.2 | [ ] |
| TASK-012 | `app/Http/Controllers/Sakip/ReportController.php`: in `generateReportContent()`, filter on `status = 'validated'` (the real enum value for approved performance data) instead of `status = 'approved'`; if the filter yields no rows, keep the indicator set but with empty performance data rather than dropping the indicators entirely. | §2.2 | [ ] |
| TASK-013 | `app/Http/Requests/Sakip/UpdatePerformanceIndicatorRequest.php`: replace the free-text `collection_method` rule with the same `Rule::in([...])` list as `StorePerformanceIndicatorRequest`, and add the matching `collection_method.in` message. Better: extract the list to one place both requests read, so the two can never drift again. | REQ-002 | [ ] |
| TASK-014 | `tests/Feature/AdminProtectedAccountTest.php`: replace `Str::password(16)` with a generator that guarantees the `Password::defaults()` rule (`min(12)`, `letters`, `mixedCase`, `numbers`, `symbols`). This removes a 1-in-91 random failure from the suite. Do not weaken any assertion. | REQ-004 | [ ] |
| TASK-015 | `composer.json` + `composer.lock`: **decide the Pint strategy** (see §4). Then make `php vendor/bin/pint --test --no-interaction` pass repository-wide. | REQ-003 | [ ] |
| TASK-016 | **VERIFY**: `php artisan test` (full suite, expect >= 389 + 6 new tests), `php vendor/bin/pint --test --no-interaction`, `php artisan config:clear`. All MUST be green. | CON-001, CON-003 | [ ] |
| TASK-017 | **APPROVAL**: wait for explicit user confirmation before closing. | — | [ ] |

### Phase 3 — Re-verification in a real browser

| Task | Description | Ref | Status |
|------|-------------|-----|--------|
| TASK-020 | Start the app against **MySQL** (not SQLite) — `docker compose up -d mysql` and point `.env` at it — and open `/sakip/reports/{id}`. Confirm the page renders with real numbers, not zeros, and that the trend row count is non-zero. SQLite cannot prove §2.2 fixed. | REQ-001, §2.2 | [ ] |
| TASK-021 | Confirm the `Lihat` button in `sakip/reports/index.blade.php` no longer produces a redirect-with-error. | REQ-001 | [ ] |
| TASK-022 | **APPROVAL**: wait for explicit user confirmation before closing. | — | [ ] |

## 4. Decision required: the Pint strategy (TASK-015)

This is the one genuine fork, and it is the user's call. Three options, measured:

| Option | What it does | Cost | Risk |
|---|---|---|---|
| **A. Auto-fix the tree** | Run `pint` (no `--test`) and commit the reformat of the 64 files. | ~64 files, +177/-116 lines under `app/`, plus `bootstrap/`, `config/`, `database/`, `routes/`, `tests/`. | Large diff mixing formatting with the functional fixes. The `fully_qualified_strict_types` fixer rewrites root-facade calls to imported ones — good, but it is a semantic-looking change inside a "formatting" commit. |
| **B. Pin Pint to `^1.27`** | Revert the pint bump in `composer.json`/`composer.lock` (back to the version CI was green on). | 2 files. | Re-introduces the dependency advisories that `ef70046` was created to clear. `composer audit --locked` currently reports **5 advisories** (exit 1) even on the current lock, so the audit job is already red — but re-pinning may add more. |
| **C. Add `pint.json`** | Pin a preset/rule set that reproduces the 1.27-era behaviour. | 1 new file. | Depends on Pint internals; the fixers are version-defined, so this needs verification on every Pint bump. Least explicit. |

**Recommendation: Option A.** It is the only option that keeps `composer audit` improving, does not depend on Pint internals, and resolves item 6's `\Log`/`\DB` lint noise with the tool that already owns formatting. The diff size is the price of a formatter-generated change, which is exactly what a formatter commit should be. To keep the diff reviewable, run it as **its own commit** (or two: one for the Pint reformat, one for the functional fixes) so the functional diff stays readable.

**Jev assessment** (advisory, `loop-breaker` preset): `root_cause = tooling-environment` with score **0.98** confidence; recommended action `rollback-git` / `ask-human` — i.e. this is an environment regression to be resolved deliberately, not by another blind edit. `is_stuck = noul (0.14)`, so the loop-breaker does not force a rollback.

Two constraints that push against Option B: `CONSTRAINTS.md` requires `composer audit --locked` to be green, and `ef70046` exists precisely because 21 advisories had to be cleared. Option A keeps that direction.

## 5. Files Affected

- **FILE-001**: `resources/views/sakip/reports/show.blade.php` — new. The missing view.
- **FILE-002**: `app/Services/ReportCalculationService.php` — `getReportTrends()` column names and achievement computation.
- **FILE-003**: `app/Http/Controllers/Sakip/ReportController.php` — `generateReportContent()` status filter (`approved` → `validated`).
- **FILE-004**: `app/Http/Requests/Sakip/UpdatePerformanceIndicatorRequest.php` — `collection_method` rule.
- **FILE-005**: `app/Http/Requests/Sakip/StorePerformanceIndicatorRequest.php` — only if the shared vocabulary is extracted (TASK-013).
- **FILE-006**: `tests/Feature/AdminProtectedAccountTest.php` — deterministic password fixture.
- **FILE-007**: `tests/Feature/ReportShowViewTest.php` — new.
- **FILE-008**: `tests/Feature/ReportCalculationQueryTest.php` — new.
- **FILE-009**: `tests/Feature/IndicatorCollectionMethodTest.php` — new.
- **FILE-010**: `composer.json`, `composer.lock` — only under Option B.
- **FILE-011**: the 64 Pint-flagged files — only under Option A.

## 6. Item 6: the pi-lens / intelephense findings, triaged

All findings were reproduced with an LSP probe on the five files this work touches.

| Finding | Files | Verdict |
|---|---|---|
| `Undefined type 'Log'` / `'DB'` (root facade `\Log::`) | 12 files in `app/`, 50 occurrences; **0 in our 5 changed files**; our diff *removed* 11 `\Log::` and 1 `\DB::` | **False positive** — PHP resolves `\Log` through the aliased facade at runtime; `php -l` passes and 389 tests pass. Pint's `fully_qualified_strict_types` fixer converts these to imported calls, which is why Option A also clears this noise. |
| `Undefined method 'id'` on `auth()->id()` | `app/Traits/WithDatabaseTransactions.php` lines 48, 61, 96, 116 | **False positive** — `auth()` returns `AuthManager`, whose `__call` forwards to the guard. Not in our diff's changed lines. |
| `hasRole` / `isAdmin` unresolved (Spatie trait) | `app/Http/Controllers/Sakip/TargetController.php` (3× `Undefined method 'can'`) | **False positive** — `User` uses `Spatie\Permission\Traits\HasRoles`; `User::isAdmin()` is defined at `app/Models/User.php:67`. |
| TS/CSS parser reading Blade `@if`/`@json`/`{{ }}` inside `<script>`/`<style>` | Blade files | **Not reproducible as a blocker.** A probe of `sakip/reports/index.blade.php` and `export/pdf.blade.php` returns only 3 `typos` findings (Indonesian words: `Periode`, `sistem`). The Blade-in-script noise did not fire. |
| `typos`: `strategis` → `strategies`, `Periode` → `Period` | 15 findings across the 5 files | **False positive by design** — Indonesian domain vocabulary. `CONTEXT.md` fixes "Sasaran Strategis" as the canonical term. This is the one finding class that would benefit from a `typos` dictionary or `lsp.disabledServers: ["typos"]`, which is a **machine-level config, not a repo change**, and therefore out of scope for this plan. |

No `pi-lens-ignore` comment is written anywhere. `CONSTRAINTS.md` §2 rule 1 forbids suppressions, and the false positives are already explained by `php -l` plus a green suite.

## 7. Testing Strategy & Edge Cases

- **TEST-001**: Report show page returns 200 and renders report title, agency, period, status, summary numbers, indicator table, and the related-reports list.
- **TEST-002**: Report show page returns 403 for a user of another agency and for a user lacking `sakip.reports.view` (403, not 404 — the policy forbids, it does not hide existence).
- **TEST-003**: Report show page for a report with **no indicators** renders an empty state and does not error.
- **TEST-004**: `getReportTrends()` returns a non-zero `data_points` for a `performance_data` row whose `period` is `YYYY-MM` **and** for one whose `period` is `Y-m-d`.
- **TEST-005**: `generateReportContent()` includes indicators whose performance data has `status = 'validated'` (and excludes `draft`).
- **TEST-006**: `UpdatePerformanceIndicatorRequest` rejects an out-of-vocabulary `collection_method` with `422` and an error on `collection_method`; accepts all six canonical values.
- **TEST-007**: `AdminProtectedAccountTest` passes 20 consecutive runs (the current 1-in-91 flake disappears).
- **TEST-008**: Full suite stays green; `pint --test` passes repository-wide.

## 8. Risks & Assumptions

- **RISK-001** (TASK-011): `achievementAverage()` needs a `Target` for each `PerformanceData` row to compute achievement; rows without a target yield `null` and are filtered out. A report whose indicators have no targets will show `average_performance = 0.0`. That is the same behavior the summary already has — consistency is the goal, not a new number.
- **RISK-002** (TASK-012): changing the status filter from `approved` to `validated` changes what `report.content` contains for existing rows. Any report generated while the filter was `approved` stored an empty indicator set. Mitigation: the change is additive for future reports; historical `content` blobs are not rewritten.
- **RISK-003** (TASK-010): the new view renders `$reportData['benchmarks']`, whose `regional` value is hardcoded `0.0` (`calculateRegionalPerformance()` returns `0.0` because `instansis` has no `region_id`). The view must not present a fabricated regional benchmark — it shows `0.0` with the same label the export uses, or omits the row. **Decision needed at implementation time; default: render only the benchmarks that carry a real value, and label the regional row as unavailable.**
- **RISK-004** (TASK-011): `performance_data.period` has two storage formats in the wild (`YYYY-MM` from the factory and legacy paths, `Y-m-d` from `DataCollectionController`). The month filter must accept both, or trends stay empty for half the rows. The migration to a single format is a separate, larger piece of work and is **not** in this plan.
- **RISK-005** (TASK-014): changing the password fixture in `AdminProtectedAccountTest` touches a file this work has not touched so far, and that file encodes a security contract (protected-account rules). The change must be limited to the *generator*, never to an assertion.
- **RISK-006** (§4 Option A): the Pint reformat touches files that other work in flight (`docs/prd/prd-evidence-integrity-locking.md`, `tests/Feature/MasterDataInstitutionIsolationTest.php` are currently modified in the working tree) may also touch. The reformat should be committed on its own so it can be dropped independently if it collides.
- **ASSUMPTION-001**: `report_type` values in the wild include `quarterly_report`, `performance`, `compliance`, `audit`, `executive`, `operational`, `trend`, and the form values `monthly|quarterly|semester|annual|custom`. `ReportPolicy::hasReportTypePermission()` maps the second group to the "no type-level restriction" default. The new view renders whatever `report_type` is stored and must not assume one shape.
- **ASSUMPTION-002**: the `Lihat` link must keep working for `report_type` values that the policy allows; the view must not add a second, narrower gate.

## 9. Rollback Strategy

- Each phase is a separate commit. Phase 2 is revertible per file.
- The Pint reformat (Option A) is a standalone commit and can be dropped with `git revert` without touching the functional fixes.
- `TASK-011`/`TASK-012` change report calculations, not report storage; reverting them restores the previous (broken) numbers, never corrupts data.
- The new view is additive; removing it restores the current 302-with-error behaviour, which is why the view must not be committed without `TASK-001`/`TASK-002` green.

## 10. Out of Scope

- The `performance_data.period` format unification (`YYYY-MM` vs `Y-m-d`).
- The missing `performance_percentage` / `calculated_at` columns that `PerformanceMeasurementController::calculate()` writes via `upsert` — a separate migration with its own data backfill.
- The missing `validation_status` column that `PerformanceDataService` reads and writes.
- `instansis.region_id` (the regional benchmark has no data source).
- A machine-level `typos` dictionary for Indonesian vocabulary (pi-lens config, not a repo change).
