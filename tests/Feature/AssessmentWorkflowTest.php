<?php

namespace Tests\Feature;

use App\Models\Assessment;
use App\Models\AssessmentCriterion;
use App\Models\AuditLog;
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
}
