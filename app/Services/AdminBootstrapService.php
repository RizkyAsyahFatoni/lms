<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\User;
use App\Support\DatabaseLock;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

/**
 * Layanan pembuatan Administrator reguler pertama yang aman terhadap eksekusi bersamaan.
 *
 * Penguncian baru diambil setelah input interaktif selesai dan validasi lolos, lalu transaksi
 * di-commit sebelum lock dilepas sehingga tetap aman pada READ COMMITTED MySQL untuk seluruh
 * alias role Administrator (admin, super_admin, bkpsdm).
 */
class AdminBootstrapService
{
    /** @return array{ok:bool,user?:User,error?:string} */
    public function createFirstAdmin(string $name, string $email, string $password, ?ConnectionInterface $connection = null): array
    {
        $conn = $connection ?? DB::connection();
        $cleanName = trim(strip_tags($name));
        $cleanEmail = strtolower(trim($email));

        try {
            return DatabaseLock::run($conn, 'admin_bootstrap', function () use ($cleanName, $cleanEmail, $password) {
                if (User::activeRegularAdmins()->exists()) {
                    return [
                        'ok' => false,
                        'error' => 'Bootstrap dihentikan: sudah ada Administrator reguler aktif. Tidak ada akun yang dibuat atau diubah.',
                    ];
                }

                $conflict = User::whereRaw('LOWER(email) = ?', [$cleanEmail])->first();
                if ($conflict !== null) {
                    return [
                        'ok' => false,
                        'error' => "Bootstrap dihentikan: email '{$cleanEmail}' sudah digunakan akun lain (id {$conflict->id}). Tidak ada akun yang diubah.",
                    ];
                }

                $admin = new User;
                $admin->forceFill([
                    'name' => $cleanName,
                    'email' => $cleanEmail,
                    'password' => Hash::make($password),
                    'role' => 'admin',
                    'is_active' => true,
                    'tester_kind' => null,
                ])->save();

                if (Schema::hasTable('activity_logs')) {
                    ActivityLog::record(
                        'admin_bootstrap',
                        "Bootstrap Administrator reguler pertama dibuat ({$admin->email})",
                        $admin->id,
                        ['admin_id' => $admin->id, 'role' => 'admin', 'via' => 'artisan']
                    );
                }

                return ['ok' => true, 'user' => $admin];
            });
        } catch (QueryException $e) {
            return [
                'ok' => false,
                'error' => 'Bootstrap gagal karena benturan atau kondisi database bersamaan. Tidak ada akun yang diubah.',
            ];
        }
    }
}
