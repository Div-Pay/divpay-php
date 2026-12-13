<?php

declare(strict_types=1);

namespace DivPay\Http;

/** One answer. The body stays text; the client decodes the JSON itself. */
final class HttpResponse
{
    public function __construct(
        public readonly int $status,
        public readonly string $body,
    ) {
    }
}
