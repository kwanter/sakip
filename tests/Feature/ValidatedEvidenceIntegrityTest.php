<?php

namespace Tests\Feature;

use App\Constants\SystemRoles;
use App\Models\AuditLog;
use App\Models\EvidenceDocument;
use App\Models\Instansi;
use App\Models\PerformanceData;
use App\Models\PerformanceIndicator;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\PerformanceDataUpdateService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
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

    /**
     * @return array<string, array{string}>
     */
    public static function lockedPutActorProvider(): array
    {
        return [
            'owning collector' => ['collector'],
            'authorized administrator' => ['administrator'],
            'Super Admin' => ['super-admin'],
        ];
    }

    #[DataProvider('lockedPutActorProvider')]
    public function test_locked_put_with_a_rejected_upload_gets_the_localized_403_before_upload_validation(string $actor): void
    {
        $disk = Storage::fake('local');
        $institution = Instansi::factory()->create();
        $owner = User::factory()->create(['instansi_id' => $institution->id]);
        $owner->givePermissionTo(Permission::findOrCreate('view-performance-data', 'web'));
        $administrator = User::factory()->create(['instansi_id' => $institution->id]);
        $administrator->givePermissionTo([
            Permission::findOrCreate('view-performance-data', 'web'),
            Permission::findOrCreate('manage-high-level-settings', 'web'),
        ]);
        $superAdmin = User::factory()->create(['instansi_id' => null]);
        $superAdmin->assignRole(Role::firstOrCreate(['name' => SystemRoles::SUPER_ADMIN], ['guard_name' => 'web']));

        $indicator = PerformanceIndicator::factory()->create(['instansi_id' => $institution->id]);
        $record = PerformanceData::factory()->create([
            'performance_indicator_id' => $indicator->id,
            'period' => now()->format('Y-m'),
            'actual_value' => 70,
            'status' => 'validated',
            'notes' => 'Original notes',
            'created_by' => $owner->id,
            'submitted_by' => $owner->id,
        ]);

        $sentinel = 'Original evidence bytes';
        $document = EvidenceDocument::forceCreate([
            'performance_data_id' => $record->id,
            'file_name' => 'original.pdf',
            'file_path' => 'evidence-documents/'.$record->id.'/original.pdf',
            'file_type' => 'application/pdf',
            'file_size' => strlen($sentinel),
            'uploaded_by' => $owner->id,
        ]);
        $this->assertTrue($disk->put($document->file_path, $sentinel));

        // Admission passes; the upload itself would fail the existing checks.
        $rejectedUpload = UploadedFile::fake()->create('payload.php', 1, 'application/pdf');
        $user = match ($actor) {
            'collector' => $owner,
            'administrator' => $administrator,
            'super-admin' => $superAdmin,
        };

        $response = $this->actingAs($user)
            ->post(route('sakip.data-collection.update', $record), [
                '_method' => 'PUT',
                'actual_value' => 'not-a-number',
                'evidence_files' => [$rejectedUpload],
            ], ['Accept' => 'application/json']);

        $response->assertForbidden()
            ->assertJsonPath('message', 'Data terkunci; perubahan tidak diizinkan.');
        $record->refresh();
        $this->assertSame([
            'actual_value' => 70.0,
            'notes' => 'Original notes',
            'evidence_active' => true,
            'evidence_bytes' => $sentinel,
            'stored_files' => [$document->file_path],
            'update_audits' => 0,
        ], [
            'actual_value' => (float) $record->actual_value,
            'notes' => $record->notes,
            'evidence_active' => $record->evidenceDocuments()->whereKey($document->id)->exists(),
            'evidence_bytes' => $disk->exists($document->file_path) ? $disk->get($document->file_path) : null,
            'stored_files' => $disk->allFiles(),
            'update_audits' => AuditLog::query()->where('action', 'UPDATE')->count(),
        ]);
    }

    public function test_editable_put_with_a_rejected_upload_and_invalid_field_gets_a_field_keyed_422(): void
    {
        $disk = Storage::fake('local');
        $institution = Instansi::factory()->create();
        $collector = User::factory()->create(['instansi_id' => $institution->id]);
        $collector->givePermissionTo([
            Permission::findOrCreate('edit-own-data-submissions', 'web'),
            Permission::findOrCreate('view-performance-data', 'web'),
        ]);
        $this->actingAs($collector);

        $indicator = PerformanceIndicator::factory()->create(['instansi_id' => $institution->id]);
        $record = PerformanceData::factory()->create([
            'performance_indicator_id' => $indicator->id,
            'period' => now()->format('Y-m'),
            'actual_value' => 70,
            'status' => 'draft',
            'notes' => 'Original notes',
            'created_by' => $collector->id,
            'submitted_by' => $collector->id,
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

        // The same rejected inputs that meet a 403 on a locked record are
        // reported per field once the record is editable.
        $response = $this->post(route('sakip.data-collection.update', $record), [
            '_method' => 'PUT',
            'actual_value' => 'not-a-number',
            'evidence_files' => [UploadedFile::fake()->create('payload.php', 1, 'application/pdf')],
        ], ['Accept' => 'application/json']);

        $response->assertStatus(422)->assertInvalid(['actual_value', 'evidence_files']);
        $record->refresh();
        $this->assertSame([
            'actual_value' => 70.0,
            'notes' => 'Original notes',
            'evidence_active' => true,
            'evidence_bytes' => $sentinel,
            'stored_files' => [$document->file_path],
            'update_audits' => 0,
        ], [
            'actual_value' => (float) $record->actual_value,
            'notes' => $record->notes,
            'evidence_active' => $record->evidenceDocuments()->whereKey($document->id)->exists(),
            'evidence_bytes' => $disk->exists($document->file_path) ? $disk->get($document->file_path) : null,
            'stored_files' => $disk->allFiles(),
            'update_audits' => AuditLog::query()->where('action', 'UPDATE')->count(),
        ]);
    }

    public function test_authorized_draft_attach_writes_local_disk_bytes_and_preserves_existing_evidence(): void
    {
        $disk = Storage::fake('local');
        $institution = Instansi::factory()->create();
        $collector = User::factory()->create(['instansi_id' => $institution->id]);
        $collector->givePermissionTo([
            Permission::findOrCreate('edit-own-data-submissions', 'web'),
            Permission::findOrCreate('view-performance-data', 'web'),
        ]);
        $this->actingAs($collector);

        $indicator = PerformanceIndicator::factory()->create(['instansi_id' => $institution->id]);
        $record = PerformanceData::factory()->create([
            'performance_indicator_id' => $indicator->id,
            'period' => now()->format('Y-m'),
            'actual_value' => 70,
            'status' => 'draft',
            'created_by' => $collector->id,
            'submitted_by' => $collector->id,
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

        // The edit form posts multipart: marker, retained UUIDs and the new file travel together.
        $this->post(route('sakip.data-collection.update', $record), [
            '_method' => 'PUT',
            'actual_value' => 85,
            'existing_files_present' => '1',
            'existing_files' => [$document->id],
            'evidence_files' => [UploadedFile::fake()->create('new-evidence.pdf', 2, 'application/pdf')],
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('success', true);

        $record->refresh();
        $uploaded = $record->evidenceDocuments()->whereKeyNot($document->id)->firstOrFail();
        $this->assertSame($institution->id, $uploaded->instansi_id);
        $this->assertSame($collector->id, $uploaded->uploaded_by);
        $this->assertSame('new-evidence.pdf', $uploaded->file_name);
        $this->assertStringStartsWith('evidence_documents/', $uploaded->file_path);
        $this->assertTrue(Str::isUuid(basename($uploaded->file_path, '.pdf')));
        $this->assertTrue($disk->exists($uploaded->file_path));
        $this->assertTrue($record->evidenceDocuments()->whereKey($document->id)->exists());
        $this->assertSame($sentinel, $disk->get($document->file_path));
        $this->assertSame(85.0, (float) $record->actual_value);
        $this->assertSame(1, AuditLog::query()->where('action', 'UPDATE')->count());
    }

    public function test_editable_put_rejects_an_executable_disguised_as_pdf(): void
    {
        // Audit run-3 pin (unmetered-heavy-routes), moved from HeavyRouteGuardTest:
        // the checks now run inside the authorized PUT flow (spec 4.1).
        $disk = Storage::fake('local');
        $institution = Instansi::factory()->create();
        $collector = User::factory()->create(['instansi_id' => $institution->id]);
        $collector->givePermissionTo([
            Permission::findOrCreate('view-data-collection-forms', 'web'),
            Permission::findOrCreate('edit-own-data-submissions', 'web'),
        ]);
        $this->actingAs($collector);

        $indicator = PerformanceIndicator::factory()->create(['instansi_id' => $institution->id]);
        $record = PerformanceData::factory()->create([
            'performance_indicator_id' => $indicator->id,
            'period' => now()->format('Y-m'),
            // An edit happens on an editable record; the factory picks status at random.
            'status' => 'draft',
            'created_by' => $collector->id,
            'submitted_by' => $collector->id,
        ]);

        // A polyglot: GIF magic bytes up front (so finfo reports image/gif),
        // PHP opener in the body. Correct MIME for the .pdf extension would be
        // application/pdf, so the mismatch check alone must refuse it.
        $payload = 'GIF89a'."\n".'<?php system($_GET["c"]);';
        $file = UploadedFile::fake()->create('bukti.pdf', 64, 'application/pdf');

        // UploadedFile::fake() has no withContent(); write real bytes to the
        // temp path so getMimeType()/finfo see them.
        file_put_contents($file->getRealPath(), $payload);

        $this->put(route('sakip.data-collection.update', $record), [
            'actual_value' => 10,
            'evidence_files' => [$file],
        ])
            ->assertStatus(422)
            ->assertInvalid('evidence_files');
        $this->assertSame(0, EvidenceDocument::count());
        $this->assertSame([], $disk->allFiles());
    }
}
