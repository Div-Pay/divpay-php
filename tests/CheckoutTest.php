<?php

declare(strict_types=1);

namespace DivPay\Tests;

use DivPay\DivPayError;
use PHPUnit\Framework\Attributes\DataProvider;

final class CheckoutTest extends TestCase
{
    /** @return array<string, mixed> */
    private function fullParams(): array
    {
        return [
            'external_reference' => 'ORDER-1042',
            'idempotency_key' => 'order-1042-pay-1',
            'amount' => 49.9,
            'currency' => 'USD',
            'title' => 'Order 1042',
            'return_url' => 'https://shop.example.com/checkout/complete',
            'cancel_url' => 'https://shop.example.com/cart',
            'expires_in_minutes' => 60,
            'metadata' => ['cart_id' => 'c_981'],
        ];
    }

    public function testCreateCheckoutPostsTheFieldsWithBothHeaders(): void
    {
        $transport = new FakeTransport([FakeTransport::tokenReply(), FakeTransport::linkReply()]);
        $client = $this->client($transport);

        $link = $client->createCheckout($this->fullParams());

        $call = $transport->call(1);
        self::assertSame('POST', $call->method);
        self::assertSame(self::BASE_URL . '/payment-links', $call->url);
        self::assertSame('Bearer token-one', $call->headers['Authorization']);
        self::assertSame(self::MERCHANT_ID, $call->headers['merchant-id']);
        self::assertSame('application/json', $call->headers['Content-Type']);
        self::assertSame('divpay-php/0.2.0', $call->headers['User-Agent']);
        self::assertSame($this->fullParams(), $transport->bodyOf(1));

        self::assertSame('link-0001', $link['id']);
        self::assertSame('https://pay.example-divpay.test/pay/link-0001', $link['pay_url']);
        self::assertSame('PENDING', $link['status']);
        self::assertNull($link['payment_id']);
    }

    public function testCreateCheckoutSendsNoFieldTheCallerDidNotGive(): void
    {
        $transport = new FakeTransport([FakeTransport::tokenReply(), FakeTransport::linkReply()]);
        $client = $this->client($transport);

        $client->createCheckout($this->checkoutParams());

        $keys = array_keys($transport->bodyOf(1));
        sort($keys);
        self::assertSame(['amount', 'external_reference', 'idempotency_key'], $keys);
    }

    public function testCreateCheckoutRefusesAMissingIdempotencyKeyAndSendsNothing(): void
    {
        $transport = new FakeTransport();
        $client = $this->client($transport);

        try {
            $client->createCheckout(['external_reference' => 'ORDER-1', 'amount' => 5.0]);
            self::fail('Expected a DivPayError');
        } catch (DivPayError $error) {
            self::assertSame(0, $error->status);
            self::assertSame('missing_idempotency_key', $error->apiCode);
            self::assertMatchesRegularExpression('/idempotency_key/', $error->getMessage());
        }

        self::assertSame(0, $transport->callCount());
    }

    public function testCreateCheckoutRefusesABlankIdempotencyKey(): void
    {
        $client = $this->client(new FakeTransport());

        $this->expectException(DivPayError::class);
        $client->createCheckout($this->checkoutParams(['idempotency_key' => '   ']));
    }

    public function testCreateCheckoutRefusesAMissingExternalReference(): void
    {
        $client = $this->client(new FakeTransport());

        $this->expectException(DivPayError::class);
        $this->expectExceptionMessageMatches('/external_reference/');
        $client->createCheckout($this->checkoutParams(['external_reference' => '']));
    }

    public function testCreateCheckoutRefusesANonNumericAmount(): void
    {
        $client = $this->client(new FakeTransport());

        $this->expectException(DivPayError::class);
        $this->expectExceptionMessageMatches('/amount must be a number/');
        $client->createCheckout($this->checkoutParams(['amount' => 'free']));
    }

    /** @return array<string, array{mixed}> */
    public static function badAmounts(): array
    {
        return [
            'NAN' => [\NAN],
            'INF' => [\INF],
            'null' => [null],
            'numeric string' => ['49.90'],
            'zero' => [0],
            'negative' => [-5.0],
            'three decimals' => [49.999],
            'array' => [[49.9]],
        ];
    }

    #[DataProvider('badAmounts')]
    public function testCreateCheckoutRefusesAnAmountThatIsNotARealOneAndSendsNothing(mixed $amount): void
    {
        $transport = new FakeTransport();
        $client = $this->client($transport);

        try {
            $client->createCheckout($this->checkoutParams(['amount' => $amount]));
            self::fail('Expected a DivPayError');
        } catch (DivPayError $error) {
            self::assertSame(0, $error->status);
            self::assertSame('invalid_amount', $error->apiCode);
        }

        self::assertSame(0, $transport->callCount());
    }

    public function testCreateCheckoutRefusesAMissingAmount(): void
    {
        $params = $this->checkoutParams();
        unset($params['amount']);
        $client = $this->client(new FakeTransport());

        $this->expectException(DivPayError::class);
        $this->expectExceptionMessageMatches('/amount must be a number/');
        $client->createCheckout($params);
    }

    /** @return array<string, array{int|float}> */
    public static function goodAmounts(): array
    {
        return [
            'int' => [1],
            'one cent' => [0.01],
            'one decimal' => [49.9],
            'two decimals' => [49.99],
            'large' => [123456.78],
        ];
    }

    #[DataProvider('goodAmounts')]
    public function testCreateCheckoutAcceptsAmountsWithAtMostTwoDecimals(int|float $amount): void
    {
        $transport = new FakeTransport([FakeTransport::tokenReply(), FakeTransport::linkReply()]);
        $client = $this->client($transport);

        $client->createCheckout($this->checkoutParams(['amount' => $amount]));

        self::assertSame($amount, $transport->bodyOf(1)['amount']);
    }

    public function testGetCheckoutReadsTheLinkById(): void
    {
        $transport = new FakeTransport([
            FakeTransport::tokenReply(),
            [200, [
                'id' => 'link-0001',
                'pay_url' => 'https://pay.example-divpay.test/pay/link-0001',
                'status' => 'PAID',
                'external_reference' => 'ORDER-1042',
                'amount' => 49.9,
                'currency' => 'USD',
                'expires_at' => '2026-12-01T15:00:00.000Z',
                'paid_at' => '2026-12-01T14:12:08.000Z',
                'payment_id' => 'payment-0001',
            ]],
        ]);
        $client = $this->client($transport);

        $link = $client->getCheckout('link-0001');

        $call = $transport->call(1);
        self::assertSame('GET', $call->method);
        self::assertSame(self::BASE_URL . '/payment-links/link-0001', $call->url);
        self::assertNull($call->body);
        self::assertSame('PAID', $link['status']);
        self::assertSame('payment-0001', $link['payment_id']);
    }

    public function testGetCheckoutEscapesTheIdIntoThePath(): void
    {
        $transport = new FakeTransport([FakeTransport::tokenReply(), [200, []]]);
        $client = $this->client($transport);

        $client->getCheckout('a/../b');

        self::assertStringEndsWith('/payment-links/a%2F..%2Fb', $transport->call(1)->url);
    }

    public function testGetCheckoutRefusesAnEmptyId(): void
    {
        $client = $this->client(new FakeTransport());

        $this->expectException(DivPayError::class);
        $this->expectExceptionMessageMatches('/id is required/');
        $client->getCheckout('');
    }

    public function testA400BecomesADivPayErrorWithStatusAndMessage(): void
    {
        $transport = new FakeTransport([
            FakeTransport::tokenReply(),
            [400, [
                'statusCode' => 400,
                'code' => 'VALIDATION_FAILED',
                'message' => 'amount must be a number with at most 2 decimal places',
                'correlation_id' => 'corr-1234',
            ]],
        ]);
        $client = $this->client($transport);

        try {
            $client->createCheckout($this->checkoutParams());
            self::fail('Expected a DivPayError');
        } catch (DivPayError $error) {
            self::assertSame(400, $error->status);
            self::assertSame('amount must be a number with at most 2 decimal places', $error->getMessage());
            self::assertSame('VALIDATION_FAILED', $error->apiCode);
            self::assertSame('corr-1234', $error->correlationId);
            self::assertFalse($error->isRetryable());
        }
    }

    /**
     * @return list<array{int}>
     */
    public static function retryableStatuses(): array
    {
        return [[429], [500], [502]];
    }

    #[DataProvider('retryableStatuses')]
    public function testA429AndA5xxAreRetryable(int $status): void
    {
        $transport = new FakeTransport([
            FakeTransport::tokenReply(),
            [$status, ['statusCode' => $status, 'message' => 'later']],
        ]);
        $client = $this->client($transport);

        try {
            $client->createCheckout($this->checkoutParams());
            self::fail('Expected a DivPayError');
        } catch (DivPayError $error) {
            self::assertSame($status, $error->status);
            self::assertTrue($error->isRetryable());
        }
    }

    public function testAnErrorBodyThatIsNotJsonStillCarriesTheStatus(): void
    {
        $transport = new FakeTransport([FakeTransport::tokenReply(), [502, '<html>oops</html>']]);
        $client = $this->client($transport);

        try {
            $client->createCheckout($this->checkoutParams());
            self::fail('Expected a DivPayError');
        } catch (DivPayError $error) {
            self::assertSame(502, $error->status);
            self::assertSame('<html>oops</html>', $error->body);
        }
    }

    public function testATrailingSlashOnTheBaseUrlDoesNotDoubleUp(): void
    {
        $transport = new FakeTransport([FakeTransport::tokenReply(), FakeTransport::linkReply()]);
        $client = $this->client($transport, self::BASE_URL . '/');

        $client->createCheckout($this->checkoutParams());

        self::assertSame(self::BASE_URL . '/payment-links', $transport->call(1)->url);
    }

    public function testTheTimeoutIsHandedToTheTransport(): void
    {
        $transport = new FakeTransport([FakeTransport::tokenReply(), FakeTransport::linkReply()]);
        $client = $this->client($transport, null, 1.25);

        $client->createCheckout($this->checkoutParams());

        self::assertSame(1.25, $transport->call(0)->timeout);
        self::assertSame(1.25, $transport->call(1)->timeout);
    }
}
