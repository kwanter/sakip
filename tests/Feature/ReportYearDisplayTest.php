<?php

namespace Tests\Feature;

use App\Models\Instansi;
use App\Models\Permission;
use App\Models\Report;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * REGRESSION (ego-browser QA 2026-12-04, F-09): the report list rendered
 * `$report->year`, a column the schema never had, so "Tahun" always showed "-".
 * The year is derived from the stored period instead of adding a column.
 */
class ReportYearDisplayTest extends TestCase
{
    use RefreshDatabase;

    private Instansi $instansi;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Permission::firstOrCreate(['name' => 'sakip.reports.view', 'guard_name' => 'web']);

        $this->instansi = Instansi::factory()->create(['kode_instansi' => 'INST-RPT-YEAR']);

        $this->user = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => $this->instansi->id,
        ]);
        $this->user->givePermissionTo('sakip.reports.view');
    }

    private function makeReport(string $period, string $title): Report
    {
        return Report::forceCreate([
            'id' => str()->uuid(),
            'instansi_id' => $this->instansi->id,
            'generated_by' => $this->user->id,
            'created_by' => $this->user->id,
            'report_type' => 'quarterly_report',
            'title' => $title,
            'period' => $period,
            'status' => 'draft',
            'generated_at' => now(),
        ]);
    }

    public static function periodProvider(): array
    {
        return [
            'bare year' => ['2025', '2025'],
            'quarter form' => ['2025-Q1', '2025'],
            'month form' => ['2024-07', '2024'],
            'full date' => ['2023-11-01', '2023'],
        ];
    }

    #[Test]
    #[DataProvider('periodProvider')]
    public function the_accessor_derives_the_year_from_the_period(string $period, string $expectedYear): void
    {
        $this->assertSame($expectedYear, $this->makeReport($period, 'Laporan '.$period)->reporting_year);
    }

    #[Test]
    public function an_empty_period_renders_a_dash(): void
    {
        $report = $this->makeReport('', 'Laporan Tanpa Periode');

        $this->assertSame('-', $report->reporting_year);
    }

    #[Test]
    public function the_list_renders_the_derived_year(): void
    {
        $period = date('Y').'-01-01';

        $this->makeReport($period, 'Laporan Tahun Berjalan');

        $this->actingAs($this->user)
            ->get(route('sakip.reports.index'))
            ->assertOk()
            ->assertSee('Tahun Berjalan')
            ->assertSee('<td>'.date('Y').'</td>', false);
    }

    #[Test]
    public function the_accessor_never_reads_a_year_column(): void
    {
        $report = $this->makeReport('2025-Q3', 'Laporan Triwulan III');

        $this->assertSame('2025', $report->reporting_year);
        $this->assertArrayNotHasKey('year', $report->getAttributes());
    }
}
