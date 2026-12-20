// PEMETAAN TABEL NOMOR (DANWA).
//
// Gerbang dulu memakai tabel `devices` milik MPWA. Di DANWA tabel itu tidak ada
// lagi — nomor tinggal SATU tabel, `wa_devices`, yang juga dipakai mesin kirim.
//
//   devices.body   -> wa_devices.nama            (token/nama device)
//   devices.status -> wa_devices.status_gerbang  (KOSAKATA GERBANG, kolom sendiri)
//
// Kolom status SENGAJA terpisah dari `wa_devices.status`. Gerbang menulis
// 'Connected'/'Disconnect'; aplikasi memakai 'pending|connected|disconnected'.
// Kalau berbagi satu kolom, gagalnya diam-diam DAN gejalanya berbeda antara
// produksi MySQL (kolasi menyelamatkan perbandingan SQL) dan tes SQLite (tidak).
// Dengan kolom terpisah, salah-tulis-kosakata jadi MUSTAHIL, bukan sekadar
// dihindari.

import { dbQuery } from './index.js';
import { myCache } from '../lib/cache.js';

// AUTOREPLY BAWAAN MPWA DIPENSIUNKAN DI DANWA.
//
// Balasan otomatis ditangani corong berjenjang milik aplikasi (tabel
// `balasan_otomatis` + `sasaran.langkah_balasan`), lewat balasan webhook.
// Tabel `autoreplies` tidak ikut ke DANWA.
//
// Kedua fungsi di bawah SENGAJA mengembalikan array kosong tanpa menyentuh
// database. Bukan sekadar menghindari galat: mengembalikan hasil KOSONG adalah
// perilaku yang benar, karena `incomingMessage` memakai "tidak ada kecocokan
// perintah" sebagai syarat untuk meneruskan ke webhook — dan webhook itulah
// jalan masuk corong balasan DANWA.
//
// Kalau dibiarkan query, tiap pesan masuk akan mencatat galat "table doesn't
// exist" ke log tanpa mengubah hasil apa pun.
const isExistsEqualCommand = async () => [];

const isExistsContainCommand = async () => [];

const getUrlWebhook = async (deviceBody) => {
    // DITAMBAL: aslinya nilai ini disimpan di NodeCache TANPA masa berlaku
    // (new NodeCache() = stdTTL 0 = selamanya), sehingga mengubah webhook di
    // database tidak pernah berlaku sampai proses node di-restart — dan kalau
    // sempat terbaca null lebih dulu, null itu ikut tersimpan selamanya.
    // Query-nya cuma satu baris ber-indeks dan hanya jalan saat ada pesan
    // masuk, jadi caching di sini tidak sepadan dengan risikonya.
    const deviceResult = await dbQuery(
      'SELECT webhook FROM wa_devices WHERE nama = ? LIMIT 1',
      [deviceBody]
    )
    // `false` = query GAGAL (keadaan sementara), berbeda dari `null` = device
    // memang belum punya webhook. Tanpa pembedaan ini, gangguan DB sesaat
    // membuat pesan masuk dilewati diam-diam seolah webhook tidak dipasang.
    if (deviceResult.gagal) return false
    return deviceResult.length > 0 ? deviceResult[0].webhook : null
  };

const getDevice = async (deviceBody) => {
    if (myCache.has('deviceall' + deviceBody)) {
      return myCache.get('deviceall' + deviceBody)
    }
    let deviceall = null,
      deviceResult = await dbQuery(
        'SELECT * FROM wa_devices WHERE nama = ? LIMIT 1',
        [deviceBody]
      )
    // Query GAGAL: kembalikan array bertanda, dan JANGAN di-cache. Cache di
    // sini tanpa masa berlaku (new NodeCache() = stdTTL 0), jadi menyimpan
    // hasil kegagalan berarti mengawetkannya sampai proses di-restart.
    // Bentuk array dipilih supaya pemanggil yang menulis `hasil[0]` tidak
    // melempar TypeError seperti kalau diberi `null`.
    if (deviceResult.gagal) return Object.assign([], { gagal: true })
    return (
      deviceResult.length > 0 && (deviceall = deviceResult),
      myCache.set('deviceall' + deviceBody, deviceall),
      deviceall
    )
  };

export {
  isExistsEqualCommand,
  isExistsContainCommand,
  getUrlWebhook,
  getDevice,
};
