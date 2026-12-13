<?php

declare(strict_types=1);

namespace DivPay\Tests;

use DivPay\Http\HttpRequest;
use DivPay\Http\HttpResponse;
use DivPay\Http\HttpTransport;
use RuntimeException;

/**
 * A transport that answers from a queue and records what it was asked.
 * No socket is ever opened, so no test can reach a real DivPay host.
 */
final class FakeTransport implements HttpTransport
{
    /** @var list<HttpRequest> */
    public array $calls = [];

    /** @var list<array{int, mixed}> */
    private array $replies;

    /**
     * @param list<array{int, mixed}> $replies [status, body]; an array body is
     *                                         JSON-encoded, a string is sent as it is
     */
    public function __construct(array $replies = [])
    {
        $this->replies = $replies;
    }

    public function request(HttpRequest $request): HttpResponse
    {
        $this->calls[] = $request;

        if ($this->replies === []) {
            throw new RuntimeException(
                \sprintf('FakeTransport ran out of replies at %s %s', $request->method, $request->url),
            );
        }

        [$status, $body] = array_shift($this->replies);
        $text = match (true) {
            $body === null => '',
            \is_string($body) => $body,
            default => json_encode($body, \JSON_UNESCAPED_SLASHES),
        };

        return new HttpResponse($status, (string) $text);
    }

    public function callCount(): int
    {
        return \count($this->calls);
    }

    public function call(int $index): HttpRequest
    {
        if (!isset($this->calls[$index])) {
            throw new RuntimeException('No call at index ' . $index);
        }

        return $this->calls[$index];
    }

    /** @return array<string, mixed> */
    public function bodyOf(int $index): array
    {
        $body = $this->call($index)->body ?? '';
        $decoded = json_decode($body, true);

        return \is_array($decoded) ? $decoded : [];
    }

    /** @return list<HttpRequest> */
    public function tokenCalls(): array
    {
        return array_values(array_filter(
            $this->calls,
            static fn (HttpRequest $r): bool => str_ends_with($r->url, '/auth/token'),
        ));
    }

    /** @return array{int, mixed} */
    public static function tokenReply(int $expiresIn = 3600, string $accessToken = 'token-one'): array
    {
        return [200, [
            'access_token' => $accessToken,
            'token_type' => 'Bearer',
            'expires_in' => $expiresIn,
        ]];
    }

    /**
     * @param array<string, mixed> $over
     *
     * @return array{int, mixed}
     */
    public static function linkReply(array $over = []): array
    {
        return [201, array_merge([
            'id' => 'link-0001',
            'pay_url' => 'https://pay.example-divpay.test/pay/link-0001',
            'status' => 'PENDING',
            'external_reference' => 'ORDER-1042',
            'amount' => 49.9,
            'currency' => 'USD',
            'expires_at' => '2026-12-01T15:00:00.000Z',
            'paid_at' => null,
            'payment_id' => null,
        ], $over)];
    }
}
