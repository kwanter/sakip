<?php

namespace App\Http\Controllers\Sakip;

use App\Http\Controllers\Controller;
use App\Models\Assessment;
use App\Models\AuditLog;
use App\Models\PerformanceData;
use App\Models\PerformanceIndicator;
use App\Models\Scopes\InstansiScope;
use App\Models\User;
use App\Services\AssessmentService;
use App\Services\NotificationService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Assessment Controller
 *
 * Handles assessment workflows, evaluation forms, and approval processes
 * for the SAKIP module with comprehensive assessment management capabilities.
 */
class AssessmentController extends Controller
{
    protected AssessmentService $assessmentService;

    protected NotificationService $notificationService;

    /**
     * Constructor with dependency injection
     */
    public function __construct(
        AssessmentService $assessmentService,
        NotificationService $notificationService,
    ) {
        $this->assessmentService = $assessmentService;
        $this->notificationService = $notificationService;
    }

    /**
     * Display assessment dashboard
     */
    public function index(Request $request)
    {
        $this->authorize('viewAny', Assessment::class);

        try {
            $user = Auth::user();
            $currentYear = Carbon::now()->year;
            $isCrossAgency = $this->isCrossAgencyAssessmentViewer($user);

            $query = Assessment::with([
                'performanceData' => fn ($q) => $q->withoutGlobalScope(InstansiScope::class)
                    ->with(['indicator.instansi', 'instansi']),
                'assessor',
            ]);

            $this->applyAssessmentScope($query, $user);

            $allowedStatuses = ['pending', 'in_review', 'completed', 'approved'];
            if ($request->filled('status') && in_array($request->get('status'), $allowedStatuses, true)) {
                $query->where('status', $request->get('status'));
            }

            if ($request->filled('category')) {
                $category = $request->get('category');
                $query->whereHas('performanceData', function (Builder $pdQuery) use ($category) {
                    $pdQuery->withoutGlobalScope(InstansiScope::class)
                        ->whereHas('indicator', function (Builder $indQuery) use ($category) {
                            $indQuery->withoutGlobalScope(InstansiScope::class)
                                ->where('category', $category);
                        });
                });
            }

            if ($request->filled('period') && is_numeric($request->get('period'))) {
                $query->whereYear('created_at', (int) $request->get('period'));
            }

            $assessments = $query
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->paginate(15)
                ->withQueryString();

            $statistics = $this->getAssessmentStatistics($user);

            $pendingAssessments = $this->getPendingAssessments($user);

            $recentQuery = Assessment::with([
                'performanceData' => fn ($q) => $q->withoutGlobalScope(InstansiScope::class)
                    ->with(['indicator', 'instansi']),
                'assessor',
            ]);
            $this->applyAssessmentScope($recentQuery, $user);
            $recentActivities = $recentQuery
                ->orderByDesc('updated_at')
                ->limit(10)
                ->get();

            $indicatorsQuery = PerformanceIndicator::withoutGlobalScope(InstansiScope::class);
            if (! $isCrossAgency) {
                $user->instansi_id !== null
                    ? $indicatorsQuery->where('instansi_id', $user->instansi_id)
                    : $indicatorsQuery->whereRaw('1 = 0');
            }
            $indicators = $indicatorsQuery->orderBy('name')->get();

            return view(
                'sakip.assessments.index',
                compact(
                    'assessments',
                    'statistics',
                    'pendingAssessments',
                    'recentActivities',
                    'indicators',
                    'currentYear',
                ),
            );
        } catch (\Exception $e) {
            Log::error('Assessment index error: '.$e->getMessage());

            return back()->with(
                'error',
                'Terjadi kesalahan saat memuat halaman penilaian.',
            );
        }
    }

    /**
     * Show assessment creation form (optional ?indicator_id= / ?performance_data_id= pre-filter)
     */
    public function create(Request $request)
    {
        $this->authorize('create', Assessment::class);

        try {
            $user = Auth::user();
            $currentYear = Carbon::now()->year;
            $isCrossAgency = $user->hasRole('Super Admin');
            $indicatorId = $request->query('indicator_id');
            $selectedPerformanceDataId = $request->query('performance_data_id');

            $performanceDataQuery = PerformanceData::withoutGlobalScope(InstansiScope::class)
                ->with([
                    'indicator' => fn ($q) => $q->withoutGlobalScope(InstansiScope::class)->with('instansi'),
                    'instansi',
                ])
                ->where('status', 'validated')
                ->whereNotIn('id', Assessment::withTrashed()->select('performance_data_id'));

            if (! $isCrossAgency) {
                $user->instansi_id !== null
                    ? $performanceDataQuery->where('performance_data.instansi_id', $user->instansi_id)
                    : $performanceDataQuery->whereRaw('1 = 0');
            }

            $selectedIndicator = null;
            if (is_string($indicatorId) && $indicatorId !== '') {
                $performanceDataQuery->where('performance_indicator_id', $indicatorId);

                $indicatorQuery = PerformanceIndicator::withoutGlobalScope(InstansiScope::class)
                    ->whereKey($indicatorId);
                if (! $isCrossAgency) {
                    $user->instansi_id !== null
                        ? $indicatorQuery->where('instansi_id', $user->instansi_id)
                        : $indicatorQuery->whereRaw('1 = 0');
                }
                $selectedIndicator = $indicatorQuery->first();
            }

            $performanceData = $performanceDataQuery
                ->orderByDesc('period')
                ->orderByDesc('created_at')
                ->get();

            $defaultCriteria = [
                [
                    'criteria_name' => 'Ketepatan Capaian Target',
                    'score' => 85,
                    'weight' => 1.0,
                    'justification' => '',
                ],
                [
                    'criteria_name' => 'Kelengkapan Dokumen Bukti',
                    'score' => 85,
                    'weight' => 1.0,
                    'justification' => '',
                ],
                [
                    'criteria_name' => 'Kualitas dan Konsistensi Pelaporan',
                    'score' => 85,
                    'weight' => 1.0,
                    'justification' => '',
                ],
            ];

            return view(
                'sakip.assessments.create',
                compact(
                    'performanceData',
                    'selectedIndicator',
                    'selectedPerformanceDataId',
                    'defaultCriteria',
                    'currentYear',
                ),
            );
        } catch (\Exception $e) {
            Log::error('Assessment create form error: '.$e->getMessage());

            return redirect()
                ->route('sakip.assessments.index')
                ->with('error', 'Terjadi kesalahan saat memuat formulir penilaian.');
        }
    }

    /**
     * Store assessment
     */
    public function store(Request $request)
    {
        $this->authorize('create', Assessment::class);

        $validator = Validator::make($request->all(), [
            'performance_data_id' => 'required|uuid|exists:performance_data,id',
            'assessment_type' => 'nullable|in:monthly,quarterly,semester,annual',
            'priority' => 'nullable|in:low,medium,high',
            'overall_score' => 'required_without:criteria|nullable|numeric|between:0,100',
            'criteria' => 'nullable|array',
            'criteria.*.criteria_name' => 'required_with:criteria|string|max:255',
            'criteria.*.score' => 'required_with:criteria|numeric|between:0,100',
            'criteria.*.weight' => 'nullable|numeric|min:0.01|max:100',
            'criteria.*.justification' => 'nullable|string|max:1000',
            'comments' => 'nullable|string|max:2000',
            'recommendations' => 'nullable|string|max:2000',
            'strengths' => 'nullable|string|max:2000',
            'weaknesses' => 'nullable|string|max:2000',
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

        $performanceData = PerformanceData::withoutGlobalScope(InstansiScope::class)
            ->with(['indicator' => fn ($q) => $q->withoutGlobalScope(InstansiScope::class)])
            ->findOrFail($request->input('performance_data_id'));

        // Enforce per-record tenant isolation BEFORE checking business rules and outside try/catch.
        $this->authorize('assess', [Assessment::class, $performanceData]);

        if ($performanceData->status !== 'validated') {
            $message = 'Hanya data kinerja berstatus tervalidasi yang dapat dinilai.';

            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $message], 422)
                : redirect()->back()->with('error', $message)->withInput();
        }

        if (Assessment::withTrashed()->where('performance_data_id', $performanceData->id)->exists()) {
            $message = 'Penilaian untuk data kinerja ini sudah ada.';

            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $message], 422)
                : redirect()->back()->with('error', $message)->withInput();
        }

        $criteriaRows = collect($request->input('criteria', []))
            ->filter(fn ($item) => is_array($item) && filled($item['criteria_name'] ?? null))
            ->values();

        $overallScore = $this->resolveOverallScore($request->input('overall_score'), $criteriaRows->all());

        if ($overallScore === null) {
            $message = 'Skor penilaian wajib diisi.';

            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $message], 422)
                : redirect()->back()->withErrors(['overall_score' => $message])->withInput();
        }

        DB::beginTransaction();
        try {
            $user = Auth::user();

            $metadata = array_filter([
                'assessment_type' => $request->input('assessment_type', 'quarterly'),
                'priority' => $request->input('priority', 'medium'),
                'strengths' => $request->input('strengths'),
                'weaknesses' => $request->input('weaknesses'),
            ], fn ($value) => $value !== null && $value !== '');

            $assessment = new Assessment([
                'performance_data_id' => $performanceData->id,
                'overall_score' => $overallScore,
                'comments' => $request->input('comments'),
                'recommendations' => $request->input('recommendations'),
                'status' => 'pending',
                'assessed_at' => now(),
                'metadata' => $metadata,
            ]);
            $assessment->assessed_by = $user->id;
            $assessment->created_by = $user->id;
            $assessment->updated_by = $user->id;
            $assessment->save();

            foreach ($criteriaRows as $row) {
                $assessment->assessmentCriteria()->create([
                    'criteria_name' => $row['criteria_name'],
                    'score' => round((float) $row['score'], 2),
                    'weight' => round((float) ($row['weight'] ?? 1.0), 2),
                    'justification' => $row['justification'] ?? null,
                    'created_by' => $user->id,
                    'updated_by' => $user->id,
                ]);
            }

            AuditLog::create([
                'user_id' => $user->id,
                'instansi_id' => $performanceData->instansi_id ?? $user->instansi_id,
                'action' => 'CREATE',
                'module' => 'SAKIP',
                'description' => "Membuat penilaian untuk data kinerja ID: {$performanceData->id}",
                'old_values' => null,
                'new_values' => $assessment->toArray(),
            ]);

            DB::commit();

            if ($request->expectsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Penilaian berhasil dibuat.',
                    'data' => [
                        'id' => $assessment->id,
                        'status' => $assessment->status,
                    ],
                ]);
            }

            return redirect()
                ->route('sakip.assessments.show', $assessment)
                ->with('success', 'Penilaian berhasil dibuat.');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Store assessment error: '.$e->getMessage());

            $errorMessage = 'Terjadi kesalahan saat membuat penilaian.';

            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $errorMessage], 500)
                : redirect()->back()->with('error', $errorMessage)->withInput();
        }
    }

    /**
     * Show assessment details
     */
    public function show(Assessment $assessment)
    {
        $this->authorize('view', $assessment);

        try {
            $assessment->load([
                'indicator',
                'assessor',
                'reviewer',
                'criteriaScores.criterion',
                'performanceData',
                'evidenceDocuments',
                'approvalHistory',
            ]);

            // Get assessment criteria
            $criteria = AssessmentCriterion::where(
                'category',
                $assessment->indicator->category,
            )
                ->orWhere('category', 'general')
                ->orderBy('order')
                ->get();

            // Calculate detailed scoring
            $scoring = $this->assessmentService->calculateDetailedScoring(
                $assessment,
            );

            // Get related assessments
            $relatedAssessments = Assessment::where(
                'performance_data_id',
                $assessment->performance_data_id,
            )
                ->where('id', '!=', $assessment->id)
                ->orderBy('created_at', 'desc')
                ->limit(5)
                ->get();

            return view(
                'sakip.assessments.show',
                compact(
                    'assessment',
                    'criteria',
                    'scoring',
                    'relatedAssessments',
                ),
            );
        } catch (\Exception $e) {
            Log::error('Show assessment error: '.$e->getMessage());

            return back()->with(
                'error',
                'Terjadi kesalahan saat memuat detail penilaian.',
            );
        }
    }

    /**
     * Show edit assessment form
     */
    public function edit(Assessment $assessment)
    {
        $this->authorize('update', $assessment);

        try {
            $assessment->load(['indicator', 'criteriaScores.criterion']);

            // Check if assessment can be edited
            if (! $this->assessmentService->canEditAssessment($assessment)) {
                return back()->with(
                    'warning',
                    'Penilaian ini tidak dapat diubah karena sudah dalam proses persetujuan atau telah disetujui.',
                );
            }

            // Get assessment criteria
            $criteria = AssessmentCriterion::where(
                'category',
                $assessment->indicator->category,
            )
                ->orWhere('category', 'general')
                ->orderBy('order')
                ->get();

            return view(
                'sakip.assessments.edit',
                compact('assessment', 'criteria'),
            );
        } catch (\Exception $e) {
            Log::error('Edit assessment error: '.$e->getMessage());

            return back()->with(
                'error',
                'Terjadi kesalahan saat memuat formulir edit penilaian.',
            );
        }
    }

    /**
     * Update assessment
     */
    public function update(Request $request, Assessment $assessment)
    {
        $this->authorize('update', $assessment);

        $validator = Validator::make($request->all(), [
            'criteria_scores' => 'required|array',
            'criteria_scores.*' => 'required|numeric|between:0,100',
            'overall_score' => 'required|numeric|between:0,100',
            'strengths' => 'nullable|string|max:2000',
            'weaknesses' => 'nullable|string|max:2000',
            'recommendations' => 'nullable|string|max:2000',
            'notes' => 'nullable|string|max:1000',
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
            $oldValues = $assessment->toArray();

            // Check if assessment can be updated
            if (! $this->assessmentService->canEditAssessment($assessment)) {
                return response()->json(
                    [
                        'success' => false,
                        'message' => 'Penilaian ini tidak dapat diubah.',
                    ],
                    422,
                );
            }

            // Update assessment
            $assessment->update([
                'overall_score' => $request->get('overall_score'),
                'strengths' => $request->get('strengths'),
                'weaknesses' => $request->get('weaknesses'),
                'recommendations' => $request->get('recommendations'),
                'notes' => $request->get('notes'),
                'updated_by' => $user->id,
            ]);

            // Update criteria scores
            // PERFORMANCE: Use bulk operations to avoid N+1 query problem
            $now = now();
            $criteriaScores = $assessment
                ->criteriaScores()
                ->whereIn('assessment_criterion_id', array_keys($request->get('criteria_scores')))
                ->get()
                ->keyBy('assessment_criterion_id');

            $updateData = [];
            $insertData = [];

            foreach ($request->get('criteria_scores') as $criterionId => $score) {
                if (isset($criteriaScores[$criterionId])) {
                    $updateData[] = [
                        'id' => $criteriaScores[$criterionId]->id,
                        'score' => $score,
                        'updated_by' => $user->id,
                        'updated_at' => $now,
                    ];
                } else {
                    $insertData[] = [
                        'assessment_id' => $assessment->id,
                        'assessment_criterion_id' => $criterionId,
                        'score' => $score,
                        'created_by' => $user->id,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }

            // Bulk update and insert
            if (! empty($updateData)) {
                \DB::table('assessment_criteria_scores')->upsert(
                    $updateData,
                    ['id'],
                    ['score', 'updated_by', 'updated_at']
                );
            }

            if (! empty($insertData)) {
                $assessment->criteriaScores()->insert($insertData);
            }

            // Log the activity
            AuditLog::create([
                'user_id' => $user->id,
                'instansi_id' => $user->instansi_id,
                'action' => 'UPDATE',
                'module' => 'SAKIP',
                'description' => "Memperbarui penilaian untuk indikator: {$assessment->indicator->name}",
                'old_values' => $oldValues,
                'new_values' => $assessment->fresh()->toArray(),
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Penilaian berhasil diperbarui.',
                'data' => [
                    'id' => $assessment->id,
                    'status' => $assessment->status,
                ],
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Update assessment error: '.$e->getMessage());

            return response()->json(
                [
                    'success' => false,
                    'message' => 'Terjadi kesalahan saat memperbarui penilaian.',
                ],
                500,
            );
        }
    }

    /**
     * Submit assessment for review
     */
    public function submitForReview(Assessment $assessment)
    {
        $this->authorize('submitForReview', $assessment);

        DB::beginTransaction();
        try {
            $user = Auth::user();
            $oldStatus = $assessment->status;

            // Update assessment status
            $assessment->update([
                'status' => 'pending_review',
                'submitted_at' => Carbon::now(),
                'submitted_by' => $user->id,
                'updated_by' => $user->id,
            ]);

            // Notify reviewer
            if ($assessment->reviewer) {
                $this->notificationService->notifyAssessmentSubmission(
                    $assessment->reviewer,
                    $assessment,
                );
            }

            // Log the activity
            AuditLog::create([
                'user_id' => $user->id,
                'instansi_id' => $user->instansi_id,
                'action' => 'SUBMIT_FOR_REVIEW',
                'module' => 'SAKIP',
                'description' => "Mengirim penilaian untuk direview: {$assessment->indicator->name}",
                'old_values' => ['status' => $oldStatus],
                'new_values' => ['status' => 'pending_review'],
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Penilaian berhasil dikirim untuk direview.',
                'data' => [
                    'id' => $assessment->id,
                    'status' => $assessment->status,
                ],
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error(
                'Submit assessment for review error: '.$e->getMessage(),
            );

            return response()->json(
                [
                    'success' => false,
                    'message' => 'Terjadi kesalahan saat mengirim penilaian untuk direview.',
                ],
                500,
            );
        }
    }

    /**
     * Review assessment
     */
    public function review(Request $request, Assessment $assessment)
    {
        $this->authorize('review', $assessment);

        $validator = Validator::make($request->all(), [
            'review_decision' => 'required|in:approved,rejected,needs_revision',
            'review_comments' => 'required|string|max:2000',
            'review_score' => 'nullable|numeric|between:0,100',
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
            $oldStatus = $assessment->status;
            $reviewDecision = $request->get('review_decision');

            // Update assessment based on review decision
            $updateData = [
                'reviewer_id' => $user->id,
                'review_comments' => $request->get('review_comments'),
                'review_score' => $request->get('review_score'),
                'reviewed_at' => Carbon::now(),
                'updated_by' => $user->id,
            ];

            switch ($reviewDecision) {
                case 'approved':
                    $updateData['status'] = 'approved';
                    $updateData['approved_at'] = Carbon::now();
                    $updateData['approved_by'] = $user->id;
                    break;
                case 'rejected':
                    $updateData['status'] = 'rejected';
                    break;
                case 'needs_revision':
                    $updateData['status'] = 'needs_revision';
                    break;
            }

            $assessment->update($updateData);

            // Notify assessor
            $this->notificationService->notifyAssessmentReview(
                $assessment->assessor,
                $assessment,
                $reviewDecision,
            );

            // Log the activity
            AuditLog::create([
                'user_id' => $user->id,
                'instansi_id' => $user->instansi_id,
                'action' => 'REVIEW',
                'module' => 'SAKIP',
                'description' => "Mereview penilaian: {$assessment->indicator->name} (Keputusan: {$reviewDecision})",
                'old_values' => ['status' => $oldStatus],
                'new_values' => ['status' => $updateData['status']],
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Penilaian berhasil direview.',
                'data' => [
                    'id' => $assessment->id,
                    'status' => $assessment->status,
                    'decision' => $reviewDecision,
                ],
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Review assessment error: '.$e->getMessage());

            return response()->json(
                [
                    'success' => false,
                    'message' => 'Terjadi kesalahan saat mereview penilaian.',
                ],
                500,
            );
        }
    }

    /**
     * Delete assessment
     */
    public function destroy(Assessment $assessment)
    {
        $this->authorize('delete', $assessment);

        DB::beginTransaction();
        try {
            $user = Auth::user();
            $indicatorName = $assessment->indicator->name;
            $oldValues = $assessment->toArray();

            // Check if assessment can be deleted
            if (! $this->assessmentService->canDeleteAssessment($assessment)) {
                return response()->json(
                    [
                        'success' => false,
                        'message' => 'Penilaian ini tidak dapat dihapus karena sudah disetujui.',
                    ],
                    422,
                );
            }

            // Delete criteria scores
            $assessment->criteriaScores()->delete();

            // Delete evidence documents
            foreach ($assessment->evidenceDocuments as $document) {
                $this->deleteEvidenceDocument($document);
            }

            // Delete the assessment
            $assessment->delete();

            // Log the activity
            AuditLog::create([
                'user_id' => $user->id,
                'instansi_id' => $user->instansi_id,
                'action' => 'DELETE',
                'module' => 'SAKIP',
                'description' => "Menghapus penilaian untuk indikator: {$indicatorName}",
                'old_values' => $oldValues,
                'new_values' => null,
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Penilaian berhasil dihapus.',
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Delete assessment error: '.$e->getMessage());

            return response()->json(
                [
                    'success' => false,
                    'message' => 'Terjadi kesalahan saat menghapus penilaian.',
                ],
                500,
            );
        }
    }

    /**
     * Get assessment statistics
     */
    public function getStatistics(Request $request)
    {
        $this->authorize('viewAny', Assessment::class);

        try {
            $user = Auth::user();
            $year = $request->filled('year') && is_numeric($request->get('year'))
                ? (int) $request->get('year')
                : null;

            $statistics = $this->getAssessmentStatistics($user, $year);

            return response()->json([
                'success' => true,
                'data' => $statistics,
            ]);
        } catch (\Exception $e) {
            Log::error('Get assessment statistics error: '.$e->getMessage());

            return response()->json(
                [
                    'success' => false,
                    'message' => 'Terjadi kesalahan saat mengambil statistik penilaian.',
                ],
                500,
            );
        }
    }

    private function isCrossAgencyAssessmentViewer(User $user): bool
    {
        return $user->hasRole('Super Admin')
            || ($user->instansi_id === null && $user->hasAnyRole(['Executive', 'Auditor']));
    }

    private function applyAssessmentScope(Builder $query, User $user): Builder
    {
        if ($this->isCrossAgencyAssessmentViewer($user)) {
            return $query->whereHas(
                'performanceData',
                fn (Builder $pdQuery) => $pdQuery->withoutGlobalScope(InstansiScope::class),
            );
        }

        if ($user->instansi_id !== null) {
            $query->whereHas(
                'performanceData',
                fn (Builder $pdQuery) => $pdQuery
                    ->withoutGlobalScope(InstansiScope::class)
                    ->where('performance_data.instansi_id', $user->instansi_id),
            );

            if (! ($user->can('view-assessment-reports')
                || $user->can('view-assessments')
                || $user->can('review-all-system-data'))) {
                $query->where('assessed_by', $user->id);
            }

            return $query;
        }

        return $query->whereRaw('1 = 0');
    }

    /**
     * @param  array<int, array<string, mixed>>  $criteriaRows
     */
    private function resolveOverallScore(mixed $explicitScore, array $criteriaRows): ?float
    {
        if ($explicitScore !== null && $explicitScore !== '') {
            return round((float) $explicitScore, 2);
        }

        if ($criteriaRows === []) {
            return null;
        }

        $totalWeighted = 0.0;
        $totalWeight = 0.0;

        foreach ($criteriaRows as $row) {
            $score = (float) ($row['score'] ?? 0);
            $weight = (float) ($row['weight'] ?? 1.0);
            $totalWeighted += $score * $weight;
            $totalWeight += $weight;
        }

        return $totalWeight > 0 ? round($totalWeighted / $totalWeight, 2) : null;
    }

    /**
     * Get assessment statistics scoped by tenant and user role.
     */
    private function getAssessmentStatistics(User $user, ?int $year = null): array
    {
        $baseQuery = Assessment::query();
        $this->applyAssessmentScope($baseQuery, $user);

        if ($year !== null) {
            $baseQuery->whereYear('created_at', $year);
        }

        $totalAssessments = (clone $baseQuery)->count();
        $byStatus = (clone $baseQuery)
            ->select('status', DB::raw('count(*) as count'))
            ->groupBy('status')
            ->pluck('count', 'status')
            ->toArray();

        $averageScore = (clone $baseQuery)->avg('overall_score');

        $pending = (int) ($byStatus['pending'] ?? 0);
        $inReview = (int) ($byStatus['in_review'] ?? 0);
        $completed = (int) ($byStatus['completed'] ?? 0) + (int) ($byStatus['approved'] ?? 0);

        return [
            'total' => $totalAssessments,
            'completed' => $completed,
            'pending' => $pending,
            'in_review' => $inReview,
            'approved' => (int) ($byStatus['approved'] ?? 0),
            'avg_score' => round((float) ($averageScore ?? 0), 2),
            'total_assessments' => $totalAssessments,
            'by_status' => $byStatus,
            'average_score' => round((float) ($averageScore ?? 0), 2),
            'pending_review' => $inReview,
        ];
    }

    /**
     * Get pending assessments scoped by tenant and user role.
     */
    private function getPendingAssessments(User $user, ?int $year = null)
    {
        $query = Assessment::with([
            'performanceData' => fn ($q) => $q->withoutGlobalScope(InstansiScope::class),
            'assessor',
        ]);
        $this->applyAssessmentScope($query, $user);

        if ($year !== null) {
            $query->whereYear('created_at', $year);
        }

        return $query
            ->whereIn('status', ['pending', 'in_review'])
            ->orderByDesc('created_at')
            ->limit(10)
            ->get();
    }

    /**
     * Get available assessment periods
     */
    private function getAvailableAssessmentPeriods(
        PerformanceIndicator $indicator,
    ) {
        $currentYear = Carbon::now()->year;
        $periods = [];

        switch ($indicator->frequency) {
            case 'monthly':
                for ($month = 1; $month <= 12; $month++) {
                    $periods[] = Carbon::create($currentYear, $month, 1);
                }
                break;
            case 'quarterly':
                foreach ([1, 4, 7, 10] as $month) {
                    $periods[] = Carbon::create($currentYear, $month, 1);
                }
                break;
            case 'semester':
                foreach ([1, 7] as $month) {
                    $periods[] = Carbon::create($currentYear, $month, 1);
                }
                break;
            case 'annual':
                $periods[] = Carbon::create($currentYear, 1, 1);
                break;
        }

        return $periods;
    }

    /**
     * Delete evidence document
     */
    private function deleteEvidenceDocument($document)
    {
        try {
            // Validate and sanitize file path to prevent path traversal attacks
            $filePath = $document->file_path;

            // Remove any path traversal attempts
            $filePath = str_replace(['../', '..\\', './'], '', $filePath);

            // Ensure the file path doesn't start with a slash (absolute path)
            $filePath = ltrim($filePath, '/\\');

            // Construct the full path
            $fullPath = storage_path('app/public/'.$filePath);

            // Verify the resolved path is still within the storage directory
            $storagePath = realpath(storage_path('app/public'));
            $resolvedPath = realpath(dirname($fullPath));

            if (
                $resolvedPath === false ||
                strpos($resolvedPath, $storagePath) !== 0
            ) {
                Log::warning(
                    'Attempted path traversal detected: '.
                        $document->file_path,
                );
                throw new \Exception('Invalid file path detected.');
            }

            // Delete physical file if it exists
            if (file_exists($fullPath) && is_file($fullPath)) {
                if (! unlink($fullPath)) {
                    throw new \Exception('Failed to delete file: '.$filePath);
                }
            }

            // Delete database record
            $document->delete();

            return true;
        } catch (\Exception $e) {
            Log::error('Delete evidence document error: '.$e->getMessage(), [
                'document_id' => $document->id ?? null,
                'file_path' => $document->file_path ?? null,
            ]);
            throw $e;
        }
    }
}
