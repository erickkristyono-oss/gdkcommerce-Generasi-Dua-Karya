<?php
/**
 * GDK Commerce — Konfigurasi
 * -----------------------------------------------------------
 * 1. Salin file ini menjadi `config.php` (folder yang sama), ATAU — lebih aman —
 *    simpan sebagai `gdk-config.php` DI LUAR public_html
 *    (mis. /home/u123456789/domains/domainanda.com/gdk-config.php).
 *    Backend otomatis mencari file di luar public_html terlebih dahulu.
 * 2. Isi kredensial database dari hPanel → Databases → MySQL Databases.
 * 3. JANGAN pernah membagikan file ini.
 */
return [
    'app' => [
        'env'       => 'development',            // 'development' | 'production'
        'url'       => 'https://domainanda.com', // tanpa garis miring di akhir
        'timezone'  => 'Asia/Jakarta',
        'name'      => 'GDK Commerce',
        // Kunci enkripsi (untuk secret 2FA). WAJIB diisi di produksi, 64 karakter acak.
        // Buat dengan: php -r "echo bin2hex(random_bytes(32));"
        // JANGAN diganti setelah ada pengguna yang mengaktifkan 2FA (secret lama tidak bisa dibaca).
        'key'       => '',
    ],

    'security' => [
        'admin_2fa' => true, // wajibkan verifikasi dua langkah untuk semua admin
    ],

    'wallet' => [
        'enabled'        => true, // Saldo GDK bisa dipakai sebagai metode pembayaran
        'auto_refund'    => true, // pesanan gagal → dana otomatis kembali ke Saldo GDK
        'max_retry'      => 3,    // batas kirim ulang pesanan gagal oleh admin
    ],

    'db' => [
        'host'     => 'localhost',
        'port'     => 3306,
        'name'     => 'u123456789_gdk',
        'user'     => 'u123456789_gdk',
        'pass'     => 'GANTI_PASSWORD_DATABASE',
        'charset'  => 'utf8mb4',
    ],

    'session' => [
        'name'     => 'gdk_sid',
        'lifetime' => 60 * 60 * 24 * 7, // 7 hari
    ],

    /* -------------------------------------------------------
     * Supplier PPOB
     *  - 'mock'      : simulasi lokal, tanpa akun supplier (untuk uji coba)
     *  - 'digiflazz' : transaksi asli via Digiflazz (https://digiflazz.com)
     * ----------------------------------------------------- */
    'supplier' => [
        'driver' => 'mock',

        'digiflazz' => [
            'username'       => 'USERNAME_DIGIFLAZZ',
            'api_key'        => 'API_KEY_PRODUCTION_ATAU_DEVELOPMENT',
            'webhook_secret' => 'SECRET_WEBHOOK_DARI_DASHBOARD_DIGIFLAZZ',
            // true = mode testing Digiflazz (pakai API key Development & SKU uji coba)
            'testing'        => true,
            'base_url'       => 'https://api.digiflazz.com/v1',
            'timeout'        => 40,
        ],

        // Margin harga jual otomatis saat sync price list (prabayar)
        'markup' => [
            'flat'    => 1000, // tambahan Rp per transaksi
            'percent' => 0,    // tambahan persen dari harga modal (mis. 2 = 2%)
            'round'   => 100,  // pembulatan ke atas ke kelipatan ini
        ],
        // Margin tagihan pascabayar diatur per brand: kolom brands.admin_fee
    ],

    /* -------------------------------------------------------
     * Payment Gateway
     *  - 'dummy'     : simulasi (tombol "Simulasikan Pembayaran" di halaman bayar)
     *  - 'ifortepay' : iFortepay / MC Payment — Payment Page (semua channel)
     * ----------------------------------------------------- */
    'payment' => [
        'driver'          => 'dummy',
        'expiry_minutes'  => 60,
        // true = SEMUA metode gateway tetap tampil, tapi saat klik bayar muncul popup "Sedang Dalam Perbaikan" (Saldo GDK tetap jalan).
        // Untuk satu metode saja: tambahkan 'maintenance' => true di baris metodenya.
        'maintenance'     => false,
        'callback_secret' => 'GANTI_DENGAN_STRING_ACAK_PANJANG', // khusus driver dummy

        // Kredensial iFortepay V2 — diminta ke tim MRO iFortepay.
        // URL callback otomatis: {app.url}/api/payment/callback.php (dikirim di setiap tagihan).
        'ifortepay' => [
            'environment'       => 'staging',   // 'staging' (api-stage.ifortepay.id) | 'production' (api.ifortepay.id)
            'merchant_id'       => 'GANTI_MERCHANT_ID',
            'secret_unbound_id' => 'GANTI_SECRET_UNBOUND_ID',
            'hash_key'          => 'GANTI_HASH_KEY',
            'sub_merchant_id'   => '',          // isi hanya bila akun Anda sub-merchant
            // 'contact_us'     => ['phone' => '+62812xxxx', 'email' => 'cs@domainanda.com'], // ditampilkan di halaman bayar
        ],

        // Metode pembayaran yang ditampilkan. fee: angka >= 1 = Rupiah, < 1 = persen (0.007 = 0,7%)
        //  - channels : (iFortepay) channel yang dibuka di halaman bayar iFortepay untuk metode ini.
        //               CARD, VA, QRIS, OVO, DANA, SHOPEEPAY, LINKAJA, VIRGO, OCTOCLICKS, QR_ONLINE/QR_OFFLINE.
        //               VA & CARD wajib 'acq' (bank) — nilainya dari MRO iFortepay sesuai bank yang aktif di akun Anda.
        //  - min      : total minimal (iFortepay: Rp 15.000 untuk semua channel)
        //  - prefix   : (dummy) awalan nomor VA palsu
        // Sesuaikan fee dengan MDR di kontrak iFortepay Anda.
        'methods' => [
            // Channel terdaftar untuk merchant (gdk1_gdk40): QRIS, DANA, VA BRI/BNI/Mandiri/Permata/CIMB/BNC.
            // Kode 'acq' BRI & PERMATA dari dokumentasi; bank lain konfirmasi ke MRO iFortepay.
            ['id' => 'qris',       'name' => 'QRIS',          'kind' => 'qris',    'color' => '#111827', 'fee' => 0.007, 'min' => 15000,
             'channels' => [['channel' => 'QRIS']]],
            ['id' => 'va-bri',     'name' => 'VA BRI',        'kind' => 'va',      'color' => '#00529c', 'fee' => 4000,  'min' => 15000, 'prefix' => '26215',
             'channels' => [['channel' => 'VA', 'acq' => 'BRI']]],
            ['id' => 'va-bni',     'name' => 'VA BNI',        'kind' => 'va',      'color' => '#f15a22', 'fee' => 4000,  'min' => 15000, 'prefix' => '98808',
             'channels' => [['channel' => 'VA', 'acq' => 'BNI']]],
            ['id' => 'va-mandiri', 'name' => 'VA Mandiri',    'kind' => 'va',      'color' => '#003d79', 'fee' => 4000,  'min' => 15000, 'prefix' => '89508',
             'channels' => [['channel' => 'VA', 'acq' => 'MANDIRI']]],
            ['id' => 'va-permata', 'name' => 'VA Permata',    'kind' => 'va',      'color' => '#e2231a', 'fee' => 4000,  'min' => 15000, 'prefix' => '88908',
             'channels' => [['channel' => 'VA', 'acq' => 'PERMATA']]],
            ['id' => 'va-cimb',    'name' => 'VA CIMB Niaga', 'kind' => 'va',      'color' => '#7a0019', 'fee' => 4000,  'min' => 15000, 'prefix' => '85908',
             'channels' => [['channel' => 'VA', 'acq' => 'CIMB']]],
            ['id' => 'va-bnc',     'name' => 'VA BNC',        'kind' => 'va',      'color' => '#f7a400', 'fee' => 4000,  'min' => 15000, 'prefix' => '90108',
             'channels' => [['channel' => 'VA', 'acq' => 'BNC']]],
            ['id' => 'dana',       'name' => 'DANA',          'kind' => 'ewallet', 'color' => '#118eea', 'fee' => 0.015, 'min' => 15000,
             'channels' => [['channel' => 'DANA']]],
            // Semua channel di satu halaman — pelanggan memilih sendiri di halaman iFortepay.
            // Fee dibebankan rata (pakai fee channel termahal agar tidak rugi).
            ['id' => 'ifp-all',    'name' => 'Semua Metode',  'kind' => 'ewallet', 'color' => '#0084ff', 'fee' => 0.017, 'min' => 15000,
             'channels' => [
                 ['channel' => 'QRIS'], ['channel' => 'DANA'],
                 ['channel' => 'VA', 'acq' => 'BRI'], ['channel' => 'VA', 'acq' => 'BNI'], ['channel' => 'VA', 'acq' => 'MANDIRI'],
                 ['channel' => 'VA', 'acq' => 'PERMATA'], ['channel' => 'VA', 'acq' => 'CIMB'], ['channel' => 'VA', 'acq' => 'BNC'],
             ]],
        ],
    ],

    'digital' => [
        // Folder file produk digital (privat). Disarankan DI LUAR public_html, mis. '/home/u123456789/gdk-files'.
        // Default: folder storage/digital di dalam website (dilindungi .htaccess).
        // 'storage' => '/home/u123456789/gdk-files',
    ],

    /* -------------------------------------------------------
     * Program Agen
     *  - Pengguna mengajukan dari halaman Akun, admin menyetujui di Panel Admin → Agen.
     *  - Agen melihat harga agen dan bisa deposit Saldo GDK.
     *  Bagian ini opsional: bila tidak ada, nilai di bawah ini dipakai sebagai default.
     * ----------------------------------------------------- */
    'agent' => [
        'enabled'     => true,
        // Harga agen otomatis (bila harga agen produk tidak diisi manual di Panel Admin):
        //   modal + margin_share % dari laba harga umum, dibulatkan ke atas kelipatan 'round'.
        //   Contoh 50: modal 10.000, harga umum 11.000 → harga agen 10.500.
        // Selalu di antara harga modal dan harga jual umum.
        'margin_share' => 50,
        'round'        => 50,
        'deposit_min' => 10000,
        'deposit_max' => 10000000,
    ],

    'limits' => [
        'max_unpaid_orders' => 5,   // per pengguna
        'login_attempts'    => 5,   // per 15 menit
        'register_per_hour' => 5,   // per IP
    ],

    // Token rahasia untuk menjalankan cron lewat URL (jika hosting tidak mendukung cron CLI).
    // Kosongkan untuk menonaktifkan akses cron lewat web.
    'cron_token' => '',
];
