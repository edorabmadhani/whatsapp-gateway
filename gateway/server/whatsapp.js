import { Boom } from '@hapi/boom';
import makeWASocket, {
  Browsers,
  fetchLatestBaileysVersion,
  useMultiFileAuthState,
  makeCacheableSignalKeyStore,
  DisconnectReason,
  getUrlInfo,
  generateWAMessage,
  encodeNewsletterMessage,
  proto,
  downloadContentFromMessage,
  isJidNewsletter,
  isJidStatusBroadcast
} from 'baileys';
import axios from 'axios';
import path from 'path';
import { Jimp, HorizontalAlign, VerticalAlign } from 'jimp';
import { dbQuery } from './database/index.js';
import { callHook } from './pluginLoader.js';
import fs from 'fs';
import QRCode from 'qrcode';
import HttpsProxyAgentPkg from 'https-proxy-agent';

const { HttpsProxyAgent } = HttpsProxyAgentPkg;

// Proxy egress: VM tempat gerbang ini berjalan tidak punya egress langsung,
// jadi koneksi WebSocket + fetch Baileys ke WhatsApp WAJIB lewat proxy dari
// env (HTTPS_PROXY). Tanpa ini TLS ke web.whatsapp.com diintersep dan mati
// dengan "wrong version number". Di server normal (egress langsung) env-nya
// kosong dan perilaku kembali seperti semula.
const WA_PROXY_URL = process.env.HTTPS_PROXY || process.env.https_proxy || '';
const waProxyAgent = WA_PROXY_URL ? new HttpsProxyAgent(WA_PROXY_URL) : undefined;
import {
    isExistsEqualCommand,
    isExistsContainCommand,
    getUrlWebhook,
	getDevice,
  } from './database/model.js';
const sock = {}, qrcode = {}, pairingCode = {}, intervalStore = {};
const retryCount = {};
const MAX_RETRIES = 5;
const BACKOFF_MS = [10000, 30000, 60000, 120000, 300000];
// Penghitung restart 515 per token. Pairing normal butuh 1 restart; 515 yang
// BERULANG menandai sesi yang tak kunjung stabil, dan tanpa batas ia jadi loop
// sambung-tiap-500ms yang tak berujung. Ambang 5 memberi ruang untuk beberapa
// restart sah sambil tetap memutus loop.
const restart515 = {};
const MAX_515 = 5;
// COBA ULANG PELAN setelah tangga backoff habis (issue pemulihan otomatis #1).
//
// Dulu, setelah MAX_RETRIES gagal, gerbang berhenti total dan menunggu orang.
// Prosesnya tetap hidup dan handshake socket.io tetap sehat, jadi loop penjaga
// dan hook kesehatan sama-sama diam: gangguan jaringan >~9 menit (mis. saat VM
// baru boot) membuat nomor mati sampai ada yang menyambungkan manual. Sekarang
// kode yang kemungkinan transient dicoba lagi tiap SLOW_RETRY_MS. Kode yang
// memang butuh manusia (401, 403, 405, 411, 440, 515 berulang) tetap berhenti.
const SLOW_RETRY_MS = 15 * 60 * 1000;
// STATUS WA DI DISK, untuk dibaca hook kesehatan dari luar chroot.
//
// Satu berkas JSON per device di WA_STATUS_DIR (default di bawah storage/,
// yang di-bind-mount ke data/storage/ di host). Isinya:
// - `state`: connected | reconnecting | slow-retry | qr | needs-manual
// - `code`, `note`: kode disconnect terakhir dan catatannya
// - `since`: sejak kapan device ini TIDAK tersambung tanpa jeda (untuk
//   `connected`: sejak kapan tersambung). Inilah yang dibaca hook.
// - `state_since`: sejak kapan state persis ini berlaku (diagnostik)
// - `at`: penulisan terakhir
//
// `since` sengaja TIDAK di-reset saat state berganti di antara state
// tak-tersambung (issue pemulihan otomatis #1, PR #2): putaran coba ulang
// pelan berganti reconnecting -> slow-retry tiap ±15 menit, dan kalau `since`
// ikut ter-reset, ambang "terjebak 30 menit" di hook tidak pernah tercapai.
const WA_STATUS_DIR = process.env.WA_STATUS_DIR || '/app/storage/wa-status';
const STATE_SEDANG_PULIH = new Set(['reconnecting', 'slow-retry']);
function berkasStatusWa(token) {
  return path.join(WA_STATUS_DIR, `${String(token).replace(/[^A-Za-z0-9_.-]/g, '_')}.json`);
}
function tulisStatusWa(token, state, code = null, note = '') {
  try {
    fs.mkdirSync(WA_STATUS_DIR, { recursive: true });
    const file = berkasStatusWa(token);
    const now = new Date().toISOString();
    let since = now;
    let stateSince = now;
    try {
      const lama = JSON.parse(fs.readFileSync(file, 'utf8'));
      if (lama && lama.state === state) {
        stateSince = lama.state_since || lama.since || now;
      }
      const lamaTersambung = lama?.state === 'connected';
      const baruTersambung = state === 'connected';
      if (lama?.since && lamaTersambung === baruTersambung) since = lama.since;
    } catch {}
    const tmp = `${file}.tmp`;
    fs.writeFileSync(tmp, JSON.stringify({ token, state, code: code ?? null, note, since, state_since: stateSince, at: now }));
    fs.renameSync(tmp, file);
  } catch (e) {
    console.error(`[${token}] gagal menulis status WA:`, e?.message ?? e);
  }
}
function hapusStatusWa(token) {
  try { fs.rmSync(berkasStatusWa(token), { force: true }); } catch {}
}
// Device yang terakhir tercatat sedang menyambung ulang (reconnecting /
// slow-retry). Dipakai boot di server.js: device ini berstatus 'Disconnect'
// di DB (ditulis saat tangga backoff habis), jadi kueri boot yang hanya
// mengambil status_gerbang='Connected' akan melewatkannya, dan nomornya mati
// diam-diam setelah gateway atau VM restart.
function tokenSedangPulih() {
  const hasil = [];
  try {
    for (const nama of fs.readdirSync(WA_STATUS_DIR)) {
      if (!nama.endsWith('.json')) continue;
      try {
        const s = JSON.parse(fs.readFileSync(path.join(WA_STATUS_DIR, nama), 'utf8'));
        if (s && s.token && STATE_SEDANG_PULIH.has(s.state)) hasil.push(String(s.token));
      } catch {}
    }
  } catch {}
  return hasil;
}
let userIdDB;
import webp from 'webp-wasm';
import { setStatus } from './database/index.js';
import { IncomingMessage } from './controllers/incomingMessage.js';
import {
    formatReceipt,
    getSavedPhoneNumber,
    prepareMediaMessage,
	Button,
	formatButtonMsg,
	Section,
	formatListMsg
  } from './lib/helper.js';
import MAIN_LOGGER from './lib/pino.js';
import { credPath } from './lib/paths.js';
import NodeCache from 'node-cache';
const logger = MAIN_LOGGER.child({});
const msgRetryCounterCache = new NodeCache();
import { ulid } from "ulid";
  let io = null;

  function setSocketIO(ioInstance) {
    io = ioInstance;
  }
  // Nomor urut permintaan penautan per token; lihat PENJAGA SESI USANG.
  const generasiSesi = {};
  // Token yang kode pairing-nya sedang/sudah diminta. Per-TOKEN, bukan per
  // panggilan: dua panggilan konkuren untuk token sama harus berbagi keadaan
  // ini, kalau tidak masing-masing meminta kode sendiri dan yang tampil di
  // layar berganti-ganti.
  const pairingDimintaToken = {};

  const connectToWhatsApp = async (token, socket = null, usePairingCode = false, phoneOverride = null) => {

  // DITAMBAL (8 Agu 2026): PENJAGA SESI USANG.
  //
  // Satu token bisa dimintai penautan beberapa kali dalam hitungan detik —
  // membuka dialog memulai sesi QR, menekan "Minta kode" memulai sesi pairing,
  // dan `siapkan` bisa menambah satu lagi. Tanpa penjaga ini, sesi-sesi itu
  // saling menghapus kredensial: kode yang tampil di layar milik sesi yang
  // kredensialnya sudah dibuang sesi berikutnya, dan HP menjawab
  // "couldn't link device".
  //
  // Lebih parah lagi, sesi lama yang mati karena kehilangan kredensial ikut
  // menulis penanda `.logged-out` — penanda itu lalu membuat permintaan
  // BERIKUTNYA membuang kredensial yang baru saja dibuat. Satu tabrakan
  // beranak jadi rantai kegagalan yang tak putus.
  //
  // Sesi yang sudah digantikan permintaan lebih baru wajib DIAM: tidak
  // menerbitkan QR, tidak mengubah status, tidak menulis penanda apa pun.
  const generasiSaya = (generasiSesi[token] = (generasiSesi[token] || 0) + 1);
  const sesiUsang = () => generasiSesi[token] !== generasiSaya;


  const deviceRows = await dbQuery('SELECT id FROM wa_devices WHERE nama = ?', [token])
  // Bedakan "database tidak terbaca" dari "device memang tidak ada". Kalau
  // disamakan, satu kedipan MySQL membuat SEMUA device dilaporkan hilang —
  // dan pada boot reconnect itu berarti seluruh nomor diam-diam tidak
  // tersambung ulang, tanpa satu pun galat yang naik ke permukaan.
  if (deviceRows.gagal) {
    console.error(`[${token}] database tidak dapat dibaca saat mencari device — penautan dibatalkan, akan dicoba lagi`)
    return { status: false, message: 'Database unavailable, try again' }
  }
  if (!deviceRows.length) return { status: false, message: 'Device not found' }
  // DANWA satu pemilik: tidak ada kolom user_id. Nilai ini hanya mengalir
  // ke tabel chat_sessions yang dipensiunkan; dipertahankan agar tanda tangan
  // pemanggil lama tidak berubah.
  userIdDB = deviceRows[0].id;

  // DITAMBAL: permintaan pairing lewat NOMOR selalu dimulai dari keadaan
  // bersih. Percobaan pairing yang gagal meninggalkan creds.json setengah jadi;
  // percobaan berikutnya memuatnya lagi lalu ditolak 401 sebelum sempat meminta
  // kode — lingkaran yang tak pernah putus. Dibersihkan DI SINI, sinkron dan
  // tepat sebelum state dimuat, bukan lewat perintah terpisah yang balapan
  // dengan sesi baru. Hanya untuk pairing kode, dan hanya bila tidak ada sesi
  // hidup yang bisa dirusak.
  // Syaratnya BUKAN "tidak ada socket": socket MATI dari percobaan sebelumnya
  // tetap tersisa di memori, sehingga pembersihan terlewat dan kredensial basi
  // termuat lagi → 401 sebelum sempat meminta kode. Yang menandakan sesi benar-
  // benar hidup adalah adanya identitas terautentikasi (user.id) — itu yang
  // dilindungi; selebihnya dibersihkan.
  if (usePairingCode && !sock[token]?.user?.id) {
    try {
      fs.rmSync(credPath(token), { recursive: true, force: true });
      console.log(`[${token}] kredensial lama dibuang sebelum pairing kode`);
    } catch (e) {
      console.error(`[${token}] gagal membuang kredensial lama:`, e?.message || e);
    }
  }

  // DITAMBAL: kredensial yang TERBUKTI MATI harus dibuang sebelum state dimuat.
  // Saat HP melakukan logout, server membalas 401 dan penanganan di bawah
  // sengaja MENYIMPAN kredensialnya (supaya 401 sesaat tidak menghapus sesi
  // yang masih baik). Akibatnya kredensial mati itu tinggal selamanya: tiap
  // permintaan QR memuatnya lagi, mencoba melanjutkan sesi yang sudah mati,
  // kena 401, lalu berhenti TANPA PERNAH menerbitkan QR — pengguna terjebak.
  //
  // Syaratnya BUKAN sekadar "tidak ada socket": saat gerbang boot, semua device
  // disambungkan ulang tanpa socket sama sekali, jadi syarat itu akan menghapus
  // kredensial SELURUH nomor tiap restart. Karena itu dipakai penanda yang
  // ditulis tepat ketika 401 terjadi — hanya yang terbukti mati yang dibuang.
  const penandaMati = credPath(token, '.logged-out');
  //
  // SYARAT SOCKET DIBUANG (8 Agu 2026). Sebelumnya masih ada
  // `!sock[token]?.user?.id`, dan itu justru mengunci nomor yang paling perlu
  // dipulihkan: saat 401 terjadi, objek socket lama TETAP tersimpan di memori
  // lengkap dengan identitasnya. Syaratnya jadi bernilai salah, pembersihan
  // dilewati, kredensial mati dimuat lagi, 401 lagi — selamanya. Nomor hanya
  // bisa pulih kalau gerbang kebetulan sempat restart.
  //
  // Penandanya sendiri sudah cukup jadi bukti: ia HANYA ditulis saat 401, dan
  // DIHAPUS begitu koneksi berhasil terbuka. Sesi yang masih hidup tidak pernah
  // punya penanda ini, jadi tidak ada lagi yang perlu dilindungi.
  // Kredensial SETENGAH JADI juga harus dibuang, bukan cuma yang bertanda mati.
  //
  // Sesi pairing yang batal di tengah jalan meninggalkan `creds.json` dengan
  // `registered: false` — tidak bisa dipakai melanjutkan sesi, tapi juga belum
  // pernah menghasilkan 401 sehingga belum bertanda. Akibatnya permintaan
  // BERIKUTNYA habis terpakai hanya untuk memunculkan 401 dan menulis penanda,
  // dan pengguna harus menekan tombolnya dua kali tanpa tahu kenapa.
  const belumTerdaftar = (() => {
    try {
      const berkas = credPath(token, 'creds.json');
      if (!fs.existsSync(berkas)) return false;
      const isi = JSON.parse(fs.readFileSync(berkas, 'utf8'));
      // `registered` SAJA adalah premis yang SALAH untuk Baileys 7.
      //
      // Di seluruh pustaka, `creds.registered = true` hanya ditetapkan di SATU
      // tempat: lib/Socket/messages-recv.js, di dalam cabang
      // `link_code_companion_reg` — yaitu jalur pairing KODE. Jalur scan QR
      // berakhir di `configureSuccessfulPairing`, yang mengembalikan
      // { account, me, signalIdentities, platform } TANPA `registered`.
      //
      // Akibatnya sesi yang ditaut lewat QR selamanya bernilai `registered:false`,
      // dan penjaga ini menghapus folder sesinya SETIAP kali connectToWhatsApp
      // dipanggil — termasuk pada boot reconnect, yang berjalan untuk setiap
      // nomor berstatus Connected. Satu restart = seluruh nomor hasil QR minta
      // scan ulang.
      //
      // Diperiksa pada 7 creds.json sungguhan di mesin ini: KETUJUHNYA bernilai
      // registered:false padahal `me.id` terisi — bukti bahwa sesinya memang
      // sudah tertaut.
      //
      // `me.id` adalah bukti "pernah tertaut" yang berlaku di KEDUA jalur, sebab
      // `initAuthCreds` sama sekali tidak punya `me`. Yang benar-benar setengah
      // jadi — pairing yang batal di tengah — tidak punya `registered` MAUPUN
      // `me.id`, jadi tetap dibuang seperti maksud asli tambalan ini.
      return !(isi?.registered === true || isi?.me?.id);
    } catch (e) {
      // Berkas ada tapi tidak terbaca/rusak — tidak mungkin dipakai melanjutkan
      // sesi, jadi lebih baik dibuang daripada bikin 401 yang membingungkan.
      return true;
    }
  })();

  if (fs.existsSync(penandaMati) || belumTerdaftar) {
    try {
      fs.rmSync(credPath(token), { recursive: true, force: true });
      console.log(`[${token}] kredensial ${belumTerdaftar ? 'setengah jadi' : 'mati (401)'} dibuang — QR baru bisa terbit`);
    } catch (e) {
      console.error(`[${token}] gagal membuang kredensial mati:`, e?.message || e);
    }
  }

  const { state, saveCreds } = await useMultiFileAuthState(credPath(token));
  const keyStore = makeCacheableSignalKeyStore(state.keys, logger);
  let { version, isLatest } = await fetchLatestBaileysVersion().catch(() => ({ version: null, isLatest: false }));
  // Di VM tanpa egress langsung, pengambilan versi terbaru bisa gagal dan
  // Baileys jatuh ke versi bawaan pustaka (2.3000.1035194821) yang sudah
  // DITOLAK WhatsApp (koneksi diputus dengan code 405). Pakai versi WA Web
  // terkini yang diketahui sebagai cadangan.
  if (!version || version.join('.') === '2.3000.1035194821') version = [2, 3000, 1056554060];

  console.log(`Using WA v${version.join('.')}. isLatest: ${isLatest}`);

  const checkConnectionStatus = async (connection) => {
    try {
      if (!connection?.user?.id) return false;
      const jid = `${connection.user.id.split(':')[0]}@s.whatsapp.net`;
      // TIMEOUT WAJIB. connectionOptions menyetel `defaultQueryTimeoutMs:
      // undefined`, dan di Baileys itu berarti fetchStatus jalan TANPA timer sama
      // sekali (Utils/generics: promiseTimeout(ms) yang tidak pakai timer bila
      // !ms). Pada socket yang open-tapi-bisu — server berhenti menjawab tanpa
      // menutup ws — fetchStatus MENGGANTUNG SELAMANYA. Karena probe ini dipanggil
      // di awal SETIAP attemptConnection, gantungnya ikut membekukan seluruh
      // proses reconnect: nomor tampak "menyambung" tanpa pernah selesai, dan
      // permintaan kirim yang menunggu koneksi ikut beku. Probe keaktifan tidak
      // boleh bisa menggantung; 10 detik jauh lebih dari cukup untuk satu iq.
      await Promise.race([
        connection.fetchStatus(jid),
        new Promise((_, reject) => setTimeout(() => reject(new Error('cek koneksi timeout')), 10_000)),
      ]);
      return true;
    } catch {
      return false;
    }
  };

  // Kode pairing diminta SEKALI per pemanggilan connectToWhatsApp.
  //
  // Setelah requestPairingCode sukses, WhatsApp mengirim stream:error 515
  // (restart required) — itu BAGIAN NORMAL dari pairing. 515 memicu
  // attemptConnection() lagi; karena blok requestPairingCode ada di dalamnya,
  // tanpa penjaga ini ia meminta kode BARU tiap reconnect → kode di layar
  // berganti tiap 3-4 detik ("refresh terus") dan yang diketik user langsung
  // basi → "couldn't link device". Kunci (state) tetap sama melewati 515, jadi
  // kode pertama tetap sah; tidak boleh diminta ulang.
  // Dibersihkan tiap permintaan penautan BARU yang sah, supaya klik ulang
  // pengguna tetap bisa menghasilkan kode.
  delete pairingDimintaToken[token];

  const attemptConnection = async () => {
    try {
      // DUA TINGKAT KEHIDUPAN, sengaja.
      //
      // checkConnectionStatus adalah bukti KUAT: satu round-trip fetchStatus.
      // Tapi ia bisa gagal SESAAT untuk soket yang sebenarnya sehat — timeout
      // (di bawah beban, mis. halaman /nomor menembak StartConnection untuk
      // banyak nomor sekaligus) atau iq ditolak sementara. Kalau probe yang
      // gagal itu langsung dipakai sebagai izin untuk MEROBOHKAN soket lalu
      // membuat yang baru, dua koneksi satu kredensial sesaat berbarengan ->
      // conflict -> device_removed. Itu persis pola gerombolan pencabutan yang
      // muncul tanpa restart: beberapa nomor tersambung-tapi-belum-bernomor
      // ditembak StartConnection serentak dari halaman /nomor.
      //
      // ws.isOpen adalah bukti LEMAH tapi menentukan: kalau websocket-nya masih
      // terbuka, koneksinya BELUM mati — pemanggil (yang cuma ingin identitas
      // nomor) tidak boleh merobohkannya. Baru kalau ws memang sudah tertutup DAN
      // probe gagal, soketnya benar-benar mati dan layak disambung ulang.
      const soketAda = sock[token];
      const hidupKuat = soketAda && (await checkConnectionStatus(soketAda));
      const hidupLemah = soketAda?.ws?.isOpen === true;

      if (soketAda && (hidupKuat || hidupLemah)) {
		  console.log(hidupKuat ? 'Connection is active' : 'Connection ws masih terbuka — tidak dirobohkan');
		  const userId = `${sock[token].user.id.split(':')[0]}@s.whatsapp.net`;
		  const ppUrl = await getPpUrl(token, userId);
		  socket?.emit('connection-open', { token, user: sock[token].user, ppUrl });
		  delete qrcode[token];
		  delete pairingCode[token];
		  if (intervalStore[token]) { clearInterval(intervalStore[token]); delete intervalStore[token]; }
		  return { status: true, message: 'Already connected' };
		} else {
		  console.log('Connection is not active, attempting to reconnect');
		}
    } catch (error) {
      console.error('Error checking existing connection:', error);
      socket?.emit('message', { token, message: 'Connecting.. (1)..' });
    }

    // Ambil konfigurasi device DULU — ini satu-satunya await sebelum socket
    // dibuat. Menutup socket lama dan membuat socket baru HARUS terjadi TANPA
    // await di antaranya: kalau ada await di sela, dua panggilan
    // connectToWhatsApp yang berdekatan (mis. sesi QR lalu sesi pairing) bisa
    // saling menyalip dan meninggalkan socket yatim yang tak pernah tertutup.
    const getDeviceAll = await getDevice(token);
    const markOnline = !!(getDeviceAll && getDeviceAll[0] && getDeviceAll[0].set_available !== 0);

    // BATALKAN DIRI kalau sudah digantikan permintaan yang lebih baru.
    //
    // Generasi dinaikkan SINKRON di awal fungsi, tapi antara titik itu dan sini
    // ada beberapa await (getDevice, fetchLatestBaileysVersion,
    // checkConnectionStatus) yang bisa membalik urutan penyelesaian. Tanpa cek
    // ini, panggilan USANG bisa menyusul: ia men-teardown socket milik generasi
    // BARU yang sudah tersambung, lalu menimpa sock[token] dengan miliknya
    // sendiri. Socket itu memang hidup, tapi seluruh event-nya dibungkam guard
    // sesiUsang di connection.update — jadi 'open' tak pernah diproses, status
    // tak pernah jadi Connected, dan nomor SEHAT tampak macet selamanya.
    if (sesiUsang()) {
      console.log(`[${token}] panggilan penautan dibatalkan: sudah digantikan permintaan lebih baru`);
      return { status: false, message: 'Superseded by newer connect request' };
    }

    if (sock[token]) {
      // removeAllListeners DULU: supaya close() tidak memicu cabang
      // connection.update{close} yang menulis .logged-out lalu memicu wipe
      // kredensial pairing yang baru saja terbit.
      try { sock[token].ev.removeAllListeners(); } catch {}
      try {
        // end(), BUKAN cek ws.readyState.
        //
        // Kode lama: `if (wsLama.readyState === 0 || wsLama.readyState === 1)
        // wsLama.close()`. Itu TIDAK PERNAH menutup apa pun. `sock[token].ws`
        // adalah WebSocketClient pembungkus Baileys, dan ia TIDAK punya properti
        // `readyState` — readyState ada di `ws.socket` (WebSocket mentah di
        // dalamnya). Jadi `wsLama.readyState` selalu undefined, `undefined ===
        // 0/1` selalu false, dan close() dilewati di SETIAP penggantian socket.
        // Socket lama tetap hidup dan terautentikasi: dua koneksi satu kredensial
        // → conflict → device_removed → nomor minta scan ulang. Terverifikasi
        // dari sumber pustaka: node_modules/baileys/lib/Socket/Client/websocket.js
        // hanya mengekspos getter isOpen/isClosed/isConnecting, bukan readyState.
        //
        // Dipakai end(), bukan ws.close() telanjang: end() JUGA membersihkan
        // timer keepAlive (kalau tidak, socket hantu tetap mengirim keepalive
        // tiap 20 detik dan tak pernah dianggap idle), idempoten (guard internal
        // `closed`), dan menutup ws lewat isClosed/isClosing yang memang bekerja.
        // TIDAK di-await: penutupan socket lama dan pembuatan socket baru harus
        // tanpa await di antaranya (lihat komentar di atas); bagian sinkron end()
        // sudah menutup listener & timer seketika, sisanya rampung di tick berikut.
        sock[token].end(new Error('digantikan koneksi baru'));
      } catch {}
    }

    const connectionOptions = {
      version,
      logger,
      fireInitQueries: false,
      printQRInTerminal: false,
      auth: { creds: state.creds, keys: keyStore },
      browser: Browsers.macOS('Safari'),
      markOnlineOnConnect: markOnline,
      generateHighQualityLinkPreview: true,
      connectTimeoutMs: 30_000,
      defaultQueryTimeoutMs: undefined,
      keepAliveIntervalMs: 20_000,
      emitOwnEvents: false,
      retryRequestDelayMs: 2000,
      qrTimeout: 60000,
      ...(waProxyAgent ? { agent: waProxyAgent, fetchAgent: waProxyAgent } : {}),
	  shouldIgnoreJid: jid => isJidNewsletter(jid) || isJidStatusBroadcast(jid),
    };

    // `socketSaya` mengikat handler di bawah ke socket YANG INI, bukan ke
    // nomor generasi. Bindingnya per-pemanggilan attemptConnection (termasuk
    // pemanggilan ulang setelah stream:error 515), jadi tiap handler memegang
    // rujukan ke socket-nya sendiri. Dipakai penjaga di connection.update.
    const socketSaya = (sock[token] = makeWASocket(connectionOptions));

    if (sock[token]?.ws?.on) {
      sock[token].ws.on('CB:iq', async (frame) => {
        try {
          if (frame.attrs.type === 'error' && frame.content) {
            const errorNode = Array.isArray(frame.content) ? frame.content.find(c => c.tag === 'error') : null;
            if (errorNode && errorNode.attrs && errorNode.attrs.code === '429') {
              console.log('Rate limit error 429 detected via IQ stanza listener.');
              socket?.emit('rate-limit', {
                token,
                message: 'You have made too many requests. Please wait a while before trying again.'
              });
            }
          }
        } catch (e) {
          console.error('Error processing IQ stanza for rate limit check:', e);
        }
      });
    }

    sock[token].ev.on('connection.update', async (update) => {
	  const { connection, lastDisconnect, qr } = update

	  // Sesi ini sudah digantikan permintaan penautan yang lebih baru. Diam
	  // total: menerbitkan QR dari sesi usang membingungkan pengguna, dan
	  // menulis penanda mati dari sini akan merusak sesi yang sedang berjalan.
	  //
	  // DITAMBAL: syarat generasi SAJA membungkam socket yang masih SEHAT.
	  // `generasiSesi[token]` dinaikkan di awal SETIAP connectToWhatsApp —
	  // termasuk panggilan yang tidak pernah sampai membuat socket: device
	  // tidak ditemukan, batal-diri karena kalah generasi, atau sekadar
	  // connectWaBeforeSend yang niatnya cuma mengirim pesan. Halaman /nomor
	  // pun memanggilnya otomatis. Begitu generasi naik, handler milik socket
	  // yang sedang hidup ikut dibungkam SELAMANYA: cabang `close` tidak
	  // pernah jalan, jadi tidak ada reconnect, tidak ada backoff, dan
	  // `devices.status` tetap tertulis 'Connected' padahal nomor sudah putus.
	  // Itu persis gejala "sesi mati diam-diam".
	  //
	  // Yang membuktikan sebuah handler benar-benar sudah tidak berlaku bukan
	  // nomor generasi, melainkan kenyataan bahwa socket-nya SUDAH DIGANTI di
	  // `sock[token]`. Identitas objek tidak bisa dibohongi, dan `sock[token]`
	  // hanya ditulis di dua tempat: pembuatan socket di atas, dan
	  // `initialize()` yang menyetelnya `undefined` — keduanya berarti handler
	  // ini memang sudah yatim.
	  //
	  // Definisi `sesiUsang()` sengaja TIDAK diubah: ia juga dibaca penjaga
	  // batal-diri dan penjaga kode pairing usang, yang keduanya memang harus
	  // memakai nomor generasi.
	  if (sesiUsang() && sock[token] !== socketSaya) {
		return
	  }

	  if (qr) {
		try {
		  const url = await QRCode.toDataURL(qr)
		  qrcode[token] = url
		  socket?.emit('qrcode', { token, data: url, message: 'Scan this QR code with your WhatsApp' })
		} catch {}
		tulisStatusWa(token, 'qr', null, 'menunggu scan QR / kode pairing')
	  }

	  if (connection === 'close') {
		const code = lastDisconnect?.error?.output?.statusCode
		const isLoggedOut = code === DisconnectReason.loggedOut
		if (intervalStore[token]) { clearTimeout(intervalStore[token]); delete intervalStore[token] }

		if (isLoggedOut) {
		  retryCount[token] = 0
		  setStatus(token, 'Disconnect')
		  socket?.emit('message', { token, message: 'Connection closed by server (401). Credentials preserved; manual reconnect or scan QR required.' })
		  socket?.emit('logged-out', { token })
		  // DITAMBAL: tandai bahwa kredensial ini terbukti mati. Kredensialnya tetap
		  // disimpan (401 sesaat tidak boleh menghapus sesi yang masih baik), tapi
		  // permintaan penautan berikutnya akan membuangnya lebih dulu supaya QR
		  // bisa terbit. Penanda ditaruh di disk, bukan di memori, agar bertahan
		  // melewati restart gerbang.
		  try { fs.writeFileSync(credPath(token, '.logged-out'), new Date().toISOString()) } catch {}
		  // Socket mati dibuang dari memori. Kalau dibiarkan, identitas sesi lama
		  // masih terbaca pada percobaan berikutnya dan membuat gerbang mengira
		  // nomor ini masih hidup.
		  try { delete sock[token] } catch {}
		  tulisStatusWa(token, 'needs-manual', 401, 'logged out (401) — perlu scan QR ulang')
		  console.log(`[${token}] server returned loggedOut (401). Credentials kept + ditandai mati; menunggu penautan ulang.`)
		  return
		}

		// CONFLICT / KONEKSI DIGANTIKAN (440) — BERHENTI, JANGAN SAMBUNG ULANG.
		//
		// 440 berarti koneksi LAIN memakai kredensial ini mengambil alih. Kode
		// lama menjatuhkannya ke tangga reconnect umum di bawah: tunggu 10 detik
		// lalu sambung lagi dengan kredensial yang sama = MEREBUT BALIK sesi yang
		// baru diambil pihak lain -> conflict lagi -> perang ping-pong tiap 10
		// detik. Lebih buruk: tiap kali menang (status 'open') retryCount di-reset
		// ke 0, jadi batas MAX_RETRIES TIDAK PERNAH mengikat dalam perang
		// menang-kalah. Inilah yang mengubah SATU conflict jadi 17x pencabutan
		// sehari di log.
		//
		// Jalan keluar yang benar: menyerah. Satu penggantian tidak boleh jadi
		// perang. Kalau penggantinya adalah proses gerbang KEDUA (hazard yang
		// terdokumentasi), memutus perang dari sisi sini mencegah eskalasi jadi
		// device_removed; proses gandanya tetap harus dimatikan secara operasional.
		if (code === DisconnectReason.connectionReplaced) {
		  retryCount[token] = 0
		  restart515[token] = 0
		  setStatus(token, 'Disconnect')
		  socket?.emit('message', { token, message: 'Koneksi digantikan sesi lain (440). Tidak menyambung ulang otomatis — sambungkan manual. Pastikan tak ada gerbang/klien kedua memakai nomor ini.' })
		  socket?.emit('connection-replaced', { token })
		  try { delete sock[token] } catch {}
		  tulisStatusWa(token, 'needs-manual', 440, 'koneksi digantikan sesi lain (440) — pastikan tidak ada gerbang/klien kedua, lalu sambungkan manual')
		  console.log(`[${token}] connectionReplaced (440) — BERHENTI, tidak auto-reconnect (cegah perang merebut-balik).`)
		  return
		}

		if (code === 515) {
		  // Restart 515 DIHITUNG dan DIBATASI, timernya DISIMPAN.
		  //
		  // Kode lama: setTimeout tanpa disimpan, tanpa dihitung — 515 berulang
		  // jadi loop sambung-tiap-500ms tak berujung, dan timernya tak bisa
		  // dibatalkan saat sesi diganti. Pairing normal cuma butuh 1 restart.
		  restart515[token] = (restart515[token] || 0) + 1
		  if (restart515[token] > MAX_515) {
			restart515[token] = 0
			setStatus(token, 'Disconnect')
			socket?.emit('message', { token, message: `Restart berulang (515) ${MAX_515}x tanpa stabil — berhenti. Sambungkan manual.` })
			tulisStatusWa(token, 'needs-manual', 515, `restart 515 berulang ${MAX_515}x — sambungkan manual`)
			console.log(`[${token}] 515 berulang ${MAX_515}x — berhenti, tidak lanjut loop.`)
			return
		  }
		  intervalStore[token] = setTimeout(() => attemptConnection(), 500)
		  return
		}

		retryCount[token] = (retryCount[token] || 0) + 1
		if (retryCount[token] > MAX_RETRIES) {
		  // PENYAPU KREDENSIAL RUSAK, pengganti yang hilang saat predikat
		  // `belumTerdaftar` dipersempit.
		  //
		  // Dulu `registered !== true` tanpa sengaja berfungsi sebagai penyapu:
		  // kredensial rusak apa pun terbuang pada permintaan penautan
		  // berikutnya. Setelah dipersempit ke `me.id`, sesi yang PERNAH tertaut
		  // lalu rusak tidak lagi tersapu — dan penanda `.logged-out` hanya
		  // ditulis untuk kode 401, sehingga kode fatal lain (440
		  // connectionReplaced, 403 forbidden, 411 multideviceMismatch,
		  // 500 badSession) akan mengunci nomornya PERMANEN.
		  //
		  // PENANDA `.logged-out` HANYA untuk kode yang benar-benar berarti
		  // kredensial MATI. Penanda ini menyebabkan permintaan penautan berikutnya
		  // MENGHAPUS folder kredensial — jadi menuliskannya untuk kode transient
		  // memaksa scan QR ulang atas sesi yang sebenarnya masih sah.
		  //
		  // Kode lama `code !== loggedOut` menulis penanda untuk SEMUA kode selain
		  // 401 — termasuk 408 (jaringan putus) dan 500 (badSession, sering cuma
		  // gangguan dekripsi sesaat). Outage jaringan >~8 menit sudah cukup
		  // menghabiskan 5 percobaan dan MENGHAPUS kredensial sehat.
		  //
		  // 440 tidak sampai ke sini (ditangani cabang connectionReplaced di atas).
		  // Yang benar-benar mati dan wajib scan ulang: 403 forbidden (akun
		  // dibatasi), 411 multideviceMismatch. Sisanya berhenti tanpa menghapus.
		  const kredensialMati = code === DisconnectReason.forbidden
		    || code === DisconnectReason.multideviceMismatch
		  if (kredensialMati) {
		    try {
		      fs.writeFileSync(credPath(token, '.logged-out'), new Date().toISOString())
		      console.log(`[${token}] reconnect habis (kode ${code}) — kredensial ditandai mati supaya bisa ditaut ulang`)
		    } catch {}
		  } else {
		    console.log(`[${token}] reconnect habis (kode ${code}) — kredensial DIPERTAHANKAN (kemungkinan transient); sambungkan manual`)
		  }
		  setStatus(token, 'Disconnect')
		  socket?.emit('reconnect-exhausted', { token })
		  retryCount[token] = 0

		  // 405 = WhatsApp menolak versi WA Web gerbang. Menyambung ulang tidak
		  // menolong dan memperpanjang penolakan; yang perlu adalah memperbarui
		  // fallback versi lalu restart gateway. Jadi berhenti, seperti 403/411.
		  const versiDitolak = code === 405
		  if (kredensialMati || versiDitolak) {
		    tulisStatusWa(token, 'needs-manual', code ?? null, versiDitolak
		      ? 'WhatsApp menolak versi WA Web (405) — perbarui fallback versi di whatsapp.js, restart gateway'
		      : `kredensial mati (kode ${code}) — perlu scan QR ulang`)
		    socket?.emit('message', { token, message: `Reconnect failed after ${MAX_RETRIES} attempts (code: ${code}). Manual intervention needed.` })
		    console.log(`[${token}] reconnect exhausted after ${MAX_RETRIES} attempts. Last code: ${code}`)
		    return
		  }

		  // Kode lain (408, 428, 500, 503, tanpa kode, ...) kemungkinan transient:
		  // jadwalkan coba ulang pelan, jangan berhenti. Timer disimpan di
		  // intervalStore supaya dibatalkan oleh close/open berikutnya, dan
		  // dilewati kalau sesi ini sudah digantikan penautan yang lebih baru.
		  const menit = Math.round(SLOW_RETRY_MS / 60000)
		  tulisStatusWa(token, 'slow-retry', code ?? null, `reconnect habis ${MAX_RETRIES}x — dicoba lagi tiap ${menit} menit`)
		  socket?.emit('message', { token, message: `Reconnect gagal ${MAX_RETRIES}x (kode ${code}). Dicoba lagi otomatis dalam ${menit} menit.` })
		  console.log(`[${token}] reconnect exhausted after ${MAX_RETRIES} attempts (code ${code}) — coba ulang pelan dalam ${menit} menit`)
		  intervalStore[token] = setTimeout(() => {
		    delete intervalStore[token]
		    if (sesiUsang()) {
		      console.log(`[${token}] coba ulang pelan dilewati: sesi sudah digantikan penautan lebih baru`)
		      return
		    }
		    attemptConnection()
		  }, SLOW_RETRY_MS)
		  return
		}
		const delay = BACKOFF_MS[Math.min(retryCount[token] - 1, BACKOFF_MS.length - 1)]
		tulisStatusWa(token, 'reconnecting', code ?? null, `percobaan ${retryCount[token]}/${MAX_RETRIES}`)
		console.log(`[${token}] reconnect attempt ${retryCount[token]}/${MAX_RETRIES} in ${delay}ms (code: ${code})`)
		intervalStore[token] = setTimeout(() => attemptConnection(), delay)
	  } else if (connection === 'open') {
		retryCount[token] = 0
		restart515[token] = 0
		// DITAMBAL: sesi hidup lagi, jadi penanda "mati" harus ikut hilang —
		// kalau tertinggal, penautan berikutnya membuang kredensial yang sehat.
		try { fs.rmSync(credPath(token, '.logged-out'), { force: true }) } catch {}
		setStatus(token, 'Connected')
		tulisStatusWa(token, 'connected')
		const userId = `${sock[token].user.id.split(':')[0]}@s.whatsapp.net`
		const ppUrl = await getPpUrl(token, userId)
		socket?.emit('connection-open', { token, user: sock[token].user, ppUrl })
		delete qrcode[token]
		delete pairingCode[token]
		if (intervalStore[token]) { clearTimeout(intervalStore[token]); delete intervalStore[token] }
	  }
	})

    sock[token].ev.on('creds.update', saveCreds);

    if (usePairingCode && !state.creds.registered && !pairingDimintaToken[token]) {
      // Nomor yang diketik pengguna didahulukan; kalau tak ada, jatuh ke
      // perilaku lama (nama device dianggap nomornya).
      const phoneNumber = (phoneOverride ? String(phoneOverride).replace(/\D+/g, '') : '') || await getSavedPhoneNumber(token);
      if (phoneNumber) {
        // DITAMBAL: aslinya requestPairingCode dipanggil SEGERA setelah socket
        // dibuat, padahal websocket-nya sering belum siap — hasilnya "Connection
        // Closed" dan kode gagal terbit, tapi tidak selalu, jadi gejalanya
        // berubah-ubah. Sekarang ditunggu sampai siap lalu dicoba beberapa kali.
        const jeda = (ms) => new Promise(r => setTimeout(r, ms));
        let kodeTerbit = null, kesalahanTerakhir = null;

        for (let percobaan = 1; percobaan <= 4 && !kodeTerbit; percobaan++) {
          await jeda(percobaan === 1 ? 2500 : 3000);
          try {
            kodeTerbit = await sock[token].requestPairingCode(phoneNumber);
          } catch (error) {
            kesalahanTerakhir = error;
            console.error('requestPairingCode percobaan ' + percobaan + ' gagal:', error?.message || error);
          }
        }

        if (kodeTerbit && sesiUsang()) {
          // Sesi ini sudah digantikan permintaan yang lebih baru selagi menunggu
          // kode (loop retry di atas bisa memakan >10 detik). Menampilkan
          // kodenya sekarang berarti pengguna melihat kode milik sesi yang sudah
          // ditinggalkan — ia mengetiknya, lalu HP menjawab "couldn't link
          // device". Diam saja; sesi terbaru yang akan mengirim kodenya sendiri.
          console.log(`[${token}] kode pairing dibuang: sesinya sudah digantikan permintaan lebih baru`);
        } else if (kodeTerbit) {
          // Kunci: jangan minta kode lagi pada reconnect 515 berikutnya.
          pairingDimintaToken[token] = true;
          pairingCode[token] = kodeTerbit;
          socket?.emit('code', { token, data: kodeTerbit, message: 'Use this code to pair your device' });
        } else {
          console.error('Failed to request pairing code:', kesalahanTerakhir);
          socket?.emit('message', { token, message: 'Failed to generate pairing code. Please try again.' });
        }
      } else {
        console.error('No saved phone number found for pairing code generation');
        socket?.emit('message', { token, message: 'No phone number available for pairing' });
      }
    }

	try {
		sock[token].ev.on('messages.upsert', async (messagesUpsert) => {
		  IncomingMessage(messagesUpsert, sock[token], userIdDB, token, io)
		  await callHook('messageProcessor', 'handleUpsert', messagesUpsert, token, userIdDB, io);
		  await callHook('whatsapp', 'onMessagesUpsert', messagesUpsert, sock[token], userIdDB, token, io);
		});
	} catch {}
  };

  await attemptConnection();

  try {
    if (sock[token]?.ws?.on) {
      sock[token].ws.on('CB:call', async call => {
        // DITAMBAL: device dicari pakai TOKEN, bukan nomor telepon perangkat.
        // Aslinya `sock[token].user.id.split(':')[0]` — yaitu nomor telepon —
        // padahal getDevice mencari `wa_devices WHERE nama = ?`. Untuk device
        // yang namanya bukan nomor telepon (mis. Anglingdarma-28), pencarian
        // gagal dan `hasil[0].reject_message` melempar TypeError pada SETIAP
        // panggilan WhatsApp masuk. Ini asumsi vendor yang sama yang sudah
        // menggigit di jalur pesan masuk dan pairing.
        const getDeviceWa = await getDevice(token);
        if (!getDeviceWa || getDeviceWa.length === 0) return;
        const TextCall = getDeviceWa[0].reject_message;
        if (TextCall !== null) {
          if (call.content[0].tag == 'offer') {
            const callerJid = call.content[0].attrs['call-creator'];
            const { platform, notify, t } = call.attrs;
            const caption = TextCall;
            await sock[token].sendMessage(callerJid, { text: caption });
          }
        }
      });
    }

  sock[token].ev.on('call', async calls => {
    // DITAMBAL: sama seperti di atas — token, bukan nomor telepon.
    const device = await getDevice(token);
    if (!device || device.length === 0) return;
    const { reject_call, webhook_reject_call } = device[0];
    for (const call of calls) {
      if (call.status === 'offer' && (reject_call === 1 || webhook_reject_call === 1)) {
        await sock[token].rejectCall(call.id, call.from);
      }
    }
  });

  } catch {}

  return { sock: sock[token], qrcode: qrcode[token] };
};



async function connectWaBeforeSend(waToken) {
  let isConnected = undefined,
    connectionResult
  connectionResult = await connectToWhatsApp(waToken)
  await connectionResult.sock.ev.on('connection.update', (update) => {
    const { connection: connectionStatus, qr: qrCode } = update
    connectionStatus === 'open' && (isConnected = true)
    qrCode && (isConnected = false)
  })
  let retryCount = 0
  while (typeof isConnected === 'undefined') {
    retryCount++
    if (retryCount > 4) {
      break
    }
    await new Promise((resolve) => setTimeout(resolve, 1000))
  }
  return isConnected
}
const sendAvailable = async (body) => {
	const getDeviceAll = await getDevice(body);
    try {
	  if (getDeviceAll[0].set_available != 1) {
	     const sendAvailableResult = await sock[body].sendPresenceUpdate('available');
	  } else {
		 const sendAvailableResult = await sock[body].sendPresenceUpdate('unavailable');
	  }
      return sendAvailableResult
    } catch (error) {
      return false
    }
  };

const sendText = async (waToken, recipient, mgsid, message) => {
  let sendMessageResult;
  try {
    const jid = formatReceipt(recipient);
    const messageSpin = randomizeText(message);
	if (mgsid == '') {
		sendMessageResult = await sock[waToken].sendMessage(jid, { text: messageSpin });
	} else {
		const quotedTry1 = { key: { remoteJid: jid, id: mgsid, fromMe: false }, message: { conversation: '' } };
		sendMessageResult = await sock[waToken].sendMessage(jid, { text: messageSpin }, { quoted: quotedTry1 });
	}
	try {
		await callHook('messageProcessor', 'handleUpsert',sendMessageResult, waToken, userIdDB, io);
	} catch (error) {}
    return sendMessageResult;
  } catch (error) {
    return false;
  }
};

const sendMessage = async (waToken, recipient, message) => {
	  const messageSpin = [];
    try {
	  messageSpin.text = randomizeText(message.text);
      const sendMessageResult = await sock[waToken].sendMessage(
        formatReceipt(recipient),
        messageSpin
      )
	  try {
		await callHook('messageProcessor', 'handleUpsert',sendMessageResult, waToken, userIdDB, io);
	} catch (error) {}
      return sendMessageResult
    } catch (error) {
      return false
    }
  };

// Hapus-untuk-semua sebuah pesan (dipakai moderasi berbasis laporan:
// anggota/admin membalas pesan spam dengan perintah, agen mengeksekusi
// penghapusan lewat endpoint backend-delete-message). Butuh device
// sebagai admin grup untuk pesan milik orang lain.
const deleteMessage = async (waToken, recipient, messageId, participant) => {
  try {
    const jid = formatReceipt(recipient);
    const key = { remoteJid: jid, id: messageId, fromMe: false };
    if (participant) key.participant = participant;
    const result = await sock[waToken].sendMessage(jid, { delete: key });
    return result;
  } catch (error) {
    return false;
  }
};

// Keluarkan anggota grup (kick) — HANYA atas perintah eksplisit
// pemilik, tidak pernah otomatis. Butuh device sebagai admin grup.
// Mengembalikan hasil mentah groupParticipantsUpdate (status per
// peserta: 200 = keluar, 404 = bukan anggota, dst).
const removeParticipant = async (waToken, groupJid, participantJid) => {
  try {
    const jid = formatReceipt(groupJid);
    const result = await sock[waToken].groupParticipantsUpdate(
      jid,
      [participantJid],
      'remove'
    );
    return result;
  } catch (error) {
    return false;
  }
};

// Undang/tambahkan anggota grup — HANYA atas perintah eksplisit pemilik,
// tidak pernah otomatis. Butuh device sebagai admin grup atau izin grup
// yang mengizinkan anggota menambah peserta. WhatsApp dapat menolak atau
// mengubahnya menjadi permintaan persetujuan sesuai privasi target dan
// pengaturan grup. Mengembalikan hasil mentah groupParticipantsUpdate.
const addParticipant = async (waToken, groupJid, participantJid) => {
  try {
    const jid = formatReceipt(groupJid);
    const result = await sock[waToken].groupParticipantsUpdate(
      jid,
      [participantJid],
      'add'
    );
    return result;
  } catch (error) {
    return false;
  }
};

// Ambil kode/link undangan grup saat ini. Ini hanya membaca link yang
// sudah ada; tidak membuat ulang (reset) link. Perlakukan hasilnya
// sebagai rahasia grup: siapa pun yang memegang link dapat meminta masuk.
const getGroupInviteCode = async (waToken, groupJid) => {
  try {
    const jid = formatReceipt(groupJid);
    const inviteCode = await sock[waToken].groupInviteCode(jid);
    if (!inviteCode) return false;
    return {
      group_jid: jid,
      invite_code: inviteCode,
      invite_link: `https://chat.whatsapp.com/${inviteCode}`,
    };
  } catch (error) {
    return false;
  }
};

// Regenerasi (revoke) link undangan: link lama langsung mati, link baru
// dikembalikan. DESTRUKTIF bagi siapa pun yang memegang link lama —
// panel mewajibkan modal + ketik ulang nama grup + audit sebelum memanggil
// endpoint ini. Hasilnya rahasia grup, sama seperti getGroupInviteCode.
const revokeGroupInviteCode = async (waToken, groupJid) => {
  try {
    const jid = formatReceipt(groupJid);
    const inviteCode = await sock[waToken].groupRevokeInvite(jid);
    if (!inviteCode) return false;
    return {
      group_jid: jid,
      invite_code: inviteCode,
      invite_link: `https://chat.whatsapp.com/${inviteCode}`,
      diregenerasi: true,
    };
  } catch (error) {
    return false;
  }
};

// Ekstrak kode undangan dari link chat.whatsapp.com/<kode>,
// chat.whatsapp.com/invite/<kode>, atau kode mentahnya saja.
const parseGroupInviteCode = (input) => {
  if (!input || typeof input !== 'string') return null;
  const teks = input.trim();
  const dariLink = teks.match(
    /chat\.whatsapp\.com\/(?:invite\/)?([A-Za-z0-9_-]{16,})/i
  );
  if (dariLink) return dariLink[1];
  if (/^[A-Za-z0-9_-]{16,}$/.test(teks)) return teks;
  return null;
};

// Pratinjau grup dari link undangan TANPA bergabung: nama, jumlah
// peserta, dan apakah device ini sudah jadi anggota. Dipakai untuk
// memverifikasi link sebelum join beneran.
const getGroupInviteInfo = async (waToken, inviteInput) => {
  const code = parseGroupInviteCode(inviteInput);
  if (!code) return { ok: false, error: 'Link/kode undangan tidak valid' };
  if (!sock[waToken]) return { ok: false, error: 'Device tidak terhubung' };
  try {
    const meta = await sock[waToken].groupGetInviteInfo(code);
    const idSendiri = [
      sock[waToken].user?.id,
      sock[waToken].user?.lid,
    ]
      .filter(Boolean)
      .map((v) => String(v).split(':')[0].split('@')[0]);
    // Metadata undangan sering tidak membawa daftar peserta, jadi
    // keanggotaan dicek dari daftar grup yang device ini ikuti.
    let sudahAnggota = (meta.participants || []).some((p) =>
      [p.id, p.phoneNumber, p.lid]
        .filter(Boolean)
        .some((v) => idSendiri.includes(String(v).split(':')[0].split('@')[0]))
    );
    if (!sudahAnggota && meta.id) {
      try {
        const grupSaya = await sock[waToken].groupFetchAllParticipating();
        sudahAnggota = Object.prototype.hasOwnProperty.call(grupSaya, meta.id);
      } catch {}
    }
    return {
      ok: true,
      group_jid: meta.id,
      subject: meta.subject || null,
      size: meta.size ?? (meta.participants || []).length,
      announce: !!meta.announce,
      restrict: !!meta.restrict,
      join_approval_mode: !!meta.joinApprovalMode,
      sudah_anggota: sudahAnggota,
    };
  } catch (error) {
    return {
      ok: false,
      error: error?.message || 'Gagal membaca info undangan',
      status_code: error?.output?.statusCode || error?.statusCode || null,
    };
  }
};


// Metadata grup berdasarkan JID (termasuk flag announce/admin-only yang
// tidak dibawa metadata undangan). Untuk grup yang belum diikuti,
// WhatsApp bisa menolak — hasil mentahnya dilaporkan apa adanya.
const getGroupMetadata = async (waToken, groupJid) => {
  if (!sock[waToken]) return { ok: false, error: 'Device tidak terhubung' };
  if (!groupJid || !String(groupJid).endsWith('@g.us')) {
    return { ok: false, error: 'group_jid tidak valid' };
  }
  try {
    const meta = await sock[waToken].groupMetadata(groupJid);
    return {
      ok: true,
      group_jid: meta.id,
      subject: meta.subject || null,
      size: meta.size ?? (meta.participants || []).length,
      announce: !!meta.announce,
      restrict: !!meta.restrict,
      join_approval_mode: !!meta.joinApprovalMode,
    };
  } catch (error) {
    return {
      ok: false,
      error: error?.message || 'Gagal membaca metadata grup',
      status_code: error?.output?.statusCode || error?.statusCode || null,
    };
  }
};

// Bergabung ke grup lewat link undangan — HANYA atas perintah eksplisit
// pemilik, tidak pernah otomatis. Kalau grup memakai persetujuan admin,
// WhatsApp dapat menolak/menahan permintaan; hasil mentahnya dilaporkan
// apa adanya, tidak dianggap berhasil.
const joinGroupByInvite = async (waToken, inviteInput) => {
  const code = parseGroupInviteCode(inviteInput);
  if (!code) return { ok: false, error: 'Link/kode undangan tidak valid' };
  if (!sock[waToken]) return { ok: false, error: 'Device tidak terhubung' };
  const info = await getGroupInviteInfo(waToken, code);
  if (info.ok && info.sudah_anggota) {
    return { ...info, joined: false, sudah_anggota: true };
  }
  try {
    const groupJid = await sock[waToken].groupAcceptInvite(code);
    if (!groupJid) {
      return {
        ok: false,
        joined: false,
        subject: info.ok ? info.subject : null,
        error:
          'WhatsApp tidak mengembalikan JID grup (link mati, grup penuh, atau menunggu persetujuan admin)',
      };
    }
    return {
      ok: true,
      joined: true,
      group_jid: groupJid,
      subject: info.ok ? info.subject : null,
      size: info.ok ? info.size : null,
    };
  } catch (error) {
    return {
      ok: false,
      joined: false,
      subject: info.ok ? info.subject : null,
      error: error?.message || 'Gagal bergabung ke grup',
      status_code: error?.output?.statusCode || error?.statusCode || null,
    };
  }
};

const sendTextChannel = async (waToken, recipient, message) => {
  const urlRegex = /(https?:\/\/[^\s]+)/g
  const urlMatch = message.match(urlRegex)
  try {
    let messageSpin = randomizeText(message)
    let msg

    if (urlMatch && urlMatch[0]) {
      const jid = recipient + '@newsletter'
      const fullMsg = await generateWAMessage(jid, { text: messageSpin }, {
        userJid: sock[waToken].user?.id,
        upload: sock[waToken].waUploadToServer,
        getUrlInfo: t => getUrlInfo(t, {
          thumbnailWidth: 1280,
          fetchOpts: { timeout: 5000 },
          uploadImage: sock[waToken].waUploadToServer
        })
      })
      msg = fullMsg.message
    } else {
      msg = { conversation: messageSpin }
    }

    const jid = recipient + '@newsletter'
    const plaintext = proto.Message.encode(msg).finish()
    const plaintextNode = { tag: 'plaintext', attrs: {}, content: plaintext }
    const node = { tag: 'message', attrs: { to: jid, type: 'text' }, content: [plaintextNode] }

    return await sock[waToken].query(node)
  } catch (error) {
    console.log(error)
    return false
  }
};


async function sendLocation(
  waToken,
  recipient,
  msgid,
  latitude,
  longitude,
  name,
  address
) {
  try {
    const jid = formatReceipt(recipient);
    // Baileys menuntut ANGKA untuk kedua derajat: nilai string membuat pesannya
    // terkirim tanpa titik yang benar. Label kosong dibiarkan string kosong,
    // bukan undefined, karena undefined ikut terserialisasi jadi field hilang.
    const content = {
      location: {
        degreesLatitude: Number(latitude),
        degreesLongitude: Number(longitude),
        name: name ?? '',
        address: address ?? '',
      },
    };
    let res;
    if (!msgid) {
      res = await sock[waToken].sendMessage(jid, content);
    } else {
      const quoted = { key: { remoteJid: jid, id: msgid, fromMe: false }, message: { conversation: '' } };
      res = await sock[waToken].sendMessage(jid, content, { quoted });
    }
	try {
		await callHook('messageProcessor', 'handleUpsert',res, waToken, userIdDB, io);
	} catch (error) {}

    return res;
  } catch (error) {
    return false;
  }
}
async function sendVcard(
  waToken,
  recipient,
  name,
  phone,
  msgid
) {
  try {
    const jid = formatReceipt(recipient);
    const vcard =
      'BEGIN:VCARD\n' +
      'VERSION:3.0\n' +
      'FN:' + name + '\n' +
      'TEL;type=CELL;type=VOICE;waid=' + phone + ':+'
      + phone + '\n' +
      'END:VCARD';
    const options = msgid ? { quoted: { key: { remoteJid: jid, id: msgid, fromMe: false }, message: { conversation: '' } } } : undefined;
    const sendVcardResult = await sock[waToken].sendMessage(
      jid,
      { contacts: { displayName: name, contacts: [{ vcard }] } },
      options
    );
	try {
		await callHook('messageProcessor', 'handleUpsert',sendVcardResult, waToken, userIdDB, io);
	} catch (error) {}
    return sendVcardResult;
  } catch (error) {
    return false;
  }
}

async function sendSticker(waToken, recipient, mediaPath, msgid) {
  await webp.load();

  const jid = formatReceipt(recipient);
  const quote = msgid ? { quoted: { key: { remoteJid: jid, id: msgid, fromMe: false }, message: { conversation: '' } } } : undefined;

  let buf;
  if (/^https?:\/\//i.test(mediaPath)) {
    const r = await axios.get(mediaPath, { responseType: 'arraybuffer' });
    buf = Buffer.from(r.data);
  } else {
    buf = await fs.promises.readFile(mediaPath);
  }

  const ext = path.extname(mediaPath).toLowerCase();
  if (ext === '.webp') {
    const r = await sock[waToken].sendMessage(jid, { sticker: buf }, quote);
    try { await callHook('messageProcessor', 'handleUpsert',r, waToken, userIdDB, io); } catch {}
    return r;
  }

  const img = await Jimp.read(buf);
  img.background = 0x00000000;
  img.contain({ w: 512, h: 512, align: HorizontalAlign.CENTER | VerticalAlign.MIDDLE });
  const { data, width, height } = img.bitmap;
  const rgba = new Uint8ClampedArray(data.buffer, data.byteOffset, data.byteLength);
  const webpBuf = await webp.encode({ data: rgba, width, height }, { quality: 60 });

  const res = await sock[waToken].sendMessage(jid, { sticker: webpBuf }, quote);
  try { await callHook('messageProcessor', 'handleUpsert',res, waToken, userIdDB, io); } catch {}
  return res;
}

async function sendMedia(
  waToken,
  recipient,
  mediaType,
  mediaPath,
  caption,
  message,
  viewonce,
  fileName,
  msgid
) {
  const formattedRecipient = formatReceipt(recipient);
  let userId = sock[waToken].user.id.replace(/:\d+/, '');
  const messageSpin = randomizeText(caption);
  const options = msgid ? { quoted: { key: { remoteJid: formattedRecipient, id: msgid, fromMe: false }, message: { conversation: '' } } } : undefined;

  if (mediaType === 'audio') {
    return await sock[waToken].sendMessage(
      formattedRecipient,
      { audio: { url: mediaPath }, ptt: true, mimetype: 'audio/mpeg' },
      options
    );
  }

  if (mediaType === 'image' || mediaType === 'video') {
    return await sock[waToken].sendMessage(
      formattedRecipient,
      { [mediaType]: { url: mediaPath }, caption: messageSpin ? messageSpin : '', viewOnce: viewonce },
      options
    );
  }

  const mediaMessage = await prepareMediaMessage(sock[waToken], {
    caption: messageSpin ? messageSpin : '',
    fileName: fileName,
    media: mediaPath,
    mediatype: mediaType !== 'video' && mediaType !== 'image' ? 'document' : mediaType,
  });

  const forwardMessage = { ...mediaMessage.message };

  const result = await sock[waToken].sendMessage(
    formattedRecipient,
    {
      forward: {
        key: { remoteJid: userId, fromMe: true },
        message: forwardMessage,
      },
    },
    options
  );
  try {
	await callHook('messageProcessor', 'handleUpsert',result, waToken, userIdDB, io);
  } catch (error) {}
  return result;
}

async function sendButtonMessage(
  token,
  number,
  button,
  message,
  footer,
  image
) {
  let type = "url";
  const msg = randomizeText(message);
  try {
    const buttons = button.map((x, i) => {
      return new Button(x);
    });
    const message = await formatButtonMsg(
      buttons,
      footer,
      msg,
      sock[token],
      image
    );
    const msgId = ulid(Date.now());
    const sendMsg = await sock[token].relayMessage(
      formatReceipt(number),
      message,
      { messageId: msgId }
    );
    return sendMsg;
  } catch (error) {
    console.log(error);
    return false;
  }
}
async function sendProduct(
  waToken,
  recipient,
  {
    product_id,
    phone,
    title,
    company,
    description,
    price,
    old_price,
    currency,
    image,
    message,
    msgid
  }
) {
  try {
    const hasDiscount = price && old_price

    const productPayload = {
      productImage: {
        url: image ?? 'https://placehold.co/600x400?text=No+Image'
      },
      productId: product_id ?? '',
      productImageCount: 1,
      title: title ?? '',
      description: description ?? '',
      currencyCode: currency ?? 'IDR',
      retailerId: company ?? '',
      url: '',
      signedUrl: ''
    }

	msgid = msgid ?? '';

    if (hasDiscount) {
      productPayload.priceAmount1000 = parseInt(old_price) * 1000
      productPayload.salePriceAmount1000 = parseInt(price) * 1000
    } else {
      productPayload.priceAmount1000 = parseInt(price || 0) * 1000
    }

    const jid = formatReceipt(recipient)
    const options = msgid ? { quoted: { key: { remoteJid: jid, id: msgid, fromMe: false }, message: { conversation: '' } } } : undefined

    const sendProductResult = await sock[waToken].sendMessage(
      jid,
      {
        product: productPayload,
        businessOwnerJid: `${phone}@s.whatsapp.net`,
        caption: randomizeText(description) ?? '',
        title: title ?? '',
        footer: message ?? '',
        media: true
      },
      options
    )

    return sendProductResult
  } catch (error) {
    return false
  }
}
async function sendListMessage(waToken, recipient, sections, message, footer, title, buttonText, msgid, image) {
  try {
    const jid = formatReceipt(recipient);
    const messageSpin = randomizeText(message);
    const sectionObj = new Section({
      buttonText: buttonText,
      list: sections
    });
    const listMessage = await formatListMsg(
      [sectionObj],
      footer,
      messageSpin,
      sock[waToken],
      image
    );
    const msgId = ulid(Date.now());
    const sendListMessageResult = await sock[waToken].relayMessage(
      jid,
      listMessage,
      { messageId: msgId }
    );
    return sendListMessageResult;
  } catch (error) {
    console.log(error);
    return false;
  }
}

async function sendPollMessage(waToken, recipient, pollName, pollValues, selectableCount, msgid) {
  try {
    const jid = formatReceipt(recipient);
    const content = { poll: { name: pollName, values: pollValues, selectableCount: selectableCount } };
    let sendPollMessageResult;
    if (!msgid) {
      sendPollMessageResult = await sock[waToken].sendMessage(jid, content);
    } else {
      const quoted = { key: { remoteJid: jid, id: msgid, fromMe: false }, message: { conversation: '' } };
      sendPollMessageResult = await sock[waToken].sendMessage(jid, content, { quoted });
    }
    return sendPollMessageResult;
  } catch (error) {
    return false;
  }
}

async function fetchGroups(waToken) {
  try {
	if (typeof sock[waToken] === 'undefined') {
      const connectionResult = await connectWaBeforeSend(waToken)
      if (!connectionResult) {
        return false
      }
    }
    let allGroups = await sock[waToken].groupFetchAllParticipating();
    let groupList = Object.entries(allGroups)
        .slice(0)
        .map((groupEntry) => groupEntry[1])
    return groupList
  } catch (error) {
    return false
  }
}
async function fetchChannel(waToken, code) {
  try {
    const iq = {
      tag: 'iq',
      attrs: {
        id: sock[waToken].generateMessageTag(),
        type: 'get',
        xmlns: 'w:mex',
        to: 's.whatsapp.net'
      },
      content: [
        {
          tag: 'query',
          attrs: { query_id: '6620195908089573' },
          content: Buffer.from(JSON.stringify({
            variables: {
              newsletter_id: code,
              input: {
                key: code,
                type: 'INVITE',
                view_role: 'GUEST'
              },
              fetch_viewer_metadata: true,
              fetch_full_image: true,
              fetch_creation_time: true
            }
          }))
        }
      ]
    }

    const res = await sock[waToken].query(iq)
    const resultNode = res.content.find(n => n.tag === 'result')
    const json = JSON.parse(resultNode.content.toString())
    const meta = json.data.xwa2_newsletter
	return meta
  } catch (err) {
    console.error('fetchChannelInfo error:', err)
    return false
  }
}
async function isExist(waToken, phoneNumber) {
  try {
    if (typeof sock[waToken] === 'undefined') {
      const connectionResult = await connectWaBeforeSend(waToken)
      if (!connectionResult) {
        return false
      }
    }
    if (phoneNumber.includes('@g.us')) {
      return true
	} else if (phoneNumber.includes('@newsletter')) {
      return true
    } else {
      const [isOnWhatsApp] = await sock[waToken].onWhatsApp('+' + phoneNumber)
      return phoneNumber.length > 11 ? isOnWhatsApp : true
    }
  } catch (error) {
    return false
  }
}
async function getPpUrl(waToken, userId, error) {
  let profilePictureUrl
  try {
    return (
      (profilePictureUrl = await sock[waToken].profilePictureUrl(userId, 'image')),
      profilePictureUrl
    )
  } catch (error) {
    return 'https://upload.wikimedia.org/wikipedia/commons/thumb/6/6b/WhatsApp.svg/1200px-WhatsApp.svg.png'
  }
}
async function deleteCredentials(waToken, socket = null) {
  socket !== null &&
    socket.emit('message', {
      token: waToken,
      message: 'Logout Progres..',
    })
  try {
    // Tutup & lepas-tautkan socket SEBELUM folder dihapus, dan TUNGGU selesai.
    // Kode lama memanggil sock.logout() TANPA await lalu langsung
    // `delete sock[waToken]` dan menghapus folder — sehingga logout yang masih
    // berjalan bisa memicu saveCreds ke folder yang sedang dihapus, dan kalau
    // logout gagal di tengah, ws-nya tetap hidup tanpa satu pun rujukan untuk
    // menutupnya (socket hantu).
    //
    // Cabang "socket tidak ada" TIDAK LAGI membuka koneksi baru. Kode lama
    // memanggil connectWaBeforeSend di sini — membangun sesi SEGAR (berisiko
    // bentrok dengan sisa hantu) hanya untuk langsung dibongkar. Untuk device
    // yang memang sedang dihapus, menghapus folder kredensialnya sudah cukup
    // membuatnya tak bisa dipakai; lepas-tautan di sisi WhatsApp hanya dilakukan
    // SAAT socketnya masih hidup.
    if (typeof sock[waToken] !== 'undefined') {
      try { sock[waToken].ev.removeAllListeners() } catch {}
      try { await sock[waToken].logout() } catch (e) {
        console.error(`[deleteCredentials] logout ${waToken} gagal:`, e?.message ?? e)
      }
      try { sock[waToken].end?.(new Error('device dihapus')) } catch {}
      delete sock[waToken]
    }
    hapusStatusWa(waToken)
    return (
      delete qrcode[waToken],
      clearInterval(intervalStore[waToken]),
      setStatus(waToken, 'Disconnect'),
      socket != null &&
        (socket.emit('Unauthorized', waToken),
        socket.emit('message', {
          token: waToken,
          message: 'Connection closed. You are logged out.',
        })),
      fs.existsSync(credPath(waToken)) &&
        fs.rmSync(
          credPath(waToken),
          {
            recursive: true,
            force: true,
          },
          (error) => {
            if (error) {
              console.log(error)
            }
          }
        ),
      {
        status: true,
        message: 'Deleting session and credential',
      }
    )
  } catch (error) {
    return (
      console.log(error),
      {
        status: true,
        message: 'Nothing deleted',
      }
    )
  }
}
function randomizeText(text){
    return text.replace(/{([^{}]*)}/g, function(match, content){
        if(content.toLowerCase() === 'random_text'){
            return Array.from({length:4},()=>String.fromCharCode(97+Math.floor(Math.random()*26))).join('')
        }else if(content.toLowerCase() === 'random_num'){
            return Array.from({length:4},()=>Math.floor(Math.random()*10)).join('')
        }else if(content.includes('|')){
            let parts = content.split('|')
            return parts[Math.floor(Math.random()*parts.length)]
        }else{
            return match
        }
    })
}
function clearConnection(waToken) {
  clearTimeout(intervalStore[waToken]);
  delete intervalStore[waToken];
  delete sock[waToken];
  delete qrcode[waToken];
  delete pairingCode[waToken];
  delete retryCount[waToken];
  setStatus(waToken, 'Disconnect');
  hapusStatusWa(waToken);
  fs.existsSync(credPath(waToken)) &&
    (fs.rmSync(
      credPath(waToken),
      {
        recursive: true,
        force: true,
      },
      (error) => {
        if (error) {
          console.log(error)
        }
      }
    ),
    console.log(credPath(waToken) + ' is deleted'))
}
async function initialize(req, res) {
  const { token: token } = req.body
  if (token) {
    const credentialsPath = credPath(token)
    if (fs.existsSync(credentialsPath)) {
      // SOKET LAMA DITUTUP DULU, BUKAN CUMA DILUPAKAN.
      //
      // Aslinya baris ini hanya `sock[token] = undefined` — itu membuang
      // REFERENSI-nya, bukan koneksinya. WebSocket lama tetap hidup dan tetap
      // terautentikasi dengan kredensial yang sama, lalu connectWaBeforeSend
      // membuka koneksi KEDUA atas kredensial itu juga.
      //
      // Dua koneksi hidup pada satu kredensial adalah persis keadaan yang
      // dijawab WhatsApp dengan `Stream Errored (conflict)` lalu
      // `device_removed`: perangkat tertautnya dicabut dan nomornya harus discan
      // ulang. Endpoint ini dipanggil untuk MEMULIHKAN koneksi, jadi justru
      // dipakai saat sesi dianggap bermasalah — saat yang paling mungkin ada
      // soket lama menggantung.
      if (sock[token]) {
        // removeAllListeners DULU, sejajar dengan attemptConnection. Tanpa ini,
        // handler connection.update{close} milik soket lama masih menembak saat
        // end() menutupnya — menaikkan retryCount palsu dan bisa menjadwalkan
        // reconnect generasi-lama yang balapan dengan koneksi baru di bawah.
        try { sock[token].ev.removeAllListeners() } catch {}
        try {
          // `end()`, BUKAN `logout()`. logout() menyuruh WhatsApp MENCABUT
          // tautan perangkat — kredensialnya jadi tidak berlaku dan nomornya
          // tetap harus discan ulang, kebalikan dari maksud memulihkan koneksi.
          // end() hanya menutup soketnya. DI-AWAIT supaya jabat-tangan penutupan
          // benar-benar selesai sebelum koneksi baru memakai kredensial yang sama.
          await sock[token].end(new Error('digantikan koneksi baru dari initialize'))
        } catch (e) {
          console.error(`[initialize] gagal menutup soket lama ${token}:`, e?.message ?? e)
        }
      }

      sock[token] = undefined
      // Penghitung reconnect direset supaya sisa dari sesi lama tidak langsung
      // menjatuhkan koneksi baru.
      retryCount[token] = 0
      restart515[token] = 0

      // Jeda supaya penutupan benar-benar sampai ke sisi server sebelum koneksi
      // baru memperkenalkan diri dengan kredensial yang sama.
      await new Promise((resolve) => setTimeout(resolve, 1500))

      const connectionResult = await connectWaBeforeSend(token)
      return connectionResult
        ? res.status(200).json({
            status: true,
            message: token + ' connection restored',
          })
        : res.status(200).json({
            status: false,
            message: token + ' connection failed',
          })
    }
    return res.send({
      status: false,
      message: token + ' Connection failed,please scan first',
    })
  }
  return res.send({
    status: false,
    message: 'Wrong Parameterss',
  })
}
export {
  connectToWhatsApp,
  sendAvailable,
  sendText,
  deleteMessage,
  removeParticipant,
  addParticipant,
  getGroupInviteCode,
  revokeGroupInviteCode,
  getGroupInviteInfo,
  getGroupMetadata,
  joinGroupByInvite,
  sendLocation,
  sendProduct,
  sendTextChannel,
  sendVcard,
  sendSticker,
  sendMedia,
  sendButtonMessage,
  sendListMessage,
  sendPollMessage,
  randomizeText,
  isExist,
  getPpUrl,
  fetchGroups,
  fetchChannel,
  deleteCredentials,
  sendMessage,
  initialize,
  connectWaBeforeSend,
  sock,
  setSocketIO,
  tokenSedangPulih,
};
