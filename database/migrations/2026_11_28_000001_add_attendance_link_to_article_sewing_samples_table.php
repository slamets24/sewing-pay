<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Harga sample ikut jam kerja aktual penjahit di hari itu, dan baru dihitung setelah absensinya selesai (jam pulang tercatat).
 * Sample lama tetap memakai jam kerja yang dulu dipilih (hours_from_attendance = false).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('article_sewing_samples', function (Blueprint $table) {
            $table->date('worked_on')->nullable()->after('tailor_id');
            $table->boolean('hours_from_attendance')->default(false)->after('meal_allowance');
            $table->boolean('awaiting_attendance')->default(false)->after('hours_from_attendance');
            $table->index(['tailor_id', 'worked_on']);
        });
    }

    public function down(): void
    {
        Schema::table('article_sewing_samples', function (Blueprint $table) {
            $table->dropIndex(['tailor_id', 'worked_on']);
            $table->dropColumn(['worked_on', 'hours_from_attendance', 'awaiting_attendance']);
        });
    }
};
