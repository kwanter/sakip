<?php

namespace Tests\Feature;

use App\Models\Instansi;
use App\Models\PerformanceData;
use App\Models\PerformanceIndicator;
use App\Models\Report;
use App\Models\Target;
use App\Models\User;
use App\Services\ReportCalculationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * ReportCalculationService::getReportTrends() queried the column
 * `indicator_id`, but performance_data stores `performance_indicator_id`.
 * On MySQL that is "Unknown column"; on SQLite the double-quoted unknown
 * identifier degrades to a string literal, so the builder silently returned
 * zero rows and the unit suite could not see the bug.
 *
 * The same method averaged `performance_percentage`, a column the table does
 * not have, and filtered the period with strftime, which returns NULL for the
 * `YYYY-MM` period form the factory and legacy paths write.
 *
 * These tests pin the column names, the achievement computation and both
 * period formats.
 */
class ReportCalculationQueryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->instansi = Instansi::factory()->create([
            'kode_instansi' => str()->random(8),
            'nama_instansi' => 'Instansi Perhitungan',
        ]);
        $this->user = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => $this->instansi->id,
        ]);
    }

    private Instansi $instansi;

    private User $user;

    private function makeIndicator(): PerformanceIndicator
    {
        return PerformanceIndicator::factory()->create([
            'instansi_id' => $this->instansi->id,
            'code' => 'PI-TREND-001',
        ]);
    }

    private function makeReport(PerformanceIndicator $indicator): Report
    {
        $report = Report::forceCreate([
            'id' => str()->uuid(),
            'instansi_id' => $this->instansi->id,
            'generated_by' => $this->user->id,
            'created_by' => $this->user->id,
            'report_type' => 'quarterly_report',
            'title' => 'Laporan Tren',
            'period' => '2026-01-01',
            'status' => 'completed',
            'generated_at' => now(),
        ]);
        $report->indicators()->attach($indicator->id);

        return $report;
    }

    public static function periodFormats(): array
    {
        return [
            'year and month' => ['2026-03'],
            'full date' => ['2026-03-15'],
        ];
    }

    #[Test]
    #[DataProvider('periodFormats')]
    public function the_trend_of_a_report_counts_the_matching_performance_data(string $period)
    {
        $indicator = $this->makeIndicator();
        $report = $this->makeReport($indicator);

        Target::factory()->create([
            'performance_indicator_id' => $indicator->id,
            'year' => 2026,
            'target_value' => 100,
            'status' => 'approved',
        ]);

        PerformanceData::factory()->create([
            'performance_indicator_id' => $indicator->id,
            'instansi_id' => $this->instansi->id,
            'submitted_by' => $this->user->id,
            'period' => $period,
            'actual_value' => 80,
            'status' => 'validated',
        ]);

        $this->actingAs($this->user);

        $trends = app(ReportCalculationService::class)->getReportTrends($report);

        $march = collect($trends)->firstWhere('month', 'Mar');

        $this->assertNotNull($march, 'The trend list has no March entry.');
        $this->assertSame(1, $march['data_points']);
        $this->assertSame(80.0, $march['average_performance']);
    }

    #[Test]
    public function the_trend_computes_the_achievement_against_the_target()
    {
        $indicator = $this->makeIndicator();
        $report = $this->makeReport($indicator);

        Target::factory()->create([
            'performance_indicator_id' => $indicator->id,
            'year' => 2026,
            'target_value' => 100,
            'status' => 'approved',
        ]);

        PerformanceData::factory()->create([
            'performance_indicator_id' => $indicator->id,
            'instansi_id' => $this->instansi->id,
            'submitted_by' => $this->user->id,
            'period' => '2026-03',
            'actual_value' => 60,
            'status' => 'validated',
        ]);

        $this->actingAs($this->user);

        $trends = app(ReportCalculationService::class)->getReportTrends($report);

        $march = collect($trends)->firstWhere('month', 'Mar');

        $this->assertSame(60.0, $march['average_performance']);
    }

    #[Test]
    public function the_institution_benchmark_counts_rows_with_a_short_period()
    {
        $indicator = $this->makeIndicator();
        $report = $this->makeReport($indicator);

        Target::factory()->create([
            'performance_indicator_id' => $indicator->id,
            'year' => 2026,
            'target_value' => 100,
            'status' => 'approved',
        ]);

        PerformanceData::factory()->create([
            'performance_indicator_id' => $indicator->id,
            'instansi_id' => $this->instansi->id,
            'submitted_by' => $this->user->id,
            // The short form the factory and legacy paths write. whereYear()
            // yields NULL for it, so the benchmark used to read 0.0.
            'period' => '2026-05',
            'actual_value' => 90,
            'status' => 'validated',
        ]);

        $this->actingAs($this->user);

        $benchmarks = app(ReportCalculationService::class)->getReportBenchmarks($report);

        $this->assertSame(90.0, $benchmarks['institution']);
        $this->assertSame(90.0, $benchmarks['national']);
    }

    #[Test]
    public function the_regional_benchmark_is_unavailable_rather_than_zero()
    {
        $indicator = $this->makeIndicator();
        $report = $this->makeReport($indicator);

        $benchmarks = app(ReportCalculationService::class)->getReportBenchmarks($report);

        // instansis has no region_id, so there is no regional figure to
        // report. Null says "unavailable"; 0.0 would read as a measured zero.
        $this->assertNull($benchmarks['regional']);
    }

    #[Test]
    public function the_summary_counts_the_indicators_that_carry_data()
    {
        $indicator = $this->makeIndicator();
        $report = $this->makeReport($indicator);

        Target::factory()->create([
            'performance_indicator_id' => $indicator->id,
            'year' => 2026,
            'target_value' => 100,
            'status' => 'approved',
        ]);

        PerformanceData::factory()->create([
            'performance_indicator_id' => $indicator->id,
            'instansi_id' => $this->instansi->id,
            'submitted_by' => $this->user->id,
            'period' => '2026-03',
            'actual_value' => 80,
            'status' => 'validated',
        ]);

        $this->actingAs($this->user);

        $summary = app(ReportCalculationService::class)->calculateReportSummary($report);

        $this->assertSame(1, $summary['total_indicators']);
        $this->assertSame(1, $summary['indicators_with_data']);
        $this->assertSame(80.0, $summary['average_performance']);
    }
}
