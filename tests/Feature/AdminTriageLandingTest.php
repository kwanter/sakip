<?php

namespace Tests\Feature;

use App\Models\Assessment;
use App\Models\Instansi;
use App\Models\PerformanceData;
use App\Models\PerformanceIndicator;
use App\Models\Report;
use App\Models\User;
use App\Services\AdminTriageService;
use App\Support\ReportingPeriod;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ExtractsTriageMarkup;
use Tests\TestCase;

/**
 * Seam S3 — `GET /admin/dashboard` (Spec v1.3 §4.3, §4.4, §4.5).
 *
 * Cases: TC-028 … TC-032, TC-035 … TC-037, TC-042, TC-043, TC-051.
 */
class AdminTriageLandingTest extends TestCase
{
    use ExtractsTriageMarkup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-24 10:15:00'));
        Carbon::setTestNow(Carbon::parse('2026-09-24 10:15:00'));
    }

    protected function tearDown(): void
    {
        config()->set('sakip.reporting.active_year', null);
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    /**
     * TC-035 / AC-015 — the legitimate RED for finding C1: a verified holder of `admin.dashboard`
     * that is NOT a Super Admin must reach the landing (today the controller middleware answers 403).
     */
    public function test_permitted_non_super_admin_reaches_the_landing_with_200(): void
    {
        $response = $this->actingAs($this->permittedViewer())->get(route('admin.dashboard'));

        $response->assertOk();

        $content = $response->getContent();
        $this->assertStringContainsString('data-triage-figure="verification"', $content);
        $this->assertStringContainsString('Antrean Verifikasi', $content);
        $this->assertStringContainsString('Antrean Asesmen', $content);
        $this->assertStringContainsString('Antrean Laporan', $content);
    }

    /** TC-036 / AC-016 — a viewer without the permission is forbidden and leaks no triage copy. */
    public function test_viewer_without_the_permission_is_forbidden_and_leaks_no_triage_copy(): void
    {
        $viewer = User::factory()->create(['email_verified_at' => now()]);

        $response = $this->actingAs($viewer)->get(route('admin.dashboard'));

        $response->assertForbidden();

        $content = $response->getContent();
        $this->assertStringNotContainsString('Antrean Verifikasi', $content);
        $this->assertStringNotContainsString('Semua Instansi', $content);
        $this->assertStringNotContainsString('data-triage-region', $content);
    }

    /** TC-037 / AC-017 — the permitted viewer is served directly, never redirected. */
    public function test_permitted_viewer_is_not_redirected(): void
    {
        $response = $this->actingAs($this->permittedViewer())->get(route('admin.dashboard'));

        $this->assertFalse($response->isRedirect(), 'the landing must render, not bounce elsewhere');
        $response->assertOk();
    }

    /** TC-028 / AC-005 — the default request renders the current year and every basis label. */
    public function test_default_request_renders_current_year_and_every_basis_label(): void
    {
        $content = $this->actingAs($this->permittedViewer())
            ->get(route('admin.dashboard'))
            ->getContent();

        $this->assertStringContainsString('data-triage-period="current_year"', $content);
        $this->assertStringContainsString('data-triage-period-label', $content);
        $this->assertStringContainsString('Tahun 2026', $content);
        $this->assertStringContainsString('Tidak dibatasi periode', $content);
    }

    /** TC-029 / AC-006 — an unknown period falls back to the default without an error page. */
    public function test_invalid_period_value_falls_back_to_default_without_an_error_page(): void
    {
        $response = $this->actingAs($this->permittedViewer())
            ->get(route('admin.dashboard', ['period' => 'not-a-key']));

        $response->assertOk();

        $content = $response->getContent();
        $this->assertStringContainsString('data-triage-period="current_year"', $content);
        $this->assertStringContainsString('Tahun 2026', $content);
        $this->assertStringContainsString('Tidak dibatasi periode', $content);
    }

    /** TC-030 / AC-007 — an array-shaped `period` is rejected and the default is used (SEC-003). */
    public function test_array_period_input_is_rejected_and_falls_back_to_default(): void
    {
        $response = $this->actingAs($this->permittedViewer())
            ->get(route('admin.dashboard').'?period[]=current_month');

        $response->assertOk();
        $this->assertStringContainsString('data-triage-period="current_year"', $response->getContent());
    }

    /** TC-031 / SEC-003 — a hostile period value never reaches the page unvalidated. */
    public function test_hostile_period_value_falls_back_to_default_and_is_never_reflected(): void
    {
        $payload = 'current_year\'--"<b>boom</b>';

        $response = $this->actingAs($this->permittedViewer())
            ->get(route('admin.dashboard').'?period='.urlencode($payload));

        $response->assertOk();

        $content = $response->getContent();
        $this->assertStringContainsString('data-triage-period="current_year"', $content);
        $this->assertStringNotContainsString('boom', $content);
    }

    /** TC-032 / AC-008 — re-requesting the same URL yields the same period and the same figures. */
    public function test_repeated_request_for_the_same_period_is_reproducible(): void
    {
        $viewer = $this->permittedViewer();
        $url = route('admin.dashboard', ['period' => 'last_quarter']);

        $first = $this->actingAs($viewer)->get($url)->getContent();
        $second = $this->actingAs($viewer)->get($url)->getContent();

        $this->assertSame($first, $second, 'the same URL must render the same page');
        $this->assertStringContainsString('data-triage-period="last_quarter"', $first);
        $this->assertStringContainsString('Triwulan II 2026', $first);
    }

    /** TC-042 / §4.4 — the region carries its three attributes and each figure handle appears once. */
    public function test_triage_region_and_figure_handles_render_exactly_once_each(): void
    {
        $content = $this->actingAs($this->permittedViewer())
            ->get(route('admin.dashboard'))
            ->getContent();

        $this->assertSame(1, substr_count($content, 'data-triage-region'), 'one triage region');
        $this->assertSame(1, substr_count($content, 'data-triage-period="'), 'one period attribute');
        $this->assertSame(1, substr_count($content, 'data-triage-scope="'), 'one scope attribute');
        $this->assertSame(1, substr_count($content, 'data-triage-period-label'), 'one period label handle');

        foreach (['verification', 'assessment', 'report'] as $handle) {
            $this->assertSame(1, substr_count($content, 'data-triage-figure="'.$handle.'"'), "handle {$handle}");
        }
    }

    /** TC-043 / AC-029 — each figure name is rendered once inside its own anchor, with its basis. */
    public function test_each_figure_name_renders_once_in_its_own_anchor_with_its_basis_label(): void
    {
        $content = $this->actingAs($this->permittedViewer())
            ->get(route('admin.dashboard'))
            ->getContent();

        $expected = [
            'verification' => ['Antrean Verifikasi', 'Tahun 2026'],
            'assessment' => ['Antrean Asesmen', 'Tidak dibatasi periode'],
            'report' => ['Antrean Laporan', 'Tidak dibatasi periode'],
        ];

        foreach ($expected as $handle => [$name, $basis]) {
            $this->assertSame(1, substr_count($content, $name), "the name of {$handle} renders once");

            $anchor = $this->figureAnchor($content, $handle);

            $this->assertNotSame('', $anchor, "anchor {$handle} is extractable");
            $this->assertStringContainsString($name, $anchor, "name inside {$handle}");
            $this->assertStringContainsString($basis, $anchor, "basis inside {$handle}");
        }
    }

    /**
     * TC-051 / CON-004 — the selector is a GET form that exposes its declared handle and carries no
     * inline event handler.
     */
    public function test_selector_is_a_get_form_without_inline_event_handlers(): void
    {
        $content = $this->actingAs($this->permittedViewer())
            ->get(route('admin.dashboard'))
            ->getContent();

        $this->assertStringContainsString('Periode Pelaporan', $content);
        $this->assertStringContainsString('Terapkan', $content);
        $this->assertMatchesRegularExpression('/<form[^>]*method="GET"[^>]*>/i', $content);
        $this->assertStringNotContainsString('onchange=', $content);
        $this->assertStringNotContainsString('onsubmit=', $content);

        preg_match('/<section[^>]*data-triage-region[^>]*>(.*?)<\/section>/s', $content, $region);
        $regionHtml = $region[1] ?? '';
        $this->assertNotSame('', $regionHtml, 'the triage region must be extractable');
        $this->assertSame(1, substr_count($regionHtml, 'data-triage-period-select'), 'one declared selector handle');

        preg_match('/<form\b[^>]*>/i', $regionHtml, $form);
        $this->assertStringContainsString('method="GET"', $form[0] ?? '', 'the selector must submit as GET');
        $this->assertStringContainsString(
            route('admin.dashboard'),
            $form[0] ?? '',
            'the selector must submit back to the landing',
        );

        preg_match('/<select[^>]*data-triage-period-select[^>]*>(.*?)<\/select>/s', $regionHtml, $select);
        $this->assertNotSame('', $select[1] ?? '', 'the declared selector must be extractable');

        preg_match_all('/<option value="([^"]+)"([^>]*)>/', $select[1], $options, PREG_SET_ORDER);

        $this->assertSame(
            ReportingPeriod::KEYS,
            array_column($options, 1),
            'the five canonical keys must render in their declared order',
        );

        $selected = array_values(array_filter(
            $options,
            fn (array $option) => str_contains($option[2], 'selected'),
        ));

        $this->assertCount(1, $selected, 'exactly one option is marked selected');
        $this->assertSame('current_year', $selected[0][1], 'the resolved key is the selected one');
    }

    /** TC-033 / AC-013 — each viewer state renders its own scope handle and label. */
    public function test_scope_handle_and_label_match_the_viewer_state(): void
    {
        $agency = Instansi::factory()->create(['nama_instansi' => 'Dinas A']);

        $agencyContent = $this->actingAs($this->permittedViewerFor($agency))
            ->get(route('admin.dashboard'))
            ->getContent();

        $this->assertStringContainsString('data-triage-scope="agency"', $agencyContent);
        $this->assertStringContainsString('data-triage-scope-label', $agencyContent);
        $this->assertStringContainsString('Cakupan: Dinas A', $agencyContent);

        $crossContent = $this->actingAs($this->superAdminViewer())
            ->get(route('admin.dashboard'))
            ->getContent();

        $this->assertStringContainsString('data-triage-scope="cross_agency"', $crossContent);
        $this->assertStringContainsString('Cakupan: Semua Instansi', $crossContent);
    }

    /**
     * TC-072 / PRD §5.3 "Long agency names" + review `SPEC-B-06` — the scope chip is wired to truncate a
     * long agency name with an ellipsis instead of wrapping, without losing the value.
     *
     * The ellipsis itself is CSS and this repository installs no browser harness, so what CI can pin is
     * the markup contract that makes it true: the chip carries the truncation class and exposes the
     * untruncated name through `title`. The rendered appearance stays a manual check (review artifact §7).
     */
    public function test_long_agency_name_is_wired_for_ellipsis_truncation(): void
    {
        $longName = 'Dinas Pengelolaan Kinerja dan Keuangan Daerah Provinsi Sulawesi';
        $this->assertGreaterThan(40, strlen($longName), 'the fixture must exceed the PRD threshold');

        $agency = Instansi::factory()->create(['nama_instansi' => $longName]);

        $content = $this->actingAs($this->permittedViewerFor($agency))
            ->get(route('admin.dashboard'))
            ->getContent();

        preg_match('/<span[^>]*data-triage-scope-label[^>]*>/', $content, $chip);
        $this->assertNotSame('', $chip[0] ?? '', 'the scope chip must be rendered');

        $this->assertStringContainsString('triage-scope-chip', $chip[0], 'the chip must carry the truncation class');
        $this->assertStringContainsString('title="'.$longName.'"', $chip[0], 'the untruncated name must stay retrievable');
        $this->assertStringContainsString('Cakupan: '.$longName, $content, 'the name must not be cut server-side');
    }

    /** TC-034 / AC-014 — an unassigned viewer sees its own handle, three zeros, no `Semua Instansi`. */
    public function test_unassigned_viewer_renders_its_handle_with_zero_figures(): void
    {
        $content = $this->actingAs($this->permittedViewer())
            ->get(route('admin.dashboard'))
            ->getContent();

        preg_match('/<section[^>]*data-triage-region[^>]*>(.*?)<\/section>/s', $content, $region);

        $this->assertStringContainsString('data-triage-scope="unassigned"', $content);
        $this->assertStringContainsString('Cakupan: Instansi Belum Ditetapkan', $content);
        $this->assertStringNotContainsString('Semua Instansi', $content);
        $this->assertSame(3, substr_count($region[1] ?? '', 'stat-value">0<'), 'three zero-valued figures');
    }

    /** TC-044 / AC-027 — the period-independent anchors never claim the selected period. */
    public function test_assessment_and_report_anchors_never_claim_the_selected_period(): void
    {
        $content = $this->actingAs($this->permittedViewer())
            ->get(route('admin.dashboard', ['period' => 'last_quarter']))
            ->getContent();

        foreach (['assessment', 'report'] as $handle) {
            $anchor = $this->figureAnchor($content, $handle);

            $this->assertNotSame('', $anchor, "anchor {$handle} is extractable");
            $this->assertStringContainsString('Tidak dibatasi periode', $anchor, "basis of {$handle}");
            $this->assertStringNotContainsString('Triwulan II 2026', $anchor, "period label leaked into {$handle}");
        }

        $this->assertStringContainsString('Triwulan II 2026', $content, 'the verification figure states its period');
    }

    /** TC-049 / AC-033 — the removed telemetry and inventory copy is gone from the region. */
    public function test_removed_telemetry_and_inventory_copy_is_absent_from_the_triage_region(): void
    {
        $content = $this->actingAs($this->permittedViewer())
            ->get(route('admin.dashboard'))
            ->getContent();

        preg_match('/<section[^>]*data-triage-region[^>]*>(.*?)<\/section>/s', $content, $region);

        $this->assertNotSame('', $region[1] ?? '', 'the triage region must be extractable');
        $this->assertStringNotContainsString('Aktivitas Login (7 Hari)', $region[1]);
        $this->assertStringNotContainsString('Tervalidasi', $region[1]);
    }

    /** TC-050 / finding C-1 — the layout shell keeps its own copy, outside the asserted region. */
    public function test_layout_shell_copy_is_untouched_and_sits_outside_the_region(): void
    {
        // A Super Admin satisfies every sidebar gate, so the shell's own
        // sidebar section renders (F-05: the gates are per link now).
        $content = $this->actingAs($this->superAdminViewer())
            ->get(route('admin.dashboard'))
            ->getContent();

        preg_match('/<section[^>]*data-triage-region[^>]*>(.*?)<\/section>/s', $content, $region);

        $this->assertStringContainsString('Indikator Kinerja', $content, 'the shell still renders its own label');
        $this->assertStringNotContainsString('Indikator Kinerja', $region[1] ?? '');
    }

    /** TC-038 / AC-018 — the verification anchor carries the period only for a single-month selection. */
    public function test_verification_anchor_carries_the_period_only_for_single_month_selection(): void
    {
        $viewer = $this->permittedViewer();

        $yearlyContent = $this->actingAs($viewer)->get(route('admin.dashboard', ['period' => 'current_year']))->getContent();
        $yearlyHref = $this->figureHref($yearlyContent, 'verification');

        $this->assertSame(
            route('sakip.data-collection.index', ['validation_status' => 'submitted']),
            $yearlyHref,
            'a year selection cannot be expressed by the target filter, so no period is sent',
        );
        $this->assertStringContainsString('validation_status=submitted', $yearlyHref);
        $this->assertStringNotContainsString('period=', $yearlyHref);

        $monthlyContent = $this->actingAs($viewer)->get(route('admin.dashboard', ['period' => 'current_month']))->getContent();
        $monthlyHref = $this->figureHref($monthlyContent, 'verification');

        $this->assertSame(
            route('sakip.data-collection.index', ['validation_status' => 'submitted', 'period' => '2026-09']),
            $monthlyHref,
            'a single-month selection is expressible exactly',
        );
    }

    /** TC-039 / AC-019 — the assessment anchor always carries its status and never a period. */
    public function test_assessment_anchor_always_carries_pending_status_and_never_a_period(): void
    {
        $this->assertAnchorHoldsForEveryPeriod('assessment', ['status' => 'pending']);
    }

    /** TC-040 / AC-020 — the report anchor always carries its status and never a period. */
    public function test_report_anchor_always_carries_submitted_status_and_never_a_period(): void
    {
        $this->assertAnchorHoldsForEveryPeriod('report', ['status' => 'submitted']);
    }

    /** TC-041 / AC-021 — every figure href resolves to a reachable page, never 404 or 500. */
    public function test_every_figure_href_resolves_to_a_reachable_page(): void
    {
        $viewer = $this->superAdminViewer();
        $content = $this->actingAs($viewer)->get(route('admin.dashboard'))->getContent();

        foreach (['verification', 'assessment', 'report'] as $handle) {
            $path = parse_url($this->figureHref($content, $handle), PHP_URL_PATH) ?: '/';
            $status = $this->get($path)->getStatusCode();

            $this->assertContains($status, [200, 302], "href of {$handle} resolved with {$status}");
        }
    }

    /** TC-056 / §4.3 — no figure emits a parameter its target does not honour. */
    public function test_no_forbidden_target_parameter_is_ever_emitted_by_any_figure(): void
    {
        $content = $this->actingAs($this->superAdminViewer())
            ->get(route('admin.dashboard', ['period' => 'current_month']))
            ->getContent();

        foreach (['verification', 'assessment', 'report'] as $handle) {
            $href = $this->figureHref($content, $handle);

            foreach (['instansi=', 'category=', 'type=', 'priority='] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $href, "{$forbidden} in the {$handle} anchor");
            }
        }
    }

    private function assertAnchorHoldsForEveryPeriod(string $handle, array $parameters): void
    {
        $viewer = $this->permittedViewer();
        $resource = $handle === 'assessment' ? 'assessments' : 'reports';
        $expected = route("sakip.{$resource}.index", $parameters);

        foreach (ReportingPeriod::KEYS as $key) {
            $content = $this->actingAs($viewer)->get(route('admin.dashboard', ['period' => $key]))->getContent();
            $href = $this->figureHref($content, $handle);

            $this->assertSame($expected, $href, "href of {$handle} for {$key}");
            $this->assertStringNotContainsString('period=', $href, "period leaked into {$handle} for {$key}");
        }
    }

    /** TC-046 / AC-030 — an empty period is explained, and no empty strip is rendered. */
    public function test_empty_state_hides_the_attention_strip_and_explains_the_period(): void
    {
        $agency = Instansi::factory()->create(['nama_instansi' => 'Dinas Kosong']);

        $content = $this->actingAs($this->permittedViewerFor($agency))
            ->get(route('admin.dashboard'))
            ->getContent();

        $this->assertStringNotContainsString('data-triage-attention', $content);
        $this->assertStringNotContainsString('data-triage-signal', $content);
        $this->assertStringContainsString('data-triage-empty', $content);
        $this->assertStringContainsString('Belum ada pekerjaan tertunda pada periode ini.', $content);
    }

    /** TC-047 / AC-031 — one signal for the single non-empty queue, with exactly one action. */
    public function test_single_non_empty_queue_renders_exactly_one_signal_with_one_action(): void
    {
        $agency = $this->agencyWithSubmittedData(['2026-03']);

        $content = $this->actingAs($this->permittedViewerFor($agency))
            ->get(route('admin.dashboard'))
            ->getContent();

        $this->assertStringContainsString('data-triage-attention', $content);
        $this->assertSame(1, substr_count($content, 'data-triage-signal='), 'exactly one signal');
        $this->assertStringContainsString('data-triage-signal="verification"', $content);
        $this->assertSame(1, substr_count($content, 'Tinjau Antrean Verifikasi'), 'exactly one action');
        $this->assertStringNotContainsString('Tinjau Antrean Asesmen', $content);
        $this->assertStringNotContainsString('Tinjau Antrean Laporan', $content);
        $this->assertStringNotContainsString('data-triage-empty', $content);
    }

    /** TC-048 / AC-032 — switching periods toggles the strip and carries no value over. */
    public function test_switching_between_empty_and_non_empty_periods_carries_no_values_over(): void
    {
        $agency = $this->agencyWithSubmittedData(['2026-03', '2026-05']);
        $viewer = $this->permittedViewerFor($agency);

        $nonEmpty = $this->actingAs($viewer)->get(route('admin.dashboard', ['period' => 'current_year']))->getContent();
        $empty = $this->actingAs($viewer)->get(route('admin.dashboard', ['period' => 'current_month']))->getContent();

        $this->assertStringContainsString('data-triage-attention', $nonEmpty);
        $this->assertStringNotContainsString('data-triage-empty', $nonEmpty);
        $this->assertStringNotContainsString('data-triage-attention', $empty);
        $this->assertStringContainsString('data-triage-empty', $empty);

        $this->assertSame('2', $this->figureValue($nonEmpty, 'verification'));
        $this->assertSame('0', $this->figureValue($empty, 'verification'), 'no value carries over from the previous period');
    }

    /**
     * TC-045 / AC-028 — a period switch moves only the verification figure.
     *
     * Pin, not a RED: the assessment and report counts are already period-independent (A1/D9), so this
     * case is green on first write. Its falsifiability was proven by the TASK-101 mutation — temporarily
     * period-scoping `AdminTriageService::assessmentQuery()` makes it fail — and that mutation was
     * reverted before this commit.
     */
    public function test_switching_period_moves_only_the_verification_figure(): void
    {
        $agency = $this->agencyWithSubmittedData(['2026-03', '2025-03']);
        $viewer = $this->permittedViewerFor($agency);

        $row = PerformanceData::query()
            ->where('instansi_id', $agency->id)
            ->where('period', '2026-03')
            ->firstOrFail();
        Assessment::factory()->pending()->forPerformanceData($row->id)->create();

        // ReportFactory writes metadata columns the reports table does not have, so this fixture follows
        // the house idiom of AdminTriageServiceTest::newReportFor() instead.
        Report::forceCreate([
            'id' => (string) Str::uuid(),
            'instansi_id' => $agency->id,
            'generated_by' => $viewer->id,
            'report_type' => 'quarterly_report',
            'period' => '2026-Q3',
            'status' => 'submitted',
            'generated_at' => now(),
        ]);

        $yearly = $this->actingAs($viewer)->get(route('admin.dashboard', ['period' => 'current_year']))->getContent();
        $emptyMonth = $this->actingAs($viewer)->get(route('admin.dashboard', ['period' => 'current_month']))->getContent();

        $this->assertSame('1', $this->figureValue($yearly, 'verification'), 'the year window holds the 2026 row');
        $this->assertSame('0', $this->figureValue($emptyMonth, 'verification'), 'the month window holds no row');

        foreach (['assessment', 'report'] as $handle) {
            $this->assertSame(
                $this->figureValue($yearly, $handle),
                $this->figureValue($emptyMonth, $handle),
                "a period switch must not move the {$handle} figure (A1/D9)",
            );
            $this->assertNotSame(
                '0',
                $this->figureValue($yearly, $handle),
                "the {$handle} figure is non-zero, so the equality above is falsifiable",
            );

            foreach (['current_year' => $yearly, 'current_month' => $emptyMonth] as $key => $render) {
                $this->assertStringContainsString(
                    'Tidak dibatasi periode',
                    $this->figureAnchor($render, $handle),
                    "basis of {$handle} under {$key}",
                );
            }
        }
    }

    /** @param list<string> $periods */
    private function agencyWithSubmittedData(array $periods): Instansi
    {
        $agency = Instansi::factory()->create(['nama_instansi' => 'Dinas A']);

        foreach ($periods as $period) {
            PerformanceData::factory()->submitted()->forInstansi($agency->id)->forPeriod($period)->create([
                'performance_indicator_id' => PerformanceIndicator::factory()->create(['instansi_id' => $agency->id])->id,
            ]);
        }

        return $agency;
    }

    /** TC-052 / AC-034 + CON-003 — the domain-statement budget per viewer state. */
    public function test_domain_query_count_matches_the_expectation_for_each_viewer_state(): void
    {
        $agency = $this->agencyWithSubmittedData(['2026-03']);

        $counts = [
            'cross-agency' => $this->domainStatementsFor($this->superAdminViewer()),
            'agency-bound' => $this->domainStatementsFor($this->permittedViewerFor($agency)),
            'unassigned' => $this->domainStatementsFor($this->permittedViewer()),
        ];

        // Phase 2 adds one statement per layouts.modern render: the badge composer's count query.
        $this->assertSame(5, $counts['cross-agency'], '3 counts + 1 badge query + 1 recent-activity list');
        $this->assertSame(6, $counts['agency-bound'], '3 counts + 1 agency-name lookup + 1 badge query + 1 recent-activity list');
        $this->assertSame(1, $counts['unassigned'], '0 counts (short-circuit, badge included) + 1 recent-activity list');

        foreach ($counts as $state => $count) {
            $this->assertLessThanOrEqual(6, $count, "the ceiling was exceeded for {$state}");
        }
    }

    /** TC-053 / §6.2 invariant — a Super Admin render equals an unauthenticated service call (C-2). */
    public function test_super_admin_figures_equal_an_unauthenticated_service_call(): void
    {
        $this->agencyWithSubmittedData(['2026-03', '2025-03']);

        $superAdmin = $this->superAdminViewer();

        // Deliberately no actingAs(): with no authenticated user the ambient InstansiScope is a no-op,
        // so this call exercises the service's explicit cross-agency path rather than the ambient one.
        $direct = app(AdminTriageService::class)
            ->summaryFor($superAdmin, ReportingPeriod::fromKey('current_year'));

        $content = $this->actingAs($superAdmin)->get(route('admin.dashboard'))->getContent();

        $this->assertSame((string) $direct->verificationCount, $this->figureValue($content, 'verification'));
        $this->assertSame((string) $direct->assessmentCount, $this->figureValue($content, 'assessment'));
        $this->assertSame((string) $direct->reportCount, $this->figureValue($content, 'report'));
    }

    /** TC-054 / AC-037 — the queues hold the rows their figures counted (§5.0 matrix, D-S4). */
    public function test_verification_and_assessment_targets_agree_with_their_figures(): void
    {
        $agency = $this->agencyWithSubmittedData(['2026-03', '2026-09', '2025-03']);
        $viewer = $this->targetViewerFor($agency);

        $row = PerformanceData::query()->where('instansi_id', $agency->id)->firstOrFail();
        Assessment::factory()->pending()->forPerformanceData($row->id)->create();

        // Exact equality where the target filter can express the selection: a single month.
        $monthly = $this->actingAs($viewer)->get(route('admin.dashboard', ['period' => 'current_month']))->getContent();
        $monthlyFigure = (int) $this->figureValue($monthly, 'verification');
        $this->assertSame(1, $monthlyFigure);

        // The targets paginate at 15, so a figure <= 15 is compared exactly rather than contained.
        $monthlyTarget = $this->get($this->figureHref($monthly, 'verification'));
        $monthlyTarget->assertOk();
        $this->assertSame($monthlyFigure, $this->renderedRowCount($monthlyTarget->getContent()));

        // A year selection cannot be expressed by the target filter (D-S4), so the page may list more
        // rows than the figure counted: the assertion is containment of every counted row.
        $yearly = $this->actingAs($viewer)->get(route('admin.dashboard', ['period' => 'current_year']))->getContent();
        $yearlyTarget = $this->get($this->figureHref($yearly, 'verification'));
        $yearlyTarget->assertOk();

        $countedIds = PerformanceData::query()->submitted()
            ->whereBetween('period', ['2026-01', '2026-12'])
            ->where('instansi_id', $agency->id)
            ->pluck('id');

        foreach ($countedIds as $id) {
            $this->assertStringContainsString($id, $yearlyTarget->getContent(), 'every counted row is present');
        }

        $assessmentFigure = (int) $this->figureValue($yearly, 'assessment');
        $assessmentTarget = $this->get($this->figureHref($yearly, 'assessment'));
        $assessmentTarget->assertOk();
        $this->assertSame($assessmentFigure, $this->renderedRowCount($assessmentTarget->getContent()));
    }

    /** TC-055 / AC-038 (D-S8 resolved in Ticket-005): DataCollectionController@index now includes a cross-agency Super Admin branch, so the verification link renders the same submitted row counted by the cross-agency figure. */
    public function test_cross_agency_verification_link_renders_matching_queue_for_super_admin(): void
    {
        $this->agencyWithSubmittedData(['2026-03']);

        $content = $this->actingAs($this->superAdminViewer())->get(route('admin.dashboard'))->getContent();

        $this->assertSame('1', $this->figureValue($content, 'verification'), 'the cross-agency figure counts the work');

        $href = $this->figureHref($content, 'verification');
        $this->assertStringContainsString('validation_status=submitted', $href);

        $target = $this->get($href);

        $target->assertOk();
        $this->assertSame(1, $this->renderedRowCount($target->getContent()), 'D-S8 resolved: cross-agency Super Admin sees the matching submitted row');
    }

    private function domainStatementsFor(User $viewer): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->actingAs($viewer)->get(route('admin.dashboard'))->assertOk();

        $statements = collect(DB::getQueryLog())->filter(
            fn (array $query) => Str::contains(
                $query['query'],
                ['performance_data', 'assessments', 'reports', 'instansis', 'audit_logs'],
            ),
        );

        DB::disableQueryLog();

        return $statements->count();
    }
}
