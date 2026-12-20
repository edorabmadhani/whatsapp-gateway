<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tiga kolom `users` yang dokumen keputusan bagian 4 wajibkan ikut dari MPWA.
 *
 * Dari 23 kolom `users` milik MPWA, hanya tiga yang lolos setelah keputusan #2
 * (billing dibuang) dan #8 (2FA dibuang). Digabung jadi SATU migrasi karena satu
 * `ALTER TABLE` jauh lebih murah daripada tiga.
 *
 * `timezone`
 *   Zona waktu per pengguna. Hari ini seluruh instalasi memakai satu zona lewat
 *   APP_TIMEZONE, dan itu cukup — tapi kolomnya disiapkan karena jam kirim
 *   kampanye adalah JAM DINDING: begitu ada pengguna di zona berbeda, "kirim
 *   09:00-17:00" berarti dua hal yang berbeda bagi dua orang, dan hari ini
 *   tidak ada tempat menyimpan perbedaan itu.
 *
 *   Bakunya mengikuti APP_TIMEZONE supaya baris lama tidak berubah artinya.
 *
 * `status`
 *   Satu-satunya cara mencabut akses hari ini adalah MENGHAPUS baris user — dan
 *   `users` dirujuk `wa_devices.dibuat_oleh` serta `kampanye.dibuat_oleh`, jadi
 *   menghapus akun ikut menyeret atribusi kepemilikan data.
 *
 *   `Peran` tidak bisa menggantikannya: kelima perannya adalah tingkat AKSES,
 *   bukan keadaan aktif/nonaktif. Menambah peran "dinonaktifkan" akan mencampur
 *   dua sumbu yang berbeda di satu enum — persis kesalahan yang dihindari saat
 *   `Aksi` dipisahkan dari `Area`.
 *
 * `api_key`
 *   Prasyarat keputusan #7 (API publik). Ditambahkan sekarang karena murah dan
 *   karena tanpa tempat menyimpannya, keputusan itu tidak bisa dimulai sama
 *   sekali. Nullable dan unik: nol pengguna punya kunci sampai ada yang
 *   menerbitkannya.
 *
 *   PENTING: kolom ini WAJIB masuk `$hidden` di model User — ia kunci rahasia,
 *   dan `users` ikut terserialisasi ke props Inertia di halaman Pengguna.
 *
 * Aditif murni. Tidak ada nilai yang ditimpa, tidak ada baris yang dibaca ulang.
 */
return new class extends Migration
{
    public function up(): void
    {
        $zona = (string) config('app.timezone', 'UTC');

        Schema::table('users', function (Blueprint $table) use ($zona) {
            $table->string('timezone', 64)->default($zona)->after('peran');
            $table->string('status', 16)->default('aktif')->after('timezone');
            $table->string('api_key', 64)->nullable()->unique()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['api_key']);
            $table->dropColumn(['timezone', 'status', 'api_key']);
        });
    }
};
