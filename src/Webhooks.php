<?php

declare(strict_types=1);

namespace DivPay;

/** Signature checking for the webhooks DivPay sends your server. */
final class Webhooks
{
    /** How far the signed time `t` may be from now, in seconds, by default. */
    public const DEFAULT_TOLERANCE_SECONDS = 300;

    /** The header that carries the signature. */
    public const SIGNATURE_HEADER = 'DivPay-Signature';

    private function __construct()
    {
    }

    /**
     * True when $signature is a DivPay-Signature DivPay would have sent for
     * this body and secret, and its signed time `t` is within
     * $toleranceSeconds of now.
     *
     * $signature is the header value, or an array of headers: getallheaders(),
     * a PSR-7 getHeaders(), or $_SERVER (read as HTTP_DIVPAY_SIGNATURE).
     *
     * The header looks like `t=1764598329,v1=5257a8…`. Each v1 is the hex
     * HMAC-SHA256 of "<t>.<raw body>" keyed with your endpoint secret
     * (whsec_…). Right after you roll the secret DivPay adds a second v1
     * signed with the old one; a match with either is accepted.
     *
     * Pass the body exactly as it arrived (`file_get_contents('php://input')`).
     * Decoding and re-encoding the JSON changes the bytes and the signature
     * will not match.
     *
     * $toleranceSeconds (default 300): `t` is signed with the body and set
     * freshly on every delivery attempt, retries included, so an older `t` is
     * a replay of a captured delivery. 0 or null turns the age check off (for
     * a recorded body in a test).
     *
     * @param string|array<string, mixed>|null $signature
     *
     * @throws DivPayError when no secret is given or the tolerance is not valid
     */
    public static function verify(
        string $rawBody,
        string|array|null $signature,
        #[\SensitiveParameter]
        string $secret,
        int|float|null $toleranceSeconds = self::DEFAULT_TOLERANCE_SECONDS,
    ): bool {
        if ($secret === '') {
            throw new DivPayError(
                0,
                'Webhook checks need the endpoint secret (whsec_…) DivPay gave you.',
                'missing_webhook_secret',
            );
        }
        self::requireTolerance($toleranceSeconds);

        $header = self::headerValue($signature);
        if ($header === null) {
            return false;
        }

        $t = null;
        $given = [];
        foreach (explode(',', $header) as $part) {
            $i = strpos($part, '=');
            if ($i === false || $i === 0) {
                continue;
            }
            $key = trim(substr($part, 0, $i));
            $value = trim(substr($part, $i + 1));
            if ($key === 't' && preg_match('/^\d{1,15}$/', $value) === 1) {
                $t = (int) $value;
            } elseif ($key === 'v1' && $value !== '') {
                $given[] = $value;
            }
        }
        if ($t === null || $given === []) {
            return false;
        }

        if ($toleranceSeconds !== null && $toleranceSeconds != 0 && abs(time() - $t) > $toleranceSeconds) {
            return false;
        }

        $expected = hash_hmac('sha256', $t . '.' . $rawBody, $secret);
        foreach ($given as $candidate) {
            // hash_equals compares in constant time and is safe on a length mismatch.
            if (hash_equals($expected, $candidate)) {
                return true;
            }
        }

        return false;
    }

    /**
     * verify(), then the decoded event, or a DivPayError:
     *
     * - `invalid_signature`: no DivPay-Signature, a wrong one, or one too old.
     *   Answer 401 and do nothing else.
     * - `invalid_json`: signed, but not a DivPay event.
     *
     * Then, in your handler: ignore a repeat by `$event['id']` (evt_…, the same
     * for every delivery of one event and for every event type); check that
     * `$event['data']['object']` belongs to you (external_reference, amount,
     * currency); answer 200 to an event type you do not handle.
     *
     * @param string|array<string, mixed>|null $signature
     *
     * @return array<string, mixed>
     *
     * @throws DivPayError
     */
    public static function parse(
        string $rawBody,
        string|array|null $signature,
        #[\SensitiveParameter]
        string $secret,
        int|float|null $toleranceSeconds = self::DEFAULT_TOLERANCE_SECONDS,
    ): array {
        if (!self::verify($rawBody, $signature, $secret, $toleranceSeconds)) {
            throw new DivPayError(
                0,
                'The DivPay-Signature header does not match this body, or it is too old. Answer '
                . '401 and do nothing else.',
                'invalid_signature',
            );
        }

        $decoded = json_decode($rawBody, true);
        if (!\is_array($decoded) || array_is_list($decoded)) {
            throw new DivPayError(
                0,
                'The webhook body passed the signature check but is not a JSON object.',
                'invalid_json',
            );
        }
        if (
            !\is_string($decoded['id'] ?? null)
            || !\is_string($decoded['type'] ?? null)
            || !\is_array($decoded['data'] ?? null)
            || !\is_array($decoded['data']['object'] ?? null)
        ) {
            throw new DivPayError(
                0,
                'The webhook body is not a DivPay event (id, type, data.object). If your endpoint '
                . 'was carried over from before webhook endpoints, add a new endpoint on the '
                . 'Developers page.',
                'invalid_json',
            );
        }

        return $decoded;
    }

    /**
     * @param string|array<string, mixed>|null $signature
     */
    private static function headerValue(string|array|null $signature): ?string
    {
        $value = $signature;
        if (\is_array($value) && !array_is_list($value)) {
            $found = null;
            foreach ($value as $key => $inner) {
                $name = strtolower((string) $key);
                if ($name === 'divpay-signature' || $name === 'http_divpay_signature') {
                    $found = $inner;
                    break;
                }
            }
            $value = $found;
        }
        if (\is_array($value)) {
            $value = $value[0] ?? null;
        }

        return \is_string($value) && $value !== '' ? $value : null;
    }

    /** @throws DivPayError */
    private static function requireTolerance(int|float|null $toleranceSeconds): void
    {
        if ($toleranceSeconds === null || $toleranceSeconds == 0) {
            return;
        }
        if ($toleranceSeconds < 0 || (\is_float($toleranceSeconds) && !is_finite($toleranceSeconds))) {
            throw new DivPayError(
                0,
                'toleranceSeconds must be a positive number of seconds, or 0 or null to turn the '
                . 'age check off.',
                'invalid_options',
            );
        }
    }
}
