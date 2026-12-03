<?php

namespace Tests\Feature;

use App\Models\Instansi;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * REGRESSION (ego-browser QA 2026-12-03, Phase 4 Ticket-012):
 * MaintenanceController::index() returned view('admin.maintenance.index',
 * compact('backups')), which did not exist on disk and caused an HTTP 500
 * when visiting GET /admin/settings/maintenance.
 */
class AdminMaintenanceViewTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = false;

    #[Test]
    public function test_super_admin_can_view_maintenance_dashboard_with_actions_and_backup_list(): void
    {
        Permission::firstOrCreate(['name' => 'admin.settings', 'guard_name' => 'web']);
        Permission::firstOrCreate(['name' => 'manage-system-maintenance', 'guard_name' => 'web']);
        $superAdminRole = Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);

        $superAdmin = User::factory()->create([
            'name' => 'Super Admin Maintenance',
            'email_verified_at' => now(),
            'instansi_id' => null,
        ]);
        $superAdmin->assignRole($superAdminRole);

        $response = $this->actingAs($superAdmin)->get(route('admin.maintenance.index'));

        $response->assertOk();
        $response->assertSee('Pemeliharaan Sistem');
        $response->assertSee(route('admin.maintenance.clear-cache'), false);
        $response->assertSee(route('admin.maintenance.optimize'), false);
        $response->assertSee(route('admin.maintenance.backup'), false);
        $response->assertSee(route('admin.maintenance.health'), false);

        // Verify backup rows render with download and delete endpoints cleanly
        $backupDir = storage_path('app/backups');
        if (! is_dir($backupDir)) {
            mkdir($backupDir, 0755, true);
        }

        $tempFilename = 'test_qa_'.Str::lower(Str::random(8)).'.sql';
        $tempPath = $backupDir.'/'.$tempFilename;
        file_put_contents($tempPath, '-- temp test backup');

        try {
            $withBackup = $this->actingAs($superAdmin)->get(route('admin.maintenance.index'));
            $withBackup->assertOk();
            $withBackup->assertSee($tempFilename);
            $withBackup->assertSee(route('admin.maintenance.backup.download', ['filename' => $tempFilename]), false);
            $withBackup->assertSee(route('admin.maintenance.backup.delete', ['filename' => $tempFilename]), false);
        } finally {
            if (is_file($tempPath)) {
                @unlink($tempPath);
            }
        }
    }

    #[Test]
    public function test_data_collector_is_forbidden_from_maintenance_dashboard(): void
    {
        $instansi = Instansi::factory()->create([
            'kode_instansi' => 'INST-MAINT-DC',
            'nama_instansi' => 'Dinas Test Maintenance',
            'status' => 'aktif',
        ]);
        $collectorRole = Role::firstOrCreate(['name' => 'Data Collector', 'guard_name' => 'web']);

        $collector = User::factory()->create([
            'name' => 'Pengumpul Data',
            'email_verified_at' => now(),
            'instansi_id' => $instansi->id,
        ]);
        $collector->assignRole($collectorRole);

        $this->actingAs($collector)
            ->get(route('admin.maintenance.index'))
            ->assertForbidden();
    }
}
