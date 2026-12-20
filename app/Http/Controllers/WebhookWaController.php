<?php

namespace App\Http\Controllers;

use App\Support\GrupKomunitas;

use App\Models\BalasanOtomatis;
use App\Models\DeviceGroup;
use App\Models\Group;
use App\Models\GroupCapability;
use App\Models\Kampanye;
use App\Models\Percakapan;
use App\Models\Pesan;
use App\Models\Sasaran;
use App\Models\WaDevice;
use App\Support\PenyusunPesan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Pintu masuk pesan WhatsApp dari gerbang MPWA.
 *
 * BENTUK KIRIMAN (dibaca dari `sendWebhook()` di kode gerbang):
 *   { message, bufferImage, type, from, name, participant }
 * Tidak ada penanda device di dalam badan kiriman, jadi device dibedakan lewat
 * query string pada URL webhook masing-masing.
 *
 * BALASAN DARI ENDPOINT INI DIPAKAI GERBANG SEBAGAI JAWABAN. Kalau kita
 * mengembalikan objek JSON, gerbang langsung mengirimkannya ke pengirim —
 * tanpa panggilan /send-message terpisah dan tanpa memakan jatah laju. Kalau
 * tidak ada yang perlu dibalas, kembalikan sesuatu yang BUKAN objek (di sini:
 * `false`) supaya gerbang tahu tidak ada jawaban.
 */
class WebhookWaController extends Controller
{
    /**
     * Grup WhatsApp yang dipantau DANWA untuk laporan harian.
     * Grup utama komunitas dari WA_GRUP_UTAMA (digit JID tanpa @g.us).
     */
    private static function grupDipantau(): string
    {
        return (string) preg_replace('/@g\.us$/', '', GrupKomunitas::utama());
    }

    public function __invoke(Request $request): JsonResponse
    {
        // Rahasia lewat query, bukan header — gerbang MPWA tidak bisa menyetel
        // header khusus saat memanggil webhook.
        $rahasia = (string) config('services.mpwa.webhook_secret');

        if ($rahasia === '' || ! hash_equals($rahasia, (string) $request->query('rahasia'))) {
            // Rahasia kosong = pintu TERTUTUP, bukan terbuka. Salah konfigurasi
            // tidak boleh berujung endpoint publik.
            return response()->json(['ok' => false], 403);
        }

        $namaDevice = (string) $request->query('device');
        $device = WaDevice::where('nama', $namaDevice)->first();

        if (! $device) {
            Log::warning("Webhook WA: device '{$namaDevice}' tidak dikenal.");

            return response()->json(false);
        }

        $isi = trim((string) $request->input('message'));
        $dari = $this->rapikanNomor((string) $request->input('from'));
        $nama = trim((string) $request->input('name')) ?: null;
        $tipeGerbang = trim((string) $request->input('type'));
        // Key pesan WhatsApp dari gerbang (id + participant) — disimpan
        // supaya pesan bisa dihapus-untuk-semua belakangan (perintah
        // pemilik 2026-12-14). Gerbang lama tidak mengirimnya: null.
        $waId = trim((string) $request->input('wa_id')) ?: null;
        $pengirimJid = trim((string) $request->input('pengirim_jid')) ?: null;

        // Isi kosong TIDAK otomatis berarti tak ada pesan. Voice note, stiker,
        // foto tanpa caption, lokasi, dan kontak semuanya tiba dengan message
        // kosong tapi `type` terisi. Dulu semuanya dibuang di sini — di HP ada,
        // di sistem tidak, persis keluhan "chat tidak sinkron". Yang benar-benar
        // kosong (tanpa isi DAN tanpa jenis) barulah dibuang.
        if ($dari === '' || ($isi === '' && $tipeGerbang === '')) {
            return response()->json(false);
        }

        // Kosakata gerbang (image/video/...) dipetakan ke kosakata aplikasi,
        // plus placeholder untuk isi yang memang tidak berupa teks.
        [$tipeApp, $placeholder] = $this->petakanTipe($tipeGerbang);
        $isiCatat = $isi !== '' ? $isi : $placeholder;
        $mediaUrl = $this->simpanMediaMasuk((string) $request->input('bufferImage'), $tipeGerbang);

        // Pesan grup diabaikan: kampanye ini ditujukan ke perorangan, dan
        // membalas otomatis di grup hampir pasti dianggap spam.
        //
        // HATI-HATI: gerbang mengisi `participant` JUGA untuk chat pribadi, dan
        // bentuknya berbeda dengan `from` — `from` berupa nomor telanjang
        // (`6281…`) sedangkan `participant` ber-JID (`6281…@s.whatsapp.net`).
        // Membandingkan mentah-mentah membuat SELURUH pesan pribadi terbuang.
        // Karena itu keduanya dinormalkan dulu.
        $peserta = $this->rapikanNomor((string) $request->input('participant'));

        // PESAN GRUP: direkam HANYA bila kapabilitas 'listening' ON untuk
        // sel (device, grup) ini — rekam-saja, TANPA balasan otomatis,
        // TANPA corong balasan, TANPA menandai dibaca (balasan `false`
        // membuat gerbang berhenti; can_read_message/webhook_read device
        // prospek memang 0). Grup tanpa listening tetap diabaikan.
        //
        // Sejarah: dulu hanya grup komunitas utama yang direkam
        // (hardcode GRUP_DIPANTAU). Sejak perintah pemilik 2026-12-11,
        // listening adalah kapabilitas matriks: ON untuk grup komunitas
        // utama (perilaku lama, kini eksplisit di DB) dan ON untuk SEMUA
        // grup device peran prospek, termasuk grup yang baru
        // di-join (lihat listeningAktif()).
        //
        // `from` di sini adalah id grup (gerbang mengisinya dari remoteJid),
        // `participant` adalah pengirim sebenarnya; keduanya dinormalkan ke
        // digit dulu. Nama pengirim (pushName) disimpan sebagai awalan isi
        // karena tabel `pesan` tidak punya kolom pengirim.
        if ($peserta !== '' && $peserta !== $dari) {
            if ($this->listeningAktif($device, $dari)) {
                $namaGrup = $this->namaGrup($dari);
                $percakapan = Percakapan::firstOrCreate(
                    ['wa_device_id' => $device->id, 'nomor' => $dari],
                    ['nama' => $namaGrup],
                );
                if ($namaGrup !== null && $percakapan->nama !== $namaGrup) {
                    $percakapan->update(['nama' => $namaGrup]);
                }

                $labelPengirim = $nama
                    ? "{$nama} ({$peserta})"
                    : $peserta;
                $isiGrup = "[{$labelPengirim}] {$isiCatat}";

                $percakapan->catat(Pesan::MASUK, $isiGrup, Pesan::SUMBER_MASUK, null, $tipeApp, $mediaUrl, $waId, $pengirimJid);
            }

            return response()->json(false);
        }

        $percakapan = Percakapan::firstOrCreate(
            ['wa_device_id' => $device->id, 'nomor' => $dari],
            ['nama' => $nama],
        );

        if ($nama && $percakapan->nama !== $nama) {
            $percakapan->update(['nama' => $nama]);
        }

        // Pesan yang DIKETIK PEMILIK NOMOR dari HP-nya (gerbang menandainya
        // `dari_saya`). Dicatat sebagai arah KELUAR supaya percakapan di sistem
        // memuat kedua sisi dialog — tanpa ini, balasan dari HP tak pernah
        // tampil dan Inbox tampak "tidak sinkron" dengan perangkat. `from` pada
        // payload ini adalah LAWAN CHAT (bukan nomor sendiri), jadi percakapan
        // yang dipakai sudah benar. Tidak memicu balasan otomatis: pesan sendiri
        // bukan pesan masuk, dan catat(KELUAR) tidak menaikkan belum_dibaca.
        if ($request->boolean('dari_saya')) {
            $percakapan->catat(Pesan::KELUAR, $isiCatat, Pesan::SUMBER_HP, null, $tipeApp, $mediaUrl, $waId, $pengirimJid);

            return response()->json(false);
        }

        $percakapan->catat(Pesan::MASUK, $isiCatat, Pesan::SUMBER_MASUK, null, $tipeApp, $mediaUrl, $waId, $pengirimJid);

        $balasan = $this->corongBalasan($percakapan, $dari);

        if ($balasan === null) {
            return response()->json(false);
        }

        // Dicatat sebagai pesan keluar supaya riwayat di inbox utuh — meski yang
        // benar-benar mengirim adalah gerbang, bukan kita.
        $percakapan->catat(Pesan::KELUAR, $balasan, Pesan::SUMBER_OTOMATIS, $percakapan->kampanye_id);

        // BENTUKNYA HARUS PERSIS `{"text": "..."}` — TANPA kunci `type`.
        // Gerbang mencabangkan balasan begini:
        //   ada `type`     → jalur MEDIA (audio/sticker/image/video/document)
        //   ada `buttons`  → pesan tombol
        //   ada `sections` → pesan daftar
        //   selain itu     → sendMessage() biasa  ← yang kita mau
        // Mengirim `type: "text"` membuatnya masuk jalur media, dan karena
        // tidak ada penangan untuk "text" di sana, pesannya TIDAK PERNAH
        // terkirim padahal endpoint ini menjawab 200.
        return response()->json(['text' => $balasan]);
    }

    /**
     * Kapabilitas 'listening' aktif untuk (device, grup) ini?
     *
     * Aturan (perintah pemilik 2026-12-11):
     *  - Kill switch otomasi device (wa_devices.enabled=0) mematikan
     *    listening juga.
     *  - Baris matriks yang ADA adalah sumber kebenaran: ON merekam, OFF
     *    (dimatikan pemilik lewat panel) tidak pernah dinyalakan lagi
     *    oleh jalur ini.
     *  - Baris BELUM ada + device peran prospek: grup ini baru di-join
     *    (antrean join berjalan, registry belum tentu sempat sinkron) —
     *    auto-provision registry (groups staging third_party_group +
     *    device_groups + semua kapabilitas, listening ON, sisanya OFF)
     *    lalu rekam. Inilah yang membuat listening otomatis berlaku
     *    untuk grup prospek berikutnya tanpa daftar statis.
     *  - Baris belum ada + device komunitas: hanya grup pantau lama
     *    (fallback perilaku sebelum matriks), selain itu tidak merekam.
     */
    private function listeningAktif(WaDevice $device, string $idGrup): bool
    {
        if (($device->enabled ?? true) === false) {
            return false;
        }

        $jid = $idGrup.'@g.us';
        $baris = GroupCapability::query()
            ->where('device_id', $device->id)
            ->where('group_jid', $jid)
            ->where('capability', GroupCapability::LISTENING)
            ->first();

        if ($baris) {
            return (bool) $baris->enabled;
        }

        if (($device->peran ?? 'komunitas') !== 'prospek') {
            return self::grupDipantau() !== '' && $idGrup === self::grupDipantau();
        }

        try {
            Group::query()->firstOrCreate(
                ['group_jid' => $jid],
                ['nama' => null, 'source' => 'third_party_group', 'staging' => true],
            );
            DeviceGroup::query()->firstOrCreate(
                ['device_id' => $device->id, 'group_jid' => $jid],
                ['is_admin' => false, 'joined_at' => now(), 'last_seen_at' => now()],
            );
            foreach (GroupCapability::SEMUA as $cap) {
                GroupCapability::query()->firstOrCreate(
                    ['device_id' => $device->id, 'group_jid' => $jid, 'capability' => $cap],
                    ['enabled' => $cap === GroupCapability::LISTENING],
                );
            }
        } catch (\Throwable $e) {
            // Gagal provision tidak boleh menjatuhkan webhook; pesan ini
            // tetap direkam (perintah pemilik: semua grup prospek), dan
            // pesan berikutnya mencoba provision lagi.
            Log::warning('Webhook WA: auto-provision listening gagal: '.$e->getMessage());
        }

        return true;
    }

    /** Nama grup dari registry; fallback nama lama / null (diisi sinkron registry). */
    private function namaGrup(string $idGrup): ?string
    {
        if (self::grupDipantau() !== '' && $idGrup === self::grupDipantau()) {
            return GrupKomunitas::namaDari(GrupKomunitas::utama());
        }

        $nama = Group::query()->where('group_jid', $idGrup.'@g.us')->value('nama');

        return $nama !== null && $nama !== '' ? (string) $nama : null;
    }

    /**
     * Corong balasan otomatis bertingkat.
     *
     * Pemicunya adalah BALASAN KE BERAPA dari orang ini, bukan isi pesannya.
     * Balasan pertama memicu skrip urutan 1, balasan kedua memicu urutan 2,
     * dan seterusnya. Kalau skripnya habis, tidak ada balasan otomatis lagi —
     * percakapan diserahkan ke inbox untuk dijawab manusia.
     */
    private function corongBalasan(Percakapan $percakapan, string $nomor): ?string
    {
        // Kampanye mana yang pernah mengirimi nomor ini paling terakhir.
        $sasaran = Sasaran::query()
            ->where('nomor', $nomor)
            ->where('status', Sasaran::STATUS_TERKIRIM)
            ->orderByDesc('dikirim_pada')
            ->first();

        if (! $sasaran) {
            return null; // percakapan di luar kampanye — biarkan manusia yang jawab
        }

        $kampanye = Kampanye::find($sasaran->kampanye_id);

        if (! $kampanye) {
            return null;
        }

        if (! $percakapan->kampanye_id) {
            $percakapan->update(['kampanye_id' => $kampanye->id]);
        }

        $langkahBaru = $sasaran->langkah_balasan + 1;

        $skrip = BalasanOtomatis::query()
            ->where('kampanye_id', $kampanye->id)
            ->where('urutan', $langkahBaru)
            ->where('aktif', true)
            ->first();

        // Langkah tetap dinaikkan walau skripnya tidak ada, supaya urutannya
        // tidak terulang kalau skrip ditambahkan belakangan.
        $sasaran->update([
            'langkah_balasan' => $langkahBaru,
            'balasan_terakhir_pada' => now(),
        ]);

        if (! $skrip) {
            return null;
        }

        return PenyusunPesan::susun($skrip->isi, [
            'nama' => $sasaran->nama ?: $percakapan->nama,
            'nomor' => $nomor,
        ]);
    }

    /** `6281234567890@s.whatsapp.net` → `6281234567890` */
    /**
     * Kosakata gerbang -> kosakata aplikasi + placeholder isi.
     *
     * Placeholder dipakai HANYA saat pesan memang tidak membawa teks (voice
     * note, stiker, foto polos) — supaya percakapan tetap punya baris yang bisa
     * dibaca, bukan lubang. Kosakata tipenya sama dengan yang dipakai Inbox
     * (JENIS_DIDUKUNG) supaya satu kosakata untuk seluruh aplikasi.
     *
     * @return array{0: string, 1: string}
     */
    private function petakanTipe(string $tipeGerbang): array
    {
        return match ($tipeGerbang) {
            'image' => ['media', '[Foto]'],
            'video' => ['media', '[Video]'],
            'audio' => ['media', '[Pesan suara]'],
            'document' => ['media', '[Dokumen]'],
            'sticker' => ['stiker', '[Stiker]'],
            'locationMessage', 'liveLocationMessage' => ['lokasi', '[Lokasi]'],
            'contactMessage', 'contactsArrayMessage' => ['vcard', '[Kontak]'],
            'pollCreationMessage', 'pollCreationMessageV3' => ['polling', '[Polling]'],
            default => ['teks', '[Pesan]'],
        };
    }

    /**
     * Simpan lampiran media masuk (base64 dari gerbang) ke disk publik.
     *
     * Mengembalikan URL yang dirender Inbox, atau null bila tidak ada / tidak
     * layak simpan. Kegagalan menyimpan TIDAK menggagalkan pencatatan pesan —
     * baris placeholder tetap tercatat, hanya lampirannya yang tidak ada;
     * kebalikan dari perilaku lama yang membuang seluruh pesannya.
     *
     * Sesuai aturan keamanan repo: nama berkas ACAK (bukan dari pengguna),
     * batas ukuran, dan MIME diperiksa dari ISI berkas (finfo), bukan dari
     * klaim pengirim.
     */
    private function simpanMediaMasuk(string $b64, string $tipeGerbang): ?string
    {
        if ($b64 === '' || $tipeGerbang === '') {
            return null;
        }

        $mentah = base64_decode($b64, true);

        if ($mentah === false || $mentah === '') {
            return null;
        }

        // 10 MB decoded — batas dokumen di aturan keamanan; media chat yang
        // wajar jauh di bawah ini.
        if (strlen($mentah) > 10 * 1024 * 1024) {
            Log::warning('Webhook WA: media masuk melebihi 10MB, lampiran dilewati.');

            return null;
        }

        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($mentah);

        $bolehkan = match ($tipeGerbang) {
            'image' => str_starts_with($mime, 'image/'),
            'sticker' => $mime === 'image/webp',
            'video' => str_starts_with($mime, 'video/'),
            'audio' => str_starts_with($mime, 'audio/') || $mime === 'application/ogg',
            'document' => true, // dokumen memang bebas jenis; namanya tetap acak
            default => false,
        };

        if (! $bolehkan) {
            Log::warning("Webhook WA: MIME '{$mime}' tidak cocok dengan tipe '{$tipeGerbang}', lampiran dilewati.");

            return null;
        }

        $ekstensi = match (true) {
            $mime === 'image/jpeg' => 'jpg',
            $mime === 'image/png' => 'png',
            $mime === 'image/webp' => 'webp',
            $mime === 'video/mp4' => 'mp4',
            str_starts_with($mime, 'audio/'), $mime === 'application/ogg' => 'ogg',
            $mime === 'application/pdf' => 'pdf',
            default => 'bin',
        };

        $path = 'media-masuk/'.now()->format('Y/m').'/'.Str::ulid().'.'.$ekstensi;

        try {
            Storage::disk('public')->put($path, $mentah);
        } catch (\Throwable $e) {
            Log::warning('Webhook WA: gagal menyimpan media masuk: '.$e->getMessage());

            return null;
        }

        return Storage::url($path);
    }

    private function rapikanNomor(string $dari): string
    {
        return preg_replace('/\D+/', '', explode('@', $dari)[0]) ?? '';
    }
}
