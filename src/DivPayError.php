<?php

declare(strict_types=1);

namespace DivPay;

use RuntimeException;

/**
 * Every failure out of this SDK, so one catch covers them all.
 *
 * `status` is the HTTP status DivPay answered with (400, 401, 403, 404, 429,
 * 5xx), or 0 when nothing was sent: a timeout, a network fault, or a call this
 * SDK refused to make (a missing idempotency_key, for instance).
 */
final class DivPayError extends RuntimeException
{
    /** HTTP status of the answer, or 0 when the call never reached DivPay. */
    public readonly int $status;

    /** The `code` field of the error body, when DivPay sent one. */
    public readonly ?string $apiCode;

    /** The `correlation_id` of the error body; quote it when you ask about a failure. */
    public readonly ?string $correlationId;

    /** The decoded error body, or the raw text when it was not JSON. */
    public readonly mixed $body;

    public function __construct(
        int $status,
        string $message,
        ?string $apiCode = null,
        ?string $correlationId = null,
        mixed $body = null,
    ) {
        parent::__construct($message, $status);
        $this->status = $status;
        $this->apiCode = $apiCode;
        $this->correlationId = $correlationId;
        $this->body = $body;
    }

    /** True when the fault is DivPay's and the same idempotency_key may be retried. */
    public function isRetryable(): bool
    {
        return $this->status === 0 || $this->status === 429 || $this->status >= 500;
    }
}
