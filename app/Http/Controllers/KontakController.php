<?php

namespace App\Http\Controllers;

use App\Jobs\ValidasiKontakJob;
use App\Models\DaftarKontak;
use App\Models\Kontak;
use App\Models\WaDevice;
use App\Services\Kontak\ImporKontak;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class KontakController extends Controller
{
    public function index(): Response
    {
        $daftar = DaftarKontak::withCount([
            'kontak',
            'kontak as jumlah_valid' => fn ($q) => $q->where('status', Kontak::STATUS_VALID),
            'kontak as jumlah_tidak_valid' => fn ($q) => $q->where('status', Kontak::STATUS_TIDAK_VALID),
            'kontak as jumlah_baru' => fn ($q) => $q->where('status', Kontak::STATUS_BARU),
            'kontak as jumlah_tanpa_cek' => fn ($q) => $q->where('status', Kontak::STATUS_TANPA_CEK),
        ])->latest()->get();

        return Inertia::render('kontak/index', [
            'daftar' => $daftar,
            'adaNomorTersambung' => WaDevice::query()->aktif()->terhubung()->exists(),
            // Dibaca dari saklar yang sama dengan penjaga di destroy(), supaya
            // tombol dan rute tidak mungkin berbeda pendapat.
            'bolehHapus' => (bool) config('whatsapp.izin.hapus_daftar_kontak'),
        ]);
    }

    public function store(Request $request, ImporKontak $impor): RedirectResponse
    {
        $request->validate([
            'nama' => ['required', 'string', 'max:120'],
            'berkas' => ['required', 'file', 'max:10240', 'mimes:xlsx,csv,txt'],
        ], [
            'berkas.mimes' => 'Berkas harus berformat .xlsx, .csv, atau .txt.',
            'berkas.max' => 'Ukuran berkas maksimal 10 MB.',
        ]);

        $berkas = $request->file('berkas');
        $hash = hash_file('sha256', $berkas->getRealPath());

        // Berkas asli disimpan di disk privat — bukan public — karena isinya
        // data pribadi orang lain dan tidak boleh bisa diakses lewat URL.
        $path = $berkas->store('kontak', 'local');

        $daftar = DaftarKontak::create([
            'nama' => $request->string('nama')->toString(),
            'berkas_nama_asli' => $berkas->getClientOriginalName(),
            'berkas_path' => $path,
            'berkas_ukuran' => $berkas->getSize(),
            'berkas_mime' => $berkas->getClientMimeType(),
            'berkas_hash' => $hash,
            'diunggah_oleh' => $request->user()?->id,
        ]);

        try {
            $hasil = $impor->jalankan($daftar);
        } catch (\Throwable $e) {
            // Berkasnya tetap tersimpan lewat relasi daftar, jadi impor bisa
            // diulang setelah masalahnya dibereskan.
            report($e);

            return back()->with('error', 'Berkas tersimpan, tapi isinya gagal dibaca: '.$e->getMessage());
        }

        $pesan = "{$hasil['masuk']} kontak masuk dari {$hasil['baris']} baris";
        if ($hasil['duplikat'] > 0) {
            $pesan .= ", {$hasil['duplikat']} duplikat dibuang";
        }
        if ($hasil['ditolak'] > 0) {
            $pesan .= ", {$hasil['ditolak']} nomor ditolak";
        }

        return redirect()->route('kontak.show', $daftar)->with('success', $pesan.'.');
    }

    public function show(Request $request, DaftarKontak $daftar): Response
    {
        $kontak = $daftar->kontak()
            ->when($request->string('status')->toString(), fn ($q, $s) => $q->where('status', $s))
            ->when($request->string('cari')->toString(), function ($q, $cari) {
                $q->where(fn ($w) => $w->where('nama', 'like', "%{$cari}%")
                    ->orWhere('nomor', 'like', "%{$cari}%")
                    ->orWhere('nomor_asli', 'like', "%{$cari}%"));
            })
            ->orderBy('id')
            ->paginate(50)
            ->withQueryString();

        return Inertia::render('kontak/show', [
            'daftar' => $daftar,
            'kontak' => $kontak,
            'filter' => [
                'status' => $request->string('status')->toString(),
                'cari' => $request->string('cari')->toString(),
            ],
            'ringkasan' => [
                'valid' => $daftar->kontak()->where('status', Kontak::STATUS_VALID)->count(),
                'tidak_valid' => $daftar->kontak()->where('status', Kontak::STATUS_TIDAK_VALID)->count(),
                'baru' => $daftar->kontak()->where('status', Kontak::STATUS_BARU)->count(),
                'ditolak' => $daftar->kontak()->where('status', Kontak::STATUS_DITOLAK)->count(),
            ],
            'adaNomorTersambung' => WaDevice::query()->aktif()->terhubung()->exists(),
        ]);
    }

    /** Mulai pengecekan nomor ke WhatsApp di latar belakang. */
    public function validasi(DaftarKontak $daftar): RedirectResponse
    {
        if (! WaDevice::query()->aktif()->terhubung()->exists()) {
            return back()->with('error', 'Butuh minimal satu nomor tersambung untuk mengecek kontak.');
        }

        if ($daftar->status_validasi === DaftarKontak::VALIDASI_BERJALAN) {
            return back()->with('error', 'Pengecekan untuk daftar ini sudah berjalan.');
        }

        $daftar->update(['status_validasi' => DaftarKontak::VALIDASI_BERJALAN]);
        ValidasiKontakJob::dispatch($daftar->id);

        return back()->with('success', 'Pengecekan dimulai. Hasilnya muncul bertahap, halaman bisa ditinggal.');
    }

    /** Unduh berkas asli apa adanya. */
    public function unduh(DaftarKontak $daftar): StreamedResponse
    {
        abort_unless(Storage::disk('local')->exists($daftar->berkas_path), 404, 'Berkas asli tidak ditemukan.');

        return Storage::disk('local')->download($daftar->berkas_path, $daftar->berkas_nama_asli);
    }

    /** Impor ulang dari berkas asli — dipakai kalau parsing sebelumnya keliru. */
    public function imporUlang(DaftarKontak $daftar, ImporKontak $impor): RedirectResponse
    {
        abort_unless(Storage::disk('local')->exists($daftar->berkas_path), 404, 'Berkas asli tidak ditemukan.');

        $daftar->kontak()->delete();
        $daftar->update(['status_validasi' => DaftarKontak::VALIDASI_BELUM, 'divalidasi_at' => null]);

        $hasil = $impor->jalankan($daftar);

        return back()->with('success', "Impor ulang selesai: {$hasil['masuk']} kontak dari {$hasil['baris']} baris.");
    }

    /**
     * Pakai nomor yang belum dicek apa adanya, tanpa menunggu pengecekan.
     *
     * Statusnya TIDAK diubah jadi `valid` — itu akan berbohong: `valid` berarti
     * sudah dipastikan ada di WhatsApp. Dipakai status tersendiri supaya nanti
     * masih bisa dibedakan mana daftar yang benar-benar diperiksa dan mana yang
     * dikirim apa adanya.
     *
     * Nomor yang sudah TERBUKTI tidak terdaftar tidak ikut — itu bukan "belum
     * tahu", itu sudah tahu dan jawabannya tidak.
     */
    public function pakaiTanpaCek(DaftarKontak $daftar): RedirectResponse
    {
        $jumlah = $daftar->kontak()
            ->where('status', Kontak::STATUS_BARU)
            ->update([
                'status' => Kontak::STATUS_TANPA_CEK,
                'catatan' => 'Dipakai tanpa pengecekan ke WhatsApp.',
            ]);

        if ($jumlah === 0) {
            return back()->with('success', 'Tidak ada nomor yang belum dicek di daftar ini.');
        }

        $daftar->update([
            'status_validasi' => DaftarKontak::VALIDASI_SELESAI,
            'divalidasi_at' => now(),
        ]);

        return back()->with('success',
            "{$jumlah} nomor dipakai tanpa dicek. Nomor yang ternyata tidak terdaftar akan dilewati sendiri saat broadcast.");
    }

    public function destroy(DaftarKontak $daftar): RedirectResponse
    {
        // Penjaga sungguhan untuk saklar di config/whatsapp.php. Menyembunyikan
        // tombolnya saja tidak menutup apa pun — rute ini masih bisa dipanggil
        // langsung, dan penghapusan di sini ikut membuang berkas unggahan asli.
        if (! config('whatsapp.izin.hapus_daftar_kontak')) {
            return back()->with('error', 'Hapus daftar kontak sedang dimatikan sementara.');
        }

        $nama = $daftar->nama;
        $daftar->delete(); // berkas asli ikut terhapus lewat model event

        return redirect()->route('kontak.index')->with('success', "Daftar {$nama} dihapus.");
    }
}
