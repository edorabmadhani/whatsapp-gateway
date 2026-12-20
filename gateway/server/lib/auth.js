import crypto from 'crypto';

// Autentikasi socket.io gerbang.
//
// Kenapa ini ada: socket.io gerbang tidak punya autentikasi apa pun, sementara
// `LogoutDevice` bersifat DESTRUKTIF — ia menghapus folder kredensial device,
// artinya nomornya wajib scan ulang. Siapa pun yang bisa menjangkau socket dan
// menebak nama sebuah device bisa memutus nomor itu.
//
// Rencana lama menjaganya lewat nginx `auth_request`, tapi nginx aaPanel di
// server produksi tidak dikompilasi dengan modul itu, jadi penjagaan tersebut
// tidak pernah aktif. Penutupan yang benar memang di sisi gerbang.
//
// BENTUK TOKEN
//   <payload-base64url>.<hmac-base64url>
//   payload = {"d":["nama-device", ...],"exp":<unix detik>}
//   hmac    = HMAC-SHA256(payload-base64url, WA_SOCKET_SECRET)
//
// `d` adalah daftar device yang boleh disentuh pemegang token. PHP-lah yang
// menyusunnya, karena hanya PHP yang tahu peran pengguna dan nomor mana yang
// terlihat olehnya (WaDevice::scopeTerlihatOleh + Aksi::NOMOR_KELOLA).
//
// KOMPATIBEL MUNDUR — DISENGAJA
// Kalau WA_SOCKET_SECRET tidak disetel, autentikasi DIMATIKAN dan gerbang
// berperilaku persis seperti sebelumnya. Tanpa ini, memasang berkas ini saja
// akan langsung memutus alur penautan yang sedang berjalan di produksi, dan
// pemasangannya jadi menuntut hari-H yang diselaraskan dengan sisi PHP.
// Nyalakan dengan menyetel rahasia yang SAMA di kedua sisi.

const RAHASIA = () => process.env.WA_SOCKET_SECRET || '';

export const autentikasiAktif = () => RAHASIA().length > 0;

function b64url(buf) {
  return Buffer.from(buf).toString('base64').replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

function dariB64url(s) {
  const pad = s.length % 4 === 0 ? '' : '='.repeat(4 - (s.length % 4));
  return Buffer.from(s.replace(/-/g, '+').replace(/_/g, '/') + pad, 'base64');
}

// Dipakai hanya untuk pengujian; di produksi PHP yang menerbitkan token.
export function terbitkanToken(daftarDevice, berlakuDetik = 300) {
  const payload = JSON.stringify({
    d: daftarDevice,
    exp: Math.floor(Date.now() / 1000) + berlakuDetik,
  });
  const p = b64url(payload);
  const h = b64url(crypto.createHmac('sha256', RAHASIA()).update(p).digest());
  return `${p}.${h}`;
}

// Mengembalikan { sah: boolean, alasan?: string, device?: string[] }
export function periksaToken(token) {
  if (!autentikasiAktif()) return { sah: true, device: null }; // null = tanpa batas
  if (typeof token !== 'string' || !token.includes('.')) {
    return { sah: false, alasan: 'token tidak ada' };
  }
  const [p, h] = token.split('.', 2);
  if (!p || !h) return { sah: false, alasan: 'bentuk token salah' };

  const diharapkan = b64url(crypto.createHmac('sha256', RAHASIA()).update(p).digest());
  // timingSafeEqual menuntut panjang sama; bandingkan panjangnya lebih dulu
  // supaya tidak melempar, dan tetap pakai perbandingan waktu-tetap agar
  // tanda tangan tidak bisa ditebak sepotong demi sepotong.
  const a = Buffer.from(h), b = Buffer.from(diharapkan);
  if (a.length !== b.length || !crypto.timingSafeEqual(a, b)) {
    return { sah: false, alasan: 'tanda tangan tidak cocok' };
  }

  let isi;
  try {
    isi = JSON.parse(dariB64url(p).toString('utf8'));
  } catch {
    return { sah: false, alasan: 'payload tidak terbaca' };
  }
  if (!isi || typeof isi.exp !== 'number' || isi.exp < Math.floor(Date.now() / 1000)) {
    return { sah: false, alasan: 'token kedaluwarsa' };
  }
  if (!Array.isArray(isi.d)) return { sah: false, alasan: 'daftar device tidak ada' };

  return { sah: true, device: isi.d.map(String) };
}

// Diperiksa ULANG per-EVENT, bukan sekadar membaca hasil handshake.
//
// Satu koneksi socket bisa hidup berjam-jam. Kalau daftar device hanya dibaca
// sekali saat handshake lalu disimpan, dua hal bocor: (1) token yang sudah
// KEDALUWARSA tetap dipercaya selama koneksinya belum putus, dan (2) pencabutan
// akses di sisi PHP tidak pernah sampai — pengguna yang perannya diturunkan
// tetap memegang kuasa lama sampai ia menutup tab.
//
// Karena itu yang disimpan adalah TOKEN-nya, dan verifikasinya diulang tiap
// event. Biayanya satu HMAC per event — tidak ada query, tidak ada I/O.
export function bolehSentuh(socket, namaDevice) {
  if (!autentikasiAktif()) return true;
  const hasil = periksaToken(socket?.data?.tokenGerbang);
  if (!hasil.sah) return false;
  if (hasil.device === null) return true;
  return hasil.device.includes(String(namaDevice));
}
