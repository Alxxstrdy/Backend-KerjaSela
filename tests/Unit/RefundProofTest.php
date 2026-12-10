<?php

namespace Tests\Unit;

use App\Enums\PaymentGateway;
use App\Enums\PaymentStatus;
use App\Exceptions\PaymentException;
use App\Models\Payment;
use App\Services\Payments\RefundProof;
use PHPUnit\Framework\TestCase;

class RefundProofTest extends TestCase
{
    public function test_snapshot_key_uses_canonical_field_and_accepts_legacy_read_only(): void
    {
        $canonical = $this->payment(['refund_key' => 'key-canonical']);
        $legacy = $this->payment(['key' => 'key-legacy']);

        $this->assertSame('key-canonical', RefundProof::snapshotKey($canonical));
        $this->assertSame('key-legacy', RefundProof::snapshotKey($legacy));
        $this->assertTrue(RefundProof::hasStoredKey($canonical));
    }

    public function test_empty_key_is_never_treated_as_refund_proof(): void
    {
        $raw = [
            'status_code' => '200',
            'transaction_id' => 'trx-1',
            'refund_amount' => 102000,
            'refund_key' => '',
        ];

        $this->assertNull(RefundProof::findRefund($raw, '', 102000));
    }

    public function test_ambiguous_post_process_status_is_not_refund_proof(): void
    {
        $raw = [
            'status_code' => '2007',
            'transaction_id' => 'trx-1',
            'refund_amount' => 102000,
            'refund_key' => 'refund-key-1',
        ];

        // 2007 bukan gagal permanent, tetapi juga bukan bukti refund penuh.
        // Retry harus bertanya Status API dengan kunci yang sama.
        $this->assertNull(RefundProof::findRefund($raw, 'refund-key-1', 102000));
    }

    public function test_find_refund_requires_exact_key_and_amount(): void
    {
        $raw = [
            'status_code' => '200',
            'transaction_id' => 'trx-1',
            'refunds' => [[
                'refund_key' => 'refund-key-1',
                'refund_amount' => '102000',
            ]],
        ];

        $this->assertSame('refund-key-1', RefundProof::findRefund($raw, 'refund-key-1', 102000)['refund_key']);
        $this->assertNull(RefundProof::findRefund($raw, 'another-key', 102000));
        $this->assertNull(RefundProof::findRefund($raw, 'refund-key-1', 101999));
    }

    public function test_full_refund_is_verified_from_status_api_proof(): void
    {
        $payment = $this->payment(['refund_key' => 'refund-key-1']);
        $raw = $this->statusProof();

        $verified = RefundProof::verifyStatus($payment, $this->webhook(), $raw);

        $this->assertSame('refund-key-1', $verified['refund_key']);
        $this->assertSame(102000, $verified['amount']);
        $this->assertSame('trx-1', $verified['transaction_id']);
    }

    public function test_status_without_refund_proof_is_rejected(): void
    {
        $payment = $this->payment(['refund_key' => 'refund-key-1']);

        $this->expectException(PaymentException::class);
        $this->expectExceptionMessage('refund penuh');

        RefundProof::verifyStatus($payment, $this->webhook(), [
            'status_code' => '200',
            'order_id' => 'FB-1-ABC',
            'transaction_id' => 'trx-1',
            'transaction_status' => 'settlement',
        ]);
    }

    public function test_wrong_refund_amount_is_rejected(): void
    {
        $payment = $this->payment(['refund_key' => 'refund-key-1']);
        $raw = $this->statusProof();
        $raw['refunds'][0]['refund_amount'] = '101999';

        $this->expectException(PaymentException::class);

        RefundProof::verifyStatus($payment, $this->webhook(), $raw);
    }

    public function test_transaction_identity_mismatch_is_rejected(): void
    {
        $payment = $this->payment(['refund_key' => 'refund-key-1'], 102000, [
            'transaction_id' => 'trx-local',
        ]);
        $raw = $this->statusProof();

        $this->expectException(PaymentException::class);
        $this->expectExceptionMessage('Identitas transaksi');

        RefundProof::verifyStatus($payment, $this->webhook(), $raw);
    }

    public function test_refund_key_mismatch_between_snapshot_and_provider_is_rejected(): void
    {
        $payment = $this->payment(['refund_key' => 'refund-key-local']);
        $raw = $this->statusProof();

        $this->expectException(PaymentException::class);

        RefundProof::verifyStatus($payment, $this->webhook(), $raw);
    }

    public function test_partial_refund_is_never_accepted_as_full_refund(): void
    {
        $payment = $this->payment(['refund_key' => 'refund-key-1']);
        $webhook = $this->webhook();
        $webhook['transaction_status'] = 'partial_refund';

        $this->expectException(PaymentException::class);
        $this->expectExceptionMessage('parsial');

        RefundProof::verifyStatus($payment, $webhook, $this->statusProof());
    }

    /**
     * @param  array<string, mixed>  $refund
     * @param  array<string, mixed>  $extraPayload
     */
    private function payment(
        array $refund,
        int $amount = 102000,
        array $extraPayload = [],
    ): Payment {
        $payment = new Payment;
        $payment->forceFill([
            'id' => 1,
            'order_id' => 10,
            'gateway' => PaymentGateway::Midtrans,
            'gateway_reference' => 'FB-1-ABC',
            'status' => PaymentStatus::Paid,
            'amount' => $amount,
            'fee' => 2000,
            'payload' => array_merge([
                'transaction_id' => 'trx-1',
                'refund' => $refund,
            ], $extraPayload),
        ]);

        return $payment;
    }

    /**
     * @return array<string, mixed>
     */
    private function webhook(): array
    {
        return [
            'order_id' => 'FB-1-ABC',
            'transaction_id' => 'trx-1',
            'transaction_status' => 'refund',
            'refund_key' => 'refund-key-1',
            'refund_amount' => '102000',
            'gross_amount' => '102000',
            'signature_key' => 'signed',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function statusProof(): array
    {
        return [
            'status_code' => '200',
            'order_id' => 'FB-1-ABC',
            'transaction_id' => 'trx-1',
            'transaction_status' => 'refund',
            'refunds' => [[
                'refund_key' => 'refund-key-1',
                'refund_amount' => '102000',
                'bank_confirmed_at' => '2026-11-28 00:00:00',
            ]],
        ];
    }
}
