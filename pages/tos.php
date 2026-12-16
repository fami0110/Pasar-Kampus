<?php
declare(strict_types=1);
?>

<?php Component::flush() ?>
<link rel="stylesheet" href="<?= asset('css/support.css') ?>">
<?php $styles = Component::endFlush() ?>

<?php Component::include('user/header', [
    'title' => 'Syarat & Ketentuan Layanan',
    'styles' => $styles,
]); ?>

<main class="container py-4 py-lg-5">
    <?php Component::include('common/flasher'); ?>

    <?php Component::include("common/banner", [
        "title" => "Syarat &amp; Ketentuan",
        "subtitle" => "Aturan dan pedoman resmi penggunaan layanan marketplace PasarKampus bagi seluruh civitas akademika mahasiswa"
    ]); ?>

    <div class="row g-4">
        <div class="col-12 col-lg-8">
            <div class="d-flex flex-column gap-4">
                <!-- Pasal 1: Peran Platform -->
                <div class="card pk-support-card pk-support-section" id="peran-platform">
                    <div class="card-header d-flex align-items-center gap-3">
                        <div class="pk-section-icon"><i data-lucide="layout-grid" class="pk-icon"></i></div>
                        <h2 class="h5 fw-bold text-primary mb-0">1. Peran Platform PasarKampus</h2>
                    </div>
                    <div class="card-body">
                        <p class="mb-0">
                            PasarKampus bertindak secara eksklusif sebagai wadah perantara katalog digital dan alur pengajuan transaksi barang preloved. Pada bagian transaksi pembayaran dan serah terima barang dilakukan secara langsung antar-pengguna (Cash on Delivery / COD) di luar platform tanpa melibatkan sistem perantara pembayaran (<em>no payment gateway/escrow</em>).
                        </p>
                    </div>
                </div>

                <!-- Pasal 2: Kewajiban Penjual -->
                <div class="card pk-support-card pk-support-section" id="kewajiban-penjual">
                    <div class="card-header d-flex align-items-center gap-3">
                        <div class="pk-section-icon"><i data-lucide="tag" class="pk-icon"></i></div>
                        <h2 class="h5 fw-bold text-primary mb-0">2. Kewajiban Penjual (Seller)</h2>
                    </div>
                    <div class="card-body">
                        <ul class="mb-0">
                            <li>Penjual hanya diperbolehkan memposting barang miliknya sendiri secara jujur, mencakup foto asli, deskripsi detail, skala kondisi sebenarnya (1–4: Bekas, Cukup, Baik, Sangat Bagus), dan harga jual yang wajar.</li>
                            <li>Dilarang keras memperjualbelikan barang curian, barang ilegal, barang palsu/bajakan, serta barang berbahaya yang melanggar hukum dan tata tertib kampus.</li>
                            <li>Penjual wajib meninjau antrean pengajuan pembelian masuk untuk disetujui (ACC) atau ditolak/dibatalkan secara tepat waktu.</li>
                            <li>Setelah proses COD selesai dilakukan, penjual wajib mengonfirmasi status transaksi menjadi Selesai (<em>Done</em>).</li>
                        </ul>
                    </div>
                </div>

                <!-- Pasal 3: Kewajiban Pembeli -->
                <div class="card pk-support-card pk-support-section" id="kewajiban-pembeli">
                    <div class="card-header d-flex align-items-center gap-3">
                        <div class="pk-section-icon"><i data-lucide="shopping-bag" class="pk-icon"></i></div>
                        <h2 class="h5 fw-bold text-primary mb-0">3. Kewajiban Pembeli (Buyer)</h2>
                    </div>
                    <div class="card-body">
                        <ul class="mb-0">
                            <li>Pembeli hanya mengajukan pembelian pada barang yang benar-benar berminat untuk dibeli.</li>
                            <li><strong>Pembatasan Pengajuan:</strong> Setiap akun pembeli dibatasi maksimal memiliki <strong>3 pengajuan berstatus pending</strong> pada waktu yang bersamaan untuk mencegah penguncian barang dan praktik monopoli.</li>
                            <li>Pembeli wajib berkoordinasi secara aktif dan sopan melalui tautan WhatsApp yang disediakan sistem untuk menyepakati janji temu serah terima fisik (COD).</li>
                            <li>Pembeli dapat membatalkan pengajuan secara mandiri selama status pengajuan masih berstatus <em>Pending</em>.</li>
                        </ul>
                    </div>
                </div>

                <!-- Pasal 4: Ketentuan Status Pengajuan & Transaksi -->
                <div class="card pk-support-card pk-support-section" id="status-pengajuan">
                    <div class="card-header d-flex align-items-center gap-3">
                        <div class="pk-section-icon"><i data-lucide="clock" class="pk-icon"></i></div>
                        <h2 class="h5 fw-bold text-primary mb-0">4. Ketentuan Status Pengajuan &amp; Otomatisasi (Timeout)</h2>
                    </div>
                    <div class="card-body">
                        <ul class="mb-0">
                            <li><strong>Auto-Close 1x24 Jam:</strong> Pengajuan berstatus <em>Pending</em> yang tidak ditanggapi penjual otomatis kadaluarsa dan ditutup (<em>closed</em>) setelah 1x24 jam agar ketersediaan barang kembali terbuka bagi pembeli lain.</li>
                            <li><strong>Auto-Done 2x24 Jam:</strong> Transaksi berstatus <em>Process</em> yang tidak dikonfirmasi lanjutan otomatis menjadi <em>Done</em> setelah 2x24 jam untuk mencegah terjadinya penumpukan daftar barang tak bertuan (<em>zombie listing</em>).</li>
                        </ul>
                    </div>
                </div>

                <!-- Pasal 5: Pelaporan & Penegakan Aturan -->
                <div class="card pk-support-card pk-support-section" id="pelaporan">
                    <div class="card-header d-flex align-items-center gap-3">
                        <div class="pk-section-icon"><i data-lucide="shield-alert" class="pk-icon"></i></div>
                        <h2 class="h5 fw-bold text-primary mb-0">5. Pelaporan &amp; Penegakan Sanksi Pengguna</h2>
                    </div>
                    <div class="card-body">
                        <p class="mb-0">
                            Pengguna dapat melaporkan indikasi kecurangan, penipuan, atau akun bermasalah melalui fitur <em>Report</em> dengan menyertakan lampiran foto bukti. Superadmin berhak melakukan peninjauan dan mengambil tindakan tegas berupa penurunan tayang barang, penangguhan akun (<em>suspend</em>), hingga pemblokiran permanen (<em>ban</em>). Penangguhan akun (<em>suspend</em>) bersifat sementara dan otomatis berakhir setelah 2 minggu; pemblokiran permanen (<em>ban</em>) tidak memiliki batas waktu. Selama akun berstatus <em>suspend</em> atau <em>ban</em>, seluruh barang milik akun tersebut tidak ditampilkan pada katalog (beranda dan halaman eksplorasi) hingga status akun kembali aktif.
                        </p>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-12 col-lg-4">
            <div class="pk-support-sidebar d-flex flex-column gap-4">
                <?php Component::include('common/support-contact'); ?>
                <?php Component::include('common/support-nav', ['active' => 'tos']); ?>
            </div>
        </div>
    </div>
</main>

<?php Component::include('user/footer'); ?>