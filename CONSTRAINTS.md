# Project Quality Constraints (`CONSTRAINTS.md`)

> **Project:** SAKIP (Sistem Akuntabilitas Kinerja Instansi Pemerintah)
> **Last Calibrated On:** 2026-09-24

<!-- markdownlint-disable -->

## 1. Quality Thresholds

| Metric | Target Threshold | Hard Floor (CI Failure) | Enforcement Tool |
| --- | --- | --- | --- |
| PHPUnit suite (Unit + Feature) | 100% pass | 100% pass | `php artisan test` |
| Unit test suite runtime (SLA) | < 10.0s | < 20.0s (investigate before merge) | `php artisan test --testsuite=Unit` |
| Full suite runtime (SLA) | < 25.0s | < 30.0s (investigate before merge) | `php artisan test --profile` (its `Duration:` line) |
| Line coverage — **changed files** (diff scope) | >= 80% | >= 75% | `php artisan test --coverage` — read the per-file rows for the files a change touches |
| Line coverage — whole `app/` (**ratchet**) | never below the recorded baseline | never below the recorded baseline | `php artisan test --coverage` (its `Total:` row) |
| Branch coverage | >= 75% | >= 70% | `php artisan test --coverage` — **unverified**: PCOV reports line metrics only and Xdebug is not installed |
| Feature regression coverage | All changed behavior covered | No behavior change without a focused regression test | PHPUnit |
| PHP formatting | 0 violations in changed PHP files | 0 formatter errors | `./vendor/bin/pint --test --no-interaction` |
| Architecture guards | `ArchitectureGuardTest` green | No guard regressions | PHPUnit (`tests/Unit/ArchitectureGuardTest.php`) |
| Tenant isolation | `InstansiScope` intact on instansi-scoped models | No unscoped read/write outside an authorized path covered by a test | PHPUnit (`tests/Feature/TargetTenantIsolationTest.php`, `tests/Feature/EvidenceUpdateIsolationTest.php`) |
| Dependency security | 0 known high/critical advisories | No new high/critical findings | `composer audit --locked` and `npm audit --omit=dev` |
| Frontend asset build | Production build succeeds | Build failure blocks merge | `npm run build` |
| Database safety | Migrations apply cleanly and rollback where supported | No destructive or data-losing migration without explicit approval and a tested recovery plan | Laravel migrations / tests |

> [!IMPORTANT]
> **Measured baselines (2026-09-26).** Unit suite **1.34 s** (SLA met with a 7× margin), full suite **12.21–12.37 s** (151 tests, 0 skipped, 731 assertions), line coverage **8.8 %** over `app/` and **91.8–100 %** for the admin-triage slice — commands and per-file rows in `docs/retro/retro-admin-triage-landing-2026-09-26.md` §0–§1. The ratchet row may only be **raised** when the measured total rises; it may never be lowered to accommodate a regression.

> [!IMPORTANT]
> **Measured baseline (2026-10-25, A-101 decided).** After the security-remediation cycle the suite is **313 tests (60 unit / 253 feature), 0 skipped, 2 430 assertions**: Unit **1.39 s** (SLA met), full suite **21.7–23.4 s** over six runs. Per-test cost improved (~73 ms vs ~81 ms in September); the previous full-suite SLA (< 15 s) was breached purely by **test volume** (the suite doubled with the security regression suites). The **product-owner decision (A-101, delegated 2026-10-25)** recalibrates the full-suite runtime row to **< 25.0 s target / < 30.0 s hard floor**, effective immediately, so the measured baseline passes honestly. The rate-limit seam optimization (retro KB-P3; ≈ 7 s recoverable) remains open as **A-101b** — recovering time does not change this row until a re-measure. The whole-`app/` coverage ratchet and all other rows are unaffected; §3 rule 5 still forbids using this recalibration to hide any correctness regression.

> [!CAUTION]
> **A5 decision record (product owner, 2026-09-26).** Line coverage is now measured in **two scopes**. The bar for **changed** code is unchanged (>= 80 % target / >= 75 % floor); the whole-`app/` figure is governed by a ratchet instead of an absolute floor. This supersedes the former single ">= 75 % over the whole suite" row, which had been reported *unverified* for four sessions and is unmeetable without a project-wide legacy campaign (99 of ~132 instrumented files sit at 0.0 %; PCOV *is* installed, so the number was never unknown — it is 8.8 %). This is a **scope change, not a lowering of the bar for changed code**; `CONSTRAINTS.md` §3 rule 5 still forbids lowering any threshold to conceal a regression. **A6 decision record (same date):** the full-suite runtime SLA above mirrors the Unit-suite shape and is set against the measured 12.21–12.37 s baseline. Branch coverage stays **unverified** until Xdebug is installed.

> [!CAUTION]
> **A-102 decision record (product owner, 2026-12-07). Coverage unit for changed files.**
>
> **Question settled.** The row above reads "Line coverage — changed files (diff scope) … read the **per-file rows** for the files a change touches". A reporting ambiguity allowed two readings to coexist: (i) *per-file rows*, the file's total line coverage, and (ii) *changed lines only*, the lines the diff touches. Measured on the `920b930..HEAD` slice, the two readings disagree on the same code: `DataCollectionController.php` is **69.28 %** per file but 1/1 on changed lines; `PerformanceDataPolicy.php` is **75.76 %** per file but 2/3 on changed lines.
>
> **Decision: reading (i), per-file rows.** The unit is the file's total line coverage as reported by the Clover/`--coverage` per-file row. This is what the table and the A5 record already say; no threshold and no scope changes. The changed-lines reading is **rejected**, because it scores a file's health by the size of the diff: a one-line edit to a 1 019-statement file reports 100 % while the file sits at 69 %, which is how a genuine coverage regression passed review unnoticed in this slice.
>
> **Enforcement, now mechanical and independent of the author's judgement.** For every file a change touches, compare the per-file line coverage at the merge base against the value at HEAD. Three outcomes:
>
> 1. **The change lowers a touched file's per-file coverage, and the file was already above the 75 % floor** — this is a regression. It must be restored to at least its merge-base value before the slice closes. A slice may not pay for new behaviour with another file's coverage.
> 2. **The file was already below the 75 % floor at the merge base** — this is pre-existing debt, not a regression of this slice. The obligation is only that the change must not lower it further. The file is recorded in `CON-002-DEBT` below and is out of scope for the slice that merely touches it.
> 3. **The change raises a touched file's coverage** — bar met, nothing to do.
>
> **Applied to `920b930..HEAD`.**
>
> - `app/Policies/PerformanceDataPolicy.php`: **77.42 % → 75.76 %**, a **−1.66 pp lowering** by outcome 1. Cause: the new `return false;` status guard (line 59) is unreachable through HTTP, because `DataCollectionController::destroy()` aborts on the same condition first (spec §4.2 step 4, defence in depth). Remedy is a direct policy test, not a relaxed bar: `plan-refactor-ego-browser-audit-remediation-2.0.md` TASK-310 covers line 59 and restores the file to **78.79 %**. **This slice may not be called closed until that lands.**
> - `app/Http/Controllers/Sakip/DataCollectionController.php`: **69.25 % → 69.28 %** in the original slice. Line 769 was exercised six times. The controller needed **58 more covered statements** at that review, so outcome 2 recorded the shortfall as pre-existing debt. The closure record below reports the subsequent measurement.
>
> **`CON-002-DEBT` (closed 2026-12-07).** Full-suite PCOV/Clover line coverage for `app/Http/Controllers/Sakip/DataCollectionController.php` rose from **727/1 019 (71.34 %)** to **830/1 019 (81.45 %)**. The controller meets the 75 % floor and the 80 % target. `DataCollectionImportAndValidationTest` exercises bulk CSV request validation, partial import, duplicate preservation, and import audit logging through the HTTP route.
>
> **`CON-003-DEBT` (opened 2026-12-08, owner decision).** Three files Phase 1 of
> `plan/plan-evidence-integrity-locking.md` touches stay below the 75 % per-file
> floor, measured with PCOV at `bae54a9` against merge base `6e2998c`:
> `app/Http/Middleware/SecureFileUploadMiddleware.php` **58.29 % → 58.52 %**,
> `app/Services/DataValidationService.php` **7.06 % → 7.06 %**, and
> `app/Services/EvidenceDocumentService.php` **7.74 % → 14.12 %**. All three fall
> under outcome 2: the debt predates the slice and no change lowers it. This is
> a register entry only. The floor stays at 75 %, the obligation not to lower
> these files further stands, and closing the entry requires per-file coverage
> at or above the floor.
>
> **What this record does not do.** It does not lower any threshold, does not redefine the target or floor, does not change the whole-`app/` ratchet, and does not retroactively approve the TASK-211 note in `plan-refactor-ego-browser-audit-remediation-1.0.md` that reported changed-line coverage as "complete". That note is corrected under TASK-315. §3 rule 5 remains in force.

## 2. Verification Commands

Run the focused test first, then the complete applicable quality gates (mirrors `.github/workflows/ci.yml`):

```bash
# 1. Focused test for the changed behavior
php artisan test --filter=AffectedBehaviorTest

# 2. Full quality gates
composer validate --strict --no-check-all
./vendor/bin/pint --test --no-interaction
php artisan config:clear && php artisan test --profile
composer audit --locked
npm audit --omit=dev
npm run build
```

`--profile` is part of the gate set on purpose: it prints the ten slowest tests beside the totals, so a runtime regression is visible in the same run that proves correctness (retro 2026-09-26, action A3).

**PHP binary resolution.** `php` must resolve to PHP 8.3+ before any gate above can run. Non-interactive shells (agent tooling, CI hooks) do not source `~/.zshrc`, so a working interactive shell is not proof that `php` is on `PATH` for the gate commands. Resolve it in one of three ways, in order of preference:

1. `make gates-local` (or `make test-local` / `make lint-local`) — the Makefile resolves the binary itself (`PHP ?= $(shell command -v php 2>/dev/null || echo /opt/homebrew/opt/php@8.3/bin/php)`), so it works in any shell.
2. Use the absolute path `/opt/homebrew/opt/php@8.3/bin/php` in place of `php`.
3. `export PATH="/opt/homebrew/opt/php@8.3/bin:$PATH"` in the shell that runs the gates.

`make php-version` prints the resolved binary. If `command -v php` is empty and the absolute path does not exist, the PHP gates are **unverified**, never passed (`CONSTRAINTS.md` §2 honesty rule below).

Optional coverage gate (requires a coverage driver such as Xdebug or PCOV):

```bash
php artisan test --coverage --min=75
```

For local environments without a PHP toolchain, use the Docker stack instead — the same commands run inside the app container:

```bash
make up
make test    # docker-compose exec app php artisan test
make lint    # docker-compose exec app ./vendor/bin/pint --test
```

If `vendor/` is missing, run `composer install` before claiming any PHP check passed. Do not claim a check passed unless its command completed successfully. If a gate is blocked by network, registry, or toolchain availability, report it as **unverified** rather than treating it as passed.

## 3. Floor-Guard Anti-Cheat Rules

Agents and contributors must not:

1. Add suppressions such as `@phpstan-ignore`, `@psalm-suppress`, `phpcs:ignore`, `// @noinspection`, `// @ts-ignore`, or `eslint-disable` to hide genuine errors.
2. Remove or weaken existing PHPUnit assertions to make a test pass without an approved behavior change.
3. Add skipped or bypassed tests (`markTestSkipped`, `@skip`, `$this->markTestIncomplete`, or commented-out suites) to dodge failures.
4. Write tautological tests that repeat the implementation's own calculation instead of asserting independent expected outcomes.
5. Lower these constraints, disable CI jobs, or change `phpunit.xml` / CI configuration to conceal a regression.
6. Weaken tenant isolation (removing `InstansiScope`, hardcoding `instansi_id`, or broadening a query scope) to make a test pass.
7. Disable, silence, or bypass `AuditLog` writes to simplify a test or a workflow.
8. Introduce destructive database changes without explicit approval and a verified recovery plan.

Violations of these rules block completion until corrected.
