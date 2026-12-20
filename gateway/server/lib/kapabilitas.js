// Kapabilitas per-device × per-grup dari DB (multi-nomor & multi-grup,
// Fase 0+1+2) — pengganti Set hardcode GRUP_DIMODERASI di
// incomingMessage.js.
//
// Sumber kebenaran saat DB sehat:
//   wa_devices(id, nama, enabled)          — token gateway = wa_devices.nama;
//                                            enabled = kill switch otomasi
//                                            per device (bukan pemutus socket)
//   group_capabilities(device_id, group_jid, capability, enabled)
//                                            — capability: moderation | richard
//                                              | report | member_sync |
//                                              prospect_capture
//
// Cache di memori, refresh LAZY (hanya saat dibutuhkan) maks 1x/30 detik,
// termasuk percobaan yang gagal — supaya gangguan DB tidak berubah jadi
// banjir query dari setiap pesan masuk. Refresh yang bersamaan digabung
// jadi satu promise.
//
// DUAL-READ / FALLBACK AMAN:
//   - DB gagal dibaca ATAU tabel (wa_devices / group_capabilities) kosong
//     DAN belum pernah ada muatan DB yang sehat di proses ini:
//     fallback HANYA perilaku lama device 'WA-Asisten' — moderation ON
//     untuk grup di WA_GRUP_DIMODERASI. Device lain (mis. device prospek)
//     SEMUA kapabilitas OFF + deviceEnabled false (fail-closed).
//   - DB sehat (kedua tabel tidak kosong): DB adalah sumber kebenaran
//     penuh, termasuk bila pemilik mematikan sel yang dulu hardcode —
//     fallback tidak ikut campur sama sekali. Mematikan sel = enabled=0
//     (baris tetap ada); menghapus SEMUA baris group_capabilities akan
//     menghidupkan fallback lagi, jadi jangan hapus baris untuk mematikan.
//   - DB gagal SETELAH pernah sehat: muatan sehat terakhir dipertahankan
//     (stale) dan dicoba lagi setelah jeda refresh. Ini lebih aman
//     daripada jatuh ke fallback: sel yang sengaja dimatikan pemilik
//     tidak menyala lagi hanya karena DB berkedip.
//   - Token tidak dikenal di DB sehat: semua OFF (fail-closed).
//
// dbQuery dimuat lazy (dynamic import) dan bisa diganti lewat
// __setDbQueryForTest supaya logika fallback bisa diuji tanpa DB/env.

const REFRESH_MS = 30000;

// Perilaku lama sebelum multi-nomor: 6 grup yang dimoderasi WA-Asisten.
// HANYA dipakai sebagai fallback (lihat di atas), bukan sumber kebenaran.
// Daftar dibaca dari .env saat dipakai (env dimuat setelah modul ini):
// WA_GRUP_DIMODERASI "jid,jid", atau JID dari WA_GRUP_KOMUNITAS "jid|Nama,...".
function grupModerasiLama() {
  const daftar = (v) => String(v || '').split(',').map((x) => x.split('|')[0].trim()).filter(Boolean);
  const dim = daftar(process.env.WA_GRUP_DIMODERASI);
  return new Set(dim.length ? dim : daftar(process.env.WA_GRUP_KOMUNITAS));
}
const GRUP_MODERASI_LAMA = { has: (jid) => grupModerasiLama().has(jid) };
const deviceFallback = () => process.env.WA_TOKEN_ASISTEN || 'WA-Asisten';

let dbQueryOverride = null;
async function query(sql, params = []) {
  if (dbQueryOverride) return dbQueryOverride(sql, params);
  const { dbQuery } = await import('../database/index.js');
  return dbQuery(sql, params);
}

// Keadaan cache:
//   sehat:  null = belum pernah muat sehat; selain itu
//           { devices: Map<nama, {id, enabled}>,
//             kapabilitas: Map<`${device_id}|${group_jid}|${capability}`, bool> }
//   percobaanTerakhir: ms percobaan refresh terakhir (sukses/gagal)
//   sedangRefresh: promise refresh yang sedang jalan (dedupe)
let sehat = null;
let percobaanTerakhir = 0;
let sedangRefresh = null;

function nilaiAktif(v) {
  return v === 1 || v === true || v === '1';
}

async function refresh() {
  percobaanTerakhir = Date.now();
  try {
    const devices = await query('SELECT id, nama, enabled FROM wa_devices');
    if (!Array.isArray(devices) || devices.gagal) return;
    const kapabilitas = await query(
      'SELECT device_id, group_jid, capability, enabled FROM group_capabilities'
    );
    if (!Array.isArray(kapabilitas) || kapabilitas.gagal) return;
    // Tabel kosong = belum ter-seed (boot sebelum migrasi/seed selesai):
    // JANGAN timpa keadaan dengan "semua OFF" — biarkan fallback berlaku
    // sampai ada muatan sehat pertama. Setelah pernah sehat, tabel yang
    // tiba-tiba kosong juga tidak menimpa muatan terakhir (lihat header).
    if (devices.length === 0 || kapabilitas.length === 0) return;
    const petaDevice = new Map();
    for (const d of devices) {
      if (d && d.nama != null) {
        petaDevice.set(String(d.nama), { id: d.id, enabled: d.enabled });
      }
    }
    const petaKapabilitas = new Map();
    for (const k of kapabilitas) {
      if (!k) continue;
      petaKapabilitas.set(
        `${k.device_id}|${k.group_jid}|${k.capability}`,
        nilaiAktif(k.enabled)
      );
    }
    sehat = { devices: petaDevice, kapabilitas: petaKapabilitas };
  } catch (e) {
    // dbQuery sendiri tidak melempar; ini jaring pengaman terakhir supaya
    // kegagalan kapabilitas tidak pernah menjatuhkan pemrosesan pesan.
    console.error('[kapabilitas] refresh gagal:', e?.message ?? e);
  }
}

async function pastikanSegar() {
  if (Date.now() - percobaanTerakhir < REFRESH_MS) return;
  if (!sedangRefresh) {
    sedangRefresh = refresh().finally(() => {
      sedangRefresh = null;
    });
  }
  await sedangRefresh;
}

/**
 * Kill switch otomasi per device (wa_devices.enabled).
 * Fallback (belum pernah sehat): hanya WA-Asisten yang enabled.
 */
export async function deviceEnabled(tokenDevice) {
  try {
    await pastikanSegar();
  } catch {
    /* refresh sudah menelan galatnya sendiri */
  }
  if (!sehat) return tokenDevice === deviceFallback();
  const dev = sehat.devices.get(String(tokenDevice ?? ''));
  if (!dev) return false; // token tak dikenal: fail-closed
  // enabled default 1; hanya 0/false/'0' yang mematikan.
  return !(dev.enabled === 0 || dev.enabled === false || dev.enabled === '0');
}

/**
 * Kapabilitas `capability` aktif untuk (device, grup) ini?
 * Tidak termasuk kill switch device — pemanggil otomasi wajib mengecek
 * deviceEnabled() juga (incomingMessage melakukannya di titik yang sama).
 */
export async function kapabilitasAktif(tokenDevice, groupJid, capability) {
  try {
    await pastikanSegar();
  } catch {
    /* refresh sudah menelan galatnya sendiri */
  }
  if (!sehat) {
    return (
      tokenDevice === deviceFallback() &&
      capability === 'moderation' &&
      GRUP_MODERASI_LAMA.has(groupJid)
    );
  }
  const dev = sehat.devices.get(String(tokenDevice ?? ''));
  if (!dev) return false;
  return sehat.kapabilitas.get(`${dev.id}|${groupJid}|${capability}`) === true;
}

/** device_id untuk token, atau null bila tak dikenal / masih fallback. */
export async function deviceIdUntukToken(tokenDevice) {
  try {
    await pastikanSegar();
  } catch {
    /* abaikan */
  }
  if (!sehat) return null;
  const dev = sehat.devices.get(String(tokenDevice ?? ''));
  return dev ? dev.id : null;
}

// PROSPECT_CAPTURE: metadata SAJA, tanpa isi pesan / nama / nomor
// pengirim. Default OFF di semua sel (seed) dan di fallback; fungsi ini
// hanya mencatat bila kapabilitasnya ON *dan* device enabled.
//
// Agregasi sederhana: hitungan per (device_id, group_jid) diakumulasi di
// memori lalu di-flush maks 1x/menit jadi satu baris prospect_events
// (jenis='pesan_grup', jumlah=<akumulasi>, pada=NOW()) — grup prospek
// yang ramai tidak membanjiri DB dengan satu INSERT per pesan.
const FLUSH_PROSPECT_MS = 60000;
const MAKS_GAGAL_FLUSH = 3;
const antreanProspect = new Map(); // kunci -> {deviceId, groupJid, jumlah, gagal}
let timerProspect = null;

function jadwalkanFlushProspect() {
  if (timerProspect) return;
  timerProspect = setTimeout(() => {
    timerProspect = null;
    flushProspectEvents().catch((e) =>
      console.error('[prospect] flush gagal:', e?.message ?? e)
    );
  }, FLUSH_PROSPECT_MS);
  // Jangan menahan proses tetap hidup hanya untuk flush ini.
  if (typeof timerProspect.unref === 'function') timerProspect.unref();
}

/**
 * Catat satu pesan grup untuk prospect_capture bila kapabilitasnya ON.
 * Return true bila tercatat (masuk antrean agregasi), false bila OFF.
 */
export async function catatProspectCapture(tokenDevice, groupJid) {
  try {
    if (!groupJid || !String(groupJid).endsWith('g.us')) return false;
    if (!(await deviceEnabled(tokenDevice))) return false;
    if (!(await kapabilitasAktif(tokenDevice, groupJid, 'prospect_capture'))) {
      return false;
    }
    const deviceId = await deviceIdUntukToken(tokenDevice);
    if (deviceId == null) return false;
    const kunci = `${deviceId}|${groupJid}`;
    const ada = antreanProspect.get(kunci);
    if (ada) ada.jumlah += 1;
    else antreanProspect.set(kunci, { deviceId, groupJid, jumlah: 1, gagal: 0 });
    jadwalkanFlushProspect();
    return true;
  } catch (e) {
    console.error('[prospect] gagal mencatat:', e?.message ?? e);
    return false;
  }
}

/** Flush antrean agregasi prospect_events sekarang. */
export async function flushProspectEvents() {
  if (antreanProspect.size === 0) return;
  const batch = [...antreanProspect.values()];
  antreanProspect.clear();
  for (const item of batch) {
    const hasil = await query(
      "INSERT INTO prospect_events (device_id, group_jid, jenis, jumlah, pada) VALUES (?, ?, 'pesan_grup', ?, NOW())",
      [item.deviceId, item.groupJid, item.jumlah]
    ).catch((e) => Object.assign([], { gagal: true, galat: e }));
    if (Array.isArray(hasil) && hasil.gagal) {
      // Kembalikan ke antrean (digabung dengan hitungan baru yang mungkin
      // masuk selama flush) tapi batasi percobaan: FK grup yang tidak
      // terdaftar dsb. tidak boleh jadi loop INSERT gagal tiap menit
      // selamanya. dbQuery sudah mencatat galatnya ke log.
      item.gagal += 1;
      if (item.gagal <= MAKS_GAGAL_FLUSH) {
        const kunci = `${item.deviceId}|${item.groupJid}`;
        const ada = antreanProspect.get(kunci);
        if (ada) ada.jumlah += item.jumlah;
        else antreanProspect.set(kunci, item);
        jadwalkanFlushProspect();
      } else {
        console.error(
          '[prospect] menyerah setelah',
          MAKS_GAGAL_FLUSH,
          'x gagal flush | device_id:',
          item.deviceId,
          '| grup:',
          item.groupJid,
          '| jumlah dibuang:',
          item.jumlah
        );
      }
    }
  }
}

// --- Khusus uji (tanpa DB/env): ganti dbQuery + reset cache. ---
export function __setDbQueryForTest(fn) {
  dbQueryOverride = fn || null;
}
export function __resetCacheForTest() {
  sehat = null;
  percobaanTerakhir = 0;
  sedangRefresh = null;
  antreanProspect.clear();
  if (timerProspect) {
    clearTimeout(timerProspect);
    timerProspect = null;
  }
}
export const __GRUP_MODERASI_LAMA = GRUP_MODERASI_LAMA;
