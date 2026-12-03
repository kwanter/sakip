<?php

namespace Tests\Feature;

use App\Models\Instansi;
use App\Models\Kegiatan;
use App\Models\PerformanceIndicator;
use App\Models\Permission;
use App\Models\Program;
use App\Models\SasaranStrategis;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ParsesRenderedForms;
use Tests\TestCase;

/**
 * REGRESSION (browser testing 2026-12-01): the indicator form submits
 * measurement_type, but the column was never migrated and update() ignored
 * the field. The store() catch block also concatenated $e->getMessage()
 * into the flash, exposing raw SQL and the local database path to users.
 */
class IndicatorWebFormFlowTest extends TestCase
{
    use ParsesRenderedForms, RefreshDatabase;

    private Instansi $instansi;

    private SasaranStrategis $sasaran;

    private Program $program;

    private Kegiatan $kegiatan;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['create performance indicators', 'update performance indicators', 'view performance indicators'] as $name) {
            Permission::firstOrCreate(['name' => $name]);
        }

        $this->instansi = Instansi::factory()->create();
        $this->sasaran = SasaranStrategis::create([
            'instansi_id' => $this->instansi->id,
            'kode_sasaran_strategis' => 'SS-'.str()->random(10),
            'nama_strategis' => 'Sasaran Strategis Indikator',
            'status' => 'aktif',
        ]);
        $this->program = Program::factory()->create([
            'instansi_id' => $this->instansi->id,
            'sasaran_strategis_id' => $this->sasaran->id,
        ]);
        $this->kegiatan = Kegiatan::factory()->create(['program_id' => $this->program->id]);

        $this->user = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => $this->instansi->id,
        ]);
        $this->user->givePermissionTo(['create performance indicators', 'update performance indicators', 'view performance indicators']);
    }

    /** Exactly the fields resources/views/sakip/indicators/create.blade.php posts. */
    private function formPayload(array $overrides = []): array
    {
        return array_merge([
            'instansi_id' => $this->instansi->id,
            'code' => 'IK-'.str()->random(6),
            'name' => 'Indikator dari formulir web',
            'measurement_unit' => 'Persen',
            'measurement_type' => 'percentage',
            'sasaran_strategis_id' => $this->sasaran->id,
            'program_id' => $this->program->id,
            'kegiatan_id' => $this->kegiatan->id,
            'data_source' => 'Internal',
            'collection_method' => 'manual',
            'frequency' => 'monthly',
            'category' => 'output',
            'weight' => 50,
            'targets' => [[
                'year' => (int) date('Y'),
                'target_value' => 100,
            ]],
        ], $overrides);
    }

    #[Test]
    public function the_web_form_can_create_an_indicator_with_measurement_type(): void
    {
        $this->actingAs($this->user)
            ->post(route('sakip.indicators.store'), $this->formPayload())
            ->assertSessionHasNoErrors()
            ->assertSessionMissing('error')
            ->assertRedirect();

        $this->assertDatabaseHas('performance_indicators', [
            'instansi_id' => $this->instansi->id,
            'name' => 'Indikator dari formulir web',
            'measurement_type' => 'percentage',
        ]);
    }

    #[Test]
    public function the_web_form_can_update_measurement_type(): void
    {
        $indicator = PerformanceIndicator::factory()->create([
            'instansi_id' => $this->instansi->id,
            'category' => 'output',
            'collection_method' => 'manual',
            'frequency' => 'monthly',
            'weight' => 50,
        ]);

        $this->actingAs($this->user)
            ->put(route('sakip.indicators.update', $indicator), [
                'instansi_id' => $this->instansi->id,
                'code' => $indicator->code,
                'name' => 'Indikator diperbarui dari formulir',
                'measurement_unit' => 'Persen',
                'measurement_type' => 'ratio',
                'data_source' => 'Internal',
                'collection_method' => 'manual',
                'frequency' => 'monthly',
                'category' => 'output',
                'weight' => 60,
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertSame('ratio', $indicator->fresh()->measurement_type);
    }

    #[Test]
    public function an_invalid_measurement_type_is_rejected_on_update(): void
    {
        $indicator = PerformanceIndicator::factory()->create([
            'instansi_id' => $this->instansi->id,
            'category' => 'output',
            'collection_method' => 'manual',
            'frequency' => 'monthly',
            'weight' => 50,
        ]);

        $this->actingAs($this->user)
            ->put(route('sakip.indicators.update', $indicator), [
                'instansi_id' => $this->instansi->id,
                'code' => $indicator->code,
                'name' => $indicator->name,
                'measurement_unit' => 'Persen',
                'measurement_type' => 'bogus',
                'data_source' => 'Internal',
                'collection_method' => 'manual',
                'frequency' => 'monthly',
                'category' => 'output',
                'weight' => 60,
            ])
            ->assertSessionHasErrors('measurement_type');
    }

    #[Test]
    public function a_store_failure_never_leaks_exception_internals_in_the_flash(): void
    {
        PerformanceIndicator::creating(function () {
            throw new \RuntimeException('SQLSTATE[HY000]: General error: 1 no such column: measurement_type (/var/www/database/database.sqlite)');
        });

        $this->actingAs($this->user)
            ->from(route('sakip.indicators.create'))
            ->post(route('sakip.indicators.store'), $this->formPayload())
            ->assertSessionHasNoErrors()
            ->assertSessionHas('error')
            ->assertRedirect(route('sakip.indicators.create'));

        $flash = (string) session('error');

        $this->assertStringContainsString('Terjadi kesalahan saat menyimpan indikator kinerja', $flash);
        $this->assertStringNotContainsString('SQLSTATE', $flash);
        $this->assertStringNotContainsString('database.sqlite', $flash);
        $this->assertStringNotContainsString('/var/www', $flash);
    }

    #[Test]
    public function the_create_page_restores_cascade_and_target_values_after_a_validation_redirect(): void
    {
        $html = $this->actingAs($this->user)
            ->withSession(['_old_input' => [
                'instansi_id' => $this->instansi->id,
                'sasaran_strategis_id' => $this->sasaran->id,
                'program_id' => $this->program->id,
                'kegiatan_id' => $this->kegiatan->id,
                'targets' => [[
                    'year' => 2030,
                    'target_value' => '87.5',
                    'minimum_value' => '60',
                    'justification' => 'Dasar penetapan target',
                ], [
                    'year' => 2031,
                    'target_value' => '95',
                ]],
            ]])
            ->get(route('sakip.indicators.create'))
            ->assertOk()
            ->getContent();

        $this->assertSame($this->instansi->id, $this->selectedOption($html, '//*[@id="instansi_id"]'));
        $this->assertSame($this->sasaran->id, $this->selectedOption($html, '//*[@id="sasaran_strategis_id"]'));
        $this->assertSame($this->program->id, $this->selectedOption($html, '//*[@id="program_id"]'));
        $this->assertSame($this->kegiatan->id, $this->selectedOption($html, '//*[@id="kegiatan_id"]'));

        $this->assertSame('2030', $this->selectedOption($html, '//select[@name="targets[0][year]"]'));
        $this->assertSame('87.5', $this->fieldValue($html, '//input[@name="targets[0][target_value]"]'));
        $this->assertSame('60', $this->fieldValue($html, '//input[@name="targets[0][minimum_value]"]'));
        $this->assertSame('Dasar penetapan target', $this->fieldValue($html, '//textarea[@name="targets[0][justification]"]'));

        // Rows beyond the first are re-created client-side from this payload.
        $this->assertStringContainsString('"year":2031,"target_value":"95"', $html);
    }

    #[Test]
    public function a_foreign_program_in_old_input_does_not_disclose_its_kegiatans(): void
    {
        $foreignProgram = Program::factory()->create([
            'instansi_id' => Instansi::factory()->create()->id,
        ]);
        Kegiatan::factory()->create([
            'program_id' => $foreignProgram->id,
            'nama_kegiatan' => 'KEGIATAN ASING RAHASIA',
        ]);

        $html = $this->actingAs($this->user)
            ->withSession(['_old_input' => [
                'instansi_id' => $this->instansi->id,
                'program_id' => $foreignProgram->id,
            ]])
            ->get(route('sakip.indicators.create'))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('KEGIATAN ASING RAHASIA', $html);
    }

    #[Test]
    public function edit_form_renders_weight_and_server_populated_cascade_options(): void
    {
        $indicator = PerformanceIndicator::factory()->create([
            'instansi_id' => $this->instansi->id,
            'sasaran_strategis_id' => $this->sasaran->id,
            'program_id' => $this->program->id,
            'kegiatan_id' => $this->kegiatan->id,
            'weight' => 25,
            'category' => 'output',
            'collection_method' => 'manual',
            'frequency' => 'monthly',
        ]);

        $html = $this->actingAs($this->user)
            ->get(route('sakip.indicators.edit', $indicator))
            ->assertOk()
            ->getContent();

        $this->assertSame(25.0, (float) $this->fieldValue($html, '//input[@name="weight"]'));
        $this->assertSame($this->sasaran->id, $this->selectedOption($html, '//*[@id="sasaran_strategis_id"]'));
        $this->assertSame($this->program->id, $this->selectedOption($html, '//*[@id="program_id"]'));
        $this->assertSame($this->kegiatan->id, $this->selectedOption($html, '//*[@id="kegiatan_id"]'));
        $this->assertStringNotContainsString('setTimeout(() =>', $html);
        $this->assertStringNotContainsString('loadProgram(sasaranId)', $html);
    }

    #[Test]
    public function submitting_edit_form_persists_weight_and_cascade_links(): void
    {
        $indicator = PerformanceIndicator::factory()->create([
            'instansi_id' => $this->instansi->id,
            'category' => 'output',
            'collection_method' => 'manual',
            'frequency' => 'monthly',
            'weight' => 25,
        ]);

        $this->actingAs($this->user)
            ->put(route('sakip.indicators.update', $indicator), [
                'instansi_id' => $this->instansi->id,
                'code' => $indicator->code,
                'name' => 'Indikator Lengkap Diperbarui',
                'measurement_unit' => 'Persen',
                'measurement_type' => 'percentage',
                'data_source' => 'Internal',
                'collection_method' => 'manual',
                'frequency' => 'monthly',
                'category' => 'output',
                'weight' => 35,
                'sasaran_strategis_id' => $this->sasaran->id,
                'program_id' => $this->program->id,
                'kegiatan_id' => $this->kegiatan->id,
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('sakip.indicators.show', $indicator));

        $fresh = $indicator->fresh();
        $this->assertSame(35.0, (float) $fresh->weight);
        $this->assertSame($this->sasaran->id, $fresh->sasaran_strategis_id);
        $this->assertSame($this->program->id, $fresh->program_id);
        $this->assertSame($this->kegiatan->id, $fresh->kegiatan_id);
    }

    #[Test]
    public function update_rejects_foreign_tenant_cascade_parents(): void
    {
        $foreignInstansi = Instansi::factory()->create();
        $foreignSasaran = SasaranStrategis::create([
            'instansi_id' => $foreignInstansi->id,
            'kode_sasaran_strategis' => 'SS-FRG-'.str()->random(6),
            'nama_strategis' => 'Sasaran Asing',
            'status' => 'aktif',
        ]);
        $foreignProgram = Program::factory()->create([
            'instansi_id' => $foreignInstansi->id,
            'sasaran_strategis_id' => $foreignSasaran->id,
        ]);
        $foreignKegiatan = Kegiatan::factory()->create([
            'program_id' => $foreignProgram->id,
        ]);

        $indicator = PerformanceIndicator::factory()->create([
            'instansi_id' => $this->instansi->id,
            'category' => 'output',
            'collection_method' => 'manual',
            'frequency' => 'monthly',
            'weight' => 25,
        ]);

        $this->actingAs($this->user)
            ->put(route('sakip.indicators.update', $indicator), [
                'instansi_id' => $this->instansi->id,
                'code' => $indicator->code,
                'name' => $indicator->name,
                'measurement_unit' => 'Persen',
                'data_source' => 'Internal',
                'collection_method' => 'manual',
                'frequency' => 'monthly',
                'category' => 'output',
                'weight' => 30,
                'sasaran_strategis_id' => $foreignSasaran->id,
                'program_id' => $foreignProgram->id,
                'kegiatan_id' => $foreignKegiatan->id,
            ])
            ->assertSessionHasErrors([
                'sasaran_strategis_id',
                'program_id',
                'kegiatan_id',
            ]);
    }
}
