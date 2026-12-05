<?php

namespace Tests\Feature;

use App\Models\Instansi;
use App\Models\PerformanceData;
use App\Models\PerformanceIndicator;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * RE-VERIFICATION (ego-browser QA 2026-12-04, F-11): the filter form sends
 * validation_status and the controller filters performance_data.status with
 * that key. The controller also accepts status as a legacy alias for draft,
 * submitted, validated, and rejected, while its separate status filter above
 * uses missing/completed/pending to filter indicators. Those contracts are
 * distinct and both work; pin them so a cleanup does not conflate them.
 */
class DataCollectionFilterContractTest extends TestCase
{
    use RefreshDatabase;

    private Instansi $instansi;

    private User $collector;

    private PerformanceIndicator $indicator;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['view-performance-data', 'view-data-collection-forms'] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        $this->instansi = Instansi::factory()->create(['kode_instansi' => 'INST-FILTER']);
        $this->collector = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => $this->instansi->id,
        ]);
        $this->collector->assignRole(Role::firstOrCreate(['name' => 'Data Collector'], ['guard_name' => 'web']));
        $this->collector->givePermissionTo(['view-performance-data', 'view-data-collection-forms']);

        $this->indicator = PerformanceIndicator::factory()->create([
            'instansi_id' => $this->instansi->id,
            'code' => 'IK-FILTER-001',
            'name' => 'Indikator Filter Kontrak',
            'frequency' => 'monthly',
        ]);
    }

    private function makeRecord(string $status, string $note): PerformanceData
    {
        return PerformanceData::factory()->create([
            'performance_indicator_id' => $this->indicator->id,
            'instansi_id' => $this->instansi->id,
            'period' => date('Y').'-'.($status === 'validated' ? '01' : '02').'-01',
            'status' => $status,
            'actual_value' => $status === 'validated' ? 42 : 84,
            'notes' => $note,
            'created_by' => $this->collector->id,
            'submitted_by' => $this->collector->id,
        ]);
    }

    #[Test]
    public function the_form_posts_the_supported_record_status_parameter(): void
    {
        $html = $this->actingAs($this->collector)
            ->get(route('sakip.data-collection.index'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('name="validation_status"', $html);
        $this->assertStringContainsString('value="validated"', $html);
        $this->assertStringContainsString('value="draft"', $html);
    }

    #[Test]
    public function validation_status_filters_records_and_keeps_the_legacy_alias_working(): void
    {
        $this->makeRecord('validated', 'validated-marker');
        $this->makeRecord('draft', 'draft-marker');

        $path = route('sakip.data-collection.index');

        $this->actingAs($this->collector)
            ->get($path.'?validation_status=validated')
            ->assertOk()
            ->assertSee('42.00')
            ->assertDontSee('84.00');

        $this->actingAs($this->collector)
            ->get($path.'?status=validated')
            ->assertOk()
            ->assertSee('42.00')
            ->assertDontSee('84.00');
    }

    #[Test]
    public function indicator_status_values_do_not_overlap_the_record_status_contract(): void
    {
        $this->makeRecord('validated', 'record-marker');

        $response = $this->actingAs($this->collector)
            ->get(route('sakip.data-collection.index').'?status=completed')
            ->assertOk();

        // `completed` is an indicator-level filter and is not accepted as a
        // performance_data status. This one record remains visible.
        $response->assertSee('42.00');
    }
}
