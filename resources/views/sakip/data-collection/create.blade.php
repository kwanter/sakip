@extends('layouts.modern')

@section('title', 'Input Data Kinerja')

@section('page-title', 'Input Data Kinerja')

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
                <h1 class="page-header-title">{{ isset($performanceData) ? 'Edit Data Kinerja' : 'Input Data Kinerja' }}</h1>
                <p class="page-header-subtitle">{{ isset($performanceData) ? 'Perbarui data kinerja yang sudah ada' : 'Masukkan data kinerja untuk periode yang ditentukan' }}</p>
            </div>
        </div>
    </div>

    <!-- Alert Section -->
    <div id="formAlert" class="d-none mb-3"></div>

    @php
        $currentIndicatorId = old('indicator_id', $selectedIndicator?->id ?? $performanceData->performance_indicator_id ?? '');
        $currentInstansiId = old('instansi_id', $selectedIndicator?->instansi_id ?? $performanceData->instansi_id ?? auth()->user()?->instansi_id ?? '');
        $selectedTargetValue = $targets->first()?->target_value ?? $selectedIndicator?->targets?->first()?->target_value ?? '';
    @endphp

    <!-- Form Card -->
    <div class="card">
        <div class="card-body">
            <form method="POST" action="{{ isset($performanceData) ? route('sakip.data-collection.update', $performanceData) : route('sakip.data-collection.store') }}" enctype="multipart/form-data" id="dataCollectionForm">
                @csrf
                @if(isset($performanceData))
                    @method('PUT')
                @endif

                <!-- Section: Informasi Dasar -->
                <div class="form-section mb-4">
                    <div class="form-section-header">
                        <i class="fas fa-info-circle"></i>
                        <span>Informasi Dasar</span>
                    </div>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="form-group mb-3">
                                <label for="instansi_id" class="form-label">Instansi <span class="text-danger">*</span></label>
                                <select id="instansi_id" name="instansi_id" required class="form-select @error('instansi_id') is-invalid @enderror">
                                    <option value="">Pilih Instansi</option>
                                    @if(isset($instansis))
                                        @foreach($instansis as $instansi)
                                            <option value="{{ $instansi->id }}"
                                                {{ $currentInstansiId == $instansi->id ? 'selected' : '' }}>
                                                {{ $instansi->nama_instansi }}
                                            </option>
                                        @endforeach
                                    @endif
                                </select>
                                @error('instansi_id')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group mb-3">
                                <label for="indicator_id" class="form-label">Indikator Kinerja <span class="text-danger">*</span></label>
                                <select id="indicator_id" name="indicator_id" required class="form-select @error('indicator_id') is-invalid @enderror">
                                    <option value="">Pilih Indikator</option>
                                    @foreach($indicators as $ind)
                                        @php
                                            $indTarget = $ind->targets->firstWhere('year', $currentYear ?? date('Y'))?->target_value
                                                ?? $ind->targets->first()?->target_value
                                                ?? '';
                                        @endphp
                                        <option value="{{ $ind->id }}"
                                            data-instansi-id="{{ $ind->instansi_id }}"
                                            data-unit="{{ $ind->measurement_unit }}"
                                            data-category="{{ $ind->category }}"
                                            data-frequency="{{ $ind->frequency }}"
                                            data-description="{{ $ind->description }}"
                                            data-source="{{ $ind->data_source }}"
                                            data-collection-method="{{ $ind->collection_method }}"
                                            data-target="{{ $indTarget }}"
                                            {{ $currentIndicatorId == $ind->id ? 'selected' : '' }}>
                                            {{ $ind->code }} - {{ $ind->name }}
                                        </option>
                                    @endforeach
                                </select>
                                @error('indicator_id')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group mb-3">
                                <label for="year" class="form-label">Tahun <span class="text-danger">*</span></label>
                                <select id="year" name="year" required class="form-select @error('year') is-invalid @enderror">
                                    <option value="">Pilih Tahun</option>
                                    @for($y = date('Y') - 2; $y <= date('Y') + 1; $y++)
                                        <option value="{{ $y }}"
                                            {{ old('year', $currentYear ?? date('Y')) == $y ? 'selected' : '' }}>
                                            {{ $y }}
                                        </option>
                                    @endfor
                                </select>
                                @error('year')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group mb-3">
                                <label for="period" class="form-label">Periode <span class="text-danger">*</span></label>
                                <select id="period" name="period" required class="form-select @error('period') is-invalid @enderror">
                                    <option value="">Pilih Periode</option>
                                    @foreach($availablePeriods ?? [] as $periodItem)
                                        @php
                                            $periodVal = $periodItem->format('Y-m-d');
                                        @endphp
                                        <option value="{{ $periodVal }}" {{ old('period') == $periodVal ? 'selected' : '' }}>
                                            {{ $periodItem->translatedFormat('F Y') }}
                                        </option>
                                    @endforeach
                                </select>
                                @error('period')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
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
                                <input type="number" step="0.01" id="actual_value" name="actual_value" required
                                    value="{{ old('actual_value', $performanceData->actual_value ?? '') }}"
                                    class="form-control @error('actual_value') is-invalid @enderror"
                                    placeholder="Masukkan nilai capaian">
                                @error('actual_value')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group mb-3">
                                <label for="target_value" class="form-label">Target Tahunan (Referensi)</label>
                                <input type="number" step="0.01" id="target_value" readonly
                                    value="{{ $selectedTargetValue }}"
                                    class="form-control"
                                    placeholder="Mengikuti target indikator pada tahun berjalan">
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group mb-3">
                                <label for="data_source" class="form-label">Sumber Data</label>
                                <input type="text" id="data_source" name="data_source"
                                    value="{{ old('data_source', $selectedIndicator?->data_source ?? $performanceData->data_source ?? '') }}"
                                    class="form-control @error('data_source') is-invalid @enderror"
                                    placeholder="Contoh: Sistem Informasi, Laporan, Survey">
                                @error('data_source')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group mb-3">
                                <label for="collection_method" class="form-label">Metode Pengumpulan</label>
                                @php
                                    $selectedMethod = old('collection_method', $selectedIndicator?->collection_method ?? $performanceData->collection_method ?? '');
                                @endphp
                                <select id="collection_method" name="collection_method" class="form-select @error('collection_method') is-invalid @enderror">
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
                        <div class="col-12">
                            <div class="form-group mb-0">
                                <label for="notes" class="form-label">Catatan</label>
                                <textarea id="notes" name="notes" rows="3"
                                    class="form-control @error('notes') is-invalid @enderror"
                                    placeholder="Tambahkan catatan atau keterangan tambahan">{{ old('notes', $performanceData->notes ?? '') }}</textarea>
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
                    <div class="upload-area" id="uploadArea">
                        <input type="file" id="evidence_files" name="evidence_files[]" multiple
                            accept=".pdf,.xlsx,.xls,.doc,.docx,.jpg,.jpeg,.png" class="d-none">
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

                    <!-- Existing Evidence Documents -->
                    @if(isset($performanceData) && $performanceData->evidenceDocuments->count() > 0)
                    <div class="mt-3">
                        <h6 class="form-label">Dokumen Bukti Saat Ini:</h6>
                        <div class="list-group">
                            @foreach($performanceData->evidenceDocuments as $document)
                            <div class="list-group-item d-flex justify-content-between align-items-center">
                                <div>
                                    <i class="fas fa-file-alt text-muted me-2"></i>
                                    <span>{{ $document->file_name }}</span>
                                </div>
                                <div>
                                    <a href="{{ route('sakip.evidence.download', $document) }}" target="_blank" class="btn btn-sm btn-outline-primary me-1">
                                        <i class="fas fa-eye"></i>
                                    </a>
                                    <button type="button" data-remove-evidence="{{ $document->id }}" class="btn btn-sm btn-outline-danger">
                                        <i class="fas fa-trash"></i>
                                    </button>
                                </div>
                            </div>
                            @endforeach
                        </div>
                    </div>
                    @endif
                </div>

                <!-- Form Actions -->
                <div class="form-actions">
                    <a href="{{ route('sakip.data-collection.index') }}" class="btn btn-outline-secondary">
                        <i class="fas fa-times"></i>
                        <span class="ms-1">Batal</span>
                    </a>
                    <div class="btn-group">
                        <button type="submit" name="action" value="draft" class="btn btn-secondary">
                            <i class="fas fa-save"></i>
                            <span class="ms-1">Simpan Draft</span>
                        </button>
                        <button type="submit" name="action" value="submit" class="btn btn-primary">
                            <i class="fas fa-paper-plane"></i>
                            <span class="ms-1">Ajukan Validasi</span>
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <!-- Indicator Preview Card -->
    <div class="card mt-4" id="indicatorPreview" style="display: none;">
        <div class="card-body">
            <h5 class="card-title">
                <i class="fas fa-eye me-2 text-primary"></i>
                Preview Indikator
            </h5>
            <div class="row">
                <div class="col-md-6">
                    <small class="text-muted">Kode Indikator</small>
                    <p id="previewCode" class="mb-3 fw-bold"></p>
                </div>
                <div class="col-md-6">
                    <small class="text-muted">Satuan Pengukuran</small>
                    <p id="previewUnit" class="mb-3 fw-bold"></p>
                </div>
                <div class="col-md-6">
                    <small class="text-muted">Kategori</small>
                    <p id="previewCategory" class="mb-3"><span class="badge badge-primary"></span></p>
                </div>
                <div class="col-md-6">
                    <small class="text-muted">Frekuensi</small>
                    <p id="previewFrequency" class="mb-3"></p>
                </div>
                <div class="col-12">
                    <small class="text-muted">Deskripsi</small>
                    <p id="previewDescription" class="mb-0"></p>
                </div>
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script nonce="{{ app()->bound('csp-nonce') ? app('csp-nonce') : '' }}">
    const indicatorSelect = document.getElementById('indicator_id');
    const instansiSelect = document.getElementById('instansi_id');
    const yearSelect = document.getElementById('year');
    const periodSelect = document.getElementById('period');
    const form = document.getElementById('dataCollectionForm');
    const formAlert = document.getElementById('formAlert');
    const dataSourceInput = document.getElementById('data_source');
    const methodSelect = document.getElementById('collection_method');
    let submittedAction = 'draft';

    if (dataSourceInput) {
        dataSourceInput.addEventListener('input', function() {
            this.dataset.userEdited = 'true';
        });
    }

    if (methodSelect) {
        methodSelect.addEventListener('change', function() {
            this.dataset.userEdited = 'true';
        });
    }

    const monthNames = [
        'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
        'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'
    ];

    function buildPeriodOptions() {
        const selectedOption = indicatorSelect.options[indicatorSelect.selectedIndex];
        const frequency = selectedOption && selectedOption.value ? (selectedOption.dataset.frequency || 'monthly') : 'monthly';
        const year = yearSelect.value || String(new Date().getFullYear());
        const currentValue = periodSelect.value;

        periodSelect.innerHTML = '<option value="">Pilih Periode</option>';

        let definitions = [];
        if (frequency === 'quarterly') {
            definitions = [
                { month: '01', label: 'Triwulan I (' + year + '-01)' },
                { month: '04', label: 'Triwulan II (' + year + '-04)' },
                { month: '07', label: 'Triwulan III (' + year + '-07)' },
                { month: '10', label: 'Triwulan IV (' + year + '-10)' },
            ];
        } else if (frequency === 'semester') {
            definitions = [
                { month: '01', label: 'Semester I (' + year + '-01)' },
                { month: '07', label: 'Semester II (' + year + '-07)' },
            ];
        } else if (frequency === 'annual') {
            definitions = [
                { month: '01', label: 'Tahunan (' + year + ')' },
            ];
        } else {
            for (let m = 1; m <= 12; m++) {
                const mm = String(m).padStart(2, '0');
                definitions.push({ month: mm, label: monthNames[m - 1] + ' ' + year });
            }
        }

        definitions.forEach((item) => {
            const opt = document.createElement('option');
            opt.value = year + '-' + item.month + '-01';
            opt.textContent = item.label;
            if (currentValue === opt.value) {
                opt.selected = true;
            }
            periodSelect.appendChild(opt);
        });
    }

    function filterIndicatorsByInstansi() {
        const selectedInstansi = instansiSelect.value;
        Array.from(indicatorSelect.options).forEach((option) => {
            if (!option.value) return;
            const matches = !selectedInstansi || option.dataset.instansiId === selectedInstansi;
            option.hidden = !matches;
            option.disabled = !matches;
            if (!matches && option.selected) {
                indicatorSelect.value = '';
            }
        });
        syncIndicatorDetails();
    }

    function syncIndicatorDetails() {
        const selectedOption = indicatorSelect.options[indicatorSelect.selectedIndex];
        const indicatorId = indicatorSelect.value;

        if (indicatorId && selectedOption) {
            document.getElementById('indicatorPreview').style.display = 'block';
            document.getElementById('previewCode').textContent = selectedOption.text.split(' - ')[0];
            document.getElementById('previewUnit').textContent = selectedOption.dataset.unit || '-';
            document.getElementById('previewCategory').querySelector('.badge').textContent = selectedOption.dataset.category || '-';
            document.getElementById('previewFrequency').textContent = selectedOption.dataset.frequency || '-';
            document.getElementById('previewDescription').textContent = selectedOption.dataset.description || '-';

            if (selectedOption.dataset.instansiId && instansiSelect.value !== selectedOption.dataset.instansiId) {
                instansiSelect.value = selectedOption.dataset.instansiId;
            }

            if (dataSourceInput && dataSourceInput.dataset.userEdited !== 'true') {
                dataSourceInput.value = selectedOption.dataset.source || '';
            }

            if (methodSelect && methodSelect.dataset.userEdited !== 'true') {
                methodSelect.value = selectedOption.dataset.collectionMethod || '';
            }

            const targetInput = document.getElementById('target_value');
            if (targetInput) {
                targetInput.value = selectedOption.dataset.target || '';
            }
        } else {
            document.getElementById('indicatorPreview').style.display = 'none';
            if (dataSourceInput && dataSourceInput.dataset.userEdited !== 'true') {
                dataSourceInput.value = '';
            }
            if (methodSelect && methodSelect.dataset.userEdited !== 'true') {
                methodSelect.value = '';
            }
            const targetInput = document.getElementById('target_value');
            if (targetInput) {
                targetInput.value = '';
            }
        }

        buildPeriodOptions();
    }

    instansiSelect.addEventListener('change', filterIndicatorsByInstansi);
    indicatorSelect.addEventListener('change', syncIndicatorDetails);
    yearSelect.addEventListener('change', buildPeriodOptions);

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

    const evidenceInput = document.getElementById('evidence_files');

    // File upload preview
    evidenceInput.addEventListener('change', function() {
        const files = this.files;
        const fileList = document.getElementById('fileList');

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
        uploadArea.addEventListener(eventName, () => uploadArea.classList.add('dragover'), false);
    });

    ['dragleave', 'drop'].forEach(eventName => {
        uploadArea.addEventListener(eventName, () => uploadArea.classList.remove('dragover'), false);
    });

    uploadArea.addEventListener('drop', (e) => {
        const files = e.dataTransfer.files;
        evidenceInput.files = files;
        evidenceInput.dispatchEvent(new Event('change'));
    });

    function showFormAlert(message, messages = []) {
        while (formAlert.firstChild) {
            formAlert.removeChild(formAlert.firstChild);
        }
        formAlert.className = 'alert alert-danger mb-3';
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
    }

    form.querySelectorAll('button[type="submit"][name="action"]').forEach((btn) => {
        btn.addEventListener('click', function() {
            submittedAction = this.value;
        });
    });

    form.addEventListener('submit', async function(e) {
        e.preventDefault();
        const formData = new FormData(form);
        const actionValue = (e.submitter && e.submitter.value) ? e.submitter.value : submittedAction;
        formData.set('action', actionValue);

        try {
            const response = await fetch(form.getAttribute('action'), {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: formData
            });
            const payload = await response.json();

            if (response.ok && payload.success) {
                const targetUrl = (payload.data && payload.data.redirect)
                    ? payload.data.redirect
                    : '/sakip/data-collection/' + encodeURIComponent(payload.data.id);
                window.location.href = targetUrl;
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
            showFormAlert(payload.message || 'Terjadi kesalahan saat menyimpan data kinerja.', errorMessages);
        } catch (err) {
            showFormAlert('Terjadi kesalahan jaringan saat menyimpan data kinerja.');
        }
    });

    document.addEventListener('click', function(e) {
        const removeBtn = e.target.closest('[data-remove-evidence]');
        if (!removeBtn) return;

        const documentId = removeBtn.dataset.removeEvidence;
        if (confirm('Apakah Anda yakin ingin menghapus dokumen ini?')) {
            fetch('/sakip/evidence-documents/' + encodeURIComponent(documentId), {
                method: 'DELETE',
                headers: {
                    'X-CSRF-TOKEN': '{{ csrf_token() }}',
                    'Accept': 'application/json',
                    'Content-Type': 'application/json'
                }
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    location.reload();
                } else {
                    alert('Gagal menghapus dokumen: ' + data.message);
                }
            })
            .catch(() => {
                alert('Terjadi kesalahan saat menghapus dokumen');
            });
        }
    });

    syncIndicatorDetails();
</script>
@endpush
@endsection
