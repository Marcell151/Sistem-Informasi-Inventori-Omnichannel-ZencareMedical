<?php
// File: admin/pesanan.php
// Manajemen Pesanan Online E-Commerce & POS – Karyawan & Super Admin
session_start();
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/koneksi.php';
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/layout.php';
require_once __DIR__ . '/../config/opname_helper.php';
require_once __DIR__ . '/../config/sla_helper.php';

requireRole(['superadmin', 'admin']);

$sesiOpnameAktif = cekSesiOpnameAktif($pdo);

$activeCabang = $_SESSION['id_cabang'] ?? 1;
if (isset($_GET['cabang'])) $_SESSION['id_cabang'] = $activeCabang = intval($_GET['cabang']);

$msg = ''; $msgType = '';

// Auto-cancel pesanan 'Menunggu Pembayaran' yang kadaluarsa & kembalikan stok
$autoCancelled = batalkanPesananKadaluarsa($pdo);
if ($autoCancelled > 0) {
    $msg = "$autoCancelled pesanan 'Menunggu Pembayaran' telah dibatalkan otomatis karena melebihi batas waktu pembayaran (POS: 5 menit / E-Commerce: 2 jam). Seluruh stok fisik & batch FEFO telah dipulihkan.";
    $msgType = 'info';
}

// Auto-cancel pesanan 'Diproses' yang melewati batas maksimal proses 48 jam operasional (di luar Mode Libur)
$autoCancelled48 = zcAutoCancelOverdueDiproses($pdo);
if ($autoCancelled48 > 0) {
    $msg48 = "$autoCancelled48 pesanan 'Diproses' dibatalkan otomatis oleh sistem karena melewati batas maksimal proses 48 jam (stok dipulihkan; pelanggan dapat mengisi rekening refund di Profil).";
    $msg = $msg ? ($msg . ' ' . $msg48) : $msg48;
    $msgType = 'info';
}

// Handle Status Update & Request Batal Pelanggan
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['aksi'])) {
    if ($_POST['aksi'] === 'perpanjang_batas') {
        $idPesanan = intval($_POST['id_penjualan'] ?? 0);
        $alasanKat = trim($_POST['alasan_perpanjangan_kat'] ?? '');
        $alasanDet = trim($_POST['alasan_perpanjangan_det'] ?? '');
        $alasanExt = ($alasanKat === 'Lainnya') ? $alasanDet : ($alasanKat . ($alasanDet !== '' ? ' (' . $alasanDet . ')' : ''));
        $alasanExt = trim($alasanExt);

        if ($idPesanan && $alasanExt !== '') {
            $stOrd = $pdo->prepare("SELECT id, no_invoice, status_pesanan FROM penjualan WHERE id = ?");
            $stOrd->execute([$idPesanan]);
            $ordRow = $stOrd->fetch(PDO::FETCH_ASSOC);
            if ($ordRow && $ordRow['status_pesanan'] === 'Diproses') {
                $pol = zcLoadSlaPolicy();
                $inv = $ordRow['no_invoice'];
                if (!empty($pol['extensions'][$inv])) {
                    $msg = "Pesanan #$inv sudah pernah diperpanjang sebelumnya (maksimal 1× perpanjangan +24 jam).";
                    $msgType = 'error';
                } else {
                    $pol['extensions'][$inv] = [
                        'alasan' => $alasanExt,
                        'oleh'   => $_SESSION['nama_lengkap'] ?? 'Admin',
                        'waktu'  => date('Y-m-d H:i:s'),
                    ];
                    zcSaveSlaPolicy($pol);
                    $msg = "Batas waktu proses pesanan #$inv berhasil diperpanjang +24 jam (batas akhir 48 jam). Alasan \"$alasanExt\" langsung tampil pada halaman Profil Pelanggan.";
                    $msgType = 'success';
                }
            } else {
                $msg = "Perpanjangan waktu hanya berlaku untuk pesanan berstatus Diproses.";
                $msgType = 'error';
            }
        } else {
            $msg = "Harap pilih atau tuliskan alasan perpanjangan waktu proses.";
            $msgType = 'error';
        }
    } elseif ($_POST['aksi'] === 'simpan_mode_libur') {
        $enabled   = ($_POST['holiday_enabled'] ?? '0') === '1';
        $startDate = trim($_POST['holiday_start'] ?? '');
        $endDate   = trim($_POST['holiday_end'] ?? '');
        $reason    = trim($_POST['holiday_reason'] ?? '');

        $pol = zcLoadSlaPolicy();
        if (!$enabled) {
            $pol['holiday'] = [
                'enabled'    => false,
                'start_date' => '',
                'end_date'   => '',
                'reason'     => '',
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            zcSaveSlaPolicy($pol);
            $msg = "Mode Libur Toko telah dinonaktifkan. Perhitungan batas proses 1×24 jam / 48 jam kembali berjalan normal.";
            $msgType = 'success';
        } else {
            if ($startDate === '' || $endDate === '' || strtotime($endDate) < strtotime($startDate)) {
                $msg = "Tanggal mulai dan selesai libur tidak valid.";
                $msgType = 'error';
            } else {
                $pol['holiday'] = [
                    'enabled'    => true,
                    'start_date' => $startDate,
                    'end_date'   => $endDate,
                    'reason'     => $reason !== '' ? $reason : 'Libur Operasional Toko',
                    'updated_at' => date('Y-m-d H:i:s'),
                ];
                zcSaveSlaPolicy($pol);
                $msg = "Mode Libur Toko diaktifkan ($startDate s.d. $endDate). Timer batas proses 24j/48j otomatis terjeda selama periode libur dan pemberitahuan tampil di E-Commerce.";
                $msgType = 'success';
            }
        }
    } elseif ($_POST['aksi'] === 'tolak_request_batal') {
        $idPesanan = intval($_POST['id_penjualan'] ?? 0);
        if ($idPesanan) {
            $pdo->prepare("UPDATE penjualan SET request_batal = 0, refund_bank = NULL, refund_rekening = NULL, refund_atas_nama = NULL WHERE id = ?")->execute([$idPesanan]);
            $msg = "Permohonan pembatalan pesanan telah ditolak. Pesanan tetap berstatus Diproses dan siap dikirim.";
            $msgType = 'info';
        }
    } elseif ($_POST['aksi'] === 'konfirmasi_refund') {
        $idPesanan = intval($_POST['id_penjualan'] ?? 0);
        if ($idPesanan) {
            $stmtRef = $pdo->prepare("SELECT no_invoice, refund_bank, refund_rekening, refund_atas_nama, status_pesanan, status_refund FROM penjualan WHERE id = ?");
            $stmtRef->execute([$idPesanan]);
            $refRow = $stmtRef->fetch();
            if ($refRow && $refRow['status_pesanan'] === 'Dibatalkan' && $refRow['status_refund'] === 'Menunggu Transfer') {
                $pdo->prepare("UPDATE penjualan SET status_refund = 'Selesai', waktu_refund = NOW() WHERE id = ?")->execute([$idPesanan]);
                $msg = "Transfer refund untuk pesanan #{$refRow['no_invoice']} ({$refRow['refund_bank']} - {$refRow['refund_rekening']} a.n. {$refRow['refund_atas_nama']}) telah ditandai Selesai.";
                $msgType = 'success';
            } else {
                $msg = "Pesanan tidak dalam status Menunggu Transfer Refund.";
                $msgType = 'error';
            }
        }
    } elseif ($_POST['aksi'] === 'setujui_request_batal') {
        $idPesanan = intval($_POST['id_penjualan'] ?? 0);
        if ($idPesanan) {
            $pdo->beginTransaction();
            try {
                $stmtCek = $pdo->prepare("SELECT no_invoice, request_batal_alasan, status_pesanan, refund_bank, refund_rekening, refund_atas_nama, total_harga FROM penjualan WHERE id = ? FOR UPDATE");
                $stmtCek->execute([$idPesanan]);
                $ordData = $stmtCek->fetch();
                if (!$ordData || $ordData['status_pesanan'] !== 'Diproses') {
                    throw new Exception("Pesanan tidak dapat dibatalkan atau bukan berstatus Diproses.");
                }
                $alasan = "Permohonan Pelanggan: " . ($ordData['request_batal_alasan'] ?: 'Dibatalkan atas permintaan pembeli');
                $adminNama = $_SESSION['nama_lengkap'] ?? 'Admin';
                $pelaku = "Admin ($adminNama) - Persetujuan Pelanggan";

                // Batalkan dan pulihkan stok menggunakan batalkanSatuPesananInternal
                batalkanSatuPesananInternal($pdo, $idPesanan, $alasan, $pelaku);

                // Tandai status refund Menunggu Transfer agar Admin dapat memproses pengembalian dana ke rekening pelanggan
                $pdo->prepare("UPDATE penjualan SET status_refund = 'Menunggu Transfer' WHERE id = ?")->execute([$idPesanan]);

                $pdo->commit();
                $rekInfo = !empty($ordData['refund_rekening'])
                    ? " Silakan proses transfer refund Rp " . number_format((float)$ordData['total_harga'], 0, ',', '.') . " ke {$ordData['refund_bank']} {$ordData['refund_rekening']} (a.n. {$ordData['refund_atas_nama']})."
                    : "";
                $msg = "Permohonan pembatalan pesanan #{$ordData['no_invoice']} disetujui. Seluruh stok fisik & batch FEFO telah dipulihkan.$rekInfo";
                $msgType = 'success';
            } catch (Exception $e) {
                $pdo->rollBack();
                $msg = "Gagal menyetujui pembatalan: " . $e->getMessage();
                $msgType = 'error';
            }
        }
    } elseif ($_POST['aksi'] === 'update_status') {
    $idPesanan  = intval($_POST['id_penjualan'] ?? 0);
    $newStatus  = $_POST['status_pesanan'] ?? '';
    
    if ($idPesanan && in_array($newStatus, ['Menunggu Pembayaran', 'Diproses', 'Dikirim', 'Siap Diambil', 'Selesai', 'Dibatalkan'])) {
        if (in_array($newStatus, ['Dikirim', 'Siap Diambil', 'Selesai'])) {
            assertTidakSedangOpname($pdo, 'pengiriman / penyelesaian pesanan');
        }
        $pdo->beginTransaction();
        try {
            // Ambil status lama dan invoice
            $stmtCek = $pdo->prepare("SELECT status_pesanan, no_invoice, metode_pengambilan FROM penjualan WHERE id = ? FOR UPDATE");
            $stmtCek->execute([$idPesanan]);
            $orderLama = $stmtCek->fetch();

            if ($orderLama) {
                $oldStatus = $orderLama['status_pesanan'];
                $noInvoice = $orderLama['no_invoice'];
                $metodePengambilan = $orderLama['metode_pengambilan'];

                // GUARD: Cegah pembatalan jika pesanan sudah Dikirim atau Selesai
                if ($newStatus === 'Dibatalkan' && in_array($oldStatus, ['Dikirim', 'Selesai', 'Siap Diambil'])) {
                    throw new Exception("Pesanan yang sudah pada tahap Pengiriman/Pengambilan tidak dapat dibatalkan.");
                }

                // Update Status
                if ($newStatus === 'Dibatalkan') {
                    $alasanKat = trim($_POST['alasan_kategori'] ?? '');
                    $alasanDet = trim($_POST['alasan_detail'] ?? '');
                    if ($alasanKat === 'Lainnya') {
                        $finalReason = !empty($alasanDet) ? 'Lainnya: ' . $alasanDet : 'Lainnya';
                    } elseif (!empty($alasanKat)) {
                        $finalReason = $alasanKat . (!empty($alasanDet) ? ' (' . $alasanDet . ')' : '');
                    } else {
                        $finalReason = 'Dibatalkan oleh Admin';
                    }
                    $adminNama = $_SESSION['nama_lengkap'] ?? 'Admin';
                    $dibatalkanOleh = "Admin ($adminNama)";

                    $pdo->prepare("
                        UPDATE penjualan 
                        SET status_pesanan = ?, 
                            alasan_batal = ?, 
                            dibatalkan_oleh = ?, 
                            waktu_batal = NOW(),
                            request_batal = 0 
                        WHERE id = ?
                    ")->execute([$newStatus, $finalReason, $dibatalkanOleh, $idPesanan]);
                } else {
                    $pdo->prepare("UPDATE penjualan SET status_pesanan = ? WHERE id = ?")->execute([$newStatus, $idPesanan]);
                }

                // Jika status diubah menjadi Selesai dan metode Pick-up, catat sebagai Keluar di Kartu Stok
                if ($oldStatus !== 'Selesai' && $newStatus === 'Selesai' && $metodePengambilan === 'Pick-up') {
                    $stmtItems = $pdo->prepare("
                        SELECT d.id AS id_detail, d.id_variasi, d.qty, d.catatan_logistik, v.rasio_konversi, v.satuan_besar, v.satuan_kecil 
                        FROM detail_penjualan d 
                        JOIN produk_variasi v ON d.id_variasi = v.id 
                        WHERE d.id_penjualan = ?
                    ");
                    $stmtItems->execute([$idPesanan]);
                    $items = $stmtItems->fetchAll();

                    foreach ($items as $item) {
                        $idDetail = $item['id_detail'];
                        $idVar = $item['id_variasi'];
                        $qtyBox = intval($item['qty']);
                        $rasio = intval($item['rasio_konversi']) ?: 1;
                        $qtyPotong = $qtyBox * $rasio;
                        $satBesar = $item['satuan_besar'] ?? 'Karton';
                        $satKecil = $item['satuan_kecil'] ?? 'Unit';

                        $sisaStok = $pdo->query("SELECT stok FROM stok_toko WHERE id_variasi = $idVar")->fetchColumn();
                        $satuanTipe = ($rasio > 1) ? 'besar' : 'kecil';
                        $qtyKartu = ($rasio > 1) ? $qtyBox : $qtyPotong;
                        $satLabel = ($satuanTipe === 'besar') ? $satBesar : $satKecil;
                        $sisaStokTampil = ($rasio > 1) ? floor($sisaStok / $rasio) : $sisaStok;

                        // Cek alokasi batch terstruktur
                        $stmtAlloc = $pdo->prepare("
                            SELECT pba.id_batch, pba.qty_satuan_kecil, sb.no_batch 
                            FROM pesanan_batch_alokasi pba 
                            JOIN stok_batch sb ON pba.id_batch = sb.id 
                            WHERE pba.id_detail_penjualan = ?
                        ");
                        $stmtAlloc->execute([$idDetail]);
                        $allocs = $stmtAlloc->fetchAll(PDO::FETCH_ASSOC);

                        if (!empty($allocs)) {
                            foreach ($allocs as $al) {
                                $bName = $al['no_batch'];
                                $bId   = $al['id_batch'];
                                $bQty  = ($satuanTipe === 'besar') ? floor($al['qty_satuan_kecil'] / $rasio) : $al['qty_satuan_kecil'];
                                if ($bQty <= 0) $bQty = ($satuanTipe === 'besar') ? $qtyBox : $qtyPotong;
                                $deskripsi = "Konfirmasi Pengambilan di Toko (Pick-up) [Batch: $bName ($bQty $satLabel)]";
                                $pdo->prepare("INSERT INTO kartu_stok (id_variasi, id_batch, satuan_tipe, jenis_mutasi, kanal, alasan_mutasi, no_ref_dokumen, qty, sisa_stok, keterangan, dibuat_oleh) VALUES (?, ?, ?, 'Keluar', 'E-Commerce', 'Penjualan E-Commerce', ?, ?, ?, ?, ?)")
                                    ->execute([$idVar, $bId, $satuanTipe, $noInvoice, $bQty, $sisaStokTampil, $deskripsi, $_SESSION['user_id'] ?? 1]);
                            }
                        } else {
                            $catatan = trim($item['catatan_logistik'] ?? '');
                            $batchList = [];
                            if (!empty($catatan)) {
                                $parts = array_map('trim', explode(',', $catatan));
                                foreach ($parts as $p) {
                                    if (preg_match('/^([^\(]+)(?:\((?:(\d+)\s*(?:[A-Za-z]+)?\s*=\s*)?(\d+)(?:x|[^\)]*)?\))?/i', $p, $m)) {
                                        $bName = trim($m[1]);
                                        $bQty = !empty($m[2]) ? intval($m[2]) : (!empty($m[3]) ? intval($m[3]) : 0);
                                        if ($bQty <= 0) $bQty = ($satuanTipe === 'besar') ? $qtyBox : $qtyPotong;
                                        $qBid = $pdo->prepare("SELECT id FROM stok_batch WHERE id_variasi = ? AND no_batch = ?");
                                        $qBid->execute([$idVar, $bName]);
                                        $bId = $qBid->fetchColumn() ?: null;
                                        $batchList[] = ['id_batch' => $bId, 'batch' => $bName, 'qty' => $bQty];
                                    }
                                }
                            }

                            if (!empty($batchList)) {
                                foreach ($batchList as $b) {
                                    $bName = $b['batch'];
                                    $bId   = $b['id_batch'];
                                    $bQty  = $b['qty'];
                                    $deskripsi = "Konfirmasi Pengambilan di Toko (Pick-up) [Batch: $bName ($bQty $satLabel)]";
                                    $pdo->prepare("INSERT INTO kartu_stok (id_variasi, id_batch, satuan_tipe, jenis_mutasi, kanal, alasan_mutasi, no_ref_dokumen, qty, sisa_stok, keterangan, dibuat_oleh) VALUES (?, ?, ?, 'Keluar', 'E-Commerce', 'Penjualan E-Commerce', ?, ?, ?, ?, ?)")
                                        ->execute([$idVar, $bId, $satuanTipe, $noInvoice, $bQty, $sisaStokTampil, $deskripsi, $_SESSION['user_id'] ?? 1]);
                                }
                            } else {
                                $deskripsi = 'Konfirmasi Pengambilan di Toko (Pick-up)';
                                $pdo->prepare("INSERT INTO kartu_stok (id_variasi, id_batch, satuan_tipe, jenis_mutasi, kanal, alasan_mutasi, no_ref_dokumen, qty, sisa_stok, keterangan, dibuat_oleh) VALUES (?, NULL, ?, 'Keluar', 'E-Commerce', 'Penjualan E-Commerce', ?, ?, ?, ?, ?)")
                                    ->execute([$idVar, $satuanTipe, $noInvoice, $qtyKartu, $sisaStokTampil, $deskripsi, $_SESSION['user_id'] ?? 1]);
                            }
                        }
                    }
                }

                // Jika status diubah menjadi Dikirim dan metode Kurir, catat sebagai Keluar di Kartu Stok
                if ($oldStatus !== 'Dikirim' && $newStatus === 'Dikirim' && $metodePengambilan === 'Kurir') {
                    $stmtItems = $pdo->prepare("
                        SELECT d.id AS id_detail, d.id_variasi, d.qty, d.catatan_logistik, v.rasio_konversi, v.satuan_besar, v.satuan_kecil 
                        FROM detail_penjualan d 
                        JOIN produk_variasi v ON d.id_variasi = v.id 
                        WHERE d.id_penjualan = ?
                    ");
                    $stmtItems->execute([$idPesanan]);
                    $items = $stmtItems->fetchAll();

                    foreach ($items as $item) {
                        $idDetail = $item['id_detail'];
                        $idVar = $item['id_variasi'];
                        $qtyBox = intval($item['qty']);
                        $rasio = intval($item['rasio_konversi']) ?: 1;
                        $qtyPotong = $qtyBox * $rasio;
                        $satBesar = $item['satuan_besar'] ?? 'Karton';
                        $satKecil = $item['satuan_kecil'] ?? 'Unit';

                        $sisaStok = $pdo->query("SELECT stok FROM stok_toko WHERE id_variasi = $idVar")->fetchColumn();
                        $satuanTipe = ($rasio > 1) ? 'besar' : 'kecil';
                        $qtyKartu = ($rasio > 1) ? $qtyBox : $qtyPotong;
                        $satLabel = ($satuanTipe === 'besar') ? $satBesar : $satKecil;
                        $sisaStokTampil = ($rasio > 1) ? floor($sisaStok / $rasio) : $sisaStok;

                        // Cek alokasi batch terstruktur
                        $stmtAlloc = $pdo->prepare("
                            SELECT pba.id_batch, pba.qty_satuan_kecil, sb.no_batch 
                            FROM pesanan_batch_alokasi pba 
                            JOIN stok_batch sb ON pba.id_batch = sb.id 
                            WHERE pba.id_detail_penjualan = ?
                        ");
                        $stmtAlloc->execute([$idDetail]);
                        $allocs = $stmtAlloc->fetchAll(PDO::FETCH_ASSOC);

                        if (!empty($allocs)) {
                            foreach ($allocs as $al) {
                                $bName = $al['no_batch'];
                                $bId   = $al['id_batch'];
                                $bQty  = ($satuanTipe === 'besar') ? floor($al['qty_satuan_kecil'] / $rasio) : $al['qty_satuan_kecil'];
                                if ($bQty <= 0) $bQty = ($satuanTipe === 'besar') ? $qtyBox : $qtyPotong;
                                $deskripsi = "Pengiriman via Ekspedisi (Kurir) [Batch: $bName ($bQty $satLabel)]";
                                $pdo->prepare("INSERT INTO kartu_stok (id_variasi, id_batch, satuan_tipe, jenis_mutasi, kanal, alasan_mutasi, no_ref_dokumen, qty, sisa_stok, keterangan, dibuat_oleh) VALUES (?, ?, ?, 'Keluar', 'E-Commerce', 'Penjualan E-Commerce', ?, ?, ?, ?, ?)")
                                    ->execute([$idVar, $bId, $satuanTipe, $noInvoice, $bQty, $sisaStokTampil, $deskripsi, $_SESSION['user_id'] ?? 1]);
                            }
                        } else {
                            $catatan = trim($item['catatan_logistik'] ?? '');
                            $batchList = [];
                            if (!empty($catatan)) {
                                $parts = array_map('trim', explode(',', $catatan));
                                foreach ($parts as $p) {
                                    if (preg_match('/^([^\(]+)(?:\((?:(\d+)\s*(?:[A-Za-z]+)?\s*=\s*)?(\d+)(?:x|[^\)]*)?\))?/i', $p, $m)) {
                                        $bName = trim($m[1]);
                                        $bQty = !empty($m[2]) ? intval($m[2]) : (!empty($m[3]) ? intval($m[3]) : 0);
                                        if ($bQty <= 0) $bQty = ($satuanTipe === 'besar') ? $qtyBox : $qtyPotong;
                                        $qBid = $pdo->prepare("SELECT id FROM stok_batch WHERE id_variasi = ? AND no_batch = ?");
                                        $qBid->execute([$idVar, $bName]);
                                        $bId = $qBid->fetchColumn() ?: null;
                                        $batchList[] = ['id_batch' => $bId, 'batch' => $bName, 'qty' => $bQty];
                                    }
                                }
                            }

                            if (!empty($batchList)) {
                                foreach ($batchList as $b) {
                                    $bName = $b['batch'];
                                    $bId   = $b['id_batch'];
                                    $bQty  = $b['qty'];
                                    $deskripsi = "Pengiriman via Ekspedisi (Kurir) [Batch: $bName ($bQty $satLabel)]";
                                    $pdo->prepare("INSERT INTO kartu_stok (id_variasi, id_batch, satuan_tipe, jenis_mutasi, kanal, alasan_mutasi, no_ref_dokumen, qty, sisa_stok, keterangan, dibuat_oleh) VALUES (?, ?, ?, 'Keluar', 'E-Commerce', 'Penjualan E-Commerce', ?, ?, ?, ?, ?)")
                                        ->execute([$idVar, $bId, $satuanTipe, $noInvoice, $bQty, $sisaStokTampil, $deskripsi, $_SESSION['user_id'] ?? 1]);
                                }
                            } else {
                                $deskripsi = 'Pengiriman via Ekspedisi (Kurir)';
                                $pdo->prepare("INSERT INTO kartu_stok (id_variasi, id_batch, satuan_tipe, jenis_mutasi, kanal, alasan_mutasi, no_ref_dokumen, qty, sisa_stok, keterangan, dibuat_oleh) VALUES (?, NULL, ?, 'Keluar', 'E-Commerce', 'Penjualan E-Commerce', ?, ?, ?, ?, ?)")
                                    ->execute([$idVar, $satuanTipe, $noInvoice, $qtyKartu, $sisaStokTampil, $deskripsi, $_SESSION['user_id'] ?? 1]);
                            }
                        }
                    }
                }
                // Jika status diubah menjadi Dibatalkan (dan sebelumnya bukan Dibatalkan), kembalikan stok
                if ($oldStatus !== 'Dibatalkan' && $newStatus === 'Dibatalkan') {
                    $stmtItems = $pdo->prepare("
                        SELECT d.id AS id_detail, d.id_variasi, d.qty, d.catatan_logistik, v.rasio_konversi, v.satuan_besar, pi.kategori 
                        FROM detail_penjualan d 
                        JOIN produk_variasi v ON d.id_variasi = v.id 
                        JOIN produk_induk pi ON v.id_produk_induk = pi.id
                        WHERE d.id_penjualan = ?
                    ");
                    $stmtItems->execute([$idPesanan]);
                    $items = $stmtItems->fetchAll();

                    foreach ($items as $item) {
                        $idDetail = $item['id_detail'];
                        $idVar = $item['id_variasi'];
                        $qtyBox = intval($item['qty']);
                        $rasio = intval($item['rasio_konversi']) ?: 1;
                        $qtyPotong = $qtyBox * $rasio;
                        $satBesar = $item['satuan_besar'];

                        $pdo->prepare("UPDATE stok_toko SET stok = stok + ? WHERE id_variasi = ?")->execute([$qtyPotong, $idVar]);

                        // Restorasi stok batch via pesanan_batch_alokasi
                        $stmtAlloc = $pdo->prepare("SELECT id_batch, qty_satuan_kecil FROM pesanan_batch_alokasi WHERE id_detail_penjualan = ?");
                        $stmtAlloc->execute([$idDetail]);
                        $allocs = $stmtAlloc->fetchAll(PDO::FETCH_ASSOC);

                        if (!empty($allocs)) {
                            foreach ($allocs as $al) {
                                $pdo->prepare("UPDATE stok_batch SET stok_sisa = stok_sisa + ? WHERE id = ?")
                                    ->execute([$al['qty_satuan_kecil'], $al['id_batch']]);
                            }
                        } else {
                            // Fallback restorasi FEFO berdasarkan catatan_logistik untuk pesanan lama
                            $catatan = trim($item['catatan_logistik'] ?? '');
                            if (!empty($catatan) && $item['kategori'] === 'Obat') {
                                preg_match_all('/([^\(,\s]+)\s*\((?:.*=\s*)?(\d+)(?:x|[^\)]*)?\)/i', $catatan, $matches, PREG_SET_ORDER);
                                if (empty($matches)) {
                                    preg_match_all('/(.+?)\s*\((\d+)x\)/', $catatan, $matches, PREG_SET_ORDER);
                                }
                                foreach ($matches as $match) {
                                    $batchNo = trim($match[1]);
                                    $batchQty = intval($match[2]);
                                    $pdo->prepare("UPDATE stok_batch SET stok_sisa = stok_sisa + ? WHERE id_variasi = ? AND no_batch = ?")->execute([$batchQty, $idVar, $batchNo]);
                                }
                            }
                        }

                        // Restorasi SN untuk Alkes
                        $catatan = trim($item['catatan_logistik'] ?? '');
                        if (!empty($catatan) && $item['kategori'] === 'Alat Kesehatan') {
                            $sns = array_filter(array_map('trim', explode(',', $catatan)));
                            foreach ($sns as $snStr) {
                                $pdo->prepare("UPDATE unit_serial SET status = 'Tersedia', id_penjualan = NULL WHERE id_variasi = ? AND serial_number = ?")->execute([$idVar, $snStr]);
                            }
                        }
                    }

                    // Hapus alokasi terstruktur setelah stok dikembalikan
                    $pdo->prepare("DELETE FROM pesanan_batch_alokasi WHERE id_penjualan = ?")->execute([$idPesanan]);
                }
                
                // Process Anomalies Log
                if (isset($_POST['anomali_log']) && is_array($_POST['anomali_log'])) {
                    foreach ($_POST['anomali_log'] as $anomaliStr) {
                        $parts = explode('|', $anomaliStr);
                        if (count($parts) >= 4) {
                            $idVarA = intval($parts[0]);
                            $batchSeharusnya = trim($parts[1]);
                            $batchScan = trim($parts[2]);
                            $qtyAn = intval($parts[3]);
                            $kategoriAn = isset($parts[4]) ? trim($parts[4]) : 'Obat';
                            
                            if ($kategoriAn === 'Alat Kesehatan') {
                                $pdo->prepare("UPDATE unit_serial SET status = 'Tersedia', id_penjualan = NULL WHERE serial_number = ? AND id_variasi = ?")->execute([$batchSeharusnya, $idVarA]);
                                $pdo->prepare("UPDATE unit_serial SET status = 'Terjual', id_penjualan = ? WHERE serial_number = ? AND id_variasi = ?")->execute([$idPesanan, $batchScan, $idVarA]);
                                $pdo->prepare("UPDATE detail_penjualan SET catatan_logistik = ? WHERE id_penjualan = ? AND id_variasi = ?")->execute([$batchScan, $idPesanan, $idVarA]);
                            } else {
                                $pdo->prepare("INSERT INTO log_anomali_fefo (id_penjualan, id_user, id_variasi, batch_diambil, batch_seharusnya, qty) VALUES (?, ?, ?, ?, ?, ?)")->execute([$idPesanan, $_SESSION['user_id'] ?? 1, $idVarA, $batchScan, $batchSeharusnya, $qtyAn]);
                            }
                        }
                    }
                }

                $pdo->commit();
                $msg = "Status pesanan ID #$idPesanan berhasil diubah menjadi '$newStatus'.";
                $msgType = 'success';
            }
        } catch (Exception $e) {
            $pdo->rollBack();
            $msg = "Gagal mengubah status: " . $e->getMessage();
            $msgType = 'error';
        }
    }
}
}

// Fetch orders for active branch (or all branches for super_admin)
$query = "
    SELECT p.*, 'Pusat' AS nama_cabang, u.nama_lengkap AS nama_kasir
    FROM penjualan p
    LEFT JOIN users u ON p.id_user = u.id
";
$query .= " ORDER BY p.id DESC LIMIT 50";

$orders = $pdo->query($query)->fetchAll();

$orderIds = array_column($orders, 'id');
$orderDetails = [];
if (!empty($orderIds)) {
    $inClause = implode(',', $orderIds);
    $qDetails = $pdo->query("
        SELECT dp.*, pv.nama_variasi, pi.nama_produk, pi.kategori,
               pv.satuan_besar, pv.satuan_kecil, pv.rasio_konversi,
               (SELECT CONCAT(DATE_FORMAT(sb.tgl_exp, '%d/%m/%Y'), '|', DATEDIFF(sb.tgl_exp, CURDATE())) 
                FROM stok_batch sb 
                WHERE sb.id_variasi = dp.id_variasi 
                  AND sb.no_batch = SUBSTRING_INDEX(dp.catatan_logistik, ' ', 1) 
                LIMIT 1) AS exp_info,
               (SELECT GROUP_CONCAT(CONCAT(sb.no_batch, '::', DATE_FORMAT(sb.tgl_exp, '%d/%m/%Y'), '|', DATEDIFF(sb.tgl_exp, CURDATE())) SEPARATOR ';;') 
                FROM stok_batch sb 
                WHERE sb.id_variasi = dp.id_variasi) AS all_exp_info,
               (SELECT GROUP_CONCAT(CONCAT(sb.no_batch, '|', sb.tgl_exp) SEPARATOR ',') 
                FROM stok_batch sb 
                WHERE sb.id_variasi = dp.id_variasi AND sb.tgl_exp < CURDATE()) AS expired_batches,
               CASE 
                   WHEN pi.kategori = 'Obat' THEN (SELECT GROUP_CONCAT(DISTINCT no_batch SEPARATOR ',') FROM stok_batch WHERE id_variasi = dp.id_variasi AND no_batch NOT LIKE '%.%')
                   WHEN pi.kategori = 'Alat Kesehatan' THEN (SELECT GROUP_CONCAT(serial_number SEPARATOR ',') FROM unit_serial WHERE id_variasi = dp.id_variasi)
               END AS valid_batches
        FROM detail_penjualan dp
        JOIN produk_variasi pv ON dp.id_variasi = pv.id
        JOIN produk_induk pi ON pv.id_produk_induk = pi.id
        WHERE dp.id_penjualan IN ($inClause)
    ")->fetchAll();
    foreach ($qDetails as $d) {
        $orderDetails[$d['id_penjualan']][] = $d;
    }
}

layoutHead('Manajemen Pesanan');
layoutBodyOpen();
layoutSidebar('pesanan');
layoutHeader('Manajemen Pesanan E-Commerce & POS', 'Kelola status pesanan toko online dan cetak dokumen pengiriman');
?>

<?php if ($msg): ?>
    <div class="mb-5 p-4 rounded-xl border text-xs font-semibold flex items-center gap-2
        <?= $msgType === 'success' ? 'bg-emerald-50 border-emerald-200 text-emerald-800' : 'bg-rose-50 border-rose-200 text-rose-800' ?>">
        <span><?= $msgType === 'success' ? '✓' : '✕' ?></span>
        <?= htmlspecialchars($msg) ?>
    </div>
<?php endif; ?>

<?php
// Hitung pengingat pesanan berstatus Diproses (SLA 24j -> Perpanjang +24j -> Auto-Cancel 48j) & refund tertunda
$slaPolicy = zcLoadSlaPolicy();
$holidayInfo = zcGetHolidayInfo($slaPolicy);
$diprosesTotalCount = 0;
$diprosesLewat24Count = 0;
$diprosesMendesakCount = 0;
$diprosesExtendedCount = 0;
$refundMenungguCount = 0;
$autoRefundWaitInputCount = 0;
$orderSlaMap = [];
foreach ($orders as $ordCheck) {
    if ($ordCheck['status_pesanan'] === 'Diproses') {
        $diprosesTotalCount++;
        $slaSt = zcGetOrderSlaState($ordCheck, $slaPolicy);
        $orderSlaMap[$ordCheck['id']] = $slaSt;
        if ($slaSt['phase'] === 'overdue_24h' || $slaSt['phase'] === 'auto_cancel_due') {
            $diprosesLewat24Count++;
        } elseif ($slaSt['phase'] === 'extended') {
            $diprosesExtendedCount++;
        } elseif ($slaSt['phase'] === 'urgent_24h') {
            $diprosesMendesakCount++;
        }
    }
    if ($ordCheck['status_pesanan'] === 'Dibatalkan') {
        if (($ordCheck['status_refund'] ?? '') === 'Menunggu Transfer') {
            $refundMenungguCount++;
        } elseif (!empty($ordCheck['paid_at']) && empty($ordCheck['refund_rekening']) && stripos((string)($ordCheck['dibatalkan_oleh'] ?? ''), 'Sistem (Batas Proses') !== false) {
            $autoRefundWaitInputCount++;
        }
    }
}
?>

<?php if ($holidayInfo && $holidayInfo['is_active_or_upcoming']): ?>
    <div class="mb-4 px-4 py-3 rounded-xl bg-white border border-zcBrd border-l-4 border-l-slate-600 flex flex-col sm:flex-row sm:items-center justify-between gap-2 text-xs">
        <div class="text-slate-700 leading-relaxed">
            <span class="font-bold text-slate-900">Mode Libur Toko <?= $holidayInfo['is_now_in_holiday'] ? 'Aktif' : 'Terjadwal' ?></span>
            <span class="text-slate-500">(<?= htmlspecialchars($holidayInfo['label_range']) ?>)</span>
            &mdash; <?= htmlspecialchars($holidayInfo['reason']) ?>.
            <span class="text-slate-500">Timer batas proses dijeda selama periode libur.</span>
        </div>
        <button type="button" onclick="bukaModalModeLibur()" class="px-3 py-1.5 bg-white hover:bg-slate-50 border border-slate-300 text-slate-700 font-semibold text-[11px] rounded-lg shrink-0 cursor-pointer self-end sm:self-center">
            Atur Libur
        </button>
    </div>
<?php endif; ?>

<?php if ($diprosesTotalCount > 0 || $refundMenungguCount > 0 || $autoRefundWaitInputCount > 0): ?>
    <?php
    $isUrgentBanner = ($diprosesLewat24Count > 0);
    $accentBorder   = $isUrgentBanner ? 'border-l-rose-500' : 'border-l-amber-500';
    $infoParts = [];
    if ($diprosesTotalCount > 0) {
        $subParts = [];
        if ($diprosesLewat24Count > 0)  $subParts[] = '<span class="text-rose-600 font-semibold">' . $diprosesLewat24Count . ' lewat 24 jam</span>';
        if ($diprosesMendesakCount > 0) $subParts[] = '<span class="text-amber-700 font-semibold">' . $diprosesMendesakCount . ' mendekati 24 jam</span>';
        if ($diprosesExtendedCount > 0) $subParts[] = '<span class="text-slate-700 font-semibold">' . $diprosesExtendedCount . ' diperpanjang</span>';
        $subTxt = !empty($subParts) ? ' (' . implode(', ', $subParts) . ')' : '';
        $infoParts[] = '<strong>' . $diprosesTotalCount . ' pesanan Diproses</strong> menunggu pengemasan' . $subTxt;
    }
    if ($refundMenungguCount > 0) {
        $infoParts[] = '<strong class="text-rose-700">' . $refundMenungguCount . ' refund</strong> menunggu transfer';
    }
    if ($autoRefundWaitInputCount > 0) {
        $infoParts[] = '<strong>' . $autoRefundWaitInputCount . ' batal otomatis (&gt;48j)</strong> menunggu rekening pelanggan';
    }
    ?>
    <div class="mb-5 px-4 py-3 rounded-xl bg-white border border-zcBrd border-l-4 <?= $accentBorder ?> flex flex-col md:flex-row md:items-center justify-between gap-2.5 text-xs">
        <div class="text-slate-700 leading-relaxed">
            <span class="font-bold text-slate-900 mr-1.5">Pengingat Pesanan:</span>
            <span><?= implode(' &middot; ', $infoParts) ?>.</span>
        </div>
        <?php if ($diprosesTotalCount > 0): ?>
        <button type="button" onclick="filterType('diproses', document.getElementById('tab-diproses'))"
            class="px-3 py-1.5 bg-white hover:bg-slate-50 border border-slate-300 text-slate-700 text-[11px] font-semibold rounded-lg transition cursor-pointer whitespace-nowrap shrink-0 self-end md:self-center">
            Lihat Perlu Diproses
        </button>
        <?php endif; ?>
    </div>
<?php endif; ?>

<div class="flex flex-col sm:flex-row sm:items-center justify-between mb-5 gap-4">
    <div>
        <h2 class="text-base font-bold text-zcTxt">Daftar Transaksi Pesanan</h2>
        <p class="text-xs text-zcMut mt-0.5">Total: <span id="lbl_count"><?= count($orders) ?></span> pesanan terbaru</p>
    </div>
    
    <div class="flex flex-wrap items-center gap-2">
        <button type="button" onclick="bukaModalModeLibur()" class="px-3 py-2 rounded-xl text-xs font-bold border transition shadow-2xs cursor-pointer inline-flex items-center gap-1.5 <?= ($holidayInfo && $holidayInfo['is_active_or_upcoming']) ? 'bg-indigo-600 text-white border-indigo-700 hover:bg-indigo-700' : 'bg-white text-slate-700 border-zcBrd hover:bg-slate-50' ?>">
            <span class="w-2 h-2 rounded-full <?= ($holidayInfo && $holidayInfo['is_active_or_upcoming']) ? 'bg-emerald-300' : 'bg-slate-300' ?>"></span>
            <span>Mode Libur Toko</span>
        </button>
        <select id="filter_status" onchange="filterByStatus(this.value)" class="px-3 py-2 rounded-xl text-xs font-semibold bg-white border border-zcBrd text-slate-700 shadow-2xs focus:outline-none focus:border-zc cursor-pointer">
            <option value="semua">Semua Status</option>
            <option value="Menunggu Pembayaran">Menunggu Pembayaran</option>
            <option value="Diproses">Diproses</option>
            <option value="Siap Diambil">Siap Diambil</option>
            <option value="Dikirim">Dikirim</option>
            <option value="Selesai">Selesai</option>
            <option value="Dibatalkan">Dibatalkan</option>
            <option value="minta_batal">Minta Batal</option>
            <option value="perlu_refund">Perlu Refund</option>
            <option value="lewat_24j">Lewat 24 Jam</option>
            <option value="auto_norek">Tunggu Rek. Refund</option>
        </select>
        <div class="bg-white border border-zcBrd p-1 rounded-xl flex flex-wrap shadow-sm inline-flex gap-0.5">
        <button id="tab-semua" onclick="filterType('semua', this)" class="tab-btn px-3.5 py-2 text-xs font-bold rounded-lg transition bg-slate-800 text-white shadow-md shadow-slate-800/20" data-target="semua">Semua</button>
        <button id="tab-diproses" onclick="filterType('diproses', this)" class="tab-btn px-3.5 py-2 text-xs font-bold rounded-lg transition text-slate-500 hover:text-zcTxt hover:bg-slate-50 flex items-center gap-1.5" data-target="diproses">
            <span>Perlu Diproses</span>
            <?php if ($diprosesTotalCount > 0): ?>
                <span class="px-1.5 py-0.2 rounded-full text-[10px] font-extrabold <?= $diprosesLewat24Count > 0 ? 'bg-rose-600 text-white' : 'bg-amber-500 text-white' ?>"><?= $diprosesTotalCount ?></span>
            <?php endif; ?>
        </button>
        <button onclick="filterType('ecommerce', this)" class="tab-btn px-3.5 py-2 text-xs font-bold rounded-lg transition text-slate-500 hover:text-zcTxt hover:bg-slate-50" data-target="ecommerce">E-Commerce</button>
        <button onclick="filterType('pos', this)" class="tab-btn px-3.5 py-2 text-xs font-bold rounded-lg transition text-slate-500 hover:text-zcTxt hover:bg-slate-50" data-target="pos">Kasir POS</button>
        </div>
    </div>
</div>

<div class="bg-white border border-zcBrd rounded-2xl shadow-sm overflow-hidden">
    <div class="overflow-x-auto">
        <table class="w-full text-xs min-w-[920px]">
            <thead class="bg-slate-50 border-b border-zcBrd text-zcMut font-bold uppercase tracking-wider text-[11px]">
                <tr>
                    <th class="px-3 py-3 text-left w-[15%]">Invoice</th>
                    <th class="px-2 py-3 text-center w-[8%]">Tipe</th>
                    <th class="px-3 py-3 text-left w-[19%]">Penerima &amp; Alamat</th>
                    <th class="px-2.5 py-3 text-left w-[12%]">Kurir</th>
                    <th class="px-3 py-3 text-right w-[11%]">Total</th>
                    <th class="px-2.5 py-3 text-center w-[13%]">Status</th>
                    <th class="px-3 py-3 text-center w-[22%]">Aksi</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zcBrd/60">
                <?php if (empty($orders)): ?>
                    <tr><td colspan="7" class="px-4 py-8 text-center text-zcMut italic">Belum ada data pesanan.</td></tr>
                <?php else: ?>
                    <?php foreach ($orders as $o): ?>
                        <?php
                        $typeCls = match($o['tipe_transaksi']) {
                            'ecommerce' => 'bg-sky-100 text-sky-800 border-sky-200',
                            'pos'       => 'bg-emerald-100 text-emerald-800 border-emerald-200',
                            'shopee'    => 'bg-orange-100 text-orange-800 border-orange-200',
                            default     => 'bg-slate-100 text-slate-800 border-slate-200'
                        };
                        $statusCls = match($o['status_pesanan']) {
                            'Selesai'   => 'bg-emerald-100 text-emerald-800 border-emerald-200',
                            'Dikirim'   => 'bg-blue-100 text-blue-800 border-blue-200',
                            'Diproses'  => 'bg-amber-100 text-amber-800 border-amber-200',
                            'Dibatalkan'=> 'bg-rose-100 text-rose-800 border-rose-200',
                            default     => 'bg-slate-100 text-slate-700 border-slate-200'
                        };
                        
                        $kCode = strtolower($o['kurir'] ?? '');
                        $kName = match($kCode) {
                            'internal' => 'Kurir Toko',
                            'jne'      => 'JNE Express',
                            'pos'      => 'POS Indonesia',
                            'sicepat'  => 'SiCepat',
                            'tiki'     => 'TIKI',
                            'jnt'      => 'J&T Express',
                            default    => !empty($o['kurir']) ? htmlspecialchars($o['kurir']) : 'Direct'
                        };
                        $lName = htmlspecialchars($o['layanan'] ?? 'Standard');
                        if (stripos($lName, 'ZenCare Direct') !== false) {
                            $lName = preg_match('/\(([^)]+)\)/', $lName, $mD) ? 'Direct (' . $mD[1] . ')' : 'Direct Delivery';
                        }
                        
                        $isFinalStatus = in_array($o['status_pesanan'], ['Selesai', 'Dibatalkan']);
                        $selectCls = $isFinalStatus
                            ? 'h-8 w-[152px] text-[11px] border border-slate-200 rounded-lg px-2 bg-slate-50 text-slate-400 font-semibold cursor-not-allowed text-center'
                            : 'h-8 w-[152px] text-[11px] border border-zcBrd rounded-lg px-2 bg-white font-semibold text-slate-700 hover:border-zc focus:outline-none focus:ring-1 focus:ring-zc cursor-pointer transition text-center';
                        $slaRowInfo = ($o['status_pesanan'] === 'Diproses') ? ($orderSlaMap[$o['id']] ?? null) : null;
                        $isRowOverdue24 = ($slaRowInfo && empty($o['request_batal']) && in_array($slaRowInfo['phase'], ['overdue_24h', 'auto_cancel_due'], true));
                        $isRowAutoNoRek = ($o['status_pesanan'] === 'Dibatalkan' && !empty($o['paid_at']) && empty($o['refund_rekening']) && stripos((string)($o['dibatalkan_oleh'] ?? ''), 'Sistem (Batas Proses') !== false);
                        ?>
                        <tr class="order-row hover:bg-slate-50/60 transition cursor-pointer" data-id="<?= $o['id'] ?>" data-invoice="<?= htmlspecialchars($o['no_invoice']) ?>" data-tipe="<?= htmlspecialchars($o['tipe_transaksi']) ?>" data-status="<?= htmlspecialchars($o['status_pesanan']) ?>" data-req-batal="<?= !empty($o['request_batal']) ? '1' : '0' ?>" data-refund="<?= htmlspecialchars($o['status_refund'] ?? 'Tidak Ada') ?>" data-overdue="<?= $isRowOverdue24 ? '1' : '0' ?>" data-auto-norek="<?= $isRowAutoNoRek ? '1' : '0' ?>" onclick="toggleDetail(<?= $o['id'] ?>)">
                            <td class="px-3 py-3.5 whitespace-nowrap">
                                <div class="flex items-center gap-2">
                                    <svg id="icon-<?= $o['id'] ?>" class="w-4 h-4 text-zcMut transition-transform shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 18l6-6-6-6"/></svg>
                                    <div>
                                        <span class="font-bold text-zcTxt font-mono block leading-snug"><?= htmlspecialchars($o['no_invoice']) ?></span>
                                        <span class="text-[10px] text-zcMut block leading-none mt-0.5"><?= date('d/m/Y H:i', strtotime($o['created_at'])) ?></span>
                                    </div>
                                </div>
                            </td>
                            <td class="px-2 py-3.5 text-center whitespace-nowrap">
                                <span class="inline-flex items-center justify-center min-w-[76px] px-2.5 py-0.5 rounded-full text-[10px] font-bold border uppercase tracking-wider whitespace-nowrap <?= $typeCls ?>">
                                    <?= htmlspecialchars($o['tipe_transaksi']) ?>
                                </span>
                            </td>
                            <td class="px-3 py-3.5">
                                <span class="font-bold text-zcTxt block leading-snug"><?= htmlspecialchars($o['nama_penerima'] ?? $o['nama_kasir'] ?? 'Pelanggan') ?></span>
                                <span class="text-[11px] text-zcMut truncate block max-w-[180px] xl:max-w-[240px] mt-0.5" title="<?= htmlspecialchars($o['alamat_lengkap'] ?? 'Di Tempat') ?>"><?= htmlspecialchars($o['alamat_lengkap'] ?? 'Di Tempat') ?></span>
                            </td>
                            <td class="px-2.5 py-3.5 whitespace-nowrap">
                                <span class="font-semibold text-zcTxt block leading-snug"><?= $kName ?></span>
                                <span class="text-[10px] text-zcMut block leading-none mt-0.5"><?= $lName ?></span>
                            </td>
                            <td class="px-3 py-3.5 text-right whitespace-nowrap">
                                <span class="font-bold text-zcTxt block leading-snug">Rp <?= number_format($o['total_harga'], 0, ',', '.') ?></span>
                                <?php if ($o['ongkir'] > 0): ?>
                                    <span class="text-[10px] text-zcMut block leading-none mt-0.5">+Ongkir <?= number_format($o['ongkir'], 0, ',', '.') ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="px-2.5 py-3.5 text-center whitespace-nowrap">
                                <div class="flex flex-col items-center justify-center gap-1">
                                    <span class="inline-flex items-center justify-center min-w-[104px] px-3 py-1 rounded-full text-[11px] font-bold border shadow-2xs text-center whitespace-nowrap <?= $statusCls ?>">
                                        <?= htmlspecialchars($o['status_pesanan']) ?>
                                    </span>
                                    <?php if ($o['status_pesanan'] === 'Diproses'):
                                        $slaSt = $orderSlaMap[$o['id']] ?? zcGetOrderSlaState($o, $slaPolicy);
                                        if ($slaSt['phase'] === 'holiday_paused'):
                                    ?>
                                        <span class="text-[10.5px] font-medium text-slate-500 whitespace-nowrap" title="Timer SLA dijeda selama Mode Libur Toko">
                                            Dijeda (Libur)
                                        </span>
                                    <?php elseif ($slaSt['phase'] === 'extended'):
                                        $sisa48Jam = max(0, (int) floor($slaSt['rem_48_sec'] / 3600));
                                        $sisa48Mnt = max(0, (int) floor(($slaSt['rem_48_sec'] % 3600) / 60));
                                    ?>
                                        <span class="text-[10.5px] font-semibold text-slate-600 whitespace-nowrap" title="Diperpanjang +24 jam: <?= htmlspecialchars($slaSt['extension']['alasan'] ?? '') ?>">
                                            +24j &middot; Sisa <?= $sisa48Jam ?>j <?= $sisa48Mnt ?>m
                                        </span>
                                    <?php elseif ($slaSt['phase'] === 'overdue_24h' || $slaSt['phase'] === 'auto_cancel_due'):
                                        $lewatJam = max(1, (int) floor(abs($slaSt['rem_24_sec']) / 3600));
                                        $sisaAutoJ = max(0, (int) ceil($slaSt['rem_48_sec'] / 3600));
                                    ?>
                                        <span class="text-[10.5px] font-semibold text-rose-600 whitespace-nowrap" title="Lewat target 24 jam — otomatis dibatalkan sistem pada batas 48 jam">
                                            Lewat 24j (+<?= $lewatJam ?>j)
                                        </span>
                                        <?php if (!empty($o['paid_at'])): ?>
                                        <span class="text-[9.5px] text-slate-400 whitespace-nowrap">Auto-batal dlm <?= $sisaAutoJ ?>j</span>
                                        <?php endif; ?>
                                    <?php else:
                                        $sisaJamAdm = max(0, (int) floor($slaSt['rem_24_sec'] / 3600));
                                        $sisaMntAdm = max(0, (int) floor(($slaSt['rem_24_sec'] % 3600) / 60));
                                        $slaTxtCls = ($slaSt['phase'] === 'urgent_24h') ? 'text-amber-700 font-semibold' : 'text-slate-500 font-medium';
                                    ?>
                                        <span class="text-[10.5px] <?= $slaTxtCls ?> whitespace-nowrap" title="Sisa batas proses normal 1×24 jam">
                                            Sisa <?= $sisaJamAdm ?>j <?= $sisaMntAdm ?>m
                                        </span>
                                    <?php endif; endif; ?>
                                    <?php if (!empty($o['request_batal']) && $o['status_pesanan'] === 'Diproses'): ?>
                                        <span class="text-[10px] font-bold text-amber-700 whitespace-nowrap" title="Pelanggan mengajukan pembatalan & refund">
                                            Minta Batal
                                        </span>
                                    <?php elseif ($o['status_pesanan'] === 'Dibatalkan' && ($o['status_refund'] ?? '') === 'Menunggu Transfer'): ?>
                                        <span class="text-[10px] font-bold text-rose-600 whitespace-nowrap" title="Menunggu transfer refund ke rekening pelanggan">
                                            Perlu Refund
                                        </span>
                                    <?php elseif ($o['status_pesanan'] === 'Dibatalkan' && !empty($o['paid_at']) && empty($o['refund_rekening']) && stripos((string)($o['dibatalkan_oleh'] ?? ''), 'Sistem (Batas Proses') !== false): ?>
                                        <span class="text-[10px] font-semibold text-amber-700 whitespace-nowrap" title="Auto-batal >48j, menunggu pelanggan isi rekening refund">
                                            Tunggu Rek. Refund
                                        </span>
                                    <?php elseif ($o['status_pesanan'] === 'Dibatalkan' && ($o['status_refund'] ?? '') === 'Selesai'): ?>
                                        <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[9.5px] font-bold bg-emerald-100 text-emerald-800 border border-emerald-200 whitespace-nowrap">
                                            Refund Selesai
                                        </span>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td class="px-3 py-3.5 text-center whitespace-nowrap">
                                <div class="flex items-center justify-center gap-1.5">
                                    <form method="POST" class="inline m-0 shrink-0">
                                        <input type="hidden" name="aksi" value="update_status">
                                        <input type="hidden" name="id_penjualan" value="<?= $o['id'] ?>">
                                        <select name="status_pesanan" onchange="handleStatusChange(this, <?= $o['id'] ?>)" data-original="<?= $o['status_pesanan'] ?>" <?= $isFinalStatus ? 'disabled' : '' ?> class="<?= $selectCls ?>">
                                            <option value="<?= $o['status_pesanan'] ?>" selected><?= $o['status_pesanan'] ?></option>
                                            
                                            <?php if ($o['status_pesanan'] === 'Menunggu Pembayaran'): ?>
                                                <option value="Dibatalkan">Dibatalkan</option>
                                            <?php elseif ($o['status_pesanan'] === 'Diproses'): ?>
                                                <?php if ($o['metode_pengambilan'] === 'Pick-up'): ?>
                                                    <option value="Siap Diambil">Siap Diambil</option>
                                                <?php else: ?>
                                                    <option value="Dikirim">Dikirim</option>
                                                <?php endif; ?>
                                                <option value="Dibatalkan">Dibatalkan (Refund)</option>
                                            <?php elseif (in_array($o['status_pesanan'], ['Dikirim', 'Siap Diambil'])): ?>
                                                <option value="Selesai">Selesai (Force)</option>
                                            <?php endif; ?>
                                        </select>
                                    </form>
                                    <div class="inline-flex items-center gap-1.5 shrink-0" onclick="event.stopPropagation()">
                                        <a href="../pos/cetak_invoice.php?no_invoice=<?= $o['no_invoice'] ?>" target="_blank"
                                            title="Cetak Dokumen Invoice Kertas (A4)"
                                            class="inline-flex items-center justify-center gap-1.5 h-8 px-2.5 text-[11px] font-semibold bg-white hover:bg-slate-50 text-slate-700 border border-slate-300 rounded-lg shadow-2xs hover:border-slate-400 transition whitespace-nowrap">
                                            <svg class="w-3.5 h-3.5 text-slate-500 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                                            <span>Invoice</span>
                                        </a>
                                        <a href="cetak_label_pengiriman.php?no_invoice=<?= $o['no_invoice'] ?>" target="_blank"
                                            title="Cetak Stiker Label Pengiriman Thermal (100x150mm / A6)"
                                            class="inline-flex items-center justify-center gap-1.5 h-8 px-2.5 text-[11px] font-semibold bg-white hover:bg-slate-50 text-slate-700 border border-slate-300 rounded-lg shadow-2xs hover:border-slate-400 transition whitespace-nowrap">
                                            <svg class="w-3.5 h-3.5 text-slate-500 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 7h.01M7 3h5c.512 0 1.024.195 1.414.586l7 7a2 2 0 010 2.828l-7 7a2 2 0 01-2.828 0l-7-7A1.994 1.994 0 013 12V7a4 4 0 014-4z"/></svg>
                                            <span>Label Kirim</span>
                                        </a>
                                    </div>
                                </div>
                            </td>
                        </tr>
                        <tr id="detail-<?= $o['id'] ?>" class="hidden bg-slate-50/50">
                            <td colspan="7" class="px-8 py-4 border-t border-zcBrd/40 shadow-inner">
                                <div class="text-xs">
                                    <?php if (!empty($o['request_batal']) && $o['status_pesanan'] === 'Diproses'): ?>
                                    <div class="mb-3.5 p-3.5 rounded-xl bg-amber-50 border border-amber-300 text-amber-950 text-xs flex flex-col lg:flex-row lg:items-center justify-between gap-3 shadow-xs">
                                        <div class="flex items-start gap-2.5 flex-1">
                                            <svg class="w-5 h-5 text-amber-600 shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                                            <div class="w-full">
                                                <span class="font-extrabold text-amber-900 text-xs">Permohonan Pembatalan &amp; Refund dari Pelanggan:</span>
                                                <p class="font-semibold text-slate-800 mt-0.5 italic">"<?= htmlspecialchars($o['request_batal_alasan']) ?>"</p>
                                                <span class="text-amber-800 text-[11px] block mt-0.5">Diajukan: <?= !empty($o['request_batal_waktu']) ? date('d/m/Y H:i', strtotime($o['request_batal_waktu'])) . ' WIB' : '-' ?>.</span>
                                                <?php if (!empty($o['refund_rekening'])): ?>
                                                <div class="mt-2 p-2.5 rounded-lg bg-white border border-amber-200 text-slate-800 text-[11px]" onclick="event.stopPropagation()">
                                                    <div class="flex flex-wrap items-center justify-between gap-2">
                                                        <div>
                                                            <span class="text-[10px] font-bold uppercase tracking-wider text-slate-500 block">Rekening Tujuan Refund Pelanggan</span>
                                                            <span class="font-bold text-[#0f2d5a]"><?= htmlspecialchars($o['refund_bank']) ?></span>
                                                            <span class="mx-1 text-slate-300">|</span>
                                                            <span class="font-mono font-extrabold text-slate-900 select-all"><?= htmlspecialchars($o['refund_rekening']) ?></span>
                                                            <span class="mx-1 text-slate-300">|</span>
                                                            <span>a.n. <strong><?= htmlspecialchars($o['refund_atas_nama'] ?: '-') ?></strong></span>
                                                        </div>
                                                        <div class="text-right">
                                                            <span class="text-[10px] font-bold uppercase tracking-wider text-slate-500 block">Nominal Refund</span>
                                                            <span class="font-extrabold text-rose-700 text-xs">Rp <?= number_format((float)$o['total_harga'], 0, ',', '.') ?></span>
                                                        </div>
                                                    </div>
                                                    <p class="text-[10px] text-slate-500 mt-1.5 border-t border-slate-100 pt-1">Pelanggan telah menyetujui disclaimer bahwa kesalahan input nomor rekening/bank sepenuhnya merupakan tanggung jawab pelanggan.</p>
                                                </div>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                        <div class="flex items-center gap-2 shrink-0 self-end lg:self-center" onclick="event.stopPropagation()">
                                            <form method="POST" class="inline m-0" onsubmit="return confirm('Apakah Anda yakin ingin MENYETUJUI pembatalan pesanan ini? Seluruh stok fisik dan batch FEFO akan dikembalikan otomatis.');">
                                                <input type="hidden" name="aksi" value="setujui_request_batal">
                                                <input type="hidden" name="id_penjualan" value="<?= $o['id'] ?>">
                                                <button type="submit" class="px-3 py-1.5 bg-rose-600 hover:bg-rose-700 text-white font-bold text-xs rounded-lg shadow-2xs transition flex items-center gap-1.5 cursor-pointer">
                                                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                                                    <span>Setujui Pembatalan</span>
                                                </button>
                                            </form>
                                            <form method="POST" class="inline m-0" onsubmit="return confirm('Tolak permohonan pembatalan pelanggan ini? Pesanan akan tetap diproses ke pengiriman.');">
                                                <input type="hidden" name="aksi" value="tolak_request_batal">
                                                <input type="hidden" name="id_penjualan" value="<?= $o['id'] ?>">
                                                <button type="submit" class="px-3 py-1.5 bg-white hover:bg-slate-100 border border-slate-300 text-slate-700 font-bold text-xs rounded-lg shadow-2xs transition flex items-center gap-1.5 cursor-pointer">
                                                    <svg class="w-3.5 h-3.5 text-slate-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                                                    <span>Tolak &amp; Lanjut Proses</span>
                                                </button>
                                            </form>
                                        </div>
                                    </div>
                                    <?php endif; ?>

                                    <?php if ($o['status_pesanan'] === 'Diproses' && empty($o['request_batal'])):
                                        $slaDet = $orderSlaMap[$o['id']] ?? zcGetOrderSlaState($o, $slaPolicy);
                                        $detAccent = $slaDet['is_extended'] ? 'border-l-slate-500' : (($slaDet['phase'] === 'overdue_24h') ? 'border-l-rose-500' : 'border-l-slate-300');
                                    ?>
                                    <div class="mb-3 px-3.5 py-2.5 rounded-lg bg-white border border-slate-200 border-l-4 <?= $detAccent ?> text-slate-700 text-xs flex flex-col sm:flex-row sm:items-center justify-between gap-2.5" onclick="event.stopPropagation()">
                                        <div class="leading-relaxed text-[11.5px]">
                                            <?php if ($slaDet['is_extended']): ?>
                                                <span class="font-bold text-slate-900">Batas proses diperpanjang (+24 jam):</span>
                                                "<?= htmlspecialchars($slaDet['extension']['alasan']) ?>"
                                                <span class="text-slate-500">(<?= htmlspecialchars($slaDet['extension']['oleh'] ?? 'Admin') ?>, <?= !empty($slaDet['extension']['waktu']) ? date('d/m/Y H:i', strtotime($slaDet['extension']['waktu'])) : '-' ?>). Otomatis dibatalkan jika melewati batas akhir 48 jam.</span>
                                            <?php elseif ($slaDet['phase'] === 'overdue_24h'): ?>
                                                <span class="font-bold text-rose-700">Melewati target 1&times;24 jam.</span>
                                                <span class="text-slate-600">Segera proses pengiriman atau ajukan perpanjangan +24 jam disertai alasan agar tampil di halaman pelanggan (otomatis dibatalkan pada batas 48 jam).</span>
                                            <?php else: ?>
                                                <span class="font-semibold text-slate-800">Target proses 1&times;24 jam</span>
                                                <span class="text-slate-500">(batas akhir 48 jam). Ajukan perpanjangan +24 jam jika pengemasan membutuhkan waktu tambahan.</span>
                                            <?php endif; ?>
                                        </div>
                                        <?php if (!$slaDet['is_extended']): ?>
                                        <button type="button" onclick="bukaModalPerpanjangBatas(<?= (int)$o['id'] ?>, '<?= htmlspecialchars($o['no_invoice'], ENT_QUOTES) ?>')" class="px-3 py-1.5 bg-white hover:bg-slate-50 border border-slate-300 text-slate-700 font-semibold text-[11px] rounded-lg transition cursor-pointer shrink-0 whitespace-nowrap self-end sm:self-center">
                                            Perpanjang +24 Jam
                                        </button>
                                        <?php endif; ?>
                                    </div>
                                    <?php endif; ?>

                                    <?php if ($o['status_pesanan'] === 'Dibatalkan'): ?>
                                    <div class="mb-3 p-3 rounded-xl bg-rose-50 border border-rose-200 text-rose-900 text-xs flex flex-col gap-2 shadow-2xs">
                                        <div class="flex items-start gap-2">
                                            <svg class="w-4 h-4 text-rose-600 shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>
                                            <div>
                                                <span class="font-bold">Pesanan Dibatalkan:</span> <?= htmlspecialchars($o['alasan_batal'] ?: 'Pesanan dibatalkan.') ?><br>
                                                <span class="text-rose-700 text-[11px]">Dibatalkan oleh: <strong><?= htmlspecialchars($o['dibatalkan_oleh'] ?: 'Admin/Sistem') ?></strong><?= !empty($o['waktu_batal']) ? ' pada ' . date('d/m/Y H:i', strtotime($o['waktu_batal'])) . ' WIB' : '' ?>. Seluruh alokasi stok telah dipulihkan ke stok fisik &amp; batch.</span>
                                            </div>
                                        </div>
                                        <?php if (!empty($o['refund_rekening'])): ?>
                                        <div class="p-2.5 rounded-lg bg-white border border-rose-200 text-slate-800 text-[11px] flex flex-col sm:flex-row sm:items-center justify-between gap-2" onclick="event.stopPropagation()">
                                            <div>
                                                <span class="font-bold text-[#0f2d5a]">Rekening Refund:</span>
                                                <span class="font-bold"><?= htmlspecialchars($o['refund_bank']) ?></span> &mdash;
                                                <span class="font-mono font-extrabold text-slate-900 select-all"><?= htmlspecialchars($o['refund_rekening']) ?></span>
                                                (a.n. <strong><?= htmlspecialchars($o['refund_atas_nama'] ?: '-') ?></strong>)
                                                &bull; Nominal: <strong class="text-rose-700">Rp <?= number_format((float)$o['total_harga'], 0, ',', '.') ?></strong>
                                            </div>
                                            <?php if (($o['status_refund'] ?? '') === 'Menunggu Transfer'): ?>
                                            <form method="POST" class="inline m-0 shrink-0" onsubmit="return confirm('Konfirmasi bahwa dana refund sudah ditransfer ke rekening pelanggan?');">
                                                <input type="hidden" name="aksi" value="konfirmasi_refund">
                                                <input type="hidden" name="id_penjualan" value="<?= $o['id'] ?>">
                                                <button type="submit" class="px-3 py-1.5 bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-[11px] rounded-lg shadow-2xs transition cursor-pointer">
                                                    &#10003; Tandai Refund Sudah Ditransfer
                                                </button>
                                            </form>
                                            <?php elseif (($o['status_refund'] ?? '') === 'Selesai'): ?>
                                            <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-700 font-bold text-[11px] shrink-0">
                                                &#10003; Refund Selesai Ditransfer<?= !empty($o['waktu_refund']) ? ' (' . date('d/m/Y H:i', strtotime($o['waktu_refund'])) . ' WIB)' : '' ?>
                                            </span>
                                            <?php endif; ?>
                                        </div>
                                        <?php elseif (!empty($o['paid_at']) && stripos((string)($o['dibatalkan_oleh'] ?? ''), 'Sistem (Batas Proses') !== false): ?>
                                        <div class="p-2.5 rounded-lg bg-amber-50 border border-amber-200 text-amber-900 text-[11px]">
                                            <strong>Menunggu Data Rekening Refund Pelanggan:</strong> Pesanan sudah lunas (<strong>Rp <?= number_format((float)$o['total_harga'], 0, ',', '.') ?></strong>) dan dibatalkan otomatis karena melewati batas proses 48 jam. Pelanggan diminta mengisi Bank &amp; No. Rekening tujuan refund pada halaman Profil Pelanggan.
                                        </div>
                                        <?php endif; ?>
                                    </div>
                                    <?php endif; ?>
                                    <h4 class="font-bold text-zcTxt mb-2 uppercase tracking-wide border-b border-zcBrd pb-1 inline-block">Detail Item Pesanan</h4>
                                    <ul class="space-y-2 mt-2">
                                         <?php $items = $orderDetails[$o['id']] ?? []; ?>
                                        <?php foreach($items as $it): 
                                            $satBesar = !empty($it['satuan_besar']) ? $it['satuan_besar'] : 'Karton';
                                            $satKecil = !empty($it['satuan_kecil']) ? $it['satuan_kecil'] : 'Botol';
                                            $rasio = max(1, intval($it['rasio_konversi'] ?? 1));
                                            $isEcommerce = in_array(strtolower($o['tipe_transaksi'] ?? ''), ['ecommerce', 'online']);

                                            // Format badge Qty: Tampilkan kedua satuan untuk transaksi e-commerce (satuan besar)
                                            if ($isEcommerce && $rasio > 1) {
                                                $totalPcs = $it['qty'] * $rasio;
                                                $qtyLabel = $it['qty'] . ' ' . $satBesar . ' (' . number_format($totalPcs) . ' ' . $satKecil . ')';
                                            } else {
                                                $qtyLabel = 'x' . $it['qty'] . ' ' . $satKecil;
                                            }

                                            // Format label fisik logistik agar jelas (misal 1 Karton = 50 Botol)
                                            $rawLogistik = trim($it['catatan_logistik'] ?? '');
                                            $displayLogistik = $rawLogistik;
                                            $cleanBarcodeInstruksi = $rawLogistik ? explode(' ', $rawLogistik)[0] : '';
                                            $cleanBarcodeInstruksi = trim(explode('(', $cleanBarcodeInstruksi)[0]);

                                            // Bangun map expiry per no_batch
                                            $expMap = [];
                                            if (!empty($it['all_exp_info'])) {
                                                foreach (explode(';;', $it['all_exp_info']) as $expRow) {
                                                    $expPair = explode('::', $expRow);
                                                    if (count($expPair) === 2) {
                                                        $expMap[strtoupper(trim($expPair[0]))] = trim($expPair[1]);
                                                    }
                                                }
                                            }

                                            // Ekstrak semua kode batch bersih tanpa embel-embel keterangan satuan
                                            $cleanBatchesList = [];
                                            $packItems = [];
                                            if (!empty($rawLogistik)) {
                                                $parts = array_map('trim', explode(',', $rawLogistik));
                                                $formattedParts = [];
                                                foreach ($parts as $pPart) {
                                                    $bCode = '';
                                                    $qtyTxt = '';
                                                    if (preg_match('/^([^\(]+)\s*\((\d+)x\)$/i', $pPart, $mLog)) {
                                                        $bCode = trim($mLog[1]);
                                                        $pcsVal = intval($mLog[2]);
                                                        if ($isEcommerce && $rasio > 1 && $pcsVal >= $rasio) {
                                                            $dusVal = floor($pcsVal / $rasio);
                                                            $qtyTxt = "{$dusVal} {$satBesar} = {$pcsVal} {$satKecil}";
                                                            $formattedParts[] = $bCode . " ({$qtyTxt})";
                                                        } else {
                                                            $qtyTxt = "{$pcsVal} {$satKecil}";
                                                            $formattedParts[] = $bCode . " ({$qtyTxt})";
                                                        }
                                                    } elseif (preg_match('/^([^\(]+)\s*\((.*?)\)$/i', $pPart, $mLog)) {
                                                        $bCode = trim($mLog[1]);
                                                        $qtyTxt = trim($mLog[2]);
                                                        $formattedParts[] = $pPart;
                                                    } else {
                                                        $bCode = trim($pPart);
                                                        if ($isEcommerce && $rasio > 1) {
                                                            $totalPcs = $it['qty'] * $rasio;
                                                            $qtyTxt = "{$it['qty']} {$satBesar} = {$totalPcs} {$satKecil}";
                                                            $formattedParts[] = $pPart . " ({$qtyTxt})";
                                                        } else {
                                                            $qtyTxt = "{$it['qty']} {$satKecil}";
                                                            $formattedParts[] = $pPart;
                                                        }
                                                    }

                                                    $cb = trim(preg_replace('/\s*\(.*?\)/', '', $bCode));
                                                    $cb = trim(preg_replace('/\[.*?\]/', '', $cb));
                                                    if ($cb) {
                                                        $cleanBatchesList[] = $cb;
                                                        $bExp = $expMap[strtoupper($cb)] ?? ($it['exp_info'] ?? '');
                                                        $packItems[] = [
                                                            'batch' => $cb,
                                                            'qtyText' => $qtyTxt,
                                                            'instruksi' => $cb . ($qtyTxt ? " ({$qtyTxt})" : ""),
                                                            'expInfo' => $bExp
                                                        ];
                                                    }
                                                }
                                                $displayLogistik = implode(', ', $formattedParts);
                                            }

                                            if (empty($packItems) && !empty($cleanBarcodeInstruksi)) {
                                                $bExp = $expMap[strtoupper($cleanBarcodeInstruksi)] ?? ($it['exp_info'] ?? '');
                                                $packItems[] = [
                                                    'batch' => $cleanBarcodeInstruksi,
                                                    'qtyText' => '',
                                                    'instruksi' => $cleanBarcodeInstruksi,
                                                    'expInfo' => $bExp
                                                ];
                                            }
                                            $cleanBatchesAttr = implode(',', $cleanBatchesList);
                                        ?>
                                            <li class="item-packing flex flex-col bg-white p-2.5 rounded-lg border border-zcBrd shadow-sm" 
                                                data-id-variasi="<?= $it['id_variasi'] ?>" 
                                                data-qty="<?= $it['qty'] ?>"
                                                data-batches="<?= htmlspecialchars(strtolower($it['valid_batches'] ?? '')) ?>"
                                                data-kategori="<?= htmlspecialchars($it['kategori']) ?>"
                                                data-instruksi="<?= htmlspecialchars($displayLogistik ?: $cleanBarcodeInstruksi) ?>"
                                                data-clean-batches="<?= htmlspecialchars(strtolower($cleanBatchesAttr ?: $cleanBarcodeInstruksi)) ?>"
                                                data-expired-batches="<?= htmlspecialchars(strtolower($it['expired_batches'] ?? '')) ?>"
                                                data-exp-info="<?= htmlspecialchars($it['exp_info'] ?? '') ?>"
                                                data-pack-items="<?= htmlspecialchars(json_encode($packItems)) ?>">
                                                <div class="flex justify-between items-center">
                                                    <span class="font-bold text-slate-700"><?= htmlspecialchars($it['nama_produk'] . ' - ' . $it['nama_variasi']) ?></span>
                                                    <span class="font-semibold text-slate-700 <?= ($isEcommerce && $rasio > 1) ? 'bg-blue-50 border-blue-200 text-blue-800' : 'bg-slate-100 border-slate-200 text-slate-600' ?> px-2.5 py-0.5 rounded border"><?= htmlspecialchars($qtyLabel) ?></span>
                                                </div>
                                                <?php if(!empty($displayLogistik)): ?>
                                                    <?php 
                                                        $expTxt = '';
                                                        if (!empty($it['exp_info'])) {
                                                            $expParts = explode('|', $it['exp_info']);
                                                            $expTxt = "Exp: " . ($expParts[0] ?? '-') . " / Sisa " . ($expParts[1] ?? '0') . " Hari";
                                                        }
                                                    ?>
                                                    <div class="mt-2 flex flex-col sm:flex-row sm:items-center justify-between gap-2 p-2 bg-rose-50 border border-rose-200 rounded-md">
                                                        <div class="flex items-center gap-1.5">
                                                            <svg class="w-4 h-4 text-rose-600 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                                                            <span class="text-[12px] font-bold text-rose-700 tracking-tight">AMBIL FISIK: <span class="font-mono bg-white px-1.5 py-0.5 rounded border border-rose-300"><?= htmlspecialchars($displayLogistik) ?></span></span>
                                                        </div>
                                                        <?php if ($expTxt): ?>
                                                            <span class="text-[11px] text-emerald-700 font-extrabold bg-emerald-50 px-2 py-0.5 rounded border border-emerald-200 w-fit"><?= $expTxt ?></span>
                                                        <?php elseif (($it['kategori'] ?? '') === 'Alat Kesehatan' && in_array($o['status_pesanan'], ['Selesai', 'Dikirim'], true) && !empty($cleanBatchesList[0])): ?>
                                                            <a href="../inventori/logistik_medis.php?tab=sn&amp;id_variasi=<?= (int)$it['id_variasi'] ?>&amp;sn=<?= urlencode($o['no_invoice']) ?>" onclick="event.stopPropagation()" class="text-[11px] font-semibold text-slate-700 hover:text-[#0f2d5a] underline underline-offset-2 whitespace-nowrap w-fit">
                                                                Cek Garansi / Retur SN (<?= count($cleanBatchesList) ?> Unit) &rarr;
                                                            </a>
                                                        <?php endif; ?>
                                                    </div>
                                                <?php endif; ?>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>

                                    <!-- Tombol Aksi Lanjutkan Status Langsung di Detail Pesanan -->
                                    <div class="mt-4 pt-3 border-t border-zcBrd flex flex-col lg:flex-row lg:items-center justify-between gap-2.5">
                                        <div class="text-[11px] text-zcMut">
                                            Metode Pengambilan: <strong class="text-slate-800"><?= htmlspecialchars($o['metode_pengambilan']) ?></strong> • 
                                            Layanan: <strong class="text-slate-800"><?= htmlspecialchars($o['kurir'] ?? 'Direct') ?> (<?= htmlspecialchars($o['layanan'] ?? 'Standard') ?>)</strong>
                                        </div>
                                        <div class="flex flex-wrap items-center gap-2">
                                            <!-- Tombol Cetak Dokumen -->
                                            <a href="../pos/cetak_invoice.php?no_invoice=<?= $o['no_invoice'] ?>" target="_blank"
                                                class="px-3 py-1.5 bg-white hover:bg-slate-100 text-slate-700 border border-slate-300 rounded-xl text-xs font-semibold transition inline-flex items-center gap-1.5 shadow-2xs whitespace-nowrap">
                                                <svg class="w-4 h-4 text-slate-500 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                                                Cetak Invoice (Kertas)
                                            </a>
                                            <a href="cetak_label_pengiriman.php?no_invoice=<?= $o['no_invoice'] ?>" target="_blank"
                                                class="px-3 py-1.5 bg-amber-50 hover:bg-amber-100 text-amber-800 border border-amber-300 rounded-xl text-xs font-bold transition inline-flex items-center gap-1.5 shadow-2xs whitespace-nowrap">
                                                <svg class="w-4 h-4 text-amber-600 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 7h.01M7 3h5c.512 0 1.024.195 1.414.586l7 7a2 2 0 010 2.828l-7 7a2 2 0 01-2.828 0l-7-7A1.994 1.994 0 013 12V7a4 4 0 014-4z"/></svg>
                                                Cetak Label Kirim (Stiker Thermal)
                                            </a>
                                            <?php if ($o['status_pesanan'] === 'Diproses'): ?>
                                                <?php if ($o['metode_pengambilan'] === 'Pick-up'): ?>
                                                    <button type="button" onclick="triggerStatusFromDetail(<?= $o['id'] ?>, 'Siap Diambil')" 
                                                        class="px-3.5 py-1.5 bg-emerald-600 hover:bg-emerald-700 text-white rounded-xl text-xs font-bold transition inline-flex items-center gap-1.5 shadow-2xs whitespace-nowrap cursor-pointer">
                                                        Lanjutkan: Siapkan Pesanan untuk Ambil di Toko
                                                    </button>
                                                <?php else: ?>
                                                    <button type="button" onclick="triggerStatusFromDetail(<?= $o['id'] ?>, 'Dikirim')" 
                                                        class="px-3.5 py-1.5 bg-zc hover:bg-zcHv text-white rounded-xl text-xs font-bold transition inline-flex items-center gap-1.5 shadow-2xs whitespace-nowrap cursor-pointer">
                                                        Lanjutkan: Siapkan Pengiriman Pesanan (Kirim)
                                                    </button>
                                                <?php endif; ?>
                                            <?php elseif (in_array($o['status_pesanan'], ['Dikirim', 'Siap Diambil'])): ?>
                                                <button type="button" onclick="triggerStatusFromDetail(<?= $o['id'] ?>, 'Selesai')" 
                                                    class="px-3.5 py-1.5 bg-emerald-600 hover:bg-emerald-700 text-white rounded-xl text-xs font-bold transition inline-flex items-center gap-1.5 shadow-2xs whitespace-nowrap cursor-pointer">
                                                    Selesaikan Pesanan
                                                </button>
                                            <?php elseif ($o['status_pesanan'] === 'Menunggu Pembayaran'): ?>
                                                <button type="button" onclick="triggerStatusFromDetail(<?= $o['id'] ?>, 'Dibatalkan')" 
                                                    class="px-3.5 py-1.5 bg-rose-50 hover:bg-rose-100 text-rose-700 border border-rose-300 rounded-xl text-xs font-bold transition inline-flex items-center gap-1.5 shadow-2xs whitespace-nowrap cursor-pointer">
                                                    Batalkan Pesanan
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<style>
/* Fix live camera viewport - menghilangkan potongan & garis hitam samping */
#pack_camera_view { width: 100% !important; overflow: hidden !important; border-radius: 0.75rem !important; background: #0f172a !important; }
#pack_camera_view video {
    width: 100% !important;
    height: auto !important;
    max-height: clamp(180px, 34vh, 250px) !important;
    object-fit: cover !important;
    border-radius: 0.75rem !important;
    display: block !important;
    margin: 0 auto !important;
}
#pack_camera_view canvas { border-radius: 0.75rem !important; }
#pack_camera_view #qr-shaded-region { border-radius: 0.75rem !important; }
/* Pastikan popup notifikasi SweetAlert2 SELALU tampil di atas modal kamera */
.swal2-container { z-index: 20000 !important; }
</style>

<!-- Modal Live Barcode Scanner Kamera untuk Verifikasi Packing E-Commerce -->
<div id="pack_camera_modal" class="fixed inset-0 z-50 hidden bg-slate-900/80 backdrop-blur-sm flex items-center justify-center p-2 sm:p-4">
    <div class="bg-white w-full max-w-lg max-h-[94vh] flex flex-col rounded-2xl shadow-2xl overflow-hidden transform transition-all scale-95 opacity-0 duration-200 border border-slate-200" id="pack_camera_modal_content">
        <!-- Header Modal -->
        <div class="bg-gradient-to-r from-indigo-600 to-blue-600 px-4 py-3 flex items-center justify-between text-white shrink-0">
            <div class="flex items-center gap-2.5">
                <div class="w-8 h-8 rounded-lg bg-white/20 flex items-center justify-center shrink-0">
                    <svg class="w-4 h-4 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 9a2 2 0 012-2h.93a2 2 0 001.664-.89l.812-1.22A2 2 0 0110.07 4h3.86a2 2 0 011.664.89l.812 1.22A2 2 0 0018.07 7H19a2 2 0 012 2v9a2 2 0 01-2 2H5a2 2 0 01-2-2V9z"/><circle cx="12" cy="13" r="3"/></svg>
                </div>
                <div>
                    <h3 class="font-bold text-sm leading-tight">Live Barcode Scanner Kamera (E-Commerce)</h3>
                    <p class="text-[11px] text-blue-100">Scan barcode batch obat / nomor seri (SN) langsung via webcam</p>
                </div>
            </div>
            <button type="button" onclick="closePackCameraModal()" class="text-blue-100 hover:text-white transition p-1">
                <svg class="w-5 h-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
            </button>
        </div>

        <div class="p-3.5 sm:p-4 space-y-3 overflow-y-auto flex-1 min-h-0">
            <!-- Camera Viewport Box -->
            <div class="relative bg-slate-900 rounded-xl overflow-hidden shadow-inner border-2 border-slate-700 min-h-[180px] flex items-center justify-center">
                <div id="pack_camera_view" class="w-full"></div>
                <div id="pack_camera_loading" class="text-center p-4 text-white text-xs">
                    <div class="inline-block w-8 h-8 border-4 border-white/20 border-t-white rounded-full animate-spin mb-2"></div>
                    <p>Menghubungkan ke kamera...</p>
                </div>
            </div>

            <!-- Device Selector & Status Badge -->
            <div class="flex items-center justify-between gap-3 text-xs">
                <div class="flex-1 min-w-0">
                    <label class="block text-[11px] font-bold text-slate-500 mb-1">Pilih Perangkat Kamera:</label>
                    <select id="pack_camera_select" onchange="changePackCamera(this.value)" class="w-full bg-slate-50 border border-slate-200 rounded-lg px-2.5 py-1.5 text-xs text-slate-700 font-semibold focus:outline-none focus:border-indigo-500">
                        <option value="">Deteksi kamera...</option>
                    </select>
                </div>
                <div class="text-right shrink-0">
                    <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[10px] font-bold bg-emerald-100 text-emerald-800" id="pack_scan_status_badge">
                        <span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span>
                        <span>Scanner Aktif</span>
                    </span>
                </div>
            </div>

            <!-- Checklist Status Barang yang Harus Di-scan -->
            <div class="bg-slate-50 border border-slate-200 rounded-xl p-2.5">
                <div class="text-[11px] font-bold text-slate-700 mb-1.5 flex items-center justify-between">
                    <span>Daftar Verifikasi Barang:</span>
                    <span id="pack_progress_text" class="text-indigo-600 font-extrabold text-[11px]">0 / 0 Selesai</span>
                </div>
                <div id="pack_camera_items_list" class="space-y-1.5 max-h-28 overflow-y-auto pr-1 text-xs">
                    <!-- Dinamis terisi dari pendingItems -->
                </div>
            </div>

            <!-- Last Scanned Info Card -->
            <div id="pack_last_scanned_box" class="p-2.5 rounded-xl bg-blue-50 border border-blue-200 text-xs text-blue-900 flex items-center justify-between gap-2">
                <div class="min-w-0">
                    <span id="pack_last_scanned_label" class="text-[10px] font-bold text-blue-600 uppercase tracking-wider block">Hasil Scan Terakhir:</span>
                    <span id="pack_last_scanned_code" class="font-mono font-bold text-sm text-slate-800 block truncate">-</span>
                </div>
                <span id="pack_last_scanned_time" class="text-[11px] text-slate-500 font-medium shrink-0">Belum ada scan</span>
            </div>
        </div>

        <div class="px-4 py-3 border-t border-slate-200 bg-slate-50 flex flex-wrap justify-between items-center gap-2 shrink-0">
            <span class="text-[11px] text-slate-500">Tahan stiker &plusmn;20&ndash;30 cm agar tidak buram</span>
            <div class="flex items-center gap-2">
                <input type="file" id="pack_file_scanner_input" accept="image/*" class="hidden" onchange="scanPackBarcodeFromFile(this)">
                <label for="pack_file_scanner_input" class="cursor-pointer px-3 py-2 rounded-xl text-xs font-bold bg-indigo-50 hover:bg-indigo-100 text-indigo-700 border border-indigo-200 transition inline-flex items-center gap-1.5">
                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                    <span>Upload Foto Barcode</span>
                </label>
                <button type="button" onclick="closePackCameraModal()" class="px-4 py-2 rounded-xl text-xs font-bold bg-slate-200 hover:bg-slate-300 text-slate-700 transition">
                    Tutup Scanner
                </button>
            </div>
        </div>
    </div>
</div>

<script>
let currentTypeFilter = 'semua';
let currentStatusFilter = 'semua';

function setActiveTabBtn(btn) {
    document.querySelectorAll('.tab-btn').forEach(b => {
        b.className = 'tab-btn px-3.5 py-2 text-xs font-bold rounded-lg transition text-slate-500 hover:text-zcTxt hover:bg-slate-50 flex items-center gap-1.5';
    });
    if (btn) {
        btn.className = 'tab-btn px-3.5 py-2 text-xs font-bold rounded-lg transition bg-slate-800 text-white shadow-md shadow-slate-800/20 flex items-center gap-1.5';
    }
}

function applyOrderFilters() {
    let count = 0;
    document.querySelectorAll('.order-row').forEach(row => {
        const id = row.getAttribute('onclick').match(/\d+/)[0];
        const detailRow = document.getElementById('detail-' + id);

        const matchType = (currentTypeFilter === 'semua')
            || (currentTypeFilter === 'diproses' && row.dataset.status === 'Diproses')
            || (row.dataset.tipe === currentTypeFilter);

        let matchStatus = true;
        if (currentStatusFilter === 'minta_batal') {
            matchStatus = (row.dataset.status === 'Diproses' && row.dataset.reqBatal === '1');
        } else if (currentStatusFilter === 'perlu_refund') {
            matchStatus = (row.dataset.status === 'Dibatalkan' && row.dataset.refund === 'Menunggu Transfer');
        } else if (currentStatusFilter === 'lewat_24j') {
            matchStatus = (row.dataset.overdue === '1');
        } else if (currentStatusFilter === 'auto_norek') {
            matchStatus = (row.dataset.autoNorek === '1');
        } else if (currentStatusFilter !== 'semua') {
            matchStatus = (row.dataset.status === currentStatusFilter);
        }

        if (matchType && matchStatus) {
            row.style.display = '';
            count++;
        } else {
            row.style.display = 'none';
            if (detailRow) detailRow.classList.add('hidden');
        }
    });
    document.getElementById('lbl_count').innerText = count;
}

function filterType(type, btn) {
    currentTypeFilter = type;
    setActiveTabBtn(btn);
    if (type === 'diproses') {
        currentStatusFilter = 'semua';
        const sel = document.getElementById('filter_status');
        if (sel) sel.value = 'semua';
    }
    applyOrderFilters();
}

function filterByStatus(statusVal) {
    currentStatusFilter = statusVal;
    if (currentTypeFilter === 'diproses' && statusVal !== 'semua' && statusVal !== 'Diproses' && statusVal !== 'minta_batal' && statusVal !== 'lewat_24j') {
        currentTypeFilter = 'semua';
        setActiveTabBtn(document.getElementById('tab-semua'));
    }
    applyOrderFilters();
}

document.addEventListener('DOMContentLoaded', function() {
    const params = new URLSearchParams(window.location.search);
    const f = params.get('filter');
    const st = params.get('status');
    const expand = params.get('expand');
    const targetInv = params.get('invoice');

    if (f === 'diproses') {
        const btn = document.getElementById('tab-diproses');
        if (btn) filterType('diproses', btn);
    } else if (f === 'ecommerce' || f === 'pos') {
        const btn = document.querySelector(`.tab-btn[data-target="${f}"]`);
        if (btn) filterType(f, btn);
    }

    if (st) {
        const sel = document.getElementById('filter_status');
        if (sel && Array.from(sel.options).some(opt => opt.value === st)) {
            sel.value = st;
            filterByStatus(st);
        }
    }

    if (expand === '1' || targetInv) {
        const visibleRows = Array.from(document.querySelectorAll('.order-row')).filter(r => r.style.display !== 'none');
        let toExpand = [];
        if (targetInv) {
            toExpand = visibleRows.filter(r => r.dataset.invoice === targetInv);
        } else if (visibleRows.length > 0) {
            // Auto-expand semua jika <= 3 baris, atau baris pertama jika lebih dari 3 agar tetap rapi
            toExpand = visibleRows.length <= 3 ? visibleRows : [visibleRows[0]];
        }
        toExpand.forEach((row, idx) => {
            const id = row.dataset.id || (row.getAttribute('onclick').match(/\d+/) || [])[0];
            if (!id) return;
            const detailRow = document.getElementById('detail-' + id);
            if (detailRow && detailRow.classList.contains('hidden')) {
                toggleDetail(id);
            }
            if (idx === 0) {
                row.classList.add('bg-sky-50/70');
                setTimeout(() => row.scrollIntoView({ behavior: 'smooth', block: 'center' }), 80);
            }
        });
    }
});

function toggleDetail(id) {
    const detailRow = document.getElementById('detail-' + id);
    const icon = document.getElementById('icon-' + id);
    if (detailRow.classList.contains('hidden')) {
        detailRow.classList.remove('hidden');
        icon.style.transform = 'rotate(90deg)';
    } else {
        detailRow.classList.add('hidden');
        icon.style.transform = 'rotate(0deg)';
    }
}

// LOGIKA PACKING & VERIFIKASI BARCODE E-COMMERCE
let activeOrderId = null;
let activeForm = null;
let pendingItems = [];

function handleStatusChange(selectEl, orderId) {
    var newStatus = selectEl.value;
    var origStatus = selectEl.getAttribute('data-original');
    
    if (newStatus === 'Dikirim' || newStatus === 'Siap Diambil' || newStatus === 'Selesai') {
        if (<?= $sesiOpnameAktif ? 'true' : 'false' ?>) {
            alert('Aksi pengiriman/penyelesaian dibekukan sementara karena Sesi Stok Opname (<?= htmlspecialchars($sesiOpnameAktif['kode_sesi'] ?? '') ?>) sedang aktif.');
            selectEl.value = origStatus;
            return;
        }
    }
    
    if (newStatus === 'Dikirim' || newStatus === 'Siap Diambil') {
        activeOrderId = orderId;
        activeForm = selectEl.closest('form');
        
        pendingItems = [];
        var ul = document.querySelector('#detail-' + orderId + ' ul');
        if (!ul) {
            alert('Detail item tidak ditemukan.');
            selectEl.value = origStatus;
            return;
        }
        
        var lis = ul.querySelectorAll('li.item-packing');
        lis.forEach(function(li) {
            var nama = li.querySelector('span.font-bold.text-slate-700').innerText;
            var packItemsAttr = li.getAttribute('data-pack-items');
            var packItemsData = [];
            if (packItemsAttr) {
                try {
                    packItemsData = JSON.parse(packItemsAttr);
                } catch(e) {}
            }
            
            var id_variasi = li.getAttribute('data-id-variasi');
            var totalQty = li.getAttribute('data-qty');
            var validBatches = (li.getAttribute('data-batches') || "").split(",").map(s => s.trim().toLowerCase()).filter(Boolean);
            var expiredBatches = (li.getAttribute('data-expired-batches') || '').toLowerCase().split(',').map(s => s.trim()).filter(Boolean);
            var kategori = li.getAttribute('data-kategori') || "";
            
            if (packItemsData && packItemsData.length > 0) {
                packItemsData.forEach(function(pi) {
                    var cb = (pi.batch || '').trim();
                    pendingItems.push({
                        id_variasi: id_variasi,
                        qty: totalQty,
                        nama: nama,
                        instruksi: pi.instruksi || cb,
                        cleanBatch: cb,
                        cleanBatches: cb ? [cb.toLowerCase()] : [],
                        qtyText: pi.qtyText || '',
                        expiredBatches: expiredBatches,
                        expInfo: pi.expInfo || '',
                        validBatches: validBatches,
                        kategori: kategori,
                        verified: false,
                        scannedBatch: null
                    });
                });
            } else {
                var instruksi = li.getAttribute('data-instruksi') || '';
                var cleanBatches = (li.getAttribute('data-clean-batches') || '').toLowerCase().split(',').map(s => s.trim()).filter(Boolean);
                if (!instruksi) {
                    var insSpan = li.querySelector('span.text-rose-700');
                    if (insSpan) {
                        instruksi = insSpan.innerText.replace(/\(AMBIL FISIK:|\(INSTRUKSI AMBIL FISIK:|AMBIL FISIK:/gi, '').replace(/\)/g, '').trim();
                    }
                }
                pendingItems.push({
                    id_variasi: id_variasi,
                    qty: totalQty,
                    nama: nama,
                    instruksi: instruksi,
                    cleanBatch: cleanBatches[0] || '',
                    cleanBatches: cleanBatches,
                    qtyText: '',
                    expiredBatches: expiredBatches,
                    expInfo: li.getAttribute('data-exp-info') || '',
                    validBatches: validBatches,
                    kategori: kategori,
                    verified: false,
                    scannedBatch: null
                });
            }
        });
        
        showPackingModal(newStatus);
        selectEl.value = origStatus; // reset sementara
    } else if (newStatus === 'Dibatalkan') {
        var form = selectEl.closest('form');
        Swal.fire({
            title: 'Batalkan Pesanan Ini?',
            html: `
                <div class="text-left text-xs text-slate-700">
                    <p class="mb-3 text-slate-500 font-medium">Pilih alasan pembatalan pesanan ini oleh staf/admin:</p>
                    <div class="space-y-2 mb-3">
                        <label class="flex items-center gap-2 p-2 rounded-lg border border-slate-200 hover:bg-slate-50 cursor-pointer">
                            <input type="radio" name="admin_alasan" value="Stok fisik rusak / cacat / tidak memenuhi standar mutu" class="text-zc focus:ring-zc" checked onchange="toggleAdminLainnya(false)">
                            <span class="font-medium text-slate-700">Stok fisik rusak / cacat / tidak memenuhi standar mutu</span>
                        </label>
                        <label class="flex items-center gap-2 p-2 rounded-lg border border-slate-200 hover:bg-slate-50 cursor-pointer">
                            <input type="radio" name="admin_alasan" value="Pelanggan meminta pembatalan langsung" class="text-zc focus:ring-zc" onchange="toggleAdminLainnya(false)">
                            <span class="font-medium text-slate-700">Pelanggan meminta pembatalan langsung (WhatsApp/Telepon)</span>
                        </label>
                        <label class="flex items-center gap-2 p-2 rounded-lg border border-slate-200 hover:bg-slate-50 cursor-pointer">
                            <input type="radio" name="admin_alasan" value="Pembeli tidak responsif / Alamat tidak valid" class="text-zc focus:ring-zc" onchange="toggleAdminLainnya(false)">
                            <span class="font-medium text-slate-700">Pembeli tidak responsif / Alamat pengiriman tidak valid</span>
                        </label>
                        <label class="flex items-center gap-2 p-2 rounded-lg border border-slate-200 hover:bg-slate-50 cursor-pointer">
                            <input type="radio" name="admin_alasan" value="Lainnya" class="text-zc focus:ring-zc" onchange="toggleAdminLainnya(true)">
                            <span class="font-medium text-slate-700">Alasan lainnya...</span>
                        </label>
                    </div>
                    <div id="admin_lainnya_box" class="hidden">
                        <label class="block text-[11px] font-bold text-slate-600 mb-1">Tuliskan keterangan pembatalan: *</label>
                        <textarea id="admin_alasan_detail" rows="2" placeholder="Tuliskan alasan pembatalan..." class="w-full text-xs border border-slate-300 rounded-lg p-2 focus:outline-none focus:border-zc"></textarea>
                    </div>
                </div>
            `,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#e11d48',
            cancelButtonColor: '#64748b',
            confirmButtonText: 'Ya, Batalkan Pesanan',
            cancelButtonText: 'Kembali',
            customClass: {
                popup: 'rounded-2xl',
                confirmButton: 'rounded-xl font-bold text-xs px-4 py-2',
                cancelButton: 'rounded-xl font-bold text-xs px-4 py-2'
            },
            preConfirm: () => {
                const selected = document.querySelector('input[name="admin_alasan"]:checked');
                if (!selected) {
                    Swal.showValidationMessage('Harap pilih salah satu alasan pembatalan.');
                    return false;
                }
                const kategori = selected.value;
                const detail = (document.getElementById('admin_alasan_detail')?.value || '').trim();
                if (kategori === 'Lainnya' && !detail) {
                    Swal.showValidationMessage('Harap tuliskan alasan pembatalan pada kolom teks.');
                    return false;
                }
                return { kategori, detail };
            }
        }).then((result) => {
            if (result.isConfirmed) {
                let inpKat = form.querySelector('input[name="alasan_kategori"]');
                if (!inpKat) {
                    inpKat = document.createElement('input');
                    inpKat.type = 'hidden';
                    inpKat.name = 'alasan_kategori';
                    form.appendChild(inpKat);
                }
                inpKat.value = result.value.kategori;

                let inpDet = form.querySelector('input[name="alasan_detail"]');
                if (!inpDet) {
                    inpDet = document.createElement('input');
                    inpDet.type = 'hidden';
                    inpDet.name = 'alasan_detail';
                    form.appendChild(inpDet);
                }
                inpDet.value = result.value.detail;

                form.submit();
            } else {
                selectEl.value = origStatus;
            }
        });
    } else {
        if(confirm('Ubah status pesanan ini?')) selectEl.form.submit();
        else selectEl.value = origStatus;
    }
}

function toggleAdminLainnya(show) {
    const box = document.getElementById('admin_lainnya_box');
    if (box) {
        if (show) box.classList.remove('hidden');
        else box.classList.add('hidden');
    }
}

function triggerStatusFromDetail(orderId, targetStatus) {
    var selectEl = document.querySelector('select[name="status_pesanan"][onchange*="' + orderId + '"]');
    if (selectEl) {
        selectEl.value = targetStatus;
        handleStatusChange(selectEl, orderId);
    }
}

function showPackingModal(targetStatus) {
    let html = `<div class="text-left">`;
    html += `<div class="bg-indigo-50 border border-indigo-100 rounded-xl p-4 mb-4">
                <div class="flex items-center gap-3">
                    <div class="w-10 h-10 bg-indigo-100 rounded-full flex items-center justify-center shrink-0">
                        <svg class="w-5 h-5 text-indigo-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"></path></svg>
                    </div>
                    <div>
                        <h4 class="text-sm font-bold text-indigo-900">Validasi Fisik Paket (Logika FEFO)</h4>
                        <p class="text-xs text-indigo-700 mt-0.5">Wajib men-scan barcode batch kardus terdekat sebelum pesanan <b>${targetStatus}</b>.</p>
                    </div>
                </div>
             </div>`;
             
    html += `<div class="space-y-3 max-h-[40vh] overflow-y-auto pr-2 custom-scrollbar mb-5">`;
    
    pendingItems.forEach((it, idx) => {
        let isVerified = it.verified;
        let borderCls = isVerified ? "border-emerald-500 bg-emerald-50/30" : "border-slate-200 bg-white shadow-sm";
        let iconHtml = isVerified 
            ? `<div class="w-8 h-8 rounded-full bg-emerald-100 flex items-center justify-center shrink-0"><svg class="w-4 h-4 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M5 13l4 4L19 7"></path></svg></div>`
            : `<div class="w-8 h-8 rounded-full bg-slate-100 border border-slate-200 flex items-center justify-center shrink-0"><span class="text-slate-400 text-xs font-bold">${idx + 1}</span></div>`;
            
        // Pisahkan nama instruksi dan keterangan Qty
        let cleanInstruksi = it.cleanBatch || it.instruksi.split('(')[0].replace(/\[.*?\]/g, "").trim(); 
        let qtyText = it.qtyText ? `<span class="bg-amber-100 text-amber-800 px-2 py-0.5 rounded text-[10px] ml-1 font-bold">${it.qtyText}</span>` : "";
        
        let expBadge = "";
        if (it.expInfo) {
            let expParts = it.expInfo.split('|');
            expBadge = `<span class="inline-flex items-center px-2 py-0.5 rounded text-[11px] font-bold bg-emerald-50 text-emerald-800 border border-emerald-300">Exp: ${expParts[0]} (${expParts[1]} Hari)</span>
                        <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[9px] font-black bg-blue-50 text-blue-700 border border-blue-200 uppercase">Rekomendasi FEFO</span>`;
        }
            
        let rec = cleanInstruksi ? `<div class="flex items-center gap-1.5 flex-wrap"><span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-bold bg-blue-100 text-blue-900 border border-blue-200 tracking-wide font-mono">${cleanInstruksi}</span> ${qtyText} ${expBadge}</div>` : "<span class=\"text-slate-400 text-xs italic\">Non-Batch</span>";

        let scannedDisplay = "";
        if (isVerified && it.scannedBatch) {
            let isDiff = it.scannedBatch.toLowerCase() !== cleanInstruksi.toLowerCase();
            let isAnomaly = isDiff && it.kategori !== 'Alat Kesehatan';
            let badgeClass = isAnomaly ? "bg-rose-100 text-rose-800 border-rose-300" : "bg-emerald-100 text-emerald-800 border-emerald-300";
            let warningIcon = isAnomaly ? `<svg class="w-3 h-3 text-rose-600 inline mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path></svg>` : "";
            let anomalyText = isAnomaly ? `<span class="text-[10px] text-rose-600 font-bold ml-1">(TIDAK SESUAI FEFO)</span>` : (isDiff ? `<span class="text-[10px] text-emerald-600 font-bold ml-1">(DITUKAR)</span>` : "");
            
            scannedDisplay = `<div class="mt-2 flex items-center gap-2">
                <span class="text-[11px] text-slate-500 font-medium">Fisik Ter-scan:</span>
                <span class="inline-flex items-center px-2 py-0.5 rounded text-[11px] font-bold ${badgeClass} border tracking-wide font-mono">${warningIcon}${it.scannedBatch}</span>
                ${anomalyText}
            </div>`;
        }

        html += `
        <div class="flex items-start gap-3 p-3 rounded-xl border transition-all duration-300 ${borderCls}">
            ${iconHtml}
            <div class="flex-1 min-w-0">
                <h4 class="text-[13px] font-bold text-slate-800 leading-tight truncate">${it.nama}</h4>
                <div class="mt-1.5 flex items-center gap-2">
                    <span class="text-[11px] text-slate-500 font-medium">Rekomendasi:</span>
                    ${rec}
                </div>
                ${scannedDisplay}
            </div>
            <div class="shrink-0 text-right">
                <span class="block text-xs font-bold ${isVerified ? "text-emerald-600" : "text-slate-400"}">${isVerified ? "SELESAI" : "MENUNGGU"}</span>
            </div>
        </div>`;
    });
    html += `</div>`;
    
    html += `<div class="mt-3 flex flex-col sm:flex-row items-stretch sm:items-center gap-2">
                <div class="relative flex-1">
                    <input type="text" id="pack-scanner" class="w-full px-4 py-3 bg-slate-50 border-2 border-slate-300 rounded-xl text-sm font-semibold focus:outline-none focus:border-indigo-500 focus:bg-white transition-colors placeholder-slate-400" placeholder="Arahkan Scanner / Ketik Barcode di sini..." autocomplete="off">
                </div>
                <button type="button" onclick="openPackCameraScanner('${targetStatus}')" class="px-4 py-3 bg-gradient-to-r from-indigo-600 to-blue-600 hover:from-indigo-700 hover:to-blue-700 text-white rounded-xl text-xs font-bold transition flex items-center justify-center gap-2 shadow-md shadow-indigo-500/20 active:scale-95 shrink-0">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 9a2 2 0 012-2h.93a2 2 0 001.664-.89l.812-1.22A2 2 0 0110.07 4h3.86a2 2 0 011.664.89l.812 1.22A2 2 0 0018.07 7H19a2 2 0 012 2v9a2 2 0 01-2 2H5a2 2 0 01-2-2V9z"/><circle cx="12" cy="13" r="3"/></svg>
                    <span>Scan Kamera</span>
                </button>
             </div>`;
             
    html += `</div>`;
    
    let allVerified = pendingItems.every(i => i.verified);
    
    Swal.fire({
        html: html,
        width: 650,
        showCancelButton: true,
        showConfirmButton: allVerified,
        confirmButtonText: "Selesaikan Packing",
        cancelButtonText: "Batal",
        confirmButtonColor: "#10b981",
        allowOutsideClick: false,
        didOpen: () => {
            let inp = document.getElementById("pack-scanner");
            if (inp) {
                inp.focus();
                inp.addEventListener("keypress", function(e) {
                    if (e.key === "Enter") {
                        e.preventDefault();
                        let val = this.value.trim().toLowerCase();
                        this.value = "";
                        if (val) handlePackScan(val, targetStatus, false);
                    }
                });
            }
        }
    }).then((result) => {
        if (result.isConfirmed) {
            let selectEl = activeForm.querySelector('select[name="status_pesanan"]');
            if (selectEl) {
                selectEl.value = targetStatus;
            }
            activeForm.submit();
        }
    });
}

// =========================================================================
// WEBCAM SCANNER UNTUK PACKING E-COMMERCE (html5-qrcode)
// =========================================================================
let packHtml5QrCode = null;
let isPackCameraRunning = false;
let packLastBarcode = '';
let packLastTimestamp = 0;
let packCurrentTargetStatus = '';

function updatePackCameraItemsList() {
    let listEl = document.getElementById('pack_camera_items_list');
    let progEl = document.getElementById('pack_progress_text');
    if (!listEl) return;
    
    let verifiedCount = 0;
    let html = '';
    pendingItems.forEach((it) => {
        if (it.verified) verifiedCount++;
        let icon = it.verified ? '✓' : '•';
        let cls = it.verified ? 'text-emerald-800 font-bold bg-emerald-50 border-emerald-300' : 'text-slate-700 bg-white border-slate-200';
        let targetLabel = it.cleanBatch ? (it.cleanBatch + (it.qtyText ? ' [' + it.qtyText + ']' : '')) : (it.instruksi || 'Batch/SN');
        let detail = it.verified ? `[Selesai: ${it.scannedBatch}]` : `[Target: ${targetLabel}]`;
        html += `<div class="p-2 rounded-lg border flex items-center justify-between gap-2 ${cls}">
            <span class="truncate flex-1 font-semibold">${icon} ${it.nama}</span>
            <span class="font-mono text-[10.5px] ml-2 shrink-0 font-bold">${detail}</span>
        </div>`;
    });
    listEl.innerHTML = html;
    if (progEl) {
        progEl.innerText = `${verifiedCount} / ${pendingItems.length} Selesai`;
    }
}

function setPackLastScanFeedback(type, labelText, codeText) {
    const box = document.getElementById('pack_last_scanned_box');
    const lbl = document.getElementById('pack_last_scanned_label');
    const cd = document.getElementById('pack_last_scanned_code');
    if (cd && codeText !== undefined) cd.innerText = codeText;
    if (!box || !lbl) return;
    if (type === 'error') {
        box.className = 'p-2.5 rounded-xl bg-rose-50 border border-rose-300 text-xs text-rose-900 flex items-center justify-between gap-2';
        lbl.className = 'text-[10px] font-bold text-rose-600 uppercase tracking-wider block';
    } else if (type === 'success') {
        box.className = 'p-2.5 rounded-xl bg-emerald-50 border border-emerald-300 text-xs text-emerald-900 flex items-center justify-between gap-2';
        lbl.className = 'text-[10px] font-bold text-emerald-700 uppercase tracking-wider block';
    } else {
        box.className = 'p-2.5 rounded-xl bg-blue-50 border border-blue-200 text-xs text-blue-900 flex items-center justify-between gap-2';
        lbl.className = 'text-[10px] font-bold text-blue-600 uppercase tracking-wider block';
    }
    if (labelText) lbl.innerText = labelText;
}

function resetPackScanState(errorMsg = null) {
    packLastBarcode = '';
    packLastTimestamp = 0;
    if (typeof ZenCareBarcodeBoost !== 'undefined') {
        ZenCareBarcodeBoost.resetCandidate('pack_camera_view');
    }
    if (errorMsg) {
        setPackLastScanFeedback('error', errorMsg);
    } else {
        setPackLastScanFeedback('default', 'Hasil Scan Terakhir:');
    }
}

async function openPackCameraScanner(targetStatus) {
    packCurrentTargetStatus = targetStatus;
    resetPackScanState();
    
    // Tutup popup Swal packing sementara
    if (typeof Swal !== 'undefined' && Swal.isVisible()) {
        Swal.close();
    }
    
    let modal = document.getElementById('pack_camera_modal');
    let content = document.getElementById('pack_camera_modal_content');
    updatePackCameraItemsList();
    
    modal.classList.remove('hidden');
    setTimeout(() => {
        content.classList.remove('scale-95', 'opacity-0');
        content.classList.add('scale-100', 'opacity-100');
    }, 10);
    
    await startPackCamera();
}

async function closePackCameraModal() {
    let modal = document.getElementById('pack_camera_modal');
    let content = document.getElementById('pack_camera_modal_content');
    if (typeof ZenCareBarcodeBoost !== 'undefined') {
        ZenCareBarcodeBoost.stop('pack_camera_view');
    }
    
    if (packHtml5QrCode && isPackCameraRunning) {
        try {
            await packHtml5QrCode.stop();
        } catch(e) {}
        isPackCameraRunning = false;
    }
    resetPackScanState();
    
    content.classList.remove('scale-100', 'opacity-100');
    content.classList.add('scale-95', 'opacity-0');
    setTimeout(() => {
        modal.classList.add('hidden');
        showPackingModal(packCurrentTargetStatus);
    }, 200);
}

function getPackSupportedFormats() {
    if (typeof Html5QrcodeSupportedFormats === 'undefined') return [];
    return [
        Html5QrcodeSupportedFormats.CODE_128,
        Html5QrcodeSupportedFormats.EAN_13,
        Html5QrcodeSupportedFormats.UPC_A,
        Html5QrcodeSupportedFormats.QR_CODE,
        Html5QrcodeSupportedFormats.DATA_MATRIX
    ];
}

function pickBestPackCameraDevice(devices) {
    if (!devices || !devices.length) return null;
    let isBad = (lbl) => /\b(ir|infrared|depth|virtual|obs|snap)\b/i.test(lbl || '');
    let isBack = (lbl) => /\b(back|rear|environment|belakang|usb|droidcam)\b/i.test(lbl || '');
    let valid = devices.filter(d => !isBad(d.label));
    let pool = valid.length ? valid : devices;
    let pref = pool.find(d => isBack(d.label));
    return (pref || pool[0]).id;
}

async function startPackCamera(cameraId = null) {
    let loading = document.getElementById('pack_camera_loading');
    let badge = document.getElementById('pack_scan_status_badge');
    if (loading) loading.classList.remove('hidden');
    
    try {
        if (typeof Html5Qrcode === 'undefined') {
            throw new Error('Library Html5Qrcode belum dimuat.');
        }
        if (!packHtml5QrCode) {
            packHtml5QrCode = new Html5Qrcode("pack_camera_view", {
                formatsToSupport: getPackSupportedFormats(),
                experimentalFeatures: { useBarCodeDetectorIfSupported: true },
                verbose: false
            });
        }
        
        let devices = [];
        try { devices = await Html5Qrcode.getCameras(); } catch (e) {}

        const chosenCamera = cameraId || pickBestPackCameraDevice(devices) || { facingMode: "environment" };
        let select = document.getElementById('pack_camera_select');
        if (select && devices && devices.length) {
            select.innerHTML = '';
            devices.forEach((dev, idx) => {
                let opt = document.createElement('option');
                opt.value = dev.id;
                opt.text = dev.label || `Kamera ${idx + 1}`;
                if (typeof chosenCamera === 'string' && dev.id === chosenCamera) opt.selected = true;
                select.appendChild(opt);
            });
        }
        
        const packQrbox = function(viewfinderWidth, viewfinderHeight) {
            let w = Math.min(Math.floor(viewfinderWidth * 0.90), 440);
            let h = Math.min(Math.floor(viewfinderHeight * 0.56), 220);
            return { width: Math.max(w, 220), height: Math.max(h, 110) };
        };
        const vcFhd = (typeof chosenCamera === 'string')
            ? { deviceId: { exact: chosenCamera }, width: { ideal: 1920, min: 1280 }, height: { ideal: 1080, min: 720 } }
            : { ...chosenCamera, width: { ideal: 1920, min: 1280 }, height: { ideal: 1080, min: 720 } };
        const vcHd = (typeof chosenCamera === 'string')
            ? { deviceId: { exact: chosenCamera }, width: { ideal: 1280 }, height: { ideal: 720 } }
            : { ...chosenCamera, width: { ideal: 1280 }, height: { ideal: 720 } };

        try {
            await packHtml5QrCode.start(
                chosenCamera,
                { fps: 12, qrbox: packQrbox, videoConstraints: vcFhd },
                (decodedText) => onPackCameraSuccess(decodedText),
                () => {}
            );
        } catch (fhdErr) {
            try {
                await packHtml5QrCode.start(
                    chosenCamera,
                    { fps: 12, qrbox: packQrbox, videoConstraints: vcHd },
                    (decodedText) => onPackCameraSuccess(decodedText),
                    () => {}
                );
            } catch (startErr) {
                await packHtml5QrCode.start(
                    chosenCamera,
                    { fps: 12, qrbox: packQrbox },
                    (decodedText) => onPackCameraSuccess(decodedText),
                    () => {}
                );
            }
        }

        try {
            await packHtml5QrCode.applyVideoConstraints({ advanced: [{ focusMode: 'continuous' }] });
        } catch (afErr) {}
        
        isPackCameraRunning = true;
        if (typeof ZenCareBarcodeBoost !== 'undefined') {
            ZenCareBarcodeBoost.start('pack_camera_view', (decodedText) => onPackCameraSuccess(decodedText));
        }
        if (loading) loading.classList.add('hidden');
        if (badge) {
            badge.innerHTML = '<span class="inline-flex items-center gap-1.5"><span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span>Kamera Aktif</span>';
            badge.className = 'inline-block px-2.5 py-1 rounded-full text-[10px] font-bold bg-emerald-100 text-emerald-800';
        }
    } catch (err) {
        if (loading) loading.classList.add('hidden');
        if (badge) {
            badge.innerHTML = '<span class="inline-flex items-center gap-1.5"><span class="w-2 h-2 rounded-full bg-rose-500"></span>Gagal Akses Kamera</span>';
            badge.className = 'inline-block px-2.5 py-1 rounded-full text-[10px] font-bold bg-rose-100 text-rose-800';
        }
        Swal.fire({
            title: 'Akses Kamera Terkendala',
            text: 'Pastikan browser mengizinkan webcam, atau gunakan "Upload Foto Barcode". (' + (err.message || err) + ')',
            icon: 'warning'
        });
    }
}

async function changePackCamera(newDeviceId) {
    if (typeof ZenCareBarcodeBoost !== 'undefined') {
        ZenCareBarcodeBoost.stop('pack_camera_view');
    }
    if (packHtml5QrCode && isPackCameraRunning) {
        await packHtml5QrCode.stop();
        isPackCameraRunning = false;
    }
    if (newDeviceId) {
        await startPackCamera(newDeviceId);
    }
}

async function scanPackBarcodeFromFile(input) {
    if (!input || !input.files || !input.files.length) return;
    let file = input.files[0];
    let badge = document.getElementById('pack_scan_status_badge');
    let select = document.getElementById('pack_camera_select');
    let prevCamId = (select && select.value) ? select.value : null;
    let wasRunning = isPackCameraRunning;
    if (badge) badge.innerText = 'Memindai Foto...';

    try {
        if (typeof ZenCareBarcodeBoost !== 'undefined') {
            ZenCareBarcodeBoost.stop('pack_camera_view');
        }
        if (!packHtml5QrCode) {
            packHtml5QrCode = new Html5Qrcode("pack_camera_view", {
                formatsToSupport: getPackSupportedFormats(),
                experimentalFeatures: { useBarCodeDetectorIfSupported: true },
                verbose: false
            });
        }
        if (isPackCameraRunning) {
            await packHtml5QrCode.stop();
            isPackCameraRunning = false;
        }
        let decodedText = null;
        try {
            const res = await packHtml5QrCode.scanFileV2(file, false);
            if (res && res.decodedText) decodedText = res.decodedText;
        } catch (zxErr) {}

        if (!decodedText && typeof ZenCareBarcodeBoost !== 'undefined') {
            decodedText = await ZenCareBarcodeBoost.decodeFileFallback(file);
        }

        if (decodedText) {
            resetPackScanState();
            onPackCameraSuccess(decodedText);
        } else {
            resetPackScanState();
            Swal.fire('Barcode Tidak Terbaca', 'Pastikan foto barcode jelas dan tidak buram.', 'warning');
        }
    } catch (err) {
        resetPackScanState();
        Swal.fire('Gagal Membaca Foto Barcode', (err.message || err || 'Barcode tidak terdeteksi.'), 'warning');
    } finally {
        input.value = '';
        if (wasRunning && !document.getElementById('pack_camera_modal')?.classList.contains('hidden')) {
            await startPackCamera(prevCamId);
        } else if (badge) {
            badge.innerText = 'Scanner Aktif';
        }
    }
}

function onPackCameraSuccess(code) {
    if (typeof Swal !== 'undefined' && Swal.isVisible()) return;
    code = (code || '').trim();
    if (code.length < 4) return;
    let now = Date.now();
    if (code === packLastBarcode && (now - packLastTimestamp) < 1800) {
        return;
    }
    packLastBarcode = code;
    packLastTimestamp = now;
    
    // Suara Beep Synthesizer via Web Audio API
    try {
        var audioCtx = new (window.AudioContext || window.webkitAudioContext)();
        var osc = audioCtx.createOscillator();
        osc.type = 'sine';
        osc.frequency.setValueAtTime(880, audioCtx.currentTime);
        osc.connect(audioCtx.destination);
        osc.start();
        osc.stop(audioCtx.currentTime + 0.12);
    } catch(e) {}
    
    let codeEl = document.getElementById('pack_last_scanned_code');
    let timeEl = document.getElementById('pack_last_scanned_time');
    if (codeEl) codeEl.innerText = code;
    if (timeEl) timeEl.innerText = new Date().toLocaleTimeString('id-ID');
    
    // Jalankan verifikasi barang
    handlePackScan(code.toLowerCase(), packCurrentTargetStatus, true);
}


function handlePackScan(val, targetStatus, fromCamera = false) {
    // KUNCI GANDA 1: Blokir Eceran untuk Pesanan E-Commerce
    if (val.includes(".")) {
        resetPackScanState('DITOLAK — Barang Eceran (.A/.B) Dilarang untuk E-Commerce');
        Swal.fire({
            title: "&#10060; BLOKIR FATAL!",
            html: `Pesanan E-Commerce <b>HANYA</b> melayani <b>Grosir (Kardus/Box)</b>.<br><br>
                   Anda men-scan barang <b>Eceran (Sub-batch .A)</b>.<br>
                   <i>Dilarang keras mem-packing barang eceran untuk pembeli online!</i>`,
            icon: "error"
        }).then(() => { 
            if (!fromCamera) showPackingModal(targetStatus); 
        });
        return;
    }

    // KUNCI GANDA 2: SAFETY GUARD - BLOKIR MUTLAK OBAT KADALUARSA!
    let expiredMatch = null;
    for (let i = 0; i < pendingItems.length; i++) {
        let expList = pendingItems[i].expiredBatches || [];
        for (let j = 0; j < expList.length; j++) {
            let parts = expList[j].split('|');
            let bCode = parts[0].trim().toLowerCase();
            let bExp = parts[1] || '';
            if (bCode === val || bCode.split('.')[0] === val) {
                expiredMatch = { batch: parts[0].toUpperCase(), exp: bExp, name: pendingItems[i].nama };
                break;
            }
        }
        if (expiredMatch) break;
    }

    if (expiredMatch) {
        resetPackScanState('DITOLAK — Obat Kadaluarsa Terdeteksi');
        Swal.fire({
            title: "OBAT KADALUARSA TERDETEKSI",
            html: `Fisik batch yang Anda scan: <b>${expiredMatch.batch}</b> (${expiredMatch.name})<br><br>
                   Status: <span class="text-rose-600 font-extrabold text-sm">SUDAH KADALUARSA</span> (Exp: <b>${expiredMatch.exp}</b>).<br><br>
                   <div class="p-3 bg-rose-50 border border-rose-200 rounded-xl text-xs text-rose-800 text-left font-medium">
                   <b>SISTEM SAFETY GUARD E-COMMERCE:</b><br>
                   Dilarang keras mem-packing atau mengirimkan obat yang telah melewati masa kadaluarsa kepada pelanggan online demi keselamatan pasien dan regulasi BPOM.<br><br>
                   Sistem secara otomatis <b>MEMBLOKIR</b> batch ini. Silakan pisahkan kardus obat ini ke karantina dan ambil batch yang masih aktif/valid!</div>`,
            icon: "error",
            confirmButtonColor: "#e11d48",
            confirmButtonText: "Saya Mengerti (Ambil Batch Aktif)"
        }).then(() => { 
            if (!fromCamera) showPackingModal(targetStatus); 
        });
        return;
    }

    // Fallback Cek Real-time ke Database via check_barcode API
    fetch(`../api/check_barcode.php?barcode=${encodeURIComponent(val)}`)
        .then(r => r.json())
        .then(res => {
            if (res.found && res.is_expired) {
                resetPackScanState();
                Swal.fire({
                    title: "OBAT KADALUARSA TERDETEKSI",
                    html: `Fisik batch yang Anda scan: <b>${res.no_batch}</b> (${res.nama})<br><br>
                           Status: <span class="text-rose-600 font-extrabold text-sm">SUDAH KADALUARSA</span> (Exp: <b>${res.tgl_exp}</b>).<br><br>
                           <div class="p-3 bg-rose-50 border border-rose-200 rounded-xl text-xs text-rose-800 text-left font-medium">
                           <b>SISTEM SAFETY GUARD E-COMMERCE:</b><br>
                           Dilarang keras mem-packing atau mengirimkan obat yang telah melewati masa kadaluarsa kepada pelanggan online demi keselamatan konsumen dan standar kendali mutu ZenCare Medical.<br><br>
                           Sistem secara otomatis <b>MEMBLOKIR</b> batch ini. Silakan pisahkan kardus obat ini ke karantina dan ambil batch yang masih aktif/valid!</div>`,
                    icon: "error",
                    confirmButtonColor: "#e11d48",
                    confirmButtonText: "Saya Mengerti (Ambil Batch Aktif)"
                }).then(() => { 
                    if (!fromCamera) showPackingModal(targetStatus); 
                });
                return;
            }
            proceedPackingMatch(val, targetStatus, fromCamera);
        })
        .catch(() => {
            proceedPackingMatch(val, targetStatus, fromCamera);
        });
}

function proceedPackingMatch(val, targetStatus, fromCamera = false) {
    let matchIdx = -1;
    let anomalyIdx = -1;
    let wrongProductIdx = -1;

    // PASS 1: Cari target FEFO / clean batch yang cocok pada SEMUA item yang belum diverifikasi (Bisa scan acak)
    for (let i = 0; i < pendingItems.length; i++) {
        if (!pendingItems[i].verified) {
            let pureBatch = (pendingItems[i].cleanBatch || '').toLowerCase();
            let cleanBatches = pendingItems[i].cleanBatches || [];
            let allExpected = [pureBatch].concat(cleanBatches).filter(Boolean);
            
            if (allExpected.includes(val)) {
                matchIdx = i;
                break;
            }
        }
    }

    // Jika barcode ini sudah selesai diverifikasi sebelumnya di item lain
    if (matchIdx === -1) {
        let alreadyVerified = pendingItems.find(i => i.verified && (
            (i.scannedBatch && i.scannedBatch.toLowerCase() === val) || 
            (i.cleanBatch && i.cleanBatch.toLowerCase() === val)
        ));
        if (alreadyVerified) {
            resetPackScanState();
            let nextPending = pendingItems.find(i => !i.verified);
            let nextTarget = nextPending ? (nextPending.cleanBatch || nextPending.instruksi) : '';
            Swal.fire({
                title: "ℹ️ Sudah Terverifikasi",
                html: `Batch/SN <b>${val.toUpperCase()}</b> sudah selesai Anda scan sebelumnya.<br><br>Silakan lanjutkan men-scan batch berikutnya: <b>${nextTarget}</b>.`,
                icon: "info",
                confirmButtonColor: "#3b82f6"
            }).then(() => {
                if (!fromCamera) showPackingModal(targetStatus);
            });
            return;
        }
    }

    // PASS 2: Jika tidak ada exact match target FEFO, cari apakah barcode merupakan batch/SN valid untuk salah satu item (Anomali FEFO / Tukar Batch)
    if (matchIdx === -1) {
        for (let i = 0; i < pendingItems.length; i++) {
            if (!pendingItems[i].verified) {
                let validList = (pendingItems[i].validBatches || []).map(b => b.trim().toLowerCase()).filter(Boolean);
                if (validList.includes(val)) {
                    anomalyIdx = i;
                    break;
                }
            }
        }
    }

    // PASS 3: Jika barcode tidak terdaftar pada item pesanan mana pun yang tersisa
    if (matchIdx === -1 && anomalyIdx === -1) {
        for (let i = 0; i < pendingItems.length; i++) {
            if (!pendingItems[i].verified) {
                wrongProductIdx = i;
                break;
            }
        }
    }

    if (matchIdx !== -1) {
        pendingItems[matchIdx].verified = true;
        pendingItems[matchIdx].scannedBatch = val.toUpperCase();
        setPackLastScanFeedback('success', 'TERVERIFIKASI — ' + pendingItems[matchIdx].nama, val.toUpperCase());
        
        let allDone = pendingItems.every(i => i.verified);
        if (fromCamera && isPackCameraRunning) {
            updatePackCameraItemsList();
            if (allDone) {
                // Semua barang telah lengkap terverifikasi
                closePackCameraModal();
            } else {
                const Toast = Swal.mixin({
                    toast: true,
                    position: 'top',
                    showConfirmButton: false,
                    timer: 1600,
                    timerProgressBar: true
                });
                Toast.fire({
                    icon: 'success',
                    title: `Terverifikasi: ${val.toUpperCase()} (${pendingItems[matchIdx].nama})`
                });
            }
        } else {
            showPackingModal(targetStatus);
        }
    } else if (anomalyIdx !== -1) {
        if (pendingItems[anomalyIdx].kategori === 'Alat Kesehatan') {
            // SILENT ACCEPT UNTUK ALKES
            pendingItems[anomalyIdx].verified = true;
            pendingItems[anomalyIdx].scannedBatch = val.toUpperCase();
            
            let h = document.createElement("input");
            h.type = "hidden";
            h.name = "anomali_log[]";
            h.value = pendingItems[anomalyIdx].id_variasi + "|" + (pendingItems[anomalyIdx].cleanBatch || pendingItems[anomalyIdx].instruksi) + "|" + val.toUpperCase() + "|" + pendingItems[anomalyIdx].qty + "|" + pendingItems[anomalyIdx].kategori;
            activeForm.appendChild(h);

            let allDone = pendingItems.every(i => i.verified);
            if (fromCamera && isPackCameraRunning) {
                updatePackCameraItemsList();
                if (allDone) {
                    closePackCameraModal();
                } else {
                    const Toast = Swal.mixin({ toast: true, position: 'top', showConfirmButton: false, timer: 1600 });
                    Toast.fire({ icon: 'success', title: `SN Terverifikasi: ${val.toUpperCase()}` });
                }
            } else {
                showPackingModal(targetStatus);
            }
            return;
        }

        let titleAnomali = "&#9888;&#65039; TIDAK SESUAI FEFO!";
        let warnAnomali = "Apakah Anda yakin ingin MENGABAIKAN rekomendasi FEFO dan tetap mem-packing batch ini?";
            
        Swal.fire({
            title: titleAnomali,
            html: `Anda men-scan fisik <b>${val.toUpperCase()}</b>.<br><br>Padahal pesanan tercatat untuk: <b>${pendingItems[anomalyIdx].cleanBatch || pendingItems[anomalyIdx].instruksi}</b>.<br><br>${warnAnomali}`,
            icon: "warning",
            showCancelButton: true,
            confirmButtonText: "Tetap Lanjutkan (Abaikan)",
            cancelButtonText: "Batal",
            confirmButtonColor: "#d33",
            allowEnterKey: false,
            focusCancel: true
        }).then((res) => {
            if (res.isConfirmed) {
                pendingItems[anomalyIdx].verified = true;
                pendingItems[anomalyIdx].scannedBatch = val.toUpperCase();
                
                let h = document.createElement("input");
                h.type = "hidden";
                h.name = "anomali_log[]";
                h.value = pendingItems[anomalyIdx].id_variasi + "|" + (pendingItems[anomalyIdx].cleanBatch || pendingItems[anomalyIdx].instruksi) + "|" + val.toUpperCase() + "|" + pendingItems[anomalyIdx].qty;
                activeForm.appendChild(h);

                let allDone = pendingItems.every(i => i.verified);
                if (fromCamera && isPackCameraRunning) {
                    updatePackCameraItemsList();
                    if (allDone) closePackCameraModal();
                } else {
                    showPackingModal(targetStatus);
                }
            } else {
                resetPackScanState();
                if (!fromCamera) showPackingModal(targetStatus);
            }
        });
    } else if (wrongProductIdx !== -1) {
        resetPackScanState('DITOLAK — Salah Produk / Tidak Cocok dengan Pesanan');
        Swal.fire({
            title: "&#10060; SALAH PRODUK!",
            html: `Anda men-scan barang yang <b>BERBEDA</b> dari daftar pesanan!<br><br>
                   Pesanan yang harus di-packing: <b>${pendingItems[wrongProductIdx].nama}</b><br>
                   Barcode yang di-scan: <b>${val.toUpperCase()}</b>`,
            icon: "error"
        }).then(() => { 
            if (!fromCamera) showPackingModal(targetStatus); 
        });
    } else {
        resetPackScanState('DITOLAK — Barcode Tidak Ditemukan di Daftar Pesanan');
        Swal.fire({
            icon: "error",
            title: "Tidak Ditemukan",
            text: "Barcode/SN tidak cocok dengan barang manapun yang belum di-scan."
        }).then(() => {
            if (!fromCamera) showPackingModal(targetStatus);
        });
    }
}

// Global USB/WiFi HP Scanner Listener saat modal Packing terbuka (jika fokus terlepas dari #pack-scanner)
(function() {
    let packBuf = '';
    let packBufTimer = null;
    document.addEventListener('keydown', function(e) {
        if (e.ctrlKey || e.altKey || e.metaKey) return;
        const inp = document.getElementById('pack-scanner');
        const camOpen = !document.getElementById('pack_camera_modal')?.classList.contains('hidden');
        if (!inp && !camOpen) return;
        if (e.target && (e.target.tagName === 'INPUT' || e.target.tagName === 'TEXTAREA')) return;

        if (e.key === 'Enter' || e.key === 'Tab') {
            if (packBuf.trim().length > 2) {
                e.preventDefault();
                const val = packBuf.trim().toLowerCase();
                packBuf = '';
                clearTimeout(packBufTimer);
                handlePackScan(val, packCurrentTargetStatus || (activeForm?.querySelector('select[name="status_pesanan"]')?.value || 'Dikirim'), camOpen);
            } else {
                packBuf = '';
                clearTimeout(packBufTimer);
            }
            return;
        }
        if (e.key && e.key.length === 1) {
            packBuf += e.key;
            clearTimeout(packBufTimer);
            packBufTimer = setTimeout(() => { packBuf = ''; }, 600);
        }
    });
})();

function bukaModalPerpanjangBatas(idPesanan, noInvoice) {
    Swal.fire({
        title: 'Perpanjang Batas Proses (+24 Jam)',
        width: 500,
        html: `
            <div class="text-left text-xs text-slate-700 space-y-2.5">
                <p class="text-slate-600">Pesanan <strong class="font-mono text-[#0f2d5a]">#${noInvoice}</strong> akan mendapat tambahan waktu proses <strong>+24 jam</strong> (maksimal 1&times;, batas akhir 48 jam). Alasan yang Anda pilih akan ditampilkan langsung di halaman Profil Pelanggan:</p>
                <div class="space-y-1.5">
                    <label class="flex items-center gap-2 p-2 border border-slate-200 rounded-lg cursor-pointer hover:bg-slate-50">
                        <input type="radio" name="ext_kat" value="Antrean pengemasan pesanan sedang padat" checked onchange="document.getElementById('ext_det_box').classList.add('hidden')">
                        <span>Antrean pengemasan pesanan sedang padat</span>
                    </label>
                    <label class="flex items-center gap-2 p-2 border border-slate-200 rounded-lg cursor-pointer hover:bg-slate-50">
                        <input type="radio" name="ext_kat" value="Pengemasan khusus alat kesehatan / barang pecah belah" onchange="document.getElementById('ext_det_box').classList.add('hidden')">
                        <span>Pengemasan khusus alat kesehatan / barang pecah belah</span>
                    </label>
                    <label class="flex items-center gap-2 p-2 border border-slate-200 rounded-lg cursor-pointer hover:bg-slate-50">
                        <input type="radio" name="ext_kat" value="Kendala jadwal penjemputan kurir ekspedisi" onchange="document.getElementById('ext_det_box').classList.add('hidden')">
                        <span>Kendala jadwal penjemputan kurir ekspedisi</span>
                    </label>
                    <label class="flex items-center gap-2 p-2 border border-slate-200 rounded-lg cursor-pointer hover:bg-slate-50">
                        <input type="radio" name="ext_kat" value="Lainnya" onchange="document.getElementById('ext_det_box').classList.remove('hidden')">
                        <span>Alasan operasional lainnya...</span>
                    </label>
                </div>
                <div id="ext_det_box" class="hidden">
                    <label class="block text-[11px] font-bold text-slate-700 mb-1">Tuliskan Alasan Perpanjangan *</label>
                    <textarea id="ext_det_txt" rows="2" placeholder="Contoh: Menunggu pengemasan tambahan pelindung sterilitas..." class="w-full text-xs border border-slate-300 rounded-lg p-2"></textarea>
                </div>
            </div>
        `,
        showCancelButton: true,
        confirmButtonColor: '#4f46e5',
        cancelButtonColor: '#64748b',
        confirmButtonText: 'Simpan Perpanjangan +24 Jam',
        cancelButtonText: 'Batal',
        preConfirm: () => {
            const sel = document.querySelector('input[name="ext_kat"]:checked');
            const kat = sel ? sel.value : '';
            const det = (document.getElementById('ext_det_txt')?.value || '').trim();
            if (!kat) { Swal.showValidationMessage('Pilih alasan perpanjangan.'); return false; }
            if (kat === 'Lainnya' && !det) { Swal.showValidationMessage('Harap tuliskan alasan perpanjangan.'); return false; }
            return { kat, det };
        }
    }).then(res => {
        if (res.isConfirmed) {
            document.getElementById('ext_id_penjualan').value = idPesanan;
            document.getElementById('ext_alasan_kat').value = res.value.kat;
            document.getElementById('ext_alasan_det').value = res.value.det;
            document.getElementById('form-perpanjang-batas').submit();
        }
    });
}

function bukaModalModeLibur() {
    const curEnabled = <?= !empty($slaPolicy['holiday']['enabled']) ? 'true' : 'false' ?>;
    const curStart   = <?= json_encode($slaPolicy['holiday']['start_date'] ?: date('Y-m-d')) ?>;
    const curEnd     = <?= json_encode($slaPolicy['holiday']['end_date'] ?: date('Y-m-d', strtotime('+2 days'))) ?>;
    const curReason  = <?= json_encode($slaPolicy['holiday']['reason'] ?: 'Libur Hari Raya / Cuti Bersama — Pesanan diproses saat toko buka kembali') ?>;

    Swal.fire({
        title: 'Pengaturan Mode Libur Toko',
        width: 500,
        html: `
            <div class="text-left text-xs text-slate-700 space-y-3">
                <p class="text-slate-600 leading-relaxed">Saat <strong>Mode Libur Toko</strong> aktif, timer batas proses 24j/48j <strong>otomatis terjeda (pause)</strong> sehingga pesanan tidak terkena batal otomatis selama libur, dan pemberitahuan jadwal libur langsung tampil di E-Commerce &amp; Profil Pelanggan.</p>
                <label class="flex items-center gap-2.5 p-2.5 rounded-lg border border-indigo-200 bg-indigo-50/70 cursor-pointer font-bold text-indigo-950">
                    <input type="checkbox" id="hol_enabled" ${curEnabled ? 'checked' : ''} class="w-4 h-4 accent-indigo-600">
                    <span>Aktifkan Mode Libur Toko</span>
                </label>
                <div class="grid grid-cols-2 gap-2.5">
                    <div>
                        <label class="block text-[11px] font-bold text-slate-600 mb-1">Tanggal Mulai Libur</label>
                        <input type="date" id="hol_start" value="${curStart}" class="w-full text-xs border border-slate-300 rounded-lg px-2.5 py-2">
                    </div>
                    <div>
                        <label class="block text-[11px] font-bold text-slate-600 mb-1">Tanggal Selesai Libur</label>
                        <input type="date" id="hol_end" value="${curEnd}" class="w-full text-xs border border-slate-300 rounded-lg px-2.5 py-2">
                    </div>
                </div>
                <div>
                    <label class="block text-[11px] font-bold text-slate-600 mb-1">Keterangan / Alasan Libur (Tampil ke Pelanggan)</label>
                    <input type="text" id="hol_reason" value="${curReason.replace(/"/g, '&quot;')}" placeholder="Contoh: Libur Natal & Tahun Baru" class="w-full text-xs border border-slate-300 rounded-lg px-2.5 py-2">
                </div>
            </div>
        `,
        showCancelButton: true,
        confirmButtonColor: '#4f46e5',
        cancelButtonColor: '#64748b',
        confirmButtonText: 'Simpan Pengaturan Libur',
        cancelButtonText: 'Batal',
        preConfirm: () => {
            const enabled = document.getElementById('hol_enabled').checked;
            const start   = document.getElementById('hol_start').value;
            const end     = document.getElementById('hol_end').value;
            const reason  = document.getElementById('hol_reason').value.trim();
            if (enabled && (!start || !end || end < start)) {
                Swal.showValidationMessage('Tanggal mulai dan selesai libur harus valid.');
                return false;
            }
            return { enabled, start, end, reason };
        }
    }).then(res => {
        if (res.isConfirmed) {
            document.getElementById('hol_enabled_inp').value = res.value.enabled ? '1' : '0';
            document.getElementById('hol_start_inp').value   = res.value.start;
            document.getElementById('hol_end_inp').value     = res.value.end;
            document.getElementById('hol_reason_inp').value  = res.value.reason;
            document.getElementById('form-mode-libur').submit();
        }
    });
}
</script>

<form id="form-perpanjang-batas" method="POST" class="hidden">
    <input type="hidden" name="aksi" value="perpanjang_batas">
    <input type="hidden" name="id_penjualan" id="ext_id_penjualan">
    <input type="hidden" name="alasan_perpanjangan_kat" id="ext_alasan_kat">
    <input type="hidden" name="alasan_perpanjangan_det" id="ext_alasan_det">
</form>
<form id="form-mode-libur" method="POST" class="hidden">
    <input type="hidden" name="aksi" value="simpan_mode_libur">
    <input type="hidden" name="holiday_enabled" id="hol_enabled_inp">
    <input type="hidden" name="holiday_start" id="hol_start_inp">
    <input type="hidden" name="holiday_end" id="hol_end_inp">
    <input type="hidden" name="holiday_reason" id="hol_reason_inp">
</form>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script src="../assets/js/html5-qrcode.min.js?v=20261122c"></script>
<script src="../assets/js/zxing-wasm-reader.js?v=20261122c"></script>
<script src="../assets/js/zencare-barcode-boost.js?v=20261122g"></script>

<?php layoutEnd(); ?>
