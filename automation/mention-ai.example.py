#!/usr/bin/env python3
"""Contoh jembatan jawab-AI (mention/reply/report) untuk whatsapp-gateway.

Ini CONTOH implementasi yang dipakai produksi oleh penulis, disanitasi
untuk publik: semua JID grup, nama grup, LID asisten, dan path pribadi
diganti konfigurasi environment. Logika intinya sama persis.

Arsitektur singkat (detail: docs/ARSITEKTUR-AI.md):
  gateway Baileys TIDAK memegang API key AI dan bukan bridge
  OpenAI-compatible. Gateway hanya menulis event JSONL saat ada yang
  mention nomor asisten, reply ke pesan asisten, atau quote pesan +
  kata "lapor" (laporan spam). Sebuah hook/cron di mesin yang sama
  mem-polling `check` tiap ±30 detik; bila ada pemicu baru, agent AI
  (di deployment penulis: agent Muse di VM yang sama) dibangunkan,
  menyusun balasan, lalu mengirimnya lewat `send <id>` (teks dari
  stdin). Persona asisten hidup di prompt agent, bukan di script ini.

Mode:
  - `check`           : cari pemicu baru yang belum dijawab, cetak JSON
                        {mentions: [...]}. Dipakai hook/cron pemicu.
  - `context <id>`    : konteks percakapan sebelum pemicu (DB panel
                        untuk grup utama; untaian event untuk grup lain).
  - `send <id>`       : baca balasan dari stdin, kirim ke grup asal
                        pemicu lewat gateway backend-send-text, tandai
                        terjawab.
  - `send-media <id> <path> [caption]` : kirim file ke grup asal pemicu
                        lewat backend-send-media. Dokumen hanya .md;
                        gambar .jpg/.jpeg/.png/.webp.
  - `kirim-media <jid> <path> [caption]` : kirim file langsung ke JID.
  - `skip <id>`       : tandai tidak perlu dijawab.
  - `eksekusi-laporan <id>` : hapus pesan yang dilaporkan spam.

Pemisahan konteks: tiap event membawa group JID + device asal; konteks
yang diambil hanya dari grup asal itu, dan pengiriman ditolak bila
kapabilitas asisten tidak aktif untuk pasangan (device, group_jid)
tersebut di DB (group_capabilities). Cap: maks 3 balasan per wake,
15 per jam (global + per device). Pemicu yang belum terjawab
dibangunkan ulang setelah 3 menit (pending re-wake).

Konfigurasi (environment):
  GATEWAY_DEPLOY   folder deploy gateway/panel (default: folder script)
  MENTION_AI_STATE file state JSON (default: ~/.mention-ai-state.json)
  WA_GRUP_UTAMA    JID grup utama, mis. 120363000000000000@g.us
  WA_GRUP_UTAMA_NAMA nama tampil grup utama
  WA_ASISTEN_LID   LID nomor asisten (mention tampil sebagai @<LID>)
  WA_ASISTEN_DEVICE nama device asisten di tabel wa_devices
  WA_GRUP_UTAMA_PERCAKAPAN_ID id percakapan grup utama di tabel panel
  DB_*             kredensial DB dibaca dari $GATEWAY_DEPLOY/data/.env
                   (tidak pernah dicetak). pymysql di-vendor di tools/
                   pada deployment penulis; di sini cukup `pip install
                   pymysql` atau sesuaikan import-nya.
"""
import json
import os
import re
import sys
import time
import urllib.parse
import urllib.request

DEPLOY = os.environ.get("GATEWAY_DEPLOY", os.path.dirname(os.path.abspath(__file__)))
sys.path.insert(0, os.path.join(DEPLOY, "tools"))
sys.path.insert(0, DEPLOY)
import pymysql  # noqa: E402

STATE_FILE = os.environ.get("MENTION_AI_STATE", os.path.expanduser("~/.mention-ai-state.json"))
REPLY_EVENTS_FILE = os.path.join(DEPLOY, "data/storage/reply-events.jsonl")
MENTION_EVENTS_FILE = os.path.join(DEPLOY, "data/storage/mention-events.jsonl")
REPORT_EVENTS_FILE = os.path.join(DEPLOY, "data/storage/report-events.jsonl")
MODERATION_LOG_FILE = os.path.join(DEPLOY, "data/storage/moderation-log.jsonl")
GROUP_PERCAKAPAN_ID = int(os.environ.get("WA_GRUP_UTAMA_PERCAKAPAN_ID", "0"))
# Ganti dengan JID grup Anda (lihat di panel/DB tabel groups).
MAIN_JID = os.environ.get("WA_GRUP_UTAMA", "120363000000000000@g.us")
GROUP_NAMES = {MAIN_JID: os.environ.get("WA_GRUP_UTAMA_NAMA", "Grup Utama")}
# Laporan spam diterima dari grup yang kapabilitas moderation-nya aktif
# di DB; fallback berkas hanya mengenal grup utama.
REPORT_GROUP_NAMES = dict(GROUP_NAMES)
# Mention ke nomor asisten tampil di rekaman sebagai @<LID>, bukan @<nomor>.
ASSISTANT_LID = os.environ.get("WA_ASISTEN_LID", "00000000000000")
MENTION_TAG = "@" + ASSISTANT_LID
MAX_REPLIES_PER_HOUR = 15
MAX_PER_WAKE = 3
PENDING_REWAKE_SECS = 180  # jangan sampai macet >3 menit
# Konfigurasi terpusat dari panel (P1a): storage/richard-config.json +
# kill switch storage/panel-killswitch.json. Berkas absen/rusak = jatuh
# ke default hardcode di atas — asisten tidak mati karena config rusak.
RICHARD_CONFIG_FILE = os.path.join(DEPLOY, "data/storage/richard-config.json")
KILL_SWITCH_FILE = os.path.join(DEPLOY, "data/storage/panel-killswitch.json")


def load_richard_config():
    """{grup_aktif: {jid: nama}, persona: {jid: {...}}, per_wake, per_jam}."""
    cfg = {
        "grup_aktif": dict(GROUP_NAMES),
        "persona": {},
        "per_wake": MAX_PER_WAKE,
        "per_jam": MAX_REPLIES_PER_HOUR,
    }
    try:
        with open(RICHARD_CONFIG_FILE) as f:
            mentah = json.load(f)
        grup = mentah.get("grup") or {}
        aktif = {}
        for jid, nama in GROUP_NAMES.items():
            g = grup.get(jid) or {}
            if g.get("aktif") is not False:
                aktif[jid] = nama
            cfg["persona"][jid] = {
                "persona": str(g.get("persona") or ""),
                "nada": str(g.get("nada") or ""),
            }
        cfg["grup_aktif"] = aktif
        batas = mentah.get("batas") or {}
        cfg["per_wake"] = max(1, min(10, int(batas.get("per_wake") or MAX_PER_WAKE)))
        cfg["per_jam"] = max(1, min(60, int(batas.get("per_jam") or MAX_REPLIES_PER_HOUR)))
    except Exception:
        pass
    return cfg


def asisten_ai_aktif():
    """Kill switch panel; absen/rusak = AKTIF."""
    try:
        with open(KILL_SWITCH_FILE) as f:
            isi = json.load(f)
        return not (isinstance(isi, dict) and isi.get("asisten-ai") is False)
    except Exception:
        return True


# --- Multi-nomor (Fase 0+1+2): peta layanan dual-read ---------------------
# Sumber kebenaran = DB (group_capabilities + richard_config + wa_devices).
# DB tidak terbaca -> fallback HANYA device asisten dari berkas/konstanta lama
# (perilaku komunitas tidak regresi); device lain fail-closed karena tidak
# ada di peta fallback. Event lama tanpa field `device` = device asisten.
DEFAULT_DEVICE_TOKEN = os.environ.get("WA_ASISTEN_DEVICE", "asisten")
_PETA_CACHE = None


def _peta_fallback():
    cfg = load_richard_config()
    richard = {}
    for jid, nama in cfg["grup_aktif"].items():
        p = cfg["persona"].get(jid) or {}
        richard[(DEFAULT_DEVICE_TOKEN, jid)] = {
            "nama": nama,
            "persona": p.get("persona") or "",
            "nada": p.get("nada") or "",
        }
    return {
        "sumber": "fallback",
        "devices": {
            DEFAULT_DEVICE_TOKEN: {
                "id": None,
                "token": DEFAULT_DEVICE_TOKEN,
                "enabled": True,
                "batas_per_jam": cfg["per_jam"],
                "peran": "komunitas",
            }
        },
        "richard": richard,
        # Laporan spam (+report) = bagian moderasi: 6 grup lama persis.
        "moderation": {
            (DEFAULT_DEVICE_TOKEN, jid): {"nama": nama}
            for jid, nama in REPORT_GROUP_NAMES.items()
        },
        "report": {
            (DEFAULT_DEVICE_TOKEN, MAIN_JID): {"nama": GROUP_NAMES[MAIN_JID]},
        },
        "per_wake": cfg["per_wake"],
        "per_jam_global": cfg["per_jam"],
    }


def muat_peta_layanan():
    """Peta {(token_device, group_jid): {...}} per kapabilitas + device.

    DB dulu; pengecualian apa pun (DB mati/tabel belum ada) -> fallback
    device asisten saja. DB terbaca tapi sel OFF = dihormati (bukan fallback).
    """
    global _PETA_CACHE
    if _PETA_CACHE is not None:
        return _PETA_CACHE
    cfg_file = load_richard_config()  # per_wake + cap global lama tetap dari berkas
    try:
        conn = db()
        try:
            cur = conn.cursor()
            cur.execute(
                "SELECT id, nama, peran, enabled, batas_richard_per_jam FROM wa_devices"
            )
            devices = {}
            for r in cur.fetchall():
                devices[r["nama"]] = {
                    "id": r["id"],
                    "token": r["nama"],
                    "enabled": bool(r["enabled"]),
                    "batas_per_jam": max(1, int(r["batas_richard_per_jam"] or MAX_REPLIES_PER_HOUR)),
                    "peran": r.get("peran") or "",
                }
            if DEFAULT_DEVICE_TOKEN not in devices:
                raise RuntimeError("device device asisten tidak ada di DB")
            cur.execute(
                "SELECT d.nama AS token, gc.group_jid, gc.capability, g.nama AS nama_grup"
                " FROM group_capabilities gc"
                " JOIN wa_devices d ON d.id = gc.device_id"
                " LEFT JOIN groups g ON g.group_jid = gc.group_jid"
                " WHERE gc.enabled = 1"
                " AND gc.capability IN ('richard','moderation','report')"
            )
            peta = {
                "sumber": "db",
                "devices": devices,
                "richard": {},
                "moderation": {},
                "report": {},
                "per_wake": cfg_file["per_wake"],
                "per_jam_global": cfg_file["per_jam"],
            }
            for r in cur.fetchall():
                jid = r["group_jid"]
                nama = r.get("nama_grup") or REPORT_GROUP_NAMES.get(jid) or jid
                peta[r["capability"]][(r["token"], jid)] = {"nama": nama}
            cur.execute(
                "SELECT d.nama AS token, rc.group_jid, rc.aktif, rc.persona, rc.nada"
                " FROM richard_config rc JOIN wa_devices d ON d.id = rc.device_id"
            )
            for r in cur.fetchall():
                kunci = (r["token"], r["group_jid"])
                if kunci not in peta["richard"]:
                    continue  # kapabilitas OFF menang atas richard_config
                if not r["aktif"]:
                    del peta["richard"][kunci]  # toggle panel per grup
                    continue
                peta["richard"][kunci]["persona"] = r.get("persona") or ""
                peta["richard"][kunci]["nada"] = r.get("nada") or ""
            cur.close()
        finally:
            conn.close()
    except Exception:
        peta = _peta_fallback()
    _PETA_CACHE = peta
    return peta


def token_event(ev):
    """Token device asal event; event lama tanpa field device = device asisten."""
    return str((ev or {}).get("device") or (ev or {}).get("device_token") or DEFAULT_DEVICE_TOKEN)


def _device_aktif(peta, token):
    d = peta["devices"].get(token)
    return bool(d and d.get("enabled"))


def _sel_on(peta, kapabilitas, token, jid):
    """Sel kapabilitas ON di DB dan kill switch device tidak dimatikan."""
    return _device_aktif(peta, token) and (token, jid) in peta.get(kapabilitas, {})


def _token_untuk_grup(peta, jid, kapabilitas=("richard", "moderation", "report")):
    """Resolusi token untuk kirim manual ke grup (tanpa event asal).

    Env MENTION_AI_DEVICE_TOKEN menang bila device itu memang melayani grup;
    selain itu device asisten bila melayani (perilaku lama), atau satu-satunya
    device pelayan. Grup tanpa sel ON (mis. grup tanpa kapabilitas) -> None.
    """
    kandidat = [
        t
        for t in peta["devices"]
        if _device_aktif(peta, t)
        and any((t, jid) in peta.get(k, {}) for k in kapabilitas)
    ]
    env_token = os.environ.get("MENTION_AI_DEVICE_TOKEN") or None
    if env_token:
        return env_token if env_token in kandidat else None
    if DEFAULT_DEVICE_TOKEN in kandidat:
        return DEFAULT_DEVICE_TOKEN
    return kandidat[0] if len(kandidat) == 1 else None


def rapikan_replies(st, now=None):
    """Pangkas daftar balasan global + per device ke jendela 1 jam.

    Format state lama dipertahankan: `replies` tetap daftar global;
    `replies_by_device` kunci baru {token: [epoch]}.
    """
    now = now or time.time()
    st.setdefault("pending", {})
    st.setdefault("answered", [])
    st["replies"] = [t for t in st.get("replies", []) if now - t < 3600]
    per_device = st.get("replies_by_device") or {}
    st["replies_by_device"] = {
        token: [t for t in daftar if now - t < 3600]
        for token, daftar in per_device.items()
    }
    return st


def load_env():
    env = {}
    with open(os.path.join(DEPLOY, "data/.env")) as f:
        for line in f:
            line = line.strip()
            if not line or line.startswith("#") or "=" not in line:
                continue
            k, v = line.split("=", 1)
            env[k.strip()] = v.strip().strip('"').strip("'")
    return env


def db():
    env = load_env()
    return pymysql.connect(
        host="127.0.0.1",
        user=env["DB_USERNAME"],
        password=env["DB_PASSWORD"],
        database=env.get("DB_DATABASE", "whatsapp_gateway"),
        cursorclass=pymysql.cursors.DictCursor,
        connect_timeout=5,
        read_timeout=10,
    )


def load_state():
    try:
        with open(STATE_FILE) as f:
            return json.load(f)
    except Exception:
        return None


def save_state(st):
    os.makedirs(os.path.dirname(STATE_FILE), exist_ok=True)
    tmp = STATE_FILE + ".tmp"
    with open(tmp, "w") as f:
        json.dump(st, f)
    os.replace(tmp, STATE_FILE)


def pending_ts(st, pid):
    v = st["pending"].get(pid)
    if isinstance(v, dict):
        return v.get("ts", 0)
    return v or 0


def _asal_item(st, pid):
    """(group_jid, token_device) asal item, TANPA fallback tebak-tebakan.

    Bug 2026-12-05: versi lama mengembalikan MAIN_JID bila item tidak ada di
    pending — akibatnya balasan untuk grup pengurus yang telanjur ditandai
    terjawab (balapan dua pengirim) terkirim DOBEL ke grup utama. Sekarang:
    pending (ditulis mode check sesudah gerbang kapabilitas) menang; item
    event (r-/m-/x-) dicari grup+device aslinya dari berkas event; item
    angka (DB grup utama) memang selalu MAIN_JID/device asisten; selain itu
    (None, None) = kirim ditolak.
    """
    pid = str(pid)
    v = (st.get("pending") or {}).get(pid)
    group = v.get("group") if isinstance(v, dict) else None
    token = v.get("device") if isinstance(v, dict) else None
    if pid[:2] in ("r-", "m-", "x-"):
        ev = find_event(pid, token)
        if ev is not None:
            group = group or ev.get("group")
            token = token or token_event(ev)
        if not group:
            return None, None
        return group, token or DEFAULT_DEVICE_TOKEN
    return group or MAIN_JID, token or DEFAULT_DEVICE_TOKEN


def pending_group(st, pid):
    return _asal_item(st, pid)[0]


def pending_device(st, pid):
    return _asal_item(st, pid)[1]


def read_events(path, names=None):
    """Event JSONL; names=None = semua grup (pemanggil menegakkan sel
    kapabilitas per device), selain itu hanya grup di names."""
    events = []
    try:
        with open(path) as f:
            lines = f.readlines()[-400:]
    except Exception:
        return events
    for line in lines:
        try:
            ev = json.loads(line)
        except Exception:
            continue
        if ev.get("wa_id") and ev.get("group") and (names is None or ev["group"] in names):
            events.append(ev)
    return events


def fmt_ts(ts):
    return time.strftime("%Y-%m-%d %H:%M:%S", time.localtime(ts or time.time()))


SENDER_RE = re.compile(r"^\[(.*) \((\d+)\)\] (.*)$", re.S)


def parse_pesan(row):
    m = SENDER_RE.match(row["isi"] or "")
    if m:
        return {
            "id": row["id"],
            "sender_name": m.group(1),
            "sender_lid": m.group(2),
            "text": m.group(3),
            "pada": str(row["pada"]),
        }
    return {
        "id": row["id"],
        "sender_name": "?",
        "sender_lid": "?",
        "text": row["isi"] or "",
        "pada": str(row["pada"]),
    }


def mode_check():
    if not asisten_ai_aktif():
        # Kill switch panel: kosong, state TIDAK dimajukan.
        print(json.dumps({"mentions": [], "kill_switch": True}))
        return
    peta = muat_peta_layanan()
    st = load_state()
    try:
        conn = db()
    except Exception as e:
        # DB mati: jangan bangunkan agen, state tidak dimajukan (dulu crash;
        # hook memperlakukannya sama: tidak ada wake).
        print(json.dumps({"mentions": [], "db_error": str(e)[:200]}))
        return
    cur = conn.cursor()
    if st is None:
        cur.execute(
            "SELECT COALESCE(MAX(id),0) AS mx FROM pesan WHERE percakapan_id=%s",
            (GROUP_PERCAKAPAN_ID,),
        )
        st = {
            "last_seen_id": int(cur.fetchone()["mx"]),
            "pending": {},
            "answered": [],
            "replies": [],
            "replies_by_device": {},
        }
        save_state(st)
        print(json.dumps({"mentions": [], "initialized": True}))
        return
    now = time.time()
    rapikan_replies(st, now)
    mentions = []

    # --- Grup utama: mention dari rekaman DB (rekaman device asisten) ---
    cur.execute(
        "SELECT id, isi, pada FROM pesan WHERE percakapan_id=%s AND arah='masuk' "
        "AND id>%s ORDER BY id ASC LIMIT 200",
        (GROUP_PERCAKAPAN_ID, st["last_seen_id"]),
    )
    rows = cur.fetchall()
    if rows:
        st["last_seen_id"] = rows[-1]["id"]
    sel_utama = peta["richard"].get((DEFAULT_DEVICE_TOKEN, MAIN_JID))
    if sel_utama and _device_aktif(peta, DEFAULT_DEVICE_TOKEN):
        for r in rows:
            if MENTION_TAG not in (r["isi"] or ""):
                continue
            pid = str(r["id"])
            if pid in st["answered"]:
                continue
            if pending_ts(st, pid) and now - pending_ts(st, pid) < PENDING_REWAKE_SECS:
                continue
            item = parse_pesan(r)
            item["group_jid"] = MAIN_JID
            item["group_name"] = sel_utama["nama"]
            item["device"] = DEFAULT_DEVICE_TOKEN
            mentions.append(item)

    # --- Event gerbang: reply + mention + laporan spam, per device asal ---
    # Event hanya dilayani bila sel kapabilitasnya ON untuk device asal:
    # reply/mention -> richard, laporan spam -> moderation. Grup prospek
    # (semua sel OFF) dan device enabled=0 tidak pernah mengantre.
    kunci_dipakai = {
        (m["device"], m["group_jid"], m["sender_lid"], m["text"]) for m in mentions
    }

    def antre(ev, item_id, kind, extra=None):
        if item_id in st["answered"]:
            return
        if pending_ts(st, item_id) and now - pending_ts(st, item_id) < PENDING_REWAKE_SECS:
            return
        token = token_event(ev)
        kunci = (token, ev["group"], ev.get("sender_lid") or "?", ev.get("text") or "")
        if kunci in kunci_dipakai:
            return
        kunci_dipakai.add(kunci)
        sel = (
            peta["moderation"].get((token, ev["group"]))
            if kind == "report"
            else peta["richard"].get((token, ev["group"]))
        )
        item = {
            "id": item_id,
            "kind": kind,
            "sender_name": ev.get("sender_name") or "?",
            "sender_lid": ev.get("sender_lid") or "?",
            "text": ev.get("text") or "",
            "pada": fmt_ts(ev.get("ts")),
            "group_jid": ev["group"],
            "group_name": (sel or {}).get("nama") or REPORT_GROUP_NAMES.get(ev["group"], "?"),
            "device": token,
        }
        if extra:
            item.update(extra)
        mentions.append(item)

    for ev in read_events(REPLY_EVENTS_FILE, None):
        if _sel_on(peta, "richard", token_event(ev), ev["group"]):
            antre(ev, "r-" + ev["wa_id"], "reply", {"quoted_text": ev.get("quoted_text") or ""})
    for ev in read_events(MENTION_EVENTS_FILE, None):
        if ev["group"] == MAIN_JID and token_event(ev) == DEFAULT_DEVICE_TOKEN:
            continue  # grup utama device asisten dilayani dari DB
        if _sel_on(peta, "richard", token_event(ev), ev["group"]):
            antre(ev, "m-" + ev["wa_id"], "mention")
    # Laporan spam anggota (alur "+report"): pelapor membalas pesan spam
    # dengan kata perintah. Agen meninjau target_text; eksekusi lewat mode
    # eksekusi-laporan. (Laporan dari admin sudah dieksekusi gateway
    # langsung dan tidak muncul di sini.)
    for ev in read_events(REPORT_EVENTS_FILE, None):
        if _sel_on(peta, "moderation", token_event(ev), ev["group"]):
            antre(
                ev,
                "x-" + ev["wa_id"],
                "report",
                {
                    "reporter_name": ev.get("reporter_name") or "?",
                    "target_text": ev.get("target_text") or "",
                    "target_sender": ev.get("target_sender") or "",
                    "target_sticker_file": ev.get("target_sticker_file") or "",
                },
            )

    mentions.sort(key=lambda m: str(m["pada"]))
    # Kuota dua tingkat: cap global lama + cap per device/jam
    # (wa_devices.batas_richard_per_jam). Semantik sama seperti dulu:
    # gerbang dicek sebelum wake, bukan dipotong di tengah wake.
    if mentions and len(st["replies"]) >= peta["per_jam_global"]:
        print(json.dumps({"mentions": [], "capped": True}))
        save_state(st)
        return
    lolos = []
    capped_devices = []
    for m in mentions:
        batas = (peta["devices"].get(m["device"]) or {}).get(
            "batas_per_jam", MAX_REPLIES_PER_HOUR
        )
        if len(st["replies_by_device"].get(m["device"], [])) >= batas:
            if m["device"] not in capped_devices:
                capped_devices.append(m["device"])
            continue
        lolos.append(m)
    if mentions and not lolos:
        print(json.dumps({"mentions": [], "capped": True, "capped_devices": capped_devices}))
        save_state(st)
        return
    terpilih = lolos[: peta["per_wake"]]
    for m in terpilih:
        st["pending"][str(m["id"])] = {
            "ts": now,
            "group": m["group_jid"],
            "device": m["device"],
        }
        # Persona/nada sel richard disertakan agar worker membacanya.
        sel = peta["richard"].get((m["device"], m["group_jid"])) or {}
        if sel.get("persona"):
            m["persona"] = sel["persona"]
        if sel.get("nada"):
            m["nada"] = sel["nada"]
    save_state(st)
    print(json.dumps({"mentions": terpilih}, ensure_ascii=False))

def find_event(item_id, token=None):
    """Cari event mentah untuk id 'r-'/'m-'/'x-' di berkas JSONL.

    Semua grup dibaca (gerbang kapabilitas ditegakkan pemanggil); bila
    token device diketahui, event dari device itu diutamakan — wa_id yang
    sama bisa terlihat dua nomor di grup yang sama.
    """
    prefix, wa_id = item_id[:2], item_id[2:]
    paths = []
    if prefix == "r-":
        paths = [REPLY_EVENTS_FILE]
    elif prefix == "m-":
        paths = [MENTION_EVENTS_FILE]
    elif prefix == "x-":
        paths = [REPORT_EVENTS_FILE]
    cocok = []
    for p in paths:
        for ev in read_events(p, None):
            if ev["wa_id"] == wa_id:
                cocok.append(ev)
    if not cocok:
        return None
    if token:
        for ev in cocok:
            if token_event(ev) == token:
                return ev
    return cocok[0]


def mode_context(item_id):
    item_id = str(item_id)
    if item_id.startswith("x-"):
        ev = find_event(item_id)
        if ev is None:
            print(json.dumps([]))
            return
        print(
            json.dumps(
                [
                    {
                        "pelapor": ev.get("reporter_name") or "?",
                        "perintah": ev.get("text") or "",
                        "pesan_dilaporkan": ev.get("target_text") or "",
                        "pengirim_pesan_dilaporkan": ev.get("target_sender") or "",
                        "berkas_stiker": (
                            os.path.join(DEPLOY, "data/storage", ev["target_sticker_file"])
                            if ev.get("target_sticker_file")
                            else ""
                        ),
                    }
                ],
                ensure_ascii=False,
            )
        )
        return
    if item_id.startswith(("r-", "m-")):
        ev = find_event(item_id)
        if ev is None:
            print(json.dumps([]))
            return
        if ev["group"] == MAIN_JID and token_event(ev) == DEFAULT_DEVICE_TOKEN:
            # Grup utama device asisten: konteks dari DB (jendela waktu longgar;
            # pada di DB campuran UTC/WIB).
            conn = db()
            cur = conn.cursor()
            batas = fmt_ts(ev.get("ts", 0) + 600)
            cur.execute(
                "SELECT id, isi, pada FROM pesan WHERE percakapan_id=%s AND arah='masuk' "
                "AND pada<=%s ORDER BY id DESC LIMIT 12",
                (GROUP_PERCAKAPAN_ID, batas),
            )
            rows = list(reversed(cur.fetchall()))
            print(json.dumps([parse_pesan(r) for r in rows], ensure_ascii=False))
            return
        # Grup pengurus: tidak ada rekaman DB — konteks dari untaian event
        # grup yang sama sampai waktu pemicu.
        semua = read_events(REPLY_EVENTS_FILE, None) + read_events(MENTION_EVENTS_FILE, None)
        utas = [
            e
            for e in semua
            if e["group"] == ev["group"]
            and token_event(e) == token_event(ev)
            and e.get("ts", 0) <= ev.get("ts", 0)
        ]
        utas.sort(key=lambda e: e.get("ts", 0))
        print(
            json.dumps(
                [
                    {
                        "sender_name": e.get("sender_name") or "?",
                        "text": e.get("text") or "",
                        "pada": fmt_ts(e.get("ts")),
                    }
                    for e in utas[-12:]
                ],
                ensure_ascii=False,
            )
        )
        return
    conn = db()
    cur = conn.cursor()
    cur.execute(
        "SELECT id, isi, pada FROM pesan WHERE percakapan_id=%s AND arah='masuk' "
        "AND id<%s ORDER BY id DESC LIMIT 12",
        (GROUP_PERCAKAPAN_ID, int(item_id)),
    )
    rows = list(reversed(cur.fetchall()))
    print(json.dumps([parse_pesan(r) for r in rows], ensure_ascii=False))


def mark_done(st, item_id, replied, token=DEFAULT_DEVICE_TOKEN):
    rapikan_replies(st)
    st["pending"].pop(str(item_id), None)
    st["answered"].append(str(item_id))
    st["answered"] = st["answered"][-500:]
    if replied:
        sekarang = time.time()
        st["replies"].append(sekarang)
        st["replies_by_device"].setdefault(token, []).append(sekarang)


def mode_send(item_id):
    item_id = str(item_id)
    text = sys.stdin.read().strip()
    if not text:
        print(json.dumps({"ok": False, "error": "teks kosong"}))
        return
    st = load_state() or {"last_seen_id": 0, "pending": {}, "answered": [], "replies": []}
    # Anti-dobel (balapan dua pengirim, kejadian 2026-12-05): item yang sudah
    # terjawab tidak boleh dikirim lagi oleh siapa pun.
    if item_id in st.get("answered", []):
        print(json.dumps({"ok": False, "error": "item sudah terjawab — pengiriman dibatalkan untuk mencegah duplikat"}))
        return
    group, token = _asal_item(st, item_id)
    if not group:
        print(json.dumps({"ok": False, "error": "grup asal item tidak ditemukan — pengiriman dibatalkan"}))
        return
    peta = muat_peta_layanan()
    if not _sel_on(peta, "richard", token, group):
        print(json.dumps({"ok": False, "error": f"kapabilitas asisten OFF / device {token} dimatikan untuk grup ini — pengiriman dibatalkan"}))
        return
    env = load_env()
    data = urllib.parse.urlencode(
        {"token": token, "number": group, "text": text}
    ).encode()
    req = urllib.request.Request(
        "http://127.0.0.1:13715/backend-send-text",
        data=data,
        headers={"X-Gerbang-Secret": env.get("WA_BACKEND_SECRET", "")},
        method="POST",
    )
    try:
        with urllib.request.urlopen(req, timeout=30) as resp:
            body = resp.read().decode(errors="ignore")
    except Exception as e:
        print(json.dumps({"ok": False, "error": str(e)}))
        return
    mark_done(st, item_id, replied=True, token=token)
    save_state(st)
    print(json.dumps({"ok": True, "group": group, "device": token, "gateway_response": body[:300]}))


MEDIA_IMAGE_EXT = {".jpg", ".jpeg", ".png", ".webp"}
MEDIA_DOC_EXT = {".md"}


def _kirim_media_ke(jid, path, caption, token=DEFAULT_DEVICE_TOKEN):
    """Kirim satu file lewat backend-send-media. File disalin dulu ke
    data/storage/ karena di namespace gateway /app/storage ter-bind-mount
    ke sana. Dokumen hanya .md; gambar jpg/jpeg/png/webp."""
    import shutil

    if not os.path.isfile(path):
        return {"ok": False, "error": f"file tidak ditemukan: {path}"}
    ext = os.path.splitext(path)[1].lower()
    if ext in MEDIA_IMAGE_EXT:
        mtype = "image"
    elif ext in MEDIA_DOC_EXT:
        mtype = "document"
    else:
        return {"ok": False, "error": f"ekstensi {ext} tidak diizinkan (dokumen hanya .md; gambar jpg/jpeg/png/webp)"}
    name = os.path.basename(path)
    dest = os.path.join(DEPLOY, "data/storage", name)
    if os.path.abspath(path) != os.path.abspath(dest):
        shutil.copyfile(path, dest)
    env = load_env()
    data = urllib.parse.urlencode(
        {
            "token": token,
            "number": jid,
            "type": mtype,
            "url": f"/app/storage/{name}",
            "filename": name,
            "caption": caption or "",
        }
    ).encode()
    req = urllib.request.Request(
        "http://127.0.0.1:13715/backend-send-media",
        data=data,
        headers={"X-Gerbang-Secret": env.get("WA_BACKEND_SECRET", "")},
        method="POST",
    )
    try:
        with urllib.request.urlopen(req, timeout=90) as resp:
            body = resp.read().decode(errors="ignore")
    except Exception as e:
        return {"ok": False, "error": str(e)}
    return {"ok": True, "group": jid, "device": token, "type": mtype, "gateway_response": body[:300]}


def mode_send_media(item_id, path, caption=""):
    item_id = str(item_id)
    st = load_state() or {"last_seen_id": 0, "pending": {}, "answered": [], "replies": []}
    if item_id in st.get("answered", []):
        print(json.dumps({"ok": False, "error": "item sudah terjawab — pengiriman dibatalkan untuk mencegah duplikat"}))
        return
    group, token = _asal_item(st, item_id)
    if not group:
        print(json.dumps({"ok": False, "error": "grup asal item tidak ditemukan — pengiriman dibatalkan"}))
        return
    peta = muat_peta_layanan()
    if not _sel_on(peta, "richard", token, group):
        print(json.dumps({"ok": False, "error": f"kapabilitas asisten OFF / device {token} dimatikan untuk grup ini — pengiriman dibatalkan"}))
        return
    res = _kirim_media_ke(group, path, caption, token)
    if res.get("ok"):
        mark_done(st, item_id, replied=True, token=token)
        save_state(st)
    print(json.dumps(res))


def mode_kirim_media(jid, path, caption=""):
    """Kirim file manual ke grup yang dilayani (sel kapabilitas ON);
    token dari device pelayan grup / env MENTION_AI_DEVICE_TOKEN."""
    peta = muat_peta_layanan()
    token = _token_untuk_grup(peta, jid)
    if not token:
        print(json.dumps({"ok": False, "error": "grup tidak dilayani device mana pun (sel kapabilitas OFF) — pengiriman dibatalkan"}))
        return
    print(json.dumps(_kirim_media_ke(jid, path, caption, token)))


def mode_eksekusi_laporan(item_id):
    """Hapus pesan yang dilaporkan (endpoint backend-delete-message) dan
    catat ke log moderasi sebagai aksi 'dihapus' sumber 'laporan-anggota'
    supaya domainnya dipelajari siklus belajar harian."""
    item_id = str(item_id)
    ev = find_event(item_id)
    if ev is None:
        print(json.dumps({"ok": False, "error": "event laporan tidak ditemukan"}))
        return
    token = token_event(ev)
    peta = muat_peta_layanan()
    if not _sel_on(peta, "moderation", token, ev["group"]):
        print(json.dumps({"ok": False, "error": f"sel moderation OFF / device {token} dimatikan untuk grup ini — eksekusi dibatalkan"}))
        return
    env = load_env()
    data = urllib.parse.urlencode(
        {
            "token": token,
            "number": ev["group"],
            "message_id": ev.get("target_id", ""),
            "participant": ev.get("target_participant", ""),
        }
    ).encode()
    req = urllib.request.Request(
        "http://127.0.0.1:13715/backend-delete-message",
        data=data,
        headers={"X-Gerbang-Secret": env.get("WA_BACKEND_SECRET", "")},
        method="POST",
    )
    try:
        with urllib.request.urlopen(req, timeout=30) as resp:
            body = resp.read().decode(errors="ignore")
    except Exception as e:
        print(json.dumps({"ok": False, "error": str(e)}))
        return
    ok = '"status":true' in body.replace(" ", "") or '"status": true' in body
    if ok:
        # Stiker: pelajari sidik jarinya ke bank hash (gateway membaca
        # ulang berkas ini otomatis saat berubah).
        stiker_hash = ev.get("target_sticker_hash") or ""
        if stiker_hash:
            try:
                bank_path = os.path.join(DEPLOY, "data/storage/stiker-bank.json")
                try:
                    with open(bank_path) as f:
                        bank = json.load(f)
                except Exception:
                    bank = []
                if stiker_hash not in bank:
                    bank.append(stiker_hash)
                    with open(bank_path, "w") as f:
                        json.dump(bank, f)
            except Exception:
                pass
        try:
            with open(MODERATION_LOG_FILE, "a") as f:
                f.write(
                    json.dumps(
                        {
                            "ts": int(time.time()),
                            "group": ev["group"],
                            "sender_lid": ev.get("target_sender") or "",
                            "sender_name": "",
                            "kategori": "stiker" if stiker_hash else "laporan",
                            "alasan": "laporan anggota: " + (ev.get("reporter_name") or ""),
                            "text": (ev.get("target_text") or "")[:200],
                            **({"stiker_hash": stiker_hash} if stiker_hash else {}),
                            "aksi": "dihapus",
                            "sumber": "laporan-anggota",
                            "device": token,
                        }
                    )
                    + "\n"
                )
        except Exception:
            pass
        st = load_state() or {"last_seen_id": 0, "pending": {}, "answered": [], "replies": []}
        mark_done(st, item_id, replied=False, token=token)
        save_state(st)
    print(json.dumps({"ok": ok, "device": token, "gateway_response": body[:300]}))


def mode_kirim(jid, job_arg=None):
    """Kirim teks bebas (dari stdin) ke grup tertentu — laporan harian /
    rekap siang grup utama dan konfirmasi setelah eksekusi laporan.

    Multi-nomor: token = device pelayan grup (env MENTION_AI_DEVICE_TOKEN
    menang bila melayani; device asisten diutamakan = perilaku lama). Grup
    tanpa sel kapabilitas ON (mis. grup tanpa kapabilitas) ditolak. Job laporan
    dikenal: tujuan+device dari jadwal_laporan (gerbang_panel.tujuan_job)
    dan sel report harus ON. Penegakan panel (P1b): kill switch 'laporan'
    selalu; toggle job bila job dikenal — dari argumen/env MENTION_AI_JOB_ID,
    atau ditebak dari jam WIB untuk grup utama device asisten
    (pagi=laporan-harian, siang=rekap-siang). Balasan asisten memakai
    mode send, TIDAK lewat sini."""
    text = sys.stdin.read().strip()
    peta = muat_peta_layanan()
    token = _token_untuk_grup(peta, jid) if jid else None
    if not text or not token:
        print(json.dumps({"ok": False, "error": "teks kosong / grup tak dikenal"}))
        return
    import gerbang_panel
    from datetime import datetime
    from zoneinfo import ZoneInfo

    job = job_arg or os.environ.get("MENTION_AI_JOB_ID") or None
    if not job and jid == MAIN_JID and token == DEFAULT_DEVICE_TOKEN:
        jam = datetime.now(ZoneInfo("Asia/Jakarta")).hour
        if 4 <= jam < 11:
            job = "laporan-harian"
        elif 11 <= jam < 17:
            job = "rekap-siang"
    boleh, alasan = gerbang_panel.boleh("laporan", job)
    if not boleh:
        print(json.dumps({"ok": False, "dihentikan_panel": True, "job": job, "error": alasan}))
        return
    if job:
        token, jid, boleh, alasan = gerbang_panel.tujuan_job(job, token, jid)
        if not boleh:
            print(json.dumps({"ok": False, "dihentikan_panel": True, "job": job, "error": alasan}))
            return
        if not _sel_on(peta, "report", token, jid):
            print(json.dumps({"ok": False, "job": job, "error": f"sel report OFF / device {token} dimatikan untuk grup tujuan job '{job}' — pengiriman dibatalkan"}))
            return
    env = load_env()
    data = urllib.parse.urlencode(
        {"token": token, "number": jid, "text": text}
    ).encode()
    req = urllib.request.Request(
        "http://127.0.0.1:13715/backend-send-text",
        data=data,
        headers={"X-Gerbang-Secret": env.get("WA_BACKEND_SECRET", "")},
        method="POST",
    )
    try:
        with urllib.request.urlopen(req, timeout=30) as resp:
            body = resp.read().decode(errors="ignore")
    except Exception as e:
        print(json.dumps({"ok": False, "error": str(e)}))
        return
    if gerbang_panel.gateway_ok(body):
        gerbang_panel.catat_arsip(job, jid, text, "mention-ai.py kirim")
    print(json.dumps({"ok": True, "job": job, "device": token, "gateway_response": body[:200]}))

def mode_skip(item_id):
    st = load_state() or {"last_seen_id": 0, "pending": {}, "answered": [], "replies": []}
    mark_done(st, str(item_id), replied=False)
    save_state(st)
    print(json.dumps({"ok": True}))


if __name__ == "__main__":
    mode = sys.argv[1] if len(sys.argv) > 1 else "check"
    if mode == "check":
        mode_check()
    elif mode == "context":
        mode_context(sys.argv[2])
    elif mode == "send":
        mode_send(sys.argv[2])
    elif mode == "eksekusi-laporan":
        mode_eksekusi_laporan(sys.argv[2])
    elif mode == "send-media":
        mode_send_media(sys.argv[2], sys.argv[3], sys.argv[4] if len(sys.argv) > 4 else "")
    elif mode == "kirim":
        mode_kirim(sys.argv[2], sys.argv[3] if len(sys.argv) > 3 else None)
    elif mode == "kirim-media":
        mode_kirim_media(sys.argv[2], sys.argv[3], sys.argv[4] if len(sys.argv) > 4 else "")
    elif mode == "skip":
        mode_skip(sys.argv[2])
    else:
        print(json.dumps({"ok": False, "error": "mode tidak dikenal"}))
        sys.exit(2)
