import path from 'path';
import { fileURLToPath } from 'url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));

// gateway/server/lib -> gateway/server -> gateway -> akar aplikasi Laravel
const AKAR_APLIKASI = path.resolve(__dirname, '..', '..', '..');

// SATU SUMBER KEBENARAN untuk letak folder kredensial Baileys.
//
// Kenapa ini ada: sebelum gerbang pindah ke gateway/, seluruh kode Node memakai
// path RELATIF terhadap cwd (`credentials/${token}`), sementara sisi PHP
// menghapus folder yang sama lewat base_path('credentials/...') — path ABSOLUT
// relatif terhadap akar Laravel. Selama gerbang tinggal di akar, keduanya
// kebetulan menunjuk tempat yang sama.
//
// Begitu gerbang pindah ke subdirektori, kesepakatan diam-diam itu putus:
// Node akan menulis ke gateway/credentials/ sementara PHP tetap menghapus
// <akar>/credentials/. Akibatnya "Hapus device" sukses tanpa menghapus apa pun,
// dan gerbang tidak menemukan sesi lama sehingga SEMUA nomor minta scan ulang.
//
// Karena itu letaknya dijadikan eksplisit dan dibaca dari env oleh KEDUA sisi.
// Bakunya tetap <akar aplikasi>/credentials supaya folder produksi yang sudah
// ada (93 MB, 37 sesi) bisa dipindahkan apa adanya tanpa penataan ulang.
export const CREDENTIALS_DIR = path.resolve(
  process.env.WA_CREDENTIALS_PATH || path.join(AKAR_APLIKASI, 'credentials')
);

// Bangun path di dalam folder kredensial sebuah device.
// credPath('dandy-01')                -> <CREDENTIALS_DIR>/dandy-01
// credPath('dandy-01', 'creds.json')  -> <CREDENTIALS_DIR>/dandy-01/creds.json
export function credPath(token, ...sisa) {
  return path.join(CREDENTIALS_DIR, String(token), ...sisa);
}

export { AKAR_APLIKASI };
