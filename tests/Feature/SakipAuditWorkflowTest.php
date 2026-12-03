<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Instansi;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * REGRESSION (ego-browser QA 2026-12-03, Phase 4 Ticket-011):
 * sakip/audit/index referenced non-existent App\Models\SakipAudit, fake columns
 * (event_type, auditable_type, auditable_id), unquoted UUIDs in showChanges(),
 * and missing routes sakip.audit.changes / sakip.audit.download-export, while
 * resources/views/sakip/audit/show.blade.php and exportToCSV/Excel/PDF bodies
 * were unimplemented stubs.
 */
class SakipAuditWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = false;

    private Instansi $instansiA;

    private Instansi $instansiB;

    private User $auditorA;

    private User $auditorB;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'view-audit-trails',
            'view-all-audit-logs',
            'export-audit-data',
            'view-audit-statistics',
            'view-compliance-reports',
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }

        $superAdminRole = Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
        $auditorRole = Role::firstOrCreate(['name' => 'Auditor', 'guard_name' => 'web']);

        $this->instansiA = Instansi::factory()->create([
            'kode_instansi' => 'INST-AUD-A',
            'nama_instansi' => 'Dinas Audit Alpha',
            'status' => 'aktif',
        ]);
        $this->instansiB = Instansi::factory()->create([
            'kode_instansi' => 'INST-AUD-B',
            'nama_instansi' => 'Dinas Audit Beta',
            'status' => 'aktif',
        ]);

        $this->superAdmin = User::factory()->create([
            'name' => 'Super Admin Audit',
            'email_verified_at' => now(),
            'instansi_id' => null,
        ]);
        $this->superAdmin->assignRole($superAdminRole);

        $this->auditorA = User::factory()->create([
            'name' => 'Auditor Alpha',
            'email_verified_at' => now(),
            'instansi_id' => $this->instansiA->id,
        ]);
        $this->auditorA->assignRole($auditorRole);
        $this->auditorA->givePermissionTo([
            'view-audit-trails',
            'export-audit-data',
            'view-audit-statistics',
            'view-compliance-reports',
        ]);

        $this->auditorB = User::factory()->create([
            'name' => 'Auditor Beta',
            'email_verified_at' => now(),
            'instansi_id' => $this->instansiB->id,
        ]);
        $this->auditorB->assignRole($auditorRole);
        $this->auditorB->givePermissionTo([
            'view-audit-trails',
            'export-audit-data',
            'view-audit-statistics',
            'view-compliance-reports',
        ]);
    }

    private function makeAuditLog(User $user, Instansi $instansi, array $overrides = []): AuditLog
    {
        return AuditLog::create(array_merge([
            'user_id' => $user->id,
            'instansi_id' => $instansi->id,
            'action' => 'UPDATE',
            'module' => 'SAKIP',
            'model_type' => 'App\\Models\\PerformanceData',
            'description' => 'Memperbarui data kinerja triwulan I',
            'old_values' => ['status' => 'draft', 'actual_value' => 70],
            'new_values' => ['status' => 'submitted', 'actual_value' => 88],
            'ip_address' => '127.0.0.1',
        ], $overrides));
    }

    #[Test]
    public function test_index_renders_real_audit_columns_export_controls_and_safe_changes_triggers(): void
    {
        $logA = $this->makeAuditLog($this->auditorA, $this->instansiA);

        $response = $this->actingAs($this->auditorA)->get(route('sakip.audit.index'));

        $response->assertOk();
        $response->assertSee('UPDATE');
        $response->assertSee('Memperbarui data kinerja triwulan I');
        $response->assertSee(route('sakip.audit.show-log', $logA), false);
        $response->assertSee(route('sakip.audit.changes', $logA), false);
        $response->assertSee(route('sakip.audit.export-report', ['format' => 'csv']), false);
        $response->assertDontSee('showChanges('.$logA->id.')', false);
    }

    #[Test]
    public function test_show_renders_audit_log_details_changes_and_enforces_tenant_isolation(): void
    {
        $logA = $this->makeAuditLog($this->auditorA, $this->instansiA);
        $logB = $this->makeAuditLog($this->auditorB, $this->instansiB, [
            'description' => 'Log rahasia Beta',
        ]);

        $showResp = $this->actingAs($this->auditorA)->get(route('sakip.audit.show-log', $logA));
        $showResp->assertOk();
        $showResp->assertSee('UPDATE');
        $showResp->assertSee('Auditor Alpha');
        $showResp->assertSee('Dinas Audit Alpha');
        $showResp->assertSee('Memperbarui data kinerja triwulan I');
        $showResp->assertSee('submitted');
        $showResp->assertDontSee('Log rahasia Beta');

        $this->assertFalse($this->auditorB->can('view', $logA));

        $foreignShow = $this->actingAs($this->auditorB)->get(route('sakip.audit.show-log', $logA));
        $this->assertTrue(in_array($foreignShow->status(), [403, 404], true));
        $this->assertNotNull($logB->id);
    }

    #[Test]
    public function test_changes_endpoint_returns_json_diff_and_denies_foreign_tenant(): void
    {
        $logA = $this->makeAuditLog($this->auditorA, $this->instansiA);

        $resp = $this->actingAs($this->auditorA)->getJson(route('sakip.audit.changes', $logA));
        $resp->assertOk()->assertJson([
            'success' => true,
            'data' => [
                'id' => $logA->id,
                'action' => 'UPDATE',
                'changes' => [
                    'status' => [
                        'old' => 'draft',
                        'new' => 'submitted',
                    ],
                ],
            ],
        ]);

        $foreignResp = $this->actingAs($this->auditorB)->getJson(route('sakip.audit.changes', $logA));
        $this->assertTrue(in_array($foreignResp->status(), [403, 404], true));
    }

    #[Test]
    public function test_export_csv_excel_and_pdf_write_real_files_sanitize_formulas_and_stream_safely(): void
    {
        Storage::fake('local');

        $this->makeAuditLog($this->auditorA, $this->instansiA, [
            'description' => "=CMD|' /C calc'!A0",
        ]);

        // 1) CSV export + formula neutralization + scoped download
        $csvExport = $this->actingAs($this->auditorA)->getJson(
            route('sakip.audit.export-report', ['format' => 'csv']),
        );
        $csvExport->assertOk()->assertJson(['success' => true]);
        $csvPath = $csvExport->json('data.file_path');
        $csvUrl = $csvExport->json('data.download_url');
        $this->assertNotEmpty($csvPath);
        $this->assertStringStartsWith('exports/audit/instansi_'.$this->instansiA->id.'/', $csvPath);
        Storage::disk('local')->assertExists($csvPath);

        $csvBytes = Storage::disk('local')->get($csvPath);
        $this->assertStringContainsString("'=CMD|' /C calc'!A0", $csvBytes);

        $csvDownload = $this->actingAs($this->auditorA)->get($csvUrl);
        $csvDownload->assertOk();
        $this->assertSame($csvBytes, $csvDownload->streamedContent());

        // Cross-tenant Auditor B cannot download Auditor A's exported file
        $crossTenantDownload = $this->actingAs($this->auditorB)->get($csvUrl);
        $crossTenantDownload->assertNotFound();

        // 2) Excel export + valid XLSX PK signature + download
        $xlsxExport = $this->actingAs($this->auditorA)->getJson(
            route('sakip.audit.export-report', ['format' => 'excel']),
        );
        $xlsxExport->assertOk()->assertJson(['success' => true]);
        $xlsxPath = $xlsxExport->json('data.file_path');
        Storage::disk('local')->assertExists($xlsxPath);
        $this->assertStringStartsWith('PK', Storage::disk('local')->get($xlsxPath));
        $this->actingAs($this->auditorA)->get($xlsxExport->json('data.download_url'))->assertOk();

        // 3) PDF export + valid %PDF- header + download
        $pdfExport = $this->actingAs($this->auditorA)->getJson(
            route('sakip.audit.export-report', ['format' => 'pdf']),
        );
        $pdfExport->assertOk()->assertJson(['success' => true]);
        $pdfPath = $pdfExport->json('data.file_path');
        Storage::disk('local')->assertExists($pdfPath);
        $this->assertStringStartsWith('%PDF-', Storage::disk('local')->get($pdfPath));
        $this->actingAs($this->auditorA)->get($pdfExport->json('data.download_url'))->assertOk();

        // 4) Path traversal and unsupported extension attempts are blocked
        $this->actingAs($this->auditorA)->get('/sakip/audit/download-export/evil.php')->assertStatus(400);
        $traversal = $this->actingAs($this->auditorA)->get('/sakip/audit/download-export/..%2F.env');
        $this->assertTrue(in_array($traversal->status(), [400, 404], true));
    }
}
