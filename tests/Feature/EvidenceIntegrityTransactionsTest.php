<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\EvidenceDocument;
use App\Models\Instansi;
use App\Models\PerformanceData;
use App\Models\PerformanceIndicator;
use App\Models\Role;
use App\Models\User;
use App\Services\PerformanceDataUpdateService;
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
        ])->assertOk();

        $this->assertSoftDeleted('evidence_documents', ['id' => $removed->id]);
        $this->assertDatabaseHas('evidence_documents', ['id' => $retained->id, 'deleted_at' => null]);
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

        app(PerformanceDataUpdateService::class)->update($actor, $record->id, [
            'actual_value' => 85, 'existing_files' => [],
        ]);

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

        $response->assertOk()->assertJsonPath('success', true);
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
