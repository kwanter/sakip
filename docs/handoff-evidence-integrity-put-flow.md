# Handoff: the complete PUT flow for performance data

Phase 1 of `plan/plan-evidence-integrity-locking.md` v1.1 (tickets 001 to 009,
spec v1.3). This note hands over one update protocol, its audit records and the
failure outcomes the tests pin.

## The protocol

`PUT sakip/data-collection/{performanceData}` (`routes/web_sakip.php`,
middleware `auth`, `verified`, `throttle.upload`) is handled by
`DataCollectionController::update()`, which delegates everything to
`PerformanceDataUpdateService::update()`. The service owns the only transaction
and runs, in this order:

1. Refuse an ambient transaction on the owner connection (transaction level
   must be zero).
2. Require the authenticated principal and the tenant, status, view and update
   authority from the policies.
3. Lock the parent with `lockForUpdate()`, re-read it, and refuse a locked
   record with `Data terkunci; perubahan tidak diizinkan.` before any field is
   inspected.
4. Validate the input: `actual_value`, `data_source`, `collection_method`,
   `collected_at` (optional), `intent` (`save_draft` or `submit`), `notes`, the
   multipart marker `existing_files_present`, the retained `existing_files[]`
   list and `evidence_files[]` uploads. Upload checks run here, after the
   authority decision, and report under the `evidence_files` key.
5. Lock the evidence rows only when the request carries the retained list or
   the marker. Removing a retained document needs a draft parent and
   `sakip.admin`; the legacy `delete_evidence[]` field is ignored.
6. Store new uploads, apply the scalar changes, and persist the real validator
   result. `intent=submit` sets `submitted` only when that result is valid;
   otherwise the record stays a draft and the errors travel in the response.
   `submitted_at` and `submitted_by` record the last submission and stay on a
   return to draft. Omitted notes and reviewer notes are preserved.
7. Write the audit records, commit, then delete the bytes of removed documents
   after the commit. A failed byte removal leaves a retryable record and
   reports `X-Evidence-Cleanup: pending`.

The response carries `success`, `message`, `data.id`, `data.redirect`,
`data.validation_errors`, `data.performance_percentage` (nullable) and the
headers `X-Performance-Data-Status` and `X-Evidence-Cleanup` (`none`,
`complete`, `pending`). The edit form
(`resources/views/sakip/data-collection/edit.blade.php`) sends this contract
and consumes these headers.

## Audit records

- **Record update:** `action=UPDATE`, `module=SAKIP`, `old_values`,
  `new_values`. Written on every successful scalar save, before the commit.
- **Evidence removal:** `action=DELETE`, `module=SAKIP`,
  `activity=evidence_removal`, `details` with `operation_id`,
  `performance_data_id`, `evidence_document_id`, `file_path` and `disk`.
  Written for each authorized removal, inside the same transaction, before the
  commit.

A committed removal audit plus the soft-deleted row is the only proof that
authorizes `retryEvidenceCleanup()`. That method is an operator/service seam:
no route, queue or schedule calls it.

## Failure outcomes

- **Locked record or stale instance**, including after waiting for a competing
  writer: 403 `Data terkunci; perubahan tidak diizinkan.`, nothing written.
  Pinned by `ValidatedEvidenceIntegrityTest`, `PerformanceDataLockTest` and
  `EvidenceIntegrityOrderingTest`.
- **Foreign institution or non-owner:** 403
  `Anda tidak berwenang mengubah data ini.`. Pinned by
  `ValidatedEvidenceIntegrityTest`.
- **Removal without deletion authority:** 403
  `Anda tidak berwenang menghapus bukti ini.`. Pinned by
  `EvidenceIntegrityTransactionsTest`.
- **Invalid field or rejected upload on an editable record:** 422
  `Validasi gagal.`, field-keyed errors. Pinned by
  `ValidatedEvidenceIntegrityTest`.
- **Real validator rejects a submit:** 200, status stays `draft`,
  `data.validation_errors` lists the localized errors. Pinned by
  `EvidenceIntegrityTransactionsTest`.
- **Commit confirmation lost:** 500 `Hasil penyimpanan belum dapat dipastikan.
  Muat ulang data untuk memeriksa perubahan sebelum mencoba lagi.`, bytes
  preserved, cleanup callbacks disabled. Pinned by
  `EvidenceIntegrityTransactionsTest`.
- **Byte removal fails after the commit:** 200 with
  `X-Evidence-Cleanup: pending`, other removals continue. Pinned by
  `EvidenceIntegrityTransactionsTest`.
- **Ambient transaction on the owner connection:** 500, the service refuses
  before any effect and never closes the caller's transaction. Pinned by
  `ValidatedEvidenceIntegrityTest` and `HeavyRouteGuardTest`.

## Ordering

The qualification on MySQL 8.0
(`tests/Concurrency/EvidenceIntegrityOrderingTest.php`) shows both lock
orderings: a writer that locks the parent first makes the PUT wait and then
refuse, and a PUT that locks first commits completely before a later writer
re-reads the parent and evidence under its own lock. The review endpoints do
not follow this locking contract and remain unqualified.
