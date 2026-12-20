import * as wa from "./server/whatsapp.js";
import fs from "fs";
import { db } from './server/database/index.js';
import { init as specsInit } from './server/lib/specs.js';
import './server/lib/env.js';
import lib from "./server/lib/index.js";
import { init as pluginInit, callHook, getPluginModules } from './server/pluginLoader.js';
import { periksaToken, bolehSentuh, autentikasiAktif } from './server/lib/auth.js';
globalThis.log = lib.log;

// JARING PENGAMAN PROSES.
//
// Sejak Node 15, sebuah Promise yang gagal tanpa penangkap MEMATIKAN proses.
// Untuk gerbang ini akibatnya tidak sebanding dengan sebabnya: satu galat kecil
// di satu device — webhook yang menolak, media yang gagal diunduh, satu balasan
// tak terduga dari WhatsApp — memutus SELURUH sesi yang sedang hidup sekaligus.
//
// Sejak 9 Agu 2026 prosesnya BERJALAN DI BAWAH PM2, jadi "mati bersih lalu
// di-restart" sebenarnya tersedia. Catatan lama di sini menyebut sebaliknya —
// itu sudah tidak berlaku.
//
// Karena itu galat dicatat SEKERAS mungkin lalu proses dibiarkan hidup. Ini
// memang kompromi: proses yang selamat dari uncaughtException bisa saja berada
// dalam keadaan setengah benar. Tapi untuk beban kerja ini — puluhan sesi
// WhatsApp yang mahal dibangun ulang dan menuntut scan ulang bila hilang —
// bertahan dengan satu jalur yang rusak jauh lebih murah daripada padam total.
//
// TAPI JANGAN DIPERKETAT JADI "catat lalu keluar", walau supervisornya sudah ada.
// Bukti dari log justru menunjuk arah sebaliknya: tiap restart membuat SELURUH
// sesi menyambung ulang, dan gerombolan pencabutan perangkat (21 dalam 38 detik
// pada 8 Agu, 13 dalam semenit pada 9 Agu) muncul persis di titik-titik itu.
// Restart bukan pemulihan yang murah di sini — ia justru pemicunya. Bertahan
// hidup dengan satu jalur rusak tetap jauh lebih murah.
process.on('unhandledRejection', (alasan) => {
  console.error('[proses] Promise gagal tanpa penangkap — proses SENGAJA dibiarkan hidup:',
    alasan instanceof Error ? (alasan.stack || alasan.message) : alasan);
});

/**
 * PENUTUPAN RAPI.
 *
 * Tanpa ini, proses yang dihentikan (deploy, batas memori PM2, restart manual)
 * meninggalkan soket WhatsApp mati begitu saja. Sisi WhatsApp TIDAK langsung
 * tahu koneksinya putus — ia masih memegang sesi itu selama beberapa waktu.
 * Begitu proses hidup lagi dan menyambungkan kembali kredensial yang sama,
 * koneksi baru bentrok dengan koneksi lama yang menurut server masih hidup:
 * `Stream Errored (conflict)` -> `device_removed` -> nomor minta scan ulang.
 *
 * `end()` menutup soketnya dan membuat server melepas sesinya SEKARANG, bukan
 * setelah timeout. Sengaja BUKAN `logout()`: logout mencabut tautan perangkat
 * dan memaksa scan ulang — persis yang sedang kita hindari.
 *
 * PM2 mengirim SIGINT lalu menunggu `kill_timeout` sebelum SIGKILL. Batas waktu
 * di bawah harus lebih kecil daripada itu (lihat ecosystem.config.cjs), kalau
 * tidak prosesnya dibunuh di tengah penutupan dan usaha ini sia-sia.
 */
let sedangTutup = false;

async function tutupRapi(sinyal) {
  if (sedangTutup) return;
  sedangTutup = true;

  const token = Object.keys(wa.sock ?? {}).filter((t) => wa.sock[t]);
  console.log(`[proses] ${sinyal} — menutup ${token.length} sesi WhatsApp dengan rapi...`);

  await Promise.race([
    Promise.allSettled(token.map(async (t) => {
      try {
        // WAJIB di-await. Tanpa await, end() fire-and-forget: allSettled selesai
        // dalam milidetik, batas 8 detik di bawah tidak pernah menang, dan
        // process.exit(0) mematikan proses SEBELUM ws.close() sempat menuntaskan
        // jabat-tangan penutupan ke WhatsApp. Akibatnya WhatsApp masih mengira
        // sesi lama hidup, dan boot berikutnya bentrok dengannya -> conflict ->
        // device_removed. Inilah kenapa gerombolan pencabutan muncul tepat di
        // titik restart. end() mengembalikan promise yang menunggu event 'close'
        // websocket; await itulah yang membuat WhatsApp benar-benar melepas sesi.
        await wa.sock[t].end(new Error('gerbang dihentikan'));
      } catch (e) {
        console.error(`[proses] gagal menutup ${t}:`, e?.message ?? e);
      }
    })),
    new Promise((r) => setTimeout(r, 8000)),
  ]);

  console.log('[proses] sesi ditutup, keluar.');
  process.exit(0);
}

process.on('SIGTERM', () => tutupRapi('SIGTERM'));
process.on('SIGINT', () => tutupRapi('SIGINT'));

process.on('uncaughtException', (galat) => {
  console.error('[proses] uncaughtException — proses SENGAJA dibiarkan hidup:',
    galat?.stack || galat?.message || galat);
});

import express from "express";
const app = express();
import http from "http";
const server = http.createServer(app);

import { Server } from "socket.io";
const io = new Server(server, {
  pingInterval: 25000,
  pingTimeout: 10000,
});

const port = process.env.PORT_NODE;
wa.setSocketIO(io);

app.use((req, res, next) => {
  res.set("Cache-Control", "no-store");
  req.io = io;
  next();
});

import bodyParser from "body-parser";

app.use(
  bodyParser.urlencoded({
    extended: false,
    limit: "50mb",
    parameterLimit: 100000,
  })
);

app.use(bodyParser.json());
app.use(express.static("src/public"));

// PENJAGA ENDPOINT /backend-*.
//
// Ke-20 endpoint ini mengirim pesan, menautkan, dan menghapus kredensial —
// semuanya tanpa autentikasi apa pun. Pemanggilnya hanya PHP (proses ke proses),
// jadi rahasia bersama sudah memadai; tidak perlu sesi maupun peran.
//
// Aktif HANYA kalau WA_BACKEND_SECRET disetel, supaya MEMASANG berkas ini tidak
// mengubah apa pun.
//
// TAPI JANGAN SALAH BACA: yang bebas hari-H adalah PEMASANGANNYA, bukan
// PENYALAANNYA. Penjaga ini tidak punya daftar putih — begitu rahasianya
// disetel, SEMUA pemanggil /backend-* wajib mengirim header, termasuk
// WhatsappServiceImpl milik aplikasi PHP MPWA yang mem-POST form biasa tanpa
// header apa pun. Detik rahasianya disetel, seluruh lalu lintas MPWA kena 401
// sekaligus: kirim pesan, cek nomor, penautan. Kampanye berhenti total.
//
// Jadi menyalakannya baru aman setelah SATU dari dua hal terpenuhi:
//   (a) tidak ada lagi pemanggil di luar repo ini — yaitu setelah aplikasi lama
//       mengambil alih endpoint MpwaClient; atau
//   (b) MPWA ditambal lebih dulu untuk mengirim header — yaitu menyentuh repo
//       yang justru sedang dilepas.
//
// Sampai salah satunya terpenuhi, biarkan rahasianya KOSONG.
app.use((req, res, next) => {
  const rahasia = process.env.WA_BACKEND_SECRET || '';
  if (!rahasia) return next();
  if (!req.path.startsWith('/backend-')) return next();
  const dikirim = req.get('X-Gerbang-Secret') || req.body?.gerbang_secret || '';
  if (dikirim !== rahasia) {
    console.warn(`[http] DITOLAK ${req.method} ${req.path} dari ${req.ip}`);
    return res.status(401).json({ status: false, message: 'Unauthorized' });
  }
  return next();
});

import router from "./server/router/index.js";
app.use(router);

// Router penangkap-semua milik plugin DICABUT. Dulu ia dipasang pada SETIAP
// permintaan untuk melayani rute yang disumbang plugin — dan tidak ada plugin.
(async () => {
  await pluginInit();

  await callHook('chat', 'setIO', io);
  await callHook('server', 'onInit', { io, app, server });

  // PENJAGA HANDSHAKE. Menolak koneksi yang tokennya tidak sah sebelum satu
  // event pun sempat dikirim. Kalau WA_SOCKET_SECRET tidak disetel, penjaga ini
  // meloloskan semuanya — perilaku lama dipertahankan supaya pemasangan berkas
  // ini tidak menuntut hari-H yang diselaraskan dengan sisi PHP.
  io.use((socket, next) => {
    if (!autentikasiAktif()) return next();
    const token = socket.handshake?.auth?.token || socket.handshake?.query?.token;
    const hasil = periksaToken(token);
    if (!hasil.sah) {
      console.warn(`[socket] handshake ditolak dari ${socket.handshake?.address}: ${hasil.alasan}`);
      return next(new Error('unauthorized'));
    }
    // Yang disimpan TOKEN-nya, bukan hasil verifikasinya — supaya tiap event
    // memverifikasi ulang dan token kedaluwarsa berhenti berlaku di tengah
    // koneksi yang panjang.
    socket.data.tokenGerbang = token;
    return next();
  });

  io.on('connection', async (socket) => {
    console.log("A user connected");
    socket.on('specs', () => {
      specsInit(socket);
    });
    // DITAMBAL: aslinya  hanya berupa string token, dan nomor untuk
    // pairing diambil dari token itu sendiri (getSavedPhoneNumber mengembalikan
    // argumennya apa adanya) — jadi pairing lewat nomor HP hanya bisa dipakai
    // kalau nama device kebetulan berupa nomor. Sekarang klien boleh mengirim
    // { token, phone } supaya nomornya bisa diketik terpisah dari nama device.
    // Tiap event yang menyentuh sebuah device diperiksa ulang izinnya. Kalau
    // WA_SOCKET_SECRET tidak disetel, `bolehSentuh` selalu true dan perilakunya
    // persis seperti sebelum penjagaan ini ada.
    const tolak = (peristiwa, device) => {
      console.warn(`[socket] DITOLAK ${peristiwa} untuk "${device}" dari ${socket.id}`);
      socket.emit('message', { token: device, message: 'Tidak berwenang atas nomor ini.' });
    };

    // PENYEGARAN TOKEN di tengah koneksi yang hidup.
    //
    // Token diperiksa ULANG per-event (bolehSentuh), termasuk exp-nya. Koneksi
    // socket bisa hidup berjam-jam; tanpa cara memperbarui token, sesi yang
    // panjang akan mulai ditolak begitu token handshake-nya kedaluwarsa — dan
    // token yang diterbitkan SEBELUM sebuah nomor baru dibuat tidak memuat nomor
    // itu, jadi StartConnection untuknya ditolak. Frontend menyegarkan token
    // (mengambil yang baru dari PHP) sebelum tiap aksi dan berkala; di sini token
    // barunya divalidasi lalu menggantikan yang tersimpan. Token tak sah diabaikan
    // diam-diam supaya tak bisa dipakai menurunkan izin.
    socket.on('refresh-token', (t) => {
      if (typeof t === 'string' && periksaToken(t).sah) {
        socket.data.tokenGerbang = t;
      }
    });

    socket.on('StartConnection', data => {
      const token = typeof data === 'object' ? data?.token : data;
      if (!bolehSentuh(socket, token)) return tolak('StartConnection', token);
      return wa.connectToWhatsApp(token, io);
    });
    socket.on('ConnectViaCode', data => {
      const token = typeof data === 'object' ? data?.token : data;
      const phone = typeof data === 'object' ? data?.phone : null;
      if (!bolehSentuh(socket, token)) return tolak('ConnectViaCode', token);
      return wa.connectToWhatsApp(token, io, true, phone);
    });
    // LogoutDevice DESTRUKTIF: ia menghapus folder kredensial, jadi nomornya
    // wajib scan ulang. Ini event yang paling perlu dijaga.
    socket.on('LogoutDevice', device => {
      if (!bolehSentuh(socket, device)) return tolak('LogoutDevice', device);
      return wa.deleteCredentials(device, io);
    });
    socket.on('disconnect', () => console.log('A user disconnected:', socket.id));

    const serverPlugins = await getPluginModules('server');
    for (const { module } of serverPlugins) {
      if (typeof module.onConnection === 'function') {
        try { module.onConnection(socket, io); } catch (e) { console.error('Plugin onConnection error:', e.message); }
      }
    }
  });

  // Alamat bind bisa disetel. Di produksi seharusnya 127.0.0.1 supaya port Node
  // tidak terbuka ke internet dan satu-satunya jalan masuk adalah proksi nginx.
  // Bakunya sengaja dibiarkan seperti perilaku lama (semua antarmuka) agar
  // pemasangan berkas ini tidak diam-diam memutus deployment yang sudah jalan.
  const bindHost = process.env.WA_BIND_HOST || '0.0.0.0';
  server.listen(port, bindHost, () => {
    console.log(`Server running and listening on ${bindHost}:${port}`);
    console.log(`[keamanan] socket.io auth: ${autentikasiAktif() ? 'AKTIF' : 'MATI (WA_SOCKET_SECRET belum disetel)'}`);
    console.log(`[keamanan] /backend-* auth: ${process.env.WA_BACKEND_SECRET ? 'AKTIF' : 'MATI (WA_BACKEND_SECRET belum disetel)'}`);
  });

  db.query("SELECT * FROM wa_devices WHERE status_gerbang = 'Connected'", (err, results) => {
    if (err) {
      console.error('Error executing query:', err);
      return;
    }
    // PEMULIHAN DIBERI FASA, TIDAK SERENTAK.
    //
    // Aslinya seluruh sesi memanggil connectToWhatsApp pada detik yang sama.
    // Digabung dengan tidak adanya penutupan rapi saat proses mati, itulah
    // penjelasan paling pas untuk pola yang terekam di log: 21 perangkat
    // dicabut dalam 38 detik (8 Agu 2026) dan 13 pencabutan dalam satu menit
    // (9 Agu). Mekanismenya: proses mati mendadak -> WhatsApp BELUM tahu
    // koneksinya putus dan masih memegangnya -> semua sesi menyambung ulang
    // serentak -> tiap koneksi baru bentrok dengan pendahulunya sendiri ->
    // `conflict` -> `device_removed`, dan nomornya minta scan ulang.
    //
    // Buktinya: satu token (LaundryBarokah) tercatat tercabut 17 KALI dalam
    // sehari. Perangkat yang benar-benar dicabut WhatsApp tidak bisa menyambung
    // lagi tanpa scan ulang — 17 kali berarti lingkaran sambung-bentrok-cabut,
    // bukan penegakan sepihak dari WhatsApp.
    //
    // Jedanya sengaja tidak seragam: kelipatan tetap membuat seluruh armada
    // tetap berbaris rapi, cuma bergeser. Sedikit acak memecah barisannya.
    let fasa = 0;

    // DITAMBAL: aslinya ada penjaga /^\d+$/ yang hanya menyambungkan ulang
    // device yang namanya ANGKA SEMUA. Device bernama huruf (mis. Test1)
    // tidak pernah dipulihkan setelah restart, padahal statusnya di database
    // tetap tertulis 'Connected' — jadi sesinya mati diam-diam dan semua
    // pesan masuk hilang tanpa jejak. Nama device tidak harus berupa nomor.
    const dariDb = results.map(row => row.nama).filter(Boolean);

    // DITAMBAH (issue pemulihan otomatis #1): device yang sedang menyambung ulang saat
    // gateway mati (berkas status reconnecting / slow-retry) ikut dipulihkan.
    // Status DB-nya 'Disconnect' karena tangga backoff sudah habis, jadi kueri
    // di atas melewatkannya. Status DB sengaja tidak diubah supaya panel tetap
    // jujur. Device yang butuh manusia (qr / needs-manual) TIDAK diambil.
    const dariStatus = wa.tokenSedangPulih().filter(t => !dariDb.includes(t));

    for (const number of [...dariDb, ...dariStatus]) {
      fasa += 1500 + Math.floor(Math.random() * 1500);
      setTimeout(() => wa.connectToWhatsApp(number), fasa);
    }

    console.log(`[boot] ${dariDb.length + dariStatus.length} sesi dipulihkan berfasa (${dariDb.length} dari DB, ${dariStatus.length} dari status sedang-pulih${dariStatus.length ? ': ' + dariStatus.join(', ') : ''}), rampung dalam ~${Math.round(fasa / 1000)} detik`);
  });
})();
