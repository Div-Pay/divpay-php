<?php

declare(strict_types=1);

namespace DivPay;

use DivPay\Http\CurlTransport;
use DivPay\Http\HttpRequest;
use DivPay\Http\HttpResponse;
use DivPay\Http\HttpTransport;

/**
 * A thin client for the DivPay hosted checkout API.
 *
 * It holds the access token in memory, fetches a new one shortly before the old
 * one runs out, and on a 401 fetches one more and retries the call once.
 */
final class DivPayClient
{
    public const VERSION = '0.2.0';
    public const USER_AGENT = 'divpay-php/' . self::VERSION;

    /** A token is fetched again this many seconds before DivPay says it runs out. */
    private const REFRESH_SKEW_SECONDS = 60.0;

    /** Used only if DivPay ever answers without expires_in; a token lasts an hour. */
    private const FALLBACK_EXPIRES_IN = 3600;

    /** The only hosts this SDK will talk to over plain http. */
    private const LOCAL_HOSTS = ['localhost', '127.0.0.1', '[::1]'];

    private readonly string $baseUrl;
    private readonly HttpTransport $transport;

    private ?string $accessToken = null;

    /** Unix time up to which the cached token is used without asking again. */
    private float $tokenValidUntil = 0.0;

    /**
     * @param string $baseUrl    https://pay.div-pay.com/api/v1, for test and
     *                           live keys alike (the key decides). https only;
     *                           plain http is accepted for localhost, 127.0.0.1
     *                           and [::1] alone, so that a typo cannot send the
     *                           API key across the network in clear
     * @param string $merchantId Your merchant id, sent as the merchant-id header
     * @param string $apiKey     Your secret API key. From configuration, never in code
     * @param float  $timeout    Per-call timeout in seconds
     * @param ?HttpTransport $transport Swap the network out, in tests or behind a proxy
     */
    public function __construct(
        string $baseUrl,
        private readonly string $merchantId,
        #[\SensitiveParameter]
        private readonly string $apiKey,
        private readonly float $timeout = 30.0,
        ?HttpTransport $transport = null,
    ) {
        $this->baseUrl = self::requireSecureBaseUrl($baseUrl);
        // A CR or LF here would end the merchant-id header line and let the rest
        // be read as headers of its own.
        self::requireNoNewlines(self::requireText($merchantId, 'merchantId'), 'merchantId');
        self::requireText($apiKey, 'apiKey');

        if ($this->timeout <= 0) {
            throw new DivPayError(0, 'timeout must be a positive number of seconds.', 'invalid_options');
        }

        $this->transport = $transport ?? new CurlTransport();
    }

    /**
     * Creates a payment link. Send the payer to the pay_url that comes back, and
     * mark the order paid only from the webhook or from getCheckout().
     *
     * idempotency_key is required. This SDK will not invent one: a key it made up
     * would be different on every retry, which is exactly when the key has to be
     * the same.
     *
     * Accepted keys: external_reference, idempotency_key, amount (required), and
     * currency, title, return_url, cancel_url, expires_in_minutes, metadata.
     *
     * amount must be an int or a float (not a numeric string), finite, greater
     * than 0, with at most 2 decimals. Anything else throws invalid_amount
     * before the call is made.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed> The link: id, pay_url, status, ...
     *
     * @throws DivPayError
     */
    public function createCheckout(array $params): array
    {
        $key = $params['idempotency_key'] ?? null;
        if (!\is_string($key) || trim($key) === '') {
            throw new DivPayError(
                0,
                'createCheckout needs an idempotency_key of your own, derived from the order (for '
                . 'example "order-1042-pay-1"). It is what makes a retry answer with the same link '
                . 'instead of a second payable one, so this SDK will not generate one for you.',
                'missing_idempotency_key',
            );
        }

        $reference = $params['external_reference'] ?? null;
        if (!\is_string($reference) || trim($reference) === '') {
            throw new DivPayError(
                0,
                'createCheckout needs external_reference: your own order number.',
                'invalid_request',
            );
        }

        self::requireAmount($params['amount'] ?? null);

        return $this->call('POST', '/payment-links', $params);
    }

    /**
     * Reads a payment link, to see whether it has been paid.
     *
     * @return array<string, mixed>
     *
     * @throws DivPayError
     */
    public function getCheckout(string $id): array
    {
        self::requireText($id, 'id');

        return $this->call('GET', '/payment-links/' . rawurlencode($id));
    }

    /**
     * Closes a payment link so it can no longer be paid. The way to end a
     * reusable link.
     *
     * @return array<string, mixed>
     *
     * @throws DivPayError
     */
    public function deactivateCheckout(string $id): array
    {
        self::requireText($id, 'id');

        return $this->call('POST', '/payment-links/' . rawurlencode($id) . '/deactivate', []);
    }

    /**
     * Reads a payment as it stands now, refunds included. `order_id` is the
     * external_reference of its link and `payment_link_id` the link's id, so a
     * refund or dispute event leads back to your order.
     *
     * @return array<string, mixed>
     *
     * @throws DivPayError
     */
    public function getPayment(string $paymentId): array
    {
        self::requireText($paymentId, 'paymentId');

        return $this->call('GET', '/payments/' . rawurlencode($paymentId));
    }

    /**
     * Lists the events of the last 30 days, newest first. Page with
     * `starting_after` (the last evt_ id of the page before) while `has_more`.
     *
     * @param array{type?: string|list<string>, limit?: int, starting_after?: string} $params
     *
     * @return array<string, mixed>
     *
     * @throws DivPayError
     */
    public function listEvents(array $params = []): array
    {
        $query = [];
        if (isset($params['type'])) {
            $types = \is_array($params['type']) ? $params['type'] : [$params['type']];
            if ($types !== []) {
                $query['type'] = implode(',', $types);
            }
        }
        if (\array_key_exists('limit', $params)) {
            $limit = $params['limit'];
            if (!\is_int($limit) || $limit < 1 || $limit > 100) {
                throw new DivPayError(0, 'limit must be a whole number from 1 to 100.', 'invalid_request');
            }
            $query['limit'] = (string) $limit;
        }
        if (isset($params['starting_after'])) {
            $query['starting_after'] = self::requireText((string) $params['starting_after'], 'starting_after');
        }
        $qs = http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        return $this->call('GET', '/events' . ($qs === '' ? '' : '?' . $qs));
    }

    /**
     * Reads one event by its evt_ id.
     *
     * @return array<string, mixed>
     *
     * @throws DivPayError
     */
    public function getEvent(string $id): array
    {
        self::requireText($id, 'id');

        return $this->call('GET', '/events/' . rawurlencode($id));
    }

    /**
     * Returns money on a payment, using the payment_id from the webhook.
     *
     * A full refund is asked for by **leaving the `amount` key out of $options**.
     * If the key is there at all — even as null — it must be an int or a float
     * (not a numeric string), finite, greater than 0, with at most 2 decimals,
     * or this throws invalid_amount and sends nothing. An explicit null would
     * otherwise travel as JSON null, which DivPay reads as "refund everything".
     *
     * @param array{amount?: int|float, idempotency_key: string} $options
     *
     * @return array<string, mixed> The answer, as DivPay sent it
     *
     * @throws DivPayError
     */
    public function refund(string $paymentId, array $options): array
    {
        self::requireText($paymentId, 'paymentId');

        $key = $options['idempotency_key'] ?? null;
        if (!\is_string($key) || trim($key) === '') {
            throw new DivPayError(
                0,
                'refund needs an idempotency_key of your own (for example "order-1042-refund-1"), '
                . 'so that a retry after a timeout cannot refund twice.',
                'missing_idempotency_key',
            );
        }

        $body = ['idempotency_key' => $key];
        // The key being there at all is the caller asking for a partial refund of
        // this much, so it has to be a real amount. Only its absence means "all".
        if (\array_key_exists('amount', $options)) {
            $body['amount'] = self::requireAmount($options['amount']);
        }

        return $this->call('POST', '/payments/' . rawurlencode($paymentId) . '/refund', $body);
    }

    /**
     * Webhooks::verify() as a method, for code that already holds a client.
     *
     * @param string|array<string, mixed>|null $signature The DivPay-Signature value, or the headers
     */
    public function verifyWebhook(
        string $rawBody,
        string|array|null $signature,
        #[\SensitiveParameter]
        string $secret,
        int|float|null $toleranceSeconds = Webhooks::DEFAULT_TOLERANCE_SECONDS,
    ): bool {
        return Webhooks::verify($rawBody, $signature, $secret, $toleranceSeconds);
    }

    /**
     * Webhooks::parse() as a method, for code that already holds a client.
     *
     * $toleranceSeconds (default 300) is how far the signed time t may be
     * from now; 0 or null turns that check off.
     *
     * @param string|array<string, mixed>|null $signature The DivPay-Signature value, or the headers
     *
     * @return array<string, mixed>
     *
     * @throws DivPayError
     */
    public function parseWebhook(
        string $rawBody,
        string|array|null $signature,
        #[\SensitiveParameter]
        string $secret,
        int|float|null $toleranceSeconds = Webhooks::DEFAULT_TOLERANCE_SECONDS,
    ): array {
        return Webhooks::parse($rawBody, $signature, $secret, $toleranceSeconds);
    }

    /** Drops the cached token. The next call fetches a new one. */
    public function clearToken(): void
    {
        $this->accessToken = null;
        $this->tokenValidUntil = 0.0;
    }

    /**
     * What var_dump() and print_r() show: the addressing, never the secrets.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'baseUrl' => $this->baseUrl,
            'merchantId' => $this->merchantId,
            'timeout' => $this->timeout,
            'apiKey' => '[redacted]',
            'accessToken' => $this->accessToken === null ? null : '[redacted]',
        ];
    }

    /**
     * A client holds live credentials, so it must never reach a session, a cache
     * or a log through serialize(). Build a new one from configuration instead.
     *
     * @return array<string, mixed>
     *
     * @throws DivPayError always
     */
    public function __serialize(): array
    {
        throw new DivPayError(
            0,
            'A DivPayClient cannot be serialized: it holds your API key and access token. '
            . 'Keep the configuration and build a new client where you need one.',
            'not_serializable',
        );
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws DivPayError always
     */
    public function __unserialize(array $data): void
    {
        throw new DivPayError(
            0,
            'A DivPayClient cannot be unserialized: build one from your configuration instead.',
            'not_serializable',
        );
    }

    // --- internals ---------------------------------------------------------

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     *
     * @throws DivPayError
     */
    private function call(string $method, string $path, ?array $body = null): array
    {
        $first = $this->send($method, $path, $body, $this->token());
        if ($first->status !== 401) {
            return $this->read($first);
        }

        // The token was refused: ask for one more and try the call again, once.
        $second = $this->send($method, $path, $body, $this->token(true));

        return $this->read($second);
    }

    /** @param array<string, mixed>|null $body */
    private function send(
        string $method,
        string $path,
        ?array $body,
        #[\SensitiveParameter]
        string $accessToken,
    ): HttpResponse {
        return $this->transport->request(new HttpRequest(
            method: $method,
            url: $this->baseUrl . $path,
            headers: [
                'Authorization' => 'Bearer ' . $accessToken,
                'merchant-id' => $this->merchantId,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                'User-Agent' => self::USER_AGENT,
            ],
            body: $body === null ? null : self::encode($body),
            timeout: $this->timeout,
        ));
    }

    /** @throws DivPayError */
    private function token(bool $force = false): string
    {
        if (!$force && $this->accessToken !== null && microtime(true) < $this->tokenValidUntil) {
            return $this->accessToken;
        }

        return $this->fetchToken();
    }

    /** @throws DivPayError */
    private function fetchToken(): string
    {
        $response = $this->transport->request(new HttpRequest(
            method: 'POST',
            url: $this->baseUrl . '/auth/token',
            headers: [
                'merchant-id' => $this->merchantId,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                'User-Agent' => self::USER_AGENT,
            ],
            body: self::encode(['grant_type' => 'api_key', 'api_key' => $this->apiKey]),
            timeout: $this->timeout,
        ));

        $token = $this->read($response);
        $accessToken = $token['access_token'] ?? null;
        if (!\is_string($accessToken) || $accessToken === '') {
            throw new DivPayError(
                $response->status,
                'The DivPay token answer carried no access_token.',
                'no_access_token',
                null,
                $token,
            );
        }

        $lifetime = $token['expires_in'] ?? null;
        $seconds = (\is_int($lifetime) || \is_float($lifetime)) && $lifetime > 0
            ? (float) $lifetime
            : (float) self::FALLBACK_EXPIRES_IN;

        $this->accessToken = $accessToken;
        $this->tokenValidUntil = microtime(true) + max($seconds - self::REFRESH_SKEW_SECONDS, 0.0);

        return $accessToken;
    }

    /**
     * Turns an answer into the decoded body, or throws a DivPayError.
     *
     * @return array<string, mixed>
     *
     * @throws DivPayError
     */
    private function read(HttpResponse $response): array
    {
        $text = $response->body;
        $decoded = null;
        $decodedOk = false;
        if (trim($text) !== '') {
            $decoded = json_decode($text, true);
            $decodedOk = json_last_error() === \JSON_ERROR_NONE;
        }

        if ($response->status >= 400) {
            $record = $decodedOk && \is_array($decoded) && !array_is_list($decoded) ? $decoded : [];
            $message = $record['message'] ?? null;
            if (!\is_string($message) || $message === '') {
                $message = trim($text) !== ''
                    ? substr($text, 0, 500)
                    : \sprintf('DivPay answered %d.', $response->status);
            }
            $code = $record['code'] ?? null;
            $correlationId = $record['correlation_id'] ?? null;

            throw new DivPayError(
                $response->status,
                $message,
                \is_string($code) ? $code : null,
                \is_string($correlationId) ? $correlationId : null,
                $decodedOk ? $decoded : $text,
            );
        }

        if (trim($text) === '') {
            return [];
        }

        if (!$decodedOk || !\is_array($decoded)) {
            throw new DivPayError(
                $response->status,
                'The DivPay answer could not be read as JSON.',
                'invalid_json',
                null,
                $text,
            );
        }

        return $decoded;
    }

    /**
     * JSON for the wire.
     *
     * serialize_precision decides how PHP writes a float. On a host where it is
     * 17 (rather than the -1 PHP ships with), json_encode(49.9) writes
     * 49.899999999999999, which the API refuses as more than 2 decimals. -1 asks
     * for the shortest text that reads back as the same double, so 49.9 stays
     * "49.9". It is set for this one call and put straight back.
     *
     * @param array<string, mixed> $body
     */
    private static function encode(array $body): string
    {
        if ($body === []) {
            // An empty body is an empty JSON object, never a list.
            return '{}';
        }
        $previous = ini_get('serialize_precision');
        $changed = $previous !== false && $previous !== '-1' && ini_set('serialize_precision', '-1') !== false;

        try {
            $json = json_encode($body, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        } finally {
            if ($changed) {
                ini_set('serialize_precision', (string) $previous);
            }
        }

        if ($json === false) {
            throw new DivPayError(
                0,
                'The request body could not be encoded as JSON: ' . json_last_error_msg(),
                'invalid_request',
            );
        }

        return $json;
    }

    /**
     * Checks an amount in major units: an int or a float (never a numeric
     * string), finite, greater than 0, with at most 2 decimals.
     *
     * NAN, INF and null are refused here, before any request is made: json_encode
     * writes NAN and INF as 0 or fails, and an explicit null travels as null,
     * which DivPay reads as a full refund.
     *
     * @throws DivPayError
     */
    private static function requireAmount(mixed $amount): int|float
    {
        $numeric = \is_int($amount) || (\is_float($amount) && is_finite($amount));
        // round() compares exactly here: round(49.9, 2) is the same double as
        // 49.9, while round(1.005, 2) is 1.01 and round(0.001, 2) is 0.0. This
        // does not depend on any ini setting.
        $twoDecimals = \is_int($amount) || (\is_float($amount) && round($amount, 2) === $amount);

        if (!$numeric || !($amount > 0) || !$twoDecimals) {
            throw new DivPayError(
                0,
                'amount must be a number greater than 0, in major units with at most 2 decimals '
                . '(for example 49.90). Got ' . self::describeAmount($amount) . '. Leave the amount '
                . 'key out entirely for a full refund.',
                'invalid_amount',
            );
        }

        return $amount;
    }

    private static function describeAmount(mixed $value): string
    {
        if (\is_float($value)) {
            return match (true) {
                is_nan($value) => 'NAN',
                is_infinite($value) => $value > 0 ? 'INF' : '-INF',
                default => var_export($value, true),
            };
        }

        return match (true) {
            $value === null => 'null',
            \is_bool($value) => $value ? 'true' : 'false',
            \is_int($value) => (string) $value,
            \is_string($value) => 'the string "' . substr($value, 0, 32) . '"',
            default => get_debug_type($value),
        };
    }

    /**
     * Checks the base URL and strips any trailing slashes.
     *
     * https only: the API key travels in the token call's body, so one http://
     * typo would put it on the wire in clear. Plain http is allowed for a local
     * address alone, where there is no network to listen on.
     *
     * @throws DivPayError
     */
    private static function requireSecureBaseUrl(string $baseUrl): string
    {
        $text = self::requireNoNewlines(self::requireText($baseUrl, 'baseUrl'), 'baseUrl');

        $parts = parse_url($text);
        $scheme = \is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
        $host = \is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';

        if ($scheme === '' || $host === '') {
            throw new DivPayError(
                0,
                'baseUrl must be an absolute URL, for example https://pay.div-pay.com/api/v1 '
                . '(got "' . $text . '").',
                'invalid_base_url',
            );
        }

        if ($scheme === 'https' || ($scheme === 'http' && \in_array($host, self::LOCAL_HOSTS, true))) {
            return rtrim($text, '/');
        }

        throw new DivPayError(
            0,
            'baseUrl must use https (got "' . $scheme . '://' . $host . '"). Plain http would send '
            . 'your API key in clear text; it is accepted only for localhost, 127.0.0.1 and [::1].',
            'invalid_base_url',
        );
    }

    /** @throws DivPayError when $value holds a CR or an LF */
    private static function requireNoNewlines(string $value, string $name): string
    {
        if (strpbrk($value, "\r\n") !== false) {
            throw new DivPayError(
                0,
                $name . ' must not contain a carriage return or a line feed: it would end the '
                . 'header line and let the rest be read as headers of its own.',
                'invalid_options',
            );
        }

        return $value;
    }

    private static function requireText(string $value, string $name): string
    {
        if (trim($value) === '') {
            throw new DivPayError(
                0,
                $name . ' is required and must be a non-empty string.',
                'invalid_options',
            );
        }

        return $value;
    }
}
