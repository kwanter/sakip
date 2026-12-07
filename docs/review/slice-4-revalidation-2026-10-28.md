# Slice 4 Revalidation: Institution Ownership and Strategic Parents

## Current status

The resumed request was to continue Slice 4 RED from the 2026-10-11 session.
The repository has advanced to `6e88372` with a clean starting worktree.
The original vulnerability has already been remediated: v1.0 marks slices
4/5/8 as superseded by `plan/plan-bugfix-security-v2.0.md`, and the planning
write fix landed in `2370934` on the newer history.

The current source rejects the original attack inputs, so a new vulnerability
RED was not reproduced or manufactured. This execution revalidated the existing
fix and added four meaningful HTTP controls to its existing test class.
No production code, migration, permission grant, dependency or constraint changed.

## Verified current protection

- `SasaranStrategisController::store/update()` uses `TenantRule::ownInstansi()`.
  Foreign ownership supplied by an ordinary actor is rejected rather than
  silently accepted or used to relocate an existing objective.
- `ProgramFormRequest` applies the same ownership rule and constrains
  `sasaran_strategis_id` to the submitted destination institution. The parent
  constraint also applies to Super Admin.
- `SasaranStrategisPolicy::create()` requires an assigned institution for
  ordinary actors. An unassigned Executive cannot create institution-owned data.
- Legitimate Super Admin authority across institutions remains available.

These are the current v2.0 REQ-102/DEC-102 behaviors and map to v1.0
REQ-004/DEC-004 and TEST-008 through TEST-010. The v2.0 implementation addendum
explicitly accepts payload rejection through tenant validation as the ownership
binding implementation. Existing tests expect validation errors for foreign
ownership rather than the older proposed blanket 403 response.

## Tests and added controls

The existing `MasterDataInstitutionIsolationTest` initially passed all eight
cases. Those cases cover foreign objective creation, objective reassignment,
Program reassignment, foreign strategic parents, own-institution operations,
explicit Super Admin objective creation and unassigned-user read/update denial.

Four cases were added without modifying any existing assertion:

1. An Executive updates its own objective's name while ownership remains intact.
2. Super Admin moves an existing Program to another institution with a parent
   belonging to that destination. The actual persisted ownership, parent and
   name are checked, and the original `tahun` is retained.
3. Super Admin attempts the same move while retaining a parent from the old
   institution. The request returns 422 for `sasaran_strategis_id`, and the
   original ownership, parent, name and year remain unchanged.
4. An Executive without an institution attempts to create an institution-owned
   objective. The request returns 403 and no marker row is inserted.

The tests use real HTTP, policies, tenant rules and SQL persistence in disposable
SQLite `:memory:` databases. Authorization and sinks are not mocked. Existing
Program update fixtures supply valid request-year fields and retain the stored
year. The separate Program-create year mismatch was not repaired or claimed fixed.

## Verification on 2026-10-28

| Check | Result |
| --- | --- |
| Original focused tests | 8 passed; 22 assertions; 0.66 s |
| Initial full baseline | 316 passed; 2,437 assertions; 23.08 s |
| Extended focused tests | 12 passed; 41 assertions; 0.70 s |
| Final full suite | 320 passed; 2,456 assertions; 29.37 s |
| Changed-test PHP formatting | Pint PASS, exit 0 |
| Report Markdown lint | PASS |
| Diff whitespace check | PASS |
| Production source diff | Empty |

The full suite returned exit 0 without failed tests. Its 29.37-second duration
misses the current 25-second target while remaining below the 30-second hard
floor. These are the existing thresholds approved in the 2026-10-25 A-101
decision; no threshold was modified here. The earlier baseline was 23.08 s.
Displayed case timings increased across several pre-existing classes; the
focused master-data class increased from approximately 0.20 to 0.61 summed
seconds in those full runs. This is not evidence that the four new cases alone
caused the entire runtime difference. No production latency claim is made.

Commands used PHP 8.3.36 at `/opt/homebrew/opt/php@8.3/bin/php`:

```bash
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: \
  /opt/homebrew/opt/php@8.3/bin/php artisan test --filter=MasterDataInstitutionIsolationTest
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: \
  /opt/homebrew/opt/php@8.3/bin/php artisan test --profile
/opt/homebrew/opt/php@8.3/bin/php vendor/bin/pint --test --no-interaction tests/Feature/MasterDataInstitutionIsolationTest.php
git diff --check
```

Coverage, dependency audits, frontend build and live production behavior were
not revalidated in this test-only checkpoint. Historical 2026-10-11 advisory
and runtime results must not be presented as current measurements.

## Handoff

Slice 4 needs no new production GREEN patch on this checkout. The only new
worktree changes are the extended existing test class and this report. Nothing
was staged, committed, pushed or deployed, and project memory was not updated.

The current plan states that v1.0 REQ-006 (evidence edit locking) and REQ-007
(journal containment) remain outside the completed v2.0 remediation. Continuing
those items requires their current upstream artifacts and scope, rather than
resuming the superseded Slice 4 implementation sequence.
