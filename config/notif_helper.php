<?php
// File: config/notif_helper.php
// Sistem Notifikasi Lonceng Real-Time Berbasis Status Aktual (Zero Schema Change)
// Menghasilkan notifikasi langsung dari tabel penjualan, sesi_opname, detail_opname_batch, log_anomali_fefo, dan config/sla_policy.json.

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/sla_helper.php';
require_once __DIR__ . '/opname_helper.php';

if (!function_exists('zcNotifTimeAgo')) {
    function zcNotifTimeAgo(?string $datetime): string {
        if (!$datetime) return '';
        $ts = strtotime($datetime);
        if (!$ts) return '';
        $diff = time() - $ts;
        if ($diff < 60) return 'Baru saja';
        if ($diff < 3600) return floor($diff / 60) . ' mnt lalu';
        if ($diff < 86400) return floor($diff / 3600) . ' jam lalu';
        if ($diff < 86400 * 7) return floor($diff / 86400) . ' hari lalu';
        return date('d M H:i', $ts);
    }
}

if (!function_exists('zcGetCustomerNotifications')) {
    /**
     * Mengambil daftar notifikasi live untuk Pelanggan E-Commerce.
     */
    function zcGetCustomerNotifications(PDO $pdo, int $userId): array {
        $items = [];
        try {
            zcAutoCancelOverdueDiproses($pdo);
            $policy  = zcLoadSlaPolicy();
            $holiday = zcGetHolidayInfo($policy);

            $stmt = $pdo->prepare("
                SELECT id, no_invoice, status_pesanan, total_harga, created_at, paid_at,
                       waktu_batal, dibatalkan_oleh, alasan_batal,
                       request_batal, refund_bank, refund_rekening, status_refund, waktu_refund,
                       kurir, layanan, metode_pengambilan
                FROM penjualan
                WHERE id_user = ? AND tipe_transaksi = 'ecommerce'
                ORDER BY id DESC
                LIMIT 25
            ");
            $stmt->execute([$userId]);
            $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $nowTs = time();
            foreach ($orders as $ord) {
                $inv    = (string) ($ord['no_invoice'] ?? '');
                $status = (string) ($ord['status_pesanan'] ?? '');
                $anchor = 'profil.php#pesanan-' . rawurlencode($inv);

                // 1. URGENT: Batal otomatis (>48 jam) & belum isi rekening refund
                if (
                    $status === 'Dibatalkan'
                    && !empty($ord['paid_at'])
                    && empty($ord['refund_rekening'])
                    && stripos((string) ($ord['dibatalkan_oleh'] ?? ''), 'Sistem (Batas Proses') !== false
                ) {
                    $items[] = [
                        'id'         => 'cust_auto_refund_' . $inv,
                        'priority'   => 'urgent',
                        'actionable' => true,
                        'title'      => 'Perlu Isi Rekening Refund',
                        'desc'       => "Pesanan {$inv} dibatalkan otomatis karena melewati batas proses toko. Lengkapi rekening tujuan pengembalian dana.",
                        'time'       => zcNotifTimeAgo($ord['waktu_batal'] ?: $ord['created_at']),
                        'url'        => 'profil.php?status=Dibatalkan#pesanan-' . rawurlencode($inv),
                    ];
                    continue;
                }

                // 2. WARNING: Menunggu Pembayaran
                if ($status === 'Menunggu Pembayaran') {
                    $items[] = [
                        'id'         => 'cust_unpaid_' . $inv,
                        'priority'   => 'warning',
                        'actionable' => true,
                        'title'      => 'Menunggu Pembayaran',
                        'desc'       => "Pesanan {$inv} sebesar Rp " . number_format((float) $ord['total_harga'], 0, ',', '.') . " belum dilunasi.",
                        'time'       => zcNotifTimeAgo($ord['created_at']),
                        'url'        => 'profil.php?status=Menunggu+Pembayaran#pesanan-' . rawurlencode($inv),
                    ];
                    continue;
                }

                // 3. WARNING/INFO: Diproses & diperpanjang Admin (+24 jam) / Diproses normal
                if ($status === 'Diproses' && empty($ord['request_batal'])) {
                    if (!empty($policy['extensions'][$inv])) {
                        $ext = $policy['extensions'][$inv];
                        $alasanExt = trim((string) ($ext['alasan'] ?? 'Proses pengemasan membutuhkan waktu tambahan'));
                        $items[] = [
                            'id'         => 'cust_ext_' . $inv,
                            'priority'   => 'warning',
                            'actionable' => false,
                            'title'      => 'Pengemasan Diperpanjang (+24 Jam)',
                            'desc'       => "Pesanan {$inv}: \"{$alasanExt}\".",
                            'time'       => zcNotifTimeAgo($ext['extended_at'] ?? $ord['paid_at']),
                            'url'        => 'profil.php?status=Diproses#pesanan-' . rawurlencode($inv),
                        ];
                    } else {
                        $items[] = [
                            'id'         => 'cust_diproses_' . $inv,
                            'priority'   => 'info',
                            'actionable' => false,
                            'title'      => 'Pesanan Sedang Diproses',
                            'desc'       => "Pembayaran {$inv} terverifikasi dan pesanan sedang disiapkan oleh toko.",
                            'time'       => zcNotifTimeAgo($ord['paid_at'] ?: $ord['created_at']),
                            'url'        => 'profil.php?status=Diproses#pesanan-' . rawurlencode($inv),
                        ];
                    }
                    continue;
                }

                // 4. INFO: Pengajuan batal sedang ditinjau
                if ($status === 'Diproses' && !empty($ord['request_batal'])) {
                    $items[] = [
                        'id'         => 'cust_req_batal_' . $inv,
                        'priority'   => 'info',
                        'actionable' => false,
                        'title'      => 'Permohonan Pembatalan Ditinjau',
                        'desc'       => "Pengajuan pembatalan {$inv} sedang diperiksa oleh Admin Toko.",
                        'time'       => zcNotifTimeAgo($ord['paid_at'] ?: $ord['created_at']),
                        'url'        => 'profil.php?status=Diproses#pesanan-' . rawurlencode($inv),
                    ];
                    continue;
                }

                // 5. INFO: Refund Menunggu Transfer / Refund Selesai / Dibatalkan umum
                if ($status === 'Dibatalkan') {
                    if (!empty($ord['refund_rekening'])) {
                        if (($ord['status_refund'] ?? '') === 'Selesai') {
                            $refTs = strtotime($ord['waktu_refund'] ?: $ord['waktu_batal'] ?: $ord['created_at']);
                            if ($refTs && ($nowTs - $refTs) <= 14 * 86400) {
                                $items[] = [
                                    'id'         => 'cust_refund_done_' . $inv,
                                    'priority'   => 'success',
                                    'actionable' => false,
                                    'title'      => 'Refund Sudah Ditransfer',
                                    'desc'       => "Pengembalian dana {$inv} ke {$ord['refund_bank']} telah selesai ditransfer Admin.",
                                    'time'       => zcNotifTimeAgo($ord['waktu_refund'] ?: $ord['waktu_batal']),
                                    'url'        => 'profil.php?status=Dibatalkan#pesanan-' . rawurlencode($inv),
                                ];
                            }
                        } else {
                            $items[] = [
                                'id'         => 'cust_refund_wait_' . $inv,
                                'priority'   => 'info',
                                'actionable' => false,
                                'title'      => 'Refund Menunggu Transfer Admin',
                                'desc'       => "Rekening tujuan ({$ord['refund_bank']}) untuk {$inv} tercatat dan menunggu transfer manual.",
                                'time'       => zcNotifTimeAgo($ord['waktu_batal'] ?: $ord['created_at']),
                                'url'        => 'profil.php?status=Dibatalkan#pesanan-' . rawurlencode($inv),
                            ];
                        }
                    } else {
                        $batalTs = strtotime($ord['waktu_batal'] ?: $ord['created_at']);
                        if ($batalTs && ($nowTs - $batalTs) <= 7 * 86400) {
                            $items[] = [
                                'id'         => 'cust_cancel_' . $inv,
                                'priority'   => 'info',
                                'actionable' => false,
                                'title'      => 'Pesanan Dibatalkan',
                                'desc'       => "Pesanan {$inv} berstatus Dibatalkan (" . trim((string)($ord['alasan_batal'] ?: 'Dibatalkan')) . ").",
                                'time'       => zcNotifTimeAgo($ord['waktu_batal'] ?: $ord['created_at']),
                                'url'        => 'profil.php?status=Dibatalkan#pesanan-' . rawurlencode($inv),
                            ];
                        }
                    }
                    continue;
                }

                // 6. INFO: Pesanan Siap Diambil / Dikirim / Selesai
                if ($status === 'Siap Diambil') {
                    $items[] = [
                        'id'         => 'cust_pickup_' . $inv,
                        'priority'   => 'success',
                        'actionable' => false,
                        'title'      => 'Pesanan Siap Diambil di Toko',
                        'desc'       => "Pesanan {$inv} sudah siap diambil di ZenCare Medical Muharto.",
                        'time'       => zcNotifTimeAgo($ord['paid_at'] ?: $ord['created_at']),
                        'url'        => 'profil.php?status=Siap+Diambil#pesanan-' . rawurlencode($inv),
                    ];
                } elseif ($status === 'Dikirim') {
                    $kurirStr = trim((string) ($ord['kurir'] ?? ''));
                    $kurirNote = $kurirStr !== '' ? ' via ' . strtoupper($kurirStr) : '';
                    $items[] = [
                        'id'         => 'cust_shipped_' . $inv,
                        'priority'   => 'info',
                        'actionable' => false,
                        'title'      => 'Pesanan Sedang Dikirim',
                        'desc'       => "Pesanan {$inv} sedang dalam pengiriman{$kurirNote}.",
                        'time'       => zcNotifTimeAgo($ord['paid_at'] ?: $ord['created_at']),
                        'url'        => 'profil.php?status=Dikirim#pesanan-' . rawurlencode($inv),
                    ];
                } elseif ($status === 'Selesai') {
                    $doneTs = strtotime($ord['paid_at'] ?: $ord['created_at']);
                    if ($doneTs && ($nowTs - $doneTs) <= 7 * 86400) {
                        $items[] = [
                            'id'         => 'cust_done_' . $inv,
                            'priority'   => 'success',
                            'actionable' => false,
                            'title'      => 'Pesanan Selesai',
                            'desc'       => "Pesanan {$inv} telah selesai. Terima kasih telah berbelanja di ZenCare Medical.",
                            'time'       => zcNotifTimeAgo($ord['paid_at'] ?: $ord['created_at']),
                            'url'        => 'profil.php?status=Selesai#pesanan-' . rawurlencode($inv),
                        ];
                    }
                }
            }

            // 7. INFO: Mode Libur Toko aktif/terjadwal
            if ($holiday && !empty($holiday['is_active_or_upcoming'])) {
                $items[] = [
                    'id'         => 'cust_holiday_' . $holiday['start_date'] . '_' . $holiday['end_date'],
                    'priority'   => 'info',
                    'actionable' => false,
                    'title'      => 'Jadwal Libur Toko (' . $holiday['label_range'] . ')',
                    'desc'       => $holiday['reason'] . '. Pemrosesan pesanan daring dijeda sementara.',
                    'time'       => 'Jadwal',
                    'url'        => 'profil.php',
                ];
            }
        } catch (Throwable $e) {
            error_log('zcGetCustomerNotifications error: ' . $e->getMessage());
        }

        // Urutkan: urgent -> warning -> success -> info
        $rank = ['urgent' => 0, 'warning' => 1, 'success' => 2, 'info' => 3];
        usort($items, fn($a, $b) => ($rank[$a['priority']] ?? 9) <=> ($rank[$b['priority']] ?? 9));

        return $items;
    }
}

if (!function_exists('zcGetStaffNotifications')) {
    /**
     * Mengambil daftar notifikasi live untuk Staf Internal (superadmin, admin, kasir).
     */
    function zcGetStaffNotifications(PDO $pdo, string $role): array {
        $items = [];
        try {
            if (in_array($role, ['superadmin', 'admin'], true)) {
                zcAutoCancelOverdueDiproses($pdo);
            }

            $policy  = zcLoadSlaPolicy();
            $holiday = zcGetHolidayInfo($policy);

            // ── 1. ESTAFET STOK OPNAME (SEMUA PERAN) ────────────────────────────────
            $sesi = cekSesiOpnameAktif($pdo);
            if ($sesi) {
                $idSesi  = (int) $sesi['id'];
                $kode    = (string) ($sesi['kode_sesi'] ?? 'OPNAME');
                $tahap   = (string) ($sesi['tahap'] ?? 'Penghitungan');
                $pembuat = (string) ($sesi['pembuat_sesi'] ?? 'Superadmin');

                $sisaBelumHitung = (int) $pdo->query("SELECT COUNT(*) FROM detail_opname_batch WHERE id_sesi = {$idSesi} AND hitung_fisik IS NULL")->fetchColumn();
                $sisaBelumMutasi = (int) $pdo->query("SELECT COUNT(*) FROM detail_opname_batch WHERE id_sesi = {$idSesi} AND selisih != 0 AND status_mutasi != 'Sudah Dimutasi'")->fetchColumn();

                if ($tahap === 'Penghitungan') {
                    if ($role === 'kasir') {
                        $items[] = [
                            'id'         => "opname_kasir_{$idSesi}_{$sisaBelumHitung}",
                            'priority'   => 'urgent',
                            'actionable' => true,
                            'title'      => 'Stok Opname Aktif (Sistem Freeze)',
                            'desc'       => "Sesi {$kode} dibuka oleh {$pembuat}. POS dibekukan — {$sisaBelumHitung} item menunggu hitung fisik.",
                            'time'       => zcNotifTimeAgo($sesi['dibekukan_pada'] ?? null),
                            'url'        => '/inventory_zencare/inventori/stok_opname.php',
                        ];
                    } else {
                        $items[] = [
                            'id'         => "opname_freeze_{$idSesi}_t1",
                            'priority'   => 'warning',
                            'actionable' => true,
                            'title'      => "Sistem Freeze: Stok Opname ({$kode})",
                            'desc'       => "Dibuka oleh {$pembuat}. Tahap 1 (Penghitungan Fisik): {$sisaBelumHitung} item belum dihitung.",
                            'time'       => zcNotifTimeAgo($sesi['dibekukan_pada'] ?? null),
                            'url'        => '/inventory_zencare/inventori/stok_opname.php',
                        ];
                    }
                } else {
                    // Tahap Verifikasi
                    if ($sisaBelumMutasi > 0) {
                        if (in_array($role, ['admin', 'superadmin'], true)) {
                            $items[] = [
                                'id'         => "opname_verify_{$idSesi}_{$sisaBelumMutasi}",
                                'priority'   => 'urgent',
                                'actionable' => true,
                                'title'      => 'Hitung Fisik Selesai — Siap Diverifikasi',
                                'desc'       => "Sesi {$kode} masuk Tahap 2. Terdapat {$sisaBelumMutasi} item selisih menunggu rekonsiliasi mutasi.",
                                'time'       => zcNotifTimeAgo($sesi['ditutup_hitung_pada'] ?? $sesi['dibekukan_pada'] ?? null),
                                'url'        => '/inventory_zencare/inventori/stok_opname.php',
                            ];
                        } else {
                            $items[] = [
                                'id'         => "opname_kasir_wait_{$idSesi}",
                                'priority'   => 'info',
                                'actionable' => false,
                                'title'      => 'Opname Menunggu Verifikasi Admin',
                                'desc'       => "Penghitungan fisik {$kode} selesai. Sistem tetap freeze hingga sesi ditutup Superadmin.",
                                'time'       => zcNotifTimeAgo($sesi['ditutup_hitung_pada'] ?? null),
                                'url'        => '/inventory_zencare/inventori/stok_opname.php',
                            ];
                        }
                    } elseif ($sisaBelumHitung === 0) {
                        // Semua hitung & mutasi sudah beres -> giliran Superadmin cek & unfreeze
                        if ($role === 'superadmin') {
                            $items[] = [
                                'id'         => "opname_unfreeze_{$idSesi}",
                                'priority'   => 'urgent',
                                'actionable' => true,
                                'title'      => 'Opname Siap Dicek & Dibuka (Unfreeze)',
                                'desc'       => "Seluruh hitung fisik dan rekonsiliasi {$kode} selesai (0 selisih tersisa). Siap ditinjau & dibuka kembali.",
                                'time'       => zcNotifTimeAgo($sesi['ditutup_hitung_pada'] ?? $sesi['dibekukan_pada'] ?? null),
                                'url'        => '/inventory_zencare/inventori/stok_opname.php',
                            ];
                        } else {
                            $items[] = [
                                'id'         => "opname_wait_unfreeze_{$idSesi}",
                                'priority'   => 'info',
                                'actionable' => false,
                                'title'      => 'Opname Menunggu Pembukaan Superadmin',
                                'desc'       => "Rekonsiliasi {$kode} selesai (0 selisih). Menunggu Superadmin membuka kembali (unfreeze) sistem.",
                                'time'       => zcNotifTimeAgo($sesi['ditutup_hitung_pada'] ?? null),
                                'url'        => '/inventory_zencare/inventori/stok_opname.php',
                            ];
                        }
                    }
                }
            }

            // ── 2. TRANSAKSI DARING, PEMBATALAN & REFUND (ADMIN & SUPERADMIN) ───────
            if (in_array($role, ['admin', 'superadmin'], true)) {
                $diprosesRows = $pdo->query("
                    SELECT no_invoice, paid_at, created_at, request_batal, request_batal_waktu
                    FROM penjualan
                    WHERE status_pesanan = 'Diproses'
                    ORDER BY COALESCE(paid_at, created_at) ASC
                ")->fetchAll(PDO::FETCH_ASSOC);

                $reqBatalInvs  = [];
                $reqBatalTime  = null;
                $overdueInvs   = [];
                $overdueTime   = null;
                $normalInvs    = [];
                $normalTime    = null;

                foreach ($diprosesRows as $r) {
                    if (!empty($r['request_batal'])) {
                        $reqBatalInvs[] = $r['no_invoice'];
                        if (!$reqBatalTime) $reqBatalTime = $r['request_batal_waktu'] ?: $r['paid_at'] ?: $r['created_at'];
                        continue;
                    }
                    $sla = zcGetOrderSlaState($r, $policy);
                    if (in_array($sla['phase'], ['overdue_24h', 'auto_cancel_due'], true)) {
                        $overdueInvs[] = $r['no_invoice'];
                        if (!$overdueTime) $overdueTime = $r['paid_at'] ?: $r['created_at'];
                    } else {
                        $normalInvs[] = $r['no_invoice'];
                        if (!$normalTime) $normalTime = $r['paid_at'] ?: $r['created_at'];
                    }
                }

                $fmtList = static function (array $invs): string {
                    $c = count($invs);
                    if ($c <= 2) return implode(', ', $invs);
                    return $invs[0] . ', ' . $invs[1] . ' (+' . ($c - 2) . ' lainnya)';
                };

                // 2a. Permohonan pembatalan pelanggan
                if (!empty($reqBatalInvs)) {
                    $n = count($reqBatalInvs);
                    $items[] = [
                        'id'         => 'staff_req_batal_' . md5(implode(',', $reqBatalInvs)),
                        'priority'   => 'urgent',
                        'actionable' => true,
                        'title'      => "{$n} Permohonan Pembatalan Pelanggan",
                        'desc'       => "Pesanan " . $fmtList($reqBatalInvs) . " menunggu tinjauan pembatalan & data rekening refund.",
                        'time'       => zcNotifTimeAgo($reqBatalTime),
                        'url'        => '/inventory_zencare/admin/pesanan.php?status=minta_batal&expand=1',
                    ];
                }

                // 2b. Refund menunggu transfer
                $refundRows = $pdo->query("
                    SELECT no_invoice, waktu_batal, created_at
                    FROM penjualan
                    WHERE status_pesanan = 'Dibatalkan' AND status_refund = 'Menunggu Transfer'
                    ORDER BY COALESCE(waktu_batal, created_at) ASC
                ")->fetchAll(PDO::FETCH_ASSOC);

                if (!empty($refundRows)) {
                    $refInvs = array_column($refundRows, 'no_invoice');
                    $n = count($refInvs);
                    $items[] = [
                        'id'         => 'staff_refund_wait_' . md5(implode(',', $refInvs)),
                        'priority'   => 'urgent',
                        'actionable' => true,
                        'title'      => "{$n} Refund Menunggu Transfer",
                        'desc'       => "Pesanan " . $fmtList($refInvs) . " menunggu transfer manual pengembalian dana.",
                        'time'       => zcNotifTimeAgo($refundRows[0]['waktu_batal'] ?: $refundRows[0]['created_at']),
                        'url'        => '/inventory_zencare/admin/pesanan.php?status=perlu_refund&expand=1',
                    ];
                }

                // 2c. Pesanan daring lewat 24 jam
                if (!empty($overdueInvs)) {
                    $n = count($overdueInvs);
                    $items[] = [
                        'id'         => 'staff_overdue24_' . md5(implode(',', $overdueInvs)),
                        'priority'   => 'urgent',
                        'actionable' => true,
                        'title'      => "{$n} Pesanan Daring Lewat 24 Jam",
                        'desc'       => "Pesanan " . $fmtList($overdueInvs) . " melewati batas proses 1×24 jam. Segera proses atau perpanjang (+24 jam).",
                        'time'       => zcNotifTimeAgo($overdueTime),
                        'url'        => '/inventory_zencare/admin/pesanan.php?status=lewat_24j&expand=1',
                    ];
                }

                // 2d. Pesanan daring baru / perlu diproses
                if (!empty($normalInvs)) {
                    $n = count($normalInvs);
                    $holNote = ($holiday && !empty($holiday['is_now_in_holiday'])) ? ' (Timer dijeda Mode Libur)' : '';
                    $items[] = [
                        'id'         => 'staff_diproses_' . md5(implode(',', $normalInvs)),
                        'priority'   => 'warning',
                        'actionable' => true,
                        'title'      => "{$n} Pesanan Daring Perlu Diproses",
                        'desc'       => "Transaksi " . $fmtList($normalInvs) . " sudah lunas dan siap dikemas{$holNote}.",
                        'time'       => zcNotifTimeAgo($normalTime),
                        'url'        => '/inventory_zencare/admin/pesanan.php?filter=diproses&expand=1',
                    ];
                }

                // 2e. Batal otomatis (>48j) menunggu pelanggan isi rekening
                $autoNoRekRows = $pdo->query("
                    SELECT no_invoice, waktu_batal
                    FROM penjualan
                    WHERE status_pesanan = 'Dibatalkan'
                      AND paid_at IS NOT NULL
                      AND (refund_rekening IS NULL OR refund_rekening = '')
                      AND dibatalkan_oleh LIKE 'Sistem (Batas Proses%'
                    ORDER BY waktu_batal DESC
                ")->fetchAll(PDO::FETCH_ASSOC);

                if (!empty($autoNoRekRows)) {
                    $autoInvs = array_column($autoNoRekRows, 'no_invoice');
                    $n = count($autoInvs);
                    $items[] = [
                        'id'         => 'staff_auto_norek_' . md5(implode(',', $autoInvs)),
                        'priority'   => 'info',
                        'actionable' => false,
                        'title'      => "{$n} Batal Otomatis (>48 Jam)",
                        'desc'       => "Pesanan " . $fmtList($autoInvs) . " menunggu pelanggan mengisi rekening tujuan refund.",
                        'time'       => zcNotifTimeAgo($autoNoRekRows[0]['waktu_batal'] ?? null),
                        'url'        => '/inventory_zencare/admin/pesanan.php?status=auto_norek&expand=1',
                    ];
                }
            }

            // ── 3. ANOMALI FEFO TERBUKA (KHUSUS KASIR) ──────────────────────────────
            if ($role === 'kasir') {
                $cntAnomali = (int) $pdo->query("SELECT COUNT(*) FROM log_anomali_fefo WHERE status IN ('terlewat', 'sebagian')")->fetchColumn();
                if ($cntAnomali > 0) {
                    $items[] = [
                        'id'         => "kasir_fefo_{$cntAnomali}",
                        'priority'   => 'warning',
                        'actionable' => false,
                        'title'      => "{$cntAnomali} Batch FEFO Terlewat",
                        'desc'       => 'Terdapat deviasi pengambilan batch obat yang belum disesuaikan.',
                        'time'       => 'FEFO',
                        'url'        => '/inventory_zencare/pos/pos.php',
                    ];
                }
            }

            // ── 4. MODE LIBUR TOKO AKTIF ────────────────────────────────────────────
            if ($holiday && !empty($holiday['is_now_in_holiday'])) {
                $items[] = [
                    'id'         => 'staff_holiday_' . $holiday['start_date'] . '_' . $holiday['end_date'],
                    'priority'   => 'info',
                    'actionable' => false,
                    'title'      => 'Mode Libur Toko Aktif (' . $holiday['label_range'] . ')',
                    'desc'       => $holiday['reason'] . '. Timer batas proses 24j/48j dijeda sementara.',
                    'time'       => 'Aktif',
                    'url'        => ($role === 'kasir') ? '/inventory_zencare/pos/pos.php' : '/inventory_zencare/admin/pesanan.php',
                ];
            }
        } catch (Throwable $e) {
            error_log('zcGetStaffNotifications error: ' . $e->getMessage());
        }

        $rank = ['urgent' => 0, 'warning' => 1, 'success' => 2, 'info' => 3];
        usort($items, fn($a, $b) => ($rank[$a['priority']] ?? 9) <=> ($rank[$b['priority']] ?? 9));

        return $items;
    }
}

if (!function_exists('zcRenderNotificationBell')) {
    /**
     * Merender komponen ikon lonceng + dropdown notifikasi yang minimalis & bebas konflik CSS.
     * $scope: 'customer' | 'staff' | 'pos'
     */
    function zcRenderNotificationBell(array $items, string $scope = 'staff'): string {
        static $scriptEmitted = false;

        $uid = 'zcBell_' . preg_replace('/[^a-z0-9]/i', '', $scope);
        $storageKey = 'zc_seen_notifs_' . $scope;

        $actionableCount = 0;
        $hasUrgent = false;
        $allIds = [];
        $infoIds = [];
        foreach ($items as $it) {
            $allIds[] = $it['id'];
            if (!empty($it['actionable'])) {
                $actionableCount++;
                if (($it['priority'] ?? '') === 'urgent') $hasUrgent = true;
            } else {
                $infoIds[] = $it['id'];
            }
        }

        $totalItems = count($items);
        $btnCls = ($scope === 'customer')
            ? 'relative p-1.5 text-slate-800 hover:text-[#1a75d2] transition cursor-pointer'
            : 'relative w-9 h-9 rounded-md border border-slate-200 bg-white hover:bg-slate-50 text-slate-600 hover:text-[#0f2d5a] flex items-center justify-center transition cursor-pointer';

        $badgeBg = $hasUrgent ? 'bg-rose-600' : ($actionableCount > 0 ? 'bg-amber-500' : 'bg-[#1a75d2]');
        $initBadgeStyle = ($totalItems > 0) ? '' : 'display:none;';
        $initBadgeText  = ($totalItems > 9) ? '9+' : (string) $totalItems;

        ob_start();
        ?>
        <div class="relative zc-notif-root" id="<?= $uid ?>" data-storage-key="<?= htmlspecialchars($storageKey) ?>" data-all-ids="<?= htmlspecialchars(json_encode($allIds), ENT_QUOTES) ?>">
            <button type="button" onclick="zcToggleNotifBell('<?= $uid ?>')" title="Notifikasi" aria-label="Notifikasi" class="<?= $btnCls ?>">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"/>
                </svg>
                <span class="zc-notif-badge absolute -top-1 -right-1 min-w-[17px] h-[17px] px-1 rounded-full <?= $badgeBg ?> text-white text-[10px] font-bold flex items-center justify-center leading-none ring-2 ring-white" style="<?= $initBadgeStyle ?>"><?= $initBadgeText ?></span>
            </button>

            <div class="zc-notif-panel hidden absolute right-0 top-full mt-2 w-80 sm:w-96 max-w-[92vw] bg-white border border-slate-200 rounded-xl shadow-xl z-50 overflow-hidden text-left">
                <div class="px-4 py-2.5 bg-slate-50/80 border-b border-slate-200 flex items-center justify-between gap-2">
                    <div class="flex items-center gap-2">
                        <span class="text-xs font-bold text-[#0f2d5a]">Notifikasi</span>
                        <?php if ($totalItems > 0): ?>
                            <span class="text-[10px] font-semibold text-slate-500 bg-white border border-slate-200 px-1.5 py-0.5 rounded"><?= $totalItems ?></span>
                        <?php endif; ?>
                    </div>
                    <?php if ($totalItems > 0): ?>
                        <button type="button" onclick="zcMarkAllNotifRead('<?= $uid ?>')" class="zc-mark-read-btn text-[11px] font-semibold text-[#1a75d2] hover:underline cursor-pointer">Tandai dibaca</button>
                    <?php endif; ?>
                </div>

                <?php if (empty($items)): ?>
                    <div class="px-4 py-8 text-center">
                        <p class="text-xs font-medium text-slate-500">Tidak ada notifikasi saat ini.</p>
                        <p class="text-[11px] text-slate-400 mt-0.5">Semua status transaksi &amp; operasional terkendali.</p>
                    </div>
                <?php else: ?>
                    <div class="max-h-80 overflow-y-auto divide-y divide-slate-100">
                        <?php foreach ($items as $it):
                            $dotCls = match ($it['priority'] ?? 'info') {
                                'urgent'  => 'bg-rose-500',
                                'warning' => 'bg-amber-500',
                                'success' => 'bg-emerald-500',
                                default   => 'bg-[#1a75d2]',
                            };
                        ?>
                        <a href="<?= htmlspecialchars($it['url']) ?>"
                           onclick="zcMarkSingleNotifRead('<?= $uid ?>', '<?= htmlspecialchars($it['id'], ENT_QUOTES) ?>')"
                           class="zc-notif-item block px-4 py-3 bg-sky-50/40 hover:bg-slate-50 transition"
                           data-notif-id="<?= htmlspecialchars($it['id']) ?>">
                            <div class="flex items-start gap-2.5">
                                <span class="w-2 h-2 rounded-full <?= $dotCls ?> mt-1.5 shrink-0"></span>
                                <div class="min-w-0 flex-1">
                                    <div class="flex items-start justify-between gap-2">
                                        <span class="text-xs font-bold text-slate-800 leading-snug"><?= htmlspecialchars($it['title']) ?></span>
                                        <?php if (!empty($it['time'])): ?>
                                            <span class="text-[10px] text-slate-400 whitespace-nowrap shrink-0 mt-0.5"><?= htmlspecialchars($it['time']) ?></span>
                                        <?php endif; ?>
                                    </div>
                                    <p class="text-[11px] text-slate-600 leading-relaxed mt-0.5"><?= htmlspecialchars($it['desc']) ?></p>
                                </div>
                            </div>
                        </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <?php
        if (!$scriptEmitted) {
            $scriptEmitted = true;
            ?>
            <script>
            (function() {
                function getSeenSet(key) {
                    try {
                        var raw = localStorage.getItem(key);
                        var arr = raw ? JSON.parse(raw) : [];
                        return new Set(Array.isArray(arr) ? arr : []);
                    } catch (e) { return new Set(); }
                }
                function saveSeenSet(key, setObj) {
                    try {
                        localStorage.setItem(key, JSON.stringify(Array.from(setObj).slice(-80)));
                    } catch (e) {}
                }
                function refreshBadge(root) {
                    if (!root) return;
                    var key = root.getAttribute('data-storage-key');
                    var allIds = [];
                    try { allIds = JSON.parse(root.getAttribute('data-all-ids') || '[]'); } catch (e) {}
                    var seen = getSeenSet(key);
                    var unreadCount = 0;
                    allIds.forEach(function(id) { if (!seen.has(id)) unreadCount++; });
                    var badge = root.querySelector('.zc-notif-badge');
                    if (badge) {
                        if (unreadCount > 0) {
                            badge.style.display = 'flex';
                            badge.textContent = unreadCount > 9 ? '9+' : String(unreadCount);
                        } else {
                            badge.style.display = 'none';
                        }
                    }
                    var markBtn = root.querySelector('.zc-mark-read-btn');
                    if (markBtn) {
                        if (unreadCount === 0) {
                            markBtn.textContent = '✓ Sudah dibaca';
                            markBtn.classList.remove('text-[#1a75d2]', 'hover:underline', 'cursor-pointer');
                            markBtn.classList.add('text-emerald-600', 'cursor-default');
                        } else {
                            markBtn.textContent = 'Tandai dibaca';
                            markBtn.classList.add('text-[#1a75d2]', 'hover:underline', 'cursor-pointer');
                            markBtn.classList.remove('text-emerald-600', 'cursor-default');
                        }
                    }
                    root.querySelectorAll('.zc-notif-item').forEach(function(el) {
                        var id = el.getAttribute('data-notif-id');
                        if (seen.has(id)) {
                            el.classList.remove('bg-sky-50/40');
                            el.classList.add('bg-white', 'opacity-70');
                        } else {
                            el.classList.add('bg-sky-50/40');
                            el.classList.remove('bg-white', 'opacity-70');
                        }
                    });
                }
                window.zcMarkSingleNotifRead = function(uid, notifId) {
                    var root = document.getElementById(uid);
                    if (!root || !notifId) return;
                    var key = root.getAttribute('data-storage-key');
                    var seen = getSeenSet(key);
                    seen.add(notifId);
                    saveSeenSet(key, seen);
                    refreshBadge(root);
                };
                window.zcMarkAllNotifRead = function(uid) {
                    var root = document.getElementById(uid);
                    if (!root) return;
                    var key = root.getAttribute('data-storage-key');
                    var allIds = [];
                    try { allIds = JSON.parse(root.getAttribute('data-all-ids') || '[]'); } catch (e) {}
                    var seen = getSeenSet(key);
                    allIds.forEach(function(id) { seen.add(id); });
                    saveSeenSet(key, seen);
                    refreshBadge(root);
                };
                window.zcToggleNotifBell = function(uid) {
                    var root = document.getElementById(uid);
                    if (!root) return;
                    var panel = root.querySelector('.zc-notif-panel');
                    var wasHidden = panel.classList.contains('hidden');
                    document.querySelectorAll('.zc-notif-panel').forEach(function(p) { p.classList.add('hidden'); });
                    if (wasHidden) {
                        panel.classList.remove('hidden');
                    }
                };
                document.addEventListener('click', function(e) {
                    if (!e.target.closest('.zc-notif-root')) {
                        document.querySelectorAll('.zc-notif-panel').forEach(function(p) { p.classList.add('hidden'); });
                    }
                });
                document.addEventListener('keydown', function(e) {
                    if (e.key === 'Escape') {
                        document.querySelectorAll('.zc-notif-panel').forEach(function(p) { p.classList.add('hidden'); });
                    }
                });
                document.addEventListener('DOMContentLoaded', function() {
                    document.querySelectorAll('.zc-notif-root').forEach(refreshBadge);
                });
            })();
            </script>
            <?php
        }
        return ob_get_clean();
    }
}
