import dotenv from 'dotenv';
import path from 'path';
import fs from 'fs';
import { AKAR_APLIKASI } from './paths.js';

// SATU SUMBER KEBENARAN untuk .env gerbang.
//
// Kenapa ini ada: `import 'dotenv/config'` membaca .env dari process.cwd().
// Selama gerbang tinggal di akar aplikasi, itu kebetulan .env yang sama dengan
// yang dibaca Laravel. Setelah gerbang pindah ke gateway/, `node server.js`
// yang dijalankan dari gateway/ akan membaca gateway/.env — berkas BERBEDA.
//
// Akibatnya bukan error, melainkan drift diam-diam: dua berkas konfigurasi untuk
// satu sistem. Ganti sandi database di satu tempat, gerbang tetap memakai yang
// lama sampai ada yang sadar. Lebih buruk lagi kalau gateway/.env tidak ada
// sama sekali — pool mysql2 dibuat dengan host/user/password undefined dan
// kegagalannya baru muncul saat query pertama, jauh dari penyebabnya.
//
// Karena itu gerbang SELALU membaca .env milik aplikasi Laravel, apa pun cwd-nya.
const BERKAS_ENV = process.env.WA_ENV_FILE || path.join(AKAR_APLIKASI, '.env');

if (fs.existsSync(BERKAS_ENV)) {
  dotenv.config({ path: BERKAS_ENV });
} else {
  // Jangan diam. Tanpa .env, gerbang tetap menyala tapi setiap query database
  // gagal dengan pesan yang tidak menyebut penyebabnya sama sekali.
  console.warn(`[env] .env tidak ditemukan di ${BERKAS_ENV} — konfigurasi database kemungkinan kosong`);
}

export { BERKAS_ENV };
