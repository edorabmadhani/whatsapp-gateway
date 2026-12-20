<?php

namespace Database\Factories;

use App\Enums\Peran;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),

            // Bawaannya Pemilik supaya uji fitur yang ditulis sebelum ada sistem
            // peran tetap menguji hal yang sama seperti dulu (waktu itu setiap
            // akun memang bisa membuka semua menu). Uji yang memang menyoal
            // peran WAJIB memakai state di bawah, jangan mengandalkan bawaan ini.
            'peran' => Peran::PEMILIK,
        ];
    }

    public function pemilik(): static
    {
        return $this->state(['peran' => Peran::PEMILIK]);
    }

    public function admin(): static
    {
        return $this->state(['peran' => Peran::ADMIN]);
    }

    public function operator(): static
    {
        return $this->state(['peran' => Peran::OPERATOR]);
    }

    public function agen(): static
    {
        return $this->state(['peran' => Peran::AGEN]);
    }

    public function penaut(): static
    {
        return $this->state(['peran' => Peran::PENAUT]);
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }
}
