<?php

namespace Tests\Feature;

use App\Models\Instansi;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SasaranStrategis;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * REGRESSION (browser testing 2026-12-01): layouts/modern.blade.php already
 * renders success, error, warning and validation-error banners, while child
 * views repeated the same blocks inside @section('content'), so every flash
 * showed up twice on screen.
 */
class LayoutSingleAlertBannerTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = false;

    private Instansi $instansi;

    private SasaranStrategis $sasaran;

    private User $executive;

    protected function setUp(): void
    {
        parent::setUp();

        $this->instansi = Instansi::factory()->create();
        $this->sasaran = SasaranStrategis::create([
            'instansi_id' => $this->instansi->id,
            'kode_sasaran_strategis' => 'SS-'.str()->random(10),
            'nama_strategis' => 'Sasaran Strategis Banner',
            'status' => 'aktif',
        ]);

        $this->executive = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => $this->instansi->id,
        ]);
        $this->executive->assignRole(Role::firstOrCreate(['name' => 'Executive'], ['guard_name' => 'web']));
    }

    #[Test]
    public function success_flash_renders_one_banner_on_sasaran_strategis_index(): void
    {
        $html = $this->actingAs($this->executive)
            ->withSession(['success' => 'Sasaran Strategis berhasil ditambahkan.'])
            ->get(route('sakip.sasaran-strategis.index'))
            ->assertOk()
            ->getContent();

        $this->assertSame(1, substr_count($html, 'class="alert alert-success'), 'The success banner must render exactly once.');
    }

    #[Test]
    public function validation_errors_render_one_banner_on_program_create(): void
    {
        $this->actingAs($this->executive)
            ->from(route('sakip.program.create'))
            ->post(route('sakip.program.store'), ['instansi_id' => $this->instansi->id])
            ->assertSessionHasErrors(['kode_program', 'nama_program']);

        $html = $this->actingAs($this->executive)
            ->get(route('sakip.program.create'))
            ->assertOk()
            ->getContent();

        $this->assertSame(1, substr_count($html, 'class="alert alert-danger'), 'The validation banner must render exactly once.');
    }

    #[Test]
    public function validation_errors_render_one_banner_on_indicator_create(): void
    {
        $this->executive->givePermissionTo(Permission::firstOrCreate(['name' => 'create performance indicators']));

        $this->actingAs($this->executive)
            ->from(route('sakip.indicators.create'))
            ->post(route('sakip.indicators.store'), ['instansi_id' => $this->instansi->id])
            ->assertSessionHasErrors('name');

        $html = $this->actingAs($this->executive)
            ->get(route('sakip.indicators.create'))
            ->assertOk()
            ->getContent();

        $this->assertSame(1, substr_count($html, 'class="alert alert-danger'), 'The validation banner must render exactly once.');
    }
}
