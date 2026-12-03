<?php

namespace Tests\Feature;

use App\Models\Instansi;
use App\Models\Permission;
use App\Models\Report;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * REGRESSION (ego-browser QA 2026-12-03, Phase 4 Ticket-010):
 * Inline approve form in reports/index omitted required approval_decision and
 * ReportController::approve() always returned raw 422/200 JSON to standard browser
 * form submissions. Row Unduh buttons also linked to sakip.reports.download even
 * when file_path was null, triggering raw 404 JSON instead of sakip.reports.export.
 */
class ReportApproveAndDownloadLinkTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = false;

    private Instansi $instansi;

    private Instansi $otherInstansi;

    private User $approver;

    private User $outsider;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'sakip.reports.view',
            'sakip.reports.approve',
            'sakip.reports.export',
            'sakip.reports.download',
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }

        $this->instansi = Instansi::factory()->create([
            'kode_instansi' => 'INST-RPT-A',
            'nama_instansi' => 'Dinas Pelaporan Alpha',
            'status' => 'aktif',
        ]);
        $this->otherInstansi = Instansi::factory()->create([
            'kode_instansi' => 'INST-RPT-B',
            'nama_instansi' => 'Dinas Pelaporan Beta',
            'status' => 'aktif',
        ]);

        $this->approver = User::factory()->create([
            'name' => 'Pimpinan Alpha',
            'email_verified_at' => now(),
            'instansi_id' => $this->instansi->id,
        ]);
        $this->approver->givePermissionTo([
            'sakip.reports.view',
            'sakip.reports.approve',
            'sakip.reports.export',
            'sakip.reports.download',
        ]);

        $this->outsider = User::factory()->create([
            'name' => 'Pimpinan Beta',
            'email_verified_at' => now(),
            'instansi_id' => $this->otherInstansi->id,
        ]);
        $this->outsider->givePermissionTo([
            'sakip.reports.view',
            'sakip.reports.approve',
            'sakip.reports.export',
            'sakip.reports.download',
        ]);
    }

    private function makeReport(array $overrides = []): Report
    {
        return Report::forceCreate(array_merge([
            'id' => (string) Str::uuid(),
            'instansi_id' => $this->instansi->id,
            'generated_by' => $this->approver->id,
            'created_by' => $this->approver->id,
            'report_type' => 'quarterly_report',
            'title' => 'Laporan Kinerja Triwulan',
            'description' => 'Ringkasan capaian kinerja',
            'period' => now()->format('Y').'-01-01',
            'status' => 'submitted',
            'file_path' => null,
            'file_format' => 'pdf',
            'generated_at' => now(),
        ], $overrides));
    }

    #[Test]
    public function test_html_approve_form_from_index_approves_report_and_redirects_with_flash(): void
    {
        $report = $this->makeReport();

        $indexResp = $this->actingAs($this->approver)->get(route('sakip.reports.index'));
        $indexResp->assertOk();
        $indexResp->assertSee('action="'.route('sakip.reports.approve', $report).'"', false);
        $indexResp->assertSee('<input type="hidden" name="approval_decision" value="approved">', false);

        $approveResp = $this->actingAs($this->approver)
            ->from(route('sakip.reports.index'))
            ->post(route('sakip.reports.approve', $report), [
                'approval_decision' => 'approved',
            ]);

        $approveResp->assertRedirect(route('sakip.reports.index'));
        $approveResp->assertSessionHas('success');

        $report->refresh();
        $this->assertSame('approved', $report->status);
        $this->assertSame($this->approver->id, $report->approver_id);
        $this->assertSame($this->approver->id, $report->updated_by);
        $this->assertSame('approved', $report->parameters['approval']['decision'] ?? null);

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->approver->id,
            'instansi_id' => $this->instansi->id,
            'action' => 'APPROVE',
            'module' => 'SAKIP',
        ]);

        // Missing approval_decision on HTML form redirects back with validation error instead of raw JSON
        $secondReport = $this->makeReport(['title' => 'Laporan Kedua']);
        $invalidHtml = $this->actingAs($this->approver)
            ->from(route('sakip.reports.index'))
            ->post(route('sakip.reports.approve', $secondReport), []);
        $invalidHtml->assertRedirect(route('sakip.reports.index'));
        $invalidHtml->assertSessionHasErrors('approval_decision');
        $this->assertSame('submitted', $secondReport->fresh()->status);
    }

    #[Test]
    public function test_json_approve_caller_still_receives_json_responses(): void
    {
        $report = $this->makeReport();

        $jsonOk = $this->actingAs($this->approver)->postJson(route('sakip.reports.approve', $report), [
            'approval_decision' => 'approved',
            'approval_notes' => 'Disetujui rapat evaluasi',
        ]);

        $jsonOk->assertOk()->assertJson([
            'success' => true,
            'data' => [
                'id' => $report->id,
                'status' => 'approved',
                'decision' => 'approved',
            ],
        ]);

        $report->refresh();
        $this->assertSame('Disetujui rapat evaluasi', $report->parameters['approval']['notes'] ?? null);

        $invalidJson = $this->actingAs($this->approver)->postJson(route('sakip.reports.approve', $report), [
            'approval_decision' => 'invalid',
        ]);
        $invalidJson->assertStatus(422)->assertJson(['success' => false]);

        $foreignResp = $this->actingAs($this->outsider)->postJson(route('sakip.reports.approve', $report), [
            'approval_decision' => 'approved',
        ]);
        $this->assertTrue(in_array($foreignResp->status(), [403, 404], true));
    }

    #[Test]
    public function test_index_links_null_file_path_reports_to_export_and_stored_file_reports_to_download(): void
    {
        $reportPdfFallback = $this->makeReport([
            'title' => 'Laporan PDF Fallback',
            'file_path' => null,
            'file_format' => 'pdf',
        ]);
        $reportExcelFallback = $this->makeReport([
            'title' => 'Laporan Excel Fallback',
            'file_path' => null,
            'file_format' => 'xlsx',
        ]);
        $reportStoredFile = $this->makeReport([
            'title' => 'Laporan File Tersimpan',
            'file_path' => 'reports/sample.pdf',
            'file_format' => 'pdf',
        ]);

        $response = $this->actingAs($this->approver)->get(route('sakip.reports.index'));
        $response->assertOk();

        $response->assertSee(route('sakip.reports.export', ['report' => $reportPdfFallback, 'format' => 'pdf']), false);
        $response->assertSee(route('sakip.reports.export', ['report' => $reportExcelFallback, 'format' => 'excel']), false);
        $response->assertSee(route('sakip.reports.download', $reportStoredFile), false);
        $response->assertDontSee(route('sakip.reports.download', $reportPdfFallback), false);
    }
}
