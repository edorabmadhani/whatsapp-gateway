<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Models\KeputusanBelajar;
use App\Models\LogModerasi;
use App\Services\Panel\AuditPanel;
use App\Services\Panel\BankModerasi;
use App\Services\Panel\KonfigurasiDeteksi;
use App\Services\Panel\StikerModerasi;
use App\Services\Panel\ImporLogModerasi;
use App\Services\Panel\KandidatBelajar;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Moderasi ▸ Log (P0 read-only + satu tulis: tandai false-positive).
 * Impor jsonl berjalan throttled saat halaman dibuka (mtime berubah saja).
 */
class ModerasiController extends Controller
{
    public function index(Request $request, ImporLogModerasi $impor, BankModerasi $bank, KandidatBelajar $kandidat, StikerModerasi $stiker, KonfigurasiDeteksi $deteksi): Response
    {
        $tab = $request->query('tab');
        if ($tab === 'bank') {
            return Inertia::render('moderasi/index', [
                'tab' => 'bank',
                'bank' => $bank->baca(),
            ]);
        }
        if ($tab === 'stiker') {
            return Inertia::render('moderasi/index', [
                'tab' => 'stiker',
                'stiker' => [
                    'gambar' => $stiker->gambar(),
                    'jumlah_gambar' => $stiker->jumlahGambar(),
                    'bank' => $stiker->bank(),
                    'laporan' => $stiker->laporan(),
                    'jumlah_laporan' => $stiker->jumlahLaporan(),
                ],
            ]);
        }
        if ($tab === 'deteksi') {
            return Inertia::render('moderasi/index', [
                'tab' => 'deteksi',
                'deteksi' => $deteksi->baca() + ['kategori' => KonfigurasiDeteksi::KATEGORI, 'label' => KonfigurasiDeteksi::LABEL],
            ]);
        }
        if ($tab === 'persetujuan') {
            return Inertia::render('moderasi/index', [
                'tab' => 'persetujuan',
                'persetujuan' => $kandidat->semua(),
            ]);
        }

        $impor->jalankan();

        $filter = [
            'grup' => (string) $request->query('grup', ''),
            'kategori' => (string) $request->query('kategori', ''),
            'dari' => (string) $request->query('dari', ''),
            'sampai' => (string) $request->query('sampai', ''),
            'cari' => mb_substr((string) $request->query('cari', ''), 0, 100),
            'device' => (string) $request->query('device', ''),
        ];

        $kueri = LogModerasi::query()->with('device:id,nama')
            ->when($filter['device'] !== '', fn ($q) => $q->where('device_id', (int) $filter['device']))
            ->when($filter['grup'] !== '', fn ($q) => $q->where('grup_jid', $filter['grup']))
            ->when($filter['kategori'] !== '', fn ($q) => $q->where('kategori', $filter['kategori']))
            ->when($filter['dari'] !== '', fn ($q) => $q->whereDate('waktu', '>=', $filter['dari']))
            ->when($filter['sampai'] !== '', fn ($q) => $q->whereDate('waktu', '<=', $filter['sampai']))
            ->when($filter['cari'] !== '', fn ($q) => $q->where(function ($w) use ($filter) {
                $w->where('cuplikan', 'like', '%'.$filter['cari'].'%')
                    ->orWhere('pemicu', 'like', '%'.$filter['cari'].'%')
                    ->orWhere('pengirim_nama', 'like', '%'.$filter['cari'].'%')
                    ->orWhere('pengirim', 'like', '%'.$filter['cari'].'%');
            }));

        $log = $kueri->orderByDesc('waktu')->orderByDesc('id')
            ->paginate(50)->withQueryString()
            ->through(fn (LogModerasi $l) => [
                'id' => $l->id,
                'device_id' => $l->device_id,
                'device_nama' => $l->device?->nama,
                'waktu' => $l->waktu?->toIso8601String(),
                'grup_jid' => $l->grup_jid,
                'grup_nama' => $l->grup_nama,
                'pengirim' => $l->pengirim,
                'pengirim_nama' => $l->pengirim_nama,
                'kategori' => $l->kategori,
                'tindakan' => $l->tindakan,
                'pemicu' => $l->pemicu,
                'cuplikan' => $l->cuplikan,
                'false_positive' => $l->false_positive,
                'ditandai_oleh' => $l->ditandai_oleh,
                'ditandai_pada' => $l->ditandai_pada?->toIso8601String(),
            ]);

        // Ringkasan 7 hari terakhir: jumlah per kategori per hari.
        $ringkasan = LogModerasi::query()
            ->where('waktu', '>=', now()->subDays(6)->startOfDay())
            ->selectRaw('DATE(waktu) as tanggal, kategori, COUNT(*) as jumlah')
            ->groupBy('tanggal', 'kategori')
            ->orderBy('tanggal')
            ->get()
            ->map(fn ($r) => ['tanggal' => (string) $r->tanggal, 'kategori' => $r->kategori, 'jumlah' => (int) $r->jumlah])
            ->all();

        return Inertia::render('moderasi/index', [
            'tab' => 'log',
            'log' => $log,
            'filter' => $filter,
            'ringkasan' => $ringkasan,
            'total' => LogModerasi::query()->count(),
            'pilihanGrup' => LogModerasi::query()->select('grup_jid', 'grup_nama')
                ->distinct()->orderBy('grup_nama')->get()
                ->map(fn ($r) => ['jid' => $r->grup_jid, 'nama' => $r->grup_nama ?? $r->grup_jid])->all(),
            'pilihanKategori' => LogModerasi::query()->distinct()->pluck('kategori')->sort()->values()->all(),
            'pilihanDevice' => \App\Models\WaDevice::query()->orderBy('id')
                ->get(['id', 'nama', 'peran'])
                ->map(fn ($d) => ['id' => $d->id, 'nama' => $d->nama, 'peran' => $d->peran ?? 'komunitas'])->all(),
        ]);
    }

    /** Satu-satunya tulis P0; dijaga akses:moderasi + aksi:panel_kelola di rute. */
    public function tandaiFalsePositive(Request $request, LogModerasi $log): RedirectResponse
    {
        $log->forceFill([
            'false_positive' => ! $log->false_positive,
            'ditandai_oleh' => $request->user()?->name ?? $request->user()?->email,
            'ditandai_pada' => now(),
        ])->save();

        AuditPanel::catat($request, 'moderasi.false-positive', (string) $log->id, ['false_positive' => $log->false_positive]);

        return back();
    }

    // ---- Bank Kata & Domain (P1a) — semua tulis aksi:panel_kelola di rute ----

    public function bankTambah(Request $request, BankModerasi $bank): RedirectResponse
    {
        $data = $request->validate([
            'jenis' => ['required', 'in:domain,frasa'],
            'nilai' => ['required', 'string', 'max:191'],
        ]);
        $entri = $bank->tambah($data['jenis'], $data['nilai'], 'manual');
        AuditPanel::catat($request, 'moderasi.bank.tambah', $data['jenis'].':'.$entri['nilai'], $entri);

        return back()->with('success', "Entri {$entri['nilai']} ditambahkan. Gateway memuat ulang otomatis ≤30 detik, tanpa restart.");
    }

    public function bankAktif(Request $request, BankModerasi $bank): RedirectResponse
    {
        $data = $request->validate([
            'jenis' => ['required', 'in:domain,frasa'],
            'nilai' => ['required', 'string', 'max:191'],
            'aktif' => ['required', 'boolean'],
        ]);
        $bank->aturAktif($data['jenis'], $data['nilai'], (bool) $data['aktif']);
        AuditPanel::catat($request, 'moderasi.bank.'.($data['aktif'] ? 'aktifkan' : 'nonaktifkan'), $data['jenis'].':'.$data['nilai']);

        return back()->with('success', "Entri {$data['nilai']} ".($data['aktif'] ? 'diaktifkan' : 'dinonaktifkan').'. Berlaku ≤30 detik, tanpa restart gateway.');
    }

    public function bankHapus(Request $request, BankModerasi $bank): RedirectResponse
    {
        $data = $request->validate([
            'jenis' => ['required', 'in:domain,frasa'],
            'nilai' => ['required', 'string', 'max:191'],
            'konfirmasi' => ['required', 'string'],
        ]);
        if ($data['konfirmasi'] !== $data['nilai']) {
            return back()->withErrors(['konfirmasi' => 'Ketik ulang nama entri persis untuk menghapus permanen.']);
        }
        $bank->hapus($data['jenis'], $data['nilai']);
        AuditPanel::catat($request, 'moderasi.bank.hapus', $data['jenis'].':'.$data['nilai']);

        return back()->with('success', "Entri {$data['nilai']} dihapus permanen dari bank.");
    }

    /** Tombol muat ulang: gateway memantau mtime sendiri; ini hanya penegasan + audit. */
    public function bankMuatUlang(Request $request): RedirectResponse
    {
        AuditPanel::catat($request, 'moderasi.bank.muat-ulang');

        return back()->with('success', 'Tidak perlu restart: gateway memantau perubahan berkas bank dan memuat ulang sendiri ≤30 detik setelah setiap perubahan.');
    }

    // ---- Persetujuan Auto-Learning Tier B (P1a) ----

    public function keputusan(Request $request, BankModerasi $bank): RedirectResponse
    {
        $data = $request->validate([
            'jenis' => ['required', 'in:domain,frasa'],
            'nilai' => ['required', 'string', 'max:191'],
            'keputusan' => ['required', 'in:setujui,tolak,tunda'],
        ]);
        $nilai = $bank->validasi($data['jenis'], $data['nilai']);

        if ($data['keputusan'] === 'setujui' && ! in_array($nilai, $bank->nilai($data['jenis']), true)) {
            $bank->tambah($data['jenis'], $nilai, 'tier-b');
        }

        KeputusanBelajar::query()->updateOrCreate(
            ['jenis' => $data['jenis'], 'nilai' => $nilai],
            [
                'keputusan' => $data['keputusan'],
                'oleh' => $request->user()?->name ?? $request->user()?->email,
                'tunda_sampai' => $data['keputusan'] === 'tunda' ? now()->addDays(7) : null,
            ]
        );
        AuditPanel::catat($request, 'moderasi.belajar.'.$data['keputusan'], $data['jenis'].':'.$nilai);

        $pesan = match ($data['keputusan']) {
            'setujui' => "Kandidat {$nilai} disetujui dan masuk bank. Berlaku ≤30 detik.",
            'tolak' => "Kandidat {$nilai} ditolak — tidak akan diusulkan ulang.",
            default => "Kandidat {$nilai} ditunda 7 hari.",
        };

        return back()->with('success', $pesan);
    }

    // ---- Stiker & Laporan Anggota (P2) ----

    /** Sajikan gambar stiker tersimpan (auth + akses:moderasi di rute). */
    public function gambarStiker(string $berkas, StikerModerasi $stiker): BinaryFileResponse
    {
        $path = $stiker->pathGambar($berkas);
        abort_if($path === null, 404);

        return response()->file($path, ['Content-Type' => 'image/webp']);
    }

    public function stikerBlokir(Request $request, StikerModerasi $stiker): RedirectResponse
    {
        $data = $request->validate(['hash' => ['required', 'string', 'max:64']]);
        $stiker->blokir($data['hash']);
        AuditPanel::catat($request, 'moderasi.stiker.blokir', substr($data['hash'], 0, 16));

        return back()->with('success', 'Stiker diblokir — gateway menghapus stiker ber-hash sama berikutnya, tanpa restart.');
    }

    public function stikerLepasBlokir(Request $request, StikerModerasi $stiker): RedirectResponse
    {
        $data = $request->validate([
            'hash' => ['required', 'string', 'max:64'],
            'konfirmasi' => ['required', 'string', 'max:64'],
        ]);
        // Destruktif: ketik ulang 12 karakter pertama hash persis.
        if ($data['konfirmasi'] !== substr($data['hash'], 0, 12)) {
            return back()->withErrors(['konfirmasi' => 'Ketik ulang 12 karakter pertama hash persis untuk melepas blokir.']);
        }
        $stiker->lepasBlokir($data['hash']);
        AuditPanel::catat($request, 'moderasi.stiker.lepas-blokir', substr($data['hash'], 0, 16));

        return back()->with('success', 'Blokir stiker dilepas — hash keluar dari bank.');
    }

    public function stikerAbaikan(Request $request, StikerModerasi $stiker): RedirectResponse
    {
        $data = $request->validate([
            'hash' => ['required', 'string', 'max:64'],
            'abaikan' => ['required', 'boolean'],
        ]);
        $stiker->tandaiAbaikan($data['hash'], $request->user()?->name ?? $request->user()?->email, (bool) $data['abaikan']);
        AuditPanel::catat($request, 'moderasi.stiker.'.($data['abaikan'] ? 'abaikan' : 'batal-abaikan'), substr($data['hash'], 0, 16));

        return back()->with('success', $data['abaikan'] ? 'Stiker ditandai diabaikan (sudah ditinjau, dianggap aman).' : 'Tanda abaikan dibatalkan.');
    }

    public function laporanTandai(Request $request, StikerModerasi $stiker): RedirectResponse
    {
        $data = $request->validate([
            'wa_id' => ['required', 'string', 'max:64'],
            'status' => ['required', 'in:menunggu,selesai,diabaikan'],
        ]);
        $stiker->tandaiLaporan($data['wa_id'], $data['status'], $request->user()?->name ?? $request->user()?->email);
        AuditPanel::catat($request, 'moderasi.laporan.'.$data['status'], $data['wa_id']);

        return back()->with('success', 'Status laporan anggota diperbarui: '.$data['status'].'.');
    }

    // ---- Pengaturan Deteksi (P2) ----

    public function deteksiKategori(Request $request, KonfigurasiDeteksi $deteksi): RedirectResponse
    {
        $data = $request->validate([
            'jid' => ['required', 'string', 'max:64'],
            'kategori' => ['required', 'string', 'max:32'],
            'aktif' => ['required', 'boolean'],
        ]);
        $deteksi->aturKategori($data['jid'], $data['kategori'], (bool) $data['aktif']);
        AuditPanel::catat($request, 'moderasi.deteksi.'.($data['aktif'] ? 'aktifkan' : 'nonaktifkan'), $data['jid'], ['kategori' => $data['kategori']]);

        return back()->with('success', 'Deteksi '.$data['kategori'].' '.($data['aktif'] ? 'diaktifkan' : 'dimatikan').' untuk grup ini. Gateway membacanya ≤5 detik, tanpa restart.');
    }

    public function deteksiAdmin(Request $request, KonfigurasiDeteksi $deteksi): RedirectResponse
    {
        $data = $request->validate([
            'dikecualikan' => ['required', 'boolean'],
            'konfirmasi' => ['nullable', 'string', 'max:64'],
        ]);
        // Mematikan pengecualian admin = destruktif-ish: pesan admin grup
        // ikut terhapus detektor. Wajib ketik ulang nama objeknya.
        if (! $data['dikecualikan'] && ($data['konfirmasi'] ?? '') !== 'Pengecualian admin') {
            return back()->withErrors(['konfirmasi' => 'Ketik ulang "Pengecualian admin" persis untuk mematikannya.']);
        }
        $kunci = 'deteksi-admin:'.$request->user()->id;
        if (RateLimiter::tooManyAttempts($kunci, 10)) {
            return back()->with('error', 'Terlalu sering mengubah pengecualian admin (maks 10/jam).');
        }
        RateLimiter::hit($kunci, 3600);

        $deteksi->aturAdminDikecualikan((bool) $data['dikecualikan']);
        AuditPanel::catat($request, 'moderasi.deteksi.admin-'.($data['dikecualikan'] ? 'dikecualikan' : 'tidak-dikecualikan'));

        return back()->with('success', $data['dikecualikan']
            ? 'Pengecualian admin dihidupkan — pesan admin grup tidak dihapus detektor.'
            : 'Pengecualian admin DIMATIKAN — pesan admin grup sekarang ikut dihapus bila terdeteksi. Berlaku ≤5 detik.');
    }
}
