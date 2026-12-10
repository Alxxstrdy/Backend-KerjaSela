<?php

/*
 * Manual sandbox-only smoke helper: membuat payment untuk order terakhir.
 *
 * Tidak boleh dipakai untuk production. Tidak ada kredensial di source.
 */

require 'vendor/autoload.php';

$app = require_once 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if (app()->environment('production') || config('services.midtrans.environment') !== 'sandbox') {
    echo "SANDBOX_ONLY\n";
    exit(1);
}

$error = App\Support\MidtransEnvironment::validationError();

if ($error !== null) {
    echo "CONFIG_INVALID\n";
    exit(1);
}

$order = App\Models\Order::latest()->first();

if (! $order) {
    echo "NO_ORDER\n";
    exit(1);
}

try {
    $payment = app(App\Services\PaymentService::class)->createForOrder($order);
    echo "STATUS: ".$payment->status->value."\n";
    echo "URL: ".($payment->payload['redirect_url'] ?? 'NO_URL')."\n";
} catch (Throwable $e) {
    echo "ERR: ".$e->getMessage()."\n";
}
