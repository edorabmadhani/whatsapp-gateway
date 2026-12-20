<?php

namespace App\Http\Controllers;

use App\Models\Pengaturan;
use App\Models\WaDevice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Pengaturan kuota & pemanasan untuk SEMUA nomor sekaligus.
 *
 * Dibuat karena menyetel belasan nomor satu per satu lewat dialog "Atur" itu
 * melelahkan dan gampang tidak konsisten — satu nomor terlewat lalu diam-diam
 * mengirim jauh di atas ambang aman.
 *
 * Nilai di sini adalah BAKU untuk nomor baru; dialog "Atur" per nomor tetap ada
 * sebagai pengecualian (mis. nomor lama yang sudah matang boleh lebih tinggi).
 * Untuk mengubah nomor yang sudah ada, pakai tombol "Terapkan ke semua nomor" —
 * sengaja tindakan terpisah, bukan efek samping diam-diam dari menyimpan.
 */
class PengaturanController extends Controller
{
    public function index(): Response
    {
        $target = Pengaturan::warmupTarget();

        return Inertia::render('pengaturan/index', [
            'nilai' => [
                'kuota_harian_baku' => Pengaturan::kuotaBaku(),
                'warmup_otomatis' => Pengaturan::warmupOtomatis(),
                'warmup_target' => $target,
                'mode_kirim' => Pengaturan::modeKirim(),
                'jatah_giliran' => Pengaturan::jatahGiliran() ?? 0,
            ],
            'jadwalWarmup' => $this->ringkasJadwal($target),
            'nomor' => WaDevice::orderBy('nama')->get()->map(fn (WaDevice $d) => [
                'id' => $d->id,
                'nama' => $d->nama,
                'kuota_harian' => $d->kuota_harian,
                'kuota_efektif' => $d->kuotaEfektif(),
                'warmup' => $d->statusWarmup(),
            ]),
        ]);
    }

    public function simpan(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'kuota_harian_baku' => ['required', 'integer', 'min:0', 'max:1000'],
            'warmup_otomatis' => ['required', 'boolean'],
            'warmup_target' => ['required', 'integer', 'min:1', 'max:1000'],
            'mode_kirim' => ['required', 'in:'.Pengaturan::MODE_BERGILIRAN.','.Pengaturan::MODE_SERENTAK],
            'jatah_giliran' => ['required', 'integer', 'min:0', 'max:1000'],
        ], [
            'kuota_harian_baku.max' => 'Kuota di atas 1000/hari tidak masuk akal untuk satu nomor.',
            'mode_kirim.in' => 'Mode kirim harus bergiliran atau serentak.',
        ]);

        Pengaturan::simpanBanyak([
            Pengaturan::KUOTA_BAKU => $data['kuota_harian_baku'],
            Pengaturan::WARMUP_OTOMATIS => (bool) $data['warmup_otomatis'],
            Pengaturan::WARMUP_TARGET => $data['warmup_target'],
            Pengaturan::MODE_KIRIM => $data['mode_kirim'],
            Pengaturan::JATAH_GILIRAN => $data['jatah_giliran'],
        ]);

        return back()->with('success', 'Pengaturan disimpan. Nomor yang sudah ada belum berubah — pakai "Terapkan ke semua nomor" kalau mau menyamakannya.');
    }

    /**
     * Samakan seluruh nomor dengan pengaturan yang berlaku.
     *
     * Tindakan terpisah dari menyimpan, karena ini mengubah batas kirim nomor
     * yang mungkin sedang dipakai kampanye berjalan.
     */
    public function terapkanKeSemua(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'samakan_kuota' => ['required', 'boolean'],
            'nyalakan_warmup' => ['required', 'boolean'],
        ]);

        $kuotaBaku = Pengaturan::kuotaBaku();
        $ubahKuota = 0;
        $ubahWarmup = 0;

        foreach (WaDevice::all() as $device) {
            $isi = [];

            if ($data['samakan_kuota'] && (int) $device->kuota_harian !== $kuotaBaku) {
                $isi['kuota_harian'] = $kuotaBaku;
                $ubahKuota++;
            }

            // HANYA untuk nomor yang pemanasannya belum pernah dimulai.
            // Menyalakan ulang pada nomor yang sedang berjalan akan
            // mengembalikannya ke hari ke-1 dan MENURUNKAN batasnya drastis —
            // kebalikan dari yang diinginkan orang yang menekan tombol ini.
            if ($data['nyalakan_warmup'] && ! $device->warmup_mulai) {
                $isi['warmup_mulai'] = now()->toDateString();
                $ubahWarmup++;
            }

            if ($isi !== []) {
                $device->update($isi);
            }
        }

        if ($ubahKuota === 0 && $ubahWarmup === 0) {
            return back()->with('success', 'Semua nomor sudah sesuai pengaturan — tidak ada yang perlu diubah.');
        }

        $pesan = [];

        if ($ubahKuota > 0) {
            $pesan[] = "{$ubahKuota} nomor disamakan kuotanya";
        }

        if ($ubahWarmup > 0) {
            $pesan[] = "{$ubahWarmup} nomor mulai dipanaskan hari ini";
        }

        return back()->with('success', ucfirst(implode(', ', $pesan)).'.');
    }

    /**
     * Ringkasan jadwal pemanasan untuk ditampilkan, dengan plafon yang berlaku.
     *
     * @return list<array{rentang: string, batas: int}>
     */
    private function ringkasJadwal(int $target): array
    {
        $jadwal = array_values((array) config('whatsapp.warmup.jadwal', []));

        if ($jadwal === []) {
            return [];
        }

        $ringkas = [];
        $mulai = 1;

        foreach ($jadwal as $i => $_) {
            // Dihitung lewat WaDevice::batasWarmup supaya angka yang dipajang
            // di sini persis sama dengan yang dipakai mesin kirim.
            $batas = WaDevice::batasWarmup($i + 1, $target);
            $berikutnya = isset($jadwal[$i + 1]) ? WaDevice::batasWarmup($i + 2, $target) : null;

            if ($berikutnya === $batas) {
                continue; // masih rentang yang sama
            }

            $hari = $i + 1;
            $ringkas[] = [
                'rentang' => $mulai === $hari ? "Hari {$mulai}" : "Hari {$mulai}–{$hari}",
                'batas' => $batas,
            ];
            $mulai = $hari + 1;
        }

        $ringkas[] = [
            'rentang' => 'Hari '.count($jadwal).'+',
            'batas' => WaDevice::batasWarmup(count($jadwal), $target),
        ];

        return $ringkas;
    }
}
