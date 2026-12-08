# Product Requirements Document: Evidence Integrity Locking (Bukti Terkunci)

**Status:** Clarified - ready for Specification; operational follow-up open
**Version:** 1.1
**Date:** 2026-10-25
**Last Clarified:** 2026-10-28
**Review Iteration:** 1
**Readiness Score:** 90/100 (see Section 11)
**Author:** TDD Product Manager
**Target Technical Spec:** `/spec/spec-evidence-integrity-locking.md`
**Target Quality Gate:** `/tdd-clarify`

---

## 1. Product Overview

### 1.1 Summary

SAKIP's audit guarantee is broken on one path today: a data collector can
silently destroy **all** evidence attached to a submitted or validated
performance record by submitting an edit with an empty evidence list — the
files' bytes are physically deleted immediately, inside the database
transaction, with no status precondition and without consulting the
admin-only evidence-deletion policy. This feature makes evidence on
`submitted`/`validated` records **locked (Bukti Terkunci)**: ordinary edits
are refused while a record is locked, evidence removal is authorized per
document, and physical file cleanup happens only after the owning database
transaction commits. It also repairs the validation-result contract on the
same path so a *failed* validation never again writes `status='submitted'`.

### 1.2 Strategic Goals

- **Business Goals:**
  - Preserve the audit integrity of the SAKIP pipeline: no evidence byte may
    disappear through the collector edit path on a submitted/validated record
    (address audit-cycle v1.0 `REQ-006`; `REQ-007` is a separate open item).
  - Keep the evidence trail consistent with the `AuditLog` — denials leave no
    successful-mutation audit row; authorized removals do.
- **User Goals:**
  - As a Data Collector, I can still correct **my own draft/returned** records
    and add evidence with predictable behavior. Removing existing evidence
    remains subject to the restrictive deletion authority (C-001).
  - As an auditor/assessor, the evidence I validated is the evidence that
    remains when I or anyone else later opens the record.
- **Non-Goals (Out of Scope):**
  - Building an unlock/re-validation workflow. Model transition methods exist,
    but the public review lifecycle is incompletely wired; a quality-check
    route alone does not provide an authorized return-to-editable transition.
  - Fixing the broken `store()` write path (`indicator_id`/`target_value`/
    `performance_percentage` column mismatch - plan v2.0 RISK-808). Similar
    unsupported fields on `update()` are a specification dependency, not
    evidence that the intended update path already works.
  - Adding any new `performance_data.status` enum value (v1.0 CON-005).
  - Changing evidence **visibility/download** (hardened in a prior cycle) —
    locking concerns mutations only.
  - Any schema migration (pure code/policy/behavior change).
  - Qualifying every deletion path in the application. The record DELETE path
    and `EvidenceDocumentService::deleteEvidence` also delete files before
    commit today; shared-helper effects must be assessed in the Spec without
    claiming that a PUT-only fix closes those separate paths.

---

## 2. Domain Vocabulary (Aligned with `CONTEXT.md`)

- **Bukti Terkunci**: evidence attached to a `submitted`/`validated` record;
  ordinary edits cannot mutate or remove it for any actor, including
  Administrator SAKIP and Super Admin. Reopening requires an authorized
  revision workflow, which this feature does not build (C-004).
  (`_Avoid_: frozen evidence, readonly evidence, bukti beku`)
- **Status Dapat Edit**: `draft` and `rejected` — the only statuses in which
  an owning collector may still edit values and evidence attachments.
  (`_Avoid_: open status, status terbuka`)
- **Cleanup Setelah Commit**: physical file deletion scheduled only after the
  owning database transaction commits; a failed transaction preserves bytes
  and rows in a diagnosable state. (`_Avoid_: deferred delete, async delete`)

---

## 3. User Personas & Roles

### 3.1 Personas

- **Pengumpul Data (Data Collector)**: instansi-bound verified user holding
  `enter-and-submit-data-records` and `edit-own-data-submissions`; creates
    records, uploads evidence, fixes drafts and returned (`rejected`) records.
- **Penilai/Auditor (Assessor/Auditor)**: consumes submitted records and their
  evidence; relies on validated evidence remaining present.
- **Administrator SAKIP (`sakip.admin`)**: an authority expressed as a
  permission, distinct from the Super Admin role. The restrictive deletion
  policy requires this permission and draft eligibility; it does not provide
  a general locked-evidence deletion right.
- **Super Admin**: has an effective global Gate bypass in the current code.
  Preserve its authorized Cakupan Instansi; the bypass does not authorize
  ordinary edits of locked records under C-004.

### 3.2 Role-Based Access Control

- **Data Collector**: edit values/evidence only on own records in
  **Status Dapat Edit** under tenant + `edit-own-data-submissions` +
  creator/submitter checks. **Confirmed baseline (DEC-006):** update authority
  does not grant deletion authority. Ordinary collectors cannot remove
  existing evidence, including on their own drafts. **Product-owner decision
  C-001 (2026-10-28):** retain DEC-006; collectors may edit values and add
  evidence, but cannot delete old evidence. This resolves ASSUMPTION-1 and
  rejects the v1.0 proposal to derive removal from update authority.
- **Assessor/Auditor**: this feature adds no mutation rights to those roles.
  Actual access still follows effective permissions and parent-record scope;
  role labels alone are not an authorization contract.
- **`sakip.admin`**: retains restrictive per-document deletion authority.
  Current code checks a nonexistent document `status` field; the Spec must
  use the parent record's `draft` status, not manufacture an evidence column
  or claim the current positive path already works. Both record-update and
  document-delete authority are required. `rejected` permits collector edits
  but does not expand DEC-006's draft-only deletion rule. Eligibility uses
  the persisted status before the edit; saving `rejected` as `draft` in the
  same request cannot retroactively authorize a removal.
- **All actors (C-004, product owner, 2026-10-28):** ordinary edits of
  `submitted`/`validated` records are refused, including for Administrator
  SAKIP and Super Admin. A policy-only guard is insufficient because of the
  existing Gate bypass; the Spec must enforce the invariant on the mutation
  boundary as well.

---

## 4. Functional Requirements & Feature Scope

- **FEAT-001 (Status-Gated Record Editing)** (Priority: High)
  Editing a performance record (values or evidence attachments) is refused
  while its status is `submitted` or `validated` (**Bukti Terkunci**) for
  every actor, including Administrator SAKIP and Super Admin (C-004).
  Refusal is an authorization denial (HTTP 403) with an Indonesian message
  stating the record is locked. `[DECISION]` 403 over 422: a locked record is
  an authorization-semantics refusal per project convention CON-002, and it
  fires before payload validation (KB P-01). An inaccessible record filtered
  by route-model binding may return 404 without disclosing its state. The
  same-owner locked-record regression must pin 403, even for invalid payloads.
- **FEAT-002 (Authorized Per-Document Evidence Removal)** (Priority: High)
  Within an authorized edit of a record in **Status Dapat Edit**, removing an
  evidence document from the retained list requires separate per-document
  deletion authorization. Under DEC-006, an ordinary collector's removal
  attempt is denied as a whole, without scalar, attachment, byte, or success
  audit changes; an authorized removal affects exactly that document.
  Omitting `existing_files` requests no removal; an explicit empty list
  requests removal of all existing documents and grants no extra authority.
  Foreign IDs never change foreign documents; retained-list processing is
  confined to the target record. Newly uploaded attachments must not become
  accidental removals because they were absent from the old retained list.
- **FEAT-003 (Cleanup Setelah Commit)** (Priority: High)
  Physical deletion of an authorized removal's file bytes is scheduled to run
  only after the owning transaction commits. A rolled-back transaction leaves
  both the row and the bytes intact and diagnosable (path recorded); a
  committed transaction cleans only the files whose removal was authorized.
  Evidence rows are soft-deleted, excluded from the active association, and
  retain their identifiers and paths. Both a storage `false` result and an
  exception count as cleanup failure. A post-commit failure preserves the
  committed database state and a diagnosable path; it must not claim that
  the database rolled back or that physical deletion succeeded.
- **FEAT-004 (Validation-Result Contract Repair)** (Priority: Medium)
  **Product-owner decisions C-002/C-003 (2026-10-28):** distinguish
  **Simpan Draft** from **Kirim Validasi**. Saving keeps the record editable;
  only an explicit submit with `is_valid=true` **and** an empty `errors` list
  advances it to `submitted`. Warnings may remain if `is_valid` is still
  true. A failed submit stays editable and persists errors for display.
  The update path's existing `draft` result is retained for draft saves and
  failed submits, including edits of returned records. Do not write the UI's
  legacy `pending` value as a new status. No `validation_errors` column
  exists; the Spec must map error persistence to an existing supported
  representation without a migration and preserve the response contract.
- **FEAT-005 (Audit & Denial UX)** (Priority: Medium)
  Denied locked-edit attempts produce no successful-mutation `AuditLog` row;
  authorized removals do produce their audit row. All denial messages shown
  to collectors are in Bahasa Indonesia. Use a status-neutral lock message
  for both locked statuses, e.g. "Data terkunci; perubahan tidak diizinkan."
  A removal audit identifies the actor, parent record, and removed document;
  it must not falsely record completed byte cleanup when cleanup failed.

---

## 5. User Experience & Flows

### 5.1 First-Time User Flow & Entry Points

Entry points unchanged: the data-collection edit form (`sakip.data-collection`
update route). When a collector opens a record in `submitted`/`validated`
status, a permitted read surface must show the lock message and no mutation
controls; PUT is refused even if the UI is bypassed. The existing GET edit
action authorizes `update`, so a status-gated policy alone would refuse GET
as well. The Spec must map the read-only experience to the existing view
authorization rather than promise that a denied GET renders a form.
The current edit Blade also uses different variable and evidence-input names
from the controller; the intended read-only experience is not verified today.

### 5.2 Core Experience & Happy Path

1. An actor with both record-update and per-document deletion authority opens
   a `draft` record with two evidence files attached.
2. The actor removes one file from the retained list and saves.
3. Transaction commits; the removed file's bytes are cleaned after commit;
   the soft-deleted evidence metadata, retained evidence, and audit row are
   consistent. An ordinary collector's comparable removal is denied under
   the confirmed DEC-006 baseline.

### 5.3 Edge Cases & UI/UX Highlights

- Locked record + crafted direct request → 403, Indonesian message, zero
  byte/row changes, no success audit row. This includes scalar edits,
  attachment additions, removals, and payloads that would otherwise fail 422.
- Removal whose transaction later fails → bytes and row survive; the failure
  is diagnosable (error logged with the file path); no partial state.
- Rollback does not resurrect deleted bytes — which is exactly why FEAT-003
  moves deletion after commit.

---

## 6. Success Metrics & Performance Budgets

- **User-Centric Metrics:** 100% of collector attempts to mutate evidence on
  locked records are refused with an understandable Indonesian message (asserted
  as the message string in tests).
- **Business Metrics:** zero evidence bytes lost through the collector edit
  path on `submitted`/`validated` records — enforced as a permanent regression
  suite assertion (byte-level, sentinel contents), closing audit finding
  `REQ-006`.
- **Technical Metrics & Constraints (per `CONSTRAINTS.md`):** no schema
  migration; full-suite runtime stays within the SLA (target < 25.0 s /
  floor < 30.0 s — new tests use the seam-light fake-storage pattern);
  Pint clean; all existing tenant-isolation and floor-guard tests remain
  green; 0 skipped tests.

---

## 7. Technical Considerations (Input for Specification Architect)

- **Integration Boundaries:** `DataCollectionController::update` (public seam),
  `PerformanceDataPolicy` (status precondition), `EvidenceDocumentPolicy::delete`
  (per-document authority), `DataValidationService` result contract, private
  `local` disk (`Storage::fake` in tests), `AuditLog`. Business rules belong
  in the service layer under project conventions; the Spec owns the exact
  service interface and must protect direct calls if it introduces one.
- **Transaction/Storage Consistency:** DB-rollback cannot restore file bytes —
  cleanup must be scheduled after commit; a failed cleanup must retain the
  path for controlled retry (DEC-006).
- **Data Privacy & Retention:** current uploads/downloads use the private
  disk; deletion helpers still probe `local` then legacy `public`. This PRD
  does not assert that deployed legacy files have already been migrated.
  No new retention period is introduced: the configured 365-day audit-log
  retention is not an evidence-file retention rule.
- **Scalability Risks:** none material (internal edit path); after-commit
  cleanup is O(removed files) within the request lifecycle.
- **Test-seam discipline:** guards precede validation (KB P-01); dual-denial
  403/404 conventions apply where route-model binding filters first (KB P-02);
  unique sentinel names per test because the suite shares one `:memory:`
  connection (KB P-05).
- **Real-commit requirement:** `Tests\TestCase` uses `RefreshDatabase`.
  At least one disposable integration test must reach the real outer commit
  and show bytes present before it and removed after it; returning from a
  controller inside an outer test transaction is insufficient. Rollback and
  post-commit storage failure need independent byte/path assertions.
- **Unqualified boundaries:** no RED reproduction, test execution, production
  inventory, concurrent-write proof, or deployment qualification was performed
  during this clarification. Existing download/metadata tests do not prove
  evidence locking or cleanup safety. If a concurrent review transition can
  race a write, the Spec must define its ordering and verification seam.

---

## 8. User Stories & Executable Acceptance Scenarios (BDD Mandate)

### US-001: Evidence on locked records cannot be mutated by collectors

**As a** Pengumpul Data,
**I want to** be refused when editing a record that is `submitted`/`validated`,
**So that** the evidence trail I submitted for audit remains exactly what the
auditor validated.

#### US-001 Acceptance Criteria (Given-When-Then)

- **Scenario 1: Happy Path (editable record still editable)**
  - **Given** a `draft` performance record owned by verified collector C
    (holding `edit-own-data-submissions`) with two evidence documents whose
    sentinel bytes exist on the private disk
  - **When** C saves a valid scalar edit as **Simpan Draft**, keeping both
    files retained
  - **Then** the edit succeeds (2xx), both files' bytes and rows remain, and a
    mutation audit row exists; the status is `draft`
- **Scenario 2: Boundary / Validation Error (locked record wipe attempt)**
  - **Given** the same record now `submitted` or `validated` with the same
    two evidence files (test both statuses independently)
  - **When** C submits the edit with `existing_files: []`
  - **Then** the response is **403** containing "terkunci", both evidence
    rows exist, both sentinel byte sets still exist on disk, no
    successful-mutation audit row exists, and the record status is unchanged
- **Scenario 3: State Transition & Persistence**
  - **Given** a `rejected` (returned) record owned by C
  - **When** C successfully saves with **Simpan Draft**
  - **Then** the record is `draft` and its retained evidence is preserved;
    a separate **Kirim Validasi** action follows US-004
- **Scenario 4: Guard before validation and before upload**
  - **Given** C's locked record and its original evidence bytes
  - **When** C sends an invalid scalar payload or attempts to add an attachment
  - **Then** 403 takes precedence over payload validation; status, evidence
    rows/bytes, and scalar values remain unchanged, with no success audit row
- **Scenario 5: Administrative authority cannot bypass the lock**
  - **Given** a `submitted` or `validated` record and an otherwise authorized
    Administrator SAKIP or Super Admin (cover both actors and both statuses)
  - **When** the actor sends an ordinary scalar or evidence edit
  - **Then** 403 refuses the edit; status, values, document associations and
    bytes remain unchanged, with no successful mutation audit row

### US-002: Existing evidence requires separate deletion authority

**As an** actor authorized to update a record and delete its draft evidence,
**I want to** remove exactly the authorized document,
**So that** correction does not grant collectors broader deletion rights.

Draft eligibility uses the parent record's persisted status before the edit.
The actor needs both update and per-document deletion authority; role
membership alone does not establish the delegated administrator's update
permission.

#### US-002 Acceptance Criteria (Given-When-Then)

- **Scenario 1: Happy Path (single authorized removal)**
  - **Given** a `draft` record with files E1/E2 and an actor with both update
    and per-document deletion authority, using schema-valid fixtures
  - **When** the actor saves the edit retaining only E1's id
  - **Then** E2 is soft-deleted and its bytes are removed only after commit;
    its metadata/path remain available, E1 is fully intact, and an audit row
    identifies the removal
- **Scenario 2: Boundary (actor not authorized for the document)**
  - **Given** owning collector C with update permission but no evidence-delete
    authority, or same-instansi non-owner collector D
  - **When** either actor requests removal of E2 or sends `existing_files: []`
  - **Then** 403 rejects the whole edit; scalar values, status, both evidence
    documents and bytes remain unchanged, with no successful mutation audit
- **Scenario 3: State Transition & Persistence (foreign evidence id ignored)**
  - **Given** C's draft edit payload referencing a foreign record's evidence
    id in the retained list
  - **When** the edit is processed
  - **Then** no foreign evidence document is affected and C's own retained
    semantics apply only to C's record's documents; any local removal still
    requires deletion authority, and foreign IDs confer none
- **Scenario 4: Keep existing evidence and add a new attachment**
  - **Given** C's own editable record with E1/E2
  - **When** C adds E3 without requesting any existing-document removal
  - **Then** E1/E2/E3 remain active with their bytes intact; omitting
    `existing_files` preserves E1/E2, and an old retained list cannot delete E3
- **Scenario 5: A returned-record save cannot manufacture draft eligibility**
  - **Given** a `rejected` record and an actor with update/delete authority
  - **When** the actor chooses **Simpan Draft** while requesting evidence removal
  - **Then** 403 denies the entire edit based on the original parent status;
    the status stays `rejected` and evidence metadata/bytes remain unchanged

### US-003: Physical cleanup happens only after commit

**As an** Auditor,
**I want** file deletions to occur only after the database transaction
succeeds,
**So that** a failed edit never leaves records without their evidence files.

#### US-003 Acceptance Criteria (Given-When-Then)

- **Scenario 1: Happy Path (commit then clean)**
  - **Given** an authorized removal of E2 inside a transaction
  - **When** the real outermost transaction commits
  - **Then** E2's bytes are deleted from the private disk after commit and its
    row is soft-deleted; its identifier/path remain available, and unrelated
    retained files remain byte-identical
- **Scenario 2: Boundary (transaction fails)**
  - **Given** the same removal where the transaction later rolls back
  - **When** the rollback completes
  - **Then** E2's row and sentinel bytes both still exist and the failure is
    diagnosable (logged path)
- **Scenario 3: State Transition & Persistence (cleanup failure is safe)**
  - **Given** an authorized, committed removal of E2
  - **When** storage cleanup returns `false` or throws an exception (cover both)
  - **Then** the database state remains committed-and-correct and the orphaned
    path is recorded with the document/record identity for controlled retry;
    E2's soft-deleted metadata is retained, retained bytes remain intact,
    and no completed-cleanup or rollback claim is made

### US-004: Validation failures never advance status

**As a** Pengumpul Data,
**I want** failed validations to keep my record in an editable state with
visible errors,
**So that** I can fix the data instead of it silently entering the audit queue.

#### US-004 Acceptance Criteria (Given-When-Then)

- **Scenario 1: Happy Path (explicit submission passes validation)**
  - **Given** C's editable record with `is_valid=true` and `errors=[]`
  - **When** C explicitly chooses **Kirim Validasi**
  - **Then** the record becomes `submitted`, stored errors are cleared,
    and a later ordinary edit is locked; warnings do not block submission
    while `is_valid` remains true
- **Scenario 2: Boundary (failed validation)**
  - **Given** a result with `is_valid=false`, or a nonempty `errors` list
    even if `is_valid=true`
  - **When** C chooses **Kirim Validasi**
  - **Then** the record does **not** become `submitted`; it remains in
    `draft`, errors are persisted and readable on the next authorized load,
    and the response preserves its validation-error structure
- **Scenario 3: State Transition & Persistence**
  - **Given** any edit of a locked-status record
  - **When** validation would run
  - **Then** FEAT-001's refusal fires first (guard-before-validation) — the
    validation contract is never reached on a locked record
- **Scenario 4: Saving is distinct from submission**
  - **Given** C's own `draft` or `rejected` record whose validation passes
  - **When** C chooses **Simpan Draft**
  - **Then** the record is `draft`, never `submitted`; retained evidence is
    preserved and no new database status such as `pending` is introduced

---

## 9. Milestones & Suggested Phasing

- **Phase 1 (MVP Vertical Slice):** the working collector-edit flow combines
  FEAT-001..FEAT-005 and US-001..US-004. Status gating, separate removal
  authority, real-commit cleanup, correct validation intent/result handling,
  Indonesian denial copy, and audit assertions form one verifiable integrity
  outcome. The contract repair and audit guarantees cannot be deferred while
  claiming that this outcome is complete. Transport or form-binding fixes
  necessary to exercise save/submit and attachment handling belong here.
- **Phase 2 (Read-only Experience):** show the lock message and remove mutation
  controls on an authorized read surface. This phase is limited to locked
  read-only presentation; broad form or lifecycle redesign remains outside
  scope. Server enforcement is already mandatory in Phase 1.

---

## 10. Clarification Register and Remaining Questions

### 10.1 Disposition of every original open item

- **ASSUMPTION-1 - resolved; original proposal rejected (C-001).**
  The original claim that draft removal derives from update authority
  contradicted DEC-006. The product owner confirmed on 2026-10-28 that
  collectors may edit values and add evidence, but may not remove existing
  evidence. No new removal permission or delegated removal capability is
  introduced. Update permission is not evidence-delete permission.
- **DECISION: 403 - confirmed (C-005).**
  CON-002 specifies 403 for unauthorized operations, 404 for inaccessible
  bound objects, and 422 for invalid input. Authorization precedes payload
  validation. The own-record locked case requires an explicit 403; allowing
  403/404 for foreign records must not weaken that regression.
- **ASSUMPTION-2 - scope confirmed; factual premise corrected (C-006).**
  An unlock/re-validation workflow remains outside this feature. Model
  `submit/validate/reject` methods exist, but do not establish a working
  authorized public lifecycle. A quality-check route is registered without
  a record parameter, its action returns a validation result rather than a
  transition, and the registered reject action has no controller method.
  Describe this as incomplete lifecycle wiring, not an entirely unrouted
  validation cycle. Do not claim that collectors can already reopen locks.
- **ASSUMPTION-3 - unresolved operational fact (OPS-001).**
  Source inspection cannot identify collectors who actually edit submitted
  records on a deployed host. No inventory was run. This remains a read-only
  rollout-communication task, not a code or PRD-to-Spec gate. The rollout
  owner and host-derived inventory are unanswered; no default owner is
  invented and no production access is implied.

### 10.2 Additional confirmed product decisions

- **C-002 - separate save and submit intents.** The product owner selected
  editable **Simpan Draft** and explicit **Kirim Validasi**, rejecting
  auto-submission after every valid edit. Draft saves and failed submissions
  retain the update path's `draft` result, including returned-record edits.
  The Spec must define the request intent and reject unsupported intent
  values without adding a `pending` enum.
- **C-003 - exact submission predicate.** The product owner selected
  `is_valid=true AND errors=[]`. Warnings are permitted only while
  `is_valid` remains true. A true score-based boolean with nonempty errors
  cannot submit the record. This rule belongs to the update/submission
  boundary; it does not silently redefine the shared validator's scoring
  contract for all consumers.
- **C-004 - lock applies to all actors.** The product owner explicitly
  selected refusal of ordinary locked-record edits for administrators and
  Super Admin as well as collectors. No administrative edit exception or
  new unlock path is approved. Super Admin's authorized Cakupan Instansi is
  preserved; workflow state is a separate mutation invariant.
- **C-007 - draft eligibility and soft deletion follow the real schema.**
  Evidence has no independent `status` or `instansi_id` column. Draft-only
  removal eligibility refers to its owning `PerformanceData` before the
  edit; normalizing a returned record to draft cannot authorize removal in
  that request. Record scope and both update/delete authority still apply.
  A successful removal uses soft deletion, retains metadata/path, and removes
  bytes after real commit.
  The existing policy's unsupported document-field check must be reconciled
  in the Spec; it is not a working positive-control implementation.

| Parent status | Owning collector edit | Existing-evidence removal |
| --- | --- | --- |
| `draft` | Save values or add files | Separate deletion authority required |
| `rejected` | Save values or add files | Denied |
| `submitted` | Denied for all actors | Denied for all actors |
| `validated` | Denied for all actors | Denied for all actors |

Editable operations require record-update authority. Ordinary collectors
cannot remove existing evidence even when they own the record.
An explicit, passing submission from either editable status enters
`submitted`. A draft save or failed submission results in `draft`.
The schema has no `approved` or `pending` status to add to this matrix.

### 10.3 Questions left for the next phase or rollout

- **OPS-001 (open; rollout owner):** who will inspect deployed audit data,
  establish the affected collector inventory, and communicate the lock?
  Recommendation: the deployment owner performs a read-only inventory
  before rollout. This is not evidence of completion or a coding gate.
- **SPEC-001 (open; Specification):** which existing schema representation
  persists validation errors and exposes them on the next authorized load?
  `metadata` and `validation_notes` exist; `validation_errors` does not.
  Recommendation: use an existing field, preserve unrelated metadata and
  the response's error structure, and require a persistence/readback test.
- **SPEC-002 (open; Specification):** what public service boundary and
  real-commit harness prove authorization, rollback, and cleanup failure,
  including a storage `false` return? Recommendation: preserve the soft-delete
  identifier/path and distinguish committed removal from pending physical
  cleanup; define controlled retry without assuming a queue or new schema.
- **SPEC-003 (open; Specification):** how will the existing read surface and
  form transport express the confirmed intents and lock message?
  Recommendation: reconcile the current Blade/controller variable and
  evidence-field mismatch within this flow, preserve route names and
  successful JSON shape, and keep GET viewing separate from PUT permission.
- **SPEC-004 (open; Specification):** what ordering protects the persisted
  parent-status check if a review transition races an edit? Recommendation:
  state the invariant and affected transaction boundary explicitly; neither
  fake storage nor an SQLite-only sequential test qualifies concurrency.

These are technical-design or operational follow-ups, not permission to
guess product behavior or begin implementation. No remaining product
decision blocks Specification after C-001..C-004.

### 10.4 Source evidence checked on 2026-10-28

Evidence is static at HEAD `6e88372` plus the existing working tree; no
application test, production inventory, or runtime exploit was run here.

- **E-01 - prior constraints:**
  [security remediation plan](../../plan/plan-bugfix-security-v1.0.md),
  lines 44-62, 97-106 and 251-265: REQ-006, CON-002/003/005/006,
  DEC-005/006, TEST-013..015 and the real-commit test requirement.
- **E-02 - current authority:**
  [PerformanceDataPolicy](../../app/Policies/PerformanceDataPolicy.php),
  lines 37-46: tenant, permission and creator/submitter update checks;
  [EvidenceDocumentPolicy](../../app/Policies/EvidenceDocumentPolicy.php),
  lines 112-120: `sakip.admin` plus unsupported document-status check;
  [AppServiceProvider](../../app/Providers/AppServiceProvider.php),
  lines 88-91: Super Admin Gate bypass.
- **E-03 - persisted evidence shape:**
  [evidence creation migration](../../database/migrations/2025_10_14_080003_create_evidence_documents_table.php),
  lines 17-29, and
  [evidence audit-field migration](../../database/migrations/2025_10_29_010600_add_additional_fields_to_evidence_documents_table.php),
  lines 16-29: parent link, file path and soft deletes, with no evidence
  `status` or `instansi_id` column;
  [EvidenceDocument](../../app/Models/EvidenceDocument.php), lines 18, 71-74
  and 207-210: soft deletion, parent relation and force-delete cleanup.
- **E-04 - vulnerable update and cleanup:**
  [DataCollectionController](../../app/Http/Controllers/Sakip/DataCollectionController.php),
  lines 555-565, 595-637, 640-670 and 1008-1020: guard placement,
  retained-list behavior, wrong validation key, audit/commit order and
  pre-commit file deletion with swallowed exceptions. Lines 687-690 and
  [EvidenceDocumentService](../../app/Services/EvidenceDocumentService.php),
  lines 286-308, identify additional deletion paths beyond the PUT claim.
- **E-05 - validation contract:**
  [DataValidationService](../../app/Services/DataValidationService.php),
  lines 54-69: `is_valid/errors` contract;
  [PerformanceDataValidator](../../app/Services/Validation/PerformanceDataValidator.php),
  lines 77-81 and 276-282: validity at score >=70, with 20 deducted per error.
- **E-06 - status/error persistence:**
  [performance-data migration](../../database/migrations/2025_10_14_080002_create_performance_data_table.php),
  lines 35-41: four real statuses;
  [performance audit-field migration](../../database/migrations/2025_10_29_010200_add_audit_fields_to_performance_data_table.php),
  lines 39-55: `validation_notes` and `metadata`;
  [PerformanceData](../../app/Models/PerformanceData.php), lines 38-53 and
  72-85: fillable fields and array cast, with no `validation_errors` field.
- **E-07 - lifecycle wiring:**
  [SAKIP routes](../../routes/web_sakip.php), lines 155-177;
  [validation action](../../app/Http/Controllers/Sakip/DataCollectionController.php),
  lines 898-912; and
  [model lifecycle methods](../../app/Models/PerformanceData.php),
  lines 286-318. A route declaration is not proof of a working transition.
- **E-08 - form mismatch:**
  [edit Blade](../../resources/views/sakip/data-collection/edit.blade.php),
  lines 42, 175-190, 227-233 and 351-357: `$data`, alternate evidence names,
  draft/pending buttons and `delete_evidence[]`;
  [edit controller](../../app/Http/Controllers/Sakip/DataCollectionController.php),
  lines 516-518 and 533-540: update authorization and `$performanceData`.
- **E-09 - failure/verification boundaries:**
  [filesystem config](../../config/filesystems.php), lines 33-38:
  private storage with `throw=false`;
  [base test case](../../tests/TestCase.php), lines 8-15: `RefreshDatabase`;
  [project constitution](../../CONSTITUTION.md): service-layer transitions,
  soft deletes, audit and test-first requirements;
  [quality constraints](../../CONSTRAINTS.md), Sections 1-3: current gates.

---

## 11. TDD Clarification Report [Review Iteration 1]

**Target Document:** `docs/prd/prd-evidence-integrity-locking.md` v1.1
**Readiness Score:** 90/100
**Status:** Good Enough (>=80), ready for Specification
**Evidence Mode:** source inspection and explicit product-owner decisions

**Score Breakdown (Quality Gate Rubric):**

- **Completeness (36/40):** every original open item has a disposition;
  authorization, save/submit, storage failure and audit scenarios are stated.
  Operational inventory and concrete service/commit harness design remain.
- **Clarity & Testability (27/30):** actor/status matrix, exact submission
  predicate and observable row/byte outcomes are explicit. Error persistence,
  transport and cleanup-response details are assigned to Specification.
- **Alignment & Constraints (27/30):** DEC-005/006, the real schema, service
  conventions and `CONTEXT.md` are aligned. The Spec must reconcile the
  documented legacy policy/form mismatch and establish concurrency ordering.
- **Critical Flaw Veto:** None. The collector-deletion conflict, save versus
  auto-submit conflict, score-versus-errors ambiguity and administrative lock
  exception were resolved by the product owner, not assumed from code.

### 11.1 Critical Findings (Untestable Blockers)

None remaining at PRD level. SPEC-001..004 are mandatory design inputs for
the next phase; they are not completed designs or passing-test evidence.

### 11.2 Resolved Items and Pre-Agreed Boundaries

- **Original ambiguity:** "Draft-evidence removal derives from existing
  update authority." **Resolution:** rejected by C-001; retain restrictive
  DEC-006. **Target seam:** PUT update, owning-collector removal denial and
  an independently authorized draft-removal positive control.
- **Original ambiguity:** "Locked-edit refusal = 403 ... Confirm at clarify."
  **Resolution:** C-005 confirms 403 before validation, with binding-driven
  404 only for inaccessible objects. **Target seam:** own locked-record PUT
  with valid and invalid payloads; foreign-record denial controls.
- **Original ambiguity:** "The unrouted validation cycle stays out of scope."
  **Resolution:** C-006 retains the scope boundary and corrects incomplete
  wiring terminology. **Target seam:** no new lifecycle route is promised;
  locked-record PUT remains denied without an authorized revision workflow.
- **Original ambiguity:** returned edits remain editable while all valid
  edits submit. **Resolution:** C-002 separates draft save and explicit
  submission. **Target seam:** PUT with each intent from draft/rejected.
- **Original ambiguity:** "validation succeeds" versus "errors are stored."
  **Resolution:** C-003 requires both true `is_valid` and empty `errors`.
  **Target seam:** submission with a score-valid/nonempty-error result,
  failure result, warning result and persisted-error readback.
- **Original ambiguity:** administrative authority may change locked
  evidence. **Resolution:** C-004 makes the ordinary-edit lock universal.
  **Target seam:** administrator and Super Admin locked-record PUT, preserving
  permitted cross-instansi reads and authorized draft operations.

### 11.3 Assumed, Auto-Resolved or Out of Scope

No unresolved product choice was auto-resolved and no PROCEED override was
used. OPS-001 remains openly unverified; the existing unlock-workflow and
store-path exclusions are retained. No evidence retention period, retry
automation, new permission or new schema field is inferred from conventions.

### 11.4 Next Steps

- Freeze the confirmed product decisions as input to `/tdd-spec`, which must
  address SPEC-001..004 before implementation planning and RED tests.
- Preserve the existing plan's restrictive deletion decision; the PRD does
  not authorize a collector-removal exception or overwrite historical audits.
- The glossary definition of **Bukti Terkunci** is synchronized with C-004.
  No ADR is created: no hard-to-reverse architectural selection was made.
- No implementation, test addition/execution, commit, deployment or memory
  checkpoint is included in this clarification.

> **User Decision Prompt:** Readiness is 90/100. The PRD is viable for
> Specification. Choose **PROCEED** in a new `/tdd-spec` session, or **REFINE**
> to continue clarification. Neither choice is inferred here.

---

## 12. Revision Record

- **v1.0 (2026-10-25):** initial draft with ASSUMPTION-1..3 and the 403
  decision awaiting clarification.
- **v1.1 (2026-10-28, Review Iteration 1):** checked all original open items
  against current source and conventions; recorded product-owner decisions
  C-001..C-004; corrected lifecycle, soft-delete and schema claims; separated
  operational unknowns from Specification inputs; readiness 90/100.
