<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Migration: NIK Encryption + NIP Blind Index
 *
 * Strategi enkripsi:
 * - NIK: disimpan terenkripsi (AES-256 via Laravel encrypt), ditambahkan kolom nik_hash (SHA-256 HMAC)
 *   untuk keperluan verifikasi identitas tanpa dekripsi.
 * - NIP: kolom tipe TEXT untuk menampung nilai terenkripsi (lebih panjang dari 30 char),
 *   ditambahkan kolom nip_hash (HMAC-SHA256) untuk pencarian yang aman.
 *
 * Setelah migration ini, kolom 'nip' dan 'nik' akan berisi ciphertext terenkripsi.
 * Seluruh akses melalui model Eloquent yang menggunakan Encrypted cast.
 */
return new class extends Migration
{
    public function up(): void
    {
        // 1. Hapus indeks lama pada nik dan nip sebelum mengubah tipe kolom ke TEXT
        //    (mencegah MySQL error 1170: BLOB/TEXT column used in key specification without a key length)
        $hasNikIndex = Schema::hasIndex('users', 'users_nik_index');
        $hasNipIndex = Schema::hasIndex('users', 'users_nip_index');

        if ($hasNikIndex || $hasNipIndex) {
            Schema::table('users', function (Blueprint $table) use ($hasNikIndex, $hasNipIndex) {
                if ($hasNikIndex) {
                    $table->dropIndex('users_nik_index');
                }

                if ($hasNipIndex) {
                    $table->dropIndex('users_nip_index');
                }
            });
        }

        // 2. Ubah kolom NIK dan NIP menjadi TEXT nullable untuk menampung ciphertext
        Schema::table('users', function (Blueprint $table) {
            $table->text('nik')->nullable()->change();
            $table->text('nip')->nullable()->change();
        });

        // 3. Pastikan masing-masing kolom hash (blind index) tersedia sebagai VARCHAR(64) nullable beserta komentarnya
        $hasNikHashColumn = Schema::hasColumn('users', 'nik_hash');
        $hasNipHashColumn = Schema::hasColumn('users', 'nip_hash');

        Schema::table('users', function (Blueprint $table) use ($hasNikHashColumn, $hasNipHashColumn) {
            if (! $hasNikHashColumn) {
                // HMAC-SHA256 dari NIK - tidak bisa di-reverse ke NIK asli
                $table->string('nik_hash', 64)->nullable()->after('nik')
                    ->comment('HMAC-SHA256 dari NIK untuk verifikasi identitas tanpa dekripsi');
            } else {
                $table->string('nik_hash', 64)->nullable()
                    ->comment('HMAC-SHA256 dari NIK untuk verifikasi identitas tanpa dekripsi')
                    ->change();
            }

            if (! $hasNipHashColumn) {
                // HMAC-SHA256 dari NIP untuk pencarian aman
                $table->string('nip_hash', 64)->nullable()->after('nip')
                    ->comment('HMAC-SHA256 dari NIP untuk pencarian aman tanpa dekripsi');
            } else {
                $table->string('nip_hash', 64)->nullable()
                    ->comment('HMAC-SHA256 dari NIP untuk pencarian aman tanpa dekripsi')
                    ->change();
            }
        });

        // 4. Pastikan masing-masing indeks biasa pada kolom hash tersedia
        $hasNikHashIndex = Schema::hasIndex('users', 'users_nik_hash_index');
        $hasNipHashIndex = Schema::hasIndex('users', 'users_nip_hash_index');

        if (! $hasNikHashIndex || ! $hasNipHashIndex) {
            Schema::table('users', function (Blueprint $table) use ($hasNikHashIndex, $hasNipHashIndex) {
                if (! $hasNikHashIndex) {
                    $table->index('nik_hash', 'users_nik_hash_index');
                }

                if (! $hasNipHashIndex) {
                    $table->index('nip_hash', 'users_nip_hash_index');
                }
            });
        }
    }

    public function down(): void
    {
        // 1. Validasi panjang data sebelum perubahan skema apa pun
        //    agar rollback dibatalkan jika data/ciphertext akan terpotong saat kembali ke VARCHAR awal
        $connection = Schema::getConnection();
        $grammar = $connection->getQueryGrammar();
        $lengthFunction = match ($connection->getDriverName()) {
            'sqlite' => 'LENGTH',
            'sqlsrv' => 'LEN',
            default => 'CHAR_LENGTH',
        };

        $nikOverflowCount = Schema::hasColumn('users', 'nik')
            ? $connection->table('users')
                ->whereNotNull('nik')
                ->whereRaw("{$lengthFunction}({$grammar->wrap('nik')}) > ?", [20])
                ->count()
            : 0;

        $nipOverflowCount = Schema::hasColumn('users', 'nip')
            ? $connection->table('users')
                ->whereNotNull('nip')
                ->whereRaw("{$lengthFunction}({$grammar->wrap('nip')}) > ?", [30])
                ->count()
            : 0;

        if ($nikOverflowCount > 0 || $nipOverflowCount > 0) {
            throw new RuntimeException(
                'Rollback dibatalkan: data pada kolom users.nik atau users.nip melebihi batas VARCHAR awal '
                ."(users.nik > 20 karakter: {$nikOverflowCount} baris, users.nip > 30 karakter: {$nipOverflowCount} baris). "
                .'Dekripsi atau sesuaikan data terlebih dahulu agar tidak terpotong.'
            );
        }

        // 2. Hapus indeks pada kolom hash jika masih ada
        $hasNikHashIndex = Schema::hasIndex('users', 'users_nik_hash_index');
        $hasNipHashIndex = Schema::hasIndex('users', 'users_nip_hash_index');

        if ($hasNikHashIndex || $hasNipHashIndex) {
            Schema::table('users', function (Blueprint $table) use ($hasNikHashIndex, $hasNipHashIndex) {
                if ($hasNikHashIndex) {
                    $table->dropIndex('users_nik_hash_index');
                }

                if ($hasNipHashIndex) {
                    $table->dropIndex('users_nip_hash_index');
                }
            });
        }

        // 3. Hapus kolom hash jika masih ada
        $columnsToDrop = array_values(array_filter(
            ['nik_hash', 'nip_hash'],
            fn (string $column): bool => Schema::hasColumn('users', $column)
        ));

        if ($columnsToDrop !== []) {
            Schema::table('users', function (Blueprint $table) use ($columnsToDrop) {
                $table->dropColumn($columnsToDrop);
            });
        }

        // 4. Kembalikan tipe kolom nik dan nip ke VARCHAR awal
        Schema::table('users', function (Blueprint $table) {
            $table->string('nik', 20)->nullable()->change();
            $table->string('nip', 30)->nullable()->change();
        });

        // 5. Kembalikan kedua indeks awal pada nik dan nip
        $hasNikIndex = Schema::hasIndex('users', 'users_nik_index');
        $hasNipIndex = Schema::hasIndex('users', 'users_nip_index');

        if (! $hasNikIndex || ! $hasNipIndex) {
            Schema::table('users', function (Blueprint $table) use ($hasNikIndex, $hasNipIndex) {
                if (! $hasNikIndex) {
                    $table->index('nik', 'users_nik_index');
                }

                if (! $hasNipIndex) {
                    $table->index('nip', 'users_nip_index');
                }
            });
        }
    }
};
