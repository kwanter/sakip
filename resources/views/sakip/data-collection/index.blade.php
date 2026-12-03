@extends('layouts.modern')

@section('title', 'Pengumpulan Data Kinerja')

@section('page-title', 'Pengumpulan Data Kinerja')

@section('content')
<div class="container py-4">
    <!-- Page Header -->
    <div class="page-header">
        <div class="page-header-layout">
            <div>
                <h1 class="page-header-title">Pengumpulan Data Kinerja</h1>
                <p class="page-header-subtitle">Kelola dan input data kinerja periode berjalan</p>
            </div>
            <div class="page-header-actions">
                <a href="{{ route('sakip.data-collection.create') }}" class="btn btn-primary">
                    <i class="fas fa-plus"></i>
                    <span class="ms-1">Input Data Baru</span>
                </a>
                <a href="{{ route('sakip.data-collection.import') }}" class="btn btn-secondary">
                    <i class="fas fa-file-excel"></i>
                    <span class="ms-1">Import Excel</span>
                </a>
                <button type="button" class="btn btn-secondary" id="exportDataBtn">
                    <i class="fas fa-file-export"></i>
                    <span class="ms-1">Export</span>
                </button>
            </div>
        </div>
    </div>

    <!-- Filters Card -->
    <div class="card mb-4">
        <div class="card-body">
            <form method="GET" action="{{ route('sakip.data-collection.index') }}" class="row g-3">
                <div class="col-md-3">
                    <label class="form-label">Tahun</label>
                    <select name="year" class="form-select">
                        <option value="">Semua Tahun</option>
                        @foreach(range(date('Y'), date('Y') - 5) as $y)
                        <option value="{{ $y }}" {{ request('year') == $y ? 'selected' : '' }}>{{ $y }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label">Instansi</label>
                    <select name="instansi" class="form-select">
                        <option value="">Semua Instansi</option>
                        @foreach($instansis ?? $instansiList ?? [] as $instansi)
                        <option value="{{ $instansi->id }}" {{ (request('instansi') ?? request('instansi_id')) == $instansi->id ? 'selected' : '' }}>{{ $instansi->nama_instansi }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label">Status</label>
                    <select name="validation_status" class="form-select">
                        @php
                            $selectedStatus = request('validation_status') ?? request('status');
                        @endphp
                        <option value="">Semua Status</option>
                        <option value="draft" {{ $selectedStatus == 'draft' ? 'selected' : '' }}>Draft</option>
                        <option value="submitted" {{ $selectedStatus == 'submitted' ? 'selected' : '' }}>Diajukan</option>
                        <option value="validated" {{ $selectedStatus == 'validated' ? 'selected' : '' }}>Tervalidasi</option>
                        <option value="rejected" {{ $selectedStatus == 'rejected' ? 'selected' : '' }}>Ditolak</option>
                    </select>
                </div>
                <div class="col-md-3 d-flex align-items-end">
                    <button type="submit" class="btn btn-secondary w-100">
                        <i class="fas fa-filter"></i>
                        <span class="ms-1">Filter</span>
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Data Table -->
    <div class="card">
        <div class="card-body">

            <div class="table-responsive">
                <table class="modern-table">
                    <thead>
                        <tr>
                            <th>Indikator</th>
                            <th>Periode</th>
                            <th>Target</th>
                            <th>Capaian</th>
                            <th>Achievement</th>
                            <th>Instansi</th>
                            <th>Status</th>
                            <th class="text-end">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse(($performanceData ?? []) as $data)
                        @php
                            $targetValue = (float) ($data->getTarget()?->target_value ?? 0);
                            $actualValue = (float) ($data->actual_value ?? 0);
                            $achievement = $targetValue > 0 ? ($actualValue / $targetValue) * 100 : null;
                        @endphp
                        <tr>
                            <td>
                                <strong>{{ $data->indicator->name ?? '-' }}</strong>
                                <br><small class="text-muted">{{ $data->indicator->code ?? '' }}</small>
                            </td>
                            <td>{{ $data->period ?? '-' }}</td>
                            <td>{{ $targetValue > 0 ? number_format($targetValue, 2) : '-' }}</td>
                            <td>{{ number_format($actualValue, 2) }}</td>
                            <td>
                                @if($achievement !== null)
                                <span class="badge @if($achievement >= 100) badge-success @elseif($achievement >= 80) badge-primary @elseif($achievement >= 60) badge-warning @else badge-danger @endif">
                                    {{ number_format($achievement, 1) }}%
                                </span>
                                @else
                                <span class="text-muted">-</span>
                                @endif
                            </td>
                            <td>{{ $data->instansi?->nama_instansi ?? $data->indicator?->instansi?->nama_instansi ?? '-' }}</td>
                            <td>
                                @php
                                    $statusLabels = ['draft' => 'Draft', 'submitted' => 'Diajukan', 'validated' => 'Tervalidasi', 'rejected' => 'Ditolak'];
                                @endphp
                                <span class="badge @if($data->status === 'validated') badge-success @elseif($data->status === 'submitted') badge-primary @elseif($data->status === 'rejected') badge-danger @else badge-warning @endif">
                                    {{ $statusLabels[$data->status] ?? ucfirst($data->status ?? 'draft') }}
                                </span>
                            </td>
                            <td class="text-end">
                                <div class="btn-group btn-group-sm">
                                    <a href="{{ route('sakip.data-collection.show', $data) }}" class="btn btn-outline-primary" title="Lihat">
                                        <i class="fas fa-eye"></i>
                                    </a>
                                    @can('update', $data)
                                    <a href="{{ route('sakip.data-collection.edit', $data) }}" class="btn btn-outline-secondary" title="Edit">
                                        <i class="fas fa-edit"></i>
                                    </a>
                                    @endcan
                                </div>
                            </td>
                        </tr>
                        @empty
                        <tr>
                            <td colspan="8" class="text-center py-5">
                                <div class="empty-state">
                                    <i class="fas fa-database text-muted"></i>
                                    <p class="mb-0">Tidak ada data kinerja</p>
                                    <small class="text-muted">Silakan input data kinerja baru</small>
                                </div>
                            </td>
                        </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if(isset($performanceData) && $performanceData->hasPages())
            <div class="mt-3">
                {{ $performanceData->links() }}
            </div>
            @endif
        </div>
    </div>
</div>

<script nonce="{{ app()->bound('csp-nonce') ? app('csp-nonce') : '' }}">
document.getElementById('exportDataBtn')?.addEventListener('click', function() {
    window.location.href = '{{ route('sakip.reports.index') }}';
});
</script>
@endsection
