<?php

namespace Tests\Feature;

use App\Models\EvidenceDocument;
use App\Models\Instansi;
use App\Models\PerformanceData;
use App\Models\PerformanceIndicator;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * REGRESSION (ego-browser QA 2026-12-04, F-01): a Data Collector uploaded
 * evidence onto a draft record of their own instansi and then got 403 on the
 * download link, because the policy probed the dotted sakip.* vocabulary that
 * the seeder never mints. Only Super Admin (exempt via Gate::before) could
 * download.
 */
class EvidenceAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private Instansi $instansi;

    private Instansi $foreignInstansi;

    private User $collector;

    private PerformanceIndicator $indicator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->instansi = Instansi::factory()->create(['kode_instansi' => 'INST-EV-A']);
        $this->foreignInstansi = Instansi::factory()->create(['kode_instansi' => 'INST-EV-B']);

        $this->collector = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => $this->instansi->id,
        ]);
        $this->collector->assignRole(Role::firstOrCreate(['name' => 'Data Collector'], ['guard_name' => 'web']));

        $this->indicator = PerformanceIndicator::factory()->create([
            'instansi_id' => $this->instansi->id,
        ]);
    }

    private function makeEvidence(Instansi $instansi, User $uploader, string $status = 'draft'): EvidenceDocument
    {
        Storage::fake('local');

        $indicator = $instansi->id === $this->instansi->id
            ? $this->indicator
            : PerformanceIndicator::factory()->create(['instansi_id' => $instansi->id]);

        $performanceData = PerformanceData::factory()->create([
            'performance_indicator_id' => $indicator->id,
            'instansi_id' => $instansi->id,
            'status' => $status,
        ]);

        Storage::disk('local')->put('evidence_documents/bukti.pdf', 'PDF-BYTES');

        return EvidenceDocument::create([
            'performance_data_id' => $performanceData->id,
            'instansi_id' => $instansi->id,
            'uploaded_by' => $uploader->id,
            'file_name' => 'bukti.pdf',
            'file_path' => 'evidence_documents/bukti.pdf',
            'file_type' => 'application/pdf',
            'file_size' => 9,
        ]);
    }

    #[Test]
    public function a_data_collector_downloads_the_draft_evidence_they_uploaded(): void
    {
        $document = $this->makeEvidence($this->instansi, $this->collector);

        $this->actingAs($this->collector)
            ->get(route('sakip.evidence.download', $document))
            ->assertOk();
    }

    #[Test]
    public function a_data_collector_downloads_evidence_on_a_submitted_record(): void
    {
        $document = $this->makeEvidence($this->instansi, $this->collector, 'submitted');

        $this->actingAs($this->collector)
            ->get(route('sakip.evidence.download', $document))
            ->assertOk();
    }

    #[Test]
    public function a_data_collector_cannot_download_another_instansi_evidence(): void
    {
        $foreignUploader = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => $this->foreignInstansi->id,
        ]);
        $document = $this->makeEvidence($this->foreignInstansi, $foreignUploader);

        $this->actingAs($this->collector)
            ->get(route('sakip.evidence.download', $document))
            ->assertForbidden();
    }

    #[Test]
    public function a_role_without_evidence_authority_is_denied(): void
    {
        $outsider = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => $this->instansi->id,
        ]);

        $document = $this->makeEvidence($this->instansi, $this->collector);

        $this->actingAs($outsider)
            ->get(route('sakip.evidence.download', $document))
            ->assertForbidden();
    }

    #[Test]
    public function an_assessor_downloads_evidence_of_its_own_instansi(): void
    {
        $assessor = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => $this->instansi->id,
        ]);
        $assessor->assignRole(Role::firstOrCreate(['name' => 'Assessor'], ['guard_name' => 'web']));

        $document = $this->makeEvidence($this->instansi, $this->collector, 'submitted');

        $this->actingAs($assessor)
            ->get(route('sakip.evidence.download', $document))
            ->assertOk();
    }
}
