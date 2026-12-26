# Arsitektur AI Asisten Grup (Richard)

Dokumen ini menjawab pertanyaan yang sering muncul: asisten AI di grup
WhatsApp pada deployment penulis ("Richard") itu pakai apa? Muse
langsung lewat VM, agent hook, atau bridge OpenAI-compatible?

Jawaban singkat: **agent hook**. Gateway Baileys di repo ini **tidak
memegang API key AI sama sekali** dan **bukan** bridge
OpenAI-compatible. Gateway hanya mendeteksi pemicu dan menulis event;
yang "mikir" adalah agent AI yang berjalan di mesin yang sama (pada
deployment penulis: agent Muse di VM), dibangunkan oleh hook.
Script jembatannya ada di
[`automation/mention-ai.example.py`](../automation/mention-ai.example.py)
— contoh bersih dari script produksi penulis (JID/nama grup/path
pribadi diganti konfigurasi environment, logika intinya sama).

## Alur

```
Anggota grup mention nomor asisten / reply pesan asisten /
quote pesan spam + kata "lapor"
        |
        v
Gateway (Baileys) mendeteksi pemicu
  - mention tampil di rekaman sebagai @<LID>, bukan @<nomor>
  - event ditulis ke file JSONL:
      data/storage/mention-events.jsonl   (m-<wa_id>)
      data/storage/reply-events.jsonl     (r-<wa_id>)
      data/storage/report-events.jsonl    (x-<wa_id>, laporan spam)
  - isi event: teks, pengirim, group JID asal, device asal,
    konteks pesan yang di-quote (bila ada)
        |
        v
Hook/cron polling tiap ±30 detik:  mention-ai.py check
  - menyaring pemicu yang belum dijawab, kapabilitas aktif,
    dan masih dalam cap (maks 3 per wake, 15 per jam)
  - pemicu belum terjawab > 3 menit dibangunkan ulang
    (pending re-wake, supaya tidak macet diam-diam)
        |
        v
Agent AI dibangunkan dengan isi pemicu + konteks grup asal
  - persona asisten ("Richard": teman curhat, kata ganti "aku",
    gaya santai) hidup di PROMPT agent/hook, bukan di gateway
  - agent menyusun balasan, atau memutuskan skip / eksekusi laporan
        |
        v
Agent mengirim lewat script yang sama:
  echo "teks balasan" | mention-ai.py send <id>     (teks dari stdin)
  mention-ai.py skip <id>                           (tidak dijawab)
  mention-ai.py eksekusi-laporan <id>               (hapus spam)
        |
        v
Script memvalidasi lalu menembak endpoint gateway
(backend-send-text / backend-send-media) dengan token device asal
event, dan menandai pemicu terjawab (anti-dobel).
```

## Pemisahan konteks per chat

- Setiap event membawa **group JID + device asal**. Konteks percakapan
  yang diambil untuk agent (`mention-ai.py context <id>`) hanya dari
  grup asal pemicu itu — riwayat antar grup tidak dicampur.
- Layanan per grup diatur **matriks kapabilitas** di DB
  (`group_capabilities`: `richard` / `moderation` / `report` per
  pasangan device + group_jid, plus `richard_config` untuk
  persona/nada per grup dan `wa_devices.batas_richard_per_jam`).
  Catatan: nama kapabilitas `richard` di DB memang nama persona
  penulis; anggap saja artinya "asisten AI aktif di grup ini".
- Pengiriman **ditolak** bila kapabilitas asisten tidak aktif untuk
  pasangan (device, grup) asal event, atau device-nya dimatikan.
  Tidak ada fallback "kirim ke grup utama" — asal event tidak dikenal
  = ditolak. Ini yang mencegah asisten nyasar bicara di grup yang
  tidak seharusnya dilayani (mis. grup prospek yang hanya direkam).
- DB tidak terbaca: fallback hanya device asisten dari konfigurasi
  berkas; device lain fail-closed.

## Batas dan pengaman

- Maks **3 balasan per wake**, **15 per jam** (global + per device).
- Pemicu yang sudah dijawab/dilewati ditolak untuk dikirim ulang
  (anti-dobel bila dua proses balapan).
- Laporan spam (`quote + lapor/report/spam/hapus`): bila pelapor
  admin grup, gateway menghapus langsung; selain itu agent yang
  menilai dulu, baru `eksekusi-laporan` menghapus dengan key pesan
  aslinya. Laporan yang ternyata bukan spam ditolak, tidak ada yang
  dihapus.
- Pesan yang diedit anggota tetap terdeteksi: gateway membuka
  `protocolMessage` edit dan memakai wa_id pesan aslinya, jadi
  mention hasil editan terbaca tanpa balasan dobel.
- Media: dokumen hanya `.md`, gambar `.jpg/.jpeg/.png/.webp`.

## Kalau tidak pakai Muse

Titik gantinya jelas: langkah "agent AI dibangunkan" di diagram atas.
Gateway dan `mention-ai.py` tidak peduli siapa yang menyusun teks
balasan. Adaptasinya:

1. Ganti hook Muse dengan cron/systemd timer yang menjalankan
   `mention-ai.py check` tiap ±30 detik.
2. Untuk tiap pemicu di output JSON, ambil konteks
   (`mention-ai.py context <id>`), susun prompt (persona Anda +
   konteks + teks pemicu), panggil LLM API pilihan Anda
   (OpenAI/Anthropic/lokal — API key-nya di proses Anda ini, bukan
   di gateway).
3. Kirim hasil model lewat stdin:
   `printf '%s' "$balasan" | mention-ai.py send <id>`,
   atau `skip <id>` bila tidak perlu dijawab.
4. Hormati cap dan pending re-wake yang sudah ada di script; jangan
   bypass validasi kapabilitasnya.

Konfigurasi yang perlu diisi ada di header
`automation/mention-ai.example.py` (environment `GATEWAY_DEPLOY`,
`WA_GRUP_UTAMA`, `WA_ASISTEN_LID`, `WA_ASISTEN_DEVICE`, dst.).
Kredensial DB dibaca script dari `data/.env` deployment dan tidak
pernah dicetak.
