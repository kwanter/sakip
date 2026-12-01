---
goal: Fix SAKIP UI form validation, database schema mismatch, raw JSON response, and duplicate alert bugs found during browser testing
version: 1.0
date_created: 2026-12-01
-12-01
status: "In Review"
tags: ["bug-fix", "remediation", "patch", "tdd", "sakip-ui"]
---

# Introduction

![Status: In Review](https://img.shields.io/badge/status-In_Review-orange)

End-to-end browser testing of SAKIP with `ego-browser` on `http://127.0.0.1:8000` uncovered four blocking and visual bugs across core creation workflows:

1. **Program creation fails validation**: `ProgramFormRequest` requires `tahun_mulai` and `tahun_selesai`, whereas the `programs` table, `Program` model, and Blade forms (`create.blade.php`, `edit.blade.php`) use `tahun`, `anggaran`, and `penanggung_jawab`. Validation redirects also clear the dynamic `Sasaran Strategis` dropdown in `program/create.blade.php`.
2. **Performance Indicator creation crashes with SQL error and leaks internals**: `PerformanceIndicatorController::store()` writes `measurement_type`, which was omitted from migration `2025_10_23_add_kegiatan_and_measurement_type_to_performance_indicators.php` despite its docblock. On failure, `store()` concatenates `$e->getMessage()` into the session error flash, exposing raw SQL and the local database path.
3. **Report creation returns raw JSON to browser users and breaks for Super Admin**: `ReportController::store()` unconditionally returns `JsonResponse` even on standard HTML form submissions, `ReportController::create()` queries `where('instansi_id', null)` for Super Admin (yielding zero indicators), and `store()` writes `instansi_id = null` into a `NOT NULL` column.
4. **Duplicate flash alert banners**: `layouts/modern.blade.php` already renders `session('success')`, `session('error')`, `session('warning')`, and `$errors->any()`, while child Blade views duplicate those alert blocks inside `@section('content')`.

## 1. Requirements & Constraints (Fix Constraints)

- **REQ-001**: Program creation and editing via the web UI (`tahun`, `anggaran`, `penanggung_jawab`, `sasaran_strategis_id`) must pass validation and persist to `programs`, and `program/create.blade.php` must restore `old('sasaran_strategis_id')` after a validation redirect.
- **REQ-002**: Performance Indicator creation and editing must persist `measurement_type` cleanly without SQL errors, restore `old()` target and cascade selections on validation redirect, and never expose `$e->getMessage()`, raw SQL, or filesystem paths in user-facing flash alerts.
- **REQ-003**: Report creation via standard browser `POST` must handle HTML redirects (`302` with validation errors or success flash), support Super Admin indicator selection and non-null `instansi_id` resolution, and prevent invalid empty-indicator submits in the UI.
- **REQ-004**: Flash banners (`success`, `error`, `$errors`) must render exactly once per page for views extending `layouts/modern.blade.php`.
- **CON-001**: Backward compatibility with existing feature tests (`MasterDataInstitutionIsolationTest`, `IndicatorTenantBindingTest`, `ReportStoreFlowTest`, `ReportTemplateInstitutionIsolationTest`) must be preserved. JSON callers (`expectsJson()`) to `sakip.reports.store` and `sakip.program.*` must continue receiving their existing JSON contracts.
- **CON-002**: Tenant isolation (`InstansiScope` and `TenantRule::ownInstansi`) and `Super Admin` cross-instansi authority must remain enforced on all writes.
- **CON-003**: All code and tests must pass `php vendor/bin/pint --test --no-interaction` and `php artisan test` with zero skipped or relaxed assertions.

## 2. Implementation Steps (Prove-It Sequence)

> **EXECUTION DIRECTIVE FOR AI AGENTS (`/tdd-write-code`):**
> Execute this plan phase by phase. Run the verification task at the end of each phase. Stop and wait for explicit user confirmation before proceeding to the next phase.

### Implementation Phase 1: Test Writing (Prove-It Regression Tests)

- **GOAL-001:** Write automated feature tests reproducing all four issues so each fails for the expected root cause before production edits begin.

| Task     | Description                                                                                                                                                                                    | Ref ID  | Completed | Date |
| -------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------- | --------- | ---- |
| TASK-001 | Add failing tests in `tests/Feature/ProgramWebFormFlowTest.php` submitting UI payload (`tahun`, `anggaran`, `penanggung_jawab`, `sasaran_strategis_id`) to `sakip.program.store` and `update` | REQ-001 | [x] | 2026-12-01 |
| TASK-002 | Add failing tests in `tests/Feature/IndicatorWebFormFlowTest.php` asserting `sakip.indicators.store` persists `measurement_type` and `update` saves `measurement_type` without SQL error      | REQ-002 | [x] | 2026-12-01 |
| TASK-003 | Add failing tests in `tests/Feature/ReportWebFormFlowTest.php` asserting HTML `POST` to `sakip.reports.store` returns `302` redirect (both valid and invalid) and works for Super Admin       | REQ-003 | [x] | 2026-12-01 |
| TASK-004 | Add failing tests in `tests/Feature/LayoutSingleAlertBannerTest.php` asserting `session('success')` and validation `$errors` render once on `sakip.sasaran-strategis.index` and `program.create` | REQ-004 | [x] | 2026-12-01 |
| TASK-005 | **VERIFY**: Run `php artisan test tests/Feature/ProgramWebFormFlowTest.php tests/Feature/IndicatorWebFormFlowTest.php tests/Feature/ReportWebFormFlowTest.php tests/Feature/LayoutSingleAlertBannerTest.php`. All new regression tests **MUST FAIL (RED)**. | - | [x] | 2026-12-01 |
| TASK-006 | **APPROVAL**: Wait for explicit user confirmation to proceed to Phase 2.                                                                                                                       | -       | [x] | 2026-12-01 |

### Implementation Phase 2: Minimal Root Cause Remediation

- **GOAL-002:** Apply minimal surgical fixes for each verified root cause while maintaining existing JSON and tenant-isolation contracts.

| Task     | Description                                                                                                                                                                                                                   | Ref ID           | Completed | Date |
| -------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------- | --------- | ---- |
| TASK-007 | Update `app/Http/Requests/Sakip/ProgramFormRequest.php` to validate `tahun`, `anggaran`, and `penanggung_jawab`, making `tahun_mulai`/`tahun_selesai` optional aliases when `tahun` is present (preserving `MasterDataInstitutionIsolationTest`) | REQ-001, CON-001 | [x] | 2026-12-01 |
| TASK-008 | Update `resources/views/sakip/program/create.blade.php` to preserve `old('sasaran_strategis_id')` and auto-dispatch the `instansi_id` cascade change event on load when `old('instansi_id')` is set                          | REQ-001          | [x] | 2026-12-01 |
| TASK-009 | Create migration `database/migrations/2026_12_01_000001_add_measurement_type_to_performance_indicators_table.php` checking `Schema::hasColumn('performance_indicators', 'measurement_type')` and adding nullable `string('measurement_type', 50)` | REQ-002 | [x] | 2026-12-01 |
| TASK-010 | Update `app/Http/Controllers/Sakip/PerformanceIndicatorController.php`: include `measurement_type` in `update()` and replace `$e->getMessage()` flash concatenation in `store()` (line 263-264) with a safe generic Indonesian message; restore `old()` cascade/targets in `resources/views/sakip/indicators/create.blade.php` | REQ-002, CON-002 | [x] | 2026-12-01 |
| TASK-011 | Update `app/Http/Controllers/Sakip/ReportController.php`: in `create()`, load all active indicators when `$user->isAdmin()` (or scope by `instansi_id` otherwise); in `store()`, resolve `instansi_id` from selected indicator when `$user->isAdmin()` and return `redirect()` for non-JSON requests while keeping `JsonResponse` for `expectsJson()` | REQ-003, CON-001, CON-002 | [x] | 2026-12-01 |
| TASK-012 | Update `resources/views/sakip/reports/create.blade.php` to preserve `old()` inputs (`title`, `report_type`, `category`, `period`, `description`, `format`, `indicators`, checkboxes) and disable submit when `$indicators->isEmpty()` | REQ-003 | [x] | 2026-12-01 |
| TASK-013 | Remove redundant `@if(session('success'))`, `@if(session('error'))`, and `@if($errors->any())` alert blocks in child views extending `layouts.modern` (`resources/views/sakip/**` and `resources/views/admin/**`), keeping `layouts/modern.blade.php` as single flash source | REQ-004 | [x] | 2026-12-01 |
| TASK-014 | **VERIFY**: Run `php artisan migrate`, `php artisan test`, and `php vendor/bin/pint --test --no-interaction`. All regression tests and the full suite **MUST PASS (GREEN)**. Re-verify flows in `ego-browser`. | CON-003 | [x] | 2026-12-01 |
| TASK-015 | **APPROVAL**: Wait for explicit user confirmation before completing remediation.                                                                                                                                             | -       |    [ ]    |      |

## 3. Rollback Strategy

- **RBCK-001**: Run `php artisan migrate:rollback --step=1` to remove the `measurement_type` column migration if schema rollback is required.
- **RBCK-002**: Revert targeted commits on `ProgramFormRequest.php`, `PerformanceIndicatorController.php`, `ReportController.php`, and the Blade views using `git revert <commit-sha>`.
- **RBCK-003**: Run `php artisan view:clear` and `php artisan config:clear` after rollback so compiled Blade templates match the reverted views.

## 4. Dependencies

- **DEP-001**: Existing `InstansiScope` and `TenantRule::ownInstansi` authorization rules.
- **DEP-002**: Existing `RunInTransaction` / `Controller` transaction helper behavior used by `ProgramController`.
- **DEP-003**: Existing test suite baseline (`MasterDataInstitutionIsolationTest`, `IndicatorTenantBindingTest`, `ReportStoreFlowTest`, `ReportTemplateInstitutionIsolationTest`).

## 5. Files Affected

- **FILE-001**: `app/Http/Requests/Sakip/ProgramFormRequest.php` - align validation rules with `programs` schema (`tahun`, `anggaran`, `penanggung_jawab`) while keeping `tahun_mulai`/`tahun_selesai` compatible.
- **FILE-002**: `resources/views/sakip/program/create.blade.php` - restore `old('sasaran_strategis_id')` and auto-trigger cascade load on validation errors.
- **FILE-003**: `database/migrations/2026_12_01_000001_add_measurement_type_to_performance_indicators_table.php` - add missing `measurement_type` column safely.
- **FILE-004**: `app/Http/Controllers/Sakip/PerformanceIndicatorController.php` - save `measurement_type` on update and remove `$e->getMessage()` leak from flash error.
- **FILE-005**: `resources/views/sakip/indicators/create.blade.php` - restore `old()` values for `targets` and `sasaran_strategis_id`.
- **FILE-006**: `app/Http/Controllers/Sakip/ReportController.php` - support Super Admin indicator loading and `instansi_id` resolution, plus HTML redirect responses for web form POSTs.
- **FILE-007**: `resources/views/sakip/reports/create.blade.php` - preserve `old()` inputs and guard submit when no indicators exist.
- **FILE-008**: Child Blade views under `resources/views/sakip/` and `resources/views/admin/` extending `layouts.modern` - remove duplicate flash and error alert blocks.
- **FILE-009**: New feature test files (`ProgramWebFormFlowTest.php`, `IndicatorWebFormFlowTest.php`, `ReportWebFormFlowTest.php`, `LayoutSingleAlertBannerTest.php`).

## 6. Testing Strategy & Edge Cases

- **TEST-001**: Test `Program` store and update with UI fields (`tahun`, `anggaran`, `penanggung_jawab`) AND with legacy test payload (`tahun_mulai`, `tahun_selesai` without `tahun`, verifying `$program->tahun` is not overwritten).
- **TEST-002**: Test `PerformanceIndicator` store and update with valid `measurement_type` (`percentage`, `number`, `ratio`, `index`) and null `measurement_type`, plus simulated exception asserting session `error` never contains `SQLSTATE` or filesystem paths.
- **TEST-003**: Test `ReportController::store()` both via standard `post()` (`302` redirect to `sakip.reports.show` or back with session errors) and via `postJson()` (`200` / `422` JSON), for both `Data Collector` (instansi-bound) and `Super Admin` (`instansi_id === null`).
- **TEST-004**: Verify `ReportController::store()` when Super Admin selects indicators belonging to multiple institutions or zero indicators, ensuring deterministic `instansi_id` validation/resolution without `NOT NULL` DB crashes.
- **TEST-005**: Assert rendered HTML on `sakip.sasaran-strategis.index`, `sakip.program.create`, and `sakip.indicators.create` renders at most one alert container per flash/error type.

## 7. Risks & Assumptions

- **RISK-001**: Removing duplicate `@if(session('success'))` / `@if($errors->any())` blocks from child views could hide alerts on views that do NOT extend `layouts.modern` (such as `layouts.app` or standalone views). Mitigation: verify `@extends('layouts.modern')` on each file before removing its local alert block.
- **RISK-002**: Adding `measurement_type` in a new migration requires checking `Schema::hasColumn` first in case any environment manually added it.
- **RISK-003**: For Super Admin creating a report (`$user->instansi_id === null`), deriving `report.instansi_id` from selected indicators assumes selected indicators belong to one instansi (or requires an explicit `instansi_id` field when Super Admin creates a report). Mitigation: add optional/required `instansi_id` resolution check in `ReportController::store()` and verify in `TASK-011`.
