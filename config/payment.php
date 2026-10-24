<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Payment Gateway
    |--------------------------------------------------------------------------
    |
    | "simulation" mengaktifkan endpoint POST /orders/{order}/pay yang menandai
    | order lunas tanpa uang sungguhan. Hanya untuk pengembangan lokal; jangan
    | diaktifkan di produksi.
    |
    */

    'gateway' => env('PAYMENT_GATEWAY', 'midtrans'),

    'simulation' => (bool) env('PAYMENT_SIMULATION', false),

];
