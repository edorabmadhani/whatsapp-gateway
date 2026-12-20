/**
 * Pemanggil endpoint JSON milik aplikasi sendiri.
 *
 * CSRF diambil dari cookie `XSRF-TOKEN`, BUKAN dari tag <meta>. Alasannya:
 * Inertia berpindah halaman tanpa memuat ulang dokumen, sedangkan Laravel
 * meregenerasi token setiap kali sesi berganti (paling sering: sesaat setelah
 * login). Akibatnya meta di dokumen lama menyimpan token basi dan semua
 * permintaan berikutnya ditolak 419. Cookie selalu ikut respons terbaru.
 */

function tokenCsrf(): string {
    const cookie = document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='));

    if (cookie) {
        return decodeURIComponent(cookie.slice('XSRF-TOKEN='.length));
    }

    // Cadangan untuk permintaan paling awal sebelum cookie sempat di-set.
    return document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
}

export class ApiError extends Error {
    constructor(
        message: string,
        public readonly status: number,
    ) {
        super(message);
        this.name = 'ApiError';
    }
}

/** Ubah kegagalan HTTP jadi kalimat yang berguna buat pengguna. */
function pesanUntuk(status: number, body: Record<string, unknown> | null): string {
    const dariServer = (body?.pesan ?? body?.message) as string | undefined;

    switch (status) {
        case 419:
            return 'Sesi kamu kedaluwarsa. Muat ulang halaman lalu coba lagi.';
        case 429:
            return 'Terlalu sering meminta kode. Tunggu sekitar satu menit.';
        case 401:
        case 403:
            return 'Kamu tidak punya akses untuk tindakan ini. Coba masuk ulang.';
        default:
            return dariServer ?? `Permintaan gagal (HTTP ${status}).`;
    }
}

async function kirim<T>(url: string, init: RequestInit): Promise<T> {
    let res: Response;

    try {
        res = await fetch(url, {
            credentials: 'same-origin',
            ...init,
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': tokenCsrf(),
                ...(init.headers ?? {}),
            },
        });
    } catch {
        throw new ApiError('Tidak bisa menghubungi server. Periksa koneksi.', 0);
    }

    let body: Record<string, unknown> | null = null;
    try {
        body = (await res.json()) as Record<string, unknown>;
    } catch {
        body = null;
    }

    if (!res.ok) {
        throw new ApiError(pesanUntuk(res.status, body), res.status);
    }

    return body as T;
}

export function apiGet<T>(url: string): Promise<T> {
    return kirim<T>(url, { method: 'GET' });
}

export function apiPost<T>(url: string): Promise<T> {
    return kirim<T>(url, { method: 'POST' });
}
