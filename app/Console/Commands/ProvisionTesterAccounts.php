<?php

namespace App\Console\Commands;

use App\Services\TesterAccess;
use Illuminate\Console\Command;

/**
 * Provisi akun penguji + lima akun peran sintetis (idempoten).
 * Kredensial penguji dibaca dari TESTER_EMAIL / TESTER_PASSWORD (Coolify), tidak pernah dicetak.
 */
class ProvisionTesterAccounts extends Command
{
    protected $signature = 'lms:tester-provision
        {--personas-only : Hanya siapkan lima akun peran, tanpa akun penguji}';

    protected $description = 'Siapkan akun penguji staging dan akun peran sintetis (Admin, Peserta ASN, Trainer, Admin OPD, Pimpinan)';

    public function handle(TesterAccess $access): int
    {
        if (! $access->schemaReady()) {
            $this->error('Kolom users.tester_kind belum ada. Jalankan php artisan migrate --force lebih dulu.');

            return self::FAILURE;
        }
        if (! $access->enabled()) {
            $this->line('Fitur ganti peran penguji tidak aktif (TESTER_ROLE_SWITCH). Tidak ada akun dibuat.');

            return self::SUCCESS;
        }

        foreach (array_keys($access->personas()) as $key) {
            $p = $access->ensurePersona($key);
            $this->line("Akun peran '{$key}' siap (id {$p->id}, role {$p->role}, tidak bisa login dengan kata sandi).");
        }

        if ($this->option('personas-only')) {
            return self::SUCCESS;
        }

        $email = (string) config('tester.email');
        $password = (string) config('tester.password');
        if ($email === '' || $password === '') {
            $this->warn('TESTER_EMAIL/TESTER_PASSWORD belum diisi: akun penguji tidak dibuat (hanya akun peran).');

            return self::SUCCESS;
        }
        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 12) {
            $this->error('TESTER_EMAIL harus berupa email valid dan TESTER_PASSWORD minimal 12 karakter.');

            return self::FAILURE;
        }

        try {
            $r = $access->provisionTester($email, $password, (string) config('tester.name'));
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info(($r['created'] ? 'Akun penguji dibuat' : 'Akun penguji diperbarui').' (id '.$r['user']->id.'). Kredensial tidak dicetak.');

        return self::SUCCESS;
    }
}
