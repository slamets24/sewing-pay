<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * WO yang dinonaktifkan / dihapus di packingv2 tapi di OPSEW sudah mulai dikerjakan: tidak dihapus,
     * hanya ditandai supaya tidak ikut dihitung di tab Semua / brand (sama dengan daftar WO aktif di packing).
     */
    public function up(): void
    {
        Schema::table('work_orders', function (Blueprint $table) {
            $table->timestamp('packing_hidden_at')->nullable()->after('packing_synced_at');
        });
    }

    public function down(): void
    {
        Schema::table('work_orders', function (Blueprint $table) {
            $table->dropColumn('packing_hidden_at');
        });
    }
};
