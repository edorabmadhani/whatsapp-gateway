<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Models\DeviceGroup;
use App\Models\Group;
use App\Models\GroupCapability;
use App\Models\WaDevice;
use App\Services\Mpwa\MpwaClient;
use App\Services\Panel\AuditPanel;
use App\Services\Panel\RegistryGrup;
use App\Support\GrupKomunitas;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Grup ▸ Registry lintas nomor + matriks kapabilitas + Aksi asistif.
 *
 * Multi-nomor (2026-12-11): daftar utama = registry DB (groups +
 * device_groups + group_capabilities), selector device eksplisit
 * (Semua/WA-Asisten/Prospek/…). Aksi grup lama dipertahankan tetapi
 * device-nya WAJIB eksplisit dari selector/POST — tidak ada lagi
 * hardcode TOKEN_WA_ASISTEN. Aksi yang butuh admin (link undang)
 * ditolak server bila device bukan admin di grup itu.
 *
 * ATURAN PEMILIK MUTLAK: kick & invite MANUAL. Tab Aksi hanya asistif.
 * Tanpa bulk/CSV/penjadwalan. Link undang rahasia: tidak ke log/audit.
 * Nomor peserta grup pihak ketiga tersensor di server sebelum tampil;
 * tidak ada ekspor roster grup pihak ketiga.
 */
class GrupController extends Controller
{
    public function index(Request $request, MpwaClient $gerbang, RegistryGrup $registry): Response
    {
        $devices = $registry->devices();
        $deviceId = $this->deviceTerpilih($request, $devices, wajib: false);
        $grup = $registry->daftar($deviceId);

        if ($request->query('tab') === 'aksi') {
            // Tab aksi selalu atas nama SATU device eksplisit.
            $aksiDeviceId = $deviceId ?? ($devices[0]['id'] ?? null);
            $aksiDevice = collect($devices)->firstWhere('id', $aksiDeviceId);

            return Inertia::render('grup/aksi', [
                'devices' => $devices,
                'deviceTerpilih' => $aksiDevice,
                'grup' => $aksiDeviceId !== null
                    ? collect($registry->daftar($aksiDeviceId))->map(fn (array $g) => [
                        'jid' => $g['jid'],
                        'nama' => $g['nama'],
                        'peserta' => $g['peserta'] ?? 0,
                        'source' => $g['source'],
                        'staging' => $g['staging'],
                        'is_admin' => (bool) ($g['devices'][0]['is_admin'] ?? false),
                    ])->all()
                    : [],
                'kandidat' => $this->kandidatKick($gerbang, $aksiDeviceId),
                'linkGrup' => $request->session()->get('linkGrup'),
                'hasilCek' => $request->session()->get('hasilCek'),
            ]);
        }

        return Inertia::render('grup/index', [
            'devices' => $devices,
            'deviceFilter' => $deviceId,
            'grup' => $grup,
            'labelKapabilitas' => GroupCapability::LABEL,
            'terpilih' => $this->detailPeserta($request, $gerbang),
            'galat' => $grup === [] && $devices !== []
                ? 'Registry grup kosong untuk saringan ini — sinkronkan registry per device untuk mengisinya dari gateway.'
                : null,
        ]);
    }

    /** Toggle satu sel matriks kapabilitas (guard di RegistryGrup). */
    public function kapabilitas(Request $request, RegistryGrup $registry): RedirectResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'jid' => ['required', 'string', 'max:64'],
            'capability' => ['required', 'string', 'max:30'],
            'enabled' => ['required', 'boolean'],
        ]);

        $galat = $registry->toggleKapabilitas(
            $request->user(), (int) $data['device_id'], $data['jid'],
            $data['capability'], (bool) $data['enabled'],
        );
        $device = WaDevice::query()->find($data['device_id']);
        $namaGrup = Group::query()->where('group_jid', $data['jid'])->value('nama') ?? $data['jid'];
        if ($galat !== null) {
            AuditPanel::catat($request, 'grup.kapabilitas.ditolak', $data['jid'], [
                'capability' => $data['capability'], 'enabled' => (bool) $data['enabled'],
                'grup' => $namaGrup, 'alasan' => $galat,
            ], (int) $data['device_id']);

            return back()->with('error', $galat);
        }

        $label = GroupCapability::LABEL[$data['capability']] ?? $data['capability'];
        AuditPanel::catat($request, 'grup.kapabilitas.'.($data['enabled'] ? 'nyalakan' : 'matikan'), $data['jid'], [
            'capability' => $data['capability'], 'grup' => $namaGrup,
            'device' => $device?->nama,
        ], (int) $data['device_id']);

        return back()->with('success', $label.' '.($data['enabled'] ? 'DINYALAKAN' : 'dimatikan')
            ." untuk {$device?->nama} di grup {$namaGrup}.");
    }

    /** Sinkronkan registry satu device dari gateway (read-only ke WA). */
    public function sinkronRegistry(Request $request, MpwaClient $gerbang, RegistryGrup $registry): RedirectResponse
    {
        $data = $request->validate(['device_id' => ['required', 'integer']]);
        $device = WaDevice::query()->find($data['device_id']);
        if (! $device) {
            return back()->with('error', 'Device tidak ditemukan.');
        }
        $kunci = 'grup-sinkron-registry:'.$device->id;
        if (RateLimiter::tooManyAttempts($kunci, 6)) {
            return back()->with('error', "Sinkron registry {$device->nama} dibatasi 6 kali/jam.");
        }
        RateLimiter::hit($kunci, 3600);

        $hasil = $registry->sinkronkan($device, $gerbang);
        AuditPanel::catat($request, 'grup.registry.sinkron', $device->nama, [
            'ok' => $hasil['ok'], 'terlihat' => $hasil['terlihat'], 'baru_staging' => $hasil['baru'],
        ], $device->id);
        if (! $hasil['ok']) {
            return back()->with('error', "Sinkron registry {$device->nama} gagal: ".($hasil['pesan'] ?? 'gerbang tidak menjawab.'));
        }

        return back()->with('success', "Registry {$device->nama} tersinkron: {$hasil['terlihat']} grup terlihat"
            .($hasil['baru'] > 0 ? ", {$hasil['baru']} grup baru masuk staging (semua kapabilitas OFF)" : ', tidak ada grup baru')
            .'. Tidak ada kapabilitas yang dinyalakan otomatis.');
    }

    /** Klasifikasi staging oleh Pemilik (own / pihak ketiga). */
    public function klasifikasi(Request $request, RegistryGrup $registry): RedirectResponse
    {
        $data = $request->validate([
            'jid' => ['required', 'string', 'max:64'],
            'source' => ['required', 'in:own,third_party_group'],
        ]);
        $galat = $registry->klasifikasikan($request->user(), $data['jid'], $data['source']);
        if ($galat !== null) {
            return back()->with('error', $galat);
        }
        $namaGrup = Group::query()->where('group_jid', $data['jid'])->value('nama') ?? $data['jid'];
        AuditPanel::catat($request, 'grup.klasifikasi', $data['jid'], [
            'grup' => $namaGrup, 'source' => $data['source'],
        ]);

        return back()->with('success', "Grup {$namaGrup} diklasifikasikan sebagai "
            .($data['source'] === 'own' ? 'grup komunitas (own)' : 'grup pihak ketiga')
            .'. Kapabilitas tidak berubah otomatis'
            .($data['source'] === 'third_party_group' ? ' (sinkron anggota dipaksa OFF)' : '').'.');
    }

    /** Tampilkan link undang satu grup (klik eksplisit; diaudit tanpa isi link). */
    public function link(Request $request, MpwaClient $gerbang): RedirectResponse
    {
        [$device, $nama, $galat] = $this->deviceDanGrupAdmin($request);
        if ($galat !== null) {
            return back()->with('error', $galat);
        }
        $hasil = $gerbang->linkGrup($device->nama, $request->input('jid'));
        AuditPanel::catat($request, 'grup.link.dilihat', $request->input('jid'),
            ['grup' => $nama, 'device' => $device->nama, 'ok' => $hasil['ok']], $device->id);
        if (! $hasil['ok']) {
            return back()->with('error', 'Gagal mengambil link: '.($hasil['pesan'] ?? 'gerbang menolak.'));
        }

        return back()->with('success', "Link undang {$nama} (sebagai {$device->nama}) ditampilkan sekali ini — perlakukan sebagai rahasia grup.")
            ->with('linkGrup', ['jid' => $request->input('jid'), 'nama' => $nama,
                'device_nama' => $device->nama, 'link' => $hasil['link'], 'diregenerasi' => false]);
    }

    /** Regenerasi link: destruktif, wajib ketik ulang nama grup persis. */
    public function regenerasiLink(Request $request, MpwaClient $gerbang): RedirectResponse
    {
        $request->validate(['konfirmasi' => ['required', 'string', 'max:191']]);
        [$device, $nama, $galat] = $this->deviceDanGrupAdmin($request);
        if ($galat !== null) {
            return back()->with('error', $galat);
        }
        if (trim((string) $request->input('konfirmasi')) !== $nama) {
            return back()->with('error', 'Ketik ulang nama grup persis untuk meregenerasi link. Link lama TIDAK diubah.');
        }
        $hasil = $gerbang->regenerasiLinkGrup($device->nama, $request->input('jid'));
        AuditPanel::catat($request, 'grup.link.regenerasi', $request->input('jid'),
            ['grup' => $nama, 'device' => $device->nama, 'ok' => $hasil['ok']], $device->id);
        if (! $hasil['ok']) {
            return back()->with('error', 'Regenerasi gagal: '.($hasil['pesan'] ?? 'gerbang menolak.').' Link lama mungkin masih berlaku.');
        }

        return back()->with('success', "Link undang {$nama} diregenerasi sebagai {$device->nama} — link lama sudah mati. Salin link baru sekarang.")
            ->with('linkGrup', ['jid' => $request->input('jid'), 'nama' => $nama,
                'device_nama' => $device->nama, 'link' => $hasil['link'], 'diregenerasi' => true]);
    }

    /** Cek link undangan read-only: format + info grup, tanpa bergabung. */
    public function cekLink(Request $request, MpwaClient $gerbang): RedirectResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'link' => ['required', 'string', 'max:500'],
        ]);
        $device = WaDevice::query()->find($data['device_id']);
        if (! $device) {
            return back()->with('error', 'Device tidak ditemukan — pilih device eksplisit dulu.');
        }
        if (! preg_match('~chat\.whatsapp\.com/(?:invite/)?[A-Za-z0-9_-]{16,}~i', trim($data['link']))) {
            return back()->with('error', 'Format link tidak valid — harus chat.whatsapp.com/<kode>.');
        }
        $hasil = $gerbang->infoLinkGrup($device->nama, trim($data['link']));
        $info = $hasil['info'] ?? null;
        AuditPanel::catat($request, 'grup.link.cek', $info['group_jid'] ?? null, [
            'grup' => $info['subject'] ?? null, 'device' => $device->nama, 'ok' => $hasil['ok'],
        ], $device->id);
        if (! $hasil['ok']) {
            return back()->with('error', 'Link formatnya valid, tapi gerbang tidak bisa membacanya: '.($hasil['pesan'] ?? 'tidak dikenal.'));
        }

        return back()->with('success', "Link valid dan terbaca sebagai {$device->nama} (tanpa bergabung).")
            ->with('hasilCek', [
                'device_nama' => $device->nama,
                'nama' => $info['subject'] ?? '(tanpa nama)',
                'peserta' => $info['size'] ?? null,
                'sudah_anggota' => (bool) ($info['sudah_anggota'] ?? false),
                'pengumuman' => (bool) ($info['announce'] ?? false),
                'persetujuan_admin' => (bool) ($info['join_approval_mode'] ?? false),
            ]);
    }

    /** Join manual: satu device, satu link, satu grup, ketik GABUNG, throttle 3/jam. */
    public function gabung(Request $request, MpwaClient $gerbang): RedirectResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'link' => ['required', 'string', 'max:500'],
            'konfirmasi' => ['required', 'string', 'max:32'],
        ]);
        $device = WaDevice::query()->find($data['device_id']);
        if (! $device) {
            return back()->with('error', 'Device tidak ditemukan — pilih device eksplisit dulu.');
        }
        if (! preg_match('~chat\.whatsapp\.com/(?:invite/)?[A-Za-z0-9_-]{16,}~i', trim($data['link']))) {
            return back()->with('error', 'Format link tidak valid — harus chat.whatsapp.com/<kode>.');
        }
        if (trim($data['konfirmasi']) !== 'GABUNG') {
            return back()->with('error', 'Ketik GABUNG untuk mengonfirmasi join manual satu grup ini.');
        }
        $kunci = 'grup-join:'.$request->user()->id.':'.$device->id;
        if (RateLimiter::tooManyAttempts($kunci, 3)) {
            return back()->with('error', "Batas join manual {$device->nama} tercapai (maks 3/jam).");
        }
        RateLimiter::hit($kunci, 3600);

        $hasil = $gerbang->gabungGrup($device->nama, trim($data['link']));
        $info = $hasil['info'] ?? null;
        AuditPanel::catat($request, 'grup.join.manual', $info['group_jid'] ?? null, [
            'grup' => $info['subject'] ?? null, 'device' => $device->nama,
            'peran_device' => $device->peran ?? 'komunitas', 'ok' => $hasil['ok'],
            'sudah_anggota' => (bool) ($info['sudah_anggota'] ?? false),
        ], $device->id);
        if (! $hasil['ok']) {
            return back()->with('error', 'Join gagal: '.($hasil['pesan'] ?? 'gerbang menolak.'));
        }
        if (! empty($info['sudah_anggota'])) {
            return back()->with('success', "{$device->nama} sudah menjadi anggota grup itu — tidak ada join baru.");
        }

        return back()->with('success', "{$device->nama} bergabung ke ".($info['subject'] ?? 'grup tujuan')
            .'. Grup baru akan masuk registry sebagai staging (semua kapabilitas OFF) pada sinkron berikutnya.');
    }

    /**
     * Validasi aksi yang butuh admin: device eksplisit + tercatat
     * mengikuti grup + is_admin. Mengembalikan [device, namaGrup, galat].
     *
     * @return array{0:?WaDevice,1:?string,2:?string}
     */
    private function deviceDanGrupAdmin(Request $request): array
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'jid' => ['required', 'string', 'max:64'],
        ]);
        $device = WaDevice::query()->find($data['device_id']);
        if (! $device) {
            return [null, null, 'Device tidak ditemukan — pilih device eksplisit dulu.'];
        }
        $sel = DeviceGroup::query()
            ->where('device_id', $device->id)->where('group_jid', $data['jid'])->first();
        if (! $sel) {
            return [null, null, "{$device->nama} tidak tercatat mengikuti grup ini di registry — sinkronkan registry {$device->nama} dulu."];
        }
        if (! $sel->is_admin) {
            return [null, null, "Ditolak: {$device->nama} bukan admin di grup ini, jadi panel tidak mengambil/meregenerasi link undang atas namanya."];
        }
        $nama = Group::query()->where('group_jid', $data['jid'])->value('nama')
            ?? GrupKomunitas::nama()[$data['jid']] ?? $data['jid'];

        return [$device, $nama, null];
    }

    /** Device dari query ?device=<id|semua>; null = semua/tidak valid. */
    private function deviceTerpilih(Request $request, array $devices, bool $wajib): ?int
    {
        $mentah = (string) $request->query('device', '');
        if ($mentah === '' || $mentah === 'semua') {
            return null;
        }
        $id = (int) $mentah;

        return collect($devices)->contains('id', $id) ? $id : null;
    }

    /**
     * Detail peserta grup terpilih (?grup=<jid>&device=<id>) dari gateway
     * device itu. Nomor/LID peserta grup pihak ketiga DISENSOR di server.
     */
    private function detailPeserta(Request $request, MpwaClient $gerbang): ?array
    {
        $jid = (string) $request->query('grup', '');
        $deviceId = (int) $request->query('device', 0);
        if ($jid === '' || $deviceId <= 0) {
            return null;
        }
        $device = WaDevice::query()->find($deviceId);
        $grup = Group::query()->where('group_jid', $jid)->first();
        if (! $device || ! $grup) {
            return null;
        }
        $ikut = DeviceGroup::query()
            ->where('device_id', $device->id)->where('group_jid', $jid)->exists();
        if (! $ikut) {
            return null;
        }

        $hasil = Cache::remember(
            'panel.daftar-grup.'.$device->id, 60,
            fn () => $gerbang->daftarGrup($device->nama)
        );
        $mentah = collect($hasil['grup'] ?? [])->firstWhere('id', $jid);
        if (! is_array($mentah)) {
            return [
                'jid' => $jid, 'nama' => $grup->nama ?? $jid,
                'device_nama' => $device->nama, 'source' => $grup->source,
                'tersensor' => $grup->pihakKetiga(), 'peserta' => [],
                'galat' => 'Gateway tidak mengembalikan grup ini untuk '.$device->nama.' (cache 60 detik).',
            ];
        }

        $sensor = $grup->pihakKetiga();

        return [
            'jid' => $jid,
            'nama' => $mentah['subject'] ?? $grup->nama ?? $jid,
            'device_nama' => $device->nama,
            'source' => $grup->source,
            'tersensor' => $sensor,
            'galat' => null,
            'peserta' => collect($mentah['participants'] ?? [])
                ->map(function (array $p) use ($sensor) {
                    $nomor = isset($p['phoneNumber']) ? preg_replace('/\D/', '', (string) $p['phoneNumber']) : null;
                    $lid = isset($p['lid']) ? preg_replace('/\D/', '', (string) $p['lid']) : null;

                    return [
                        'nomor' => $sensor ? RegistryGrup::sensorNomor($nomor) : $nomor,
                        'lid' => $sensor ? RegistryGrup::sensorNomor($lid) : $lid,
                        'admin' => $p['admin'] ?? null,
                    ];
                })
                ->sortByDesc(fn ($p) => $p['admin'] ? 1 : 0)
                ->values()->all(),
        ];
    }

    /**
     * Kandidat kick asistif: pengirim berulang kategori berat dari
     * log_moderasi (grup tes + pemilik dikecualikan), disaring device
     * terpilih bila kolom device_id terisi. Hanya daftar — eksekusi
     * kick manual oleh pemilik, tidak ada tombolnya di sini.
     */
    private function kandidatKick(MpwaClient $gerbang, ?int $deviceId): array
    {
        try {
            $baris = DB::table('log_moderasi')
                ->leftJoin('wa_devices', 'wa_devices.id', '=', 'log_moderasi.device_id')
                ->where('log_moderasi.tindakan', 'dihapus')
                ->whereIn('log_moderasi.kategori', ['judol', 'porno', 'scam'])
                ->when(GrupKomunitas::tes() !== '', fn ($q) => $q->where('log_moderasi.grup_jid', '!=', GrupKomunitas::tes()))
                ->when($deviceId !== null, fn ($q) => $q->where('log_moderasi.device_id', $deviceId))
                ->selectRaw('log_moderasi.pengirim, MAX(log_moderasi.pengirim_nama) pengirim_nama, log_moderasi.grup_jid, log_moderasi.kategori, COUNT(*) jumlah, MAX(log_moderasi.waktu) terakhir, MAX(wa_devices.nama) device_nama')
                ->groupBy('log_moderasi.pengirim', 'log_moderasi.grup_jid', 'log_moderasi.kategori')
                ->having('jumlah', '>=', 2)
                ->orderByDesc('jumlah')
                ->limit(30)
                ->get();
        } catch (\Throwable $e) {
            report($e);

            return [];
        }

        // LID -> nomor dari peserta gateway device terpilih (grup own saja
        // yang dimoderasi, jadi nomor tampil utuh seperti sebelumnya).
        $nomorDariLid = [];
        $device = $deviceId !== null ? WaDevice::query()->find($deviceId) : null;
        if ($device) {
            $hasil = Cache::remember(
                'panel.daftar-grup.'.$device->id, 60,
                fn () => $gerbang->daftarGrup($device->nama)
            );
            foreach ($hasil['grup'] ?? [] as $g) {
                foreach ($g['participants'] ?? [] as $p) {
                    $lid = preg_replace('/\D/', '', explode('@', (string) ($p['lid'] ?? $p['id'] ?? ''))[0]);
                    $nomor = isset($p['phoneNumber']) ? preg_replace('/\D/', '', (string) $p['phoneNumber']) : '';
                    if ($lid !== '' && $nomor !== '') {
                        $nomorDariLid[($g['id'] ?? '').'|'.$lid] = $nomor;
                    }
                }
            }
        }

        $namaGrup = [];
        try {
            $namaGrup = Group::query()->pluck('nama', 'group_jid')->all();
        } catch (\Throwable) {
        }

        return $baris
            ->reject(fn ($r) => str_contains((string) $r->pengirim, '15204251398288'))
            ->map(function ($r) use ($nomorDariLid, $namaGrup) {
                $lid = preg_replace('/\D/', '', explode('@', (string) $r->pengirim)[0]);

                return [
                    'nama' => $r->pengirim_nama,
                    'lid' => $lid,
                    'nomor' => $nomorDariLid[$r->grup_jid.'|'.$lid] ?? null,
                    'grup' => $namaGrup[$r->grup_jid] ?? GrupKomunitas::nama()[$r->grup_jid] ?? $r->grup_jid,
                    'device_nama' => $r->device_nama,
                    'kategori' => $r->kategori,
                    'jumlah' => (int) $r->jumlah,
                    'terakhir' => $r->terakhir ? date('c', strtotime((string) $r->terakhir)) : null,
                ];
            })->values()->all();
    }
}
