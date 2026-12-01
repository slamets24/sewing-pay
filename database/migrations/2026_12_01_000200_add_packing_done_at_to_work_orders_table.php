<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * WO yang statusnya sudah "selesai" di packingv2 (tidak tampil lagi di WO aktif packing), tapi di OPSEW
     * masih ada baris yang belum selesai: tidak dihitung di tab Semua / brand supaya jumlahnya sama dengan packing.
     */
    public function up(): void
    {
        Schema::table('work_orders', function (Blueprint $table) {
            $table->timestamp('packing_done_at')->nullable()->after('packing_hidden_at');
        });
    }

    public function down(): void
    {
        Schema::table('work_orders', function (Blueprint $table) {
            $table->dropColumn('packing_done_at');
        });
    }
};
