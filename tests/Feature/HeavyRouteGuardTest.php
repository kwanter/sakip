<?php

namespace Tests\Feature;

use App\Models\Instansi;
use App\Models\Permission;
use App\Models\Report;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * SECURITY (audit run-3, unmetered-heavy-routes): the upload/export/
 * report_generation/bulk_operations limiters existed in
 * RateLimitServiceProvider but were bound to no route, so a single
 * authenticated user could fire synchronous PDF renders, imports and
 * compliance checks without any ceiling. The data-collection update route
 * also skipped secure.file.upload, so a file swapped in on edit was never
 * MIME-checked, extension-checked or scanned for executable signatures.
 *
 * Spec 4.1 (evidence-integrity locking) later moved those checks into the
 * authorized PUT flow, so the polyglot pin for the update route now lives in
 * ValidatedEvidenceIntegrityTest on the level-zero harness.
 */
class HeavyRouteGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'sakip.reports.view',
            'sakip.reports.export',
            'sakip.reports.download',
            'enter-and-submit-data-records',
            'edit-own-data-submissions',
            'view-data-collection-forms',
        ] as $name) {
            Permission::firstOrCreate(['name' => $name]);
        }

        foreach (['export', 'upload', 'bulk_operations'] as $limiter) {
            RateLimiter::clear($limiter);
        }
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

    #[Test]
    public function report_export_is_capped_by_the_export_limiter(): void
    {
        Storage::fake('local');

        $instansi = Instansi::factory()->create(['kode_instansi' => str()->random(8)]);
        $user = $this->makeUser($instansi, ['sakip.reports.view', 'sakip.reports.export']);
        $report = Report::forceCreate([
            'id' => str()->uuid(),
            'instansi_id' => $instansi->id,
            'generated_by' => $user->id,
            'created_by' => $user->id,
            'report_type' => 'quarterly_report',
            'title' => 'Laporan',
            'period' => '2026-01-01',
            'status' => 'draft',
        ]);

        // Limiter is 3/minute; the fourth synchronous render must be refused.
        for ($i = 0; $i < 3; $i++) {
            $this->actingAs($user)
                ->get(route('sakip.reports.export', ['report' => $report, 'format' => 'pdf']))
                ->assertOk();
        }

        $this->actingAs($user)
            ->get(route('sakip.reports.export', ['report' => $report, 'format' => 'pdf']))
            ->assertStatus(429);
    }
}
