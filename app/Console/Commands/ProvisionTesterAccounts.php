<?php

namespace App\Console\Commands;

use App\Services\TesterAccess;
use App\Services\TesterIdentityConflict;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Provisi akun penguji + lima akun peran sintetis (idempoten).
 * Kredensial penguji dibaca dari TESTER_EMAIL / TESTER_PASSWORD (Coolify), tidak pernah dicetak.
 *
 * Urutan sengaja: (1) validasi masukan, (2) periksa benturan identitas SELURUH akun yang diperlukan,
 * (3) baru menulis, di dalam satu transaksi. Bila ada yang bentrok, tidak ada akun yang diubah atau dibuat.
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

        // 1. Validasi masukan (tanpa menulis)
        $email = trim((string) config('tester.email'));
        $password = (string) config('tester.password');
        $personasOnly = (bool) $this->option('personas-only');
        $withTester = false;

        if (! $personasOnly) {
            // Tepat satu terisi = konfigurasi setengah jadi: hentikan sebelum ada penulisan.
            if (($email === '') !== ($password === '')) {
                $missing = $email === '' ? 'TESTER_EMAIL' : 'TESTER_PASSWORD';
                $this->error("{$missing} belum diisi padahal pasangannya terisi. Isi keduanya, atau kosongkan keduanya, atau gunakan --personas-only. Tidak ada akun yang diubah.");

                return self::FAILURE;
            }
            $withTester = $email !== '';
            if (! $withTester) {
                $this->warn('TESTER_EMAIL/TESTER_PASSWORD belum diisi: akun penguji tidak dibuat (hanya akun peran).');
            }
        }
        if ($withTester && (! filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 12)) {
            $this->error('TESTER_EMAIL harus berupa email valid dan TESTER_PASSWORD minimal 12 karakter. Tidak ada akun yang diubah.');

            return self::FAILURE;
        }

        // 2. Benturan identitas untuk SEMUA akun yang diperlukan, sebelum perubahan apa pun
        $conflicts = $access->identityConflicts($withTester ? $email : null);
        if ($conflicts !== []) {
            $this->error('Provisioning DIHENTIKAN: ada benturan identitas. Tidak ada akun yang diubah atau dibuat.');
            foreach ($conflicts as $c) {
                $this->line(" - {$c}");
            }

            return self::FAILURE;
        }

        // 3. Tulis dalam satu transaksi (semua atau tidak sama sekali)
        try {
            $created = DB::transaction(function () use ($access, $withTester, $email, $password) {
                $lines = [];
                foreach (array_keys($access->personas()) as $key) {
                    $p = $access->ensurePersona($key);
                    $lines[] = "Akun peran '{$key}' siap (id {$p->id}, role {$p->role}, tidak bisa login dengan kata sandi).";
                }
                $tester = null;
                if ($withTester) {
                    $tester = $access->provisionTester($email, $password, (string) config('tester.name'));
                }

                return ['lines' => $lines, 'tester' => $tester];
            });
        } catch (TesterIdentityConflict $e) {
            $this->error('Provisioning DIBATALKAN (transaksi di-rollback): '.$e->getMessage());

            return self::FAILURE;
        }

        foreach ($created['lines'] as $line) {
            $this->line($line);
        }
        if ($created['tester'] !== null) {
            $this->info(($created['tester']['created'] ? 'Akun penguji dibuat' : 'Akun penguji diperbarui').' (id '.$created['tester']['user']->id.'). Kredensial tidak dicetak.');
        }

        return self::SUCCESS;
    }
}
