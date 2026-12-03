<?php

namespace Tests\Feature;

use App\Models\Instansi;
use App\Models\Kegiatan;
use App\Models\Program;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * REGRESSION (ego-browser re-test, Phase 5): programs.sasaran_strategis_id is
 * nullable, but the Kegiatan and Program show views dereferenced the missing
 * relation and answered HTTP 500 for any program without a Sasaran Strategis.
 */
class ShowViewsWithoutSasaranStrategisTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Program $program;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $instansi = Instansi::factory()->create();
        $this->admin = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => $instansi->id,
        ]);
        $this->admin->assignRole('Super Admin');

        $this->program = Program::factory()->create([
            'instansi_id' => $instansi->id,
            'sasaran_strategis_id' => null,
        ]);
    }

    #[Test]
    public function kegiatan_show_renders_when_the_program_has_no_sasaran_strategis(): void
    {
        $kegiatan = Kegiatan::factory()->create(['program_id' => $this->program->id]);

        $this->actingAs($this->admin)
            ->get(route('sakip.kegiatan.show', $kegiatan))
            ->assertOk();
    }

    #[Test]
    public function program_show_renders_when_the_program_has_no_sasaran_strategis(): void
    {
        $this->actingAs($this->admin)
            ->get(route('sakip.program.show', $this->program))
            ->assertOk();
    }
}
