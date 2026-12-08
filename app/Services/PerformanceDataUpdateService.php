<?php

namespace App\Services;

use App\Constants\SystemRoles;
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

        try {
            return $connection->transaction(function () use ($principal, $performanceDataId, $input, $connection, &$createdPaths, &$removalPaths, &$bodyCompleted, &$cleanupEnabled): array {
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
                    'status' => 'nullable|in:draft,submitted',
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
                $status = ($validated['status'] ?? null) === 'submitted' ? 'submitted' : 'draft';
                $attributes = [
                    'actual_value' => $validated['actual_value'],
                    'status' => $status,
                    'updated_by' => $principal->id,
                ];
                foreach (['notes', 'data_source', 'collection_method'] as $field) {
                    if (array_key_exists($field, $validated)) {
                        $attributes[$field] = $validated[$field];
                    }
                }
                if ($status === 'submitted') {
                    $attributes['submitted_at'] = $record->submitted_at ?? now();
                    $attributes['submitted_by'] = $principal->id;
                }
                $record->update($attributes);

                if (! empty($validated['evidence_files'])) {
                    $this->evidenceService->storePerformanceUploads(array_filter($validated['evidence_files']), $record, $createdPaths);
                }

                $validation = $this->validationService->validatePerformanceData($record);
                if (! $validation['is_valid']) {
                    $record->update(['validation_notes' => json_encode($validation['errors'])]);
                }

                $operationId = (string) Str::uuid();
                foreach ($removals as $document) {
                    $path = $document->file_path;
                    $disk = ! $this->isSafeEvidencePath($path) || Storage::disk('local')->exists($path) ? 'local' : 'public';
                    $removalPaths[] = ['parent_id' => $record->id, 'document_id' => $document->id, 'disk' => $disk, 'path' => $path];
                    $document->delete();
                    $connection->afterCommit(function () use ($document, $path, $disk, &$cleanupEnabled): void {
                        if (! $cleanupEnabled) {
                            return;
                        }

                        if (! $this->isSafeEvidencePath($path)) {
                            $this->logWarning('Evidence cleanup pending', ['document_id' => $document->id, 'disk' => $disk, 'path' => $path, 'reason' => 'unsafe path']);

                            return;
                        }

                        try {
                            $proof = AuditLog::query()->where('action', 'DELETE')->where('activity', 'evidence_removal')
                                ->where('details->evidence_document_id', $document->id)
                                ->where('details->performance_data_id', $document->performance_data_id)
                                ->where('details->file_path', $path)->where('details->disk', $disk)->exists();
                            $activeReference = EvidenceDocument::query()->where('file_path', $path)->exists();
                            if ($proof && ! $activeReference && Storage::disk($disk)->exists($path)) {
                                if (! Storage::disk($disk)->delete($path)) {
                                    $this->logWarning('Evidence cleanup pending', ['document_id' => $document->id, 'disk' => $disk, 'path' => $path]);
                                }
                            }
                        } catch (\Throwable $e) {
                            $this->logWarning('Evidence cleanup pending', ['document_id' => $document->id, 'disk' => $disk, 'path' => $path, 'reason' => $e->getMessage()]);
                        }
                    });

                    AuditLog::create([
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

                AuditLog::create([
                    'user_id' => $principal->id,
                    'instansi_id' => $record->instansi_id,
                    'action' => 'UPDATE',
                    'module' => 'SAKIP',
                    'description' => 'Memperbarui data kinerja untuk indikator: '.$record->indicator->name,
                    'old_values' => $oldValues,
                    'new_values' => $record->fresh()->toArray(),
                ]);

                $bodyCompleted = true;

                return [
                    'record_id' => $record->id,
                    'status' => $record->status,
                    'performance_percentage' => $record->calculateAchievement(),
                    'validation_result' => $validation,
                    'cleanup_status' => 'none',
                ];
            });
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
                $this->logWarning('Evidence update commit outcome unknown', ['parent_id' => $performanceDataId, 'actor_id' => $principal->id, 'paths' => $createdPaths]);
            }
            throw $e;
        }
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
