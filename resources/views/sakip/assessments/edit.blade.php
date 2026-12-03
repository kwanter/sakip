@extends('layouts.modern')

@section('title', 'Edit Penilaian Kinerja')

@section('page-title', 'Edit Penilaian Kinerja')

@section('content')
<div class="container py-4">
    @php
        $pd = $assessment->performanceData;
        $indicator = $pd?->indicator;
        $instansi = $pd?->instansi ?? $indicator?->instansi;
        $metadata = is_array($assessment->metadata) ? $assessment->metadata : [];
        $criteriaRows = old(
            'criteria',
            $assessment->assessmentCriteria->map(function ($criterion) {
                return [
                    'id' => $criterion->id,
                    'criteria_name' => $criterion->criteria_name,
                    'score' => (float) $criterion->score,
                    'weight' => (float) $criterion->weight,
                    'justification' => $criterion->justification ?? '',
                ];
            })->all(),
        );
    @endphp

    <!-- Page Header -->
    <div class="page-header">
        <div class="page-header-layout">
            <div>
                <a href="{{ route('sakip.assessments.show', $assessment) }}" class="btn btn-outline-secondary btn-sm mb-2">
                    <i class="fas fa-arrow-left"></i>
                    <span class="ms-1">Kembali ke Detail</span>
                </a>
                <h1 class="page-header-title">Edit Penilaian Kinerja</h1>
                <p class="page-header-subtitle">
                    {{ $indicator?->code ?? '-' }} - {{ $indicator?->name ?? 'Indikator Kinerja' }} ({{ $instansi?->nama_instansi ?? '-' }})
                </p>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-body">
            <form action="{{ route('sakip.assessments.update', $assessment) }}" method="POST" id="assessmentEditForm">
                @csrf
                @method('PUT')
                <input type="hidden" name="criteria_submitted" value="1">

                <!-- Read-only Context -->
                <div class="form-section mb-4">
                    <div class="form-section-header">
                        <i class="fas fa-info-circle"></i>
                        <span>Informasi Dasar</span>
                    </div>
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label">Data Kinerja</label>
                            <input type="text" class="form-control"
                                value="{{ $indicator?->code ?? '-' }} - {{ $indicator?->name ?? '-' }} (Periode {{ $pd?->period ?? '-' }})"
                                readonly disabled>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label">Penilai</label>
                            <input type="text" class="form-control" value="{{ $assessment->assessor?->name ?? auth()->user()?->name ?? '-' }}" readonly disabled>
                        </div>
                        <div class="col-md-4 mb-3">
                            <label for="assessment_type" class="form-label">Jenis Penilaian</label>
                            @php
                                $selectedType = old('assessment_type', $metadata['assessment_type'] ?? 'quarterly');
                            @endphp
                            <select name="assessment_type" id="assessment_type" class="form-select @error('assessment_type') is-invalid @enderror">
                                <option value="quarterly" {{ $selectedType === 'quarterly' ? 'selected' : '' }}>Triwulanan</option>
                                <option value="monthly" {{ $selectedType === 'monthly' ? 'selected' : '' }}>Bulanan</option>
                                <option value="semester" {{ $selectedType === 'semester' ? 'selected' : '' }}>Semesteran</option>
                                <option value="annual" {{ $selectedType === 'annual' ? 'selected' : '' }}>Tahunan</option>
                            </select>
                            @error('assessment_type')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-md-4 mb-3">
                            <label for="priority" class="form-label">Prioritas</label>
                            @php
                                $selectedPriority = old('priority', $metadata['priority'] ?? 'medium');
                            @endphp
                            <select name="priority" id="priority" class="form-select @error('priority') is-invalid @enderror">
                                <option value="medium" {{ $selectedPriority === 'medium' ? 'selected' : '' }}>Sedang</option>
                                <option value="high" {{ $selectedPriority === 'high' ? 'selected' : '' }}>Tinggi</option>
                                <option value="low" {{ $selectedPriority === 'low' ? 'selected' : '' }}>Rendah</option>
                            </select>
                            @error('priority')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-md-4 mb-3">
                            <label for="overall_score" class="form-label">Skor Keseluruhan (0-100) <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <input type="number" name="overall_score" id="overall_score" min="0" max="100" step="0.01" required
                                    value="{{ old('overall_score', $assessment->overall_score) }}"
                                    class="form-control @error('overall_score') is-invalid @enderror">
                                <span class="input-group-text">%</span>
                            </div>
                            @error('overall_score')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                    </div>
                </div>

                <!-- Criteria Table -->
                <div class="form-section mb-4">
                    <div class="form-section-header d-flex justify-content-between align-items-center">
                        <div>
                            <i class="fas fa-list-check"></i>
                            <span>Kriteria Penilaian</span>
                        </div>
                        <button type="button" id="addCriterionBtn" class="btn btn-outline-primary btn-sm">
                            <i class="fas fa-plus me-1"></i>Tambah Kriteria
                        </button>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-bordered align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>Nama Kriteria</th>
                                    <th style="width: 130px;">Skor (0-100)</th>
                                    <th style="width: 110px;">Bobot</th>
                                    <th>Justifikasi</th>
                                    <th style="width: 70px;" class="text-center">Aksi</th>
                                </tr>
                            </thead>
                            <tbody id="criteriaRows">
                                @foreach($criteriaRows as $index => $criterion)
                                <tr class="criterion-row">
                                    <td>
                                        @if(! empty($criterion['id']))
                                            <input type="hidden" name="criteria[{{ $index }}][id]" value="{{ $criterion['id'] }}">
                                        @endif
                                        <input type="text" name="criteria[{{ $index }}][criteria_name]"
                                            value="{{ $criterion['criteria_name'] ?? '' }}"
                                            class="form-control form-control-sm" required maxlength="255">
                                    </td>
                                    <td>
                                        <input type="number" name="criteria[{{ $index }}][score]"
                                            value="{{ $criterion['score'] ?? 0 }}"
                                            class="form-control form-control-sm criterion-score" min="0" max="100" step="0.01" required>
                                    </td>
                                    <td>
                                        <input type="number" name="criteria[{{ $index }}][weight]"
                                            value="{{ $criterion['weight'] ?? 1 }}"
                                            class="form-control form-control-sm criterion-weight" min="0.01" max="100" step="0.01" required>
                                    </td>
                                    <td>
                                        <input type="text" name="criteria[{{ $index }}][justification]"
                                            value="{{ $criterion['justification'] ?? '' }}"
                                            class="form-control form-control-sm" maxlength="1000">
                                    </td>
                                    <td class="text-center">
                                        <button type="button" class="btn btn-outline-danger btn-sm remove-criterion-btn" title="Hapus Kriteria">
                                            <i class="fas fa-trash"></i>
                                        </button>
                                    </td>
                                </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Grade Preview -->
                <div class="alert alert-info mb-4" id="gradePreview" style="display: none;">
                    <div class="d-flex align-items-center">
                        <i class="fas fa-star fa-2x me-3"></i>
                        <div>
                            <h6 class="mb-1">Prediksi Grade</h6>
                            <p class="mb-0" id="gradeText">-</p>
                        </div>
                    </div>
                </div>

                <!-- Evaluation Notes -->
                <div class="form-section mb-4">
                    <div class="form-section-header">
                        <i class="fas fa-comment-alt"></i>
                        <span>Catatan Evaluasi</span>
                    </div>
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label for="strengths" class="form-label">Kekuatan</label>
                            <textarea name="strengths" id="strengths" rows="3" class="form-control @error('strengths') is-invalid @enderror">{{ old('strengths', $metadata['strengths'] ?? '') }}</textarea>
                            @error('strengths')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="weaknesses" class="form-label">Kelemahan / Kendala</label>
                            <textarea name="weaknesses" id="weaknesses" rows="3" class="form-control @error('weaknesses') is-invalid @enderror">{{ old('weaknesses', $metadata['weaknesses'] ?? '') }}</textarea>
                            @error('weaknesses')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="comments" class="form-label">Komentar Penilaian</label>
                            <textarea name="comments" id="comments" rows="3" class="form-control @error('comments') is-invalid @enderror">{{ old('comments', $assessment->comments) }}</textarea>
                            @error('comments')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="recommendations" class="form-label">Rekomendasi Tindak Lanjut</label>
                            <textarea name="recommendations" id="recommendations" rows="3" class="form-control @error('recommendations') is-invalid @enderror">{{ old('recommendations', $assessment->recommendations) }}</textarea>
                            @error('recommendations')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                    </div>
                </div>

                <div class="form-actions">
                    <a href="{{ route('sakip.assessments.show', $assessment) }}" class="btn btn-outline-secondary">
                        <i class="fas fa-times me-1"></i>Batal
                    </a>
                    <button type="submit" class="btn btn-primary">
                        <i class="fas fa-save me-1"></i>Perbarui Penilaian
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

@push('scripts')
<script nonce="{{ app()->bound('csp-nonce') ? app('csp-nonce') : '' }}">
document.addEventListener('DOMContentLoaded', function () {
    const scoreInput = document.getElementById('overall_score');
    const gradePreview = document.getElementById('gradePreview');
    const gradeText = document.getElementById('gradeText');
    const criteriaRows = document.getElementById('criteriaRows');
    const addCriterionBtn = document.getElementById('addCriterionBtn');

    if (!scoreInput || !gradePreview || !gradeText || !criteriaRows) {
        return;
    }

    let nextIndex = criteriaRows.querySelectorAll('.criterion-row').length;

    function createBadge(text, className) {
        const span = document.createElement('span');
        span.className = 'badge ' + className + ' me-2';
        span.textContent = text;
        return span;
    }

    function updateGradePreview(score) {
        gradeText.textContent = '';

        if (isNaN(score) || score < 0 || score > 100) {
            gradePreview.style.display = 'none';
            return;
        }

        gradePreview.style.display = 'block';
        if (score >= 90) {
            gradeText.appendChild(createBadge('A', 'bg-success'));
            gradeText.appendChild(document.createTextNode('(' + score.toFixed(2) + '%) - Sangat Baik'));
        } else if (score >= 80) {
            gradeText.appendChild(createBadge('B', 'bg-info'));
            gradeText.appendChild(document.createTextNode('(' + score.toFixed(2) + '%) - Baik'));
        } else if (score >= 70) {
            gradeText.appendChild(createBadge('C', 'bg-warning'));
            gradeText.appendChild(document.createTextNode('(' + score.toFixed(2) + '%) - Cukup'));
        } else if (score >= 60) {
            gradeText.appendChild(createBadge('D', 'bg-warning'));
            gradeText.appendChild(document.createTextNode('(' + score.toFixed(2) + '%) - Perlu Perbaikan'));
        } else {
            gradeText.appendChild(createBadge('E', 'bg-danger'));
            gradeText.appendChild(document.createTextNode('(' + score.toFixed(2) + '%) - Kurang'));
        }
    }

    function recalculateOverallScore() {
        let weightedTotal = 0;
        let totalWeight = 0;

        criteriaRows.querySelectorAll('.criterion-row').forEach(function (row) {
            const cScore = parseFloat(row.querySelector('.criterion-score')?.value || '');
            const cWeight = parseFloat(row.querySelector('.criterion-weight')?.value || '1');
            if (!isNaN(cScore) && !isNaN(cWeight) && cWeight > 0) {
                weightedTotal += cScore * cWeight;
                totalWeight += cWeight;
            }
        });

        if (totalWeight > 0) {
            const avg = Math.round((weightedTotal / totalWeight) * 100) / 100;
            scoreInput.value = avg.toFixed(2);
            updateGradePreview(avg);
        }
    }

    function appendCriterionRow() {
        const idx = nextIndex++;
        const tr = document.createElement('tr');
        tr.className = 'criterion-row';

        const nameTd = document.createElement('td');
        const nameInput = document.createElement('input');
        nameInput.type = 'text';
        nameInput.name = 'criteria[' + idx + '][criteria_name]';
        nameInput.className = 'form-control form-control-sm';
        nameInput.required = true;
        nameInput.maxLength = 255;
        nameInput.placeholder = 'Nama kriteria';
        nameTd.appendChild(nameInput);

        const scoreTd = document.createElement('td');
        const cScoreInput = document.createElement('input');
        cScoreInput.type = 'number';
        cScoreInput.name = 'criteria[' + idx + '][score]';
        cScoreInput.className = 'form-control form-control-sm criterion-score';
        cScoreInput.min = '0';
        cScoreInput.max = '100';
        cScoreInput.step = '0.01';
        cScoreInput.value = '85';
        cScoreInput.required = true;
        scoreTd.appendChild(cScoreInput);

        const weightTd = document.createElement('td');
        const weightInput = document.createElement('input');
        weightInput.type = 'number';
        weightInput.name = 'criteria[' + idx + '][weight]';
        weightInput.className = 'form-control form-control-sm criterion-weight';
        weightInput.min = '0.01';
        weightInput.max = '100';
        weightInput.step = '0.01';
        weightInput.value = '1.00';
        weightInput.required = true;
        weightTd.appendChild(weightInput);

        const justTd = document.createElement('td');
        const justInput = document.createElement('input');
        justInput.type = 'text';
        justInput.name = 'criteria[' + idx + '][justification]';
        justInput.className = 'form-control form-control-sm';
        justInput.maxLength = 1000;
        justInput.placeholder = 'Keterangan penilaian kriteria';
        justTd.appendChild(justInput);

        const actionTd = document.createElement('td');
        actionTd.className = 'text-center';
        const removeBtn = document.createElement('button');
        removeBtn.type = 'button';
        removeBtn.className = 'btn btn-outline-danger btn-sm remove-criterion-btn';
        removeBtn.title = 'Hapus Kriteria';
        const icon = document.createElement('i');
        icon.className = 'fas fa-trash';
        removeBtn.appendChild(icon);
        actionTd.appendChild(removeBtn);

        tr.appendChild(nameTd);
        tr.appendChild(scoreTd);
        tr.appendChild(weightTd);
        tr.appendChild(justTd);
        tr.appendChild(actionTd);
        criteriaRows.appendChild(tr);
        recalculateOverallScore();
    }

    if (addCriterionBtn) {
        addCriterionBtn.addEventListener('click', appendCriterionRow);
    }

    criteriaRows.addEventListener('input', function (event) {
        if (event.target.classList.contains('criterion-score') || event.target.classList.contains('criterion-weight')) {
            recalculateOverallScore();
        }
    });

    criteriaRows.addEventListener('click', function (event) {
        const btn = event.target.closest('.remove-criterion-btn');
        if (!btn) {
            return;
        }
        const rows = criteriaRows.querySelectorAll('.criterion-row');
        if (rows.length > 0) {
            btn.closest('.criterion-row')?.remove();
            recalculateOverallScore();
        }
    });

    scoreInput.addEventListener('input', function () {
        updateGradePreview(parseFloat(this.value));
    });

    updateGradePreview(parseFloat(scoreInput.value));
});
</script>
@endpush
@endsection
