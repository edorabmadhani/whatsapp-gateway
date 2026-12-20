// Detektor konten bermasalah untuk moderasi grup (judol / porno / scam).
//
// Filosofi: KETAT tapi adaptif — spammer menyamarkan kata ("g4c0r",
// "sl0t", "b0kep"), jadi teks dinormalisasi dari leetspeak sebelum
// dicocokkan. Supaya pesan sah tidak ikut terhapus:
//  - pola kuat (bokep, xnxx, slot gacor, ...) langsung menghapus;
//  - domain yang mengandung batang kata judol (gacorvip, slot88, ...)
//    langsung menghapus;
//  - istilah judol tunggal (gacor/slot/togel) hanya menghapus bila dekat
//    (< 60 char) dengan tautan yang domainnya TIDAK dikenal aman —
//    "model ini gacor, tutorialnya di youtube" tetap aman;
//  - dua istilah judol lemah sekaligus juga menghapus.
//
// Return: { kategori: 'judol'|'porno'|'vulgar'|'scam', alasan: string } atau null.
// ('vulgar' dipisah dari 'porno' pada P2 2026-12-11 supaya toggle
// Pengaturan Deteksi per kategori benar-benar bisa membedakannya.)
//
// Bank data (domain persis + frasa spam) hidup di moderasi-data.json
// di folder yang sama. Sejak P1a panel menulis berkas itu dan gateway
// memantau mtime-nya (cek maks 1x/30 detik) lalu memuat ulang sendiri —
// tanpa restart. Entri boleh string polos (format lama = aktif/manual)
// atau {nilai, aktif, sumber}; entri aktif:false diabaikan detektor.

import { readFileSync, writeFileSync, statSync } from 'fs';

// BANK HASH STIKER SPAM.
//
// Stiker tidak punya teks, jadi yang dipelajari adalah sidik jarinya:
// fileSha256 dari stickerMessage (stabil untuk stiker yang sama,
// termasuk hasil forward). Bank hidup di storage/stiker-bank.json
// (array base64) dan dibaca ulang otomatis bila file berubah — jadi
// tambahan dari agen/skrip belajar langsung berlaku tanpa restart.
const STIKER_BANK_FILE =
  process.env.WA_STIKER_BANK_FILE || '/app/storage/stiker-bank.json';
let stikerCache = { mtimeMs: -1, set: new Set() };

export function muatStikerBank() {
  try {
    const st = statSync(STIKER_BANK_FILE);
    if (st.mtimeMs !== stikerCache.mtimeMs) {
      const arr = JSON.parse(readFileSync(STIKER_BANK_FILE, 'utf8'));
      stikerCache = {
        mtimeMs: st.mtimeMs,
        set: new Set(Array.isArray(arr) ? arr : []),
      };
    }
  } catch {
    stikerCache = { mtimeMs: -1, set: new Set() };
  }
  return stikerCache.set;
}

export function stikerDikenal(hashB64) {
  if (!hashB64) return false;
  return muatStikerBank().has(hashB64);
}

export function pelajariStiker(hashB64) {
  if (!hashB64) return false;
  const set = muatStikerBank();
  if (set.has(hashB64)) return false;
  set.add(hashB64);
  try {
    writeFileSync(STIKER_BANK_FILE, JSON.stringify([...set], null, 1));
    stikerCache.mtimeMs = statSync(STIKER_BANK_FILE).mtimeMs;
  } catch (e) {
    console.error('[moderasi] gagal menyimpan bank stiker:', e?.message ?? e);
  }
  return true;
}

const BANK_FILE = new URL('./moderasi-data.json', import.meta.url);
let BANK = { domain_persis: [], frasa_kuat: [] };
let bankCache = { mtimeMs: -1, cekTerakhir: 0 };

function nilaiAktif(daftar) {
  return (Array.isArray(daftar) ? daftar : [])
    .map((e) => {
      if (typeof e === 'string') return e.toLowerCase().trim();
      if (e && typeof e === 'object' && e.aktif !== false && e.nilai) {
        return String(e.nilai).toLowerCase().trim();
      }
      return null;
    })
    .filter(Boolean);
}

export function muatBank(paksa = false) {
  const kini = Date.now();
  if (!paksa && kini - bankCache.cekTerakhir < 30000) return BANK;
  bankCache.cekTerakhir = kini;
  try {
    const st = statSync(BANK_FILE);
    if (st.mtimeMs !== bankCache.mtimeMs) {
      const mentah = JSON.parse(readFileSync(BANK_FILE, 'utf8'));
      BANK = {
        domain_persis: nilaiAktif(mentah.domain_persis),
        frasa_kuat: nilaiAktif(mentah.frasa_kuat),
      };
      bankCache.mtimeMs = st.mtimeMs;
    }
  } catch (e) {
    // Berkas rusak/absen: pertahankan bank terakhir yang baik.
    console.error('[moderasi] bank data gagal dimuat:', e?.message ?? e);
  }
  return BANK;
}
muatBank(true);

// KILL SWITCH MODERASI (P1a): panel menulis storage/panel-killswitch.json
// {"moderasi": true|false} (true = AKTIF). Berkas absen/rusak = AKTIF,
// supaya moderasi tidak mati diam-diam karena berkas hilang.
const KILL_SWITCH_FILE =
  process.env.WA_PANEL_KILLSWITCH_FILE || '/app/storage/panel-killswitch.json';
let killCache = { mtimeMs: -2, aktif: true, cekTerakhir: 0 };

export function moderasiAktif() {
  const kini = Date.now();
  if (kini - killCache.cekTerakhir < 5000) return killCache.aktif;
  killCache.cekTerakhir = kini;
  try {
    const st = statSync(KILL_SWITCH_FILE);
    if (st.mtimeMs !== killCache.mtimeMs) {
      const isi = JSON.parse(readFileSync(KILL_SWITCH_FILE, 'utf8'));
      killCache = {
        mtimeMs: st.mtimeMs,
        aktif: !(isi && isi.moderasi === false),
        cekTerakhir: kini,
      };
    }
  } catch {
    killCache = { mtimeMs: -1, aktif: true, cekTerakhir: kini };
  }
  return killCache.aktif;
}

// PENGATURAN DETEKSI PER GRUP (P2): panel menulis
// storage/deteksi-config.json
//   {"versi":1,"admin_dikecualikan":true,
//    "grup":{"<jid>":{"judol":true,"porno":true,"vulgar":true,
//                     "scam":true,"stiker":true,"tag-story":true}}}
// Berkas absen/rusak/kunci absen = AKTIF + admin dikecualikan, persis
// perilaku sebelum P2 — konfigurasi hilang tidak boleh mematikan
// moderasi diam-diam. Cache mtime, cek maks 1x/5 detik, pola yang sama
// dengan kill switch di atas. Ambang strict detektor TIDAK berubah.
const DETEKSI_CONFIG_FILE =
  process.env.WA_DETEKSI_CONFIG_FILE || '/app/storage/deteksi-config.json';
let deteksiCache = { mtimeMs: -2, isi: null, cekTerakhir: 0 };

function muatDeteksiConfig() {
  const kini = Date.now();
  if (kini - deteksiCache.cekTerakhir < 5000) return deteksiCache.isi;
  deteksiCache.cekTerakhir = kini;
  try {
    const st = statSync(DETEKSI_CONFIG_FILE);
    if (st.mtimeMs !== deteksiCache.mtimeMs) {
      const isi = JSON.parse(readFileSync(DETEKSI_CONFIG_FILE, 'utf8'));
      deteksiCache = {
        mtimeMs: st.mtimeMs,
        isi: isi && typeof isi === 'object' ? isi : null,
        cekTerakhir: kini,
      };
    }
  } catch {
    deteksiCache = { mtimeMs: -1, isi: null, cekTerakhir: kini };
  }
  return deteksiCache.isi;
}

/** Kategori ini aktif di grup ini? Default (tanpa config) = aktif. */
export function deteksiAktif(jid, kategori) {
  const isi = muatDeteksiConfig();
  const nilai = isi?.grup?.[jid]?.[kategori];
  return nilai !== false;
}

/** Pesan admin grup dikecualikan dari penghapusan? Default = ya. */
export function adminDikecualikan() {
  const isi = muatDeteksiConfig();
  return !(isi && isi.admin_dikecualikan === false);
}

const POLA_KUAT = [
  // Judol — istilah yang nyaris tidak pernah dipakai di luar judi online.
  { kategori: 'judol', re: /\bjudol\b/i, nama: 'kata judol' },
  { kategori: 'judol', re: /\bslot\s*gacor\b/i, nama: 'slot gacor' },
  { kategori: 'judol', re: /\bgacor\b.{0,20}\b(maxwin|jackpot|scatter)\b/i, nama: 'gacor+maxwin' },
  { kategori: 'judol', re: /\bmaxwin\b/i, nama: 'maxwin' },
  { kategori: 'judol', re: /\btogel\s*(online|hk|sgp|sdy|resmi|terpercaya)\b/i, nama: 'togel online' },
  { kategori: 'judol', re: /\bbandar\s*(togel|slot|judi|bola)\b/i, nama: 'bandar judi' },
  { kategori: 'judol', re: /\bdepo\s*(pulsa|dana|ovo|gopay)\b.{0,30}\b(slot|togel|gacor)\b/i, nama: 'depo untuk judol' },
  { kategori: 'judol', re: /\b(mahkota|raja|dewa)\s*(slot|togel|judi)\b/i, nama: 'merek situs judol' },
  { kategori: 'judol', re: /\bsitus\s*(slot|togel|judi)\b/i, nama: 'situs judol' },
  { kategori: 'judol', re: /\blink\s*(alternatif|anti\s*rungkat)\b.{0,30}\b(slot|togel|gacor|judi)\b/i, nama: 'link alternatif judol' },
  // Porno — istilah eksplisit.
  { kategori: 'porno', re: /\bbokep\b/i, nama: 'bokep' },
  { kategori: 'porno', re: /\b(xnxx|xvideos|pornhub|xhamster|redtube)\b/i, nama: 'situs porno' },
  { kategori: 'porno', re: /\bvideo\s*syur\b/i, nama: 'video syur' },
  { kategori: 'porno', re: /\bnonton\s*(bokep|porno)\b/i, nama: 'ajakan nonton porno' },
  { kategori: 'vulgar', re: /\b(ngentot|ngewe|memek|kontol|pepek|toket|jembut|sange|esek-esek)\b/i, nama: 'istilah vulgar seksual' },
  // Scam — frasa khas penipuan tugas/investasi.
  { kategori: 'scam', re: /\btugas\s*berhadiah\b/i, nama: 'tugas berhadiah' },
  { kategori: 'scam', re: /\b(investasi|trading)\b.{0,30}\b(pasti|dijamin|garansi)\s*(untung|profit|cuan)\b/i, nama: 'investasi pasti untung' },
  { kategori: 'scam', re: /\bgandakan\s*(saldo|uang|btc|bitcoin|eth)\b/i, nama: 'gandakan saldo' },
  { kategori: 'scam', re: /\b(saldo|bonus)\s*(dana|gopay|ovo)?\s*gratis\b.{0,40}\b(klaim|klik|daftar|ambil)\b/i, nama: 'saldo gratis + klaim' },
];

const POLA_LEMAH_JUDOL = [
  /\bgacor\b/i,
  /\bslot\b/i,
  /\btogel\b/i,
  /\bscatter\b/i,
  /\brungkat\b/i,
  /\bzeus\b/i,
  /\bmahjong\s*ways\b/i,
  /\bpragmatic\s*play\b/i,
  /\bbet\s*\d{2,}\b/i,
];

// Batang kata judol yang bila muncul DI DALAM domain = situs judol.
// Sengaja TIDAK memuat 'bet' polos (menabrak domain sah seperti
// 'alphabet') dan 'bola' (diskusi sepak bola itu sah).
const BATANG_DOMAIN_JUDOL = [
  'gacor', 'slot', 'togel', 'judol', 'maxwin', 'toto', 'betting',
  'casino', 'poker', 'judi', 'sbobet', 'baccarat', 'roulette', 'sicbo',
];

// Domain yang dianggap aman: tautan ke sini tidak memicu aturan kedekatan.
const DOMAIN_AMAN = [
  'youtube.com', 'youtu.be', 'github.com', 'google.com',
  'wikipedia.org', 'medium.com', 'instagram.com', 'facebook.com',
  'tiktok.com', 'x.com', 'twitter.com', 'linkedin.com', 'shopee.co.id',
  'tokopedia.com', 'forms.gle', 'chatgpt.com', 'claude.ai', 'gemini.google.com',
];

const RE_LINK = /(https?:\/\/[^\s]+|www\.[^\s]+|\b[a-z0-9-]+\.[a-z]{2,}(?:\.[a-z]{2,})?(?:\/[^\s]*)?)/gi;

const PETA_LEET = { '0': 'o', '1': 'i', '3': 'e', '4': 'a', '5': 's', '7': 't', '@': 'a', '$': 's' };

export function normalisasiLeet(teks) {
  return String(teks || '').replace(/[013457@$]/g, (c) => PETA_LEET[c] || c);
}

function ekstrakDomain(teks) {
  const hasil = [];
  for (const m of teks.matchAll(RE_LINK)) {
    const mentah = m[1].replace(/^https?:\/\//i, '').replace(/^www\./i, '');
    const domain = mentah.split('/')[0].toLowerCase();
    if (domain) hasil.push(domain);
  }
  return hasil;
}

export function deteksiKontenBermasalah(teksAsli) {
  muatBank();
  const t = normalisasiLeet(teksAsli);
  if (!t.trim()) return null;
  for (const p of POLA_KUAT) {
    if (p.re.test(t)) return { kategori: p.kategori, alasan: p.nama };
  }
  // Domain diekstrak dari teks ASLI dan dari hasil normalisasi:
  // normalisasi mengubah '1xbet' menjadi 'ixbet', jadi daftar persis
  // harus dicocokkan ke domain asli; batang kata justru sebaliknya.
  const domains = [
    ...new Set([
      ...ekstrakDomain(String(teksAsli || '').toLowerCase()),
      ...ekstrakDomain(t),
    ]),
  ];
  for (const d of domains) {
    if (
      (BANK.domain_persis || []).some((b) => d === b || d.endsWith('.' + b))
    ) {
      return { kategori: 'judol', alasan: 'domain di bank data: ' + d };
    }
    const polos = d.replace(/[^a-z]/g, '');
    if (BATANG_DOMAIN_JUDOL.some((b) => polos.includes(b))) {
      return { kategori: 'judol', alasan: 'domain judol: ' + d };
    }
  }
  const tKecil = t.toLowerCase();
  for (const frasa of BANK.frasa_kuat || []) {
    if (tKecil.includes(frasa)) {
      return { kategori: 'judol', alasan: 'frasa bank data: ' + frasa };
    }
  }
  const lemahIdx = [];
  for (const re of POLA_LEMAH_JUDOL) {
    const m = re.exec(t);
    if (m) lemahIdx.push(m.index);
  }
  if (lemahIdx.length >= 2) {
    return { kategori: 'judol', alasan: 'kombinasi istilah judol' };
  }
  if (lemahIdx.length === 1 && domains.length > 0) {
    const semuaAman = domains.every((d) =>
      [...DOMAIN_AMAN, ...String(process.env.WA_DOMAIN_TERPERCAYA || '').split(',').map((x) => x.trim()).filter(Boolean)].some((a) => d === a || d.endsWith('.' + a))
    );
    if (!semuaAman) {
      const linkIdx = [...t.matchAll(RE_LINK)].map((m) => m.index);
      const dekat = linkIdx.some((li) => Math.abs(li - lemahIdx[0]) < 60);
      if (dekat) return { kategori: 'judol', alasan: 'istilah judol + tautan asing' };
    }
  }
  return null;
}
