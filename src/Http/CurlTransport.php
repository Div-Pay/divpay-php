<?php

declare(strict_types=1);

namespace DivPay\Http;

use DivPay\DivPayError;

/** The default transport: ext-curl. */
final class CurlTransport implements HttpTransport
{
    public function request(HttpRequest $request): HttpResponse
    {
        if (!\function_exists('curl_init')) {
            throw new DivPayError(
                0,
                'ext-curl is not loaded. Enable it, or construct the client with your own transport.',
                'no_curl',
            );
        }

        $handle = curl_init();
        if ($handle === false) {
            throw new DivPayError(0, 'curl_init failed.', 'no_curl');
        }

        // Whole seconds for curl's timeout; keep at least one.
        $timeoutMs = (int) round($request->timeout * 1000);

        $options = [
            CURLOPT_URL => $request->url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $request->headerLines(),
            CURLOPT_TIMEOUT_MS => max($timeoutMs, 1),
            CURLOPT_CONNECTTIMEOUT_MS => max(min($timeoutMs, 10_000), 1),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];

        if ($request->method === 'POST') {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $request->body ?? '';
        } else {
            $options[CURLOPT_CUSTOMREQUEST] = $request->method;
            // PATCH carries a body; GET and DELETE have none.
            if ($request->body !== null) {
                $options[CURLOPT_POSTFIELDS] = $request->body;
            }
        }

        curl_setopt_array($handle, $options);

        $body = curl_exec($handle);
        $errno = curl_errno($handle);
        $error = curl_error($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);

        if ($body === false || $errno !== 0) {
            $timedOut = $errno === CURLE_OPERATION_TIMEOUTED;

            throw new DivPayError(
                0,
                $timedOut
                    ? \sprintf('The DivPay call timed out after %.3f s.', $request->timeout)
                    : 'The DivPay call could not be sent: ' . ($error !== '' ? $error : 'curl error ' . $errno),
                $timedOut ? 'timeout' : 'network_error',
            );
        }

        return new HttpResponse($status, (string) $body);
    }
}
