<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Services\Mpwa\MpwaClient;
use App\Services\Panel\ArsipLaporan;
use App\Services\Panel\AuditPanel;
use App\Services\Panel\KillSwitch;
use App\Services\Panel\KonfigurasiLaporan;
use App\Services\Panel\TemplateLaporan;
use App\Models\JadwalLaporan;
use App\Models\WaDevice;
use App\Support\GrupKomunitas;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Laporan Terjadwal — Jadwal + Riwayat & Draf (P1b).
 *
 * Jadwal sebenarnya milik cron runtime Muse; panel menampilkan definisi
 * job + toggle yang ditegakkan skrip host, dan TIDAK mengklaim bisa
 * mengubah jam. Dry-run = pratinjau data mentah DB, tidak mengirim.
 * Kirim ulang manual: modal ketik ulang nama grup + throttle + audit.
 */
class LaporanController extends Controller
{
    public function index(Request $request, KonfigurasiLaporan $config, ArsipLaporan $arsip, KillSwitch $kill, TemplateLaporan $template): Response
    {
        $tab = in_array($request->query('tab'), ['riwayat', 'template'], true) ? $request->query('tab') : 'jadwal';

        if ($tab === 'template') {
            return Inertia::render('laporan/index', [
                'tab' => 'template',
                'template' => $template->baca(),
            ]);
        }

        if ($tab === 'riwayat') {
            $labelDevice = function (array $items): array {
                $peta = [];
                try {
                    foreach (JadwalLaporan::query()->with('device')
                        ->whereNotNull('tujuan_jid')->whereNotNull('device_id')->get() as $j) {
                        $peta[$j->tujuan_jid] = $j->device?->nama;
                    }
                } catch (\Throwable) {
                }

                return array_map(function (array $i) use ($peta) {
                    $i['device_nama'] = $peta[$i['tujuan_jid'] ?? ''] ?? GrupKomunitas::tokenAsisten();

                    return $i;
                }, $items);
            };

            return Inertia::render('laporan/index', [
                'tab' => 'riwayat',
                'arsip' => $labelDevice($arsip->arsip()),
                'draf' => $labelDevice($arsip->draf()),
            ]);
        }

        $dryId = (string) $request->query('dry', '');
        $pratinjau = null;
        if ($dryId !== '' && collect(KonfigurasiLaporan::bawaan())->contains('id', $dryId)) {
            $pratinjau = ['job' => $dryId] + $arsip->pratinjau($dryId);
        }

        return Inertia::render('laporan/index', [
            'tab' => 'jadwal',
            'config' => $config->baca(),
            'killLaporan' => $kill->baca()['laporan'] ?? true,
            'pratinjau' => $pratinjau,
        ]);
    }

    public function toggle(Request $request, KonfigurasiLaporan $config): RedirectResponse
    {
        $data = $request->validate([
            'job' => ['required', 'string', 'max:64'],
            'aktif' => ['required', 'boolean'],
        ]);

        if (! $config->aturAktif($data['job'], (bool) $data['aktif'])) {
            return back()->with('error', 'Job tidak dikenal atau toggle-nya belum bisa ditegakkan skrip host.');
        }
        AuditPanel::catat($request, 'laporan.job.toggle', $data['job'], ['aktif' => (bool) $data['aktif']], $config->deviceJob($data['job']));

        return back()->with('success', $data['aktif']
            ? "Job {$data['job']} diaktifkan. Skrip host membacanya sebelum posting berikutnya."
            : "Job {$data['job']} dimatikan. Skrip host akan menolak posting job ini; cron tetap berjalan.");
    }

    public function kirimUlang(Request $request, ArsipLaporan $arsip, MpwaClient $gerbang): RedirectResponse
    {
        $data = $request->validate([
            'id' => ['required', 'string', 'max:191'],
            'konfirmasi' => ['required', 'string', 'max:191'],
        ]);

        $item = $arsip->cari($data['id']);
        if (! $item) {
            return back()->with('error', 'Laporan/draf tidak ditemukan di arsip panel.');
        }
        if (trim($data['konfirmasi']) !== $item['tujuan']) {
            return back()->with('error', 'Ketik ulang nama grup tujuan persis untuk mengonfirmasi kirim ulang.');
        }

        $kunci = 'laporan-kirim-ulang:'.$request->user()->id;
        if (RateLimiter::tooManyAttempts($kunci, 3)) {
            return back()->with('error', 'Batas kirim ulang manual tercapai (maks 3/jam). Coba lagi nanti.');
        }
        RateLimiter::hit($kunci, 3600);

        // Device pengirim eksplisit: pemilik job di jadwal_laporan untuk
        // tujuan ini; fallback warisan WA-Asisten (disebut di pesan/audit).
        $device = null;
        try {
            $deviceId = JadwalLaporan::query()
                ->where('tujuan_jid', $item['tujuan_jid'])
                ->whereNotNull('device_id')->value('device_id');
            $device = $deviceId !== null ? WaDevice::query()->find($deviceId) : null;
        } catch (\Throwable) {
        }
        $device ??= WaDevice::query()->where('nama', GrupKomunitas::tokenAsisten())->first();
        $token = $device?->nama ?? GrupKomunitas::tokenAsisten();

        $hasil = $gerbang->kirimTeks($token, $item['tujuan_jid'], $item['isi']);
        AuditPanel::catat($request, 'laporan.kirim-ulang', $item['id'], [
            'tujuan' => $item['tujuan'],
            'device' => $token,
            'panjang' => mb_strlen($item['isi']),
            'hash_isi' => substr(sha1($item['isi']), 0, 12),
            'ok' => $hasil['ok'],
        ], $device?->id);

        return $hasil['ok']
            ? back()->with('success', "Laporan terkirim ulang ke {$item['tujuan']} sebagai {$token}.")
            : back()->with('error', 'Gagal mengirim ulang: '.($hasil['pesan'] ?? 'gerbang menolak.'));
    }

    /** Simpan template laporan (P2): backup versi lama + audit tanpa isi. */
    public function simpanTemplate(Request $request, TemplateLaporan $template): RedirectResponse
    {
        $data = $request->validate(['isi' => ['required', 'string', 'max:102400']]);
        $template->simpan($data['isi']);
        AuditPanel::catat($request, 'laporan.template.simpan', 'template-laporan.md', [
            'ukuran' => strlen($data['isi']),
            'hash' => substr(sha1($data['isi']), 0, 12),
        ]);

        return back()->with('success', 'Template tersimpan di storage/template-laporan.md (versi lama ter-backup). Catatan: cron laporan harus diarahkan membaca berkas ini agar perubahan berlaku — lihat keterangan di halaman.');
    }
}
