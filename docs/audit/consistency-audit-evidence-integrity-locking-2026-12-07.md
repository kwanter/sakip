# Consistency and Traceability Audit [Review Iteration 1]

**Baseline:** `e67e5a3`, with draft specification v1.2.  
**Readiness Score:** 79/100 (raw score 82/100).  
**Status:** Below threshold at audit. Pre-planning review.

> [!NOTE]
> **REMEDIATION STATUS: RESOLVED** in specification draft v1.3. Projected
> readiness is 93/100 (38 completeness, 27 testability, 28 alignment).
> Independent review and runtime verification are pending.

**Upstream artifacts:** [PRD][prd], [Specification][spec], [Glossary][context].
A dedicated implementation plan is pending. Earlier remediation plans
provide baseline history and do not serve as this feature's execution plan.

## 1. Score Breakdown

- **Completeness (35/40):** all five features trace to acceptance criteria.
  The upload-order contract omits the current middleware and the proposed
  concurrency fixture lacks a clear scope boundary.
- **Clarity and testability (24/30):** lost-confirmation coverage has clear
  observations. The prior security RED and the concurrency counterpart need
  to be reconciled with the current checkout.
- **Alignment (23/30):** the draft keeps the agreed tenant and removal rules
  but contains stale schema and shared-policy assumptions.
- **Critical flaw veto:** applied because the draft permits inconsistent
  interpretations of authorization, test prerequisites and scope.

## 2. Traceability and Blast Radius

| PRD feature | Specification coverage | Audit result |
| --- | --- | --- |
| FEAT-001 | AC-E01/02, S1 | Upload inspection order missing. |
| FEAT-002 | AC-E03..07, S1/S2/S6 | Shared policy and schema drift. |
| FEAT-003 | AC-E08..11/18/22, S3/S4 | Commit and failure cases trace. |
| FEAT-004 | AC-E12..14/19..21, S1/S2/S5/S6 | Save/GET parity traces. |
| FEAT-005 | AC-E01..04/08..10/15/22 | Audits and denial copy trace. |

### Critical Findings

1. **Schema and PUT authority.** The [November migration][migration] added
   document `instansi_id` and `status`. Keep the parent as the authority
   for PUT. `EvidenceDocumentPolicy::delete` also serves the [standalone
   DELETE handler][standalone] and its [published regression][delete-test].
   Scope the new rule to PUT and preserve that independent behavior.
2. **Upload precedence.** [PUT][routes] runs an [upload middleware][upload]
   that may return 422 before controller authorization. Separate request
   admission from field and file validation. Require the locked PUT denial
   before the latter and test with actual route middleware.
3. **RED and concurrency baseline.** [Current PUT][update] already refuses
   locked states. Keep that regression and prove an unmet authorized update
   contract for the initial RED. [Current review][review] lacks the required
   lock/re-read protocol. AC-E17 must distinguish a qualifying test writer
   from production review endpoints and report which boundary it exercises.

### Compatibility Check During Remediation

The live edit form consumes `data.redirect`. The [update handler][update]
returns `data.id`, `data.redirect` and `data.validation_errors`. v1.3 keeps
those keys and adds the specified nullable `performance_percentage` field.
The existing upload count limit of ten files remains in the PUT contract.

## 3. Standards and Testability

- The glossary terms Bukti Terkunci, Status Dapat Edit and Cleanup Setelah
  Commit match the product decisions. No new ADR is needed.
- AC-E22's two transactions, shared runtime manager and independent observer
  retain the F-007 control. Application-wide review races, real browser
  behavior and production-engine evidence still require their own gates.
- This audit and remediation used source inspection. No application tests
  or deployment verification were performed.

## 4. Corrective Actions

- Use the current migration as the schema baseline for the technical draft.
  The historical PRD schema note does not change the approved product rules.
- Recheck draft v1.3 against the three findings before implementation planning.
- Carry the documented acceptance criteria and test boundaries into the
  dedicated plan. Track OPS-001 separately from coding readiness.

[prd]: ../prd/prd-evidence-integrity-locking.md
[spec]: ../../spec/spec-evidence-integrity-locking.md
[context]: ../../CONTEXT.md
[migration]: ../../database/migrations/2026_11_25_000001_add_instansi_id_and_status_to_evidence_documents_table.php
[standalone]: ../../app/Http/Controllers/Sakip/DataCollectionController.php#L1075
[delete-test]: ../../tests/Feature/DataCollectionImportAndValidationTest.php#L232
[routes]: ../../routes/web_sakip.php#L197
[upload]: ../../app/Http/Middleware/SecureFileUploadMiddleware.php#L117
[update]: ../../app/Http/Controllers/Sakip/DataCollectionController.php#L615
[review]: ../../app/Http/Controllers/Sakip/DataCollectionController.php#L1378
