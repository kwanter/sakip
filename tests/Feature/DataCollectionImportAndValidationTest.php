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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * REGRESSION (ego-browser QA 2026-12-03, Phase 2 Ticket-007):
 * GET /sakip/data-collection/import and DELETE /sakip/evidence-documents/{evidence}
 * were missing from routes/web_sakip.php, EvidenceDocumentPolicy::delete() denied
 * same-instansi draft uploaders, POST /sakip/data-collection/validate-data passed an
 * empty unbound model to PerformanceDataValidator causing SQL errors, and the show
 * Validasi button lacked a dedicated status-transition endpoint.
 */
class DataCollectionImportAndValidationTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = false;

    private Instansi $instansiA;

    private Instansi $instansiB;

    private User $superAdmin;

    private User $collectorA;

    private User $collectorB;

    private User $assessorA;

    private PerformanceIndicator $indicatorA;

    private PerformanceIndicator $indicatorB;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'view-performance-data',
            'view-data-collection-forms',
            'enter-and-submit-data-records',
            'edit-own-data-submissions',
            'submit-evaluation-findings',
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }

        $this->instansiA = Instansi::factory()->create([
            'kode_instansi' => 'INST-IMP-A',
            'nama_instansi' => 'Dinas Pendidikan Alpha',
            'status' => 'aktif',
        ]);
        $this->instansiB = Instansi::factory()->create([
            'kode_instansi' => 'INST-IMP-B',
            'nama_instansi' => 'Dinas Kesehatan Beta',
            'status' => 'aktif',
        ]);

        $superAdminRole = Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
        $this->superAdmin = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => null,
        ]);
        $this->superAdmin->assignRole($superAdminRole);

        $this->collectorA = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => $this->instansiA->id,
        ]);
        $this->collectorA->givePermissionTo([
            'view-performance-data',
            'view-data-collection-forms',
            'enter-and-submit-data-records',
            'edit-own-data-submissions',
        ]);

        $this->collectorB = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => $this->instansiB->id,
        ]);
        $this->collectorB->givePermissionTo([
            'view-performance-data',
            'view-data-collection-forms',
            'enter-and-submit-data-records',
            'edit-own-data-submissions',
        ]);

        $this->assessorA = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => $this->instansiA->id,
        ]);
        $this->assessorA->givePermissionTo([
            'view-performance-data',
            'submit-evaluation-findings',
        ]);

        $this->indicatorA = PerformanceIndicator::factory()->create([
            'instansi_id' => $this->instansiA->id,
            'code' => 'IK-VAL-A',
            'frequency' => 'monthly',
            'measurement_type' => 'percentage',
        ]);
        $this->indicatorB = PerformanceIndicator::factory()->create([
            'instansi_id' => $this->instansiB->id,
            'code' => 'IK-VAL-B',
            'frequency' => 'monthly',
            'measurement_type' => 'percentage',
        ]);
    }

    #[Test]
    public function import_form_is_reachable_via_get_and_renders_instansi_names(): void
    {
        $collectorHtml = $this->actingAs($this->collectorA)
            ->get('/sakip/data-collection/import')
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Dinas Pendidikan Alpha', $collectorHtml);
        $this->assertStringContainsString('accept=".csv,.txt"', $collectorHtml);

        $adminHtml = $this->actingAs($this->superAdmin)
            ->get('/sakip/data-collection/import')
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Dinas Pendidikan Alpha', $adminHtml);
        $this->assertStringContainsString('Dinas Kesehatan Beta', $adminHtml);

        $csv = "indicator_code,period,actual_value,notes\nIK-VAL-A,".date('Y')."-01-01,88,Admin\n";
        $csvFile = UploadedFile::fake()->createWithContent('admin-import.csv', $csv);

        $this->actingAs($this->superAdmin)
            ->from('/sakip/data-collection/import')
            ->post(route('sakip.data-collection.import'), [
                'file' => $csvFile,
                'year' => (int) date('Y'),
            ])
            ->assertSessionHasErrors('instansi_id');
    }

    #[Test]
    public function bulk_import_requires_a_csv_file_and_valid_year(): void
    {
        $this->actingAs($this->collectorA)
            ->postJson(route('sakip.data-collection.bulk-import'), ['year' => 2019])
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['file', 'year']);

        $this->assertDatabaseCount('performance_data', 0);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'IMPORT']);
    }

    #[Test]
    public function bulk_import_saves_valid_rows_and_reports_rejected_rows_by_line(): void
    {
        $year = (int) date('Y');
        PerformanceData::factory()->create([
            'instansi_id' => $this->instansiA->id,
            'performance_indicator_id' => $this->indicatorA->id,
            'period' => "$year-01-01",
            'actual_value' => 72,
        ]);

        $csv = <<<CSV
            indicator_code,period,actual_value,notes
            IK-VAL-A,$year-02-01,88,February result
            UNKNOWN,$year-03-01,81,Unknown indicator
            IK-VAL-A,$year-03-15,82,Invalid monthly period
            IK-VAL-A,$year-01-01,99,Duplicate period
            IK-VAL-A,$year-03-01
            CSV;

        $this->actingAs($this->collectorA)
            ->post(route('sakip.data-collection.bulk-import'), [
                'file' => UploadedFile::fake()->createWithContent('bulk-import.csv', $csv),
                'year' => $year,
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('errors', [
                'Baris 3: Indikator dengan kode UNKNOWN tidak ditemukan.',
                'Baris 4: Periode tidak valid untuk indikator ini.',
                'Baris 5: Data untuk periode ini sudah ada. Gunakan fungsi update untuk memodifikasi.',
            ]);

        $this->assertDatabaseCount('performance_data', 2);
        $this->assertDatabaseHas('performance_data', [
            'performance_indicator_id' => $this->indicatorA->id,
            'period' => "$year-01-01",
            'actual_value' => 72,
        ]);
        $this->assertDatabaseHas('performance_data', [
            'instansi_id' => $this->instansiA->id,
            'performance_indicator_id' => $this->indicatorA->id,
            'period' => "$year-02-01",
            'actual_value' => 88,
            'notes' => 'February result',
            'status' => 'draft',
            'created_by' => $this->collectorA->id,
        ]);
        // The bulk importer skips incomplete rows without adding an error.
        $this->assertDatabaseMissing('performance_data', [
            'performance_indicator_id' => $this->indicatorA->id,
            'period' => "$year-03-01",
        ]);

        $audit = AuditLog::query()->where('action', 'IMPORT')->sole();
        $this->assertSame($this->collectorA->id, $audit->user_id);
        $this->assertSame($this->instansiA->id, $audit->instansi_id);
        $this->assertSame(['imported_count' => 1, 'year' => $year], $audit->new_values);
    }

    #[Test]
    public function evidence_delete_removes_own_draft_and_denies_foreign_or_validated_evidence(): void
    {
        Storage::fake('local');

        $rowA = PerformanceData::factory()->create([
            'performance_indicator_id' => $this->indicatorA->id,
            'instansi_id' => $this->instansiA->id,
            'period' => date('Y').'-01-01',
            'submitted_by' => $this->collectorA->id,
            'created_by' => $this->collectorA->id,
        ]);

        Storage::disk('local')->put('evidence_documents/own-draft.pdf', 'PDF-OWN');
        $ownDraft = new EvidenceDocument([
            'performance_data_id' => $rowA->id,
            'file_name' => 'own-draft.pdf',
            'file_path' => 'evidence_documents/own-draft.pdf',
            'file_size' => 100,
            'file_type' => 'application/pdf',
        ]);
        $ownDraft->instansi_id = $this->instansiA->id;
        $ownDraft->uploaded_by = $this->collectorA->id;
        $ownDraft->save();

        Storage::disk('local')->put('evidence_documents/other-draft.pdf', 'PDF-OTHER');
        $otherDraft = new EvidenceDocument([
            'performance_data_id' => $rowA->id,
            'file_name' => 'other-draft.pdf',
            'file_path' => 'evidence_documents/other-draft.pdf',
            'file_size' => 100,
            'file_type' => 'application/pdf',
        ]);
        $otherDraft->instansi_id = $this->instansiA->id;
        $otherDraft->uploaded_by = $this->collectorA->id;
        $otherDraft->save();

        $this->actingAs($this->collectorB)
            ->deleteJson('/sakip/evidence-documents/'.$otherDraft->id)
            ->assertForbidden();
        Storage::disk('local')->assertExists($otherDraft->file_path);

        EvidenceDocument::whereKey($otherDraft->id)->update(['status' => 'validated']);
        $this->actingAs($this->collectorA)
            ->deleteJson('/sakip/evidence-documents/'.$otherDraft->id)
            ->assertForbidden();
        Storage::disk('local')->assertExists($otherDraft->file_path);

        $this->actingAs($this->collectorA)
            ->deleteJson('/sakip/evidence-documents/'.$ownDraft->id)
            ->assertOk()
            ->assertJson(['success' => true]);

        Storage::disk('local')->assertMissing($ownDraft->file_path);
        $this->assertSoftDeleted('evidence_documents', ['id' => $ownDraft->id]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'DELETE',
            'instansi_id' => $this->instansiA->id,
            'user_id' => $this->collectorA->id,
        ]);
    }

    #[Test]
    public function validate_data_endpoint_validates_target_record_without_system_error(): void
    {
        Target::factory()->create([
            'performance_indicator_id' => $this->indicatorA->id,
            'year' => (int) date('Y'),
            'target_value' => 100,
        ]);

        $rowA = PerformanceData::factory()->create([
            'performance_indicator_id' => $this->indicatorA->id,
            'instansi_id' => $this->instansiA->id,
            'period' => date('Y').'-05-01',
            'actual_value' => 85,
            'collected_at' => null,
            'status' => 'submitted',
            'submitted_by' => $this->collectorA->id,
            'created_by' => $this->collectorA->id,
        ]);

        $foreignRow = PerformanceData::factory()->create([
            'performance_indicator_id' => $this->indicatorB->id,
            'instansi_id' => $this->instansiB->id,
            'period' => date('Y').'-05-01',
            'actual_value' => 70,
            'status' => 'submitted',
            'submitted_by' => $this->collectorB->id,
            'created_by' => $this->collectorB->id,
        ]);

        $response = $this->actingAs($this->assessorA)
            ->postJson(route('sakip.data-collection.validate'), [
                'performance_data_id' => $rowA->id,
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.is_valid', true);

        $this->assertStringNotContainsString('System error during validation', $response->getContent());

        $this->actingAs($this->assessorA)
            ->postJson(route('sakip.data-collection.validate'), [])
            ->assertStatus(422)
            ->assertJson(['success' => false]);

        $this->actingAs($this->assessorA)
            ->postJson(route('sakip.data-collection.validate'), [
                'performance_data_id' => $foreignRow->id,
            ])
            ->assertNotFound();
    }

    #[Test]
    public function assessor_can_validate_submitted_record_from_show_workflow_and_collector_cannot(): void
    {
        $submitted = PerformanceData::factory()->create([
            'performance_indicator_id' => $this->indicatorA->id,
            'instansi_id' => $this->instansiA->id,
            'period' => date('Y').'-06-01',
            'actual_value' => 90,
            'collected_at' => null,
            'status' => 'submitted',
            'submitted_by' => $this->collectorA->id,
            'created_by' => $this->collectorA->id,
        ]);

        $this->actingAs($this->collectorA)
            ->post(route('sakip.data-collection.validate-record', $submitted))
            ->assertForbidden();

        $this->actingAs($this->assessorA)
            ->from(route('sakip.data-collection.show', $submitted))
            ->post(route('sakip.data-collection.validate-record', $submitted), [
                'notes' => 'Terverifikasi lengkap',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $fresh = $submitted->fresh();
        $this->assertSame('validated', $fresh->status);
        $this->assertSame($this->assessorA->id, $fresh->validated_by);
        $this->assertNotNull($fresh->validated_at);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'VALIDATE',
            'instansi_id' => $this->instansiA->id,
            'user_id' => $this->assessorA->id,
        ]);

        $draft = PerformanceData::factory()->create([
            'performance_indicator_id' => $this->indicatorA->id,
            'instansi_id' => $this->instansiA->id,
            'period' => date('Y').'-07-01',
            'actual_value' => 60,
            'status' => 'draft',
            'submitted_by' => $this->collectorA->id,
            'created_by' => $this->collectorA->id,
        ]);

        $this->actingAs($this->assessorA)
            ->from(route('sakip.data-collection.show', $draft))
            ->post(route('sakip.data-collection.validate-record', $draft))
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertSame('draft', $draft->fresh()->status);
    }
}
