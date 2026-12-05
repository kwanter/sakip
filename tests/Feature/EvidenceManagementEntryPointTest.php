<?php

namespace Tests\Feature;

use App\Models\EvidenceDocument;
use App\Models\Instansi;
use App\Models\PerformanceData;
use App\Models\PerformanceIndicator;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * REGRESSION (ego-browser QA 2026-12-04, F-08): evidence appeared read-only on
 * the data detail page even though its parent record was editable. The page had
 * a general "Edit" action at the top, but no clear evidence management entry
 * point alongside the evidence. This test pins the explicit affordance and its
 * status/authorization boundary.
 */
class EvidenceManagementEntryPointTest extends TestCase
{
    use RefreshDatabase;

    private Instansi $instansi;

    private User $collector;

    private PerformanceIndicator $indicator;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'view-performance-data',
            'view-data-collection-forms',
            'edit-own-data-submissions',
        ] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        $this->instansi = Instansi::factory()->create(['kode_instansi' => 'INST-EVIDENCE-ENTRY']);
        $this->collector = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => $this->instansi->id,
        ]);
        $this->collector->assignRole(Role::firstOrCreate(['name' => 'Data Collector'], ['guard_name' => 'web']));
        $this->collector->givePermissionTo([
            'view-performance-data',
            'view-data-collection-forms',
            'edit-own-data-submissions',
        ]);

        $this->indicator = PerformanceIndicator::factory()->create([
            'instansi_id' => $this->instansi->id,
            'frequency' => 'monthly',
        ]);
    }

    private function makeRecord(string $status): PerformanceData
    {
        return PerformanceData::factory()->create([
            'performance_indicator_id' => $this->indicator->id,
            'instansi_id' => $this->instansi->id,
            'period' => date('Y').'-01-01',
            'status' => $status,
            'actual_value' => 64,
            'created_by' => $this->collector->id,
            'submitted_by' => $this->collector->id,
        ]);
    }

    private function attachEvidence(PerformanceData $record): EvidenceDocument
    {
        Storage::fake('local');
        Storage::disk('local')->put('evidence_documents/entry.pdf', 'PDF');

        return EvidenceDocument::create([
            'performance_data_id' => $record->id,
            'instansi_id' => $this->instansi->id,
            'uploaded_by' => $this->collector->id,
            'file_name' => 'entry.pdf',
            'file_path' => 'evidence_documents/entry.pdf',
            'file_type' => 'application/pdf',
            'file_size' => 3,
        ]);
    }

    #[Test]
    public function a_collector_can_reach_evidence_management_from_an_editable_record(): void
    {
        $record = $this->makeRecord('draft');
        $this->attachEvidence($record);

        $html = $this->actingAs($this->collector)
            ->get(route('sakip.data-collection.show', $record))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Kelola Bukti', $html);
        $this->assertStringContainsString(
            route('sakip.data-collection.edit', $record),
            $html,
        );
    }

    #[Test]
    public function locked_records_do_not_offer_evidence_management(): void
    {
        $record = $this->makeRecord('submitted');
        $this->attachEvidence($record);

        $this->actingAs($this->collector)
            ->get(route('sakip.data-collection.show', $record))
            ->assertOk()
            ->assertDontSee('Kelola Bukti');
    }

    #[Test]
    public function a_user_without_update_authority_does_not_see_the_action(): void
    {
        $record = $this->makeRecord('draft');
        $this->attachEvidence($record);

        $viewer = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => $this->instansi->id,
        ]);
        $viewer->givePermissionTo(['view-performance-data', 'view-data-collection-forms']);

        $this->actingAs($viewer)
            ->get(route('sakip.data-collection.show', $record))
            ->assertOk()
            ->assertDontSee('Kelola Bukti');
    }
}
