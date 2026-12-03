@extends('layouts.modern')

@section('title', 'Detail Log Audit')

@section('page-title', 'Detail Log Audit')

@section('content')
<div class="container py-4">
    <!-- Page Header -->
    <div class="page-header">
        <div class="page-header-layout">
            <div>
                <a href="{{ route('sakip.audit.index') }}" class="btn btn-outline-secondary btn-sm mb-2">
                    <i class="fas fa-arrow-left"></i>
                    <span class="ms-1">Kembali</span>
                </a>
                <h1 class="page-header-title">Detail Log Audit</h1>
                <p class="page-header-subtitle">{{ $auditLog->action }} - {{ $auditLog->description ?? '-' }}</p>
            </div>
        </div>
    </div>

    <!-- Audit Metadata -->
    <div class="modern-card mb-4">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h6 class="card-title mb-0">Informasi Log Audit</h6>
            <span class="badge badge-primary">{{ $auditLog->action }}</span>
        </div>
        <div class="card-body">
            <div class="row g-4">
                <div class="col-md-4">
                    <div class="stat-label mb-1">Waktu</div>
                    <p class="fw-bold mb-0">{{ $auditLog->created_at?->format('d M Y H:i:s') ?? '-' }}</p>
                </div>
                <div class="col-md-4">
                    <div class="stat-label mb-1">Pengguna</div>
                    <p class="fw-bold mb-0">{{ $auditLog->user?->name ?? 'Sistem' }}</p>
                </div>
                <div class="col-md-4">
                    <div class="stat-label mb-1">Instansi</div>
                    <p class="fw-bold mb-0">{{ $auditLog->instansi?->nama_instansi ?? '-' }}</p>
                </div>
                <div class="col-md-4">
                    <div class="stat-label mb-1">Modul</div>
                    <p class="fw-bold mb-0">{{ $auditLog->module ?? '-' }}</p>
                </div>
                <div class="col-md-4">
                    <div class="stat-label mb-1">Model</div>
                    <p class="fw-bold mb-0">{{ $auditLog->model_type ? class_basename($auditLog->model_type) : '-' }}</p>
                </div>
                <div class="col-md-4">
                    <div class="stat-label mb-1">Alamat IP</div>
                    <p class="fw-bold mb-0">{{ $auditLog->ip_address ?? '-' }}</p>
                </div>
                <div class="col-12">
                    <div class="stat-label mb-1">Deskripsi</div>
                    <p class="mb-0">{{ $auditLog->description ?? '-' }}</p>
                </div>
            </div>
        </div>
    </div>

    <!-- Field Changes -->
    <div class="modern-card mb-4">
        <div class="card-header">
            <h6 class="card-title mb-0">Perubahan Data</h6>
        </div>
        <div class="card-body">
            @if(! empty($changes))
            <div class="table-responsive">
                <table class="modern-table">
                    <thead>
                        <tr>
                            <th>Kolom</th>
                            <th>Nilai Lama</th>
                            <th>Nilai Baru</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($changes as $field => $diff)
                        @php
                            $oldFormatted = is_array($diff['old'] ?? null)
                                ? json_encode($diff['old'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
                                : ($diff['old'] ?? '-');
                            $newFormatted = is_array($diff['new'] ?? null)
                                ? json_encode($diff['new'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
                                : ($diff['new'] ?? '-');
                        @endphp
                        <tr>
                            <td class="fw-bold">{{ $field }}</td>
                            <td><pre class="mb-0 small">{{ $oldFormatted === '' ? '-' : $oldFormatted }}</pre></td>
                            <td><pre class="mb-0 small">{{ $newFormatted === '' ? '-' : $newFormatted }}</pre></td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @else
            <p class="text-muted mb-0">Tidak ada perbedaan kolom yang tercatat.</p>
            @endif
        </div>
    </div>

    <!-- Raw Old / New Snapshots -->
    @if(! empty($oldValues) || ! empty($newValues))
    <div class="row g-4 mb-4">
        <div class="col-md-6">
            <div class="modern-card h-100">
                <div class="card-header">
                    <h6 class="card-title mb-0">Nilai Sebelumnya</h6>
                </div>
                <div class="card-body">
                    <pre class="mb-0 small">{{ ! empty($oldValues) ? json_encode($oldValues, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) : '-' }}</pre>
                </div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="modern-card h-100">
                <div class="card-header">
                    <h6 class="card-title mb-0">Nilai Baru</h6>
                </div>
                <div class="card-body">
                    <pre class="mb-0 small">{{ ! empty($newValues) ? json_encode($newValues, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) : '-' }}</pre>
                </div>
            </div>
        </div>
    </div>
    @endif

    <!-- Related Logs -->
    @if(isset($relatedLogs) && $relatedLogs->isNotEmpty())
    <div class="modern-card">
        <div class="card-header">
            <h6 class="card-title mb-0">Aktivitas Terkait Pengguna Ini</h6>
        </div>
        <div class="card-body">
            <div class="table-responsive">
                <table class="modern-table">
                    <thead>
                        <tr>
                            <th>Waktu</th>
                            <th>Aksi</th>
                            <th>Deskripsi</th>
                            <th class="text-end">Detail</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($relatedLogs as $related)
                        <tr>
                            <td>{{ $related->created_at?->format('d M Y H:i') ?? '-' }}</td>
                            <td><span class="badge badge-neutral">{{ $related->action }}</span></td>
                            <td>{{ $related->description ?? '-' }}</td>
                            <td class="text-end">
                                <a href="{{ route('sakip.audit.show-log', $related) }}" class="btn btn-outline-primary btn-sm">
                                    Lihat Detail
                                </a>
                            </td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    @endif
</div>
@endsection
