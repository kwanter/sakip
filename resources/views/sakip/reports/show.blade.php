@extends('layouts.modern')

@section('title', $report->title ?: 'Laporan Kinerja')

@section('page-title', $report->title ?: 'Laporan Kinerja')

@section('content')
@php
    $year = \Carbon\Carbon::parse($report->period)->year;
    $summary = $reportData['summary'] ?? [];
    $trends = $reportData['trends'] ?? [];
    $benchmarks = $reportData['benchmarks'] ?? [];
    $instansiName = $report->instansi->nama_instansi ?? '-';
    $status = $report->status ?? 'draft';
    $statusBadge = match ($status) {
        'approved' => 'badge-success',
        'submitted' => 'badge-primary',
        'rejected' => 'badge-danger',
        default => 'badge-neutral',
    };
@endphp

<div class="container py-4">
    <!-- Page Header -->
    <div class="page-header">
        <div class="page-header-layout">
            <div>
                <h1 class="page-header-title">{{ $report->title ?: 'Laporan Kinerja' }}</h1>
                <p class="page-header-subtitle">
                    {{ $instansiName }} &middot; Periode {{ $report->period }}
                    &middot; <span class="badge {{ $statusBadge }}">{{ ucfirst(str_replace('_', ' ', $status)) }}</span>
                </p>
            </div>
            <div class="page-header-actions">
                <a href="{{ route('sakip.reports.index') }}" class="btn btn-secondary">
                    <i class="fas fa-arrow-left"></i>
                    <span class="ms-1">Kembali</span>
                </a>
                @php
                    $storedFormat = match (strtolower((string) ($report->file_format ?? 'pdf'))) {
                        'excel', 'xlsx', 'xls' => 'excel',
                        'word', 'doc', 'docx' => 'word',
                        default => 'pdf',
                    };
                    $formatLabels = ['pdf' => 'PDF', 'excel' => 'Excel', 'word' => 'Word'];
                @endphp
                @if(filled($report->file_path))
                @can('download', $report)
                <a href="{{ route('sakip.reports.download', $report) }}" class="btn btn-primary">
                    <i class="fas fa-download"></i>
                    <span class="ms-1">Unduh {{ $formatLabels[$storedFormat] }}</span>
                </a>
                @endcan
                @else
                @can('export', $report)
                <a href="{{ route('sakip.reports.export', ['report' => $report, 'format' => $storedFormat]) }}" class="btn btn-primary">
                    <i class="fas fa-file-export"></i>
                    <span class="ms-1">Buat Berkas {{ $formatLabels[$storedFormat] }}</span>
                </a>
                @endcan
                @endif
            </div>
        </div>
    </div>

    @if($report->description)
        <div class="modern-card mb-4">
            <p class="mb-0">{{ $report->description }}</p>
        </div>
    @endif

    <!-- Ringkasan -->
    <div class="row mb-4">
        <div class="col-md-3">
            <div class="stat-card">
                <div class="stat-card-header">
                    <div class="stat-icon primary">
                        <i class="fas fa-list-check"></i>
                    </div>
                </div>
                <div class="stat-value">{{ $summary['total_indicators'] ?? 0 }}</div>
                <div class="stat-label">Total Indikator</div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="stat-card">
                <div class="stat-card-header">
                    <div class="stat-icon success">
                        <i class="fas fa-database"></i>
                    </div>
                </div>
                <div class="stat-value">{{ $summary['indicators_with_data'] ?? 0 }}</div>
                <div class="stat-label">Indikator dengan Data</div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="stat-card">
                <div class="stat-card-header">
                    <div class="stat-icon warning">
                        <i class="fas fa-chart-line"></i>
                    </div>
                </div>
                <div class="stat-value">{{ number_format((float) ($summary['average_performance'] ?? 0), 2, ',', '.') }}%</div>
                <div class="stat-label">Rata-rata Capaian</div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="stat-card">
                <div class="stat-card-header">
                    <div class="stat-icon info">
                        <i class="fas fa-check-circle"></i>
                    </div>
                </div>
                <div class="stat-value">{{ $summary['achieved_indicators'] ?? 0 }}</div>
                <div class="stat-label">Capaian Tercapai</div>
            </div>
        </div>
    </div>

    <!-- Rincian Indikator -->
    <div class="card mb-4">
        <div class="card-header">
            <h5 class="mb-0">Rincian Indikator</h5>
        </div>
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-hover align-middle">
                    <thead class="table-light">
                        <tr>
                            <th>Kode</th>
                            <th>Indikator</th>
                            <th>Satuan</th>
                            <th class="text-end">Target {{ $year }}</th>
                            <th class="text-end">Realisasi</th>
                            <th class="text-end">Capaian</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($report->indicators as $indicator)
                            @php
                                $target = $indicator->targets->firstWhere('year', $year);
                                $performance = $indicator->performanceData
                                    ->filter(fn ($item) => str_starts_with((string) $item->period, (string) $year))
                                    ->sortByDesc('period')
                                    ->first();
                            @endphp
                            <tr>
                                <td>{{ $indicator->code }}</td>
                                <td>
                                    {{ $indicator->name }}
                                    @if($indicator->description)
                                        <br><small class="text-muted">{{ Str::limit($indicator->description, 80) }}</small>
                                    @endif
                                </td>
                                <td>{{ $indicator->measurement_unit ?? '-' }}</td>
                                <td class="text-end">{{ $target->target_value ?? '-' }}</td>
                                <td class="text-end">{{ $performance->actual_value ?? '-' }}</td>
                                <td class="text-end">
                                    @php($achievement = $performance?->calculateAchievement())
                                    @if($achievement !== null)
                                        {{ number_format((float) $achievement, 2, ',', '.') }}%
                                    @else
                                        -
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="text-center py-5">
                                    <div class="empty-state">
                                        <i class="fas fa-list text-muted"></i>
                                        <p class="mb-0">Tidak ada indikator pada laporan ini</p>
                                    </div>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- Tren Bulanan -->
    <div class="card mb-4">
        <div class="card-header">
            <h5 class="mb-0">Tren Bulanan {{ $year }}</h5>
        </div>
        <div class="card-body">
            @php($trendsWithData = collect($trends)->filter(fn ($t) => ($t['data_points'] ?? 0) > 0))
            @if($trendsWithData->isNotEmpty())
                <div class="table-responsive">
                    <table class="table table-sm align-middle">
                        <thead class="table-light">
                            <tr>
                                <th>Bulan</th>
                                <th class="text-end">Rata-rata Capaian</th>
                                <th class="text-end">Jumlah Data</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($trendsWithData as $trend)
                                <tr>
                                    <td>{{ $trend['month'] }}</td>
                                    <td class="text-end">{{ number_format((float) ($trend['average_performance'] ?? 0), 2, ',', '.') }}%</td>
                                    <td class="text-end">{{ $trend['data_points'] ?? 0 }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <p class="text-muted mb-0">Belum ada data kinerja untuk periode {{ $year }}.</p>
            @endif
        </div>
    </div>

    <!-- Benchmark -->
    <div class="card mb-4">
        <div class="card-header">
            <h5 class="mb-0">Perbandingan</h5>
        </div>
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-sm align-middle">
                    <thead class="table-light">
                        <tr>
                            <th>Cakupan</th>
                            <th class="text-end">Rata-rata Capaian</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach([
                            'Instansi' => $benchmarks['institution'] ?? null,
                            'Regional' => $benchmarks['regional'] ?? null,
                            'Nasional' => $benchmarks['national'] ?? null,
                        ] as $label => $value)
                            <tr>
                                <td>{{ $label }}</td>
                                <td class="text-end">
                                    @if($value === null)
                                        <span class="text-muted">Tidak tersedia</span>
                                    @else
                                        {{ number_format((float) $value, 2, ',', '.') }}%
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- Related Reports -->
    @if(($relatedReports ?? collect())->isNotEmpty())
        <div class="card mb-4">
            <div class="card-header">
                <h5 class="mb-0">Laporan Lainnya</h5>
            </div>
            <div class="card-body">
                @foreach($relatedReports as $related)
                    <div class="d-flex justify-content-between align-items-center py-2 {{ !$loop->last ? 'border-bottom' : '' }}">
                        <div>
                            <div class="fw-semibold">{{ $related->title ?: Str::headline($related->report_type) }}</div>
                            <small class="text-muted">Periode {{ $related->period }}</small>
                        </div>
                        <a href="{{ route('sakip.reports.show', $related) }}" class="btn btn-outline-primary btn-sm">
                            <i class="fas fa-eye"></i>
                            <span class="ms-1">Lihat</span>
                        </a>
                    </div>
                @endforeach
            </div>
        </div>
    @endif
</div>
@endsection
