<?php

namespace App\Services;

use App\Constants\SystemRoles;
use App\Exceptions\UnknownCommitOutcomeException;
use App\Http\Middleware\SecureFileUploadMiddleware;
use App\Models\AuditLog;
use App\Models\EvidenceDocument;
use App\Models\PerformanceData;
use App\Models\User;
use App\Support\SakipAuthority;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class PerformanceDataUpdateService
{
    public function __construct(
        private DataValidationService $validationService,
        private EvidenceDocumentService $evidenceService,
        private SecureFileUploadMiddleware $uploadChecks,
    ) {}

    public function update(User $actor, string $performanceDataId, array $input): array
    {
        $connection = (new PerformanceData)->getConnection();
        // The service owns the outer transaction so cleanup callbacks finish
        // before the caller receives the result.
        if ($connection->transactionLevel() !== 0) {
            throw new LogicException('Performance data update requires an idle owner connection.');
        }

        $principal = Auth::user();
        if (! $principal instanceof User || ! $principal->is($actor)) {
            throw new AuthorizationException('Anda tidak berwenang mengubah data ini.');
        }

        $createdPaths = [];
        $removalPaths = [];
        $bodyCompleted = false;
        $cleanupEnabled = true;
        $cleanupStatus = 'none';

        try {
            $result = $connection->transaction(function () use ($principal, $performanceDataId, $input, $connection, &$createdPaths, &$removalPaths, &$bodyCompleted, &$cleanupEnabled, &$cleanupStatus): array {
                $record = PerformanceData::query()->lockForUpdate()->findOrFail($performanceDataId);
                if (! $principal->hasRole(SystemRoles::SUPER_ADMIN)
                    && ($principal->instansi_id === null || $principal->instansi_id !== $record->instansi_id)) {
                    throw new AuthorizationException('Anda tidak berwenang mengubah data ini.');
                }

                $gate = Gate::forUser($principal);
                $gate->authorize('view', $record);
                if (! $record->isEditable()) {
                    throw new AuthorizationException('Data terkunci; perubahan tidak diizinkan.');
                }
                $gate->authorize('update', $record);

                $validator = Validator::make($input, [
                    'actual_value' => 'required|numeric',
                    'data_source' => 'nullable|string|max:255',
                    'collection_method' => 'nullable|string|max:100',
                    'intent' => 'sometimes|required|in:save_draft,submit',
                    'collected_at' => 'sometimes|nullable|date',
                    'evidence_files' => 'nullable|array|max:10',
                    'evidence_files.*' => 'nullable|file|max:10240|mimes:pdf,doc,docx,xls,xlsx,jpg,jpeg,png',
                    'existing_files' => 'sometimes|array',
                    'existing_files.*' => 'required|uuid',
                    'existing_files_present' => ['sometimes', 'required', 'regex:/^1$/D'],
                    'notes' => 'nullable|string|max:1000',
                ]);
                // Upload checks run here, after the authority decision, so a locked
                // record answers 403 first and an editable one reports every field.
                $uploadErrors = $this->uploadErrors($input);
                if ($validator->fails() || $uploadErrors !== []) {
                    throw ValidationException::withMessages([
                        ...$validator->errors()->toArray(),
                        ...$uploadErrors,
                    ]);
                }
                $validated = $validator->validated();

                $removals = collect();
                if (array_key_exists('existing_files', $validated) || isset($validated['existing_files_present'])) {
                    $retained = array_unique(array_map('strtolower', $validated['existing_files'] ?? []));
                    $removals = $record->evidenceDocuments()->lockForUpdate()->get()
                        ->reject(fn ($document) => in_array(strtolower($document->id), $retained, true));
                    if ($removals->isNotEmpty()) {
                        if ($record->status !== 'draft' || ! SakipAuthority::allows($principal, 'sakip.admin')) {
                            throw new AuthorizationException('Anda tidak berwenang menghapus bukti ini.');
                        }
                    }
                }

                $oldValues = $record->toArray();
                $attributes = [
                    'actual_value' => $validated['actual_value'],
                    'status' => 'draft',
                    'updated_by' => $principal->id,
                ];
                foreach (['notes', 'data_source', 'collection_method', 'collected_at'] as $field) {
                    if (array_key_exists($field, $validated)) {
                        $attributes[$field] = $validated[$field];
                    }
                }
                $record->update($attributes);

                if (! empty($validated['evidence_files'])) {
                    $this->evidenceService->storePerformanceUploads(array_filter($validated['evidence_files']), $record, $createdPaths);
                }

                $operationId = (string) Str::uuid();
                foreach ($removals as $document) {
                    $cleanupStatus = $cleanupStatus === 'none' ? 'complete' : $cleanupStatus;
                    $path = $document->file_path;
                    $disk = ! $this->isSafeEvidencePath($path) || Storage::disk('local')->exists($path) ? 'local' : 'public';
                    $removalPaths[] = ['parent_id' => $record->id, 'document_id' => $document->id, 'disk' => $disk, 'path' => $path];
                    $document->delete();
                    $auditHolder = (object) ['audit' => null];
                    $connection->afterCommit(function () use ($document, $auditHolder, &$cleanupEnabled, &$cleanupStatus): void {
                        if (! $cleanupEnabled) {
                            return;
                        }
                        if ($this->cleanupEvidence($document, $auditHolder->audit) === 'pending') {
                            $cleanupStatus = 'pending';
                        }
                    });

                    $auditHolder->audit = AuditLog::create([
                        'user_id' => $principal->id,
                        'instansi_id' => $record->instansi_id,
                        'action' => 'DELETE',
                        'module' => 'SAKIP',
                        'activity' => 'evidence_removal',
                        'description' => 'Menghapus dokumen bukti',
                        'details' => [
                            'operation_id' => $operationId,
                            'performance_data_id' => $record->id,
                            'evidence_document_id' => $document->id,
                            'file_path' => $path,
                            'disk' => $disk,
                            'cleanup_status' => 'scheduled_after_commit',
                        ],
                    ]);
                }

                $validation = $this->validateResult($this->validationService->validatePerformanceData($record, ['period' => 'required|date_format:Y-m']));
                $metadata = $record->metadata ?? [];
                $collection = is_array($metadata['data_collection'] ?? null) ? $metadata['data_collection'] : [];
                $collection['validation_result'] = $validation;
                $metadata['data_collection'] = $collection;
                $updates = ['metadata' => $metadata];
                // submitted_at/submitted_by record the last submission and feed
                // ownership (PerformanceDataPolicy); only a new submit overwrites them.
                if (($validated['intent'] ?? 'save_draft') === 'submit' && $validation['is_valid'] && $validation['errors'] === []) {
                    $updates['status'] = 'submitted';
                    $updates['submitted_at'] = now();
                    $updates['submitted_by'] = $principal->id;
                }
                $record->update($updates);

                AuditLog::create([
                    'user_id' => $principal->id,
                    'instansi_id' => $record->instansi_id,
                    'action' => 'UPDATE',
                    'module' => 'SAKIP',
                    'description' => 'Memperbarui data kinerja untuk indikator: '.$record->indicator->name,
                    'old_values' => $oldValues,
                    'new_values' => $record->fresh()->toArray(),
                ]);

                $result = [
                    'record_id' => $record->id,
                    'status' => $record->status,
                    'performance_percentage' => $this->performancePercentage($record),
                    'validation_result' => $validation,
                    'cleanup_status' => 'none',
                ];
                $bodyCompleted = true;

                return $result;
            });
            // A successful outer transaction has already run after-commit callbacks.
            $result['cleanup_status'] = $cleanupStatus;

            return $result;
        } catch (\Throwable $e) {
            $cleanupEnabled = false;
            if (! $bodyCompleted) {
                foreach ($createdPaths as $path) {
                    try {
                        if (Storage::disk('local')->exists($path) && ! Storage::disk('local')->delete($path)) {
                            $this->logWarning('Evidence upload compensation failed', ['parent_id' => $performanceDataId, 'actor_id' => $principal->id, 'path' => $path]);
                        }
                    } catch (\Throwable $cleanupError) {
                        $this->logWarning('Evidence upload compensation failed', ['parent_id' => $performanceDataId, 'actor_id' => $principal->id, 'path' => $path, 'reason' => $cleanupError->getMessage()]);
                    }
                }
                foreach ($removalPaths as $removal) {
                    $this->logWarning('Evidence removal rolled back', $removal);
                }
            } else {
                $this->logWarning('Evidence update commit outcome unknown', [
                    'parent_id' => $performanceDataId,
                    'actor_id' => $principal->id,
                    'paths' => array_map(fn ($path) => ['disk' => 'local', 'path' => $path], $createdPaths),
                ]);
                throw new UnknownCommitOutcomeException('The transaction outcome is unknown.', 0, $e);
            }
            throw $e;
        }
    }

    public function performancePercentage(PerformanceData $record): ?float
    {
        $target = $record->getTarget();
        if (! $target || (float) $target->target_value == 0.0) {
            return null;
        }
        $actual = (float) $record->actual_value;
        $value = (float) $target->target_value;
        if ($value < 0) {
            return $actual < 0 ? min(200, abs($actual / $value) * 100) : 0.0;
        }

        return $actual < 0 ? 0.0 : round($actual / $value * 100, 2);
    }

    private function validateResult(array $result): array
    {
        if (! isset($result['is_valid'], $result['quality_score']) || ! is_bool($result['is_valid'])
            || (! is_int($result['quality_score']) && ! is_float($result['quality_score'])) || ! is_finite((float) $result['quality_score'])) {
            throw new \UnexpectedValueException('Malformed validation result.');
        }
        foreach (['errors', 'warnings', 'suggestions'] as $field) {
            if (! isset($result[$field]) || ! is_array($result[$field]) || ! array_is_list($result[$field])) {
                throw new \UnexpectedValueException('Malformed validation result.');
            }
            foreach ($result[$field] as $message) {
                if (! is_string($message)) {
                    throw new \UnexpectedValueException('Malformed validation result.');
                }
            }
            $result[$field] = array_map(fn ($message) => $this->localizeValidationMessage($message), $result[$field]);
        }

        return array_intersect_key($result, array_flip(['is_valid', 'errors', 'warnings', 'suggestions', 'quality_score']));
    }

    private function localizeValidationMessage(string $message): string
    {
        $messages = [
            'Data source is recommended for traceability' => 'Sumber data disarankan untuk ketertelusuran.',
            'Provide the source of this data' => 'Cantumkan sumber data ini.',
            'Collection method is recommended' => 'Metode pengumpulan disarankan.',
            'Specify how this data was collected' => 'Cantumkan metode pengumpulan data.',
            'Significant deviation from historical average' => 'Data menyimpang secara signifikan dari rata-rata sebelumnya.',
            'Verify data accuracy and provide explanation for variation' => 'Periksa keakuratan data dan jelaskan perubahannya.',
            'Unusual change from previous period' => 'Perubahan dari periode sebelumnya tidak lazim.',
            'Provide justification for significant change' => 'Berikan alasan atas perubahan yang signifikan.',
            'Data collection date is far from reporting period' => 'Tanggal pengumpulan jauh dari periode pelaporan.',
            'Ensure data collection timing is appropriate' => 'Pastikan waktu pengumpulan data sesuai.',
            'Data collection date cannot be in the future' => 'Tanggal pengumpulan tidak boleh di masa depan.',
            'Validation date cannot be before collection date' => 'Tanggal validasi tidak boleh sebelum tanggal pengumpulan.',
            'Validation date is old' => 'Tanggal validasi sudah lama.',
            'Consider re-validating data' => 'Pertimbangkan untuk memvalidasi ulang data.',
            'Count value should be an integer' => 'Nilai jumlah sebaiknya berupa bilangan bulat.',
            'Consider rounding to the nearest integer' => 'Pertimbangkan pembulatan ke bilangan bulat terdekat.',
            'System error during validation' => 'Terjadi kesalahan sistem saat validasi.',
            'The period field must match the format Y-m.' => 'Periode harus berformat tahun-bulan (YYYY-MM).',
        ];
        if (isset($messages[$message])) {
            return $messages[$message];
        }
        if (preg_match('/^(Percentage|Ratio|Count|Index) value cannot be negative$/', $message)) {
            return 'Nilai pengukuran tidak boleh negatif.';
        }
        if (preg_match('/^(Percentage|Ratio|Count|Index) value exceeds maximum of (\d+)$/', $message, $matches)) {
            return 'Nilai pengukuran melebihi batas maksimum '.$matches[2].'.';
        }
        $this->logWarning('Unrecognized validation diagnostic', ['message' => $message]);

        return 'Hasil validasi memerlukan pemeriksaan.';
    }

    public function retryEvidenceCleanup(User $actor, string $documentId): array
    {
        if ((new PerformanceData)->getConnection()->transactionLevel() !== 0) {
            throw new LogicException('Evidence cleanup requires an idle owner connection.');
        }
        $principal = Auth::user();
        if (! $principal instanceof User || ! $principal->is($actor) || ! SakipAuthority::allows($principal, 'sakip.admin')) {
            throw new AuthorizationException('Anda tidak berwenang menghapus bukti ini.');
        }
        $document = EvidenceDocument::withTrashed()->findOrFail($documentId);
        $parent = PerformanceData::withTrashed()->findOrFail($document->performance_data_id);
        if (! $principal->hasRole(SystemRoles::SUPER_ADMIN)
            && ($principal->instansi_id === null || $principal->instansi_id !== $parent->instansi_id)) {
            throw new AuthorizationException('Anda tidak berwenang menghapus bukti ini.');
        }
        if (! $document->trashed()) {
            throw new AuthorizationException('Anda tidak berwenang menghapus bukti ini.');
        }
        $audit = AuditLog::query()->where('action', 'DELETE')->where('module', 'SAKIP')
            ->where('activity', 'evidence_removal')->where('instansi_id', $parent->instansi_id)
            ->where('details->evidence_document_id', $document->id)
            ->where('details->performance_data_id', $parent->id)
            ->where('details->file_path', $document->file_path)
            ->whereIn('details->disk', ['local', 'public'])->first();
        if (! $audit) {
            throw new AuthorizationException('Anda tidak berwenang menghapus bukti ini.');
        }

        return ['evidence_document_id' => $document->id, 'outcome' => $this->cleanupEvidence($document, $audit)];
    }

    private function cleanupEvidence(EvidenceDocument $document, ?AuditLog $audit): string
    {
        $path = $document->file_path;
        $disk = $audit?->details['disk'] ?? null;
        $context = ['audit_id' => $audit?->id, 'parent_id' => $document->performance_data_id, 'document_id' => $document->id, 'disk' => $disk, 'path' => $path];
        try {
            $proof = $audit && $document->getConnection()->transactionLevel() === 0
                && EvidenceDocument::withTrashed()->whereKey($document->id)->whereNotNull('deleted_at')->where('performance_data_id', $document->performance_data_id)->where('file_path', $path)->exists()
                && AuditLog::query()->whereKey($audit->id)->where('action', 'DELETE')->where('module', 'SAKIP')->where('activity', 'evidence_removal')
                    ->where('details->evidence_document_id', $document->id)->where('details->performance_data_id', $document->performance_data_id)
                    ->where('details->file_path', $path)->where('details->disk', $disk)->exists();
            if (! $proof || ! in_array($disk, ['local', 'public'], true) || ! $this->isSafeEvidencePath($path)) {
                $reason = 'invalid proof or path';
            } elseif (EvidenceDocument::query()->where('file_path', $path)->exists()) {
                $reason = 'active reference';
            } else {
                $storage = Storage::disk($disk);
                $exists = $storage->exists($path);
                if ($exists && ! $storage->delete($path)) {
                    $reason = 'delete failed';
                } elseif (Storage::disk($disk === 'local' ? 'public' : 'local')->exists($path)) {
                    $reason = 'remaining legacy copy';
                } else {
                    return $exists ? 'deleted' : 'already_absent';
                }
            }
        } catch (\Throwable $e) {
            $reason = $e->getMessage();
        }
        $this->logWarning('Evidence cleanup pending', [...$context, 'reason' => $reason]);

        return 'pending';
    }

    private function isSafeEvidencePath(string $path): bool
    {
        return (bool) preg_match('~^evidence[_-]documents/(?!.*\\\\)(?:(?!\.{1,2}(?:/|$))[^/]+)(?:/(?:(?!\.{1,2}(?:/|$))[^/]+))*$~D', $path);
    }

    private function logWarning(string $message, array $context): void
    {
        try {
            Log::warning($message, $context);
        } catch (\Throwable) {
            // Diagnostics must not change transaction or cleanup outcomes.
        }
    }

    /**
     * Reuse the route middleware's upload checks on the submitted files. The
     * middleware logs the specific reason; the first failed file is reported
     * under its field. Non-file entries are left to the field validator.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, list<string>>
     */
    private function uploadErrors(array $input): array
    {
        $files = $input['evidence_files'] ?? [];
        $files = is_array($files) ? array_filter($files, fn ($file) => $file instanceof UploadedFile) : [];

        if ($files === []) {
            return [];
        }

        try {
            $this->uploadChecks->validateUploadedFiles(['evidence_files' => $files]);
        } catch (HttpException $e) {
            return ['evidence_files' => [$e->getMessage()]];
        }

        return [];
    }
}
