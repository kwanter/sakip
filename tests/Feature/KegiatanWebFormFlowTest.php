<?php

namespace Tests\Feature;

use App\Models\Instansi;
use App\Models\Kegiatan;
use App\Models\Program;
use App\Models\Role;
use App\Models\SasaranStrategis;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * REGRESSION (ego-browser QA 2026-12-03, Ticket-003):
 * KegiatanFormRequest and the Kegiatan Blade views used 'aktif' and wrong
 * field names (target_anggaran, mulai, selesai) instead of the database schema
 * columns (anggaran, tanggal_mulai, tanggal_selesai) and status vocabulary
 * (draft, berjalan, selesai, tunda). The Data Master sidebar also omitted the
 * Kegiatan navigation link.
 */
class KegiatanWebFormFlowTest extends TestCase
{
    use RefreshDatabase;

    private Instansi $instansi;

    private SasaranStrategis $sasaran;

    private Program $program;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->instansi = Instansi::factory()->create(['nama_instansi' => 'Instansi Kegiatan']);
        $this->sasaran = SasaranStrategis::create([
            'instansi_id' => $this->instansi->id,
            'kode_sasaran_strategis' => 'SS-KEG-001',
            'nama_strategis' => 'Sasaran Uji Kegiatan',
            'status' => 'aktif',
        ]);
        $this->program = Program::factory()->create([
            'instansi_id' => $this->instansi->id,
            'sasaran_strategis_id' => $this->sasaran->id,
            'nama_program' => 'Program Uji Kegiatan',
            'status' => 'aktif',
        ]);

        $role = Role::firstOrCreate(['name' => 'Super Admin'], ['guard_name' => 'web']);
        $this->superAdmin = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => $this->instansi->id,
        ]);
        $this->superAdmin->assignRole($role);
    }

    #[Test]
    public function create_and_edit_forms_offer_schema_status_vocabulary(): void
    {
        $kegiatan = Kegiatan::factory()->create([
            'program_id' => $this->program->id,
            'status' => 'draft',
        ]);

        foreach ([route('sakip.kegiatan.create'), route('sakip.kegiatan.edit', $kegiatan)] as $url) {
            $response = $this->actingAs($this->superAdmin)
                ->get($url)
                ->assertOk();

            $response->assertSee('value="draft"', false);
            $response->assertSee('value="berjalan"', false);
            $response->assertSee('value="selesai"', false);
            $response->assertSee('value="tunda"', false);
            $response->assertDontSee('value="aktif"', false);
        }
    }

    #[Test]
    public function storing_kegiatan_with_berjalan_status_persists_budget_and_dates(): void
    {
        $response = $this->actingAs($this->superAdmin)
            ->post(route('sakip.kegiatan.store'), [
                'program_id' => $this->program->id,
                'kode_kegiatan' => 'KEG-QA-001',
                'nama_kegiatan' => 'Kegiatan Operasional QA',
                'deskripsi' => 'Pengujian simpan kegiatan',
                'anggaran' => 25000000,
                'tanggal_mulai' => '2026-01-10',
                'tanggal_selesai' => '2026-06-30',
                'penanggung_jawab' => 'Koordinator QA',
                'status' => 'berjalan',
            ])
            ->assertSessionHasNoErrors();

        $kegiatan = Kegiatan::where('kode_kegiatan', 'KEG-QA-001')->firstOrFail();

        $response->assertRedirect(route('sakip.kegiatan.show', $kegiatan));

        $this->assertSame('berjalan', $kegiatan->status);
        $this->assertEquals(25000000.0, (float) $kegiatan->anggaran);
        $this->assertSame('2026-01-10', $kegiatan->tanggal_mulai?->format('Y-m-d'));
        $this->assertSame('2026-06-30', $kegiatan->tanggal_selesai?->format('Y-m-d'));

        $this->actingAs($this->superAdmin)
            ->get(route('sakip.kegiatan.show', $kegiatan))
            ->assertOk()
            ->assertSee('Berjalan', false);
    }

    #[Test]
    public function updating_kegiatan_to_tunda_status_persists_changes(): void
    {
        $kegiatan = Kegiatan::factory()->create([
            'program_id' => $this->program->id,
            'kode_kegiatan' => 'KEG-UPD-001',
            'status' => 'berjalan',
            'anggaran' => 10000000,
        ]);

        $response = $this->actingAs($this->superAdmin)
            ->put(route('sakip.kegiatan.update', $kegiatan), [
                'program_id' => $this->program->id,
                'kode_kegiatan' => 'KEG-UPD-001',
                'nama_kegiatan' => 'Kegiatan Diperbarui',
                'deskripsi' => 'Ditunda sementara',
                'anggaran' => 30000000,
                'tanggal_mulai' => '2026-02-01',
                'tanggal_selesai' => '2026-02-01',
                'penanggung_jawab' => 'Pejabat Pembuat Komitmen',
                'status' => 'tunda',
            ])
            ->assertSessionHasNoErrors();

        $response->assertRedirect(route('sakip.kegiatan.show', $kegiatan));

        $fresh = $kegiatan->fresh();
        $this->assertSame('tunda', $fresh->status);
        $this->assertEquals(30000000.0, (float) $fresh->anggaran);
        $this->assertSame('2026-02-01', $fresh->tanggal_mulai?->format('Y-m-d'));
        $this->assertSame('2026-02-01', $fresh->tanggal_selesai?->format('Y-m-d'));

        $this->actingAs($this->superAdmin)
            ->get(route('sakip.kegiatan.show', $fresh))
            ->assertOk()
            ->assertSee('Ditunda', false);
    }

    #[Test]
    public function invalid_aktif_status_fails_validation_instead_of_database_error(): void
    {
        $this->actingAs($this->superAdmin)
            ->post(route('sakip.kegiatan.store'), [
                'program_id' => $this->program->id,
                'kode_kegiatan' => 'KEG-BAD-001',
                'nama_kegiatan' => 'Kegiatan Status Lama',
                'anggaran' => 5000000,
                'status' => 'aktif',
            ])
            ->assertSessionHasErrors('status');

        $this->assertDatabaseMissing('kegiatans', [
            'kode_kegiatan' => 'KEG-BAD-001',
        ]);
    }

    #[Test]
    public function sidebar_data_master_includes_kegiatan_link(): void
    {
        $this->actingAs($this->superAdmin)
            ->get(route('sakip.dashboard'))
            ->assertOk()
            ->assertSee('href="'.route('sakip.kegiatan.index').'"', false);
    }
}
