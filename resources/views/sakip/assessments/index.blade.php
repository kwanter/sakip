@extends('layouts.modern')

@section('title', 'Penilaian Kinerja')

@section('page-title', 'Penilaian Kinerja')

@section('content')
<div class="container py-4">
    <!-- Page Header -->
    <div class="page-header">
        <div class="page-header-layout">
            <div>
                <h1 class="page-header-title">Penilaian Kinerja</h1>
                <p class="page-header-subtitle">Evaluasi dan penilaian kinerja instansi</p>
            </div>
            <div class="page-header-actions">
                @can('create', App\Models\Assessment::class)
                <a href="{{ route('sakip.assessments.create') }}" class="btn btn-primary">
                    <i class="fas fa-plus"></i>
                    <span class="ms-1">Buat Penilaian</span>
                </a>
                @endcan
            </div>
        </div>
    </div>

    <!-- Statistics Cards -->
    @if(isset($statistics))
    <div class="row mb-4">
        <div class="col-md-3">
            <div class="stat-card">
                <div class="stat-card-header">
                    <div class="stat-icon primary">
                        <i class="fas fa-clipboard-check"></i>
                    </div>
                </div>
                <div class="stat-value">{{ $statistics['total'] ?? 0 }}</div>
                <div class="stat-label">Total Penilaian</div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="stat-card">
                <div class="stat-card-header">
                    <div class="stat-icon success">
                        <i class="fas fa-check-circle"></i>
                    </div>
                </div>
                <div class="stat-value">{{ $statistics['completed'] ?? 0 }}</div>
                <div class="stat-label">Selesai</div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="stat-card">
                <div class="stat-card-header">
                    <div class="stat-icon warning">
                        <i class="fas fa-clock"></i>
                    </div>
                </div>
                <div class="stat-value">{{ $statistics['pending'] ?? 0 }}</div>
                <div class="stat-label">Pending</div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="stat-card">
                <div class="stat-card-header">
                    <div class="stat-icon primary">
                        <i class="fas fa-star"></i>
                    </div>
                </div>
                <div class="stat-value">{{ number_format((float) ($statistics['avg_score'] ?? 0), 1) }}</div>
                <div class="stat-label">Rata-rata Skor</div>
            </div>
        </div>
    </div>
    @endif

    <!-- Table Card -->
    <div class="card">
        <div class="card-body">
            <div class="table-responsive">
                <table class="modern-table">
                    <thead>
                        <tr>
                            <th>Instansi & Indikator</th>
                            <th>Periode</th>
                            <th>Skor</th>
                            <th>Grade</th>
                            <th>Penilai</th>
                            <th>Status</th>
                            <th class="text-end">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse(($assessments ?? []) as $assessment)
                        @php
                            $pd = $assessment->performanceData;
                            $instansiName = $pd?->instansi?->nama_instansi ?? $pd?->indicator?->instansi?->nama_instansi ?? '-';
                            $scoreValue = (float) ($assessment->overall_score ?? 0);
                            $reviewDecision = is_array($assessment->metadata) ? ($assessment->metadata['review']['decision'] ?? null) : null;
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
                        @endphp
                        <tr>
                            <td>
                                <strong>{{ $instansiName }}</strong>
                                @if($pd?->indicator)
                                    <small class="text-muted d-block">{{ $pd->indicator->code }} - {{ $pd->indicator->name }}</small>
                                @endif
                            </td>
                            <td>{{ $pd?->period ?? '-' }}</td>
                            <td>
                                <div class="d-flex align-items-center">
                                    <div class="flex-grow-1">
                                        <div class="progress" style="height: 8px;">
                                            <div class="progress-bar @if($scoreValue >= 90) bg-success @elseif($scoreValue >= 80) bg-info @elseif($scoreValue >= 60) bg-warning @else bg-danger @endif"
                                                 role="progressbar" style="width: {{ min(100, max(0, $scoreValue)) }}%"></div>
                                        </div>
                                    </div>
                                    <span class="ms-2 fw-bold">{{ number_format($scoreValue, 1) }}</span>
                                </div>
                            </td>
                            <td>
                                <span class="badge @if($assessment->grade === 'A') badge-success @elseif($assessment->grade === 'B') badge-primary @elseif($assessment->grade === 'C' || $assessment->grade === 'D') badge-warning @else badge-danger @endif">
                                    {{ $assessment->grade ?? '-' }}
                                </span>
                            </td>
                            <td>{{ $assessment->assessor?->name ?? '-' }}</td>
                            <td>
                                <span class="badge {{ $statusClass }}">{{ $statusLabel }}</span>
                            </td>
                            <td class="text-end">
                                <div class="btn-group btn-group-sm">
                                    <a href="{{ route('sakip.assessments.show', $assessment) }}" class="btn btn-outline-primary" title="Lihat">
                                        <i class="fas fa-eye"></i>
                                    </a>
                                    @if($assessment->status === 'pending')
                                    @can('update', $assessment)
                                    <a href="{{ route('sakip.assessments.edit', $assessment) }}" class="btn btn-outline-secondary" title="Edit">
                                        <i class="fas fa-edit"></i>
                                    </a>
                                    @endcan
                                    @endif
                                </div>
                            </td>
                        </tr>
                        @empty
                        <tr>
                            <td colspan="7" class="text-center py-5">
                                <div class="empty-state">
                                    <i class="fas fa-clipboard-list text-muted"></i>
                                    <p class="mb-0">Tidak ada penilaian</p>
                                    <small class="text-muted">Silakan buat penilaian baru</small>
                                </div>
                            </td>
                        </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if(isset($assessments) && $assessments->hasPages())
            <div class="mt-3">
                {{ $assessments->links() }}
            </div>
            @endif
        </div>
    </div>
</div>
@endsection
