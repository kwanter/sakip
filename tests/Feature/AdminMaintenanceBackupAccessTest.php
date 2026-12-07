<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * REGRESSION (ego-browser QA 2026-12-04, F-03): BackupService writes
 * .sqlite for a SQLite target, but the maintenance controller whitelisted
 * downloads against glob('*.sql') only, so the file appeared in the list and
 * 403'd on download. Deletion had no whitelist at all.
 */
class AdminMaintenanceBackupAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private string $backupDir;

    protected function setUp(): void
    {
        parent::setUp();

        $permission = Permission::firstOrCreate(['name' => 'manage-system-maintenance', 'guard_name' => 'web']);
        $role = Role::firstOrCreate(['name' => 'Super Admin'], ['guard_name' => 'web']);

        $this->superAdmin = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => null,
        ]);
        $this->superAdmin->assignRole($role);
        $this->superAdmin->givePermissionTo($permission);

        $this->backupDir = storage_path('app/backups');
        if (! is_dir($this->backupDir)) {
            mkdir($this->backupDir, 0755, true);
        }
    }

    private function makeBackupFile(string $extension): string
    {
        $filename = 'qa_'.Str::lower(Str::random(8)).'.'.$extension;
        file_put_contents($this->backupDir.'/'.$filename, 'BACKUP-BYTES');

        return $filename;
    }

    private function forgetBackupFile(string $filename): void
    {
        if (is_file($this->backupDir.'/'.$filename)) {
            @unlink($this->backupDir.'/'.$filename);
        }
    }

    #[Test]
    public function a_sqlite_backup_downloads(): void
    {
        $filename = $this->makeBackupFile('sqlite');

        try {
            $this->actingAs($this->superAdmin)
                ->get(route('admin.maintenance.backup.download', ['filename' => $filename]))
                ->assertOk();
        } finally {
            $this->forgetBackupFile($filename);
        }
    }

    #[Test]
    public function a_sql_backup_still_downloads(): void
    {
        $filename = $this->makeBackupFile('sql');

        try {
            $this->actingAs($this->superAdmin)
                ->get(route('admin.maintenance.backup.download', ['filename' => $filename]))
                ->assertOk();
        } finally {
            $this->forgetBackupFile($filename);
        }
    }

    #[Test]
    public function an_unknown_filename_is_refused(): void
    {
        $this->actingAs($this->superAdmin)
            ->get(route('admin.maintenance.backup.download', ['filename' => 'not-a-backup.txt']))
            ->assertForbidden();

        $this->actingAs($this->superAdmin)
            ->get(route('admin.maintenance.backup.download', ['filename' => 'missing.sql']))
            ->assertForbidden();
    }

    #[Test]
    public function a_sqlite_backup_can_be_deleted(): void
    {
        $filename = $this->makeBackupFile('sqlite');

        try {
            $this->actingAs($this->superAdmin)
                ->delete(route('admin.maintenance.backup.delete', ['filename' => $filename]))
                ->assertOk()
                ->assertJson(['success' => true]);

            $this->assertFileDoesNotExist($this->backupDir.'/'.$filename);
        } finally {
            $this->forgetBackupFile($filename);
        }
    }

    #[Test]
    public function a_directory_with_an_allowed_extension_is_not_listed_as_a_backup(): void
    {
        // glob() returns directories too, and filesize() on a directory is the
        // dirent size, so without an is_file() filter the dashboard offers a
        // download that response()->download() cannot serve.
        $dirname = 'qa_dir_'.Str::lower(Str::random(8)).'.sql';
        mkdir($this->backupDir.'/'.$dirname);

        try {
            $this->actingAs($this->superAdmin)
                ->get(route('admin.maintenance.index'))
                ->assertOk()
                ->assertDontSee($dirname, false);
        } finally {
            rmdir($this->backupDir.'/'.$dirname);
        }
    }

    #[Test]
    public function a_file_whose_name_download_would_rewrite_is_not_listed(): void
    {
        // download()/delete() sanitize the requested name before the allowlist
        // comparison, so a stored name with a space is listed but refused:
        // "backup copy.sql" never survives sanitization as itself.
        $filename = 'qa_copy '.Str::lower(Str::random(6)).'.sqlite';
        file_put_contents($this->backupDir.'/'.$filename, 'BACKUP-BYTES');

        try {
            $this->actingAs($this->superAdmin)
                ->get(route('admin.maintenance.index'))
                ->assertOk()
                ->assertDontSee($filename, false);
        } finally {
            $this->forgetBackupFile($filename);
        }
    }

    #[Test]
    public function the_maintenance_index_lists_only_files_the_allowlist_accepts(): void
    {
        $sqlite = $this->makeBackupFile('sqlite');
        $text = $this->makeBackupFile('txt');

        try {
            $this->actingAs($this->superAdmin)
                ->get(route('admin.maintenance.index'))
                ->assertOk()
                ->assertSee($sqlite, false)
                ->assertDontSee($text, false);
        } finally {
            $this->forgetBackupFile($sqlite);
            $this->forgetBackupFile($text);
        }
    }

    #[Test]
    public function a_file_outside_the_allowlist_cannot_be_deleted(): void
    {
        $filename = $this->makeBackupFile('txt');

        try {
            $this->actingAs($this->superAdmin)
                ->delete(route('admin.maintenance.backup.delete', ['filename' => $filename]))
                ->assertForbidden();

            $this->assertFileExists($this->backupDir.'/'.$filename);
        } finally {
            $this->forgetBackupFile($filename);
        }
    }
}
