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
                'performanceData' => fn ($q) => $q->withoutGlobalScope(InstansiScope::class)
                    ->with([
                        'indicator' => fn ($indQ) => $indQ->withoutGlobalScope(InstansiScope::class)->with('instansi'),
                        'instansi',
                        'evidenceDocuments',
                    ]),
                'assessor',
                'creator',
                'updater',
                'assessmentCriteria' => fn ($q) => $q->orderBy('created_at')->orderBy('criteria_name'),
            ]);

            $scoring = $this->assessmentService->calculateDetailedScoring($assessment);

            return view('sakip.assessments.show', compact('assessment', 'scoring'));
        } catch (\Throwable $e) {
            Log::error('Show assessment error: '.$e->getMessage());

            return redirect()
                ->route('sakip.assessments.index')
                ->with('error', 'Terjadi kesalahan saat memuat detail penilaian.');
        }
    }

    /**
     * Show edit assessment form
     */
    public function edit(Assessment $assessment)
    {
        $this->authorize('update', $assessment);

        try {
            if (! $this->assessmentService->canEditAssessment($assessment)) {
                return redirect()
                    ->route('sakip.assessments.show', $assessment)
                    ->with('warning', 'Penilaian ini tidak dapat diubah karena sudah dalam proses review atau telah disetujui.');
            }

            $assessment->load([
                'performanceData' => fn ($q) => $q->withoutGlobalScope(InstansiScope::class)
                    ->with([
                        'indicator' => fn ($indQ) => $indQ->withoutGlobalScope(InstansiScope::class)->with('instansi'),
                        'instansi',
                    ]),
                'assessor',
                'assessmentCriteria' => fn ($q) => $q->orderBy('created_at')->orderBy('criteria_name'),
            ]);

            return view('sakip.assessments.edit', compact('assessment'));
        } catch (\Throwable $e) {
            Log::error('Edit assessment error: '.$e->getMessage());

            return redirect()
                ->route('sakip.assessments.show', $assessment)
                ->with('error', 'Terjadi kesalahan saat memuat formulir edit penilaian.');
        }
    }

    /**
     * Update assessment
     */
    public function update(Request $request, Assessment $assessment)
    {
        $this->authorize('update', $assessment);

        if (! $this->assessmentService->canEditAssessment($assessment)) {
            $message = 'Penilaian ini tidak dapat diubah.';

            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $message], 422)
                : redirect()->route('sakip.assessments.show', $assessment)->with('warning', $message);
        }

        $validator = Validator::make($request->all(), [
            'assessment_type' => 'nullable|in:monthly,quarterly,semester,annual',
            'priority' => 'nullable|in:low,medium,high',
            'overall_score' => 'required_without:criteria|nullable|numeric|between:0,100',
            'criteria' => 'nullable|array',
            'criteria.*.id' => 'nullable|uuid',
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

        $criteriaProvided = $request->exists('criteria') || $request->boolean('criteria_submitted');
        $criteriaRows = collect($request->input('criteria', []))
            ->filter(fn ($item) => is_array($item) && filled($item['criteria_name'] ?? null))
            ->values();

        $overallScore = $this->resolveOverallScore(
            $request->input('overall_score'),
            $criteriaProvided ? $criteriaRows->all() : [],
        );

        if ($overallScore === null && $criteriaProvided && $criteriaRows->isEmpty()) {
            $message = 'Skor penilaian wajib diisi.';

            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $message], 422)
                : redirect()->back()->withErrors(['overall_score' => $message])->withInput();
        }

        DB::beginTransaction();
        try {
            $user = Auth::user();
            $oldValues = $assessment->toArray();

            $performanceData = PerformanceData::withTrashed()
                ->withoutGlobalScope(InstansiScope::class)
                ->with(['indicator' => fn ($q) => $q->withoutGlobalScope(InstansiScope::class)])
                ->find($assessment->performance_data_id);

            if ($criteriaProvided) {
                $keptIds = [];
                foreach ($criteriaRows as $row) {
                    $existingCriterion = ! empty($row['id'])
                        ? $assessment->assessmentCriteria()->whereKey($row['id'])->first()
                        : null;

                    if ($existingCriterion) {
                        $existingCriterion->update([
                            'criteria_name' => $row['criteria_name'],
                            'score' => round((float) $row['score'], 2),
                            'weight' => round((float) ($row['weight'] ?? 1.0), 2),
                            'justification' => $row['justification'] ?? null,
                            'updated_by' => $user->id,
                        ]);
                        $keptIds[] = $existingCriterion->id;
                    } else {
                        $created = $assessment->assessmentCriteria()->create([
                            'criteria_name' => $row['criteria_name'],
                            'score' => round((float) $row['score'], 2),
                            'weight' => round((float) ($row['weight'] ?? 1.0), 2),
                            'justification' => $row['justification'] ?? null,
                            'created_by' => $user->id,
                            'updated_by' => $user->id,
                        ]);
                        $keptIds[] = $created->id;
                    }
                }

                if ($keptIds === []) {
                    $assessment->assessmentCriteria()->delete();
                } else {
                    $assessment->assessmentCriteria()->whereNotIn('id', $keptIds)->delete();
                }
            }

            $metadata = is_array($assessment->metadata) ? $assessment->metadata : [];
            foreach (['assessment_type', 'priority'] as $metaSelect) {
                if ($request->filled($metaSelect)) {
                    $metadata[$metaSelect] = $request->input($metaSelect);
                }
            }
            foreach (['strengths', 'weaknesses'] as $metaText) {
                if ($request->exists($metaText)) {
                    $value = $request->input($metaText);
                    if ($value === null || $value === '') {
                        unset($metadata[$metaText]);
                    } else {
                        $metadata[$metaText] = $value;
                    }
                }
            }

            if ($overallScore !== null) {
                $assessment->overall_score = $overallScore;
            }
            if ($request->exists('comments')) {
                $assessment->comments = $request->input('comments');
            }
            if ($request->exists('recommendations')) {
                $assessment->recommendations = $request->input('recommendations');
            }
            $assessment->metadata = $metadata;
            $assessment->updated_by = $user->id;
            $assessment->save();

            $indicatorName = $performanceData?->indicator?->name ?? 'Indikator Kinerja';
            AuditLog::create([
                'user_id' => $user->id,
                'instansi_id' => $performanceData?->instansi_id ?? $user->instansi_id,
                'action' => 'UPDATE',
                'module' => 'SAKIP',
                'description' => "Memperbarui penilaian untuk indikator: {$indicatorName}",
                'old_values' => $oldValues,
                'new_values' => $assessment->fresh()->toArray(),
            ]);

            DB::commit();

            if ($request->expectsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Penilaian berhasil diperbarui.',
                    'data' => [
                        'id' => $assessment->id,
                        'status' => $assessment->status,
                    ],
                ]);
            }

            return redirect()
                ->route('sakip.assessments.show', $assessment)
                ->with('success', 'Penilaian berhasil diperbarui.');
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Update assessment error: '.$e->getMessage());

            $errorMessage = 'Terjadi kesalahan saat memperbarui penilaian.';

            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $errorMessage], 500)
                : redirect()->back()->with('error', $errorMessage)->withInput();
        }
    }

    /**
     * Submit assessment for review
     */
    public function submitForReview(Request $request, Assessment $assessment)
    {
        $this->authorize('submitForReview', $assessment);

        if ($assessment->status !== 'pending') {
            $message = 'Hanya penilaian berstatus draft/revisi yang dapat dikirim untuk review.';

            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $message], 422)
                : redirect()->route('sakip.assessments.show', $assessment)->with('warning', $message);
        }

        DB::beginTransaction();
        try {
            $user = Auth::user();
            $oldStatus = $assessment->status;

            $performanceData = PerformanceData::withTrashed()
                ->withoutGlobalScope(InstansiScope::class)
                ->with(['indicator' => fn ($q) => $q->withoutGlobalScope(InstansiScope::class)])
                ->find($assessment->performance_data_id);

            $metadata = is_array($assessment->metadata) ? $assessment->metadata : [];
            $metadata['submission'] = [
                'by' => $user->id,
                'by_name' => $user->name,
                'submitted_at' => Carbon::now()->toIso8601String(),
            ];

            $assessment->status = 'in_review';
            $assessment->assessed_at = $assessment->assessed_at ?? Carbon::now();
            $assessment->metadata = $metadata;
            $assessment->updated_by = $user->id;
            $assessment->save();

            $this->notificationService->notifyAssessmentSubmission($assessment);

            $indicatorName = $performanceData?->indicator?->name ?? 'Indikator Kinerja';
            AuditLog::create([
                'user_id' => $user->id,
                'instansi_id' => $performanceData?->instansi_id ?? $user->instansi_id,
                'action' => 'SUBMIT_FOR_REVIEW',
                'module' => 'SAKIP',
                'description' => "Mengirim penilaian untuk direview: {$indicatorName}",
                'old_values' => ['status' => $oldStatus],
                'new_values' => ['status' => 'in_review'],
            ]);

            DB::commit();

            if ($request->expectsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Penilaian berhasil dikirim untuk direview.',
                    'data' => [
                        'id' => $assessment->id,
                        'status' => $assessment->status,
                    ],
                ]);
            }

            return redirect()
                ->route('sakip.assessments.show', $assessment)
                ->with('success', 'Penilaian berhasil dikirim untuk direview.');
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Submit assessment for review error: '.$e->getMessage());

            $errorMessage = 'Terjadi kesalahan saat mengirim penilaian untuk direview.';

            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $errorMessage], 500)
                : redirect()->route('sakip.assessments.show', $assessment)->with('error', $errorMessage);
        }
    }

    /**
     * Review assessment (maps decision onto DB enum: approved -> approved, needs_revision -> pending, rejected -> completed)
     */
    public function review(Request $request, Assessment $assessment)
    {
        $this->authorize('review', $assessment);

        if ($assessment->status !== 'in_review') {
            $message = 'Hanya penilaian berstatus menunggu review yang dapat direview.';

            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $message], 422)
                : redirect()->route('sakip.assessments.show', $assessment)->with('warning', $message);
        }

        $validator = Validator::make($request->all(), [
            'review_decision' => 'required|in:approved,rejected,needs_revision',
            'review_comments' => 'required|string|max:2000',
            'review_score' => 'nullable|numeric|between:0,100',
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
            $oldStatus = $assessment->status;
            $reviewDecision = $request->input('review_decision');

            $performanceData = PerformanceData::withTrashed()
                ->withoutGlobalScope(InstansiScope::class)
                ->with(['indicator' => fn ($q) => $q->withoutGlobalScope(InstansiScope::class)])
                ->find($assessment->performance_data_id);

            $mappedStatus = match ($reviewDecision) {
                'approved' => 'approved',
                'needs_revision' => 'pending',
                'rejected' => 'completed',
            };

            $reviewEntry = [
                'decision' => $reviewDecision,
                'comments' => $request->input('review_comments'),
                'review_score' => $request->filled('review_score') ? round((float) $request->input('review_score'), 2) : null,
                'reviewed_by' => $user->id,
                'reviewed_by_name' => $user->name,
                'reviewed_at' => Carbon::now()->toIso8601String(),
            ];

            $metadata = is_array($assessment->metadata) ? $assessment->metadata : [];
            $history = is_array($metadata['review_history'] ?? null) ? $metadata['review_history'] : [];
            $history[] = $reviewEntry;
            $metadata['review'] = $reviewEntry;
            $metadata['review_history'] = $history;

            $assessment->status = $mappedStatus;
            $assessment->approved_at = $reviewDecision === 'approved' ? Carbon::now() : null;
            if ($request->filled('review_score')) {
                $assessment->overall_score = round((float) $request->input('review_score'), 2);
            }
            $assessment->metadata = $metadata;
            $assessment->updated_by = $user->id;
            $assessment->save();

            $this->notificationService->notifyAssessmentReview(
                $assessment,
                $reviewDecision,
                $request->input('review_comments'),
            );

            $indicatorName = $performanceData?->indicator?->name ?? 'Indikator Kinerja';
            AuditLog::create([
                'user_id' => $user->id,
                'instansi_id' => $performanceData?->instansi_id ?? $user->instansi_id,
                'action' => 'REVIEW',
                'module' => 'SAKIP',
                'description' => "Mereview penilaian: {$indicatorName} (Keputusan: {$reviewDecision})",
                'old_values' => ['status' => $oldStatus],
                'new_values' => ['status' => $mappedStatus, 'decision' => $reviewDecision],
            ]);

            DB::commit();

            if ($request->expectsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Penilaian berhasil direview.',
                    'data' => [
                        'id' => $assessment->id,
                        'status' => $assessment->status,
                        'decision' => $reviewDecision,
                    ],
                ]);
            }

            return redirect()
                ->route('sakip.assessments.show', $assessment)
                ->with('success', 'Penilaian berhasil direview.');
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Review assessment error: '.$e->getMessage());

            $errorMessage = 'Terjadi kesalahan saat mereview penilaian.';

            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $errorMessage], 500)
                : redirect()->route('sakip.assessments.show', $assessment)->with('error', $errorMessage);
        }
    }

    /**
     * Delete assessment (soft-deletes assessment and its criteria while keeping PerformanceData evidence intact)
     */
    public function destroy(Request $request, Assessment $assessment)
    {
        $this->authorize('delete', $assessment);

        if (! $this->assessmentService->canDeleteAssessment($assessment)) {
            $message = 'Penilaian ini tidak dapat dihapus karena sudah disetujui.';

            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $message], 422)
                : redirect()->route('sakip.assessments.show', $assessment)->with('warning', $message);
        }

        DB::beginTransaction();
        try {
            $user = Auth::user();
            $performanceData = PerformanceData::withTrashed()
                ->withoutGlobalScope(InstansiScope::class)
                ->with(['indicator' => fn ($q) => $q->withoutGlobalScope(InstansiScope::class)])
                ->find($assessment->performance_data_id);

            $indicatorName = $performanceData?->indicator?->name ?? 'Indikator Kinerja';
            $oldValues = $assessment->toArray();

            $assessment->assessmentCriteria()->delete();
            $assessment->delete();

            AuditLog::create([
                'user_id' => $user->id,
                'instansi_id' => $performanceData?->instansi_id ?? $user->instansi_id,
                'action' => 'DELETE',
                'module' => 'SAKIP',
                'description' => "Menghapus penilaian untuk indikator: {$indicatorName}",
                'old_values' => $oldValues,
                'new_values' => null,
            ]);

            DB::commit();

            if ($request->expectsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Penilaian berhasil dihapus.',
                ]);
            }

            return redirect()
                ->route('sakip.assessments.index')
                ->with('success', 'Penilaian berhasil dihapus.');
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Delete assessment error: '.$e->getMessage());

            $errorMessage = 'Terjadi kesalahan saat menghapus penilaian.';

            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $errorMessage], 500)
                : redirect()->route('sakip.assessments.show', $assessment)->with('error', $errorMessage);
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
}
