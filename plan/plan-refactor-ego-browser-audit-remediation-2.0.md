---
goal: Close the review findings on the ego-browser audit remediation, restore the assertions weakened by the throttle-seam optimization, and settle the coverage-scope question with a recorded decision
version: 2.0
date_created: 2026-12-07
last_updated: 2026-12-07
status: Planned
tags: ["refactor", "clean-code", "architecture", "security", "tdd"]
upstream_review: "/tdd-code-review of 920b930..HEAD (dc1c242) against spec/spec-evidence-integrity-locking.md and plan/plan-refactor-ego-browser-audit-remediation-1.0.md"
target_executor: /tdd-write-code
---

# Refactoring & Remediation Plan: Ego-Browser Audit Remediation (post-review, round 2)

## 0. Review Baseline

- Range: `920b930..HEAD` (`dc1c242`), 9 commits, 20 files, +452/-175.
- Verified at HEAD during this review: `OK (596 tests, 3804 assertions)`; runtimes **24.80 s, 23.86 s, 23.05 s** over three independent runs; `vendor/bin/pint --test` PASS 323 files; `FloorGuardTest` + `ArchitectureGuardTest` green (5 tests, 12 assertions).
- Floor-Guard scan of the whole diff: no `@phpstan-ignore`, `@ts-ignore`, `eslint-disable`, `# noqa`, `markTestSkipped`, `->skip()`, `markTestIncomplete`, or `withoutExceptionHandling`. **No suppression was introduced.**
- No `CONSTRAINTS.md`, `phpunit.xml`, or `.github/**` change in the range, so no threshold was lowered.
- No CRITICAL finding. No exploitable authorization bypass or data-exposure path was constructed from these 9 commits: the `Gate::before` bypass is correctly handled by the controller guard outside `Gate`, the Blade status gate, and the policy early return, and `withoutGlobalScope(InstansiScope::class)` correctly leaves `SoftDeletingScope` active.

## 1. Traceability: Requirements & Constraints

- **REQ-001 / A-01**: The maintenance index never lists a path the download action refuses, including a directory whose name carries an allowed extension.
- **REQ-002 / A-02**: The authenticated-bypass test proves the guest budget is exhausted **and** hits a route that actually carries `throttle:guest`.
- **REQ-003 / A-03**: The separate-budgets test proves the property through HTTP for two distinct accounts.
- **REQ-004 / A-04**: No assertion depends on wall-clock decrement.
- **REQ-005 / A-05**: The localization guard rejects every English date shape it claims to reject, including `M d, Y`.
- **REQ-006 / A-06**: The vocabulary scanner reads underscore-bearing literals, so the `sakip.evidence.*` family is actually defended.
- **REQ-007 / A-07**: The delete path has a positive case proving a permitted actor can still delete a draft.
- **REQ-008 / A-08**: The report index exposes no export affordance to an actor without export authority, and the test sees the header and modal, not only the row.
- **REQ-009 / SPEC-01**: The coverage unit is **settled**: `CONSTRAINTS.md` A-102 (2026-12-07) fixes it to **per-file rows**, with mechanical merge-base comparison replacing author judgement. Decided by the product owner as option (b).
- **REQ-010 / SPEC-02**: `PerformanceDataPolicy::delete()` is exercised on both branches.
- **REQ-011 / SPEC-03**: The REQ-001 render matrix covers owner, Super Admin, and the `manage-high-level-settings` holder.
- **REQ-012 / SPEC-04**: The `download` branch of the report index gate is exercised.
- **REQ-013 / SPEC-05**: The `manage-high-level-settings` exemption is documented in the reserved-name constant docblock.
- **PRN-001**: Status and owner locks stay outside `Gate`; `Gate::before` grants Super Admin everything (`app/Providers/AppServiceProvider.php:116-118`).
- **PRN-002**: The vocabulary guard stays mechanically complete; its blind spot is documented, never silent.
- **SEC-001**: No change reopens the locked-record delete path (spec §4.2 step 4, §4.6).
- **TEST-001**: Every change lands with a RED test failing for the stated reason before the GREEN edit.
- **TEST-002 / CONSTRAINTS §3 rules 2 and 4**: No assertion is removed or weakened. Restoring the weakened ones is this plan's core purpose.

---

## 2. Implementation Steps

> **⚠️ EXECUTION DIRECTIVE FOR AI AGENTS (`/tdd-write-code`):**
> Execute phase by phase through strict TDD. Write the failing regression test (RED), implement the fix (GREEN), verify. After each phase, **STOP AND WAIT** for user approval.

### Implementation Phase 1: Restore Test Efficacy (the weakened assertions)

- **GOAL-001:** Put back every property the throttle optimization dropped, at the seam where it is cheap, without restoring the runtime cost.

| Task ID | Description (Exact File Paths & TDD Steps) | Ref ID | Completed | Date |
| ------- | ------------------------------------------ | ------ | :-------: | :--: |
| TASK-301 | **Step 1 (RED):** `tests/Feature/RateLimitingTest.php` `authenticated_user_can_bypass_guest_rate_limit` (:216-227): exhaust the guest budget with `for ($i = 0; $i < 30; $i++) { RateLimiter::hit($this->limiterKey('guest', '127.0.0.1'), 60); }`, drive `GET /` (the only route carrying `throttle:guest`, verified via `php artisan route:list`) while authenticated, assert the status is not 429. Confirm RED by removing the `Limit::none()` branch for resolved users in the limit provider and observing the test fail. **Step 2 (GREEN):** restore the branch and rewrite the comment at :220-221 to state exactly what is asserted. | REQ-002 | [x] | 2026-12-07 |
| TASK-302 | **Step 3 (RED):** same file `different_users_have_separate_rate_limits` (:107-117): keep the two-key seam assertion, then add one `POST /login` per email at a spent budget — 429 for `user1@example.com`, non-429 for `user2@example.com`. Keep the two `User::factory()` calls; they become the actors for the HTTP cases. Confirm the second assertion fails if the limiter key ignores the email. | REQ-003 | [x] | 2026-12-07 |
| TASK-303 | **Step 4 (GREEN):** same file :82: `assertGreaterThanOrEqual(60, RateLimiter::availableIn($key))` becomes `assertGreaterThan(0, RateLimiter::availableIn($key))`, with a comment naming the reason (the value decrements in real time). Prove it by running the file twice with a scratch copy that injects `sleep(2)` between the hits and the assertion; the file must pass both times. | REQ-004 | [x] | 2026-12-07 |
| TASK-304 | **Step 5 (RED):** `tests/Feature/LabelLocalizationTest.php` :118-124: add assertable cases that an `M d, Y` leak (`Jan 15, 2026`) and `Dec 5, 2025` are rejected. Confirm both fail against the shipped pattern. **Step 6 (GREEN):** widen the pattern to `\b(?:Jan\|Feb\|Mar\|Apr\|May\|Jun\|Jul\|Aug\|Sep\|Sept\|Oct\|Nov\|Dec)[a-z]*\.?\s+(?:\d{1,2},?\s+)?\d{4}\b`. Keep the existing positive assertion and the Faker name that caused the original false positive (`Juliet Armstrong`) as a regression case. | REQ-005 | [x] | 2026-12-07 |
| TASK-305 | **Step 7 (RED):** `tests/Unit/ReservedPermissionVocabularyTest.php` :155: add `$this->assertContains('sakip.evidence.bulk_upload', $literals)` and the same for `sakip.data_collector`. Confirm both fail because the filter drops `_`. **Step 8 (GREEN):** change the filter to `/^[a-zA-Z0-9 ._\-]+$/`. Re-run: every newly surfaced literal must already sit in `RESERVED_POLICY_PERMISSION_NAMES` or be added with a one-line justification in the constant docblock. | REQ-006 | [x] | 2026-12-07 |
| TASK-306 | **Step 9 (RED):** `tests/Feature/PerformanceDataLockTest.php`: add `a_draft_record_is_deleted_by_a_permitted_user` — draft record, actor holding `manage-high-level-settings`, `delete(route('sakip.data-collection.destroy', $record))`, assert redirect to `sakip.data-collection.index`, `assertSoftDeleted('performance_data', ...)`, exactly one `DELETE` `AuditLog` row. Verified during review: the route exists (`DELETE sakip/data-collection/{performanceData}`), `resources/views/sakip/data-collection/index.blade.php` exists at HEAD, and `destroy()` redirects there at controller :806-808, so the assertion target is sound. Confirm the test passes against the current controller, then prove it can fail by temporarily forcing `abort(403)` in `destroy()`. | REQ-007 | [x] | 2026-12-07 |
| TASK-307 | **Step 10 (RED):** `tests/Feature/ReportExportIsReadOnlyTest.php` :91-109: assert the viewer also does not see `data-bs-target="#exportModal"` and `downloadSelectedReport()`. Confirm RED (both are currently rendered at `index.blade.php:23-26` and `:234`). **Step 11 (GREEN):** `resources/views/sakip/reports/index.blade.php`: gate the header button and the modal footer with the same authority check the row already uses. | REQ-008 | [x] | 2026-12-07 |
| TASK-308 | **VERIFY**: `php -d memory_limit=512M vendor/bin/phpunit --colors=never`, `vendor/bin/pint --test`, and three consecutive full runs to confirm the runtime stays under the 30.0 s floor. Record all three `Time:` lines. | TEST-002 | [x] | 2026-12-07 |
| TASK-309 | **APPROVAL**: 🛑 Wait for explicit user confirmation to proceed to Phase 2. Authorized by the product owner's `lanjut ke /tdd-write-code` instruction covering the whole plan. | - | [x] | 2026-12-07 |

### Implementation Phase 2: Restore Coverage and Settle the Coverage Unit

- **GOAL-002:** Close the uncovered policy branch and replace the executor's coverage redefinition with a recorded decision owned by the product owner.

| Task ID | Description (Exact File Paths & TDD Steps) | Ref ID | Completed | Date |
| ------- | ------------------------------------------ | ------ | :-------: | :--: |
| TASK-310 | **Step 1 (RED):** `tests/Feature/PerformanceDataLockTest.php`: call `PerformanceDataPolicy::delete($user, $locked)` directly for `submitted`, `validated`, `approved` and assert `false`; call it for `draft` with an authorized actor and assert `true`; for `draft` with an unauthorized actor and assert `false`. Verified during review: Clover reports `PerformanceDataPolicy.php:58` with 3 hits and `:59` (`return false;`) with **0 hits**, so this branch is currently unreachable by any test. **This task is now mandatory, not optional.** `CONSTRAINTS.md` A-102 (recorded 2026-12-07) classifies this file as a **regression** under outcome 1: per-file coverage fell **77.42 % → 75.76 %** because of the new guard, and a slice may not lower a touched file's coverage. Covering line 59 restores the file to **78.79 %**. The slice may not be called closed until this lands. | REQ-010, SPEC-02, CON-002 | [x] | 2026-12-07 |
| TASK-311 | **Step 2 (RED):** same file: run the render matrix for the three actors TASK-101 names — owner, Super Admin, and the `manage-high-level-settings` holder (`$deleteManager`, already defined at :78-84) — for `submitted`, `validated`, `approved` (form absent) and `draft` (form present for the authorized holder). Currently only Super Admin is asserted. | REQ-011, SPEC-03 | [x] | 2026-12-07 |
| TASK-312 | **Step 3 (RED):** `tests/Feature/ReportExportIsReadOnlyTest.php`: add a case whose fixture has a non-null `file_path`, so `$hasArtifact` is true and the `can('download', $report)` branch runs. Assert a viewer holding `download` but not `export` sees the anchor, and a viewer holding neither sees nothing. | REQ-012, SPEC-04 | [x] | 2026-12-07 |
| TASK-313 | **Step 4 (docs):** `app/Http/Controllers/Admin/PermissionManagementController.php` :155-168: add the docblock paragraph TASK-107 required — exempt `manage-high-level-settings` because it is a seeded permission deliberately used as a Gate ability, and note that `view` is the broadest reserved name in the set. | REQ-013, SPEC-05 | [x] | 2026-12-07 |
| TASK-314 | **Step 5 (decision record) — DECIDED, option (b).** `CONSTRAINTS.md`: **A-102 recorded 2026-12-07** (product owner chose option **(b)**, per-file rows). The unit is the file's total line coverage, matching the table and A5; the changed-lines reading is explicitly rejected. Enforcement is now mechanical and independent of the author's judgement: compare each touched file's per-file coverage at the merge base against HEAD — a lowering of a file already above the 75 % floor is a **regression** that must be restored before the slice closes; a file already below the floor at the merge base is **pre-existing debt** tracked in `CON-002-DEBT` and must not be lowered further. Concrete outcome for this slice: `PerformanceDataPolicy.php` 77.42 % to 75.76 % is a **regression** (closed by TASK-310, which restores it to 78.79 %); `DataCollectionController.php` 69.25 % to 69.28 % is **pre-existing debt** entered in `CON-002-DEBT` (+58 covered statements to reach the floor, standalone campaign). No threshold and no scope changed; §3 rule 5 still in force. | REQ-009, SPEC-01 | [x] | 2026-12-07 |
| TASK-315 | **Step 6 (docs):** `plan/plan-refactor-ego-browser-audit-remediation-1.0.md` :110: correct the TASK-211 sentence that claims changed-line coverage is "complete". Replace with the measured truth (`DataCollectionController.php:769` = 6 hits; `PerformanceDataPolicy.php:58` = 3 hits; `:59` = 0 hits before TASK-310) and a pointer to whichever decision TASK-314 records. Do not delete the original note; mark it corrected. | REQ-009, SPEC-02 | [x] | 2026-12-07 |
| TASK-316 | **VERIFY**: Full suite, Pint, and `php -d memory_limit=1024M vendor/bin/phpunit --coverage-clover=/tmp/clover-r2.xml`. Re-parse the Clover entries for both `app/` files and record the per-file line percentages plus the specific counts for lines 58-59 and 769. Confirm `PerformanceDataPolicy.php` statement coverage rose above 75.76 %. | TEST-002 | [x] | 2026-12-07 |
| TASK-317 | **APPROVAL**: 🛑 Wait for explicit user confirmation before closing the review. **Evidence at this point:** `OK (614 tests, 3857 assertions)` in 25.87 s, Pint PASS. Clover: `PerformanceDataPolicy.php` **26/33 = 78.79 %** (above the 77.42 % merge-base, so the A-102 outcome-1 regression is closed; line 58 = 9 hits, line 59 = 3 hits, was 0). `DataCollectionController.php` **727/1019 = 71.34 %**, up from 69.25 % (pre-existing debt, still below floor; +38 statements remain, carried in `CON-002-DEBT`). | - | [x] | 2026-12-07 |

### Implementation Phase 3: Optional Hardening (non-blocking)

- **GOAL-003:** Address the OPTIONAL and NIT findings. None of these block the review.

| Task ID | Description (Exact File Paths & TDD Steps) | Ref ID | Completed | Date |
| ------- | ------------------------------------------ | ------ | :-------: | :--: |
| TASK-318 | `app/Http/Controllers/Admin/MaintenanceController.php` :250-264: add `is_file()` filtering inside `allowedBackupFiles()` so a directory named `*.sql` is never listed. Verified during review: `glob("/tmp/gtest/*.sql")` returns a directory, and `filesize()` on it returns 64. RED first: place `dir.sql` in the fixture backup path and assert its absence from the index. | A-01 **Done.** RED: `a_directory_with_an_allowed_extension_is_not_listed_as_a_backup` failed against the unfiltered `glob()`; GREEN: `array_filter(..., 'is_file')` inside the shared `allowedBackupFiles()`, so index, download and delete all agree. | [x] | 2026-12-07 |
| TASK-319 | **Resolved by inspection, option (pin), no code change.** The review's A-09 claimed no test pins either behaviour. That was wrong: `AdminPermissionLifecycleTest::super_admin_can_create_an_authority_bearing_permission_name` already pins that Super Admin **may mint** a reserved name (`view-executive-dashboard`, reserved at controller :38), and `renaming_away_from_a_reserved_name_is_denied_even_for_super_admin` pins that Super Admin **may not rename** one. Together they encode a coherent deliberate rule: minting grants nothing a Super Admin lacks, while renaming destroys a reserved identity. Hoisting `abortIfReservedName()` above `isAdmin()` would break the first pin, so the hoist is rejected. Both pins verified green (3 tests, 6 assertions). A-09 is corrected in the review record. | A-09 | [x] | 2026-12-07 |
| TASK-320 | `app/Http/Controllers/Admin/MaintenanceController.php` :36-37: either sanitize names before listing so the allowlist matches what download compares, or soften the comment to the guarantee that actually holds. | A-10 **Done.** RED: `a_file_whose_name_download_would_rewrite_is_not_listed` (a name containing a space) failed; GREEN: the allowlist keeps only names that survive `sanitizeFilename()` unchanged, so the F-03 comment is now true rather than softened. | [x] | 2026-12-07 |
| TASK-321 | `tests/Feature/RateLimitingTest.php` :7: remove the `ThrottleRequests` import or reference the class in code. `tests/Feature/AuthenticationTest.php` :220: extract `md5('login'.…)` into a shared helper used by both files, so a limiter-key change cannot silently stop matching. | A-11, A-12 **Done.** New `tests/Support/DerivesLimiterKeys` trait follows the existing `tests/Support` gerund convention; `RateLimitingTest` lost the dead `ThrottleRequests` import and its private duplicate, `AuthenticationTest` lost the `md5('login'.…)` literal. 16 `@var User` refinements were added where `User::factory()->create()` feeds `actingAs()`, matching the two sibling files. Three pre-existing intelephense alias blind spots (`\URL::` ×2, `auth()->user()`) were left untouched: they resolve at runtime (`class_exists('URL')` true) and sit outside this ticket. | [x] | 2026-12-07 |
| TASK-322 | `tests/Feature/AuditExportAndPasswordPolicyTest.php` :110: add an assertion pinning the shipped default `config('sakip.audit.export_row_limit')` separately from the overridden ceiling. | A-13 **Done.** `the_audit_export_ceiling_defaults_to_the_documented_fifty_thousand_rows` pins the shipped 50000; proven by a deliberate wrong pin (49999) failing first. `phpunit.xml` and `.env.testing` do not override the key. | [x] | 2026-12-07 |
| TASK-323 | **VERIFY**: Full suite and Pint; confirm the optional phase changed no assertion semantics outside its own tasks. | TEST-002 **Done.** `OK (617 tests, 3862 assertions)` at 23.49 s and 23.87 s; Pint PASS; Floor-Guard CLEAN over the full diff. Phase 3 added 3 tests and 0 assertion relaxations outside its own tasks. | [x] | 2026-12-07 |

---

## 3. Structural Remedies & Alternatives

- **ALT-001:** Restore the weakened properties at the `RateLimiter` seam instead of reverting to dozens of full `POST /login` calls. Reverting would put the suite back above 30 s; the seam keeps the runtime and still proves the property, provided each seam test states what it proves and one HTTP case per property stays.
- **ALT-002:** For A-05, widen the regex rather than restoring the whole-HTML English-month scan. The old scan was correct in intent but produced a false positive on Faker names (`Juliet Armstrong` → `Jul`), which is why it was changed. A widened regex keeps both properties: it rejects date shapes and permits a proper name containing a month prefix.
- **ALT-003:** For SPEC-01, the plan deliberately refuses to choose. An executor-chosen threshold reinterpretation is exactly the failure recorded in TASK-211. TASK-314 makes the owner decide and records the answer.
- **ALT-004:** The policy branch (TASK-310) is closed with a direct policy call rather than an HTTP round trip, because the branch is only reachable when the controller guard is bypassed. Testing it through HTTP would require removing the controller guard, which would defeat the defence-in-depth design (spec §4.2 step 4, and ALT-001 of the v1.0 plan).

## 4. Files Affected

- **FILE-001:** `tests/Feature/RateLimitingTest.php` (A-02, A-03, A-04, A-11)
- **FILE-002:** `tests/Feature/AuthenticationTest.php` (A-12)
- **FILE-003:** `tests/Feature/LabelLocalizationTest.php` (A-05)
- **FILE-004:** `tests/Unit/ReservedPermissionVocabularyTest.php` (A-06)
- **FILE-005:** `tests/Feature/PerformanceDataLockTest.php` (A-07, SPEC-02, SPEC-03)
- **FILE-006:** `tests/Feature/ReportExportIsReadOnlyTest.php` (A-08, SPEC-04)
- **FILE-007:** `tests/Feature/AdminMaintenanceBackupAccessTest.php` (A-01)
- **FILE-008:** `tests/Feature/AuditExportAndPasswordPolicyTest.php` (A-13)
- **FILE-009:** `resources/views/sakip/reports/index.blade.php` (A-08)
- **FILE-010:** `app/Http/Controllers/Admin/MaintenanceController.php` (A-01, A-10)
- **FILE-011:** `app/Http/Controllers/Admin/PermissionManagementController.php` (A-09, SPEC-05)
- **FILE-012:** `CONSTRAINTS.md` (SPEC-01 decision record only)
- **FILE-013:** `plan/plan-refactor-ego-browser-audit-remediation-1.0.md` (corrected TASK-211 note)

## 5. Rollback / Recovery Plan

- **RBCK-001:** Phase 1 and Phase 2 land as separate commits. `git revert <sha>` restores the prior state; no migration, seeder, or stored-data change is involved.
- **RBCK-002:** Widening the vocabulary filter (TASK-305) may surface literals that need reserving. If a newly surfaced literal cannot be justified, revert TASK-305 alone and file the blind spot as a known documented limitation rather than leaving the guard silently incomplete.
- **RBCK-003:** The `CONSTRAINTS.md` decision record (TASK-314) is a documentation change and can be reverted independently of every code task.
- **RBCK-004:** If restoring the guest-budget exhaustion test (TASK-301) pushes the suite above 30 s, measure first: one 30-request loop is cheaper than the 61 HTTP requests removed in `dc1c242`. If it still breaches, escalate to the product owner instead of weakening the assertion again.

## 6. Known Limitations Carried, Not Fixed Here

- **spec §1.1 DELETE-route exclusion (SPEC-07):** the spec still lists "Qualifying the record DELETE route" as out of scope at `spec-evidence-integrity-locking.md:45-50`. The lift exists only as prose in the two plans. No PRD, CONSTRAINTS, ADR, or session record in the repository evidences it. Either add that record or note the route in the spec.
- **spec §4.6 universal status lock (SPEC-08):** only edit and delete are status-gated at `resources/views/sakip/data-collection/show.blade.php:26` and `:74`. Validate and reject remain inside `@can` within the `submitted` branch (`:39-71`), so the spec's universal-lock clause is not satisfied at HEAD. Outside this range.
- **`app/Services/PerformanceDataUpdateService.php` and `tests/Concurrency/` do not exist** while spec §4.2 mandates them for Phase 1. Consistent with the spec preamble stating implementation has not started (`:16-17`), but this range should not be read as spec conformance beyond §4.2 step 4, §4.6, and §4.8.
- **Untracked authoritative artefacts (SPEC-09):** `spec/spec-evidence-integrity-locking.md`, this plan's v1.0 predecessor, and `plan/plan-fix-ego-browser-audit-findings-v1.0.md` are untracked, so no commit pins the reviewed baseline.
