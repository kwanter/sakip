# Evidence Integrity Locking Phase 2 Verification

Date: 2026-12-08

Verified revision: `7d7fe94` (Ticket-010). The Phase 2 comparison uses the
recorded Phase 1 measurements.

## Quality gates

| Gate | Result |
| --- | --- |
| Unit suite | 90 passed, 356 assertions, 1.61 s |
| Full suite with profiling | 694 passed, 4,635 assertions, 28.19 s |
| Runtime | Under 30 s hard limit. Above 25 s target. |
| Composer manifest and Pint | Passed |
| Composer audit | Exit 1. Same five Symfony advisories as Phase 1. |
| Production npm audit and Vite build | Zero advisories and successful build |
| Floor-Guard and diff checks | Passed |

Both dependency lockfiles are unchanged from Phase 1. The push hook reported
that Kiri was unavailable, so automated PR Agent review did not run.

## Coverage

PCOV and Clover measured 6,449 of 15,886 statements (40.60%) across
`app/`, up from 6,446 of 15,886 (40.58%). Ticket-010 changes a Blade template
and adds tests, so there is no changed `app/` file to assess under A-102.
Controller coverage increased from 783 to 785 of 938 statements. The three
files listed under `CON-003-DEBT` retained their Phase 1 counts. PCOV did not
measure branch coverage.

## QA evidence

- [Locked detail browser report](evidence/evidence-integrity-phase2/locked-detail.json)
  records seven passing acceptance cases for collector and Super Admin. The
  collector's submitted detail still has horizontal overflow at 390 px.
- [Transaction regression suite](../tests/Feature/EvidenceIntegrityTransactionsTest.php)
  ran within the full suite and covers commit, rollback, unknown commit outcome,
  and cleanup retry.
- [MySQL 8.0 ordering report](evidence/evidence-integrity-phase1/ordering-mysql-8.0.json)
  carries forward the Phase 1 qualification. Ticket-010 did not change the
  update path or ordering harness. The engine cases were not rerun.
- OPS-001 remains open for rollout ownership and the deployed collector
  inventory. See the [Phase 1 record](evidence-integrity-phase1-verification.md).

The owner approved QA and closed Phase 2 on 2026-12-08. The mobile overflow,
existing Composer advisories, and OPS-001 remain open follow-ups.
