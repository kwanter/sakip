<?php

namespace Tests\Feature;

use App\Models\Instansi;
use App\Models\PerformanceData;
use App\Models\PerformanceIndicator;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * REGRESSION (ego-browser re-test, Phase 5): GET /sakip/indicators/{indicator}
 * eager loaded a relationship named "target" that does not exist on
 * PerformanceData. The exception was swallowed, so the user was bounced back
 * to the index whenever the indicator had performance data in the current or
 * previous year.
 */
class IndicatorShowRendersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    #[Test]
    public function show_renders_for_an_indicator_with_current_year_performance_data(): void
    {
        $instansi = Instansi::factory()->create();
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => $instansi->id,
        ]);
        $user->assignRole('Super Admin');

        $indicator = PerformanceIndicator::factory()->create(['instansi_id' => $instansi->id]);
        PerformanceData::factory()->create([
            'performance_indicator_id' => $indicator->id,
            'created_by' => $user->id,
            'submitted_by' => $user->id,
            'period' => date('Y').'-01',
        ]);

        $this->actingAs($user)
            ->get(route('sakip.indicators.show', $indicator))
            ->assertOk()
            ->assertViewIs('sakip.indicators.show');
    }
}
