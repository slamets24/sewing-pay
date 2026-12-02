<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pencairan makloon per periode (dari – sampai), sama seperti gaji penjahit internal tapi tanpa HR.
     * Tiap makloon dapat satu slip (makloon_payments) berisi setoran periode itu, plus catatan ambilan dan sisa di tangan.
     */
    public function up(): void
    {
        Schema::create('makloon_payouts', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->date('period_start')->nullable();
            $table->date('cutoff_date');
            $table->string('status')->default('draft')->index();
            $table->unsignedInteger('total_tailors')->default(0);
            $table->unsignedInteger('total_qty')->default(0);
            $table->unsignedBigInteger('total_amount')->default(0);
            $table->dateTime('generated_at')->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('makloon_payments', function (Blueprint $table) {
            // Slip dari pencairan berkala. Kosong = pembayaran satuan (cara lama). Draft dihapus = slipnya ikut hilang.
            $table->foreignId('makloon_payout_id')->nullable()->after('id')->constrained('makloon_payouts')->cascadeOnDelete();
            $table->unsignedInteger('picked_qty')->default(0)->after('total_qty');
            $table->unsignedInteger('holding_qty')->default(0)->after('picked_qty');
            // Rincian ambilan periode itu dan sisa di tangan saat slip dihitung (untuk rekap & WA).
            $table->json('summary')->nullable()->after('notes');
        });
    }

    public function down(): void
    {
        Schema::table('makloon_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('makloon_payout_id');
            $table->dropColumn(['picked_qty', 'holding_qty', 'summary']);
        });

        Schema::dropIfExists('makloon_payouts');
    }
};
