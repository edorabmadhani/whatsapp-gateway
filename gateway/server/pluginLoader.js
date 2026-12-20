// SISTEM PLUGIN MPWA DICABUT DI DANWA.
//
// Keputusan penggabungan (dokumen bagian 3) menyatakan sistem plugin tidak ikut:
// di produksi lama tabel `plugins` berisi NOL baris dan folder `plugins/` kosong,
// jadi tidak ada satu pun plugin yang benar-benar dipakai.
//
// YANG DICABUT dan alasannya:
//
//   - Pemuatan modul dari disk saat runtime. Kode yang mengimpor berkas
//     sembarang dari `plugins/<slug>/` adalah permukaan serang yang tidak
//     sepadan untuk fitur yang tidak dipakai siapa pun.
//   - Endpoint `/backend-reload-plugins`. Ia memuat ULANG kode dari disk atas
//     permintaan HTTP — dan penjagaan `/backend-*` bakunya MATI, jadi siapa pun
//     yang bisa menjangkau gerbang bisa memicunya.
//   - Router penangkap-semua plugin yang dipasang di setiap permintaan.
//
// KENAPA BERKAS INI MASIH ADA, BUKAN DIHAPUS
//
// `callHook` dan saudaranya dipanggil dari 14 titik di `whatsapp.js` dan
// `controllers/incomingMessage.js` — dua berkas yang menampung 14 tambalan
// produksi dan merupakan bagian paling rawan di seluruh gerbang. Menghapus 14
// pemanggilan di sana berarti 14 kesempatan merusak sesuatu, demi menghilangkan
// pemanggilan yang biayanya sudah nol.
//
// Jadi yang dibuang adalah MESINNYA; kaitnya dibiarkan jadi operasi kosong.
// Bentuk yang sama sudah dipakai untuk `isExistsEqualCommand` di
// `database/model.js`. Kalau kelak ada alasan nyata membangun sistem plugin,
// membangunnya dari nol lebih baik daripada menghidupkan kembali yang ini.

const enabledPlugins = [];

async function init() {
  // Tidak melakukan apa-apa. Dulu di sini ada query `SELECT slug FROM plugins`,
  // dan tabelnya tidak ada di DANWA.
}

async function getPluginModules() {
  return [];
}

async function callHook() {
  // Tidak ada plugin, tidak ada yang dipanggil.
}

async function callHookForSlugs() {}

async function callHookUntilHandled() {
  // `false` berarti "tidak ada plugin yang menangani ini" — pemanggil lanjut ke
  // jalur normalnya. Ini yang menjaga jalur pesan masuk tetap utuh.
  return false;
}

async function callHookCollect() {
  return [];
}

async function reload() {
  return { newPlugins: [], removedPlugins: [] };
}

export { init, getPluginModules, callHook, callHookForSlugs, callHookUntilHandled, callHookCollect, enabledPlugins, reload };
