<?php

namespace Tests\Feature;

use App\Models\Instansi;
use App\Models\Permission;
use App\Models\Report;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * REGRESSION (ego-browser QA 2026-12-04, F-07): the report list rendered an
 * "Unduh" (download) button that pointed at the export endpoint whenever no
 * file existed yet, so pressing download silently generated a file and wrote
 * it back to the row. The detail page always offered "Unduh PDF" even when the
 * stored artifact was a Word or Excel file.
 *
 * Contract: reading a report never mutates it. Download streams a stored
 * artifact; generating one is a separate, explicitly labelled action.
 */
class ReportExportIsReadOnlyTest extends TestCase
{
    use RefreshDatabase;

    private Instansi $instansi;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'sakip.reports.view',
            'sakip.reports.export',
            'sakip.reports.download',
        ] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        $this->instansi = Instansi::factory()->create(['kode_instansi' => 'INST-RPT-RO']);

        $this->user = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => $this->instansi->id,
        ]);
        $this->user->assignRole(Role::firstOrCreate(['name' => 'Executive'], ['guard_name' => 'web']));
        $this->user->givePermissionTo([
            'sakip.reports.view',
            'sakip.reports.export',
            'sakip.reports.download',
        ]);
    }

    private function makeReport(array $overrides = []): Report
    {
        return Report::forceCreate(array_merge([
            'id' => str()->uuid(),
            'instansi_id' => $this->instansi->id,
            'generated_by' => $this->user->id,
            'created_by' => $this->user->id,
            'report_type' => 'quarterly_report',
            'title' => 'Laporan Triwulan',
            'period' => '2026-01-01',
            'status' => 'draft',
            'file_path' => null,
            'file_format' => 'pdf',
            'generated_at' => now(),
        ], $overrides));
    }

    #[Test]
    public function the_download_branch_of_the_row_gate_is_authority_bound(): void
    {
        Storage::fake('local');

        // file_path filled means $hasArtifact is true, so the row takes the
        // download branch. That branch's can('download') check was never
        // exercised while every fixture left file_path null.
        $report = $this->makeReport(['file_path' => 'reports/quarterly.pdf']);

        /** @var User $viewer */
        $viewer = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => $this->instansi->id,
        ]);
        $viewer->givePermissionTo(Permission::firstOrCreate(['name' => 'view-reports', 'guard_name' => 'web']));

        $this->actingAs($viewer)
            ->get(route('sakip.reports.index'))
            ->assertOk()
            ->assertDontSee(route('sakip.reports.download', $report), false);

        // A holder of the download authority sees it on the same artifact.
        /** @var User $downloader */
        $downloader = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => $this->instansi->id,
        ]);
        $downloader->givePermissionTo(Permission::firstOrCreate(['name' => 'view-reports', 'guard_name' => 'web']));
        $downloader->assignRole('Assessor');

        $this->actingAs($downloader)
            ->get(route('sakip.reports.index'))
            ->assertOk()
            ->assertSee(route('sakip.reports.download', $report), false);
    }

    #[Test]
    public function opening_the_report_index_does_not_generate_a_file(): void
    {
        Storage::fake('local');

        $report = $this->makeReport();

        $this->actingAs($this->user)
            ->get(route('sakip.reports.index'))
            ->assertOk();

        $this->assertNull($report->fresh()->file_path, 'reading the list must not write file_path');
    }

    #[Test]
    public function the_index_offers_no_download_or_export_action_to_a_viewer_without_that_authority(): void
    {
        Storage::fake('local');

        $report = $this->makeReport();

        /** @var User $viewer */
        $viewer = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => $this->instansi->id,
        ]);
        $viewer->givePermissionTo(Permission::firstOrCreate(['name' => 'view-reports', 'guard_name' => 'web']));

        $this->actingAs($viewer)
            ->get(route('sakip.reports.index'))
            ->assertOk()
            ->assertSee(route('sakip.reports.show', $report), false)
            ->assertDontSee(route('sakip.reports.export', ['report' => $report, 'format' => 'pdf']), false)
            ->assertDontSee(route('sakip.reports.download', $report), false)
            // The row was only half the surface: the header trigger and the modal
            // footer offered the same action to the same actor.
            ->assertDontSee('data-bs-target="#exportModal"', false)
            ->assertDontSee('data-onclick="downloadSelectedReport()"', false);
    }

    #[Test]
    public function the_index_offers_the_export_modal_to_an_actor_that_may_export(): void
    {
        Storage::fake('local');

        $this->makeReport();

        /** @var User $exporter */
        $exporter = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => $this->instansi->id,
        ]);
        $exporter->givePermissionTo(Permission::firstOrCreate(['name' => 'view-reports', 'guard_name' => 'web']));
        // ReportPolicy::export() resolves 'sakip.reports.export' through
        // SakipAuthority onto the seeded Assessor role family.
        $exporter->assignRole('Assessor');

        $this->actingAs($exporter)
            ->get(route('sakip.reports.index'))
            ->assertOk()
            ->assertSee('data-bs-target="#exportModal"', false);
    }

    #[Test]
    public function downloading_a_report_without_a_stored_file_is_not_found_and_changes_nothing(): void
    {
        Storage::fake('local');

        $report = $this->makeReport(['status' => 'completed']);

        $this->actingAs($this->user)
            ->get(route('sakip.reports.download', $report))
            ->assertNotFound();

        $report->refresh();
        $this->assertNull($report->file_path);
        $this->assertSame('completed', $report->status);
    }

    #[Test]
    public function the_list_never_labels_a_generation_link_as_download(): void
    {
        Storage::fake('local');

        $reportWithoutFile = $this->makeReport(['title' => 'Belum Punya Berkas']);

        $html = $this->actingAs($this->user)
            ->get(route('sakip.reports.index'))
            ->assertOk()
            ->getContent();

        // The row for a report without an artifact must not offer the download
        // route, because that route is the generation endpoint's neighbour in
        // the UI's mind and the browser is what got the mislabel.
        $this->assertStringNotContainsString(
            route('sakip.reports.download', $reportWithoutFile),
            $html,
        );

        $this->assertStringContainsString(
            route('sakip.reports.export', ['report' => $reportWithoutFile, 'format' => 'pdf']),
            $html,
        );

        $this->assertMatchesRegularExpression('/title="Buat berkas"/', $html);
    }

    #[Test]
    public function the_detail_page_downloads_the_stored_format(): void
    {
        Storage::fake('local');

        $report = $this->makeReport([
            'file_path' => 'reports/triwulan.docx',
            'file_format' => 'word',
        ]);
        Storage::disk('local')->put('reports/triwulan.docx', 'DOC');

        $html = $this->actingAs($this->user)
            ->get(route('sakip.reports.show', $report))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString(route('sakip.reports.download', $report), $html);
        $this->assertStringContainsString('Unduh Word', $html);
        $this->assertStringNotContainsString(
            route('sakip.reports.export', ['report' => $report, 'format' => 'pdf']),
            $html,
        );
    }

    #[Test]
    public function the_detail_page_offers_generation_explicitly_when_no_artifact_exists(): void
    {
        Storage::fake('local');

        $report = $this->makeReport();

        $html = $this->actingAs($this->user)
            ->get(route('sakip.reports.show', $report))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString(
            route('sakip.reports.export', ['report' => $report, 'format' => 'pdf']),
            $html,
        );
        $this->assertStringContainsString('Buat Berkas PDF', $html);
        $this->assertStringNotContainsString(route('sakip.reports.download', $report), $html);
    }

    #[Test]
    public function an_explicit_export_still_records_the_artifact_it_produced(): void
    {
        Storage::fake('local');

        $report = $this->makeReport();

        $this->actingAs($this->user)
            ->get(route('sakip.reports.export', ['report' => $report, 'format' => 'pdf']))
            ->assertOk();

        $report->refresh();
        $this->assertNotNull($report->file_path);
        $this->assertSame('pdf', $report->file_format);
    }
}
