<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Aturan uang makan pindah dari halaman Absensi (dulu butuh payouts.manage) ke menu Pengaturan (settings.manage).
 * Role yang dulu boleh mengubahnya tetap boleh, supaya tidak ada yang tiba-tiba kehilangan akses.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('roles')->get(['id', 'abilities'])->each(function (object $role): void {
            $abilities = json_decode((string) $role->abilities, true) ?: [];

            if (in_array('payouts.manage', $abilities, true) && ! in_array('settings.manage', $abilities, true)) {
                $abilities[] = 'settings.manage';
                DB::table('roles')->where('id', $role->id)->update(['abilities' => json_encode(array_values($abilities))]);
            }
        });
    }

    public function down(): void
    {
        // Tidak dicabut lagi: ability bisa diatur ulang dari Role & Akses.
    }
};
