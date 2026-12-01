<?php

namespace Tests\Feature;

use App\Models\Instansi;
use App\Models\PerformanceData;
use App\Models\PerformanceIndicator;
use App\Models\Permission;
use App\Models\User;
use App\Services\ComplianceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * SakipAuditController called ComplianceService::getComplianceStatus(), a
 * method that did not exist, so GET /sakip/api/compliance-status answered 500
 * on every request.
 *
 * The same controller passed date('Y') as the period, while the compliance
 * checks compared performance_data.period with an exact match against the
 * `YYYY-MM` values the table stores. Every mandatory indicator was therefore
 * reported as missing data, and the audit dashboard showed a violation list
 * that did not exist.
 */
class ComplianceStatusTest extends TestCase
{
    use RefreshDatabase;

    private Instansi $instansi;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Permission::firstOrCreate(['name' => 'view-compliance-reports']);

        $this->instansi = Instansi::factory()->create();

        $this->user = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => $this->instansi->id,
        ]);
        $this->user->givePermissionTo('view-compliance-reports');
    }

    private function mandatoryIndicatorWithData(string $code): PerformanceIndicator
    {
        $indicator = PerformanceIndicator::factory()->create([
            'instansi_id' => $this->instansi->id,
            'code' => $code,
            'is_mandatory' => true,
        ]);

        PerformanceData::factory()->create([
            'performance_indicator_id' => $indicator->id,
            'instansi_id' => $this->instansi->id,
            'submitted_by' => $this->user->id,
            // The short form the table stores.
            'period' => now()->format('Y-m'),
            'actual_value' => 80,
            'status' => 'validated',
        ]);

        return $indicator;
    }

    #[Test]
    public function the_endpoint_answers_instead_of_erroring(): void
    {
        $this->actingAs($this->user)
            ->getJson(route('sakip.api.compliance-status'))
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'success',
                'data' => ['overall_score', 'total_violations', 'violations', 'recommendations'],
            ]);
    }

    #[Test]
    public function a_year_period_does_not_report_filled_indicators_as_missing(): void
    {
        $this->mandatoryIndicatorWithData('PI-COMP-001');

        $this->actingAs($this->user);

        $status = app(ComplianceService::class)->getComplianceStatus(
            $this->instansi->id,
            (string) now()->year,
        );

        $missing = array_filter(
            $status['violations'],
            fn (array $violation): bool => $violation['type'] === 'missing_data',
        );

        $this->assertSame(
            [],
            array_values($missing),
            'A mandatory indicator with data this year was reported as missing.',
        );
    }

    #[Test]
    public function a_month_period_still_narrows_the_check(): void
    {
        $indicator = $this->mandatoryIndicatorWithData('PI-COMP-002');

        // Data exists for the current month only; asking about a month with no
        // data must still report the indicator, so the range logic did not
        // simply stop filtering.
        $status = app(ComplianceService::class)->getComplianceStatus(
            $this->instansi->id,
            '2019-01',
        );

        $missing = array_filter(
            $status['violations'],
            fn (array $violation): bool => $violation['type'] === 'missing_data',
        );

        $this->assertNotSame([], array_values($missing));
        $this->assertSame($indicator->id, array_values($missing)[0]['indicator_id']);
    }

    #[Test]
    public function a_year_period_includes_legacy_full_date_rows(): void
    {
        // Legacy paths write Y-m-d. A bare '2026-12' upper bound excludes
        // '2026-12-01' under string comparison, so the row must still count.
        $indicator = PerformanceIndicator::factory()->create([
            'instansi_id' => $this->instansi->id,
            'code' => 'PI-COMP-003',
            'is_mandatory' => true,
        ]);

        PerformanceData::factory()->create([
            'performance_indicator_id' => $indicator->id,
            'instansi_id' => $this->instansi->id,
            'submitted_by' => $this->user->id,
            'period' => now()->year.'-12-01',
            'actual_value' => 80,
            'status' => 'validated',
        ]);

        $status = app(ComplianceService::class)->getComplianceStatus(
            $this->instansi->id,
            (string) now()->year,
        );

        $missing = array_filter(
            $status['violations'],
            fn (array $violation): bool => $violation['type'] === 'missing_data',
        );

        $this->assertSame([], array_values($missing));
    }

    #[Test]
    public function a_month_period_includes_legacy_full_date_rows(): void
    {
        $indicator = PerformanceIndicator::factory()->create([
            'instansi_id' => $this->instansi->id,
            'code' => 'PI-COMP-004',
            'is_mandatory' => true,
        ]);

        PerformanceData::factory()->create([
            'performance_indicator_id' => $indicator->id,
            'instansi_id' => $this->instansi->id,
            'submitted_by' => $this->user->id,
            'period' => now()->format('Y-m').'-15',
            'actual_value' => 80,
            'status' => 'validated',
        ]);

        $status = app(ComplianceService::class)->getComplianceStatus(
            $this->instansi->id,
            now()->format('Y-m'),
        );

        $missing = array_filter(
            $status['violations'],
            fn (array $violation): bool => $violation['type'] === 'missing_data',
        );

        $this->assertSame([], array_values($missing));
    }

    #[Test]
    public function a_super_admin_without_an_institution_gets_an_answer_not_an_error(): void
    {
        $superAdmin = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => null,
        ]);
        $superAdmin->givePermissionTo('view-compliance-reports');

        $this->actingAs($superAdmin)
            ->getJson(route('sakip.api.compliance-status'))
            ->assertOk()
            ->assertJsonPath('success', true);
    }
}
