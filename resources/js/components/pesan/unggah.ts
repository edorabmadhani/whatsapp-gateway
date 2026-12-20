import { MAKS_MB, type KategoriUnggah } from './jenis';

/**
 * Pengunggah berkas media.
 *
 * TIDAK memakai `apiPost()` dari lib/api.ts karena helper itu sengaja tidak
 * menerima body — ia dibuat untuk endpoint tanpa muatan. Yang disalin dari sana
 * cuma pembacaan token CSRF, dan itu memang harus disalin: token diambil dari
 * cookie, bukan dari <meta>, karena Inertia berpindah halaman tanpa memuat
 * ulang dokumen sementara Laravel meregenerasi token setiap sesi berganti —
 * meta di dokumen lama menyimpan token basi dan semua unggahan ditolak 419.
 */

export interface HasilUnggah {
    id: number;
    url: string;
    kategori: KategoriUnggah;
    mime: string;
    ukuran: number;
    nama_asli: string;
}

function tokenCsrf(): string {
    const cookie = document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='));

    if (cookie) {
        return decodeURIComponent(cookie.slice('XSRF-TOKEN='.length));
    }

    return document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
}

export class GagalUnggah extends Error {}

/**
 * Kirim satu berkas ke /media dan kembalikan URL yang bisa dibaca gerbang.
 *
 * Ukuran diperiksa dua kali dengan sengaja: di sini supaya berkas 16 MB tidak
 * dikirim lewat jaringan seluler hanya untuk ditolak, dan di server karena
 * pemeriksaan di peramban bukan pengaman — siapa pun bisa menembak endpointnya
 * langsung.
 */
export async function unggahBerkas(berkas: File, kategori: KategoriUnggah): Promise<HasilUnggah> {
    const maks = MAKS_MB[kategori];

    if (berkas.size > maks * 1024 * 1024) {
        throw new GagalUnggah(`Ukuran berkas maksimal ${maks} MB untuk ${kategori}.`);
    }

    const isian = new FormData();
    isian.append('berkas', berkas);
    isian.append('kategori', kategori);

    let res: Response;

    try {
        res = await fetch('/media', {
            method: 'POST',
            credentials: 'same-origin',
            body: isian,
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': tokenCsrf(),
                // Content-Type SENGAJA tidak disetel: peramban harus mengisinya
                // sendiri agar batas multipart ikut tertulis. Menyetelnya manual
                // membuat server tidak menemukan satu pun bagian berkas.
            },
        });
    } catch {
        throw new GagalUnggah('Tidak bisa menghubungi server. Periksa koneksi.');
    }

    let body: Record<string, unknown> | null = null;

    try {
        body = (await res.json()) as Record<string, unknown>;
    } catch {
        body = null;
    }

    if (!res.ok) {
        // 422 dari Laravel membawa alasan per field; itu yang paling berguna
        // buat pengguna ("jenis berkas tidak diizinkan"), bukan kode statusnya.
        const errors = body?.errors as Record<string, string[]> | undefined;
        const pertama = errors ? Object.values(errors)[0]?.[0] : undefined;

        throw new GagalUnggah(
            pertama ??
                (body?.message as string | undefined) ??
                (res.status === 419
                    ? 'Sesi kamu kedaluwarsa. Muat ulang halaman lalu coba lagi.'
                    : `Unggahan gagal (HTTP ${res.status}).`),
        );
    }

    return (body as { data: HasilUnggah }).data;
}
