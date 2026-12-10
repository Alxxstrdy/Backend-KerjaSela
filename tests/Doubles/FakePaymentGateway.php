<?php

namespace Tests\Doubles;

use App\Models\Payment;
use App\Services\Payments\PaymentGatewayContract;
use Closure;
use RuntimeException;

/**
 * Gateway palsu untuk regression test. Tidak melakukan request ke provider.
 */
class FakePaymentGateway implements PaymentGatewayContract
{
    /** @var array<int, Payment> */
    public array $createdTransactions = [];

    /** @var array<int, array<string, mixed>> */
    public array $refundCalls = [];

    public bool $configured = true;

    public bool $signatureValid = true;

    public bool $refundThrows = false;

    public ?string $refundExceptionMessage = null;

    public bool $statusThrows = false;

    public ?string $statusExceptionMessage = null;

    /** @var Closure(Payment, array<string, mixed>): void|null */
    public ?Closure $onRefund = null;

    /** @var array<string, mixed> */
    public array $refundResponse = [
        'status_code' => '200',
        'status_message' => 'Success, refund request is approved',
        'transaction_status' => 'refund',
        'refund_amount' => '0',
        'refund_key' => '',
        'refund_chargeback_id' => 1,
    ];

    /** @var array{status: string, method: ?string, raw: array<string, mixed>} */
    public array $statusResponse = [
        'status' => '',
        'method' => null,
        'raw' => [],
    ];

    /** @var array<int, array{status: string, method: ?string, raw: array<string, mixed>}> */
    public array $statusResponses = [];

    public function createTransaction(Payment $payment): array
    {
        $this->createdTransactions[] = $payment;

        return [
            'reference' => $payment->gateway_reference,
            'redirect_url' => 'https://app.sandbox.midtrans.com/'.$payment->gateway_reference,
            'token' => 'fake-snap-token',
            'expires_at' => null,
        ];
    }

    public function fetchStatus(Payment $payment): array
    {
        if ($this->statusThrows) {
            throw new RuntimeException($this->statusExceptionMessage ?? 'Status API timeout.');
        }

        if ($this->statusResponses !== []) {
            return array_shift($this->statusResponses);
        }

        return $this->statusResponse;
    }

    /**
     * @param  array{refund_key: string, amount: int, reason: string, target?: string}  $refund
     * @return array<string, mixed>
     */
    public function refund(Payment $payment, array $refund): array
    {
        $key = isset($refund['refund_key']) && is_string($refund['refund_key'])
            ? $refund['refund_key']
            : '';

        if (trim($key) === '') {
            throw new RuntimeException('refund_key kosong; gateway call ditolak.');
        }

        $this->refundCalls[] = [
            'payment_id' => $payment->id,
            'target' => $refund['target'] ?? $payment->gateway_reference,
            'refund_key' => $key,
            'amount' => $refund['amount'],
            'reason' => $refund['reason'],
        ];

        if ($this->onRefund !== null) {
            ($this->onRefund)($payment, $refund);
        }

        if ($this->refundThrows) {
            throw new RuntimeException($this->refundExceptionMessage ?? 'Gateway refund gagal.');
        }

        $response = $this->refundResponse;
        $response['refund_amount'] = (string) $refund['amount'];
        $response['refund_key'] = $key;

        return $response;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function verifySignature(array $payload): bool
    {
        return $this->signatureValid;
    }

    public function isConfigured(): bool
    {
        return $this->configured;
    }
}
