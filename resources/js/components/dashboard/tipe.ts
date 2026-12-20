/**
 * Bentuk props dashboard — satu berkas supaya server dan seluruh komponennya
 * memakai kosakata yang sama.
 *
 * `status` dan `klaim_gerbang` sengaja BUKAN tipe yang sama. Yang pertama vonis
 * aplikasi, yang kedua klaim gerbang yang sudah diterjemahkan di server; lihat
 * catatan panjang di DashboardController. Menyatukannya di sini akan membuka
 * kembali kekeliruan yang justru dicegah dengan memisahkan kolomnya.
 */

export type StatusNomor = 'pending' | 'connected' | 'disconnected' | 'banned';

export type KlaimGerbang = 'terhubung' | 'terputus' | 'belum_lapor';

export interface NomorTumbang {
    id: number;
    nama: string;
    label: string | null;
    status: StatusNomor;
    klaim_gerbang: KlaimGerbang;
    aktif: boolean;
    terakhir_terhubung_at: string | null;
}

export interface Armada {
    total: number;
    aktif: number;
    siap_kirim: number;
    /** Hanya status yang benar-benar ada isinya yang dikirim server. */
    status: Partial<Record<StatusNomor, number>>;
    klaim_gerbang: Record<KlaimGerbang, number>;
    beda_pendapat: number;
    baru_tumbang: NomorTumbang[];
}

export interface NomorKuota {
    id: number;
    nama: string;
    label: string | null;
    status: StatusNomor;
    kuota_efektif: number;
    terpakai: number;
    /** `null` = tanpa batas (kuota 0), bukan nol sisa. */
    sisa: number | null;
    persen: number | null;
    warmup_aktif: boolean;
    warmup_hari: number;
}

export interface Kuota {
    nomor: NomorKuota[];
    lainnya: number;
    mepet: number;
    habis: number;
    terpakai_hari_ini: number;
    kapasitas_hari_ini: number;
    ada_tanpa_batas: boolean;
}

export interface HariKirim {
    tanggal: string;
    label: string;
    berhasil: number;
    gagal: number;
}

export interface Kirim {
    hari: HariKirim[];
    total_berhasil: number;
    total_gagal: number;
    /** Hanya sebab kegagalan yang pernah terjadi; bisa kosong. */
    rincian_gagal: Record<string, number>;
}

export interface KampanyeRingkas {
    id: number;
    nama: string;
    status: 'berjalan' | 'jeda';
    alasan_jeda: string | null;
    total: number;
    terkirim: number;
    gagal: number;
    menunggu: number;
}

export interface Kampanye {
    daftar: KampanyeRingkas[];
    berjalan: number;
    jeda: number;
}

export interface PercakapanRingkas {
    id: number;
    nomor: string;
    nama: string | null;
    device: string | null;
    cuplikan: string | null;
    pada: string | null;
    belum_dibaca: number;
}

export interface Inbox {
    pesan: number;
    percakapan: number;
    terbaru: PercakapanRingkas[];
}

export const LABEL_STATUS: Record<StatusNomor, string> = {
    connected: 'Tersambung',
    disconnected: 'Terputus',
    banned: 'Diblokir',
    pending: 'Belum ditautkan',
};

/**
 * Sebab kegagalan memakai kosakata `wa_send_logs.status`. Kunci yang belum
 * dikenal ditampilkan apa adanya, bukan disembunyikan — status baru yang lupa
 * didaftarkan di sini tetap terlihat pemilik usaha.
 */
export const LABEL_GAGAL: Record<string, string> = {
    failed: 'Ditolak gerbang',
    invalid_number: 'Nomor tidak valid',
    banned: 'Nomor diblokir',
};

/** "3 menit lalu". Cukup untuk pertanyaan "baru saja atau sudah lama?". */
export function waktuRelatif(iso: string | null): string {
    if (!iso) return 'belum pernah';

    const detik = Math.round((Date.now() - new Date(iso).getTime()) / 1000);

    if (detik < 60) return 'baru saja';
    if (detik < 3600) return `${Math.floor(detik / 60)} menit lalu`;
    if (detik < 86400) return `${Math.floor(detik / 3600)} jam lalu`;

    return `${Math.floor(detik / 86400)} hari lalu`;
}
