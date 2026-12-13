<?php

declare(strict_types=1);

namespace DivPay\Tests;

use DivPay\DivPayError;
use DivPay\Webhooks;
use PHPUnit\Framework\Attributes\DataProvider;

final class WebhooksTest extends TestCase
{
    private const SECRET = 'whsec_PLACEHOLDER_NOT_A_REAL_SECRET';
    private const OLD_SECRET = 'whsec_PLACEHOLDER_OLD_SECRET';

    /** An event body exactly as DivPay sends it (api_version 2026-12-01). */
    private const RAW = '{"id":"evt_3f1c9a2e5b7d4e0a9c412d8f","object":"event","type":"payment_link.paid",'
        . '"api_version":"2026-12-01","created":1764598329,"livemode":false,'
        . '"merchant_id":"dp_mer_PLACEHOLDER","data":{"object":{"id":"link-0001",'
        . '"object":"payment_link","external_reference":"ORDER-1042","status":"PAID",'
        . '"amount":49.9,"currency":"USD","attempt_count":1,"paid_at":"2026-12-01T14:12:08.000Z",'
        . '"payment_id":"payment-0001","metadata":{"cart_id":"c_981"}}}}';

    private static function hmac(int $t, string $body, string $secret = self::SECRET): string
    {
        return hash_hmac('sha256', $t . '.' . $body, $secret);
    }

    /** @param list<string> $secrets */
    private static function sign(string $body, ?int $t = null, array $secrets = [self::SECRET]): string
    {
        $t ??= time();
        $parts = ['t=' . $t];
        foreach ($secrets as $secret) {
            $parts[] = 'v1=' . self::hmac($t, $body, $secret);
        }

        return implode(',', $parts);
    }

    private static function assertCode(string $code, callable $fn): void
    {
        try {
            $fn();
            self::fail('Expected a DivPayError ' . $code);
        } catch (DivPayError $e) {
            self::assertSame($code, $e->apiCode);
            self::assertSame(0, $e->status);
        }
    }

    public function testVerifyAcceptsTheSignatureDivPaySends(): void
    {
        self::assertTrue(Webhooks::verify(self::RAW, self::sign(self::RAW), self::SECRET));
    }

    public function testVerifyReadsTheHeaderFromHeaderArrays(): void
    {
        $sig = self::sign(self::RAW);
        self::assertTrue(Webhooks::verify(self::RAW, ['DivPay-Signature' => $sig], self::SECRET));
        self::assertTrue(Webhooks::verify(self::RAW, ['divpay-signature' => [$sig]], self::SECRET));
        self::assertTrue(Webhooks::verify(self::RAW, ['HTTP_DIVPAY_SIGNATURE' => $sig], self::SECRET));
        self::assertFalse(Webhooks::verify(self::RAW, ['X-Signature' => 'sha256=x'], self::SECRET));
        self::assertFalse(Webhooks::verify(self::RAW, [], self::SECRET));
    }

    public function testVerifyAcceptsEitherSecretDuringTheGracePeriod(): void
    {
        $both = self::sign(self::RAW, null, [self::SECRET, self::OLD_SECRET]);
        self::assertTrue(Webhooks::verify(self::RAW, $both, self::SECRET));
        self::assertTrue(Webhooks::verify(self::RAW, $both, self::OLD_SECRET));
        self::assertFalse(Webhooks::verify(self::RAW, $both, 'whsec_SOMEONE_ELSE'));
    }

    public function testVerifyRejectsAWrongSecretAChangedBodyAndAChangedTime(): void
    {
        self::assertFalse(Webhooks::verify(self::RAW, self::sign(self::RAW, null, ['whsec_OTHER']), self::SECRET));
        self::assertFalse(Webhooks::verify(str_replace('49.9', '0.9', self::RAW), self::sign(self::RAW), self::SECRET));
        $reEncoded = (string) json_encode(json_decode(self::RAW, true), \JSON_PRETTY_PRINT);
        self::assertFalse(Webhooks::verify($reEncoded, self::sign(self::RAW), self::SECRET));
        $t = time();
        self::assertFalse(Webhooks::verify(self::RAW, 't=' . ($t + 1) . ',v1=' . self::hmac($t, self::RAW), self::SECRET));
    }

    /** @return array<string, array{?string}> */
    public static function badHeaders(): array
    {
        $t = time();
        $h = self::hmac($t, self::RAW);

        return [
            'null' => [null],
            'empty' => [''],
            'garbage' => ['not-a-signature'],
            'old body-only scheme' => ['sha256=' . hash_hmac('sha256', self::RAW, self::SECRET)],
            'no time' => ['v1=' . $h],
            'no signature' => ['t=' . $t],
            'fractional time' => ['t=' . $t . '.5,v1=' . $h],
            'word time' => ['t=abc,v1=' . $h],
            'other scheme' => ['t=' . $t . ',v0=' . $h],
        ];
    }

    #[DataProvider('badHeaders')]
    public function testVerifyRejectsAMissingOrMalformedHeader(?string $header): void
    {
        self::assertFalse(Webhooks::verify(self::RAW, $header, self::SECRET));
    }

    public function testVerifyRefusesToRunWithoutASecret(): void
    {
        self::assertCode('missing_webhook_secret', fn () => Webhooks::verify(self::RAW, self::sign(self::RAW), ''));
    }

    /** @return array<string, array{int}> */
    public static function freshEnoughAges(): array
    {
        return ['now' => [0], 'two minutes ago' => [120], 'two minutes ahead' => [-120], 'just inside' => [299]];
    }

    #[DataProvider('freshEnoughAges')]
    public function testADeliveryInsideTheWindowIsAccepted(int $secondsAgo): void
    {
        self::assertTrue(Webhooks::verify(self::RAW, self::sign(self::RAW, time() - $secondsAgo), self::SECRET));
    }

    /** @return array<string, array{int}> */
    public static function staleAges(): array
    {
        return ['just outside' => [302], 'a day old' => [86400], 'far ahead' => [-900]];
    }

    #[DataProvider('staleAges')]
    public function testADeliveryOutsideTheWindowIsRefused(int $secondsAgo): void
    {
        $sig = self::sign(self::RAW, time() - $secondsAgo);
        self::assertFalse(Webhooks::verify(self::RAW, $sig, self::SECRET));
        self::assertCode('invalid_signature', fn () => Webhooks::parse(self::RAW, $sig, self::SECRET));
    }

    public function testAToleranceOfItsOwnAndZeroOrNull(): void
    {
        $old = self::sign(self::RAW, time() - 600);
        self::assertFalse(Webhooks::verify(self::RAW, $old, self::SECRET, 300));
        self::assertTrue(Webhooks::verify(self::RAW, $old, self::SECRET, 900));
        $ancient = self::sign(self::RAW, time() - 86400 * 30);
        self::assertTrue(Webhooks::verify(self::RAW, $ancient, self::SECRET, 0));
        self::assertTrue(Webhooks::verify(self::RAW, $ancient, self::SECRET, null));
    }

    public function testABadToleranceIsRefused(): void
    {
        self::assertCode('invalid_options', fn () => Webhooks::parse(self::RAW, self::sign(self::RAW), self::SECRET, -1));
        self::assertCode('invalid_options', fn () => Webhooks::parse(self::RAW, self::sign(self::RAW), self::SECRET, \INF));
    }

    public function testParseReturnsTheEvent(): void
    {
        $event = Webhooks::parse(self::RAW, self::sign(self::RAW), self::SECRET);
        self::assertSame('evt_3f1c9a2e5b7d4e0a9c412d8f', $event['id']);
        self::assertSame('payment_link.paid', $event['type']);
        self::assertSame('ORDER-1042', $event['data']['object']['external_reference']);
        self::assertSame(49.9, $event['data']['object']['amount']);
        self::assertSame(['cart_id' => 'c_981'], $event['data']['object']['metadata']);
    }

    public function testParseThrowsOnABadSignature(): void
    {
        self::assertCode('invalid_signature', fn () => Webhooks::parse(self::RAW, 't=' . time() . ',v1=deadbeef', self::SECRET));
        self::assertCode('invalid_signature', fn () => Webhooks::parse(self::RAW, null, self::SECRET));
    }

    /** @return array<string, array{string}> */
    public static function notEvents(): array
    {
        return [
            'not json' => ['this is not json'],
            'a list' => ['[1,2,3]'],
            'the old body format' => ['{"event":"payment_link.paid","timestamp":"2026-12-01T14:12:09.000Z","idempotency_key":"k","data":{}}'],
            'no object' => ['{"id":"evt_1","type":"payment.completed","data":{}}'],
        ];
    }

    #[DataProvider('notEvents')]
    public function testParseThrowsWhenASignedBodyIsNotAnEvent(string $body): void
    {
        self::assertCode('invalid_json', fn () => Webhooks::parse($body, self::sign($body), self::SECRET));
    }

    public function testTheClientExposesBothAsMethods(): void
    {
        $client = $this->client(new FakeTransport());
        self::assertTrue($client->verifyWebhook(self::RAW, self::sign(self::RAW), self::SECRET));
        $old = self::sign(self::RAW, time() - 3600);
        self::assertCode('invalid_signature', fn () => $client->parseWebhook(self::RAW, $old, self::SECRET));
        self::assertSame('payment_link.paid', $client->parseWebhook(self::RAW, $old, self::SECRET, null)['type']);
    }
}
