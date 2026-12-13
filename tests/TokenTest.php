<?php

declare(strict_types=1);

namespace DivPay\Tests;

use DivPay\DivPayClient;
use DivPay\DivPayError;

final class TokenTest extends TestCase
{
    public function testExchangesTheApiKeyAtAuthToken(): void
    {
        $transport = new FakeTransport([FakeTransport::tokenReply(), FakeTransport::linkReply()]);
        $client = $this->client($transport);

        $client->createCheckout($this->checkoutParams());

        $token = $transport->call(0);
        self::assertSame('POST', $token->method);
        self::assertSame(self::BASE_URL . '/auth/token', $token->url);
        self::assertSame(self::MERCHANT_ID, $token->headers['merchant-id']);
        self::assertSame('application/json', $token->headers['Content-Type']);
        self::assertSame('divpay-php/0.2.0', $token->headers['User-Agent']);
        self::assertArrayNotHasKey('Authorization', $token->headers);
        self::assertSame(
            ['grant_type' => 'api_key', 'api_key' => self::API_KEY],
            $transport->bodyOf(0),
        );
    }

    public function testCachesTheTokenAcrossCalls(): void
    {
        $transport = new FakeTransport([
            FakeTransport::tokenReply(),
            FakeTransport::linkReply(),
            FakeTransport::linkReply(),
        ]);
        $client = $this->client($transport);

        $client->createCheckout($this->checkoutParams());
        $client->createCheckout($this->checkoutParams(['idempotency_key' => 'order-1042-pay-2']));

        self::assertCount(1, $transport->tokenCalls());
    }

    public function testFetchesANewTokenInsideTheRefreshWindow(): void
    {
        // 45 s of life is less than the 60 s skew, so the token is never reused.
        $transport = new FakeTransport([
            FakeTransport::tokenReply(45, 'token-one'),
            FakeTransport::linkReply(),
            FakeTransport::tokenReply(45, 'token-two'),
            FakeTransport::linkReply(),
        ]);
        $client = $this->client($transport);

        $client->createCheckout($this->checkoutParams());
        $client->createCheckout($this->checkoutParams(['idempotency_key' => 'order-1042-pay-2']));

        self::assertCount(2, $transport->tokenCalls());
        self::assertSame('Bearer token-two', $transport->call(3)->headers['Authorization']);
    }

    public function testRefreshesOnceAndRetriesOnceOn401(): void
    {
        $transport = new FakeTransport([
            FakeTransport::tokenReply(3600, 'token-one'),
            [401, ['statusCode' => 401, 'message' => 'Token expired']],
            FakeTransport::tokenReply(3600, 'token-two'),
            FakeTransport::linkReply(),
        ]);
        $client = $this->client($transport);

        $link = $client->createCheckout($this->checkoutParams());

        self::assertSame('link-0001', $link['id']);
        self::assertSame(4, $transport->callCount());
        self::assertSame('Bearer token-one', $transport->call(1)->headers['Authorization']);
        self::assertSame('Bearer token-two', $transport->call(3)->headers['Authorization']);
    }

    public function testASecond401IsRaisedNotRetriedAgain(): void
    {
        $transport = new FakeTransport([
            FakeTransport::tokenReply(3600, 'token-one'),
            [401, ['statusCode' => 401, 'message' => 'Token expired']],
            FakeTransport::tokenReply(3600, 'token-two'),
            [401, ['statusCode' => 401, 'message' => 'Invalid token for this merchant']],
        ]);
        $client = $this->client($transport);

        try {
            $client->createCheckout($this->checkoutParams());
            self::fail('Expected a DivPayError');
        } catch (DivPayError $error) {
            self::assertSame(401, $error->status);
            self::assertSame('Invalid token for this merchant', $error->getMessage());
        }

        self::assertSame(4, $transport->callCount());
    }

    public function testAFailedTokenExchangeRaisesTheApiMessage(): void
    {
        $transport = new FakeTransport([
            [401, ['statusCode' => 401, 'code' => 'UNAUTHORIZED', 'message' => 'Invalid API key']],
        ]);
        $client = $this->client($transport);

        try {
            $client->createCheckout($this->checkoutParams());
            self::fail('Expected a DivPayError');
        } catch (DivPayError $error) {
            self::assertSame(401, $error->status);
            self::assertSame('Invalid API key', $error->getMessage());
            self::assertSame('UNAUTHORIZED', $error->apiCode);
        }
    }

    public function testATokenAnswerWithNoAccessTokenIsAnError(): void
    {
        $transport = new FakeTransport([[200, ['token_type' => 'Bearer']]]);
        $client = $this->client($transport);

        $this->expectException(DivPayError::class);
        $this->expectExceptionMessageMatches('/no access_token/');
        $client->createCheckout($this->checkoutParams());
    }

    public function testClearTokenMakesTheNextCallFetchANewOne(): void
    {
        $transport = new FakeTransport([
            FakeTransport::tokenReply(),
            FakeTransport::linkReply(),
            FakeTransport::tokenReply(),
            FakeTransport::linkReply(),
        ]);
        $client = $this->client($transport);

        $client->createCheckout($this->checkoutParams());
        $client->clearToken();
        $client->createCheckout($this->checkoutParams(['idempotency_key' => 'order-1042-pay-2']));

        self::assertCount(2, $transport->tokenCalls());
    }

    public function testTheConstructorRefusesEmptyCredentials(): void
    {
        $this->expectException(DivPayError::class);
        $this->expectExceptionMessageMatches('/baseUrl is required/');
        new DivPayClient(
            baseUrl: '',
            merchantId: self::MERCHANT_ID,
            apiKey: self::API_KEY,
            transport: new FakeTransport(),
        );
    }

    public function testTheConstructorRefusesABlankMerchantId(): void
    {
        $this->expectException(DivPayError::class);
        $this->expectExceptionMessageMatches('/merchantId is required/');
        new DivPayClient(
            baseUrl: self::BASE_URL,
            merchantId: '   ',
            apiKey: self::API_KEY,
            transport: new FakeTransport(),
        );
    }

    public function testTheConstructorRefusesANonPositiveTimeout(): void
    {
        $this->expectException(DivPayError::class);
        $this->expectExceptionMessageMatches('/timeout must be a positive/');
        new DivPayClient(
            baseUrl: self::BASE_URL,
            merchantId: self::MERCHANT_ID,
            apiKey: self::API_KEY,
            timeout: 0.0,
            transport: new FakeTransport(),
        );
    }
}
