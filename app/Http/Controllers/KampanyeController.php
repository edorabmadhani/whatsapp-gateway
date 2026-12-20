<?php

namespace App\Http\Controllers;

use App\Models\BalasanOtomatis;
use App\Models\DaftarKontak;
use App\Models\Kampanye;
use App\Models\Kontak;
use App\Models\Pengaturan;
use App\Models\Sasaran;
use App\Models\WaDevice;
use App\Support\PenyusunPesan;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class KampanyeController extends Controller
{
    public function index(): Response
    {
        $kampanye = Kampanye::withCount([
            'sasaran',
            'sasaran as terkirim' => fn ($q) => $q->where('status', Sasaran::STATUS_TERKIRIM),
            'sasaran as gagal' => fn ($q) => $q->where('status', Sasaran::STATUS_GAGAL),
        ])->latest()->get();

        return Inertia::render('kampanye/index', ['kampanye' => $kampanye]);
    }

    public function create(): Response
    {
        return Inertia::render('kampanye/create', $this->pilihanForm());
    }

    /**
     * Pilihan yang dipakai form buat & sunting. Satu sumber, supaya keduanya
     * tidak pernah menampilkan daftar yang berbeda.
     *
     * @return array<string, mixed>
     */
    /**
     * Jenis pesan yang MESIN KIRIMNYA sudah paham.
     *
     * JANGAN menambah nilai di sini sebelum cabangnya ada di
     * KirimSatuPesanJob::kirimSesuaiJenis(). Kampanye menembak ribuan nomor
     * sekaligus: jenis yang belum ditangani akan terkirim sebagai teks
     * ringkasan ("[lokasi] -6.9,107.6") ke seluruh daftar, dan itu tidak bisa
     * ditarik kembali.
     */
    private const JENIS_DIDUKUNG = ['teks', 'media', 'stiker', 'lokasi', 'vcard', 'polling', 'tombol', 'daftar'];

    private function pilihanForm(): array
    {
        return [
            // Wizard hanya menampilkan tombol jenis yang ada di daftar ini, dan
            // bakunya di React cuma ['teks'] — lupa mengirim prop ini membuat
            // seluruh fitur non-teks tidak muncul sama sekali.
            'jenisDidukung' => self::JENIS_DIDUKUNG,

            'daftarKontak' => DaftarKontak::withCount([
                'kontak as siap_kirim' => fn ($q) => $q->siapKirim(),
                'kontak as belum_dicek' => fn ($q) => $q->where('status', Kontak::STATUS_BARU),
                'kontak as tanpa_cek' => fn ($q) => $q->where('status', Kontak::STATUS_TANPA_CEK),
            ])->latest()->get(),

            'devices' => WaDevice::query()->aktif()->orderBy('nama')->get()
                ->map(fn (WaDevice $d) => [
                    'id' => $d->id,
                    'nama' => $d->nama,
                    'label' => $d->label,
                    'status' => $d->status,
                    'kuota_efektif' => $d->kuotaEfektif(),
                    'terpakai_hari_ini' => $d->terpakaiHariIni(),
                    'warmup' => $d->statusWarmup(),
                ]),

            // Dipakai wizard untuk memperkirakan kapasitas. Dikirim dari sini
            // supaya rumusnya tidak menebak: perkiraan yang mengabaikan jam
            // kirim pernah melaporkan 600 pesan/hari untuk jendela yang cuma
            // muat 84.
            'modeKirim' => Pengaturan::modeKirim(),
            'jarakMinDetik' => (int) config('whatsapp.sebar_fasa.jarak_min_detik', 3),
        ];
    }

    /**
     * Aturan validasi form kampanye — dipakai buat DAN sunting.
     *
     * @return array<string, mixed>
     */
    private function aturanForm(Request $request): array
    {
        return $request->validate([
            'nama' => ['required', 'string', 'max:120'],
            'daftar_kontak_id' => ['required', Rule::exists('daftar_kontak', 'id')],
            'pesan' => ['required', 'string', 'max:4000'],
            // SOMETIMES, bukan required: pemanggil lama (dan seluruh tes yang
            // sudah ada) tidak mengirim field ini, dan store()/update()
            // memang membacanya dengan `?? 'teks'`.
            'jenis_pesan' => ['sometimes', Rule::in(self::JENIS_DIDUKUNG)],
            'pesan_media' => ['nullable', 'array'],
            'footer' => ['nullable', 'string', 'max:120'],
            'devices' => ['array'],
            'devices.*' => [Rule::exists('wa_devices', 'id')],
            'jam_mulai' => ['required', 'date_format:H:i'],
            'jam_selesai' => ['required', 'date_format:H:i', 'after:jam_mulai'],
            'jeda_min' => ['required', 'integer', 'min:2', 'max:3600'],
            'jeda_maks' => ['required', 'integer', 'min:2', 'max:3600', 'gte:jeda_min'],
            'kuota_harian' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'mulai_pada' => ['nullable', 'date'],
            'balasan' => ['array', 'max:10'],
            'balasan.*.isi' => ['required', 'string', 'max:4000'],
            'balasan.*.aktif' => ['boolean'],
        ], [
            'jam_selesai.after' => 'Jam selesai harus setelah jam mulai.',
            'jeda_maks.gte' => 'Jeda maksimal tidak boleh lebih kecil dari jeda minimal.',
        ]);
    }

    /**
     * Salin kontak jadi sasaran. Disalin SEKARANG, bukan dibaca ulang saat
     * kirim, supaya perubahan pada daftar kontak tidak mengubah kampanye yang
     * sudah berjalan.
     */
    private function salinSasaran(Kampanye $kampanye, $kontak): void
    {
        $kontak->chunk(500)->each(function ($potongan) use ($kampanye) {
            Sasaran::insertOrIgnore($potongan->map(fn (Kontak $k) => [
                'kampanye_id' => $kampanye->id,
                'kontak_id' => $k->id,
                'nama' => $k->nama,
                'nomor' => $k->nomor,
                'status' => Sasaran::STATUS_MENUNGGU,
                'created_at' => now(),
                'updated_at' => now(),
            ])->all());
        });
    }

    /**
     * Sunting kampanye yang masih DRAF.
     *
     * Dibatasi ke draf dengan sengaja. Begitu kampanye berjalan, sebagian orang
     * sudah menerima pesannya — mengubah isi pesan setelah itu membuat satu
     * daftar penerima menerima dua tawaran berbeda tanpa jejak mana yang mana,
     * dan mengubah daftar kontaknya akan membuang sasaran yang sudah terkirim.
     */
    public function edit(Kampanye $kampanye): Response
    {
        abort_unless($kampanye->status === Kampanye::STATUS_DRAFT, 403,
            'Kampanye yang sudah berjalan tidak bisa disunting. Hentikan dulu, lalu buat kampanye baru.');

        return Inertia::render('kampanye/create', [
            ...$this->pilihanForm(),
            'kampanye' => [
                'id' => $kampanye->id,
                'nama' => $kampanye->nama,
                'daftar_kontak_id' => $kampanye->daftar_kontak_id,
                'pesan' => $kampanye->pesan,
                // Tanpa dua baris ini, membuka draf berjenis polling menampilkan
                // form kosong — dan menyimpannya MENIMPA muatan yang sudah ada.
                'jenis_pesan' => $kampanye->jenis_pesan,
                'pesan_media' => $kampanye->pesan_media,
                'footer' => $kampanye->footer,
                'devices' => $kampanye->devices()->pluck('wa_devices.id'),
                'jam_mulai' => substr((string) $kampanye->jam_mulai, 0, 5),
                'jam_selesai' => substr((string) $kampanye->jam_selesai, 0, 5),
                'jeda_min' => $kampanye->jeda_min,
                'jeda_maks' => $kampanye->jeda_maks,
                'kuota_harian' => $kampanye->kuota_harian,
                'balasan' => $kampanye->balasanOtomatis()->orderBy('urutan')
                    ->get(['isi', 'aktif'])->map(fn ($b) => ['isi' => $b->isi, 'aktif' => (bool) $b->aktif]),
            ],
        ]);
    }

    public function update(Request $request, Kampanye $kampanye): RedirectResponse
    {
        abort_unless($kampanye->status === Kampanye::STATUS_DRAFT, 403,
            'Kampanye yang sudah berjalan tidak bisa disunting.');

        $data = $this->aturanForm($request);
        $daftar = DaftarKontak::findOrFail($data['daftar_kontak_id']);
        $gantiDaftar = $kampanye->daftar_kontak_id !== $daftar->id;

        $kontakValid = $gantiDaftar ? $daftar->kontak()->siapKirim()->get() : collect();

        if ($gantiDaftar && $kontakValid->isEmpty()) {
            return back()->withInput()->with('error',
                'Daftar itu belum punya nomor siap kirim. Jalankan "Cek ke WhatsApp" dulu, atau pilih "Pakai tanpa dicek" di halaman kontak.');
        }

        DB::transaction(function () use ($data, $kampanye, $kontakValid, $gantiDaftar) {
            $kampanye->update([
                'nama' => $data['nama'],
                'daftar_kontak_id' => $data['daftar_kontak_id'],
                'pesan' => $data['pesan'],
                'jenis_pesan' => $data['jenis_pesan'] ?? 'teks',
                'pesan_media' => $data['pesan_media'] ?? null,
                'footer' => $data['footer'] ?? null,
                'jam_mulai' => $data['jam_mulai'],
                'jam_selesai' => $data['jam_selesai'],
                'jeda_min' => $data['jeda_min'],
                'jeda_maks' => $data['jeda_maks'],
                'kuota_harian' => $data['kuota_harian'] ?? 0,
                'mulai_pada' => $data['mulai_pada'] ?? $kampanye->mulai_pada,
            ]);

            $kampanye->devices()->sync($data['devices'] ?? []);

            $kampanye->balasanOtomatis()->delete();

            foreach (array_values($data['balasan'] ?? []) as $i => $baris) {
                BalasanOtomatis::create([
                    'kampanye_id' => $kampanye->id,
                    'urutan' => $i + 1,
                    'isi' => $baris['isi'],
                    'aktif' => $baris['aktif'] ?? true,
                ]);
            }

            // Sasaran hanya dibangun ulang kalau daftar kontaknya BERGANTI.
            // Kalau daftarnya sama, membangun ulang percuma dan justru membuang
            // catatan yang sudah menempel di tiap sasaran.
            if ($gantiDaftar) {
                $kampanye->sasaran()->delete();
                $this->salinSasaran($kampanye, $kontakValid);
            }
        });

        return redirect()->route('kampanye.show', $kampanye)
            ->with('success', 'Perubahan disimpan.'.($gantiDaftar ? ' Daftar sasaran dibangun ulang.' : ''));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->aturanForm($request);

        $daftar = DaftarKontak::findOrFail($data['daftar_kontak_id']);

        // Nomor yang sudah terbukti aktif di WhatsApp, DITAMBAH nomor yang
        // sengaja dipakai tanpa dicek. Mengirim ke nomor tak terdaftar
        // menaikkan rasio kegagalan, dan rasio kegagalan tinggi itulah yang
        // membuat nomor pengirim dibatasi — karena itu yang belum dicek harus
        // ditandai SECARA SADAR di halaman kontak, bukan ikut serta diam-diam.
        $kontakValid = $daftar->kontak()->siapKirim()->get();

        if ($kontakValid->isEmpty()) {
            return back()->withInput()->with('error',
                'Daftar itu belum punya nomor siap kirim. Jalankan "Cek ke WhatsApp" dulu, atau pilih "Pakai tanpa dicek" di halaman kontak.');
        }

        $kampanye = DB::transaction(function () use ($data, $kontakValid, $request) {
            $kampanye = Kampanye::create([
                'nama' => $data['nama'],
                'daftar_kontak_id' => $data['daftar_kontak_id'],
                'pesan' => $data['pesan'],
                'jenis_pesan' => $data['jenis_pesan'] ?? 'teks',
                'pesan_media' => $data['pesan_media'] ?? null,
                'footer' => $data['footer'] ?? null,
                'jam_mulai' => $data['jam_mulai'],
                'jam_selesai' => $data['jam_selesai'],
                'jeda_min' => $data['jeda_min'],
                'jeda_maks' => $data['jeda_maks'],
                'kuota_harian' => $data['kuota_harian'] ?? 0,
                'mulai_pada' => $data['mulai_pada'] ?? now(),
                'status' => Kampanye::STATUS_DRAFT,
                'dibuat_oleh' => $request->user()?->id,
            ]);

            if (! empty($data['devices'])) {
                $kampanye->devices()->sync($data['devices']);
            }

            foreach (array_values($data['balasan'] ?? []) as $i => $baris) {
                BalasanOtomatis::create([
                    'kampanye_id' => $kampanye->id,
                    'urutan' => $i + 1,
                    'isi' => $baris['isi'],
                    'aktif' => $baris['aktif'] ?? true,
                ]);
            }

            $this->salinSasaran($kampanye, $kontakValid);

            return $kampanye;
        });

        return redirect()->route('kampanye.show', $kampanye)
            ->with('success', "Kampanye dibuat dengan {$kontakValid->count()} sasaran. Periksa dulu, lalu jalankan.");
    }

    public function show(Kampanye $kampanye): Response
    {
        // 'devices' SENGAJA tidak dimuat. Relasi ini dulu ikut ter-serialisasi ke
        // props Inertia lewat `'kampanye' => $kampanye` di bawah — seluruh kolom
        // wa_devices untuk setiap nomor kolam, terkirim ke peramban pada tiap
        // pembukaan halaman. Halaman React-nya sendiri tidak pernah membacanya
        // (nol rujukan `devices` di resources/js/pages/kampanye/show.tsx), jadi
        // payload itu murni beban — dan akan berubah jadi kebocoran begitu
        // wa_devices ditambahi kolom milik gerbang.
        //
        // nomorPengirim() di bawah TIDAK terpengaruh: ia memakai $this->devices()
        // (builder relasi, kueri sendiri), bukan koleksi hasil load().
        $kampanye->load('daftar');

        $ringkasan = [
            'total' => $kampanye->sasaran()->count(),
            'menunggu' => $kampanye->sasaran()->where('status', Sasaran::STATUS_MENUNGGU)->count(),
            'terkirim' => $kampanye->sasaran()->where('status', Sasaran::STATUS_TERKIRIM)->count(),
            'gagal' => $kampanye->sasaran()->where('status', Sasaran::STATUS_GAGAL)->count(),
        ];

        $nomorPengirim = $kampanye->nomorPengirim();

        return Inertia::render('kampanye/show', [
            'kampanye' => $kampanye,
            'ringkasan' => $ringkasan,
            'sasaran' => $kampanye->sasaran()->orderBy('id')->paginate(50),
            'nomorPengirim' => $nomorPengirim->map(fn (WaDevice $d) => [
                'id' => $d->id,
                'nama' => $d->nama,
                'kuota_efektif' => $d->kuotaEfektif(),
                'terpakai_hari_ini' => $d->terpakaiHariIni(),
            ]),
            'kapasitasHarian' => $kampanye->kapasitasHarian(),
            'perkiraanHari' => $kampanye->perkiraanHari(),
            'contohPesan' => PenyusunPesan::contohBeragam($kampanye->pesan, [
                'nama' => $kampanye->sasaran()->value('nama') ?: 'Budi',
                'nomor' => $kampanye->sasaran()->value('nomor') ?: '628123456789',
            ]),
            'jumlahVariasi' => PenyusunPesan::jumlahVariasi($kampanye->pesan),
            'balasanOtomatis' => $kampanye->balasanOtomatis()->get(),
            'jumlahMembalas' => $kampanye->sasaran()->where('langkah_balasan', '>', 0)->count(),
        ]);
    }

    /** Pratinjau pesan saat wizard diisi — dipanggil dari peramban. */
    public function pratinjau(Request $request)
    {
        $request->validate(['pesan' => ['required', 'string', 'max:4000']]);

        $template = $request->string('pesan')->toString();

        return response()->json([
            'pratinjau' => PenyusunPesan::pratinjau($template, ['nama' => 'Budi', 'nomor' => '628123456789']),
            'contoh' => PenyusunPesan::contohBeragam($template, ['nama' => 'Budi', 'nomor' => '628123456789']),
            'variasi' => PenyusunPesan::jumlahVariasi($template),
        ]);
    }

    /** Mulai atau lanjutkan pengiriman. */
    public function jalankan(Kampanye $kampanye): RedirectResponse
    {
        if ($kampanye->sasaran()->where('status', Sasaran::STATUS_MENUNGGU)->count() === 0) {
            return back()->with('error', 'Tidak ada sasaran yang menunggu.');
        }

        if ($kampanye->nomorPengirim()->isEmpty()) {
            return back()->with('error', 'Tidak ada nomor pengirim yang tersambung.');
        }

        $kampanye->update([
            'status' => Kampanye::STATUS_BERJALAN,
            'alasan_jeda' => null,
            // Penghitung gagal beruntun di-nol-kan supaya kampanye yang dijeda
            // circuit breaker tidak langsung berhenti lagi begitu dilanjutkan.
            'gagal_beruntun' => 0,
        ]);

        return back()->with('success', 'Kampanye berjalan. Pesan dikirim bertahap sesuai jeda dan jam kerja.');
    }

    public function jeda(Kampanye $kampanye): RedirectResponse
    {
        $kampanye->update(['status' => Kampanye::STATUS_JEDA, 'alasan_jeda' => 'Dijeda manual.']);

        return back()->with('success', 'Kampanye dijeda. Sasaran yang belum terkirim tetap tersimpan.');
    }

    public function hentikan(Kampanye $kampanye): RedirectResponse
    {
        $kampanye->update([
            'status' => Kampanye::STATUS_SELESAI,
            'selesai_pada' => now(),
            'alasan_jeda' => 'Dihentikan manual.',
        ]);

        return back()->with('success', 'Kampanye dihentikan.');
    }

    /**
     * Simpan seluruh skrip balasan bertingkat sekaligus.
     *
     * Disimpan sebagai satu kesatuan (bukan per baris) karena urutannya saling
     * bergantung: langkah 2 tidak ada artinya tanpa langkah 1.
     */
    public function simpanBalasan(Request $request, Kampanye $kampanye): RedirectResponse
    {
        $data = $request->validate([
            'balasan' => ['array', 'max:10'],
            'balasan.*.isi' => ['required', 'string', 'max:4000'],
            'balasan.*.aktif' => ['boolean'],
        ], [
            'balasan.*.isi.required' => 'Isi balasan tidak boleh kosong.',
        ]);

        $kampanye->balasanOtomatis()->delete();

        foreach (array_values($data['balasan'] ?? []) as $i => $baris) {
            BalasanOtomatis::create([
                'kampanye_id' => $kampanye->id,
                'urutan' => $i + 1,
                'isi' => $baris['isi'],
                'aktif' => $baris['aktif'] ?? true,
            ]);
        }

        return back()->with('success', 'Skrip balasan otomatis disimpan.');
    }

    public function destroy(Kampanye $kampanye): RedirectResponse
    {
        $nama = $kampanye->nama;
        $kampanye->delete();

        return redirect()->route('kampanye.index')->with('success', "Kampanye {$nama} dihapus.");
    }
}
