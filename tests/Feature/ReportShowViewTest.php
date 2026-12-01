<?php

namespace Tests\Feature;

use App\Models\Instansi;
use App\Models\PerformanceIndicator;
use App\Models\Permission;
use App\Models\Report;
use App\Models\Target;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The sakip.reports.show route and the "Lihat" link in the reports index both
 * existed, but resources/views/sakip/reports/show.blade.php did not and never
 * existed in the repository. ReportController::show() caught the
 * InvalidArgumentException and redirected back with the flash "Terjadi
 * kesalahan saat memuat detail laporan.", so the user saw a silent redirect
 * instead of the report.
 *
 * These tests pin the intended behaviour: an authorized user gets the report
 * detail page, and the page shows the data the controller already loads.
 */
class ReportShowViewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['sakip.reports.view', 'sakip.reports.download', 'sakip.admin'] as $name) {
            Permission::firstOrCreate(['name' => $name]);
        }
    }

    private function makeInstansi(): Instansi
    {
        return Instansi::factory()->create([
            'kode_instansi' => str()->random(8),
            'nama_instansi' => 'Instansi Pelaporan',
        ]);
    }

    private function makeUser(Instansi $instansi, array $permissions): User
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => $instansi->id,
        ]);
        $user->givePermissionTo($permissions);

        return $user;
    }

    private function makeReport(Instansi $instansi, User $user, bool $withIndicator = true): Report
    {
        $report = Report::forceCreate([
            'id' => str()->uuid(),
            'instansi_id' => $instansi->id,
            'generated_by' => $user->id,
            'created_by' => $user->id,
            'report_type' => 'quarterly_report',
            'title' => 'Laporan Triwulan I',
            'description' => 'Ringkasan kinerja triwulan pertama',
            'period' => '2026-01-01',
            'status' => 'completed',
            'generated_at' => now(),
        ]);

        if ($withIndicator) {
            $indicator = PerformanceIndicator::factory()->create([
                'instansi_id' => $instansi->id,
                'code' => 'PI-SHOW-001',
                'name' => 'Persentase Capaian Layanan',
                'measurement_unit' => 'Persentase',
            ]);
            $report->indicators()->attach($indicator->id);
        }

        return $report;
    }

    #[Test]
    public function authorized_user_sees_the_report_detail_page()
    {
        $instansi = $this->makeInstansi();
        $user = $this->makeUser($instansi, ['sakip.reports.view']);
        $report = $this->makeReport($instansi, $user);

        $response = $this->actingAs($user)->get(route('sakip.reports.show', $report));

        $response->assertOk();
        $response->assertSee('Laporan Triwulan I');
        $response->assertSee('Instansi Pelaporan');
    }

    #[Test]
    public function the_detail_page_lists_the_report_indicators()
    {
        $instansi = $this->makeInstansi();
        $user = $this->makeUser($instansi, ['sakip.reports.view']);
        $report = $this->makeReport($instansi, $user);

        $response = $this->actingAs($user)->get(route('sakip.reports.show', $report));

        $response->assertOk();
        $response->assertSee('PI-SHOW-001');
        $response->assertSee('Persentase Capaian Layanan');
    }

    #[Test]
    public function the_detail_page_renders_the_summary_figures()
    {
        $instansi = $this->makeInstansi();
        $user = $this->makeUser($instansi, ['sakip.reports.view']);
        $report = $this->makeReport($instansi, $user);

        $response = $this->actingAs($user)->get(route('sakip.reports.show', $report));

        $response->assertOk();
        // The summary labels the export view already renders.
        $response->assertSee('Total Indikator');
        $response->assertSee('Rata-rata Capaian');
    }

    #[Test]
    public function a_report_without_indicators_still_renders()
    {
        $instansi = $this->makeInstansi();
        $user = $this->makeUser($instansi, ['sakip.reports.view']);
        $report = $this->makeReport($instansi, $user, withIndicator: false);

        $response = $this->actingAs($user)->get(route('sakip.reports.show', $report));

        $response->assertOk();
        $response->assertSee('Laporan Triwulan I');
    }

    #[Test]
    public function user_without_the_view_permission_is_forbidden()
    {
        $instansi = $this->makeInstansi();
        $user = $this->makeUser($instansi, []);
        $report = $this->makeReport($instansi, $user);

        $this->actingAs($user)->get(route('sakip.reports.show', $report))->assertForbidden();
    }

    #[Test]
    public function user_from_another_instansi_cannot_reach_the_report()
    {
        $instansi = $this->makeInstansi();
        $otherInstansi = $this->makeInstansi();
        $owner = $this->makeUser($instansi, ['sakip.reports.view']);
        $report = $this->makeReport($instansi, $owner);

        $outsider = $this->makeUser($otherInstansi, ['sakip.reports.view']);

        // InstansiScope hides the record entirely, so route model binding
        // yields 404 for foreign-instansi reports (tenant isolation). This
        // matches the contract ReportDownloadTest already pins.
        $this->actingAs($outsider)->get(route('sakip.reports.show', $report))->assertNotFound();
    }

    #[Test]
    public function the_target_of_the_indicator_is_shown()
    {
        $instansi = $this->makeInstansi();
        $user = $this->makeUser($instansi, ['sakip.reports.view']);
        $report = $this->makeReport($instansi, $user);

        $indicator = $report->indicators()->firstOrFail();
        Target::factory()->create([
            'performance_indicator_id' => $indicator->id,
            'year' => 2026,
            'target_value' => 85,
            'status' => 'approved',
        ]);

        $response = $this->actingAs($user)->get(route('sakip.reports.show', $report));

        $response->assertOk();
        $response->assertSee('85');
    }
}
