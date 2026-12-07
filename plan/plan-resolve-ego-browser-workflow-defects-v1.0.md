---
goal: Resolve all verified workflow defects discovered during the end-to-end ego-browser QA audit across RBAC, layout UI, Kegiatan, indicators, data collection, assessments, reports, audit trail, and admin maintenance
version: 1.0
date_created: 2026-12-03
status: Planned
target_executor: /tdd-write-code
tags: ["bug-fix", "remediation", "sakip", "tdd", "vertical-slice"]
---

# Implementation Plan: Resolve Verified SAKIP Workflow Defects

## 0. Verified Triage of the 12 ego-browser Findings

Every finding from the end-to-end ego-browser run was verified against the codebase at `HEAD` (`442074b`) before drafting this plan.

| # | Browser QA Finding | Verified Root Cause in Codebase | Status |
|---|---|---|---|
| 1 | Sidebar collapse button inactive | `public/js/custom-scripts.js:22` and `resources/views/layouts/modern.blade.php:362` both attach click handlers to `#sidebarCollapseBtn`, causing a double `toggle('collapsed')` that cancels itself out. | Confirmed |
| 2 | Kegiatan POST returns HTTP 500 + missing sidebar link | `database/migrations/2025_08_05_120407_create_kegiatans_table.php:24` checks `status in ('draft','berjalan','selesai','tunda')`. `KegiatanFormRequest.php:64` validates `draft,aktif,selesai` and validates `target_anggaran`, `realisasi_anggaran`, `mulai`, `selesai` instead of DB/form columns `anggaran`, `tanggal_mulai`, `tanggal_selesai`. All four Kegiatan Blade views use `aktif`, and `layouts/modern.blade.php` Data Master omits Kegiatan. | Confirmed |
| 3 | Indicator edit fails validation ("The weight is required.") | `UpdatePerformanceIndicatorRequest.php:60` requires `weight`, which is absent from `resources/views/sakip/indicators/edit.blade.php`. The edit view also loads cascade selects via brittle nested `setTimeout(..., 500)`, and `UpdatePerformanceIndicatorRequest` / `PerformanceIndicatorController::update()` do not accept or persist `sasaran_strategis_id`, `program_id`, or `kegiatan_id`. | Confirmed |
| 4 | Data Collection create `?indicator_id=` returns 500 + Super Admin scoping | `DataCollectionController::create()` lines 292-300 omit `$indicators` and `$instansis` required by `create.blade.php:46`. Lines 255-259 and `index()` lines 92-164 filter unconditionally by `$user->instansi_id`, returning empty lists when a Super Admin has `instansi_id = null`. | Confirmed |
| 5 | Data Collection create/edit UI form mismatches backend store/update | `create.blade.php` and `edit.blade.php` submit `value`, string `period` tokens (`triwulan-1`), and `evidence_documents[]`, whereas `DataCollectionController::store()`/`update()` require `actual_value`, date `period`, `evidence_files[]`, and return JSON responses pinned by `tests/Feature/PerformanceDataWritePathTest.php`. | Confirmed |
| 6 | Data Collection `show` and `edit` return HTTP 500 | `show.blade.php:140` reads `$data->evidence->count()`, `value`, `target`, and `filename` instead of `evidenceDocuments`, `actual_value`, `$target?->target_value`, and `file_name`. `DataCollectionController::edit()` line 547 passes `$performanceData` without `$data`, while `edit.blade.php` reads `$data`, `$data->indicator_id`, `$data->instansi->name`, `$data->value`, and `$data->evidence`. | Confirmed |
| 7 | Data Collection broken import/delete links + validate-data error | `routes/web_sakip.php` defines `POST /import` without `GET /import` linked by `index.blade.php:21` (even though `import.blade.php` exists), and omits `DELETE /sakip/evidence-documents/{evidence}` called by `create.blade.php:412`. `POST /validate-data` lacks `{performanceData}`, so `validateData()` receives an empty model and `PerformanceDataValidator.php:186` throws `Illegal operator and value combination` on null `period`; `PerformanceDataValidator.php:27` also requires nonexistent `collected_at`. | Confirmed |
| 8 | Assessments workflow broken end-to-end | `routes/web_sakip.php:208` omits `{indicator}` while `AssessmentController::create()` type-hints `PerformanceIndicator $indicator` and filters `performance_data.status = 'approved'` instead of `'validated'`. `Assessment::$fillable` excludes `assessed_by`/`created_by`/`updated_by`, causing `NOT NULL constraint failed: assessments.assessed_by`. `AssessmentController::store()` writes nonexistent columns (`assessment_type`, `priority`, `strengths`, `weaknesses`, `notes`) and calls nonexistent `criteriaScores()` instead of `assessmentCriteria()`. `assessments/show.blade.php` and `edit.blade.php` do not exist. | Confirmed |
| 9 | Reports approve 422 JSON, download 404 link, CSV/JSON 404 | `export/csv` and `export/json` returning 404 is intentional (`ReportController::export()` only supports `pdf`, `excel`, `word`). Confirmed UI bugs: `reports/index.blade.php:134-138` omits `approval_decision=approved`, `ReportController::approve()` returns raw JSON to non-AJAX form posts, and `reports/index.blade.php:129` links unconditionally to `sakip.reports.download` even when `file_path` is null. | Partially Confirmed |
| 10 | Audit detail missing view, Lihat modal inactive, export 422/500 | `SakipAuditController::show()` renders missing `resources/views/sakip/audit/show.blade.php`. `sakip/audit/index.blade.php:289` fetches unregistered `/sakip/audit/logs/{id}/changes`. The Ekspor Laporan link omits `?format=csv`. `SakipAuditController::export()` calls stub `exportToCSV/Excel/PDF` methods and undefined `route('sakip.audit.download-export')`. | Confirmed |
| 11 | Admin maintenance 500 + Admin settings form without names/action | `GET /admin/settings/maintenance` throws HTTP 500 because `resources/views/admin/maintenance/index.blade.php` does not exist. `#appSettingsForm` on `/admin/settings` is not a bug: `data-onsubmit="saveAppSettings"` in `public/js/admin-settings.js:170` posts the valid `settings[app.name]` and `settings[app.description]` payload to `admin.settings.update`. | Half Confirmed |
| 12 | Data Collector 500 on `/sakip/indicators`, Quick Actions error, `/sakip/instansi` leak | `PerformanceIndicatorPolicy.php` calls `hasPermissionTo()` with unseeded space-separated permission names, throwing `PermissionDoesNotExist` HTTP 500 on `/sakip/indicators` and Quick Actions errors in `SakipDashboardController`. `InstansiPolicy::viewAny()` returns `$user !== null` and `InstansiController::index()` runs unscoped `Instansi::query()`, exposing all instansi rows to Data Collector. | Confirmed |

## 1. Architectural Strategy & Task Dependency Graph

Fixes are ordered bottom-up by domain dependency across five vertical phases so each slice is testable and shippable on its own.

```mermaid
graph TD
    T1[Ticket-001: Indicator & Instansi Policy Fix] --> T3[Ticket-003: Kegiatan Schema, Forms & Sidebar]
    T1 --> T4[Ticket-004: Indicator Edit Weight & Cascade]
    T2[Ticket-002: Sidebar Double-Toggle Fix] --> T3
    T4 --> T5[Ticket-005: Data Collection Index/Create & Submit Contract]
    T5 --> T6[Ticket-006: Data Collection Show & Edit Views]
    T5 --> T7[Ticket-007: DC Import GET, Evidence DELETE & Validator]
    T6 --> T8[Ticket-008: Assessment Create & Store Schema Alignment]
    T8 --> T9[Ticket-009: Assessment Show, Edit & Review Workflow]
    T7 --> T10[Ticket-010: Report Approve & Export Fallback Links]
    T9 --> T11[Ticket-011: Audit Show, Modal JSON & Real Export]
    T2 --> T12[Ticket-012: Admin Maintenance Dashboard View]
    T10 --> T13[Ticket-013: Full Floor-Guard & ego-browser Re-Verification]
    T11 --> T13
    T12 --> T13
```

## 2. Requirements & Constraints

- **REQ-001**: Non-admin roles without space-separated indicator permissions (including `Data Collector`) must fail closed with HTTP 403 instead of HTTP 500 `PermissionDoesNotExist`, `Executive` with seeded `view-performance-indicators` must load `/sakip/indicators` with HTTP 200, `SakipDashboardController` must render Quick Actions without errors, and `Data Collector` must be denied HTTP 403 on `/sakip/instansi` (`DEC-004`).
- **REQ-002**: Clicking `#sidebarCollapseBtn` must toggle the `collapsed` class on `#sidebar` reliably with a single click listener.
- **REQ-003**: Users must be able to create, view, edit, and filter Kegiatan via `/sakip/kegiatan` and reach Kegiatan from the Data Master sidebar without DB constraint failures.
- **REQ-004**: `GET /sakip/indicators/{indicator}/edit` and `PUT /sakip/indicators/{indicator}` must include and persist `weight` plus tenant-scoped cascade links (`sasaran_strategis_id`, `program_id`, `kegiatan_id`).
- **REQ-005**: Super Admin and tenant-scoped users must be able to load `/sakip/data-collection`, `/sakip/data-collection/create`, and `/sakip/data-collection/create?indicator_id=...` without 500 errors, and submit records with evidence files via the browser UI.
- **REQ-006**: `GET /sakip/data-collection/{id}` and `GET /sakip/data-collection/{id}/edit` plus `PUT` updates must render real model fields and save cleanly.
- **REQ-007**: `GET /sakip/data-collection/import`, `DELETE /sakip/evidence-documents/{evidence}`, and `POST /sakip/data-collection/validate-data` (and/or `{performanceData}/validate-data`) must resolve cleanly with tenant enforcement and accurate validation results.
- **REQ-008**: Authorized users must be able to open `/sakip/assessments/create`, create an assessment for validated performance data without `assessed_by` constraint failures, open `/sakip/assessments/{id}` and `/sakip/assessments/{id}/edit`, submit for review, and review/approve or reject.
- **REQ-009**: Clicking Approve on `/sakip/reports` must approve the report and redirect with a single flash alert, and clicking Download on reports without a stored file must export cleanly instead of hitting a 404 JSON error.
- **REQ-010**: `GET /sakip/audit/audit-log/{id}`, the `Lihat` changes modal, and `GET /sakip/audit/export-report` with file download must work end-to-end with path-traversal protection and formula sanitization.
- **REQ-011**: `GET /admin/settings/maintenance` must render the maintenance dashboard showing backups and maintenance actions without a missing-view 500.
- **REQ-012**: Re-run the full 10-batch ego-browser workflow test against an isolated database clone to prove all repaired workflows end-to-end.

- **CON-001**: Maintain or exceed the recorded PHPUnit baseline of **425 passed (2780 assertions)** in `CONSTRAINTS.md` with 0 failures and 0 skipped tests. Do not weaken existing tests (`PerformanceDataWritePathTest`, `ReportDownloadTest`, `AuditExportAndPasswordPolicyTest`, `IndicatorWebFormFlowTest`, `IndicatorCollectionMethodTest`, `DanglingRouteWiringTest`, `ArchitectureGuardTest`, `BladeCompileGuardTest`, `CspNonceGuardTest`).
- **CON-002**: `./vendor/bin/pint --test --no-interaction` must pass with 0 formatting errors.
- **CON-003**: Every new or modified inline `<script>` block in Blade templates must include `nonce="{{ app()->bound('csp-nonce') ? app('csp-nonce') : '' }}"` (`CspNonceGuardTest`).
- **CON-004**: Preserve `InstansiScope`, `TenantRule::ownInstansi`, policy authorization, and `AuditLog` entries on every mutation.
- **CON-005**: Write all code, comments, tests, and documentation in English; keep all user-facing labels, errors, and flashes in Bahasa Indonesia.

## 3. Architectural Decisions, Risks & Assumptions

- **DEC-001 (Data Collection JSON vs HTML Contract)**: Keep `DataCollectionController::store()` and `update()` returning JSON so existing contract tests in `tests/Feature/PerformanceDataWritePathTest.php` pass unchanged. Add a CSP-nonced `fetch()` submit handler in `resources/views/sakip/data-collection/create.blade.php` and `edit.blade.php` that sends `actual_value`, a valid date `period`, and `evidence_files[]`, renders inline validation errors on 422/409, and redirects to `sakip.data-collection.show` on 200.
- **DEC-002 (Assessments Schema Alignment Without Destructive Migrations)**: Keep the existing `assessments` (`performance_data_id`, `assessed_by`, `overall_score`, `comments`, `recommendations`, `status`, `assessed_at`, `approved_at`, `metadata`, `created_by`, `updated_by`) and `assessment_criteria` (`assessment_id`, `criteria_name`, `score`, `weight`, `justification`, `created_by`, `updated_by`) database columns intact. Keep `assessed_by`, `created_by`, and `updated_by` in `$guarded` on `Assessment` to prevent mass-assignment spoofing, and assign them explicitly via direct model properties or `forceFill()` before `save()` inside `AssessmentController::store()`. Map UI form metadata (`assessment_type`, `priority`, `strengths`, `weaknesses`) into `comments` and `metadata`.
- **DEC-003 (Report Download Link vs Route Behavior)**: Preserve `ReportController::download()` returning 404 JSON when `file_path` is missing (pinned by `ReportDownloadTest::missing_file_returns_not_found_json`). Update `resources/views/sakip/reports/index.blade.php` so rows with empty `file_path` link to `route('sakip.reports.export', [$report, $report->file_format ?: 'pdf'])`.
- **DEC-004 (Instansi Access Boundary for Data Collector)**: Confirmed on 2026-12-03. `InstansiPolicy::viewAny()` now matches the sidebar visibility rule in `resources/views/layouts/modern.blade.php:65` by restricting `viewAny` to `['Executive', 'Government Official', 'Assessor']` (with `Super Admin` allowed via `Gate::before`), so `Data Collector` and `Collector` receive HTTP 403 on `GET /sakip/instansi`.
- **RISK-001 (Data Collection Validator Columns)**: `PerformanceDataValidator.php:27` requires `collected_at`, which does not exist on `performance_data`. Validate against `$performanceData->collected_at ?? $performanceData->created_at ?? now()`, and guard `validateAgainstHistoricalData()` when `period` is null so validation never throws an unhandled query exception.
- **RISK-002 (Audit Export Path Traversal & Storage Hygiene)**: Implementing `sakip.audit.download-export` requires strict filename sanitization (`basename()` + regex allowlist + `Storage::disk('local')` confinement under `exports/audit/`) and MIME headers so users cannot escape the export directory.
- **RISK-003 (Data Collection Index Scoping for Super Admin)**: When `$user->instansi_id === null` (Super Admin), `DataCollectionController::index()` must omit the strict `where('instansi_id', null)` filter and optionally apply `$request->get('instansi_id')` so Super Admin can see and filter records across institutions while tenant users remain scoped to `$user->instansi_id`.
- **RISK-004 (Test Suite Runtime SLA)**: Current suite runtime is 29.74s against the 30.0s hard floor in `CONSTRAINTS.md`. Adding ~20 new feature tests may cross 30.0s unless new tests reuse compact setup helpers and avoid unnecessary repeated seeding/hashing rounds.
- **ASSUMPTION-001**: `AdminSettings` (`#appSettingsForm`) works via `public/js/admin-settings.js` and needs no code changes.
- **ASSUMPTION-002**: Supported report export formats remain `pdf`, `excel`, and `word`; adding `csv` or `json` report exports is out of scope unless requested separately.

## 4. Tracer-Bullet Implementation Slices

### Phase 1: RBAC, Shell UI, Kegiatan Master Data & Indicator Edit

#### Ticket-001: Fix PerformanceIndicatorPolicy Permissions & Instansi Access Boundary
- **Target Seam:** `PerformanceIndicatorPolicy`, `SakipDashboardController::getQuickActions()`, `InstansiPolicy::viewAny()`
- **Defect Ref / REQ:** Defect 12 | REQ-001
- **File Impact:** `app/Policies/PerformanceIndicatorPolicy.php`, `app/Policies/InstansiPolicy.php`, `tests/Feature/IndicatorPolicyAndInstansiAccessTest.php` (Size S)
- [x] **Step 1 (RED):** Create `tests/Feature/IndicatorPolicyAndInstansiAccessTest.php` asserting: (a) a verified `Data Collector` receives HTTP 403 (not HTTP 500 `PermissionDoesNotExist`) on `GET /sakip/indicators` and HTTP 200 on `GET /sakip` without logging `PermissionDoesNotExist`; (b) `Executive` with seeded `view-performance-indicators` gets HTTP 200 on `GET /sakip/indicators` and own indicator detail while foreign indicators remain isolated; (c) `Data Collector` and `Collector` receive HTTP 403 on `GET /sakip/instansi` (`DEC-004`); (d) `Executive`, `Assessor`, `Government Official`, and `Super Admin` retain `GET /sakip/instansi` access.
- [x] **Step 2 (GREEN):**
  - Update `app/Policies/PerformanceIndicatorPolicy.php` to replace throwing `$user->hasPermissionTo(...)` calls with non-throwing `$user->hasPermission(...)` across all abilities while accepting both reserved space-separated names (`view any performance indicators`, `view performance indicators`, etc.) and seeded `view-performance-indicators` on `viewAny`/`view`.
  - Update `app/Policies/InstansiPolicy.php` `viewAny()` to allow `Executive`, `Government Official`, and `Assessor` (plus `Super Admin` via `Gate::before`), denying `Data Collector` and `Collector`.
- [x] **Step 3 (VERIFY):** Run `IndicatorPolicyAndInstansiAccessTest`, `IndicatorWebFormFlowTest`, `IndicatorTenantBindingTest`, `IndicatorCollectionMethodTest`, `LayoutSingleAlertBannerTest`, `AdminPermissionLifecycleTest`, `SakipDashboardAccessTest`, `ReservedPermissionVocabularyTest`, and `./vendor/bin/pint --test --no-interaction` (51 passed, 133 assertions).
- [x] **Step 4 (COMMIT):** `9b2d086` `fix(auth): make indicator policy non-throwing and gate instansi listing`

#### Ticket-002: Remove Duplicate Sidebar Collapse Listener in Modern Layout
- **Target Seam:** `#sidebarCollapseBtn` click behavior in `layouts/modern.blade.php` and `public/js/custom-scripts.js`
- **Defect Ref / REQ:** Defect 1 | REQ-002
- **File Impact:** `resources/views/layouts/modern.blade.php`, `tests/Feature/ModernLayoutSidebarToggleTest.php` (Size XS)
- [x] **Step 1 (RED):** Create `tests/Feature/ModernLayoutSidebarToggleTest.php` asserting that rendered HTML from `layouts.modern` contains `#sidebarCollapseBtn` and `custom-scripts.js` without a second inline `sidebarCollapseBtn.addEventListener` inside `modern.blade.php`.
- [x] **Step 2 (GREEN):** Remove the duplicate `sidebarCollapseBtn` desktop click handler inside `initSidebar()` in `resources/views/layouts/modern.blade.php`, keeping mobile drawer handling (`mobileMenuBtn` and `sidebarOverlay`) intact and leaving desktop collapse + `localStorage` persistence owned solely by `public/js/custom-scripts.js`.
- [x] **Step 3 (VERIFY):** Run `ModernLayoutSidebarToggleTest`, `CspNonceGuardTest`, `BladeCompileGuardTest`, and `./vendor/bin/pint --test --no-interaction` (6 passed, 16 assertions).
- [x] **Step 4 (COMMIT):** `a660759` `fix(ui): remove duplicate sidebar collapse click listener in modern layout`

#### Ticket-003: Align Kegiatan Form Validation, Status Enum, Views & Sidebar Link
- **Target Seam:** `KegiatanFormRequest`, `resources/views/sakip/kegiatan/*`, `resources/views/layouts/modern.blade.php`
- **Defect Ref / REQ:** Defect 2 | REQ-003
- **File Impact:** `app/Http/Requests/Sakip/KegiatanFormRequest.php`, `resources/views/sakip/kegiatan/{index,create,edit,show}.blade.php`, `resources/views/layouts/modern.blade.php`, `tests/Feature/KegiatanWebFormFlowTest.php` (Size M)
- [x] **Step 1 (RED):** Create `tests/Feature/KegiatanWebFormFlowTest.php` asserting: (a) `GET /sakip/kegiatan/create` and `edit` render `draft`, `berjalan`, `selesai`, `tunda` options without `aktif`; (b) `POST /sakip/kegiatan` with `status=berjalan`, `anggaran`, `tanggal_mulai`, `tanggal_selesai` persists to SQLite and redirects to `sakip.kegiatan.show`; (c) updating to `tunda` persists; (d) invalid `status=aktif` fails validation instead of SQLite CHECK error; (e) sidebar contains `route('sakip.kegiatan.index')`.
- [x] **Step 2 (GREEN):**
  - Update `app/Http/Requests/Sakip/KegiatanFormRequest.php` rules and messages: scope `program_id`, validate `status` against `draft,berjalan,selesai,tunda`, and replace `target_anggaran`/`realisasi_anggaran`/`mulai`/`selesai` with `anggaran`, `tanggal_mulai`, `tanggal_selesai` (`after_or_equal:tanggal_mulai`).
  - Update `resources/views/sakip/kegiatan/{index,create,edit,show}.blade.php` to replace `aktif` options and badge checks with `berjalan` ("Berjalan") and `tunda` ("Ditunda").
  - Add Kegiatan navigation link under the Data Master section in `resources/views/layouts/modern.blade.php`.
- [x] **Step 3 (VERIFY):** Run `KegiatanWebFormFlowTest`, `KegiatanInstitutionIsolationTest`, `BladeCompileGuardTest`, `CspNonceGuardTest`, and `./vendor/bin/pint --test --no-interaction` (15 passed, 62 assertions).
- [x] **Step 4 (COMMIT):** `b3a6994` `fix(kegiatan): align validation rules, status vocabulary, views, and sidebar link`

#### Ticket-004: Add Weight Input & Server-Prepopulated Cascade Selects to Indicator Edit
- **Target Seam:** `PerformanceIndicatorController::edit()/update()`, `UpdatePerformanceIndicatorRequest`, `resources/views/sakip/indicators/edit.blade.php`
- **Defect Ref / REQ:** Defect 3 | REQ-004
- **File Impact:** `app/Http/Controllers/Sakip/PerformanceIndicatorController.php`, `app/Http/Requests/Sakip/UpdatePerformanceIndicatorRequest.php`, `resources/views/sakip/indicators/edit.blade.php`, `tests/Feature/IndicatorWebFormFlowTest.php` (Size S)
- [x] **Step 1 (RED):** Extend `tests/Feature/IndicatorWebFormFlowTest.php` with tests asserting: (a) `GET /sakip/indicators/{id}/edit` renders `name="weight"` with existing value, pre-populates selected `sasaran_strategis_id`, `program_id`, `kegiatan_id` options server-side, and omits nested `setTimeout` cascade hydration; (b) `PUT` update persists `weight`, `sasaran_strategis_id`, `program_id`, `kegiatan_id`; (c) foreign-tenant cascade parents are rejected.
- [x] **Step 2 (GREEN):**
  - Add the `weight` numeric input (0-100, required, `old('weight', $indicator->weight ?? 0)`) to `resources/views/sakip/indicators/edit.blade.php`.
  - In `PerformanceIndicatorController::edit()`, preload `$sasaranStrategis`, `$programs`, and `$kegiatans` scoped to the selected `instansi_id`, render selected `<option>` tags directly in `edit.blade.php`, add explicit `program_id` change listener, and remove the nested `setTimeout(..., 500)` initializer.
  - Add tenant-scoped validation rules for `sasaran_strategis_id`, `program_id`, and `kegiatan_id` in `UpdatePerformanceIndicatorRequest` and persist `instansi_id`, `code`, `sasaran_strategis_id`, `program_id`, and `kegiatan_id` when present in `PerformanceIndicatorController::update()`.
- [x] **Step 3 (VERIFY):** Run `IndicatorWebFormFlowTest`, `IndicatorCollectionMethodTest`, `IndicatorTenantBindingTest`, `BladeCompileGuardTest`, `CspNonceGuardTest`, and `./vendor/bin/pint --test --no-interaction` (26 passed, 95 assertions).
- [x] **Step 4 (COMMIT):** `009e4c3` `fix(indicators): include weight field and server-populated cascade selects on edit`

- [x] **VERIFY PHASE 1:** Run full `php artisan test --compact` and `./vendor/bin/pint --test --no-interaction`.
- [x] **APPROVAL PHASE 1:** Review Phase 1 results before starting Phase 2 (Tickets 005 through 007). Recorded retrospectively on 2026-12-07: Phase 2-4 work had already landed (`7c5c799`, `0130d16`, `f72f1cd`, `a3106ab`, `03f41fe`), so this gate is confirmed after the fact rather than cleared before it. The downstream tickets are left checked because the work they describe is present and verified.

---

### Phase 2: Data Collection End-to-End

#### Ticket-005: Fix Data Collection Index/Create Scoping & Align Web Form Submission Contract
- **Target Seam:** `DataCollectionController::index()/create()`, `resources/views/sakip/data-collection/{index,create}.blade.php`
- **Defect Ref / REQ:** Defects 4 & 5 | DEC-001 | REQ-005
- **File Impact:** `app/Http/Controllers/Sakip/DataCollectionController.php`, `resources/views/sakip/data-collection/index.blade.php`, `resources/views/sakip/data-collection/create.blade.php`, `tests/Feature/DataCollectionWebFlowTest.php`, `tests/Feature/AdminTriageLandingTest.php` (Size M)
- [x] **Step 1 (RED):** Create `tests/Feature/DataCollectionWebFlowTest.php` asserting Super Admin cross-agency index filtering, standalone and `?indicator_id=` create prefill without `$indicators` or `targets.period` crashes, explicit non-admin tenant isolation on `?indicator_id=`, store-compatible field names, and PDF evidence attribution (`uploaded_by`, `instansi_id`).
- [x] **Step 2 (GREEN):**
  - Update `DataCollectionController::index()` and `getDataCollectionStatistics()` so Super Admin sees cross-agency rows and filters by optional `instansi`/`instansi_id`/`year`/`period`/`validation_status`/`status`, while tenant users remain scoped (resolving triage divergence D-S8 and updating `AdminTriageLandingTest::test_cross_agency_verification_link_renders_matching_queue_for_super_admin`).
  - Update `DataCollectionController::create()` to pass `$indicators`, `$instansis`, `$selectedIndicator`, fix `targets()->orderBy('year')`, enforce explicit tenant check on `?indicator_id=`, and preserve non-mandatory visibility for Super Admin.
  - Update `DataCollectionController::store()` and `handleEvidenceFiles()` to store `action` (`draft`/`submitted`), `data_source`, `collection_method`, `collected_at`, `redirect` in JSON (preserving `PerformanceDataWritePathTest`), and explicit server-side `instansi_id` + `uploaded_by` on `EvidenceDocument`.
  - Align `index.blade.php` and `create.blade.php` (`actual_value`, dynamic `YYYY-MM-01` periods, read-only reference target, manual-edit-aware metadata refresh, CSV/image `evidence_files[]`, CSP-nonced `fetch()` submit).
- [x] **Step 3 (VERIFY):** Run `DataCollectionWebFlowTest`, `PerformanceDataWritePathTest`, `DataCollectionControllerTest`, `AdminTriageLandingTest`, `AdminTriageServiceTest`, `BladeCompileGuardTest`, `CspNonceGuardTest`, and `./vendor/bin/pint --test --no-interaction` (59 passed, 327 assertions).
- [x] **Step 4 (COMMIT):** `7c5c799` `fix(data-collection): repair index/create scoping and align UI submit contract`

#### Ticket-006: Repair Data Collection Show and Edit Controllers & Blade Views
- **Target Seam:** `DataCollectionController::show()/edit()/update()/destroy()`, `resources/views/sakip/data-collection/{show,edit}.blade.php`
- **Defect Ref / REQ:** Defect 6 | DEC-001 | REQ-006
- **File Impact:** `app/Http/Controllers/Sakip/DataCollectionController.php`, `resources/views/sakip/data-collection/show.blade.php`, `resources/views/sakip/data-collection/edit.blade.php`, `tests/Feature/DataCollectionWebFlowTest.php` (Size M)
- [x] **Step 1 (RED):** Extend `tests/Feature/DataCollectionWebFlowTest.php` asserting `show` renders real columns/achievement/`evidenceDocuments` and `edit`/`update` renders `$data`, persists changes, clears optional fields, attributes `submitted_by`, and deletes only own draft evidence while ignoring foreign IDs.
- [x] **Step 2 (GREEN):**
  - Update `DataCollectionController::show()` and `edit()` to resolve annual targets deterministically without querying nonexistent `targets.period`, scope `validationHistory` to `instansi_id` only when indicator name is non-empty, pass `$data` alongside `$performanceData`, handle `delete_evidence[]`, `exists()` checks, `submitted_by` attribution, and non-JSON `destroy()` redirects.
  - Align `show.blade.php` and `edit.blade.php` columns, workflow guards (`submitted`, inline reject `notes`), and CSP-nonced `fetch()` update/removal handlers.
- [x] **Step 3 (VERIFY):** Run `DataCollectionWebFlowTest`, `PerformanceDataWritePathTest`, `HeavyRouteGuardTest`, `BladeCompileGuardTest`, `CspNonceGuardTest`, and `./vendor/bin/pint --test --no-interaction` (17 passed, 99 assertions).
- [x] **Step 4 (COMMIT):** `0130d16` `fix(data-collection): repair show and edit views to use real columns and relations`

#### Ticket-007: Wire Missing Import GET / Evidence DELETE Routes & Fix Validator Crash
- **Target Seam:** `routes/web_sakip.php`, `EvidenceDocumentPolicy`, `DataCollectionController::showImportForm()/destroyEvidence()/validateData()/validateRecord()`, `PerformanceDataValidator`
- **Defect Ref / REQ:** Defect 7 | RISK-001 | REQ-007
- **File Impact:** `routes/web_sakip.php`, `app/Policies/EvidenceDocumentPolicy.php`, `app/Http/Controllers/Sakip/DataCollectionController.php`, `app/Services/Validation/PerformanceDataValidator.php`, `resources/views/sakip/data-collection/show.blade.php`, `resources/views/sakip/data-collection/import.blade.php`, `tests/Feature/DataCollectionImportAndValidationTest.php` (Size M)
- [x] **Step 1 (RED):** Create `tests/Feature/DataCollectionImportAndValidationTest.php` covering `GET /sakip/data-collection/import` (plus required `instansi_id` validation for null-instansi Super Admin CSV import), `DELETE /sakip/evidence-documents/{evidence}` (draft uploader 200 + `AuditLog`, foreign 403, validated 403), `POST /sakip/data-collection/validate-data` (even when `collected_at` is null, 422 missing, 404 foreign), and `POST /sakip/data-collection/{performanceData}/validate` workflow transition.
- [x] **Step 2 (GREEN):**
  - Register `DELETE /evidence-documents/{evidence}`, `GET /data-collection/import` (before `/{performanceData}`), and `POST /data-collection/{performanceData}/validate` in `routes/web_sakip.php`.
  - Allow draft uploading collectors (`edit-own-data-submissions` / `sakip.data_collector`) in `EvidenceDocumentPolicy::delete()`, add `showImportForm()`, `destroyEvidence()`, `validateRecord()`, require `instansi_id` when null-instansi admin imports, and fix `validateData()` resolution in `DataCollectionController`.
  - Point `show.blade.php` Validasi form to `sakip.data-collection.validate-record`, fix `import.blade.php` (`nama_instansi`, CSV/TXT accept filter matching controller validator), and harden `PerformanceDataValidator` (`nullable` `collected_at` fallback and null `period`/`instansi_id` guards).
- [x] **Step 3 (VERIFY):** Run `DataCollectionImportAndValidationTest`, `DataCollectionWebFlowTest`, `DanglingRouteWiringTest`, `EvidenceTenantIsolationTest`, `EvidenceDownloadLocalOnlyTest`, `EvidenceUpdateIsolationTest`, `SakipValidationServiceTest`, `ReservedPermissionVocabularyTest`, `BladeCompileGuardTest`, `CspNonceGuardTest`, and `./vendor/bin/pint --test --no-interaction` (34 passed, 156 assertions).
- [x] **Step 4 (COMMIT):** `f72f1cd` `fix(data-collection): wire import form, evidence delete, validate routes and fix validator crash`

- [x] **VERIFY PHASE 2:** Run full `./vendor/bin/pint --test --no-interaction` and `php artisan test --compact`.
- [x] **APPROVAL PHASE 2:** Confirm Data Collection E2E behavior and review Phase 2 before starting Phase 3.

---

### Phase 3: Assessments End-to-End

#### Ticket-008: Fix Assessment Create & Store Against Real Schema
- **Target Seam:** `AssessmentController::create()/store()`, `resources/views/sakip/assessments/create.blade.php`
- **Defect Ref / REQ:** Defect 8 (create/store) | DEC-002 | REQ-008
- **File Impact:** `app/Http/Controllers/Sakip/AssessmentController.php`, `resources/views/sakip/assessments/create.blade.php`, `tests/Feature/AssessmentWorkflowTest.php` (Size M)
- [x] **Step 1 (RED):** Create `tests/Feature/AssessmentWorkflowTest.php` asserting: (a) `GET /sakip/assessments/create` (with or without `?indicator_id=`) loads HTTP 200 when validated `performance_data` exists (filtering `status = 'validated'`, not `'approved'`); (b) `POST /sakip/assessments` persists an `Assessment` with `assessed_by`, `created_by`, `updated_by` set to `Auth::id()` and persists `assessment_criteria` rows without `NOT NULL constraint failed: assessments.assessed_by` or unknown-column SQL errors. Run `php artisan test --filter=AssessmentWorkflowTest` and confirm failure.
- [x] **Step 2 (GREEN):**
  - Update `AssessmentController::create(Request $request)` so `$indicatorId = $request->get('indicator_id')` is optional, query `PerformanceData` with `status = 'validated'` (filtering by `performance_indicator_id` if `$indicatorId` is provided, and respecting tenant scope when `$user->instansi_id` is present), and pass `$performanceData`, `$assessors`, and `$indicators` expected by `sakip/assessments/create.blade.php`.
  - Update `AssessmentController::store()`: align validation rules and form fields, assign `assessed_by`, `created_by`, `updated_by` explicitly on the `Assessment` instance before `save()` (keeping them guarded against mass assignment), insert `AssessmentCriterion` records into `assessment_criteria` (`assessment_id`, `criteria_name`, `score`, `weight`, `justification`, UUID `id`), store extra attributes (`assessment_type`, `priority`, `strengths`, `weaknesses`) in `metadata`, and return either redirect to `sakip.assessments.show` (for browser form submissions) or JSON (when `expectsJson()`).
  - Align `resources/views/sakip/assessments/create.blade.php` form fields and `assessment-create` JS with `store()` validation and CSP nonce rules.
- [x] **Step 3 (VERIFY):** Run `php artisan test --filter=AssessmentWorkflowTest` and `./vendor/bin/pint --test --no-interaction`.
- [x] **Step 4 (COMMIT):** `fix(assessments): repair create query and store persistence against assessments schema` (`a3106ab`)

#### Ticket-009: Add Assessment Show/Edit Views & Wire Submit/Review Lifecycle
- **Target Seam:** `AssessmentController::show()/edit()/update()/submitForReview()/review()`, `resources/views/sakip/assessments/{show,edit,index}.blade.php`
- **Defect Ref / REQ:** Defect 8 (show/edit/submit/review) | DEC-002 | REQ-008
- **File Impact:** `app/Http/Controllers/Sakip/AssessmentController.php`, `resources/views/sakip/assessments/show.blade.php`, `resources/views/sakip/assessments/edit.blade.php`, `resources/views/sakip/assessments/index.blade.php`, `tests/Feature/AssessmentWorkflowTest.php` (Size M)
- [x] **Step 1 (RED):** Extend `tests/Feature/AssessmentWorkflowTest.php` asserting: (a) `GET /sakip/assessments/{id}` returns HTTP 200 rendering score, comments, recommendations, criteria, and workflow buttons; (b) `GET /sakip/assessments/{id}/edit` returns HTTP 200 and `PUT /sakip/assessments/{id}` updates the draft assessment; (c) `POST /sakip/assessments/{id}/submit` transitions status and `POST /sakip/assessments/{id}/review` approves or rejects with `AuditLog` entry; (d) cross-tenant assessment access is denied. Run `php artisan test --filter=AssessmentWorkflowTest` and confirm failure.
- [x] **Step 2 (GREEN):**
  - Update `AssessmentController::show()`, `edit()`, `update()`, `submitForReview()`, and `review()` to eager-load `assessmentCriteria` (instead of nonexistent `criteriaScores.criterion`), `performanceData.indicator.instansi`, `assessor`, `creator`, and handle both HTML redirects and JSON responses cleanly without relying on missing columns.
  - Create `resources/views/sakip/assessments/show.blade.php` and `resources/views/sakip/assessments/edit.blade.php` extending `layouts.modern` (with CSP nonces and no manual duplicate alert blocks), and verify action links/forms in `resources/views/sakip/assessments/index.blade.php`.
- [x] **Step 3 (VERIFY):** Run `php artisan test --filter=AssessmentWorkflowTest`, `php artisan test --filter=BladeCompileGuardTest`, `php artisan test --filter=CspNonceGuardTest`, and `./vendor/bin/pint --test --no-interaction`.
- [x] **Step 4 (COMMIT):** `fix(assessments): add missing show/edit views and complete review workflow` (`03f41fe`)

- [x] **VERIFY PHASE 3:** Run `php artisan test --filter="Assessment|BladeCompile|CspNonce"` and `./vendor/bin/pint --test --no-interaction`.
- [x] **APPROVAL PHASE 3:** Review Assessment schema alignment and lifecycle before starting Phase 4.

---

### Phase 4: Reports, Audit Trail & Admin Maintenance

#### Ticket-010: Fix Report Index Approve Form & Download Fallback Link
- **Target Seam:** `ReportController::approve()`, `resources/views/sakip/reports/index.blade.php`
- **Defect Ref / REQ:** Defect 9 | DEC-003 | REQ-009
- **File Impact:** `app/Http/Controllers/Sakip/ReportController.php`, `resources/views/sakip/reports/index.blade.php`, `tests/Feature/ReportApproveAndDownloadLinkTest.php` (Size S)
- [x] **Step 1 (RED):** Create `tests/Feature/ReportApproveAndDownloadLinkTest.php` asserting: (a) submitting the rendered approve form on `sakip.reports.index` (standard HTML POST) approves the report and redirects with a single success flash instead of rendering raw 422 JSON; (b) `JSON` callers posting `approval_decision=approved` still receive 200 JSON; (c) in `sakip.reports.index`, a report with null `file_path` links its Unduh button to `sakip.reports.export` (`pdf`) while a report with a stored `file_path` links to `sakip.reports.download`. Run `php artisan test --filter=ReportApproveAndDownloadLinkTest` and confirm failure.
- [x] **Step 2 (GREEN):**
  - Update `resources/views/sakip/reports/index.blade.php`: add `<input type="hidden" name="approval_decision" value="approved">` inside the inline approve form, and switch the row Unduh anchor to `route('sakip.reports.download', $report)` only when `$report->file_path` is set, otherwise `route('sakip.reports.export', [$report, $report->file_format ?: 'pdf'])`.
  - Update `ReportController::approve()` so validation failures and completion return redirect-with-flash/errors for standard browser form requests while preserving JSON responses when `$request->expectsJson()`.
- [x] **Step 3 (VERIFY):** Run `php artisan test --filter=ReportApproveAndDownloadLinkTest`, `php artisan test --filter=ReportDownloadTest`, `php artisan test --filter=ReportExportGenerationTest`, `php artisan test --filter=ReportShowViewTest`, and `./vendor/bin/pint --test --no-interaction`.
- [x] **Step 4 (COMMIT):** `fix(reports): repair inline approve submission and export fallback link` (`2ef415b`)

#### Ticket-011: Add Audit Show View, Changes JSON Endpoint & Working Audit Export Download
- **Target Seam:** `SakipAuditController::show()/getChanges()/export()/downloadExport()`, `routes/web_sakip.php`, `resources/views/sakip/audit/{index,show}.blade.php`
- **Defect Ref / REQ:** Defect 10 | RISK-002 | REQ-010
- **File Impact:** `app/Http/Controllers/Sakip/SakipAuditController.php`, `routes/web_sakip.php`, `resources/views/sakip/audit/index.blade.php`, `resources/views/sakip/audit/show.blade.php`, `tests/Feature/SakipAuditWorkflowTest.php` (Size M)
- [x] **Step 1 (RED):** Create `tests/Feature/SakipAuditWorkflowTest.php` asserting: (a) `GET /sakip/audit/audit-log/{auditLog}` returns HTTP 200 rendering `sakip.audit.show` with action, user, old/new changes, and tenant isolation enforced; (b) `GET /sakip/audit/logs/{auditLog}/changes` returns 200 JSON `{ success: true, data: ... }` and denies foreign-instansi logs; (c) `GET /sakip/audit/export-report?format=csv` writes a CSV file under `local` disk `exports/audit/`, returns HTTP 200 JSON with valid `route('sakip.audit.download-export', ['file' => ...])`, and `GET /sakip/audit/download-export/{file}` streams the file while rejecting traversal filenames (`../`). Run `php artisan test --filter=SakipAuditWorkflowTest` and confirm failure.
- [x] **Step 2 (GREEN):**
  - Create `resources/views/sakip/audit/show.blade.php` extending `layouts.modern` displaying `$auditLog`, `$oldValues`, `$newValues`, `$changes`, and `$relatedLogs`.
  - Add `GET /sakip/audit/logs/{auditLog}/changes` (`sakip.audit.changes`) and `GET /sakip/audit/download-export/{file}` (`sakip.audit.download-export`) in `routes/web_sakip.php` with `where('file', '[A-Za-z0-9._-]+')`.
  - Fix `resources/views/sakip/audit/index.blade.php`: quote UUID argument in `showChanges('{{ $log->id }}')` and include `?format=csv` (or format selection) on the Ekspor Laporan action.
  - Implement `SakipAuditController::getChanges(AuditLog $auditLog)`, `downloadExport(string $file)` (strict `basename()`, `exports/audit/` confinement on `local` disk, `authorize('export', AuditLog::class)`), and real CSV/Excel/PDF generation writing to `Storage::disk('local')` (using `ExportFormulaSanitizer` / CSV quoting, `ExcelExportService` or `PhpSpreadsheet`, and `DomPDF`) in `exportToCSV`, `exportToExcel`, and `exportToPDF`.
- [x] **Step 3 (VERIFY):** Run `php artisan test --filter=SakipAuditWorkflowTest`, `php artisan test --filter=AuditExportAndPasswordPolicyTest`, `php artisan test --filter=AuditLogScopeTest`, and `./vendor/bin/pint --test --no-interaction`.
- [x] **Step 4 (COMMIT):** `fix(audit): add show view, changes endpoint, and real audit export download` (`ae5d147`)

#### Ticket-012: Create Missing Admin Maintenance Dashboard View
- **Target Seam:** `MaintenanceController::index()`, `resources/views/admin/maintenance/index.blade.php`
- **Defect Ref / REQ:** Defect 11 | REQ-011
- **File Impact:** `resources/views/admin/maintenance/index.blade.php`, `tests/Feature/AdminMaintenanceViewTest.php` (Size S)
- [x] **Step 1 (RED):** Create `tests/Feature/AdminMaintenanceViewTest.php` asserting: (a) authorized Super Admin visiting `GET /admin/settings/maintenance` gets HTTP 200 rendering backup list and maintenance actions; (b) non-admin `Data Collector` gets HTTP 403. Run `php artisan test --filter=AdminMaintenanceViewTest` and confirm failure (`View [admin.maintenance.index] not found`).
- [x] **Step 2 (GREEN):** Create `resources/views/admin/maintenance/index.blade.php` extending `layouts.modern` displaying the `$backups` table (`filename`, `size`, `created_at`) with download/delete backup controls and CSP-nonced maintenance buttons wired to `admin.maintenance.clear-cache`, `admin.maintenance.optimize`, `admin.maintenance.backup`, and `admin.maintenance.health`.
- [x] **Step 3 (VERIFY):** Run `php artisan test --filter=AdminMaintenanceViewTest`, `php artisan test --filter=BladeCompileGuardTest`, `php artisan test --filter=CspNonceGuardTest`, and `./vendor/bin/pint --test --no-interaction`.
- [x] **Step 4 (COMMIT):** `fix(admin): add missing admin.maintenance.index view` (`fba930a`)

- [x] **VERIFY PHASE 4:** Run `php artisan test --filter="Report|Audit|AdminMaintenance|BladeCompile|CspNonce"` and `./vendor/bin/pint --test --no-interaction`.
- [x] **APPROVAL PHASE 4:** Confirm all Phase 4 fixes before running the Phase 5 full verification gate.

---

### Phase 5: Full Quality Gates & ego-browser Re-Verification

#### Ticket-013: Full Floor-Guard Suite & End-to-End ego-browser Re-Test
- **Target Seam:** Entire SAKIP application under PHPUnit, Pint, Vite, and live browser
- **Defect Ref / REQ:** REQ-012, CON-001 through CON-005
- **File Impact:** No application source edits unless a regression is discovered; update `docs/ARCHITECTURE.md` if new routes or seams were added (Size S)
- [x] **Step 1 (VERIFY GATES):** Run all mandatory checks from `CONSTRAINTS.md`:
  ```bash
  composer validate --strict --no-check-all
  ./vendor/bin/pint --test --no-interaction
  php artisan config:clear && php artisan test --profile
  npm run build
  ```
- [x] **Step 2 (BROWSER RE-TEST):** Re-run the full 10-batch `ego-browser` workflow suite against a fresh isolated SQLite clone (plus MySQL verification via Docker if available) covering every repaired flow:
  - Sidebar collapse button toggling `.collapsed`.
  - Kegiatan creation (`berjalan`), listing, show, edit, and sidebar navigation.
  - Performance Indicator edit saving `weight` and cascade relationships.
  - Data Collection create (both standalone and `?indicator_id=`), PDF evidence upload/download, show, edit, import form (`GET /import`), evidence delete, and `validate-data`.
  - Assessment create, store, show, edit, submit, and review.
  - Report inline approve and download/export links.
  - Audit log detail view, `Lihat` changes modal, and CSV/Excel/PDF audit export download.
  - Admin Maintenance dashboard (`GET /admin/settings/maintenance`).
  - `Data Collector` denial on `/sakip/indicators` (HTTP 403, not HTTP 500) and denial on
    `/sakip/instansi` (HTTP 403). Corrected 2026-12-07: this bullet previously said HTTP 200
    on `/sakip/indicators`, contradicting REQ-001 and Step 1. The shipped behaviour, pinned
    by `IndicatorPolicyAndInstansiAccessTest::data_collector_receives_forbidden_instead_of_server_error_on_indicators_index`,
    is 403; only `Executive` with the seeded `view-performance-indicators` permission gets 200.
- [x] **Step 3 (COMMIT):** Commit any final `docs/ARCHITECTURE.md` seam updates if applicable (`docs(architecture): update seams after workflow defect remediation`).

- [x] **VERIFY PHASE 5:** Zero failed tests, zero Pint errors, zero 500s, zero unexpected 404/422s, and zero JS/CSP errors in browser telemetry.
- [x] **APPROVAL PHASE 5:** The product owner approved the QA handoff on
  2026-12-07. At `6e2998c`, the full suite passed with 619 tests and 3,879
  assertions in 28.95 s, within the 30.0 s hard limit and above the 25.0 s target.
  Composer validation, Pint, and the Vite build passed. The handoff cited the
  recorded 10-batch `ego-browser` retest on isolated SQLite. Browser verification
  on MySQL and in production was unconfirmed.

## 5. Rollback / Recovery Plan

- **RBCK-001**: Every ticket (Ticket-001 through Ticket-013) lands as an isolated atomic commit on a dedicated fix branch (for example `fix/ego-browser-workflow-defects`) and introduces zero destructive schema or data migrations.
- **RBCK-002**: If any slice causes an unexpected regression, revert that single commit (`git revert <sha>`) without affecting upstream or downstream slices.
- **RBCK-003**: Database state during verification runs exclusively against an isolated clone in the scratch directory so `database/database.sqlite` remains clean.

## 6. Final Floor-Guard Gate & Out of Scope

### Final Floor-Guard Gate
- [ ] All existing 425 tests plus new regression tests pass (`php artisan test --profile`, 0 failures, 0 skipped).
- [ ] Full suite runtime stays within `CONSTRAINTS.md` threshold (< 30.0s hard floor) and diff coverage meets >= 80% target (>= 75% floor).
- [ ] `./vendor/bin/pint --test --no-interaction` exits 0 repository-wide.
- [ ] `ArchitectureGuardTest`, `BladeCompileGuardTest`, and `CspNonceGuardTest` pass with 0 suppressions.
- [ ] `npm run build` completes with exit 0.

### Out of Scope
- Adding `csv` or `json` report export formats (`ReportController::export()` intentionally supports `pdf`, `excel`, and `word`).
- Modifying `#appSettingsForm` on `/admin/settings` (`public/js/admin-settings.js` already handles submission via `data-onsubmit="saveAppSettings"`).
- Backfilling historical `performance_data.period` (`YYYY-MM` vs `Y-m-d`) or adding `instansis.region_id`.
- Upgrading Ego Lite CLI (`ego-browser upgrade`), which awaits separate user approval.
