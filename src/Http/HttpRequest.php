<?php

declare(strict_types=1);

namespace DivPay\Http;

use DivPay\DivPayError;

/** One outgoing call, as the client hands it to a transport. */
final class HttpRequest
{
    /**
     * @param 'GET'|'POST'|'PATCH'|'DELETE' $method
     * @param array<string, string>   $headers
     * @param string|null             $body    JSON text, or null when the call has no body
     * @param float                   $timeout Seconds
     *
     * @throws DivPayError when a header name or value holds a CR or an LF
     */
    public function __construct(
        public readonly string $method,
        public readonly string $url,
        public readonly array $headers,
        public readonly ?string $body = null,
        public readonly float $timeout = 30.0,
    ) {
        // A CR or an LF in a header would end its line and let whatever follows
        // be read as headers of its own. Refuse it before curl ever sees it.
        foreach ($this->headers as $name => $value) {
            if (strpbrk((string) $name, "\r\n") !== false || strpbrk((string) $value, "\r\n") !== false) {
                throw new DivPayError(
                    0,
                    'A header name or value must not contain a carriage return or a line feed '
                    . '(header "' . (string) preg_replace('/[^\x20-\x7E]/', '?', (string) $name) . '").',
                    'invalid_header',
                );
            }
        }
    }

    /** The headers as curl wants them: a list of "Name: value" lines. */
    public function headerLines(): array
    {
        $lines = [];
        foreach ($this->headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }

        return $lines;
    }
}
