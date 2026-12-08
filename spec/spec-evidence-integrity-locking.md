---
title: "Technical Specification: Evidence Integrity Locking"
version: 1.3
date_created: 2026-10-28
last_updated: 2026-12-07
status: Approved
upstream_prd: docs/prd/prd-evidence-integrity-locking.md
upstream_prd_version: 1.1
target_plan: /plan/plan-evidence-integrity-locking.md
---

## 1. Purpose and Scope

Define the technical contract for PRD FEAT-001..005 and US-001..004,
addressing security-remediation v1.0 REQ-006. The product owner authorized
Specification after the PRD clarification reached 90/100. This document
is a draft blueprint; neither implementation nor runtime verification has
started under this specification.

The four confirmed decisions are immutable inputs to this draft:

- **C-001:** collectors may edit values and add evidence on their own
  editable records, but cannot remove existing evidence. Preserve DEC-006.
- **C-002:** saving a draft differs from explicitly submitting it.
- **C-003:** submission requires `is_valid=true` and `errors=[]` together.
  Warnings are allowed only while `is_valid` remains true.
- **C-004:** ordinary edits of submitted/validated records are denied for
  everyone, including Administrator SAKIP and Super Admin.

Phase 1 delivers the usable update, upload, authorized removal, validation
and audit flow together. Transport fixes necessary for that flow belong
to Phase 1. Phase 2 adds the authorized locked read-only presentation.
Server enforcement is mandatory from Phase 1.

### 1.1 Out of Scope

- Schema migrations, new status values, new permissions, role provisioning,
  queues, scheduled cleanup, dependency upgrades or production deployment.
- Repairing `store()`, bulk import, the incomplete review lifecycle, or
  building any unlock/re-validation workflow.
- Qualifying the record DELETE route, the existing
  `EvidenceDocumentService::deleteEvidence`, or model force deletion.
  They are separate deletion paths. The new PUT service must not delegate
  to their current pre-commit physical deletion helpers.
- Changing the standalone evidence DELETE route or the shared
  `EvidenceDocumentPolicy::delete` behavior used by that route.
- Changing download authorization, adding public-disk download fallback,
  or migrating deployed legacy evidence files.
- Changing shared quality scoring or annual Target business rules.

### 1.2 Confirmed Decisions and Operational Follow-Up

Clarification iterations [1](../docs/audit/clarification-report-spec-evidence-integrity-locking-2026-10-28.md),
[2](../docs/audit/clarification-report-spec-evidence-integrity-locking-2026-12-07.md)
and [3](../docs/audit/clarification-report-spec-evidence-integrity-locking-2026-12-07-iteration-3.md)
record the decisions below and the unknown-commit acceptance boundary.

#### A-001: Missing Intent

**Confirmed:** missing `intent` defaults to `save_draft`. Only an explicit
`submit` intent can submit. Legacy `status` has no transition authority.

#### A-002: Transaction Ownership

**Confirmed:** the update service owns its outer transaction. Update and
controlled cleanup retry reject an ambient transaction on the owner
connection before effects. Nested composition requires a separate contract.

#### A-003: Calculation Compatibility

**Confirmed (D-006):** only the official annual Target supplies the
denominator on save and GET. Ignore legacy request `target_value`. A missing
or zero official Target yields a null percentage and displays as a dash.

**OPS-001 remains unanswered:** the rollout owner and deployed collector
inventory require host evidence. No inventory is claimed or authorized
by this document. It remains an operational follow-up, not a coding gate.

The four PRD technical questions receive contracts below:

- SPEC-001: existing `metadata.data_collection.validation_result`, Section 4.3.
- SPEC-002: one update service, controlled retry and real-commit seams,
  Sections 4.2, 4.5 and 6.
- SPEC-003: exact intent, multipart and GET contracts, Sections 4.1 and 4.6.
- SPEC-004: parent-lock ordering and engine qualification, Section 4.7.

## 2. Definitions and Domain Model

Use [CONTEXT.md](../CONTEXT.md) without introducing new domain synonyms.

- **Bukti Terkunci:** evidence on submitted/validated PerformanceData;
  ordinary edits cannot mutate it for any actor.
- **Status Dapat Edit:** `draft` and `rejected`. A save or unsuccessful
  submission results in `draft`; a successful explicit submission results
  in `submitted`.
- **Cleanup Setelah Commit:** authorized physical deletion follows the
  owning transaction's real commit. Rollback preserves original evidence.
- **Administrator SAKIP:** effective `sakip.admin` permission; it is distinct
  from the Super Admin role. No role name grants collectors deletion rights.
- **Removal:** soft deletion of one EvidenceDocument association, followed
  by physical cleanup. Its identifier, parent and path remain persisted.

The parent owns institution and workflow state for PUT. EvidenceDocument
has a `performance_data_id` relation and existing `instansi_id` and `status`
columns added by the 2026-11-25 migration. Those document fields can differ
from the parent and provide no PUT removal authority. Use the real schema
and retain behavior that other routes rely on for those fields.

**Relevant ADRs:** none. These choices are reversible service/transport
decisions and do not pass the project's three-gate ADR threshold. Section 9
records the alternatives without creating an ADR directory.

## 3. Requirements, Constraints and Guidelines

- **REQ-E01 / FEAT-001:** only persisted pre-edit `draft`/`rejected` parents
  can enter the update flow; refuse all other statuses before payload
  validation or uploads, regardless of Gate bypass.
- **REQ-E02 / FEAT-002:** resolve all removal candidates from the parent's
  active-document snapshot before uploads. Require update authority and
  separate deletion authority for every candidate. Deny the whole edit if
  any candidate is unauthorized.
- **REQ-E03 / FEAT-003:** rows, validation result and mutation audits commit
  together. Original bytes are untouched until the real commit. Cleanup
  failure preserves a retryable identifier/path and cannot trigger rollback.
- **REQ-E04 / FEAT-004:** use the actual validator result, separate save from
  submission, persist diagnostic results without a new column, and make a
  schema-valid update capable of a real successful submission.
- **REQ-E05 / FEAT-005:** authorization denials produce no successful
  mutation audit. Removal audits identify actor, parent and document, and
  describe logical removal separately from physical cleanup.
- **SEC-E01:** retain InstansiScope and current record ownership checks.
  Instansi Belum Ditetapkan never obtains mutation access through this flow.
- **SEC-E02:** the service must re-fetch persisted state; request IDs,
  submitted models and cached relations are not trusted authorization facts.
- **SEC-E03:** no client metadata, file path, disk, ownership, workflow
  timestamps or raw status is mass-assigned.
- **SEC-E04:** HTTP and direct service calls enforce the same rules.
  Files remain private; names and diagnostics are escaped when rendered.
- **CON-E01:** retain route names, session authentication, CSRF and existing
  successful JSON structure. Authorization denial is 403; inaccessible
  bound objects may be 404; structurally invalid editable input is 422.
- **CON-E02:** preserve UUIDs, soft deletes, append-only AuditLog and the
  four actual PerformanceData statuses. No `pending`/`approved` enum is added.
- **CON-E03:** follow [CONSTRAINTS.md](../CONSTRAINTS.md), including the
  <25 s full-suite target / <30 s hard floor, coverage ratchet and no skips.
  Branch coverage remains unverified without its required driver.
- **CON-E04:** application code and this specification use English;
  collector-facing messages use Bahasa Indonesia.

## 4. Interfaces and Data Contracts

### 4.1 HTTP Update and Input Normalization

Keep `PUT /sakip/data-collection/{performanceData}` and route name
`sakip.data-collection.update`. It is a session-authenticated web route,
not a new Sanctum API. Authenticate and bind before entering the service.
Use a plain Request or equivalent authorization-first transport; do not
let an automatically validated FormRequest mask the locked-record 403.

The controller passes the authenticated actor, bound UUID and raw input to
the service. The service owns authorization, normalization and validation.
Do not leave an early controller `authorize('update')` call that masks the
service's localized lock response after the policy gains a status check.
For multipart uploads, POST plus `_method=PUT` reaches the same route.

**Request order.** Authentication, CSRF, route binding, request size limits
and throttling govern admission. Once the authenticated, in-scope record
reaches the PUT flow, check `view`, persisted status and `update` authority
before inspecting payload fields or validating uploaded files. The current
route-level `secure.file.upload` runs too early for this contract. Apply the
existing upload checks within the authorized PUT flow, before writes or file
storage, and leave the middleware on other routes. The service repeats the
authoritative status and authorization checks on the locked parent and runs
the same payload validation for direct calls. For a locked record, even an
invalid file in a request that passes admission gets the localized 403. For
an authorized editable record, an invalid file or field gets a localized
422 with field-keyed errors. Inaccessible bound records retain 404.

| Input | Contract |
| --- | --- |
| `intent` | Optional `save_draft` or `submit`; default per A-001 |
| `actual_value` | Required numeric value, persisted as existing decimal |
| `notes` | Optional nullable string, maximum 1,000 characters |
| `data_source` | Optional nullable string, maximum 255 characters |
| `collection_method` | Optional nullable string, maximum 100 characters |
| `collected_at` | Optional nullable date for save and submit |
| `existing_files` | Optional array of UUIDs; omission and empty differ |
| `existing_files_present` | Optional multipart marker, value `1` if present |
| `evidence_files` | Optional array of up to 10 uploaded files |

Each upload retains the existing 10,240 KB limit and allowlist:
`pdf,doc,docx,xls,xlsx,jpg,jpeg,png`. Validate the upload itself, not a client
filename/path. This specification adds no new content-scanning claim.

Only supplied mutable fields change. Omitted optional scalar fields retain
their stored values; supplied null clears a nullable field. Missing or
invalid `actual_value` still yields 422 after authorization/status checks.

`status`, `indicator_id`, `performance_indicator_id`, `instansi_id`, `year`,
`period`, ownership/timestamps, `metadata`, `validation_errors`, file paths
and disks are never writable through this contract. Extra legacy fields
are ignored by the explicit allowlist, including `target_value` and `status`.
Unknown `intent` values are 422, not silently treated as submission.

**Retained-list normalization:**

- No array and no marker means no requested removal: retain all old files.
- An array means retain the own-record IDs in that array. Deduplicate IDs.
- JSON `existing_files: []` explicitly requests all old files be removed.
- Multipart marker `existing_files_present=1` with no ID controls means `[]`.
- Supplied null, a non-array, malformed UUIDs or an invalid marker yield 422.
- Do not globally query `exists:evidence_documents,id` for foreign IDs.
  Well-formed foreign/unknown UUIDs are ignored for retention membership;
  they neither grant authority nor affect another record's documents.
- Compute removal against the active pre-upload association snapshot.
  New uploads never enter that removal set.

An owning collector's explicit empty list on a nonempty draft is a denied
removal, not a scalar-only success. A foreign-only list can therefore also
request removal of own documents and be denied. With no old documents,
the empty set requests no deletion and does not prevent adding a new file.

### 4.2 Public Service Contract and Authorization Order

Introduce one cohesive service, `App\Services\PerformanceDataUpdateService`.
The following are interface contracts, not implementation code:

```php
update(User $actor, string $performanceDataId, array $input): array;
retryEvidenceCleanup(User $actor, string $evidenceDocumentId): array;
```

`update()` returns an array with these fixed keys:

```yaml
record_id: UUID
status: draft | submitted
performance_percentage: number | null
validation_result:
  is_valid: boolean
  errors: list<string>
  warnings: list<string>
  suggestions: list<string>
  quality_score: number
cleanup_status: none | complete | pending
```

The actor must equal the authenticated principal; missing authentication
or a mismatched actor is a localized 403, including on direct calls. This
keeps ambient InstansiScope aligned with the explicit actor. The controller
never accepts the actor from the request. Use the parent model connection
for all database work; AuditLog and document writes must use that connection.

**Required processing order:**

1. Reject an ambient transaction on the owner connection with LogicException
   before effects (A-002). Do not silently convert it to a nested savepoint.
2. Start one outer database transaction with one attempt. Load the active
   parent through its existing scope with `lockForUpdate()`. No global-scope
   removal is authorized for ordinary users.
3. Recheck explicit non-null actor institution and parent institution for
   ordinary actors, then authorize parent `view` before exposing lock copy.
   Super Admin preserves its authorized Semua Instansi coverage.
4. Read the persisted parent status. Unless it is `draft` or `rejected`,
   throw AuthorizationException with the lock message. This check is outside
   Gate so Super Admin cannot bypass it. Treat unknown future states as locked.
5. Authorize `update`, including permission and creator/submitter ownership.
   Then validate/normalize input and snapshot active parent documents. Resolve
   and authorize the complete removal set before scalar writes, uploads or
   successful audits. Keep the pre-edit parent status for every decision.
6. Store supplied allowed scalars, new private uploads, validation result,
   final status and soft deletions within the transaction.
7. Register non-throwing per-document cleanup on the same connection's
   `afterCommit` while the transaction is active. Then write the immutable
   removal audits and final UPDATE audit, and commit the outer transaction.
   A fault in these audit writes must roll back already-scheduled cleanup.
8. Return persisted results. Cleanup failures set `pending` and diagnostics;
   they cannot enter a database rollback branch after successful commit.

`PerformanceDataPolicy::update` should expose the same status restriction
for ordinary Gate consumers. The service invariant remains authoritative
where Gate::before bypasses the policy. Neither bypasses tenant/ownership
checks nor inheritance of actor-less global query access is permitted.

For removal during PUT, use a dedicated authorization rule that evaluates
the candidate against the locked parent and its active-document snapshot.
Require effective `sakip.admin` authority for non-Super-Admin actors, using
the existing safe authority resolver. Both parent-update and per-document
removal authority are required. Do not add a permission or change the
shared `EvidenceDocumentPolicy::delete` rule. Standalone evidence DELETE
retains its existing authorization and behavior.

The service additionally requires **pre-edit parent status `draft` for all
removals**, including Super Admin. Saving a returned record as draft cannot
authorize a removal in the same request. A denied removal rejects all
requested changes. Permission labels alone never bypass this invariant.

### 4.3 Existing Storage and Validation Result

No DDL is introduced. Reuse existing columns and their current types:

| Model | Existing storage used |
| --- | --- |
| PerformanceData | Value, notes, source/method/date, status, `metadata` |
| EvidenceDocument | Parent UUID, file fields, upload tracking, `deleted_at` |
| AuditLog | Actor, instansi, action, module, activity and JSON audit data |
| Target | Existing annual resolver for display/calculation; no target writes |

The server merges this owned namespace into PerformanceData metadata,
preserving every unrelated key:

```json
{
  "data_collection": {
    "validation_result": {
      "is_valid": true,
      "errors": [],
      "warnings": [],
      "suggestions": [],
      "quality_score": 100
    }
  }
}
```

Replace only `data_collection.validation_result` on each evaluation. Clear
old errors when the new result has none. Treat absent historical namespaces
as no saved result. A malformed client namespace is ignored, not persisted.
`validation_notes` remains available for reviewer notes and is not repurposed.
Do not write `validation_errors`, `target_value` or `performance_percentage`
as PerformanceData columns, or evidence metadata as an invented column.

Use `DataValidationService::validatePerformanceData` and its real
`is_valid/errors/warnings/suggestions/quality_score` result. Never read
`has_errors`. Forward an optional rules array to the already-supported
`PerformanceDataValidator::validate($data, $additionalRules)` seam. The
update-only override is `period => required|date_format:Y-m`, matching the
seven-character persisted period. The default rules for other callers and
the shared score formula remain unchanged.

**Collection date (confirmed):** `collected_at` remains optional for both
save and submit. Omission retains the stored value and explicit `null`
clears it. Preserve the existing validator behavior: basic validation uses
`collected_at`, then `created_at`, then `now()` when neither exists. Temporal
validation uses `collected_at` or `created_at`. These fallbacks are inputs
to validation only. Do not persist a fallback into `collected_at` or add a
submission precondition for a missing date. The form still allows the
collector to supply a date.

Before storing or localizing the result, require all five fields with the
types in Section 4.2. `quality_score` must be a finite number and the
three lists must contain only strings. A missing key or wrong type aborts
the entire edit with HTTP 500 (D-004). Roll back all attempt changes, keep
the original evidence intact, and compensate only new uploads after a
confirmed rollback. Do not persist the malformed result or a success audit.
The real validator's well-formed negative result, including its structured
system-error result, follows the existing draft rule. Preserve its validity
and error cardinality when localizing messages for this flow.

The flow's saved/returned errors, warnings and suggestions are Indonesian
strings. Translate known field/domain diagnostics at the update boundary,
using an Indonesian generic message for an unknown diagnostic while logging
its technical source. Do not change the global locale or shared scoring.
Render with Blade escaping or DOM `textContent`, never raw HTML.

| Intent | Validation result | Persisted status |
| --- | --- | --- |
| `save_draft` | Any well-formed result | `draft` |
| `submit` | True `is_valid` and empty `errors` | `submitted` |
| `submit` | False `is_valid` or nonempty `errors` | `draft` |

A low-quality submission still saves the allowed edit as draft and exposes
the result. It differs from a 422 structural-input rejection, which mutates
nothing. A false `is_valid` with no errors still needs the Indonesian
submission-failed summary; warnings/score may explain the refusal.

On successful submission, set `submitted_at` and `submitted_by` from the
server actor/time. On a draft result, do not manufacture a new submission
event; preserve existing historical submission/reviewer timestamps and
reviewer notes. Record the status change and actor in AuditLog. `created_by`,
parent institution and indicator remain immutable; set `updated_by` server-side.

Use the same read projection for the save result and a fresh authorized GET.
Resolve the official annual Target from the record through `getTarget()` and
calculate from the persisted `actual_value` (A-003/D-006):

- Missing or zero official Target: return `null` and display `—` on both
  surfaces. Target availability adds no submission precondition.
- Negative target and negative actual: absolute ratio times 100, capped at
  200, with no new rounding rule.
- Negative target with nonnegative actual: 0.
- Positive target with negative actual: 0.
- Positive target and nonnegative actual: ratio times 100, rounded to two
  decimal places, with no new upper cap.

Do not query nonexistent `targets.period` or change Target approval rules.
The formula argument is currently unused; adding formula evaluation is
outside scope. The calculation is not a persisted official Target edit.

### 4.4 Audit and HTTP Response Contract

Preserve the successful update response keys and add the percentage:

```json
{
  "success": true,
  "message": "Data kinerja berhasil diperbarui.",
  "data": {
    "id": "4af6960b-e7ab-4115-a88a-d0a328aa856d",
    "redirect": "/sakip/data-collection/4af6960b-e7ab-4115-a88a-d0a328aa856d",
    "performance_percentage": 80,
    "validation_errors": []
  }
}
```

HTTP 200 means the edit was saved. The status header distinguishes draft
from submitted. `data.id` identifies the updated record and `data.redirect`
is the existing show route URL generated by the server. `performance_percentage`
is a number or `null`, and
`validation_errors` mirrors the saved result's errors. Preserve the JSON
keys and expose these additional response headers for the corrected form:

```text
X-Performance-Data-Status: draft | submitted
X-Evidence-Cleanup: none | complete | pending
```

The new headers do not expose private paths. The frontend shows a draft-
submission failure summary when intent was submit but status is draft, and
a separate cleanup warning when cleanup is pending. The response must not
claim that physical deletion completed in the pending case.

Authorization and structural-input refusals use these Indonesian messages:

| Outcome | HTTP | Message |
| --- | --- | --- |
| Locked record | 403 | `Data terkunci; perubahan tidak diizinkan.` |
| Other update denial | 403 | `Anda tidak berwenang mengubah data ini.` |
| Removal denied | 403 | `Anda tidak berwenang menghapus bukti ini.` |
| Invalid editable input | 422 | `Validasi gagal.` |

JSON denials have `success=false` and `message`; 422 also has field-keyed
`errors`. Inaccessible bindings retain 404 without protected metadata.
Ordinary database failures retain the current generic 500 message. Do not
catch AuthorizationException or ValidationException and turn them into 500.
Malformed validator results use the generic 500 response. An unknown commit
outcome returns HTTP 500 with `success=false` and this `message`:

> Hasil penyimpanan belum dapat dipastikan. Muat ulang data untuk memeriksa
> perubahan sebelum mencoba lagi.

Omit the success-only status and cleanup headers. The response exposes no
paths or claim that the edit committed, rolled back or finished cleanup.

Within the owner transaction, append one UPDATE audit for the record and
one DELETE audit per authorized logical document removal. Set `module=SAKIP`
and audit `instansi_id` to the parent institution, including cross-instansi
Super Admin operations. A removal audit has `activity=evidence_removal`
and these server-generated details:

```yaml
operation_id: UUID
performance_data_id: UUID
evidence_document_id: UUID
file_path: persisted relative path
disk: local | public
cleanup_status: scheduled_after_commit
```

Audit snapshots and sensitive-field masking remain enabled. The removal
audit is an immutable record of authorization/logical removal, not proof
of completed byte cleanup. Operational cleanup outcomes refer to its ID;
never update or delete that audit to reflect a later cleanup attempt.

### 4.5 Transaction, Upload and Cleanup Protocol

Use one transaction attempt: automatic retries can repeat filesystem writes.
The service owns the real outer transaction under A-002. All removal audits
and soft-deleted rows therefore form a durable retry record before cleanup.

**Original evidence:** never delete, overwrite or replace its bytes before
commit. Capture the exact document ID, parent, path and selected disk before
soft deletion. Do not use `forceDelete()` or pre-commit model cleanup hooks.

**New uploads:** generate a unique server-side relative path on `local` and
record the candidate before writing. Track only paths created by this
attempt. Storage `false` and exceptions abort the transaction. On a confirmed
rollback, compensate those new paths only, logging parent/actor/path if
compensation fails. Original evidence is never compensation input. On a
confirmed rollback after a logical removal, emit an operational diagnostic
for each requested removal with parent ID, document ID, disk and path, even
when new-upload compensation succeeds. This is separate from the mutation
audit rolled back with the edit.

If a commit/connection failure leaves the commit outcome unknown, preserve
new bytes and leave original bytes intact while the outcome is unknown.
Record parent ID, actor ID and the candidate upload disk/path pairs in a
structured unknown-commit diagnostic. Do not infer rollback from an
exception or the transaction level, run compensation or cleanup, or replay
the edit. Return the unknown-commit response in Section 4.4.

**Callback lifetime (F-007):** Give each edit attempt its own cleanup guard,
shared with every callback registered by that attempt. On the unknown-commit
path, invalidate the guard before returning control to the caller. Check it
before invoking the cleanup helper or performing any filesystem operation.
If the runtime manager later delivers an invalidated callback, it must have
no side effects. Its guard must stay invalid even if a later transaction on
the same connection commits successfully or the earlier removal audit becomes
readable. Leave unrelated transaction callbacks eligible to run. Later removal
of the original file can occur through the existing authorized controlled
retry, with its own committed-removal proof and safety checks.

**Post-commit cleanup:** each callback handles its own false return or
exception and continues to other documents. It cannot throw into the
controller's rollback path. Missing bytes are an idempotent `already_absent`
outcome; a present file with a failed delete is `pending`.
The first callback and later retries use the same guarded cleanup protocol:
committed-removal proof, safe relative path and active-reference protection.
Those checks are not optional on the first attempt.

Resolve the disk using the existing local-first legacy-public lookup and
record it in the removal audit. Newly uploaded evidence is always local.
Retry only the recorded disk/path; a failure does not authorize deleting a
different disk copy. When the other legacy copy remains, the aggregate
cleanup state and response header are `pending` (D-005). The per-document
retry also returns `pending`, including when the recorded copy is already
absent. Emit the remaining-copy diagnostic for operator resolution. A
recorded-disk outcome of `deleted` or `already_absent` cannot take precedence
over that pending condition. No download fallback or migration is introduced.

**Controlled retry:** `retryEvidenceCleanup()` returns:

```yaml
evidence_document_id: UUID
outcome: deleted | already_absent | pending
```

It requires the authenticated actor, effective admin deletion authority or
Super Admin, and authorized parent institution. Load the document with
trashed rows and its scoped parent, allowing a soft-deleted parent only for
completion of its proven removal. Require a committed matching audit from this
protocol: document ID, parent, path and disk must agree. Reject active,
unproven, mismatched or inaccessible rows with 403/404. No route, queue or
automatic retry schedule is introduced; this is an operator/service seam.
Both initial cleanup and this public retry require transaction level zero
on the owner connection. Reject ambient transactions before any reads or
deletion: their uncommitted audit/soft-deleted rows are not commit proof.

Retry completes an already-authorized removal, so a parent that subsequently
became submitted does not require reopening. This grants no new edit right.
Before deleting, refuse cleanup if any active evidence row still references
the same path; log the conflict and return pending. An authorized removal
must never destroy retained evidence sharing the physical path.
Apply this guard to the first after-commit attempt and retries alike.

Validate recorded paths as relative evidence paths under the configured
disk, rejecting traversal or arbitrary operator-supplied paths. Operators
provide only a document UUID, never an absolute filesystem path.
Initial callbacks apply this validation to persisted legacy paths too.

For every pending attempt, emit a structured operational diagnostic with
audit ID, parent/document IDs, disk, path and reason. If logging itself is
unavailable, keep the committed audit/soft-deleted metadata and pending
outcome; never falsely claim cleanup or let logging failure rewrite commit.

> [!IMPORTANT]
> In-process after-commit callbacks are not a durable job queue. A process
> can stop after commit and before cleanup. Soft-deleted metadata and the
> immutable removal audit permit controlled recovery; this specification
> promises no automatic retry or exactly-once filesystem execution.

### 4.6 Edit Form and Read-Only Presentation

Phase 1 repairs only bindings and transport necessary for this update flow.
Keep the current Blade/Bootstrap layout; no visual redesign is included.

- Use the controller's `$performanceData` consistently, or its explicit
  `$data` alias. Relations are `evidenceDocuments`, `creator`, `updater`,
  `validator`; evidence name is `file_name`; agency name is `nama_instansi`.
- Use `actual_value`, `data_source`, `collection_method`, `collected_at`
  and `notes` inputs. Display immutable indicator/institution/`YYYY-MM`
  period and year; remove their misleading writable controls.
- Resolve the official annual Target with `PerformanceData::getTarget()`.
  Render a null percentage as a dash on save and GET. Handle nullable users
  safely. Do not filter or order by `targets.period`.
- Use `name=intent`, with `save_draft` / `submit` buttons. Default Enter-key
  submission is save draft. Never send `pending` as a stored state.
- For each old attachment, render escaped UUID/name and a hidden retained
  UUID. Removal controls require effective deletion authority and pre-edit
  parent `draft`; collectors cannot remove these hidden IDs through the UI.
- Keep the explicit multipart marker. Removing the last retained ID must
  still encode an empty set. Do not send the obsolete `delete_evidence[]`.
- Attach the submit handler to the existing page script stack with the
  layout's CSP nonce. Use POST FormData, `_method=PUT`, CSRF and
  `Accept: application/json`. Explicitly set intent from the submitter;
  FormData construction alone does not reliably include the pressed button.
- Do not manually set multipart Content-Type. Disable repeat submission
  while pending, restore controls on failure, and render messages safely.
- On 200, show saved validation errors and the status/cleanup warnings.
  Successful submission navigates to the existing show route. A failed
  submit or draft save remains on an editable form. A 403 offers the
  authorized detail link. A 422 shows field errors. On a 500, render the
  returned message and do not automatically replay the request.

Phase 2 uses the existing GET routes:

- GET edit first authorizes `view`; locked status redirects to show without
  rendering an editable form. Editable status additionally requires update
  authority. A denied GET must not masquerade as a successful form render.
- GET show retains view authorization and corrected schema-valid bindings.
  Display the lock message on submitted/validated records and omit edit,
  delete, validate and reject controls explicitly by status, including for
  Super Admin. `@can` alone cannot enforce the universal lock presentation.
- Show saved validation results via the same metadata projection. Escape
  all filenames/messages and retain authorized private download links.
- Do not expose the broken review buttons as a working transition workflow.
  Hiding controls does not qualify the separate DELETE endpoint's backend.

### 4.7 Concurrent Ordering

The ordering point is the parent's locking read before mutation. Hold the
lock until commit/rollback and obtain parent before document locks. AC-E17
qualifies the update service against a competing writer that uses this same
contract. Section 6.5 specifies that writer as a test fixture.

- If a review writer commits a locked status first, update waits, re-reads
  that status and refuses without scalar, evidence, audit or byte changes.
- If update gets the lock first, update commits completely first. A later
  review writer must re-read the parent and evidence after obtaining its
  own lock before validating that snapshot.
- Concurrent updates through this service serialize on the same parent.
  There is no deadlock retry that repeats uploads automatically.

Qualification of the real review endpoints requires those writers to adopt
the same locking and re-read contract in a separate scope. The existing
`validateRecord()` and `reject()` paths do not have that contract. AC-E17
leaves application-wide review concurrency unqualified.

MySQL/PostgreSQL support the intended FOR UPDATE ordering; SQLite's grammar
omits the lock clause. SQLite sequential tests prove regression behavior,
not production-engine race safety. Section 6 requires engine evidence before
claiming concurrency qualification.

### 4.8 Owner Withdrawal (RISK-001 decision, 2026-12-05)

The lock in §4.2 step 4 removes the collector's only way back from
`submitted`. Product-owner decision RISK-001: the owner may withdraw a
submitted record before it is validated.

- Route: `POST /sakip/data-collection/{performanceData}/withdraw`
  (`sakip.data-collection.withdraw`).
- Owner: `created_by` or `submitted_by` equals the authenticated user.
- Allowed only while the persisted status is `submitted`. `draft`,
  `rejected`, `validated` and `approved` answer a localized 403 and change
  nothing.
- The owner and status rule is evaluated outside Gate before
  `authorize('withdraw')`, so the Super Admin `Gate::before` bypass cannot
  withdraw someone else's record. `PerformanceDataPolicy::withdraw` exposes
  the same rule for Blade `@can('withdraw', $data)`.
- Effect: a compare-and-set `UPDATE ... WHERE status = 'submitted'` inside one
  transaction turns the status into `draft`. If a validation landed between
  the authorization check and the write, the request answers a localized 403
  and writes no audit row. `submitted_at` and `submitted_by` keep the last
  submission and are overwritten by the next `submit()`. Exactly one
  `AuditLog` row is written on success: `action = WITHDRAW`, `module = SAKIP`,
  `old_values.status = submitted`, `new_values.status = draft`, with the
  performer and the instansi of the record.
- Presentation: the detail page renders the action inside the `submitted`
  branch. The index gets no row action in this slice.

Seam: `tests/Feature/PerformanceDataWithdrawTest.php`.

## 5. Acceptance Criteria and Testable Behaviors

- **AC-E01 / US-001:** own draft scalar save succeeds, retains sentinel
  files and records an UPDATE audit. Assert the existing `data.id`,
  `data.redirect` and `data.validation_errors` keys. Returned-record save
  becomes draft.
- **AC-E02 / US-001:** submitted/validated PUT refuses scalar change,
  upload and removal with localized 403 after request admission and before
  file and field validation. Cover collector, authorized administrator and
  Super Admin independently. Include an invalid field and a file that fails
  upload validation; check that the same invalid inputs get 422 for an
  authorized editable record. Run with actual route middleware enabled.
- **AC-E03 / US-002:** owning collector cannot remove one/all old files;
  same-instansi non-owner cannot edit. Every denied request is atomic.
- **AC-E04 / US-002:** a draft actor with both authorities removes only E2;
  E1 remains byte-identical, E2 is soft-deleted, and its audit/path survive.
  Cover a document status that differs from its parent and assert PUT uses
  the locked parent's status. Keep the standalone evidence DELETE regression.
- **AC-E05 / US-002:** even an admin/Super Admin cannot combine returned
  record save-to-draft with removal. Pre-edit status governs eligibility.
- **AC-E06 / US-002:** omission retains all old files, explicit empty means
  all, malformed structures return 422, and foreign UUIDs never mutate
  foreign documents or confer deletion rights.
- **AC-E07 / US-002:** adding E3 while retaining E1/E2 cannot delete E3.
  Test the real multipart marker, file upload and UUID transport.
- **AC-E08 / US-003:** at the actual connection's committing event, E2's
  bytes still exist. After successful outer commit, only authorized bytes
  are gone and the soft-deleted row/path and audits remain.
- **AC-E09 / US-003:** a failure after logical removal/upload but before
  commit, with cleanup callbacks already registered, restores old scalar/
  status/association state, discards those callbacks, leaves old bytes intact,
  creates no successful audit, and compensates only new uploads. Assert the
  operational diagnostic contains the requested removal's parent, document,
  disk and path even when new-upload compensation succeeds.
- **AC-E10 / US-003:** separately cover cleanup false and exception; database
  edits stay committed, failed paths remain diagnosable, response says
  pending, and another authorized document still cleans successfully.
- **AC-E11 / US-003:** controlled retry rejects active/unproven/foreign
  evidence and ambient transactions, is idempotent for absent bytes, and
  protects an active path alias. The initial cleanup also protects that alias
  and rejects unsafe legacy paths. With local/public copies, assert the
  response cleanup header and retry outcome stay `pending` while the other
  copy remains byte-identical, including after the recorded copy is absent.
- **AC-E12 / US-004:** an explicit submit with the real validator and a
  schema-valid month/date succeeds; save draft stays draft with that same
  result. Also submit a draft with null `collected_at`, a valid `created_at`
  for the reporting period and otherwise valid data. Omit `collected_at`
  in the request and assert the record becomes `submitted` while the column
  remains null after reloading. No `pending` or `approved` value is persisted.
- **AC-E13 / US-004:** true `is_valid` with a nonempty real error list cannot
  submit. False validity also cannot submit. Allowed warnings do not block
  an otherwise true/empty-error result; errors survive a fresh GET load.
- **AC-E14 / US-004:** old errors clear after a clean evaluation, unrelated
  metadata and reviewer notes survive, and client metadata cannot overwrite
  server validation results or authority.
- **AC-E15 / SEC-E01:** foreign and null-institution actors fail closed;
  explicit direct-service calls, stale objects and mismatched actors cannot
  bypass the HTTP rules. Preserve permitted Super Admin institution coverage.
- **AC-E16 / Phase 2:** authorized locked GET renders lock copy, evidence
  names/download links and no mutation controls. Editable GET has canonical
  fields, working intents and schema-valid target lookups.
- **AC-E17 / SPEC-004:** real-engine barriers prove both lock orderings and
  stale-read refusal for PUT against the qualified fixture writer in
  Section 6.5. The test does not qualify the application review endpoints.
- **AC-E18 / A-002:** nested calls fail before effects. On an upload failure
  with confirmed rollback, original bytes remain intact and only new paths
  from the failed attempt are eligible for compensation.
- **AC-E19 / A-001:** omitted `intent` saves a draft, both with and without
  legacy `status=pending`. An invalid explicit intent returns 422 after the
  authorization and status checks with no mutation.
- **AC-E20 / A-003, D-006:** with a conflicting legacy `target_value`, the
  save response and fresh authorized GET agree with the official annual
  Target. For absent and zero official Targets, assert JSON `null`, a dash
  on both surfaces, and no additional submission precondition.
- **AC-E21 / D-004:** inject a malformed result after a valid edit with an
  upload and authorized logical removal. Assert HTTP 500, unchanged original
  scalars/status/associations/bytes and validation metadata, no successful
  mutation audit, and compensation of new uploads after confirmed rollback.
- **AC-E22 / F-001, F-007:** after a real commit with lost confirmation,
  assert the dedicated HTTP 500 response and no success-only headers.
  Independently verify persisted associations and audits, unchanged old and new
  sentinel bytes, and the unknown-commit diagnostic. Assert one edit attempt
  and no cleanup or compensation. Then commit an unrelated transaction using
  the same owner connection and runtime transaction manager. Assert the new
  transaction's database effect and its own callback succeed. The earlier
  attempt must still produce no cleanup, compensation or replay, and both
  earlier sentinel files must remain byte-identical.

## 6. Test Automation Strategy and Pre-Agreed Test Seams

### 6.1 Seam Matrix

| Seam | Public boundary | Required criteria |
| --- | --- | --- |
| S1 | HTTP JSON/multipart update route | AC-E01..07, AC-E12..15, AC-E19..22 |
| S2 | `PerformanceDataUpdateService::update` | AC-E02..05, AC-E09/15/18/21 |
| S3 | `retryEvidenceCleanup` | AC-E10/11 |
| S4 | Real commit, rollback and connection reuse | AC-E08..10, AC-E18/21/22 |
| S5 | GET edit/show render | AC-E14/16/20 |
| S6 | Browser form submitter/upload/result | AC-E07, AC-E12/13, AC-E16/20 |
| S7 | Real-engine PUT and a qualifying fixture writer | AC-E17 |

Suggested test ownership for the eventual plan:

- `tests/Feature/ValidatedEvidenceIntegrityTest.php`: HTTP and direct-service
  denial/positive controls, following the v1.0 plan's existing test target.
- `tests/Feature/EvidenceIntegrityTransactionsTest.php`: actual commit,
  rollback, cleanup-failure and retry cases.
- `tests/Feature/EvidenceIntegrityPresentationTest.php`: route renders,
  canonical form transport and saved-result readback.
- `tests/Support/EvidenceIntegrityTestCase.php`: disposable, non-transaction-
  wrapped database support for these new suites only.
- `tests/Concurrency/EvidenceIntegrityOrderingTest.php`: explicit real-engine
  qualification outside the default SQLite Unit/Feature discovery paths.
  This is an additional required gate, not a skipped test.

### 6.2 Real Implementations and Allowed Doubles

Run real routes, policies, Gate, InstansiScope, database queries/transactions,
model events, validators, service code and filesystem adapter behavior.
Use unique fake-storage roots and fixed sentinel bytes; assert both content
and metadata/soft-delete state, not just counts.

Allowed doubles are the storage boundary for controlled false/exception
failures and the operational logger for diagnostic assertions. Do not mock
the delete helper, authorization, query builder, cleanup scheduling or
transaction manager. A mocked validation result may supplement contract
edge cases, but cannot replace real-validator submission/error regressions.
For AC-E22 only, allow test instrumentation at the owner connection's driver
commit boundary, as specified below. It must execute the real commit.

Pre-commit rollback injection may throw from an AuditLog creating listener
after requested mutations and callback registration but before commit.
Do not throw from the connection's committing event to simulate rollback:
that is a commit-failure path, not the transaction-closure rollback path.
The audit fault must preserve normal audit
behavior outside that one test, and listeners must be cleaned up afterwards.
Do not disable auditing to get GREEN.

### 6.3 Actual Commit and Isolation Harness

The new support base extends `Illuminate\Foundation\Testing\TestCase`
directly, not project `Tests\TestCase` and its RefreshDatabase wrapper.
Assert transaction level zero on entry and the runtime database transaction
manager. Never finish/commit a transaction belonging to the ordinary suite.

Use a separate named SQLite connection and a per-class temporary file,
made the default connection for that test application before fixtures or
HTTP/model binding. Apply migrations once per concrete class/file. Between
cases, truncate only that connection's test data with a custom reset helper
and re-create required fixtures. Do not directly use DatabaseTruncation,
which also shares RefreshDatabaseState's migration flag.
Do not reuse the ordinary suite's PDO or global RefreshDatabaseState flags.
Purge that connection and remove its own file after the class; other test
classes and application data remain untouched. Migration/table resets are
fixture setup, never suppressed application mutation audits.

Register a connection `committing` listener to observe bytes immediately
before PDO commit, then check cleanup after service return. The listener
must not itself throw on the success path. Throwing an assertion inside a
cleanup callback could be swallowed as cleanup failure and is not evidence.

This separation is necessary because Laravel's testing transaction manager
can execute callbacks at level 1 while runtime callbacks require level 0.
Using Storage::fake inside RefreshDatabase is insufficient proof.

**Unknown commit outcome (AC-E22):** In the isolated harness, instrument
the owner connection's driver `commit()` call for one test. Execute the
real driver commit, then surface a simulated lost-confirmation exception
to Laravel before it observes a successful return and runs after-commit
callbacks. Use the real update route with an actor permitted to remove E2
and upload E3. An independent connection to the same isolated database
must observe the committed edit, E2's soft deletion, E3's active association,
and the corresponding UPDATE and DELETE audits. Assert that both original
and new sentinel bytes remain intact, no cleanup or compensation ran, and
the diagnostic records the new candidate path. Then disarm only the one-use
fault trigger. Keep the same owner connection and runtime transaction manager
for a second, unrelated transaction. Do not purge, reconnect or reset the
manager between the two commits. Commit a distinct fixture write with its
own after-commit callback that records an independent marker. Verify the
write through the observer connection and assert the new callback ran once.
Check that neither earlier path received any deletion attempt and both sets
of sentinel bytes still match. Keep the earlier associations and audits
intact and confirm the earlier edit was not replayed. Restore instrumentation
after these checks. AC-E09 provides the distinct confirmed-rollback control.
Neither `committing` event injection nor a mocked transaction manager
can supply the committed-state proof. This case qualifies the application
branch with a real commit and simulated lost confirmation. Production-engine
qualification remains governed by Section 6.5.

### 6.4 Fixture and RED Discipline

Create coherent UUID parent/indicator/institution/owner relationships and
canonical `YYYY-MM` periods. Use explicit collection dates except in the
AC-E12 null-date control. Mint only the
already-used legacy admin permission in a positive test fixture when needed;
this is not a production provisioning change. Clear Spatie's permission
cache between fixtures. Include the no-provisioned-admin-permission denial.

The baseline (`e67e5a3`) already guards locked PUT requests. Keep AC-E02 and
its sentinel-byte assertions as regressions. For the first new RED, use
the authorized draft HTTP PUT contract in AC-E01/14. A scalar save that omits
optional notes must succeed, preserve the existing notes and reviewer notes,
and update the supplied value. Assert against freshly loaded persisted data.
The current handler writes `notes` even when omitted and resets reviewer
notes. Record the actual failing assertion before proceeding. An unrelated
500, missing column, invalid fixture or absent method is not valid RED.
Keep the separate-authority removal controls and qualify cleanup separately
through the real-commit AC-E08/09/22 seams. Stop at the approved RED checkpoint
before production implementation.

### 6.5 Browser and Production-Engine Qualification

The browser scenario presses both buttons, submits with Enter, removes the
last authorized retained ID, uploads E3, and inspects the actual request,
status/error display and cleanup warning. Exercise locked views for collector
and Super Admin. Save a reproducible automation trace or runner plus results;
HTTP markup assertions alone do not prove submitter/FormData behavior.
No browser run or runner installation is claimed in this specification.

Concurrency tests use two independent connections/processes against a
disposable MySQL or PostgreSQL database. One participant exercises real PUT.
The other is a test-only database writer that owns a transaction, locks the
same parent and uses freshly read parent/evidence state to stage the
qualifying status write. It neither calls a review endpoint nor adds a
production writer. Use explicit barriers, exercise both lock orderings and
a stale-instance call, and verify final status, audit and retained bytes.
Evidence from this harness applies to the update service and the qualifying
writer protocol. Existing review endpoints need their own qualification.
Qualify every engine claimed as supported for deployment. Missing required
engine evidence is unverified, never a skip or an inferred pass.

## 7. Project Structure and Executable Commands

Expected implementation boundaries, subject to the later approved plan:

| Boundary | Purpose |
| --- | --- |
| `app/Services/PerformanceDataUpdateService.php` | Update/cleanup protocol |
| `DataCollectionController` update/edit/show | HTTP transport and views |
| PUT authorization and `PerformanceDataPolicy` | Parent/removal authority |
| PUT upload validation | Order after authorization, preserve upload limits |
| `DataValidationService` | Optional update-only rule forwarding |
| Data-collection edit/show Blade | Supported bindings and transport |
| New tests/support/concurrency paths in Section 6 | Public seam regressions |
| `docs/ARCHITECTURE.md` | Update when new seams are implemented |

Section 4.8 records the sole route exception authorized by RISK-001:
`POST /sakip/data-collection/{performanceData}/withdraw`, named
`sakip.data-collection.withdraw`. Preserve existing route paths, methods
and names. PUT alone changes its upload-validation order as specified in
Section 4.1. Add no migration, status value or permission. Do not replace
the whole controller.
Preserve unrelated working-tree changes and historical reports.

The commands below are future verification commands, not runs performed
during Specification. Resolve PHP 8.3+ as required by CONSTRAINTS.md.

```bash
php artisan test --filter=ValidatedEvidenceIntegrityTest
php artisan test --filter=EvidenceIntegrityTransactionsTest
php artisan test --filter=EvidenceIntegrityPresentationTest
composer validate --strict --no-check-all
./vendor/bin/pint --test --no-interaction
php artisan test --testsuite=Unit
php artisan test --profile
php artisan test --coverage
composer audit --locked
npm audit --omit=dev
npm run build
```

Run the additional ordering test explicitly after configuring only a
disposable engine database in its dedicated harness:

```bash
php artisan test tests/Concurrency/EvidenceIntegrityOrderingTest.php
```

No PHP static-analysis tool is configured in the manifest; do not invent
a passing typecheck command. Coverage must report the changed-file floor
and whole-app ratchet separately. Measure runtime; do not lower the SLA.

## 8. Implementation Guardrails

- **Always:** use the approved PRD/Spec/Plan, preserve existing permission
  ceilings, verify real parent state, use surgical edits, keep audits enabled
  and update architecture documentation when public seams are introduced.
- **Ask first:** new product rights, nested-transaction support, schema or
  permission provisioning, queue/dependency additions, deployment or any
  expansion into the separate store/delete/review workflows.
- **Never:** write production code before valid RED evidence and approval,
  fabricate evidence columns, trust request ownership/status/path fields,
  delete old bytes before commit, weaken assertions, skip required engine
  checks or present planned commands as passing results.

## 9. Rationale, Evidence and Next Gate

### 9.1 Design Choices and Alternatives

- A namespaced validation result reuses existing JSON and preserves reviewer
  notes. A new column violates the no-migration constraint; storing only a
  transient response would fail next-load error visibility.
- One update protocol owns authorization and transaction/storage ordering.
  Controller-only guards would leave direct calls and Gate bypass exposed.
- An outermost-only contract avoids nested-savepoint upload-compensation
  ambiguity. General nested composition is deliberately a future contract,
  not silently assumed to work.
- A synchronous after-commit callback plus soft-deleted path/removal audit
  gives observable cleanup and controlled recovery without a queue. It does
  not promise durable automatic execution after process termination.
- Explicit intent and a multipart marker remove transport ambiguity while
  preserving route names and the current successful JSON body.
- Parent write locks define ordering without requiring a new state enum.
  A future review writer must participate before wider workflow safety can
  be claimed.

### 9.2 Source Evidence

Inspected at HEAD `6e88372` with the existing working tree on 2026-10-28.
This is static evidence; no application tests ran in this phase.

- [PRD v1.1](../docs/prd/prd-evidence-integrity-locking.md), Sections 3-11:
  owner decisions, scope, technical questions and product acceptance cases.
- [Security plan v1.0](../plan/plan-bugfix-security-v1.0.md), lines 97-106
  and 251-265: editable states, separate deletion rights and real commit.
- [Update controller](../app/Http/Controllers/Sakip/DataCollectionController.php),
  lines 555-670 and 1008-1020: current payload, wrong validation key,
  transaction/audit order and destructive helper; lines 454-540: read views.
- [PerformanceData](../app/Models/PerformanceData.php), lines 38-85,
  235-244 and 286-323: storage, target resolver, transitions and scope.
- [EvidenceDocument](../app/Models/EvidenceDocument.php), lines 18,
  32-74 and 203-210: real fields, parent and force-delete cleanup.
- [Update policy](../app/Policies/PerformanceDataPolicy.php), lines 37-65;
  [deletion policy](../app/Policies/EvidenceDocumentPolicy.php), lines 112-120;
  [Gate bypass](../app/Providers/AppServiceProvider.php), lines 88-91.
- [Validation facade](../app/Services/DataValidationService.php), lines 54-69;
  [validator](../app/Services/Validation/PerformanceDataValidator.php),
  lines 22-30, 45-107 and 276-282: current rules, override and scoring.
- [Metadata migration](../database/migrations/2025_10_29_010200_add_audit_fields_to_performance_data_table.php),
  lines 39-55; [evidence schema](../database/migrations/2025_10_14_080003_create_evidence_documents_table.php),
  lines 17-29; [Target schema](../database/migrations/2025_10_14_080001_create_targets_table.php),
  lines 19-40: existing storage and annual target uniqueness.
- [AuditLog](../app/Models/AuditLog.php), lines 20-42 and 77-103:
  JSON fields, masking and append-only behavior;
  [filesystem config](../config/filesystems.php), lines 33-38: false returns.
- [Laravel runtime transactions](../vendor/laravel/framework/src/Illuminate/Database/Concerns/ManagesTransactions.php),
  lines 46-70: committing event, PDO commit and callbacks;
  [runtime manager](../vendor/laravel/framework/src/Illuminate/Database/DatabaseTransactionsManager.php),
  lines 159-195 and 243-245: nested rollback and level-zero callbacks;
  [testing manager](../vendor/laravel/framework/src/Illuminate/Foundation/Testing/DatabaseTransactionsManager.php),
  lines 60-62: different callback threshold.
- [Project test base](../tests/TestCase.php), lines 8-21, and
  [RefreshDatabase](../vendor/laravel/framework/src/Illuminate/Foundation/Testing/RefreshDatabase.php),
  lines 127-148: outer test transaction and testing manager installation.

### 9.3 Handoff

This revision applies the three clarification iterations and addresses the
[pre-planning consistency audit](../docs/audit/consistency-audit-evidence-integrity-locking-2026-12-07.md).
Recheck the scoped PUT authority, upload validation order, baseline RED and
AC-E17 fixture boundary before approving implementation planning. Retain
AC-E22 callback isolation and the browser and engine verification gates.
`/tdd-analyze` may then assess impact and test coupling before
`/tdd-plan-tasks` creates the vertical-slice plan.

Do not start implementation from this draft. No readiness score here
substitutes for the next independent quality gate, no production inventory
is marked complete, and no test/coverage/build/deployment pass is asserted.
