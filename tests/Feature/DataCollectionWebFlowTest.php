<?php

namespace Tests\Feature;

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
use Tests\Support\ParsesRenderedForms;
use Tests\TestCase;

/**
 * REGRESSION (ego-browser QA 2026-12-03, Phase 2 Tickets 005-006):
 * DataCollectionController scoped index/create by null instansi_id for Super
 * Admin, queried non-existent period columns on Target, omitted $indicators on
 * ?indicator_id= prefill, dropped EvidenceDocument::$guarded['uploaded_by'],
 * and mismatched UI field names/relations across create, index, show, edit.
 */
class DataCollectionWebFlowTest extends TestCase
{
    use ParsesRenderedForms, RefreshDatabase;

    protected $seed = false;

    private Instansi $instansiA;

    private Instansi $instansiB;

    private User $superAdmin;

    private User $collectorA;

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
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }

        $this->instansiA = Instansi::factory()->create([
            'kode_instansi' => 'INST-A',
            'nama_instansi' => 'Dinas Pendidikan Alpha',
            'status' => 'aktif',
        ]);
        $this->instansiB = Instansi::factory()->create([
            'kode_instansi' => 'INST-B',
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

        $this->indicatorA = PerformanceIndicator::factory()->create([
            'instansi_id' => $this->instansiA->id,
            'code' => 'IK-ALPHA-001',
            'name' => 'Indikator Alpha',
            'frequency' => 'monthly',
            'is_mandatory' => false,
        ]);
        $this->indicatorB = PerformanceIndicator::factory()->create([
            'instansi_id' => $this->instansiB->id,
            'code' => 'IK-BETA-001',
            'name' => 'Indikator Beta',
            'frequency' => 'monthly',
            'is_mandatory' => false,
        ]);
    }

    #[Test]
    public function super_admin_with_null_instansi_sees_data_across_institutions_and_can_filter(): void
    {
        Target::factory()->create([
            'performance_indicator_id' => $this->indicatorA->id,
            'year' => (int) date('Y'),
            'target_value' => 100,
        ]);
        PerformanceData::factory()->create([
            'performance_indicator_id' => $this->indicatorA->id,
            'instansi_id' => $this->instansiA->id,
            'period' => date('Y').'-01-01',
            'actual_value' => 88,
            'submitted_by' => $this->collectorA->id,
            'created_by' => $this->collectorA->id,
        ]);
        PerformanceData::factory()->create([
            'performance_indicator_id' => $this->indicatorB->id,
            'instansi_id' => $this->instansiB->id,
            'period' => date('Y').'-02-01',
            'actual_value' => 77,
            'submitted_by' => $this->superAdmin->id,
            'created_by' => $this->superAdmin->id,
        ]);

        $allHtml = $this->actingAs($this->superAdmin)
            ->get(route('sakip.data-collection.index'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Indikator Alpha', $allHtml);
        $this->assertStringContainsString('Indikator Beta', $allHtml);
        $this->assertStringContainsString('88.00', $allHtml);
        $this->assertStringContainsString('100.00', $allHtml);
        $this->assertStringContainsString('Dinas Pendidikan Alpha', $allHtml);

        $filteredHtml = $this->actingAs($this->superAdmin)
            ->get(route('sakip.data-collection.index', ['instansi' => $this->instansiA->id]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Indikator Alpha', $filteredHtml);
        $this->assertStringNotContainsString('Indikator Beta', $filteredHtml);

        $collectorHtml = $this->actingAs($this->collectorA)
            ->get(route('sakip.data-collection.index', ['instansi' => $this->instansiB->id]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Indikator Alpha', $collectorHtml);
        $this->assertStringNotContainsString('Indikator Beta', $collectorHtml);
    }

    #[Test]
    public function create_form_works_standalone_and_with_indicator_id_query_for_super_admin(): void
    {
        Target::factory()->create([
            'performance_indicator_id' => $this->indicatorA->id,
            'year' => (int) date('Y'),
            'target_value' => 95,
        ]);

        $standaloneHtml = $this->actingAs($this->superAdmin)
            ->get(route('sakip.data-collection.create'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('IK-ALPHA-001', $standaloneHtml);
        $this->assertStringContainsString('IK-BETA-001', $standaloneHtml);

        $prefilledHtml = $this->actingAs($this->superAdmin)
            ->get(route('sakip.data-collection.create', ['indicator_id' => $this->indicatorA->id]))
            ->assertOk()
            ->getContent();

        $this->assertSame($this->indicatorA->id, $this->selectedOption($prefilledHtml, '//*[@id="indicator_id"]'));
        $this->assertSame($this->instansiA->id, $this->selectedOption($prefilledHtml, '//*[@id="instansi_id"]'));

        $foreignAttempt = $this->actingAs($this->collectorA)
            ->from(route('sakip.data-collection.index'))
            ->get(route('sakip.data-collection.create', ['indicator_id' => $this->indicatorB->id]));

        $this->assertContains($foreignAttempt->getStatusCode(), [302, 403, 404]);
        $this->assertStringNotContainsString('IK-BETA-001', (string) $foreignAttempt->getContent());
    }

    #[Test]
    public function create_form_renders_store_compatible_field_names_and_fetch_handler(): void
    {
        $html = $this->actingAs($this->collectorA)
            ->get(route('sakip.data-collection.create'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('name="indicator_id"', $html);
        $this->assertStringContainsString('name="actual_value"', $html);
        $this->assertStringContainsString('name="period"', $html);
        $this->assertStringContainsString('name="evidence_files[]"', $html);
        $this->assertStringContainsString('fetch(', $html);
        $this->assertStringNotContainsString('name="value"', $html);
        $this->assertStringNotContainsString('name="evidence_documents[]"', $html);
    }

    #[Test]
    public function storing_data_with_pdf_evidence_and_submit_action_persists_record_and_uploader(): void
    {
        Storage::fake('local');

        Target::factory()->create([
            'performance_indicator_id' => $this->indicatorA->id,
            'year' => (int) date('Y'),
            'target_value' => 100,
        ]);

        $pdf = UploadedFile::fake()->createWithContent(
            'bukti-capaian.pdf',
            "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n",
        );

        $response = $this->actingAs($this->collectorA)
            ->post(route('sakip.data-collection.store'), [
                'indicator_id' => $this->indicatorA->id,
                'period' => date('Y').'-01-01',
                'actual_value' => 85,
                'action' => 'submit',
                'data_source' => 'Laporan Resmi',
                'collection_method' => 'manual',
                'evidence_files' => [$pdf],
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        $row = PerformanceData::firstOrFail();
        $response->assertJsonPath('data.redirect', route('sakip.data-collection.show', $row));

        $this->assertSame('submitted', $row->status);
        $this->assertNotNull($row->collected_at);
        $this->assertNotNull($row->submitted_at);
        $this->assertSame(85.0, (float) $row->actual_value);

        $evidence = EvidenceDocument::where('performance_data_id', $row->id)->firstOrFail();
        $this->assertSame($this->collectorA->id, $evidence->uploaded_by);
        $this->assertSame($this->instansiA->id, $evidence->instansi_id);
        Storage::disk('local')->assertExists($evidence->file_path);
    }
}
