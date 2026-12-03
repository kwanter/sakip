@extends('layouts.modern')

@section('title', 'Detail Penilaian Kinerja')

@section('page-title', 'Detail Penilaian Kinerja')

@section('content')
<div class="container py-4">
    @php
        $pd = $assessment->performanceData;
        $indicator = $pd?->indicator;
        $instansi = $pd?->instansi ?? $indicator?->instansi;
        $metadata = is_array($assessment->metadata) ? $assessment->metadata : [];
        $review = is_array($metadata['review'] ?? null) ? $metadata['review'] : null;
        $reviewHistory = is_array($metadata['review_history'] ?? null) ? $metadata['review_history'] : [];
        $reviewDecision = $review['decision'] ?? null;

        $statusLabel = match ($assessment->status) {
            'pending' => $reviewDecision === 'needs_revision' ? 'Perlu Revisi' : 'Draft',
            'in_review' => 'Menunggu Review',
            'completed' => $reviewDecision === 'rejected' ? 'Ditolak' : 'Selesai',
            'approved' => 'Disetujui',
            default => ucfirst(str_replace('_', ' ', $assessment->status ?? 'pending')),
        };
        $statusClass = match ($assessment->status) {
            'approved' => 'badge-success',
            'completed' => $reviewDecision === 'rejected' ? 'badge-danger' : 'badge-primary',
            'in_review' => 'badge-warning',
            'pending' => $reviewDecision === 'needs_revision' ? 'badge-warning' : 'badge-neutral',
            default => 'badge-neutral',
        };
        $typeLabel = match ($metadata['assessment_type'] ?? null) {
            'monthly' => 'Bulanan',
            'quarterly' => 'Triwulanan',
            'semester' => 'Semesteran',
            'annual' => 'Tahunan',
            default => '-',
        };
        $priorityLabel = match ($metadata['priority'] ?? null) {
            'high' => 'Tinggi',
            'medium' => 'Sedang',
            'low' => 'Rendah',
            default => '-',
        };
    @endphp

    <!-- Page Header -->
    <div class="page-header">
        <div class="page-header-layout">
            <div>
                <a href="{{ route('sakip.assessments.index') }}" class="btn btn-outline-secondary btn-sm mb-2">
                    <i class="fas fa-arrow-left"></i>
                    <span class="ms-1">Kembali</span>
                </a>
                <h1 class="page-header-title">Detail Penilaian Kinerja</h1>
                <p class="page-header-subtitle">
                    {{ $indicator?->code ?? '-' }} - {{ $indicator?->name ?? 'Indikator Kinerja' }}
                </p>
            </div>
            <div class="page-header-actions d-flex flex-wrap gap-2">
                @if($assessment->status === 'pending')
                    @can('update', $assessment)
                    <a href="{{ route('sakip.assessments.edit', $assessment) }}" class="btn btn-secondary btn-sm">
                        <i class="fas fa-edit me-1"></i>Edit
                    </a>
                    @endcan

                    @can('submitForReview', $assessment)
                    <form action="{{ route('sakip.assessments.submit', $assessment) }}" method="POST" class="d-inline">
                        @csrf
                        <button type="submit" class="btn btn-primary btn-sm">
                            <i class="fas fa-paper-plane me-1"></i>Kirim untuk Review
                        </button>
                    </form>
                    @endcan
                @endif

                @if($assessment->status !== 'approved')
                    @can('delete', $assessment)
                    <form action="{{ route('sakip.assessments.destroy', $assessment) }}" method="POST" class="d-inline" data-confirm="Apakah Anda yakin ingin menghapus penilaian ini?">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="btn btn-outline-danger btn-sm">
                            <i class="fas fa-trash me-1"></i>Hapus
                        </button>
                    </form>
                    @endcan
                @endif
            </div>
        </div>
    </div>

    <!-- Summary Card -->
    <div class="modern-card mb-4">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h6 class="card-title mb-0">Ringkasan Penilaian</h6>
            <span class="badge {{ $statusClass }}">{{ $statusLabel }}</span>
        </div>
        <div class="card-body">
            <div class="row g-4">
                <div class="col-md-4">
                    <div class="stat-label mb-1">Instansi</div>
                    <p class="fw-bold mb-0">{{ $instansi?->nama_instansi ?? '-' }}</p>
                </div>
                <div class="col-md-4">
                    <div class="stat-label mb-1">Indikator Kinerja</div>
                    <p class="fw-bold mb-0">{{ $indicator?->name ?? '-' }}</p>
                    <small class="text-muted">{{ $indicator?->code ?? '-' }}</small>
                </div>
                <div class="col-md-4">
                    <div class="stat-label mb-1">Periode Data Kinerja</div>
                    <p class="fw-bold mb-0">{{ $pd?->period ?? '-' }}</p>
                    @if($pd)
                        <small class="text-muted">Capaian: {{ number_format((float) $pd->actual_value, 2) }}</small>
                    @endif
                </div>
                <div class="col-md-3">
                    <div class="stat-label mb-1">Skor Keseluruhan</div>
                    <p class="h4 fw-bold mb-0">
                        {{ $assessment->overall_score !== null ? number_format((float) $assessment->overall_score, 2) : '-' }}
                    </p>
                </div>
                <div class="col-md-3">
                    <div class="stat-label mb-1">Grade</div>
                    <span class="badge @if($assessment->grade === 'A') badge-success @elseif($assessment->grade === 'B') badge-primary @elseif($assessment->grade === 'C' || $assessment->grade === 'D') badge-warning @else badge-danger @endif">
                        {{ $assessment->grade ?? '-' }}
                    </span>
                </div>
                <div class="col-md-3">
                    <div class="stat-label mb-1">Jenis & Prioritas</div>
                    <p class="fw-bold mb-0">{{ $typeLabel }} / {{ $priorityLabel }}</p>
                </div>
                <div class="col-md-3">
                    <div class="stat-label mb-1">Penilai</div>
                    <p class="fw-bold mb-0">{{ $assessment->assessor?->name ?? '-' }}</p>
                    <small class="text-muted">
                        {{ $assessment->assessed_at ? $assessment->assessed_at->format('d M Y H:i') : '-' }}
                    </small>
                </div>
            </div>
        </div>
    </div>

    <!-- Criteria Breakdown -->
    <div class="modern-card mb-4">
        <div class="card-header">
            <h6 class="card-title mb-0">Rincian Kriteria Penilaian</h6>
        </div>
        <div class="card-body">
            @if($assessment->assessmentCriteria->isNotEmpty())
            <div class="table-responsive">
                <table class="modern-table">
                    <thead>
                        <tr>
                            <th>Kriteria</th>
                            <th>Skor</th>
                            <th>Bobot</th>
                            <th>Nilai Tertimbang</th>
                            <th>Justifikasi</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($assessment->assessmentCriteria as $criterion)
                        <tr>
                            <td class="fw-bold">{{ $criterion->criteria_name }}</td>
                            <td>{{ number_format((float) $criterion->score, 2) }}</td>
                            <td>{{ number_format((float) $criterion->weight, 2) }}</td>
                            <td>{{ number_format((float) $criterion->weighted_score, 2) }}</td>
                            <td>{{ $criterion->justification ?: '-' }}</td>
                        </tr>
                        @endforeach
                    </tbody>
                    @if(isset($scoring['weighted_score']) && $scoring['weighted_score'] !== null)
                    <tfoot>
                        <tr>
                            <th>Rata-rata Tertimbang</th>
                            <th>{{ number_format((float) $scoring['weighted_score'], 2) }}</th>
                            <th>{{ number_format((float) ($scoring['total_weight'] ?? 0), 2) }}</th>
                            <th colspan="2">Grade: {{ $scoring['grade'] ?? '-' }}</th>
                        </tr>
                    </tfoot>
                    @endif
                </table>
            </div>
            @else
            <p class="text-muted mb-0">Belum ada rincian kriteria untuk penilaian ini.</p>
            @endif
        </div>
    </div>

    <!-- Qualitative Evaluation Notes -->
    <div class="modern-card mb-4">
        <div class="card-header">
            <h6 class="card-title mb-0">Catatan dan Rekomendasi Evaluasi</h6>
        </div>
        <div class="card-body">
            <div class="row g-4">
                <div class="col-md-6">
                    <div class="stat-label mb-1">Kekuatan</div>
                    <p class="mb-0">{{ $metadata['strengths'] ?? '-' }}</p>
                </div>
                <div class="col-md-6">
                    <div class="stat-label mb-1">Kelemahan / Kendala</div>
                    <p class="mb-0">{{ $metadata['weaknesses'] ?? '-' }}</p>
                </div>
                <div class="col-md-6">
                    <div class="stat-label mb-1">Komentar Penilaian</div>
                    <p class="mb-0">{{ $assessment->comments ?: '-' }}</p>
                </div>
                <div class="col-md-6">
                    <div class="stat-label mb-1">Rekomendasi Tindak Lanjut</div>
                    <p class="mb-0">{{ $assessment->recommendations ?: '-' }}</p>
                </div>
            </div>
        </div>
    </div>

    <!-- Review Action Card (for pending review assessments) -->
    @if($assessment->status === 'in_review')
        @can('review', $assessment)
        <div class="modern-card mb-4">
            <div class="card-header">
                <h6 class="card-title mb-0">Form Review Penilaian</h6>
            </div>
            <div class="card-body">
                <form action="{{ route('sakip.assessments.review', $assessment) }}" method="POST">
                    @csrf
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label for="review_decision" class="form-label">Keputusan Review <span class="text-danger">*</span></label>
                            <select name="review_decision" id="review_decision" required class="form-select @error('review_decision') is-invalid @enderror">
                                <option value="">Pilih Keputusan</option>
                                <option value="approved" {{ old('review_decision') === 'approved' ? 'selected' : '' }}>Setujui (Approved)</option>
                                <option value="needs_revision" {{ old('review_decision') === 'needs_revision' ? 'selected' : '' }}>Perlu Revisi (Needs Revision)</option>
                                <option value="rejected" {{ old('review_decision') === 'rejected' ? 'selected' : '' }}>Tolak (Rejected)</option>
                            </select>
                            @error('review_decision')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-md-6">
                            <label for="review_score" class="form-label">Penyesuaian Skor Review (Opsional)</label>
                            <input type="number" name="review_score" id="review_score" min="0" max="100" step="0.01"
                                value="{{ old('review_score', $assessment->overall_score) }}"
                                class="form-control @error('review_score') is-invalid @enderror">
                            @error('review_score')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-12">
                            <label for="review_comments" class="form-label">Catatan Review <span class="text-danger">*</span></label>
                            <textarea name="review_comments" id="review_comments" rows="3" required maxlength="2000"
                                class="form-control @error('review_comments') is-invalid @enderror"
                                placeholder="Tuliskan catatan review dan arahan tindak lanjut...">{{ old('review_comments') }}</textarea>
                            @error('review_comments')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                    </div>
                    <div class="mt-3">
                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-check-double me-1"></i>Simpan Keputusan Review
                        </button>
                    </div>
                </form>
            </div>
        </div>
        @endcan
    @endif

    <!-- Review History -->
    @if($review !== null || count($reviewHistory) > 0)
    <div class="modern-card mb-4">
        <div class="card-header">
            <h6 class="card-title mb-0">Riwayat Review</h6>
        </div>
        <div class="card-body">
            @foreach(array_reverse($reviewHistory) as $entry)
            @php
                $decisionText = match ($entry['decision'] ?? '') {
                    'approved' => 'Disetujui',
                    'needs_revision' => 'Perlu Revisi',
                    'rejected' => 'Ditolak',
                    default => ucfirst((string) ($entry['decision'] ?? '-')),
                };
            @endphp
            <div class="border rounded p-3 mb-2">
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <strong>{{ $decisionText }}</strong>
                    <small class="text-muted">
                        {{ $entry['reviewed_by_name'] ?? '-' }} | {{ $entry['reviewed_at'] ?? '-' }}
                    </small>
                </div>
                <p class="mb-0">{{ $entry['comments'] ?? '-' }}</p>
            </div>
            @endforeach
        </div>
    </div>
    @endif

    <!-- Supporting Evidence Documents -->
    @if($pd && $pd->evidenceDocuments->isNotEmpty())
    <div class="modern-card">
        <div class="card-header">
            <h6 class="card-title mb-0">Dokumen Bukti Pendukung Data Kinerja</h6>
        </div>
        <div class="card-body">
            <div class="list-group list-group-flush">
                @foreach($pd->evidenceDocuments as $document)
                <div class="list-group-item d-flex justify-content-between align-items-center px-0">
                    <div>
                        <i class="fas fa-file-alt me-2 text-muted"></i>
                        <span class="fw-bold">{{ $document->file_name }}</span>
                        @if($document->description)
                            <small class="text-muted d-block ms-4">{{ $document->description }}</small>
                        @endif
                    </div>
                    <a href="{{ route('sakip.evidence.download', $document) }}" class="btn btn-outline-secondary btn-sm">
                        <i class="fas fa-download me-1"></i>Unduh
                    </a>
                </div>
                @endforeach
            </div>
        </div>
    </div>
    @endif
</div>
@endsection
