<?php

namespace Tests\Unit;

use App\Exceptions\PaymentException;
use App\Services\Payments\MidtransGateway;
use App\Support\MidtransEnvironment;
use Tests\TestCase;

/**
 * Guard konfigurasi Midtrans. Semua kunci di sini adalah placeholder unit test,
 * bukan kredensial sungguhan, dan tidak ada request keluar.
 */
class MidtransSandboxGuardTest extends TestCase
{
    public function test_sandbox_config_is_accepted_and_uses_sandbox_endpoint(): void
    {
        $this->configureSandbox();

        $this->assertSame('sandbox', MidtransEnvironment::environment());
        $this->assertFalse(MidtransEnvironment::isProduction());
        $this->assertSame('https://api.sandbox.midtrans.com', MidtransEnvironment::apiBaseUrl());
        $this->assertTrue(app(MidtransGateway::class)->isConfigured());
    }

    public function test_missing_environment_fails_closed(): void
    {
        config()->set('services.midtrans.environment', '');

        $this->assertFalse(app(MidtransGateway::class)->isConfigured());
        $this->assertSame('', MidtransEnvironment::apiBaseUrl());

        try {
            MidtransEnvironment::assertReady();
            $this->fail('Konfigurasi tanpa environment harus ditolak.');
        } catch (PaymentException $exception) {
            $this->assertStringContainsString('MIDTRANS_ENVIRONMENT', $exception->getMessage());
        }
    }

    public function test_production_server_key_is_rejected_while_environment_is_sandbox(): void
    {
        $this->configureSandbox();
        config()->set('services.midtrans.server_key', 'Mid-server-unit-test');

        $this->assertFalse(app(MidtransGateway::class)->isConfigured());

        try {
            MidtransEnvironment::assertReady();
            $this->fail('Server key production harus ditolak untuk sandbox.');
        } catch (PaymentException $exception) {
            $this->assertStringContainsString('Sandbox', $exception->getMessage());
            $this->assertStringNotContainsString('Mid-server-unit-test', $exception->getMessage());
        }
    }

    public function test_conflicting_legacy_production_flag_is_rejected(): void
    {
        $this->configureSandbox();
        config()->set('services.midtrans.legacy_is_production', true);

        $this->assertFalse(app(MidtransGateway::class)->isConfigured());

        try {
            MidtransEnvironment::assertReady();
            $this->fail('Flag lama yang bertentangan harus ditolak.');
        } catch (PaymentException $exception) {
            $this->assertStringContainsString('MIDTRANS_IS_PRODUCTION', $exception->getMessage());
        }
    }

    public function test_production_environment_requires_explicit_allow_flag(): void
    {
        $this->configure('production', 'Mid-server-unit-test', 'Mid-client-unit-test', [
            'allow_production' => false,
        ]);

        $this->assertFalse(app(MidtransGateway::class)->isConfigured());

        config()->set('services.midtrans.allow_production', true);
        $this->assertTrue(app(MidtransGateway::class)->isConfigured());
    }

    public function test_signature_secret_key_verifies_notification(): void
    {
        $this->configureSandbox([
            'signature_secrets' => ['unit-signature-secret'],
        ]);

        $payload = [
            'order_id' => 'FB-UNIT-1',
            'status_code' => '200',
            'gross_amount' => '102000',
        ];
        $payload['signature_key'] = hash(
            'sha512',
            $payload['order_id'].$payload['status_code'].$payload['gross_amount'].'unit-signature-secret',
        );

        $gateway = app(MidtransGateway::class);

        $this->assertTrue($gateway->verifySignature($payload));

        $payload['signature_key'] = hash(
            'sha512',
            $payload['order_id'].$payload['status_code'].$payload['gross_amount'].'SB-Mid-server-unit-test',
        );

        $this->assertFalse($gateway->verifySignature($payload));
    }

    public function test_legacy_signature_secret_is_still_accepted_during_rotation(): void
    {
        $this->configureSandbox([
            'signature_secrets' => ['unit-signature-secret', 'unit-legacy-secret'],
        ]);

        $payload = [
            'order_id' => 'FB-UNIT-2',
            'status_code' => '200',
            'gross_amount' => '5000',
            'signature_key' => hash(
                'sha512',
                'FB-UNIT-2'.'200'.'5000'.'unit-legacy-secret',
            ),
        ];

        $this->assertTrue(app(MidtransGateway::class)->verifySignature($payload));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function configureSandbox(array $overrides = []): void
    {
        $this->configure('sandbox', 'SB-Mid-server-unit-test', 'SB-Mid-client-unit-test', $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function configure(string $environment, string $serverKey, string $clientKey, array $overrides = []): void
    {
        config()->set('services.midtrans', array_merge([
            'environment' => $environment,
            'legacy_is_production' => null,
            'allow_production' => false,
            'server_key' => $serverKey,
            'client_key' => $clientKey,
            'signature_secrets' => [],
            'finish_url' => 'http://localhost:5173/orders',
        ], $overrides));
    }
}
