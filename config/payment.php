<?php

// Config dimuat sebelum binding `env` aplikasi tersedia pada sebagian bootstrap
// (misalnya PHPUnit). Default production membuat simulasi tetap mati bila
// APP_ENV tidak di-set dengan benar.
$simulationAllowed = env('APP_ENV', 'production') !== 'production';

return [
    /*
    |--------------------------------------------------------------------------
    | Biaya platform KerjaSela
    |--------------------------------------------------------------------------
    |
    | Integer rupiah. Fee ini dibebankan sebagai tambahan pada harga pekerjaan
    | dan tidak memotong pendapatan Tasker. Diubah oleh developer lewat file
    | konfigurasi ini; transaksi yang sudah dibuat memakai snapshot sendiri.
    |
    */
    'platform_fee' => 2000,

    // Nama lama dipertahankan sebagai alias agar klien lokal yang masih
    // memanggil POST /orders/{order}/pay tidak lagi selalu mendapat 403.
    // Keduanya tetap diblokir di production oleh AppServiceProvider.
    'simulation_enabled' => (env('PAYMENT_SIMULATION_ENABLED', false)
        || env('PAYMENT_SIMULATION', false))
        && $simulationAllowed,
    'simulation' => (env('PAYMENT_SIMULATION', false)
        || env('PAYMENT_SIMULATION_ENABLED', false))
        && $simulationAllowed,
];
