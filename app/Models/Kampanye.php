<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Kampanye extends Model
{
    protected $table = 'kampanye';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_BERJALAN = 'berjalan';

    public const STATUS_JEDA = 'jeda';

    public const STATUS_SELESAI = 'selesai';

    public const STATUS_GAGAL = 'gagal';

    protected $fillable = [
        'nama', 'daftar_kontak_id', 'pesan', 'jenis_pesan', 'pesan_media', 'footer',
        'jam_mulai', 'jam_selesai', 'jeda_min', 'jeda_maks',
        'kuota_harian', 'mulai_pada', 'status', 'gagal_beruntun', 'alasan_jeda', 'selesai_pada', 'dibuat_oleh',
    ];

    protected function casts(): array
    {
        return [
            'mulai_pada' => 'datetime',
            'selesai_pada' => 'datetime',
            'jeda_min' => 'integer',
            'jeda_maks' => 'integer',
            'kuota_harian' => 'integer',
            // Muatan khusus jenis pesan non-teks: URL media, koordinat, pilihan
            // polling, susunan tombol/daftar. NULL untuk jenis 'teks'.
            'pesan_media' => 'array',
        ];
    }

    public function daftar(): BelongsTo
    {
        return $this->belongsTo(DaftarKontak::class, 'daftar_kontak_id');
    }

    public function sasaran(): HasMany
    {
        return $this->hasMany(Sasaran::class, 'kampanye_id');
    }

    public function balasanOtomatis(): HasMany
    {
        return $this->hasMany(BalasanOtomatis::class, 'kampanye_id')->orderBy('urutan');
    }

    public function devices(): BelongsToMany
    {
        return $this->belongsToMany(WaDevice::class, 'kampanye_wa_device', 'kampanye_id', 'wa_device_id');
    }

    /**
     * Nomor yang benar-benar dipakai kampanye ini.
     *
     * Kalau tidak ada yang dipilih khusus, semua nomor aktif & tersambung
     * dipakai — supaya kampanye tidak diam-diam berhenti hanya karena
     * pemilihannya lupa diisi.
     */
    public function nomorPengirim()
    {
        $dipilih = $this->devices()->pluck('wa_devices.id');

        $q = WaDevice::query()->aktif()->terhubung();

        return $dipilih->isEmpty() ? $q->get() : $q->whereIn('id', $dipilih)->get();
    }

    /**
     * Kapasitas kirim per hari — kuota nomor DAN jam kirim yang tersedia.
     *
     * Dulu ini cuma menjumlahkan kuota semua nomor, dan angkanya bisa jauh
     * meleset. Contoh nyata: 6 nomor x kuota 100 dilaporkan 600 pesan/hari,
     * padahal jam kirimnya cuma 16:25–17:00 (35 menit) dengan jeda ~25 detik —
     * di mode bergiliran yang benar-benar muat cuma ~84. Pengguna memakai angka
     * ini untuk memperkirakan berapa hari kampanyenya selesai, jadi salah 7x
     * bukan hal sepele.
     */
    public function kapasitasHarian(): int
    {
        $total = $this->nomorPengirim()->sum(fn (WaDevice $d) => $d->kuotaEfektif());

        if ($this->kuota_harian > 0) {
            $total = min($total ?: PHP_INT_MAX, $this->kuota_harian);
        }

        $muat = $this->kapasitasJendela();

        if ($muat === null) {
            return $total;
        }

        return $total > 0 ? min($total, $muat) : $muat;
    }

    /**
     * Berapa pesan yang MUAT dalam jam kirim sehari, mengingat jeda dan modenya.
     *
     * `null` kalau jam kirimnya tidak disetel (berarti tidak ada pembatas ini).
     */
    public function kapasitasJendela(): ?int
    {
        if (! $this->jam_mulai || ! $this->jam_selesai) {
            return null;
        }

        $mulai = CarbonImmutable::parse($this->jam_mulai);
        $selesai = CarbonImmutable::parse($this->jam_selesai);

        // Jendela yang melewati tengah malam dihitung menyambung ke hari berikutnya.
        if ($selesai->lessThanOrEqualTo($mulai)) {
            $selesai = $selesai->addDay();
        }

        // `abs`, karena Carbon 3 mengembalikan selisih BERTANDA. Tanpa itu
        // hasilnya negatif, dianggap jendela tidak sah, dan seluruh pembatas ini
        // dilewati diam-diam — persis bug yang mau ditutup.
        $detik = (int) abs($mulai->diffInSeconds($selesai));

        if ($detik <= 0) {
            return null;
        }

        $jedaRata = max(1, ((int) $this->jeda_min + (int) $this->jeda_maks) / 2);
        $jumlahNomor = max(1, $this->nomorPengirim()->count());

        if (Pengaturan::bergiliran()) {
            // Satu nomor saja yang bekerja, jadi jarak antar pesan = jedanya.
            $jarak = $jedaRata;
        } else {
            // Semua nomor berbarengan, tapi armada tetap direm `jarak_min_detik`
            // supaya tidak ada dua nomor menembak berdekatan.
            $jarak = max($jedaRata / $jumlahNomor, (int) config('whatsapp.sebar_fasa.jarak_min_detik', 3));
        }

        return max(0, (int) floor($detik / $jarak));
    }

    /** Perkiraan berapa hari kampanye ini selesai dengan kapasitas sekarang. */
    public function perkiraanHari(): ?int
    {
        $kapasitas = $this->kapasitasHarian();

        if ($kapasitas <= 0) {
            return null;
        }

        return (int) ceil($this->sasaran()->where('status', Sasaran::STATUS_MENUNGGU)->count() / $kapasitas);
    }
}
