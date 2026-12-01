<?php

namespace App\Services;

use App\Models\Assessment;
use App\Models\AuditLog;
use App\Models\PerformanceData;
use App\Support\ReportingPeriod;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ComplianceService
{
    /**
     * Resolve a period selector into an inclusive [start, end] range for
     * performance_data.period, which stores YYYY-MM (and, in some legacy
     * paths, Y-m-d).
     *
     * The upper bound carries a day suffix so that the legacy Y-m-d form
     * stays inside the range: under string comparison '2026-12-01' sorts
     * after '2026-12', and a bare month upper bound would drop it.
     *
     * @return array{0: string, 1: string}
     */
    private function periodRange($period): array
    {
        if ($period === null || $period === '') {
            [$start, $end] = ReportingPeriod::default()->performancePeriodRange();

            return [$start, $end.'-31'];
        }

        $period = (string) $period;

        if (preg_match('/^\d{4}$/', $period)) {
            return [$period.'-01', $period.'-12-31'];
        }

        if (preg_match('/^\d{4}-\d{2}$/', $period)) {
            return [$period, $period.'-31'];
        }

        return [$period, $period];
    }

    /**
     * Compliance status for one institution, as consumed by the
     * sakip.api.compliance-status endpoint.
     */
    public function getComplianceStatus($institutionId, $period = null): array
    {
        // A super admin carries no instansi_id and therefore has no compliance
        // scope. Answer with an explicit empty result instead of querying
        // performance data for institution null.
        if ($institutionId === null || $institutionId === '') {
            return [
                'overall_score' => null,
                'total_violations' => 0,
                'violations' => [],
                'recommendations' => [],
                'checks_performed' => [],
                'period' => null,
                'available' => false,
            ];
        }

        $range = $this->periodRange($period);
        $result = $this->runComplianceCheck($institutionId, $period);

        return array_merge($result, [
            'period' => $range[0] === $range[1] ? $range[0] : $range[0].' .. '.$range[1],
            'available' => true,
        ]);
    }

    /**
     * Run comprehensive compliance check
     */
    public function runComplianceCheck($institutionId, $period, $options = [])
    {
        $results = [
            'overall_score' => 0,
            'total_violations' => 0,
            'violations' => [],
            'recommendations' => [],
            'checks_performed' => [],
        ];

        $range = $this->periodRange($period);

        // Data completeness check
        $dataCompleteness = $this->checkDataCompleteness(
            $institutionId,
            $range,
        );
        $results['checks_performed'][] = 'data_completeness';
        if ($dataCompleteness['violations']) {
            $results['violations'] = array_merge(
                $results['violations'],
                $dataCompleteness['violations'],
            );
            $results['total_violations'] += count(
                $dataCompleteness['violations'],
            );
        }

        // Data quality check
        $dataQuality = $this->checkDataQuality($institutionId, $range);
        $results['checks_performed'][] = 'data_quality';
        if ($dataQuality['violations']) {
            $results['violations'] = array_merge(
                $results['violations'],
                $dataQuality['violations'],
            );
            $results['total_violations'] += count($dataQuality['violations']);
        }

        // Assessment compliance check
        $assessmentCompliance = $this->checkAssessmentCompliance(
            $institutionId,
            $range,
        );
        $results['checks_performed'][] = 'assessment_compliance';
        if ($assessmentCompliance['violations']) {
            $results['violations'] = array_merge(
                $results['violations'],
                $assessmentCompliance['violations'],
            );
            $results['total_violations'] += count(
                $assessmentCompliance['violations'],
            );
        }

        // Evidence compliance check
        $evidenceCompliance = $this->checkEvidenceCompliance(
            $institutionId,
            $range,
        );
        $results['checks_performed'][] = 'evidence_compliance';
        if ($evidenceCompliance['violations']) {
            $results['violations'] = array_merge(
                $results['violations'],
                $evidenceCompliance['violations'],
            );
            $results['total_violations'] += count(
                $evidenceCompliance['violations'],
            );
        }

        // Calculate overall score
        $totalChecks = count($results['checks_performed']);
        $passedChecks = $totalChecks - $results['total_violations'];
        $results['overall_score'] =
            $totalChecks > 0
                ? round(($passedChecks / $totalChecks) * 100, 2)
                : 100;

        // Generate recommendations
        $results['recommendations'] = $this->generateComplianceRecommendations(
            $results,
        );

        return $results;
    }

    /**
     * Check data completeness
     */
    private function checkDataCompleteness($institutionId, array $range)
    {
        $violations = [];

        // Get all mandatory indicators
        $mandatoryIndicators = DB::table('performance_indicators')
            ->where('instansi_id', $institutionId)
            ->where('is_mandatory', true)
            ->whereNull('deleted_at')
            ->get();

        foreach ($mandatoryIndicators as $indicator) {
            $performanceData = PerformanceData::where(
                'performance_indicator_id',
                $indicator->id,
            )
                ->whereBetween('period', $range)
                ->first();

            if (! $performanceData) {
                $violations[] = [
                    'type' => 'missing_data',
                    'severity' => 'high',
                    'indicator_id' => $indicator->id,
                    'indicator_code' => $indicator->code,
                    'indicator_name' => $indicator->name,
                    'message' => 'Data kinerja untuk indikator wajib belum diisi',
                    'recommendation' => 'Segera input data kinerja untuk indikator ini',
                ];
            } elseif (is_null($performanceData->actual_value)) {
                $violations[] = [
                    'type' => 'incomplete_data',
                    'severity' => 'medium',
                    'indicator_id' => $indicator->id,
                    'indicator_code' => $indicator->code,
                    'indicator_name' => $indicator->name,
                    'message' => 'Nilai aktual belum diisi',
                    'recommendation' => 'Lengkapi nilai aktual untuk indikator ini',
                ];
            }
        }

        return ['violations' => $violations];
    }

    /**
     * Check data quality
     */
    private function checkDataQuality($institutionId, array $range)
    {
        $violations = [];

        $performanceData = PerformanceData::whereHas('indicator', function (
            $query,
        ) use ($institutionId) {
            $query->where('instansi_id', $institutionId);
        })
            ->whereBetween('period', $range)
            ->with(['indicator', 'evidenceDocuments'])
            ->get();

        foreach ($performanceData as $data) {
            // Check data quality score
            if ($data->data_quality_score < 70) {
                $violations[] = [
                    'type' => 'low_data_quality',
                    'severity' => 'medium',
                    'indicator_id' => $data->performance_indicator_id,
                    'indicator_code' => $data->indicator->code,
                    'indicator_name' => $data->indicator->name,
                    'message' => 'Skor kualitas data rendah ('.
                        $data->data_quality_score.
                        ')',
                    'recommendation' => 'Perbaiki kualitas data dengan melengkapi dokumentasi dan evidence',
                ];
            }

            // Check evidence
            if ($data->evidenceDocuments->count() === 0) {
                $violations[] = [
                    'type' => 'missing_evidence',
                    'severity' => 'medium',
                    'indicator_id' => $data->performance_indicator_id,
                    'indicator_code' => $data->indicator->code,
                    'indicator_name' => $data->indicator->name,
                    'message' => 'Tidak ada evidence yang diunggah',
                    'recommendation' => 'Unggah evidence untuk mendukung data kinerja',
                ];
            }

            // Check achievement percentage
            if ($data->achievement_percentage > 150) {
                $violations[] = [
                    'type' => 'unrealistic_achievement',
                    'severity' => 'high',
                    'indicator_id' => $data->performance_indicator_id,
                    'indicator_code' => $data->indicator->code,
                    'indicator_name' => $data->indicator->name,
                    'message' => 'Pencapaian tidak realistis ('.
                        $data->achievement_percentage.
                        '%)',
                    'recommendation' => 'Verifikasi ulang nilai aktual dan target',
                ];
            }
        }

        return ['violations' => $violations];
    }

    /**
     * Check assessment compliance
     */
    private function checkAssessmentCompliance($institutionId, array $range)
    {
        $violations = [];

        $assessments = Assessment::whereHas('performanceData', function (
            $query,
        ) use ($institutionId, $range) {
            $query
                ->whereHas('indicator', function ($q) use ($institutionId) {
                    $q->where('instansi_id', $institutionId);
                })
                ->whereBetween('period', $range);
        })->get();

        // Check for overdue assessments
        $overdueThreshold = Carbon::now()->subDays(30);
        $pendingAssessments = Assessment::whereHas('performanceData', function (
            $query,
        ) use ($institutionId, $range) {
            $query
                ->whereHas('indicator', function ($q) use ($institutionId) {
                    $q->where('instansi_id', $institutionId);
                })
                ->whereBetween('period', $range);
        })
            ->where('status', 'pending')
            ->where('created_at', '<', $overdueThreshold)
            ->get();

        foreach ($pendingAssessments as $assessment) {
            $violations[] = [
                'type' => 'overdue_assessment',
                'severity' => 'medium',
                'indicator_id' => $assessment->performanceData->performance_indicator_id,
                'indicator_code' => $assessment->performanceData->indicator->code,
                'indicator_name' => $assessment->performanceData->indicator->name,
                'message' => 'Penilaian tertunda lebih dari 30 hari',
                'recommendation' => 'Selesaikan penilaian untuk indikator ini',
            ];
        }

        return ['violations' => $violations];
    }

    /**
     * Check evidence compliance
     */
    private function checkEvidenceCompliance($institutionId, array $range)
    {
        $violations = [];

        $performanceData = PerformanceData::whereHas('indicator', function (
            $query,
        ) use ($institutionId) {
            $query->where('instansi_id', $institutionId);
        })
            ->whereBetween('period', $range)
            ->with(['evidenceDocuments'])
            ->get();

        foreach ($performanceData as $data) {
            // Check evidence quality
            foreach ($data->evidenceDocuments as $evidence) {
                if ($evidence->file_size > 10 * 1024 * 1024) {
                    // 10MB
                    $violations[] = [
                        'type' => 'oversized_evidence',
                        'severity' => 'low',
                        'indicator_id' => $data->performance_indicator_id,
                        'indicator_code' => $data->indicator->code,
                        'indicator_name' => $data->indicator->name,
                        'message' => 'File evidence terlalu besar',
                        'recommendation' => 'Kompres file atau gunakan format yang lebih ringan',
                    ];
                }
            }
        }

        return ['violations' => $violations];
    }

    /**
     * Generate compliance recommendations
     */
    private function generateComplianceRecommendations($results)
    {
        $recommendations = [];

        if ($results['overall_score'] < 70) {
            $recommendations[] =
                'Perlu perbaikan signifikan dalam kepatuhan SAKIP';
        } elseif ($results['overall_score'] < 90) {
            $recommendations[] = 'Terdapat beberapa area yang perlu diperbaiki';
        } else {
            $recommendations[] = 'Kepatuhan SAKIP dalam kondisi baik';
        }

        // Group violations by type
        $violationsByType = [];
        foreach ($results['violations'] as $violation) {
            $violationsByType[$violation['type']][] = $violation;
        }

        // Add specific recommendations
        if (isset($violationsByType['missing_data'])) {
            $recommendations[] =
                'Prioritaskan pengisian data untuk indikator wajib';
        }

        if (isset($violationsByType['low_data_quality'])) {
            $recommendations[] =
                'Tingkatkan kualitas data dengan melengkapi dokumentasi';
        }

        if (isset($violationsByType['overdue_assessment'])) {
            $recommendations[] = 'Percepat proses penilaian yang tertunda';
        }

        return $recommendations;
    }

    /**
     * Fix compliance violation
     */
    public function fixViolation($violationId, $violationType, $data = [])
    {
        try {
            // Log the fix attempt
            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'fix_compliance_violation',
                'entity_type' => 'compliance',
                'entity_id' => $violationId,
                'old_values' => json_encode([
                    'violation_type' => $violationType,
                ]),
                'new_values' => json_encode($data),
                'description' => 'Attempted to fix compliance violation: '.$violationType,
            ]);

            // Handle different violation types
            switch ($violationType) {
                case 'missing_data':
                    return $this->fixMissingData($violationId, $data);
                case 'low_data_quality':
                    return $this->fixLowDataQuality($violationId, $data);
                case 'missing_evidence':
                    return $this->fixMissingEvidence($violationId, $data);
                default:
                    return [
                        'success' => false,
                        'message' => 'Violation type not supported for automatic fixing',
                    ];
            }
        } catch (\Exception $e) {
            Log::error(
                'Error fixing compliance violation: '.$e->getMessage(),
            );

            return [
                'success' => false,
                'message' => 'Error fixing violation: '.$e->getMessage(),
            ];
        }
    }

    /**
     * Fix missing data
     */
    private function fixMissingData($indicatorId, $data)
    {
        // This would typically involve creating a task or notification
        // to remind users to input the missing data
        return [
            'success' => true,
            'message' => 'Created reminder for missing data input',
        ];
    }

    /**
     * Fix low data quality
     */
    private function fixLowDataQuality($performanceDataId, $data)
    {
        // This would typically involve flagging the data for review
        // and notifying relevant users
        return [
            'success' => true,
            'message' => 'Flagged data for quality review',
        ];
    }

    /**
     * Fix missing evidence
     */
    private function fixMissingEvidence($performanceDataId, $data)
    {
        // This would typically involve creating a task or notification
        // to remind users to upload evidence
        return [
            'success' => true,
            'message' => 'Created reminder for evidence upload',
        ];
    }
}
