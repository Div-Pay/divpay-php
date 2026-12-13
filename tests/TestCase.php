<?php

declare(strict_types=1);

namespace DivPay\Tests;

use DivPay\DivPayClient;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;

abstract class TestCase extends PHPUnitTestCase
{
    protected const BASE_URL = 'https://divpay.example.test/api/v1';
    protected const MERCHANT_ID = 'dp_mer_PLACEHOLDER';
    protected const API_KEY = 'sk_test_PLACEHOLDER';

    protected function client(FakeTransport $transport, ?string $baseUrl = null, float $timeout = 30.0): DivPayClient
    {
        return new DivPayClient(
            baseUrl: $baseUrl ?? self::BASE_URL,
            merchantId: self::MERCHANT_ID,
            apiKey: self::API_KEY,
            timeout: $timeout,
            transport: $transport,
        );
    }

    /** @return array<string, mixed> */
    protected function checkoutParams(array $over = []): array
    {
        return array_merge([
            'external_reference' => 'ORDER-1042',
            'idempotency_key' => 'order-1042-pay-1',
            'amount' => 49.9,
        ], $over);
    }
}
