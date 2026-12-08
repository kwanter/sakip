---
goal: Deliver the Evidence Integrity Locking v1.3 update contract
version: 1.1
date_created: 2026-12-07
status: Approved
upstream_spec: /spec/spec-evidence-integrity-locking.md
upstream_spec_version: 1.3
target_executor: /tdd-write-code
tags: [feature, tdd, vertical-slice]
---

# Implementation Plan: Evidence Integrity Locking (Bukti Terkunci)

## 1. Architectural Strategy and Task Graph

Start with an authorized draft save against the observed `e67e5a3` baseline.
Keep the HTTP route as the entry point and move the full update contract into
`PerformanceDataUpdateService` incrementally. Keep the authenticated actor,
parent lock, mutations, audits and cleanup tied to the owner connection.
Each ticket has a public observation. The Phase 1 release boundary is the
complete update, validation, audit and storage flow, including editable form
transport. Phase 2 adds locked read-only presentation.

The product owner approved [Spec v1.3][spec] and this plan on 2026-12-07
after the pre-execution re-audit scored 94/100. The approval starts Ticket-001
at RED. GREEN requires a separate decision after the observed failure.

Plan v1.1 applies the [pre-execution audit][audit]. Ticket-001 establishes
the level-zero harness before the service cutover. Ticket-007 verifies the
complete successful PUT response before Ticket-008 consumes it.

```mermaid
graph TD
    T1[001 Draft save] --> T2[002 PUT authority]
    T2 --> T3[003 Private upload]
    T3 --> T4[004 Transactional removal]
    T4 --> T5[005 Controlled cleanup retry]
    T5 --> T6[006 Unknown commit outcome]
    T6 --> T7[007 Submit intent]
    T7 --> T8[008 Editable form transport]
    T8 --> T9[009 Concurrent PUT qualification]
    T9 --> T10[010 Locked read-only detail]
```

### Execution checkpoints

- Establish today's baseline before Ticket-001. Preserve unrelated changes
  and up-to-date checks on the actual execution checkout. Use `e67e5a3` as
  source evidence for the intended first RED, and check for intervening fixes.
- Before a production edit in each ticket, run the focused regression, show
  the observed failure at the agreed seam and pause for GREEN approval.
  An already-green baseline remains a regression control. Do not weaken it
  or manufacture a failure. If a ticket is already satisfied, document the
  evidence and any remaining change before claiming completion.
- VERIFY means run the named case and all previously affected suites. Each
  phase ends with the full suite and applicable quality gates before the
  owner approves the next phase. Scope each local commit to the approved
  ticket. Publish or deploy only with separate direction.

## 2. Requirements and Constraints

| PRD trace | Spec trace | Tickets |
| --- | --- | --- |
| FEAT-001 / US-001 | REQ-E01, AC-E01/02/15/16 | 001, 002, 008, 010 |
| FEAT-002 / US-002 | REQ-E02, AC-E03..07 | 002, 003, 004, 008 |
| FEAT-003 / US-003 | REQ-E03, AC-E08..11/18/22 | 003–006 |
| FEAT-004 / US-004 | REQ-E04, AC-E12..14/19..21 | 001, 007, 008 |
| FEAT-005 / US-001..004 | REQ-E05, audit and denial contracts | 001–007, 010 |
| SPEC-004 / US-001 | AC-E17, S7 | 009 |
| RISK-001 owner withdrawal | Spec §4.8, existing route | 009, 010 controls |

- Preserve session, scoped binding, CSRF, throttling and request admission.
  The scoped parent controls PUT. Standalone evidence DELETE, other routes'
  upload checks, download rights, create/import and reviewer actions retain
  their existing contracts. Use [the product glossary][context].
- PUT uses existing columns, status values, permissions and route names.
  Keep `data.id`, `data.redirect` and `validation_errors`, add nullable
  `performance_percentage` and the specified success headers. Evidence
  storage stays private. Use the official annual Target on save and GET.
- Keep request limits at ten files and 10,240 KB per file, with the current
  approved allowlist. Keep collector-facing copy in Indonesian. Follow
  [CONSTRAINTS.md][constraints] for performance, coverage and Floor-Guard.

## 3. Risks and Assumptions

- **High — scope of authority (002–004).** Evidence fields exist but PUT
  uses the parent. Shared DELETE behavior and tenant isolation need explicit
  regression controls. A Gate bypass must not defeat the status invariant.
- **High — actual commit semantics (001–007).** The ordinary test base wraps
  transactions. Establish the spec's level-zero harness in 001. Reuse it for
  service-backed PUT and the commit, rollback and lost-confirmation cases.
  Reuse the same connection and runtime manager for the second AC-E22 commit.
- **High — engine evidence (009).** Test PUT with the qualifying test writer
  under §6.5. Confirm which deployment engines need qualification. Missing
  evidence keeps that gate open and supplies no production assurance.
- **OPS-001 — rollout.** Deployed collector inventory and rollout ownership
  require separate evidence. No inventory or deployment is part of this plan.
- No unresolved `[ASSUMPTION]` tags were found. A-001 through A-003 are
  confirmed. `collected_at` remains optional, with non-persisted validator
  fallback. Keep skipped phases, unrelated refactors and new infrastructure
  outside the ticket scope. The design does not require a new ADR.

## 4. Tracer-Bullet Implementation Slices

### Phase 1: Complete editable update flow

#### Ticket-001: Preserve draft notes

- **Target seam:** S1, authorized draft `PUT` followed by a fresh record load.
- **Upstream:** §4.1/4.3/6.3, AC-E01/14. Blocked by execution approval.
- **File impact (M):** `tests/Support/EvidenceIntegrityTestCase.php`,
  `app/Http/Controllers/Sakip/DataCollectionController.php`,
  `tests/Feature/ValidatedEvidenceIntegrityTest.php`.
- [x] **Setup:** Create the isolated §6.3 harness and make the new HTTP suite
  extend it. Use a dedicated file-backed SQLite connection and runtime
  transaction manager. Assert level zero on the owner connection before each
  route or direct-service call, except the explicit ambient-transaction case.
  Keep the project test base and its existing wrapping behavior intact.
- [x] **RED:** An authorized scalar save succeeds, changes the supplied value,
  preserves omitted notes and reviewer notes, retains the existing bytes, and
  logs one update. On the `e67e5a3` code baseline, the request returned 200
  and the final assertion failed because both stored notes became null
  (one test, 15 assertions). The owner approved GREEN.
- [x] **GREEN:** Make the minimal scalar-save correction in the existing route
  handler. Preserve the route and the scalar behavior when the service takes
  ownership in Ticket-002.
- [x] **VERIFY:** `php artisan test --filter=ValidatedEvidenceIntegrityTest`;
  run `PerformanceDataLockTest` and `DataCollectionWebFlowTest` for regression.
  Run the new suite alongside existing suites to check connection isolation.
  Full coverage run passed 621 tests and 3,898 assertions. Controller line
  coverage is 830/1,019 (81.45%), matching the prior recorded baseline.
- [x] **COMMIT:** `fix(data-collection): preserve draft notes on update`.
  Landed as `22e3876` together with Ticket-002: both tickets' edits were
  intertwined in the same files and no verified intermediate tree existed
  to split. The PR-Agent gate timed out (fail-open); the commit is unreviewed.

#### Ticket-002: Enforce scoped PUT authority

- **Target seam:** S1/S2, update route and public `update()` service.
- **Upstream:** §4.1–4.2/6.3, AC-E02/03/05/06/15/18. Blocked by 001.
  High risk.
- **File impact (M):** `app/Services/PerformanceDataUpdateService.php`,
  `app/Policies/PerformanceDataPolicy.php`,
  `app/Http/Controllers/Sakip/DataCollectionController.php`,
  `tests/Feature/ValidatedEvidenceIntegrityTest.php`.
- [x] **RED:** Cover the remaining PUT authority gaps with status, tenant,
  ownership and actor cases. Assert unauthorized edits change no scalars,
  rows, bytes or success audits. Keep the already-green locked PUT cases.
  Use the level-zero harness from 001. Separately, intentionally open a
  transaction on that owner connection, call the public service and assert
  rejection before effects. Roll back only the transaction opened by the
  test. A missing service method is setup failure, not a valid RED.
  **Observed HTTP RED:** a collector's draft PUT with `existing_files=[]`
  returned 200, changed the scalar and notes, removed the evidence row and
  bytes, and wrote an UPDATE audit. The expected outcome is atomic 403.
  Existing locked-state and authorized-save controls passed. Direct-service
  cases were verified once the public service seam was introduced.
- [x] **GREEN:** Bind the actor to the authenticated principal, lock and
  re-read the scoped parent within the update service, and check status and
  both required authorities before mutation. Normalize retained IDs on the
  pre-upload snapshot. The new service cannot use pre-commit deletion helpers.
  Connect physical removal through Ticket-004 before the Phase 1 sign-off.
  Preserve the existing success response keys through the service cutover.
  Authorized removal requests return 422 until Ticket-004 connects cleanup.
- [x] **VERIFY:** Contrast the level-zero authorized PUT with the explicit
  ambient-transaction rejection. Run `ValidatedEvidenceIntegrityTest`,
  `PerformanceDataLockTest` and `DataCollectionImportAndValidationTest`;
  retain standalone DELETE cases.
  Full suite and Clover passed 625 tests with 4,025 assertions. Controller
  line coverage reached 82.21% and the new service reached 91.89%.
- [x] **DEVIATION (recorded at commit):** File impact grew beyond the four
  listed files. `RefreshDatabase` wraps every test in a transaction, so the
  three existing suites that call the PUT route (`DataCollectionWebFlowTest`,
  `PerformanceDataLockTest`, `PerformanceDataWritePathTest`) migrated to the
  level-zero harness, and `storePerformanceUploads()` moved unchanged into
  `EvidenceDocumentService` (line coverage 7.74% to 12.87%, moved method
  19/19 covered). `Tests\TestCase` itself is unchanged. Tickets 003 to 010
  must extend the harness for any PUT test.
- [x] **COMMIT:** `fix(data-collection): enforce scoped update authority`.
  Landed as `22e3876` (see Ticket-001). Unreviewed by the PR-Agent gate.

#### Ticket-003: Attach private evidence to an editable record

- **Target seam:** S1, the actual multipart PUT route with middleware enabled.
- **Upstream:** §4.1, §4.5, AC-E02/06/07/18. Blocked by 002.
- **File impact (M):** `routes/web_sakip.php`,
  `app/Http/Middleware/SecureFileUploadMiddleware.php`,
  `app/Services/PerformanceDataUpdateService.php`,
  `tests/Feature/ValidatedEvidenceIntegrityTest.php`.
- [x] **RED:** An admitted locked PUT with an upload gets localized 403;
  an authorized editable PUT with invalid input gets field-keyed 422. A valid
  multipart attach writes private bytes and preserves old evidence.
  Recorded 2026-12-07 against `22e3876`: collector, authorized administrator
  and Super Admin each sent `_method=PUT` multipart with
  `actual_value=not-a-number` and `payload.php` to a `validated` record and
  received `Expected response status code [403] but received 422` because the
  route-level `secure.file.upload` rejected the file first. The same payload on
  an own draft returned 422 but failed `assertInvalid`: `Response does not
  have JSON validation errors` (flat `message`, no `errors` keys). The valid
  multipart attach control (marker, retained UUID, `new-evidence.pdf`) already
  passed and stays as a regression control.
  **Finding for the owner (out of scope):** `config/filesystems.php` sets
  `local` `'serve' => true`, so `GET /storage/{path}` serves evidence bytes
  without authentication; only the UUID name is unguessable. "Private" in
  this ticket means the non-public disk plus a server-generated name. The
  `SECURITY` comment in `EvidenceDocumentService::storePerformanceUploads()`
  overstates the guarantee. Decide separately: flip `serve`, or document the
  exposure in an ADR.
- [x] **GREEN:** Reuse existing upload checks after the scoped PUT authority
  decision. Retain other routes' middleware and the upload limits. Track new
  paths for compensation only after confirmed rollback.
  Landed locally 2026-12-07: `secure.file.upload` left the PUT route (kept on
  the import and other upload routes). `SecureFileUploadMiddleware::validateUploadedFiles()`
  is the reusable seam; `PerformanceDataUpdateService` runs it after the
  authority decision, merges the first upload failure under `evidence_files`
  with the field validator's errors, and throws one field-keyed
  `ValidationException`. No compensation work (Ticket-004 owns it).
- [x] **VERIFY:** Run `ValidatedEvidenceIntegrityTest`,
  `SecureFileUploadMiddlewareTest` and `EvidenceDownloadLocalOnlyTest`.
  Focused suites: 27 tests, 129 assertions. Full suite with Clover: 630 tests,
  4,071 assertions; Pint clean; Floor-Guard clean.
  `PerformanceDataUpdateService` line coverage 91.89% to 94.38% (15 new
  statements, all covered). `SecureFileUploadMiddleware` 58.29% to 58.52%
  (below the 75% floor at merge base, not lowered; **not yet registered in
  CON-002-DEBT**, same as `EvidenceDocumentService` 12.87%).
  **Migration:** `HeavyRouteGuardTest::performance_data_update_rejects_an_executable_disguised_as_pdf`
  ran on `Tests\TestCase` and received 500 from the ambient-transaction
  refusal once the checks moved behind authority. It moved verbatim into
  `ValidatedEvidenceIntegrityTest` (422, zero `EvidenceDocument`, zero bytes,
  plus `assertInvalid('evidence_files')`). Its fixture now pins `status =>
  draft`: the factory picks status at random, which never mattered while the
  middleware preceded authority.
  **Open wording point:** upload rejection text is the middleware's existing
  English string; field errors are localized by the lang files. Translating it
  would change the other upload routes' messages, so it is left for an owner
  decision.
- [x] **COMMIT:** `fix(data-collection): validate PUT uploads after authority`.
  Committed as `f857e4f`.

#### Ticket-004: Remove authorized evidence after a real commit

- **Target seam:** S1/S2/S4, authorized remove through PUT and real commits.
- **Upstream:** §4.2/4.4/4.5/6.3, AC-E04/08/09/18. Blocked by 003. High risk.
- **File impact (S):** `app/Services/PerformanceDataUpdateService.php`,
  `tests/Feature/EvidenceIntegrityTransactionsTest.php`.
- [x] **RED:** Reuse the isolated level-zero harness from 001. Observe
  original bytes before real commit, verify soft deletion and audit on
  commit, then separately prove rollback preserves rows and old bytes and
  compensates only the attempt's new uploads. Use the approved pre-commit
  audit-failure boundary and assert the removal-path diagnostic. Include
  a candidate whose document status differs from its locked parent.
  **Observed 2026-12-08:** the authorized real-commit HTTP case returned
  422 with the temporary `existing_files` removal-unavailable response,
  instead of the required 200. The `committing` observer and byte/audit
  assertions were subsequently verified. The rollback test observes a
  registered callback before injecting audit failure, and a separate persisted
  document status differs from its draft parent.
- [x] **GREEN:** Register authorized cleanup on the owner connection and
  keep the audit with the logical removal. Verify committed-removal proof,
  the safe recorded path and active references before deleting bytes.
- [x] **VERIFY:** `php artisan test --filter=EvidenceIntegrityTransactionsTest`;
  run `ValidatedEvidenceIntegrityTest` for both deny and allow controls.
  Focused tests also cover unsafe paths, shared references, partial uploads,
  and an unavailable logger. Full suite with PCOV: 641 tests and 4,153
  assertions passed; total line coverage was 40.14%. The update service
  reached 94.56%, and the evidence service reached 14.12% (previously
  recorded at 94.38% and 12.87%, respectively).
- [x] **COMMIT:** `fix(evidence): defer authorized removal until commit`
  (`aee56aa`).

#### Ticket-005: Retry an authorized pending cleanup

- **Target seam:** S3/S4 plus PUT `X-Evidence-Cleanup`.
- **Upstream:** §4.4–4.5, AC-E10/11. Blocked by 004.
- **File impact (M):** `app/Services/PerformanceDataUpdateService.php`,
  `app/Http/Controllers/Sakip/DataCollectionController.php`,
  `tests/Feature/EvidenceIntegrityTransactionsTest.php`.
- [x] **RED:** A false return and an exception each leave the edit committed
  and response pending. Cover independent cleanup of other files, retry proof,
  sharing an active path, unsafe paths, absent bytes, and pending precedence
  for a remaining legacy copy. Assert no changes for unauthorized retries.
  **Observed 2026-12-08:** the false-return and exception cases preserved
  the committed edit and cleaned the independent file, but the pending header
  was absent. The authorized retry case reached the committed soft-deleted row
  and failed because `retryEvidenceCleanup` did not yet exist. Retry
  authorization, proof, alias and legacy-copy cases were subsequently added.
- [x] **GREEN:** Expose controlled retry at the existing service boundary only.
  Use the committed audit and soft-deleted metadata on the recorded disk,
  enforce tenant/authority and level-zero checks, and emit diagnostics. Map
  the cleanup state to `X-Evidence-Cleanup` on successful PUT responses.
- [x] **VERIFY:** `php artisan test --filter=EvidenceIntegrityTransactionsTest`;
  assert database, byte, diagnostic and response outcomes together.
  Full suite with PCOV: 646 tests and 4,235 assertions passed; total line
  coverage was 40.27%, the update service reached 96.22%, and the controller
  reached 83.19%. The uninstrumented suite before the last test-only
  additions passed in 29.19 seconds, above the 25-second target and below
  the 30-second hard floor.
- [x] **COMMIT:** `feat(evidence): report pending cleanup for controlled retry`
  (`7ea5053`).

#### Ticket-006: Preserve evidence when commit confirmation is lost

- **Target seam:** S1/S4, update HTTP response and real commit boundary.
- **Upstream:** §4.4/4.5/6.3, AC-E22. Blocked by 005. High risk.
- **File impact (M):** `app/Services/PerformanceDataUpdateService.php`,
  `app/Http/Controllers/Sakip/DataCollectionController.php`,
  `tests/Support/EvidenceIntegrityTestCase.php`,
  `tests/Feature/EvidenceIntegrityTransactionsTest.php`.
  Implementation also adds `app/Exceptions/UnknownCommitOutcomeException.php`
  and updates `docs/ARCHITECTURE.md` for that new exception directory and seam.
- [x] **RED:** Use the approved one-shot lost-confirmation test boundary
  after a real commit. Verify the independent observer sees rows and audits,
  HTTP returns the dedicated 500, files stay byte-identical, and the same
  owner connection and manager can commit an unrelated transaction with its
  callback while the first attempt performs no cleanup, compensation or replay.
  **Observed 2026-12-08:** the SQLite PDO fault commits before throwing; the
  separate observer sees the committed edit, rows and audits. Original and
  new bytes survive, no deletion occurs, and an unrelated transaction on the
  same owner connection runs its callback. The response still reports the
  generic 500 message instead of the required unknown-outcome message.
- [x] **GREEN:** Invalidate that attempt's cleanup guard before returning
  the unknown-outcome response. Retain diagnostics and the existing explicit
  controlled-retry authority.
- [x] **VERIFY:** Run `EvidenceIntegrityTransactionsTest` with successful
  real cleanup (AC-E08) and confirmed rollback (AC-E09) alongside AC-E22.
  Full SQLite suite with PCOV: 647 tests and 4,265 assertions passed; total
  line coverage was 40.34%, update service 97.38%, controller 83.50%.
  The uninstrumented suite passed in 29.19 seconds, above the 25-second
  target and below the 30-second hard floor.
  The lost-confirmation simulation uses a real SQLite commit and does not
  qualify a production database engine.
- [x] **COMMIT:** `fix(evidence): preserve bytes after an ambiguous commit`
  (`77f1018`).

#### Ticket-007: Submit only when validation qualifies

- **Target seam:** S1/S2/S4, save/submit, HTTP reply and persisted validation.
- **Upstream:** §4.1/4.3/4.4, AC-E12..14/19..21. Blocked by 006.
- **File impact (M):** `app/Services/PerformanceDataUpdateService.php`,
  `app/Services/DataValidationService.php`,
  `app/Http/Controllers/Sakip/DataCollectionController.php`,
  `tests/Feature/EvidenceIntegrityTransactionsTest.php`.
  The implementation also updates `docs/ARCHITECTURE.md`, the existing web
  flow test fixture, and the isolated test database reset in
  `tests/Support/EvidenceIntegrityTestCase.php`.
- [x] **RED:** Cover explicit valid submit, omitted intent with and without
  legacy status, invalid intent and both false validity and nonempty errors.
  Assert warnings can accompany a valid submission. With `collected_at=null`
  and a valid `created_at`, assert submission and a still-null persisted
  date. Assert HTTP 200 retains `data.id`, `data.redirect` and
  `data.validation_errors` with the server-owned errors. Assert the official
  annual Target supplies the percentage and that a missing or zero Target
  returns JSON null. Assert `X-Performance-Data-Status` distinguishes draft
  from submitted and `X-Evidence-Cleanup` reflects the service outcome.
  Exercise malformed validator fields at the allowed boundary and assert
  HTTP 500, original rows and bytes intact, and no success audit.
  **Observed 2026-12-08:** 16 RED cases fail with the current implementation:
  explicit submit remains draft, status headers are absent, legacy pending is
  rejected, invalid intent is accepted, and malformed results return HTTP 200.
  The new tests include real-validator, annual-target, controlled-result and
  malformed-result scenarios. Assertions following the first failure in each
  case remain to be verified during GREEN.
- [x] **GREEN:** Forward the PUT-specific period rule to the real validator,
  retain the date fallback without persisting it, preserve reviewer notes,
  and store typed server-owned errors under `metadata.data_collection`.
  Enforce the two-part predicate and the existing draft behavior. Calculate
  the save result from the official annual Target using a projection that
  GET can reuse in Ticket-008. Map the service result to the complete §4.4
  success contract in the PUT controller and keep the 500 contracts intact.
- [x] **VERIFY:** Run `ValidatedEvidenceIntegrityTest`,
  `EvidenceIntegrityTransactionsTest` and `DataCollectionWebFlowTest`.
  Require the full HTTP contract, both headers and persisted readback to
  pass before Ticket-008. Include the real-validator and rollback cases.
  Functional checks pass: 672 tests and 4,478 assertions, including the real
  validator and rollback cases. PCOV reports 40.54% overall, 97.94% for the
  update service, 83.32% for the controller and 7.06% for the validation
  service (unchanged from its 7.06% baseline). A transaction around isolated
  fixture reset improved one uninstrumented run to 29.80 seconds, but the two
  final runs took 32.39 and 32.32 seconds, exceeding the 30-second hard floor.
  The runtime gate remained open at that point; no threshold was changed.
  **Runtime gate closed 2026-12-07.** Three test-only changes, none touching
  an assertion: `RateLimitingTest` sets `auth.timebox_duration` to 0 for its
  HTTP throttle requests (application auth config untouched);
  `Tests\TestCase` collects garbage every tenth test instead of every test;
  `EvidenceIntegrityTestCase` sets SQLite `synchronous=OFF` on its throwaway
  file (harness-only time 6.00 s to 5.22 s; commits stay visible to the
  observer connection). Measured with `php artisan test --profile`, three
  consecutive runs: **27.38 s, 27.41 s, 27.96 s** (672 tests, 4,478
  assertions). The 30-second hard floor is met with at least 2.0 s of
  margin; the 25-second target is **not** met (2.4 s to 3.0 s over).
  JUnit aggregation puts 27.9 s of the 28.1 s inside test bodies at about
  39 ms per feature test, so the remaining cost is per-test application boot
  and the suites' own fixtures, not one hotspot. Reaching 25 s would need
  process parallelism (new dev dependency plus `Storage::fake` tokenization)
  or restructuring the heaviest suites; both are an owner decision. No
  threshold was changed.
- [x] **COMMIT:** `fix(data-collection): gate explicit submit on validation`.
  Landed as `0d3bf37`, combined with the runtime-gate test changes (owner's
  choice). The PR-Agent gate first blocked on "stale submission": a returned
  record saved as a draft keeps `submitted_at`/`submitted_by`. That is the
  contract (spec 4.6, `PerformanceData::withdraw()` docblock, and
  `PerformanceDataPolicy` ownership on `submitted_by`), so it was answered
  with a control test that pins the retention and the overwrite on the next
  submit plus a one-line comment in the service. The re-review passed clean.

#### Ticket-008: Submit edits from the existing form

- **Target seam:** S1/S5/S6, editable GET, save result and browser transport.
- **Upstream:** §4.1/4.4/4.6, AC-E01/06/07/12..14/19/20. Blocked by the
  verified HTTP response from 007.
- **File impact (M):** `resources/views/sakip/data-collection/edit.blade.php`,
  `resources/views/sakip/data-collection/show.blade.php`,
  `app/Http/Controllers/Sakip/DataCollectionController.php`,
  `tests/Feature/EvidenceIntegrityPresentationTest.php`.
- [x] **RED:** Pin form bindings, explicit submitter intent, Enter-key draft,
  omission versus empty retained list, and save-result/GET parity with the
  official Target. For absent and zero Target, assert null and a dash. Use
  a reproducible browser case for FormData and the rendered response states.
  Recorded 2026-12-07 against `81617b6`. `EvidenceIntegrityPresentationTest`
  (level-zero harness, DOM reads of the rendered HTML): 7 cases fail at the
  contract, 51 assertions. The marker `existing_files_present` is absent
  (L46); the first submit button is `status`, not `intent` (L91); a Super
  Admin gets no `existing_files[]` checkboxes (L120); the edit page renders
  no achievement while the show page already agrees with the saved result
  (L164, three target variants); saved server errors are not rendered on the
  next edit (L179). Assertions after each first failure still await GREEN.
  **Browser case** `tests/Browser/evidence-integrity-edit-form.js` (new
  directory; map it in `docs/ARCHITECTURE.md` at GREEN), run on an isolated
  SQLite file and `artisan serve` on port 8199, report in
  `/tmp/sakip-008-browser.json`: buttons are `status=draft` / `status=submitted`,
  no marker or retained-list controls, hidden `indicator_id`/`instansi_id`/
  `period` still sent, no achievement on edit, Enter sends `status=draft`.
  Pressing **Kirim Validasi** answered `X-Performance-Data-Status: draft`, showed
  "Data kinerja berhasil diperbarui." and landed on the detail page with
  **Status Validasi: Draft**: the submit intent never reaches the service.
  RED checkpoint reached; production edits await the GREEN approval.
- [x] **GREEN:** Consume the verified PUT response in the existing form,
  render the shared achievement result and saved
  errors, and show the cleanup warning and submission state. Use the existing
  CSP nonce and render localized errors safely.
  GREEN done. `edit.blade.php` sends `intent` (`save_draft` first, so Enter
  saves a draft), the `existing_files_present` marker, the retained UUIDs
  (hidden for collectors, untickable checkboxes only for deletion authority
  on a draft parent) and `collected_at`; `status`, `delete_evidence[]`,
  `indicator_id`, `instansi_id` and `period` are gone. The handler reads the
  status and cleanup headers, disables both buttons while pending, navigates
  only on `submitted`, and shows the saved errors, the cleanup warning, a 403
  link to the read-only detail and the 500 message without a replay; a
  non-JSON answer (419, 413) shows the generic update error instead of a
  network error. `show`
  and `edit` take the achievement from
  `PerformanceDataUpdateService::performancePercentage()`. Two RED
  corrections: the marker XPath lacked `@`, and the fixture indicator needs
  `measurement_type = percentage` for the real validator to cap at 100.
- [x] **VERIFY:** `php artisan test --filter=EvidenceIntegrityPresentationTest`;
  run `DataCollectionWebFlowTest`, build assets and save editable-form
  browser evidence on isolated data. Include uploads, both buttons, Enter,
  the empty marker and the pending-cleanup warning.
  Verified: presentation suite 7 passed (83 assertions), the eight affected
  Feature files 82 passed (494), full suite 680 passed (4576) in 26.57 s,
  Pint clean, `vite build` clean. Browser case on the isolated server: both
  intent buttons, Enter sends `save_draft`, marker present, two retained
  UUIDs, no obsolete controls, achievement `150.0%` equals the save result,
  an upload travels as `evidence_files[]`, and the pending-cleanup, 422,
  403, 500, 419 and submitted states render as specified (`/tmp/sakip-008-browser.json`).
- [x] **COMMIT:** `fix(data-collection): align edit form with update contract`.
  Committed as `21272cc`, pushed.

#### Ticket-009: Verify concurrent updates on a real engine

- **Target seam:** S7, real PUT and a qualifying test writer on two independent
  connections or processes in a disposable database.
- **Upstream:** §4.7/6.5, AC-E17. Blocked by 008. High risk.
- **File impact (S):** `tests/Concurrency/EvidenceIntegrityOrderingTest.php`,
  `app/Services/PerformanceDataUpdateService.php` if a defect is proven.
- [x] **RED:** Add the public PUT ordering cases using explicit barriers and
  a qualifying test writer. Assert both lock orderings and stale-state
  refusal, persisted state, audit and retained bytes. Record the result on
  each target engine. A passing baseline is qualifying evidence, not RED.
  RED done. `tests/Concurrency/EvidenceIntegrityOrderingTest.php` (outside
  the default suites) runs four cases on a disposable MySQL 8.0 database
  with barriers read from `performance_schema.data_lock_waits` and
  `data_locks`: writer-first (the PUT waits, answers 403, writes nothing),
  PUT-first (the PUT commits completely, the later writer re-reads its
  state), PUT against PUT (serialized), and a stale instance (refused).
  The baseline passed on its first complete run, so it is qualifying
  evidence and no ordering defect was found. Two fixture factories were
  aligned with their column enums (`PerformanceIndicatorFactory::category`,
  `TargetFactory::status`), which SQLite never enforced and MySQL strict
  mode rejects.
- [x] **GREEN:** If the test finds an ordering defect, correct only the
  owner-connection lock and re-read boundary. Keep any already-passing
  case as a regression. Preserve existing withdrawal and review behavior.
  Not required: no defect was found, so no production code changed. The
  passing cases stay as the regression.
- [x] **VERIFY:** Run `php artisan test tests/Concurrency/EvidenceIntegrityOrderingTest.php`
  for each engine claimed for deployment, and run
  `PerformanceDataWithdrawTest`. Capture engine/version and observed results.
  The evidence qualifies PUT against the fixture protocol.
  Verified on MySQL 8.0.46 (Kiri container `sakip-ordering-mysql`, database
  `sakip_ordering_mysql`) with PHP 8.3.37: 4 passed, 94 assertions, on two
  consecutive runs (14.77 s and 13.95 s). Without the engine the four cases
  fail with the unverified-evidence error, never a skip.
  `PerformanceDataWithdrawTest`: 15 passed. Full suite: 680 passed in
  25.99 s. Evidence with barrier timings, lock modes and the writer
  snapshot: `/tmp/sakip-009-ordering-evidence.json`. The review endpoints
  stay unqualified (spec 4.7).
- [x] **COMMIT:** `test(evidence): qualify PUT ordering on a real engine`.
  Committed as `bae54a9`, pushed; the PR-Agent gate could not run (timeout) at
  commit and at push, so this commit is unreviewed.

- [x] **VERIFY PHASE 1:** Run the full quality gates in Section 6, including
  real-commit, editable browser and real-engine evidence. Handoff the complete
  PUT flow, its audit records and the covered failure outcomes.
  Verified 2026-12-08 at `bae54a9`: Unit 90 passed (1.97 s), full suite 680
  passed (27.28 s), Pint, `composer validate`, `npm audit`, `vite build` clean,
  five pre-existing `composer audit` advisories (lock unchanged), coverage
  ratchet 39.63 % to 40.58 % with no per-file A-102 lowering, zero new
  suppressions. Record: `docs/evidence-integrity-phase1-verification.md`; handoff:
  `docs/handoff-evidence-integrity-put-flow.md`; artifacts under
  `docs/evidence/evidence-integrity-phase1/`.
- [x] **APPROVAL PHASE 1:** Owner approved Phase 1 on 2026-12-08 before Phase 2.

### Phase 2: Locked read-only experience

#### Ticket-010: Open locked evidence in read-only detail

- **Target seam:** S5/S6, authorized GET edit redirect and show rendering.
- **Upstream:** §4.6/4.8/6.5, AC-E16. Blocked by Phase 1 approval.
- **File impact (M):** `app/Http/Controllers/Sakip/DataCollectionController.php`,
  `resources/views/sakip/data-collection/show.blade.php`,
  `tests/Feature/EvidenceIntegrityLockedDetailTest.php`,
  `tests/Feature/PerformanceDataLockTest.php`,
  `tests/Browser/evidence-integrity-locked-detail.js`, `docs/ARCHITECTURE.md`,
  and `docs/evidence/evidence-integrity-phase2/locked-detail.json`.
- [x] **RED:** Compare existing locked GET behavior with the specified lock
  copy, retained evidence names/download links and absence of ordinary
  mutation controls for a collector and Super Admin. Keep the authorized
  withdrawal exception on the applicable state and actor. Record any gap.
  The new presentation suite records six lock-copy failures and one
  Super-Admin `submitted` control failure (`validate` and `reject` remain
  visible). Evidence-name/download cases pass for both readers; the existing
  withdrawal suite passes 15 tests and 51 assertions.
- [x] **GREEN:** Apply only the missing read-only behavior in the existing
  detail flow. Preserve authorization and download policy. Document new
  public seams and test boundaries in `docs/ARCHITECTURE.md`.
- [x] **VERIFY:** Run `EvidenceIntegrityLockedDetailTest`,
  `EvidenceIntegrityPresentationTest`, `PerformanceDataLockTest`,
  `EvidenceDownloadLocalOnlyTest` and `PerformanceDataWithdrawTest`. Capture
  the isolated browser lock cases.
  The suites passed with 78 tests and 388 assertions; Pint passed. The
  isolated browser run passed all seven Ticket-010 acceptance cases across
  collector and Super Admin locked states. Evidence is recorded at
  `docs/evidence/evidence-integrity-phase2/locked-detail.json`. Its separate
  390 px overflow diagnostic remains positive for the collector's submitted
  detail; mobile overflow is not an AC-E16 acceptance condition and remains
  a responsive follow-up.
- [x] **COMMIT:** `fix(data-collection): complete locked read-only detail`.

- [x] **VERIFY PHASE 2:** Record the Section 6 results and hand over the
  browser, coverage, runtime, transaction and engine evidence in the
  [Phase 2 verification record](../docs/evidence-integrity-phase2-verification.md).
- [x] **APPROVAL PHASE 2:** The owner approved QA and closed Phase 2 on
  2026-12-08.

## 5. Rollback and Recovery Plan

- **RBCK-001 — Code:** Retain the approved ticket commit IDs. For a regression
  before delivery, revert affected dependent commits in reverse order in a
  reviewed rollback. Rerun the relevant regressions. No schema rollback applies.
- **RBCK-002 — Evidence:** A code revert has no effect on committed rows or
  deleted bytes. Escalate unexpected data changes for recovery from verified
  backups. Preserve artifacts, audit/path diagnostics and candidate bytes
  on an unknown outcome. Never replay the edit as a recovery step.
- **RBCK-003 — Pending cleanup:** Use only the authorized service retry when
  the committed removal is proven. Keep any unverified cleanup pending for
  operator follow-up. Preserve failed-run evidence and unrelated work.

## 6. Final Floor-Guard Gate

- [x] Record `php artisan test --testsuite=Unit` and
  `php artisan test --profile`, with zero failed or skipped tests. Compare
  the measured full-suite time with the `< 25 s` target and `< 30 s` floor.
- [x] Run `composer validate --strict --no-check-all`,
  `./vendor/bin/pint --test --no-interaction`, `composer audit --locked`,
  `npm audit --omit=dev` and `npm run build` as specified by the upstream gate.
- [x] Run `php artisan test --coverage` with instrumentation. Compare the
  whole-application baseline and per-file A-102 requirements separately.
  Report 80% target and 75% floor for changed files where applicable under
  A-102. Capture before/after figures. Derive no branch coverage from PCOV.
- [x] Check Floor-Guard, including zero new suppressions, removed assertions
  or skipped regressions. Confirm new public seams in `docs/ARCHITECTURE.md`.
- [x] Keep reproducible browser traces, real-commit/rollback and lost-commit
  evidence, and each required engine's qualification results. Runtime and
  browser checks use disposable test data. Record OPS-001 separately.

**Handoff:** Audit PRD, Spec v1.3 and this plan together with `/tdd-analyze`
or clarify execution risks with `/tdd-clarify` before `/tdd-write-code`.

[spec]: ../spec/spec-evidence-integrity-locking.md
[audit]: ../docs/audit/consistency-audit-evidence-integrity-locking-plan-2026-12-07.md
[context]: ../CONTEXT.md
[constraints]: ../CONSTRAINTS.md
