<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\AdminBootstrapService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

/**
 * Membuat akun Administrator reguler pertama secara interaktif dari terminal.
 *
 * Tidak menerima sandi lewat argumen baris perintah, tidak mencetak sandi ke terminal/log,
 * dan penguncian database baru diambil setelah seluruh input interaktif selesai.
 */
class BootstrapFirstAdmin extends Command
{
    protected $signature = 'lms:admin-bootstrap';

    protected $description = 'Buat satu akun Administrator reguler aktif pertama secara interaktif (untuk login UAT/awal)';

    public function handle(AdminBootstrapService $bootstrap): int
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'tester_kind')) {
            $this->error('Skema users.tester_kind belum siap. Jalankan php artisan migrate --force terlebih dahulu.');

            return self::FAILURE;
        }

        if (User::activeRegularAdmins()->exists()) {
            $this->error('Bootstrap dihentikan: sudah ada Administrator reguler aktif. Tidak ada akun yang dibuat atau diubah.');

            return self::FAILURE;
        }

        $name = trim(strip_tags((string) $this->ask('Nama lengkap Administrator')));
        $email = strtolower(trim((string) $this->ask('Email Administrator')));
        $password = (string) $this->secret('Kata sandi Administrator (minimal 12 karakter)');
        $passwordConfirmation = (string) $this->secret('Konfirmasi kata sandi Administrator');

        $validator = Validator::make([
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $passwordConfirmation,
        ], [
            'name' => ['required', 'string', 'min:2', 'max:150'],
            'email' => ['required', 'string', 'email:rfc', 'max:255'],
            'password' => ['required', 'string', Password::min(12), 'confirmed'],
        ], [
            'name.required' => 'Nama Administrator wajib diisi.',
            'name.min' => 'Nama Administrator minimal 2 karakter.',
            'name.max' => 'Nama Administrator maksimal 150 karakter.',
            'email.required' => 'Email Administrator wajib diisi.',
            'email.email' => 'Format email tidak valid.',
            'password.required' => 'Kata sandi wajib diisi.',
            'password.min' => 'Kata sandi minimal 12 karakter.',
            'password.confirmed' => 'Konfirmasi kata sandi tidak cocok.',
        ]);

        if ($validator->fails() || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }
            if (! $validator->errors()->has('email') && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $this->error('Format email tidak valid.');
            }
            $this->line('Tidak ada akun yang dibuat atau diubah.');

            return self::FAILURE;
        }

        // Penguncian baru diambil di sini setelah input interaktif selesai.
        $result = $bootstrap->createFirstAdmin($name, $email, $password);

        if (! ($result['ok'] ?? false)) {
            $this->error((string) ($result['error'] ?? 'Bootstrap gagal. Tidak ada akun yang diubah.'));

            return self::FAILURE;
        }

        /** @var User $admin */
        $admin = $result['user'];
        $this->info("Administrator reguler berhasil dibuat (id {$admin->id}, email {$admin->email}, role {$admin->role}). Kata sandi di-hash dan tidak dicetak.");

        return self::SUCCESS;
    }
}
