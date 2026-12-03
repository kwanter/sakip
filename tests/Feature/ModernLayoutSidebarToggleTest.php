<?php

namespace Tests\Feature;

use App\Models\Instansi;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * REGRESSION (ego-browser QA 2026-12-03, Ticket-002):
 * layouts/modern.blade.php loads public/js/custom-scripts.js, which attaches
 * a click handler to #sidebarCollapseBtn, and then attaches a second inline
 * click listener in initSidebar() that immediately toggles .collapsed back off.
 */
class ModernLayoutSidebarToggleTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function modern_layout_delegates_desktop_sidebar_collapse_only_to_custom_scripts(): void
    {
        $instansi = Instansi::factory()->create();
        $role = Role::firstOrCreate(['name' => 'Super Admin'], ['guard_name' => 'web']);
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => $instansi->id,
        ]);
        $user->assignRole($role);

        $response = $this->actingAs($user)
            ->get(route('sakip.dashboard'))
            ->assertOk();

        $response->assertSee('id="sidebarCollapseBtn"', false);
        $response->assertSee('js/custom-scripts.js', false);
        $response->assertSee("mobileMenuBtn.addEventListener('click'", false);
        $response->assertSee("sidebarOverlay.addEventListener('click'", false);
        $response->assertDontSee('sidebarCollapseBtn.addEventListener', false);
    }
}
