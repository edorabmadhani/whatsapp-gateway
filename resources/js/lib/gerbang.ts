import { io, type Socket } from 'socket.io-client';

/**
 * Sambungan socket.io ke gerbang MPWA.
 *
 * KENAPA HARUS SOCKET.IO, BUKAN HTTP:
 * Setelah QR discan, WhatsApp mengirim `stream:error 515` yang memaksa koneksi
 * dimulai ulang. Kredensial hasil pairing hanya tersimpan kalau proses yang
 * memegang sesi itu MASIH HIDUP saat restart terjadi. Endpoint HTTP
 * `/generate-qr` sifatnya satu tembakan — tiap panggilan membuat socket baru
 * dan mencopot listener socket sebelumnya, termasuk `creds.update` yang
 * bertugas menyimpan sesi. Hasilnya: pairing "berhasil" di sisi WhatsApp tapi
 * kredensialnya tak pernah ditulis, lalu berputar di layar "logging in".
 *
 * Lewat socket.io, satu sesi tetap hidup dari QR sampai sesudah restart —
 * inilah yang dipakai dasbor MPWA sendiri.
 *
 * Di-proxy lewat domain aplikasi (`/gerbang/socket.io`) karena socket.io
 * gerbang tidak mengaktifkan CORS.
 */

export interface PesanQr {
    token: string;
    data: string; // data URI gambar PNG
    message?: string;
}

export interface PesanKode {
    token: string;
    data: string; // kode 8 karakter untuk dimasukkan di WhatsApp
    message?: string;
}

export interface PesanUmum {
    token: string;
    message: string;
}

export interface PesanTerhubung {
    token: string;
    user?: { id?: string; name?: string };
    ppUrl?: string;
}

let socket: Socket | null = null;

/**
 * Mengambil token socket.io yang ditandatangani server.
 *
 * Token membatasi pemegangnya ke nomor yang terlihat olehnya dan punya masa
 * berlaku — lihat GerbangTokenController. Kalau penjagaan socket dimatikan
 * (WA_SOCKET_SECRET kosong), server membalas token kosong, dan gerbang
 * meloloskan handshake apa pun; alur ini tetap jalan tanpa perubahan.
 *
 * Gagal ambil (mis. sesi kedaluwarsa) mengembalikan '' — koneksi tetap dicoba,
 * dan gerbang yang menolaknya kalau penjagaan menyala. Lebih baik daripada
 * melempar dan mematikan seluruh dialog.
 */
async function ambilToken(): Promise<string> {
    try {
        const r = await fetch('/gerbang/token', {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        });
        if (!r.ok) return '';
        const j = await r.json();
        return typeof j?.token === 'string' ? j.token : '';
    } catch {
        return '';
    }
}

export function gerbang(): Socket {
    if (!socket) {
        socket = io({
            path: '/gerbang/socket.io',
            transports: ['websocket', 'polling'],
            reconnectionDelay: 1000,
            reconnectionDelayMax: 5000,
            // Dipanggil pada SETIAP (re)koneksi, jadi sambung ulang sesudah idle
            // selalu memakai token yang segar — bukan yang sudah kedaluwarsa.
            auth: (cb: (data: Record<string, unknown>) => void) => {
                ambilToken().then((token) => cb({ token })).catch(() => cb({ token: '' }));
            },
        });
    }

    return socket;
}

/**
 * Menyegarkan token lalu memancarkan aksi yang menyentuh sebuah device.
 *
 * Gerbang memverifikasi token PER-EVENT (termasuk exp dan daftar nomor). Token
 * yang diterbitkan sebelum sebuah nomor dibuat tidak memuat nomor itu, dan token
 * lama bisa kedaluwarsa di tengah sesi yang panjang. Karena itu tiap aksi
 * mengambil token baru dan mengirimnya lewat `refresh-token` LEBIH DULU — urutan
 * event socket.io per-klien dijamin, jadi gerbang memperbarui token tersimpan
 * sebelum memproses aksinya. Kalau penjagaan mati, tokennya '' dan langkah ini
 * tak berpengaruh.
 */
async function emitTerjaga(peristiwa: string, payload: unknown): Promise<void> {
    const s = gerbang();
    const token = await ambilToken();
    if (token) s.emit('refresh-token', token);
    s.emit(peristiwa, payload);
}

/**
 * Mulai penautan lewat QR.
 *
 * Gerbang menyiarkan event ke SEMUA klien yang tersambung (kodenya memakai
 * `io.emit`, bukan `socket.emit`), jadi setiap payload harus disaring sendiri
 * berdasarkan `token`.
 */
export function mulaiScan(namaDevice: string): void {
    void emitTerjaga('StartConnection', { token: namaDevice });
}

/**
 * Hapus kredensial sesi di gerbang.
 *
 * Wajib dilakukan sebelum menautkan ulang nomor yang TIDAK sedang tersambung.
 * Pairing yang gagal di tengah jalan meninggalkan `creds.json` yang sudah tidak
 * sah; percobaan berikutnya memakai berkas itu lagi dan ditolak WhatsApp dengan
 * 401 berulang-ulang — nomornya tidak akan pernah bisa ditautkan sampai
 * kredensial rusaknya dibuang.
 *
 * Kenapa lewat socket.io: endpoint HTTP gerbang untuk ini tidak diekspos ke
 * publik, dan `/logout-device` di API justru TIDAK menghapus apa pun kalau
 * status device-nya sudah Disconnect.
 */
export function hapusSesi(namaDevice: string): void {
    void emitTerjaga('LogoutDevice', namaDevice);
}

/**
 * Mulai penautan lewat kode 8 karakter.
 *
 * Nomor dikirim terpisah dari nama device. Aslinya gerbang mengambil nomor
 * dari nama device itu sendiri (`getSavedPhoneNumber` mengembalikan argumennya
 * apa adanya), sehingga cara ini cuma bisa dipakai kalau nama device kebetulan
 * berupa nomor. Gerbang sudah ditambal supaya menerima `{ token, phone }`.
 */
export function mulaiPairingKode(namaDevice: string, nomor: string): void {
    void emitTerjaga('ConnectViaCode', { token: namaDevice, phone: nomor.replace(/\D+/g, '') });
}
