@extends('layouts.modern')

@section('title', 'Edit Data Kinerja')

@section('page-title', 'Edit Data Kinerja')

@section('content')
<div class="container py-4">
    <!-- Page Header -->
    <div class="page-header">
        <div class="page-header-layout">
            <div>
                <a href="{{ route('sakip.data-collection.index') }}" class="btn btn-outline-secondary btn-sm mb-2">
                    <i class="fas fa-arrow-left"></i>
                    <span class="ms-1">Kembali</span>
                </a>
                <h1 class="page-header-title">Edit Data Kinerja</h1>
                <p class="page-header-subtitle">Perbarui data kinerja yang sudah ada</p>
            </div>
        </div>
    </div>

    <!-- Alert Section -->
    <div id="formAlert" class="d-none mb-3"></div>

    @if(! empty($savedErrors))
    <div id="savedErrors" class="alert alert-warning mb-3" role="alert">
        <div class="fw-bold">Hasil validasi tersimpan dari penyimpanan terakhir</div>
        <ul class="mb-0 mt-1">
            @foreach($savedErrors as $savedError)
                <li>{{ $savedError }}</li>
            @endforeach
        </ul>
    </div>
    @endif

    @php
        $record = $data ?? $performanceData;
        $recordInstansiName = $record->instansi?->nama_instansi ?? $indicator?->instansi?->nama_instansi ?? '-';
        $referenceTarget = $target?->target_value ?? '';
        $selectedMethod = old('collection_method', $record->collection_method ?? $indicator?->collection_method ?? '');
    @endphp

    <!-- Form Card -->
    <div class="card">
        <div class="card-body">
            <form action="{{ route('sakip.data-collection.update', $record) }}" method="POST" enctype="multipart/form-data" id="dataCollectionForm" data-show-url="{{ route('sakip.data-collection.show', $record) }}">
                @csrf
                @method('PUT')
                {{-- Multipart marker: an emptied retained list still encodes "remove all" (spec 4.6). --}}
                <input type="hidden" name="existing_files_present" value="1">

                <!-- Section: Informasi Dasar -->
                <div class="form-section mb-4">
                    <div class="form-section-header">
                        <i class="fas fa-info-circle"></i>
                        <span>Informasi Dasar</span>
                    </div>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="form-group mb-3">
                                <label for="indicator_id" class="form-label">Indikator Kinerja</label>
                                <select id="indicator_id" class="form-select" disabled>
                                    <option value="{{ $record->performance_indicator_id }}">{{ $indicator?->code }} - {{ $indicator?->name ?? '-' }}</option>
                                </select>
                                <div class="form-text">Indikator tidak dapat diubah setelah data dibuat</div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group mb-3">
                                <label for="instansi_id" class="form-label">Instansi</label>
                                <select id="instansi_id" class="form-select" disabled>
                                    <option value="{{ $record->instansi_id }}">{{ $recordInstansiName }}</option>
                                </select>
                                <div class="form-text">Instansi tidak dapat diubah setelah data dibuat</div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group mb-3">
                                <label for="year" class="form-label">Tahun</label>
                                <input type="text" id="year" class="form-control" value="{{ $currentYear ?? \Carbon\Carbon::parse($record->period)->year }}" readonly>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group mb-3">
                                <label for="period" class="form-label">Periode</label>
                                <input type="text" id="period" class="form-control" value="{{ $record->period }}" readonly>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Section: Data Kinerja -->
                <div class="form-section mb-4">
                    <div class="form-section-header">
                        <i class="fas fa-chart-bar"></i>
                        <span>Data Kinerja</span>
                    </div>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="form-group mb-3">
                                <label for="actual_value" class="form-label">Nilai Capaian <span class="text-danger">*</span></label>
                                <input type="number" name="actual_value" id="actual_value" step="0.01" value="{{ old('actual_value', $record->actual_value) }}" required class="form-control @error('actual_value') is-invalid @enderror" placeholder="Masukkan nilai capaian">
                                @error('actual_value')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group mb-3">
                                <label for="target_reference" class="form-label">Target Tahunan (Referensi)</label>
                                <input type="number" id="target_reference" step="0.01" value="{{ $referenceTarget }}" readonly class="form-control" placeholder="Target indikator pada tahun berjalan">
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group mb-3">
                                <div class="stat-label mb-1">Pencapaian</div>
                                <p class="stat-value {{ ($achievement ?? 0) >= 100 ? 'text-success' : 'text-danger' }}">{{ $achievement !== null ? number_format($achievement, 1).'%' : '-' }}</p>
                                <div class="form-text">Dihitung terhadap target tahunan resmi indikator</div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group mb-3">
                                <label for="data_source" class="form-label">Sumber Data</label>
                                <input type="text" name="data_source" id="data_source" value="{{ old('data_source', $record->data_source ?? $indicator?->data_source ?? '') }}" class="form-control @error('data_source') is-invalid @enderror" placeholder="Contoh: Sistem Informasi, Laporan">
                                @error('data_source')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group mb-3">
                                <label for="collection_method" class="form-label">Metode Pengumpulan</label>
                                <select name="collection_method" id="collection_method" class="form-select @error('collection_method') is-invalid @enderror">
                                    <option value="">Pilih Metode</option>
                                    <option value="manual" {{ $selectedMethod == 'manual' ? 'selected' : '' }}>Manual</option>
                                    <option value="automated" {{ $selectedMethod == 'automated' ? 'selected' : '' }}>Otomatis</option>
                                    <option value="survey" {{ $selectedMethod == 'survey' ? 'selected' : '' }}>Survei</option>
                                    <option value="interview" {{ $selectedMethod == 'interview' ? 'selected' : '' }}>Wawancara</option>
                                    <option value="observation" {{ $selectedMethod == 'observation' ? 'selected' : '' }}>Observasi</option>
                                    <option value="document_review" {{ $selectedMethod == 'document_review' ? 'selected' : '' }}>Telaah Dokumen</option>
                                </select>
                                @error('collection_method')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group mb-3">
                                <label for="collected_at" class="form-label">Tanggal Pengumpulan</label>
                                <input type="date" name="collected_at" id="collected_at" value="{{ old('collected_at', $record->collected_at?->format('Y-m-d')) }}" class="form-control @error('collected_at') is-invalid @enderror">
                                @error('collected_at')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>
                        <div class="col-12">
                            <div class="form-group mb-0">
                                <label for="notes" class="form-label">Catatan</label>
                                <textarea name="notes" id="notes" rows="3" class="form-control @error('notes') is-invalid @enderror" placeholder="Tambahkan catatan atau keterangan tambahan">{{ old('notes', $record->notes) }}</textarea>
                                @error('notes')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Section: Dokumen Bukti -->
                <div class="form-section mb-4">
                    <div class="form-section-header">
                        <i class="fas fa-file-upload"></i>
                        <span>Dokumen Bukti</span>
                    </div>

                    <!-- Existing Evidence -->
                    @if($record->evidenceDocuments->count() > 0)
                    <div class="mb-3">
                        <h6 class="form-label">Dokumen yang sudah diunggah:</h6>
                        <div class="row">
                            @foreach($record->evidenceDocuments as $evidence)
                            <div class="col-md-6 col-lg-4 mb-2">
                                <div class="card mb-0">
                                    <div class="card-body py-2 px-3 d-flex justify-content-between align-items-center">
                                        <div class="d-flex align-items-center">
                                            <i class="fas fa-file-alt text-muted me-2"></i>
                                            <div>
                                                <div class="small fw-bold">{{ $evidence->file_name }}</div>
                                                <small class="text-muted">{{ number_format(($evidence->file_size ?? 0) / 1024, 2) }} KB</small>
                                            </div>
                                        </div>
                                        @if($canRemoveEvidence)
                                        <div class="form-check mb-0">
                                            <input class="form-check-input" type="checkbox" name="existing_files[]" value="{{ $evidence->id }}" id="keep_{{ $evidence->id }}" checked>
                                            <label class="form-check-label small" for="keep_{{ $evidence->id }}">Dipertahankan</label>
                                        </div>
                                        @else
                                        {{-- Collectors keep every old attachment: a hidden retained UUID they cannot untick (spec 4.6). --}}
                                        <input type="hidden" name="existing_files[]" value="{{ $evidence->id }}">
                                        @endif
                                    </div>
                                </div>
                            </div>
                            @endforeach
                        </div>
                    </div>
                    @endif

                    <!-- File Upload -->
                    <label class="form-label">Unggah Dokumen Bukti Tambahan</label>
                    <div class="upload-area" id="uploadArea">
                        <input type="file" name="evidence_files[]" id="evidence_files" multiple class="d-none" accept=".pdf,.doc,.docx,.xls,.xlsx,.jpg,.jpeg,.png">
                        <div class="upload-area-content">
                            <i class="fas fa-cloud-upload-alt upload-icon"></i>
                            <p class="upload-text">Drag & drop file di sini atau</p>
                            <label for="evidence_files" class="btn btn-outline-primary btn-sm mb-0">
                                <i class="fas fa-folder-open"></i>
                                <span class="ms-1">Pilih File</span>
                            </label>
                            <p class="upload-hint">PDF, Excel, Word, Gambar (Maks. 10MB per file)</p>
                        </div>
                    </div>

                    <!-- File List Preview -->
                    <div id="fileList" class="mt-3"></div>
                </div>

                <!-- Form Actions -->
                <div class="form-actions">
                    <a href="{{ route('sakip.data-collection.show', $record) }}" class="btn btn-outline-secondary">
                        <i class="fas fa-times"></i>
                        <span class="ms-1">Batal</span>
                    </a>
                    <div class="btn-group">
                        <button type="submit" name="intent" value="save_draft" class="btn btn-secondary">
                            <i class="fas fa-save"></i>
                            <span class="ms-1">Simpan Draft</span>
                        </button>
                        <button type="submit" name="intent" value="submit" class="btn btn-primary">
                            <i class="fas fa-paper-plane"></i>
                            <span class="ms-1">Kirim Validasi</span>
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

@push('scripts')
<script nonce="{{ app()->bound('csp-nonce') ? app('csp-nonce') : '' }}">
    // Get file icon based on extension
    function getFileIcon(filename) {
        const ext = filename.split('.').pop().toLowerCase();
        const icons = {
            'pdf': 'fas fa-file-pdf text-danger',
            'xlsx': 'fas fa-file-excel text-success',
            'xls': 'fas fa-file-excel text-success',
            'docx': 'fas fa-file-word text-primary',
            'doc': 'fas fa-file-word text-primary',
            'jpg': 'fas fa-file-image text-info',
            'jpeg': 'fas fa-file-image text-info',
            'png': 'fas fa-file-image text-info'
        };
        return icons[ext] || 'fas fa-file text-muted';
    }

    // Create file list item using DOM methods
    function createFileListItem(fileName, fileSize) {
        const item = document.createElement('div');
        item.className = 'list-group-item';

        const dFlex = document.createElement('div');
        dFlex.className = 'd-flex align-items-center';

        const icon = document.createElement('i');
        icon.className = getFileIcon(fileName) + ' me-2 text-muted';

        const contentDiv = document.createElement('div');
        contentDiv.className = 'flex-grow-1';

        const nameDiv = document.createElement('div');
        nameDiv.className = 'fw-bold';
        nameDiv.textContent = fileName;

        const sizeSmall = document.createElement('small');
        sizeSmall.className = 'text-muted';
        sizeSmall.textContent = fileSize + ' MB';

        const badge = document.createElement('span');
        badge.className = 'badge badge-success';
        badge.textContent = 'Baru';

        contentDiv.appendChild(nameDiv);
        contentDiv.appendChild(sizeSmall);

        dFlex.appendChild(icon);
        dFlex.appendChild(contentDiv);
        dFlex.appendChild(badge);

        item.appendChild(dFlex);
        return item;
    }

    // File upload preview
    document.getElementById('evidence_files').addEventListener('change', function() {
        const files = this.files;
        const fileList = document.getElementById('fileList');

        // Clear existing content using DOM methods
        while (fileList.firstChild) {
            fileList.removeChild(fileList.firstChild);
        }

        if (files.length > 0) {
            const listGroup = document.createElement('div');
            listGroup.className = 'list-group';

            for (let i = 0; i < files.length; i++) {
                const fileSize = (files[i].size / 1024 / 1024).toFixed(2);
                const listItem = createFileListItem(files[i].name, fileSize);
                listGroup.appendChild(listItem);
            }

            fileList.appendChild(listGroup);
        }
    });

    // Drag and drop functionality
    const uploadArea = document.getElementById('uploadArea');

    ['dragenter', 'dragover', 'dragleave', 'drop'].forEach(eventName => {
        uploadArea.addEventListener(eventName, preventDefaults, false);
    });

    function preventDefaults(e) {
        e.preventDefault();
        e.stopPropagation();
    }

    ['dragenter', 'dragover'].forEach(eventName => {
        uploadArea.addEventListener(eventName, function() {
            uploadArea.classList.add('dragover');
        }, false);
    });

    ['dragleave', 'drop'].forEach(eventName => {
        uploadArea.addEventListener(eventName, function() {
            uploadArea.classList.remove('dragover');
        }, false);
    });

    uploadArea.addEventListener('drop', function(e) {
        const files = e.dataTransfer.files;
        document.getElementById('evidence_files').files = files;
        document.getElementById('evidence_files').dispatchEvent(new Event('change'));
    });

    const form = document.getElementById('dataCollectionForm');
    const formAlert = document.getElementById('formAlert');
    let submittedIntent = '';

    form.querySelectorAll('button[type="submit"][name="intent"]').forEach((btn) => {
        btn.addEventListener('click', function() {
            submittedIntent = this.value;
        });
    });

    function showFormAlert(message, messages = [], kind = 'alert-danger', detailLink = null) {
        while (formAlert.firstChild) {
            formAlert.removeChild(formAlert.firstChild);
        }
        formAlert.className = 'alert ' + kind + ' mb-3';
        formAlert.setAttribute('role', 'alert');

        const title = document.createElement('div');
        title.className = 'fw-bold';
        title.textContent = message;
        formAlert.appendChild(title);

        if (messages.length > 0) {
            const list = document.createElement('ul');
            list.className = 'mb-0 mt-1';
            messages.forEach((msg) => {
                const li = document.createElement('li');
                li.textContent = msg;
                list.appendChild(li);
            });
            formAlert.appendChild(list);
        }

        if (detailLink) {
            const link = document.createElement('a');
            link.href = detailLink;
            link.className = 'alert-link';
            link.textContent = 'Lihat detail data';
            formAlert.appendChild(link);
        }
    }

    const submitButtons = Array.from(form.querySelectorAll('button[type="submit"]'));

    form.addEventListener('submit', async function(e) {
        e.preventDefault();
        // FormData does not reliably carry the pressed button, so the intent is
        // taken from the submitter; an Enter-key submission falls back to the draft.
        const intent = submittedIntent || (e.submitter && e.submitter.value) || 'save_draft';
        const formData = new FormData(form);
        formData.set('intent', intent);

        submitButtons.forEach((btn) => { btn.disabled = true; });

        try {
            const response = await fetch(form.getAttribute('action'), {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: formData
            });
            // A 419 or 413 answer is an HTML page, not the JSON contract.
            const payload = (response.headers.get('Content-Type') || '').includes('json')
                ? await response.json()
                : {};

            if (response.ok && payload.success) {
                const status = response.headers.get('X-Performance-Data-Status');
                const cleanup = response.headers.get('X-Evidence-Cleanup');
                if (status === 'submitted') {
                    window.location.href = (payload.data && payload.data.redirect) || form.dataset.showUrl;
                    return;
                }
                const savedErrors = (payload.data && Array.isArray(payload.data.validation_errors))
                    ? payload.data.validation_errors.slice()
                    : [];
                if (cleanup === 'pending') {
                    savedErrors.push('Penghapusan berkas bukti belum selesai dan akan dicoba ulang secara terkendali.');
                }
                showFormAlert(
                    intent === 'submit'
                        ? 'Perubahan disimpan sebagai draf. Pengiriman validasi menunggu hasil validasi yang bersih.'
                        : 'Draf berhasil disimpan.',
                    savedErrors,
                    'alert-success'
                );
                return;
            }

            const errorMessages = [];
            if (payload.errors) {
                Object.values(payload.errors).forEach((items) => {
                    if (Array.isArray(items)) {
                        items.forEach((msg) => errorMessages.push(msg));
                    }
                });
            }
            // A 403 offers the read-only detail; a 500 message is shown, never replayed.
            showFormAlert(
                payload.message || 'Terjadi kesalahan saat memperbarui data kinerja.',
                errorMessages,
                response.status === 403 ? 'alert-warning' : 'alert-danger',
                response.status === 403 ? form.dataset.showUrl : null
            );
        } catch (err) {
            showFormAlert('Terjadi kesalahan jaringan saat memperbarui data kinerja.');
        } finally {
            submitButtons.forEach((btn) => { btn.disabled = false; });
        }
    });
</script>
@endpush
@endsection
