<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tailors', function (Blueprint $table) {
            // Kode jahit: kode pendek yang dipakai penjahit di lantai produksi, terpisah dari kode data (PNJ/MKL/HR).
            $table->string('sewing_code', 30)->nullable()->unique()->after('code');
        });
    }

    public function down(): void
    {
        Schema::table('tailors', function (Blueprint $table) {
            $table->dropUnique(['sewing_code']);
            $table->dropColumn('sewing_code');
        });
    }
};
