<?php

declare(strict_types=1);

namespace DivPay\Tests;

use DivPay\DivPayError;
use PHPUnit\Framework\Attributes\DataProvider;

final class RefundTest extends TestCase
{
    /** @return array{int, mixed} */
    private static function refundReply(): array
    {
        return [200, [
            'payment' => ['id' => 'refund-0001', 'amount' => 10, 'currency' => 'USD', 'status' => 'APPROVED'],
            'original_payment' => ['id' => 'payment-0001', 'amount' => 49.9, 'currency' => 'USD', 'status' => 'REFUNDED'],
        ]];
    }

    public function testRefundPostsAmountAndIdempotencyKey(): void
    {
        $transport = new FakeTransport([FakeTransport::tokenReply(), self::refundReply()]);
        $client = $this->client($transport);

        $result = $client->refund('payment-0001', [
            'amount' => 10.0,
            'idempotency_key' => 'order-1042-refund-1',
        ]);

        $call = $transport->call(1);
        self::assertSame('POST', $call->method);
        self::assertSame(self::BASE_URL . '/payments/payment-0001/refund', $call->url);
        self::assertSame('Bearer token-one', $call->headers['Authorization']);
        self::assertSame(self::MERCHANT_ID, $call->headers['merchant-id']);
        // json_encode writes 10.0 as 10: the same number on the wire.
        self::assertSame(
            '{"idempotency_key":"order-1042-refund-1","amount":10}',
            $call->body,
        );
        self::assertSame('refund-0001', $result['payment']['id']);
        self::assertSame('REFUNDED', $result['original_payment']['status']);
    }

    public function testRefundWithNoAmountAsksForAFullRefund(): void
    {
        $transport = new FakeTransport([FakeTransport::tokenReply(), self::refundReply()]);
        $client = $this->client($transport);

        $client->refund('payment-0001', ['idempotency_key' => 'order-1042-refund-1']);

        self::assertSame(['idempotency_key' => 'order-1042-refund-1'], $transport->bodyOf(1));
    }

    public function testRefundRefusesAMissingIdempotencyKeyAndSendsNothing(): void
    {
        $transport = new FakeTransport();
        $client = $this->client($transport);

        try {
            /** @phpstan-ignore-next-line deliberately wrong, to prove the guard */
            $client->refund('payment-0001', []);
            self::fail('Expected a DivPayError');
        } catch (DivPayError $error) {
            self::assertSame(0, $error->status);
            self::assertSame('missing_idempotency_key', $error->apiCode);
        }

        self::assertSame(0, $transport->callCount());
    }

    /**
     * A present-but-nonsense amount must never become a full refund: an explicit
     * null travels as JSON null, and DivPay reads a null amount as "all".
     *
     * @return array<string, array{mixed}>
     */
    public static function badAmounts(): array
    {
        return [
            'NAN' => [\NAN],
            'INF' => [\INF],
            '-INF' => [-\INF],
            'null' => [null],
            'numeric string' => ['10'],
            'empty string' => [''],
            'word' => ['free'],
            'zero int' => [0],
            'zero float' => [0.0],
            'negative' => [-5.0],
            'three decimals' => [10.001],
            'half a cent' => [0.005],
            'true' => [true],
            'array' => [[10]],
        ];
    }

    #[DataProvider('badAmounts')]
    public function testRefundRefusesAnAmountThatIsNotARealOneAndSendsNothing(mixed $amount): void
    {
        $transport = new FakeTransport();
        $client = $this->client($transport);

        try {
            /** @phpstan-ignore-next-line deliberately wrong, to prove the guard */
            $client->refund('payment-0001', [
                'amount' => $amount,
                'idempotency_key' => 'order-1042-refund-1',
            ]);
            self::fail('Expected a DivPayError');
        } catch (DivPayError $error) {
            self::assertSame(0, $error->status);
            self::assertSame('invalid_amount', $error->apiCode);
        }

        // Nothing was sent: not even the token call.
        self::assertSame(0, $transport->callCount());
    }

    /** @return array<string, array{int|float}> */
    public static function goodAmounts(): array
    {
        return [
            'int' => [10],
            'one cent' => [0.01],
            'one decimal' => [49.9],
            'two decimals' => [49.99],
            'large' => [123456.78],
        ];
    }

    #[DataProvider('goodAmounts')]
    public function testRefundAcceptsAmountsWithAtMostTwoDecimals(int|float $amount): void
    {
        $transport = new FakeTransport([FakeTransport::tokenReply(), self::refundReply()]);
        $client = $this->client($transport);

        $client->refund('payment-0001', [
            'amount' => $amount,
            'idempotency_key' => 'order-1042-refund-1',
        ]);

        self::assertSame(
            ['idempotency_key' => 'order-1042-refund-1', 'amount' => $amount],
            $transport->bodyOf(1),
        );
    }

    /**
     * The amount must not reach the wire as 49.899999999999999, whatever
     * serialize_precision is set to on this host.
     */
    public function testAnAmountIsWrittenAsTheShortestTextThatReadsBackTheSame(): void
    {
        $previous = ini_get('serialize_precision');
        ini_set('serialize_precision', '17');

        try {
            $transport = new FakeTransport([FakeTransport::tokenReply(), self::refundReply()]);
            $client = $this->client($transport);

            $client->refund('payment-0001', [
                'amount' => 49.9,
                'idempotency_key' => 'order-1042-refund-1',
            ]);

            self::assertStringContainsString('"amount":49.9', (string) $transport->call(1)->body);
            self::assertStringNotContainsString('49.8999', (string) $transport->call(1)->body);
        } finally {
            if ($previous !== false) {
                ini_set('serialize_precision', $previous);
            }
        }
    }

    public function testRefundRefusesAnEmptyPaymentId(): void
    {
        $client = $this->client(new FakeTransport());

        $this->expectException(DivPayError::class);
        $this->expectExceptionMessageMatches('/paymentId is required/');
        $client->refund('', ['idempotency_key' => 'order-1042-refund-1']);
    }

    public function testRefundSurfacesA404(): void
    {
        $transport = new FakeTransport([
            FakeTransport::tokenReply(),
            [404, ['statusCode' => 404, 'message' => 'Payment not found']],
        ]);
        $client = $this->client($transport);

        try {
            $client->refund('payment-nope', ['idempotency_key' => 'order-1042-refund-1']);
            self::fail('Expected a DivPayError');
        } catch (DivPayError $error) {
            self::assertSame(404, $error->status);
            self::assertSame('Payment not found', $error->getMessage());
        }
    }

    public function testRefundRefreshesOnceAndRetriesOn401WithTheSameBody(): void
    {
        $transport = new FakeTransport([
            FakeTransport::tokenReply(3600, 'token-one'),
            [401, ['statusCode' => 401, 'message' => 'Token expired']],
            FakeTransport::tokenReply(3600, 'token-two'),
            self::refundReply(),
        ]);
        $client = $this->client($transport);

        $client->refund('payment-0001', ['idempotency_key' => 'order-1042-refund-1']);

        self::assertSame(4, $transport->callCount());
        // The retry must carry the same body, so the key cannot refund twice.
        self::assertSame(['idempotency_key' => 'order-1042-refund-1'], $transport->bodyOf(3));
    }
}
