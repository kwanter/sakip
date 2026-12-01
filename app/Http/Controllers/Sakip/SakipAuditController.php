<?php

namespace App\Http\Controllers\Sakip;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Policies\AuditLogPolicy;
use App\Services\ComplianceService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * SAKIP Audit Controller
 *
 * Handles audit trails, activity logs, and compliance monitoring
 * for the SAKIP module with comprehensive audit and compliance tracking.
 */
class SakipAuditController extends Controller
{
    protected ComplianceService $complianceService;

    /**
     * Constructor with dependency injection
     */
    public function __construct(ComplianceService $complianceService)
    {
        $this->complianceService = $complianceService;
    }

    /**
     * Check if user can view all audit logs (system-wide access)
     * This replaces hardcoded hasRole('superadmin') checks with policy-based authorization
     */
    private function canViewAllAuditLogs($user): bool
    {
        return $user->can(AuditLogPolicy::ABILITY_VIEW_ALL, AuditLog::class);
    }

    /**
     * Display audit dashboard
     */
    public function index(Request $request)
    {
        $this->authorize('viewAny', AuditLog::class);

        try {
            $user = Auth::user();
            $instansiId = $user->instansi_id;

            // Get audit logs with filtering
            $query = AuditLog::with(['user', 'instansi'])
                ->where('module', 'SAKIP')
                ->orderBy('created_at', 'desc');

            // Role-based filtering (using policy-based authorization)
            if (! $this->canViewAllAuditLogs($user)) {
                $query->where(function ($q) use ($user, $instansiId) {
                    $q->where('user_id', $user->id)->orWhere(
                        'instansi_id',
                        $instansiId,
                    );
                });
            }

            // Apply filters
            if ($request->filled('action')) {
                $query->where('action', $request->get('action'));
            }

            if ($request->filled('user_id')) {
                $query->where('user_id', $request->get('user_id'));
            }

            if ($request->filled('date_from')) {
                $query->whereDate(
                    'created_at',
                    '>=',
                    $request->get('date_from'),
                );
            }

            if ($request->filled('date_to')) {
                $query->whereDate('created_at', '<=', $request->get('date_to'));
            }

            if ($request->filled('search')) {
                $search = $request->get('search');
                $query->where(function ($q) use ($search) {
                    $q->where('description', 'like', "%{$search}%")
                        ->orWhere('old_values', 'like', "%{$search}%")
                        ->orWhere('new_values', 'like', "%{$search}%");
                });
            }

            $auditLogs = $query->paginate(20);

            // Get audit statistics
            $statistics = $this->getAuditStatistics($user, $instansiId);

            // Get recent activities
            $recentActivities = $this->getRecentActivities($user, $instansiId);

            // Get compliance status
            $complianceResult = $this->complianceService->runComplianceCheck(
                $instansiId,
                date('Y'),
            );

            // Format compliance data for view
            $compliance = [
                'overall_score' => $complianceResult['overall_score'] ?? 0,
                'violations_count' => $complianceResult['total_violations'] ?? 0,
                'last_check' => Carbon::now(),
                'checks' => $this->formatComplianceChecks($complianceResult),
                'violations' => $complianceResult['violations'] ?? [],
                'recommendations' => $complianceResult['recommendations'] ?? [],
            ];

            // Get available actions for filtering
            $availableActions = $this->getAvailableActions();

            return view(
                'sakip.audit.index',
                compact(
                    'auditLogs',
                    'statistics',
                    'recentActivities',
                    'compliance',
                    'availableActions',
                ),
            );
        } catch (\Exception $e) {
            Log::error('Audit index error: '.$e->getMessage());

            return back()->with(
                'error',
                'Terjadi kesalahan saat memuat halaman audit.',
            );
        }
    }

    /**
     * Show audit log details
     */
    public function show(AuditLog $auditLog)
    {
        $this->authorize('view', $auditLog);

        try {
            $auditLog->load(['user', 'instansi']);

            // Parse old and new values
            $oldValues = is_string($auditLog->old_values)
                ? json_decode($auditLog->old_values, true)
                : $auditLog->old_values;
            $newValues = is_string($auditLog->new_values)
                ? json_decode($auditLog->new_values, true)
                : $auditLog->new_values;

            // Calculate changes
            $changes = $this->calculateChanges($oldValues, $newValues);

            // Get related audit logs
            $relatedLogs = AuditLog::where('user_id', $auditLog->user_id)
                ->where('module', 'SAKIP')
                ->where('id', '!=', $auditLog->id)
                ->orderBy('created_at', 'desc')
                ->limit(10)
                ->get();

            return view(
                'sakip.audit.show',
                compact(
                    'auditLog',
                    'oldValues',
                    'newValues',
                    'changes',
                    'relatedLogs',
                ),
            );
        } catch (\Exception $e) {
            Log::error('Show audit log error: '.$e->getMessage());

            return back()->with(
                'error',
                'Terjadi kesalahan saat memuat detail log audit.',
            );
        }
    }

    /**
     * Export audit logs
     */
    public function export(Request $request)
    {
        $this->authorize('export', AuditLog::class);

        $validator = Validator::make($request->all(), [
            'format' => 'required|in:csv,excel,pdf',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date|after_or_equal:date_from',
            'action' => 'nullable|string',
            'user_id' => 'nullable|exists:users,id',
        ]);

        if ($validator->fails()) {
            return response()->json(
                [
                    'success' => false,
                    'message' => 'Validasi gagal.',
                    'errors' => $validator->errors(),
                ],
                422,
            );
        }

        try {
            $user = Auth::user();
            $instansiId = $user->instansi_id;

            // Get audit logs for export
            $query = AuditLog::with(['user', 'instansi'])
                ->where('module', 'SAKIP')
                ->orderBy('created_at', 'desc');

            // Apply filters
            if ($request->filled('date_from')) {
                $query->whereDate(
                    'created_at',
                    '>=',
                    $request->get('date_from'),
                );
            }

            if ($request->filled('date_to')) {
                $query->whereDate('created_at', '<=', $request->get('date_to'));
            }

            if ($request->filled('action')) {
                $query->where('action', $request->get('action'));
            }

            if ($request->filled('user_id')) {
                $query->where('user_id', $request->get('user_id'));
            }

            // Role-based filtering (using policy-based authorization)
            if (! $this->canViewAllAuditLogs($user)) {
                $query->where(function ($q) use ($user, $instansiId) {
                    $q->where('user_id', $user->id)->orWhere(
                        'instansi_id',
                        $instansiId,
                    );
                });
            }

            // SECURITY: the export materialises every matching row, so an
            // unbounded date range can exhaust memory. Refuse rather than
            // truncate: a partial compliance artefact is worse than none.
            $rowLimit = (int) config('sakip.audit.export_row_limit');
            $rowCount = (clone $query)->count();

            if ($rowCount > $rowLimit) {
                return response()->json(
                    [
                        'success' => false,
                        'message' => "Rentang ekspor mencakup {$rowCount} baris, melebihi batas {$rowLimit}. Persempit rentang tanggal.",
                    ],
                    422,
                );
            }

            $auditLogs = $query->limit($rowLimit)->get();

            // Export based on format
            $format = $request->get('format');
            $exportResult = $this->exportAuditLogs($auditLogs, $format);

            // Log the activity
            AuditLog::create([
                'user_id' => $user->id,
                'instansi_id' => $instansiId,
                'action' => 'EXPORT_AUDIT_LOGS',
                'module' => 'SAKIP',
                'description' => "Mengekspor log audit (Format: {$format})",
                'old_values' => null,
                'new_values' => [
                    'format' => $format,
                    'count' => $auditLogs->count(),
                ],
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Log audit berhasil diekspor.',
                'data' => [
                    'file_path' => $exportResult['file_path'],
                    'download_url' => route('sakip.audit.download-export', [
                        'file' => $exportResult['file_name'],
                    ]),
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('Export audit logs error: '.$e->getMessage());

            return response()->json(
                [
                    'success' => false,
                    'message' => 'Terjadi kesalahan saat mengekspor log audit.',
                ],
                500,
            );
        }
    }

    /**
     * Get audit statistics
     */
    public function getStatistics(Request $request)
    {
        $this->authorize('viewStatistics', AuditLog::class);

        try {
            $user = Auth::user();
            $instansiId = $user->instansi_id;
            $period = $request->get('period', '30'); // Default 30 days

            $statistics = $this->getAuditStatistics(
                $user,
                $instansiId,
                $period,
            );

            return response()->json([
                'success' => true,
                'data' => $statistics,
            ]);
        } catch (\Exception $e) {
            Log::error('Get audit statistics error: '.$e->getMessage());

            return response()->json(
                [
                    'success' => false,
                    'message' => 'Terjadi kesalahan saat mengambil statistik audit.',
                ],
                500,
            );
        }
    }

    /**
     * Get compliance status
     */
    public function getComplianceStatus(Request $request)
    {
        $this->authorize('viewCompliance', AuditLog::class);

        try {
            $user = Auth::user();
            $instansiId = $user->instansi_id;

            $complianceStatus = $this->complianceService->getComplianceStatus(
                $instansiId,
            );

            return response()->json([
                'success' => true,
                'data' => $complianceStatus,
            ]);
        } catch (\Exception $e) {
            Log::error('Get compliance status error: '.$e->getMessage());

            return response()->json(
                [
                    'success' => false,
                    'message' => 'Terjadi kesalahan saat mengambil status kepatuhan.',
                ],
                500,
            );
        }
    }

    /**
     * Run compliance check manually
     */
    public function runComplianceCheck(Request $request)
    {
        $this->authorize('viewCompliance', AuditLog::class);

        try {
            $user = Auth::user();
            $instansiId = $user->instansi_id;

            // Get period from request or default to current year
            $period = $request->input('period', now()->year);

            // Get options from request
            $options = $request->input('options', []);

            // Run compliance check through the service
            $result = $this->complianceService->runComplianceCheck(
                $instansiId,
                $period,
                $options,
            );

            return response()->json([
                'success' => true,
                'message' => 'Compliance check completed successfully.',
                'data' => $result,
            ]);
        } catch (\Exception $e) {
            Log::error('Run compliance check error: '.$e->getMessage());

            return response()->json(
                [
                    'success' => false,
                    'message' => 'An error occurred during compliance check.'.
                        $e->getMessage(),
                ],
                500,
            );
        }
    }

    /**
     * Get audit statistics
     */
    private function getAuditStatistics($user, $instansiId, $period = 30)
    {
        $startDate = Carbon::now()->subDays($period);
        $query = AuditLog::where('module', 'SAKIP')->where(
            'created_at',
            '>=',
            $startDate,
        );

        if (! $this->canViewAllAuditLogs($user)) {
            $query->where(function ($q) use ($user, $instansiId) {
                $q->where('user_id', $user->id)->orWhere(
                    'instansi_id',
                    $instansiId,
                );
            });
        }

        $totalLogs = $query->count();
        $byAction = $query
            ->select('action', DB::raw('count(*) as count'))
            ->groupBy('action')
            ->pluck('count', 'action')
            ->toArray();

        $byUser = $query
            ->select('user_id', DB::raw('count(*) as count'))
            ->groupBy('user_id')
            ->pluck('count', 'user_id')
            ->toArray();

        $byDate = $query
            ->select(
                DB::raw('DATE(created_at) as date'),
                DB::raw('count(*) as count'),
            )
            ->groupBy(DB::raw('DATE(created_at)'))
            ->orderBy('date')
            ->pluck('count', 'date')
            ->toArray();

        return [
            'total_logs' => $totalLogs,
            'by_action' => $byAction,
            'by_user' => $byUser,
            'by_date' => $byDate,
            'period' => $period,
        ];
    }

    /**
     * Get recent activities
     */
    private function getRecentActivities($user, $instansiId)
    {
        $query = AuditLog::with(['user'])
            ->where('module', 'SAKIP')
            ->orderBy('created_at', 'desc')
            ->limit(20);

        if (! $this->canViewAllAuditLogs($user)) {
            $query->where(function ($q) use ($user, $instansiId) {
                $q->where('user_id', $user->id)->orWhere(
                    'instansi_id',
                    $instansiId,
                );
            });
        }

        return $query->get();
    }

    /**
     * Calculate changes between old and new values
     */
    private function calculateChanges($oldValues, $newValues)
    {
        $changes = [];

        if (is_array($oldValues) && is_array($newValues)) {
            foreach ($newValues as $key => $newValue) {
                if (
                    ! array_key_exists($key, $oldValues) ||
                    $oldValues[$key] !== $newValue
                ) {
                    $changes[$key] = [
                        'old' => $oldValues[$key] ?? null,
                        'new' => $newValue,
                    ];
                }
            }
        }

        return $changes;
    }

    /**
     * Get available actions for filtering
     */
    private function getAvailableActions()
    {
        return [
            'CREATE' => 'Create',
            'UPDATE' => 'Update',
            'DELETE' => 'Delete',
            'APPROVE' => 'Approve',
            'REJECT' => 'Reject',
            'SUBMIT_FOR_APPROVAL' => 'Submit for Approval',
            'GENERATE_FILE' => 'Generate File',
            'DOWNLOAD' => 'Download',
            'IMPORT' => 'Import',
            'EXPORT' => 'Export',
            'CALCULATE' => 'Calculate',
            'ASSESS' => 'Assess',
            'GENERATE_COMPLIANCE_REPORT' => 'Generate Compliance Report',
            'EXPORT_AUDIT_LOGS' => 'Export Audit Logs',
        ];
    }

    /**
     * Format compliance checks for view
     */
    private function formatComplianceChecks($complianceResult)
    {
        $checks = [];
        $checksPerformed = $complianceResult['checks_performed'] ?? [];
        $totalChecks = count($checksPerformed);
        $violations = $complianceResult['violations'] ?? [];

        // Define check details
        $checkDefinitions = [
            'data_completeness' => [
                'name' => 'Data Completeness',
                'description' => 'Checking if all mandatory indicators have data',
            ],
            'data_quality' => [
                'name' => 'Data Quality',
                'description' => 'Validating data quality scores and accuracy',
            ],
            'assessment_compliance' => [
                'name' => 'Assessment Compliance',
                'description' => 'Checking assessment status and timeliness',
            ],
            'evidence_compliance' => [
                'name' => 'Evidence Compliance',
                'description' => 'Validating evidence documents and quality',
            ],
        ];

        foreach ($checksPerformed as $checkKey) {
            $checkViolations = array_filter($violations, function ($v) use (
                $checkKey,
            ) {
                return isset($v['check_type']) &&
                    $v['check_type'] === $checkKey;
            });

            $violationCount = count($checkViolations);
            $status = $violationCount === 0 ? 'passed' : 'failed';
            $score =
                $violationCount === 0
                    ? 100
                    : max(0, 100 - $violationCount * 10);

            $checks[] = [
                'name' => $checkDefinitions[$checkKey]['name'] ??
                    ucfirst(str_replace('_', ' ', $checkKey)),
                'description' => $checkDefinitions[$checkKey]['description'] ?? '',
                'status' => $status,
                'score' => $score,
                'violations' => $violationCount,
            ];
        }

        return $checks;
    }

    /**
     * Export audit logs
     */
    private function exportAuditLogs($auditLogs, $format)
    {
        $fileName = 'audit_logs_'.Carbon::now()->format('Y_m_d_H_i_s');
        $filePath = 'exports/audit/'.$fileName;

        switch ($format) {
            case 'csv':
                return $this->exportToCSV($auditLogs, $filePath.'.csv');
            case 'excel':
                return $this->exportToExcel($auditLogs, $filePath.'.xlsx');
            case 'pdf':
                return $this->exportToPDF($auditLogs, $filePath.'.pdf');
            default:
                throw new \Exception('Format ekspor tidak didukung.');
        }
    }

    /**
     * Export to CSV
     */
    private function exportToCSV($auditLogs, $filePath)
    {
        // Implementation for CSV export
        // This would typically use a CSV library or Laravel's CSV export functionality
        return ['file_path' => $filePath, 'file_name' => basename($filePath)];
    }

    /**
     * Export to Excel
     */
    private function exportToExcel($auditLogs, $filePath)
    {
        // Implementation for Excel export
        // This would typically use PhpSpreadsheet or Laravel Excel package
        return ['file_path' => $filePath, 'file_name' => basename($filePath)];
    }

    /**
     * Export to PDF
     */
    private function exportToPDF($auditLogs, $filePath)
    {
        // Implementation for PDF export
        // This would typically use DomPDF or similar PDF library
        return ['file_path' => $filePath, 'file_name' => basename($filePath)];
    }
}
