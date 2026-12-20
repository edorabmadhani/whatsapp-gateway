<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Services\Mpwa\MpwaClient;
use App\Services\Panel\AuditPanel;
use App\Services\Panel\KillSwitch;
use App\Services\Panel\StatusSinkronisasi;
use App\Services\Panel\TriggerSinkronisasi;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Sinkronisasi Anggota — read-only (P1b) + trigger manual (P2).
 *
 * Data dari storage/sinkronisasi-status.json yang ditulis skrip host
 * sync-kontak-unreg.py tiap run nyata (nomor sudah tersensor di berkas).
 * Panel tidak memegang token situs anggota komunitas dan tidak bisa menghapus kontak.
 *
 * Trigger manual TIDAK menjalankan skrip host dari panel: ia menulis
 * permintaan antrean (storage/sinkronisasi-trigger.json, maks satu
 * menunggu, throttle 1/jam) yang ditandai selesai oleh run cron host
 * berikutnya, DAN menyegarkan angka peserta grup utama dari gateway
 * saat itu juga. Sinkron kontak Google tetap hanya pada run cron.
 * Kill switch mati = trigger ditolak.
 */
class SinkronisasiController extends Controller
{
    public function index(StatusSinkronisasi $status, KillSwitch $kill, TriggerSinkronisasi $trigger): Response
    {
        $s = $status->baca();

        return Inertia::render('sinkronisasi/index', [
            'ada' => $s['ada'],
            'data' => $s['data'],
            'killSinkronisasi' => $kill->baca()['sinkronisasi'] ?? true,
            'trigger' => $trigger->bacaTrigger(),
            'selMemberSync' => $this->selMemberSync(),
        ]);
    }

    /**
     * Sel member_sync yang AKTIF (device × grup) + jumlah group_members
     * per sel. Guard matriks memastikan sel grup pihak ketiga tidak
     * pernah ada di sini; tidak ada ekspor roster dari halaman ini.
     *
     * @return list<array<string,mixed>>
     */
    private function selMemberSync(): array
    {
        try {
            return \App\Models\GroupCapability::query()->with(['device', 'group'])
                ->where('capability', \App\Models\GroupCapability::MEMBER_SYNC)
                ->where('enabled', true)
                ->orderBy('device_id')->get()
                ->map(function ($k) {
                    $anggota = \App\Models\GroupMember::query()
                        ->where('device_id', $k->device_id)
                        ->where('group_jid', $k->group_jid);

                    return [
                        'device_id' => $k->device_id,
                        'device_nama' => $k->device?->nama ?? ('#'.$k->device_id),
                        'device_peran' => $k->device?->peran ?? 'komunitas',
                        'group_jid' => $k->group_jid,
                        'grup_nama' => $k->group?->nama ?? $k->group_jid,
                        'source' => $k->group?->source ?? 'own',
                        'jumlah_anggota' => (clone $anggota)->count(),
                        'terakhir_terlihat' => (clone $anggota)->max('last_seen_at'),
                    ];
                })->all();
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
    }

    public function trigger(Request $request, KillSwitch $kill, TriggerSinkronisasi $trigger, MpwaClient $gerbang): RedirectResponse
    {
        if (! ($kill->baca()['sinkronisasi'] ?? true)) {
            return back()->with('error', 'Kill switch sinkronisasi sedang MATI — trigger ditolak. Hidupkan di Kesehatan Sistem.');
        }
        if ($trigger->adaMenunggu()) {
            return back()->with('error', 'Sudah ada permintaan sinkronisasi menunggu run cron berikutnya — satu permintaan pending maksimal.');
        }
        $kunci = 'sinkronisasi-trigger:'.$request->user()->id;
        if (RateLimiter::tooManyAttempts($kunci, 1)) {
            return back()->with('error', 'Trigger manual dibatasi 1 kali/jam.');
        }
        RateLimiter::hit($kunci, 3600);

        $oleh = $request->user()?->name ?? $request->user()?->email ?? 'panel';
        $trigger->tulisPermintaan($oleh);
        $segar = $trigger->segarkanPeserta($gerbang);
        AuditPanel::catat($request, 'sinkronisasi.trigger', null, [
            'peserta_disegarkan' => $segar['ok'],
            'peserta' => $segar['peserta'],
        ]);

        return back()->with('success', $segar['ok']
            ? "Permintaan sinkronisasi tercatat — ditandai selesai sesudah run cron host berikutnya (04:30 WIB). Angka peserta grup utama disegarkan sekarang: {$segar['peserta']}. Sinkron kontak Google tetap hanya pada run cron."
            : 'Permintaan sinkronisasi tercatat untuk run cron host berikutnya (04:30 WIB), tapi angka peserta gagal disegarkan: '.($segar['pesan'] ?? 'gerbang tidak menjawab.'));
    }
}
