<?php

namespace App\Support;

use App\Exceptions\PaymentException;

/**
 * Guard konfigurasi Midtrans yang fail-closed.
 *
 * Environment tidak boleh ditebak dari APP_ENV. Nilai MIDTRANS_ENVIRONMENT
 * harus eksplisit dan kredensial harus sesuai dengan environment tersebut.
 * Pesan error sengaja tidak menyertakan nilai kredensial.
 */
final class MidtransEnvironment
{
    public const SANDBOX = 'sandbox';

    public const PRODUCTION = 'production';

    public static function environment(): string
    {
        $value = config('services.midtrans.environment');

        return is_string($value) ? strtolower(trim($value)) : '';
    }

    public static function isProduction(): bool
    {
        return self::environment() === self::PRODUCTION;
    }

    public static function apiBaseUrl(): string
    {
        return match (self::environment()) {
            self::SANDBOX => 'https://api.sandbox.midtrans.com',
            self::PRODUCTION => 'https://api.midtrans.com',
            default => '',
        };
    }

    public static function assertReady(): void
    {
        $error = self::validationError();

        if ($error !== null) {
            throw new PaymentException($error, 503);
        }
    }

    public static function validationError(): ?string
    {
        $environment = self::environment();

        if (! in_array($environment, [self::SANDBOX, self::PRODUCTION], true)) {
            return 'MIDTRANS_ENVIRONMENT wajib diisi dengan sandbox atau production.';
        }

        $serverKey = self::configString('server_key');
        $clientKey = self::configString('client_key');

        if ($serverKey === '' || $clientKey === '') {
            return 'Kredensial Midtrans belum lengkap. Periksa konfigurasi sandbox sebelum transaksi dibuat.';
        }

        $legacyFlag = config('services.midtrans.legacy_is_production');

        if ($legacyFlag !== null && $legacyFlag !== '') {
            $legacyProduction = filter_var($legacyFlag, FILTER_VALIDATE_BOOLEAN);

            if ($legacyProduction !== ($environment === self::PRODUCTION)) {
                return 'MIDTRANS_IS_PRODUCTION bertentangan dengan MIDTRANS_ENVIRONMENT. Hapus flag lama atau samakan nilainya.';
            }
        }

        if ($environment === self::SANDBOX) {
            if (! str_starts_with($serverKey, 'SB-Mid-server-')) {
                return 'Server key Midtrans bukan kunci Sandbox. Gunakan kunci dari dashboard Sandbox.';
            }

            if (! str_starts_with($clientKey, 'SB-Mid-client-')) {
                return 'Client key Midtrans bukan kunci Sandbox. Gunakan kunci dari dashboard Sandbox.';
            }

            return null;
        }

        if (! (bool) config('services.midtrans.allow_production')) {
            return 'Mode production memerlukan konfirmasi eksplisit MIDTRANS_ALLOW_PRODUCTION=true.';
        }

        if (! str_starts_with($serverKey, 'Mid-server-')) {
            return 'Server key Midtrans bukan kunci Production.';
        }

        if (! str_starts_with($clientKey, 'Mid-client-')) {
            return 'Client key Midtrans bukan kunci Production.';
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public static function signatureSecrets(): array
    {
        $secrets = config('services.midtrans.signature_secrets', []);

        if (! is_array($secrets)) {
            return [];
        }

        return array_values(array_filter(
            $secrets,
            static fn (mixed $secret): bool => is_string($secret) && trim($secret) !== '',
        ));
    }

    private static function configString(string $key): string
    {
        $value = config('services.midtrans.'.$key);

        return is_string($value) ? trim($value) : '';
    }
}
