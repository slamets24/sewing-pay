<?php

return [

    /*
    | Aturan yang sering berubah (uang makan, jam kerja & standar harian, patokan tarif sample,
    | template pesan WA slip gaji) tidak lagi ditulis di sini: admin mengaturnya sendiri di menu
    | Pengaturan (App\Services\Sewing\OpsewSettings + MealAllowancePolicy, tersimpan di sewing_settings).
    */

    /*
    | Password untuk akun Owner/Admin yang dibuat UserSeeder. Wajib diisi di production;
    | di lokal kosong berarti "password".
    */
    'seed_user_password' => env('SEED_USER_PASSWORD'),

];
