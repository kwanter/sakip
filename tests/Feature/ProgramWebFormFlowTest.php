<?php

namespace Tests\Feature;

use App\Models\Instansi;
use App\Models\Program;
use App\Models\Role;
use App\Models\SasaranStrategis;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ParsesRenderedForms;
use Tests\TestCase;

/**
 * REGRESSION (browser testing 2026-12-01): the Program Blade forms submit
 * tahun, anggaran and penanggung_jawab, but ProgramFormRequest demanded
 * tahun_mulai/tahun_selesai, so every UI submit was rejected, and the
 * validation redirect emptied the cascaded Sasaran Strategis dropdown.
 */
class ProgramWebFormFlowTest extends TestCase
{
    use ParsesRenderedForms, RefreshDatabase;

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
            'nama_strategis' => 'Sasaran Strategis Formulir',
            'status' => 'aktif',
        ]);

        $this->executive = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => $this->instansi->id,
        ]);
        $this->executive->assignRole(Role::firstOrCreate(['name' => 'Executive'], ['guard_name' => 'web']));
    }

    /** Exactly the fields resources/views/sakip/program/create.blade.php posts. */
    private function formPayload(array $overrides = []): array
    {
        return array_merge([
            'instansi_id' => $this->instansi->id,
            'sasaran_strategis_id' => $this->sasaran->id,
            'kode_program' => 'PRG-'.str()->random(8),
            'nama_program' => 'Program dari formulir web',
            'deskripsi' => 'Dibuat melalui browser',
            'status' => 'aktif',
            'tahun' => 2026,
            'anggaran' => 7500000,
            'penanggung_jawab' => 'Budi Santoso',
        ], $overrides);
    }

    #[Test]
    public function the_web_form_can_create_a_program_with_tahun_anggaran_and_penanggung_jawab(): void
    {
        $this->actingAs($this->executive)
            ->post(route('sakip.program.store'), $this->formPayload())
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertDatabaseHas('programs', [
            'instansi_id' => $this->instansi->id,
            'sasaran_strategis_id' => $this->sasaran->id,
            'nama_program' => 'Program dari formulir web',
            'tahun' => 2026,
            'anggaran' => 7500000,
            'penanggung_jawab' => 'Budi Santoso',
        ]);
    }

    #[Test]
    public function the_web_form_can_update_a_program_with_tahun_anggaran_and_penanggung_jawab(): void
    {
        $program = Program::factory()->create([
            'instansi_id' => $this->instansi->id,
            'sasaran_strategis_id' => $this->sasaran->id,
            'tahun' => 2024,
        ]);

        $this->actingAs($this->executive)
            ->put(route('sakip.program.update', $program), $this->formPayload([
                'kode_program' => $program->kode_program,
                'nama_program' => 'Program diperbarui dari formulir',
                'tahun' => 2027,
                'anggaran' => 12500000,
                'penanggung_jawab' => 'Siti Aminah',
            ]))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertDatabaseHas('programs', [
            'id' => $program->id,
            'nama_program' => 'Program diperbarui dari formulir',
            'tahun' => 2027,
            'anggaran' => 12500000,
            'penanggung_jawab' => 'Siti Aminah',
        ]);
    }

    #[Test]
    public function the_create_page_restores_the_sasaran_strategis_selection_after_a_validation_redirect(): void
    {
        $html = $this->actingAs($this->executive)
            ->withSession(['_old_input' => [
                'instansi_id' => $this->instansi->id,
                'sasaran_strategis_id' => $this->sasaran->id,
            ]])
            ->get(route('sakip.program.create'))
            ->assertOk()
            ->getContent();

        $this->assertSame($this->instansi->id, $this->selectedOption($html, '//*[@id="instansi_id"]'));
        $this->assertSame($this->sasaran->id, $this->selectedOption($html, '//*[@id="sasaran_strategis_id"]'));
    }

    #[Test]
    public function a_legacy_json_create_with_only_the_year_range_derives_tahun(): void
    {
        $payload = $this->formPayload();
        unset($payload['tahun'], $payload['anggaran'], $payload['penanggung_jawab']);

        $this->actingAs($this->executive)
            ->postJson(route('sakip.program.store'), $payload + [
                'tahun_mulai' => 2026,
                'tahun_selesai' => 2027,
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('programs', [
            'kode_program' => $payload['kode_program'],
            'tahun' => 2026,
        ]);
    }

    #[Test]
    public function a_null_tahun_next_to_the_year_range_is_a_validation_error_not_a_database_error(): void
    {
        $this->actingAs($this->executive)
            ->postJson(route('sakip.program.store'), $this->formPayload([
                'tahun' => null,
                'tahun_mulai' => 2026,
                'tahun_selesai' => 2027,
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('tahun');

        $this->assertDatabaseCount('programs', 0);
    }

    #[Test]
    public function a_store_failure_never_leaks_exception_internals_in_the_flash(): void
    {
        Program::creating(function () {
            throw new \RuntimeException('SQLSTATE[HY000]: General error: 1 no such column (/var/www/database/database.sqlite)');
        });

        $this->actingAs($this->executive)
            ->from(route('sakip.program.create'))
            ->post(route('sakip.program.store'), $this->formPayload())
            ->assertSessionHasNoErrors()
            ->assertSessionHas('error');

        $flash = (string) session('error');

        $this->assertStringContainsString('Terjadi kesalahan saat menyimpan data program.', $flash);
        $this->assertStringNotContainsString('SQLSTATE', $flash);
        $this->assertStringNotContainsString('/var/www', $flash);
    }
}
