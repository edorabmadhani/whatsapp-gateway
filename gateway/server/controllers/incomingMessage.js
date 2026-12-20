import { parseIncomingMessage, formatReceipt, prepareMediaMessage, formatButtonMsg, Button, Section, formatListMsg } from '../lib/helper.js';
import '../lib/env.js';
import axios from 'axios';
import { isExistsEqualCommand, isExistsContainCommand, getUrlWebhook, getDevice } from '../database/model.js';
import path from 'path';
import { fileURLToPath } from 'url';
import { Jimp, HorizontalAlign, VerticalAlign } from 'jimp';
import { ulid } from 'ulid';
import { callHook, callHookUntilHandled } from '../pluginLoader.js';
import fs from 'fs/promises';
import FormData from 'form-data';
import { dbQuery } from '../database/index.js';
import webp from 'webp-wasm';
import { downloadContentFromMessage, normalizeMessageContent } from 'baileys';
import { deteksiKontenBermasalah, stikerDikenal, pelajariStiker, moderasiAktif, deteksiAktif, adminDikecualikan } from '../lib/moderasi.js';
import { kapabilitasAktif, deviceEnabled, catatProspectCapture } from '../lib/kapabilitas.js';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);

const chatSessions = new Map();

// PENANDA REPLY KE PESAN SENDIRI (untuk fitur jawab-AI di grup terpantau).
//
// Payload webhook panel cuma membawa teks polos — info "pesan ini membalas
// pesan siapa" (contextInfo) hilang di tengah jalan, jadi panel tidak bisa
// merekamnya. Supaya rangkaian jawab-AI di sisi agen bisa ikut menjawab
// pertanyaan yang datang sebagai REPLY (bukan cuma mention), gerbang
// mencatat event-nya ke berkas JSONL di storage bersama:
//   storage/reply-events.jsonl (host: data/storage/reply-events.jsonl)
// Satu baris per event: {ts, wa_id, group, sender_lid, sender_name, text,
// quoted_id, quoted_text}. Konsumennya mention-ai.py di host. Pencatatan
// ini TIDAK mengubah alur webhook sama sekali dan dibungkus try/catch —
// gagal mencatat tidak boleh menjatuhkan pemrosesan pesan.
const REPLY_EVENTS_FILE = process.env.WA_REPLY_EVENTS_FILE || '/app/storage/reply-events.jsonl';
const MENTION_EVENTS_FILE = process.env.WA_MENTION_EVENTS_FILE || '/app/storage/mention-events.jsonl';
const MODERATION_LOG_FILE = process.env.WA_MODERATION_LOG_FILE || '/app/storage/moderation-log.jsonl';
const REPORT_EVENTS_FILE = process.env.WA_REPORT_EVENTS_FILE || '/app/storage/report-events.jsonl';
const STIKER_DIR = process.env.WA_STIKER_DIR || '/app/storage/stickers';
const MESSAGE_TYPES_LOG = process.env.WA_MESSAGE_TYPES_LOG || '/app/storage/message-types.jsonl';
// Grup yang dimoderasi TIDAK lagi hardcode di sini (multi-nomor &
// multi-grup): sumber kebenarannya tabel group_capabilities per
// (device, grup) lewat lib/kapabilitas.js — kapabilitasAktif(waToken,
// remoteJid, 'moderation') + deviceEnabled(waToken) (kill switch otomasi
// per device). Daftar 6 JID lama hanya hidup sebagai fallback di
// kapabilitas.js bila DB belum pernah terbaca sehat.
// Grup uji: pengecualian admin DIMATIKAN supaya user (pembuat grup,
// superadmin) bisa menguji penghapusan dari nomornya sendiri.
// JID grup uji dari .env WA_GRUP_TES (dibaca saat dipakai: env dimuat
// setelah modul ini dievaluasi).
const GRUP_TES_MODERASI = { has: (jid) => !!process.env.WA_GRUP_TES && jid === process.env.WA_GRUP_TES.trim() };
const cacheMetadataGrup = new Map();

function teksDariPesanKutipan(qm) {
  if (!qm || typeof qm !== 'object') return '';
  const isi = normalizeMessageContent(qm) || {};
  const tipe = Object.keys(isi).find(
    (k) => k !== 'messageContextInfo' && k !== 'senderKeyDistributionMessage'
  );
  const bagian = tipe ? isi[tipe] : null;
  if (typeof bagian === 'string') return bagian;
  return bagian?.text || bagian?.caption || '';
}

// PESAN EDIT: mention/reply yang ditambahkan lewat EDIT pesan.
//
// Edit tiba sebagai protocolMessage type 14 (MESSAGE_EDIT) dengan isi baru
// di editedMessage dan kunci pesan ASLI di protocolMessage.key.
// normalizeMessageContent TIDAK membuka bungkus ini, jadi tanpa penanganan
// khusus mention yang baru muncul setelah edit tidak pernah tercatat
// (kasus nyata 2026-12-11 21:49 WIB: anggota AIC - Pemula mengedit pesan
// menambahkan mention, Richard tidak menjawab). wa_id memakai id pesan
// ASLI supaya konsumen mendedupe: bila mention sudah ada sebelum edit dan
// sudah dijawab, event edit tidak memicu jawaban dobel.
function bukaEditPesan(incomingData, teksAsli) {
  const mentah = incomingData?.message || {};
  const proto = mentah.protocolMessage;
  if (proto && Number(proto.type) === 14 && proto.editedMessage) {
    const msgObj = normalizeMessageContent(proto.editedMessage) || {};
    const tipe = Object.keys(msgObj).find(
      (k) => k !== 'messageContextInfo' && k !== 'senderKeyDistributionMessage'
    );
    const bagian = tipe ? msgObj[tipe] : null;
    const teks =
      (typeof bagian === 'string' ? bagian : bagian?.text || bagian?.caption || '') || teksAsli || '';
    return { msgObj, waId: proto.key?.id || incomingData.key.id || '', teks, dariEdit: true };
  }
  return {
    msgObj: normalizeMessageContent(incomingData.message) || {},
    waId: incomingData.key.id || '',
    teks: teksAsli || '',
    dariEdit: false,
  };
}

async function catatReplyKeAsisten(incomingData, socket, remoteJid, participantNumber, pushName, teksAsli, waToken) {
  try {
    if (!remoteJid || !remoteJid.endsWith('g.us')) return;
    if (!(await deviceEnabled(waToken))) return; // kill switch otomasi per device
    const { msgObj, waId, teks } = bukaEditPesan(incomingData, teksAsli);
    const tipe = Object.keys(msgObj).find(
      (k) => k !== 'messageContextInfo' && k !== 'senderKeyDistributionMessage'
    );
    const ctx = tipe ? msgObj[tipe]?.contextInfo : null;
    if (!ctx || !ctx.participant) return;
    const digitSaja = (jid) => String(jid || '').replace(/:\d+(?=@)/, '').split('@')[0].replace(/\D/g, '');
    const pengarangKutipan = digitSaja(ctx.participant);
    const identitasSendiri = [digitSaja(socket?.user?.id), digitSaja(socket?.user?.lid)];
    if (!pengarangKutipan || !identitasSendiri.includes(pengarangKutipan)) return;
    const event = {
      ts: Math.floor(Date.now() / 1000),
      device: waToken || '',
      wa_id: waId,
      group: remoteJid,
      sender_lid: participantNumber || digitSaja(incomingData.key.participant || ''),
      sender_name: pushName || '',
      text: teks,
      quoted_id: ctx.stanzaId || '',
      quoted_text: teksDariPesanKutipan(ctx.quotedMessage),
    };
    await fs.appendFile(REPLY_EVENTS_FILE, JSON.stringify(event) + '\n');
  } catch (e) {
    console.error('[reply-asisten] gagal mencatat event:', e?.message ?? e);
  }
}

// PENANDA MENTION KE DEVICE SENDIRI (pendamping penanda reply di atas).
//
// Grup terpantau utama terbaca dari rekaman DB panel, tapi grup lain tidak
// terekam di panel sama sekali — supaya jawab-AI bisa jalan di grup kedua
// (grup calon pengurus), mention di SEMUA grup dicatat ke
// storage/mention-events.jsonl. Konsumen (mention-ai.py) yang menyaring
// grup mana yang dilayani; grup utama tetap dilayani dari DB dan event-nya
// di sini diabaikan konsumen agar tidak dobel.
async function catatMentionKeAsisten(incomingData, socket, remoteJid, participantNumber, pushName, teksAsli, waToken) {
  try {
    if (!remoteJid || !remoteJid.endsWith('g.us')) return;
    if (!(await deviceEnabled(waToken))) return; // kill switch otomasi per device
    const { msgObj, waId, teks } = bukaEditPesan(incomingData, teksAsli);
    const tipe = Object.keys(msgObj).find(
      (k) => k !== 'messageContextInfo' && k !== 'senderKeyDistributionMessage'
    );
    const ctx = tipe ? msgObj[tipe]?.contextInfo : null;
    const disebut = ctx?.mentionedJid || [];
    if (!Array.isArray(disebut) || disebut.length === 0) return;
    const digitSaja = (jid) => String(jid || '').replace(/:\d+(?=@)/, '').split('@')[0].replace(/\D/g, '');
    const identitasSendiri = [digitSaja(socket?.user?.id), digitSaja(socket?.user?.lid)];
    if (!disebut.some((j) => identitasSendiri.includes(digitSaja(j)))) return;
    const event = {
      ts: Math.floor(Date.now() / 1000),
      device: waToken || '',
      wa_id: waId,
      group: remoteJid,
      sender_lid: participantNumber || digitSaja(incomingData.key.participant || ''),
      sender_name: pushName || '',
      text: teks,
    };
    await fs.appendFile(MENTION_EVENTS_FILE, JSON.stringify(event) + '\n');
  } catch (e) {
    console.error('[mention-asisten] gagal mencatat event:', e?.message ?? e);
  }
}




// MODERASI GRUP: hapus-untuk-semua pesan judol/porno/scam di grup komunitas.
//
// WhatsApp hanya mengizinkan ADMIN grup menghapus pesan anggota lain, jadi
// fungsi ini memeriksa status admin device dari metadata grup (cache 5
// menit). Bila device belum admin, deteksi tetap dicatat (aksi
// 'gagal-bukan-admin') supaya kelihatan ada spam yang belum bisa ditindak.
// Pesan dari admin/pengurus grup lain dikecualikan. Semua kejadian dicatat
// ke storage/moderation-log.jsonl untuk laporan pengurus.
async function moderasiGrup(incomingData, socket, remoteJid, participantNumber, pushName, teksAsli, waToken) {
  try {
    if (!moderasiAktif()) return; // kill switch panel global (P1a)
    if (!(await deviceEnabled(waToken))) return; // kill switch otomasi per device
    if (!(await kapabilitasAktif(waToken, remoteJid, 'moderation'))) return;
    // Teks hasil EDIT ikut dipindai (perintah pemilik 2026-12-11): spam
    // yang dimasukkan lewat edit pesan tidak lagi lolos. Penghapusan
    // memakai kunci pesan ASLI, bukan kunci event edit-nya.
    const { teks: teksEfektif, waId: idAsli, dariEdit } = bukaEditPesan(incomingData, teksAsli);
    const temuan = deteksiKontenBermasalah(teksEfektif);
    if (!temuan) return;
    if (!deteksiAktif(remoteJid, temuan.kategori)) {
      // Kategori dimatikan panel untuk grup ini (P2): tidak dihapus,
      // tapi tetap dicatat supaya terlihat ada yang lolos karena config.
      await fs.appendFile(MODERATION_LOG_FILE, JSON.stringify({
        ts: Math.floor(Date.now() / 1000),
        device: waToken || '',
        group: remoteJid,
        sender_lid: participantNumber || '',
        sender_name: pushName || '',
        kategori: temuan.kategori,
        alasan: temuan.alasan,
        text: String(teksEfektif || '').slice(0, 200),
        aksi: 'dilewati-deteksi-nonaktif',
        ...(dariEdit ? { sumber: 'edit' } : {}),
      }) + '\n');
      return;
    }
    const digitSaja = (jid) => String(jid || '').replace(/:\d+(?=@)/, '').split('@')[0].replace(/\D/g, '');
    let meta = cacheMetadataGrup.get(remoteJid);
    if (!meta || Date.now() - meta.ts > 300000) {
      const mentah = await socket.groupMetadata(remoteJid);
      meta = { ts: Date.now(), participants: mentah?.participants || [] };
      cacheMetadataGrup.set(remoteJid, meta);
    }
    const cariPeserta = (digits) =>
      meta.participants.find(
        (p) => digitSaja(p.id) === digits || digitSaja(p.phoneNumber) === digits
      );
    const pengirim = cariPeserta(digitSaja(participantNumber));
    const dasar = {
      ts: Math.floor(Date.now() / 1000),
      device: waToken || '',
      group: remoteJid,
      sender_lid: participantNumber || '',
      sender_name: pushName || '',
      kategori: temuan.kategori,
      alasan: temuan.alasan,
      text: String(teksEfektif || '').slice(0, 200),
    };
    if (pengirim?.admin && !GRUP_TES_MODERASI.has(remoteJid) && adminDikecualikan()) {
      await fs.appendFile(MODERATION_LOG_FILE, JSON.stringify({ ...dasar, aksi: 'dilewati-admin' }) + '\n');
      return;
    }
    const saya = cariPeserta(digitSaja(socket?.user?.lid)) || cariPeserta(digitSaja(socket?.user?.id));
    if (!saya?.admin) {
      await fs.appendFile(MODERATION_LOG_FILE, JSON.stringify({ ...dasar, aksi: 'gagal-bukan-admin' }) + '\n');
      return;
    }
    await socket.sendMessage(remoteJid, {
      delete: dariEdit
        ? { remoteJid, id: idAsli, participant: incomingData.key.participant, fromMe: false }
        : incomingData.key,
    });
    await fs.appendFile(MODERATION_LOG_FILE, JSON.stringify({ ...dasar, aksi: 'dihapus', ...(dariEdit ? { sumber: 'edit' } : {}) }) + '\n');
  } catch (e) {
    console.error('[moderasi] gagal:', e?.message ?? e);
    try {
      await fs.appendFile(
        MODERATION_LOG_FILE,
        JSON.stringify({
          ts: Math.floor(Date.now() / 1000),
          device: waToken || '',
          group: remoteJid,
          aksi: 'gagal',
          error: String(e?.message ?? e).slice(0, 200),
        }) + '\n'
      );
    } catch (_) {}
  }
}

// MODERASI STIKER.
//
// Stiker tidak membawa teks; yang bisa dikenali adalah sidik jarinya
// (fileSha256). Stiker yang hash-nya ada di bank (hasil laporan /
// pembelajaran) dihapus seperti spam teks. Setiap stiker di grup
// termoderasi juga disimpan gambarnya ke storage/stickers/<id>.webp
// (retensi ±300 berkas) supaya agen bisa MELIHAT isi stiker yang
// dilaporkan anggota sebelum memutuskan.
function hashStikerDariPesan(pesanKutipanAtauUtama) {
  try {
    const s = pesanKutipanAtauUtama?.stickerMessage;
    if (!s?.fileSha256) return '';
    return Buffer.from(s.fileSha256).toString('base64');
  } catch {
    return '';
  }
}

let hitungSimpanStiker = 0;
async function simpanGambarStiker(incomingData) {
  try {
    const msgObj = normalizeMessageContent(incomingData.message) || {};
    const stiker = msgObj.stickerMessage;
    if (!stiker) return;
    await fs.mkdir(STIKER_DIR, { recursive: true });
    const stream = await downloadContentFromMessage(stiker, 'sticker');
    const potongan = [];
    for await (const c of stream) potongan.push(c);
    const buf = Buffer.concat(potongan);
    if (buf.length === 0 || buf.length > 2 * 1024 * 1024) return;
    await fs.writeFile(
      path.join(STIKER_DIR, (incomingData.key.id || 'x') + '.webp'),
      buf
    );
    if (++hitungSimpanStiker % 50 === 0) {
      const berkas = await fs.readdir(STIKER_DIR);
      if (berkas.length > 300) {
        const stats = await Promise.all(
          berkas.map(async (b) => ({
            b,
            m: (await fs.stat(path.join(STIKER_DIR, b))).mtimeMs,
          }))
        );
        stats.sort((a, z) => a.m - z.m);
        for (const s of stats.slice(0, stats.length - 300)) {
          await fs.unlink(path.join(STIKER_DIR, s.b)).catch(() => {});
        }
      }
    }
  } catch (e) {
    console.error('[moderasi-stiker] simpan gambar gagal:', e?.message ?? e);
  }
}

async function moderasiStiker(incomingData, socket, remoteJid, participantNumber, pushName, waToken) {
  try {
    if (!moderasiAktif()) return; // kill switch panel global (P1a)
    if (!(await deviceEnabled(waToken))) return; // kill switch otomasi per device
    if (!(await kapabilitasAktif(waToken, remoteJid, 'moderation'))) return;
    const msgObj = normalizeMessageContent(incomingData.message) || {};
    if (!msgObj.stickerMessage) return;
    await simpanGambarStiker(incomingData);
    const hash = hashStikerDariPesan(msgObj);
    if (!hash || !stikerDikenal(hash)) return;
    if (!deteksiAktif(remoteJid, 'stiker')) return; // dimatikan panel untuk grup ini (P2)
    const digitSaja = (jid) => String(jid || '').replace(/:\d+(?=@)/, '').split('@')[0].replace(/\D/g, '');
    let meta = cacheMetadataGrup.get(remoteJid);
    if (!meta || Date.now() - meta.ts > 300000) {
      const mentah = await socket.groupMetadata(remoteJid);
      meta = { ts: Date.now(), participants: mentah?.participants || [] };
      cacheMetadataGrup.set(remoteJid, meta);
    }
    const cari = (digits) =>
      meta.participants.find(
        (p) => digitSaja(p.id) === digits || digitSaja(p.phoneNumber) === digits
      );
    const catatan = {
      ts: Math.floor(Date.now() / 1000),
      device: waToken || '',
      group: remoteJid,
      sender_lid: participantNumber || '',
      sender_name: pushName || '',
      kategori: 'stiker',
      alasan: 'stiker spam dikenal (hash)',
      stiker_hash: hash,
      text: '[stiker]',
    };
    const pengirim = cari(digitSaja(participantNumber));
    if (pengirim?.admin && !GRUP_TES_MODERASI.has(remoteJid) && adminDikecualikan()) {
      await fs.appendFile(MODERATION_LOG_FILE, JSON.stringify({ ...catatan, aksi: 'dilewati-admin' }) + '\n');
      return;
    }
    const saya = cari(digitSaja(socket?.user?.lid)) || cari(digitSaja(socket?.user?.id));
    if (!saya?.admin) {
      await fs.appendFile(MODERATION_LOG_FILE, JSON.stringify({ ...catatan, aksi: 'gagal-bukan-admin' }) + '\n');
      return;
    }
    await socket.sendMessage(remoteJid, { delete: incomingData.key });
    await fs.appendFile(MODERATION_LOG_FILE, JSON.stringify({ ...catatan, aksi: 'dihapus' }) + '\n');
  } catch (e) {
    console.error('[moderasi-stiker] gagal:', e?.message ?? e);
  }
}

// TAG GRUP DI STORY/STATUS — HAPUS OTOMATIS (perintah pemilik
// 2026-12-04). WhatsApp tidak menyediakan saklar admin untuk melarang
// anggota men-tag grup di status mereka; yang bisa dihapus adalah
// entri pemberitahuan yang muncul DI chat grup. Bentuk pesannya
// (proto Baileys): statusMentionMessage / groupStatusMentionMessage /
// groupStatusMessage (FutureProofMessage). Status milik pengirim di
// status@broadcast TIDAK bisa dihapus siapa pun — di luar jangkauan.
//
// Sekalian: tipe pesan grup tanpa teks yang tidak dikenal dicatat ke
// message-types.jsonl agar bentuk baru bisa dikenali dari bukti log.
const TIPE_TAG_STORY = ['statusMentionMessage', 'groupStatusMentionMessage', 'groupStatusMessage'];
const TIPE_DIKENAL = new Set([
  'conversation', 'extendedTextMessage', 'imageMessage', 'videoMessage',
  'audioMessage', 'documentMessage', 'stickerMessage', 'reactionMessage',
  'locationMessage', 'contactMessage', 'pollCreationMessage',
  'protocolMessage', 'senderKeyDistributionMessage', 'messageContextInfo',
  ...TIPE_TAG_STORY,
]);

async function moderasiTagStory(incomingData, socket, remoteJid, participantNumber, pushName, teksAsli, waToken) {
  try {
    if (!moderasiAktif()) return; // kill switch panel global (P1a)
    if (!(await deviceEnabled(waToken))) return; // kill switch otomasi per device
    if (!(await kapabilitasAktif(waToken, remoteJid, 'moderation'))) return;
    const msgObj = normalizeMessageContent(incomingData.message) || {};
    const tipeAda = Object.keys(msgObj);
    const tipeTag = tipeAda.find((k) => TIPE_TAG_STORY.includes(k));
    if (tipeTag && !deteksiAktif(remoteJid, 'tag-story')) return; // dimatikan panel (P2)
    if (!tipeTag) {
      // Bukan tag story: catat tipe asing tanpa teks untuk penemuan.
      if (!teksAsli && tipeAda.some((k) => !TIPE_DIKENAL.has(k))) {
        await fs.appendFile(
          MESSAGE_TYPES_LOG,
          JSON.stringify({
            ts: Math.floor(Date.now() / 1000),
            device: waToken || '',
            group: remoteJid,
            sender: participantNumber || '',
            types: tipeAda,
          }) + '\n'
        );
      }
      return;
    }
    const digitSaja = (jid) => String(jid || '').replace(/:\d+(?=@)/, '').split('@')[0].replace(/\D/g, '');
    let meta = cacheMetadataGrup.get(remoteJid);
    if (!meta || Date.now() - meta.ts > 300000) {
      const mentah = await socket.groupMetadata(remoteJid);
      meta = { ts: Date.now(), participants: mentah?.participants || [] };
      cacheMetadataGrup.set(remoteJid, meta);
    }
    const cari = (digits) =>
      meta.participants.find(
        (p) => digitSaja(p.id) === digits || digitSaja(p.phoneNumber) === digits
      );
    const catatan = {
      ts: Math.floor(Date.now() / 1000),
      device: waToken || '',
      group: remoteJid,
      sender_lid: participantNumber || '',
      sender_name: pushName || '',
      kategori: 'tag-story',
      alasan: 'tag grup di story/status: ' + tipeTag,
      text: '[tag story]',
    };
    const pengirim = cari(digitSaja(participantNumber));
    if (pengirim?.admin && !GRUP_TES_MODERASI.has(remoteJid) && adminDikecualikan()) {
      await fs.appendFile(MODERATION_LOG_FILE, JSON.stringify({ ...catatan, aksi: 'dilewati-admin' }) + '\n');
      return;
    }
    const saya = cari(digitSaja(socket?.user?.lid)) || cari(digitSaja(socket?.user?.id));
    if (!saya?.admin) {
      await fs.appendFile(MODERATION_LOG_FILE, JSON.stringify({ ...catatan, aksi: 'gagal-bukan-admin' }) + '\n');
      return;
    }
    await socket.sendMessage(remoteJid, { delete: incomingData.key });
    await fs.appendFile(MODERATION_LOG_FILE, JSON.stringify({ ...catatan, aksi: 'dihapus' }) + '\n');
  } catch (e) {
    console.error('[moderasi-tag-story] gagal:', e?.message ?? e);
  }
}

// LAPORAN SPAM DARI ANGGOTA (perintah "+report").
//
// Anggota membalas (quote) pesan spam dengan kata perintah (report /
// lapor / spam / hapus) dan/atau me-mention device. Event dicatat ke
// storage/report-events.jsonl untuk ditinjau agen penjawab (mention-ai).
// Bila PELAPOR adalah admin grup dan device juga admin, pesan target
// langsung dihapus di sini dan dicatat ke log moderasi sebagai
// aksi 'dihapus' (sumber 'laporan-admin') — domain di dalamnya lalu
// dipelajari otomatis oleh siklus belajar harian.
async function catatLaporanSpam(incomingData, socket, remoteJid, participantNumber, pushName, teksAsli, waToken) {
  try {
    if (!moderasiAktif()) return; // kill switch panel global (P1a)
    if (!(await deviceEnabled(waToken))) return; // kill switch otomasi per device
    if (!(await kapabilitasAktif(waToken, remoteJid, 'moderation'))) return;
    const msgObj = normalizeMessageContent(incomingData.message) || {};
    const tipe = Object.keys(msgObj).find(
      (k) => k !== 'messageContextInfo' && k !== 'senderKeyDistributionMessage'
    );
    const ctx = tipe ? msgObj[tipe]?.contextInfo : null;
    if (!ctx?.stanzaId || !ctx?.participant) return;
    const digitSaja = (jid) => String(jid || '').replace(/:\d+(?=@)/, '').split('@')[0].replace(/\D/g, '');
    const targetDigits = digitSaja(ctx.participant);
    const identitasSendiri = [digitSaja(socket?.user?.id), digitSaja(socket?.user?.lid)];
    if (identitasSendiri.includes(targetDigits)) return; // balasan ke pesan device = alur jawab-AI
    if (targetDigits === digitSaja(participantNumber)) return; // melaporkan pesan sendiri, abaikan
    const teks = String(teksAsli || '');
    const adaPerintah = /\b(report|lapor|spam|hapus)\b/i.test(teks);
    const adaMention =
      Array.isArray(ctx.mentionedJid) &&
      ctx.mentionedJid.some((j) => identitasSendiri.includes(digitSaja(j)));
    if (!adaPerintah && !adaMention) return;
    const teksTarget = teksDariPesanKutipan(ctx.quotedMessage);
    const hashTarget = hashStikerDariPesan(ctx.quotedMessage);
    const berkasTarget = hashTarget ? 'stickers/' + ctx.stanzaId + '.webp' : '';
    // Cek status admin pelapor + device (cache metadata yang sama).
    let meta = cacheMetadataGrup.get(remoteJid);
    if (!meta || Date.now() - meta.ts > 300000) {
      const mentah = await socket.groupMetadata(remoteJid);
      meta = { ts: Date.now(), participants: mentah?.participants || [] };
      cacheMetadataGrup.set(remoteJid, meta);
    }
    const cari = (digits) =>
      meta.participants.find(
        (p) => digitSaja(p.id) === digits || digitSaja(p.phoneNumber) === digits
      );
    const pelapor = cari(digitSaja(participantNumber));
    const saya = cari(digitSaja(socket?.user?.lid)) || cari(digitSaja(socket?.user?.id));
    if (pelapor?.admin && saya?.admin) {
      const key = {
        remoteJid,
        id: ctx.stanzaId,
        participant: ctx.participant,
        fromMe: false,
      };
      await socket.sendMessage(remoteJid, { delete: key });
      if (hashTarget) pelajariStiker(hashTarget);
      await fs.appendFile(
        MODERATION_LOG_FILE,
        JSON.stringify({
          ts: Math.floor(Date.now() / 1000),
          device: waToken || '',
          group: remoteJid,
          sender_lid: targetDigits,
          sender_name: '',
          kategori: hashTarget ? 'stiker' : 'laporan',
          alasan: 'laporan admin: ' + (pushName || ''),
          text: String(teksTarget || (hashTarget ? '[stiker]' : '')).slice(0, 200),
          ...(hashTarget ? { stiker_hash: hashTarget } : {}),
          aksi: 'dihapus',
          sumber: 'laporan-admin',
        }) + '\n'
      );
      return;
    }
    const event = {
      ts: Math.floor(Date.now() / 1000),
      device: waToken || '',
      wa_id: incomingData.key.id || '',
      group: remoteJid,
      reporter_lid: participantNumber || '',
      reporter_name: pushName || '',
      text: teks,
      target_id: ctx.stanzaId,
      target_participant: ctx.participant,
      target_sender: targetDigits,
      target_text: teksTarget || (hashTarget ? '[stiker]' : ''),
      ...(hashTarget
        ? { target_sticker_hash: hashTarget, target_sticker_file: berkasTarget }
        : {}),
    };
    await fs.appendFile(REPORT_EVENTS_FILE, JSON.stringify(event) + '\n');
  } catch (e) {
    console.error('[laporan-spam] gagal mencatat:', e?.message ?? e);
  }
}

function randomizeText(text) {
    return text.replace(/{([^{}]*)}/g, function(match, options) {
        let choices = options.split('|');
        return choices[Math.floor(Math.random() * choices.length)];
    });
}

async function upsertBotReply(incomingData, socket, waToken, io, text) {
  const recipientJid = incomingData.key.remoteJid
  const userNumber = (socket?.user?.id || '').replace(/:\d+/, '').split('@')[0]
  // DANWA tidak punya kolom user_id (satu pemilik). Dipakai `id` supaya nilainya
  // tetap stabil per-device. Konsumennya hanya hook plugin, dan sistem plugin
  // tidak ikut ke DANWA — jadi ini praktis inert, dipertahankan agar tanda
  // tangan callHook tidak berubah.
  const dev = await getDevice(waToken || userNumber)
  const userIdDB = dev?.[0]?.id || 0
  const fakeUpsert = {
    messages: [
      {
        key: { remoteJid: recipientJid, fromMe: true },
        messageTimestamp: Math.floor(Date.now() / 1000),
        message: { conversation: text || 'Message' }
      }
    ]
  }
  await callHook('messageProcessor', 'handleUpsert', fakeUpsert, waToken, userIdDB, io)
}

// SATU UPSERT BISA MEMBAWA BANYAK PESAN — SEMUANYA DIPROSES.
//
// Kode lama hanya membaca `messages[0]`. Padahal event-buffer Baileys
// MENGAKUMULASI beberapa pesan ke dalam satu emisi `messages.upsert`
// (node_modules/baileys/lib/Utils/event-buffer.js: `for (const message of
// messages)`), terutama saat buffering pasca-reconnect — persis saat pesan
// menumpuk. Akibatnya pesan ke-2 dst dalam tiap batch DIBUANG diam-diam:
// ada di HP, tidak pernah sampai sistem. Inilah salah satu akar keluhan
// "chat tidak sinkron antara sistem dan perangkat".
//
// Diproses BERURUTAN (bukan Promise.all) supaya urutan tercatatnya di
// percakapan mengikuti urutan aslinya.
const IncomingMessage = async (upsert, socket, userIdDB, waToken, io) => {
  if (!upsert?.messages) return;
  for (const pesan of upsert.messages) {
    await prosesSatuPesan(pesan, socket, userIdDB, waToken, io);
  }
};

const prosesSatuPesan = async (incomingData, socket, userIdDB, waToken, io) => {
  try {
    let isQuoted = false;
	let participantNumber;
	const remoteJid = incomingData.key.remoteJid && (incomingData.key.remoteJid.endsWith('s.whatsapp.net') || incomingData.key.remoteJid.endsWith('g.us')) ?
		incomingData.key.remoteJid :
		incomingData.key.remoteJidAlt && (incomingData.key.remoteJidAlt.endsWith('s.whatsapp.net') || incomingData.key.remoteJidAlt.endsWith('g.us')) ?
		incomingData.key.remoteJidAlt :
		null;
    const pushName = incomingData?.pushName || '';
    if (incomingData.key.fromMe === true) {
      // BALASAN DARI HP IKUT DICATAT, BUKAN DIBUANG.
      //
      // `fromMe` di upsert HANYA datang dari perangkat lain (HP / WA Web lain):
      // kiriman lewat socket ini sendiri tidak memicu event karena
      // `emitOwnEvents: false` — jadi meneruskannya TIDAK menduplikasi pesan
      // yang dikirim sistem. Kode lama membuangnya, sehingga percakapan di
      // sistem kehilangan semua balasan yang diketik langsung dari HP — desync
      // yang paling mudah dilihat pemilik.
      //
      // Hanya chat pribadi; grup & status tetap dilewati (sistem memang tidak
      // mencatat grup). Autoreply/pencocokan kata kunci sengaja dilewati:
      // pesan sendiri bukan perintah.
      try {
        if (remoteJid && remoteJid.endsWith('s.whatsapp.net')) {
          const urlWebhookSaya = await getUrlWebhook(waToken);
          if (urlWebhookSaya != null && urlWebhookSaya !== false) {
            const hasilSaya = await parseIncomingMessage(incomingData);
            const isiSaya = (hasilSaya.teksAsli ?? hasilSaya.command ?? '').trim();
            // Media/lokasi/kontak dari HP juga dicatat — isinya boleh kosong
            // selama jenisnya ada; webhook yang memberi placeholder.
            if (isiSaya || hasilSaya.type) {
              await sendWebhook({
                command: isiSaya,
                bufferImage: hasilSaya.bufferImage ?? null,
                from: remoteJid.split('@')[0],
                name: '',
                url: urlWebhookSaya,
                participant: null,
                webhook_full: 0,
                data: incomingData,
                dariSaya: true,
                type: hasilSaya.type ?? null,
              });
            }
          }
        }
      } catch (e) {
        console.error('[pesan-masuk] gagal meneruskan pesan dari HP:', e?.message ?? e);
      }
      return;
    }
    if (remoteJid === 'status@broadcast') return;
	if (remoteJid?.startsWith('155178684')) return;

	// Grup: `participant` = pengirim sebenarnya; 1:1: `participant` = lawan
	// chat (= remoteJid) — sama seperti perilaku lama.
	//
	// Cabang lama terbalik: untuk grup ia mengisi participant dengan remoteJid
	// (id grupnya sendiri), dan untuk 1:1 tanpa participant ia memanggil
	// `parent.getJidFromParticipants` yang tidak ada di scope ini — pesan
	// seperti itu jatuh ke catch terluar tanpa jejak.
	if (remoteJid && remoteJid.endsWith('g.us')) {
		const participantJid = incomingData.key.participant || incomingData.key.participantAlt;
		participantNumber = participantJid ? formatReceipt(participantJid) : null;
	} else {
		participantNumber = remoteJid && formatReceipt(remoteJid);
	}

    const { command, teksAsli, bufferImage, from, type } = await parseIncomingMessage(incomingData);

    // Catat bila pesan grup ini membalas pesan milik device sendiri
    // (bahan fitur jawab-AI untuk reply, pendamping deteksi mention).
    await catatReplyKeAsisten(incomingData, socket, remoteJid, participantNumber, pushName, teksAsli, waToken);
    // Catat bila pesan grup ini me-mention device sendiri (bahan fitur
    // jawab-AI untuk grup yang tidak terekam di panel).
    await catatMentionKeAsisten(incomingData, socket, remoteJid, participantNumber, pushName, teksAsli, waToken);
    // Moderasi: hapus pesan judol/porno/scam di grup komunitas bila
    // device adalah admin grup (selain itu hanya dicatat di log).
    await moderasiGrup(incomingData, socket, remoteJid, participantNumber, pushName, teksAsli, waToken);
    // Laporan spam dari anggota: balasan ke pesan spam + kata perintah
    // (alur "+report" — admin langsung dieksekusi, anggota ditinjau agen).
    await catatLaporanSpam(incomingData, socket, remoteJid, participantNumber, pushName, teksAsli, waToken);
    // Moderasi stiker: hapus stiker yang sidik jarinya dikenal sebagai
    // spam + simpan gambar stiker untuk bahan tinjauan laporan.
    await moderasiStiker(incomingData, socket, remoteJid, participantNumber, pushName, waToken);
    // Tag grup di story/status: hapus entri pemberitahuannya dari grup
    // (perintah pemilik 2026-12-04) + catat tipe pesan asing.
    await moderasiTagStory(incomingData, socket, remoteJid, participantNumber, pushName, teksAsli, waToken);
    // Prospect capture: metadata saja (tanpa isi/nama/nomor pengirim) ke
    // prospect_events, HANYA bila kapabilitas 'prospect_capture' ON untuk
    // (device, grup) ini + device enabled. Default OFF di mana-mana.
    await catatProspectCapture(waToken, remoteJid);

    const pluginHandled = await callHookUntilHandled('incomingMessage', 'onIncomingMessage', { incomingData, socket, userIdDB, waToken, io, command, bufferImage, from, remoteJid, pushName });
    if (pluginHandled) return;

    let replyContent, commandMatch;
    // DITAMBAL (bukan bawaan vendor): aslinya device dicari dengan NOMOR TELEPON
    // perangkat (socket.user.id), padahal getDevice/getUrlWebhook/isExistsEqualCommand
    // semuanya mencari `devices WHERE body = ?`. Akibatnya, kalau nama device bukan
    // nomor teleponnya, pencarian gagal: webhook tak pernah terpanggil dan pesan
    // masuk tidak terproses sama sekali. `waToken` justru NILAI `body` itu sendiri,
    // jadi lebih tepat — dan identik dengan perilaku lama saat device dinamai nomor.
    const userId = waToken || socket.user.id.split(':')[0];
    const exactMatch = await isExistsEqualCommand(command, userId);
    commandMatch = exactMatch.length > 0 ? exactMatch : await isExistsContainCommand(command, userId);

	// `chat_sessions` DIPENSIUNKAN DI DANWA.
	//
	// Tabel itu milik inbox bawaan MPWA, yang digantikan `percakapan`/`pesan`.
	// Bendera `stop_ai` yang dulu dibaca di sini hanya menghentikan bot AI
	// bawaan — dan bot itu sendiri tidak ikut ke DANWA (kolom kunci API-nya
	// sengaja tidak dibawa; lihat migrasi 2026_08_09_150000).
	//
	// Kalau kelak perlu "jeda balasan otomatis per percakapan", tempatnya kolom
	// di tabel `percakapan`, bukan tabel terpisah — supaya satu percakapan punya
	// satu tempat keadaan.

    if (commandMatch.length === 0) {
      const getDeviceAll = await getDevice(userId);
      const webhookUrl = await getUrlWebhook(userId);
      let webhookResponse = false;

      // Berhenti BERISIK kalau database tidak terbaca, jangan lanjut diam-diam.
      //
      // Dulu galat DB mematikan seluruh proses — buruk, tapi setidaknya
      // kentara. Sekarang dbQuery tidak lagi melempar, jadi tanpa penjaga ini
      // sebuah gangguan DB sesaat akan tampak seperti "device tidak punya
      // webhook": pesan masuk dikonsumsi, webhook tak pernah dipanggil, tidak
      // pernah sampai ke tabel percakapan/pesan, dan corong balasan berjenjang
      // tidak menyala — semuanya tanpa satu pun jejak.
      //
      // `getDeviceAll` null juga ditangkap di sini: baris di bawah membaca
      // getDeviceAll[0] tanpa pengaman, dan TypeError-nya ditelan try/catch
      // terluar sehingga pesannya hilang tanpa kabar.
      if (!getDeviceAll || getDeviceAll.gagal || getDeviceAll.length === 0) {
        console.error(
          '[pesan-masuk] device tidak terbaca, pesan TIDAK diproses |',
          'device:', userId, '|',
          getDeviceAll?.gagal ? 'query database gagal' : 'device tidak ada di tabel devices'
        );
        return;
      }
      if (webhookUrl === false) {
        console.error('[pesan-masuk] webhook tidak terbaca dari database, pesan TIDAK diproses | device:', userId);
        return;
      }

      // DI DANWA, DEVICE TANPA WEBHOOK SELALU SALAH KONFIGURASI.
      //
      // Di MPWA keadaan ini sah: device boleh hidup tanpa webhook karena ada bot
      // AI bawaan yang menjawab. Di DANWA seluruh kolom bot AI tidak dibawa,
      // jadi webhook adalah SATU-SATUNYA konsumen pesan masuk — tanpa itu pesan
      // dikonsumsi lalu dibuang di `if (!replyContent) return` jauh di bawah,
      // tanpa satu baris jejak pun.
      //
      // Dua keadaan tetangganya sudah diberi suara (device tak terbaca, webhook
      // tak terbaca); yang ini dulu satu-satunya yang diam. Biayanya satu baris
      // log per pesan masuk pada device yang salah konfigurasi — dan itu justru
      // yang diinginkan, karena tanpa itu tidak ada cara membedakan "tidak ada
      // yang mengirim" dari "pesannya masuk lalu dibuang".
      if (webhookUrl == null) {
        console.error('[pesan-masuk] device belum punya webhook, pesan TIDAK diproses | device:', userId);
        return;
      }

      if (webhookUrl != null) {
        webhookResponse = await sendWebhook({
          // Teks ASLI, bukan `command` yang sudah di-huruf-kecilkan untuk
          // pencocokan kata kunci. Isi pesan di Inbox dibaca manusia.
          command: teksAsli ?? command,
          bufferImage: bufferImage,
          from: from,
		  name: pushName,
          url: webhookUrl,
          participant: participantNumber,
		  webhook_full: getDeviceAll[0].webhook_full,
		  data: incomingData,
          // Jenis pesan (image/video/audio/document/sticker/lokasi/dll) —
          // webhook memakainya untuk mencatat pesan non-teks alih-alih
          // membuangnya.
          type: type ?? null
        });
      }

      if (webhookResponse === false || webhookResponse === undefined || typeof webhookResponse != 'object') {
        const replyorno = getDeviceAll[0].reply_when === 'All' ||
          (getDeviceAll[0].reply_when === 'Group' && remoteJid.includes('@g.us')) ||
          (getDeviceAll[0].reply_when === 'Personal' && !remoteJid.includes('@g.us'));

        if (replyorno === false) return;

        // CABANG BOT AI BAWAAN MPWA DICABUT DI DANWA.
        //
        // Dulu di sini ada tiga blok besar (typebot 1/2/3, ~250 baris) yang
        // memanggil ChatGPT/Gemini/Claude/DALL-E/Groq/DeepSeek/Bexa memakai
        // kunci API per-device. Kolom-kolom itu SENGAJA tidak dibawa ke DANWA
        // (migrasi 2026_08_09_150000: semuanya 0/37 terisi di produksi, dan
        // kolom yang tidak ada tidak bisa bocor).
        //
        // Karena kolomnya tidak ada, blok itu sudah tidak pernah tercapai —
        // `undefined != null` bernilai false. Ia tinggal sebagai ratusan baris
        // yang membuat pembaca berikutnya mengira bot AI masih hidup.
        //
        // Di DANWA balasan otomatis ditangani corong berjenjang aplikasi lewat
        // balasan webhook. Sampai di titik ini artinya webhook memang menjawab
        // "tidak ada balasan" — jadi yang tersisa hanya menandai pesannya
        // terbaca (kalau device menghendaki), lalu berhenti.
        if (getDeviceAll[0].can_read_message != 0) {
          try { await socket.readMessages([incomingData.key]); } catch {}
        }

        return;
      } else {
        if (getDeviceAll[0].webhook_read != 0) {
          socket.readMessages([incomingData.key]);
        }
        if (getDeviceAll[0].webhook_typing != 0) {
          await socket.presenceSubscribe(remoteJid);
          await socket.sendPresenceUpdate('composing', remoteJid);
        }
        if (getDeviceAll[0].delay != 0) {
          await new Promise(resolve => setTimeout(resolve, getDeviceAll[0].delay + '000'));
        }
        isQuoted = webhookResponse?.quoted ? true : false;
        replyContent = JSON.stringify(webhookResponse);
      }
      if (!replyContent) return;
    } else {
      const replyorno = commandMatch[0].reply_when === 'All' ||
        (commandMatch[0].reply_when === 'Group' && remoteJid.includes('@g.us')) ||
        (commandMatch[0].reply_when === 'Personal' && !remoteJid.includes('@g.us'));

      if (replyorno === false) return;

	  if (commandMatch[0].is_read != 0) {
        socket.readMessages([incomingData.key]);
      }
	  if (commandMatch[0].is_typing != 0) {
        await socket.presenceSubscribe(remoteJid);
        await socket.sendPresenceUpdate('composing', remoteJid);
      }
      if (commandMatch[0].delay != 0) {
        await new Promise(resolve => setTimeout(resolve, commandMatch[0].delay + '000'));
      }

      isQuoted = commandMatch[0].is_quoted ? true : false;
      replyContent = typeof commandMatch[0].reply === 'object' ? JSON.stringify(commandMatch[0].reply) : commandMatch[0].reply;
    }

    let tmp = replyContent;
	  if (typeof tmp === 'string') {
		tmp = tmp.replace(/{name}/g, pushName);
		try {
		  tmp = JSON.parse(tmp);
		} catch {
		  tmp = { text: tmp };
		}
	  } else if (tmp && typeof tmp === 'object') {
		if (typeof tmp.text === 'string') tmp.text = tmp.text.replace(/{name}/g, pushName);
		if (typeof tmp.caption === 'string') tmp.caption = tmp.caption.replace(/{name}/g, pushName);
	  } else {
		return;
	  }
	  replyContent = tmp;

	if (replyContent.text && replyContent.text.trim() !== '') {
		replyContent.text = randomizeText(replyContent.text);
		if (replyContent.footer && replyContent.footer.trim() !== '') {
			replyContent.text = `${replyContent.text}\n\n> _${replyContent.footer}_`;
			delete replyContent.footer;
		}
	}

    if (replyContent && typeof replyContent === 'object' && 'type' in replyContent) {
      let userJid = socket.user.id.replace(/:\d+/, '');
      if (replyContent.type == 'audio') {
        await socket.sendMessage(remoteJid, { audio: { url: replyContent.url }, ptt: true, mimetype: 'audio/mpeg' })
		await upsertBotReply(incomingData, socket, waToken, io, 'Audio')
		return
      }

	  if (replyContent.caption && replyContent.caption.trim() !== '') {
		if (replyContent.footer && replyContent.footer.trim() !== '') {
		  replyContent.caption = `${replyContent.caption}\n\n> _${replyContent.footer}_`;
		  delete replyContent.footer;
		}
	  } else if (replyContent.footer && replyContent.footer.trim() !== '') {
		replyContent.caption = `> _${replyContent.footer}_`;
		delete replyContent.footer;
	  }

	if (replyContent.type == 'sticker') {
	  await webp.load();

	  const urlNoQuery = replyContent.url.split('?')[0];
	  const ext = path.extname(urlNoQuery).toLowerCase();

	  if (ext === '.webp') {
		const r = await axios.get(replyContent.url, { responseType: 'arraybuffer' });
		const buf = Buffer.from(r.data);
		await socket.sendMessage(remoteJid, { sticker: buf });
		await upsertBotReply(incomingData, socket, waToken, io, 'Sticker');
		return;
	  }

	  const resp = await axios.get(replyContent.url, { responseType: 'arraybuffer' });
	  const img = await Jimp.read(Buffer.from(resp.data));
	  img.background = 0x00000000;
	  img.contain({ w: 512, h: 512, align: HorizontalAlign.CENTER | VerticalAlign.MIDDLE });
	  const { data, width, height } = img.bitmap;
	  const rgba = new Uint8ClampedArray(data.buffer, data.byteOffset, data.byteLength);
	  const webpBuf = await webp.encode({ data: rgba, width, height }, { quality: 60 });

	  await socket.sendMessage(remoteJid, { sticker: webpBuf });
	  await upsertBotReply(incomingData, socket, waToken, io, 'Sticker');
	  return;
	}

      const preparedMedia = await prepareMediaMessage(socket, {
		  caption: replyContent.caption ? replyContent.caption : '',
		  fileName: replyContent.filename,
		  media: replyContent.url,
		  mediatype: replyContent.type !== 'video' && replyContent.type !== 'image' ? 'document' : replyContent.type,
	  });

		const forwardMessage = JSON.parse(JSON.stringify(preparedMedia.message));

		if (forwardMessage.imageMessage) {
		  forwardMessage.imageMessage.viewOnce = replyContent.viewonce;
		} else if (forwardMessage.videoMessage) {
		  forwardMessage.videoMessage.viewOnce = replyContent.viewonce;
		}

		await socket.sendPresenceUpdate('paused', remoteJid);

		await socket.sendMessage(
		  remoteJid,
		  {
			forward: {
			  key: {
				remoteJid: userJid,
				fromMe: true,
			  },
			  message: forwardMessage,
			},
		  },
		  {
			quoted: isQuoted ? incomingData : null,
		  }
		);
		let last = 'Message'
		if (replyContent.type === 'image') last = replyContent.caption || 'Image'
		else if (replyContent.type === 'video') last = replyContent.caption || 'Video'
		else if (replyContent.type === 'document') last = replyContent.caption || 'Document'
		await upsertBotReply(incomingData, socket, waToken, io, last);
		return
    } else if (replyContent && typeof replyContent === 'object' && 'buttons' in replyContent) {
		  const buttonObjects = replyContent.buttons.map(buttonRawData => {
			const raw = buttonRawData.buttonText?.displayText || {};
			return new Button({
			  type: raw.type || 'reply',
			  displayText: raw.displayText,
			  id: buttonRawData.buttonId,
			  phoneNumber: raw.phoneNumber,
			  url: raw.url,
			  copyCode: raw.copyCode
			});
		  });

		  const formattedButtonMessage = formatButtonMsg(
			buttonObjects,
			replyContent?.footer,
			replyContent.text ?? replyContent?.caption,
			socket,
			replyContent?.image?.url
		  );

		  const messageId = ulid(Date.now());

		  return await socket.relayMessage(
			remoteJid,
			formattedButtonMessage,
			{ messageId }
		  );
	} else if (replyContent && typeof replyContent === 'object' && 'sections' in replyContent) {
		  const sectionObj = new Section({
			buttonText: replyContent.buttonText || 'Select',
			list: replyContent.sections
		  });

		  const formattedListMessage = await formatListMsg(
			[sectionObj],
			replyContent?.footer,
			replyContent.text ?? replyContent?.caption,
			socket,
			replyContent?.image?.url
		  );

		  const messageId = ulid(Date.now());

		  return await socket.relayMessage(
			remoteJid,
			formattedListMessage,
			{ messageId }
		  );
	} else if (replyContent && typeof replyContent === 'object') {
      await socket.sendMessage(remoteJid, replyContent, { quoted: isQuoted ? incomingData : null })
      await upsertBotReply(incomingData, socket, waToken, io, replyContent.text || replyContent.caption || 'Message')
    } else {
	  return;
	}
    return true;
  } catch (error) {
    console.log(error);
  }
};

async function downloadMedia(mediaMessage) {
  const stream = await downloadContentFromMessage(mediaMessage, 'image');
  const filePath = `./storage/${Date.now()}.jpg`;
  const fsSync = await import('fs');
  const writer = fsSync.default.createWriteStream(filePath);

  return new Promise((resolve, reject) => {
    stream.pipe(writer);
    writer.on('finish', () => resolve(filePath));
    writer.on('error', reject);
  });
}

async function sendWebhook({ command, bufferImage, from, name, url, participant, webhook_full, data, dariSaya = false, type = null }) {
  function isNumericKeyObject(o) {
    if (!o || typeof o !== 'object' || Array.isArray(o)) return false;
    const keys = Object.keys(o);
    if (keys.length < 8) return false;
    for (let i = 0; i < keys.length; i++) if (!/^\d+$/.test(keys[i])) return false;
    return true;
  }

  const DROP_KEY_REGEX = /(sha(256|1|512)|md5|thumbnail|mediaKey)$/i;

  function sanitize(input) {
    if (input === null || typeof input !== 'object') return input;
    if (Array.isArray(input)) return input.map(sanitize).filter(v => v !== undefined);
    const out = {};
    for (const [k, v] of Object.entries(input)) {
      if (k === 'messageContextInfo') continue;
      if (DROP_KEY_REGEX.test(k)) continue;
      if (isNumericKeyObject(v)) continue;
      const cleaned = sanitize(v);
      if (cleaned !== undefined) out[k] = cleaned;
    }
    return out;
  }

  const baseFields = {
    message: command,
    bufferImage: bufferImage === undefined ? null : bufferImage,
    from: from,
    name: name,
    participant: participant,
    // 1 = pesan ini DIKIRIM pemilik nomor dari perangkat lain (HP/WA Web),
    // bukan pesan masuk. Webhook mencatatnya sebagai arah KELUAR.
    dari_saya: dariSaya ? 1 : 0,
    // Jenis pesan dari pengurai gerbang; null = teks biasa.
    type: type ?? null,
    // Key pesan WhatsApp (id + participant) ikut dikirim supaya panel bisa
    // menyimpannya dan pesan bisa dihapus-untuk-semua belakangan (perintah
    // pemilik 2026-12-14). Pesan edit: key ASLI ada di protocolMessage.key,
    // id edit-nya sendiri tidak bisa dipakai menghapus pesan asal.
    wa_id: data?.message?.protocolMessage?.key?.id || data?.key?.id || null,
    pengirim_jid: data?.message?.protocolMessage?.key?.participant || data?.key?.participant || participant || null
  };

  try {
    let payload;
    if (webhook_full != 1) {
      payload = baseFields;
    } else {
      const cloned = typeof structuredClone === 'function' ? structuredClone(data || {}) : JSON.parse(JSON.stringify(data || {}));
      const sanitizedData = sanitize(cloned);
      payload = { ...baseFields, data: sanitizedData };
    }

    const res = await axios.post(url, payload, { headers: { 'Content-Type': 'application/json; charset=utf-8' }, maxBodyLength: Infinity, maxContentLength: Infinity });
    return res && res.data !== undefined ? res.data : true;
  } catch (error) {
    console.log('error send webhook', error);
    return false;
  }
}








function clearChatSession() {
  console.log("The session has been cleaned.");
  chatSessions.clear();
}

export { IncomingMessage, clearChatSession };
