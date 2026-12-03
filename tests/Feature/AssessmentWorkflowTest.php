<?php

namespace Tests\Feature;

use App\Models\Assessment;
use App\Models\AssessmentCriterion;
use App\Models\AuditLog;
use App\Models\EvidenceDocument;
use App\Models\Instansi;
use App\Models\PerformanceData;
use App\Models\PerformanceIndicator;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * REGRESSION (ego-browser QA 2026-12-03, Phase 3 Tickets 008-009):
 * AssessmentController mismatched routes, used non-existent roles/columns
 * (superadmin, assessor_id, criteriaScores, assessment_criteria_scores),
 * omitted guarded assessed_by/created_by/updated_by assignments, used
 * status strings rejected by the DB enum/CHECK constraint, and lacked
 * sakip.assessments.show and sakip.assessments.edit views.
 */
class AssessmentWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = false;

    private Instansi $instansiA;

    private Instansi $instansiB;

    private User $superAdmin;

    private User $assessorA;

    private User $assessorB;

    private User $auditorA;

    private User $executiveA;

    private User $collectorA;

    private PerformanceIndicator $indicatorA1;

    private PerformanceIndicator $indicatorA2;

    private PerformanceIndicator $indicatorB1;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'view-assessments',
            'view-assessment-reports',
            'submit-evaluation-findings',
            'review-all-system-data',
            'manage-high-level-settings',
            'view-performance-data',
            'enter-and-submit-data-records',
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }

        $superAdminRole = Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
        $assessorRole = Role::firstOrCreate(['name' => 'Assessor', 'guard_name' => 'web']);
        $auditorRole = Role::firstOrCreate(['name' => 'Auditor', 'guard_name' => 'web']);
        $executiveRole = Role::firstOrCreate(['name' => 'Executive', 'guard_name' => 'web']);
        $collectorRole = Role::firstOrCreate(['name' => 'Data Collector', 'guard_name' => 'web']);

        $this->instansiA = Instansi::factory()->create([
            'kode_instansi' => 'INST-ASSESS-A',
            'nama_instansi' => 'Dinas Pendidikan Alpha',
            'status' => 'aktif',
        ]);
        $this->instansiB = Instansi::factory()->create([
            'kode_instansi' => 'INST-ASSESS-B',
            'nama_instansi' => 'Dinas Kesehatan Beta',
            'status' => 'aktif',
        ]);

        $this->superAdmin = User::factory()->create([
            'name' => 'Super Admin QA',
            'email_verified_at' => now(),
            'instansi_id' => null,
        ]);
        $this->superAdmin->assignRole($superAdminRole);

        $this->assessorA = User::factory()->create([
            'name' => 'Penilai Alpha',
            'email_verified_at' => now(),
            'instansi_id' => $this->instansiA->id,
        ]);
        $this->assessorA->assignRole($assessorRole);
        $this->assessorA->givePermissionTo([
            'view-assessments',
            'view-assessment-reports',
            'submit-evaluation-findings',
        ]);

        $this->assessorB = User::factory()->create([
            'name' => 'Penilai Beta',
            'email_verified_at' => now(),
            'instansi_id' => $this->instansiB->id,
        ]);
        $this->assessorB->assignRole($assessorRole);
        $this->assessorB->givePermissionTo([
            'view-assessments',
            'view-assessment-reports',
            'submit-evaluation-findings',
        ]);

        $this->auditorA = User::factory()->create([
            'name' => 'Auditor Alpha',
            'email_verified_at' => now(),
            'instansi_id' => $this->instansiA->id,
        ]);
        $this->auditorA->assignRole($auditorRole);
        $this->auditorA->givePermissionTo([
            'view-assessments',
            'view-assessment-reports',
            'review-all-system-data',
        ]);

        $this->executiveA = User::factory()->create([
            'name' => 'Pimpinan Alpha',
            'email_verified_at' => now(),
            'instansi_id' => $this->instansiA->id,
        ]);
        $this->executiveA->assignRole($executiveRole);
        $this->executiveA->givePermissionTo([
            'view-assessments',
            'view-assessment-reports',
            'manage-high-level-settings',
        ]);

        $this->collectorA = User::factory()->create([
            'name' => 'Pengumpul Data Alpha',
            'email_verified_at' => now(),
            'instansi_id' => $this->instansiA->id,
        ]);
        $this->collectorA->assignRole($collectorRole);
        $this->collectorA->givePermissionTo([
            'view-performance-data',
            'enter-and-submit-data-records',
        ]);

        $this->indicatorA1 = PerformanceIndicator::factory()->create([
            'instansi_id' => $this->instansiA->id,
            'code' => 'IK-A-001',
            'name' => 'Indikator Valid Alpha Satu',
        ]);
        $this->indicatorA2 = PerformanceIndicator::factory()->create([
            'instansi_id' => $this->instansiA->id,
            'code' => 'IK-A-002',
            'name' => 'Indikator Belum Valid Alpha Dua',
        ]);
        $this->indicatorB1 = PerformanceIndicator::factory()->create([
            'instansi_id' => $this->instansiB->id,
            'code' => 'IK-B-001',
            'name' => 'Indikator Valid Beta Satu',
        ]);
    }

    #[Test]
    public function test_create_page_loads_with_validated_performance_data_for_assessor_and_filters_by_indicator(): void
    {
        $validatedA1 = PerformanceData::factory()->validated()->forInstansi($this->instansiA->id)->forPeriod('2026-01')->create([
            'performance_indicator_id' => $this->indicatorA1->id,
            'created_by' => $this->collectorA->id,
            'updated_by' => $this->collectorA->id,
        ]);
        $submittedA2 = PerformanceData::factory()->submitted()->forInstansi($this->instansiA->id)->forPeriod('2026-02')->create([
            'performance_indicator_id' => $this->indicatorA2->id,
            'created_by' => $this->collectorA->id,
            'updated_by' => $this->collectorA->id,
        ]);
        $alreadyAssessedA = PerformanceData::factory()->validated()->forInstansi($this->instansiA->id)->forPeriod('2026-03')->create([
            'performance_indicator_id' => PerformanceIndicator::factory()->create([
                'instansi_id' => $this->instansiA->id,
                'code' => 'IK-A-ASSESSED',
                'name' => 'Indikator Sudah Dinilai',
            ])->id,
            'created_by' => $this->collectorA->id,
            'updated_by' => $this->collectorA->id,
        ]);
        $assessed = new Assessment([
            'performance_data_id' => $alreadyAssessedA->id,
            'overall_score' => 80,
            'status' => 'pending',
        ]);
        $assessed->assessed_by = $this->assessorA->id;
        $assessed->created_by = $this->assessorA->id;
        $assessed->updated_by = $this->assessorA->id;
        $assessed->save();

        $validatedB1 = PerformanceData::factory()->validated()->forInstansi($this->instansiB->id)->forPeriod('2026-01')->create([
            'performance_indicator_id' => $this->indicatorB1->id,
            'created_by' => $this->assessorB->id,
            'updated_by' => $this->assessorB->id,
        ]);

        // Unfiltered create form for Instansi A assessor
        $response = $this->actingAs($this->assessorA)->get(route('sakip.assessments.create'));
        $response->assertOk();
        $response->assertSee($validatedA1->id);
        $response->assertSee('IK-A-001');
        $response->assertDontSee($submittedA2->id);
        $response->assertDontSee($alreadyAssessedA->id);
        $response->assertDontSee($validatedB1->id);

        // Filtered by ?indicator_id=
        $filtered = $this->actingAs($this->assessorA)->get(
            route('sakip.assessments.create', ['indicator_id' => $this->indicatorA1->id])
        );
        $filtered->assertOk();
        $filtered->assertSee($validatedA1->id);
        $filtered->assertSee('Indikator Valid Alpha Satu');

        // Filter matching zero validated rows still renders HTTP 200 empty state (no bounce redirect)
        $empty = $this->actingAs($this->assessorA)->get(
            route('sakip.assessments.create', ['indicator_id' => $this->indicatorA2->id])
        );
        $empty->assertOk();
        $empty->assertSee('Tidak ada data kinerja tervalidasi yang siap dinilai');

        // Super Admin with null instansi_id sees validated unassessed rows across agencies
        $adminCreate = $this->actingAs($this->superAdmin)->get(route('sakip.assessments.create'));
        $adminCreate->assertOk();
        $adminCreate->assertSee($validatedA1->id);
        $adminCreate->assertSee($validatedB1->id);
    }

    #[Test]
    public function test_store_persists_assessment_and_criteria_with_explicit_actor_columns_for_html_and_json(): void
    {
        $validatedA1 = PerformanceData::factory()->validated()->forInstansi($this->instansiA->id)->forPeriod('2026-04')->create([
            'performance_indicator_id' => $this->indicatorA1->id,
            'created_by' => $this->collectorA->id,
            'updated_by' => $this->collectorA->id,
        ]);

        $response = $this->actingAs($this->assessorA)->post(route('sakip.assessments.store'), [
            'performance_data_id' => $validatedA1->id,
            'assessment_type' => 'quarterly',
            'priority' => 'high',
            'overall_score' => '88.5',
            'comments' => 'Realisasi indikator sesuai target triwulan.',
            'recommendations' => 'Pertahankan dokumentasi bukti.',
            'strengths' => 'Bukti dukung lengkap.',
            'weaknesses' => 'Pelaporan agak terlambat.',
            'criteria' => [
                [
                    'criteria_name' => 'Ketepatan Data',
                    'score' => 90,
                    'weight' => 2,
                    'justification' => 'Sumber data valid.',
                ],
                [
                    'criteria_name' => 'Kelengkapan Bukti',
                    'score' => 85,
                    'weight' => 1,
                    'justification' => 'Dokumen PDF terlampir.',
                ],
            ],
        ]);

        $assessment = Assessment::query()->where('performance_data_id', $validatedA1->id)->first();
        $this->assertNotNull($assessment);
        $response->assertRedirect(route('sakip.assessments.show', $assessment));
        $response->assertSessionHas('success');

        $this->assertSame($this->assessorA->id, $assessment->assessed_by);
        $this->assertSame($this->assessorA->id, $assessment->created_by);
        $this->assertSame($this->assessorA->id, $assessment->updated_by);
        $this->assertSame('pending', $assessment->status);
        $this->assertSame('88.50', (string) $assessment->overall_score);
        $this->assertSame('Realisasi indikator sesuai target triwulan.', $assessment->comments);
        $this->assertSame('Pertahankan dokumentasi bukti.', $assessment->recommendations);
        $this->assertSame('quarterly', $assessment->metadata['assessment_type'] ?? null);
        $this->assertSame('high', $assessment->metadata['priority'] ?? null);
        $this->assertSame('Bukti dukung lengkap.', $assessment->metadata['strengths'] ?? null);
        $this->assertSame('Pelaporan agak terlambat.', $assessment->metadata['weaknesses'] ?? null);

        $criteria = AssessmentCriterion::query()->where('assessment_id', $assessment->id)->orderBy('criteria_name')->get();
        $this->assertCount(2, $criteria);
        $this->assertTrue(Str::isUuid($criteria[0]->id));
        $this->assertSame($this->assessorA->id, $criteria[0]->created_by);
        $this->assertSame($this->assessorA->id, $criteria[0]->updated_by);

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->assessorA->id,
            'instansi_id' => $this->instansiA->id,
            'action' => 'CREATE',
            'module' => 'SAKIP',
        ]);

        // JSON caller omitting overall_score computes weighted average from criteria
        $validatedSecond = PerformanceData::factory()->validated()->forInstansi($this->instansiA->id)->forPeriod('2026-05')->create([
            'performance_indicator_id' => $this->indicatorA2->id,
            'created_by' => $this->collectorA->id,
            'updated_by' => $this->collectorA->id,
        ]);

        $jsonResponse = $this->actingAs($this->assessorA)->postJson(route('sakip.assessments.store'), [
            'performance_data_id' => $validatedSecond->id,
            'assessment_type' => 'monthly',
            'priority' => 'medium',
            'criteria' => [
                ['criteria_name' => 'Kriteria A', 'score' => 90, 'weight' => 3],
                ['criteria_name' => 'Kriteria B', 'score' => 70, 'weight' => 1],
            ],
        ]);

        $jsonResponse->assertOk()->assertJson([
            'success' => true,
            'data' => ['status' => 'pending'],
        ]);

        $secondAssessment = Assessment::query()->where('performance_data_id', $validatedSecond->id)->firstOrFail();
        $this->assertSame('85.00', (string) $secondAssessment->overall_score);
        $this->assertSame(1, AuditLog::where('action', 'CREATE')->where('user_id', $this->assessorA->id)->count() - 1);
    }

    #[Test]
    public function test_store_rejects_duplicate_unvalidated_and_cross_tenant_performance_data(): void
    {
        $validatedA = PerformanceData::factory()->validated()->forInstansi($this->instansiA->id)->forPeriod('2026-06')->create([
            'performance_indicator_id' => $this->indicatorA1->id,
            'created_by' => $this->collectorA->id,
            'updated_by' => $this->collectorA->id,
        ]);
        $existing = new Assessment([
            'performance_data_id' => $validatedA->id,
            'overall_score' => 82,
            'status' => 'pending',
        ]);
        $existing->assessed_by = $this->assessorA->id;
        $existing->created_by = $this->assessorA->id;
        $existing->updated_by = $this->assessorA->id;
        $existing->save();

        // Duplicate JSON -> 422
        $dupJson = $this->actingAs($this->assessorA)->postJson(route('sakip.assessments.store'), [
            'performance_data_id' => $validatedA->id,
            'overall_score' => 84,
        ]);
        $dupJson->assertStatus(422)->assertJson(['success' => false]);

        // Duplicate HTML -> redirect with error
        $dupHtml = $this->actingAs($this->assessorA)->from(route('sakip.assessments.create'))
            ->post(route('sakip.assessments.store'), [
                'performance_data_id' => $validatedA->id,
                'overall_score' => 84,
            ]);
        $dupHtml->assertRedirect(route('sakip.assessments.create'));
        $dupHtml->assertSessionHas('error');

        // Unvalidated submitted data -> 422
        $submittedA = PerformanceData::factory()->submitted()->forInstansi($this->instansiA->id)->forPeriod('2026-07')->create([
            'performance_indicator_id' => $this->indicatorA2->id,
            'created_by' => $this->collectorA->id,
            'updated_by' => $this->collectorA->id,
        ]);
        $unvalidated = $this->actingAs($this->assessorA)->postJson(route('sakip.assessments.store'), [
            'performance_data_id' => $submittedA->id,
            'overall_score' => 80,
        ]);
        $unvalidated->assertStatus(422)->assertJson(['success' => false]);

        // Cross-tenant validated performance_data -> 403 (never 500)
        $validatedB = PerformanceData::factory()->validated()->forInstansi($this->instansiB->id)->forPeriod('2026-06')->create([
            'performance_indicator_id' => $this->indicatorB1->id,
            'created_by' => $this->assessorB->id,
            'updated_by' => $this->assessorB->id,
        ]);
        $crossTenant = $this->actingAs($this->assessorA)->postJson(route('sakip.assessments.store'), [
            'performance_data_id' => $validatedB->id,
            'overall_score' => 90,
        ]);
        $crossTenant->assertForbidden();
        $this->assertDatabaseMissing('assessments', ['performance_data_id' => $validatedB->id]);
    }

    #[Test]
    public function test_index_renders_real_schema_columns_and_enforces_tenant_isolation(): void
    {
        $dataA = PerformanceData::factory()->validated()->forInstansi($this->instansiA->id)->forPeriod('2026-08')->create([
            'performance_indicator_id' => $this->indicatorA1->id,
            'created_by' => $this->collectorA->id,
            'updated_by' => $this->collectorA->id,
        ]);
        $assessmentA = new Assessment([
            'performance_data_id' => $dataA->id,
            'overall_score' => 91.25,
            'status' => 'pending',
        ]);
        $assessmentA->assessed_by = $this->assessorA->id;
        $assessmentA->created_by = $this->assessorA->id;
        $assessmentA->updated_by = $this->assessorA->id;
        $assessmentA->save();

        $dataB = PerformanceData::factory()->validated()->forInstansi($this->instansiB->id)->forPeriod('2026-09')->create([
            'performance_indicator_id' => $this->indicatorB1->id,
            'created_by' => $this->assessorB->id,
            'updated_by' => $this->assessorB->id,
        ]);
        $assessmentB = new Assessment([
            'performance_data_id' => $dataB->id,
            'overall_score' => 76.50,
            'status' => 'approved',
        ]);
        $assessmentB->assessed_by = $this->assessorB->id;
        $assessmentB->created_by = $this->assessorB->id;
        $assessmentB->updated_by = $this->assessorB->id;
        $assessmentB->save();

        // Instansi A assessor sees Instansi A assessment only
        $assessorResp = $this->actingAs($this->assessorA)->get(route('sakip.assessments.index'));
        $assessorResp->assertOk();
        $assessorResp->assertSee('Dinas Pendidikan Alpha');
        $assessorResp->assertSee('2026-08');
        $assessorResp->assertSee('91.3');
        $assessorResp->assertSee('Penilai Alpha');
        $assessorResp->assertDontSee('Dinas Kesehatan Beta');
        $assessorResp->assertDontSee('Penilai Beta');

        // Super Admin with null instansi_id sees both agencies
        $adminResp = $this->actingAs($this->superAdmin)->get(route('sakip.assessments.index'));
        $adminResp->assertOk();
        $adminResp->assertSee('Dinas Pendidikan Alpha');
        $adminResp->assertSee('Dinas Kesehatan Beta');

        // Data Collector is denied
        $collectorResp = $this->actingAs($this->collectorA)->get(route('sakip.assessments.index'));
        $collectorResp->assertForbidden();
    }

    #[Test]
    public function test_show_renders_assessment_details_criteria_and_workflow_actions(): void
    {
        $dataA = PerformanceData::factory()->validated()->forInstansi($this->instansiA->id)->forPeriod('2026-10')->create([
            'performance_indicator_id' => $this->indicatorA1->id,
            'created_by' => $this->collectorA->id,
            'updated_by' => $this->collectorA->id,
        ]);

        $evidence = new EvidenceDocument([
            'performance_data_id' => $dataA->id,
            'file_name' => 'bukti-capaian.pdf',
            'file_path' => 'evidence/bukti-capaian.pdf',
            'file_type' => 'application/pdf',
            'file_size' => 1024,
        ]);
        $evidence->uploaded_by = $this->collectorA->id;
        $evidence->save();

        $assessment = new Assessment([
            'performance_data_id' => $dataA->id,
            'overall_score' => 86.50,
            'comments' => 'Capaian kinerja sangat memadai.',
            'recommendations' => 'Lanjutkan pemantauan berkala.',
            'status' => 'pending',
            'assessed_at' => now(),
            'metadata' => [
                'assessment_type' => 'quarterly',
                'priority' => 'high',
                'strengths' => 'Dokumen bukti lengkap.',
                'weaknesses' => 'Catatan lapangan kurang rinci.',
            ],
        ]);
        $assessment->assessed_by = $this->assessorA->id;
        $assessment->created_by = $this->assessorA->id;
        $assessment->updated_by = $this->assessorA->id;
        $assessment->save();

        $assessment->assessmentCriteria()->create([
            'criteria_name' => 'Ketepatan Capaian',
            'score' => 88,
            'weight' => 2,
            'justification' => 'Sesuai target.',
            'created_by' => $this->assessorA->id,
            'updated_by' => $this->assessorA->id,
        ]);
        $assessment->assessmentCriteria()->create([
            'criteria_name' => 'Kelengkapan Bukti',
            'score' => 83.5,
            'weight' => 1,
            'justification' => 'Dokumen PDF lengkap.',
            'created_by' => $this->assessorA->id,
            'updated_by' => $this->assessorA->id,
        ]);

        $response = $this->actingAs($this->assessorA)->get(route('sakip.assessments.show', $assessment));

        $response->assertOk();
        $response->assertSee('86.5');
        $response->assertSee('Ketepatan Capaian');
        $response->assertSee('Kelengkapan Bukti');
        $response->assertSee('Capaian kinerja sangat memadai.');
        $response->assertSee('Lanjutkan pemantauan berkala.');
        $response->assertSee('Dokumen bukti lengkap.');
        $response->assertSee('Catatan lapangan kurang rinci.');
        $response->assertSee(route('sakip.assessments.edit', $assessment));
        $response->assertSee(route('sakip.assessments.submit', $assessment));
        $response->assertSee(route('sakip.evidence.download', $evidence));
    }

    #[Test]
    public function test_edit_and_update_modify_pending_assessment_and_criteria_and_allow_clearing_optional_fields(): void
    {
        $dataA = PerformanceData::factory()->validated()->forInstansi($this->instansiA->id)->forPeriod('2026-10')->create([
            'performance_indicator_id' => $this->indicatorA1->id,
            'created_by' => $this->collectorA->id,
            'updated_by' => $this->collectorA->id,
        ]);

        $assessment = new Assessment([
            'performance_data_id' => $dataA->id,
            'overall_score' => 80.00,
            'comments' => 'Komentar awal',
            'recommendations' => 'Rekomendasi awal',
            'status' => 'pending',
            'assessed_at' => now(),
            'metadata' => [
                'assessment_type' => 'monthly',
                'priority' => 'low',
                'strengths' => 'Kekuatan awal',
                'weaknesses' => 'Kelemahan awal yang harus bisa dihapus',
            ],
        ]);
        $assessment->assessed_by = $this->assessorA->id;
        $assessment->created_by = $this->assessorA->id;
        $assessment->updated_by = $this->assessorA->id;
        $assessment->save();

        $keepCriterion = $assessment->assessmentCriteria()->create([
            'criteria_name' => 'Kriteria Dipertahankan',
            'score' => 80,
            'weight' => 1,
            'justification' => 'Awal',
            'created_by' => $this->assessorA->id,
            'updated_by' => $this->assessorA->id,
        ]);
        $dropCriterion = $assessment->assessmentCriteria()->create([
            'criteria_name' => 'Kriteria Dihapus',
            'score' => 70,
            'weight' => 1,
            'justification' => 'Akan dihapus',
            'created_by' => $this->assessorA->id,
            'updated_by' => $this->assessorA->id,
        ]);

        $editResp = $this->actingAs($this->assessorA)->get(route('sakip.assessments.edit', $assessment));
        $editResp->assertOk();
        $editResp->assertSee('Kriteria Dipertahankan');
        $editResp->assertSee('Kelemahan awal yang harus bisa dihapus');

        $updateResp = $this->actingAs($this->assessorA)->put(route('sakip.assessments.update', $assessment), [
            'assessment_type' => 'semester',
            'priority' => 'high',
            'overall_score' => '91.00',
            'comments' => 'Komentar diperbarui',
            'recommendations' => '',
            'strengths' => 'Kekuatan baru',
            'weaknesses' => '',
            'criteria' => [
                [
                    'id' => $keepCriterion->id,
                    'criteria_name' => 'Kriteria Dipertahankan Revisi',
                    'score' => 92,
                    'weight' => 2,
                    'justification' => 'Diperbarui',
                ],
                [
                    'criteria_name' => 'Kriteria Tambahan',
                    'score' => 89,
                    'weight' => 1,
                    'justification' => 'Baru ditambahkan',
                ],
            ],
        ]);

        $updateResp->assertRedirect(route('sakip.assessments.show', $assessment));
        $updateResp->assertSessionHas('success');

        $assessment->refresh();
        $this->assertSame('91.00', (string) $assessment->overall_score);
        $this->assertSame('Komentar diperbarui', $assessment->comments);
        $this->assertNull($assessment->recommendations);
        $this->assertSame('semester', $assessment->metadata['assessment_type'] ?? null);
        $this->assertSame('high', $assessment->metadata['priority'] ?? null);
        $this->assertArrayNotHasKey('weaknesses', $assessment->metadata ?? []);

        $this->assertSoftDeleted('assessment_criteria', ['id' => $dropCriterion->id]);
        $activeCriteria = AssessmentCriterion::where('assessment_id', $assessment->id)->orderBy('criteria_name')->get();
        $this->assertCount(2, $activeCriteria);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->assessorA->id,
            'instansi_id' => $this->instansiA->id,
            'action' => 'UPDATE',
            'module' => 'SAKIP',
        ]);

        // JSON update succeeds while pending, and fails when in_review
        $jsonOk = $this->actingAs($this->assessorA)->putJson(route('sakip.assessments.update', $assessment), [
            'overall_score' => 93,
            'comments' => 'JSON update',
        ]);
        $jsonOk->assertOk()->assertJson(['success' => true]);

        $assessment->status = 'in_review';
        $assessment->save();

        $this->actingAs($this->assessorA)->get(route('sakip.assessments.edit', $assessment))->assertForbidden();
        $this->actingAs($this->assessorA)->putJson(route('sakip.assessments.update', $assessment), [
            'overall_score' => 50,
        ])->assertForbidden();
        $this->actingAs($this->superAdmin)->putJson(route('sakip.assessments.update', $assessment), [
            'overall_score' => 50,
        ])->assertStatus(422);
    }

    #[Test]
    public function test_submit_for_review_and_review_approve_needs_revision_and_reject_transitions(): void
    {
        $dataA = PerformanceData::factory()->validated()->forInstansi($this->instansiA->id)->forPeriod('2026-11')->create([
            'performance_indicator_id' => $this->indicatorA1->id,
            'created_by' => $this->collectorA->id,
            'updated_by' => $this->collectorA->id,
        ]);

        $assessment = new Assessment([
            'performance_data_id' => $dataA->id,
            'overall_score' => 84.00,
            'comments' => 'Siap kirim review.',
            'status' => 'pending',
            'assessed_at' => now(),
        ]);
        $assessment->assessed_by = $this->assessorA->id;
        $assessment->created_by = $this->assessorA->id;
        $assessment->updated_by = $this->assessorA->id;
        $assessment->save();

        // 1) Assessor submits HTML form -> pending to in_review
        $submitResp = $this->actingAs($this->assessorA)->post(route('sakip.assessments.submit', $assessment));
        $submitResp->assertRedirect(route('sakip.assessments.show', $assessment));
        $submitResp->assertSessionHas('success');

        $assessment->refresh();
        $this->assertSame('in_review', $assessment->status);
        $this->assertSame($this->assessorA->id, $assessment->metadata['submission']['by'] ?? null);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->assessorA->id,
            'instansi_id' => $this->instansiA->id,
            'action' => 'SUBMIT_FOR_REVIEW',
        ]);

        // Duplicate submit in in_review is rejected even for Super Admin
        $this->actingAs($this->superAdmin)->postJson(route('sakip.assessments.submit', $assessment))->assertStatus(422);

        // 2) Auditor sees inline review form and requests revision -> in_review to pending
        $auditorShow = $this->actingAs($this->auditorA)->get(route('sakip.assessments.show', $assessment));
        $auditorShow->assertOk();
        $auditorShow->assertSee(route('sakip.assessments.review', $assessment));

        $revisionResp = $this->actingAs($this->auditorA)->post(route('sakip.assessments.review', $assessment), [
            'review_decision' => 'needs_revision',
            'review_comments' => 'Lengkapi justifikasi kriteria.',
        ]);
        $revisionResp->assertRedirect(route('sakip.assessments.show', $assessment));

        $assessment->refresh();
        $this->assertSame('pending', $assessment->status);
        $this->assertNull($assessment->approved_at);
        $this->assertSame('needs_revision', $assessment->metadata['review']['decision'] ?? null);
        $this->assertCount(1, $assessment->metadata['review_history'] ?? []);

        // 3) Assessor can edit & resubmit via JSON
        $this->actingAs($this->assessorA)->get(route('sakip.assessments.edit', $assessment))->assertOk();
        $resubmitJson = $this->actingAs($this->assessorA)->postJson(route('sakip.assessments.submit', $assessment));
        $resubmitJson->assertOk()->assertJson([
            'success' => true,
            'data' => ['status' => 'in_review'],
        ]);

        // 4) Auditor approves with updated score -> in_review to approved
        $approveResp = $this->actingAs($this->auditorA)->post(route('sakip.assessments.review', $assessment), [
            'review_decision' => 'approved',
            'review_score' => '92.50',
            'review_comments' => 'Disetujui sesuai bukti dukung.',
        ]);
        $approveResp->assertRedirect(route('sakip.assessments.show', $assessment));

        $assessment->refresh();
        $this->assertSame('approved', $assessment->status);
        $this->assertNotNull($assessment->approved_at);
        $this->assertSame('92.50', (string) $assessment->overall_score);
        $this->assertSame('approved', $assessment->metadata['review']['decision'] ?? null);
        $this->assertCount(2, $assessment->metadata['review_history'] ?? []);

        $approvedShow = $this->actingAs($this->assessorA)->get(route('sakip.assessments.show', $assessment));
        $approvedShow->assertOk();
        $approvedShow->assertSee('Disetujui');

        // 5) Separate in_review assessment rejected by Auditor -> completed + metadata decision rejected
        $dataA2 = PerformanceData::factory()->validated()->forInstansi($this->instansiA->id)->forPeriod('2026-12')->create([
            'performance_indicator_id' => $this->indicatorA2->id,
            'created_by' => $this->collectorA->id,
            'updated_by' => $this->collectorA->id,
        ]);
        $rejectedTarget = new Assessment([
            'performance_data_id' => $dataA2->id,
            'overall_score' => 55.00,
            'status' => 'in_review',
            'assessed_at' => now(),
        ]);
        $rejectedTarget->assessed_by = $this->assessorA->id;
        $rejectedTarget->created_by = $this->assessorA->id;
        $rejectedTarget->updated_by = $this->assessorA->id;
        $rejectedTarget->save();

        $rejectJson = $this->actingAs($this->auditorA)->postJson(route('sakip.assessments.review', $rejectedTarget), [
            'review_decision' => 'rejected',
            'review_comments' => 'Data dukung tidak valid.',
        ]);
        $rejectJson->assertOk()->assertJson([
            'success' => true,
            'data' => [
                'status' => 'completed',
                'decision' => 'rejected',
            ],
        ]);

        $rejectedTarget->refresh();
        $this->assertSame('completed', $rejectedTarget->status);
        $this->assertNull($rejectedTarget->approved_at);
        $this->assertSame('rejected', $rejectedTarget->metadata['review']['decision'] ?? null);
        $this->actingAs($this->assessorA)->get(route('sakip.assessments.show', $rejectedTarget))->assertSee('Ditolak');
    }

    #[Test]
    public function test_destroy_soft_deletes_non_approved_assessment_without_deleting_performance_data_evidence_and_blocks_approved(): void
    {
        $dataA = PerformanceData::factory()->validated()->forInstansi($this->instansiA->id)->forPeriod('2026-10')->create([
            'performance_indicator_id' => $this->indicatorA1->id,
            'created_by' => $this->collectorA->id,
            'updated_by' => $this->collectorA->id,
        ]);
        $evidence = new EvidenceDocument([
            'performance_data_id' => $dataA->id,
            'file_name' => 'bukti-tetap-ada.pdf',
            'file_path' => 'evidence/bukti-tetap-ada.pdf',
            'file_type' => 'application/pdf',
            'file_size' => 512,
        ]);
        $evidence->uploaded_by = $this->collectorA->id;
        $evidence->save();

        $pendingAssessment = new Assessment([
            'performance_data_id' => $dataA->id,
            'overall_score' => 78.00,
            'status' => 'pending',
        ]);
        $pendingAssessment->assessed_by = $this->assessorA->id;
        $pendingAssessment->created_by = $this->assessorA->id;
        $pendingAssessment->updated_by = $this->assessorA->id;
        $pendingAssessment->save();

        $criterion = $pendingAssessment->assessmentCriteria()->create([
            'criteria_name' => 'Kriteria Sementara',
            'score' => 78,
            'weight' => 1,
            'created_by' => $this->assessorA->id,
            'updated_by' => $this->assessorA->id,
        ]);

        $deleteResp = $this->actingAs($this->executiveA)->delete(route('sakip.assessments.destroy', $pendingAssessment));
        $deleteResp->assertRedirect(route('sakip.assessments.index'));
        $deleteResp->assertSessionHas('success');

        $this->assertSoftDeleted('assessments', ['id' => $pendingAssessment->id]);
        $this->assertSoftDeleted('assessment_criteria', ['id' => $criterion->id]);
        $this->assertNotSoftDeleted('performance_data', ['id' => $dataA->id]);
        $this->assertNotSoftDeleted('evidence_documents', ['id' => $evidence->id]);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->executiveA->id,
            'instansi_id' => $this->instansiA->id,
            'action' => 'DELETE',
        ]);

        // Approved assessment cannot be deleted
        $dataApproved = PerformanceData::factory()->validated()->forInstansi($this->instansiA->id)->forPeriod('2026-11')->create([
            'performance_indicator_id' => $this->indicatorA2->id,
            'created_by' => $this->collectorA->id,
            'updated_by' => $this->collectorA->id,
        ]);
        $approvedAssessment = new Assessment([
            'performance_data_id' => $dataApproved->id,
            'overall_score' => 95.00,
            'status' => 'approved',
            'approved_at' => now(),
        ]);
        $approvedAssessment->assessed_by = $this->assessorA->id;
        $approvedAssessment->created_by = $this->assessorA->id;
        $approvedAssessment->updated_by = $this->assessorA->id;
        $approvedAssessment->save();

        $this->actingAs($this->executiveA)->deleteJson(route('sakip.assessments.destroy', $approvedAssessment))->assertForbidden();
        $this->actingAs($this->superAdmin)->deleteJson(route('sakip.assessments.destroy', $approvedAssessment))->assertStatus(422);
        $this->assertNotSoftDeleted('assessments', ['id' => $approvedAssessment->id]);
    }

    #[Test]
    public function test_cross_tenant_assessment_show_edit_update_submit_review_and_delete_are_denied(): void
    {
        $dataA = PerformanceData::factory()->validated()->forInstansi($this->instansiA->id)->forPeriod('2026-10')->create([
            'performance_indicator_id' => $this->indicatorA1->id,
            'created_by' => $this->collectorA->id,
            'updated_by' => $this->collectorA->id,
        ]);
        $assessmentA = new Assessment([
            'performance_data_id' => $dataA->id,
            'overall_score' => 88.00,
            'status' => 'pending',
        ]);
        $assessmentA->assessed_by = $this->assessorA->id;
        $assessmentA->created_by = $this->assessorA->id;
        $assessmentA->updated_by = $this->assessorA->id;
        $assessmentA->save();

        $auditorRole = Role::where('name', 'Auditor')->firstOrFail();
        $executiveRole = Role::where('name', 'Executive')->firstOrFail();

        $auditorB = User::factory()->create(['email_verified_at' => now(), 'instansi_id' => $this->instansiB->id]);
        $auditorB->assignRole($auditorRole);
        $auditorB->givePermissionTo(['view-assessments', 'view-assessment-reports', 'review-all-system-data']);

        $executiveB = User::factory()->create(['email_verified_at' => now(), 'instansi_id' => $this->instansiB->id]);
        $executiveB->assignRole($executiveRole);
        $executiveB->givePermissionTo(['view-assessments', 'view-assessment-reports', 'manage-high-level-settings']);

        $this->actingAs($this->assessorB)->get(route('sakip.assessments.show', $assessmentA))->assertForbidden();
        $this->actingAs($this->assessorB)->get(route('sakip.assessments.edit', $assessmentA))->assertForbidden();
        $this->actingAs($this->assessorB)->putJson(route('sakip.assessments.update', $assessmentA), ['overall_score' => 40])->assertForbidden();
        $this->actingAs($this->assessorB)->postJson(route('sakip.assessments.submit', $assessmentA))->assertForbidden();

        $assessmentA->status = 'in_review';
        $assessmentA->save();

        $this->actingAs($auditorB)->postJson(route('sakip.assessments.review', $assessmentA), [
            'review_decision' => 'approved',
            'review_comments' => 'Luar tenant',
        ])->assertForbidden();
        $this->actingAs($executiveB)->deleteJson(route('sakip.assessments.destroy', $assessmentA))->assertForbidden();
    }
}
