<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\Aksi;
use App\Enums\Area;
use App\Enums\Peran;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'google_id',
        'avatar',
    ];

    /**
     * `peran` sengaja TIDAK ada di $fillable.
     *
     * Kalau ikut mass-assignment, satu `User::create($request->all())` atau
     * `$user->update($data)` yang lolos di kemudian hari langsung jadi celah
     * naik pangkat sendiri. Peran hanya boleh disetel lewat setPeran().
     */

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        // Kunci API adalah RAHASIA, dan `users` ikut terserialisasi ke props
        // Inertia di halaman Pengguna. Tanpa baris ini, kunci setiap pengguna
        // terkirim ke peramban siapa pun yang boleh membuka halaman itu.
        'api_key',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'peran' => Peran::class,
        ];
    }

    /** Apakah pengguna ini boleh membuka area tersebut. */
    public function boleh(Area $area): bool
    {
        return $this->peran->boleh($area);
    }

    /** Apakah pengguna ini boleh melakukan aksi berbahaya tersebut. */
    public function bolehAksi(Aksi $aksi): bool
    {
        return $this->peran->bolehAksi($aksi);
    }

    /**
     * Halaman pertama setelah login.
     *
     * Tidak selalu Dashboard: peran Penaut sengaja tidak punya Dashboard, jadi
     * mengarahkannya ke sana berarti ia mendarat di halaman 403 tiap kali
     * masuk. Selalu area pertama yang memang boleh ia buka.
     */
    public function berandaUrl(): string
    {
        return ($this->peran->area()[0] ?? Area::DASHBOARD)->url();
    }

    public function adalahPemilik(): bool
    {
        return $this->peran === Peran::PEMILIK;
    }

    /**
     * Satu-satunya jalan mengubah peran (lihat catatan di $fillable).
     */
    public function setPeran(Peran $peran): void
    {
        $this->forceFill(['peran' => $peran])->save();
    }

    /**
     * Area yang boleh dibuka, siap dikirim ke antarmuka sebagai menu.
     *
     * Sidebar membacanya dari sini, BUKAN dari daftar yang ditulis ulang di
     * React — supaya menu tak pernah menampilkan sesuatu yang rutenya ditolak.
     *
     * @return list<array{kunci: string, judul: string, url: string, ikon: string}>
     */
    public function menu(): array
    {
        return array_map(fn (Area $a) => [
            'kunci' => $a->value,
            'judul' => $a->judul(),
            'url' => $a->url(),
            'ikon' => $a->ikon(),
        ], $this->peran->area());
    }
}
