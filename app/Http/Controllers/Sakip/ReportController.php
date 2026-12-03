<?php

namespace App\Http\Controllers\Sakip;

use App\Http\Controllers\Controller;
use App\Models\Assessment;
use App\Models\AuditLog;
use App\Models\PerformanceIndicator;
use App\Models\Report;
use App\Models\ReportTemplate;
use App\Models\User;
use App\Services\DropdownCacheService;
use App\Services\ReportCalculationService;
use App\Services\ReportGenerationService;
use App\Services\TemplateService;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\MessageBag;
use Illuminate\Validation\Rule;

/**
 * Report Controller
 *
 * Handles report generation, templates, export options, and submission tracking
 * for the SAKIP module with comprehensive reporting capabilities.
 */
class ReportController extends Controller
{
    protected ReportGenerationService $reportService;

    protected TemplateService $templateService;

    protected ReportCalculationService $calculationService;

    protected DropdownCacheService $dropdownCache;

    /**
     * Constructor with dependency injection
     */
    public function __construct(
        ReportGenerationService $reportService,
        TemplateService $templateService,
        ReportCalculationService $calculationService,
        DropdownCacheService $dropdownCache,
    ) {
        $this->reportService = $reportService;
        $this->templateService = $templateService;
        $this->calculationService = $calculationService;
        $this->dropdownCache = $dropdownCache;
    }

    /**
     * Display report dashboard
     */
    public function index(Request $request)
    {
        $this->authorize('viewAny', Report::class);

        try {
            /** @var User $user */
            $user = Auth::user();
            $instansiId = $user->instansi_id;
            $currentYear = Carbon::now()->year;

            // Get reports based on user role
            $query = Report::with(['creator', 'approver'])->whereYear(
                'period',
                $currentYear,
            );

            // Role-based filtering
            if (! $user->hasRole('superadmin')) {
                $query->where(function ($q) use ($user, $instansiId) {
                    $q->where('created_by', $user->id)->orWhere(
                        'instansi_id',
                        $instansiId,
                    );
                });
            }

            // Apply filters
            if ($request->filled('status')) {
                $query->where('status', $request->get('status'));
            }

            if ($request->filled('type')) {
                $query->where('report_type', $request->get('type'));
            }

            if ($request->filled('period')) {
                $query->where('period', $request->get('period'));
            }

            if ($request->filled('category')) {
                $query->where('category', $request->get('category'));
            }

            $reports = $query->orderBy('created_at', 'desc')->paginate(15);

            // Get report statistics
            $statistics = $this->calculationService->getReportStatistics(
                $user,
                $currentYear,
            );

            // Get available templates
            $templates = $this->templateService->getAvailableTemplates(
                'sakip',
                $instansiId,
            );

            // Get recent reports
            $recentReports = Report::with(['creator', 'approver'])
                ->whereYear('period', $currentYear)
                ->where(function ($q) use ($user, $instansiId) {
                    if (! $user->hasRole('superadmin')) {
                        $q->where('created_by', $user->id)->orWhere(
                            'instansi_id',
                            $instansiId,
                        );
                    }
                })
                ->orderBy('updated_at', 'desc')
                ->limit(10)
                ->get();

            return view(
                'sakip.reports.index',
                compact(
                    'reports',
                    'statistics',
                    'templates',
                    'recentReports',
                    'currentYear',
                ),
            );
        } catch (\Exception $e) {
            Log::error('Report index error: '.$e->getMessage());

            return back()->with(
                'error',
                'Terjadi kesalahan saat memuat halaman laporan.',
            );
        }
    }

    /**
     * Show report creation form
     */
    /**
     * Use a report template: send the user to the create form with the
     * template preselected. (Route sakip.reports.template previously pointed
     * at a method that did not exist, producing a 500 for every click.)
     */
    public function template(ReportTemplate $template)
    {
        $this->authorize('create', Report::class);

        if (! $template->is_active) {
            abort(404, 'Template tidak tersedia.');
        }

        return redirect()->route('sakip.reports.create', [
            'template_id' => $template->id,
        ]);
    }

    /**
     * Display report dashboard
     */
    public function create(Request $request)
    {
        $this->authorize('create', Report::class);

        try {
            /** @var User $user */
            $user = Auth::user();
            $currentYear = Carbon::now()->year;

            // Get available templates (global or own instansi only)
            $templates = $this->templateService->getAvailableTemplates(
                'sakip',
                $user->instansi_id,
            );

            // Get all institutions for dropdown (cached)
            $instansis = $this->dropdownCache->getActiveInstansi();

            // Get performance data for report generation. Super Admin has no
            // instansi, so every indicator is listed for selection. Only the
            // instansi relation is loaded: the form reads nothing else, and
            // the old eager loads named a non-existent `assessments` relation
            // that threw as soon as the list was non-empty.
            // shortcut: unbounded list for Super Admin, add an instansi filter or search when it outgrows one page.
            $indicators = PerformanceIndicator::when(
                ! $user->isAdmin(),
                fn ($query) => $query->where('instansi_id', $user->instansi_id),
            )
                ->with('instansi')
                ->orderBy('name')
                ->get();

            // Get available periods
            $availablePeriods = $this->calculationService->getAvailableReportPeriods();

            return view(
                'sakip.reports.create',
                compact(
                    'templates',
                    'instansis',
                    'indicators',
                    'availablePeriods',
                    'currentYear',
                ),
            );
        } catch (\Exception $e) {
            Log::error('Report create form error: '.$e->getMessage());

            return back()->with(
                'error',
                'Terjadi kesalahan saat memuat formulir pembuatan laporan.',
            );
        }
    }

    /**
     * Store report
     */
    /**
     * Store report
     */
    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $this->authorize('create', Report::class);

        // Tenant binding: ordinary actors may only reference their own
        // instansi's indicators; Super Admin keeps cross-instansi authority
        // but has no instansi, so the report's tenant is derived from the
        // selection and every indicator must belong to the same one.
        /** @var User $currentUser */
        $currentUser = Auth::user();
        $isAdmin = $currentUser !== null && $currentUser->isAdmin();
        $indicatorRule = $isAdmin
            ? 'exists:performance_indicators,id'
            : Rule::exists('performance_indicators', 'id')->where(
                'instansi_id',
                $currentUser?->instansi_id,
            );

        $validator = Validator::make($request->all(), [
            'report_type' => 'required|in:monthly,quarterly,semester,annual,custom',
            'period' => 'required|string|max:20',
            'category' => 'required|in:performance,assessment,compliance,summary',
            'title' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
            'template_id' => 'nullable|exists:report_templates,id',
            'indicators' => [
                'required',
                'array',
                'min:1',
                function (string $attribute, mixed $value, Closure $fail) use ($isAdmin) {
                    if ($isAdmin
                        && PerformanceIndicator::whereIn('id', $value)->distinct()->count('instansi_id') > 1) {
                        $fail('Pilih indikator dari satu instansi yang sama.');
                    }
                },
            ],
            'indicators.*' => [$indicatorRule],
            'include_assessments' => 'nullable|boolean',
            'include_benchmarks' => 'nullable|boolean',
            'include_recommendations' => 'nullable|boolean',
            'format' => 'required|in:pdf,excel,word',
        ]);

        if ($validator->fails()) {
            return $this->storeErrorResponse($validator->errors());
        }

        // Template availability: global or own-instansi, active templates only.
        if ($request->filled('template_id')) {
            $template = ReportTemplate::find($request->get('template_id'));
            if ($template === null || ! $template->isAvailableFor(Auth::user()?->instansi_id)) {
                $validator->errors()->add('template_id', 'Template tidak tersedia untuk instansi Anda.');

                return $this->storeErrorResponse($validator->errors());
            }
        }

        // Ordinary actors are pinned to their own instansi; Super Admin's
        // tenant is the (single) instansi of the selected indicators. Keyed off
        // the role, not instansi_id nullness: a Super Admin may carry an
        // instansi while selecting another instansi's indicators.
        $user = Auth::user();
        $instansiId = $isAdmin
            ? PerformanceIndicator::whereIn('id', $request->get('indicators'))->value('instansi_id')
            : $user->instansi_id;

        DB::beginTransaction();
        try {
            // Create report record
            $report = new Report([
                'report_type' => $request->get('report_type'),
                'period' => $request->get('period'),
                'category' => $request->get('category'),
                'title' => $request->get('title'),
                'description' => $request->get('description'),
                'template_id' => $request->get('template_id'),
                'instansi_id' => $instansiId,
                'generated_by' => $user->id,
                'status' => 'draft',
                'created_by' => $user->id,
                'updated_by' => $user->id,
            ]);
            $report->save();

            // Store selected indicators
            $report->indicators()->attach($request->get('indicators'));

            // Generate report content
            $reportContent = $this->generateReportContent(
                $report,
                $request->get('indicators'),
                $request->only([
                    'include_assessments',
                    'include_benchmarks',
                    'include_recommendations',
                ]),
            );

            // Update report with generated content
            $report->update([
                'content' => $reportContent,
                'file_path' => null,
            ]);

            // Log the activity
            $auditLog = new AuditLog([
                'user_id' => $user->id,
                'instansi_id' => $instansiId,
                'action' => 'CREATE',
                'module' => 'SAKIP',
                'description' => "Membuat laporan: {$report->title} (Periode: {$report->period})",
                'old_values' => null,
                'new_values' => $report->toArray(),
            ]);
            $auditLog->save();

            DB::commit();

            if ($request->expectsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Laporan berhasil dibuat.',
                    'data' => [
                        'id' => $report->id,
                        'status' => $report->status,
                    ],
                ]);
            }

            // The reports index lists the new report; there is no
            // sakip.reports.show view in this repository to redirect to.
            return redirect()
                ->route('sakip.reports.index')
                ->with('success', 'Laporan berhasil dibuat.');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Store report error: '.$e->getMessage());

            if ($request->expectsJson()) {
                return response()->json(
                    [
                        'success' => false,
                        'message' => 'Terjadi kesalahan saat membuat laporan.',
                    ],
                    500,
                );
            }

            return back()
                ->withInput()
                ->with('error', 'Terjadi kesalahan saat membuat laporan.');
        }
    }

    /**
     * Validation failures answer in the caller's shape: 422 JSON for API
     * clients, a redirect back with errors and old input for the Blade form.
     */
    private function storeErrorResponse(MessageBag $errors): JsonResponse|RedirectResponse
    {
        if (request()->expectsJson()) {
            return response()->json([
                'success' => false,
                'message' => 'Validasi gagal.',
                'errors' => $errors,
            ], 422);
        }

        return back()->withInput()->withErrors($errors);
    }

    /**
     * Export a report in the requested format: generate the file when
     * needed, record it on the report, then stream it as a download.
     * (Route sakip.reports.export previously pointed at a method that did
     * not exist, producing a 500 for every export attempt.)
     */
    public function export(Report $report, string $format)
    {
        $this->authorize('export', $report);

        if (! in_array($format, ['pdf', 'excel', 'word'], true)) {
            abort(404, 'Format laporan tidak didukung.');
        }

        try {
            $filePath = $this->generateReportFile($report, $format);

            $report->update([
                'file_path' => $filePath,
                'file_format' => $format,
                'status' => 'completed',
                'generated_at' => Carbon::now(),
                'updated_by' => Auth::id(),
            ]);

            AuditLog::create([
                'user_id' => Auth::id(),
                'instansi_id' => Auth::user()->instansi_id,
                'action' => 'EXPORT',
                'module' => 'SAKIP',
                'description' => "Menghasilkan file laporan: {$report->title} (Format: {$format})",
                'old_values' => null,
                'new_values' => ['file_path' => $filePath, 'format' => $format],
            ]);

            $extension = $format === 'excel' ? 'xlsx' : ($format === 'word' ? 'doc' : 'pdf');
            $downloadFilename = $this->sanitizeFilename(
                $report->title ?? $report->report_type ?? 'laporan',
            ).'.'.$extension;

            return Storage::download($filePath, $downloadFilename);
        } catch (\Exception $e) {
            Log::error('Export report error: '.$e->getMessage());

            return back()->with(
                'error',
                'Terjadi kesalahan saat menghasilkan file laporan.',
            );
        }
    }

    /**
     * Show report details
     */
    public function show(Report $report)
    {
        $this->authorize('view', $report);

        try {
            $report->load(['creator', 'approver', 'indicators']);

            // Get report content with data
            $reportData = $this->getReportData($report);

            // Get related reports
            $relatedReports = Report::where('id', '!=', $report->id)
                ->where('instansi_id', $report->instansi_id)
                ->where('report_type', $report->report_type)
                ->orderBy('period', 'desc')
                ->limit(5)
                ->get();

            return view(
                'sakip.reports.show',
                compact('report', 'reportData', 'relatedReports'),
            );
        } catch (\Exception $e) {
            Log::error('Show report error: '.$e->getMessage());

            return back()->with(
                'error',
                'Terjadi kesalahan saat memuat detail laporan.',
            );
        }
    }

    /**
     * Generate report file
     */
    public function generateFile(Request $request, Report $report)
    {
        $this->authorize('generateFile', $report);

        $validator = Validator::make($request->all(), [
            'format' => 'required|in:pdf,excel,word',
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
            $format = $request->get('format');

            // Generate report file based on format
            $filePath = $this->generateReportFile($report, $format);

            // Update report with file path
            $report->update([
                'file_path' => $filePath,
                'file_format' => $format,
                'generated_at' => Carbon::now(),
                'generated_by' => $user->id,
            ]);

            // Log the activity
            AuditLog::create([
                'user_id' => $user->id,
                'instansi_id' => $user->instansi_id,
                'action' => 'GENERATE_FILE',
                'module' => 'SAKIP',
                'description' => "Menghasilkan file laporan: {$report->title} (Format: {$format})",
                'old_values' => null,
                'new_values' => ['file_path' => $filePath, 'format' => $format],
            ]);

            return response()->json([
                'success' => true,
                'message' => 'File laporan berhasil dibuat.',
                'data' => [
                    'file_path' => $filePath,
                    'download_url' => route('sakip.reports.download', [
                        'report' => $report->id,
                    ]),
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('Generate report file error: '.$e->getMessage());

            return response()->json(
                [
                    'success' => false,
                    'message' => 'Terjadi kesalahan saat membuat file laporan.',
                ],
                500,
            );
        }
    }

    /**
     * Submit report for approval
     */
    public function submitForApproval(Request $request, Report $report)
    {
        $this->authorize('submitForApproval', $report);

        $validator = Validator::make($request->all(), [
            'submission_notes' => 'nullable|string|max:1000',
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

        DB::beginTransaction();
        try {
            $user = Auth::user();
            $oldStatus = $report->status;

            // Update report status
            $report->update([
                'status' => 'pending_approval',
                'submission_notes' => $request->get('submission_notes'),
                'submitted_at' => Carbon::now(),
                'submitted_by' => $user->id,
                'updated_by' => $user->id,
            ]);

            // Log the activity
            AuditLog::create([
                'user_id' => $user->id,
                'instansi_id' => $user->instansi_id,
                'action' => 'SUBMIT_FOR_APPROVAL',
                'module' => 'SAKIP',
                'description' => "Mengirim laporan untuk persetujuan: {$report->title}",
                'old_values' => ['status' => $oldStatus],
                'new_values' => ['status' => 'pending_approval'],
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Laporan berhasil dikirim untuk persetujuan.',
                'data' => [
                    'id' => $report->id,
                    'status' => $report->status,
                ],
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Submit report for approval error: '.$e->getMessage());

            return response()->json(
                [
                    'success' => false,
                    'message' => 'Terjadi kesalahan saat mengirim laporan untuk persetujuan.',
                ],
                500,
            );
        }
    }

    /**
     * Approve report
     */
    public function approve(Request $request, Report $report)
    {
        $this->authorize('approve', $report);

        $validator = Validator::make($request->all(), [
            'approval_decision' => 'required|in:approved,rejected',
            'approval_notes' => 'nullable|string|max:1000',
        ]);

        if ($validator->fails()) {
            if ($request->expectsJson()) {
                return response()->json(
                    [
                        'success' => false,
                        'message' => 'Validasi gagal.',
                        'errors' => $validator->errors(),
                    ],
                    422,
                );
            }

            return redirect()->back()->withErrors($validator)->withInput();
        }

        DB::beginTransaction();
        try {
            $user = Auth::user();
            $oldStatus = $report->status;
            $approvalDecision = $request->input('approval_decision');
            $reportLabel = $report->title ?? $report->report_type ?? $report->id;

            // The reports table has no approval_notes or approved_at columns; persist approval metadata in parameters.
            $parameters = is_array($report->parameters) ? $report->parameters : [];
            $parameters['approval'] = [
                'decision' => $approvalDecision,
                'notes' => $request->input('approval_notes'),
                'approver_id' => $user->id,
                'approved_at' => Carbon::now()->toIso8601String(),
            ];

            $nextStatus = $approvalDecision === 'approved' ? 'approved' : 'rejected';

            $report->update([
                'approver_id' => $user->id,
                'status' => $nextStatus,
                'parameters' => $parameters,
                'updated_by' => $user->id,
            ]);

            AuditLog::create([
                'user_id' => $user->id,
                'instansi_id' => $report->instansi_id ?? $user->instansi_id,
                'action' => 'APPROVE',
                'module' => 'SAKIP',
                'description' => "Memproses laporan: {$reportLabel} (Keputusan: {$approvalDecision})",
                'old_values' => ['status' => $oldStatus],
                'new_values' => ['status' => $nextStatus],
            ]);

            DB::commit();

            if ($request->expectsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Laporan berhasil diproses.',
                    'data' => [
                        'id' => $report->id,
                        'status' => $report->status,
                        'decision' => $approvalDecision,
                    ],
                ]);
            }

            return redirect()
                ->route('sakip.reports.index')
                ->with(
                    'success',
                    $approvalDecision === 'approved'
                        ? 'Laporan berhasil disetujui.'
                        : 'Laporan berhasil ditolak.',
                );
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Approve report error: '.$e->getMessage());

            $errorMessage = 'Terjadi kesalahan saat memproses persetujuan laporan.';

            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $errorMessage], 500)
                : redirect()->back()->with('error', $errorMessage);
        }
    }

    /**
     * Download report file
     */
    public function download(Report $report)
    {
        $this->authorize('download', $report);

        try {
            if (! $report->file_path || ! Storage::exists($report->file_path)) {
                return response()->json(
                    [
                        'success' => false,
                        'message' => 'File laporan tidak tersedia.',
                    ],
                    404,
                );
            }

            // Log download activity
            AuditLog::create([
                'user_id' => Auth::id(),
                'instansi_id' => Auth::user()->instansi_id,
                'action' => 'DOWNLOAD',
                'module' => 'SAKIP',
                'description' => "Mengunduh laporan: {$report->title}",
                'old_values' => null,
                'new_values' => ['file_path' => $report->file_path],
            ]);

            // Sanitize filename to prevent path traversal and injection.
            // reports has no title/file_format columns; fall back to
            // report_type and the stored file extension.
            $sanitizedFilename = $this->sanitizeFilename(
                $report->title ?? $report->report_type ?? 'laporan',
            );
            $extension = $report->file_format
                ?? pathinfo($report->file_path, PATHINFO_EXTENSION);
            $downloadFilename = $sanitizedFilename.'.'.($extension ?: 'pdf');

            return Storage::download(
                $report->file_path,
                $downloadFilename,
            );
        } catch (\Exception $e) {
            Log::error('Download report error: '.$e->getMessage());

            return response()->json(
                [
                    'success' => false,
                    'message' => 'Terjadi kesalahan saat mengunduh laporan.',
                ],
                500,
            );
        }
    }

    /**
     * Sanitize filename to prevent path traversal and injection attacks
     *
     * @param  string  $filename  The filename to sanitize
     * @return string The sanitized filename
     */
    private function sanitizeFilename(string $filename): string
    {
        // Remove any directory traversal components
        $filename = basename($filename);

        // Remove any dangerous characters
        $filename = preg_replace('/[^a-zA-Z0-9._-]/', '_', $filename);

        // Remove multiple consecutive underscores
        $filename = preg_replace('/_+/', '_', $filename);

        // Trim underscores from start and end
        $filename = trim($filename, '_');

        // Ensure filename is not empty
        if (empty($filename)) {
            $filename = 'laporan_'.date('Y-m-d_His');
        }

        // Limit filename length (255 bytes is typical filesystem limit)
        if (strlen($filename) > 200) {
            $filename = substr($filename, 0, 200);
        }

        return $filename;
    }

    /**
     * Delete report
     */
    public function destroy(Report $report)
    {
        $this->authorize('delete', $report);

        DB::beginTransaction();
        try {
            $user = Auth::user();
            $reportTitle = $report->title;
            $oldValues = $report->toArray();

            // Delete file if exists
            if ($report->file_path && Storage::exists($report->file_path)) {
                Storage::delete($report->file_path);
            }

            // Delete report
            $report->delete();

            // Log the activity
            AuditLog::create([
                'user_id' => $user->id,
                'instansi_id' => $user->instansi_id,
                'action' => 'DELETE',
                'module' => 'SAKIP',
                'description' => "Menghapus laporan: {$reportTitle}",
                'old_values' => $oldValues,
                'new_values' => null,
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Laporan berhasil dihapus.',
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Delete report error: '.$e->getMessage());

            return response()->json(
                [
                    'success' => false,
                    'message' => 'Terjadi kesalahan saat menghapus laporan.',
                ],
                500,
            );
        }
    }

    /**
     * Get report statistics
     */
    public function getStatistics(Request $request)
    {
        $this->authorize('viewAny', Report::class);

        try {
            $user = Auth::user();
            $year = $request->get('year', Carbon::now()->year);

            $statistics = $this->getReportStatistics($user, $year);

            return response()->json([
                'success' => true,
                'data' => $statistics,
            ]);
        } catch (\Exception $e) {
            Log::error('Get report statistics error: '.$e->getMessage());

            return response()->json(
                [
                    'success' => false,
                    'message' => 'Terjadi kesalahan saat mengambil statistik laporan.',
                ],
                500,
            );
        }
    }

    /**
     * Get report statistics
     */
    private function getReportStatistics($user, $year)
    {
        // DELEGATED: Moved to ReportCalculationService
        return $this->calculationService->getReportStatistics($user, $year);
    }

    /**
     * Generate report content
     */
    private function generateReportContent(
        Report $report,
        array $indicatorIds,
        array $options,
    ) {
        try {
            $year = Carbon::parse($report->period)->year;

            // Get performance data
            $indicators = PerformanceIndicator::whereIn('id', $indicatorIds)
                ->where('instansi_id', $report->instansi_id)
                ->with([
                    'performanceData' => function ($q) use ($year) {
                        // performance_data.status is an enum of
                        // draft|submitted|validated|rejected; there is no
                        // 'approved' value, so this filter matched nothing
                        // and every report was generated from an empty
                        // indicator set. The period is a varchar holding
                        // either YYYY-MM or Y-m-d, so it is matched by
                        // prefix rather than by whereYear(), which resolves
                        // to strftime() and yields NULL for the short form.
                        $q->where('period', 'like', $year.'-%')
                            ->where('status', 'validated');
                    },
                    'targets' => function ($q) use ($year) {
                        $q->where('year', $year);
                    },
                ])
                ->get();

            // Get assessments if requested
            $assessments = null;
            if ($options['include_assessments'] ?? false) {
                $assessments = Assessment::whereHas(
                    'performanceData',
                    function ($q) use ($indicatorIds) {
                        $q->whereIn('performance_indicator_id', $indicatorIds);
                    },
                )
                    ->whereYear('created_at', $year)
                    ->where('status', 'approved')
                    ->with(['criteriaScores.criterion'])
                    ->get();
            }

            // Generate content based on template or default format
            $content = $this->reportService->generateReportContent(
                $report,
                $indicators,
                $assessments,
                $options,
            );

            return $content;
        } catch (\Exception $e) {
            Log::error('Generate report content error: '.$e->getMessage());
            throw $e;
        }
    }

    /**
     * Generate report file
     */
    private function generateReportFile(Report $report, string $format)
    {
        try {
            // Get report data
            $reportData = $this->getReportData($report);

            // Generate file based on format
            switch ($format) {
                case 'pdf':
                    return $this->reportService->generatePDFFile(
                        $report,
                        $reportData,
                    );
                case 'excel':
                    return $this->reportService->generateExcelFile(
                        $report,
                        $reportData,
                    );
                case 'word':
                    return $this->reportService->generateWordFile(
                        $report,
                        $reportData,
                    );
                default:
                    throw new \Exception('Format laporan tidak didukung.');
            }
        } catch (\Exception $e) {
            Log::error('Generate report file error: '.$e->getMessage());
            throw $e;
        }
    }

    /**
     * Get report data
     */
    private function getReportData(Report $report)
    {
        // DELEGATED: Moved to ReportCalculationService
        return $this->calculationService->getReportData($report);
    }

    /**
     * Calculate report summary
     */
    private function calculateReportSummary(Report $report)
    {
        // DELEGATED: Moved to ReportCalculationService
        return $this->calculationService->calculateReportSummary($report);
    }

    /**
     * Get report trends
     */
    private function getReportTrends(Report $report)
    {
        // DELEGATED: Moved to ReportCalculationService
        return $this->calculationService->getReportTrends($report);
    }

    /**
     * Get report benchmarks
     */
    private function getReportBenchmarks(Report $report)
    {
        // DELEGATED: Moved to ReportCalculationService
        return $this->calculationService->getReportBenchmarks($report);
    }

    // All calculation methods have been moved to ReportCalculationService
    // These methods are now delegated to the service:
    // - calculateInstitutionPerformance()
    // - calculateRegionalPerformance()
    // - calculateNationalPerformance()
    // - getAvailableReportPeriods()
}
