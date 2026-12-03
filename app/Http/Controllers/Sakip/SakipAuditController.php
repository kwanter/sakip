<?php

namespace App\Http\Controllers\Sakip;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Policies\AuditLogPolicy;
use App\Services\ComplianceService;
use App\Services\Export\CellSanitizer;
use Carbon\Carbon;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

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

    private function applyAuditScope(Builder $query, $user): Builder
    {
        if ($this->canViewAllAuditLogs($user)) {
            return $query;
        }

        return $query->where(function (Builder $q) use ($user) {
            $q->where('user_id', $user->id);

            if ($user->instansi_id !== null) {
                $q->orWhere('instansi_id', $user->instansi_id);
            }
        });
    }

    private function exportScopeDirectory($user): string
    {
        if ($this->canViewAllAuditLogs($user)) {
            return 'all';
        }

        if ($user->instansi_id !== null) {
            return 'instansi_'.$user->instansi_id;
        }

        return 'user_'.$user->id;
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

            $this->applyAuditScope($query, $user);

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

            $oldValues = is_string($auditLog->old_values)
                ? json_decode($auditLog->old_values, true)
                : $auditLog->old_values;
            $newValues = is_string($auditLog->new_values)
                ? json_decode($auditLog->new_values, true)
                : $auditLog->new_values;

            $changes = $this->calculateChanges($oldValues, $newValues);

            $relatedQuery = AuditLog::with('user')
                ->where('user_id', $auditLog->user_id)
                ->where('module', 'SAKIP')
                ->where('id', '!=', $auditLog->id)
                ->orderByDesc('created_at')
                ->limit(10);

            $this->applyAuditScope($relatedQuery, Auth::user());
            $relatedLogs = $relatedQuery->get();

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
        } catch (\Throwable $e) {
            Log::error('Show audit log error: '.$e->getMessage());

            return redirect()
                ->route('sakip.audit.index')
                ->with('error', 'Terjadi kesalahan saat memuat detail log audit.');
        }
    }

    /**
     * Return JSON field-level changes for an audit log entry.
     */
    public function getChanges(AuditLog $auditLog)
    {
        $this->authorize('view', $auditLog);

        try {
            $auditLog->load(['user', 'instansi']);

            $oldValues = is_string($auditLog->old_values)
                ? json_decode($auditLog->old_values, true)
                : $auditLog->old_values;
            $newValues = is_string($auditLog->new_values)
                ? json_decode($auditLog->new_values, true)
                : $auditLog->new_values;

            $changes = $this->calculateChanges($oldValues, $newValues);

            return response()->json([
                'success' => true,
                'data' => [
                    'id' => $auditLog->id,
                    'action' => $auditLog->action,
                    'module' => $auditLog->module,
                    'description' => $auditLog->description,
                    'user' => $auditLog->user?->name ?? 'Sistem',
                    'instansi' => $auditLog->instansi?->nama_instansi ?? '-',
                    'created_at' => $auditLog->created_at?->toIso8601String(),
                    'changes' => $changes,
                    'old_values' => $oldValues,
                    'new_values' => $newValues,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('Get audit log changes error: '.$e->getMessage());

            return response()->json(
                [
                    'success' => false,
                    'message' => 'Terjadi kesalahan saat mengambil detail perubahan audit.',
                ],
                500,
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

            $query = AuditLog::with(['user', 'instansi'])
                ->where('module', 'SAKIP')
                ->orderBy('created_at', 'desc');

            if ($request->filled('date_from')) {
                $query->whereDate('created_at', '>=', $request->get('date_from'));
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

            $this->applyAuditScope($query, $user);

            // SECURITY: refuse unbounded exports instead of truncating compliance records.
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

            $format = $request->get('format');
            $exportResult = $this->exportAuditLogs(
                $auditLogs,
                $format,
                $this->exportScopeDirectory($user),
            );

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
        } catch (\Throwable $e) {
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
     * Stream a previously generated audit export confined to the caller's tenant scope.
     */
    public function downloadExport(string $file)
    {
        $this->authorize('export', AuditLog::class);

        if ($file !== basename($file) || preg_match('/^[A-Za-z0-9._-]+\.(csv|xlsx|pdf)$/', $file) !== 1) {
            return response()->json(
                [
                    'success' => false,
                    'message' => 'Nama file ekspor tidak valid.',
                ],
                400,
            );
        }

        $relativePath = 'exports/audit/'.$this->exportScopeDirectory(Auth::user()).'/'.$file;

        if (! Storage::disk('local')->exists($relativePath)) {
            return response()->json(
                [
                    'success' => false,
                    'message' => 'File ekspor tidak ditemukan.',
                ],
                404,
            );
        }

        return Storage::disk('local')->download($relativePath, $file);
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
        $startDate = Carbon::now()->subDays((int) $period);
        $baseQuery = AuditLog::where('module', 'SAKIP')
            ->where('created_at', '>=', $startDate);

        $this->applyAuditScope($baseQuery, $user);

        $totalLogs = (clone $baseQuery)->count();
        $byAction = (clone $baseQuery)
            ->select('action', DB::raw('count(*) as count'))
            ->groupBy('action')
            ->pluck('count', 'action')
            ->toArray();

        $byUser = (clone $baseQuery)
            ->select('user_id', DB::raw('count(*) as count'))
            ->groupBy('user_id')
            ->pluck('count', 'user_id')
            ->toArray();

        $byDate = (clone $baseQuery)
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

        $this->applyAuditScope($query, $user);

        return $query->get();
    }

    /**
     * Calculate changes between old and new values
     */
    private function calculateChanges($oldValues, $newValues): array
    {
        $old = is_array($oldValues) ? $oldValues : [];
        $new = is_array($newValues) ? $newValues : [];
        $keys = array_unique(array_merge(array_keys($old), array_keys($new)));
        $changes = [];

        foreach ($keys as $key) {
            $oldVal = $old[$key] ?? null;
            $newVal = $new[$key] ?? null;

            if (! array_key_exists($key, $old) || ! array_key_exists($key, $new) || $oldVal !== $newVal) {
                $changes[$key] = [
                    'old' => $oldVal,
                    'new' => $newVal,
                ];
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
    private function exportAuditLogs($auditLogs, string $format, string $scopeDir): array
    {
        $fileName = 'audit_logs_'.Carbon::now()->format('Y_m_d_H_i_s').'_'.Str::lower(Str::random(8));
        $filePath = 'exports/audit/'.$scopeDir.'/'.$fileName;

        return match ($format) {
            'csv' => $this->exportToCSV($auditLogs, $filePath.'.csv'),
            'excel' => $this->exportToExcel($auditLogs, $filePath.'.xlsx'),
            'pdf' => $this->exportToPDF($auditLogs, $filePath.'.pdf'),
            default => throw new \InvalidArgumentException('Format ekspor tidak didukung.'),
        };
    }

    /**
     * @return list<array<int, string>>
     */
    private function formatAuditExportRows($auditLogs): array
    {
        $rows = [];
        foreach ($auditLogs as $log) {
            $rows[] = [
                (string) ($log->created_at?->format('Y-m-d H:i:s') ?? ''),
                (string) CellSanitizer::neutralize($log->user?->name ?? 'Sistem'),
                (string) CellSanitizer::neutralize($log->instansi?->nama_instansi ?? '-'),
                (string) CellSanitizer::neutralize($log->action ?? '-'),
                (string) CellSanitizer::neutralize($log->module ?? '-'),
                (string) CellSanitizer::neutralize($log->description ?? '-'),
                (string) CellSanitizer::neutralize($log->ip_address ?? '-'),
            ];
        }

        return $rows;
    }

    /**
     * Export to CSV on the local storage disk.
     */
    private function exportToCSV($auditLogs, string $filePath): array
    {
        $handle = fopen('php://temp', 'w+b');
        if ($handle === false) {
            throw new \RuntimeException('Gagal membuka stream CSV sementara.');
        }

        try {
            fputcsv($handle, ['Waktu', 'Pengguna', 'Instansi', 'Aksi', 'Modul', 'Deskripsi', 'Alamat IP']);
            foreach ($this->formatAuditExportRows($auditLogs) as $row) {
                fputcsv($handle, $row);
            }
            rewind($handle);
            $content = stream_get_contents($handle);
        } finally {
            fclose($handle);
        }

        Storage::disk('local')->put($filePath, (string) $content);

        return ['file_path' => $filePath, 'file_name' => basename($filePath)];
    }

    /**
     * Export to Excel (.xlsx) on the local storage disk.
     */
    private function exportToExcel($auditLogs, string $filePath): array
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Audit Logs');

        $headers = ['Waktu', 'Pengguna', 'Instansi', 'Aksi', 'Modul', 'Deskripsi', 'Alamat IP'];
        foreach ($headers as $colIndex => $header) {
            $cell = Coordinate::stringFromColumnIndex($colIndex + 1).'1';
            $sheet->setCellValue($cell, $header);
        }

        $rowIndex = 2;
        foreach ($this->formatAuditExportRows($auditLogs) as $row) {
            foreach ($row as $colIndex => $value) {
                $cell = Coordinate::stringFromColumnIndex($colIndex + 1).$rowIndex;
                $sheet->setCellValue($cell, $value);
            }
            $rowIndex++;
        }

        $tmpFile = tempnam(sys_get_temp_dir(), 'sakip_audit_');
        if ($tmpFile === false) {
            throw new \RuntimeException('Gagal membuat file sementara Excel.');
        }

        try {
            $writer = new Xlsx($spreadsheet);
            $writer->save($tmpFile);
            $bytes = file_get_contents($tmpFile);
        } finally {
            $spreadsheet->disconnectWorksheets();
            if (is_file($tmpFile)) {
                @unlink($tmpFile);
            }
        }

        Storage::disk('local')->put($filePath, (string) $bytes);

        return ['file_path' => $filePath, 'file_name' => basename($filePath)];
    }

    /**
     * Export to PDF via Dompdf on the local storage disk.
     */
    private function exportToPDF($auditLogs, string $filePath): array
    {
        $rowsHtml = '';
        foreach ($this->formatAuditExportRows($auditLogs) as $row) {
            $cells = array_map(fn (string $cell) => '<td>'.e($cell).'</td>', $row);
            $rowsHtml .= '<tr>'.implode('', $cells).'</tr>';
        }

        if ($rowsHtml === '') {
            $rowsHtml = '<tr><td colspan="7">Tidak ada data log audit.</td></tr>';
        }

        $html = '<!DOCTYPE html><html lang="id"><head><meta charset="utf-8"><style>'
            .'body{font-family:DejaVu Sans,sans-serif;font-size:10px;color:#111;}'
            .'h2{margin:0 0 8px 0;font-size:14px;}'
            .'table{width:100%;border-collapse:collapse;}'
            .'th,td{border:1px solid #ccc;padding:5px;text-align:left;vertical-align:top;}'
            .'th{background:#f3f4f6;}'
            .'</style></head><body>'
            .'<h2>Laporan Log Audit SAKIP</h2>'
            .'<p>Diekspor pada: '.e(Carbon::now()->format('Y-m-d H:i:s')).'</p>'
            .'<table><thead><tr>'
            .'<th>Waktu</th><th>Pengguna</th><th>Instansi</th><th>Aksi</th><th>Modul</th><th>Deskripsi</th><th>Alamat IP</th>'
            .'</tr></thead><tbody>'.$rowsHtml.'</tbody></table></body></html>';

        $options = new Options;
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isHtml5ParserEnabled', true);
        $options->set('isRemoteEnabled', false);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();

        $pdfContent = $dompdf->output();
        unset($dompdf, $options, $html);
        gc_collect_cycles();
        gc_mem_caches();

        Storage::disk('local')->put($filePath, $pdfContent);

        return ['file_path' => $filePath, 'file_name' => basename($filePath)];
    }
}
