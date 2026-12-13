<?php

declare(strict_types=1);

namespace DivPay\Http;

/**
 * The one seam between this SDK and the network. Pass your own in tests, or to
 * put the calls through a proxy or your own retry policy.
 */
interface HttpTransport
{
    /** @throws \DivPay\DivPayError when the call could not be sent at all. */
    public function request(HttpRequest $request): HttpResponse;
}
