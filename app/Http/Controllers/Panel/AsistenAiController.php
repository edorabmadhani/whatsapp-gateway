<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Models\TandaiBalasan;
use App\Services\Panel\AuditPanel;
use App\Services\Panel\KonfigurasiRichard;
use App\Services\Panel\LogBalasanRichard;
use App\Support\GrupKomunitas;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Asisten AI (Richard) — Konfigurasi per device × grup + Log Balasan.
 * Dual-read: DB richard_config dulu, fallback richard-config.json beku.
 * Menulis selalu ke DB (lihat KonfigurasiRichard).
 */
class AsistenAiController extends Controller
{
    public function index(Request $request, KonfigurasiRichard $config, LogBalasanRichard $log): Response
    {
        $tab = $request->query('tab') === 'log' ? 'log' : 'konfigurasi';

        if ($tab === 'log') {
            return Inertia::render('asisten-ai/index', [
                'tab' => 'log',
                'log' => $log->semua(),
            ]);
        }

        $cfg = $config->baca();
        $selAwal = $cfg['sel'][0] ?? null;
        $dryDevice = (int) $request->query('dry_device', $selAwal['device_id'] ?? 1);
        $dryRunJid = (string) $request->query('dry_run', $selAwal['group_jid'] ?? (GrupKomunitas::richard()[0] ?? ''));
        $dikenal = collect($cfg['sel'])->contains(
            fn ($x) => $x['device_id'] === $dryDevice && $x['group_jid'] === $dryRunJid
        );
        if (! $dikenal && $selAwal !== null) {
            $dryDevice = $selAwal['device_id'];
            $dryRunJid = $selAwal['group_jid'];
        }

        return Inertia::render('asisten-ai/index', [
            'tab' => 'konfigurasi',
            'config' => $cfg,
            'dryRun' => ['device_id' => $dryDevice, 'jid' => $dryRunJid,
                'teks' => $config->dryRun($dryDevice, $dryRunJid)],
        ]);
    }

    public function simpanConfig(Request $request, KonfigurasiRichard $config): RedirectResponse
    {
        $data = $request->validate([
            'sel' => ['required', 'array', 'max:100'],
            'sel.*.device_id' => ['required', 'integer'],
            'sel.*.group_jid' => ['required', 'string', 'max:64'],
            'sel.*.aktif' => ['required', 'boolean'],
            'sel.*.persona' => ['nullable', 'string', 'max:2000'],
            'sel.*.nada' => ['nullable', 'string', 'max:1000'],
            'batas_per_jam' => ['nullable', 'array'],
            'batas_per_jam.*' => ['integer', 'min:1', 'max:60'],
        ]);

        $galat = $config->tulis($request->user(), $data['sel'], $data['batas_per_jam'] ?? []);
        if ($galat !== null) {
            return back()->with('error', $galat);
        }
        foreach (collect($data['sel'])->groupBy('device_id') as $deviceId => $selDevice) {
            AuditPanel::catat($request, 'asisten-ai.config.simpan', 'richard_config', [
                'sel_aktif' => $selDevice->filter(fn ($x) => $x['aktif'])
                    ->pluck('group_jid')->values()->all(),
                'batas_per_jam' => $data['batas_per_jam'][$deviceId] ?? null,
            ], (int) $deviceId);
        }

        return back()->with('success', 'Konfigurasi Richard tersimpan di DB (richard_config). mention-ai.py membacanya pada check berikutnya (≤60 detik); berkas JSON lama dibiarkan sebagai fallback beku.');
    }

    public function tandaiBuruk(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'kunci' => ['required', 'string', 'max:191'],
            'grup' => ['nullable', 'string', 'max:191'],
            'cuplikan' => ['nullable', 'string', 'max:500'],
            'catatan' => ['nullable', 'string', 'max:500'],
        ]);

        $ada = TandaiBalasan::query()->where('kunci', $data['kunci'])->first();
        if ($ada) {
            $ada->delete();
            AuditPanel::catat($request, 'asisten-ai.balasan.tanda-dicabut', $data['kunci']);

            return back()->with('success', 'Tanda jawaban buruk dicabut.');
        }

        TandaiBalasan::query()->create([
            'kunci' => $data['kunci'],
            'grup_jid' => $data['grup'] ?? null,
            'cuplikan' => $data['cuplikan'] ?? null,
            'catatan' => $data['catatan'] ?? null,
            'oleh' => $request->user()?->name ?? $request->user()?->email,
        ]);
        AuditPanel::catat($request, 'asisten-ai.balasan.tandai-buruk', $data['kunci'], ['catatan' => $data['catatan'] ?? null]);

        return back()->with('success', 'Balasan ditandai sebagai jawaban buruk.');
    }
}
