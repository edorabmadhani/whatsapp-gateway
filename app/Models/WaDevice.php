<?php

namespace App\Models;

use App\Enums\Aksi;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WaDevice extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_CONNECTED = 'connected';

    public const STATUS_DISCONNECTED = 'disconnected';

    public const STATUS_BANNED = 'banned';

    protected $fillable = [
        'nama',
        'label',
        'nomor',
        'nama_profil',
        'avatar',
        'status',
        'aktif',
        'kuota_harian',
        'warmup_mulai',
        'terakhir_kirim_at',
        'kirim_berikutnya_pada',
        'giliran_mulai_pada',
        'terakhir_terhubung_at',
        'meta',
        'dibuat_oleh',
        // Multi-nomor (2026-12-11): peran komunitas|prospek|pribadi,
        // persona device, kill switch otomasi per nomor, cap Richard/jam.
        'peran',
        'persona',
        'enabled',
        'batas_richard_per_jam',
    ];

    protected function casts(): array
    {
        return [
            'aktif' => 'boolean',
            'kuota_harian' => 'integer',
            'warmup_mulai' => 'date',
            'terakhir_kirim_at' => 'datetime',
            'kirim_berikutnya_pada' => 'datetime',
            'giliran_mulai_pada' => 'datetime',
            'terakhir_terhubung_at' => 'datetime',
            'meta' => 'array',
            'enabled' => 'boolean',
            'batas_richard_per_jam' => 'integer',
        ];
    }

    public function penambah(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dibuat_oleh');
    }

    /**
     * Menyaring daftar saja tidak menutup apa pun — ID-nya masih bisa ditembak
     * langsung (`PUT /nomor/8`). Penjagaannya dipasang di sini, di titik tempat
     * `{device}` diterjemahkan menjadi model, supaya SETIAP rute yang mengikat
     * WaDevice ikut terjaga tanpa perlu diingat satu per satu — termasuk rute
     * yang belum ditulis.
     *
     * Sengaja 404, bukan 403: 403 mengakui nomor itu ada dan cuma bukan miliknya,
     * sedangkan 404 tidak membocorkan apa pun.
     */
    public function resolveRouteBinding($value, $field = null)
    {
        $q = $this->newQuery()->where($field ?? $this->getRouteKeyName(), $value);

        if ($pengguna = request()->user()) {
            $q->terlihatOleh($pengguna);
        }

        return $q->firstOrFail();
    }

    /**
     * Batasi ke nomor yang boleh DILIHAT pengguna ini.
     *
     * Peran dengan izin NOMOR_SEMUA (Pemilik, Admin) melihat semuanya — mereka
     * memang perlu seluruh kolam nomor untuk menjalankan kampanye. Selebihnya
     * hanya melihat yang ia tautkan sendiri.
     *
     * Nomor lama yang `dibuat_oleh`-nya kosong ikut tersembunyi dari Penaut.
     * Itu disengaja: kalau nomor tanpa pemilik dianggap "milik semua orang",
     * pemisahannya bocor untuk setiap nomor yang ada sebelum kolom ini lahir.
     */
    public function scopeTerlihatOleh(Builder $q, User $pengguna): Builder
    {
        if ($pengguna->bolehAksi(Aksi::NOMOR_SEMUA)) {
            return $q;
        }

        return $q->where('dibuat_oleh', $pengguna->id);
    }

    public function sendLogs(): HasMany
    {
        return $this->hasMany(WaSendLog::class);
    }

    /** Sel registry: grup yang diikuti device ini. */
    public function deviceGroups(): HasMany
    {
        return $this->hasMany(DeviceGroup::class, 'device_id');
    }

    public function groupCapabilities(): HasMany
    {
        return $this->hasMany(GroupCapability::class, 'device_id');
    }

    public function richardConfigs(): HasMany
    {
        return $this->hasMany(RichardConfig::class, 'device_id');
    }

    public function jadwalLaporan(): HasMany
    {
        return $this->hasMany(JadwalLaporan::class, 'device_id');
    }

    public function groupMembers(): HasMany
    {
        return $this->hasMany(GroupMember::class, 'device_id');
    }

    public function logModerasi(): HasMany
    {
        return $this->hasMany(LogModerasi::class, 'device_id');
    }

    /** Device prospek = nomor untuk grup pihak ketiga; otomasi ekstra hati-hati. */
    public function prospek(): bool
    {
        return ($this->peran ?? 'komunitas') === 'prospek';
    }

    public function scopeAktif(Builder $query): Builder
    {
        return $query->where('aktif', true);
    }

    public function scopeTerhubung(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_CONNECTED);
    }

    public function terhubung(): bool
    {
        return $this->status === self::STATUS_CONNECTED;
    }

    /**
     * Batas kirim harian yang BERLAKU untuk nomor ini.
     *
     * Warmup menang atas kuota manual: selama nomor masih dalam masa pemanasan,
     * angka manual diabaikan supaya tidak ada jalan pintas yang bikin nomor
     * baru kena flag.
     */
    public function kuotaEfektif(): int
    {
        $manual = (int) $this->kuota_harian;

        if (! $this->warmup_mulai) {
            return $manual;
        }

        // Plafon dari pemanasan: batas hari ini selama masa pemanasan, dan
        // target penuh sesudahnya (statusWarmup sudah menghitung keduanya).
        $plafon = $this->statusWarmup()['batas'];

        // Kuota manual hanya boleh MENEKAN plafon itu, tidak pernah menaikkan.
        //
        // Dulu di sini cuma dicek `warmup_mulai` terisi atau tidak, dan kolom
        // itu tidak pernah dibersihkan otomatis — jadi nomor yang sudah lama
        // selesai dipanaskan SELAMANYA memakai plafon dan mengabaikan kuota
        // manual, sehingga rem darurat (menurunkan kuota satu nomor yang
        // mencurigakan) diam-diam tidak berpengaruh.
        //
        // Tapi kuota manual 0 berarti "tanpa batas", dan itu TIDAK boleh
        // membatalkan plafon pemanasan — nomor yang baru selesai dipanaskan
        // justru paling rawan kalau tiba-tiba dibiarkan tanpa batas.
        return $manual > 0 ? min($plafon, $manual) : $plafon;
    }

    /**
     * @return array{aktif: bool, hari: int, batas: int, target: int}
     */
    public function statusWarmup(): array
    {
        // Dibaca dari Pengaturan (bisa diubah pengguna), yang jatuh balik ke
        // config kalau belum pernah disetel — jadi perilaku lama tetap sama
        // sampai ada yang benar-benar mengubahnya di halaman Pengaturan.
        $target = Pengaturan::warmupTarget();

        if (! $this->warmup_mulai) {
            return ['aktif' => false, 'hari' => 0, 'batas' => $target, 'target' => $target];
        }

        // Hari ke-1 = tanggal mulai. startOfDay supaya jam tidak mempengaruhi.
        $hari = (int) $this->warmup_mulai->copy()->startOfDay()->diffInDays(now()->startOfDay()) + 1;
        $hari = max(1, $hari);

        $jadwal = array_values((array) config('whatsapp.warmup.jadwal', []));

        return [
            'aktif' => $hari <= count($jadwal),
            'hari' => $hari,
            'batas' => self::batasWarmup($hari, $target),
            'target' => $target,
        ];
    }

    /**
     * Batas harian pada hari ke-N pemanasan, diskalakan ke target.
     *
     * Jadwal di config adalah BENTUK tanjakan (5, 5, 10, 10, … 50), bukan angka
     * mati. Puncaknya diperlakukan sebagai 100% lalu diskalakan ke target yang
     * dipilih pengguna — sehingga "batas penuh setelah pemanasan" benar-benar
     * bermakna apa adanya.
     *
     * Dulu di sini `min($jadwal, $target)`, dan itu KELIRU: target hanya bisa
     * MENURUNKAN, tak pernah menaikkan. Pengguna yang menyetel 1000 tetap
     * mentok di 50 tanpa penjelasan apa pun — angka yang ia ketik seolah tidak
     * berpengaruh sama sekali.
     */
    public static function batasWarmup(int $hari, int $target): int
    {
        $jadwal = array_values((array) config('whatsapp.warmup.jadwal', []));

        if ($jadwal === []) {
            return $target;
        }

        // Hari DIJEPIT minimal 1. Tanpa ini, hari 0 atau negatif menghasilkan
        // indeks -1 yang tidak ada di jadwal, lalu jatuh ke `?? end($jadwal)` =
        // BATAS PENUH — persis kebalikan dari yang benar. Nomor yang
        // `warmup_mulai`-nya bertanggal masa depan (salah setel, atau
        // pergeseran tanggal) akan langsung boleh mengirim volume penuh alih-
        // alih dipanaskan pelan.
        $hari = max(1, $hari);

        $nilai = (int) ($jadwal[$hari - 1] ?? end($jadwal));
        $puncak = max(1, max(array_map('intval', $jadwal)));

        // Minimal 1: pembulatan ke bawah pada target kecil jangan sampai
        // menghasilkan nol, karena nol berarti "tanpa batas".
        return max(1, (int) round($nilai * $target / $puncak));
    }

    public function mulaiWarmup(?\DateTimeInterface $pada = null): void
    {
        $this->update(['warmup_mulai' => ($pada ?? now())->format('Y-m-d')]);
    }

    public function hentikanWarmup(): void
    {
        $this->update(['warmup_mulai' => null]);
    }

    /**
     * Jumlah kirim SUKSES hari ini. Dihitung dari log, bukan dari kolom
     * penghitung — lihat alasannya di migrasi wa_send_logs.
     */
    public function terpakaiHariIni(?CarbonInterface $saat = null): int
    {
        $tanggal = ($saat ?? now())->toDateString();

        return $this->sendLogs()
            ->whereDate('dikirim_at', $tanggal)
            ->where('status', 'sent')
            ->count();
    }

    /**
     * Jumlah kirim SUKSES sejak giliran nomor ini dimulai (mode bergiliran).
     *
     * Berbeda dari `terpakaiHariIni()`, yang menghitung sepanjang hari. Jatah
     * giliran harus dihitung PER GILIRAN — kalau dihitung harian, nomor yang
     * sudah sekali bertugas tidak pernah bisa kebagian giliran kedua di hari
     * yang sama dan kampanye berhenti sendiri tanpa pesan apa pun.
     */
    public function terpakaiGiliranIni(): int
    {
        if (! $this->giliran_mulai_pada) {
            return 0;
        }

        return $this->sendLogs()
            ->where('dikirim_at', '>=', $this->giliran_mulai_pada)
            ->where('status', 'sent')
            ->count();
    }

    /**
     * Sisa jatah GILIRAN ini; `null` berarti tidak dibatasi jatah giliran.
     *
     * Ditaruh di model, bukan di penjadwal, karena jalur CADANGAN
     * (PemilihNomor) juga harus menghormatinya. Sebelumnya cadangan hanya
     * memeriksa kuota HARIAN, jadi nomor yang jatah gilirannya sudah habis
     * tetap bisa dipakai lewat jalur itu dan mengirim melebihi jatahnya —
     * diam-diam, karena penjadwal mengira giliran itu sudah selesai.
     */
    public function sisaGiliran(): ?int
    {
        $jatah = Pengaturan::jatahGiliran();

        if ($jatah === null) {
            // "Sampai kuota harian habis": tidak ada pembatas giliran
            // tersendiri, kecuali untuk nomor TANPA BATAS harian yang tetap
            // butuh langit-langit supaya gilirannya bisa berakhir.
            if ($this->kuotaEfektif() > 0) {
                return null;
            }

            $jatah = (int) config('whatsapp.bergiliran.jatah_bila_tanpa_batas', 50);

            if ($jatah <= 0) {
                return null;
            }
        }

        return max(0, $jatah - $this->terpakaiGiliranIni());
    }

    /**
     * Masih boleh kirim? Kuota 0 berarti tanpa batas.
     */
    public function masihAdaKuota(?CarbonInterface $saat = null): bool
    {
        $kuota = $this->kuotaEfektif();

        return $kuota === 0 || $this->terpakaiHariIni($saat) < $kuota;
    }
}
