<?php

namespace Tests\Feature;

use App\Models\AssessmentCriterion;
use App\Models\EvidenceDocument;
use App\Models\Instansi;
use App\Models\PerformanceData;
use App\Models\PerformanceIndicator;
use App\Models\Report;
use App\Models\Role;
use App\Models\Target;
use App\Models\User;
use App\Policies\EvidenceDocumentPolicy;
use App\Policies\ReportPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Coverage follow-up to F-01 (SakipAuthority): the four migrated policies are
 * probed ability by ability through the Gate while no sakip.* permission row
 * exists in the database (the seeder never mints them). A role-less user must
 * be denied without an exception, and the Executive role, which stands for
 * sakip.pimpinan, must pass the branches that name it. Neither user is Super
 * Admin, so the Gate::before bypass plays no part.
 *
 * Matrix row: [model class, class-level argument, status, report type,
 * abilities the status rule denies even to Executive].
 */
class SakipPolicyAbilityMatrixTest extends TestCase
{
    use RefreshDatabase;

    private Instansi $instansi;

    /** Abilities decided by tenancy alone: a same-tenant user passes them with no role. */
    private const TENANT_ONLY = [AssessmentCriterion::class => ['viewAny', 'view']];

    protected function setUp(): void
    {
        parent::setUp();

        $this->instansi = Instansi::factory()->create();
    }

    #[Test]
    public function a_role_less_user_is_denied_every_permission_gated_ability_without_an_exception(): void
    {
        $probes = 0;

        foreach ($this->matrix() as [$model, $classLevel, $status, $reportType]) {
            $user = $this->user(tenantless: $model === Target::class);
            $argument = $this->argument($model, $classLevel, $status, $reportType, $user);

            foreach ($this->abilitiesOf($model, $classLevel) as $ability) {
                $this->assertSame(
                    in_array($ability, self::TENANT_ONLY[$model] ?? [], true),
                    $user->can($ability, $argument),
                    class_basename($model)."::{$ability} for a role-less same-tenant user",
                );
                $probes++;
            }
        }

        $this->assertGreaterThan(40, $probes);
    }

    #[Test]
    public function the_executive_role_passes_the_pimpinan_branches(): void
    {
        foreach ($this->matrix() as [$model, $classLevel, $status, $reportType, $deniedToExecutive]) {
            $user = $this->user(tenantless: $model === Target::class);
            $user->assignRole(Role::firstOrCreate(['name' => 'Executive'], ['guard_name' => 'web']));
            $argument = $this->argument($model, $classLevel, $status, $reportType);

            foreach ($this->abilitiesOf($model, $classLevel) as $ability) {
                $this->assertSame(
                    ! in_array($ability, $deniedToExecutive, true),
                    $user->can($ability, $argument),
                    class_basename($model)."::{$ability} for Executive",
                );
            }
        }
    }

    #[Test]
    public function direct_policy_probes_follow_the_same_rule(): void
    {
        $roleLess = $this->user();
        $executive = $this->user();
        $executive->assignRole(Role::firstOrCreate(['name' => 'Executive'], ['guard_name' => 'web']));

        foreach (['performance', 'compliance', 'audit', 'executive', 'operational', 'trend', 'unknown'] as $type) {
            $this->assertFalse(app(ReportPolicy::class)->generateType($roleLess, $type));
            $this->assertSame($type !== 'unknown', app(ReportPolicy::class)->generateType($executive, $type));
        }

        $policy = app(EvidenceDocumentPolicy::class);
        $largePdf = ['size' => 20 * 1024 * 1024, 'type' => 'application/pdf'];

        $this->assertFalse($policy->checkFileRestrictions($roleLess, $largePdf));
        $this->assertTrue($policy->checkFileRestrictions($executive, $largePdf));
        $this->assertTrue($policy->checkStorageQuota($roleLess));
    }

    /**
     * Target carries no instansi column, so a non-admin only passes its tenant
     * check as a tenantless user. Every other model is created in the user's
     * instansi so the probes, and not the tenant rule, decide the outcome.
     */
    private function user(bool $tenantless = false): User
    {
        return User::factory()->create($tenantless ? [] : ['instansi_id' => $this->instansi->id]);
    }

    /**
     * @return list<array{0: class-string, 1: bool, 2: ?string, 3: ?string, 4: list<string>}>
     */
    private function matrix(): array
    {
        $classLevel = fn (string $model): array => [$model, true, null, null, [
            EvidenceDocument::class => ['bulkUpload', 'bulkValidate'],
        ][$model] ?? []];

        return [
            $classLevel(Target::class),
            [Target::class, false, 'draft', null, ['delete', 'approve', 'reject', 'audit', 'adjustAfterApproval']],
            [Target::class, false, 'submitted', null, ['delete', 'setTarget', 'audit', 'adjustAfterApproval']],
            [Target::class, false, 'approved', null, ['delete', 'update', 'setTarget', 'approve', 'reject']],
            $classLevel(Report::class),
            ...array_map(fn (string $type) => [Report::class, false, 'completed', $type, ['delete']], ['performance', 'compliance', 'audit', 'executive', 'operational', 'trend', 'unknown']),
            $classLevel(EvidenceDocument::class),
            [EvidenceDocument::class, false, 'draft', null, ['delete', 'validate', 'reject', 'audit', 'attachToAssessment']],
            [EvidenceDocument::class, false, 'submitted', null, ['delete', 'audit', 'attachToPerformanceData', 'attachToAssessment']],
            [EvidenceDocument::class, false, 'validated', null, ['delete', 'update', 'validate', 'reject', 'attachToPerformanceData']],
            $classLevel(AssessmentCriterion::class),
            [AssessmentCriterion::class, false, null, null, ['delete']],
        ];
    }

    /**
     * Abilities per model whose Gate call takes a model or the class itself.
     * Target::submit depends on the calendar (checkDeadline) and is left out;
     * the string and array abilities are driven by the direct-probe test.
     *
     * @return list<string>
     */
    private function abilitiesOf(string $model, bool $classLevel): array
    {
        $abilities = [
            Target::class => [
                'class' => ['viewAny', 'create', 'bulkSet', 'bulkApprove'],
                'model' => ['view', 'update', 'delete', 'setTarget', 'approve', 'reject', 'audit', 'viewHistory', 'viewAnalytics', 'exportData', 'viewComplianceStatus', 'compareWithPerformance', 'adjustAfterApproval'],
            ],
            Report::class => [
                'class' => ['viewAny', 'create', 'generate', 'schedule', 'customizeTemplate', 'bulkGenerate', 'bulkExport'],
                'model' => ['view', 'approve', 'update', 'delete', 'download', 'export', 'share', 'publish', 'archive', 'viewHistory', 'viewAnalytics', 'viewComplianceStatus'],
            ],
            EvidenceDocument::class => [
                'class' => ['viewAny', 'create', 'upload', 'bulkUpload', 'bulkValidate'],
                'model' => ['view', 'update', 'delete', 'download', 'validate', 'reject', 'audit', 'attachToPerformanceData', 'attachToAssessment', 'viewMetadata', 'viewValidationHistory', 'viewAuditTrail', 'viewComplianceStatus'],
            ],
            AssessmentCriterion::class => [
                'class' => ['viewAny', 'create'],
                'model' => ['view', 'update', 'delete'],
            ],
        ];

        return $abilities[$model][$classLevel ? 'class' : 'model'];
    }

    /**
     * Build the Gate argument for one matrix row. The deny probe is also the
     * uploader of the evidence document so the ownership branches execute.
     */
    private function argument(string $model, bool $classLevel, ?string $status, ?string $reportType, ?User $uploader = null): object|string
    {
        if ($classLevel) {
            return $model;
        }

        return match ($model) {
            // (indicator, year) is unique, so every target gets its own indicator.
            Target::class => Target::factory()->create([
                'status' => $status,
                'performance_indicator_id' => PerformanceIndicator::factory()->create(['instansi_id' => $this->instansi->id]),
            ]),
            // ReportFactory still writes a `metadata` column the schema lacks.
            Report::class => Report::forceCreate([
                'id' => str()->uuid(),
                'instansi_id' => $this->instansi->id,
                'generated_by' => ($uploader ?? $this->user())->id,
                'created_by' => ($uploader ?? $this->user())->id,
                'report_type' => $reportType ?? 'performance',
                'title' => 'Laporan '.$reportType,
                'period' => '2026',
                'status' => $status,
                'generated_at' => now(),
            ]),
            // EvidenceDocumentFactory also writes a `metadata` column the schema lacks.
            EvidenceDocument::class => tap(EvidenceDocument::create([
                'performance_data_id' => PerformanceData::factory()->create([
                    'performance_indicator_id' => PerformanceIndicator::factory()->create(['instansi_id' => $this->instansi->id]),
                    'instansi_id' => $this->instansi->id,
                ])->id,
                'file_name' => 'bukti.pdf',
                'file_path' => 'evidence_documents/bukti.pdf',
                'file_type' => 'application/pdf',
                'file_size' => 9,
            ]), function (EvidenceDocument $document) use ($status, $uploader): void {
                $document->forceFill(['status' => $status, 'uploaded_by' => $uploader?->id])->save();
            }),
            AssessmentCriterion::class => AssessmentCriterion::factory()->create(),
        };
    }
}
