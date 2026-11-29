<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sample dihitung per hari: standar harian (sesuai jam kerja) dibagi jumlah pcs yang selesai hari itu.
 * Sample lama (dicatat per menit) tetap; kolom ini kosong untuk mereka.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('article_sewing_samples', function (Blueprint $table) {
            $table->unsignedSmallInteger('pieces')->nullable()->after('duration_seconds');
        });
    }

    public function down(): void
    {
        Schema::table('article_sewing_samples', function (Blueprint $table) {
            $table->dropColumn('pieces');
        });
    }
};
