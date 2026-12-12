<?php
// File: config/sla_helper.php
// Pengelolaan SLA Proses Pesanan Admin (24j -> Perpanjang +24j -> Auto-Cancel 48j) & Mode Libur Toko
// Disimpan di config/sla_policy.json agar tidak mengubah skema ERD / Kamus Data (20 tabel, 32 kolom penjualan).
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/order_helper.php';

if (!function_exists('zcSlaPolicyPath')) {
    function zcSlaPolicyPath(): string {
        return __DIR__ . '/sla_policy.json';
    }
}

if (!function_exists('zcLoadSlaPolicy')) {
    function zcLoadSlaPolicy(): array {
        $default = [
            'holiday' => [
                'enabled'    => false,
                'start_date' => '',
                'end_date'   => '',
                'reason'     => '',
                'updated_at' => '',
            ],
            'extensions' => [],
        ];
        $path = zcSlaPolicyPath();
        if (!file_exists($path)) {
            return $default;
        }
        $raw = @file_get_contents($path);
        $dec = $raw ? json_decode($raw, true) : null;
        if (!is_array($dec)) {
            return $default;
        }
        $policy = $default;
        if (isset($dec['holiday']) && is_array($dec['holiday'])) {
            $policy['holiday'] = array_merge($default['holiday'], $dec['holiday']);
        }
        if (isset($dec['extensions']) && is_array($dec['extensions'])) {
            $policy['extensions'] = $dec['extensions'];
        }
        return $policy;
    }
}

if (!function_exists('zcSaveSlaPolicy')) {
    function zcSaveSlaPolicy(array $policy): bool {
        $path = zcSlaPolicyPath();
        $json = json_encode($policy, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        return $json !== false && @file_put_contents($path, $json, LOCK_EX) !== false;
    }
}

if (!function_exists('zcGetHolidayInfo')) {
    function zcGetHolidayInfo(?array $policy = null, ?int $nowTs = null): ?array {
        $policy = $policy ?? zcLoadSlaPolicy();
        $nowTs  = $nowTs ?? time();
        $h = $policy['holiday'] ?? [];
        if (empty($h['enabled']) || empty($h['start_date']) || empty($h['end_date'])) {
            return null;
        }
        $startTs = strtotime($h['start_date'] . ' 00:00:00');
        $endTs   = strtotime($h['end_date'] . ' 23:59:59');
        if (!$startTs || !$endTs || $endTs < $startTs) {
            return null;
        }
        return [
            'enabled'              => true,
            'start_date'           => $h['start_date'],
            'end_date'             => $h['end_date'],
            'start_ts'             => $startTs,
            'end_ts'               => $endTs,
            'reason'               => trim((string) ($h['reason'] ?? '')) ?: 'Libur Operasional Toko',
            'is_now_in_holiday'    => ($nowTs >= $startTs && $nowTs <= $endTs),
            'is_upcoming'          => ($nowTs < $startTs),
            'is_active_or_upcoming'=> ($nowTs <= $endTs),
            'label_range'          => date('d M Y', $startTs) . ' s.d. ' . date('d M Y', $endTs),
        ];
    }
}

if (!function_exists('zcCalcOperationalElapsedSec')) {
    /**
     * Menghitung detik operasional efektif sejak $startTs sampai $nowTs.
     * Jika Mode Libur Toko aktif, irisan waktu selama rentang libur otomatis dijeda (tidak dihitung).
     */
    function zcCalcOperationalElapsedSec(int $startTs, ?int $nowTs = null, ?array $policy = null): int {
        $nowTs = $nowTs ?? time();
        if ($nowTs <= $startTs) {
            return 0;
        }
        $total = $nowTs - $startTs;
        $hol = zcGetHolidayInfo($policy, $nowTs);
        if ($hol) {
            $ovStart = max($startTs, $hol['start_ts']);
            $ovEnd   = min($nowTs, $hol['end_ts']);
            if ($ovEnd > $ovStart) {
                $total -= ($ovEnd - $ovStart);
            }
        }
        return max(0, $total);
    }
}

if (!function_exists('zcGetOrderSlaState')) {
    /**
     * Mengembalikan status SLA proses Admin untuk pesanan berstatus Diproses:
     * - normal         : <= 24 jam (sisa > 6 jam)
     * - urgent_24h     : <= 24 jam (sisa <= 6 jam)
     * - overdue_24h    : > 24 jam s.d. 48 jam (belum diperpanjang)
     * - extended       : sudah diperpanjang Admin (+24 jam), sisa menuju batas 48 jam
     * - holiday_paused : sedang dijeda oleh Mode Libur Toko
     * - auto_cancel_due: >= 48 jam operasional
     */
    function zcGetOrderSlaState(array $order, ?array $policy = null, ?int $nowTs = null): array {
        $policy = $policy ?? zcLoadSlaPolicy();
        $nowTs  = $nowTs ?? time();
        $patokanTs = strtotime($order['paid_at'] ?: ($order['created_at'] ?? 'now'));
        $elapsed   = zcCalcOperationalElapsedSec($patokanTs, $nowTs, $policy);
        $inv       = (string) ($order['no_invoice'] ?? '');
        $ext       = $policy['extensions'][$inv] ?? null;
        $isExt     = is_array($ext) && !empty($ext['alasan']);
        $hol       = zcGetHolidayInfo($policy, $nowTs);
        $isHolNow  = !empty($hol['is_now_in_holiday']);

        $rem24 = 86400 - $elapsed;
        $rem48 = 172800 - $elapsed;

        if ($isHolNow) {
            $phase = 'holiday_paused';
        } elseif ($elapsed >= 172800) {
            $phase = 'auto_cancel_due';
        } elseif ($isExt) {
            $phase = 'extended';
        } elseif ($elapsed >= 86400) {
            $phase = 'overdue_24h';
        } elseif ($rem24 <= 21600) {
            $phase = 'urgent_24h';
        } else {
            $phase = 'normal';
        }

        // Estimasi timestamp batas 48 jam (jika libur, tambah durasi sisa libur)
        $deadline48Ts = $nowTs + max(0, $rem48);
        if ($hol && $hol['end_ts'] > $nowTs && $hol['start_ts'] <= $deadline48Ts) {
            $deadline48Ts += ($hol['end_ts'] - max($nowTs, $hol['start_ts']));
        }

        return [
            'patokan_ts'        => $patokanTs,
            'elapsed_sec'       => $elapsed,
            'rem_24_sec'        => $rem24,
            'rem_48_sec'        => $rem48,
            'is_extended'       => $isExt,
            'extension'         => $isExt ? $ext : null,
            'holiday'           => $hol,
            'is_holiday_paused' => $isHolNow,
            'phase'             => $phase,
            'deadline_48_ts'    => $deadline48Ts,
        ];
    }
}

if (!function_exists('zcAutoCancelOverdueDiproses')) {
    /**
     * Membatalkan otomatis pesanan E-Commerce berstatus 'Diproses' (yang sudah dibayar / paid_at terisi)
     * apabila melewati batas maksimal proses 48 jam operasional (di luar jeda Mode Libur Toko).
     * Stok reserved langsung dipulihkan ke gudang, lalu pelanggan dapat mengisi rekening refund di Profil.
     */
    function zcAutoCancelOverdueDiproses(PDO $pdo): int {
        $policy = zcLoadSlaPolicy();
        $nowTs  = time();
        $hol    = zcGetHolidayInfo($policy, $nowTs);
        // Jangan pernah auto-cancel saat toko sedang dalam rentang Mode Libur aktif
        if (!empty($hol['is_now_in_holiday'])) {
            return 0;
        }

        try {
            $stmt = $pdo->query("
                SELECT id, no_invoice, paid_at, created_at
                FROM penjualan
                WHERE tipe_transaksi = 'ecommerce'
                  AND status_pesanan = 'Diproses'
                  AND request_batal = 0
                  AND paid_at IS NOT NULL
            ");
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (empty($rows)) {
                return 0;
            }

            $cancelledCount = 0;
            $policyChanged  = false;

            foreach ($rows as $row) {
                $patokanTs = strtotime($row['paid_at']);
                if (!$patokanTs) continue;
                $elapsed = zcCalcOperationalElapsedSec($patokanTs, $nowTs, $policy);
                if ($elapsed < 172800) {
                    continue;
                }

                $inv = (string) $row['no_invoice'];
                $wasExtended = !empty($policy['extensions'][$inv]);
                $alasanAuto = $wasExtended
                    ? 'Pesanan dibatalkan otomatis oleh sistem karena melewati batas perpanjangan waktu proses toko (48 jam). Silakan lengkapi rekening tujuan pengembalian dana (refund).'
                    : 'Pesanan dibatalkan otomatis oleh sistem karena tidak diproses toko melewati batas maksimal 48 jam. Silakan lengkapi rekening tujuan pengembalian dana (refund).';

                $weStarted = false;
                if (!$pdo->inTransaction()) {
                    $pdo->beginTransaction();
                    $weStarted = true;
                }
                try {
                    $ok = batalkanSatuPesananInternal(
                        $pdo,
                        (int) $row['id'],
                        $alasanAuto,
                        'Sistem (Batas Proses 48 Jam)'
                    );
                    if ($weStarted && $pdo->inTransaction()) {
                        $pdo->commit();
                    }
                    if ($ok) {
                        $cancelledCount++;
                        if (isset($policy['extensions'][$inv])) {
                            unset($policy['extensions'][$inv]);
                            $policyChanged = true;
                        }
                    }
                } catch (Throwable $e) {
                    if ($weStarted && $pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log("Gagal auto-cancel >48j #{$inv}: " . $e->getMessage());
                }
            }

            if ($policyChanged) {
                zcSaveSlaPolicy($policy);
            }
            return $cancelledCount;
        } catch (Throwable $e) {
            error_log('Error zcAutoCancelOverdueDiproses: ' . $e->getMessage());
            return 0;
        }
    }
}
