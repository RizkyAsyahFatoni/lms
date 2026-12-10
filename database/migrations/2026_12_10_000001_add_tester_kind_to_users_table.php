<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Penanda akun uji sintetis untuk fitur ganti peran penguji.
 *
 *  - 'tester'  : akun penguji (login normal, memiliki izin ganti peran)
 *  - 'persona' : akun peran sintetis (tidak punya password yang diketahui; hanya dimasuki lewat ganti peran)
 *  - NULL      : akun biasa
 *
 * Kolom nullable sehingga data lama tidak terpengaruh.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'tester_kind')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('tester_kind', 16)->nullable()->after('is_active')
                    ->comment("NULL=akun biasa, 'tester'=penguji berizin, 'persona'=akun peran sintetis");
                $table->index('tester_kind', 'users_tester_kind_index');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'tester_kind')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropIndex('users_tester_kind_index');
                $table->dropColumn('tester_kind');
            });
        }
    }
};
