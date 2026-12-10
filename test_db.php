<?php

/*
 * Manual DB connectivity diagnostic.
 *
 * Kredensial tidak pernah disimpan di source. Cek ini sengaja nonaktif sampai
 * variabel environment eksplisit diisi, agar tidak bisa menyentuh database
 * produksi secara tidak sengaja.
 */

$dsn = getenv('KERJASELA_DIAGNOSTIC_DB_DSN') ?: '';
$user = getenv('KERJASELA_DIAGNOSTIC_DB_USER') ?: '';
$password = getenv('KERJASELA_DIAGNOSTIC_DB_PASSWORD') ?: '';
$allowed = filter_var(getenv('KERJASELA_DIAGNOSTIC_DB_ALLOW') ?: '', FILTER_VALIDATE_BOOLEAN);

if (! $allowed || $dsn === '') {
    echo "DISABLED\n";
    exit(1);
}

try {
    new PDO($dsn, $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    echo "OK\n";
} catch (Throwable) {
    echo "ERR\n";
    exit(1);
}
