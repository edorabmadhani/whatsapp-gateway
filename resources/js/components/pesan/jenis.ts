/**
 * Bentuk isi pesan yang dipakai bersama halaman Kampanye dan Inbox.
 *
 * MUATAN YANG DIHASILKAN DI SINI DIBACA MpwaClient, jadi nama kuncinya bukan
 * selera: `muatanUntukKirim()` sengaja menghasilkan persis bentuk yang sudah
 * dimengerti `kirimTombol()` (`teks`/`tipe`/`url`/`kode`/`nomor`) dan
 * `kirimDaftar()` (`bagian` → `judul`/`baris` → `judul`/`keterangan`). Kalau
 * kuncinya diganti di sini, controller harus menerjemahkan — dan penerjemah
 * itulah tempat kegagalan senyap "field dikirim kosong" biasanya lahir.
 *
 * Nilai `jenis` sama persis dengan konstanta `WaSendLog::TIPE_*`, dan
 * `TipeMedia` sama dengan `MpwaClient::TIPE_MEDIA` — dua daftar yang memang
 * harus bertemu di tengah.
 */

export type JenisPesan = 'teks' | 'media' | 'stiker' | 'lokasi' | 'vcard' | 'polling' | 'tombol' | 'daftar' | 'produk' | 'saluran';

export type TipeMedia = 'image' | 'video' | 'audio' | 'document';

/** Nama Indonesia; MpwaClient::TIPE_TOMBOL menerima ini maupun padanan Inggrisnya. */
export type TipeTombol = 'balas' | 'tautan' | 'salin' | 'telepon';

/** Kategori unggahan; harus sama dengan kunci di MediaController::KATEGORI. */
export type KategoriUnggah = 'gambar' | 'stiker' | 'video' | 'audio' | 'dokumen';

/** Batas pilihan satu polling di WhatsApp; cerminan MpwaClient::MAKS_PILIHAN_POLLING. */
export const MAKS_PILIHAN_POLLING = 12;

/**
 * Nilai yang boleh masuk ke muatan pesan.
 *
 * Ditulis sendiri, bukan memakai `FormDataConvertible` milik Inertia: berkas
 * ini dipakai juga oleh kode yang tidak mengirim form (pratinjau, ringkasan),
 * dan menariknya ke tipe milik satu pustaka membuat semuanya ikut bergantung
 * pada pustaka itu. Bentuknya sengaja dibuat cocok supaya tetap bisa dikirim
 * lewat useForm tanpa cast.
 */
export type NilaiMuatan = string | number | boolean | null | NilaiMuatan[] | { [kunci: string]: NilaiMuatan };

export type MuatanPesan = { [kunci: string]: NilaiMuatan } | null;

export interface TombolItem {
    tipe: TipeTombol;
    teks: string;
    /**
     * Isi tambahan sesuai tipe: URL, kode salin, atau nomor telepon.
     *
     * Satu kolom untuk tiga hal karena hanya satu yang berlaku pada satu
     * waktu; pemetaannya ke nama kunci yang benar terjadi saat dikirim.
     */
    nilai: string;
}

export interface BarisDaftar {
    judul: string;
    keterangan: string;
}

export interface BagianDaftar {
    judul: string;
    baris: BarisDaftar[];
}

/**
 * Semua sub-objek selalu ada di state, bukan hanya yang sedang dipilih.
 * Tujuannya supaya pengguna yang berpindah jenis untuk mengintip lalu kembali
 * tidak kehilangan apa yang sudah diketiknya. Yang dikirim ke server tetap
 * hanya bagian yang terpakai — lihat `muatanUntukKirim()`.
 */
export interface IsiPesan {
    jenis: JenisPesan;

    /** Teks utama: isi pesan, caption media, badan pesan tombol/daftar. */
    teks: string;

    media: { tipe: TipeMedia; url: string };

    stiker: { url: string };

    /** Disimpan sebagai teks supaya "-" dan "." sempat diketik tanpa dipaksa jadi angka. */
    lokasi: { latitude: string; longitude: string; nama: string };

    vcard: { nama: string; telepon: string };

    polling: { pertanyaan: string; pilihan: string[]; boleh_banyak: boolean };

    tombol: { gambar: string; footer: string; tombol: TombolItem[] };

    daftar: { gambar: string; footer: string; label_tombol: string; bagian: BagianDaftar[] };

    /** Kartu produk (P2, Inbox saja — kampanye tidak menawarkannya). */
    produk: {
        id_produk: string;
        nomor_toko: string;
        judul: string;
        perusahaan: string;
        deskripsi: string;
        harga: string;
        harga_coret: string;
        mata_uang: string;
        gambar: string;
    };

    /** Teks ke Saluran WhatsApp (P2, Inbox saja): tujuan = id saluran. */
    saluran: { saluran: string };
}

export const JENIS_PESAN: { nilai: JenisPesan; label: string; ikon: string; keterangan: string }[] = [
    { nilai: 'teks', label: 'Teks', ikon: 'Type', keterangan: 'Pesan biasa' },
    { nilai: 'media', label: 'Media', ikon: 'Image', keterangan: 'Gambar, video, audio, dokumen' },
    { nilai: 'stiker', label: 'Stiker', ikon: 'Sticker', keterangan: 'Gambar .webp' },
    { nilai: 'lokasi', label: 'Lokasi', ikon: 'MapPin', keterangan: 'Titik peta' },
    { nilai: 'vcard', label: 'Kontak', ikon: 'Contact', keterangan: 'Kartu nama' },
    { nilai: 'polling', label: 'Polling', ikon: 'BarChart3', keterangan: 'Pertanyaan berpilihan' },
    { nilai: 'tombol', label: 'Tombol', ikon: 'MousePointerClick', keterangan: 'Pesan dengan tombol' },
    { nilai: 'daftar', label: 'Daftar', ikon: 'List', keterangan: 'Menu bertingkat' },
    { nilai: 'produk', label: 'Produk', ikon: 'ShoppingBag', keterangan: 'Kartu produk katalog' },
    { nilai: 'saluran', label: 'Saluran', ikon: 'Radio', keterangan: 'Teks ke Saluran WA (eksperimental)' },
];

export const LABEL_TIPE_MEDIA: Record<TipeMedia, string> = {
    image: 'Gambar',
    video: 'Video',
    audio: 'Audio (pesan suara)',
    document: 'Dokumen',
};

export const LABEL_TIPE_TOMBOL: Record<TipeTombol, string> = {
    balas: 'Balas cepat',
    tautan: 'Buka tautan',
    salin: 'Salin kode',
    telepon: 'Telepon',
};

/** Kategori unggahan yang cocok untuk tiap tipe media. */
export const KATEGORI_UNTUK_MEDIA: Record<TipeMedia, KategoriUnggah> = {
    image: 'gambar',
    video: 'video',
    audio: 'audio',
    document: 'dokumen',
};

/**
 * Batas ukuran unggahan, dalam MB.
 *
 * SALINAN — yang berlaku sesungguhnya ada di MediaController::KATEGORI. Ditaruh
 * di sini hanya supaya penolakan terjadi sebelum berkas 16 MB dikirim ke server
 * lewat jaringan seluler. Kalau keduanya berbeda, yang menang tetap server.
 */
export const MAKS_MB: Record<KategoriUnggah, number> = {
    gambar: 5,
    stiker: 2,
    video: 16,
    audio: 16,
    dokumen: 10,
};

export function isiKosong(jenis: JenisPesan = 'teks'): IsiPesan {
    return {
        jenis,
        teks: '',
        media: { tipe: 'image', url: '' },
        stiker: { url: '' },
        lokasi: { latitude: '', longitude: '', nama: '' },
        vcard: { nama: '', telepon: '' },
        polling: { pertanyaan: '', pilihan: ['', ''], boleh_banyak: false },
        tombol: { gambar: '', footer: '', tombol: [{ tipe: 'balas', teks: '', nilai: '' }] },
        daftar: {
            gambar: '',
            footer: '',
            label_tombol: '',
            bagian: [{ judul: '', baris: [{ judul: '', keterangan: '' }] }],
        },
        produk: {
            id_produk: '',
            nomor_toko: '',
            judul: '',
            perusahaan: '',
            deskripsi: '',
            harga: '',
            harga_coret: '',
            mata_uang: 'IDR',
            gambar: '',
        },
        saluran: { saluran: '' },
    };
}

/** Jenis yang teks utamanya benar-benar dikirim ke penerima. */
export function punyaTeks(jenis: JenisPesan): boolean {
    return jenis === 'teks' || jenis === 'media' || jenis === 'tombol' || jenis === 'daftar' || jenis === 'saluran';
}

/**
 * Jenis yang footernya BENAR-BENAR terkirim.
 *
 * Hanya teks. `/backend-send-media` tidak menerima field footer sama sekali,
 * jadi kolom footer yang tampil untuk jenis Media adalah janji kosong: isinya
 * tersimpan di database, muncul lagi saat draf dibuka, tapi tidak pernah sampai
 * ke penerima mana pun.
 *
 * Tombol dan Daftar punya footernya sendiri di dalam panel jenis, bukan di
 * kolom ini — dan footer panel itulah yang menang di mesin kirim.
 */
export function footerTerkirim(jenis: JenisPesan): boolean {
    return jenis === 'teks';
}

/**
 * Jenis yang isi teksnya dilewatkan `randomizeText` di gerbang — hanya di
 * situlah spintax `{a|b}` dan penanda `{nama}` berlaku. Untuk jenis lain kurung
 * kurawal terkirim apa adanya, jadi pratinjau spintax tidak boleh ditawarkan.
 */
export function mendukungSpintax(jenis: JenisPesan): boolean {
    return jenis === 'teks' || jenis === 'media';
}

/**
 * Alasan kenapa isi ini belum boleh dikirim, atau `null` kalau sudah beres.
 *
 * Sebagian aturan di sini terlihat berlebihan sampai tahu asalnya — semuanya
 * menutup jebakan gerbang yang gagalnya TIDAK informatif (lihat komentar per
 * cabang). MpwaClient memvalidasi ulang dengan aturan yang sama; yang ini demi
 * pesan yang muncul sebelum tombol Kirim ditekan.
 */
export function periksaIsi(isi: IsiPesan): string | null {
    switch (isi.jenis) {
        case 'teks':
            // Gerbang menolak text kosong DAN text "0" karena penjaganya
            // memakai truthiness (`if (token && number && text)`), jadi
            // keduanya sama-sama dihentikan di sini.
            if (isi.teks.trim() === '' || isi.teks.trim() === '0') {
                return 'Isi pesan tidak boleh kosong.';
            }
            return null;

        case 'media':
            if (isi.media.url.trim() === '') return 'Unggah berkasnya dulu, atau tempel URL-nya.';
            if (!urlSah(isi.media.url)) return 'URL media harus diawali http:// atau https://.';
            return null;

        case 'stiker':
            if (isi.stiker.url.trim() === '') return 'Unggah stikernya dulu, atau tempel URL-nya.';
            // Path berkas lokal DITOLAK, dan itu keputusan keamanan: gerbang
            // membaca apa pun yang bukan http(s) lewat fs.readFile, jadi
            // meneruskannya berarti membiarkan orang menyuruh gerbang membaca
            // berkas mana pun di servernya.
            if (!urlSah(isi.stiker.url)) return 'URL stiker harus diawali http:// atau https://.';
            return null;

        case 'lokasi': {
            const lat = Number(isi.lokasi.latitude);
            const lon = Number(isi.lokasi.longitude);

            if (isi.lokasi.latitude.trim() === '' || isi.lokasi.longitude.trim() === '') {
                return 'Latitude dan longitude wajib diisi.';
            }
            if (!Number.isFinite(lat) || !Number.isFinite(lon)) return 'Koordinat harus berupa angka.';
            if (lat < -90 || lat > 90) return 'Latitude harus antara -90 dan 90.';
            if (lon < -180 || lon > 180) return 'Longitude harus antara -180 dan 180.';
            // Penjaga gerbang memakai truthiness, jadi koordinat yang PERSIS 0
            // ditolak sebagai "parameter kurang" — kegagalan yang mustahil
            // ditebak dari pesannya. Dicegat di sini dengan penjelasan.
            if (lat === 0 || lon === 0) {
                return 'Koordinat tepat 0 tidak bisa dikirim gerbang. Geser sedikit, mis. 0.000001.';
            }
            return null;
        }

        case 'vcard':
            if (isi.vcard.nama.trim() === '') return 'Nama kontak wajib diisi.';
            // Nomor ditempel MENTAH ke vCard (`waid=` dan `TEL:+`), jadi format
            // salah tidak gagal — ia terkirim sebagai kartu nama yang nomornya
            // tidak bisa dihubungi.
            if (!/^[1-9]\d{7,17}$/.test(isi.vcard.telepon.trim())) {
                return 'Nomor kontak harus format internasional tanpa tanda plus, mis. 628123456789.';
            }
            return null;

        case 'polling': {
            if (isi.polling.pertanyaan.trim() === '') return 'Pertanyaan polling wajib diisi.';

            const pilihan = isi.polling.pilihan.map((p) => p.trim()).filter((p) => p !== '');

            if (pilihan.length < 2) return 'Polling butuh minimal 2 pilihan.';
            if (pilihan.length > MAKS_PILIHAN_POLLING) return `Polling maksimal ${MAKS_PILIHAN_POLLING} pilihan.`;
            // Suara polling kembali sebagai HASH dari teks pilihannya, bukan
            // nomor urut — dua pilihan yang bunyinya sama tidak bisa lagi
            // dibedakan suaranya milik yang mana.
            if (new Set(pilihan).size !== pilihan.length) return 'Pilihan polling tidak boleh kembar.';
            return null;
        }

        case 'tombol': {
            if (isi.teks.trim() === '') return 'Isi pesan tombol wajib diisi.';

            const dipakai = isi.tombol.tombol.filter((t) => t.teks.trim() !== '');

            if (dipakai.length === 0) return 'Tambahkan minimal satu tombol.';

            for (const t of dipakai) {
                if (t.tipe === 'tautan' && !urlSah(t.nilai)) return `Tombol "${t.teks}" butuh URL yang sah.`;
                if (t.tipe === 'salin' && t.nilai.trim() === '') return `Tombol "${t.teks}" butuh kode yang disalin.`;
                if (t.tipe === 'telepon' && t.nilai.trim() === '') return `Tombol "${t.teks}" butuh nomor telepon.`;
            }

            if (isi.tombol.gambar.trim() !== '' && !urlSah(isi.tombol.gambar)) {
                return 'URL gambar harus diawali http:// atau https://.';
            }
            return null;
        }

        case 'produk': {
            if (isi.produk.id_produk.trim() === '') return 'ID produk wajib diisi.';
            if (!/^[1-9]\d{7,17}$/.test(isi.produk.nomor_toko.trim())) {
                return 'Nomor toko harus format internasional tanpa tanda plus, mis. 628123456789.';
            }
            for (const [label, nilai] of [
                ['Harga', isi.produk.harga],
                ['Harga coret', isi.produk.harga_coret],
            ] as const) {
                if (nilai.trim() !== '' && (!Number.isFinite(Number(nilai)) || Number(nilai) < 0)) {
                    return `${label} produk harus angka dan tidak boleh minus.`;
                }
            }
            if (isi.produk.gambar.trim() !== '' && !urlSah(isi.produk.gambar)) {
                return 'URL gambar produk harus diawali http:// atau https://.';
            }
            return null;
        }

        case 'saluran': {
            if (!/^\d{10,25}(@newsletter)?$/i.test(isi.saluran.saluran.trim())) {
                return 'ID saluran harus 10–25 digit, atau JID penuh <digit>@newsletter.';
            }
            if (isi.teks.trim() === '' || isi.teks.trim() === '0') return 'Isi pesan saluran wajib diisi.';
            return null;
        }

        case 'daftar': {
            if (isi.teks.trim() === '') return 'Isi pesan daftar wajib diisi.';
            if (isi.daftar.label_tombol.trim() === '') return 'Teks tombol pembuka daftar wajib diisi.';

            const berisi = isi.daftar.bagian.filter((b) => b.baris.some((r) => r.judul.trim() !== ''));

            if (berisi.length === 0) return 'Tambahkan minimal satu isi daftar.';

            if (isi.daftar.gambar.trim() !== '' && !urlSah(isi.daftar.gambar)) {
                return 'URL gambar harus diawali http:// atau https://.';
            }
            return null;
        }
    }
}

/**
 * Teks yang ikut dikirim / dicatat untuk isi ini.
 *
 * Untuk jenis yang memang punya teks, isinya apa adanya. Untuk yang tidak
 * (lokasi, vcard, polling, stiker), dipakai ringkasan sekali baca — bukan
 * hiasan: kolom `wa_send_logs.isi`, cuplikan Inbox, dan `sasaran.pesan_terkirim`
 * semuanya menampilkan nilai ini, dan tanda hubung di ketiganya membuat riwayat
 * pengiriman tidak bisa dibaca lagi.
 */
export function teksUntukKirim(isi: IsiPesan): string {
    if (punyaTeks(isi.jenis) && isi.teks.trim() !== '') {
        return isi.teks;
    }

    switch (isi.jenis) {
        case 'teks':
            return isi.teks;
        case 'media':
            return `[${LABEL_TIPE_MEDIA[isi.media.tipe].toLowerCase()}] ${isi.media.url}`;
        case 'stiker':
            return '[stiker]';
        case 'lokasi':
            return `[lokasi] ${isi.lokasi.latitude}, ${isi.lokasi.longitude}`;
        case 'vcard':
            return `[kontak] ${isi.vcard.nama} — ${isi.vcard.telepon}`;
        case 'polling':
            return `[polling] ${isi.polling.pertanyaan}`;
        case 'tombol':
            return '[pesan tombol]';
        case 'daftar':
            return '[pesan daftar]';
        case 'produk':
            return `[produk] ${isi.produk.judul.trim() || isi.produk.id_produk.trim()}`;
        case 'saluran':
            return isi.teks;
    }
}

/**
 * Muatan khusus jenisnya, siap dikirim ke server. `null` untuk jenis 'teks'.
 *
 * Yang dikirim hanya cabang yang terpakai — sub-objek lain memang ada di state
 * demi kenyamanan mengetik, tapi menyertakannya berarti mengirim ke server
 * data yang tidak pernah dipakai dan tersimpan selamanya di kolom JSON.
 */
export function muatanUntukKirim(isi: IsiPesan): MuatanPesan {
    switch (isi.jenis) {
        case 'teks':
            return null;

        case 'media':
            // Nama berkas dokumen TIDAK dikirim: MpwaClient menurunkannya
            // sendiri dari URL, dan menyediakannya dari sini cuma menambah
            // field yang tidak ada yang membaca.
            //
            // `caption` DIKIRIM ULANG di sini meski teksnya juga masuk kolom
            // `pesan`, dan itu bukan duplikasi sembarangan: untuk media tanpa
            // caption, kolom `pesan` berisi RINGKASAN ("[gambar] https://…")
            // supaya riwayat kirim tetap terbaca. Tanpa penanda terpisah,
            // pengirim tidak bisa membedakan "caption memang kosong" dari
            // "captionnya kebetulan berbunyi seperti ringkasan", lalu
            // ringkasan itu ikut terkirim ke penerima sebagai caption.
            return { tipe: isi.media.tipe, url: isi.media.url.trim(), caption: isi.teks };

        case 'stiker':
            return { url: isi.stiker.url.trim() };

        case 'lokasi':
            // WAJIB angka, bukan string: gerbang meneruskan nilainya apa adanya
            // ke degreesLatitude milik Baileys yang menuntut number.
            return {
                latitude: Number(isi.lokasi.latitude),
                longitude: Number(isi.lokasi.longitude),
                nama: isi.lokasi.nama.trim(),
            };

        case 'vcard':
            return { nama: isi.vcard.nama.trim(), telepon: isi.vcard.telepon.trim() };

        case 'polling':
            return {
                pertanyaan: isi.polling.pertanyaan.trim(),
                pilihan: isi.polling.pilihan.map((p) => p.trim()).filter((p) => p !== ''),
                boleh_banyak: isi.polling.boleh_banyak,
            };

        case 'tombol':
            return {
                gambar: isi.tombol.gambar.trim(),
                footer: isi.tombol.footer.trim(),
                tombol: isi.tombol.tombol
                    .filter((t) => t.teks.trim() !== '')
                    // Satu kolom `nilai` di antarmuka dipecah ke kunci yang
                    // memang dibaca MpwaClient::susunTombol — mengirimnya
                    // sebagai `nilai` membuat tombol terkirim tapi tidak
                    // melakukan apa-apa saat ditekan, tanpa satu pun galat.
                    .map((t) => ({
                        tipe: t.tipe,
                        teks: t.teks.trim(),
                        ...(t.tipe === 'tautan' ? { url: t.nilai.trim() } : {}),
                        ...(t.tipe === 'salin' ? { kode: t.nilai.trim() } : {}),
                        ...(t.tipe === 'telepon' ? { nomor: t.nilai.trim() } : {}),
                    })),
            };

        case 'daftar':
            return {
                gambar: isi.daftar.gambar.trim(),
                footer: isi.daftar.footer.trim(),
                label_tombol: isi.daftar.label_tombol.trim(),
                bagian: isi.daftar.bagian
                    .map((b) => ({
                        judul: b.judul.trim(),
                        baris: b.baris
                            .filter((r) => r.judul.trim() !== '')
                            .map((r) => ({ judul: r.judul.trim(), keterangan: r.keterangan.trim() })),
                    }))
                    // Bagian tanpa `baris` membuat sectionData.rows.map() di
                    // gerbang melempar, dan kegagalannya muncul sebagai "Check
                    // your whatsapp connection" — seolah nomornya yang mati.
                    .filter((b) => b.baris.length > 0),
            };

        case 'produk':
            return {
                id_produk: isi.produk.id_produk.trim(),
                nomor_toko: isi.produk.nomor_toko.trim(),
                judul_produk: isi.produk.judul.trim(),
                perusahaan: isi.produk.perusahaan.trim(),
                deskripsi: isi.produk.deskripsi.trim(),
                harga: isi.produk.harga.trim() === '' ? null : Number(isi.produk.harga),
                harga_coret: isi.produk.harga_coret.trim() === '' ? null : Number(isi.produk.harga_coret),
                mata_uang: isi.produk.mata_uang.trim().toUpperCase(),
                gambar: isi.produk.gambar.trim(),
            };

        case 'saluran':
            return { saluran: isi.saluran.saluran.trim() };
    }
}

/**
 * Kebalikan `muatanUntukKirim` — dipakai saat MENYUNTING kampanye draf.
 *
 * Tanpa ini, membuka kembali kampanye berjenis polling akan menampilkan form
 * kosong dan menyimpannya menimpa muatan yang sudah tersimpan dengan nilai
 * baku. Yang tidak dikenali dibiarkan memakai nilai kosong, bukan dipaksakan:
 * muatan lama yang bentuknya berubah lebih baik terlihat kosong daripada
 * terkirim setengah jadi.
 */
export function isiDariMuatan(jenis: JenisPesan, teks: string, muatan: MuatanPesan): IsiPesan {
    const isi = isiKosong(jenis);

    // Untuk jenis tanpa teks, kolom `pesan` berisi RINGKASAN buatan
    // `teksUntukKirim`, bukan sesuatu yang pernah diketik pengguna.
    // Memasukkannya kembali ke kolom teks akan menampilkan "[polling] …"
    // sebagai kalimat yang seolah bisa disunting.
    isi.teks = punyaTeks(jenis) ? teks : '';

    if (!muatan) return isi;

    const teksnya = (nilai: NilaiMuatan): string => (typeof nilai === 'string' ? nilai : '');
    const angkanya = (nilai: NilaiMuatan): string =>
        typeof nilai === 'number' || typeof nilai === 'string' ? String(nilai) : '';
    const larik = (nilai: NilaiMuatan): NilaiMuatan[] => (Array.isArray(nilai) ? nilai : []);
    const objek = (nilai: NilaiMuatan): { [k: string]: NilaiMuatan } =>
        nilai !== null && typeof nilai === 'object' && !Array.isArray(nilai) ? nilai : {};

    switch (jenis) {
        case 'media':
            isi.media = {
                tipe: (['image', 'video', 'audio', 'document'] as TipeMedia[]).includes(muatan.tipe as TipeMedia)
                    ? (muatan.tipe as TipeMedia)
                    : 'image',
                url: teksnya(muatan.url),
            };
            // Caption yang sesungguhnya ada di muatan; `teks` bisa jadi cuma
            // ringkasan kalau captionnya memang dikosongkan.
            isi.teks = teksnya(muatan.caption);
            break;

        case 'stiker':
            isi.stiker = { url: teksnya(muatan.url) };
            break;

        case 'lokasi':
            isi.lokasi = { latitude: angkanya(muatan.latitude), longitude: angkanya(muatan.longitude), nama: teksnya(muatan.nama) };
            break;

        case 'vcard':
            isi.vcard = { nama: teksnya(muatan.nama), telepon: angkanya(muatan.telepon) };
            break;

        case 'polling': {
            const pilihan = larik(muatan.pilihan).map(teksnya);

            isi.polling = {
                pertanyaan: teksnya(muatan.pertanyaan),
                // Tetap dijaga minimal dua kolom supaya form tidak tampil
                // dengan satu baris yang tidak mungkin sah.
                pilihan: pilihan.length >= 2 ? pilihan : [...pilihan, '', ''].slice(0, 2),
                boleh_banyak: muatan.boleh_banyak === true,
            };
            break;
        }

        case 'tombol': {
            const tombol = larik(muatan.tombol).map((t) => {
                const o = objek(t);
                const tipe = (['balas', 'tautan', 'salin', 'telepon'] as TipeTombol[]).includes(o.tipe as TipeTombol)
                    ? (o.tipe as TipeTombol)
                    : ('balas' as TipeTombol);

                return {
                    tipe,
                    teks: teksnya(o.teks),
                    nilai: teksnya(o.url) || teksnya(o.kode) || teksnya(o.nomor),
                };
            });

            isi.tombol = {
                gambar: teksnya(muatan.gambar),
                footer: teksnya(muatan.footer),
                tombol: tombol.length > 0 ? tombol : isi.tombol.tombol,
            };
            break;
        }

        case 'daftar': {
            const bagian = larik(muatan.bagian).map((b) => {
                const o = objek(b);
                const baris = larik(o.baris).map((r) => {
                    const x = objek(r);

                    return { judul: teksnya(x.judul), keterangan: teksnya(x.keterangan) };
                });

                return {
                    judul: teksnya(o.judul),
                    baris: baris.length > 0 ? baris : [{ judul: '', keterangan: '' }],
                };
            });

            isi.daftar = {
                gambar: teksnya(muatan.gambar),
                footer: teksnya(muatan.footer),
                label_tombol: teksnya(muatan.label_tombol),
                bagian: bagian.length > 0 ? bagian : isi.daftar.bagian,
            };
            break;
        }

        case 'produk':
            isi.produk = {
                id_produk: teksnya(muatan.id_produk),
                nomor_toko: angkanya(muatan.nomor_toko),
                judul: teksnya(muatan.judul_produk),
                perusahaan: teksnya(muatan.perusahaan),
                deskripsi: teksnya(muatan.deskripsi),
                harga: angkanya(muatan.harga),
                harga_coret: angkanya(muatan.harga_coret),
                mata_uang: teksnya(muatan.mata_uang) || 'IDR',
                gambar: teksnya(muatan.gambar),
            };
            break;

        case 'saluran':
            isi.saluran = { saluran: teksnya(muatan.saluran) };
            break;

        case 'teks':
            break;
    }

    return isi;
}

function urlSah(teks: string): boolean {
    return /^https?:\/\/\S+$/i.test(teks.trim());
}
