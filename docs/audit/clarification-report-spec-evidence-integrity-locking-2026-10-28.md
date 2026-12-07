# TDD Clarification Report [Review Iteration 1]

**Target Document:** `spec/spec-evidence-integrity-locking.md` v1.0
**Date:** 2026-10-28
**Readiness Score:** 79/100
**Status:** Below Threshold (<80)
**Mode:** Read-only source inspection and explicit owner decisions

**Score Breakdown (Quality Gate Rubric):**

- **Completeness (35/40):** the main workflow, authority, storage and
  acceptance boundaries are present. Unknown-commit upload verification and
  rollback diagnostics are not fully carried into the test contract.
- **Clarity and Testability (24/30):** six decisions are now explicit in this
  report, but the unchanged Spec still contains pending assumptions and
  incomplete failure oracles.
- **Alignment and Constraints (26/30):** the four prior PRD decisions and
  no-migration constraints remain intact. Apply the newly confirmed Target
  and failure outcomes and restore the PRD rollback-diagnostic requirement.
- **Raw weighted score:** 85/100.
- **Critical Flaw Veto:** Triggered; final score capped at 79. The promised
  preservation of new uploads on an unknown commit outcome has no agreed,
  reproducible fault seam compatible with the current mocking constraints.

The interview is complete. This score evaluates the unchanged on-disk Spec,
not a hypothetical revision. No source, Spec, test or memory file was
modified during clarification. No terminal command or application test ran.

## 1. Critical Findings (Untestable Blockers)

### F-001: Unknown-commit promise lacks its required oracle and fault seam

- **Requirement / Section:** Spec Section 4.5, lines 455-458, requires
  preservation of new bytes when the commit outcome is unknown. AC-E18,
  lines 633-634, only names original evidence.
- **Testability Gap:** there is no specified injection that distinguishes
  committed-but-unacknowledged state from confirmed rollback while retaining
  real commit behavior. Section 6.2 prohibits transaction-manager mocking;
  an unrelated pre-commit failure cannot prove this guarantee.
- **Required correction:** cover original and newly uploaded sentinel bytes,
  the possibly committed association/audit, diagnosis and absence of unsafe
  compensation. Define a permitted reproducible fault boundary, or explicitly
  disclose an unqualified guarantee rather than claiming a passing oracle.
- **Proposed Seam:** S2/S4 through the public update service and an actual
  owner connection. An audit-creation exception proves rollback only; it
  does not prove an unknown commit outcome.

## 2. Resolved Items and Pre-Agreed Boundaries

The following choices were made explicitly by the product owner in this chat.
They are not inferred from source or auto-resolved under a PROCEED override.

### A-003 and D-006: Official Target and missing/zero boundary

- **Original Ambiguity:** request `target_value` could change the save
  response while GET used the annual Target.
- **Resolution:** only the official annual Target supplies the denominator.
  Legacy request `target_value` cannot affect the calculation.
- **Boundary:** absent or zero official Target produces a null percentage,
  displayed as a dash on both save-result and GET surfaces. This adds no
  submission precondition and changes no annual Target record.
- **Required correction (F-006):** remove the response-only override and
  replace the contradictory null/zero helper rule. Declare a shared
  response/read projection, including `number|null` in the service/response
  contract. Retain the existing JSON keys.
- **Target Seam:** S1/S5, comparing a save response with a fresh authorized
  GET for the same persisted record. Include a conflicting legacy request
  target and absent/zero annual Target fixtures.
- **Counterevidence:** `Target::getAchievementPercentage` returns zero for a
  zero target, the controller helper can return 100, and
  `PerformanceData::calculateAchievement` returns null for absent/zero
  target. Source selection alone does not establish consistent edge results.

### A-001: Missing intent is a draft save

- **Original Ambiguity:** omit intent safely or reject a legacy request.
- **Resolution:** missing `intent` means `save_draft`.
  Legacy `status=pending` cannot trigger submission.
- **Required correction (F-005):** mark A-001 confirmed and add an explicit
  omitted-intent plus legacy-status acceptance case. Unknown explicit intent
  remains 422 after authorization/status checks.
- **Target Seam:** S1, asserting persisted draft status and no automatic
  submission for omitted intent with and without legacy status.

### A-002: The service owns the outer transaction

- **Original Ambiguity:** accept a caller-owned transaction or reject nesting.
- **Resolution:** reject an active owner-connection transaction before effects;
  the update service must own the outermost transaction.
- **Required correction:** mark the assumption confirmed. Preserve the same
  level-zero requirement on controlled retry so uncommitted audit/soft-delete
  rows cannot be mistaken for removal proof.
- **Target Seam:** S2/S3/S4, verifying rejection and unchanged rows/bytes/audits
  when a caller has already begun a transaction.

### D-004: A malformed validator result aborts the edit

- **Original Ambiguity:** missing keys/wrong field types only had a
  no-submission rule, without a complete persistence/response contract.
- **Resolution:** roll back the entire edit with HTTP 500. Original scalar
  data, status, evidence association and bytes remain intact.
- **Required correction (F-003):** define malformed-result structure checks,
  response, rollback and audit assertions; compensate only this attempt's
  new uploads after confirmed rollback. Do not store the malformed result.
- **Target Seam:** S2/S4 with a permitted validator-contract double,
  supplemented by the mandatory real-validator regressions.
- **Important distinction:** the current facade catches exceptions and returns
  a well-formed false result with a system-error message. This decision
  concerns malformed structure; it does not silently redefine every
  well-formed domain-negative result as HTTP 500.

### D-005: A remaining legacy copy means pending cleanup

- **Original Ambiguity:** selected-disk cleanup could be described as complete
  while a second legacy copy remained.
- **Resolution:** the cleanup remains `pending` until that legacy condition
  is resolved by an authorized operator.
- **Required correction (F-004):** apply pending precedence to service outcomes,
  the HTTP cleanup header, retry and presentation assertions, including when
  the recorded disk file is already absent. Do not silently expand deletion
  authority to the other disk.
- **Target Seam:** S3/S4 and HTTP response, using local/public copies with the
  same recorded relative path and asserting the remaining bytes.

### F-002: Preserve the upstream rollback-diagnostic requirement

- **Original Ambiguity:** PRD US-003 requires a logged removed-file path on
  rollback, while the Spec explicitly requires compensation-path diagnostics
  only when compensation itself fails.
- **Resolution and Boundary:** this is an existing upstream obligation, not
  a new owner choice. The author must carry it into the rollback contract
  and AC-E09, including when new-upload compensation succeeds.
- **Target Seam:** S2/S4, audit-creation failure after callback registration;
  assert old rows/bytes, no success audit, cancelled callbacks and the
  diagnostic record containing parent/document/path.

## 3. Assumed, Auto-Resolved or Out of Scope

- No PROCEED override was used and no unresolved behavior was auto-resolved.
- The four prior PRD choices remain: no collector removal of old evidence,
  separate save/submit, true validity plus empty errors, and all-actor lock.
- OPS-001 remains unverified: deployed collector inventory and rollout owner
  require host evidence. No production access or inventory completion is
  implied.
- No aggregate upload limit, new permission, schema, queue, unlock workflow,
  separate DELETE-path repair or automatic retry guarantee is introduced.
- Real browser and production-engine evidence remain future verification
  obligations. No SQLite-only concurrency qualification is claimed.

## 4. Next Steps

1. Invoke `/tdd-spec` to apply the six confirmed decisions and F-001..006
   through surgical changes to the existing draft.
2. Keep implementation and test execution deferred. Do not proceed to an
   implementation plan while the current Spec remains below threshold.
3. Re-run the clarification gate on the revised artifact, prioritizing the
   unknown-commit fault seam and its new-upload-byte oracle.
4. No domain term or hard-to-reverse architectural decision was introduced;
   no CONTEXT or ADR change is required by this report.

## Source Evidence

- [Target Spec](../../spec/spec-evidence-integrity-locking.md), lines 54-75,
  321-375, 395-403, 449-508, 605-634 and 664-710.
- [PRD v1.1](../prd/prd-evidence-integrity-locking.md), lines 370-381:
  rollback diagnostic and post-commit failure requirements.
- [Validation facade](../../app/Services/DataValidationService.php),
  lines 54-69: current well-formed system-failure result.
- [PerformanceData](../../app/Models/PerformanceData.php), lines 235-256:
  annual Target resolver and null achievement boundary.
- [Target](../../app/Models/Target.php), lines 139-145: existing ratio oracle.
- [Controller](../../app/Http/Controllers/Sakip/DataCollectionController.php),
  lines 585-599 and 1032-1066: legacy request target and helper behavior.
- [Laravel transaction implementation](../../vendor/laravel/framework/src/Illuminate/Database/Concerns/ManagesTransactions.php),
  lines 49-74 and 232-250: commit/callback order and commit-exception path.

**Handoff boundary:** the Spec remains unchanged. This report records owner
decisions and required corrections; implementation approval remains deferred.
