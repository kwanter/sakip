<?php

namespace Tests\Feature;

use App\Models\Report;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Report::getPeriodDisplayAttribute() ran strtotime('2024-Q1-01') for quarterly
 * reports. strtotime() cannot parse a quarter and returns false, so date()
 * rendered the Unix epoch and every quarterly report was labelled
 * "January 1970".
 */
class ReportPeriodDisplayTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function periods(): array
    {
        return [
            'quarterly Q1' => ['quarterly', '2024-Q1', 'Triwulan I 2024'],
            'quarterly Q2' => ['quarterly', '2024-Q2', 'Triwulan II 2024'],
            'quarterly Q3' => ['quarterly', '2024-Q3', 'Triwulan III 2024'],
            'quarterly Q4' => ['quarterly', '2024-Q4', 'Triwulan IV 2024'],
            'monthly hyphen form' => ['monthly', '2026-03', 'March 2026'],
            'annual' => ['annual', '2026', '2026'],
        ];
    }

    #[Test]
    #[DataProvider('periods')]
    public function the_period_renders_readably(string $type, string $period, string $expected): void
    {
        $report = new Report(['report_type' => $type, 'period' => $period]);

        $this->assertSame($expected, $report->period_display);
    }

    #[Test]
    public function a_quarter_never_renders_the_1970_epoch(): void
    {
        $report = new Report(['report_type' => 'quarterly', 'period' => '2024-Q1']);

        $this->assertStringNotContainsString('1970', $report->period_display);
    }

    #[Test]
    public function an_unparseable_period_never_renders_the_1970_epoch(): void
    {
        // Only the exact YYYY-Qn shape is recognised, but any quarterly or
        // monthly period that strtotime() cannot read used to fall through to
        // date('F Y', false) and render the epoch again.
        foreach (['Q1 2024', '2024-Q1 ', 'Triwulan I 2024', 'garbage'] as $period) {
            foreach (['quarterly', 'monthly', 'annual'] as $type) {
                $report = new Report(['report_type' => $type, 'period' => $period]);

                $this->assertStringNotContainsString(
                    '1970',
                    $report->period_display,
                    "{$type} / '{$period}' rendered the Unix epoch.",
                );
            }
        }
    }

    #[Test]
    public function an_unrecognised_period_falls_back_to_the_stored_value(): void
    {
        $report = new Report(['report_type' => 'custom', 'period' => 'Tahun Anggaran 2026']);

        $this->assertSame('Tahun Anggaran 2026', $report->period_display);
    }
}
