# TDD Clarification Report [Review Iteration 3]

**Target Document:** [Evidence Integrity Locking draft v1.1][spec]  
**Date:** 2026-12-07  
**Readiness Score:** 79/100 (raw score 90/100)  
**Status:** Below threshold (<80); product owner chose REFINE.

> [!NOTE]
> **REMEDIATION STATUS: RESOLVED** in draft v1.2. Section 4.5 defines the
> per-attempt cleanup guard. AC-E22 and Section 6.3 require connection reuse
> and a positive control for the later transaction's callback. Projected
> readiness is 93/100 (38 completeness, 27 testability, 28 alignment).
> Independent clarification and runtime verification remain pending.

- **Completeness (37/40):** AC-E22 now covers real commit with lost
  confirmation. It lacks a subsequent transaction on the reused connection.
- **Clarity and testability (25/30):** the immediate result is observable.
  The lifetime of the pending cleanup callback needs an explicit assertion.
- **Alignment and constraints (28/30):** the prior owner decisions and
  permission limits are reflected in v1.1. The recovery boundary needs the
  reuse case below to enforce the agreed preservation rule.
- **Critical flaw veto:** triggered by F-007. The current case could pass
  while a later, unrelated commit can still run the earlier callback.

## 1. Critical Findings

### F-007 — A later commit can process an earlier cleanup callback

**Requirement:** Section 4.5 and AC-E22 preserve evidence and prohibit
automatic cleanup after an unknown commit outcome. Section 6.3 currently
observes the files immediately after the failed HTTP response.

**Source evidence:** Laravel's [commit exception handler][handler] adjusts
the connection transaction level and rethrows. It does not clear pending
callbacks on this path. The [runtime transaction manager][manager] selects
pending transactions by connection name and level on a subsequent commit.
With the same runtime manager, the earlier callback can therefore become
eligible for processing. This finding is from source inspection.

## 2. Resolved Items and Pre-Agreed Boundaries

The product owner chose **REFINE**. The pre-agreed boundary remains the HTTP
update route and the real owner connection (S1/S4). The approved driver
instrumentation still executes a real commit before surfacing the simulated
loss of confirmation. Extend the AC-E22 observation window as follows:

1. Keep the immediate HTTP 500, diagnostics, byte preservation and independent
   database assertions from AC-E22.
2. Remove the one-use fault trigger while retaining the same owner connection
   and runtime transaction manager. Commit a distinct, unrelated transaction
   on that connection and prove its own database effect and callback execute.
3. After that commit, assert verbatim bytes for both the earlier original
   evidence and the earlier new upload. Assert the earlier attempt produced
   no physical cleanup, compensation or replay during the later transaction.
4. Keep the existing authorized cleanup retry boundary in Section 4.5. Any
   later deletion must satisfy its own committed-removal proof and guards.

The reuse case and positive control exercise the real transaction manager.
Rebuilding it between the two commits would remove the state this case must
observe.

## 3. Assumptions, Auto-Resolved Items and Scope

- No decisions were auto-resolved. The callback disposition is a required
  behavior. The specification author will define how it is enforced.
- This review adds no deletion authority or automatic recovery workflow.
- Browser and production-engine verification remain pending. No application
  or integration test executed during this review.

## 4. Next Gate

Apply F-007 to Sections 4.5 and 6.3, AC-E22 and the S1/S4 test contract via
`/tdd-spec`. Reassess the revised draft before implementation planning.

[spec]: ../../spec/spec-evidence-integrity-locking.md
[handler]: ../../vendor/laravel/framework/src/Illuminate/Database/Concerns/ManagesTransactions.php
[manager]: ../../vendor/laravel/framework/src/Illuminate/Database/DatabaseTransactionsManager.php
