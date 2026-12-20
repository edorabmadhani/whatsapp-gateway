<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Warming nomor WhatsApp (anti-flag / anti-ban)
    |--------------------------------------------------------------------------
    | Nomor baru — atau nomor yang baru pulih dari pembatasan — TIDAK boleh
    | langsung blast volume penuh. WhatsApp akan menandainya sebagai spam
    | (logout 401 / ban). Warming = batas kirim harian PER NOMOR naik bertahap.
    |
    | Aktif per-nomor bila kolom `wa_devices.warmup_mulai` terisi. Kalau null,
    | nomor itu memakai kuota manual (`kuota_harian`, 0 = tanpa batas).
    |
    | Angka berbasis praktik cold outreach:
    |  - Nomor baru hari 1–14: ~10–20/hari maksimal.
    |  - ~50/hari adalah ambang aman praktis per nomor (bukan 100).
    |  - Untuk volume lebih besar → TAMBAH NOMOR, bukan naikkan satu nomor.
    */
    'warmup' => [
        'target' => 50,

        'jadwal' => [
            5, 5,           // hari 1–2   : pemanasan, sangat kecil
            10, 10,         // hari 3–4
            15, 15, 15,     // hari 5–7
            20, 20, 20,     // hari 8–10
            25, 25,         // hari 11–12
            30, 30,         // hari 13–14
            40, 40,         // hari 15–16
            45,             // hari 17
            50,             // hari 18+   : penuh
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Circuit breaker
    |--------------------------------------------------------------------------
    | Bila kirim GAGAL BERUNTUN sebanyak `ambang` tanpa ada yang sukses,
    | campaign di-pause otomatis. Mencegah "nomor logout diam-diam" membakar
    | seluruh daftar kontak berjam-jam tanpa ada yang sadar.
    */
    'circuit_breaker' => [
        'ambang' => (int) env('WA_CIRCUIT_AMBANG', 8),
    ],

    /*
    |--------------------------------------------------------------------------
    | Cara nomor dipakai: bergiliran atau serentak
    |--------------------------------------------------------------------------
    | `bergiliran` — SATU nomor bertugas sampai jatahnya habis, baru nomor
    | berikutnya mengambil alih. Pada satu saat hanya ada satu nomor yang
    | mengirim, jadi tidak ada perilaku serempak yang bisa dikaitkan antar-akun.
    | Kalau nomor yang bertugas kena masalah, hanya dia yang terpapar; sisanya
    | menganggur dan tidak ikut terseret.
    |
    | `serentak` — semua nomor jalan berbarengan (waktunya tetap disebar oleh
    | `sebar_fasa` di bawah). Lebih cepat, tapi seluruh armada terpapar
    | bersamaan.
    |
    | Bisa diubah dari halaman Pengaturan; nilai di sini hanya cadangan saat
    | belum pernah disetel.
    */
    'mode_kirim' => env('WA_MODE_KIRIM', 'bergiliran'),

    'bergiliran' => [
        // Berapa pesan yang dikerjakan satu nomor dalam satu giliran.
        // 0 = sampai kuota harian nomor itu habis ("1 nomor maksimal").
        'jatah' => (int) env('WA_JATAH_GILIRAN', 0),

        // Pengaman untuk nomor berkuota 0 (tanpa batas): tanpa ini giliran itu
        // tidak pernah berakhir dan nomor berikutnya tak pernah kebagian.
        'jatah_bila_tanpa_batas' => (int) env('WA_JATAH_TANPA_BATAS', 50),
    ],

    /*
    |--------------------------------------------------------------------------
    | Penyebaran fasa antar-nomor (anti logout serempak)
    |--------------------------------------------------------------------------
    | Nomor boleh jalan BERBARENGAN, tapi tidak boleh menembak pada detik yang
    | SAMA. Saat kampanye baru mulai, semua nomor belum punya jadwal sehingga
    | tanpa penyebaran mereka semua berangkat dari `now()` — puluhan akun dari
    | satu IP bergerak kompak, dan itu sidik jari otomasi yang paling kentara.
    |
    | Terbukti di lapangan 8 Agu 2026: kampanye 33 nomor mulai pukul 16:25:00,
    | dan dalam 38 detik WhatsApp menghapus 21 perangkat tertaut
    | (conflict/device_removed) — padahal tiap nomor baru mengirim rata-rata
    | 1,21 pesan. Yang memicu bukan volume, melainkan keserempakannya.
    |
    | `jarak_min_detik` = jarak minimal yang diusahakan antara dua nomor
    | BERBEDA saat berangkat pertama kali.
    */
    'sebar_fasa' => [
        'jarak_min_detik' => (int) env('WA_SEBAR_JARAK', 3),
    ],

    /*
    |--------------------------------------------------------------------------
    | Laju pengecekan nomor (validasi kontak)
    |--------------------------------------------------------------------------
    | Gerbang MPWA membatasi 60 permintaan/menit PER IP untuk SELURUH
    | endpoint-nya — pengecekan, pengiriman, sinkron status, semuanya berbagi
    | jatah yang sama.
    |
    | Versi pertama menembak 25 pengecekan beruntun lalu jeda 5 detik: sekitar
    | 90–150 permintaan/menit. Jatahnya jebol, semua balasan jadi error, satu
    | putaran penuh dianggap "tanpa kemajuan", dan seluruh validasi berhenti
    | sendiri di tengah jalan. Dari 475 kontak hanya ~226 yang sempat dicek.
    |
    | Angka di bawah menghasilkan 10 pengecekan tiap 20 detik = 30/menit,
    | menyisakan separuh jatah untuk pengiriman kampanye yang sedang berjalan.
    */
    'validasi' => [
        'ukuran_batch' => (int) env('WA_VALIDASI_BATCH', 10),
        'jeda_detik' => (int) env('WA_VALIDASI_JEDA', 20),

        // Berapa putaran beruntun tanpa hasil sebelum menyerah. Satu putaran
        // gagal itu WAJAR (gerbang sibuk sesaat) dan tidak boleh menghentikan
        // pekerjaan yang tinggal separuh jalan.
        'maks_putaran_kosong' => (int) env('WA_VALIDASI_MAKS_KOSONG', 5),
    ],

    /*
    |--------------------------------------------------------------------------
    | Fitur yang sedang dimatikan sementara
    |--------------------------------------------------------------------------
    | Satu saklar mengatur tombol DI ANTARMUKA sekaligus penjaga DI RUTE.
    | Kalau hanya tombolnya yang disembunyikan, URL-nya masih bisa dipanggil
    | langsung — dan untuk aksi yang menghapus berkas asli, itu bukan risiko
    | yang pantas diambil.
    |
    | Hidupkan lagi cukup dengan menyetel WA_IZIN_HAPUS_KONTAK=true di .env,
    | tanpa mengubah kode.
    */
    'izin' => [
        // Dimatikan atas permintaan (7 Agu 2026): menghapus daftar kontak ikut
        // membuang berkas unggahan aslinya, dan itu tidak bisa dibatalkan.
        'hapus_daftar_kontak' => filter_var(env('WA_IZIN_HAPUS_KONTAK', false), FILTER_VALIDATE_BOOL),
    ],

    /*
    |--------------------------------------------------------------------------
    | Gerbang (proses Node/Baileys di gateway/)
    |--------------------------------------------------------------------------
    |
    | 'credentials_path' WAJIB menunjuk folder yang sama persis dengan yang
    | dipakai proses Node. Nilainya dibaca dua sisi: di sini, dan di
    | gateway/server/lib/paths.js lewat env WA_CREDENTIALS_PATH yang sama.
    |
    | JANGAN pernah menulis base_path('credentials/...') langsung di controller.
    | Sebelum gerbang pindah ke gateway/, sisi PHP MPWA melakukan persis itu
    | sementara sisi Node memakai path relatif terhadap cwd-nya. Selama kedua
    | proses kebetulan berjalan dari akar yang sama, keduanya menunjuk tempat
    | yang sama — kesepakatan yang tidak pernah ditulis di mana pun. Begitu
    | gerbang pindah subdirektori, kesepakatan itu putus tanpa satu pun error:
    | "Hapus device" melaporkan sukses tanpa menghapus apa pun, dan gerbang
    | tidak menemukan sesi lama sehingga SEMUA nomor minta scan ulang.
    |
    | Folder ini berisi sesi WhatsApp yang sesungguhnya (produksi: 93 MB untuk
    | 37 nomor, ribuan berkas kecil per nomor karena Baileys menyimpan pre-key
    | dan sesi sebagai berkas terpisah). Kehilangannya = semua nomor scan ulang.
    */
    /*
     | Jeda minimal antar-kirim satu nomor untuk jalur API, dalam detik.
     |
     | Bisa ditimpa lewat Pengaturan (kunci `jeda_api`). Nol mematikannya.
     */
    'jeda_api' => (int) env('WA_JEDA_API', 5),

    'gerbang' => [
        'credentials_path' => env('WA_CREDENTIALS_PATH', base_path('credentials')),

        /*
        | MODE LANGSUNG (DANWA).
        |
        | Bila true, MpwaClient bicara LANGSUNG ke endpoint /backend-* milik
        | proses Node, dan pertanyaan yang murni soal data dijawab dari tabel
        | `wa_devices` sendiri. Aplikasi PHP MPWA tidak lagi berada di jalur.
        |
        | Bakunya FALSE supaya repo ini tetap bisa dipasang ke produksi lama
        | yang masih memakai gerbang MPWA eksternal sebagai perantara. Nyalakan saat
        | cutover ke DANWA.
        */
        'langsung' => filter_var(env('WA_GERBANG_LANGSUNG', false), FILTER_VALIDATE_BOOL),

        // URL proses Node. Di DANWA gerbang sehost dengan aplikasi, jadi
        // bakunya localhost — tidak perlu melintas internet publik.
        'url' => env('WA_GERBANG_URL', 'http://127.0.0.1:13715'),

        // Rahasia untuk header X-Gerbang-Secret. Kosong = penjagaan mati di
        // sisi gerbang; lihat gateway/server.js.
        'secret' => env('WA_BACKEND_SECRET', ''),

        // Rahasia untuk token socket.io (HMAC). Kosong = penjagaan socket mati
        // (gerbang meloloskan semua handshake, perilaku lama). Dibaca DUA sisi
        // dari .env yang sama: gerbang (auth.js) menegakkan, PHP
        // (GerbangTokenController) menerbitkan token yang ditandatanganinya.
        'socket_secret' => env('WA_SOCKET_SECRET', ''),

        // Gerbang MEWAJIBKAN field `image` pada pesan tombol & daftar walau
        // tidak menampilkannya. Kosong = pakai placeholder publik, artinya
        // server gerbang harus punya akses internet dan setiap pesan tombol
        // membawa gambar putih 600x400 di atasnya. Isi dengan URL milik sendiri
        // untuk melepas ketergantungan itu.
        'gambar_header' => env('WA_GERBANG_GAMBAR_HEADER', ''),

        // Host yang boleh dipakai sebagai URL media WALAU alamatnya privat.
        //
        // Host APP_URL sudah otomatis ikut — daftar ini untuk tambahannya, mis.
        // penyimpanan objek di jaringan dalam. Kosongkan kalau tidak ada.
        // Isi dengan nama host saja, tanpa skema: "media.internal,10.0.0.9".
        // Resolusi DNS saat memeriksa URL media. Dimatikan di lingkungan tes
        // (lihat phpunit.xml): domain fiktif di sana membayar timeout penuh.
        // JANGAN dimatikan di produksi — tanpa ini, nama yang menunjuk alamat
        // privat lolos begitu saja.
        'resolusi_dns' => filter_var(env('WA_RESOLUSI_DNS', true), FILTER_VALIDATE_BOOL),

        'host_media_diizinkan' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('WA_HOST_MEDIA_DIIZINKAN', '')),
        ))),
    ],

];
