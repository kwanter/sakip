---
goal: Remediate the 11 defects found by the ego-browser end-to-end audit (authorization, data lock, admin shell, and report presentation)
version: 1.0
date_created: 2026-12-04
last_updated: 2026-12-04
status: Planned
upstream_spec: spec/spec-evidence-integrity-locking.md (evidence lock scope only, REQ-E01..E05)
related_plans:
  - plan/plan-resolve-residual-sakip-issues-v1.0.md
  - plan/plan-bugfix-sakip-ui-forms-v1.0.md
target_executor: /tdd-write-code
tags: ["bugfix", "tdd", "vertical-slice", "authorization", "ui"]
---

# Implementation Plan: Fix the 11 Ego-Browser Audit Findings

## 0. Verified Triage of the 11 Findings

Every finding was re-verified against the source tree and a throwaway SQLite clone before it entered this plan. Line references are current as of `2026-12-04`.

| ID | Finding | Root cause (verified) | Fix ticket |
| ---- | --------- | ----------------------- | ------------ |
| F-01 | Data Collector gets `403` when downloading evidence they uploaded on a `draft` record | `EvidenceDocumentPolicy` probes dotted reserved names (`sakip.evidence.download`, `sakip.data_collector`) that `RolesAndPermissionsSeeder::permissionNames()` never creates | T1 |
| F-02 | A `submitted`/`validated` `PerformanceData` record can still be edited through the update endpoint | `PerformanceDataPolicy::update()` (`app/Policies/PerformanceDataPolicy.php:38`) checks role and tenant only; no status check anywhere in the write path | T2 |
| F-03 | SQLite backup is listed in the admin backup table but cannot be downloaded | `MaintenanceController::downloadBackup()` (`:159`) whitelists only `glob($backupPath.'/*.sql')`, while `BackupService` writes `.sqlite` for SQLite targets | T3 |
| F-04 | Sidebar "Admin Panel" and the links below it are unreachable at 900 px height | `.modern-sidebar` is `100vh` flex column, `.sidebar-nav` scrolls, but the Admin section sits at the bottom of the scroll container with no reserved space and no scroll affordance | T4 |
| F-05 | Non-admin roles see only "Dashboard" in the sidebar even though their routes answer `200` | The whole "Manajemen Kinerja" block is wrapped in `@can('manage-sakip')` (`resources/views/layouts/modern.blade.php:87`, `layouts/app.blade.php:100`); `manage-sakip` is never seeded | T5 |
| F-06 | "Ubah Kata Sandi" submits `POST` to a `PUT` route, so the form always fails | `resources/views/sakip/settings/account.blade.php:150` has `method="POST"` with no `@method('PUT')`; `routes/web.php:141` registers `Route::put` | T6 |
| F-07 | "Unduh" on the report list silently exports a new file instead of downloading; detail page always says "Unduh PDF" | Index links to `export` when `file_path` is empty, which mutates the record as a side effect; show page hardcodes `format=pdf` and never offers the stored format | T7 |
| F-08 | Evidence cannot be managed from the record detail page | Show page renders evidence read-only with no link to the edit flow. The edit page itself works (verified: file name, size, remove control, `delete_evidence[]` wiring) | T11 |
| F-09 | Report list "Tahun" column always shows `-` | `$report->year` (`reports/index.blade.php:126`) does not exist on the schema; the model stores `period` | T8 |
| F-10 | Frequency shows raw English (`Quarterly`); profile shows `-` for last login and English month names | `ucfirst($indicator->frequency)` on `indicators/index.blade.php:117` and `show.blade.php:74`; `$user->last_login_at` and English `format('d M Y')` on `profile/show.blade.php:134-138` | T9 |
| F-11 | Data collection filter bar posts `validation_status` while the controller reads `status` | `DataCollectionController::index()` accepts `status` (indicator-level `missing\|completed\|pending`); the view form sends `validation_status`, which is ignored | T10 |

### Corrections made during re-verification

- **F-08 is a presentation gap, not a broken feature.** The edit page renders the evidence block with a working remove control; the defect is the missing path to it from the detail page.
- **F-09 is a missing column reference, not a formatting bug.** Adding a `year` column is out of scope; derive the year from `period`.
- **F-11 is a parameter contract mismatch.** `?status=validated` does filter through a different vocabulary and `?validation_status=validated` reaches an empty state; the two surfaces must agree on one name.

### Systematic context (not a ticket, but the reason F-01 is reused everywhere)

Roughly 150 dotted permission literals exist across `app/Policies`; only the ones listed in `PermissionManagementController::RESERVED_POLICY_PERMISSION_NAMES` are reserved, and `tests/Unit/ReservedPermissionVocabularyTest.php` only scans `app/` and `routes/`. Blade `@can('manage-sakip')` is invisible to that scan, which is how F-05 survived. T1 and T5 close both halves of that gap.

---

## 1. Architectural Strategy & Task Graph

```mermaid
graph TD
    T1["T1: Authority Translation Seam (F-01)"]
    T2["T2: PerformanceData Status Lock (F-02)"]
    T3["T3: Backup Extension Allowlist (F-03)"]
    T4["T4: Sidebar Scroll & Height Restructure (F-04)"]
    T5["T5: Sidebar Per-Link Gates (F-05)"]
    T6["T6: Password Form Method Spoofing (F-06)"]
    T7["T7: Report Download Semantics (F-07)"]
    T8["T8: Report Year From Period (F-09)"]
    T9["T9: Label Localization (F-10)"]
    T10["T10: Filter Parameter Contract (F-11)"]
    T11["T11: Detail Page Evidence Entry Point (F-08)"]
    T12["T12: Regression Gate & Browser Re-Test"]

    T1 --> T2
    T1 --> T5
    T4 --> T5
    T2 --> T11
    T7 --> T8

    T3 --> T12
    T5 --> T12
    T6 --> T12
    T8 --> T12
    T9 --> T12
    T10 --> T12
    T11 --> T12
```

Phases:

1. **Phase 1 (Security and integrity core):** T1, T2, T3. These change authorization and write paths. Nothing else should land while they are open.
2. **Phase 2 (Application shell):** T4, T5. Same Blade file, so they are ordered rather than parallel.
3. **Phase 3 (Account and reports):** T6, T7, T8.
4. **Phase 4 (Presentation and filter contract):** T9, T10, T11.
5. **Phase 5 (Regression gate):** T12.

---

## 2. Requirements & Constraints

### Requirements

- **REQ-001**: A Data Collector can download evidence they are authorized to see on their own tenant's record, regardless of record status, without any new dotted permission being seeded.
- **REQ-002**: `PerformanceData` whose status is `submitted`, `validated`, or `approved` cannot be modified through either the policy or the controller, for any role including Super Admin. Only `draft` and `rejected` are editable.
- **REQ-003**: Every backup file the admin backup table lists can be downloaded and deleted by a Super Admin.
- **REQ-004**: Every sidebar link is reachable at a 900 px viewport height without keyboard-only scrolling, and the active link is visible when its page loads.
- **REQ-005**: Every role sees exactly the sidebar links whose routes they can open.
- **REQ-006**: The change-password form submits through the route the application registers.
- **REQ-007**: Reading a report never mutates it. Export is an explicit action; download streams the stored artifact.
- **REQ-008**: The report list shows the reporting year derived from stored data.
- **REQ-009**: Frequency, date, and last-activity labels render in Bahasa Indonesia with a stable format.
- **REQ-010**: The data collection filter bar and controller share one parameter vocabulary.
- **REQ-011**: A user who can edit a performance-data record can reach the evidence management surface from the record detail page.

### Constraints

- **CON-001**: Full suite must pass with zero failures; runtime under 25.0 s target, 30.0 s floor.
- **CON-002**: Changed-file line coverage at least 80 % target, 75 % floor.
- **CON-003**: Pint clean, `ArchitectureGuardTest` green.
- **CON-004**: No suppressions, no skipped tests, no deleted assertions (Floor-Guard).
- **CON-005**: No new runtime dependency. No new permission rows in the production seeder for this work.
- **CON-006**: Surgical edits: the smallest diff that closes each finding, following existing Blade/PHP conventions.

---

## 3. Decisions, Risks & Assumptions

### Decisions

- **DEC-001 (F-01): Translate reserved authority names instead of minting them.**
  A new `app/Support/SakipAuthority.php` maps the reserved vocabulary onto permissions and roles that actually exist. Every policy that currently probes a dotted name delegates to it. Minting the dotted names would break the "reserved vocabulary denies safely" contract in `spec/spec-evidence-integrity-locking.md` §4.2 and would widen the permission surface.
- **DEC-002 (F-01): One mechanical sweep, not a policy rewrite.** `SakipAuthority` exposes small predicates (`isAdmin`, `isExecutive`, `isDataCollector`, `isAssessor`, `isAuditor`, `canManageEvidence`, `canDownloadEvidence`) plus `has(string $reservedName)`. Policies keep their structure; only the authority expressions change.
- **DEC-003 (F-02): Two locks, one meaning.** The status check lives in `PerformanceDataPolicy::update()` for UI affordances and in `PerformanceDataController` (or the service it calls) as a guard that runs outside `Gate`, so `Gate::before` cannot bypass it. This mirrors `spec/spec-evidence-integrity-locking.md` §4.2 step 4.
- **DEC-004 (F-03): Allowlist by extension, not by glob pattern.** `downloadBackup()` and `deleteBackup()` share one `allowedBackupFiles()` helper driven by `BackupService`'s extension map (`.sql`, `.sqlite`, `.bak`). Deletion gains the same guard the download already had.
- **DEC-005 (F-04): Three-row flex shell.** `.modern-sidebar` becomes `logo / scrollable nav / footer` with `min-height: 0` on the nav, so the footer stays pinned and the nav scrolls. No JS change.
- **DEC-006 (F-05): Per-section gates, one predicate per link.** The `@can('manage-sakip')` wrapper is removed. Each link is wrapped in the permission that its route already enforces, so the sidebar and the route agree by construction.
- **DEC-007 (F-07): Export becomes read-only; download is the only read path.** `ReportController::export()` stops persisting `file_path`/`file_format`/`status` for the read-only download flow. The list and detail page link to `download` when an artifact exists, and to `export` only behind an explicit "Buat Laporan" action. This rewrites `tests/Feature/ReportExportGenerationTest.php` expectations, which currently pin the side effect.
- **DEC-008 (F-09): Derive the year from `period`.** No migration. A single accessor or view expression formats `period`; if `period` is also empty, render `-`.
- **DEC-009 (F-10): A Blade-level label map, not a translation package.** A small `config/sakip.php` frequency map plus `d/m/Y` formatting closes both halves without adding `lang/` infrastructure.
- **DEC-010 (F-11): `status` is the canonical parameter; `validation_status` stays as a temporary alias.** The view is fixed to post `status`; the controller accepts `validation_status` as an alias so bookmarked URLs keep working.

### Risks

- **RISK-001 (High):** Locking `submitted` records (T2) removes the only path a Data Collector has to withdraw a submission. There is no authorized revision workflow in the spec. Mitigation: surface it for user decision at the Phase 1 approval gate; if a revision workflow is required, it belongs in a separate spec.
- **RISK-002 (Medium):** `SakipAuthority` may change behavior for roles that today pass a dotted check by accident (for example, a Super Admin reaching a branch guarded by `sakip.admin`). Mitigation: T1 pins every role/capability pair in `tests/Unit/SakipAuthorityTest.php` before the policies change.
- **RISK-003 (Medium):** `ReportExportGenerationTest` currently asserts the side effect DEC-007 removes. The rewrite must keep coverage of the export artifact itself (the file is produced and downloadable) while dropping the "reading mutates" assertion.
- **RISK-004 (Low):** Tightening `deleteBackup()` could break an admin flow that deletes a non-allowlisted file. Mitigation: the test asserts both the allowlisted success and the rejected case, and the UI only lists allowlisted files.

### Assumptions

- **ASSUMPTION-001**: `Super Admin` keeps global authority through `Gate::before`, so `SakipAuthority::isAdmin()` may return true for that role and policies stay consistent with existing behavior.
- **ASSUMPTION-002**: The current seeded role names (`Super Admin`, `Executive`, `Government Official`, `Assessor`, `Auditor`, `Data Collector`, `Collector`) are the only roles in production. Verified in `RolesAndPermissionsSeeder`.
- **ASSUMPTION-003**: The eleven findings are independent enough that the phase order above is safe; no hidden ordering constraint was found during re-verification.

---

## 4. Tracer-Bullet Implementation Slices

### Phase 1: Security and Integrity Core

#### Ticket-001: Authority Translation Seam (F-01)

- **Target Seam:** `App\Support\SakipAuthority` and the four policies that probe dotted names.
- **Upstream Ref:** `CONSTITUTION.md` least-privilege principle; `spec/spec-evidence-integrity-locking.md` §4.2.
- **File Impact:** `app/Support/SakipAuthority.php` (new), `app/Policies/EvidenceDocumentPolicy.php`, `app/Policies/TargetPolicy.php`, `app/Policies/ReportPolicy.php`, `app/Policies/AssessmentCriterionPolicy.php`, `tests/Unit/SakipAuthorityTest.php` (new), `tests/Feature/EvidenceAuthorizationTest.php` (new) (Size L, one mechanical sweep).
- [ ] **Step 1 (RED):** Write `tests/Unit/SakipAuthorityTest.php` asserting each seeded role maps to the expected capability and that an unknown role falls through to `false`. Write `tests/Feature/EvidenceAuthorizationTest.php` reproducing F-01: a Data Collector uploading evidence on a `draft` record of their own instansi can download it (`200`), a user from another instansi gets `403`, and a `Collector` without the capability gets `403`.
- [ ] **Step 2 (RED):** Run the two files and confirm the evidence test fails on the `403` the audit observed.
- [ ] **Step 3 (GREEN):** Add `SakipAuthority` with predicates backed by `hasPermission()`/`hasRole()` and rewrite only the authority expressions in the four policies. Keep method signatures and tenant checks unchanged.
- [ ] **Step 4 (GREEN):** Run `tests/Feature/EvidenceTenantIsolationTest.php` and `tests/Feature/EvidenceDownloadLocalOnlyTest.php`; remove their local dotted-permission minting in `setUp()` now that the production path works, without weakening their assertions.
- [ ] **Step 5 (VERIFY):** `php artisan test tests/Unit/SakipAuthorityTest.php tests/Feature/EvidenceAuthorizationTest.php tests/Feature/EvidenceTenantIsolationTest.php tests/Feature/EvidenceDownloadLocalOnlyTest.php tests/Unit/ReservedPermissionVocabularyTest.php`, then Pint on the touched files.
- [ ] **Step 6 (COMMIT):** `fix(auth): translate reserved sakip authority names to seeded permissions`

#### Ticket-002: PerformanceData Status Lock (F-02)

- **Target Seam:** `PerformanceDataPolicy::update()` and the update write path in `DataCollectionController`.
- **Upstream Ref:** `spec/spec-evidence-integrity-locking.md` REQ-E02/E03, `CONTEXT.md` "Status Dapat Edit", "Bukti Terkunci".
- **File Impact:** `app/Policies/PerformanceDataPolicy.php`, `app/Http/Controllers/Sakip/DataCollectionController.php`, `tests/Feature/PerformanceDataLockTest.php` (new) (Size M).
- [ ] **Step 1 (RED):** Write `tests/Feature/PerformanceDataLockTest.php`: update on a `draft` record succeeds; update on `submitted`, `validated`, and `approved` returns `403` for a Data Collector **and** for a Super Admin; update on `rejected` succeeds.
- [ ] **Step 2 (RED):** Run it and confirm the `submitted`/Super Admin cases fail.
- [ ] **Step 3 (GREEN):** Add the status guard to the policy, then add the same guard in the controller before the write, outside any `Gate` call, returning `403` with the existing Bahasa Indonesia error message convention.
- [ ] **Step 4 (GREEN):** Add the edit-page affordance guard: the edit view renders read-only when the status is not editable, matching `spec/spec-evidence-integrity-locking.md` §4.6.
- [ ] **Step 5 (VERIFY):** `php artisan test tests/Feature/PerformanceDataLockTest.php tests/Feature/DataCollectionTest.php tests/Feature/EvidenceTenantIsolationTest.php` plus Pint.
- [ ] **Step 6 (COMMIT):** `fix(data-collection): lock updates to draft and rejected records`

#### Ticket-003: Backup Extension Allowlist (F-03)

- **Target Seam:** `MaintenanceController::downloadBackup()` and `deleteBackup()`.
- **Upstream Ref:** F-03 triage row.
- **File Impact:** `app/Http/Controllers/Admin/MaintenanceController.php`, `tests/Feature/AdminMaintenanceViewTest.php` (new) (Size S).
- [ ] **Step 1 (RED):** Write `tests/Feature/AdminMaintenanceViewTest.php`: a `.sqlite` backup listed in the index downloads successfully; a `.sql` backup downloads; a path-traversal filename returns `404`; deleting a `.sqlite` backup succeeds; deleting an unknown filename returns `404`.
- [ ] **Step 2 (RED):** Confirm the `.sqlite` cases fail.
- [ ] **Step 3 (GREEN):** Extract `allowedBackupFiles(): array` driven by the `BackupService` extension map; use it in both actions; keep the existing `404` JSON shape.
- [ ] **Step 4 (VERIFY):** Run the new test plus `tests/Feature/BackupServiceTest.php` (or nearest existing backup test) and Pint.
- [ ] **Step 5 (COMMIT):** `fix(admin): allow every backup format the backup service writes`

- [ ] **VERIFY PHASE 1:** `php artisan test` (full suite) and `./vendor/bin/pint --test`.
- [ ] **APPROVAL PHASE 1:** 🛑 Stop. Present RISK-001 and the F-02 behavior change for explicit user confirmation before Phase 2.

---

### Phase 2: Application Shell

#### Ticket-004: Sidebar Scroll and Height Restructure (F-04)

- **Target Seam:** `.modern-sidebar` / `.sidebar-nav` / `.sidebar-footer` layout contract.
- **Upstream Ref:** F-04 triage row; `public/css/modern-sakip.css:151-233`, `:313`.
- **File Impact:** `public/css/modern-sakip.css`, `tests/Feature/ModernLayoutSidebarLayoutTest.php` (new) (Size S).
- [ ] **Step 1 (RED):** Write `tests/Feature/ModernLayoutSidebarLayoutTest.php` asserting the shell markup keeps `sidebar-logo`, `sidebar-nav`, and `sidebar-footer` in that order inside `.modern-sidebar` in both layouts, and that the stylesheet declares `min-height: 0` for `.sidebar-nav` and `flex-shrink: 0` for `.sidebar-footer`.
- [ ] **Step 2 (RED):** Confirm it fails.
- [ ] **Step 3 (GREEN):** Apply the three-row flex contract in CSS only: `min-height: 0` and `overscroll-behavior: contain` on `.sidebar-nav`, `flex-shrink: 0` on `.sidebar-footer`, and a visible scrollbar affordance. No markup change unless the test demands one.
- [ ] **Step 4 (VERIFY):** Run the test, build assets if the project requires it, and re-run Pint.
- [ ] **Step 5 (COMMIT):** `fix(layout): keep sidebar footer pinned and navigation scrollable`

#### Ticket-005: Sidebar Per-Link Gates (F-05)

- **Target Seam:** Sidebar navigation markup in `layouts/modern.blade.php` and `layouts/app.blade.php`.
- **Upstream Ref:** F-05 triage row; `routes/web.php` middleware for each linked route.
- **File Impact:** `resources/views/layouts/modern.blade.php`, `resources/views/layouts/app.blade.php`, `tests/Feature/SidebarNavigationVisibilityTest.php` (new) (Size M).
- [ ] **Step 1 (RED):** Write `tests/Feature/SidebarNavigationVisibilityTest.php` asserting, per seeded role: every rendered sidebar `href` answers `< 400` for that role, and every route the role may open has a sidebar entry. Include the `Collector` and `Auditor` roles that today see only Dashboard.
- [ ] **Step 2 (RED):** Confirm the non-admin cases fail.
- [ ] **Step 3 (GREEN):** Remove the `@can('manage-sakip')` wrapper. Wrap each link in the permission its route already requires (`view-performance-indicators`, `view-performance-data`, `view-assessments`, `view-reports`, `view-audit-trails`, `manage-users`, `manage-permissions`), using `SakipAuthority` where the role mapping is broader than one permission.
- [ ] **Step 4 (GREEN):** Apply the same structure to `layouts/app.blade.php`, keeping the legacy shell consistent.
- [ ] **Step 5 (GREEN):** Extend `tests/Unit/ReservedPermissionVocabularyTest.php` to scan `resources/views` for authority literals, so a future Blade `@can` on an unseeded permission fails the suite.
- [ ] **Step 6 (VERIFY):** Run the new test, `AdminTriageLandingTest`, and the vocabulary test; Pint.
- [ ] **Step 7 (COMMIT):** `fix(layout): gate sidebar links per route permission`

- [ ] **VERIFY PHASE 2:** Full suite, Pint, and a manual check at 900 px and 1280 px heights for each role.
- [ ] **APPROVAL PHASE 2:** 🛑 Stop for user confirmation.

---

### Phase 3: Account and Reports

#### Ticket-006: Password Form Method Spoofing (F-06)

- **Target Seam:** `PUT /settings/password`.
- **Upstream Ref:** `routes/web.php:141`; `account.blade.php:150`.
- **File Impact:** `resources/views/sakip/settings/account.blade.php`, `tests/Feature/AccountPasswordFormTest.php` (new) (Size XS).
- [ ] **Step 1 (RED):** Write `tests/Feature/AccountPasswordFormTest.php`: the settings page renders `@method('PUT')` inside the password form; a PUT request with the correct current password changes the hash; wrong current password returns a validation error; GET on the route is not allowed.
- [ ] **Step 2 (RED):** Confirm the method assertion fails.
- [ ] **Step 3 (GREEN):** Add `@method('PUT')` to the form. Keep `@csrf` and every field.
- [ ] **Step 4 (VERIFY):** Run the test and the existing account settings tests; Pint.
- [ ] **Step 5 (COMMIT):** `fix(settings): submit password form through the registered PUT route`

#### Ticket-007: Report Download Semantics (F-07)

- **Target Seam:** `GET /sakip/reports/{report}/export` and `GET /sakip/reports/{report}/download` semantics.
- **Upstream Ref:** F-07 triage row; `ReportController::export()` (`:417-434`).
- **File Impact:** `app/Http/Controllers/Sakip/ReportController.php`, `resources/views/sakip/reports/index.blade.php`, `resources/views/sakip/reports/show.blade.php`, `tests/Feature/ReportExportIsReadOnlyTest.php` (new), `tests/Feature/ReportExportGenerationTest.php` (rewrite) (Size L).
- [ ] **Step 1 (RED):** Write `tests/Feature/ReportExportIsReadOnlyTest.php`: a `GET` to the download route with no stored artifact returns `404` and leaves the report row unchanged; a stored artifact streams with the stored MIME type; the export endpoint produces a file and does not appear as a row action in the index markup.
- [ ] **Step 2 (RED):** Rewrite `ReportExportGenerationTest.php` so it keeps asserting the artifact is produced with the requested `file_format` while dropping the assertion that a read mutates `file_path`. Name the new expectation explicitly: export writes, download reads.
- [ ] **Step 3 (RED):** Confirm the F-07 flow fails (index links to export, show page hardcodes PDF).
- [ ] **Step 4 (GREEN):** Update the index action: `download` when `file_path` is filled, otherwise a disabled state or a "Buat Laporan" action, never a silent export. Update the show page to link `download` when an artifact exists and to label the fallback with the stored `file_format`.
- [ ] **Step 5 (GREEN):** Keep `export` reachable as an explicit action (form button or confirmation), with the existing policy check.
- [ ] **Step 6 (VERIFY):** Run the two report tests, `ReportDownloadTest`, `ReportApproveAndDownloadLinkTest`, and the full report group; Pint.
- [ ] **Step 7 (COMMIT):** `fix(reports): separate read-only download from explicit export`

#### Ticket-008: Report Year From Period (F-09)

- **Target Seam:** Report list "Tahun" cell.
- **Upstream Ref:** `reports/index.blade.php:126`; live schema has no `year`.
- **File Impact:** `resources/views/sakip/reports/index.blade.php`, `app/Models/Report.php` (accessor), `tests/Feature/ReportYearDisplayTest.php` (new) (Size XS).
- [ ] **Step 1 (RED):** Write `tests/Feature/ReportYearDisplayTest.php`: a report with `period = '2025'` renders `2025` in the Tahun column; `period = '2025-Q1'` renders `2025`; a null `period` renders `-`.
- [ ] **Step 2 (RED):** Confirm the null-column case fails.
- [ ] **Step 3 (GREEN):** Add a `reporting_year` accessor that extracts the first four-digit year from `period`, and render it.
- [ ] **Step 4 (VERIFY):** Run the new test and the report group; Pint.
- [ ] **Step 5 (COMMIT):** `fix(reports): derive the displayed year from the report period`

- [ ] **VERIFY PHASE 3:** Full suite and Pint.
- [ ] **APPROVAL PHASE 3:** 🛑 Stop for user confirmation.

---

### Phase 4: Presentation and Filter Contract

#### Ticket-009: Label and Date Localization (F-10)

- **Target Seam:** Indicator frequency labels, profile last-activity rows.
- **Upstream Ref:** `indicators/index.blade.php:117`, `indicators/show.blade.php:74`, `profile/show.blade.php:134-138`.
- **File Impact:** `config/sakip.php` (new), `resources/views/sakip/indicators/index.blade.php`, `resources/views/sakip/indicators/show.blade.php`, `resources/views/sakip/profile/show.blade.php`, `tests/Feature/LabelLocalizationTest.php` (new) (Size S).
- [ ] **Step 1 (RED):** Write `tests/Feature/LabelLocalizationTest.php`: `quarterly` renders `Triwulanan`, `monthly` `Bulanan`, `annual` `Tahunan`, an unknown value falls back to the raw label; the profile page renders a `d/m/Y` date and a last-activity row that tolerates a missing `last_login_at`.
- [ ] **Step 2 (RED):** Confirm both fail.
- [ ] **Step 3 (GREEN):** Add the frequency map to `config/sakip.php` and a small helper used by both indicator views. On the profile page, replace the absent column with `updated_at` labelled "Terakhir Diperbarui" and format as `d/m/Y`.
- [ ] **Step 4 (VERIFY):** Run the new test, the indicator and profile groups; Pint.
- [ ] **Step 5 (COMMIT):** `fix(ui): localize frequency and account activity labels`

#### Ticket-010: Data Collection Filter Parameter Contract (F-11)

- **Target Seam:** `GET /sakip/data-collection` query contract.
- **Upstream Ref:** `DataCollectionController::index()`; the filter form in `data-collection/index.blade.php`.
- **File Impact:** `resources/views/sakip/data-collection/index.blade.php`, `app/Http/Controllers/Sakip/DataCollectionController.php`, `tests/Feature/DataCollectionFilterContractTest.php` (new) (Size S).
- [ ] **Step 1 (RED):** Write `tests/Feature/DataCollectionFilterContractTest.php`: the form posts `status`; `?status=completed` filters to completed indicators; `?validation_status=completed` behaves identically (legacy alias); `?year=` and `?instansi=` still filter; an unknown `status` value is ignored rather than erroring.
- [ ] **Step 2 (RED):** Confirm the form-parameter assertion fails.
- [ ] **Step 3 (GREEN):** Rename the form field to `status`, keep the select options, and admit `validation_status` as an alias in the controller.
- [ ] **Step 4 (VERIFY):** Run the new test, the data-collection group, and the tenant isolation tests; Pint.
- [ ] **Step 5 (COMMIT):** `fix(data-collection): align filter form and controller parameter names`

#### Ticket-011: Detail Page Evidence Entry Point (F-08)

- **Target Seam:** `sakip/data-collection/{id}` evidence block.
- **Upstream Ref:** `show.blade.php:157-164`; `PerformanceDataPolicy::update`.
- **File Impact:** `resources/views/sakip/data-collection/show.blade.php`, `tests/Feature/EvidenceManagementEntryPointTest.php` (new) (Size XS).
- [ ] **Step 1 (RED):** Write `tests/Feature/EvidenceManagementEntryPointTest.php`: a `draft` record with evidence shows a "Kelola Bukti" link to the edit route for a user who may update it; a `submitted` record shows no such link; a user without update permission sees no link.
- [ ] **Step 2 (RED):** Confirm it fails.
- [ ] **Step 3 (GREEN):** Add the link inside the existing `@can('update')` and editable-status condition, using the established button classes.
- [ ] **Step 4 (VERIFY):** Run the new test and the evidence group; Pint.
- [ ] **Step 5 (COMMIT):** `fix(data-collection): link detail page evidence to the manage flow`

- [ ] **VERIFY PHASE 4:** Full suite and Pint.
- [ ] **APPROVAL PHASE 4:** 🛑 Stop for user confirmation.

---

### Phase 5: Regression Gate

#### Ticket-012: Full Suite and Browser Re-Test (F-01..F-11)

- **Target Seam:** Whole application.
- **Upstream Ref:** This plan, section 0.
- **File Impact:** None (verification only) (Size XS).
- [ ] **Step 1:** `php artisan test` with zero failures; record runtime against CON-001.
- [ ] **Step 2:** `./vendor/bin/pint --test` clean.
- [ ] **Step 3:** Coverage on changed files at or above CON-002.
- [ ] **Step 4:** Re-test on an isolated SQLite clone with the ego-browser: Data Collector downloads own draft evidence; Super Admin is blocked from editing a submitted record; `.sqlite` backup downloads; sidebar at 900 px reaches Admin Panel; each role sees its own links; password change succeeds; report list download does not change `updated_at`; Tahun shows the period year; frequency reads Triwulanan; filter bar filters; detail page links to evidence management.
- [ ] **Step 5:** Record before/after evidence in the walkthrough and update `docs/ARCHITECTURE.md` if `app/Support` is a new directory.
- [ ] **Step 6 (COMMIT):** `test(qa): verify the audit remediation end to end`

- [ ] **VERIFY PHASE 5:** All gates above green, no regression in previously passing suites.
- [ ] **APPROVAL PHASE 5:** 🛑 Stop and hand off to `/tdd-code-review`.

---

## 5. Test Impact Matrix

| Test file | Status | Covers |
| ----------- | -------- | -------- |
| `tests/Unit/SakipAuthorityTest.php` | New | T1 role/capability matrix |
| `tests/Feature/EvidenceAuthorizationTest.php` | New | T1 F-01 end to end |
| `tests/Feature/EvidenceDownloadLocalOnlyTest.php` | Edit | Remove local dotted minting |
| `tests/Feature/EvidenceTenantIsolationTest.php` | Edit | Remove local dotted minting |
| `tests/Feature/PerformanceDataLockTest.php` | New | T2 status lock incl. Super Admin |
| `tests/Feature/AdminMaintenanceViewTest.php` | New | T3 allowlist and traversal |
| `tests/Feature/ModernLayoutSidebarLayoutTest.php` | New | T4 shell contract |
| `tests/Feature/SidebarNavigationVisibilityTest.php` | New | T5 role to link matrix |
| `tests/Unit/ReservedPermissionVocabularyTest.php` | Edit | Extend scan to `resources/views` |
| `tests/Feature/AccountPasswordFormTest.php` | New | T6 method spoofing |
| `tests/Feature/ReportExportIsReadOnlyTest.php` | New | T7 read does not mutate |
| `tests/Feature/ReportExportGenerationTest.php` | Rewrite | T7 export artifact only |
| `tests/Feature/ReportYearDisplayTest.php` | New | T8 year derivation |
| `tests/Feature/LabelLocalizationTest.php` | New | T9 labels and dates |
| `tests/Feature/DataCollectionFilterContractTest.php` | New | T10 parameter contract |
| `tests/Feature/EvidenceManagementEntryPointTest.php` | New | T11 detail page link |

---

## 6. Rollback / Recovery Plan

- **RBCK-001 (T1, T2):** Authorization changes are isolated to policy bodies and one helper. Revert the commit; no migration involved. If the helper stays and only one policy regresses, revert that policy file and keep the seam.
- **RBCK-002 (T3):** Reverting restores the `.sql`-only whitelist. No stored data changes; backups are untouched.
- **RBCK-003 (T4, T5):** CSS and Blade only. `git checkout -- public/css/modern-sakip.css resources/views/layouts` restores the prior shell. The sidebar test goes with the revert.
- **RBCK-004 (T7, T8):** The export side effect is the only behavioral loss. Reverting restores the old `ReportExportGenerationTest` expectations together with the controller.
- **RBCK-005 (all):** No migration, no seeder change, no stored-data mutation is planned. Every ticket is revertible with a single commit revert.

---

## 7. Final Floor-Guard Gate

- [ ] Full suite passes with zero failures and zero skipped tests.
- [ ] No `@ts-ignore` equivalent, no disabled linter rule, no deleted assertion.
- [ ] Coverage on changed files at or above 80 %.
- [ ] `ArchitectureGuardTest` green.
- [ ] No new permission row in the production seeder.
- [ ] `docs/ARCHITECTURE.md` updated for `app/Support`.
- [ ] Every finding F-01..F-11 has a named passing test or a documented browser re-test step.

---

## 8. Out of Scope (Observed, Not Fixed Here)

These were seen during the audit and deliberately excluded to keep this plan reviewable:

- Escape key does not close the audit-detail modal.
- CPT grouping drift on the assessment screen.
- Header CPT code rendering.
- `ComplianceService` hang under an empty indicator set.
- `ProgramController::store()` redirect target.
- Multi-file evidence upload rendering empty cards.
- `report.year` as a real column (this plan derives it instead).
- A formal submission-revision workflow for locked performance data (see RISK-001).

---

## 9. Deviations Recorded During Execution (2026-12-07)

Recorded by the post-execution review (`plan-refactor-ego-browser-audit-remediation-1.0.md`, TASK-203). The code and its tests are the contract; this section keeps the plan from contradicting them for anyone resuming from it.

- **DEC-007 (T7) as implemented:** `ReportController::export()` remains the explicit write that produces the artifact (`file_path`, `file_format`, `status`). `download` only streams a stored artifact and answers 404 when none exists. The views link `download` when `file_path` is filled and otherwise offer a labelled "Buat berkas" export action. `ReportExportGenerationTest.php` was left unchanged because it pins the explicit export only. REQ-007 holds: no read path mutates a report.
- **DEC-010 (T10) reversed:** `validation_status` is the canonical filter parameter and `status` stays as the alias (`DataCollectionController::index()`, `data-collection/index.blade.php`). The F-11 triage was stale at `f67a7d2`: both surfaces already agreed since `ab847d9`. T10 Steps 2-3 (rename the form field, expect RED) were therefore not executed; `DataCollectionFilterContractTest.php` pins the existing contract instead. REQ-010 holds.
- **T3 status code:** an unknown backup filename answers 403 (`File not allowed.`), the controller's pre-existing contract, instead of the 404 named in T3 Step 1.
- **Test file names:** `AdminMaintenanceBackupAccessTest.php` replaces the planned `AdminMaintenanceViewTest.php`. `ReportExportGenerationTest.php` was not rewritten.
- **Unplanned files, each forced by a failing test:** `UserPolicy::updatePassword` (the fixed form reached an authorize call for an ability that never existed), `AuditLogPolicy::viewAny` using `$user->can()` (fails closed on a missing permission row instead of throwing), eight reserved ability names in `PermissionManagementController` (the vocabulary scan extended to Blade), `SakipPolicyAbilityMatrixTest.php` (RISK-002 pin).
- **T2 Step 4:** satisfied by the `edit()` redirect to the detail page (spec section 4.6); no read-only edit view was added.
- **TASK-102/103 rerun (2026-12-07):** the owner lifted the user story 1.1 exclusion for the DELETE route, so the lock now covers `destroy()`. `LabelLocalizationTest::the_profile_page_renders_a_dd_mm_yyyy_date_and_no_missing_column` scanned the whole page for month abbreviations and failed in the full suite whenever Faker picked a name containing one (`Juliet Armstrong`); the assertion now matches date-shaped text only.
- **A-101b (2026-12-07):** the throttle cases spend their budget at the `RateLimiter` seam using the middleware key (`md5($limiterName.$limit->key)`) and keep one HTTP request per case for the route contract. Profiling showed the cost was `StartSession` on each POST /login (about 200 ms), not the limiter: disabling throttle changed 213.5 ms to 205.7 ms. Full suite went from 32.34 s to 24.26 s with the assertions preserved.
