<?php

namespace Tests\Feature;

use App\Models\Instansi;
use App\Models\PerformanceIndicator;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * REGRESSION (ego-browser QA 2026-12-03, Ticket-001):
 * PerformanceIndicatorPolicy called Spatie's throwing hasPermissionTo(),
 * turning missing space-separated permission rows into HTTP 500 errors on
 * GET /sakip/indicators and dashboard quick-action checks. Additionally,
 * InstansiPolicy::viewAny() allowed every authenticated user even though
 * Data Master is restricted to authorized roles (DEC-004).
 */
class IndicatorPolicyAndInstansiAccessTest extends TestCase
{
    use RefreshDatabase;

    private Instansi $instansiA;

    private Instansi $instansiB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->instansiA = Instansi::factory()->create(['nama_instansi' => 'Instansi Alpha']);
        $this->instansiB = Instansi::factory()->create(['nama_instansi' => 'Instansi Beta']);
    }

    private function userWithRole(string $role, ?Instansi $instansi = null): User
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => $instansi?->id ?? $this->instansiA->id,
        ]);
        $user->assignRole($role);

        return $user;
    }

    #[Test]
    public function data_collector_receives_forbidden_instead_of_server_error_on_indicators_index(): void
    {
        $collector = $this->userWithRole('Data Collector');

        $this->actingAs($collector)
            ->get(route('sakip.indicators.index'))
            ->assertForbidden();

        $this->assertFalse($collector->can('create', PerformanceIndicator::class));

        $this->actingAs($collector)
            ->get(route('sakip.dashboard'))
            ->assertOk();
    }

    #[Test]
    public function executive_with_seeded_view_permission_can_access_indicators_index_and_own_indicator(): void
    {
        $executive = $this->userWithRole('Executive');

        $own = PerformanceIndicator::factory()->create([
            'instansi_id' => $this->instansiA->id,
            'name' => 'Indikator Instansi Alpha',
        ]);
        $foreign = PerformanceIndicator::factory()->create([
            'instansi_id' => $this->instansiB->id,
            'name' => 'Indikator Instansi Beta',
        ]);

        $this->actingAs($executive)
            ->get(route('sakip.indicators.index'))
            ->assertOk()
            ->assertSee('Indikator Instansi Alpha', false)
            ->assertDontSee('Indikator Instansi Beta', false);

        $this->actingAs($executive)
            ->get(route('sakip.indicators.show', $own))
            ->assertOk();

        $this->assertFalse($executive->can('view', $foreign));

        $this->actingAs($executive)
            ->get(route('sakip.indicators.show', $foreign))
            ->assertNotFound();
    }

    #[Test]
    public function data_collector_and_collector_are_forbidden_from_instansi_index(): void
    {
        $dataCollector = $this->userWithRole('Data Collector');
        $collector = $this->userWithRole('Collector');

        $this->actingAs($dataCollector)
            ->get(route('sakip.instansi.index'))
            ->assertForbidden();

        $this->actingAs($collector)
            ->get(route('sakip.instansi.index'))
            ->assertForbidden();
    }

    #[Test]
    public function authorized_master_data_roles_retain_instansi_index_access(): void
    {
        foreach (['Super Admin', 'Executive', 'Government Official', 'Assessor'] as $role) {
            $user = $this->userWithRole($role);

            $this->actingAs($user)
                ->get(route('sakip.instansi.index'))
                ->assertOk();
        }
    }
}
