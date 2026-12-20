<?php

namespace App\Rules;

use App\Support\UrlGerbangAman;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * URL yang benar-benar akan diterima gerbang.
 *
 * Aturan `url` bawaan Laravel jauh lebih longgar daripada penjagaan di
 * MpwaClient: `ftp://`, `gopher://`, dan URL ber-unicode semuanya lolos di sana
 * lalu ditolak di hilir. Bedanya bukan soal rapi-rapian — penolakan di hilir
 * datang sebagai HTTP 500 (karena permintaannya sudah dianggap sah), DITAMBAH
 * satu baris `status = failed` di `wa_send_logs` atas nama nomor pengirim.
 *
 * Tabel itu adalah satu-satunya sumber untuk menjawab "kenapa API ini banyak
 * gagal", jadi mengotorinya dengan salah ketik pemanggil membuat pertanyaan itu
 * makin sulit dijawab justru seiring makin sering dipakai.
 *
 * Aturan ini memanggil penjagaan yang SAMA dengan yang dipakai saat kirim,
 * supaya tidak lahir dua daftar yang lambat laun berbeda — dan yang lebih ketat
 * di antaranya menolak bentuk yang sebenarnya didukung.
 */
class UrlGerbang implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            $fail('Kolom :attribute harus berupa tautan.');

            return;
        }

        if (! UrlGerbangAman::periksa($value)) {
            $fail(
                'Kolom :attribute harus tautan http atau https yang bisa diambil gerbang, '
                .'dan bukan alamat di jaringan dalam.'
            );
        }
    }
}
