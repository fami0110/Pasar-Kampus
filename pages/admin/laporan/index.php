<?php
Session::role_include('admin');
?>

<?php
Component::include('admin/header', [
    'activeTab' => 'report',
    'title' => 'Laporan Aduan',
    'subtitle' => 'Tinjau pengaduan penipuan, barang palsu, atau ghosting dari pengguna.'
]);
?>

<section id="view-report" class="admin-view-panel active">
    <div class="card rounded-3">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle text-center mb-0" id="admin-report-table" data-query-url="<?= esc(route('/admin/laporan/get')) ?>">
                    <thead>
                        <tr>
                            <th class="dt-head-center">No</th>
                            <th class="dt-head-center">Pelapor</th>
                            <th class="dt-head-center">Terlapor</th>
                            <th class="dt-head-center">Alasan Aduan</th>
                            <th class="dt-head-center">Bukti Foto</th>
                            <th class="dt-head-center">Status</th>
                            <th class="dt-head-center">Tanggal</th>
                            <th class="dt-head-center">Aksi</th>
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>
            </div>
        </div>
    </div>
</section>

<div class="modal fade" id="modalTinjauReport" tabindex="-1" aria-labelledby="tinjauModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content rounded-3">
            <div class="modal-header">
                <h2 class="modal-title h5 fw-bold" id="tinjauModalTitle">TINJAU LAPORAN ADUAN</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <form id="tinjauReportForm" method="post" action="<?= esc(route('/admin/laporan/post')) ?>">
                <div class="modal-body">
                    <input type="hidden" name="target" value="resolve">
                    <input type="hidden" id="tinjauReportId" name="id">
                    <div class="card bg-body-tertiary border-0 mb-3">
                        <div class="card-body">
                            <p class="fw-semibold mb-2" id="tinjauHeaderBadge">Detail Laporan</p>
                            <dl class="row small mb-0">
                                <dt class="col-4 fw-normal text-body-secondary mb-2">Pelapor:</dt>
                                <dd class="col-8 mb-2" id="tinjauPelapor"></dd>
                                <dt class="col-4 fw-normal text-body-secondary mb-2">Terlapor:</dt>
                                <dd class="col-8 mb-2" id="tinjauTerlapor"></dd>
                                <dt class="col-4 fw-normal text-body-secondary mb-2">Alasan Aduan:</dt>
                                <dd class="col-8 mb-2" id="tinjauAlasan"></dd>
                                <dt class="col-4 fw-normal text-body-secondary mb-2">Deskripsi Pengaduan:</dt>
                                <dd class="col-8 mb-2" id="tinjauDeskripsi"></dd>
                            </dl>
                        </div>
                    </div>
                    <div class="mb-3"><span class="form-label">Bukti Foto Pengaduan</span>
                        <div id="tinjauEvidenceGallery" class="d-flex flex-wrap gap-2"></div>
                    </div>
                    <div class="mb-3 rounded-3 bg-body-tertiary p-3">
                        <span class="form-label d-block mb-3 fw-bold">Tindakan Admin</span>
                        <div class="d-flex flex-column gap-2">
                            <div class="form-check">
                                <input type="radio" class="form-check-input" name="decision" value="Abaikan" id="decisionAbaikan" required>
                                <label class="form-check-label" for="decisionAbaikan"><strong>Abaikan Laporan</strong> <br>Laporan Tidak Valid / Salah Paham</label>
                            </div>
                            <div class="form-check">
                                <input type="radio" class="form-check-input" name="decision" value="Suspend" id="decisionSuspend" required>
                                <label class="form-check-label" for="decisionSuspend"><strong>Suspend Akun Terlapor</strong><br> Sanksi Sementara &amp; Peringatan — otomatis aktif kembali setelah 2 minggu</label>
                            </div>
                            <div class="form-check">
                                <input type="radio" class="form-check-input" name="decision" value="Banned" id="decisionBanned" required>
                                <label class="form-check-label" for="decisionBanned"><strong>Banned Permanen Akun Terlapor</strong><br> Sanksi Berat Penipuan</label>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-danger">Save</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php Component::flush(); ?>
<script>
    const reportTable = document.getElementById('admin-report-table');
    const queryUrl = reportTable.dataset.queryUrl;

    const reportEvidence = value => {
        try {
            const evidence = typeof value === 'string' ? JSON.parse(value || '[]') : value;
            return Array.isArray(evidence) ? evidence : [];
        } catch (error) {
            return [];
        }
    };

    const reportEvidenceCount = value => {
        const count = Number(value ?? 0);
        return count > 0 ? `${count} bukti` : 'Tidak ada bukti';
    };

    function openTinjauReport(report) {
        document.getElementById('tinjauReportId').value = report.id;
        document.getElementById('tinjauHeaderBadge').textContent = `Detail Laporan #${report.id}`;
        document.getElementById('tinjauPelapor').textContent = report.pelapor || '-';
        document.getElementById('tinjauTerlapor').textContent = report.terlapor || '-';
        document.getElementById('tinjauAlasan').textContent = report.alasan || '-';
        document.getElementById('tinjauDeskripsi').textContent = report.deskripsi || '-';
        const gallery = document.getElementById('tinjauEvidenceGallery');
        gallery.replaceChildren();
        reportEvidence(report.bukti).forEach((evidence, index) => {
            let rawUrl = typeof evidence === 'string' ? evidence : evidence?.url || evidence?.path || '';
            if (!rawUrl) return;

            if (rawUrl.includes('/public/uploads/')) {
                const relativePath = rawUrl.substring(rawUrl.indexOf('/public/uploads/'));
                try {
                    const testUrl = new URL(rawUrl, window.location.origin);
                    if (testUrl.host !== window.location.host) {
                        rawUrl = window.location.origin + relativePath;
                    }
                } catch {
                    rawUrl = relativePath;
                }
            }

            let parsed;
            try {
                parsed = new URL(rawUrl, window.location.origin);
            } catch (error) {
                return;
            }
            if (!['http:', 'https:'].includes(parsed.protocol)) return;
            const link = document.createElement('a');
            link.href = parsed.href;
            link.target = '_blank';
            link.rel = 'noopener noreferrer';
            link.setAttribute('aria-label', `Buka bukti ${index + 1}`);
            const image = document.createElement('img');
            image.src = parsed.href;
            image.alt = `Bukti ${index + 1}`;
            image.width = 90;
            image.height = 90;
            image.className = 'rounded border';
            link.append(image);
            gallery.append(link);
        });
        const decision = report.keputusan || 'Suspend';
        document.querySelectorAll('#tinjauReportForm input[name="decision"]').forEach(input => input.checked = input.value === decision);
        showModal('modalTinjauReport');
    }

    new DataTable(reportTable, {
        processing: true,
        serverSide: true,
        columnDefs: [{ targets: '_all', className: 'dt-center' }],
        ajax: queryUrl + '?query=table',
        columns: [{
                data: null,
                orderable: false,
                searchable: false,
                render: (_data, _type, _row, meta) => Number(meta.settings?._iDisplayStart ?? 0) + Number(meta.row ?? 0) + 1
            },
            {
                data: 'pelapor',
                render: value => esc(value || '-')
            },
            {
                data: 'terlapor',
                render: value => esc(value || '-')
            },
            {
                data: 'alasan',
                render: value => esc(value || '-')
            },
            {
                data: 'jmlBukti',
                orderable: false,
                searchable: false,
                render: value => esc(reportEvidenceCount(value))
            },
            {
                data: 'status',
                render: value => `<span class="badge ${value === 'Menunggu' ? 'text-bg-warning' : value === 'Diabaikan' ? 'text-bg-secondary' : 'text-bg-success'}">${esc(value || '-')}</span>`
            },
            {
                data: 'created_at',
                render: value => {
                    if (!value) return '-';
                    const date = new Date(value.replace(' ', 'T'));
                    if (Number.isNaN(date.getTime())) return '-';
                    const pad = number => String(number).padStart(2, '0');
                    return `${date.getDate()}-${date.getMonth() + 1}-${date.getFullYear()} ${pad(date.getHours())}:${pad(date.getMinutes())}`;
                }
            },
            {
                data: null,
                orderable: false,
                searchable: false,
                render: (_data, _type, row) => `<div class="d-inline-flex gap-2"><button type="button" class="btn btn-sm btn-secondary rounded-3" data-action="detail" data-id="${Number(row.id)}" data-bs-toggle="tooltip" data-bs-title="Detail" aria-label="Detail"><i data-lucide="eye" aria-hidden="true"></i></button><form method="post" action="<?= esc(route('/admin/laporan/post')) ?>" class="d-inline" data-delete-form><input type="hidden" name="target" value="delete"><input type="hidden" name="id" value="${Number(row.id)}"><button type="submit" class="btn btn-sm btn-danger rounded-3" data-bs-toggle="tooltip" data-bs-title="Hapus" aria-label="Hapus"><i data-lucide="trash-2" aria-hidden="true"></i></button></form></div>`
            }
        ],
        drawCallback: () => {
            lucide.createIcons();
            initTooltips();
            document.querySelectorAll('[data-delete-form]').forEach(form => {
                if (form.dataset.confirmBound) return;
                form.dataset.confirmBound = 'true';
                form.addEventListener('submit', async event => {
                    event.preventDefault();
                    const result = await Swal.fire({
                        title: 'Hapus laporan?',
                        text: 'Laporan yang dihapus tidak dapat dipulihkan.',
                        icon: 'warning',
                        showCancelButton: true,
                        confirmButtonText: 'Hapus',
                        cancelButtonText: 'Batal'
                    });
                    if (result.isConfirmed) form.submit();
                });
            });
        },
        layout: {
            topStart: 'pageLength',
            topEnd: 'search',
            bottomStart: 'info',
            bottomEnd: {
                paging: {
                    firstLast: false
                }
            }
        },
        language: {
            emptyTable: 'Belum ada laporan masuk.',
            processing: 'Memuat laporan…'
        }
    });

    reportTable.addEventListener('click', async event => {
        const button = event.target.closest('[data-action="detail"][data-id]');
        if (!button) return;
        button.disabled = true;
        try {
            const response = await fetch(`${queryUrl}?${new URLSearchParams({ query: 'single', id: button.dataset.id })}`, {
                headers: { Accept: 'application/json' }
            });
            const report = await response.json();
            if (!response.ok) throw new Error(report.error || 'Gagal memuat laporan.');
            openTinjauReport(report);
        } catch (error) {
            Swal.fire('Gagal memuat laporan', error.message, 'error');
        } finally {
            button.disabled = false;
        }
    });
</script>
<?php $scripts = Component::endFlush(); ?>

<?php Component::include('admin/footer', ['scripts' => $scripts]); ?>
