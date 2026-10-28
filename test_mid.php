<?php
require "vendor/autoload.php";
$app = require_once "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Models\Order;
use App\Services\PaymentService;
$o = Order::latest()->first();
if (!$o) { echo "NO_ORDER\n"; exit; }
try {
    $p = app(PaymentService::class)->createForOrder($o);
    echo "STATUS: " . $p->status->value . "\n";
    echo "URL: " . ($p->payload["redirect_url"] ?? "NO_URL") . "\n";
} catch (Throwable $e) {
    echo "ERR: " . $e->getMessage() . "\n";
}
