<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('app_settings', 'square_logo_path')) {
            Schema::table('app_settings', function (Blueprint $table) {
                $table->string('square_logo_path')->nullable()->after('logo_path');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('app_settings', 'square_logo_path')) {
            Schema::table('app_settings', function (Blueprint $table) {
                $table->dropColumn('square_logo_path');
            });
        }
    }
};
