<?php
// File: pos/pos.php – Terminal POS Karyawan Offline ZenCare Medical
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/koneksi.php';
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/opname_helper.php';
require_once __DIR__ . '/../config/notif_helper.php';

requireRole(['superadmin', 'admin', 'kasir']);

$sesiOpnameAktif = cekSesiOpnameAktif($pdo);
$idCabangKaryawan = $_SESSION['id_cabang'] ?? 1;

// Pengalihan Otomatis Antarmuka Kasir jika Sesi Opname Aktif (Sesuai SOP & Arahan Bimbingan)
if ($sesiOpnameAktif && ($_SESSION['role'] ?? '') === 'kasir') {
    $redirectMsg = "PERHATIAN: Terminal POS sedang dibekukan sementara karena Sesi Stok Opname [" . htmlspecialchars($sesiOpnameAktif['kode_sesi']) . "] sedang berlangsung. Seluruh transaksi kasir dinonaktifkan dan Anda dialihkan ke formulir penghitungan fisik lapangan (Blind Count).";
    header("Location: /inventory_zencare/inventori/stok_opname.php?msg=" . urlencode($redirectMsg) . "&type=info");
    exit;
}

$msg = '';
$msgType = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['aksi'] ?? '') === 'bayar_pos') {
    if ($sesiOpnameAktif) {
        $msg = "Transaksi ditolak! Sesi Stok Opname [{$sesiOpnameAktif['kode_sesi']}] sedang aktif. Transaksi kasir dibekukan sementara.";
        $msgType = 'error';
    } else {
        $cartItems = json_decode($_POST['cart_data'] ?? '[]', true);
        if (empty($cartItems)) {
            $msg = "Keranjang kasir kosong!";
            $msgType = 'error';
        } else {
            $pdo->beginTransaction();
            try {
                $totalHarga = 0;
                $customInv = trim($_POST['custom_invoice'] ?? '');
                $invoiceNo = (!empty($customInv) && preg_match('/^POS-/', $customInv)) ? $customInv : ("POS-" . date('Ymd') . "-" . rand(1000, 9999));
                $metodeBayar = $_POST['metode_pembayaran'] ?? 'Tunai';
                $pdo->prepare("INSERT INTO penjualan (no_invoice,id_user,tipe_transaksi,status_pesanan,total_harga,metode_bayar_pos,created_at) VALUES (?,?,'pos','Selesai',0,?,NOW())")
                    ->execute([$invoiceNo, $_SESSION['user_id'] ?? 2, $metodeBayar]);
                $idPenjualan = $pdo->lastInsertId();
                $allBatchesSold = [];

                foreach ($cartItems as $item) {
                    $idVar = intval($item['id']);
                    $qtyInput = intval($item['qty']);
                    $satuanTipe = $item['satuan_tipe'] ?? 'kecil'; // 'kecil' or 'besar'

                    // Fetch current prices and stock from DB instead of trusting client
                    $chk = $pdo->prepare("SELECT v.satuan_kecil, v.satuan_besar, v.rasio_konversi, v.harga_jual_kecil, v.harga_jual_besar, sc.stok, pi.kategori FROM produk_variasi v JOIN produk_induk pi ON v.id_produk_induk = pi.id LEFT JOIN stok_toko sc ON sc.id_variasi = v.id  WHERE v.id=? FOR UPDATE");
                    $chk->execute([$idVar]);
                    $varData = $chk->fetch();

                    $rasio = intval($varData['rasio_konversi']) ?: 1;
                    $kategori = $varData['kategori'] ?? '';

                    if ($kategori === 'Alat Kesehatan' || $rasio <= 1) {
                        // Alkes seragam sebagai Satuan Besar (Kemasan Utuh Pabrik) dengan rasio 1:1
                        $satuanTipe = 'besar';
                        $effPrice = floatval($varData['harga_jual_kecil']);
                        $qtyPotong = $qtyInput;
                    } else {
                        $effPrice = ($satuanTipe === 'besar') ? floatval($varData['harga_jual_besar']) : floatval($varData['harga_jual_kecil']);
                        $qtyPotong = ($satuanTipe === 'besar') ? ($qtyInput * $rasio) : $qtyInput;
                    }

                    if (!$varData || intval($varData['stok']) < $qtyPotong) {
                        throw new Exception("Stok ID $idVar tidak cukup! (Pesan: $qtyPotong, Sisa: " . ($varData['stok'] ?? 0) . ")");
                    }

                    $pdo->prepare("INSERT INTO detail_penjualan (id_penjualan,id_variasi,qty,harga_satuan) VALUES (?,?,?,?)")->execute([$idPenjualan, $idVar, $qtyInput, $effPrice]);
                    $idDetail = $pdo->lastInsertId();

                    $scannedCode = $item['scanned_code'] ?? null;
                    $isAnomaly = !empty($item['is_anomaly']);
                    $batchSeharusnya = $item['batch_seharusnya'] ?? null;
                    $allocations = $item['allocations'] ?? [];
                    $alkesAllocations = $item['alkes_allocations'] ?? [];

                    $catatanLogistik = [];
                    $kartuStokBatches = [];

                    // Cek tracking batch (Obat / BMHP) & tracking serial number (Alkes ber-SN)
                    $chkBatch = $pdo->prepare("SELECT COUNT(*) FROM stok_batch WHERE id_variasi = ?");
                    $chkBatch->execute([$idVar]);
                    $hasBatch = ($chkBatch->fetchColumn() > 0);

                    $chkSn = $pdo->prepare("SELECT COUNT(*) FROM unit_serial WHERE id_variasi = ?");
                    $chkSn->execute([$idVar]);
                    $hasSn = ($chkSn->fetchColumn() > 0);

                    // === LOGIKA FEFO / FIFO (ALOKASI BATCH KASIR) ===
                    // FEFO / Batch Logic untuk Obat & Alkes BMHP yang memiliki stok_batch
                    if ($hasBatch) {
                        if (!empty($allocations) && is_array($allocations)) {
                            // Multi-batch allocation handling (Single unified cart row with multi-batch allocations)
                            foreach ($allocations as $al) {
                                $alBatch = trim($al['scanned_batch'] ?? $al['batch'] ?? '');
                                $alQtySatuan = intval($al['qty'] ?? 0);
                                if (empty($alBatch) || $alQtySatuan <= 0)
                                    continue;

                                $alQtyPotong = ($satuanTipe === 'besar') ? ($alQtySatuan * $rasio) : $alQtySatuan;

                                $stmtCheck = $pdo->prepare("SELECT id, no_batch, tgl_exp, stok_sisa FROM stok_batch WHERE id_variasi = ? AND no_batch = ? FOR UPDATE");
                                $stmtCheck->execute([$idVar, $alBatch]);
                                $b = $stmtCheck->fetch();
                                if (!$b || $b['stok_sisa'] < $alQtyPotong) {
                                    throw new Exception("Stok Batch $alBatch tidak mencukupi untuk item ID $idVar. (Dibutuhkan: $alQtyPotong, Tersedia: " . ($b['stok_sisa'] ?? 0) . ")");
                                }
                                // === KUNCI KOLOM EXPIRED BATCH (BLOKIR KEDALUWARSA KASIR) ===
                                if ($b['tgl_exp'] < date('Y-m-d')) {
                                    throw new Exception("Batch $alBatch sudah KADALUARSA (Expired: {$b['tgl_exp']}). Barang kadaluarsa dilarang dijual!");
                                }
                                $pdo->prepare("UPDATE stok_batch SET stok_sisa = stok_sisa - ? WHERE id = ?")->execute([$alQtyPotong, $b['id']]);

                                if (!empty($al['is_anomaly']) && !empty($al['batch_seharusnya'])) {
                                    $pdo->prepare("INSERT INTO log_anomali_fefo (id_penjualan, id_user, id_variasi, batch_diambil, batch_seharusnya, qty, satuan_tipe, status) VALUES (?, ?, ?, ?, ?, ?, ?, 'terlewat')")
                                        ->execute([$idPenjualan, $_SESSION['user_id'], $idVar, $alBatch, $al['batch_seharusnya'], $alQtyPotong, $satuanTipe]);
                                }

                                $allBatchesSold[] = ['id_variasi' => $idVar, 'batch' => $alBatch, 'qty' => $alQtyPotong];
                                $satLableItem = ($satuanTipe === 'besar') ? $varData['satuan_besar'] : $varData['satuan_kecil'];
                                $catatanLogistik[] = "$alBatch ({$alQtySatuan} $satLableItem)";
                                $kartuStokBatches[] = [
                                    'id_batch' => $b['id'],
                                    'batch' => $alBatch,
                                    'qty' => $alQtySatuan
                                ];
                                $pdo->prepare("INSERT INTO pesanan_batch_alokasi (id_penjualan, id_detail_penjualan, id_batch, qty_satuan_kecil) VALUES (?, ?, ?, ?)")
                                    ->execute([$idPenjualan, $idDetail, $b['id'], $alQtyPotong]);
                            }
                        } else if ($scannedCode) {
                            // Pakai batch spesifik yang di-scan
                            $stmtCheck = $pdo->prepare("SELECT id, no_batch, tgl_exp, stok_sisa FROM stok_batch WHERE id_variasi = ? AND no_batch = ? FOR UPDATE");
                            $stmtCheck->execute([$idVar, $scannedCode]);
                            $b = $stmtCheck->fetch();
                            if (!$b || $b['stok_sisa'] < $qtyPotong) {
                                throw new Exception("Stok Batch $scannedCode tidak mencukupi untuk item ID $idVar.");
                            }
                            if ($b['tgl_exp'] < date('Y-m-d')) {
                                throw new Exception("Batch $scannedCode sudah KADALUARSA (Expired: {$b['tgl_exp']}). Barang kadaluarsa dilarang dijual!");
                            }
                            $pdo->prepare("UPDATE stok_batch SET stok_sisa = stok_sisa - ? WHERE id = ?")->execute([$qtyPotong, $b['id']]);

                            if ($isAnomaly && $batchSeharusnya) {
                                $pdo->prepare("INSERT INTO log_anomali_fefo (id_penjualan, id_user, id_variasi, batch_diambil, batch_seharusnya, qty, satuan_tipe, status) VALUES (?, ?, ?, ?, ?, ?, ?, 'terlewat')")
                                    ->execute([$idPenjualan, $_SESSION['user_id'], $idVar, $scannedCode, $batchSeharusnya, $qtyPotong, $satuanTipe]);
                            }

                            $allBatchesSold[] = ['id_variasi' => $idVar, 'batch' => $scannedCode, 'qty' => $qtyPotong];
                            $satLableItem = ($satuanTipe === 'besar') ? $varData['satuan_besar'] : $varData['satuan_kecil'];
                            $catatanLogistik[] = $scannedCode . " ({$qtyInput} $satLableItem)";
                            $kartuStokBatches[] = [
                                'id_batch' => $b['id'],
                                'batch' => $scannedCode,
                                'qty' => $qtyInput
                            ];
                            $pdo->prepare("INSERT INTO pesanan_batch_alokasi (id_penjualan, id_detail_penjualan, id_batch, qty_satuan_kecil) VALUES (?, ?, ?, ?)")
                                ->execute([$idPenjualan, $idDetail, $b['id'], $qtyPotong]);
                        } else {
                            // === LOKASI QUERY LOGIKA FEFO (AUTO FEFO ORDER BY tgl_exp ASC) ===
                            // Auto FEFO fallback (HANYA batch yang belum expired)
                            $stmtBatch = $pdo->prepare("SELECT id, no_batch, stok_sisa FROM stok_batch WHERE id_variasi = ? AND stok_sisa > 0 AND tgl_exp >= CURDATE() ORDER BY tgl_exp ASC, no_batch ASC FOR UPDATE");
                            $stmtBatch->execute([$idVar]);
                            $batches = $stmtBatch->fetchAll();

                            $sisaPotong = $qtyPotong;
                            $satLableItem = ($satuanTipe === 'besar') ? $varData['satuan_besar'] : $varData['satuan_kecil'];
                            foreach ($batches as $b) {
                                if ($sisaPotong <= 0)
                                    break;
                                $potongBatch = min($b['stok_sisa'], $sisaPotong);
                                $pdo->prepare("UPDATE stok_batch SET stok_sisa = stok_sisa - ? WHERE id = ?")->execute([$potongBatch, $b['id']]);

                                $allBatchesSold[] = ['id_variasi' => $idVar, 'batch' => $b['no_batch'], 'qty' => $potongBatch];
                                $qtyBatchSatuan = ($satuanTipe === 'besar') ? floor($potongBatch / $rasio) : $potongBatch;
                                $catatanLogistik[] = $b['no_batch'] . " ({$qtyBatchSatuan} $satLableItem)";
                                $kartuStokBatches[] = [
                                    'id_batch' => $b['id'],
                                    'batch' => $b['no_batch'],
                                    'qty' => $qtyBatchSatuan
                                ];
                                $pdo->prepare("INSERT INTO pesanan_batch_alokasi (id_penjualan, id_detail_penjualan, id_batch, qty_satuan_kecil) VALUES (?, ?, ?, ?)")
                                    ->execute([$idPenjualan, $idDetail, $b['id'], $potongBatch]);
                                $sisaPotong -= $potongBatch;
                            }
                            if ($sisaPotong > 0)
                                throw new Exception("Stok Batch aktif/belum expired tidak mencukupi untuk dipotong FEFO.");
                        }
                    } else if ($hasSn) {
                        // SN Auto-Pick / Scan untuk Alkes ber-SN
                        if (!empty($alkesAllocations) && is_array($alkesAllocations)) {
                            foreach ($alkesAllocations as $u) {
                                $snStr = trim($u['sn'] ?? '');
                                if (empty($snStr))
                                    continue;
                                $stmtUpdateSN = $pdo->prepare("UPDATE unit_serial SET status = 'Terjual', id_penjualan = ? WHERE serial_number = ? AND id_variasi = ? AND status = 'Tersedia'");
                                $stmtUpdateSN->execute([$idPenjualan, $snStr, $idVar]);
                                if ($stmtUpdateSN->rowCount() === 0)
                                    throw new Exception("SN $snStr tidak valid/tersedia.");
                                $catatanLogistik[] = $snStr;
                                $kartuStokBatches[] = [
                                    'batch' => $snStr,
                                    'qty' => 1
                                ];
                            }
                        } else if ($scannedCode) {
                            $stmtUpdateSN = $pdo->prepare("UPDATE unit_serial SET status = 'Terjual', id_penjualan = ? WHERE serial_number = ? AND id_variasi = ? AND status = 'Tersedia'");
                            $stmtUpdateSN->execute([$idPenjualan, $scannedCode, $idVar]);
                            if ($stmtUpdateSN->rowCount() === 0)
                                throw new Exception("SN $scannedCode tidak valid/tersedia.");
                            $catatanLogistik[] = $scannedCode;
                            $kartuStokBatches[] = [
                                'batch' => $scannedCode,
                                'qty' => 1
                            ];
                        } else {
                            $stmtSn = $pdo->prepare("SELECT serial_number FROM unit_serial WHERE id_variasi = ? AND status = 'Tersedia' LIMIT ? FOR UPDATE");
                            $stmtSn->bindValue(1, $idVar, PDO::PARAM_INT);
                            $stmtSn->bindValue(2, $qtyPotong, PDO::PARAM_INT);
                            $stmtSn->execute();
                            $snList = $stmtSn->fetchAll(PDO::FETCH_COLUMN);

                            if (count($snList) < $qtyPotong)
                                throw new Exception("SN tersedia tidak cukup untuk Alkes ID $idVar.");
                            foreach ($snList as $snStr) {
                                $pdo->prepare("UPDATE unit_serial SET status = 'Terjual', id_penjualan = ? WHERE serial_number = ?")->execute([$idPenjualan, $snStr]);
                                $catatanLogistik[] = $snStr;
                                $kartuStokBatches[] = [
                                    'batch' => $snStr,
                                    'qty' => 1
                                ];
                            }
                        }
                    }

                    if (!empty($catatanLogistik)) {
                        $catatanStr = implode(', ', $catatanLogistik);
                        $pdo->prepare("UPDATE detail_penjualan SET catatan_logistik = ? WHERE id = ?")->execute([$catatanStr, $idDetail]);
                    }

                    // === PEMOTONGAN STOK KASIR (TRANSAKSI POS & KARTU STOK) ===
                    $pdo->prepare("UPDATE stok_toko SET stok=stok-? WHERE id_variasi=?")->execute([$qtyPotong, $idVar]);

                    $sisaQ = $pdo->prepare("SELECT stok FROM stok_toko WHERE id_variasi=?");
                    $sisaQ->execute([$idVar]);
                    $sisa = $sisaQ->fetchColumn();
                    $satLable = ($satuanTipe === 'besar') ? $varData['satuan_besar'] : $varData['satuan_kecil'];
                    $kasirUserId = $_SESSION['user_id'] ?? null;
                    $sisaKartu = ($satuanTipe === 'besar') ? floor($sisa / $rasio) : $sisa;

                    if (!empty($kartuStokBatches)) {
                        foreach ($kartuStokBatches as $kb) {
                            $kbBatch = $kb['batch'];
                            $kbBatchId = $kb['id_batch'] ?? null;
                            $kbQty = intval($kb['qty']);
                            if ($kbQty <= 0)
                                continue;
                            $tagPrefix = ($kategori === 'Alat Kesehatan') ? 'SN' : 'Batch';
                            $deskripsi = "Penjualan Luring $invoiceNo [$tagPrefix: $kbBatch ($kbQty $satLable)]";
                            $pdo->prepare("INSERT INTO kartu_stok (id_variasi, id_batch, satuan_tipe, jenis_mutasi, kanal, alasan_mutasi, no_ref_dokumen, qty, sisa_stok, keterangan, dibuat_oleh) VALUES (?, ?, ?, 'Keluar', 'POS', 'Penjualan POS', ?, ?, ?, ?, ?)")
                                ->execute([$idVar, $kbBatchId, $satuanTipe, $invoiceNo, $kbQty, $sisaKartu, $deskripsi, $kasirUserId]);
                        }
                    } else {
                        $qtyKartu = ($satuanTipe === 'besar') ? $qtyInput : $qtyPotong;
                        $deskripsi = "Penjualan Luring $invoiceNo";
                        $pdo->prepare("INSERT INTO kartu_stok (id_variasi, id_batch, satuan_tipe, jenis_mutasi, kanal, alasan_mutasi, no_ref_dokumen, qty, sisa_stok, keterangan, dibuat_oleh) VALUES (?, NULL, ?, 'Keluar', 'POS', 'Penjualan POS', ?, ?, ?, ?, ?)")
                            ->execute([$idVar, $satuanTipe, $invoiceNo, $qtyKartu, $sisaKartu, $deskripsi, $kasirUserId]);
                    }
                    $totalHarga += $effPrice * $qtyInput;
                }

                $pdo->prepare("UPDATE penjualan SET total_harga=? WHERE id=?")->execute([$totalHarga, $idPenjualan]);

                // Auto-rekonsiliasi Anomali FEFO Berkelanjutan (Progressive / Partial Reconciliation)
                // Menyesuaikan kuantitas secara bertahap (0/2 -> 1/2 -> 2/2) jika batch rekomendasi yang sempat terlewat terjual
                if (!empty($allBatchesSold)) {
                    $stmtFindOpen = $pdo->prepare("
                    SELECT id, qty, qty_disesuaikan
                    FROM log_anomali_fefo
                    WHERE status IN ('terlewat', 'sebagian')
                      AND id_variasi = ?
                      AND batch_seharusnya = ?
                    ORDER BY created_at ASC, id ASC
                    FOR UPDATE
                ");
                    $stmtUpdateAnomali = $pdo->prepare("
                    UPDATE log_anomali_fefo
                    SET qty_disesuaikan = ?,
                        status = ?,
                        resolved_in_penjualan = ?,
                        resolved_at = NOW()
                    WHERE id = ?
                ");

                    foreach ($allBatchesSold as $abs) {
                        $varId = $abs['id_variasi'];
                        $batchSold = $abs['batch'];
                        $remainingSoldQty = intval($abs['qty'] ?? 0);
                        if ($remainingSoldQty <= 0)
                            continue;

                        $stmtFindOpen->execute([$varId, $batchSold]);
                        $openAnomalies = $stmtFindOpen->fetchAll(PDO::FETCH_ASSOC);

                        foreach ($openAnomalies as $oa) {
                            if ($remainingSoldQty <= 0)
                                break;
                            $anomaliId = (int) $oa['id'];
                            $totalQty = (int) $oa['qty'];
                            $currDisesuaikan = (int) $oa['qty_disesuaikan'];
                            $butuh = max(0, $totalQty - $currDisesuaikan);
                            if ($butuh <= 0)
                                continue;

                            $applied = min($remainingSoldQty, $butuh);
                            $newDisesuaikan = $currDisesuaikan + $applied;
                            $newStatus = ($newDisesuaikan >= $totalQty) ? 'disesuaikan' : 'sebagian';

                            $stmtUpdateAnomali->execute([$newDisesuaikan, $newStatus, $idPenjualan, $anomaliId]);
                            $remainingSoldQty -= $applied;
                        }
                    }
                }

                // Shopee cURL Sync (Backend retained - baca dari config/api_keys.php)
                $apiKeys = file_exists(__DIR__ . '/../config/api_keys.php') ? (require __DIR__ . '/../config/api_keys.php') : [];
                $shopeeApi = (!empty($apiKeys['shopee']['active']) && !empty($apiKeys['shopee']['api_key'])) ? $apiKeys['shopee'] : null;
                if ($shopeeApi) {
                    foreach ($cartItems as $item) {
                        $skuQ = $pdo->prepare("SELECT v.sku_variasi, sc.stok FROM produk_variasi v JOIN stok_toko sc ON sc.id_variasi=v.id WHERE v.id=? ");
                        $skuQ->execute([$item['id']]);
                        $skuRow = $skuQ->fetch();
                        if ($skuRow) {
                            $ch = curl_init('https://partner.shopeesz.com/api/v2/product/update_stock');
                            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode(['item_sku' => $skuRow['sku_variasi'], 'stock' => $skuRow['stok']]), CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $shopeeApi['api_key']], CURLOPT_TIMEOUT => 3]);
                            curl_exec($ch);
                            curl_close($ch);
                        }
                    }
                }

                $pdo->commit();
                $msg = "Transaksi berhasil! Invoice: <strong>$invoiceNo</strong> | Total: Rp " . number_format($totalHarga, 0, ',', '.') . " | <a href='cetak_invoice.php?no_invoice=$invoiceNo' target='_blank' class='underline font-bold ml-2 text-zc hover:text-zcHv'>Cetak Struk Nota</a>";
                $msgType = 'success';
            } catch (Exception $e) {
                $pdo->rollBack();
                $msg = "Gagal memproses transaksi: " . $e->getMessage();
                $msgType = 'error';
            }
        }
    }
}

// === LOKASI QUERY LOGIKA FEFO (KATALOG BATCH POS ORDER BY tgl_exp ASC) ===
$katalog = $pdo->prepare("
    SELECT v.id, v.sku_variasi, CONCAT(i.nama_produk,' - ',v.nama_variasi) AS nama,
           v.satuan_kecil, v.satuan_besar, v.rasio_konversi, v.harga_jual_kecil, v.harga_jual_besar, COALESCE(sc.stok,0) AS stok, i.kategori, v.gambar,
           (SELECT GROUP_CONCAT(serial_number ORDER BY created_at ASC SEPARATOR ',') FROM unit_serial WHERE id_variasi = v.id AND status='Tersedia') AS sn_list,
           (SELECT GROUP_CONCAT(CONCAT(no_batch, '|', stok_sisa) ORDER BY tgl_exp ASC, no_batch ASC SEPARATOR ',') FROM stok_batch WHERE id_variasi = v.id AND stok_sisa > 0 AND tgl_exp >= CURDATE()) AS batch_list,
           (SELECT GROUP_CONCAT(CONCAT(no_batch, '|', tgl_exp) SEPARATOR ',') FROM stok_batch WHERE id_variasi = v.id AND tgl_exp < CURDATE()) AS expired_batch_list,
           (SELECT COALESCE(SUM(stok_sisa), 0) FROM stok_batch WHERE id_variasi = v.id AND no_batch LIKE '%.%' AND tgl_exp >= CURDATE()) AS stok_eceran,
           (SELECT COALESCE(SUM(stok_sisa), 0) FROM stok_batch WHERE id_variasi = v.id AND no_batch NOT LIKE '%.%' AND tgl_exp >= CURDATE()) AS stok_dus
    FROM produk_variasi v JOIN produk_induk i ON v.id_produk_induk=i.id
    LEFT JOIN stok_toko sc ON sc.id_variasi=v.id 
    WHERE v.is_active=1 AND i.is_active=1 ORDER BY i.nama_produk ASC");
$katalog->execute();
$katalog = $katalog->fetchAll();

$shopeeOn = false;

// Query Anomali FEFO untuk Peringatan Panel Kasir (Toko ZenCare Medical)
$kasirUserId = $_SESSION["user_id"] ?? 0;
$userRole = $_SESSION["role"] ?? "kasir";

$stmtPendingKasir = $pdo->query("SELECT COUNT(*) FROM log_anomali_fefo WHERE status IN ('terlewat', 'sebagian')");
$anomaliPendingKasir = (int) $stmtPendingKasir->fetchColumn();

$stmtTotalKasir = $pdo->query("SELECT COUNT(*) FROM log_anomali_fefo WHERE (status IN ('terlewat', 'sebagian') OR DATE(created_at) >= DATE_SUB(CURDATE(), INTERVAL 30 DAY))");
$anomaliHariIniKasir = (int) $stmtTotalKasir->fetchColumn();

$stmtListAnomaliKasir = $pdo->query("
    SELECT la.*, CONCAT(pi.nama_produk, ' - ', pv.nama_variasi) AS nama_produk,
           pv.satuan_kecil, pv.satuan_besar,
           p.no_invoice, p_res.no_invoice AS no_invoice_resolved,
           u.nama_lengkap AS nama_kasir
    FROM log_anomali_fefo la
    JOIN produk_variasi pv ON la.id_variasi = pv.id
    JOIN produk_induk pi ON pv.id_produk_induk = pi.id
    LEFT JOIN penjualan p ON la.id_penjualan = p.id
    LEFT JOIN penjualan p_res ON la.resolved_in_penjualan = p_res.id
    LEFT JOIN users u ON la.id_user = u.id
    WHERE (la.status IN ('terlewat', 'sebagian') OR DATE(la.created_at) >= DATE_SUB(CURDATE(), INTERVAL 30 DAY))
    ORDER BY (la.status = 'terlewat') DESC, (la.status = 'sebagian') DESC, la.created_at DESC
");
$listAnomaliKasir = $stmtListAnomaliKasir->fetchAll();

// ==========================================
// Query Riwayat Transaksi Kasir Hari Ini (Read-Only & Cetak Ulang Struk)
// ==========================================
if ($userRole === "superadmin") {
    $stmtRiwayatKasir = $pdo->query("
        SELECT p.id, p.no_invoice, p.total_harga, p.metode_bayar_pos, p.created_at, u.nama_lengkap AS nama_kasir,
               (SELECT COUNT(*) FROM detail_penjualan WHERE id_penjualan = p.id) AS total_item
        FROM penjualan p
        LEFT JOIN users u ON p.id_user = u.id
        WHERE p.tipe_transaksi = 'pos' AND DATE(p.created_at) = CURDATE()
        ORDER BY p.id DESC
    ");
} else {
    $stmtRiwayatKasir = $pdo->prepare("
        SELECT p.id, p.no_invoice, p.total_harga, p.metode_bayar_pos, p.created_at, u.nama_lengkap AS nama_kasir,
               (SELECT COUNT(*) FROM detail_penjualan WHERE id_penjualan = p.id) AS total_item
        FROM penjualan p
        LEFT JOIN users u ON p.id_user = u.id
        WHERE p.tipe_transaksi = 'pos' AND DATE(p.created_at) = CURDATE() AND p.id_user = ?
        ORDER BY p.id DESC
    ");
    $stmtRiwayatKasir->execute([$kasirUserId]);
}
$riwayatKasirHariIni = $stmtRiwayatKasir->fetchAll(PDO::FETCH_ASSOC);

$totalTrxKasir = count($riwayatKasirHariIni);
$omzetKasirHariIni = 0;
$omzetTunaiKasir = 0;
$omzetNonTunaiKasir = 0;

foreach ($riwayatKasirHariIni as $rTrx) {
    $omzetKasirHariIni += (float) $rTrx['total_harga'];
    if (strtolower($rTrx['metode_bayar_pos'] ?? '') === 'tunai') {
        $omzetTunaiKasir += (float) $rTrx['total_harga'];
    } else {
        $omzetNonTunaiKasir += (float) $rTrx['total_harga'];
    }
}
?>
<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="Cache-Control" content="no-cache, no-store, must-revalidate">
    <meta http-equiv="Pragma" content="no-cache">
    <meta http-equiv="Expires" content="0">
    <title>Terminal POS Karyawan – ZenCare Medical</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    fontFamily: { sans: ['"Inter"', 'sans-serif'] },
                    colors: { zc: '#1a75d2', zcHv: '#1562b3', zcNavy: '#0f2d5a', zcLt: '#eef6fb', zcEm: '#059669', zcBrd: '#e2e8f0', zcMut: '#64748b', zcTxt: '#0f172a' }
                }
            }
        }
    </script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script src="<?= MIDTRANS_SNAP_URL ?>" data-client-key="<?= MIDTRANS_CLIENT_KEY ?>"></script>
    <script src="../assets/js/html5-qrcode.min.js?v=20261122c"></script>
    <script src="../assets/js/zxing-wasm-reader.js?v=20261122c"></script>
    <script src="../assets/js/zencare-barcode-boost.js?v=20261122g"></script>
    <style>
        ::-webkit-scrollbar {
            width: 5px;
            height: 5px;
        }

        ::-webkit-scrollbar-thumb {
            background: #cbd5e1;
            border-radius: 4px;
        }

        body {
            animation: fadeIn .15s ease;
            background-color: #f4f7fa;
        }

        @keyframes fadeIn {
            from {
                opacity: .85;
            }

            to {
                opacity: 1;
            }
        }

        /* Fix live camera viewport - menghilangkan potongan & garis hitam samping */
        #camera_scanner_view {
            width: 100% !important;
            overflow: hidden !important;
            border-radius: 0.375rem !important;
            background: #0f172a !important;
        }

        #camera_scanner_view video {
            width: 100% !important;
            height: auto !important;
            max-height: clamp(170px, 32vh, 240px) !important;
            object-fit: cover !important;
            border-radius: 0.375rem !important;
            display: block !important;
            margin: 0 auto !important;
        }

        #camera_scanner_view canvas {
            border-radius: 0.375rem !important;
        }

        #camera_scanner_view #qr-shaded-region {
            border-radius: 0.375rem !important;
        }

        /* Pastikan popup notifikasi SweetAlert2 SELALU tampil di atas modal kamera */
        .swal2-container {
            z-index: 20000 !important;
        }
        div.fixed.inset-0 > div.bg-white:not(.flex-col) {
            max-height: 92vh;
            overflow-y: auto;
        }

        /* Skala proporsional agar layar laptop 1280px–1536px tetap rapi seperti monitor 1920px */
        html {
            font-size: 16px;
        }

        @media (max-width: 1536px) and (min-width: 1367px) {
            html {
                font-size: 14.5px;
            }
        }

        @media (max-width: 1366px) and (min-width: 1024px) {
            html {
                font-size: 13.5px;
            }
        }

        .text-\[9px\],
        .text-\[10px\] {
            font-size: 0.7rem !important;
            line-height: 1.4 !important;
        }

        .text-\[11px\] {
            font-size: 0.75rem !important;
            line-height: 1.45 !important;
        }
    </style>
</head>

<body class="bg-[#f4f7fa] font-sans antialiased text-zcTxt min-h-screen flex flex-col">

    <!-- Top Utility Bar -->
    <div class="bg-[#0f2d5a] text-white text-[11px] py-1.5 px-6 border-b border-[#163a70]">
        <div class="max-w-7xl mx-auto flex items-center justify-between">
            <div class="flex items-center gap-3">
                <span class="font-bold tracking-wider uppercase text-sky-300">TERMINAL KASIR LURING (POS)</span>
                <span class="text-white/25">|</span>
                <span class="text-slate-200">Cabang Utama (Muharto) &mdash; Sinkronisasi Stok &amp; Batch FEFO
                    Realtime</span>
            </div>
            <div class="hidden sm:flex items-center gap-3 text-slate-200 font-mono text-[11px]">
                <span><?= date('d M Y') ?></span>
            </div>
        </div>
    </div>

    <!-- Main Topbar -->
    <header class="bg-white border-b border-slate-200 px-6 py-3.5 sticky top-0 z-30">
        <div class="max-w-7xl mx-auto flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div class="flex items-center gap-3.5">
                <div
                    class="w-11 h-11 rounded-full bg-white border border-slate-200 flex items-center justify-center shrink-0 overflow-hidden p-0.5">
                    <img src="../gambar/Logo.png" alt="ZenCare Logo" class="w-full h-full object-contain rounded-full"
                        onerror="this.style.display='none'">
                </div>
                <div>
                    <div class="flex items-center gap-2">
                        <h1 class="text-lg font-extrabold tracking-tight leading-none"><span class="text-[#0f2d5a]">POS
                                ZenCare</span> <span class="text-[#c0392b]">Medical</span></h1>
                    </div>
                    <div class="flex flex-wrap items-center gap-2.5 mt-1.5 text-xs text-slate-600 font-medium">
                        <span class="flex items-center gap-1.5 text-[#0f2d5a] font-semibold">
                            <svg class="w-3.5 h-3.5 text-[#1a75d2]" viewBox="0 0 24 24" fill="none"
                                stroke="currentColor" stroke-width="2">
                                <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2" />
                                <circle cx="12" cy="7" r="4" />
                            </svg>
                            <?= htmlspecialchars($_SESSION['nama_lengkap'] ?? 'Kasir') ?>
                        </span>
                        <span class="text-slate-300">|</span>
                        <?php if ($anomaliPendingKasir > 0): ?>
                            <button type="button" onclick="toggleBatchTerlewatPanel()"
                                class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded text-[11px] font-bold transition bg-amber-50 hover:bg-amber-100 text-amber-900 border border-amber-300 cursor-pointer shadow-sm"
                                title="Klik untuk membuka rincian deviasi batch obat">
                                <svg class="w-3.5 h-3.5 text-amber-600" viewBox="0 0 24 24" fill="none"
                                    stroke="currentColor" stroke-width="2">
                                    <circle cx="12" cy="12" r="10" />
                                    <line x1="12" y1="8" x2="12" y2="12" />
                                    <line x1="12" y1="16" x2="12.01" y2="16" />
                                </svg>
                                <span>Batch Terlewat (<?= $anomaliPendingKasir ?>)</span>
                                <span id="pill_arrow_indicator"
                                    class="text-[10px] text-amber-700 font-mono font-bold">▾</span>
                            </button>
                        <?php elseif ($anomaliHariIniKasir > 0): ?>
                            <button type="button" onclick="toggleBatchTerlewatPanel()"
                                class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded text-[11px] font-bold transition bg-slate-100 hover:bg-slate-200 text-slate-700 border border-slate-300 cursor-pointer shadow-sm"
                                title="Klik untuk membuka riwayat batch yang sudah disesuaikan">
                                <svg class="w-3.5 h-3.5 text-emerald-600" viewBox="0 0 24 24" fill="none"
                                    stroke="currentColor" stroke-width="2">
                                    <path d="M20 6L9 17l-5-5" />
                                </svg>
                                <span>Batch Selesai (<?= $anomaliHariIniKasir ?>)</span>
                                <span id="pill_arrow_indicator"
                                    class="text-[10px] text-slate-500 font-mono font-bold">▾</span>
                            </button>
                        <?php else: ?>
                            <button type="button" onclick="openKasirAnomaliModal()"
                                class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded text-[11px] font-semibold bg-[#eef6fb] hover:bg-[#dbeafe] text-[#0f2d5a] border border-[#cde3f5] transition cursor-pointer shadow-sm"
                                title="Klik untuk melihat log kepatuhan batch FEFO">
                                <svg class="w-3.5 h-3.5 text-[#1a75d2]" viewBox="0 0 24 24" fill="none"
                                    stroke="currentColor" stroke-width="2">
                                    <path d="M20 6L9 17l-5-5" />
                                </svg>
                                <span>Batch Sesuai FEFO</span>
                            </button>
                        <?php endif; ?>
                        <span class="text-slate-300">|</span>
                        <span class="flex items-center gap-1 text-slate-500">
                            <svg class="w-3.5 h-3.5 text-slate-400" viewBox="0 0 24 24" fill="none"
                                stroke="currentColor" stroke-width="2">
                                <path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z" />
                                <polyline points="9 22 9 12 15 12 15 22" />
                            </svg>
                            Pusat (Muharto)
                        </span>
                    </div>
                </div>
            </div>
            <div class="flex items-center gap-2 self-start sm:self-auto">
                <?php
                $posNotifs = zcGetStaffNotifications($pdo, $_SESSION['role'] ?? 'kasir');
                echo zcRenderNotificationBell($posNotifs, 'pos_' . ($_SESSION['role'] ?? 'kasir'));
                ?>
                <button type="button" onclick="openRiwayatModal()"
                    class="text-xs font-bold bg-[#eef6fb] hover:bg-[#dbeafe] text-[#0f2d5a] border border-[#cde3f5] px-3.5 py-2 rounded transition flex items-center gap-1.5"
                    title="Buka riwayat transaksi kasir hari ini dan cetak ulang struk">
                    <svg class="w-3.5 h-3.5 text-[#1a75d2]" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                        stroke-width="2">
                        <path d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                    </svg>
                    <span>Riwayat Hari Ini (<?= $totalTrxKasir ?>)</span>
                </button>
                <a href="../index.php"
                    class="text-xs font-bold bg-white hover:bg-slate-50 text-[#0f2d5a] border border-slate-300 px-3.5 py-2 rounded transition flex items-center gap-1.5">
                    <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M19 12H5M12 19l-7-7 7-7" />
                    </svg>
                    Dashboard Utama
                </a>
                <a href="../ecommerce/index.php" target="_blank"
                    class="text-xs font-bold bg-[#0f2d5a] hover:bg-[#1a75d2] text-white border border-[#0f2d5a] hover:border-[#1a75d2] px-3.5 py-2 rounded transition flex items-center gap-1.5">
                    <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M3 9l9-6 9 6v11a2 2 0 01-2 2H5a2 2 0 01-2-2z" />
                        <path d="M9 22V12h6v10" />
                    </svg>
                    Toko Online
                </a>
                <a href="../logout.php"
                    class="text-xs font-bold text-rose-600 hover:bg-rose-50 bg-white border border-rose-200 hover:border-rose-300 px-3.5 py-2 rounded transition">
                    Keluar
                </a>
            </div>
        </div>
    </header>

    <?php if ($sesiOpnameAktif): ?>
        <div class="bg-rose-700 text-white px-6 py-3 border-b border-rose-800">
            <div class="max-w-7xl mx-auto flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                <div class="flex items-center gap-3">
                    <svg class="w-5 h-5 text-white shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <rect x="3" y="11" width="18" height="11" rx="2" ry="2" />
                        <path d="M7 11V7a5 5 0 0 1 10 0v4" />
                    </svg>
                    <div>
                        <strong class="text-xs font-extrabold uppercase tracking-wider block">SESI STOK OPNAME SEDANG
                            BERLANGSUNG (Kode Sesi: <?= htmlspecialchars($sesiOpnameAktif['kode_sesi']) ?>)</strong>
                        <span class="text-xs text-rose-100">Seluruh transaksi penjualan kasir offline dinonaktifkan
                            sementara demi integritas perhitungan fisik gudang &amp; etalase.</span>
                    </div>
                </div>
                <span
                    class="bg-rose-900 border border-rose-400 px-3 py-1 rounded text-[11px] font-mono font-bold uppercase tracking-wider self-start sm:self-auto">Freeze
                    Mode Aktif</span>
            </div>
        </div>
    <?php endif; ?>

    <div class="max-w-7xl w-full mx-auto px-4 sm:px-6 py-5 flex-1">

        <?php if ($anomaliHariIniKasir > 0): ?>
            <!-- Panel Buka-Tutup Rincian Batch Terlewat (Default: Terminimize agar tidak mengganggu transaksi kasir) -->
            <div id="panel_batch_terlewat"
                class="mb-4 bg-white border border-slate-200 rounded-lg overflow-hidden transition-all duration-200">
                <!-- Header Bar (Netral & Minimalis, Bisa diklik untuk buka/tutup rincian) -->
                <div class="px-4 py-2.5 bg-[#f8fafc] border-b border-slate-200 flex items-center justify-between cursor-pointer select-none hover:bg-slate-100/70 transition"
                    onclick="toggleBatchTerlewatPanel()">
                    <div class="flex items-center gap-2.5">
                        <div
                            class="w-6 h-6 rounded bg-[#eef6fb] border border-[#cde3f5] text-[#0f2d5a] flex items-center justify-center font-bold text-xs flex-shrink-0">
                            <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <circle cx="12" cy="12" r="10" />
                                <line x1="12" y1="8" x2="12" y2="12" />
                                <line x1="12" y1="16" x2="12.01" y2="16" />
                            </svg>
                        </div>
                        <div class="text-xs font-medium text-[#0f2d5a] flex items-center gap-2">
                            <span
                                class="font-bold"><?= $anomaliPendingKasir > 0 ? 'Peringatan Batch Obat Terlewat (FEFO)' : 'Riwayat Penyesuaian Batch Obat' ?></span>
                            <span class="px-2 py-0.5 rounded bg-slate-200 text-slate-800 font-mono text-[10px] font-bold">
                                <?= $anomaliPendingKasir > 0 ? ($anomaliPendingKasir . ' Menunggu Dikeluarkan') : ($anomaliHariIniKasir . ' Sudah Disesuaikan') ?>
                            </span>
                        </div>
                    </div>
                    <div class="flex items-center gap-2 flex-shrink-0">
                        <button type="button" onclick="event.stopPropagation(); openKasirAnomaliModal();"
                            class="text-xs font-semibold text-[#1a75d2] hover:text-[#0f2d5a] bg-white hover:bg-blue-50 px-2.5 py-1 rounded border border-slate-300 transition flex items-center gap-1 cursor-pointer"
                            title="Buka dalam tampilan modal popup">
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M4 8V4m0 0h4M4 4l5 5m11-1V4m0 0h-4m4 0l-5 5M4 16v4m0 0h4m-4 0l5-5m11 5l-5-5m5 5v-4m0 4h-4">
                                </path>
                            </svg>
                            <span>Popup Dialog</span>
                        </button>
                        <button type="button" onclick="event.stopPropagation(); toggleBatchTerlewatPanel();"
                            class="text-xs font-semibold text-[#0f2d5a] bg-white hover:bg-slate-50 px-2.5 py-1 rounded border border-slate-300 transition flex items-center gap-1.5 cursor-pointer">
                            <span id="label_toggle_drawer">Buka Rincian</span>
                            <span id="icon_toggle_drawer" class="text-xs font-mono text-slate-500">▾</span>
                        </button>
                    </div>
                </div>

                <!-- Content Drawer: Tabel Rincian Batch (TERMINIMIZE SECARA DEFAULT: style="display: none;") -->
                <div id="drawer_batch_content" style="display: none;" class="p-4 bg-white max-h-64 overflow-y-auto">
                    <table class="w-full text-left text-xs border-collapse">
                        <thead>
                            <tr
                                class="bg-[#f8fafc] border-b border-slate-200 text-[#0f2d5a] font-bold text-[11px] uppercase tracking-wider">
                                <th class="py-2 px-3 text-center w-10">#</th>
                                <th class="py-2 px-3">Invoice / Waktu</th>
                                <th class="py-2 px-3">Nama Obat &amp; Satuan</th>
                                <th class="py-2 px-3 text-center">Batch Seharusnya</th>
                                <th class="py-2 px-3 text-center">Batch Diambil</th>
                                <th class="py-2 px-3 text-center">Qty</th>
                                <th class="py-2 px-3 text-center">Status Tindak Lanjut</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 text-slate-700">
                            <?php foreach ($listAnomaliKasir as $i => $row):
                                $isBesar = (($row['satuan_tipe'] ?? 'kecil') === 'besar');
                                $satLabel = $isBesar ? ($row['satuan_besar'] ?: 'Box') : ($row['satuan_kecil'] ?: 'Pcs');
                                $qtyTotal = (int) $row['qty'];
                                $qtyDis = (int) ($row['qty_disesuaikan'] ?? 0);
                                $rowStatus = $row['status'] ?? 'terlewat';
                                ?>
                                <tr class="hover:bg-slate-50/70">
                                    <td class="py-2 px-3 text-center text-slate-400 font-mono text-[11px]"><?= $i + 1 ?></td>
                                    <td class="py-2 px-3 font-mono font-bold text-[#0f2d5a] text-[11px]">
                                        <?= htmlspecialchars($row['no_invoice'] ?? '-') ?>
                                        <div class="text-[10px] text-slate-400 font-normal">
                                            <?= date('d/m H:i', strtotime($row['created_at'])) ?> WIB
                                        </div>
                                    </td>
                                    <td class="py-2 px-3">
                                        <div class="font-semibold text-slate-800">
                                            <?= htmlspecialchars($row['nama_produk'] ?? '-') ?>
                                        </div>
                                        <div class="mt-0.5"><span
                                                class="inline-block px-1.5 py-0.2 rounded text-[9px] font-semibold bg-slate-100 text-slate-600 border border-slate-200"><?= $isBesar ? 'Satuan Besar (Grosir)' : 'Satuan Kecil (Eceran)' ?></span>
                                        </div>
                                    </td>
                                    <td class="py-2 px-3 text-center"><span
                                            class="px-2 py-0.5 rounded bg-slate-100 text-slate-700 border border-slate-200 font-mono text-[11px] font-bold"><?= htmlspecialchars($row['batch_seharusnya'] ?? '-') ?></span>
                                    </td>
                                    <td class="py-2 px-3 text-center"><span
                                            class="px-2 py-0.5 rounded bg-slate-100 text-slate-700 border border-slate-200 font-mono text-[11px] font-bold"><?= htmlspecialchars($row['batch_diambil'] ?? '-') ?></span>
                                    </td>
                                    <td class="py-2 px-3 text-center font-bold text-slate-800">
                                        <?php if ($rowStatus === 'disesuaikan'): ?>
                                            <span class="text-emerald-700 font-mono"><?= $qtyTotal ?>/<?= $qtyTotal ?></span>
                                        <?php elseif ($rowStatus === 'sebagian'): ?>
                                            <span class="text-amber-700 font-mono"><?= $qtyDis ?>/<?= $qtyTotal ?></span>
                                        <?php else: ?>
                                            <span class="text-slate-800 font-mono">0/<?= $qtyTotal ?></span>
                                        <?php endif; ?>
                                        <span
                                            class="text-[10px] font-normal text-slate-500"><?= htmlspecialchars($satLabel) ?></span>
                                    </td>
                                    <td class="py-2 px-3 text-center">
                                        <?php if ($rowStatus === 'disesuaikan'): ?>
                                            <span
                                                class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded text-[10px] font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200">
                                                <svg class="w-3 h-3 text-emerald-600 shrink-0" viewBox="0 0 24 24" fill="none"
                                                    stroke="currentColor" stroke-width="2.5">
                                                    <polyline points="20 6 9 17 4 12" />
                                                </svg>
                                                <span>Disesuaikan (<?= $qtyTotal ?>/<?= $qtyTotal ?>)</span>
                                            </span>
                                            <div class="text-[9px] text-slate-500 mt-0.5 font-mono">di
                                                <?= htmlspecialchars($row['no_invoice_resolved'] ?? '-') ?>
                                            </div>
                                        <?php elseif ($rowStatus === 'sebagian'): ?>
                                            <span
                                                class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded text-[10px] font-semibold bg-amber-50 text-amber-800 border border-amber-300">
                                                <svg class="w-3 h-3 text-amber-600 shrink-0" viewBox="0 0 24 24" fill="none"
                                                    stroke="currentColor" stroke-width="2">
                                                    <circle cx="12" cy="12" r="10" />
                                                    <polyline points="12 6 12 12 16 14" />
                                                </svg>
                                                <span>Sebagian (<?= $qtyDis ?>/<?= $qtyTotal ?>)</span>
                                            </span>
                                            <div class="text-[9px] text-amber-700 mt-0.5 font-medium">Sisa
                                                <?= ($qtyTotal - $qtyDis) ?>             <?= htmlspecialchars($satLabel) ?> terlewat
                                            </div>
                                        <?php else: ?>
                                            <span
                                                class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded text-[10px] font-semibold bg-slate-100 text-slate-700 border border-slate-300">
                                                <svg class="w-3 h-3 text-slate-500 shrink-0" viewBox="0 0 24 24" fill="none"
                                                    stroke="currentColor" stroke-width="2">
                                                    <circle cx="12" cy="12" r="10" />
                                                    <line x1="12" y1="8" x2="12" y2="12" />
                                                    <line x1="12" y1="16" x2="12.01" y2="16" />
                                                </svg>
                                                <span>Menunggu Dikeluarkan</span>
                                            </span>
                                            <div class="text-[9px] text-slate-500 mt-0.5">Prioritaskan penjualan</div>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <div
                        class="mt-3 px-3 py-2 bg-[#f8fafc] border border-slate-200 rounded text-[11px] text-slate-600 flex items-center justify-between">
                        <span>Panel ini bersifat pendukung dan tidak memblokir aktivitas kasir.</span>
                        <button type="button" onclick="document.getElementById('panel_batch_terlewat').style.display='none'"
                            class="text-[10px] text-slate-500 hover:text-slate-800 underline">Sembunyikan Panel</button>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($msg): ?>
            <div
                class="mb-4 p-3.5 rounded-lg border text-xs font-semibold <?= $msgType === 'success' ? 'bg-emerald-50 border-emerald-200 text-emerald-900' : 'bg-rose-50 border-rose-200 text-rose-800' ?>">
                <?= $msg ?>
            </div>
        <?php endif; ?>

        <div class="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">

            <!-- Katalog Produk -->
            <div class="lg:col-span-7 bg-white border border-slate-200 rounded-lg overflow-hidden">
                <div
                    class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 px-5 py-3.5 bg-[#f8fafc] border-b border-slate-200">
                    <div>
                        <h2 class="text-sm font-extrabold text-[#0f2d5a] tracking-tight">Katalog Stok Cabang</h2>
                        <p class="text-[11px] text-slate-500">Pilih produk manual atau scan barcode kemasan fisik</p>
                    </div>
                    <div class="relative w-full sm:w-64">
                        <input type="text" id="pos_search" onkeyup="filterPos()" onkeydown="handlePosSearchKey(event)"
                            placeholder="Cari SKU / nama / batch / SN..."
                            class="w-full text-xs border border-slate-300 rounded px-3 py-2 pl-8 focus:outline-none focus:border-[#0f2d5a] bg-white text-slate-800">
                        <svg class="w-3.5 h-3.5 text-slate-400 absolute left-2.5 top-1/2 -translate-y-1/2" fill="none"
                            stroke="currentColor" viewBox="0 0 24 24">
                            <circle cx="11" cy="11" r="8" />
                            <line x1="21" y1="21" x2="16.65" y2="16.65" />
                        </svg>
                    </div>
                </div>
                <div class="grid grid-cols-2 sm:grid-cols-2 xl:grid-cols-3 gap-3.5 p-4 max-h-[680px] overflow-y-auto"
                    id="product_grid">
                    <?php foreach ($katalog as $item): ?>
                        <?php
                        $rawGambar = $item['gambar'] ?? '';
                        $arrGambar = $rawGambar ? array_filter(array_map('trim', explode(',', $rawGambar))) : [];
                        $mainGambar = !empty($arrGambar) ? $arrGambar[0] : '';

                        $imgSrc = '../assets/img/no-image.png';
                        if ($mainGambar) {
                            if (str_starts_with($mainGambar, 'http'))
                                $imgSrc = $mainGambar;
                            else if (str_contains($mainGambar, '/'))
                                $imgSrc = '../' . $mainGambar;
                            else
                                $imgSrc = '../assets/img/produk/' . $mainGambar;
                        }
                        $stok = intval($item['stok']);
                        $rasioItem = max(1, intval($item['rasio_konversi']));
                        if ($item['kategori'] === 'Obat' && $rasioItem > 1) {
                            $dusUtuh = floor(intval($item['stok_dus'] ?? 0) / $rasioItem);
                            $eceranSisa = intval($item['stok_eceran'] ?? 0);
                            $stokDusAttr = intval($item['stok_dus'] ?? 0);
                        } else {
                            $dusUtuh = 0;
                            $eceranSisa = intval($stok);
                            $stokDusAttr = 0;
                        }
                        ?>
                        <div class="product-card group bg-white border border-slate-200 hover:border-[#1a75d2] rounded-lg p-3 transition-colors flex flex-col justify-between"
                            data-id="<?= intval($item['id']) ?>"
                            data-search="<?= strtolower($item['nama'] . ' ' . $item['sku_variasi']) ?>"
                            data-sn="<?= strtolower($item['sn_list'] ?? '') ?>"
                            data-batch="<?= strtolower($item['batch_list'] ?? '') ?>"
                            data-expired-batch="<?= htmlspecialchars(strtolower($item['expired_batch_list'] ?? '')) ?>"
                            data-stok-eceran="<?= $eceranSisa ?>" data-stok-dus="<?= $stokDusAttr ?>">

                            <!-- Product Image Showcase -->
                            <div
                                class="relative w-full aspect-[4/3] bg-[#f8fafc] rounded border border-slate-200/80 p-2.5 overflow-hidden flex items-center justify-center mb-2.5 group-hover:bg-[#eef6fb]/50 transition-colors">
                                <img src="<?= htmlspecialchars($imgSrc) ?>" alt="img"
                                    class="w-full h-full object-contain mix-blend-multiply"
                                    onerror="this.onerror=null; this.src='../assets/img/no-image.png';">

                                <!-- Category Badge -->
                                <span
                                    class="absolute top-2 left-2 px-2 py-0.5 text-[9px] font-extrabold uppercase tracking-wider border <?= $item['kategori'] === 'Obat' ? 'bg-[#eef6fb] text-[#0f2d5a] border-[#cde3f5]' : 'bg-slate-100 text-slate-700 border-slate-300' ?>">
                                    <?= htmlspecialchars($item['kategori']) ?>
                                </span>

                                <!-- Multi-photo badge if available -->
                                <?php if (count($arrGambar) > 1): ?>
                                    <span
                                        class="absolute bottom-2 right-2 px-1.5 py-0.5 bg-[#0f2d5a]/85 text-white text-[8px] font-bold rounded flex items-center gap-0.5">
                                        <svg class="w-2.5 h-2.5 text-sky-300" viewBox="0 0 24 24" fill="none"
                                            stroke="currentColor" stroke-width="2.5">
                                            <rect x="3" y="3" width="18" height="18" rx="2" />
                                            <circle cx="8.5" cy="8.5" r="1.5" />
                                            <path d="M21 15l-5-5L5 21" />
                                        </svg>
                                        <?= count($arrGambar) ?>
                                    </span>
                                <?php endif; ?>
                            </div>

                            <!-- Title, SKU & Batch/SN Tags -->
                            <div class="mb-2.5">
                                <span
                                    class="text-[9.5px] font-mono font-semibold text-slate-400 block uppercase tracking-wider"><?= htmlspecialchars($item['sku_variasi']) ?></span>
                                <h4 class="text-xs font-extrabold text-[#0f2d5a] leading-snug line-clamp-2 mt-0.5 group-hover:text-[#1a75d2] transition-colors"
                                    title="<?= htmlspecialchars($item['nama']) ?>">
                                    <span class="text-xs font-bold"><?= htmlspecialchars($item['nama']) ?></span>
                                </h4>

                                <?php if (!empty($item['batch_list'])): ?>
                                    <div class="badge-batch-container mt-2 flex flex-wrap gap-1.5">
                                        <?php foreach (array_slice(explode(',', $item['batch_list']), 0, 2) as $b): ?>
                                            <span
                                                class="inline-block px-1.5 py-0.5 bg-[#eef6fb] text-[#0f2d5a] border border-[#cde3f5] rounded text-[9px] font-mono font-bold">B:
                                                <?= htmlspecialchars($b) ?></span>
                                        <?php endforeach; ?>
                                        <?php if (count(explode(',', $item['batch_list'])) > 2): ?>
                                            <span
                                                class="inline-block px-1.5 py-0.5 bg-slate-100 text-slate-600 border border-slate-200 rounded text-[9px] font-mono font-bold">+<?= count(explode(',', $item['batch_list'])) - 2 ?></span>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>

                                <?php if (!empty($item['sn_list'])): ?>
                                    <div class="badge-sn-container mt-2 flex flex-wrap gap-1.5">
                                        <?php foreach (array_slice(explode(',', $item['sn_list']), 0, 2) as $sn): ?>
                                            <span
                                                class="inline-block px-1.5 py-0.5 bg-slate-100 text-slate-700 border border-slate-300 rounded text-[9px] font-mono font-bold">SN:
                                                <?= htmlspecialchars($sn) ?></span>
                                        <?php endforeach; ?>
                                        <?php if (count(explode(',', $item['sn_list'])) > 2): ?>
                                            <span
                                                class="inline-block px-1.5 py-0.5 bg-slate-100 text-slate-500 border border-slate-200 rounded text-[9px] font-mono font-bold">+<?= count(explode(',', $item['sn_list'])) - 2 ?></span>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <div class="pt-2.5 border-t border-slate-200 flex flex-col gap-2">
                                <!-- Pilihan Harga Seimbang & Berpembatas -->
                                <?php if ($item['rasio_konversi'] > 1): ?>
                                    <div
                                        class="grid grid-cols-2 gap-1.5 p-1 bg-[#f8fafc] rounded border border-slate-200 text-center">
                                        <div class="bg-white rounded-sm p-1.5 border border-slate-200/80">
                                            <span
                                                class="text-[9px] font-bold text-slate-400 block uppercase tracking-wide">Eceran</span>
                                            <span class="text-xs font-extrabold text-[#0f2d5a] block">Rp
                                                <?= number_format($item['harga_jual_kecil'], 0, ',', '.') ?></span>
                                            <span class="text-[9px] font-medium text-slate-500 block">/
                                                <?= htmlspecialchars($item['satuan_kecil']) ?></span>
                                        </div>
                                        <div class="bg-white rounded-sm p-1.5 border border-slate-200/80">
                                            <span
                                                class="text-[9px] font-bold text-slate-400 block uppercase tracking-wide">Grosir</span>
                                            <span class="text-xs font-extrabold text-[#0f2d5a] block">Rp
                                                <?= number_format($item['harga_jual_besar'], 0, ',', '.') ?></span>
                                            <span class="text-[9px] font-medium text-slate-500 block">/
                                                <?= htmlspecialchars($item['satuan_besar']) ?></span>
                                        </div>
                                    </div>
                                <?php else: ?>
                                    <!-- Produk Kemasan Utuh Tunggal (Alkes / Non-Konversi) -->
                                    <div class="p-1 bg-[#f8fafc] rounded border border-slate-200 text-center">
                                        <div
                                            class="bg-white rounded-sm py-1.5 px-2.5 border border-slate-200/80 flex items-center justify-between">
                                            <span class="text-[9px] font-bold text-slate-400 uppercase tracking-wide">Harga
                                                Satuan</span>
                                            <div class="text-right">
                                                <span class="text-xs font-extrabold text-[#0f2d5a]">Rp
                                                    <?= number_format($item['harga_jual_kecil'], 0, ',', '.') ?></span>
                                                <span class="text-[9px] font-medium text-slate-500">/
                                                    <?= htmlspecialchars($item['satuan_besar'] ?: $item['satuan_kecil']) ?></span>
                                            </div>
                                        </div>
                                    </div>
                                <?php endif; ?>

                                <!-- Sisa Stok Terpisah (Besar vs Kecil) -->
                                <div
                                    class="sisa-stok-container px-2 py-1.5 rounded border text-[10px] <?= $stok > 0 ? 'bg-emerald-50/50 border-emerald-200 text-emerald-900' : 'bg-rose-50 border-rose-200 text-rose-700' ?> flex items-center justify-between">
                                    <span class="font-bold">Sisa Stok:</span>
                                    <div class="flex items-center gap-1 font-extrabold text-[10px]">
                                        <?php if ($item['rasio_konversi'] > 1): ?>
                                            <span
                                                class="bg-white px-1.5 py-0.5 rounded-sm border border-emerald-200/80 text-slate-700"><?= $dusUtuh ?>
                                                <?= htmlspecialchars($item['satuan_besar']) ?></span>
                                            <span class="text-slate-400">&bull;</span>
                                            <span
                                                class="bg-white px-1.5 py-0.5 rounded-sm border border-emerald-200/80 text-slate-700"><?= $eceranSisa ?>
                                                <?= htmlspecialchars($item['satuan_kecil']) ?></span>
                                        <?php else: ?>
                                            <span
                                                class="bg-white px-1.5 py-0.5 rounded-sm border border-emerald-200/80 text-slate-700"><?= $stok ?>
                                                <?= htmlspecialchars($item['satuan_besar'] ?: $item['satuan_kecil']) ?></span>
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <!-- Dropdown Satuan & Tombol Aksi -->
                                <div class="flex items-center gap-1.5">
                                    <?php if ($item['rasio_konversi'] > 1): ?>
                                        <div class="w-1/2">
                                            <select id="uom_<?= $item['id'] ?>"
                                                class="text-[11px] font-bold border border-slate-300 rounded px-2 py-1.5 bg-white text-[#0f2d5a] focus:outline-none focus:border-[#0f2d5a] w-full"
                                                <?= $stok <= 0 ? 'disabled' : '' ?>>
                                                <option value="kecil" selected>Ecer
                                                    (<?= htmlspecialchars($item['satuan_kecil']) ?>)</option>
                                                <option value="besar" <?= $dusUtuh <= 0 ? 'disabled' : '' ?>>Grosir
                                                    (<?= htmlspecialchars($item['satuan_besar']) ?>)</option>
                                            </select>
                                        </div>
                                    <?php else: ?>
                                        <input type="hidden" id="uom_<?= $item['id'] ?>" value="besar"
                                            data-label="<?= htmlspecialchars($item['satuan_besar'] ?: $item['satuan_kecil']) ?>">
                                        <div
                                            class="w-1/2 text-[10px] border border-slate-200 rounded px-2 py-1.5 bg-[#f8fafc] text-slate-600 text-center font-bold">
                                            <?= htmlspecialchars($item['satuan_besar'] ?: $item['satuan_kecil']) ?>
                                        </div>
                                    <?php endif; ?>

                                    <button type="button" data-id="<?= intval($item['id']) ?>"
                                        data-nama="<?= htmlspecialchars($item['nama'], ENT_QUOTES, 'UTF-8') ?>"
                                        data-hk="<?= floatval($item['harga_jual_kecil']) ?>"
                                        data-hb="<?= floatval($item['harga_jual_besar']) ?>"
                                        data-stok="<?= intval($stok) ?>"
                                        data-rasio="<?= intval($item['rasio_konversi']) ?: 1 ?>"
                                        data-kat="<?= htmlspecialchars($item['kategori'], ENT_QUOTES, 'UTF-8') ?>"
                                        onclick="addToPos(this, null)" <?= $stok <= 0 ? 'disabled' : '' ?>
                                        class="w-1/2 text-[11px] font-bold px-2 py-1.5 rounded border transition <?= $stok > 0 ? 'bg-[#0f2d5a] hover:bg-[#1a75d2] text-white border-[#0f2d5a] hover:border-[#1a75d2]' : 'bg-slate-100 text-slate-400 border-slate-200 cursor-not-allowed' ?>">
                                        + Pilih
                                    </button>
                                </div>

                                <?php if ($item['kategori'] === 'Obat' && (isset($item['stok_dus']) && $item['stok_dus'] > 0)): ?>
                                    <button type="button"
                                        onclick="triggerManualBongkar(<?= intval($item['id']) ?>, '<?= htmlspecialchars($item['nama'], ENT_QUOTES, 'UTF-8') ?>', '<?= htmlspecialchars($item['batch_list'] ?? '') ?>', <?= floatval($item['harga_jual_kecil']) ?>, <?= floatval($item['harga_jual_besar']) ?>, <?= intval($item['stok']) ?>, <?= intval($item['rasio_konversi']) ?: 1 ?>)"
                                        class="btn-bongkar-box w-full text-[9.5px] font-bold px-2 py-1 rounded bg-rose-50 text-rose-700 hover:bg-rose-100 border border-rose-200 transition flex items-center justify-center gap-1">
                                        <svg class="w-3 h-3 text-rose-600 shrink-0" fill="none" stroke="currentColor"
                                            viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" />
                                        </svg>
                                        <span>Bongkar Box (Tersisa:
                                            <?= isset($item['stok_eceran']) ? $item['stok_eceran'] : 0 ?>
                                            <?= htmlspecialchars($item['satuan_kecil']) ?>)</span>
                                    </button>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- Billing POS -->
            <div class="lg:col-span-5 bg-white border border-slate-200 rounded-lg flex flex-col sticky top-20">
                <div
                    class="px-5 py-3.5 bg-[#f8fafc] border-b border-slate-200 flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h2 class="text-sm font-extrabold text-[#0f2d5a] tracking-tight">Billing Transaksi</h2>
                        <p class="text-[11px] text-slate-500">Verifikasi fisik barcode sebelum bayar</p>
                    </div>
                    <div class="flex items-center gap-1.5">
                        <button type="button" onclick="openCameraScannerModal()"
                            class="px-2.5 py-1.5 bg-[#eef6fb] hover:bg-[#0f2d5a] text-[#0f2d5a] hover:text-white border border-[#cde3f5] hover:border-[#0f2d5a] rounded text-xs font-bold transition flex items-center gap-1.5"
                            title="Scan Barcode via Kamera Webcam Laptop">
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M3 9a2 2 0 012-2h.93a2 2 0 001.664-.89l.812-1.22A2 2 0 0110.07 4h3.86a2 2 0 011.664.89l.812 1.22A2 2 0 0018.07 7H19a2 2 0 012 2v9a2 2 0 01-2 2H5a2 2 0 01-2-2V9z" />
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M15 13a3 3 0 11-6 0 3 3 0 016 0z" />
                            </svg>
                            <span>Scan Kamera</span>
                        </button>
                        <input type="text" id="manual_barcode_input" placeholder="Scan / Ketik Barcode..."
                            autocomplete="off" onkeydown="handleManualBarcode(event)"
                            class="text-xs border border-slate-300 rounded px-2.5 py-1.5 focus:outline-none focus:border-[#0f2d5a] bg-white w-36 sm:w-40 transition-colors">
                    </div>
                </div>

                <div class="flex-1 overflow-y-auto max-h-[450px]">
                    <table class="w-full text-xs" id="pos_cart_table">
                        <thead
                            class="bg-slate-50 border-b border-slate-200 text-[#0f2d5a] text-[10px] font-extrabold uppercase tracking-wider">
                            <tr>
                                <th class="px-4 py-2.5 text-left">Item &amp; Validasi Batch/SN</th>
                                <th class="px-3 py-2.5 text-center">Qty</th>
                                <th class="px-4 py-2.5 text-right">Subtotal</th>
                                <th class="px-3 py-2.5 w-8"></th>
                            </tr>
                        </thead>
                        <tbody id="pos_cart_body" class="divide-y divide-slate-200">
                            <tr>
                                <td colspan="4" class="px-4 py-12 text-center text-slate-400 text-xs">Belum ada item.
                                    Pilih barang dari katalog atau scan barcode fisik.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="p-5 bg-[#f8fafc] border-t border-slate-200 space-y-3">
                    <div class="flex justify-between items-baseline pb-2 border-b border-slate-200">
                        <span class="text-xs font-extrabold text-slate-500 uppercase tracking-wider">Total
                            Pembayaran</span>
                        <span id="pos_total" class="text-2xl font-black text-[#0f2d5a]">Rp 0</span>
                    </div>
                    <form method="POST" id="form_pos">
                        <input type="hidden" name="aksi" value="bayar_pos">
                        <input type="hidden" name="cart_data" id="cart_input">
                        <input type="hidden" name="metode_pembayaran" id="form_metode_pembayaran" value="Tunai">
                        <input type="hidden" name="custom_invoice" id="form_custom_invoice" value="">
                        <button type="button" id="btn_pay" disabled onclick="openPaymentModal()"
                            class="w-full py-3 rounded text-xs font-extrabold uppercase tracking-wider transition bg-slate-200 text-slate-400 border border-slate-300 cursor-not-allowed">
                            <?= $sesiOpnameAktif ? 'Kasir Dibekukan (Stok Opname Aktif)' : 'Proses Pembayaran' ?>
                        </button>
                    </form>
                    <button onclick="clearCart()"
                        class="w-full py-2 rounded text-xs font-bold text-rose-600 bg-white hover:bg-rose-50 border border-rose-200 transition flex items-center justify-center gap-1.5">
                        <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                            stroke-linecap="round" stroke-linejoin="round">
                            <path
                                d="M3 6h18M19 6v14a2 2 0 01-2 2H7a2 2 0 01-2-2V6m3 0V4a2 2 0 012-2h4a2 2 0 012 2v2M10 11v6M14 11v6" />
                        </svg>
                        Kosongkan Keranjang
                    </button>
                </div>
            </div>

        </div>
    </div>

    <!-- Modal Pembayaran POS -->
    <div id="payment_modal"
        class="fixed inset-0 z-50 hidden bg-slate-900/60 backdrop-blur-xs flex items-center justify-center p-4">
        <div class="bg-white w-full max-w-md rounded-lg border border-slate-200 shadow-xl overflow-hidden transform transition-all scale-95 opacity-0 duration-200"
            id="modal_content">
            <div class="bg-[#0f2d5a] px-5 py-3.5 flex items-center justify-between">
                <h3 class="text-white font-extrabold text-xs uppercase tracking-wider">Proses Pembayaran Kasir</h3>
                <button onclick="closePaymentModal()" class="text-slate-300 hover:text-white transition">
                    <svg class="w-5 h-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                        <line x1="18" y1="6" x2="6" y2="18" />
                        <line x1="6" y1="6" x2="18" y2="18" />
                    </svg>
                </button>
            </div>
            <div class="p-6 space-y-4">
                <div class="text-center p-4 bg-[#eef6fb] rounded border border-[#cde3f5]">
                    <p class="text-[11px] font-bold text-[#1a75d2] uppercase tracking-wider mb-1">Total Tagihan</p>
                    <p class="text-3xl font-black text-[#0f2d5a]" id="modal_total_tagihan">Rp 0</p>
                </div>

                <div>
                    <label class="block text-xs font-bold text-[#0f2d5a] mb-1.5">Metode Pembayaran</label>
                    <select id="modal_metode" onchange="toggleNominalInput()"
                        class="w-full text-sm font-bold border border-slate-300 rounded px-3.5 py-2.5 focus:outline-none focus:border-[#0f2d5a] transition bg-white mb-2">
                        <option value="Tunai">Uang Tunai</option>
                        <option value="QRIS">QRIS / E-Wallet</option>
                        <option value="Transfer Bank">Transfer Bank</option>
                        <option value="Kartu Debit/Kredit">Kartu Debit/Kredit</option>
                    </select>
                </div>

                <div id="nominal_section">
                    <label class="block text-xs font-bold text-[#0f2d5a] mb-1.5">Nominal Uang Diberikan (Rp)</label>
                    <input type="text" id="modal_nominal" onkeyup="calcKembalian()" placeholder="Rp 0"
                        class="w-full text-2xl font-bold border border-slate-300 rounded px-3.5 py-2.5 focus:outline-none focus:border-[#0f2d5a] transition text-right text-[#0f2d5a]">
                    <div class="flex gap-2 mt-2.5">
                        <button type="button" onclick="setNominal(50000)"
                            class="flex-1 bg-white hover:bg-slate-50 text-slate-700 text-xs font-bold py-2 rounded border border-slate-300 transition">50.000</button>
                        <button type="button" onclick="setNominal(100000)"
                            class="flex-1 bg-white hover:bg-slate-50 text-slate-700 text-xs font-bold py-2 rounded border border-slate-300 transition">100.000</button>
                        <button type="button" onclick="setNominalUangPas()"
                            class="flex-1 bg-[#eef6fb] hover:bg-[#dcebf7] text-[#0f2d5a] text-xs font-bold py-2 rounded border border-[#cde3f5] transition">Uang
                            Pas</button>
                    </div>
                </div>

                <div class="flex items-center justify-between p-3.5 rounded border border-slate-200 bg-slate-50 transition-colors"
                    id="box_kembalian">
                    <span class="text-xs font-bold text-slate-500" id="lbl_kembalian">Menunggu Pembayaran</span>
                    <span class="text-xl font-bold text-[#0f2d5a]" id="val_kembalian">-</span>
                </div>

                <!-- Dynamic QRIS Midtrans Section -->
                <div id="qris_dynamic_section"
                    class="hidden p-4 rounded border border-[#cde3f5] bg-[#eef6fb]/60 text-center space-y-3">
                    <div class="flex items-center justify-between">
                        <span
                            class="text-xs font-extrabold text-[#0f2d5a] uppercase tracking-wider flex items-center gap-1.5">
                            <svg class="w-4 h-4 text-[#1a75d2]" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <rect x="3" y="3" width="7" height="7"></rect>
                                <rect x="14" y="3" width="7" height="7"></rect>
                                <rect x="14" y="14" width="7" height="7"></rect>
                                <rect x="3" y="14" width="7" height="7"></rect>
                            </svg>
                            QRIS KASIR LANGSUNG
                        </span>
                        <span
                            class="text-[10px] font-bold px-2.5 py-0.5 rounded bg-white border border-[#cde3f5] text-[#0f2d5a]"
                            id="qris_status_badge">Siap Dimunculkan</span>
                    </div>

                    <!-- Live Countdown Timer 5 Menit Kasir Walk-in -->
                    <div id="qris_timer_box"
                        class="hidden p-2.5 rounded bg-amber-50 border border-amber-200 text-amber-900 text-xs flex items-center justify-between">
                        <div class="flex items-center gap-1.5 font-semibold text-slate-700">
                            <svg class="w-4 h-4 text-amber-600 animate-spin" fill="none" stroke="currentColor"
                                viewBox="0 0 24 24">
                                <circle cx="12" cy="12" r="10" />
                                <polyline points="12 6 12 12 16 14" />
                            </svg>
                            <span>Batas Waktu Bayar Kasir:</span>
                        </div>
                        <div class="flex items-center gap-1">
                            <span id="qris_countdown_display"
                                class="font-mono font-black text-xs px-2.5 py-0.5 rounded bg-white border border-amber-300 text-amber-950">05:00</span>
                        </div>
                    </div>

                    <p class="text-xs text-slate-600">Klik tombol di bawah untuk membuka QRIS dengan nominal presisi
                        tagihan kasir (Batas bayar langsung di counter: <strong>5 Menit</strong>).</p>

                    <div class="pt-1">
                        <button type="button" id="btn_open_snap_qris" onclick="triggerMidtransPosQRIS()"
                            class="w-full py-2.5 px-4 rounded font-bold text-xs bg-[#0f2d5a] hover:bg-[#1a75d2] text-white transition flex items-center justify-center gap-2">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M12 4v1m6 11h2m-6 0h-2v4m0-11v3m0 0h.01M12 12h4.01M16 20h4M4 12h4m12 0h.01M5 8h2a1 1 0 001-1V5a1 1 0 00-1-1H5a1 1 0 00-1 1v2a1 1 0 001 1zm12 0h2a1 1 0 001-1V5a1 1 0 00-1-1h-2a1 1 0 00-1 1v2a1 1 0 001 1zM5 20h2a1 1 0 001-1v-2a1 1 0 00-1-1H5a1 1 0 00-1 1v2a1 1 0 001 1z" />
                            </svg>
                            Tampilkan QRIS Kasir
                        </button>
                    </div>

                    <div class="text-[10px] text-slate-500 flex items-center justify-center gap-1.5">
                        <span>Mendukung GoPay, BCA, Mandiri, ShopeePay, DANA, LinkAja, dsb.</span>
                    </div>
                </div>

                <div id="non_tunai_info"
                    class="hidden p-3.5 rounded border border-[#cde3f5] bg-[#eef6fb] text-[#0f2d5a] text-xs text-center font-medium">
                    Pastikan pembayaran melalui EDC / Transfer telah berhasil masuk sebelum menyelesaikan transaksi.
                </div>
            </div>
            <div class="p-4 border-t border-slate-200 bg-[#f8fafc] flex gap-2.5">
                <button onclick="closePaymentModal()"
                    class="flex-1 py-2.5 rounded text-xs font-bold bg-white text-slate-600 border border-slate-300 hover:bg-slate-100 transition">Batal</button>
                <button id="btn_submit_pay" onclick="submitPayment()" disabled
                    class="flex-[2] py-2.5 rounded text-xs font-extrabold uppercase tracking-wider bg-slate-200 text-slate-400 cursor-not-allowed transition">Selesaikan
                    Transaksi</button>
            </div>
        </div>
    </div>

    <!-- Modal Barcode Scanner Webcam / Kamera -->
    <div id="camera_modal"
        class="fixed inset-0 z-50 hidden bg-slate-900/70 backdrop-blur-xs flex items-center justify-center p-2 sm:p-4">
        <div class="bg-white w-full max-w-lg max-h-[94vh] flex flex-col rounded-lg shadow-2xl overflow-hidden transform transition-all scale-95 opacity-0 duration-200 border border-slate-200"
            id="camera_modal_content">
            <div class="bg-[#0f2d5a] px-4 py-3 flex items-center justify-between text-white shrink-0">
                <div class="flex items-center gap-2.5">
                    <div
                        class="w-8 h-8 rounded bg-white/10 border border-white/15 flex items-center justify-center shrink-0">
                        <svg class="w-4 h-4 text-sky-300" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                d="M3 9a2 2 0 012-2h.93a2 2 0 001.664-.89l.812-1.22A2 2 0 0110.07 4h3.86a2 2 0 011.664.89l.812 1.22A2 2 0 0018.07 7H19a2 2 0 012 2v9a2 2 0 01-2 2H5a2 2 0 01-2-2V9z" />
                            <circle cx="12" cy="13" r="3" />
                        </svg>
                    </div>
                    <div>
                        <h3 class="font-bold text-sm leading-tight">Live Barcode Scanner Kamera</h3>
                        <p class="text-[11px] text-slate-300">Arahkan barcode / SN produk ke kamera laptop atau webcam
                        </p>
                    </div>
                </div>
                <button type="button" onclick="closeCameraScannerModal()"
                    class="text-slate-300 hover:text-white transition p-1">
                    <svg class="w-5 h-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                        <line x1="18" y1="6" x2="6" y2="18" />
                        <line x1="6" y1="6" x2="18" y2="18" />
                    </svg>
                </button>
            </div>

            <div class="p-3.5 sm:p-4 space-y-2.5 overflow-y-auto flex-1 min-h-0">
                <!-- Camera Viewport Box -->
                <div
                    class="relative bg-slate-900 rounded-md overflow-hidden border border-slate-700 min-h-[175px] flex items-center justify-center">
                    <div id="camera_scanner_view" class="w-full"></div>
                    <div id="camera_loading_indicator" class="text-center p-4 text-white text-xs">
                        <div
                            class="inline-block w-8 h-8 border-4 border-white/20 border-t-white rounded-full animate-spin mb-2">
                        </div>
                        <p>Memulai kamera...</p>
                    </div>
                </div>

                <!-- Camera Selector & Feedback -->
                <div class="flex items-center justify-between gap-3 text-xs">
                    <div class="flex-1 min-w-0">
                        <label class="block text-[11px] font-bold text-slate-500 mb-1">Pilih Perangkat Kamera:</label>
                        <select id="camera_device_select" onchange="changeCameraDevice(this.value)"
                            class="w-full bg-white border border-slate-300 rounded px-2.5 py-1.5 text-xs text-slate-700 font-semibold focus:outline-none focus:border-[#0f2d5a]">
                            <option value="">Deteksi kamera...</option>
                        </select>
                    </div>
                    <div class="text-right shrink-0">
                        <span
                            class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded text-[10px] font-bold bg-emerald-50 border border-emerald-200 text-emerald-800"
                            id="scan_status_badge">
                            <span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span>
                            <span>Scanner Aktif</span>
                        </span>
                    </div>
                </div>

                <!-- Live Status & Feedback Transaksi (Anti-Bingung & Anti-Double Scan) -->
                <div id="cam_feedback_card"
                    class="p-2.5 rounded bg-[#f8fafc] border border-slate-200 text-xs transition-all">
                    <div class="flex items-center justify-between mb-1.5 pb-1.5 border-b border-slate-200">
                        <div class="flex items-center gap-1.5">
                            <span class="text-[11px] font-bold text-[#0f2d5a]">Keranjang Kasir Realtime:</span>
                        </div>
                        <div class="flex items-center gap-2">
                            <span id="cam_cart_count_badge"
                                class="px-2 py-0.5 rounded text-[10px] font-extrabold bg-[#eef6fb] text-[#0f2d5a] border border-[#cde3f5]">0
                                Item</span>
                            <span id="cam_cart_total_badge" class="text-xs font-black text-[#0f2d5a]">Rp 0</span>
                        </div>
                    </div>

                    <div class="flex items-center justify-between gap-2">
                        <div class="min-w-0 flex-1">
                            <span class="text-[9.5px] font-bold text-slate-400 uppercase tracking-wider block">Scan
                                Terakhir:</span>
                            <span id="cam_last_product_label"
                                class="font-bold text-xs text-slate-700 truncate block">Arahkan barcode ke kotak
                                kamera</span>
                        </div>
                        <span id="cam_cooldown_indicator"
                            class="text-[10px] font-extrabold text-emerald-700 bg-emerald-50 px-2.5 py-1 rounded border border-emerald-200 shrink-0">
                            Siap Scan
                        </span>
                    </div>
                </div>

                <!-- Last Scanned Info Card (Compact) -->
                <div id="last_scanned_box"
                    class="px-3 py-2 rounded bg-[#eef6fb] border border-[#cde3f5] text-xs text-[#0f2d5a] flex items-center justify-between">
                    <div>
                        <span
                            class="text-[9.5px] font-bold text-[#1a75d2] uppercase tracking-wider inline mr-1">Barcode:</span>
                        <span id="last_scanned_code" class="font-mono font-bold text-xs text-[#0f2d5a]">-</span>
                    </div>
                    <span id="last_scanned_time" class="text-[10px] text-slate-500 font-medium">Belum ada scan</span>
                </div>
            </div>

            <div
                class="px-4 py-3 border-t border-slate-200 bg-[#f8fafc] flex flex-wrap justify-between items-center gap-2 shrink-0">
                <span class="text-[11px] text-slate-500">Tahan stiker &plusmn;20&ndash;30 cm agar tidak buram &bull;
                    Otomatis bip saat terbaca.</span>
                <div class="flex items-center gap-2">
                    <input type="file" id="pos_file_scanner_input" accept="image/*" class="hidden"
                        onchange="scanPosBarcodeFromFile(this)">
                    <label for="pos_file_scanner_input"
                        class="cursor-pointer px-3.5 py-2 rounded text-xs font-bold bg-[#eef6fb] hover:bg-sky-100 text-[#0f2d5a] border border-[#cde3f5] transition inline-flex items-center gap-1.5">
                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />
                        </svg>
                        <span>Upload Foto Barcode</span>
                    </label>
                    <button type="button" onclick="closeCameraScannerModal()"
                        class="px-4 py-2 rounded text-xs font-bold bg-white hover:bg-slate-100 text-slate-700 border border-slate-300 transition">
                        Tutup Scanner
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal Riwayat Transaksi Kasir Hari Ini (Read-Only & Reprint Struk) -->
    <div id="riwayat_modal"
        class="fixed inset-0 z-50 hidden bg-slate-900/60 backdrop-blur-xs flex items-center justify-center p-4">
        <div class="bg-white w-full max-w-3xl rounded-lg shadow-2xl overflow-hidden transform transition-all scale-95 opacity-0 duration-200 border border-slate-200 flex flex-col max-h-[90vh]"
            id="riwayat_modal_content">
            <!-- Modal Header -->
            <div class="bg-[#0f2d5a] px-6 py-4 flex items-center justify-between text-white shrink-0">
                <div class="flex items-center gap-2.5">
                    <div class="w-8 h-8 rounded bg-white/10 flex items-center justify-center text-sky-300">
                        <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                        </svg>
                    </div>
                    <div>
                        <h3 class="text-sm font-bold text-white leading-tight">Riwayat Transaksi Kasir Hari Ini</h3>
                        <p class="text-[11px] text-slate-300">Daftar transaksi POS luring &bull; <?= date('d M Y') ?>
                        </p>
                    </div>
                </div>
                <button type="button" onclick="closeRiwayatModal()"
                    class="text-slate-300 hover:text-white transition p-1">
                    <svg class="w-5 h-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                        <line x1="18" y1="6" x2="6" y2="18" />
                        <line x1="6" y1="6" x2="18" y2="18" />
                    </svg>
                </button>
            </div>

            <!-- Ringkasan Rekap Kasir Shift Hari Ini -->
            <div class="p-5 border-b border-slate-200 bg-[#f8fafc] shrink-0">
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 text-center">
                    <div class="bg-white p-3 rounded border border-slate-200 shadow-2xs">
                        <span class="text-[11px] text-slate-500 font-medium block">Total Transaksi Selesai</span>
                        <strong class="text-base font-bold text-[#0f2d5a]"><?= $totalTrxKasir ?> Transaksi</strong>
                    </div>
                    <div class="bg-white p-3 rounded border border-slate-200 shadow-2xs">
                        <span class="text-[11px] text-slate-500 font-medium block">Total Omzet Kasir Hari Ini</span>
                        <strong class="text-base font-bold text-emerald-600">Rp
                            <?= number_format($omzetKasirHariIni, 0, ',', '.') ?></strong>
                    </div>
                    <div class="bg-white p-3 rounded border border-slate-200 shadow-2xs">
                        <span class="text-[11px] text-slate-500 font-medium block">Rincian Pembayaran</span>
                        <div class="text-xs font-semibold text-slate-700 mt-0.5">
                            <span class="text-sky-700">Tunai: Rp
                                <?= number_format($omzetTunaiKasir, 0, ',', '.') ?></span>
                            <span class="text-slate-300 mx-1">|</span>
                            <span class="text-purple-700">QRIS: Rp
                                <?= number_format($omzetNonTunaiKasir, 0, ',', '.') ?></span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Tabel Riwayat Transaksi Kasir (Scrollable) -->
            <div class="p-5 overflow-y-auto flex-1">
                <?php if (empty($riwayatKasirHariIni)): ?>
                    <div class="text-center py-10 bg-slate-50 rounded border border-dashed border-slate-200">
                        <svg class="w-10 h-10 text-slate-300 mx-auto mb-2" viewBox="0 0 24 24" fill="none"
                            stroke="currentColor" stroke-width="1.5">
                            <path
                                d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2" />
                        </svg>
                        <p class="text-xs font-bold text-slate-600">Belum ada transaksi POS yang diselesaikan hari ini.</p>
                        <p class="text-[11px] text-slate-400 mt-1">Transaksi yang Anda proses akan otomatis muncul di sini
                            dan dapat dicetak ulang sewaktu-waktu.</p>
                    </div>
                <?php else: ?>
                    <div class="overflow-x-auto border border-slate-200 rounded">
                        <table class="w-full text-left text-xs">
                            <thead class="bg-slate-100 text-[#0f2d5a] font-bold border-b border-slate-200">
                                <tr>
                                    <th class="py-2.5 px-3">Waktu</th>
                                    <th class="py-2.5 px-3">No. Invoice</th>
                                    <th class="py-2.5 px-3 text-center">Jumlah Item</th>
                                    <th class="py-2.5 px-3">Metode Bayar</th>
                                    <th class="py-2.5 px-3 text-right">Total Bayar</th>
                                    <th class="py-2.5 px-3 text-center">Aksi</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100 font-sans">
                                <?php foreach ($riwayatKasirHariIni as $trx): ?>
                                    <tr class="hover:bg-slate-50 transition">
                                        <td class="py-2.5 px-3 text-slate-500 font-mono text-[11px]">
                                            <?= date('H:i', strtotime($trx['created_at'])) ?> WIB
                                        </td>
                                        <td class="py-2.5 px-3 font-mono font-bold text-[#0f2d5a]">
                                            <?= htmlspecialchars($trx['no_invoice']) ?>
                                        </td>
                                        <td class="py-2.5 px-3 text-center text-slate-600">
                                            <?= $trx['total_item'] ?> produk
                                        </td>
                                        <td class="py-2.5 px-3">
                                            <span
                                                class="inline-block px-2 py-0.5 rounded text-[10px] font-bold <?= strtolower($trx['metode_bayar_pos'] ?? '') === 'tunai' ? 'bg-sky-50 text-sky-800 border border-sky-200' : 'bg-purple-50 text-purple-800 border border-purple-200' ?>">
                                                <?= htmlspecialchars($trx['metode_bayar_pos'] ?? 'Tunai') ?>
                                            </span>
                                        </td>
                                        <td class="py-2.5 px-3 text-right font-bold text-[#0f2d5a]">
                                            Rp <?= number_format($trx['total_harga'], 0, ',', '.') ?>
                                        </td>
                                        <td class="py-2.5 px-3 text-center">
                                            <a href="cetak_invoice.php?no_invoice=<?= urlencode($trx['no_invoice']) ?>"
                                                target="_blank"
                                                class="inline-flex items-center gap-1 px-2.5 py-1 rounded bg-white hover:bg-slate-100 text-[#0f2d5a] border border-slate-300 font-bold text-[11px] transition shadow-2xs"
                                                title="Cetak ulang struk nota belanja">
                                                <svg class="w-3.5 h-3.5 text-[#1a75d2]" viewBox="0 0 24 24" fill="none"
                                                    stroke="currentColor" stroke-width="2">
                                                    <polyline points="6 9 6 2 18 2 18 9"></polyline>
                                                    <path
                                                        d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2">
                                                    </path>
                                                    <rect x="6" y="14" width="12" height="8"></rect>
                                                </svg>
                                                <span>Cetak Ulang</span>
                                            </a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Modal Footer -->
            <div
                class="p-4 border-t border-slate-200 bg-[#f8fafc] flex flex-col sm:flex-row justify-between items-center gap-2 shrink-0">
                <span class="text-[11px] text-slate-500 italic">*Data riwayat kasir bersifat read-only. Pembatalan
                    transaksi atau retur uang harus melalui wewenang Admin/Superadmin.</span>
                <button type="button" onclick="closeRiwayatModal()"
                    class="px-4 py-2 rounded text-xs font-bold bg-white hover:bg-slate-100 text-slate-700 border border-slate-300 transition">
                    Tutup Riwayat
                </button>
            </div>
        </div>
    </div>

    <script>
        let cart = [];

        function computeAllocations(item, targetQty) {
            if (!item.needs_verification) {
                item.allocations = [];
                item.alkes_allocations = [];
                return;
            }

            // 1. Alkes dengan Nomor Seri (SN)
            if (item.sn_list && item.sn_list.trim().length > 0) {
                var currentAlkes = item.alkes_allocations || [];
                var newAlkes = [];
                for (var k = 0; k < targetQty; k++) {
                    if (currentAlkes[k] && currentAlkes[k].verified) {
                        newAlkes.push(currentAlkes[k]);
                    } else {
                        newAlkes.push({
                            unit_index: k + 1,
                            sn: (currentAlkes[k] && currentAlkes[k].sn) ? currentAlkes[k].sn : null,
                            verified: false,
                            is_anomaly: false,
                            sn_seharusnya: null
                        });
                    }
                }
                item.alkes_allocations = newAlkes;
                item.allocations = [];
                return;
            }

            // 2. Produk dengan Batch (Obat ATAU Alkes BMHP seperti Strip Gula Darah, dsb)
            if (item.batch_list && item.batch_list.trim().length > 0) {
                var rawList = item.batch_list || '';
                var entries = rawList ? rawList.split(',').map(function (s) {
                    var p = s.split('|');
                    return { code: p[0].trim(), stockPcs: parseInt(p[1]) || 0 };
                }) : [];

                var productRasio = item.product_rasio || item.rasio || 1;
                var relevant = entries.filter(function (b) {
                    var isEceran = b.code.includes('.');
                    if (productRasio <= 1) return true; // Single UOM: semua batch dapat dialokasikan
                    return (item.satuan_tipe === 'kecil' && isEceran) || (item.satuan_tipe === 'besar' && !isEceran);
                });

                relevant.forEach(function (b) {
                    b.stockUom = (item.satuan_tipe === 'besar' && productRasio > 1) ? Math.floor(b.stockPcs / productRasio) : b.stockPcs;
                });

                var prevAllocations = item.allocations || [];
                var verifiedAllocations = prevAllocations.filter(function (al) { return al.verified; });

                var newAllocations = [];
                var remainingNeeded = targetQty;

                // Retain verified allocations up to targetQty
                for (var v = 0; v < verifiedAllocations.length; v++) {
                    var val = verifiedAllocations[v];
                    if (remainingNeeded <= 0) break;
                    var takeVer = Math.min(val.qty, remainingNeeded);
                    newAllocations.push({
                        batch: val.batch,
                        qty: takeVer,
                        verified: true,
                        scanned_batch: val.scanned_batch || val.batch,
                        is_anomaly: val.is_anomaly || false,
                        batch_seharusnya: val.batch_seharusnya || null
                    });
                    remainingNeeded -= takeVer;
                }

                // If more qty is needed, allocate from available batches in FEFO order
                if (remainingNeeded > 0) {
                    var batchUsedMap = {};
                    newAllocations.forEach(function (al) {
                        var bKey = (al.scanned_batch || al.batch).toLowerCase();
                        batchUsedMap[bKey] = (batchUsedMap[bKey] || 0) + al.qty;
                    });

                    for (var bIdx = 0; bIdx < relevant.length; bIdx++) {
                        if (remainingNeeded <= 0) break;
                        var b = relevant[bIdx];
                        var used = batchUsedMap[b.code.toLowerCase()] || 0;
                        var avail = b.stockUom - used;
                        if (avail > 0) {
                            var take = Math.min(avail, remainingNeeded);

                            // Cek apakah batch ini sudah ada di alokasi dan sudah diverifikasi sebelumnya
                            var existingAlloc = newAllocations.find(function (al) {
                                return (al.scanned_batch || al.batch).toLowerCase() === b.code.toLowerCase();
                            });

                            if (existingAlloc && existingAlloc.verified) {
                                // Jika batch yang sama sudah diverifikasi kasir, penambahan kuantitas otomatis ikut terverifikasi
                                existingAlloc.qty += take;
                            } else {
                                newAllocations.push({
                                    batch: b.code,
                                    qty: take,
                                    verified: false,
                                    scanned_batch: null,
                                    is_anomaly: false,
                                    batch_seharusnya: null
                                });
                            }
                            remainingNeeded -= take;
                            batchUsedMap[b.code.toLowerCase()] = used + take;
                        }
                    }
                }

                item.allocations = newAllocations;
                item.alkes_allocations = [];
                return;
            }

            item.allocations = [];
            item.alkes_allocations = [];
        }

        function addToPos(btnElement, scannedCode = null) {
            try {
                var card = btnElement.closest('.product-card');
                var rawSn = card ? (card.getAttribute('data-sn') || '') : '';
                var rawBatch = card ? (card.getAttribute('data-batch') || '') : '';

                var id = parseInt(btnElement.getAttribute('data-id'));
                var name = btnElement.getAttribute('data-nama');
                var hargaKecil = parseFloat(btnElement.getAttribute('data-hk'));
                var hargaBesar = parseFloat(btnElement.getAttribute('data-hb'));
                var rawTotalStock = parseInt(btnElement.getAttribute('data-stok'));
                var rasio = parseInt(btnElement.getAttribute('data-rasio')) || 1;
                var kat = btnElement.getAttribute('data-kat');

                var rawEceran = card ? card.getAttribute('data-stok-eceran') : null;
                var rawDus = card ? card.getAttribute('data-stok-dus') : null;
                var stokEceran = (rawEceran !== null) ? parseInt(rawEceran) : rawTotalStock;
                var stokDus = (rawDus !== null) ? parseInt(rawDus) : 0;

                var hasBatch = (rawBatch && rawBatch.trim().length > 0);
                var hasSn = (rawSn && rawSn.trim().length > 0);
                var needsVerification = (hasBatch || hasSn);

                var sel = document.getElementById('uom_' + id);
                var uomType = 'kecil';
                if (sel) {
                    uomType = (sel.tagName.toLowerCase() === 'select') ? sel.value : (sel.value || 'kecil');
                }
                if (rasio <= 1) {
                    uomType = 'kecil';
                }

                if (scannedCode) {
                    if (rasio <= 1) {
                        uomType = 'kecil';
                    } else {
                        // Produk Multi-UOM (rasio > 1, e.g. Obat Dus & Eceran)
                        var isScannedSubBatch = scannedCode.includes('.');
                        var scannedUom = isScannedSubBatch ? 'kecil' : 'besar';

                        // Cek apakah di keranjang SUDAH ADA item dengan satuan yang sesuai dengan fisik yang discan
                        var matchingCartItem = cart.find(ci => parseInt(ci.id) === id && ci.satuan_tipe === scannedUom);

                        if (matchingCartItem) {
                            // Keranjang memiliki item yang cocok dengan UOM yang discan (misal kardus untuk kardus, eceran untuk eceran)
                            uomType = scannedUom;
                        } else {
                            // Keranjang TIDAK memiliki item dengan UOM yang discan
                            // Cek apakah ada item dengan UOM kebalikannya yang masih BELUM diverifikasi
                            var oppositeUom = (scannedUom === 'besar') ? 'kecil' : 'besar';
                            var oppositeCartItem = cart.find(ci => parseInt(ci.id) === id && ci.satuan_tipe === oppositeUom);

                            var hasUnverifiedOpposite = oppositeCartItem && (oppositeCartItem.allocations || []).some(al => !al.verified);

                            if (hasUnverifiedOpposite) {
                                // Benar-benar salah ambil kemasan fisik karena di keranjang pesanan hanya ada satuan lain yang belum terverifikasi
                                if (oppositeUom === 'kecil' && scannedUom === 'besar') {
                                    var allBatchesRaw = rawBatch ? rawBatch.split(',').map(b => b.split('|')[0].trim().toLowerCase()) : [];
                                    if (allBatchesRaw.includes(scannedCode.toLowerCase())) {
                                        resetPosScanState('Salah kemasan fisik — siap scan ulang');
                                        Swal.fire({
                                            title: 'Salah Ambil Fisik',
                                            html: 'Di keranjang pesanan adalah <b>ECERAN (Kecil)</b>, tetapi fisik yang Anda scan adalah <b>GROSIR / DUS (Besar)</b>.<br><br><span class="text-xs text-slate-500">Silakan ambil kemasan eceran (sub-batch bertitik) atau tambahkan kardus ke keranjang terlebih dahulu.</span>',
                                            icon: 'error'
                                        });
                                        return;
                                    }
                                } else if (oppositeUom === 'besar' && scannedUom === 'kecil') {
                                    resetPosScanState('Salah kemasan fisik — siap scan ulang');
                                    Swal.fire({
                                        title: 'Salah Ambil Fisik',
                                        html: 'Di keranjang pesanan adalah <b>GROSIR / DUS (Besar)</b>, tetapi fisik yang Anda scan adalah <b>ECERAN (Kecil)</b>.<br><br><span class="text-xs text-slate-500">Silakan ambil kemasan kardus utuh atau tambahkan eceran ke keranjang terlebih dahulu.</span>',
                                        icon: 'error'
                                    });
                                    return;
                                }
                            }

                            // Jika tidak ada konflik (belum ada di keranjang, atau item satuan sebelumnya sudah 100% diverifikasi)
                            uomType = scannedUom;
                            if (sel) {
                                sel.value = scannedUom;
                            }
                        }
                    }
                }

                var maxStockToPass = rawTotalStock;
                if (hasBatch && rasio > 1) {
                    maxStockToPass = (uomType === 'kecil') ? stokEceran : stokDus;
                }

                // === KONVERSI DARURAT CHECK (Berlaku untuk Klik Manual & Scan Umum barang multi-UOM) ===
                if (hasBatch && rasio > 1 && uomType === 'kecil' && !scannedCode) {
                    var allBatchesManual = rawBatch.split(',').map(b => b.split('|')[0]);
                    var eceranBatchesManual = allBatchesManual.filter(b => b.includes('.'));
                    var dusBatchesManual = allBatchesManual.filter(b => !b.includes('.'));

                    if (eceranBatchesManual.length === 0 && dusBatchesManual.length > 0) {
                        Swal.fire({
                            title: 'Stok Eceran Kosong!',
                            html: '<div class="text-left text-sm mb-3">Sistem mendeteksi stok etalase (eceran) kosong, tetapi masih ada stok <b>Dus/Karton utuh</b> di gudang.<br><br>Apakah Anda ingin membuka 1 Dus untuk dijual eceran sekarang?</div><div class="bg-rose-50 text-rose-700 p-3 rounded text-xs font-bold border border-rose-200">KONFIRMASI: Pastikan Anda benar-benar akan merobek/membuka fisik kardus utuh! Aksi ini akan mencatat histori log secara permanen.</div>',
                            icon: 'warning',
                            showCancelButton: true,
                            confirmButtonText: 'Ya, Robek 1 Dus',
                            cancelButtonText: 'Batal',
                            confirmButtonColor: '#3085d6',
                            cancelButtonColor: '#d33'
                        }).then((result) => {
                            if (result.isConfirmed) {
                                konversiCepat(id, name, hargaKecil, hargaBesar, rawTotalStock, rasio, scannedCode, rawSn, rawBatch, dusBatchesManual[0], needsVerification, uomType);
                            }
                        });
                        return;
                    }
                }

                processAddToCart(id, name, hargaKecil, hargaBesar, maxStockToPass, rasio, scannedCode, rawSn, rawBatch, false, null, needsVerification, uomType, stokEceran, kat);
            } catch (e) {
                alert("Terjadi Error Javascript di addToPos: " + e.message);
            }
        }

        function processAddToCart(id, name, hargaKecil, hargaBesar, maxStockPcs, rasio, scannedCode, rawSn, rawBatch, isAnomaly = false, batchSeharusnya = null, needsVerification = false, passedUomType = null, stokEceranFisik = 0, kat = null) {
            if (!kat) {
                var btnRef = document.querySelector('button[data-id="' + id + '"]');
                kat = btnRef ? (btnRef.getAttribute('data-kat') || 'Obat') : 'Obat';
            }
            if (kat === 'Obat' || kat === 'Alat Kesehatan') {
                needsVerification = true;
            }
            var sel = document.getElementById('uom_' + id);
            var uomType = passedUomType ? passedUomType : (sel ? sel.value : 'kecil');
            var uomLabel = '';
            if (sel) {
                if (sel.tagName.toLowerCase() === 'select') {
                    uomLabel = sel.options[sel.selectedIndex] ? sel.options[sel.selectedIndex].text : '';
                } else {
                    uomLabel = sel.getAttribute('data-label') || '';
                }
            }
            if (!uomLabel) uomLabel = (uomType === 'besar') ? 'Karton' : 'Box';

            var price = (uomType === 'besar') ? hargaBesar : hargaKecil;
            var qtyMultiplier = (uomType === 'besar') ? rasio : 1;
            var cartId = id + '_' + uomType; // SATU BARIS PER PRODUK + SATUAN!

            var existingItem = cart.find(ci => ci.cartId === cartId);

            if (scannedCode) {
                scannedCode = scannedCode.trim();
                var scannedCodeUpper = scannedCode.toUpperCase();

                if (existingItem) {
                    // Item SUDAH ADA di keranjang
                    if (existingItem.allocations && existingItem.allocations.length > 0) {
                        // 1. Cek apakah barcode cocok dengan salah satu alokasi batch yang BELUM diverifikasi
                        var matchAlloc = existingItem.allocations.find(al => !al.verified && al.batch.toLowerCase() === scannedCode.toLowerCase());
                        if (matchAlloc) {
                            // Sesuai alokasi FEFO! Langsung tervalidasi jadi biru tanpa popup anomali
                            matchAlloc.verified = true;
                            matchAlloc.scanned_batch = scannedCodeUpper;
                            matchAlloc.is_anomaly = false;
                            matchAlloc.batch_seharusnya = null;

                            Swal.fire({
                                toast: true,
                                position: 'top',
                                icon: 'success',
                                title: 'Fisik Tervalidasi (' + matchAlloc.qty + ' ' + existingItem.satuan_label + '): ' + scannedCodeUpper,
                                showConfirmButton: false,
                                timer: 1800,
                                timerProgressBar: true
                            });
                            updateCameraModalCartPreview(name + ' (' + uomLabel + ')');
                            renderCart();
                            return;
                        }

                        // 2. Cek apakah batch ini sudah tervalidasi sebelumnya di keranjang
                        var alreadyVer = existingItem.allocations.find(al => al.verified && (al.scanned_batch || al.batch).toLowerCase() === scannedCode.toLowerCase());
                        if (alreadyVer) {
                            var remainingUnverified = existingItem.allocations.find(al => !al.verified);
                            if (remainingUnverified) {
                                Swal.fire({
                                    title: 'ANOMALI FEFO TERDETEKSI',
                                    html: `Anda men-scan kembali Batch <b>${scannedCodeUpper}</b>.<br><br>` +
                                        `Terdapat alokasi batch lain yang belum diverifikasi: <b>${remainingUnverified.batch.toUpperCase()}</b> (${remainingUnverified.qty} ${existingItem.satuan_label}).<br><br>` +
                                        `Apakah Anda ingin menukar sisa fisik tersebut menggunakan Batch <b>${scannedCodeUpper}</b>?`,
                                    icon: 'warning',
                                    showCancelButton: true,
                                    confirmButtonText: 'Ya, Tukar Fisik',
                                    cancelButtonText: 'Batal',
                                    confirmButtonColor: '#d33',
                                    focusCancel: true
                                }).then((result) => {
                                    if (result.isConfirmed) {
                                        remainingUnverified.verified = true;
                                        remainingUnverified.scanned_batch = scannedCodeUpper;
                                        remainingUnverified.is_anomaly = true;
                                        remainingUnverified.batch_seharusnya = remainingUnverified.batch;
                                        Swal.fire({
                                            toast: true,
                                            position: 'top',
                                            icon: 'success',
                                            title: 'Fisik Ditukar: ' + scannedCodeUpper,
                                            showConfirmButton: false,
                                            timer: 1800
                                        });
                                        updateCameraModalCartPreview(name + ' (' + uomLabel + ')');
                                        renderCart();
                                    } else {
                                        resetPosScanState('Scan dibatalkan — siap scan ulang');
                                    }
                                });
                                return;
                            } else {
                                // Semua alokasi sudah tervalidasi, scan lagi berarti menambah Qty (+1)
                                if ((existingItem.qty + 1) * existingItem.rasio > existingItem.maxPcs) {
                                    resetPosScanState('Stok terbatas — siap scan produk lain');
                                    Swal.fire('Stok Terbatas', 'Stok fisik tidak mencukupi untuk ditambah.', 'warning');
                                    return;
                                }
                                existingItem.qty++;
                                computeAllocations(existingItem, existingItem.qty);
                                var newAlloc = existingItem.allocations.find(al => !al.verified && al.batch.toLowerCase() === scannedCode.toLowerCase());
                                if (newAlloc) {
                                    newAlloc.verified = true;
                                    newAlloc.scanned_batch = scannedCodeUpper;
                                }
                                Swal.fire({
                                    toast: true,
                                    position: 'top',
                                    icon: 'success',
                                    title: 'Tambah Qty: ' + name + ' [' + scannedCodeUpper + ']',
                                    showConfirmButton: false,
                                    timer: 1500
                                });
                                updateCameraModalCartPreview(name + ' (' + uomLabel + ')');
                                renderCart();
                                return;
                            }
                        }

                        // 3. Batch tidak cocok dengan alokasi (Scan batch yang berbeda dari FEFO)
                        var firstUnverified = existingItem.allocations.find(al => !al.verified);
                        if (firstUnverified) {
                            Swal.fire({
                                title: 'ANOMALI FEFO TERDETEKSI',
                                html: `Anda men-scan Batch <b>${scannedCodeUpper}</b>.<br><br>` +
                                    `Batch yang dialokasikan sesuai FEFO adalah <b>${firstUnverified.batch.toUpperCase()}</b> (${firstUnverified.qty} ${existingItem.satuan_label}).<br><br>` +
                                    `Apakah Anda yakin ingin menukar fisik batch ini?`,
                                icon: 'warning',
                                showCancelButton: true,
                                confirmButtonText: 'Tetap Lanjutkan (Abaikan)',
                                cancelButtonText: 'Batal',
                                confirmButtonColor: '#d33',
                                allowEnterKey: false,
                                focusCancel: true
                            }).then((result) => {
                                if (result.isConfirmed) {
                                    firstUnverified.verified = true;
                                    firstUnverified.scanned_batch = scannedCodeUpper;
                                    firstUnverified.is_anomaly = true;
                                    firstUnverified.batch_seharusnya = firstUnverified.batch;
                                    Swal.fire({
                                        toast: true,
                                        position: 'top',
                                        icon: 'success',
                                        title: 'Fisik Ditukar: ' + scannedCodeUpper,
                                        showConfirmButton: false,
                                        timer: 1800
                                    });
                                    updateCameraModalCartPreview(name + ' (' + uomLabel + ')');
                                    renderCart();
                                } else {
                                    resetPosScanState('Anomali FEFO dibatalkan — siap scan ulang');
                                }
                            });
                            return;
                        } else {
                            // Semua sudah verified, tambah qty
                            if ((existingItem.qty + 1) * existingItem.rasio > existingItem.maxPcs) {
                                Swal.fire('Stok Terbatas', 'Stok fisik tidak mencukupi untuk ditambah.', 'warning');
                                return;
                            }
                            existingItem.qty++;
                            computeAllocations(existingItem, existingItem.qty);
                            renderCart();
                            updateCameraModalCartPreview(name + ' (' + uomLabel + ')');
                            return;
                        }
                    } else if (existingItem.alkes_allocations && existingItem.alkes_allocations.length > 0) {
                        var unverifiedUnit = (existingItem.alkes_allocations || []).find(u => !u.verified);
                        if (unverifiedUnit) {
                            var snUsed = (existingItem.alkes_allocations || []).some(u => u.verified && u.sn.toUpperCase() === scannedCodeUpper);
                            if (snUsed) {
                                Swal.fire('Error', 'SN ' + scannedCodeUpper + ' sudah divalidasi di keranjang!', 'error');
                                return;
                            }
                            unverifiedUnit.verified = true;
                            unverifiedUnit.sn = scannedCodeUpper;
                            Swal.fire({
                                toast: true,
                                position: 'top',
                                icon: 'success',
                                title: 'SN Tervalidasi: ' + scannedCodeUpper,
                                showConfirmButton: false,
                                timer: 1800
                            });
                            updateCameraModalCartPreview(name + ' (' + uomLabel + ')');
                            renderCart();
                            return;
                        } else {
                            var snUsedDup = (existingItem.alkes_allocations || []).some(u => u.verified && u.sn && u.sn.toUpperCase() === scannedCodeUpper);
                            if (snUsedDup) {
                                Swal.fire('SN Sudah Discan', 'Serial Number <b>' + scannedCodeUpper + '</b> sudah tervalidasi di keranjang! Gunakan SN unit fisik lain.', 'warning');
                                return;
                            }
                            if ((existingItem.qty + 1) * existingItem.rasio > existingItem.maxPcs) {
                                Swal.fire('Stok Terbatas', 'Stok fisik tidak mencukupi untuk ditambah.', 'warning');
                                return;
                            }
                            existingItem.qty++;
                            computeAllocations(existingItem, existingItem.qty);
                            var newUnit = existingItem.alkes_allocations.find(u => !u.verified);
                            if (newUnit) {
                                newUnit.verified = true;
                                newUnit.sn = scannedCodeUpper;
                            }
                            renderCart();
                            updateCameraModalCartPreview(name + ' (' + uomLabel + ')');
                            return;
                        }
                    }
                } else {
                    // Item BELUM ADA di keranjang (Direct Scan dari Rak)
                    var allBatchesRaw = rawBatch ? rawBatch.split(',') : [];
                    var relevantBatches = allBatchesRaw.filter(function (b) {
                        var code = b.split('|')[0].trim();
                        var isEceran = code.includes('.');
                        if (rasio <= 1) return true;
                        return (uomType === 'kecil' && isEceran) || (uomType === 'besar' && !isEceran);
                    });
                    var expectedFefoBatch = (relevantBatches.length > 0) ? relevantBatches[0].split('|')[0].trim() : null;

                    var doAddDirect = function (isAnom, batchSeh) {
                        if (qtyMultiplier > maxStockPcs) { Swal.fire('Stok Terbatas', 'Stok tidak cukup untuk satuan ini!', 'warning'); return; }
                        var newItem = {
                            id: id,
                            cartId: cartId,
                            nama: name,
                            harga: price,
                            qty: 1,
                            satuan_tipe: uomType,
                            satuan_label: uomLabel,
                            maxPcs: maxStockPcs,
                            product_rasio: rasio,
                            rasio: qtyMultiplier,
                            multiplier: qtyMultiplier,
                            kategori: kat,
                            sn_list: rawSn,
                            batch_list: rawBatch,
                            needs_verification: needsVerification,
                            stok_eceran_fisik: stokEceranFisik
                        };
                        computeAllocations(newItem, 1);
                        if (newItem.allocations && newItem.allocations.length > 0) {
                            newItem.allocations[0].verified = true;
                            newItem.allocations[0].scanned_batch = scannedCodeUpper;
                            newItem.allocations[0].is_anomaly = isAnom;
                            newItem.allocations[0].batch_seharusnya = batchSeh;
                        } else if (newItem.alkes_allocations && newItem.alkes_allocations.length > 0) {
                            newItem.alkes_allocations[0].verified = true;
                            newItem.alkes_allocations[0].sn = scannedCodeUpper;
                        }
                        cart.push(newItem);
                        Swal.fire({
                            toast: true,
                            position: 'top',
                            icon: 'success',
                            title: 'Masuk Keranjang: ' + name + ' [' + scannedCodeUpper + ']',
                            showConfirmButton: false,
                            timer: 1800
                        });
                        updateCameraModalCartPreview(name + ' (' + uomLabel + ')');
                        renderCart();
                    };

                    if (expectedFefoBatch && expectedFefoBatch.toLowerCase() !== scannedCode.toLowerCase()) {
                        Swal.fire({
                            title: 'ANOMALI FEFO TERDETEKSI',
                            html: `Anda men-scan Batch <b>${scannedCodeUpper}</b>.<br><br>` +
                                `Terdapat Batch lain <b>(${expectedFefoBatch.toUpperCase()})</b> yang akan kedaluwarsa lebih cepat.<br>` +
                                `Sesuai sistem FEFO, Anda seharusnya mengeluarkan batch yang lebih cepat expired terlebih dahulu.`,
                            icon: 'warning',
                            showCancelButton: true,
                            confirmButtonText: 'Tetap Lanjutkan (Abaikan)',
                            cancelButtonText: 'Batal',
                            confirmButtonColor: '#d33',
                            allowEnterKey: false,
                            focusCancel: true
                        }).then((result) => {
                            if (result.isConfirmed) {
                                doAddDirect(true, expectedFefoBatch);
                            }
                        });
                        return;
                    } else {
                        doAddDirect(false, null);
                        return;
                    }
                }
            }

            // Penambahan Normal (Klik manual dari Katalog tanpa scan)
            if (existingItem) {
                if ((existingItem.qty + 1) * existingItem.rasio > existingItem.maxPcs) {
                    Swal.fire('Stok Terbatas', 'Sisa stok tidak mencukupi untuk ditambah!', 'warning');
                    return;
                }
                existingItem.qty++;
                if (existingItem.kategori === 'Obat' || existingItem.kategori === 'Alat Kesehatan') {
                    existingItem.needs_verification = true;
                }
                computeAllocations(existingItem, existingItem.qty);
            } else {
                if (qtyMultiplier > maxStockPcs) {
                    Swal.fire('Stok Terbatas', 'Stok tidak cukup untuk satuan ini!', 'warning');
                    return;
                }
                var newItem = {
                    id: id,
                    cartId: cartId,
                    nama: name,
                    harga: price,
                    qty: 1,
                    satuan_tipe: uomType,
                    satuan_label: uomLabel,
                    maxPcs: maxStockPcs,
                    product_rasio: rasio,
                    rasio: qtyMultiplier,
                    multiplier: qtyMultiplier,
                    kategori: kat,
                    sn_list: rawSn,
                    batch_list: rawBatch,
                    needs_verification: needsVerification,
                    stok_eceran_fisik: stokEceranFisik
                };
                computeAllocations(newItem, 1);
                cart.push(newItem);
            }

            updateCameraModalCartPreview(name + ' (' + uomLabel + ')');
            renderCart();
        }

        function triggerManualBongkar(idVariasi, name, rawBatch, hargaKecil, hargaBesar, rawTotalStock, rasio) {
            var allBatchesManual = rawBatch ? rawBatch.split(',').map(b => b.split('|')[0]) : [];
            var dusBatchesManual = allBatchesManual.filter(b => !b.includes('.'));
            if (dusBatchesManual.length === 0) {
                Swal.fire('Gagal', 'Tidak ada stok kardus utuh (Grosir) yang bisa dibongkar.', 'error');
                return;
            }
            Swal.fire({
                title: 'Bongkar Dus Manual',
                html: '<div class="text-left text-sm mb-3">Anda akan membongkar <b>1 Dus/Karton utuh</b> secara manual untuk dijadikan eceran.<br><br>Sistem mendeteksi angkatan terlama: <b>' + dusBatchesManual[0].toUpperCase() + '</b></div><div class="bg-rose-50 text-rose-700 p-3 rounded text-xs font-bold border border-rose-200">&#9888;&#65039; KONFIRMASI: Pastikan Anda benar-benar merobek kardus utuh secara fisik!</div>',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Ya, Robek 1 Dus',
                cancelButtonText: 'Batal',
                confirmButtonColor: '#3085d6',
                cancelButtonColor: '#d33'
            }).then((result) => {
                if (result.isConfirmed) {
                    konversiCepat(idVariasi, name, hargaKecil, hargaBesar, rawTotalStock, rasio, null, '', rawBatch, dusBatchesManual[0], true, 'kecil');
                }
            });
        }

        function konversiCepat(idVariasi, name, hargaKecil, hargaBesar, maxStockPcs, rasio, scannedCode, rawSn, rawBatch, batchAsal, needsVerification, uomType) {
            Swal.fire({ title: 'Membongkar Dus...', allowOutsideClick: false, didOpen: () => { Swal.showLoading() } });
            var formData = new FormData();
            formData.append('id_variasi', idVariasi);
            formData.append('batch_asal', batchAsal);

            fetch('../api/pos_konversi.php', { method: 'POST', body: formData })
                .then(response => response.json())
                .then(data => {
                    if (data.status === 'success') {
                        Swal.fire({
                            toast: true,
                            position: 'top-end',
                            icon: 'success',
                            title: 'Berhasil membongkar 1 Dus!',
                            showConfirmButton: false,
                            timer: 2000
                        });

                        // Update atribut DOM card secara dinamis agar realtime tanpa reload manual
                        var buttonCard = document.querySelector('button[data-id="' + idVariasi + '"]');
                        var card = buttonCard ? buttonCard.closest('.product-card') : null;
                        var updatedBatchList = data.batch_list || ((rawBatch ? rawBatch + ',' : '') + data.new_batch + '|' + data.qty_pcs);
                        var updatedEceran = (data.stok_eceran !== undefined) ? data.stok_eceran : (maxStockPcs + data.qty_pcs);
                        var updatedDus = (data.stok_dus !== undefined) ? data.stok_dus : 0;
                        var updatedTotal = (data.stok_total !== undefined) ? data.stok_total : (maxStockPcs + data.qty_pcs);

                        if (card) {
                            card.setAttribute('data-batch', updatedBatchList.toLowerCase());
                            card.setAttribute('data-stok-eceran', updatedEceran);
                            card.setAttribute('data-stok-dus', updatedDus);

                            if (buttonCard) {
                                buttonCard.setAttribute('data-stok', updatedTotal);
                                buttonCard.setAttribute('data-batch', updatedBatchList);
                                buttonCard.setAttribute('data-stok-eceran', updatedEceran);
                                buttonCard.setAttribute('data-stok-dus', updatedDus);
                            }

                            // Update tampilan badge batch pada kartu
                            var badgeContainer = card.querySelector('.mt-2.flex.flex-wrap.gap-1\\.5');
                            if (badgeContainer && updatedBatchList) {
                                var bItems = updatedBatchList.split(',').slice(0, 3);
                                var bHtml = '';
                                bItems.forEach(function (b) {
                                    var bCode = b.split('|')[0];
                                    var bStok = b.split('|')[1] || '';
                                    bHtml += '<span class="inline-block px-1.5 py-0.5 bg-[#eef6fb] text-[#0f2d5a] border border-[#cde3f5] rounded text-[9px] font-mono font-bold">B: ' + bCode + (bStok ? '|' + bStok : '') + '</span> ';
                                });
                                if (updatedBatchList.split(',').length > 3) {
                                    bHtml += '<span class="inline-block px-1.5 py-0.5 bg-slate-100 text-slate-600 border border-slate-200 rounded text-[9px] font-mono font-bold">...</span>';
                                }
                                badgeContainer.innerHTML = bHtml;
                            }

                            // Update tampilan sisa stok kartu (spesifik pada sisa-stok-container agar tidak menimpa kotak harga)
                            var sisaContainer = card.querySelector('.sisa-stok-container');
                            if (sisaContainer) {
                                var dusUtuh = Math.floor(updatedDus / rasio);
                                sisaContainer.innerHTML = '<span class="font-bold">Sisa Stok:</span><div class="flex items-center gap-1 font-extrabold text-[10px]">' +
                                    '<span class="bg-white px-1.5 py-0.5 rounded-sm border border-emerald-200/80 text-slate-700">' + dusUtuh + ' ' + (data.satuan_besar || 'Karton') + '</span>' +
                                    '<span class="text-slate-400">•</span>' +
                                    '<span class="bg-white px-1.5 py-0.5 rounded-sm border border-emerald-200/80 text-slate-700">' + updatedEceran + ' ' + (data.satuan_kecil || 'Box') + '</span>' +
                                    '</div>';
                                sisaContainer.className = 'sisa-stok-container px-2 py-1.5 rounded border text-[10px] bg-emerald-50/50 border-emerald-200 text-emerald-900 flex items-center justify-between';
                            }

                            // Update tombol bongkar
                            var bongkarBtn = card.querySelector('.bg-rose-50, .bg-rose-100');
                            if (bongkarBtn) {
                                if (updatedDus <= 0) {
                                    bongkarBtn.style.display = 'none';
                                } else {
                                    bongkarBtn.innerHTML = '<svg class="w-3 h-3 text-rose-500 shrink-0 inline-block mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/></svg>Bongkar Box (Tersisa: ' + updatedEceran + ' ' + (data.satuan_kecil || 'Box') + ')';
                                }
                            }
                        }

                        // Update batch_list & maxPcs pada keranjang jika ada item produk ini
                        var itemAlreadyInCart = false;
                        cart.forEach(function (ci) {
                            if (parseInt(ci.id) === parseInt(idVariasi)) {
                                ci.batch_list = updatedBatchList;
                                ci.maxPcs = (ci.satuan_tipe === 'kecil') ? updatedEceran : updatedDus;
                                ci.needs_verification = (ci.kategori === 'Obat' || ci.kategori === 'Alat Kesehatan');
                                computeAllocations(ci, ci.qty);
                                if (ci.satuan_tipe === uomType) {
                                    itemAlreadyInCart = true;
                                }
                            }
                        });

                        // Jika konversi dipicu otomatis dari klik addToPos / scan, atau item belum ada di keranjang:
                        if (scannedCode || !itemAlreadyInCart) {
                            processAddToCart(idVariasi, name, hargaKecil, hargaBesar, updatedEceran, rasio, scannedCode, rawSn, updatedBatchList, false, null, true, uomType, updatedEceran, 'Obat');
                        } else {
                            renderCart();
                        }
                    } else {
                        Swal.fire('Gagal', data.message, 'error');
                    }
                })
                .catch(err => {
                    Swal.fire('Error', 'Terjadi kesalahan sistem saat konversi: ' + err.message, 'error');
                });
        }

        function changeQty(cartId, d) {
            var item = cart.find(i => i.cartId === cartId);
            if (!item) return;
            if (d > 0 && (item.qty + d) * item.rasio > item.maxPcs) {
                Swal.fire('Stok Terbatas', 'Sisa stok fisik tidak mencukupi untuk ditambah.', 'warning');
                return;
            }
            item.qty += d;
            if (item.qty <= 0) {
                cart = cart.filter(i => i.cartId !== cartId);
            } else {
                computeAllocations(item, item.qty);
            }
            renderCart();
        }

        function setQtyManual(cartId, val) {
            var item = cart.find(i => i.cartId === cartId);
            if (!item) return;
            var newQty = parseInt(val) || 0;
            if (newQty <= 0) {
                cart = cart.filter(i => i.cartId !== cartId);
                renderCart();
                return;
            }
            var maxAllowed = Math.floor(item.maxPcs / item.rasio);
            if (newQty > maxAllowed) {
                Swal.fire('Stok Terbatas', 'Jumlah melebihi batas stok fisik (Maks: ' + maxAllowed + ').', 'warning');
                item.qty = maxAllowed > 0 ? maxAllowed : 1;
            } else {
                item.qty = newQty;
            }
            computeAllocations(item, item.qty);
            renderCart();
        }

        function removeItem(cartId) {
            cart = cart.filter(function (i) { return i.cartId !== cartId; });
            renderCart();
        }
        function clearCart() {
            cart = [];
            try { sessionStorage.removeItem('zencare_pos_cart'); } catch (e) { }
            renderCart();
        }

        function renderCart() {
            var tbody = document.getElementById('pos_cart_body');
            var totalEl = document.getElementById('pos_total');
            var btn = document.getElementById('btn_pay');
            var inp = document.getElementById('cart_input');

            if (cart.length === 0) {
                tbody.innerHTML = '<tr><td colspan="4" class="px-4 py-12 text-center text-slate-400 text-xs">Belum ada item. Pilih barang dari katalog atau scan barcode fisik.</td></tr>';
                totalEl.innerText = 'Rp 0';
                btn.disabled = true;
                btn.className = 'w-full py-3 rounded text-xs font-extrabold uppercase tracking-wider bg-slate-200 text-slate-400 border border-slate-300 cursor-not-allowed';
                inp.value = '[]';
                try { sessionStorage.removeItem('zencare_pos_cart'); } catch (e) { }
                updateCameraModalCartPreview();
                return;
            }

            var total = 0, html = '';
            cart.forEach(function (i) {
                var sub = i.harga * i.qty;
                total += sub;

                var badgesHtml = '';
                if (i.needs_verification) {
                    if (i.allocations && i.allocations.length > 0) {
                        badgesHtml += '<div class="mt-1.5 space-y-1">';
                        i.allocations.forEach(function (al) {
                            if (al.verified) {
                                var displayBatch = (al.scanned_batch || al.batch).toUpperCase();
                                var swappedTag = al.is_anomaly ? '<span class="ml-1 px-1.5 py-0.2 bg-amber-200 text-amber-900 rounded text-[8px] font-extrabold uppercase">DITUKAR</span>' : '';
                                badgesHtml += '<div class="flex items-center gap-1.5 px-2 py-1 rounded bg-[#eef6fb] border border-[#cde3f5] text-[#0f2d5a] text-[10px] font-bold">' +
                                    '<svg class="w-3 h-3 text-[#1a75d2] shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>' +
                                    '<span>Fisik Tervalidasi: <b class="font-mono text-[#0f2d5a]">' + displayBatch + '</b> (' + al.qty + ' ' + i.satuan_label + ')</span>' +
                                    swappedTag +
                                    '</div>';
                            } else {
                                var expectedBatch = (al.batch || '').toUpperCase();
                                badgesHtml += '<div class="flex items-center gap-1.5 px-2 py-1 rounded bg-rose-50 border border-rose-200 text-rose-700 text-[10px] font-bold animate-pulse">' +
                                    '<span class="text-rose-600 font-extrabold">•</span>' +
                                    '<span>Ambil Fisik: <b class="font-mono text-rose-900">' + expectedBatch + '</b> (' + al.qty + ' ' + i.satuan_label + ')</span>' +
                                    '</div>';
                            }
                        });
                        badgesHtml += '</div>';
                    } else if (i.alkes_allocations && i.alkes_allocations.length > 0) {
                        badgesHtml += '<div class="mt-1.5 space-y-1">';
                        i.alkes_allocations.forEach(function (u, idx) {
                            if (u.verified) {
                                badgesHtml += '<div class="flex items-center gap-1.5 px-2 py-1 rounded bg-[#eef6fb] border border-[#cde3f5] text-[#0f2d5a] text-[10px] font-bold">' +
                                    '<svg class="w-3 h-3 text-[#1a75d2] shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>' +
                                    '<span>SN Tervalidasi: <b class="font-mono text-[#0f2d5a]">' + u.sn.toUpperCase() + '</b> (Unit ' + (idx + 1) + ')</span>' +
                                    '</div>';
                            } else {
                                badgesHtml += '<div class="flex items-center gap-1.5 px-2 py-1 rounded bg-rose-50 border border-rose-200 text-rose-700 text-[10px] font-bold animate-pulse">' +
                                    '<span class="text-rose-600 font-extrabold">•</span>' +
                                    '<span>Ambil Unit ' + (idx + 1) + ': <b class="font-mono text-rose-900">Scan SN Fisik</b></span>' +
                                    '</div>';
                            }
                        });
                        badgesHtml += '</div>';
                    } else if (i.kategori === 'Obat') {
                        badgesHtml += '<div class="mt-1.5 space-y-1">' +
                            '<div class="flex items-center gap-1.5 px-2 py-1 rounded bg-amber-50 border border-amber-200 text-amber-800 text-[10px] font-bold">' +
                            '<span class="text-amber-600 font-extrabold">•</span>' +
                            '<span>Perlu Robek Kardus (Sub-batch Belum Ada)</span>' +
                            '</div>' +
                            '</div>';
                    }
                }

                var maxAllowed = Math.floor(i.maxPcs / i.rasio);
                var stokInfo = '<span class="flex items-center gap-1 text-[9.5px] text-slate-500 font-medium mt-1"><svg class="w-3 h-3 text-slate-400 shrink-0 inline-block" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/></svg>Total Tersedia: ' + maxAllowed + ' ' + i.satuan_label + '</span>';

                html += '<tr class="hover:bg-slate-50/70 transition-colors">' +
                    '<td class="px-4 py-3 font-semibold text-zcTxt text-xs align-top">' +
                    '<div class="font-bold text-[#0f2d5a]">' + i.nama + '</div>' +
                    '<span class="inline-block text-[10px] text-[#0f2d5a] bg-[#eef6fb] px-1.5 py-0.5 rounded border border-[#cde3f5] font-bold mt-0.5">' + i.satuan_label + ' @ Rp ' + i.harga.toLocaleString('id-ID') + '</span>' +
                    badgesHtml + stokInfo +
                    '</td>' +
                    '<td class="px-3 py-3 text-center align-top">' +
                    '<div class="flex items-center justify-center gap-1 pt-1">' +
                    '<button type="button" onclick="changeQty(\'' + i.cartId + '\',-1)" class="w-6 h-6 bg-white hover:bg-slate-100 rounded text-xs font-bold border border-slate-300 text-slate-700 transition flex items-center justify-center cursor-pointer">-</button>' +
                    '<input type="number" min="1" max="' + maxAllowed + '" value="' + i.qty + '" onchange="setQtyManual(\'' + i.cartId + '\', this.value)" class="w-11 text-center font-bold text-xs border border-slate-300 rounded py-0.5 px-1 focus:outline-none focus:border-[#0f2d5a] bg-white">' +
                    '<button type="button" onclick="changeQty(\'' + i.cartId + '\',1)" class="w-6 h-6 bg-white hover:bg-slate-100 rounded text-xs font-bold border border-slate-300 text-slate-700 transition flex items-center justify-center cursor-pointer">+</button>' +
                    '</div>' +
                    '</td>' +
                    '<td class="px-4 py-3 text-right font-extrabold text-xs text-[#0f2d5a] align-top pt-2.5">Rp ' + sub.toLocaleString('id-ID') + '</td>' +
                    '<td class="px-3 py-3 text-center align-top pt-2"><button type="button" onclick="removeItem(\'' + i.cartId + '\')" class="text-slate-400 hover:text-rose-600 text-xs font-bold transition p-1 hover:bg-rose-50 rounded cursor-pointer" title="Hapus Item">&times;</button></td>' +
                    '</tr>';
            });

            tbody.innerHTML = html;
            totalEl.innerText = 'Rp ' + total.toLocaleString('id-ID');
            if (<?= $sesiOpnameAktif ? 'true' : 'false' ?>) {
                btn.disabled = true;
                btn.innerText = 'Kasir Dibekukan (Stok Opname Aktif)';
                btn.className = 'w-full py-3 rounded text-xs font-extrabold uppercase tracking-wider bg-slate-200 text-slate-400 border border-slate-300 cursor-not-allowed';
            } else {
                btn.disabled = false;
                btn.innerText = 'Proses Pembayaran';
                btn.className = 'w-full py-3 rounded text-xs font-extrabold uppercase tracking-wider bg-[#0f2d5a] hover:bg-[#1a75d2] text-white transition cursor-pointer';
            }
            inp.value = JSON.stringify(cart);
            try {
                sessionStorage.setItem('zencare_pos_cart', JSON.stringify(cart));
            } catch (e) { }
            updateCameraModalCartPreview();
        }

        // --- Payment UI Logic ---
        var currentTotal = 0;
        var modalInput = document.getElementById('modal_nominal');

        function formatRupiah(angka) {
            return angka.toString().replace(/\B(?=(\d{3})+(?!\d))/g, ".");
        }

        function openPaymentModal() {
            if (<?= $sesiOpnameAktif ? 'true' : 'false' ?>) {
                Swal.fire({
                    title: 'Transaksi Kasir Terkunci!',
                    text: 'Sesi Stok Opname (<?= htmlspecialchars($sesiOpnameAktif['kode_sesi'] ?? '') ?>) sedang berlangsung. Transaksi kasir offline dinonaktifkan sementara demi integritas perhitungan fisik.',
                    icon: 'error',
                    confirmButtonColor: '#e11d48'
                });
                return;
            }
            if (!cart.length) return;

            // Blokir jika ada item yang belum divalidasi fisik (di-scan)
            var unverifiedBatches = [];
            cart.forEach(function (i) {
                if (i.needs_verification) {
                    if (i.allocations && i.allocations.length > 0) {
                        i.allocations.forEach(function (al) {
                            if (!al.verified) {
                                unverifiedBatches.push(al.batch + ' (' + al.qty + ' ' + i.satuan_label + ')');
                            }
                        });
                    }
                    if (i.alkes_allocations && i.alkes_allocations.length > 0) {
                        i.alkes_allocations.forEach(function (u, idx) {
                            if (!u.verified) {
                                unverifiedBatches.push(i.nama + ' (Unit ' + (idx + 1) + ')');
                            }
                        });
                    }
                }
            });

            if (unverifiedBatches.length > 0) {
                Swal.fire({
                    title: 'Validasi Fisik Belum Selesai!',
                    html: '<div class="text-left text-sm"><p class="mb-2">Terdapat batch fisik obat/alkes di keranjang yang <b>belum diverifikasi</b> melalui scan barcode:</p>' +
                        '<ul class="list-disc pl-5 font-mono text-xs text-rose-700 bg-rose-50 p-2.5 rounded-lg border border-rose-200 space-y-1">' +
                        unverifiedBatches.map(b => '<li><b>' + b + '</b></li>').join('') +
                        '</ul>' +
                        '<p class="mt-3 text-xs text-slate-500">Harap ambil fisik barang di rak sesuai batch yang tertera dan SCAN barcode-nya untuk mencocokkan sebelum memproses pembayaran!</p></div>',
                    icon: 'warning',
                    confirmButtonText: 'Saya Mengerti',
                    confirmButtonColor: '#1a75d2'
                });
                return;
            }

            currentTotal = 0;
            cart.forEach(function (i) { currentTotal += i.harga * i.qty; });

            document.getElementById('modal_total_tagihan').innerText = 'Rp ' + formatRupiah(currentTotal);
            modalInput.value = '';
            calcKembalian();

            var modal = document.getElementById('payment_modal');
            var content = document.getElementById('modal_content');
            modal.classList.remove('hidden');

            setTimeout(function () {
                content.classList.remove('scale-95', 'opacity-0');
                content.classList.add('scale-100', 'opacity-100');
                modalInput.focus();
            }, 10);
        }

        function closePaymentModal() {
            stopPosQrisTimer();
            var modal = document.getElementById('payment_modal');
            var content = document.getElementById('modal_content');

            content.classList.remove('scale-100', 'opacity-100');
            content.classList.add('scale-95', 'opacity-0');
            setTimeout(function () { modal.classList.add('hidden'); }, 200);
        }

        function openRiwayatModal() {
            var modal = document.getElementById('riwayat_modal');
            var content = document.getElementById('riwayat_modal_content');
            if (!modal || !content) return;
            modal.classList.remove('hidden');
            setTimeout(function () {
                content.classList.remove('scale-95', 'opacity-0');
                content.classList.add('scale-100', 'opacity-100');
            }, 10);
        }

        function closeRiwayatModal() {
            var modal = document.getElementById('riwayat_modal');
            var content = document.getElementById('riwayat_modal_content');
            if (!modal || !content) return;
            content.classList.remove('scale-100', 'opacity-100');
            content.classList.add('scale-95', 'opacity-0');
            setTimeout(function () {
                modal.classList.add('hidden');
            }, 200);
        }

        function setNominal(val) {
            modalInput.value = formatRupiah(val);
            calcKembalian();
        }

        function setNominalUangPas() {
            modalInput.value = formatRupiah(currentTotal);
            calcKembalian();
        }

        function calcKembalian() {
            var metode = document.getElementById('modal_metode').value;
            var box = document.getElementById('box_kembalian');
            var lbl = document.getElementById('lbl_kembalian');
            var val = document.getElementById('val_kembalian');
            var btn = document.getElementById('btn_submit_pay');

            if (metode !== 'Tunai') {
                box.classList.add('hidden');
                btn.disabled = false;
                btn.className = 'flex-[2] py-2.5 rounded text-xs font-extrabold uppercase tracking-wider bg-[#0f2d5a] hover:bg-[#1a75d2] text-white transition cursor-pointer';
                return;
            }

            box.classList.remove('hidden');

            var raw = modalInput.value.replace(/[^0-9]/g, '');
            if (raw) modalInput.value = formatRupiah(raw);
            var nom = parseInt(raw) || 0;

            if (nom === 0) {
                box.className = "flex items-center justify-between p-3.5 rounded border border-slate-200 bg-slate-50 transition-colors";
                lbl.className = "text-xs font-bold text-slate-500";
                lbl.innerText = "Menunggu Nominal";
                val.className = "text-xl font-bold text-slate-500";
                val.innerText = "-";
                btn.disabled = true;
                btn.className = "flex-[2] py-2.5 rounded text-xs font-extrabold uppercase tracking-wider bg-slate-200 text-slate-400 cursor-not-allowed transition";
            } else if (nom < currentTotal) {
                box.className = "flex items-center justify-between p-3.5 rounded border border-rose-300 bg-rose-50 transition-colors";
                lbl.className = "text-xs font-bold text-rose-600";
                lbl.innerText = "Kekurangan Bayar";
                val.className = "text-xl font-black text-rose-600";
                val.innerText = "Rp " + formatRupiah(currentTotal - nom);
                btn.disabled = true;
                btn.className = "flex-[2] py-2.5 rounded text-xs font-extrabold uppercase tracking-wider bg-slate-200 text-slate-400 cursor-not-allowed transition";
            } else {
                box.className = "flex items-center justify-between p-3.5 rounded border border-emerald-300 bg-emerald-50 transition-colors";
                lbl.className = "text-xs font-bold text-emerald-700";
                lbl.innerText = "Uang Kembalian";
                val.className = "text-xl font-black text-emerald-700";
                val.innerText = "Rp " + formatRupiah(nom - currentTotal);
                btn.disabled = false;
                btn.className = "flex-[2] py-2.5 rounded text-xs font-extrabold uppercase tracking-wider bg-[#0f2d5a] hover:bg-[#1a75d2] text-white transition cursor-pointer";
            }
        }

        let currentPosSnapToken = null;
        let currentPosOrderId = null;
        let posQrisTimerInterval = null;
        let posQrisSecondsLeft = 300;

        function stopPosQrisTimer() {
            if (posQrisTimerInterval) {
                clearInterval(posQrisTimerInterval);
                posQrisTimerInterval = null;
            }
        }

        function startPosQrisTimer(durationSeconds) {
            stopPosQrisTimer();
            posQrisSecondsLeft = durationSeconds || 300;
            let timerBox = document.getElementById('qris_timer_box');
            let timerDisplay = document.getElementById('qris_countdown_display');
            let badge = document.getElementById('qris_status_badge');
            let btn = document.getElementById('btn_open_snap_qris');

            if (timerBox) timerBox.classList.remove('hidden');

            function renderTime() {
                let m = Math.floor(posQrisSecondsLeft / 60).toString().padStart(2, '0');
                let s = (posQrisSecondsLeft % 60).toString().padStart(2, '0');
                if (timerDisplay) timerDisplay.innerText = `${m}:${s}`;
            }
            renderTime();

            posQrisTimerInterval = setInterval(() => {
                posQrisSecondsLeft--;
                if (posQrisSecondsLeft <= 0) {
                    stopPosQrisTimer();
                    if (timerDisplay) timerDisplay.innerText = '00:00';
                    if (badge) {
                        badge.innerHTML = '<span class="inline-flex items-center gap-1"><svg class="w-3 h-3 text-rose-600 inline" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg> Kadaluarsa (5 Menit)</span>';
                        badge.className = 'text-[10px] font-bold px-2 py-0.5 rounded-full bg-rose-100 text-rose-800';
                    }
                    if (btn) {
                        btn.disabled = false;
                        btn.innerHTML = '<svg class="w-3.5 h-3.5 inline mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg> Buat Ulang QRIS Kasir (Waktu Habis)';
                    }
                    Swal.fire({
                        title: 'Batas Waktu QRIS Habis',
                        text: 'Batas waktu pembayaran QRIS di kasir (5 menit) telah habis. Silakan buat QRIS baru jika customer ingin scan ulang.',
                        icon: 'warning'
                    });
                } else {
                    renderTime();
                }
            }, 1000);
        }

        function toggleNominalInput() {
            var metode = document.getElementById('modal_metode').value;
            var nominalSec = document.getElementById('nominal_section');
            var infoSec = document.getElementById('non_tunai_info');
            var qrisSec = document.getElementById('qris_dynamic_section');

            if (metode === 'Tunai') {
                stopPosQrisTimer();
                nominalSec.classList.remove('hidden');
                infoSec.classList.add('hidden');
                if (qrisSec) qrisSec.classList.add('hidden');
            } else if (metode === 'QRIS') {
                nominalSec.classList.add('hidden');
                infoSec.classList.add('hidden');
                if (qrisSec) qrisSec.classList.remove('hidden');
            } else {
                stopPosQrisTimer();
                nominalSec.classList.add('hidden');
                infoSec.classList.remove('hidden');
                if (qrisSec) qrisSec.classList.add('hidden');
            }
            calcKembalian();
        }

        async function triggerMidtransPosQRIS() {
            let btn = document.getElementById('btn_open_snap_qris');
            let badge = document.getElementById('qris_status_badge');
            btn.disabled = true;
            btn.innerHTML = 'Membuat QRIS Midtrans (5 Menit)...';
            badge.innerText = 'Menghubungkan...';

            let now = new Date();
            let ymd = now.getFullYear().toString() + String(now.getMonth() + 1).padStart(2, '0') + String(now.getDate()).padStart(2, '0');
            let rand = Math.floor(1000 + Math.random() * 9000);
            currentPosOrderId = 'POS-' + ymd + '-' + rand;

            try {
                let res = await fetch('../api/pos_snap_token.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        total: currentTotal,
                        cart: cart,
                        invoice: currentPosOrderId
                    })
                });
                let data = await res.json();
                if (data.status === 'success' && data.token) {
                    currentPosSnapToken = data.token;
                    currentPosOrderId = data.order_id;
                    badge.innerText = 'Menunggu Scan (5 Menit)...';
                    badge.className = 'text-[10px] font-bold px-2.5 py-0.5 rounded-full bg-amber-100 text-amber-800';
                    btn.innerHTML = 'Tampilkan Ulang QRIS Midtrans';
                    btn.disabled = false;

                    // Mulai visual live countdown timer 5 menit di kasir
                    startPosQrisTimer(data.expiry_duration_seconds || 300);

                    if (typeof snap !== 'undefined' && snap.pay) {
                        snap.pay(data.token, {
                            onSuccess: function (result) {
                                stopPosQrisTimer();
                                badge.innerText = 'Lunas';
                                badge.className = 'text-[10px] font-bold px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-800';
                                Swal.fire({
                                    title: 'Pembayaran QRIS Berhasil!',
                                    text: 'Pembayaran Midtrans sukses terverifikasi. Menyimpan struk POS...',
                                    icon: 'success',
                                    timer: 1500,
                                    showConfirmButton: false
                                });
                                document.getElementById('form_custom_invoice').value = currentPosOrderId;
                                document.getElementById('form_metode_pembayaran').value = 'QRIS';
                                setTimeout(() => {
                                    document.getElementById('form_pos').submit();
                                }, 1200);
                            },
                            onPending: function (result) {
                                badge.innerText = 'Menunggu Konfirmasi';
                                Swal.fire({
                                    title: 'Menunggu Pembayaran',
                                    text: 'QRIS telah ditampilkan kepada customer. Batas waktu pembayaran di kasir adalah 5 menit. Klik Selesaikan Transaksi jika customer sudah bayar.',
                                    icon: 'info'
                                });
                            },
                            onError: function (result) {
                                stopPosQrisTimer();
                                badge.innerText = 'Gagal';
                                Swal.fire('Pembayaran Gagal', 'Transaksi QRIS gagal atau dibatalkan.', 'error');
                            },
                            onClose: function () {
                                badge.innerText = 'QRIS Ditutup (Timer Berjalan)';
                            }
                        });
                    } else {
                        alert('Midtrans Snap JS tidak terdeteksi. Silakan periksa koneksi.');
                    }
                } else {
                    throw new Error(data.message || 'Gagal generate snap token');
                }
            } catch (err) {
                stopPosQrisTimer();
                btn.disabled = false;
                btn.innerHTML = 'Coba Lagi QRIS Midtrans';
                badge.innerText = 'Error API';
                Swal.fire('Midtrans Error', 'Gagal memanggil API Midtrans: ' + err.message, 'warning');
            }
        }

        function submitPayment() {
            document.getElementById('form_metode_pembayaran').value = document.getElementById('modal_metode').value;
            if (currentPosOrderId && document.getElementById('modal_metode').value === 'QRIS') {
                document.getElementById('form_custom_invoice').value = currentPosOrderId;
            }
            document.getElementById('btn_submit_pay').innerText = 'Memproses...';
            document.getElementById('form_pos').submit();
        }

        // --- Camera Scanner Implementation (html5-qrcode + Quagga2 1D Boost) ---
        let html5QrCode = null;
        let isCameraScannerRunning = false;
        let lastScannedBarcode = '';
        let lastScanTimestamp = 0;

        // Reset state scan saat gagal / dibatalkan / modal dibuka agar bisa LANGSUNG scan ulang tanpa tutup-buka
        function resetPosScanState(statusMsg = null) {
            lastScannedBarcode = '';
            lastScanTimestamp = 0;
            if (typeof ZenCareBarcodeBoost !== 'undefined') {
                ZenCareBarcodeBoost.resetCandidate('camera_scanner_view');
            }
            let cdEl = document.getElementById('cam_cooldown_indicator');
            if (cdEl) {
                cdEl.innerText = 'Siap Scan';
                cdEl.className = 'text-[10px] font-extrabold text-emerald-700 bg-emerald-50 px-2.5 py-1 rounded border border-emerald-200 shrink-0';
            }
            if (statusMsg) {
                let prodEl = document.getElementById('cam_last_product_label');
                if (prodEl) prodEl.innerHTML = `<span class="text-rose-600 font-bold truncate block">${statusMsg}</span>`;
            }
        }

        function updateCameraModalCartPreview(lastProductName = null) {
            let countEl = document.getElementById('cam_cart_count_badge');
            let totalEl = document.getElementById('cam_cart_total_badge');
            let prodEl = document.getElementById('cam_last_product_label');
            let cdEl = document.getElementById('cam_cooldown_indicator');

            let totalQty = 0;
            let totalPrice = 0;
            if (typeof cart !== 'undefined' && Array.isArray(cart)) {
                cart.forEach(item => {
                    totalQty += item.qty;
                    totalPrice += (item.harga * item.qty);
                });
            }

            if (countEl) countEl.innerText = totalQty + ' Item';
            if (totalEl) totalEl.innerText = 'Rp ' + totalPrice.toLocaleString('id-ID');

            if (lastProductName && prodEl) {
                prodEl.innerHTML = `<span class="text-emerald-700 font-extrabold truncate block">${lastProductName}</span>`;
                if (cdEl) {
                    cdEl.innerText = 'Berhasil Masuk';
                    cdEl.className = 'text-[10px] font-extrabold text-emerald-800 bg-emerald-100 px-2 py-1 rounded-lg border border-emerald-300 shrink-0';
                    setTimeout(() => {
                        if (cdEl) {
                            cdEl.innerText = 'Siap Scan';
                            cdEl.className = 'text-[10px] font-extrabold text-emerald-700 bg-emerald-50 px-2.5 py-1 rounded-lg border border-emerald-200 shrink-0';
                        }
                    }, 2000);
                }
            }
        }

        async function openCameraScannerModal() {
            let modal = document.getElementById('camera_modal');
            let modalContent = document.getElementById('camera_modal_content');
            resetPosScanState();
            updateCameraModalCartPreview();
            modal.classList.remove('hidden');
            setTimeout(() => {
                modalContent.classList.remove('scale-95', 'opacity-0');
                modalContent.classList.add('scale-100', 'opacity-100');
            }, 10);
            await startCameraScanner();
        }

        async function closeCameraScannerModal() {
            let modal = document.getElementById('camera_modal');
            let modalContent = document.getElementById('camera_modal_content');
            if (typeof ZenCareBarcodeBoost !== 'undefined') {
                ZenCareBarcodeBoost.stop('camera_scanner_view');
            }
            if (html5QrCode && isCameraScannerRunning) {
                try {
                    await html5QrCode.stop();
                } catch (e) { }
                isCameraScannerRunning = false;
            }
            resetPosScanState();
            modalContent.classList.remove('scale-100', 'opacity-100');
            modalContent.classList.add('scale-95', 'opacity-0');
            setTimeout(() => {
                modal.classList.add('hidden');
            }, 200);
        }

        function getPosSupportedFormats() {
            if (typeof Html5QrcodeSupportedFormats === 'undefined') return [];
            return [
                Html5QrcodeSupportedFormats.CODE_128,
                Html5QrcodeSupportedFormats.EAN_13,
                Html5QrcodeSupportedFormats.UPC_A,
                Html5QrcodeSupportedFormats.QR_CODE,
                Html5QrcodeSupportedFormats.DATA_MATRIX
            ];
        }

        function pickBestCameraDevice(devices) {
            if (!devices || !devices.length) return null;
            let isBadCam = (lbl) => /\b(ir|infrared|depth|virtual|obs|snap)\b/i.test(lbl || '');
            let isBackCam = (lbl) => /\b(back|rear|environment|belakang|usb|droidcam)\b/i.test(lbl || '');
            let valid = devices.filter(d => !isBadCam(d.label));
            let pool = valid.length ? valid : devices;
            let preferred = pool.find(d => isBackCam(d.label));
            return (preferred || pool[0]).id;
        }

        async function startCameraScanner(cameraId = null) {
            let loading = document.getElementById('camera_loading_indicator');
            let badge = document.getElementById('scan_status_badge');
            if (loading) loading.classList.remove('hidden');

            try {
                if (typeof Html5Qrcode === 'undefined') {
                    throw new Error('Library Html5Qrcode belum selesai dimuat.');
                }
                if (!html5QrCode) {
                    html5QrCode = new Html5Qrcode("camera_scanner_view", {
                        formatsToSupport: getPosSupportedFormats(),
                        experimentalFeatures: { useBarCodeDetectorIfSupported: true },
                        verbose: false
                    });
                }

                let devices = [];
                try { devices = await Html5Qrcode.getCameras(); } catch (e) { }

                let chosenCamera = cameraId || pickBestCameraDevice(devices) || { facingMode: "environment" };
                let select = document.getElementById('camera_device_select');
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

                const baseQrbox = function (viewfinderWidth, viewfinderHeight) {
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
                    await html5QrCode.start(
                        chosenCamera,
                        { fps: 12, qrbox: baseQrbox, videoConstraints: vcFhd },
                        (decodedText) => onBarcodeScanSuccess(decodedText),
                        () => { }
                    );
                } catch (fhdErr) {
                    try {
                        await html5QrCode.start(
                            chosenCamera,
                            { fps: 12, qrbox: baseQrbox, videoConstraints: vcHd },
                            (decodedText) => onBarcodeScanSuccess(decodedText),
                            () => { }
                        );
                    } catch (startErr) {
                        await html5QrCode.start(
                            chosenCamera,
                            { fps: 12, qrbox: baseQrbox },
                            (decodedText) => onBarcodeScanSuccess(decodedText),
                            () => { }
                        );
                    }
                }

                // Aktifkan autofocus kontinu jika didukung webcam
                try {
                    await html5QrCode.applyVideoConstraints({ advanced: [{ focusMode: 'continuous' }] });
                } catch (afErr) { }

                isCameraScannerRunning = true;
                if (typeof ZenCareBarcodeBoost !== 'undefined') {
                    ZenCareBarcodeBoost.start('camera_scanner_view', (decodedText) => onBarcodeScanSuccess(decodedText));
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
                    text: 'Pastikan browser mengizinkan kamera, atau gunakan tombol "Upload Foto Barcode". (' + (err.message || err) + ')',
                    icon: 'warning'
                });
            }
        }

        async function changeCameraDevice(newDeviceId) {
            if (typeof ZenCareBarcodeBoost !== 'undefined') {
                ZenCareBarcodeBoost.stop('camera_scanner_view');
            }
            if (html5QrCode && isCameraScannerRunning) {
                await html5QrCode.stop();
                isCameraScannerRunning = false;
            }
            if (newDeviceId) {
                await startCameraScanner(newDeviceId);
            }
        }

        async function scanPosBarcodeFromFile(input) {
            if (!input || !input.files || !input.files.length) return;
            let file = input.files[0];
            let badge = document.getElementById('scan_status_badge');
            let select = document.getElementById('camera_device_select');
            let prevCamId = (select && select.value) ? select.value : null;
            let wasRunning = isCameraScannerRunning;

            if (badge) badge.innerText = 'Memindai Foto...';

            try {
                if (typeof ZenCareBarcodeBoost !== 'undefined') {
                    ZenCareBarcodeBoost.stop('camera_scanner_view');
                }
                if (!html5QrCode) {
                    html5QrCode = new Html5Qrcode("camera_scanner_view", {
                        formatsToSupport: getPosSupportedFormats(),
                        experimentalFeatures: { useBarCodeDetectorIfSupported: true },
                        verbose: false
                    });
                }
                if (isCameraScannerRunning) {
                    await html5QrCode.stop();
                    isCameraScannerRunning = false;
                }
                let decodedText = null;
                try {
                    const res = await html5QrCode.scanFileV2(file, false);
                    if (res && res.decodedText) decodedText = res.decodedText;
                } catch (zxErr) { }

                if (!decodedText && typeof ZenCareBarcodeBoost !== 'undefined') {
                    decodedText = await ZenCareBarcodeBoost.decodeFileFallback(file);
                }

                if (decodedText) {
                    resetPosScanState();
                    onBarcodeScanSuccess(decodedText);
                } else {
                    resetPosScanState('Foto tidak terbaca — coba ulangi');
                    Swal.fire('Barcode Tidak Terbaca', 'Pastikan foto barcode tajam, terang, dan tidak terpotong.', 'warning');
                }
            } catch (err) {
                resetPosScanState();
                Swal.fire('Gagal Membaca Foto Barcode', (err.message || err || 'Barcode tidak terdeteksi pada gambar.'), 'warning');
            } finally {
                input.value = '';
                if (wasRunning && !document.getElementById('camera_modal')?.classList.contains('hidden')) {
                    await startCameraScanner(prevCamId);
                } else if (badge) {
                    badge.innerText = 'Siap Scan';
                }
            }
        }

        function onBarcodeScanSuccess(code) {
            // Jangan proses scan kamera baru saat popup alert/konfirmasi sedang tampil
            if (typeof Swal !== 'undefined' && Swal.isVisible()) return;

            code = (code || '').trim();
            // Abaikan pecahan bacaan palsu < 4 karakter (misal "M")
            if (code.length < 4) return;
            let now = Date.now();

            // Cooldown 2.5 detik HANYA untuk barcode yang sebelumnya BERHASIL masuk keranjang
            if (code.toLowerCase() === (lastScannedBarcode || '').toLowerCase() && (now - lastScanTimestamp) < 2500) {
                let sisaDetik = Math.ceil((2500 - (now - lastScanTimestamp)) / 1000);
                let cdEl = document.getElementById('cam_cooldown_indicator');
                if (cdEl) {
                    cdEl.innerText = `Cooldown (${sisaDetik}s)`;
                    cdEl.className = 'text-[10px] font-bold text-amber-700 bg-amber-50 px-2 py-1 rounded-lg border border-amber-200 shrink-0';
                }
                return;
            }

            // Jeda minimal 0.8 detik antar barang berbeda
            if ((now - lastScanTimestamp) < 800) {
                return;
            }

            lastScannedBarcode = code;
            lastScanTimestamp = now;

            // Visual shutter flash pada viewport scanner kamera
            let scanBox = document.getElementById('camera_scanner_view');
            if (scanBox) {
                scanBox.classList.add('ring-4', 'ring-emerald-400');
                setTimeout(() => { scanBox.classList.remove('ring-4', 'ring-emerald-400'); }, 600);
            }

            let codeEl = document.getElementById('last_scanned_code');
            let timeEl = document.getElementById('last_scanned_time');
            let inputEl = document.getElementById('manual_barcode_input');
            if (codeEl) codeEl.innerText = code;
            if (timeEl) timeEl.innerText = new Date().toLocaleTimeString('id-ID');
            if (inputEl) inputEl.value = '';

            // PENTING: Suara beep HANYA dibunyikan 1x di dalam processBarcode() saat item valid masuk keranjang!
            processBarcode(code);
        }

        // --- Barcode Scanner Listener (Kompatibel Penuh Scanner HP WiFi / Bluetooth / USB Seperti Versi Lama) ---
        var barcodeString = '';
        var barcodeTimer = null;

        document.addEventListener('keydown', function (e) {
            if (e.ctrlKey || e.altKey || e.metaKey) return;
            if (e.target.tagName === 'INPUT' || e.target.tagName === 'TEXTAREA') return;

            if (e.key === 'Enter' || e.key === 'Tab') {
                if (barcodeString.trim().length > 2) {
                    e.preventDefault(); // Mencegah Enter/Tab dari scanner menekan tombol yang sedang fokus
                    var scanned = barcodeString.trim();
                    barcodeString = '';
                    clearTimeout(barcodeTimer);
                    processBarcode(scanned);
                    return;
                }
                barcodeString = '';
                clearTimeout(barcodeTimer);
                return;
            }

            if (e.key && e.key.length === 1) {
                barcodeString += e.key;
                clearTimeout(barcodeTimer);
                barcodeTimer = setTimeout(function () {
                    barcodeString = '';
                }, 600); // 600ms untuk mentoleransi delay WiFi/Bluetooth dari scanner HP/wireless
            }
        });

        function handleManualBarcode(e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                var val = e.target.value.trim();
                if (val.length > 0) {
                    processBarcode(val);
                    e.target.value = '';
                }
            }
        }

        function handlePosSearchKey(e) {
            if (e.key === 'Enter') {
                var inp = document.getElementById('pos_search');
                var val = (inp ? inp.value : '').trim();
                if (!val) return;
                var qLower = val.toLowerCase();
                var cards = document.getElementsByClassName('product-card');
                var hasExact = false;
                for (var i = 0; i < cards.length; i++) {
                    var c = cards[i];
                    var skuEl = c.querySelector('span.font-mono');
                    var snArr = (c.getAttribute('data-sn') || '').split(',').map(s => s.trim().toLowerCase()).filter(Boolean);
                    var bArr = (c.getAttribute('data-batch') || '').split(',').map(b => b.split('|')[0].trim().toLowerCase()).filter(Boolean);
                    var expArr = (c.getAttribute('data-expired-batch') || '').split(',').map(b => b.split('|')[0].trim().toLowerCase()).filter(Boolean);
                    if ((skuEl && skuEl.innerText.trim().toLowerCase() === qLower) || snArr.includes(qLower) || bArr.includes(qLower) || expArr.includes(qLower)) {
                        hasExact = true;
                        break;
                    }
                }
                if (hasExact) {
                    e.preventDefault();
                    processBarcode(val);
                    inp.value = '';
                    filterPos();
                }
            }
        }

        function processBarcode(sku) {
            try {
                sku = sku.trim().toLowerCase();
                var found = false;
                var cards = document.getElementsByClassName('product-card');

                for (var i = 0; i < cards.length; i++) {
                    var c = cards[i];
                    var skuSpan = c.querySelector('span.font-mono');
                    var skuText = skuSpan ? skuSpan.innerText.trim().toLowerCase() : '';
                    var dataSn = c.getAttribute('data-sn') || '';
                    var snArray = dataSn ? dataSn.split(',').map(s => s.trim().toLowerCase()).filter(Boolean) : [];
                    var dataBatch = c.getAttribute('data-batch') || '';
                    var batchArray = dataBatch ? dataBatch.split(',').map(b => b.split('|')[0].trim().toLowerCase()).filter(Boolean) : [];

                    var isMatch = false;
                    if (skuText && skuText === sku) isMatch = true;
                    else if (snArray.includes(sku)) isMatch = true;
                    else if (batchArray.includes(sku)) isMatch = true;

                    if (isMatch) {
                        var btn = c.querySelector('button[data-id]');
                        if (btn && !btn.disabled) {
                            var matchedCode = sku;

                            found = true;
                            c.classList.add('bg-zcLt', 'border-zc');
                            setTimeout(function () { c.classList.remove('bg-zcLt', 'border-zc'); }, 300);

                            try {
                                var audioCtx = new (window.AudioContext || window.webkitAudioContext)();
                                var oscillator = audioCtx.createOscillator();
                                oscillator.type = 'sine';
                                oscillator.frequency.setValueAtTime(800, audioCtx.currentTime);
                                oscillator.connect(audioCtx.destination);
                                oscillator.start();
                                oscillator.stop(audioCtx.currentTime + 0.1);
                            } catch (err) { }

                            // Execute addToPos with scannedCode
                            if (skuText && skuText === sku) {
                                // They scanned the general SKU, not the Batch/SN barcode.
                                // We pass null to force them to scan the physical item if it's Obat/Alkes.
                                addToPos(btn, null);
                            } else {
                                addToPos(btn, matchedCode);
                            }
                            break;
                        }
                    }
                }
                if (!found) {
                    // Scan tidak cocok / gagal -> JANGAN simpan di cooldown agar kasir bisa langsung scan ulang tanpa keluar-masuk!
                    resetPosScanState('Scan ditolak / tidak cocok — siap scan ulang');
                    // 1. Cek apakah barcode cocok dengan batch obat yang SUDAH KADALUARSA di katalog
                    var expiredMatch = null;
                    for (var i = 0; i < cards.length; i++) {
                        var c = cards[i];
                        var expAttr = c.getAttribute('data-expired-batch') || '';
                        if (expAttr) {
                            var expItems = expAttr.split(',');
                            for (var j = 0; j < expItems.length; j++) {
                                var parts = expItems[j].split('|');
                                var bCode = parts[0].trim().toLowerCase();
                                var bExp = parts[1] || '';
                                if (bCode === sku || (bCode.split('.')[0] === sku)) {
                                    var pName = c.querySelector('span.text-xs.font-bold') ? c.querySelector('span.text-xs.font-bold').innerText : 'Obat';
                                    expiredMatch = { batch: parts[0].toUpperCase(), exp: bExp, name: pName };
                                    break;
                                }
                            }
                            if (expiredMatch) break;
                        }
                    }

                    if (expiredMatch) {
                        Swal.fire({
                            icon: 'error',
                            title: 'OBAT KADALUARSA',
                            html: `Fisik batch yang Anda scan: <b>${expiredMatch.batch}</b> (${expiredMatch.name})<br><br>` +
                                `Status: <span class="text-rose-600 font-extrabold text-sm">SUDAH KADALUARSA</span> (Exp: <b>${expiredMatch.exp}</b>).<br><br>` +
                                `<div class="p-3 bg-rose-50 border border-rose-200 rounded-xl text-xs text-rose-800 text-left font-medium">` +
                                `<b>PERINGATAN KELAYAKAN OBAT:</b><br>` +
                                `Sistem secara otomatis <b>MEMBLOKIR</b> penjualan obat yang telah melewati tanggal kadaluarsa demi keselamatan konsumen dan standar mutu ZenCare Medical.<br><br>` +
                                `Silakan pisahkan fisik obat ini ke karantina dan lakukan <b>Mutasi Keluar (Barang Rusak/Kadaluarsa)</b>.</div>`,
                            confirmButtonColor: '#e11d48',
                            confirmButtonText: 'Saya Mengerti'
                        });
                        return;
                    }

                    // 2. Jika tidak ditemukan di kartu yang tampil, verifikasi ke database via API
                    fetch('../api/check_barcode.php?barcode=' + encodeURIComponent(sku))
                        .then(function (r) { return r.json(); })
                        .then(function (res) {
                            if (res.found && res.is_expired) {
                                Swal.fire({
                                    icon: 'error',
                                    title: 'OBAT KADALUARSA',
                                    html: `Fisik batch yang Anda scan: <b>${res.no_batch}</b> (${res.nama})<br><br>` +
                                        `Status: <span class="text-rose-600 font-extrabold text-sm">SUDAH KADALUARSA</span> (Exp: <b>${res.tgl_exp}</b>).<br><br>` +
                                        `<div class="p-3 bg-rose-50 border border-rose-200 rounded-xl text-xs text-rose-800 text-left font-medium">` +
                                        `<b>PERINGATAN KELAYAKAN OBAT:</b><br>` +
                                        `Sistem secara otomatis <b>MEMBLOKIR</b> penjualan obat yang telah melewati tanggal kadaluarsa demi keselamatan konsumen dan standar mutu ZenCare Medical.<br><br>` +
                                        `Silakan pisahkan fisik obat ini ke karantina dan lakukan <b>Mutasi Keluar (Barang Rusak/Kadaluarsa)</b>.</div>`,
                                    confirmButtonColor: '#e11d48',
                                    confirmButtonText: 'Saya Mengerti'
                                });
                            } else if (res.found && res.tipe === 'batch' && res.stok_sisa <= 0) {
                                Swal.fire({
                                    icon: 'warning',
                                    title: 'Stok Batch Habis',
                                    html: `Batch <b>${res.no_batch}</b> (${res.nama}) tercatat di sistem tetapi <b>stok sisa = 0</b>.`,
                                    confirmButtonColor: '#1a75d2'
                                });
                            } else if (res.found && res.tipe === 'sn' && res.status !== 'Tersedia') {
                                let camLabel = document.getElementById('cam_last_product_label');
                                let camCooldown = document.getElementById('cam_cooldown_indicator');
                                if (res.status === 'Retur/Rusak') {
                                    if (camLabel) camLabel.innerHTML = `<span class="text-rose-600 font-bold">DITOLAK: UNIT RUSAK (${res.serial_number})</span>`;
                                    if (camCooldown) {
                                        camCooldown.innerText = 'Unit Rusak';
                                        camCooldown.className = 'text-[10px] font-extrabold text-rose-700 bg-rose-50 px-2.5 py-1 rounded-lg border border-rose-200 shrink-0';
                                    }
                                    Swal.fire({
                                        icon: 'error',
                                        title: 'ALAT KESEHATAN RUSAK / AFKIR',
                                        html: `Fisik unit yang Anda scan: <b>${res.serial_number}</b><br>` +
                                            `Produk: <b>${res.nama}</b><br><br>` +
                                            `Status Sistem: <span class="text-rose-600 font-extrabold text-sm uppercase">RUSAK / DIKARANTINA</span><br>` +
                                            (res.catatan ? `<div class="mt-2 p-2.5 bg-slate-100 rounded-lg text-slate-700 text-xs border border-slate-200 text-left"><b>Catatan:</b> ${res.catatan}</div><br>` : `<br>`) +
                                            `<div class="p-3 bg-rose-50 border border-rose-200 rounded-xl text-xs text-rose-800 text-left font-medium">` +
                                            `<b>PERINGATAN OPERASIONAL KASIR:</b><br>` +
                                            `Unit ini telah dicatat sebagai <b>Barang Rusak / Cacat</b> dan dilarang keras untuk dijual ke pelanggan!<br><br>` +
                                            `Silakan pisahkan fisik alat ini ke area karantina atau kembalikan (retur) ke supplier untuk diganti unit baru.</div>`,
                                        confirmButtonColor: '#e11d48',
                                        confirmButtonText: 'Saya Mengerti'
                                    });
                                } else if (res.status === 'Terjual') {
                                    if (camLabel) camLabel.innerHTML = `<span class="text-amber-600 font-bold">SUDAH TERJUAL: ${res.serial_number}</span>`;
                                    let garansiHtml = '';
                                    if (res.sisa_garansi !== null && res.sisa_garansi !== undefined) {
                                        if (res.sisa_garansi >= 0) {
                                            garansiHtml = `<div class="mt-2 p-2.5 bg-emerald-50 rounded-lg text-emerald-800 text-xs border border-emerald-200 text-left">` +
                                                `<b>Invoice:</b> ${res.no_invoice || '-'}<br>` +
                                                `<b>Tgl Pembelian:</b> ${res.tgl_terjual || '-'}<br>` +
                                                `<b>Status Garansi:</b> <span class="font-bold text-emerald-700">AKTIF (${res.sisa_garansi} hari tersisa)</span></div>`;
                                        } else {
                                            garansiHtml = `<div class="mt-2 p-2.5 bg-slate-100 rounded-lg text-slate-700 text-xs border border-slate-200 text-left">` +
                                                `<b>Invoice:</b> ${res.no_invoice || '-'}<br>` +
                                                `<b>Tgl Pembelian:</b> ${res.tgl_terjual || '-'}<br>` +
                                                `<b>Status Garansi:</b> <span class="font-bold text-slate-500">KADALUWARSA / HABIS</span></div>`;
                                        }
                                    }
                                    Swal.fire({
                                        icon: 'warning',
                                        title: 'UNIT ALKES SUDAH TERJUAL',
                                        html: `Serial Number <b>${res.serial_number}</b> (${res.nama}) tercatat sudah <b>TERJUAL</b> pada transaksi sebelumnya.<br>` +
                                            garansiHtml + `<br>` +
                                            `<div class="p-3 bg-amber-50 border border-amber-200 rounded-xl text-xs text-amber-800 text-left font-medium">` +
                                            `<b>Petunjuk Layanan Kasir:</b><br>` +
                                            `Jika pelanggan datang untuk klaim garansi kerusakan, silakan arahkan ke <b>Laporan Logistik Medis (Jejak SN)</b> untuk memproses isolasi Karantina.</div>`,
                                        confirmButtonColor: '#d97706',
                                        confirmButtonText: 'Saya Mengerti'
                                    });
                                } else {
                                    Swal.fire({
                                        icon: 'warning',
                                        title: 'Unit Alkes Tidak Tersedia',
                                        html: `Serial Number <b>${res.serial_number}</b> (${res.nama}) sudah berstatus <b>${res.status}</b>.`,
                                        confirmButtonColor: '#1a75d2'
                                    });
                                }
                            } else if (res.found && res.tipe === 'sku' && parseInt(res.stok_toko || 0) <= 0) {
                                Swal.fire({
                                    icon: 'warning',
                                    title: 'Stok Produk Habis',
                                    html: `Produk <b>${res.nama || sku.toUpperCase()}</b> tercatat di sistem dengan <b>stok = 0</b>.`,
                                    confirmButtonColor: '#1a75d2'
                                });
                            } else if (res.found && ((res.tipe === 'sku' && parseInt(res.stok_toko || 0) > 0) || (res.tipe === 'batch' && parseInt(res.stok_sisa || 0) > 0 && !res.is_expired) || (res.tipe === 'sn' && res.status === 'Tersedia'))) {
                                syncPosCatalogLive();
                                Swal.fire({
                                    toast: true,
                                    position: 'top',
                                    icon: 'info',
                                    title: 'Katalog baru saja disinkronkan dari server — silakan scan ulang kode ini.',
                                    showConfirmButton: false,
                                    timer: 2500
                                });
                            } else {
                                Swal.fire({
                                    icon: 'error',
                                    title: 'Barcode Tidak Ditemukan',
                                    html: `SKU / Barcode tidak ditemukan atau stok kosong: <b>${sku.toUpperCase()}</b>`,
                                    confirmButtonColor: '#1a75d2'
                                });
                            }
                        })
                        .catch(function () {
                            Swal.fire({
                                icon: 'error',
                                title: 'Barcode Tidak Ditemukan',
                                html: `SKU / Barcode tidak ditemukan atau stok kosong: <b>${sku.toUpperCase()}</b>`,
                                confirmButtonColor: '#1a75d2'
                            });
                        });
                }
            } catch (e) { alert("Error JS di Barcode: " + e.message); }
        }

        function filterPos() {
            try {
                var q = document.getElementById('pos_search').value.toLowerCase().trim();
                var cards = document.getElementsByClassName('product-card');
                for (var i = 0; i < cards.length; i++) {
                    var c = cards[i];
                    var matchStr = c.getAttribute('data-search') + ' ' + (c.getAttribute('data-sn') || '') + ' ' + (c.getAttribute('data-batch') || '');
                    if (matchStr.indexOf(q) !== -1) {
                        c.style.display = '';
                    } else {
                        c.style.display = 'none';
                    }
                }
            } catch (e) {
                alert("Error JS di filterPos: " + e.message);
            }
        }

        // =========================================================================
        // REALTIME LIVE STOCK SYNC DARI E-COMMERCE & MULTI-TERMINAL
        // =========================================================================
        var isSyncingLive = false;
        function syncPosCatalogLive() {
            if (isSyncingLive) return;
            isSyncingLive = true;

            fetch('../api/pos_sync_catalog.php')
                .then(function (res) { return res.json(); })
                .then(function (data) {
                    isSyncingLive = false;
                    if (data.status !== 'success' || !data.items) return;

                    data.items.forEach(function (item) {
                        var card = document.querySelector('.product-card[data-id="' + item.id + '"]');
                        var btn = card ? card.querySelector('button[data-id="' + item.id + '"]') : null;
                        if (!card || !btn) return;

                        var oldStokDus = parseInt(card.getAttribute('data-stok-dus') || 0);
                        var oldStokEceran = parseInt(card.getAttribute('data-stok-eceran') || 0);
                        var oldTotalStok = parseInt(btn.getAttribute('data-stok') || 0);
                        var oldBatch = (card.getAttribute('data-batch') || '').toLowerCase();
                        var oldSn = (card.getAttribute('data-sn') || '').toLowerCase();
                        var oldExpBatch = (card.getAttribute('data-expired-batch') || '').toLowerCase();

                        var newStokDus = parseInt(item.stok_dus || 0);
                        var newStokEceran = parseInt(item.stok_eceran || 0);
                        var newTotalStok = parseInt(item.stok || 0);
                        var newBatch = (item.batch_list || '').toLowerCase();
                        var newSn = (item.sn_list || '').toLowerCase();
                        var newExpBatch = (item.expired_batch_list || '').toLowerCase();
                        var rasio = parseInt(item.rasio_konversi) || 1;

                        // Cek apakah ada perubahan stok, batch, SN, atau daftar kadaluarsa
                        if (oldStokDus !== newStokDus || oldStokEceran !== newStokEceran || oldTotalStok !== newTotalStok || oldBatch !== newBatch || oldSn !== newSn || oldExpBatch !== newExpBatch) {
                            card.setAttribute('data-stok-dus', newStokDus);
                            card.setAttribute('data-stok-eceran', newStokEceran);
                            card.setAttribute('data-batch', newBatch);
                            card.setAttribute('data-sn', newSn);
                            card.setAttribute('data-expired-batch', newExpBatch);

                            btn.setAttribute('data-stok', newTotalStok);
                            btn.setAttribute('data-stok-dus', newStokDus);
                            btn.setAttribute('data-stok-eceran', newStokEceran);
                            btn.setAttribute('data-batch', item.batch_list || '');

                            var sel = document.getElementById('uom_' + item.id);
                            if (newTotalStok <= 0) {
                                btn.disabled = true;
                                btn.className = 'w-1/2 text-[11px] font-bold px-2 py-1.5 rounded border transition bg-slate-100 text-slate-400 border-slate-200 cursor-not-allowed';
                                if (sel) sel.disabled = true;
                            } else {
                                btn.disabled = false;
                                btn.className = 'w-1/2 text-[11px] font-bold px-2 py-1.5 rounded border transition bg-[#0f2d5a] hover:bg-[#1a75d2] text-white border-[#0f2d5a] hover:border-[#1a75d2]';
                                if (sel) sel.disabled = false;
                            }

                            // Update tampilan badge batch pada kartu
                            var badgeContainer = card.querySelector('.badge-batch-container');
                            if (badgeContainer) {
                                if (item.batch_list) {
                                    var bItems = item.batch_list.split(',').slice(0, 2);
                                    var bHtml = '';
                                    bItems.forEach(function (b) {
                                        bHtml += '<span class="inline-block px-1.5 py-0.5 bg-[#eef6fb] text-[#0f2d5a] border border-[#cde3f5] rounded text-[9px] font-mono font-bold">B: ' + b + '</span> ';
                                    });
                                    if (item.batch_list.split(',').length > 2) {
                                        bHtml += '<span class="inline-block px-1.5 py-0.5 bg-slate-100 text-slate-600 border border-slate-200 rounded text-[9px] font-mono font-bold">+' + (item.batch_list.split(',').length - 2) + '</span>';
                                    }
                                    badgeContainer.innerHTML = bHtml;
                                } else {
                                    badgeContainer.innerHTML = '';
                                }
                            }

                            // Update tampilan badge SN pada kartu
                            var snContainer = card.querySelector('.badge-sn-container');
                            if (snContainer) {
                                if (item.sn_list) {
                                    var sItems = item.sn_list.split(',').slice(0, 2);
                                    var sHtml = '';
                                    sItems.forEach(function (snStr) {
                                        sHtml += '<span class="inline-block px-1.5 py-0.5 bg-slate-100 text-slate-700 border border-slate-300 rounded text-[9px] font-mono font-bold">SN: ' + snStr + '</span> ';
                                    });
                                    if (item.sn_list.split(',').length > 2) {
                                        sHtml += '<span class="inline-block px-1.5 py-0.5 bg-slate-100 text-slate-500 border border-slate-200 rounded text-[9px] font-mono font-bold">+' + (item.sn_list.split(',').length - 2) + '</span>';
                                    }
                                    snContainer.innerHTML = sHtml;
                                } else {
                                    snContainer.innerHTML = '';
                                }
                            }

                            // Update Sisa Stok Terpisah (spesifik pada sisa-stok-container)
                            var sisaContainer = card.querySelector('.sisa-stok-container');
                            if (sisaContainer) {
                                var dusUtuh = (item.kategori === 'Obat') ? Math.floor(newStokDus / rasio) : Math.floor(newTotalStok / rasio);
                                var eceranSisa = (item.kategori === 'Obat') ? newStokEceran : (newTotalStok % rasio);

                                var stokContent = '';
                                if (rasio > 1) {
                                    stokContent = '<span class="bg-white px-1.5 py-0.5 rounded-sm border border-emerald-200/80 text-slate-700">' + dusUtuh + ' ' + (item.satuan_besar || 'Karton') + '</span>' +
                                        '<span class="text-slate-400">•</span>' +
                                        '<span class="bg-white px-1.5 py-0.5 rounded-sm border border-emerald-200/80 text-slate-700">' + eceranSisa + ' ' + (item.satuan_kecil || 'Box') + '</span>';
                                } else {
                                    stokContent = '<span class="bg-white px-1.5 py-0.5 rounded-sm border border-emerald-200/80 text-slate-700">' + newTotalStok + ' ' + (item.satuan_kecil || 'Pcs') + '</span>';
                                }

                                sisaContainer.innerHTML = '<span class="font-bold">Sisa Stok:</span><div class="flex items-center gap-1 font-extrabold text-[10px]">' + stokContent + '</div>';
                                sisaContainer.className = 'sisa-stok-container px-2 py-1.5 rounded border text-[10px] ' + (newTotalStok > 0 ? 'bg-emerald-50/50 border-emerald-200 text-emerald-900' : 'bg-rose-50 border-rose-200 text-rose-700') + ' flex items-center justify-between';
                            }

                            // Update tombol bongkar
                            var bongkarBtn = card.querySelector('.btn-bongkar-box');
                            if (bongkarBtn) {
                                if (item.kategori === 'Obat' && newStokDus > 0) {
                                    bongkarBtn.style.display = 'block';
                                    bongkarBtn.innerHTML = '<svg class="w-3 h-3 text-rose-500 shrink-0 inline-block mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/></svg>Bongkar Box (Tersisa: ' + newStokEceran + ' ' + (item.satuan_kecil || 'Box') + ')';
                                } else {
                                    bongkarBtn.style.display = 'none';
                                }
                            }

                            // Update keranjang belanja jika ada produk ini
                            var cartChanged = false;
                            cart.forEach(function (ci) {
                                if (parseInt(ci.id) === parseInt(item.id)) {
                                    ci.batch_list = item.batch_list;
                                    ci.sn_list = item.sn_list || '';
                                    var isMulti = (ci.product_rasio || ci.rasio) > 1;
                                    var maxAvail = isMulti ? ((ci.satuan_tipe === 'kecil') ? newStokEceran : newStokDus) : newTotalStok;
                                    ci.maxPcs = maxAvail;
                                    computeAllocations(ci, ci.qty);
                                    var mult = ci.multiplier || ((ci.satuan_tipe === 'besar') ? (ci.product_rasio || ci.rasio) : 1);
                                    if (ci.qty * mult > maxAvail) {
                                        ci.qty = Math.max(1, Math.floor(maxAvail / mult));
                                        computeAllocations(ci, ci.qty);
                                        cartChanged = true;
                                    }
                                }
                            });
                            if (cartChanged) {
                                renderCart();
                                const Toast = Swal.mixin({ toast: true, position: 'top-end', showConfirmButton: false, timer: 3000 });
                                Toast.fire({ icon: 'info', title: `Stok ${item.nama} telah diperbarui (Sinkron E-Commerce)` });
                            }
                        }
                    });
                })
                .catch(function () {
                    isSyncingLive = false;
                });
        }

        // Interval background sync setiap 4 detik & saat window tab aktif
        setInterval(syncPosCatalogLive, 4000);
        window.addEventListener('focus', syncPosCatalogLive);
        document.addEventListener('visibilitychange', function () {
            if (!document.hidden) syncPosCatalogLive();
        });

        document.addEventListener('DOMContentLoaded', function () {
            // Deteksi jika kasir dialihkan kembali oleh Midtrans (misal waktu habis / tombol kembali)
            try {
                const urlParams = new URLSearchParams(window.location.search);
                const returnedOrderId = urlParams.get('order_id');
                const transStatus = urlParams.get('transaction_status');
                if (returnedOrderId) {
                    if (transStatus === 'settlement' || transStatus === 'capture') {
                        Swal.fire({
                            title: 'Pembayaran Berhasil',
                            text: 'Transaksi QRIS ' + returnedOrderId + ' telah berhasil dibayar.',
                            icon: 'success'
                        });
                    } else if (transStatus === 'expire' || transStatus === 'cancel' || transStatus === 'deny') {
                        Swal.fire({
                            title: 'Waktu QRIS Habis / Dibatalkan',
                            text: 'Transaksi ' + returnedOrderId + ' telah kedaluwarsa. Kasir dapat membuat QRIS baru jika customer ingin scan ulang.',
                            icon: 'warning'
                        });
                    }
                    window.history.replaceState({}, document.title, window.location.pathname);
                }
            } catch (e) { }

            <?php if (!empty($msg) && $msgType === 'success'): ?>
                try { sessionStorage.removeItem('zencare_pos_cart'); } catch (e) { }
            <?php else: ?>
                try {
                    var savedCart = sessionStorage.getItem('zencare_pos_cart');
                    if (savedCart) {
                        var parsed = JSON.parse(savedCart);
                        if (Array.isArray(parsed) && parsed.length > 0) {
                            cart = parsed;
                            cart.forEach(function (ci) {
                                var cardEl = document.querySelector('.product-card[data-id="' + ci.id + '"]');
                                if (cardEl) {
                                    var latestBatch = cardEl.getAttribute('data-batch');
                                    if (latestBatch) ci.batch_list = latestBatch;
                                    var latestSn = cardEl.getAttribute('data-sn');
                                    if (latestSn) ci.sn_list = latestSn;
                                    var latestEceran = cardEl.getAttribute('data-stok-eceran');
                                    var latestDus = cardEl.getAttribute('data-stok-dus');
                                    var isMulti = (ci.product_rasio || ci.rasio) > 1;
                                    if (isMulti) {
                                        if (ci.satuan_tipe === 'kecil' && latestEceran !== null) ci.maxPcs = parseInt(latestEceran);
                                        if (ci.satuan_tipe === 'besar' && latestDus !== null) ci.maxPcs = parseInt(latestDus);
                                    } else {
                                        var btnRef = cardEl.querySelector('button[data-stok]');
                                        var rawStok = btnRef ? btnRef.getAttribute('data-stok') : null;
                                        if (rawStok !== null) ci.maxPcs = parseInt(rawStok);
                                    }
                                }
                                var hasB = ci.batch_list && ci.batch_list.trim().length > 0;
                                var hasS = ci.sn_list && ci.sn_list.trim().length > 0;
                                ci.needs_verification = (hasB || hasS);
                                computeAllocations(ci, ci.qty);
                            });
                            renderCart();
                        }
                    }
                } catch (e) { }
            <?php endif; ?>
        });
    </script>
    <script>

        function toggleBatchTerlewatPanel() {
            let panel = document.getElementById("panel_batch_terlewat");
            if (!panel) {
                openKasirAnomaliModal();
                return;
            }
            panel.style.display = "block";
            const drawer = document.getElementById("drawer_batch_content");
            const lbl = document.getElementById("label_toggle_drawer");
            const icon = document.getElementById("icon_toggle_drawer");
            const pillArrow = document.getElementById("pill_arrow_indicator");
            if (!drawer) return;

            const isHidden = (drawer.style.display === "none" || window.getComputedStyle(drawer).display === "none");
            if (isHidden) {
                drawer.style.display = "block";
                if (lbl) lbl.innerText = "Tutup Rincian";
                if (icon) icon.innerText = "▲";
                if (pillArrow) pillArrow.innerText = "▲";
                try {
                    panel.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                } catch (e) { }
            } else {
                drawer.style.display = "none";
                if (lbl) lbl.innerText = "Buka Rincian";
                if (icon) icon.innerText = "▼";
                if (pillArrow) pillArrow.innerText = "▼";
            }
        }

        function openKasirAnomaliModal() {
            <?php
            $rowsHtml = "";
            if (empty($listAnomaliKasir)) {
                $rowsHtml = "<tr><td colspan='7' class='px-4 py-8 text-center text-slate-400 font-semibold'>Belum ada catatan anomali FEFO. Seluruh transaksi kasir mematuhi urutan batch FEFO secara sempurna.</td></tr>";
            } else {
                foreach ($listAnomaliKasir as $i => $row) {
                    $num = $i + 1;
                    $inv = htmlspecialchars($row['no_invoice'] ?? '-');
                    $prod = htmlspecialchars($row['nama_produk'] ?? '-');
                    $seharusnya = htmlspecialchars($row['batch_seharusnya'] ?? '-');
                    $diambil = htmlspecialchars($row['batch_diambil'] ?? '-');
                    $isBesar = (($row['satuan_tipe'] ?? 'kecil') === 'besar');
                    $satLabel = $isBesar ? ($row['satuan_besar'] ?: 'Box') : ($row['satuan_kecil'] ?: 'Pcs');
                    $satBadge = $isBesar ? '<span class="px-1.5 py-0.5 rounded text-[9px] bg-indigo-50 text-indigo-700 border border-indigo-200 font-semibold">Satuan Besar (Grosir)</span>' : '<span class="px-1.5 py-0.5 rounded text-[9px] bg-slate-100 text-slate-600 border border-slate-200 font-semibold">Satuan Kecil (Eceran)</span>';
                    $qtyTotal = (int) $row['qty'];
                    $qtyDis = (int) ($row['qty_disesuaikan'] ?? 0);
                    $rowStatus = $row['status'] ?? 'terlewat';
                    $jam = date('d/m H:i', strtotime($row['created_at']));
                    $kasir = htmlspecialchars($row['nama_kasir'] ?? 'Kasir');

                    if ($rowStatus === 'disesuaikan') {
                        $qtyDisplay = "{$qtyTotal}/{$qtyTotal} " . htmlspecialchars($satLabel);
                        $statusBadge = '<span class="inline-flex items-center gap-1 px-2 py-0.5 rounded text-[10px] font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200"><svg class="w-3 h-3 text-emerald-600 inline" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg> Disesuaikan (' . $qtyTotal . '/' . $qtyTotal . ')</span><div class="text-[9px] text-slate-500 font-mono mt-0.5">di ' . htmlspecialchars($row['no_invoice_resolved'] ?? '-') . '</div>';
                    } elseif ($rowStatus === 'sebagian') {
                        $qtyDisplay = "<span class=\"text-amber-700 font-bold\">{$qtyDis}/{$qtyTotal}</span> " . htmlspecialchars($satLabel);
                        $statusBadge = '<span class="inline-flex items-center gap-1 px-2 py-0.5 rounded text-[10px] font-semibold bg-amber-50 text-amber-800 border border-amber-300"><svg class="w-3 h-3 text-amber-600 inline" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg> Sebagian (' . $qtyDis . '/' . $qtyTotal . ')</span><div class="text-[9px] text-amber-700 font-medium mt-0.5">Sisa ' . ($qtyTotal - $qtyDis) . ' ' . htmlspecialchars($satLabel) . ' terlewat</div>';
                    } else {
                        $qtyDisplay = "0/{$qtyTotal} " . htmlspecialchars($satLabel);
                        $statusBadge = '<span class="inline-flex items-center gap-1 px-2 py-0.5 rounded text-[10px] font-semibold bg-slate-100 text-slate-700 border border-slate-300"><svg class="w-3 h-3 text-slate-500 inline" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg> Menunggu Dikeluarkan</span>';
                    }

                    $rowsHtml .= "<tr class='border-b border-slate-100 hover:bg-slate-50 transition'>";
                    $rowsHtml .= "<td class='px-3 py-2 text-center text-slate-500 font-mono text-xs'>{$num}</td>";
                    $rowsHtml .= "<td class='px-3 py-2 font-mono font-bold text-xs text-slate-800'>{$inv}<div class='text-[10px] text-slate-400 font-normal'>{$jam} WIB - {$kasir}</div></td>";
                    $rowsHtml .= "<td class='px-3 py-2 font-semibold text-xs text-slate-700'>{$prod}<div class='mt-0.5'>{$satBadge}</div></td>";
                    $rowsHtml .= "<td class='px-3 py-2 text-center'><span class='px-2 py-0.5 rounded bg-slate-100 text-slate-700 border border-slate-200 font-mono text-xs font-bold'>{$seharusnya}</span></td>";
                    $rowsHtml .= "<td class='px-3 py-2 text-center'><span class='px-2 py-0.5 rounded bg-slate-100 text-slate-700 border border-slate-200 font-mono text-xs font-bold'>{$diambil}</span></td>";
                    $rowsHtml .= "<td class='px-3 py-2 text-center font-bold text-xs text-slate-800'>{$qtyDisplay}</td>";
                    $rowsHtml .= "<td class='px-3 py-2 text-center text-xs'>{$statusBadge}</td>";
                    $rowsHtml .= "</tr>";
                }
            }
            ?>

            const modalTableRows = <?= json_encode($rowsHtml) ?>;
            const modalHtml = `
    <div style="text-align:left; font-family: Inter, sans-serif;">
        <div style="margin-bottom:12px; font-size:12px; color:#64748b;">
            Daftar penukaran batch obat yang tercatat menyimpang dari urutan kedaluwarsa terdekat (FEFO) pada operasional kasir:
        </div>
        <div style="max-height:360px; overflow-y:auto; border:1px solid #e2e8f0; border-radius:10px;">
            <table style="width:100%; border-collapse:collapse; font-size:12px;">
                <thead style="background:#f8fafc; border-bottom:1px solid #e2e8f0; position:sticky; top:0; z-index:10;">
                    <tr>
                        <th style="padding:8px 10px; text-align:center; color:#64748b; font-size:11px;">#</th>
                        <th style="padding:8px 10px; text-align:left; color:#64748b; font-size:11px;">Invoice / Waktu</th>
                        <th style="padding:8px 10px; text-align:left; color:#64748b; font-size:11px;">Nama Obat &amp; Satuan</th>
                        <th style="padding:8px 10px; text-align:center; color:#64748b; font-size:11px;">Batch Seharusnya (FEFO)</th>
                        <th style="padding:8px 10px; text-align:center; color:#64748b; font-size:11px;">Batch Diambil Kasir</th>
                        <th style="padding:8px 10px; text-align:center; color:#64748b; font-size:11px;">Qty</th>
                        <th style="padding:8px 10px; text-align:center; color:#64748b; font-size:11px;">Status Tindak Lanjut</th>
                    </tr>
                </thead>
                <tbody style="background:#ffffff;">
                    ${modalTableRows}
                </tbody>
            </table>
        </div>
        <div style="margin-top:12px; padding:10px; background:#f8fafc; border-radius:8px; border:1px solid #e2e8f0; font-size:11px; color:#475569; line-height:1.4;">
            <strong>Catatan Standar SOP:</strong> Bila pelanggan menolak batch terdepan karena alasan kemasan atau permintaan khusus, kasir diperbolehkan melayani dengan batch lain, namun sistem otomatis mencatat anomali ini untuk laporan pengawasan inventori.
        </div>
    </div>`;

            Swal.fire({
                title: '<span style="font-size:16px; font-weight:800; color:#1e293b;">Log Pengawasan Anomali FEFO Hari Ini</span>',
                html: modalHtml,
                width: 820,
                showCloseButton: true,
                showConfirmButton: true,
                confirmButtonText: 'Tutup Panel',
                confirmButtonColor: '#1a75d2'
            });
        }
    </script>
</body>

</html>