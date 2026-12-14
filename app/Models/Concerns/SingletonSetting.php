<?php

namespace App\Models\Concerns;

use App\Support\DatabaseLock;

/**
 * Penginisialisasian dan pemilihan baris tunggal pengaturan secara konsisten dan aman dari balapan (race).
 *
 * Selalu memilih baris ber-ID terkecil terlebih dahulu agar instalasi lama dengan ID selain 1 tetap
 * dipertahankan tanpa pernah menimpa konfigurasi atau membuat baris duplikat pada tabel kosong.
 */
trait SingletonSetting
{
    protected static function resolveSingleton(array $defaults): static
    {
        $existing = static::query()->orderBy('id')->first();
        if ($existing !== null) {
            return $existing;
        }

        $instance = new static;
        $connection = $instance->getConnection();

        return DatabaseLock::run($connection, DatabaseLock::singletonScope($instance->getTable()), function () use ($defaults) {
            // Current read (FOR UPDATE) agar transaksi luar REPEATABLE READ yang sudah memiliki
            // snapshot tetap melihat baris yang baru di-commit koneksi lain setelah kunci diperoleh.
            $existing = static::query()->orderBy('id')->lockForUpdate()->first();
            if ($existing !== null) {
                return $existing;
            }

            return static::create($defaults);
        });
    }
}
