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
 * REGRESSION (ego-browser re-test, Phase 5): the create form has submit buttons
 * named "action". A named control shadows the form.action property, so
 * fetch(form.action) posted to "/sakip/data-collection/[object RadioNodeList]".
 * Both the create and edit scripts must read the attribute instead. Feature
 * tests cannot execute JavaScript, so this pins the rendered script contract.
 */
class DataCollectionCreateSubmitContractTest extends TestCase
{
    use RefreshDatabase;

    private function createSuperAdmin(Instansi $instansi): User
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => $instansi->id,
        ]);
        $user->assignRole('Super Admin');

        return $user;
    }

    #[Test]
    public function create_script_reads_the_form_action_attribute_not_the_shadowed_property(): void
    {
        $instansi = Instansi::factory()->create();
        $user = $this->createSuperAdmin($instansi);

        $response = $this->actingAs($user)
            ->get(route('sakip.data-collection.create'))
            ->assertOk();

        $response->assertSee('name="action"', false);
        $response->assertDontSee('fetch(form.action', false);
        $response->assertSee("form.getAttribute('action')", false);
    }

    #[Test]
    public function edit_script_reads_the_form_action_attribute(): void
    {
        $instansi = Instansi::factory()->create();
        $user = $this->createSuperAdmin($instansi);
        $indicator = PerformanceIndicator::factory()->create(['instansi_id' => $instansi->id]);
        $performanceData = PerformanceData::factory()->create([
            'performance_indicator_id' => $indicator->id,
            'created_by' => $user->id,
            'submitted_by' => $user->id,
            'status' => 'draft',
            'period' => date('Y').'-01',
        ]);

        $response = $this->actingAs($user)
            ->get(route('sakip.data-collection.edit', $performanceData))
            ->assertOk();

        $response->assertDontSee('fetch(form.action', false);
        $response->assertSee("form.getAttribute('action')", false);
    }
}
