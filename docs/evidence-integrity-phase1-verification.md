# Evidence Integrity Locking: Phase 1 Verification Record

Date: 2026-12-08

Scope: tickets 001 to 009 of `plan/plan-evidence-integrity-locking.md` v1.1,
merge base `6e2998c` to `bae54a9`. Environment: PHP 8.3.37, PCOV 1.0.12,
MySQL 8.0.46.

## Gate results

- **Unit suite** (`php artisan test --testsuite=Unit`): 90 passed, 356
  assertions, 1.97 s.
- **Full suite** (`php artisan test --profile`): 680 passed, 4575 assertions,
  27.28 s, zero failed, zero skipped.
- **Runtime SLA** (`CONSTRAINTS.md`): floor `< 30.0 s` met; target `< 25.0 s`
  not met, owner decision pending.
- **Composer manifest** (`composer validate --strict --no-check-all`): valid.
- **Code style** (`./vendor/bin/pint --test --no-interaction`): passed.
- **Dependency advisories** (`composer audit --locked`): five advisories, all
  reported 2026-11-25: `symfony/http-kernel` (CVE-2026-133743), `symfony/mailer`
  (CVE-2026-133751, CVE-2026-133755), `symfony/routing` (CVE-2026-133746,
  CVE-2026-133754). `composer.lock` is unchanged since the merge base, so none
  is a Phase 1 regression; the upgrade is an owner decision.
- **Frontend advisories** (`npm audit --omit=dev`): 0 vulnerabilities.
- **Assets** (`npm run build`): 61 modules transformed, build clean.

## Coverage (PCOV, line metrics only)

Whole `app/` ratchet: 6221/15699 (39.63 %) at the merge base, 6446/15886
(40.58 %) after Phase 1. The ratchet holds.

Per-file A-102 comparison for every `app/` file Phase 1 touches:

- `DataCollectionController.php`: 825/1019 (80.96 %) to 783/938 (83.48 %),
  raised, bar met.
- `PerformanceDataPolicy.php`: 26/33 (78.79 %) to 28/33 (84.85 %), raised, bar
  met.
- `SecureFileUploadMiddleware.php`: 102/175 (58.29 %) to 103/176 (58.52 %),
  pre-existing debt, not lowered.
- `DataValidationService.php`: 6/85 (7.06 %) to 6/85 (7.06 %), pre-existing
  debt, not lowered.
- `EvidenceDocumentService.php`: 25/323 (7.74 %) to 49/347 (14.12 %),
  pre-existing debt, not lowered.
- `PerformanceDataUpdateService.php`: absent to 238/243 (97.94 %), new file,
  target met.
- `UnknownCommitOutcomeException.php`: absent to 0/0, new file, no statements.

The three debt files are recorded as `CON-003-DEBT` in `CONSTRAINTS.md` on the
owner decision of 2026-12-08: register entry only, floor unchanged at 75 %, and
the obligation not to lower these files further stands. No branch coverage is
derived: PCOV reports
line metrics only. The coverage runs need `php -d memory_limit=1G` because PCOV
pushes the export tests past the 128M CLI limit; this changes no project
configuration.

To reproduce the figures, run
`php -d memory_limit=1G vendor/bin/phpunit --coverage-clover <file>` on `HEAD`
and on a worktree of the merge base with a copied `vendor` directory. A
symlinked `vendor` loads `App\` from the main tree and silently measures the
wrong code.

## Floor-Guard

- No new suppression token (`@phpstan-ignore`, `eslint-disable`, `# noqa`,
  `->skip()`, `markTestSkipped`, `withoutExceptionHandling`) in `app/`,
  `tests/`, `resources/`, `routes/`, `database/` or `config/` since the merge
  base.
- Four assertion lines were replaced, not removed: `DataCollectionWebFlowTest`
  now asserts the retained evidence row and its bytes instead of the legacy
  soft delete (ticket 002 contract), and the `HeavyRouteGuardTest` polyglot pin
  moved verbatim to `ValidatedEvidenceIntegrityTest`.
- New public seams are mapped in `docs/ARCHITECTURE.md`: `tests/Browser/`,
  `tests/Concurrency/` and `tests/Support/`.

## Evidence

- **Editable form in a real browser:**
  `evidence/evidence-integrity-phase1/browser-edit-form.json`. Regenerate with
  `tests/Browser/evidence-integrity-edit-form.js` against an isolated
  `artisan serve`.
- **Real-engine ordering:**
  `evidence/evidence-integrity-phase1/ordering-mysql-8.0.json`. Regenerate with
  `php artisan test tests/Concurrency/EvidenceIntegrityOrderingTest.php` and
  `ORDERING_DB_*` pointing at a disposable MySQL 8.0 database.
- **Real commit, rollback, lost commit, cleanup retry:**
  `tests/Feature/EvidenceIntegrityTransactionsTest.php`, part of the full
  suite on the level-zero harness.

## OPS-001 (open)

Rollout ownership and the deployed collector inventory remain unanswered; no
inventory or deployment is part of the plan. `retryEvidenceCleanup()` is an
operator/service seam by design (spec section 4.5): no route, queue or schedule
invokes it, so who triggers a pending cleanup in production is an operational
decision.
