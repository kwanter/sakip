<?php

namespace Tests\Feature;

use App\Models\Instansi;
use App\Models\PerformanceIndicator;
use App\Models\Permission;
use App\Models\Report;
use App\Models\ReportTemplate;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * REGRESSION (browser testing 2026-12-01): ReportController::store() always
 * returned JSON, so the Blade form showed raw JSON instead of redirecting,
 * and it wrote instansi_id = null for Super Admin (create() also listed zero
 * indicators for them), which crashed on the NOT NULL column.
 */
class ReportWebFormFlowTest extends TestCase
{
    use RefreshDatabase;

    private Instansi $instansi;

    private PerformanceIndicator $indicator;

    private User $collector;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['sakip.reports.create', 'sakip.reports.view'] as $name) {
            Permission::firstOrCreate(['name' => $name]);
        }

        $this->instansi = Instansi::factory()->create();
        $this->indicator = PerformanceIndicator::factory()->create([
            'instansi_id' => $this->instansi->id,
            'name' => 'Indikator Uji Laporan',
        ]);

        $this->collector = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => $this->instansi->id,
        ]);
        $this->collector->givePermissionTo(['sakip.reports.create', 'sakip.reports.view']);
    }

    /** Exactly the fields resources/views/sakip/reports/create.blade.php posts. */
    private function formPayload(array $overrides = []): array
    {
        return array_merge([
            'report_type' => 'quarterly',
            'period' => '2026-01-01',
            'category' => 'performance',
            'title' => 'Laporan Triwulan I 2026',
            'description' => 'Laporan dari formulir',
            'indicators' => [$this->indicator->id],
            'include_assessments' => '1',
            'include_benchmarks' => '',
            'include_recommendations' => '',
            'format' => 'pdf',
        ], $overrides);
    }

    private function superAdmin(): User
    {
        $admin = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => null,
        ]);
        $admin->assignRole(Role::firstOrCreate(['name' => 'Super Admin'], ['guard_name' => 'web']));

        return $admin;
    }

    #[Test]
    public function a_browser_submit_redirects_to_the_new_report(): void
    {
        $response = $this->actingAs($this->collector)
            ->post(route('sakip.reports.store'), $this->formPayload())
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $report = Report::where('title', 'Laporan Triwulan I 2026')->firstOrFail();

        $this->assertSame($this->instansi->id, $report->instansi_id);
        $this->assertSame('draft', $report->status);
        $this->assertCount(1, $report->indicators);
        $response->assertRedirect(route('sakip.reports.index'));
    }

    #[Test]
    public function an_invalid_browser_submit_redirects_back_with_validation_errors(): void
    {
        $this->actingAs($this->collector)
            ->from(route('sakip.reports.create'))
            ->post(route('sakip.reports.store'), $this->formPayload(['title' => '', 'indicators' => []]))
            ->assertRedirect(route('sakip.reports.create'))
            ->assertSessionHasErrors(['title', 'indicators']);

        $this->assertDatabaseCount('reports', 0);
    }

    #[Test]
    public function a_browser_submit_with_an_unavailable_template_redirects_back_with_a_template_error(): void
    {
        $foreignTemplate = ReportTemplate::create([
            'name' => 'TPL-FOREIGN-ACTIVE',
            'module' => 'sakip',
            'is_active' => true,
            'instansi_id' => Instansi::factory()->create()->id,
        ]);

        $this->actingAs($this->collector)
            ->from(route('sakip.reports.create'))
            ->post(route('sakip.reports.store'), $this->formPayload(['template_id' => $foreignTemplate->id]))
            ->assertRedirect(route('sakip.reports.create'))
            ->assertSessionHasErrors('template_id');

        $this->assertDatabaseCount('reports', 0);
    }

    #[Test]
    public function json_callers_keep_their_json_contract(): void
    {
        $this->actingAs($this->collector)
            ->postJson(route('sakip.reports.store'), $this->formPayload())
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->actingAs($this->collector)
            ->postJson(route('sakip.reports.store'), $this->formPayload(['title' => '', 'indicators' => []]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['title', 'indicators']);
    }

    #[Test]
    public function super_admin_create_page_lists_indicators_from_every_instansi(): void
    {
        $this->actingAs($this->superAdmin())
            ->get(route('sakip.reports.create'))
            ->assertOk()
            ->assertSee('Indikator Uji Laporan', false);
    }

    #[Test]
    public function super_admin_browser_submit_resolves_instansi_from_the_selected_indicators(): void
    {
        $response = $this->actingAs($this->superAdmin())
            ->post(route('sakip.reports.store'), $this->formPayload(['title' => 'Laporan Super Admin']))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $report = Report::where('title', 'Laporan Super Admin')->firstOrFail();

        $this->assertSame($this->instansi->id, $report->instansi_id);
        $this->assertCount(1, $report->indicators);
        $response->assertRedirect(route('sakip.reports.index'));
    }

    #[Test]
    public function super_admin_who_carries_an_instansi_still_gets_the_report_tenant_from_the_selection(): void
    {
        // A Super Admin account may hold an instansi_id; the tenant must still
        // follow the selected indicators, not the account.
        $own = Instansi::factory()->create();
        /** @var User $admin */
        $admin = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => $own->id,
        ]);
        $admin->assignRole(Role::firstOrCreate(['name' => 'Super Admin'], ['guard_name' => 'web']));

        $this->actingAs($admin)
            ->post(route('sakip.reports.store'), $this->formPayload(['title' => 'Laporan Admin Berinstansi']))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $report = Report::where('title', 'Laporan Admin Berinstansi')->firstOrFail();

        $this->assertSame($this->instansi->id, $report->instansi_id);
        $this->assertNotSame($own->id, $report->instansi_id);
        $this->assertCount(1, $report->indicators);
    }

    #[Test]
    public function indicators_from_multiple_instansi_are_rejected_instead_of_crashing_on_instansi_id(): void
    {
        $foreignIndicator = PerformanceIndicator::factory()->create([
            'instansi_id' => Instansi::factory()->create()->id,
        ]);

        $this->actingAs($this->superAdmin())
            ->from(route('sakip.reports.create'))
            ->post(route('sakip.reports.store'), $this->formPayload([
                'indicators' => [$this->indicator->id, $foreignIndicator->id],
            ]))
            ->assertRedirect(route('sakip.reports.create'))
            ->assertSessionHasErrors('indicators');

        $this->assertDatabaseCount('reports', 0);
    }
}
