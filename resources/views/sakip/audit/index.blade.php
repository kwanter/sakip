@extends('layouts.modern')

@section('title', 'Audit & Compliance')

@section('page-title', 'Audit & Compliance')

@section('content')
<div class="container py-4">
    <!-- Page Header -->
    <div class="page-header">
        <div class="page-header-layout">
            <div>
                <h1 class="page-header-title">Audit & Compliance</h1>
                <p class="page-header-subtitle">Monitor audit trails dan kepatuhan</p>
            </div>
            <div class="page-header-actions d-flex flex-wrap gap-2">
                @can('viewCompliance', App\Models\AuditLog::class)
                <button type="button" id="runComplianceCheckBtn" data-url="{{ route('sakip.audit.run-compliance-check') }}" class="btn btn-outline-danger">
                    <i class="fas fa-shield-alt"></i>
                    <span class="ms-1">Jalankan Pemeriksaan</span>
                </button>
                @endcan
                @can('export', App\Models\AuditLog::class)
                <div class="btn-group">
                    <a href="{{ route('sakip.audit.export-report', ['format' => 'csv']) }}"
                       data-export-url="{{ route('sakip.audit.export-report', ['format' => 'csv']) }}"
                       class="btn btn-secondary js-audit-export">
                        <i class="fas fa-file-export"></i>
                        <span class="ms-1">Ekspor Laporan</span>
                    </a>
                    <button type="button" class="btn btn-secondary dropdown-toggle dropdown-toggle-split" data-bs-toggle="dropdown" aria-expanded="false">
                        <span class="visually-hidden">Pilih Format Ekspor</span>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end">
                        <li>
                            <a class="dropdown-item js-audit-export" href="{{ route('sakip.audit.export-report', ['format' => 'csv']) }}" data-export-url="{{ route('sakip.audit.export-report', ['format' => 'csv']) }}">
                                Ekspor CSV (.csv)
                            </a>
                        </li>
                        <li>
                            <a class="dropdown-item js-audit-export" href="{{ route('sakip.audit.export-report', ['format' => 'excel']) }}" data-export-url="{{ route('sakip.audit.export-report', ['format' => 'excel']) }}">
                                Ekspor Excel (.xlsx)
                            </a>
                        </li>
                        <li>
                            <a class="dropdown-item js-audit-export" href="{{ route('sakip.audit.export-report', ['format' => 'pdf']) }}" data-export-url="{{ route('sakip.audit.export-report', ['format' => 'pdf']) }}">
                                Ekspor PDF (.pdf)
                            </a>
                        </li>
                    </ul>
                </div>
                @endcan
            </div>
        </div>
    </div>

    <!-- Alert Notifications -->

    <!-- Compliance Overview Stats -->
    <div class="row mb-4">
        <div class="col-md-4">
            <div class="stat-card stat-card-success">
                <div class="stat-card-icon">
                    <i class="fas fa-check-circle"></i>
                </div>
                <div class="stat-card-content">
                    <div class="stat-card-label">Kepatuhan Keseluruhan</div>
                    <div class="stat-card-value">{{ $compliance['overall_score'] ?? 0 }}%</div>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="stat-card stat-card-warning">
                <div class="stat-card-icon">
                    <i class="fas fa-exclamation-triangle"></i>
                </div>
                <div class="stat-card-content">
                    <div class="stat-card-label">Pelanggaran</div>
                    <div class="stat-card-value">{{ $compliance['violations_count'] ?? 0 }}</div>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="stat-card stat-card-info">
                <div class="stat-card-icon">
                    <i class="fas fa-clock"></i>
                </div>
                <div class="stat-card-content">
                    <div class="stat-card-label">Pemeriksaan Terakhir</div>
                    <div class="stat-card-value small">
                        {{ $compliance['last_check'] ? $compliance['last_check']->locale('id')->diffForHumans() : 'Belum pernah' }}
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Compliance Details -->
    <div class="card mb-4">
        <div class="card-header">
            <h5 class="card-title mb-0">
                <i class="fas fa-clipboard-list me-2"></i>
                Detail Kepatuhan
            </h5>
        </div>
        <div class="card-body">
            <div class="compliance-checks">
                @foreach($compliance['checks'] ?? [] as $check)
                <div class="compliance-check-item">
                    <div class="compliance-check-info">
                        <div class="compliance-check-name">{{ $check['name'] }}</div>
                        <div class="compliance-check-desc">{{ $check['description'] }}</div>
                    </div>
                    <div class="compliance-check-score">
                        <div class="progress" style="width: 100px; height: 8px;">
                            <div class="progress-bar bg-{{ $check['score'] >= 80 ? 'success' : ($check['score'] >= 60 ? 'warning' : 'danger') }}"
                                 role="progressbar"
                                 style="width: {{ $check['score'] }}%"></div>
                        </div>
                        <span class="ms-2 fw-bold">{{ $check['score'] }}%</span>
                    </div>
                </div>
                @endforeach
            </div>
        </div>
    </div>

    <!-- Recent Violations -->
    <div class="card mb-4">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h5 class="card-title mb-0">
                <i class="fas fa-exclamation-circle me-2"></i>
                Pelanggaran Terbaru
            </h5>
            <span class="badge badge-{{ count($compliance['violations'] ?? []) > 0 ? 'danger' : 'success' }}">
                {{ count($compliance['violations'] ?? []) }} pelanggaran
            </span>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Jenis</th>
                            <th>Deskripsi</th>
                            <th>Tingkat</th>
                            <th>Indikator</th>
                            <th>Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($compliance['violations'] ?? [] as $violation)
                        <tr>
                            <td>
                                <span class="badge badge-danger">
                                    {{ ucfirst(str_replace('_', ' ', $violation['type'] ?? 'unknown')) }}
                                </span>
                            </td>
                            <td>
                                <div class="fw-bold">{{ $violation['message'] ?? 'Tanpa deskripsi' }}</div>
                                <small class="text-muted">{{ $violation['recommendation'] ?? '' }}</small>
                            </td>
                            <td>
                                <span class="badge badge-{{ ($violation['severity'] ?? 'low') === 'high' ? 'danger' : (($violation['severity'] ?? 'low') === 'medium' ? 'warning' : 'primary') }}">
                                    {{ ucfirst($violation['severity'] ?? 'low') }}
                                </span>
                            </td>
                            <td>
                                @if(!empty($violation['indicator_code']) || !empty($violation['indicator_name']))
                                <span class="badge badge-neutral">{{ $violation['indicator_code'] ?? '' }}</span>
                                <small class="text-muted d-block">{{ $violation['indicator_name'] ?? '' }}</small>
                                @else
                                <span class="text-muted">-</span>
                                @endif
                            </td>
                            <td>
                                <span class="text-muted">-</span>
                            </td>
                        </tr>
                        @empty
                        <tr>
                            <td colspan="5" class="text-center py-4">
                                <div class="empty-state">
                                    <i class="fas fa-check-circle text-success"></i>
                                    <p class="mb-0">Tidak ada pelanggaran ditemukan</p>
                                </div>
                            </td>
                        </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- Recent Audit Logs -->
    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h5 class="card-title mb-0">
                <i class="fas fa-history me-2"></i>
                Log Audit Terbaru
            </h5>
            <span class="text-muted small">Menampilkan aktivitas terbaru</span>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Waktu</th>
                            <th>Pengguna</th>
                            <th>Aksi</th>
                            <th>Deskripsi</th>
                            <th class="text-end">Aksi Log</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($auditLogs ?? [] as $log)
                        @php
                            $actionUpper = strtoupper((string) ($log->action ?? ''));
                            $actionBadge = str_contains($actionUpper, 'DELETE')
                                ? 'danger'
                                : (str_contains($actionUpper, 'UPDATE')
                                    ? 'warning'
                                    : (str_contains($actionUpper, 'CREATE') ? 'success' : 'primary'));
                        @endphp
                        <tr>
                            <td>{{ $log->created_at?->format('d M Y H:i') ?? '-' }}</td>
                            <td>{{ $log->user?->name ?? 'Sistem' }}</td>
                            <td>
                                <span class="badge badge-{{ $actionBadge }}">
                                    {{ $log->action ?? '-' }}
                                </span>
                            </td>
                            <td>
                                <div>{{ $log->description ?? '-' }}</div>
                                @if($log->model_type)
                                    <small class="text-muted">{{ class_basename($log->model_type) }}</small>
                                @endif
                            </td>
                            <td class="text-end">
                                <div class="btn-group btn-group-sm">
                                    <a href="{{ route('sakip.audit.show-log', $log) }}" class="btn btn-outline-secondary">
                                        <i class="fas fa-file-alt"></i> Detail
                                    </a>
                                    @if($log->old_values || $log->new_values)
                                        <button type="button" class="btn btn-outline-primary js-show-changes" data-changes-url="{{ route('sakip.audit.changes', $log) }}">
                                            <i class="fas fa-eye"></i> Lihat
                                        </button>
                                    @endif
                                </div>
                            </td>
                        </tr>
                        @empty
                        <tr>
                            <td colspan="5" class="text-center py-4">
                                <div class="empty-state">
                                    <i class="fas fa-clipboard-list text-muted"></i>
                                    <p class="mb-0">Tidak ada log audit ditemukan</p>
                                </div>
                            </td>
                        </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if(isset($auditLogs) && $auditLogs->hasPages())
            <div class="p-3 border-top">
                {{ $auditLogs->links() }}
            </div>
            @endif
        </div>
    </div>
</div>

<!-- Changes Modal -->
<div class="modal fade" id="changesModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">
                    <i class="fas fa-exchange-alt me-2"></i>
                    Detail Perubahan
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="changesContent">
                <!-- Changes will be loaded here -->
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                    <i class="fas fa-times"></i>
                    <span class="ms-1">Tutup</span>
                </button>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script nonce="{{ app()->bound('csp-nonce') ? app('csp-nonce') : '' }}">
document.addEventListener('DOMContentLoaded', function () {
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '{{ csrf_token() }}';

    function formatChangeValue(val) {
        if (val === null || val === undefined || val === '') {
            return '-';
        }
        if (typeof val === 'object') {
            return JSON.stringify(val, null, 2);
        }
        return String(val);
    }

    function renderChangesTable(container, payload) {
        container.textContent = '';

        const meta = document.createElement('p');
        meta.className = 'text-muted small mb-3';
        meta.textContent = (payload.action || '-') + ' | ' + (payload.user || 'Sistem') + ' | ' + (payload.description || '-');
        container.appendChild(meta);

        const changes = payload.changes || {};
        const keys = Object.keys(changes);
        if (keys.length === 0) {
            const emptyMsg = document.createElement('p');
            emptyMsg.className = 'text-muted mb-0';
            emptyMsg.textContent = 'Tidak ada perubahan kolom yang tercatat.';
            container.appendChild(emptyMsg);
            return;
        }

        const table = document.createElement('table');
        table.className = 'table table-sm table-bordered mb-0';
        const thead = document.createElement('thead');
        const headRow = document.createElement('tr');
        ['Kolom', 'Nilai Lama', 'Nilai Baru'].forEach(function (label) {
            const th = document.createElement('th');
            th.textContent = label;
            headRow.appendChild(th);
        });
        thead.appendChild(headRow);
        table.appendChild(thead);

        const tbody = document.createElement('tbody');
        keys.forEach(function (key) {
            const tr = document.createElement('tr');
            const tdKey = document.createElement('td');
            tdKey.className = 'fw-bold';
            tdKey.textContent = key;

            const tdOld = document.createElement('td');
            const preOld = document.createElement('pre');
            preOld.className = 'mb-0 small';
            preOld.textContent = formatChangeValue(changes[key]?.old);
            tdOld.appendChild(preOld);

            const tdNew = document.createElement('td');
            const preNew = document.createElement('pre');
            preNew.className = 'mb-0 small';
            preNew.textContent = formatChangeValue(changes[key]?.new);
            tdNew.appendChild(preNew);

            tr.appendChild(tdKey);
            tr.appendChild(tdOld);
            tr.appendChild(tdNew);
            tbody.appendChild(tr);
        });
        table.appendChild(tbody);
        container.appendChild(table);
    }

    const complianceBtn = document.getElementById('runComplianceCheckBtn');
    if (complianceBtn) {
        complianceBtn.addEventListener('click', function () {
            if (!confirm('Ini akan menjalankan pemeriksaan kepatuhan menyeluruh. Lanjutkan?')) {
                return;
            }

            fetch(complianceBtn.getAttribute('data-url'), {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                }
            })
            .then(function (response) { return response.json(); })
            .then(function (data) {
                if (data.success) {
                    const count = data.data && typeof data.data.total_violations !== 'undefined' ? data.data.total_violations : 0;
                    if (typeof showNotification === 'function') {
                        showNotification('Pemeriksaan kepatuhan selesai. Ditemukan ' + count + ' pelanggaran.', 'success');
                    }
                    setTimeout(function () { location.reload(); }, 1200);
                } else if (typeof showNotification === 'function') {
                    showNotification('Pemeriksaan kepatuhan gagal: ' + (data.message || 'Unknown error'), 'danger');
                }
            })
            .catch(function () {
                if (typeof showNotification === 'function') {
                    showNotification('Terjadi kesalahan saat menjalankan pemeriksaan kepatuhan', 'danger');
                }
            });
        });
    }

    document.querySelectorAll('.js-show-changes').forEach(function (button) {
        button.addEventListener('click', function () {
            const url = button.getAttribute('data-changes-url');
            if (!url) {
                return;
            }

            fetch(url, { headers: { 'Accept': 'application/json' } })
                .then(function (response) { return response.json(); })
                .then(function (data) {
                    if (data.success && data.data) {
                        const contentDiv = document.getElementById('changesContent');
                        renderChangesTable(contentDiv, data.data);
                        const modalEl = document.getElementById('changesModal');
                        if (modalEl && window.bootstrap) {
                            new bootstrap.Modal(modalEl).show();
                        }
                    }
                })
                .catch(function () {
                    if (typeof showNotification === 'function') {
                        showNotification('Gagal memuat detail perubahan', 'danger');
                    }
                });
        });
    });

    document.querySelectorAll('.js-audit-export').forEach(function (link) {
        link.addEventListener('click', function (event) {
            event.preventDefault();
            const exportUrl = link.getAttribute('data-export-url') || link.getAttribute('href');
            if (!exportUrl) {
                return;
            }

            fetch(exportUrl, { headers: { 'Accept': 'application/json' } })
                .then(function (response) { return response.json(); })
                .then(function (data) {
                    if (data.success && data.data && data.data.download_url) {
                        window.location.href = data.data.download_url;
                    } else if (typeof showNotification === 'function') {
                        showNotification(data.message || 'Gagal mengekspor log audit.', 'danger');
                    }
                })
                .catch(function () {
                    if (typeof showNotification === 'function') {
                        showNotification('Terjadi kesalahan saat mengekspor log audit.', 'danger');
                    }
                });
        });
    });
});
</script>
@endpush
