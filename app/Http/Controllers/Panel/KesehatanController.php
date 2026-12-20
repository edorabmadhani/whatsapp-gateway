<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Services\Panel\AuditPanel;
use App\Services\Panel\KesehatanSistem;
use App\Models\WaDevice;
use App\Services\Panel\KillSwitch;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Kesehatan Sistem: status layanan, tunnel, WA-Asisten, log + kill switch tulis (P1a). */
class KesehatanController extends Controller
{
    public function index(Request $request, KesehatanSistem $kesehatan): Response
    {
        $level = $request->query('level');
        $level = in_array($level, ['error', 'warning', 'info'], true) ? $level : null;

        return Inertia::render('kesehatan/index', [
            'layanan' => $kesehatan->layanan(),
            'database' => $kesehatan->database(),
            'tunnel' => $kesehatan->tunnel(),
            'waAsisten' => $kesehatan->waAsisten(),
            'devices' => $kesehatan->perDevice(),
            'killSwitch' => $kesehatan->killSwitch(),
            'log' => $kesehatan->tailLog($level),
            'level' => $level ?? '',
            'diperiksaPada' => now()->toIso8601String(),
        ]);
    }

    /** Kill switch tulis (P1a) — aksi:panel_kelola di rute; mematikan wajib ketik ulang nama modul. */
    public function killSwitch(Request $request, KillSwitch $killSwitch): RedirectResponse
    {
        $data = $request->validate([
            'modul' => ['required', 'in:'.implode(',', array_keys(KesehatanSistem::MODUL_KILL_SWITCH))],
            'aktif' => ['required', 'boolean'],
            'konfirmasi' => ['nullable', 'string'],
        ]);

        if (! $data['aktif'] && ($data['konfirmasi'] ?? '') !== $data['modul']) {
            return back()->withErrors(['konfirmasi' => 'Ketik ulang nama modul persis ('.$data['modul'].') untuk mematikan.']);
        }

        $killSwitch->atur($data['modul'], (bool) $data['aktif']);
        AuditPanel::catat($request, 'kesehatan.kill-switch.'.($data['aktif'] ? 'hidupkan' : 'matikan'), $data['modul']);

        $label = KesehatanSistem::MODUL_KILL_SWITCH[$data['modul']];
        $tegak = match ($data['modul']) {
            'moderasi' => 'Gateway berhenti menghapus dalam ≤30 detik.',
            'asisten-ai' => 'mention-ai.py berhenti menjawab pada check berikutnya (≤60 detik).',
            default => 'Penegakan modul ini menyusul gelombang berikut — status tersimpan, perilaku belum berubah.',
        };

        return back()->with('success', $label.($data['aktif'] ? ' dihidupkan. ' : ' dimatikan. ').($data['aktif'] ? '' : $tegak));
    }

    /**
     * Kill switch otomasi PER DEVICE (wa_devices.enabled). Mematikan
     * wajib ketik ulang nama device; audit membawa device_id. Ini
     * mematikan otomasi nomor itu (moderasi/Richard/laporan/sinkron/
     * aksi panel yang membaca DB), BUKAN memutus socket WhatsApp-nya.
     */
    public function killSwitchDevice(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'enabled' => ['required', 'boolean'],
            'konfirmasi' => ['nullable', 'string'],
        ]);
        $device = WaDevice::query()->find($data['device_id']);
        if (! $device) {
            return back()->with('error', 'Device tidak ditemukan.');
        }
        if (! $data['enabled'] && ($data['konfirmasi'] ?? '') !== $device->nama) {
            return back()->withErrors(['konfirmasi' => 'Ketik ulang nama device persis ('.$device->nama.') untuk mematikan otomasinya.']);
        }

        $device->update(['enabled' => (bool) $data['enabled']]);
        AuditPanel::catat($request,
            'kesehatan.device.'.($data['enabled'] ? 'hidupkan' : 'matikan'),
            $device->nama, ['peran' => $device->peran ?? 'komunitas'], $device->id);

        return back()->with('success', 'Otomasi '.$device->nama.($data['enabled']
            ? ' dihidupkan kembali.'
            : ' DIMATIKAN — runtime yang membaca wa_devices.enabled berhenti menjalankan otomasi nomor ini; socket WhatsApp tetap tersambung.'));
    }
}
