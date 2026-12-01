<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pencairan gaji punya rentang: dari tanggal mulai sampai tanggal batas (biasanya 2 minggu).
 * Pencairan lama tetap tanpa tanggal mulai (= semua yang belum dibayar sampai tanggal batas).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payouts', function (Blueprint $table) {
            $table->date('period_start')->nullable()->after('code');
        });
    }

    public function down(): void
    {
        Schema::table('payouts', function (Blueprint $table) {
            $table->dropColumn('period_start');
        });
    }
};
