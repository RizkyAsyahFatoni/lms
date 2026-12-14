<?php

namespace App\Support;

use Illuminate\Database\ConnectionInterface;
use RuntimeException;

/**
 * Penguncian bersama lintas koneksi/proses untuk operasi kritis (bootstrap admin & singleton settings).
 *
 * Pada MySQL/MariaDB memakai advisory lock sesi (GET_LOCK/RELEASE_LOCK) agar tetap aman di bawah
 * isolasi READ COMMITTED sekalipun tabel masih kosong atau belum ada baris yang dapat dikunci oleh FOR UPDATE.
 * Transaksi selalu di-commit sebelum lock dilepas sehingga koneksi berikutnya langsung melihat hasil commit.
 */
class DatabaseLock
{
    public static function run(ConnectionInterface $connection, string $scopeKey, callable $callback, int $timeoutSeconds = 10): mixed
    {
        $driver = $connection->getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $lockName = 'lms_'.substr(sha1((string) $connection->getDatabaseName().'|'.$scopeKey), 0, 50);
            $row = $connection->selectOne('SELECT GET_LOCK(?, ?) AS acquired', [$lockName, $timeoutSeconds]);
            if ((int) ($row->acquired ?? 0) !== 1) {
                throw new RuntimeException("Gagal memperoleh kunci database untuk '{$scopeKey}' dalam {$timeoutSeconds} detik.");
            }

            try {
                return $connection->transaction(fn () => $callback($connection));
            } finally {
                try {
                    $connection->selectOne('SELECT RELEASE_LOCK(?)', [$lockName]);
                } catch (\Throwable) {
                }
            }
        }

        if ($driver === 'sqlite' && $connection->transactionLevel() === 0) {
            $connection->statement('PRAGMA busy_timeout = '.($timeoutSeconds * 1000));
            $connection->statement('BEGIN IMMEDIATE');
            try {
                $result = $callback($connection);
                $connection->statement('COMMIT');

                return $result;
            } catch (\Throwable $e) {
                try {
                    $connection->statement('ROLLBACK');
                } catch (\Throwable) {
                }
                throw $e;
            }
        }

        return $connection->transaction(fn () => $callback($connection));
    }
}
