<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\EvidenceDocument;
use App\Models\Instansi;
use App\Models\PerformanceData;
use App\Models\PerformanceIndicator;
use App\Models\Permission;
use App\Models\User;
use App\Services\PerformanceDataUpdateService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Tests\Support\EvidenceIntegrityTestCase;

class ValidatedEvidenceIntegrityTest extends EvidenceIntegrityTestCase
{
    public function test_update_service_rejects_an_ambient_transaction_without_closing_it(): void
    {
        $institution = Instansi::factory()->create();
        $collector = User::factory()->create(['instansi_id' => $institution->id]);
        $collector->givePermissionTo(Permission::findOrCreate('edit-own-data-submissions', 'web'));
        $this->actingAs($collector);
        $indicator = PerformanceIndicator::factory()->create(['instansi_id' => $institution->id]);
        $record = PerformanceData::factory()->draft()->create([
            'performance_indicator_id' => $indicator->id,
            'actual_value' => 70,
        ]);

        $connection = $record->getConnection();
        $connection->beginTransaction();
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Performance data update requires an idle owner connection.');

        try {
            app(PerformanceDataUpdateService::class)->update($collector, $record->id, ['actual_value' => 85]);
        } finally {
            try {
                $this->assertSame(1, $connection->transactionLevel());
                $this->assertSame(70.0, (float) $record->fresh()->actual_value);
                $this->assertFalse(AuditLog::query()->where('action', 'UPDATE')->exists());
            } finally {
                $connection->rollBack();
            }
        }
    }

    public function test_update_service_rejects_an_actor_other_than_the_authenticated_user(): void
    {
        $institution = Instansi::factory()->create();
        $collector = User::factory()->create(['instansi_id' => $institution->id]);
        $otherUser = User::factory()->create(['instansi_id' => $institution->id]);
        $this->actingAs($collector);
        $indicator = PerformanceIndicator::factory()->create(['instansi_id' => $institution->id]);
        $record = PerformanceData::factory()->draft()->create([
            'performance_indicator_id' => $indicator->id,
            'actual_value' => 70,
        ]);

        $this->expectException(AuthorizationException::class);
        $this->expectExceptionMessage('Anda tidak berwenang mengubah data ini.');

        try {
            app(PerformanceDataUpdateService::class)->update($otherUser, $record->id, ['actual_value' => 85]);
        } finally {
            $this->assertSame(70.0, (float) $record->fresh()->actual_value);
            $this->assertFalse(AuditLog::query()->where('action', 'UPDATE')->exists());
        }
    }

    public function test_put_requires_ownership_within_the_record_institution(): void
    {
        $institution = Instansi::factory()->create();
        $foreignInstitution = Instansi::factory()->create();
        $owner = User::factory()->create(['instansi_id' => $institution->id]);
        $sameInstitutionUser = User::factory()->create(['instansi_id' => $institution->id]);
        $foreignUser = User::factory()->create(['instansi_id' => $foreignInstitution->id]);
        $permission = Permission::findOrCreate('edit-own-data-submissions', 'web');
        $sameInstitutionUser->givePermissionTo($permission);
        $foreignUser->givePermissionTo($permission);
        $indicator = PerformanceIndicator::factory()->create(['instansi_id' => $institution->id]);
        $record = PerformanceData::factory()->draft()->create([
            'performance_indicator_id' => $indicator->id,
            'actual_value' => 70,
            'created_by' => $owner->id,
            'submitted_by' => $owner->id,
        ]);
        $route = route('sakip.data-collection.update', $record);

        $this->actingAs($sameInstitutionUser)->putJson($route, ['actual_value' => 85])->assertForbidden();
        $this->actingAs($foreignUser)->putJson($route, ['actual_value' => 85])->assertNotFound();

        $this->actingAs($owner);
        $this->assertSame(70.0, (float) $record->fresh()->actual_value);
        $this->assertFalse(AuditLog::query()->where('action', 'UPDATE')->exists());
    }

    public function test_collector_cannot_remove_existing_evidence_during_a_draft_update(): void
    {
        $disk = Storage::fake('local');
        $institution = Instansi::factory()->create();
        $collector = User::factory()->create(['instansi_id' => $institution->id]);
        $collector->givePermissionTo(Permission::findOrCreate('edit-own-data-submissions', 'web'));
        $collector->givePermissionTo(Permission::findOrCreate('view-performance-data', 'web'));
        $this->actingAs($collector);

        $indicator = PerformanceIndicator::factory()->create([
            'instansi_id' => $institution->id,
            'measurement_type' => 'percentage',
        ]);
        $record = PerformanceData::factory()->create([
            'performance_indicator_id' => $indicator->id,
            'period' => now()->format('Y-m'),
            'actual_value' => 70,
            'status' => 'draft',
            'notes' => 'Original notes',
            'validated_at' => null,
            'validated_by' => null,
        ]);

        $sentinel = 'Original evidence bytes';
        $document = EvidenceDocument::forceCreate([
            'performance_data_id' => $record->id,
            'file_name' => 'original.pdf',
            'file_path' => 'evidence-documents/'.$record->id.'/original.pdf',
            'file_type' => 'application/pdf',
            'file_size' => strlen($sentinel),
            'uploaded_by' => $collector->id,
        ]);
        $this->assertTrue($disk->put($document->file_path, $sentinel));

        $response = $this->putJson(route('sakip.data-collection.update', $record), [
            'actual_value' => 85,
            'notes' => 'Changed notes',
            'existing_files' => [],
        ]);

        $record->refresh();
        $this->assertSame([
            'status_code' => 403,
            'actual_value' => 70.0,
            'notes' => 'Original notes',
            'evidence_active' => true,
            'evidence_bytes' => $sentinel,
            'update_audits' => 0,
        ], [
            'status_code' => $response->status(),
            'actual_value' => (float) $record->actual_value,
            'notes' => $record->notes,
            'evidence_active' => $record->evidenceDocuments()->whereKey($document->id)->exists(),
            'evidence_bytes' => $disk->exists($document->file_path) ? $disk->get($document->file_path) : null,
            'update_audits' => AuditLog::query()->where('action', 'UPDATE')
                ->where('user_id', $collector->id)->where('new_values->id', $record->id)->count(),
        ]);
    }

    public function test_import_preview_accepts_the_start_of_an_annual_period(): void
    {
        $institution = Instansi::factory()->create();
        $collector = User::factory()->create(['instansi_id' => $institution->id]);
        $collector->givePermissionTo(Permission::findOrCreate('enter-and-submit-data-records', 'web'));
        $this->actingAs($collector);

        PerformanceIndicator::factory()->create([
            'instansi_id' => $institution->id,
            'code' => 'ANNUAL-01',
            'frequency' => 'annual',
        ]);

        $year = now()->year;
        $csv = "indicator_code,period,actual_value,notes\nANNUAL-01,$year-01-01,85,Annual\n";

        $this->post(route('sakip.data-collection.import'), [
            'file' => UploadedFile::fake()->createWithContent('annual.csv', $csv),
            'year' => $year,
        ])->assertOk()->assertViewHas('previewData', function (array $preview) use ($year): bool {
            return $preview['valid_count'] === 1
                && $preview['error_count'] === 0
                && $preview['valid_data'][0]['period'] === "$year-01-01";
        });
    }

    public function test_authorized_draft_save_preserves_omitted_notes_and_reviewer_notes(): void
    {
        $disk = Storage::fake('local');
        $institution = Instansi::factory()->create();
        $collector = User::factory()->create(['instansi_id' => $institution->id]);
        $collector->givePermissionTo(Permission::findOrCreate('edit-own-data-submissions', 'web'));
        $collector->givePermissionTo(Permission::findOrCreate('view-performance-data', 'web'));
        $this->actingAs($collector);

        $indicator = PerformanceIndicator::factory()->create([
            'instansi_id' => $institution->id,
            'measurement_type' => 'percentage',
        ]);
        $collectionDate = now()->subMonth()->startOfMonth();
        $record = PerformanceData::factory()->create([
            'performance_indicator_id' => $indicator->id,
            'period' => $collectionDate->format('Y-m'),
            'collected_at' => $collectionDate,
            'actual_value' => 70,
            'status' => 'draft',
            'notes' => 'Original collector notes',
            'validation_notes' => 'Original reviewer notes',
            'validated_at' => null,
            'validated_by' => null,
        ]);

        $sentinel = 'Original evidence bytes';
        $document = EvidenceDocument::forceCreate([
            'performance_data_id' => $record->id,
            'file_name' => 'original.pdf',
            'file_path' => 'evidence-documents/'.$record->id.'/original.pdf',
            'file_type' => 'application/pdf',
            'file_size' => strlen($sentinel),
            'uploaded_by' => $collector->id,
        ]);
        $this->assertTrue($disk->put($document->file_path, $sentinel));

        $this->assertSame(0, $record->getConnection()->transactionLevel());
        $this->putJson(route('sakip.data-collection.update', $record), [
            'actual_value' => 85,
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $record->id);

        $record->refresh();
        $this->assertSame(85.0, (float) $record->actual_value);
        $this->assertSame('draft', $record->status);
        $this->assertTrue($record->evidenceDocuments()->whereKey($document->id)->exists());
        $this->assertSame($sentinel, $disk->get($document->file_path));
        $this->assertSame(1, AuditLog::query()
            ->where('action', 'UPDATE')
            ->where('user_id', $collector->id)
            ->where('new_values->id', $record->id)
            ->count());

        $this->assertSame([
            'notes' => 'Original collector notes',
            'validation_notes' => 'Original reviewer notes',
        ], $record->only(['notes', 'validation_notes']));
    }
}
