@extends('layouts.modern')

@section('title', 'Buat Penilaian Kinerja')

@section('page-title', 'Buat Penilaian Kinerja')

@section('content')
<div class="container py-4">
    <!-- Page Header -->
    <div class="page-header">
        <div class="page-header-layout">
            <div>
                <a href="{{ route('sakip.assessments.index') }}" class="btn btn-outline-secondary btn-sm mb-2">
                    <i class="fas fa-arrow-left"></i>
                    <span class="ms-1">Kembali</span>
                </a>
                <h1 class="page-header-title">Buat Penilaian Kinerja</h1>
                <p class="page-header-subtitle">
                    @if(isset($selectedIndicator) && $selectedIndicator)
                        Penilaian untuk indikator {{ $selectedIndicator->code }} - {{ $selectedIndicator->name }}
                    @else
                        Evaluasi dan berikan penilaian terhadap data kinerja tervalidasi
                    @endif
                </p>
            </div>
        </div>
    </div>

    @php
        $criteriaRows = old('criteria', $defaultCriteria ?? []);
        $autoSelectedDataId = old('performance_data_id', $selectedPerformanceDataId ?? '');
        if ($autoSelectedDataId === '' && isset($performanceData) && $performanceData->count() === 1) {
            $autoSelectedDataId = $performanceData->first()->id;
        }
    @endphp

    @if(! isset($performanceData) || $performanceData->isEmpty())
    <div class="card">
        <div class="card-body text-center py-5">
            <div class="empty-state">
                <i class="fas fa-clipboard-check text-muted mb-3"></i>
                <p class="fw-bold mb-1">Tidak ada data kinerja tervalidasi yang siap dinilai</p>
                <small class="text-muted d-block mb-3">
                    Pastikan data kinerja telah diajukan dan berstatus tervalidasi serta belum memiliki penilaian.
                </small>
                <a href="{{ route('sakip.data-collection.index') }}" class="btn btn-primary btn-sm">
                    <i class="fas fa-database me-1"></i>Lihat Data Kinerja
                </a>
            </div>
        </div>
    </div>
    @else
    <!-- Assessment Form -->
    <div class="card">
        <div class="card-body">
            <form action="{{ route('sakip.assessments.store') }}" method="POST" id="assessmentForm">
                @csrf

                <!-- Section: Informasi Dasar -->
                <div class="form-section mb-4">
                    <div class="form-section-header">
                        <i class="fas fa-info-circle"></i>
                        <span>Informasi Dasar</span>
                    </div>
                    <div class="row">
                        <div class="col-md-8">
                            <div class="form-group mb-3">
                                <label for="performance_data_id" class="form-label">Data Kinerja Tervalidasi <span class="text-danger">*</span></label>
                                <select name="performance_data_id" id="performance_data_id" required class="form-select @error('performance_data_id') is-invalid @enderror">
                                    <option value="">Pilih Data Kinerja</option>
                                    @foreach($performanceData as $data)
                                        @php
                                            $indName = $data->indicator?->name ?? '-';
                                            $indCode = $data->indicator?->code ?? '-';
                                            $instName = $data->instansi?->nama_instansi ?? $data->indicator?->instansi?->nama_instansi ?? '-';
                                        @endphp
                                        <option value="{{ $data->id }}" {{ $autoSelectedDataId === $data->id ? 'selected' : '' }}>
                                            {{ $indCode }} - {{ $indName }} ({{ $instName }} | Periode {{ $data->period }} | Capaian: {{ number_format((float) $data->actual_value, 2) }})
                                        </option>
                                    @endforeach
                                </select>
                                @error('performance_data_id')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="form-group mb-3">
                                <label class="form-label">Penilai</label>
                                <input type="text" class="form-control" value="{{ auth()->user()?->name ?? '-' }}" readonly disabled>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="form-group mb-3">
                                <label for="assessment_type" class="form-label">Jenis Penilaian</label>
                                <select name="assessment_type" id="assessment_type" class="form-select @error('assessment_type') is-invalid @enderror">
                                    <option value="quarterly" {{ old('assessment_type', 'quarterly') === 'quarterly' ? 'selected' : '' }}>Triwulanan</option>
                                    <option value="monthly" {{ old('assessment_type') === 'monthly' ? 'selected' : '' }}>Bulanan</option>
                                    <option value="semester" {{ old('assessment_type') === 'semester' ? 'selected' : '' }}>Semesteran</option>
                                    <option value="annual" {{ old('assessment_type') === 'annual' ? 'selected' : '' }}>Tahunan</option>
                                </select>
                                @error('assessment_type')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="form-group mb-3">
                                <label for="priority" class="form-label">Prioritas</label>
                                <select name="priority" id="priority" class="form-select @error('priority') is-invalid @enderror">
                                    <option value="medium" {{ old('priority', 'medium') === 'medium' ? 'selected' : '' }}>Sedang</option>
                                    <option value="high" {{ old('priority') === 'high' ? 'selected' : '' }}>Tinggi</option>
                                    <option value="low" {{ old('priority') === 'low' ? 'selected' : '' }}>Rendah</option>
                                </select>
                                @error('priority')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="form-group mb-3">
                                <label for="overall_score" class="form-label">Skor Keseluruhan (0-100) <span class="text-danger">*</span></label>
                                <div class="input-group">
                                    <input type="number" name="overall_score" id="overall_score" min="0" max="100" step="0.01" required
                                        value="{{ old('overall_score', '85.00') }}"
                                        class="form-control @error('overall_score') is-invalid @enderror" placeholder="Masukkan skor 0-100">
                                    <span class="input-group-text">%</span>
                                </div>
                                <div class="form-text">Otomatis terhitung dari rata-rata tertimbang kriteria atau sesuaikan manual</div>
                                @error('overall_score')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Section: Kriteria Penilaian -->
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
                        <table class="table table-bordered align-middle mb-0" id="criteriaTable">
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
                                            class="form-control form-control-sm" maxlength="1000" placeholder="Keterangan penilaian kriteria">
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

                <!-- Section: Catatan Evaluasi -->
                <div class="form-section mb-4">
                    <div class="form-section-header">
                        <i class="fas fa-comment-alt"></i>
                        <span>Catatan Evaluasi</span>
                    </div>
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label for="strengths" class="form-label">Kekuatan</label>
                            <textarea name="strengths" id="strengths" rows="3" class="form-control @error('strengths') is-invalid @enderror" placeholder="Aspek kinerja yang sudah baik...">{{ old('strengths') }}</textarea>
                            @error('strengths')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="weaknesses" class="form-label">Kelemahan / Kendala</label>
                            <textarea name="weaknesses" id="weaknesses" rows="3" class="form-control @error('weaknesses') is-invalid @enderror" placeholder="Kendala atau area yang perlu diperbaiki...">{{ old('weaknesses') }}</textarea>
                            @error('weaknesses')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="comments" class="form-label">Komentar Penilaian</label>
                            <textarea name="comments" id="comments" rows="3" class="form-control @error('comments') is-invalid @enderror" placeholder="Ringkasan hasil evaluasi kinerja...">{{ old('comments') }}</textarea>
                            @error('comments')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="recommendations" class="form-label">Rekomendasi Tindak Lanjut</label>
                            <textarea name="recommendations" id="recommendations" rows="3" class="form-control @error('recommendations') is-invalid @enderror" placeholder="Saran perbaikan untuk periode berikutnya...">{{ old('recommendations') }}</textarea>
                            @error('recommendations')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                    </div>
                </div>

                <!-- Form Actions -->
                <div class="form-actions">
                    <a href="{{ route('sakip.assessments.index') }}" class="btn btn-outline-secondary">
                        <i class="fas fa-times"></i>
                        <span class="ms-1">Batal</span>
                    </a>
                    <button type="submit" class="btn btn-primary">
                        <i class="fas fa-save"></i>
                        <span class="ms-1">Simpan Penilaian</span>
                    </button>
                </div>
            </form>
        </div>
    </div>
    @endif

    <!-- Reference Card -->
    <div class="card mt-4">
        <div class="card-body">
            <h6 class="card-title">
                <i class="fas fa-info-circle me-2 text-info"></i>
                Referensi Penilaian
            </h6>
            <div class="row text-center">
                <div class="col-md col-6 mb-2">
                    <div class="p-3 border rounded">
                        <span class="badge badge-success mb-2">A</span>
                        <p class="mb-0 small">90 - 100<br><strong>Sangat Baik</strong></p>
                    </div>
                </div>
                <div class="col-md col-6 mb-2">
                    <div class="p-3 border rounded">
                        <span class="badge badge-primary mb-2">B</span>
                        <p class="mb-0 small">80 - 89<br><strong>Baik</strong></p>
                    </div>
                </div>
                <div class="col-md col-6 mb-2">
                    <div class="p-3 border rounded">
                        <span class="badge badge-warning mb-2">C</span>
                        <p class="mb-0 small">70 - 79<br><strong>Cukup</strong></p>
                    </div>
                </div>
                <div class="col-md col-6 mb-2">
                    <div class="p-3 border rounded">
                        <span class="badge badge-warning mb-2">D</span>
                        <p class="mb-0 small">60 - 69<br><strong>Perlu Perbaikan</strong></p>
                    </div>
                </div>
                <div class="col-md col-12 mb-2">
                    <div class="p-3 border rounded">
                        <span class="badge badge-danger mb-2">E</span>
                        <p class="mb-0 small">&lt; 60<br><strong>Kurang</strong></p>
                    </div>
                </div>
            </div>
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
        if (rows.length > 1) {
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
