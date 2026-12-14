<?php

namespace App\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use LogicException;
use RuntimeException;

/**
 * Penguncian bersama lintas koneksi/proses untuk operasi kritis (bootstrap admin & singleton settings).
 *
 * Pada MySQL/MariaDB memakai advisory lock sesi (GET_LOCK/RELEASE_LOCK) agar tetap aman di bawah
 * isolasi READ COMMITTED sekalipun tabel masih kosong atau belum ada baris yang dapat dikunci oleh FOR UPDATE.
 *
 * Lock SELALU ditahan sampai transaksi terluar pada koneksi tersebut benar-benar selesai:
 * - Dipanggil di luar transaksi: callback dijalankan dalam transaksi baru, di-commit, lalu lock dilepas.
 * - Dipanggil di dalam transaksi yang sudah aktif (mis. transaksi luar importer): selesainya
 *   transaksi bersarang (savepoint) belum berarti data ter-commit, sehingga pelepasan lock ditunda
 *   sampai transaksi terluar commit atau rollback.
 */
class DatabaseLock
{
    /** @var array<string, array<string, int>> nama koneksi => [nama lock => jumlah penahanan] */
    private static array $deferred = [];

    /** @var array<int, true> dispatcher event yang sudah dipasangi listener pelepasan */
    private static array $listening = [];

    public static function run(ConnectionInterface $connection, string $scopeKey, callable $callback, int $timeoutSeconds = 10): mixed
    {
        $driver = $connection->getDriverName();

        if (self::isMysql($driver)) {
            if ($connection->transactionLevel() > 0) {
                self::holdUntilOuterTransactionEnds($connection, $scopeKey, $timeoutSeconds);

                return $connection->transaction(fn () => $callback($connection));
            }

            self::releaseStaleDeferred($connection);
            $lockName = self::lockName($connection, $scopeKey);
            self::acquire($connection, $lockName, $scopeKey, $timeoutSeconds);

            try {
                return $connection->transaction(fn () => $callback($connection));
            } finally {
                self::release($connection, $lockName);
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

        // SQLite di dalam transaksi aktif: SQLite hanya mengizinkan satu penulis per database dan
        // kunci tulisnya ditahan sampai transaksi terluar selesai.
        return $connection->transaction(fn () => $callback($connection));
    }

    /**
     * Ambil lock untuk transaksi yang sedang aktif dan tahan sampai transaksi terluar commit/rollback.
     * Dipakai jalur penulis yang sudah membuka transaksi sendiri (importer).
     */
    public static function holdUntilOuterTransactionEnds(ConnectionInterface $connection, string $scopeKey, int $timeoutSeconds = 10): void
    {
        if ($connection->transactionLevel() < 1) {
            throw new LogicException('holdUntilOuterTransactionEnds() harus dipanggil di dalam transaksi aktif.');
        }
        if (! self::isMysql($connection->getDriverName())) {
            return;
        }
        if (! $connection instanceof Connection || $connection->getEventDispatcher() === null) {
            throw new LogicException('Koneksi tanpa event dispatcher tidak dapat menahan lock sampai commit.');
        }

        $lockName = self::lockName($connection, $scopeKey);
        $connName = $connection->getName();

        if ((self::$deferred[$connName][$lockName] ?? 0) > 0) {
            // GET_LOCK MySQL bersifat reentrant per sesi; cukup satu penahanan sampai transaksi terluar selesai.
            return; // sudah ditahan sampai transaksi terluar selesai
        }

        self::listen($connection);
        self::acquire($connection, $lockName, $scopeKey, $timeoutSeconds);
        self::$deferred[$connName][$lockName] = 1;
    }

    /** Kunci bersama untuk inisialisasi baris tunggal pengaturan (dipakai model dan importer). */
    public static function singletonScope(string $table): string
    {
        return 'singleton:'.$table;
    }

    /** @internal untuk tes: daftar lock yang sedang ditahan sampai commit per koneksi */
    public static function heldLocks(string $connectionName): array
    {
        return array_keys(self::$deferred[$connectionName] ?? []);
    }

    private static function listen(Connection $connection): void
    {
        $events = $connection->getEventDispatcher();
        $id = spl_object_id($events);
        if (isset(self::$listening[$id])) {
            return;
        }
        self::$listening[$id] = true;

        $handler = function (TransactionCommitted|TransactionRolledBack $event): void {
            $conn = $event->connection;
            if ($conn->transactionLevel() !== 0) {
                return;
            }
            $locks = self::$deferred[$conn->getName()] ?? [];
            unset(self::$deferred[$conn->getName()]);
            foreach (array_keys($locks) as $lockName) {
                self::release($conn, $lockName);
            }
        };

        $events->listen(TransactionCommitted::class, $handler);
        $events->listen(TransactionRolledBack::class, $handler);
    }

    /** Penanda tertunda tanpa transaksi aktif (mis. event dimatikan saat rollback) dianggap basi. */
    private static function releaseStaleDeferred(ConnectionInterface $connection): void
    {
        if (! $connection instanceof Connection || $connection->transactionLevel() !== 0) {
            return;
        }
        $locks = self::$deferred[$connection->getName()] ?? [];
        unset(self::$deferred[$connection->getName()]);
        foreach (array_keys($locks) as $lockName) {
            self::release($connection, $lockName);
        }
    }

    private static function acquire(ConnectionInterface $connection, string $lockName, string $scopeKey, int $timeoutSeconds): void
    {
        $row = $connection->selectOne('SELECT GET_LOCK(?, ?) AS acquired', [$lockName, $timeoutSeconds]);
        if ((int) ($row->acquired ?? 0) !== 1) {
            throw new RuntimeException("Gagal memperoleh kunci database untuk '{$scopeKey}' dalam {$timeoutSeconds} detik.");
        }
    }

    private static function release(ConnectionInterface $connection, string $lockName): void
    {
        try {
            $connection->selectOne('SELECT RELEASE_LOCK(?)', [$lockName]);
        } catch (\Throwable) {
            // Lock sesi MySQL tetap dilepas otomatis saat koneksi ditutup.
        }
    }

    private static function lockName(ConnectionInterface $connection, string $scopeKey): string
    {
        return 'lms_'.substr(sha1((string) $connection->getDatabaseName().'|'.$scopeKey), 0, 50);
    }

    private static function isMysql(string $driver): bool
    {
        return in_array($driver, ['mysql', 'mariadb'], true);
    }
}
