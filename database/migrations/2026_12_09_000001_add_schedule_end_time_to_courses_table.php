<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Menambah jam selesai kegiatan pada kursus.
 *
 * `schedule_time` (varchar 10) tetap menyimpan JAM MULAI (HH:MM) sehingga data lama
 * dan formulir lama tetap valid. `schedule_end_time` bersifat nullable: baris lama
 * tanpa jam selesai tetap berfungsi (hanya jam mulai).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('courses', 'schedule_end_time')) {
            Schema::table('courses', function (Blueprint $table) {
                $table->string('schedule_end_time', 10)->nullable()->after('schedule_time')
                    ->comment('Jam selesai kegiatan (HH:MM); jam mulai ada di schedule_time');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('courses', 'schedule_end_time')) {
            return;
        }

        // Struktur lama tidak punya tempat untuk jam selesai: hentikan rollback
        // sebelum perubahan apa pun bila ada data yang akan hilang.
        $filled = DB::table('courses')
            ->whereNotNull('schedule_end_time')
            ->where('schedule_end_time', '<>', '')
            ->count();

        if ($filled > 0) {
            throw new RuntimeException(
                "Rollback dibatalkan: {$filled} kursus memiliki jam selesai (courses.schedule_end_time) yang akan hilang. "
                .'Kosongkan atau cadangkan kolom tersebut terlebih dahulu.'
            );
        }

        Schema::table('courses', function (Blueprint $table) {
            $table->dropColumn('schedule_end_time');
        });
    }
};
