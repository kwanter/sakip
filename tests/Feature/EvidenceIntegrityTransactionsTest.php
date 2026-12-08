<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\EvidenceDocument;
use App\Models\Instansi;
use App\Models\PerformanceData;
use App\Models\PerformanceIndicator;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Target;
use App\Models\User;
use App\Services\DataValidationService;
use App\Services\PerformanceDataUpdateService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\EvidenceIntegrityTestCase;

class EvidenceIntegrityTransactionsTest extends EvidenceIntegrityTestCase
{
    private function submissionFixture(): array
    {
        $institution = Instansi::factory()->create();
        $actor = User::factory()->create(['instansi_id' => $institution->id]);
        $actor->assignRole(Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']));
        $this->actingAs($actor);
        $indicator = PerformanceIndicator::factory()->create(['instansi_id' => $institution->id, 'measurement_type' => 'percentage']);
        $record = PerformanceData::factory()->draft()->create([
            'performance_indicator_id' => $indicator->id, 'created_by' => $actor->id,
            'submitted_by' => $actor->id, 'actual_value' => 70, 'period' => now()->format('Y-m'),
            'created_at' => now()->startOfMonth(), 'collected_at' => null,
            'data_source' => null, 'collection_method' => null, 'validation_notes' => 'Reviewer note',
            'metadata' => ['unrelated' => 'keep', 'data_collection' => ['validation_result' => ['errors' => ['old error']]]],
            'validated_at' => null, 'validated_by' => null,
        ]);

        return [$actor, $record, $indicator];
    }

    public function test_explicit_submit_uses_real_validation_and_official_annual_target(): void
    {
        [$actor, $record, $indicator] = $this->submissionFixture();
        Target::factory()->create([
            'performance_indicator_id' => $indicator->id, 'year' => (int) now()->format('Y'),
            'target_value' => 100, 'minimum_value' => 0, 'created_by' => $actor->id, 'updated_by' => $actor->id,
        ]);
        $response = $this->putJson(route('sakip.data-collection.update', $record), [
            'actual_value' => 80, 'intent' => 'submit',
            'metadata' => ['unrelated' => 'tampered', 'data_collection' => ['validation_result' => ['errors' => ['client']]]],
        ]);

        $response->assertOk();
        $this->assertSame('submitted', $record->fresh()->status);
        $this->assertNull($record->fresh()->collected_at);
        $this->assertSame('Reviewer note', $record->fresh()->validation_notes);
        $this->assertSame('keep', $record->fresh()->metadata['unrelated']);
        $this->assertSame([], $record->fresh()->metadata['data_collection']['validation_result']['errors']);
        $this->assertNotEmpty($record->fresh()->metadata['data_collection']['validation_result']['warnings']);
        $this->assertContains('Sumber data disarankan untuk ketertelusuran.', $record->fresh()->metadata['data_collection']['validation_result']['warnings']);
        $response->assertHeader('X-Performance-Data-Status', 'submitted')->assertHeader('X-Evidence-Cleanup', 'none')
            ->assertJsonPath('data.id', $record->id)->assertJsonPath('data.redirect', route('sakip.data-collection.show', $record))
            ->assertJsonPath('data.performance_percentage', 80)->assertJsonPath('data.validation_errors', []);
    }

    public function test_returned_record_saved_as_draft_keeps_the_last_submission_fields_until_the_next_submit(): void
    {
        [$actor, $record] = $this->submissionFixture();
        // A different collector submitted the version that was later returned.
        $previousSubmitter = User::factory()->create(['instansi_id' => $record->instansi_id]);
        $lastSubmission = now()->subDay()->startOfSecond();
        $record->update(['status' => 'rejected', 'submitted_at' => $lastSubmission, 'submitted_by' => $previousSubmitter->id]);

        // The fields record the last submission and feed ownership (spec 4.6,
        // PerformanceDataPolicy), so a return to draft keeps them.
        $this->putJson(route('sakip.data-collection.update', $record), [
            'actual_value' => 75, 'intent' => 'save_draft',
        ])->assertOk()->assertHeader('X-Performance-Data-Status', 'draft');

        $record->refresh();
        $this->assertSame('draft', $record->status);
        $this->assertTrue($lastSubmission->equalTo($record->submitted_at));
        $this->assertSame($previousSubmitter->id, $record->submitted_by);

        $this->putJson(route('sakip.data-collection.update', $record), [
            'actual_value' => 80, 'intent' => 'submit',
        ])->assertOk()->assertHeader('X-Performance-Data-Status', 'submitted');

        $record->refresh();
        $this->assertSame('submitted', $record->status);
        $this->assertSame($actor->id, $record->submitted_by);
        $this->assertTrue($record->submitted_at->isAfter($lastSubmission));
    }

    public function test_real_validation_error_prevents_submission_and_persists_server_errors(): void
    {
        [, $record] = $this->submissionFixture();
        $response = $this->putJson(route('sakip.data-collection.update', $record), [
            'actual_value' => 150, 'intent' => 'submit',
        ]);

        $response->assertOk()->assertHeader('X-Performance-Data-Status', 'draft');
        $this->assertSame('draft', $record->fresh()->status);
        $errors = $record->fresh()->metadata['data_collection']['validation_result']['errors'];
        $this->assertNotEmpty($errors);
        $this->assertContains('Nilai pengukuran melebihi batas maksimum 100.', $errors);
        $response->assertJsonPath('data.validation_errors', $errors);
        $this->assertSame('Reviewer note', $record->fresh()->validation_notes);
    }

    public function test_real_validator_false_validity_keeps_edit_as_draft(): void
    {
        [, $record] = $this->submissionFixture();
        $this->putJson(route('sakip.data-collection.update', $record), [
            'actual_value' => 150, 'intent' => 'submit', 'collected_at' => now()->addDay()->format('Y-m-d'),
        ])->assertOk()->assertHeader('X-Performance-Data-Status', 'draft');
        $validation = $record->fresh()->metadata['data_collection']['validation_result'];
        $this->assertFalse($validation['is_valid']);
        $this->assertCount(2, $validation['errors']);
        $this->assertContains('Tanggal pengumpulan tidak boleh di masa depan.', $validation['errors']);
    }

    public function test_legacy_period_validation_error_is_localized(): void
    {
        [, $record] = $this->submissionFixture();
        $record->update(['period' => now()->format('Y-m-d')]);
        $response = $this->putJson(route('sakip.data-collection.update', $record), [
            'actual_value' => 80, 'intent' => 'submit',
        ])->assertOk()->assertHeader('X-Performance-Data-Status', 'draft');
        $this->assertContains('Periode harus berformat tahun-bulan (YYYY-MM).', $response->json('data.validation_errors'));
    }

    #[DataProvider('legacyIntents')]
    public function test_omitted_intent_saves_draft_even_with_legacy_status(array $extra): void
    {
        [, $record] = $this->submissionFixture();
        $this->putJson(route('sakip.data-collection.update', $record), [
            'actual_value' => 80, ...$extra,
        ])->assertOk()->assertHeader('X-Performance-Data-Status', 'draft')
            ->assertJsonStructure(['data' => ['performance_percentage']])
            ->assertJsonPath('data.performance_percentage', null);
        $this->assertSame('draft', $record->fresh()->status);
    }

    public static function legacyIntents(): array
    {
        return [[[]], [['status' => 'pending']], [['status' => 'submitted']]];
    }

    #[DataProvider('missingOrZeroTargets')]
    public function test_missing_or_zero_official_target_has_null_percentage_without_blocking_submission(bool $createTarget): void
    {
        [$actor, $record, $indicator] = $this->submissionFixture();
        if ($createTarget) {
            Target::factory()->create([
                'performance_indicator_id' => $indicator->id, 'year' => (int) now()->format('Y'),
                'target_value' => 0, 'minimum_value' => 0, 'created_by' => $actor->id, 'updated_by' => $actor->id,
            ]);
        }
        $this->putJson(route('sakip.data-collection.update', $record), [
            'actual_value' => 80, 'intent' => 'submit',
        ])->assertOk()->assertHeader('X-Performance-Data-Status', 'submitted')
            ->assertJsonStructure(['data' => ['performance_percentage']])
            ->assertJsonPath('data.performance_percentage', null);
        $this->assertSame('submitted', $record->fresh()->status);
    }

    public static function missingOrZeroTargets(): array
    {
        return [[false], [true]];
    }

    public function test_collection_date_is_retained_or_cleared_only_when_requested(): void
    {
        [, $record] = $this->submissionFixture();
        $date = now()->startOfMonth()->format('Y-m-d');
        $record->update(['collected_at' => $date]);
        $this->putJson(route('sakip.data-collection.update', $record), [
            'actual_value' => 80, 'intent' => 'save_draft',
        ])->assertOk()->assertHeader('X-Performance-Data-Status', 'draft');
        $this->assertSame($date, $record->fresh()->collected_at->format('Y-m-d'));
        $this->putJson(route('sakip.data-collection.update', $record), [
            'actual_value' => 80, 'intent' => 'save_draft', 'collected_at' => null,
        ])->assertOk();
        $this->assertNull($record->fresh()->collected_at);
    }

    #[DataProvider('targetRatios')]
    public function test_official_target_projection_handles_signed_values(float $target, float $actual, float $expected): void
    {
        [$actor, $record, $indicator] = $this->submissionFixture();
        Target::factory()->create([
            'performance_indicator_id' => $indicator->id, 'year' => (int) now()->format('Y'),
            'target_value' => $target, 'minimum_value' => 0, 'created_by' => $actor->id, 'updated_by' => $actor->id,
        ]);
        $record->update(['actual_value' => $actual]);
        $this->assertSame($expected, app(PerformanceDataUpdateService::class)->performancePercentage($record->fresh()));
    }

    public static function targetRatios(): array
    {
        return [[-100, -250, 200], [-100, 20, 0], [100, -20, 0], [100, 250, 250], [60, 50, 83.33]];
    }

    public function test_invalid_intent_is_rejected_without_mutation(): void
    {
        [, $record] = $this->submissionFixture();
        $this->putJson(route('sakip.data-collection.update', $record), [
            'actual_value' => 80, 'intent' => 'approve',
        ])->assertUnprocessable()->assertJsonValidationErrors('intent');
        $this->assertSame(70.0, (float) $record->fresh()->actual_value);
        $this->assertSame(0, AuditLog::query()->whereIn('action', ['UPDATE', 'DELETE'])->count());
    }

    #[DataProvider('validationResults')]
    public function test_submission_uses_validity_and_error_cardinality(array $result, string $status): void
    {
        [, $record] = $this->submissionFixture();
        $validator = \Mockery::mock(DataValidationService::class);
        $validator->shouldReceive('validatePerformanceData')->once()->andReturn($result);
        $this->app->instance(DataValidationService::class, $validator);
        $response = $this->putJson(route('sakip.data-collection.update', $record), [
            'actual_value' => 80, 'intent' => 'submit',
        ]);
        $response->assertOk()->assertHeader('X-Performance-Data-Status', $status);
        $this->assertSame($status, $record->fresh()->status);
        $this->assertCount(count($result['errors']), $record->fresh()->metadata['data_collection']['validation_result']['errors']);
    }

    public static function validationResults(): array
    {
        return [
            [['is_valid' => false, 'errors' => [], 'warnings' => [], 'suggestions' => [], 'quality_score' => 60], 'draft'],
            [['is_valid' => true, 'errors' => ['Error'], 'warnings' => [], 'suggestions' => [], 'quality_score' => 80], 'draft'],
            [['is_valid' => true, 'errors' => [], 'warnings' => ['Warning'], 'suggestions' => [], 'quality_score' => 90], 'submitted'],
        ];
    }

    #[DataProvider('malformedValidationResults')]
    public function test_malformed_validation_rolls_back_upload_and_requested_removal(array $result): void
    {
        $disk = Storage::fake('local');
        [$actor, $record] = $this->submissionFixture();
        $originalMetadata = $record->metadata;
        $document = EvidenceDocument::forceCreate([
            'performance_data_id' => $record->id, 'file_name' => 'original.pdf',
            'file_path' => 'evidence_documents/original.pdf', 'file_type' => 'application/pdf',
            'file_size' => 14, 'uploaded_by' => $actor->id,
        ]);
        $disk->put($document->file_path, 'original bytes');
        $validator = \Mockery::mock(DataValidationService::class);
        $removedAtValidation = false;
        $validator->shouldReceive('validatePerformanceData')->once()->andReturnUsing(function () use ($document, $result, &$removedAtValidation) {
            $removedAtValidation = EvidenceDocument::withTrashed()->findOrFail($document->id)->trashed();

            return $result;
        });
        $this->app->instance(DataValidationService::class, $validator);

        $this->putJson(route('sakip.data-collection.update', $record), [
            'actual_value' => 80, 'intent' => 'submit', 'existing_files' => [],
            'evidence_files' => [UploadedFile::fake()->createWithContent('new.pdf', "%PDF-1.4\nnew\n%%EOF\n")],
        ])->assertStatus(500);
        $this->assertTrue($removedAtValidation);
        $this->assertSame(70.0, (float) $record->fresh()->actual_value);
        $this->assertSame('draft', $record->fresh()->status);
        $this->assertSame($originalMetadata, $record->fresh()->metadata);
        $this->assertDatabaseHas('evidence_documents', ['id' => $document->id, 'deleted_at' => null]);
        $this->assertSame('original bytes', $disk->get($document->file_path));
        $this->assertSame([$document->file_path], $disk->allFiles('evidence_documents'));
        $this->assertSame(0, AuditLog::query()->whereIn('action', ['UPDATE', 'DELETE'])->count());
    }

    public static function malformedValidationResults(): array
    {
        $valid = ['is_valid' => true, 'errors' => [], 'warnings' => [], 'suggestions' => [], 'quality_score' => 100];

        return [
            [array_diff_key($valid, ['warnings' => true])],
            [[...$valid, 'is_valid' => 'true']],
            [[...$valid, 'errors' => ['bad' => 'error']]],
            [[...$valid, 'warnings' => [42]]],
            [[...$valid, 'suggestions' => 'invalid']],
            [[...$valid, 'quality_score' => INF]],
        ];
    }

    public function test_lost_commit_confirmation_preserves_evidence_and_connection_reuse(): void
    {
        $disk = Storage::fake('local');
        Log::spy();
        $institution = Instansi::factory()->create();
        $actor = User::factory()->create(['instansi_id' => $institution->id]);
        $actor->assignRole(Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']));
        $this->actingAs($actor);
        $indicator = PerformanceIndicator::factory()->create(['instansi_id' => $institution->id, 'measurement_type' => 'percentage']);
        $record = PerformanceData::factory()->draft()->create([
            'performance_indicator_id' => $indicator->id, 'created_by' => $actor->id,
            'submitted_by' => $actor->id, 'actual_value' => 70, 'period' => now()->format('Y-m'),
            'validated_at' => null, 'validated_by' => null,
        ]);
        $document = EvidenceDocument::forceCreate([
            'performance_data_id' => $record->id, 'file_name' => 'original.pdf',
            'file_path' => 'evidence_documents/original.pdf', 'file_type' => 'application/pdf',
            'file_size' => 14, 'uploaded_by' => $actor->id,
        ]);
        $disk->put($document->file_path, 'original bytes');
        $deletionAttempts = [];
        $observedDisk = \Mockery::mock($disk)->makePartial();
        $observedDisk->shouldReceive('delete')->andReturnUsing(function ($path) use ($disk, &$deletionAttempts) {
            $deletionAttempts[] = $path;

            return $disk->delete($path);
        });
        Storage::set('local', $observedDisk);

        $connection = $record->getConnection();
        $this->assertSame(0, $connection->transactionLevel());
        $originalPdo = $connection->getPdo();
        $dsn = 'sqlite:'.$connection->getDatabaseName();
        $observer = new \PDO($dsn);
        $driver = new class($dsn) extends \PDO
        {
            public bool $armed = true;

            public function commit(): bool
            {
                $committed = parent::commit();
                if ($this->armed) {
                    $this->armed = false;
                    throw new \RuntimeException('Simulated lost commit confirmation');
                }

                return $committed;
            }
        };
        $driver->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $driver->exec('PRAGMA foreign_keys = ON');
        $connection->setPdo($driver);
        $manager = app('db.transactions');

        try {
            $response = $this->putJson(route('sakip.data-collection.update', $record), [
                'actual_value' => 85, 'existing_files' => [],
                'evidence_files' => [UploadedFile::fake()->createWithContent('new.pdf', "%PDF-1.4\nnew evidence\n%%EOF\n")],
            ]);
            $response->assertStatus(500)->assertJsonPath('success', false);
            $this->assertFalse($driver->armed);
            $this->assertSame(0, $connection->transactionLevel());
            $query = $observer->prepare('SELECT actual_value FROM performance_data WHERE id = ?');
            $query->execute([$record->id]);
            $this->assertSame(85.0, (float) $query->fetchColumn());
            $query = $observer->prepare('SELECT id, file_path, deleted_at FROM evidence_documents WHERE performance_data_id = ?');
            $query->execute([$record->id]);
            $rows = collect($query->fetchAll(\PDO::FETCH_ASSOC));
            $this->assertNotNull($rows->firstWhere('id', $document->id)['deleted_at']);
            $new = $rows->first(fn ($row) => $row['id'] !== $document->id);
            $this->assertNotNull($new);
            $this->assertNull($new['deleted_at']);
            $newPath = $new['file_path'];
            $this->assertSame('original bytes', $disk->get($document->file_path));
            $this->assertSame("%PDF-1.4\nnew evidence\n%%EOF\n", $disk->get($newPath));
            $this->assertSame([], $deletionAttempts);
            $query = $observer->prepare("SELECT action, COUNT(*) AS total FROM audit_logs WHERE action IN ('UPDATE', 'DELETE') GROUP BY action");
            $query->execute();
            $this->assertSame(['DELETE' => 1, 'UPDATE' => 1], collect($query->fetchAll(\PDO::FETCH_ASSOC))->mapWithKeys(fn ($row) => [$row['action'] => (int) $row['total']])->all());

            $callbacks = 0;
            $this->assertSame($manager, app('db.transactions'));
            $connection->transaction(function () use ($connection, $actor, &$callbacks): void {
                $connection->table('users')->where('id', $actor->id)->update(['name' => 'Independent marker']);
                $connection->afterCommit(function () use (&$callbacks): void {
                    $callbacks++;
                });
            });
            $query = $observer->prepare('SELECT name FROM users WHERE id = ?');
            $query->execute([$actor->id]);
            $this->assertSame('Independent marker', $query->fetchColumn());
            $this->assertSame(1, $callbacks);
            $this->assertSame($driver, $connection->getPdo());
            $this->assertSame($manager, app('db.transactions'));
            $query = $observer->prepare('SELECT COUNT(*) FROM evidence_documents WHERE performance_data_id = ?');
            $query->execute([$record->id]);
            $this->assertSame(2, (int) $query->fetchColumn());
            $query = $observer->query("SELECT COUNT(*) FROM audit_logs WHERE action IN ('UPDATE', 'DELETE')");
            $this->assertSame(2, (int) $query->fetchColumn());
            $this->assertSame([], $deletionAttempts);
            $this->assertSame('original bytes', $disk->get($document->file_path));
            $this->assertSame("%PDF-1.4\nnew evidence\n%%EOF\n", $disk->get($newPath));
            $response->assertHeaderMissing('X-Evidence-Cleanup');
            $response->assertHeaderMissing('X-Performance-Data-Status');
            $response->assertJsonPath('message', 'Hasil penyimpanan belum dapat dipastikan. Muat ulang data untuk memeriksa perubahan sebelum mencoba lagi.');
            Log::shouldHaveReceived('warning')->with('Evidence update commit outcome unknown', [
                'parent_id' => $record->id,
                'actor_id' => $actor->id,
                'paths' => [['disk' => 'local', 'path' => $newPath]],
            ])->once();
        } finally {
            $connection->setPdo($originalPdo);
        }
    }

    #[DataProvider('cleanupFailures')]
    public function test_failed_cleanup_reports_pending_and_other_removals_continue(string $failure): void
    {
        $disk = Storage::fake('local');
        Log::spy();
        $institution = Instansi::factory()->create();
        $actor = User::factory()->create(['instansi_id' => $institution->id]);
        $actor->assignRole(Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']));
        $this->actingAs($actor);
        $indicator = PerformanceIndicator::factory()->create(['instansi_id' => $institution->id, 'measurement_type' => 'percentage']);
        $record = PerformanceData::factory()->draft()->create([
            'performance_indicator_id' => $indicator->id, 'created_by' => $actor->id,
            'submitted_by' => $actor->id, 'actual_value' => 70, 'period' => now()->format('Y-m'),
            'validated_at' => null, 'validated_by' => null,
        ]);
        $attributes = [
            'performance_data_id' => $record->id, 'file_name' => 'original.pdf',
            'file_type' => 'application/pdf', 'file_size' => 14, 'uploaded_by' => $actor->id,
        ];
        $failed = EvidenceDocument::forceCreate([...$attributes, 'file_path' => 'evidence_documents/failed.pdf']);
        $other = EvidenceDocument::forceCreate([...$attributes, 'file_path' => 'evidence_documents/other.pdf']);
        $disk->put($failed->file_path, 'failed bytes');
        $disk->put($other->file_path, 'other bytes');
        $failingDisk = \Mockery::mock($disk)->makePartial();
        $failingDisk->shouldReceive('delete')->andReturnUsing(function ($path) use ($disk, $failed, $failure) {
            if ($path === $failed->file_path) {
                if ($failure === 'exception') {
                    throw new \RuntimeException('Injected delete failure');
                }

                return false;
            }

            return $disk->delete($path);
        });
        Storage::set('local', $failingDisk);

        $response = $this->putJson(route('sakip.data-collection.update', $record), [
            'actual_value' => 85, 'existing_files' => [],
        ]);

        $response->assertOk();
        $this->assertSame(85.0, (float) $record->fresh()->actual_value);
        $this->assertSoftDeleted('evidence_documents', ['id' => $failed->id]);
        $this->assertSoftDeleted('evidence_documents', ['id' => $other->id]);
        $this->assertSame('failed bytes', $disk->get($failed->file_path));
        $disk->assertMissing($other->file_path);
        $this->assertSame(2, AuditLog::query()->where('activity', 'evidence_removal')->count());
        $response->assertHeader('X-Evidence-Cleanup', 'pending');
        $audit = AuditLog::query()->where('activity', 'evidence_removal')->where('details->evidence_document_id', $failed->id)->firstOrFail();
        Log::shouldHaveReceived('warning')->with('Evidence cleanup pending', [
            'audit_id' => $audit->id,
            'parent_id' => $record->id,
            'document_id' => $failed->id,
            'disk' => 'local',
            'path' => $failed->file_path,
            'reason' => $failure === 'exception' ? 'Injected delete failure' : 'delete failed',
        ])->once();
    }

    public static function cleanupFailures(): array
    {
        return [['false'], ['exception']];
    }

    public function test_authorized_retry_is_idempotent_for_a_committed_removal(): void
    {
        $disk = Storage::fake('local');
        $institution = Instansi::factory()->create();
        $actor = User::factory()->create(['instansi_id' => $institution->id]);
        $actor->assignRole(Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']));
        $this->actingAs($actor);
        $indicator = PerformanceIndicator::factory()->create(['instansi_id' => $institution->id, 'measurement_type' => 'percentage']);
        $record = PerformanceData::factory()->draft()->create([
            'performance_indicator_id' => $indicator->id, 'created_by' => $actor->id,
            'submitted_by' => $actor->id, 'period' => now()->format('Y-m'),
            'validated_at' => null, 'validated_by' => null,
        ]);
        $document = EvidenceDocument::forceCreate([
            'performance_data_id' => $record->id, 'file_name' => 'original.pdf',
            'file_path' => 'evidence_documents/original.pdf', 'file_type' => 'application/pdf',
            'file_size' => 14, 'uploaded_by' => $actor->id,
        ]);
        $disk->put($document->file_path, 'original bytes');
        $this->putJson(route('sakip.data-collection.update', $record), [
            'actual_value' => 70,
        ])->assertOk()->assertHeader('X-Evidence-Cleanup', 'none');
        $failingDisk = \Mockery::mock($disk)->makePartial();
        $failingDisk->shouldReceive('delete')->andReturn(false);
        Storage::set('local', $failingDisk);
        $this->putJson(route('sakip.data-collection.update', $record), [
            'actual_value' => 85, 'existing_files' => [],
        ])->assertOk()->assertHeader('X-Evidence-Cleanup', 'pending');
        $this->assertSame('original bytes', $disk->get($document->file_path));
        $this->assertSoftDeleted('evidence_documents', ['id' => $document->id]);
        Storage::set('local', $disk);
        $record->update(['status' => 'submitted']);
        $record->delete();

        $service = app(PerformanceDataUpdateService::class);
        $this->assertSame(['evidence_document_id' => $document->id, 'outcome' => 'deleted'], $service->retryEvidenceCleanup($actor, $document->id));
        $disk->assertMissing($document->file_path);
        $this->assertSame(['evidence_document_id' => $document->id, 'outcome' => 'already_absent'], $service->retryEvidenceCleanup($actor, $document->id));
    }

    public function test_retry_rejects_active_unproven_and_unauthorized_documents_and_ambient_transaction(): void
    {
        $disk = Storage::fake('local');
        $institution = Instansi::factory()->create();
        $actor = User::factory()->create(['instansi_id' => $institution->id]);
        $actor->assignRole(Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']));
        $this->actingAs($actor);
        $indicator = PerformanceIndicator::factory()->create(['instansi_id' => $institution->id, 'measurement_type' => 'percentage']);
        $record = PerformanceData::factory()->draft()->create([
            'performance_indicator_id' => $indicator->id, 'created_by' => $actor->id,
            'submitted_by' => $actor->id, 'period' => now()->format('Y-m'),
            'validated_at' => null, 'validated_by' => null,
        ]);
        $document = EvidenceDocument::forceCreate([
            'performance_data_id' => $record->id, 'file_name' => 'original.pdf',
            'file_path' => 'evidence_documents/original.pdf', 'file_type' => 'application/pdf',
            'file_size' => 14, 'uploaded_by' => $actor->id,
        ]);
        $disk->put($document->file_path, 'original bytes');
        $service = app(PerformanceDataUpdateService::class);
        foreach (['active', 'unproven', 'unauthorized', 'ambient'] as $case) {
            if ($case === 'unproven') {
                $document->delete();
            }
            $caller = $case === 'unauthorized' ? User::factory()->create(['instansi_id' => $institution->id]) : $actor;
            if ($case === 'ambient') {
                DB::beginTransaction();
            }
            try {
                $service->retryEvidenceCleanup($caller, $document->id);
                $this->fail('Retry unexpectedly accepted '.$case);
            } catch (AuthorizationException|\LogicException $exception) {
                $this->assertInstanceOf($case === 'ambient' ? \LogicException::class : AuthorizationException::class, $exception);
            } finally {
                if ($case === 'ambient') {
                    DB::rollBack();
                }
            }
            $this->assertSame('original bytes', $disk->get($document->file_path));
        }
        AuditLog::create([
            'user_id' => $actor->id, 'instansi_id' => $institution->id,
            'action' => 'DELETE', 'module' => 'SAKIP', 'activity' => 'evidence_removal',
            'details' => ['evidence_document_id' => $document->id, 'performance_data_id' => $record->id,
                'file_path' => 'evidence_documents/other.pdf', 'disk' => 'local'],
        ]);
        try {
            $service->retryEvidenceCleanup($actor, $document->id);
            $this->fail('Retry unexpectedly accepted mismatched audit proof');
        } catch (AuthorizationException $exception) {
            $this->assertSame('original bytes', $disk->get($document->file_path));
        }

        $foreign = User::factory()->create(['instansi_id' => Instansi::factory()->create()->id]);
        $permission = Permission::firstOrCreate(['name' => 'sakip.admin', 'guard_name' => 'web']);
        $foreign->givePermissionTo($permission);
        $this->actingAs($foreign);
        try {
            $service->retryEvidenceCleanup($foreign, $document->id);
            $this->fail('Retry unexpectedly accepted a foreign institution');
        } catch (AuthorizationException|ModelNotFoundException $exception) {
            $this->assertSame('original bytes', $disk->get($document->file_path));
        }
    }

    public function test_legacy_copy_keeps_cleanup_pending_even_after_recorded_file_is_absent(): void
    {
        $local = Storage::fake('local');
        $public = Storage::fake('public');
        $institution = Instansi::factory()->create();
        $actor = User::factory()->create(['instansi_id' => $institution->id]);
        $actor->assignRole(Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']));
        $this->actingAs($actor);
        $indicator = PerformanceIndicator::factory()->create(['instansi_id' => $institution->id, 'measurement_type' => 'percentage']);
        $record = PerformanceData::factory()->draft()->create([
            'performance_indicator_id' => $indicator->id, 'created_by' => $actor->id,
            'submitted_by' => $actor->id, 'period' => now()->format('Y-m'),
            'validated_at' => null, 'validated_by' => null,
        ]);
        $document = EvidenceDocument::forceCreate([
            'performance_data_id' => $record->id, 'file_name' => 'shared.pdf',
            'file_path' => 'evidence_documents/shared.pdf', 'file_type' => 'application/pdf',
            'file_size' => 14, 'uploaded_by' => $actor->id,
        ]);
        $local->put($document->file_path, 'local bytes');
        $public->put($document->file_path, 'legacy bytes');
        $this->putJson(route('sakip.data-collection.update', $record), [
            'actual_value' => 85, 'existing_files' => [],
        ])->assertOk()->assertHeader('X-Evidence-Cleanup', 'pending');
        $local->assertMissing($document->file_path);
        $this->assertSame('legacy bytes', $public->get($document->file_path));
        $this->assertSame(['evidence_document_id' => $document->id, 'outcome' => 'pending'], app(PerformanceDataUpdateService::class)->retryEvidenceCleanup($actor, $document->id));
        $this->assertSame('legacy bytes', $public->get($document->file_path));

        $publicOnly = EvidenceDocument::forceCreate([
            'performance_data_id' => $record->id, 'file_name' => 'public.pdf',
            'file_path' => 'evidence_documents/public.pdf', 'file_type' => 'application/pdf',
            'file_size' => 14, 'uploaded_by' => $actor->id,
        ]);
        $public->put($publicOnly->file_path, 'public bytes');
        $this->putJson(route('sakip.data-collection.update', $record), [
            'actual_value' => 85, 'existing_files' => [],
        ])->assertOk()->assertHeader('X-Evidence-Cleanup', 'complete');
        $public->assertMissing($publicOnly->file_path);
        $audit = AuditLog::query()->where('activity', 'evidence_removal')->where('details->evidence_document_id', $publicOnly->id)->firstOrFail();
        $this->assertSame('public', $audit->details['disk']);
        $this->assertSame(['evidence_document_id' => $publicOnly->id, 'outcome' => 'already_absent'], app(PerformanceDataUpdateService::class)->retryEvidenceCleanup($actor, $publicOnly->id));
    }

    #[DataProvider('unsafePaths')]
    public function test_unsafe_recorded_path_is_not_used_for_cleanup(string $unsafePath): void
    {
        $disk = Storage::fake('local');
        $institution = Instansi::factory()->create();
        $actor = User::factory()->create(['instansi_id' => $institution->id]);
        $actor->assignRole(Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']));
        $this->actingAs($actor);
        $indicator = PerformanceIndicator::factory()->create(['instansi_id' => $institution->id, 'measurement_type' => 'percentage']);
        $record = PerformanceData::factory()->draft()->create([
            'performance_indicator_id' => $indicator->id, 'created_by' => $actor->id,
            'submitted_by' => $actor->id, 'period' => now()->format('Y-m'),
            'validated_at' => null, 'validated_by' => null,
        ]);
        $document = EvidenceDocument::forceCreate([
            'performance_data_id' => $record->id, 'file_name' => 'original.pdf',
            'file_path' => $unsafePath, 'file_type' => 'application/pdf',
            'file_size' => 14, 'uploaded_by' => $actor->id,
        ]);
        $disk->put('outside.pdf', 'sentinel');

        $this->putJson(route('sakip.data-collection.update', $record), [
            'actual_value' => 85, 'existing_files' => [],
        ])->assertOk();

        $this->assertSoftDeleted('evidence_documents', ['id' => $document->id]);
        $this->assertSame('sentinel', $disk->get('outside.pdf'));
        $this->assertSame(['evidence_document_id' => $document->id, 'outcome' => 'pending'], app(PerformanceDataUpdateService::class)->retryEvidenceCleanup($actor, $document->id));
        $this->assertSame('sentinel', $disk->get('outside.pdf'));
    }

    public static function unsafePaths(): array
    {
        return [
            ['evidence_documents/../../outside.pdf'],
            ['evidence_documents/a/../outside.pdf'],
            ['evidence_documents/..'],
            ['evidence_documents/.'],
            ['evidence_documents\\outside.pdf'],
            ['/evidence_documents/outside.pdf'],
        ];
    }

    public function test_removal_preserves_bytes_referenced_by_another_active_document(): void
    {
        $disk = Storage::fake('local');
        $institution = Instansi::factory()->create();
        $actor = User::factory()->create(['instansi_id' => $institution->id]);
        $actor->assignRole(Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']));
        $this->actingAs($actor);
        $indicator = PerformanceIndicator::factory()->create(['instansi_id' => $institution->id, 'measurement_type' => 'percentage']);
        $record = PerformanceData::factory()->draft()->create([
            'performance_indicator_id' => $indicator->id, 'created_by' => $actor->id,
            'submitted_by' => $actor->id, 'period' => now()->format('Y-m'),
            'validated_at' => null, 'validated_by' => null,
        ]);
        $attributes = [
            'performance_data_id' => $record->id, 'file_name' => 'shared.pdf',
            'file_path' => 'evidence_documents/shared.pdf', 'file_type' => 'application/pdf',
            'file_size' => 14, 'uploaded_by' => $actor->id,
        ];
        $removed = EvidenceDocument::forceCreate($attributes);
        $retained = EvidenceDocument::forceCreate($attributes);
        $disk->put($removed->file_path, 'shared bytes');

        $this->putJson(route('sakip.data-collection.update', $record), [
            'actual_value' => 85, 'existing_files' => [$retained->id],
        ])->assertOk()->assertHeader('X-Evidence-Cleanup', 'pending');

        $this->assertSoftDeleted('evidence_documents', ['id' => $removed->id]);
        $this->assertDatabaseHas('evidence_documents', ['id' => $retained->id, 'deleted_at' => null]);
        $this->assertSame('shared bytes', $disk->get($removed->file_path));
        $this->assertSame(['evidence_document_id' => $removed->id, 'outcome' => 'pending'], app(PerformanceDataUpdateService::class)->retryEvidenceCleanup($actor, $removed->id));
        $this->assertSame('shared bytes', $disk->get($removed->file_path));
    }

    public function test_partial_upload_failure_compensates_only_the_new_file(): void
    {
        $disk = Storage::fake('local');
        $institution = Instansi::factory()->create();
        $actor = User::factory()->create(['instansi_id' => $institution->id]);
        $actor->assignRole(Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']));
        $this->actingAs($actor);
        $indicator = PerformanceIndicator::factory()->create(['instansi_id' => $institution->id, 'measurement_type' => 'percentage']);
        $record = PerformanceData::factory()->draft()->create([
            'performance_indicator_id' => $indicator->id, 'created_by' => $actor->id,
            'submitted_by' => $actor->id, 'period' => now()->format('Y-m'),
            'actual_value' => 70, 'validated_at' => null, 'validated_by' => null,
        ]);
        $document = EvidenceDocument::forceCreate([
            'performance_data_id' => $record->id, 'file_name' => 'original.pdf',
            'file_path' => 'evidence_documents/original.pdf', 'file_type' => 'application/pdf',
            'file_size' => 14, 'uploaded_by' => $actor->id,
        ]);
        $disk->put($document->file_path, 'original bytes');
        $attempts = 0;
        $failingDisk = \Mockery::mock($disk)->makePartial();
        $failingDisk->shouldReceive('putFileAs')->andReturnUsing(function (...$arguments) use ($disk, &$attempts) {
            return ++$attempts === 1 ? $disk->putFileAs(...$arguments) : false;
        });
        Storage::set('local', $failingDisk);

        $this->putJson(route('sakip.data-collection.update', $record), [
            'actual_value' => 85, 'existing_files' => [],
            'evidence_files' => [
                UploadedFile::fake()->createWithContent('one.pdf', "%PDF-1.4\none\n%%EOF\n"),
                UploadedFile::fake()->createWithContent('two.pdf', "%PDF-1.4\ntwo\n%%EOF\n"),
            ],
        ])->assertStatus(500);

        $this->assertSame(2, $attempts);
        $this->assertSame(70.0, (float) $record->fresh()->actual_value);
        $this->assertDatabaseHas('evidence_documents', ['id' => $document->id, 'deleted_at' => null]);
        $this->assertSame('original bytes', $disk->get($document->file_path));
        $this->assertSame([$document->file_path], $disk->allFiles('evidence_documents'));
    }

    public function test_logging_failure_does_not_turn_a_committed_removal_into_an_exception(): void
    {
        $disk = Storage::fake('local');
        $institution = Instansi::factory()->create();
        $actor = User::factory()->create(['instansi_id' => $institution->id]);
        $actor->assignRole(Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']));
        $this->actingAs($actor);
        $indicator = PerformanceIndicator::factory()->create(['instansi_id' => $institution->id, 'measurement_type' => 'percentage']);
        $record = PerformanceData::factory()->draft()->create([
            'performance_indicator_id' => $indicator->id, 'created_by' => $actor->id,
            'submitted_by' => $actor->id, 'period' => now()->format('Y-m'),
            'validated_at' => null, 'validated_by' => null,
        ]);
        $document = EvidenceDocument::forceCreate([
            'performance_data_id' => $record->id, 'file_name' => 'original.pdf',
            'file_path' => 'evidence_documents/original.pdf', 'file_type' => 'application/pdf',
            'file_size' => 14, 'uploaded_by' => $actor->id,
        ]);
        $disk->put($document->file_path, 'original bytes');
        $failingDisk = \Mockery::mock($disk)->makePartial();
        $failingDisk->shouldReceive('delete')->andReturn(false);
        Storage::set('local', $failingDisk);
        Log::shouldReceive('warning')->andThrow(new \RuntimeException('Logger unavailable'));

        $result = app(PerformanceDataUpdateService::class)->update($actor, $record->id, [
            'actual_value' => 85, 'existing_files' => [],
        ]);

        $this->assertSame('pending', $result['cleanup_status']);
        $this->assertSoftDeleted('evidence_documents', ['id' => $document->id]);
        $this->assertSame('original bytes', $disk->get($document->file_path));
    }

    public function test_audit_failure_rolls_back_removal_and_compensates_new_upload(): void
    {
        $disk = Storage::fake('local');
        Log::spy();
        $institution = Instansi::factory()->create();
        $actor = User::factory()->create(['instansi_id' => $institution->id]);
        $actor->assignRole(Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']));
        $this->actingAs($actor);
        $indicator = PerformanceIndicator::factory()->create([
            'instansi_id' => $institution->id,
            'measurement_type' => 'percentage',
        ]);
        $record = PerformanceData::factory()->draft()->create([
            'performance_indicator_id' => $indicator->id,
            'created_by' => $actor->id,
            'submitted_by' => $actor->id,
            'actual_value' => 70,
            'period' => now()->format('Y-m'),
            'notes' => 'Original notes',
            'validated_at' => null,
            'validated_by' => null,
        ]);
        $document = EvidenceDocument::forceCreate([
            'performance_data_id' => $record->id,
            'file_name' => 'original.pdf',
            'file_path' => 'evidence_documents/'.$record->id.'/original.pdf',
            'file_type' => 'application/pdf',
            'file_size' => 14,
            'uploaded_by' => $actor->id,
        ]);
        $this->assertTrue($disk->put($document->file_path, 'original bytes'));
        $auditEvent = 'eloquent.creating: '.AuditLog::class;
        $callbacksAtFailure = null;
        Event::listen($auditEvent, function (AuditLog $audit) use (&$callbacksAtFailure): void {
            if ($audit->action === 'DELETE') {
                $transaction = app('db.transactions')->getPendingTransactions()->last();
                $callbacksAtFailure = $transaction === null ? 0 : count($transaction->getCallbacks());
                throw new \RuntimeException('Injected removal audit failure');
            }
        });

        $pdf = UploadedFile::fake()->createWithContent('new.pdf', "%PDF-1.4\nnew evidence\n%%EOF\n");
        try {
            $response = $this->putJson(route('sakip.data-collection.update', $record), [
                'actual_value' => 85,
                'notes' => 'Changed notes',
                'existing_files' => [],
                'evidence_files' => [$pdf],
            ]);
        } finally {
            Event::forget($auditEvent);
        }

        $response->assertStatus(500);
        $this->assertGreaterThan(0, $callbacksAtFailure);
        $this->assertSame(0, $record->getConnection()->transactionLevel());
        $this->assertSame(70.0, (float) $record->fresh()->actual_value);
        $this->assertSame('Original notes', $record->fresh()->notes);
        $this->assertSame('draft', $record->fresh()->status);
        $this->assertDatabaseHas('evidence_documents', ['id' => $document->id, 'deleted_at' => null]);
        $this->assertSame('original bytes', $disk->get($document->file_path));
        $this->assertCount(1, EvidenceDocument::query()->where('performance_data_id', $record->id)->get());
        $this->assertSame([$document->file_path], $disk->allFiles('evidence_documents'));
        $this->assertFalse(AuditLog::query()->whereIn('action', ['UPDATE', 'DELETE'])->exists());
        DB::transaction(fn () => DB::table('performance_data')->where('id', $record->id)->update(['notes' => 'Later transaction']));
        $this->assertSame('original bytes', $disk->get($document->file_path));
        Log::shouldHaveReceived('warning')->with('Evidence removal rolled back', [
            'parent_id' => $record->id,
            'document_id' => $document->id,
            'disk' => 'local',
            'path' => $document->file_path,
        ])->once();
    }

    public function test_authorized_removal_preserves_bytes_until_the_outer_commit(): void
    {
        $disk = Storage::fake('local');
        $institution = Instansi::factory()->create();
        $actor = User::factory()->create(['instansi_id' => $institution->id]);
        $actor->assignRole(Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']));
        $this->actingAs($actor);

        $indicator = PerformanceIndicator::factory()->create([
            'instansi_id' => $institution->id,
            'measurement_type' => 'percentage',
        ]);
        $record = PerformanceData::factory()->draft()->create([
            'performance_indicator_id' => $indicator->id,
            'created_by' => $actor->id,
            'submitted_by' => $actor->id,
            'actual_value' => 70,
            'period' => now()->format('Y-m'),
            'validated_at' => null,
            'validated_by' => null,
        ]);

        $retained = EvidenceDocument::forceCreate([
            'performance_data_id' => $record->id,
            'file_name' => 'retained.pdf',
            'file_path' => 'evidence_documents/'.$record->id.'/retained.pdf',
            'file_type' => 'application/pdf',
            'file_size' => 14,
            'uploaded_by' => $actor->id,
        ]);
        $removed = EvidenceDocument::forceCreate([
            'performance_data_id' => $record->id,
            'file_name' => 'removed.pdf',
            'file_path' => 'evidence_documents/'.$record->id.'/removed.pdf',
            'file_type' => 'application/pdf',
            'file_size' => 13,
            'uploaded_by' => $actor->id,
        ]);
        $this->assertTrue($disk->put($retained->file_path, 'retained bytes'));
        $this->assertTrue($disk->put($removed->file_path, 'removed bytes'));
        DB::table('evidence_documents')->where('id', $removed->id)->update(['status' => 'validated']);
        $this->assertSame('validated', $removed->fresh()->status);
        $this->assertSame('draft', $record->fresh()->status);

        $observed = [];
        Event::listen(TransactionCommitting::class, function (TransactionCommitting $event) use (&$observed, $disk, $retained, $removed): void {
            if ($event->connectionName === DB::getDefaultConnection()) {
                $observed[] = [
                    'level' => $event->connection->transactionLevel(),
                    'retained' => $disk->get($retained->file_path),
                    'removed' => $disk->get($removed->file_path),
                ];
            }
        });

        try {
            $this->assertSame(0, $record->getConnection()->transactionLevel());
            $response = $this->putJson(route('sakip.data-collection.update', $record), [
                'actual_value' => 85,
                'existing_files' => [$retained->id],
            ]);
        } finally {
            Event::forget(TransactionCommitting::class);
        }

        $response->assertOk()->assertJsonPath('success', true)->assertHeader('X-Evidence-Cleanup', 'complete');
        $this->assertSame([[
            'level' => 1,
            'retained' => 'retained bytes',
            'removed' => 'removed bytes',
        ]], $observed);
        $this->assertSame('retained bytes', $disk->get($retained->file_path));
        $disk->assertMissing($removed->file_path);
        $this->assertDatabaseHas('evidence_documents', [
            'id' => $retained->id,
            'deleted_at' => null,
        ]);
        $this->assertSoftDeleted('evidence_documents', ['id' => $removed->id]);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $actor->id,
            'instansi_id' => $institution->id,
            'action' => 'DELETE',
            'activity' => 'evidence_removal',
        ]);
        $this->assertSame(1, AuditLog::query()->where('action', 'UPDATE')->count());
    }
}
