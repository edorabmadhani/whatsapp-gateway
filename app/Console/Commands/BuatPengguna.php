<?php

namespace App\Console\Commands;

use App\Enums\Peran;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\Password;

/**
 * Pendaftaran mandiri sengaja dimatikan, jadi akun dibuat lewat perintah ini.
 * Login Google memakai email yang sama — akun harus ada lebih dulu, kalau tidak
 * Google-nya ditolak.
 */
class BuatPengguna extends Command
{
    protected $signature = 'wa:user
                            {email : Alamat email (dipakai untuk login password maupun Google)}
                            {--nama= : Nama tampilan}
                            {--sandi= : Kata sandi; kosongkan untuk hanya login Google}
                            {--peran= : pemilik|admin|operator|agen. Default: pemilik bila belum ada akun sama sekali, selain itu agen}';

    protected $description = 'Buat akun pengguna baru (pendaftaran mandiri dimatikan)';

    public function handle(): int
    {
        $email = $this->argument('email');
        $nama = $this->option('nama') ?: strstr($email, '@', true);
        $sandi = $this->option('sandi');

        // Akun pertama harus Pemilik — kalau tidak, tak ada seorang pun yang
        // bisa mengelola akun dan sistem langsung buntu. Selebihnya default ke
        // peran paling terbatas: menaikkan peran lewat UI itu mudah, sedangkan
        // akun yang diam-diam berkuasa penuh tidak akan pernah disadari.
        $baku = User::count() === 0 ? Peran::PEMILIK : Peran::AGEN;
        $peran = $this->option('peran') ?: $baku->value;

        $validator = Validator::make(
            ['email' => $email, 'sandi' => $sandi, 'peran' => $peran],
            [
                'email' => ['required', 'email', 'unique:users,email'],
                'sandi' => ['nullable', Password::min(8)],
                'peran' => ['required', new Enum(Peran::class)],
            ]
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $pesan) {
                $this->error($pesan);
            }

            return self::FAILURE;
        }

        $dipilih = Peran::from($peran);

        $user = User::create([
            'name' => $nama,
            'email' => $email,
            'password' => $sandi ? Hash::make($sandi) : null,
            'email_verified_at' => now(),
        ]);

        $user->setPeran($dipilih);

        $this->info("Akun dibuat: {$user->email} (id {$user->id}) — peran {$dipilih->label()}");
        $this->line('Bisa membuka: '.implode(', ', array_map(fn ($a) => $a->judul(), $dipilih->area())));

        if (! $sandi) {
            $this->line('Tanpa kata sandi — akun ini hanya bisa masuk lewat Google.');
        }

        return self::SUCCESS;
    }
}
