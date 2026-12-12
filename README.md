# Sistem Informasi Inventori Omnichannel ZenCare Medical

Aplikasi web **PHP Native (PDO MySQL)** dan **Tailwind CSS** untuk pengelolaan inventori alat kesehatan & obat secara **omnichannel** (terintegrasi antara **POS Kasir**, **E-Commerce Pelanggan**, dan **Back-Office Gudang**).

---

## Fitur Utama

- **Omnichannel Inventory (Single Source of Truth):** Sinkronisasi stok real-time antara kasir fisik (`pos/pos.php`) dan toko online (`ecommerce/`).
- **Manajemen Logistik Medis:** Pelacakan **Batch & Expired Date (FEFO)** untuk obat, serta **Serial Number (SN)** untuk alat kesehatan.
- **Konversi Satuan Multi-UOM:** Pecah satuan (misal Box ke Strip/Pcs) dengan pencatatan histori konversi dan kartu stok otomatis.
- **Stok Opname Berbasis Freeze (HTTP 423):** Pembekuan transaksi sementara saat penghitungan fisik (*blind count*), verifikasi selisih, dan cetak Berita Acara.
- **Integrasi Pembayaran Midtrans Snap (Sandbox):** Mendukung QRIS, GoPay, ShopeePay, Virtual Account, dll. untuk POS Kasir maupun E-Commerce.
- **Integrasi Ongkos Kirim RajaOngkir (Komerce API):** Estimasi tarif pengiriman kurir secara dinamis dengan caching lokal.
- **Role-Based Access Control (RBAC):** `superadmin`, `admin`, `kasir`, dan `pelanggan`.

---

## Persyaratan Sistem

- **XAMPP** (Apache + MySQL/MariaDB + PHP 8.x dengan ekstensi `pdo_mysql` & `curl` aktif)
- Browser modern (Chrome / Edge / Firefox)

---

## Cara Instalasi (Lokal XAMPP)

1. **Letakkan folder project di `htdocs`:**
   Clone atau ekstrak folder repository ini ke dalam `C:\xampp\htdocs\` (nama folder bebas, `BASE_URL` dideteksi otomatis; contoh `inventory_zencare_clean` atau `inventory_zencare`):
   ```text
   C:\xampp\htdocs\inventory_zencare_clean
   ```

2. **Import Database Terbaru:**
   - Buka **phpMyAdmin** (`http://localhost/phpmyadmin`).
   - Klik menu **Import**, lalu pilih file:
     ```text
     database/db_inventory.sql
     ```
   - File tersebut otomatis membuat database `db_inventory` beserta 20 tabel dan data contoh (*seed data*).

3. **Konfigurasi Environment (`.env`):**
   - Salin file `.env.example` menjadi `.env` di folder root project.
   - Isi kredensial database dan API key Anda:
     ```env
     DB_HOST=localhost
     DB_NAME=db_inventory
     DB_USER=root
     DB_PASS=""

     MIDTRANS_SERVER_KEY=SB-Mid-server-ISI_SERVER_KEY_SANDBOX_ANDA
     MIDTRANS_CLIENT_KEY=SB-Mid-client-ISI_CLIENT_KEY_SANDBOX_ANDA

     KOMERCE_API_KEY=ISI_API_KEY_RAJAONGKIR_ANDA
     ```
   - Alternatifnya, SuperAdmin juga bisa mengisi/mengaktifkan API key langsung dari UI melalui menu **Pengaturan API System** (`admin/pengaturan_api.php`).

4. **Jalankan di Browser** *(sesuaikan nama folder jika berbeda)*:
   - **Back-Office / Staff Login:** `http://localhost/inventory_zencare_clean/login.php`
   - **Toko Online (E-Commerce):** `http://localhost/inventory_zencare_clean/ecommerce/index.php`

---

## Akun Demo Default

Semua akun contoh pada `database/db_inventory.sql` menggunakan password: **`123456`**

| Role | Username | Halaman Login |
| :--- | :--- | :--- |
| SuperAdmin | `superadmin` | `/login.php` |
| Admin Toko | `admin_toko` | `/login.php` |
| Kasir (POS) | `kasir_toko` | `/login.php` |
| Pelanggan | `pelanggan1` / `pelanggan2` / `pelanggan3` | `/login_customer.php` |

---

## Panduan Referensi Integrasi Midtrans API (Sandbox / QRIS & Snap)

Bagian ini merangkum struktur implementasi **Midtrans Snap API (Native PHP cURL tanpa SDK tambahan)** yang digunakan pada sistem ini, sehingga mudah dipelajari atau diadaptasi:

### 1. Mendapatkan Kunci Sandbox Midtrans
1. Daftar / login di [Midtrans Dashboard](https://dashboard.sandbox.midtrans.com/) dan pastikan switch di pojok kiri atas berada pada mode **Sandbox** (bukan Production).
2. Buka menu **Settings → Access Keys**.
3. Salin **Client Key** (`SB-Mid-client-...`) dan **Server Key** (`SB-Mid-server-...`) lalu masukkan ke file `.env` (atau menu `admin/pengaturan_api.php`).

### 2. Peta File Integrasi Midtrans
| File | Peran dalam Alur Midtrans |
| :--- | :--- |
| `config/config.php` | Membaca `MIDTRANS_SERVER_KEY`, `MIDTRANS_CLIENT_KEY`, mode Sandbox/Production, serta URL `MIDTRANS_SNAP_URL` (`snap.js`) dan `MIDTRANS_API_URL`. |
| `admin/pengaturan_api.php` | Panel SuperAdmin untuk ON/OFF Midtrans dan menyimpan Server/Client Key ke `config/api_keys.php`. |
| `api/pos_snap_token.php` | Endpoint backend (**POS Kasir**) yang mengirim payload transaksi (`order_id`, `gross_amount`, `item_details`, `enabled_payments: ['qris', 'gopay', 'shopeepay']`, `expiry`) ke `POST /snap/v1/transactions` menggunakan Basic Auth (`base64_encode(SERVER_KEY . ':')`) untuk memperoleh `snap_token`. |
| `api/checkout.php` | Endpoint backend (**E-Commerce**) yang menyimpan pesanan ke database sekaligus meminta `snap_token` ke `POST /snap/v1/transactions`. |
| `pos/pos.php` & `ecommerce/zencare_checkout.php` | Frontend yang memuat `<script src="<?= MIDTRANS_SNAP_URL ?>" data-client-key="<?= MIDTRANS_CLIENT_KEY ?>"></script>` dan memanggil `window.snap.pay(token, { onSuccess, onPending, onError, onClose })`. |
| `api/sync_payment.php` | Endpoint **polling status transaksi** (`GET /v2/{order_id}/status`) — **sangat penting di `localhost`**, karena Webhook dari server Midtrans tidak bisa menjangkau `localhost` tanpa tunneling (ngrok). |
| `api/webhook.php` | Endpoint **HTTP Notification / Webhook** resmi untuk server publik (memverifikasi `signature_key` menggunakan `hash('sha512', order_id . status_code . gross_amount . MIDTRANS_SERVER_KEY)` sebelum mengubah status pesanan). |

### 3. Cara Menguji Pembayaran QRIS di Mode Sandbox
1. Lakukan checkout di **POS** (`pos/pos.php`) atau **E-Commerce** (`ecommerce/zencare_checkout.php`) hingga popup **Midtrans Snap** muncul, lalu pilih **QRIS / GoPay**.
2. Pada popup Snap Sandbox, salin **URL gambar QR** (klik kanan QR → *Copy image address*) atau gunakan ID transaksi.
3. Buka [Midtrans Sandbox Payment Simulator](https://simulator.sandbox.midtrans.com/), pilih metode **QRIS** (atau metode yang sesuai), tempel URL QR lalu klik **Scan QR → Pay**.
4. Status pembayaran akan berubah menjadi `settlement` dan otomatis tersinkronisasi melalui `api/sync_payment.php`.

---

## Struktur Direktori

```text
inventory_zencare/
├── admin/          # Master data, pesanan omnichannel, pengaturan API & web
├── api/            # Endpoint AJAX, Midtrans Snap/Webhook/Sync, RajaOngkir, BPOM
├── assets/         # CSS, JS lokal, dan gambar produk
├── cache/          # Cache wilayah (provinsi & kota)
├── config/         # Konfigurasi DB, env loader, auth, layout, helper SLA/notif
├── database/       # Dump SQL terbaru (db_inventory.sql)
├── ecommerce/      # Halaman storefront, katalog, keranjang, checkout, profil
├── gambar/         # Logo aplikasi
├── inventori/      # Penerimaan stok, konversi UOM, stok opname, logistik medis
├── laporan/        # Laporan penjualan, kartu stok, FEFO, nilai persediaan
├── pos/            # Antarmuka kasir POS & cetak invoice
├── template/       # Template CSV impor produk
├── uploads/        # Direktori unggahan runtime (.gitkeep)
├── .env.example    # Contoh konfigurasi environment
└── .gitignore      # Daftar file/folder yang dikecualikan dari Git
```
