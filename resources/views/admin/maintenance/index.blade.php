@extends('layouts.modern')

@section('title', 'Pemeliharaan Sistem')

@section('page-title', 'Pemeliharaan Sistem')

@push('head')
<meta name="csrf-token" content="{{ csrf_token() }}">
@endpush

@section('content')
<div class="container py-4">
    <!-- Page Header -->
    <div class="page-header">
        <div class="page-header-layout">
            <div>
                <a href="{{ route('admin.settings.index') }}" class="btn btn-outline-secondary btn-sm mb-2">
                    <i class="fas fa-arrow-left"></i>
                    <span class="ms-1">Kembali ke Pengaturan</span>
                </a>
                <h1 class="page-header-title">Pemeliharaan Sistem</h1>
                <p class="page-header-subtitle">Kelola cache, optimasi aplikasi, kesehatan sistem, dan backup database</p>
            </div>
        </div>
    </div>

    <!-- Live Status Alert -->
    <div id="maintenanceStatusAlert" class="alert d-none mb-4" role="alert"></div>

    <!-- Maintenance Actions -->
    <div class="row g-3 mb-4">
        <div class="col-md-3">
            <div class="card h-100">
                <div class="card-body d-flex flex-column justify-content-between">
                    <div>
                        <h6 class="card-title"><i class="fas fa-broom me-2 text-primary"></i>Cache Aplikasi</h6>
                        <p class="text-muted small">Bersihkan cache konfigurasi, route, view, dan aplikasi.</p>
                    </div>
                    <button type="button"
                        class="btn btn-outline-primary btn-sm js-maintenance-action"
                        data-action-url="{{ route('admin.maintenance.clear-cache') }}"
                        data-method="POST">
                        <i class="fas fa-eraser me-1"></i>Bersihkan Cache
                    </button>
                </div>
            </div>
        </div>

        <div class="col-md-3">
            <div class="card h-100">
                <div class="card-body d-flex flex-column justify-content-between">
                    <div>
                        <h6 class="card-title"><i class="fas fa-bolt me-2 text-warning"></i>Optimasi Aplikasi</h6>
                        <p class="text-muted small">Bangun ulang cache konfigurasi, route, dan template Blade.</p>
                    </div>
                    <button type="button"
                        class="btn btn-outline-warning btn-sm js-maintenance-action"
                        data-action-url="{{ route('admin.maintenance.optimize') }}"
                        data-method="POST">
                        <i class="fas fa-rocket me-1"></i>Optimasi Aplikasi
                    </button>
                </div>
            </div>
        </div>

        <div class="col-md-3">
            <div class="card h-100">
                <div class="card-body d-flex flex-column justify-content-between">
                    <div>
                        <h6 class="card-title"><i class="fas fa-database me-2 text-success"></i>Backup Database</h6>
                        <p class="text-muted small">Buat arsip cadangan database terbaru ke penyimpanan lokal.</p>
                    </div>
                    <button type="button"
                        class="btn btn-primary btn-sm js-maintenance-action"
                        data-action-url="{{ route('admin.maintenance.backup') }}"
                        data-method="POST"
                        data-reload="1">
                        <i class="fas fa-save me-1"></i>Buat Backup Database
                    </button>
                </div>
            </div>
        </div>

        <div class="col-md-3">
            <div class="card h-100">
                <div class="card-body d-flex flex-column justify-content-between">
                    <div>
                        <h6 class="card-title"><i class="fas fa-heartbeat me-2 text-danger"></i>Kesehatan Sistem</h6>
                        <p class="text-muted small">Periksa status disk, koneksi database, cache, dan antrean.</p>
                    </div>
                    <button type="button"
                        id="healthCheckBtn"
                        class="btn btn-outline-secondary btn-sm"
                        data-health-url="{{ route('admin.maintenance.health') }}">
                        <i class="fas fa-stethoscope me-1"></i>Cek Kesehatan Sistem
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Health Check Panel -->
    <div id="healthCheckPanel" class="card mb-4 d-none">
        <div class="card-header">
            <h6 class="card-title mb-0"><i class="fas fa-server me-2"></i>Ringkasan Kesehatan Sistem</h6>
        </div>
        <div class="card-body">
            <div class="row g-3">
                <div class="col-md-3">
                    <div class="border rounded p-3">
                        <div class="text-muted small">Disk</div>
                        <div class="fw-bold" id="healthDiskValue">-</div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="border rounded p-3">
                        <div class="text-muted small">Database</div>
                        <div class="fw-bold" id="healthDatabaseValue">-</div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="border rounded p-3">
                        <div class="text-muted small">Cache Driver</div>
                        <div class="fw-bold" id="healthCacheValue">-</div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="border rounded p-3">
                        <div class="text-muted small">Queue Driver</div>
                        <div class="fw-bold" id="healthQueueValue">-</div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Backup List Card -->
    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h6 class="card-title mb-0"><i class="fas fa-archive me-2"></i>Daftar File Backup</h6>
            <span class="text-muted small">{{ count($backups ?? []) }} file</span>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Nama File</th>
                            <th>Ukuran</th>
                            <th>Dibuat Pada</th>
                            <th class="text-end">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse(($backups ?? []) as $backup)
                        <tr>
                            <td class="fw-bold">{{ $backup['filename'] }}</td>
                            <td>{{ $backup['size'] }}</td>
                            <td>{{ $backup['created_at'] }}</td>
                            <td class="text-end">
                                <div class="btn-group btn-group-sm">
                                    <a href="{{ route('admin.maintenance.backup.download', ['filename' => $backup['filename']]) }}"
                                       class="btn btn-outline-primary">
                                        <i class="fas fa-download me-1"></i>Unduh
                                    </a>
                                    <button type="button"
                                        class="btn btn-outline-danger js-delete-backup"
                                        data-delete-url="{{ route('admin.maintenance.backup.delete', ['filename' => $backup['filename']]) }}">
                                        <i class="fas fa-trash me-1"></i>Hapus
                                    </button>
                                </div>
                            </td>
                        </tr>
                        @empty
                        <tr>
                            <td colspan="4" class="text-center py-4">
                                <div class="empty-state">
                                    <i class="fas fa-database text-muted"></i>
                                    <p class="mb-0">Belum ada file backup</p>
                                    <small class="text-muted">Klik Buat Backup Database untuk membuat cadangan baru.</small>
                                </div>
                            </td>
                        </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script nonce="{{ app()->bound('csp-nonce') ? app('csp-nonce') : '' }}">
document.addEventListener('DOMContentLoaded', function () {
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    const statusAlert = document.getElementById('maintenanceStatusAlert');
    const healthPanel = document.getElementById('healthCheckPanel');

    function showStatus(message, isSuccess) {
        if (!statusAlert) {
            return;
        }
        statusAlert.className = 'alert mb-4 ' + (isSuccess ? 'alert-success' : 'alert-danger');
        statusAlert.textContent = message;
        statusAlert.classList.remove('d-none');
    }

    document.querySelectorAll('.js-maintenance-action').forEach(function (button) {
        button.addEventListener('click', function () {
            const url = button.getAttribute('data-action-url');
            const method = button.getAttribute('data-method') || 'POST';
            const shouldReload = button.getAttribute('data-reload') === '1';
            if (!url) {
                return;
            }

            fetch(url, {
                method: method,
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                }
            })
            .then(function (response) { return response.json(); })
            .then(function (payload) {
                showStatus(payload.message || 'Operasi selesai.', Boolean(payload.success));
                if (payload.success && shouldReload) {
                    setTimeout(function () { location.reload(); }, 800);
                }
            })
            .catch(function () {
                showStatus('Terjadi kesalahan saat menjalankan operasi pemeliharaan.', false);
            });
        });
    });

    const healthBtn = document.getElementById('healthCheckBtn');
    if (healthBtn) {
        healthBtn.addEventListener('click', function () {
            const url = healthBtn.getAttribute('data-health-url');
            if (!url) {
                return;
            }

            fetch(url, { headers: { 'Accept': 'application/json' } })
                .then(function (response) { return response.json(); })
                .then(function (payload) {
                    if (payload.success && payload.health && healthPanel) {
                        const disk = payload.health.disk || {};
                        const db = payload.health.database || {};
                        const cache = payload.health.cache || {};
                        const queue = payload.health.queue || {};

                        document.getElementById('healthDiskValue').textContent = (disk.used || '-') + ' / ' + (disk.total || '-') + ' (' + (disk.percentage ?? '-') + '%)';
                        document.getElementById('healthDatabaseValue').textContent = (db.status || '-') + ' - ' + (db.message || '');
                        document.getElementById('healthCacheValue').textContent = (cache.driver || '-') + ' (' + (cache.status || '-') + ')';
                        document.getElementById('healthQueueValue').textContent = (queue.driver || '-') + ' (' + (queue.status || '-') + ')';
                        healthPanel.classList.remove('d-none');
                        showStatus('Pemeriksaan kesehatan sistem selesai.', true);
                    } else {
                        showStatus('Gagal memeriksa kesehatan sistem.', false);
                    }
                })
                .catch(function () {
                    showStatus('Gagal menghubungi endpoint kesehatan sistem.', false);
                });
        });
    }

    document.querySelectorAll('.js-delete-backup').forEach(function (button) {
        button.addEventListener('click', function () {
            const url = button.getAttribute('data-delete-url');
            if (!url || !confirm('Apakah Anda yakin ingin menghapus file backup ini?')) {
                return;
            }

            fetch(url, {
                method: 'DELETE',
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                }
            })
            .then(function (response) { return response.json(); })
            .then(function (payload) {
                showStatus(payload.message || 'Operasi selesai.', Boolean(payload.success));
                if (payload.success) {
                    button.closest('tr')?.remove();
                }
            })
            .catch(function () {
                showStatus('Gagal menghapus file backup.', false);
            });
        });
    });
});
</script>
@endpush
@endsection
