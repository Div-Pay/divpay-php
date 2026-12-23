# divpay/divpay-php

The server-side library for DivPay checkout. PHP 8.1 or newer, `ext-curl` and
`ext-json`, no other runtime dependencies.

It covers the access token, payment links (create, read, deactivate),
payments (read, refund), events (list, read) and webhook verification.

Guides: https://div-pay.com/developers · API reference: https://pay.div-pay.com/api/docs

## Install

```bash
composer require divpay/divpay-php
```

Call DivPay from your **server** only. The API key and the webhook secret belong
in configuration, never in a browser, an app, or your source.

## Quickstart

```php
use DivPay\DivPayClient;
use DivPay\Webhooks;

$divpay = new DivPayClient(
    baseUrl: 'https://pay.div-pay.com/api/v1',  // the same for test and live keys
    merchantId: getenv('DIVPAY_MERCHANT_ID'),  // dp_mer_...
    apiKey: getenv('DIVPAY_API_KEY'),          // sk_test_... or sk_live_...
);

// 1. Create the checkout from the order on your server, then send the payer there.
$order = load_order($_POST['order_id']);                   // amount comes from your order
$link = $divpay->createCheckout([
    'external_reference' => $order['id'],
    'idempotency_key'    => $order['id'] . '-pay-1',       // required; derive it from the order
    'amount'             => $order['total'],
    'currency'           => 'USD',
    'return_url'         => 'https://shop.example.com/checkout/complete',
    'cancel_url'         => 'https://shop.example.com/cart',
    'expires_in_minutes' => 60,
]);
save_link_id($order['id'], $link['id']);
header('Location: ' . $link['pay_url'], true, 303);        // 2. the payer pays on DivPay's page

// 3. The webhook is the proof of payment (this part is your webhook endpoint).
$raw = file_get_contents('php://input');                   // the raw body, never a re-encoded one
try {
    // Checks the DivPay-Signature header and refuses one older than 300 s (a replay).
    $event = Webhooks::parse($raw, $_SERVER, getenv('DIVPAY_WEBHOOK_SECRET'));
} catch (\DivPay\DivPayError $e) {
    http_response_code(401);
    exit;
}
if (already_handled($event['id'])) { http_response_code(200); exit; } // evt_..., same on every retry
if ($event['type'] === 'payment_link.paid') {
    $link = $event['data']['object'];
    mark_order_paid($link['external_reference'], $link['payment_id'], $link['amount'], $link['currency']);
}
http_response_code(200);                                   // answer fast; do slow work after

// 4. Refund later, with the payment_id from the webhook.
$divpay->refund($paymentId, ['amount' => 10.00, 'idempotency_key' => $orderId . '-refund-1']);
```

## Webhooks

Add an endpoint on **Settings → Developers** in the DivPay dashboard, pick its
events, and copy its secret (`whsec_…`). Every event arrives as
`{ "id": "evt_…", "object": "event", "type": "…", "api_version": "2026-12-01",
"created": <unix seconds>, "livemode": true|false, "merchant_id": "dp_mer_…",
"data": { "object": { … } } }`.

### The webhook is the proof of payment, not the return URL

A payer arriving on your `return_url` proves nothing: anyone can open that URL
with those query parameters. Mark an order paid only from a verified webhook,
or from `getCheckout($id)` coming back `PAID`.

### Verify the raw body

Pass the body **exactly as it arrived**: `file_get_contents('php://input')`.
Decoding and re-encoding the JSON changes the bytes and the signature no longer
matches. Then check that `external_reference`, `amount` and `currency` are what
your order expects.

### What the signature is

`DivPay-Signature: t=<unix seconds>,v1=<hex HMAC-SHA256 of "<t>.<raw body>">`,
keyed with the endpoint secret. Right after you roll the secret, a second `v1`
signed with the old one is added; a match with either is accepted. `t` is
signed with the body and set freshly on every delivery attempt, so
`Webhooks::parse()` refuses a `t` more than 300 seconds from now: a captured
delivery cannot be replayed later. Pass the header value, `getallheaders()`,
a PSR-7 `getHeaders()` or `$_SERVER`.

### Ignore repeats by the event `id`

A delivery that does not get a 2xx within 10 seconds is retried, for about
three days. Every delivery of one event has the same `id` (`evt_…`), for every
event type. If you have handled it, answer 200 and stop.

### Which event for what

| You want to | Event | Find your order by |
|---|---|---|
| Grant what was bought | `payment_link.paid` | `data.object.external_reference`, `metadata` |
| See a refund (API or dashboard) | `payment.refunded` | `data.object.order_id` (your `external_reference`) or `payment_link_id`; `refunded_amount`, `refund_id` |
| See a chargeback | `dispute.created` / `.updated` / `.closed` | `data.object.payment_id`, then `getPayment($paymentId)` |

A link payment also sends `payment.completed` to an endpoint subscribed to it.
The two are separate events and may arrive in either order: handle one of
them. Answer 200 to any event type you do not handle; new ones may be added.

Missed something during an outage? `listEvents()` returns every event of the
last 30 days.

## API

### `new DivPayClient(baseUrl, merchantId, apiKey, timeout = 30.0, transport = null)`

| Argument | Required | What it is |
|---|---|---|
| `baseUrl` | yes | `https://pay.div-pay.com/api/v1`, for test and live keys alike. **https only** |
| `merchantId` | yes | Sent as the `merchant-id` header |
| `apiKey` | yes | Exchanged for an access token |
| `timeout` | no | Per-call timeout in seconds, default 30.0 |
| `transport` | no | A `DivPay\Http\HttpTransport` of your own; the default uses ext-curl |

The client exchanges the API key at `POST /auth/token`, holds the token in
memory, asks for a new one about 60 s before `expires_in` runs out, and on a 401
asks for one more and retries the call once. Every call carries
`Authorization: Bearer …`, `merchant-id`, `Content-Type: application/json` and
`User-Agent: divpay-php/0.3.0`.

**`baseUrl` must be https.** The API key travels in the body of the token call,
so one `http://` typo would put it on the wire in clear text; the constructor
throws `invalid_base_url` instead. Plain http is accepted only for `localhost`,
`127.0.0.1` and `[::1]`, where there is no network to listen on.

**No CR or LF in a header.** A carriage return or line feed in `baseUrl` or
`merchantId` is refused at construction (`invalid_options`), and `HttpRequest`
refuses one in any header name or value (`invalid_header`) before curl sees it,
so nothing can append a header line of its own. Redirects are not followed
(`CURLOPT_FOLLOWLOCATION` is off), so a 307 cannot re-send your API key
elsewhere.

**The key and the token do not print.** `__debugInfo()` shows `[redacted]` in
place of the API key and the cached access token, so `var_dump($divpay)` is safe,
and `serialize($divpay)` throws rather than writing credentials into a session or
a cache. Every parameter that carries the API key, a bearer token or the webhook
secret is marked `#[\SensitiveParameter]`, so it shows as
`Object(SensitiveParameterValue)` in a stack trace on PHP 8.2 and newer.
`print_r()` and `var_export()` ignore `__debugInfo()` — a PHP limitation, not a
choice here — so do not hand a client to either of them.

### `createCheckout(array $params): array`

`POST /payment-links`. Keys: `external_reference`, `idempotency_key`, `amount`
(required), and `currency`, `title`, `return_url`, `cancel_url`,
`expires_in_minutes`, `metadata`, `reusable`.

`amount` must be an `int` or a `float` — never a numeric string — finite, greater
than 0, with at most 2 decimals, in major units (`49.90`). `NAN`, `INF`, `0`, a
negative number, `'49.90'` and three decimals are all refused with
`$error->apiCode === 'invalid_amount'` before anything is sent. The amount is
written to the wire as the shortest text that reads back as the same number, so
`49.9` is sent as `49.9` even where `serialize_precision` is 17.

`idempotency_key` is **required**. The SDK will not make one up for you: a random
key is different on every retry, which is exactly when the key has to be the
same. Derive it from the order (`order-1042-pay-1`) and the retry after a timeout
answers with the link you already created instead of a second payable one.

### `getCheckout(string $id): array`

`GET /payment-links/{id}`. `status` is `PENDING`, `PAID`, `FAILED`, `EXPIRED` or
`CANCELLED`.

### `refund(string $paymentId, array $options): array`

`POST /payments/{id}/refund` with the `payment_id` from the webhook. `$options`
takes `idempotency_key` (required here too, so a retry cannot refund twice) and
an optional `amount`. The answer is handed back as DivPay sent it.

**A full refund is asked for by leaving the `amount` key out of `$options`.**
DivPay reads a missing *or null* amount as "return everything", so if the key is
there at all — even as `null` — it must pass the same check as the checkout
amount, or `invalid_amount` is thrown and nothing is sent:

```php
$divpay->refund($paymentId, ['amount' => 10.00, 'idempotency_key' => $key]); // 10.00 back
$divpay->refund($paymentId, ['idempotency_key' => $key]);                    // everything back
$divpay->refund($paymentId, ['amount' => $total - $paid, 'idempotency_key' => $key]);
//                                       ^ a null or NAN here throws instead of refunding it all
```

### Card terminals

For a point of sale that takes cards in person: your server sends the amount to
a DivPay terminal on the counter and gets the result back. The full guide, with
a web point of sale end to end, is at
[div-pay.com/developers/terminals](https://div-pay.com/developers/terminals/).

**Amounts on these calls are whole numbers of cents, as an `int`** (`2300` is
$23.00), unlike the payment-link calls above. A float or a numeric string
throws `invalid_amount` and nothing is sent.

```php
// Once per terminal: the 6 digits it shows after "Request code".
$terminal = $divpay->pairTerminal(['code' => '515623', 'till_ref' => 'Front till']);

// Each sale.
$charge = $divpay->createTerminalPayment([
    'terminal_id'     => $terminal['id'],
    'amount'          => 2000,                 // the order without tip, in cents
    'reference'       => 'ORDER-1042',
    'idempotency_key' => 'order-1042-card-1',  // yours; the same on a retry
    'tip'             => ['prompt' => true],   // see below
]);

// The result: by webhook (terminal_payment.succeeded, .declined, .cancelled,
// .expired), or wait for it here.
$done = $divpay->waitForTerminalPayment($charge['id']);
if ($done['status'] === 'succeeded') {
    // $done['amount'], $done['amount_tip'], $done['amount_total'], $done['card']['last4']
}
```

The tip is taken in one of three ways, per charge:

| You want | Send |
|---|---|
| No tip | leave `tip` out |
| Your own screen took the tip | `'tip' => ['amount' => 300]` (cents; `0` is allowed) |
| The terminal asks the customer | `'tip' => ['prompt' => true]` |

Never both: the SDK throws `invalid_request` before sending.

| Method | Call |
|---|---|
| `pairTerminal(array $params): array` | `POST /terminals/pair` with `code`, `till_ref` |
| `listTerminals(): array` | `GET /terminals`; each has `online` |
| `updateTerminal(string $id, ?string $androidPackage): array` | `PATCH /terminals/{id}`; only for an Android app on the terminal |
| `unpairTerminal(string $id): array` | `DELETE /terminals/{id}` |
| `getTerminalRegistrationQr(): array` | `GET /terminals/registration-qr`, for a brand-new terminal |
| `createTerminalPayment(array $params): array` | `POST /terminal-payments`; `idempotency_key` travels as the `Idempotency-Key` header; `currency` defaults to `USD` |
| `getTerminalPayment(string $id): array` | `GET /terminal-payments/{id}` |
| `waitForTerminalPayment(string $id, float $timeoutSeconds = 180.0, float $intervalSeconds = 1.5): array` | Polls until `succeeded`, `declined`, `cancelled` or `expired`; throws `wait_timeout` and leaves the charge alone |
| `cancelTerminalPayment(string $id): array` | `POST /terminal-payments/{id}/cancel`; 409 `not_cancellable` once the card is being read |
| `refundTerminalPayment(string $id, array $options): array` | `POST /terminal-payments/{id}/refund`; leave `amount` out for all that is left; `refund_type` for the order only or the tip only |

**Refund the order only, or the tip only.** `refund_type` chooses the part:

```php
$divpay->refundTerminalPayment($id, ['refund_type' => 'tip_only', 'amount' => 100, 'idempotency_key' => 'r-1']);
$divpay->refundTerminalPayment($id, ['refund_type' => 'order_only', 'idempotency_key' => 'r-2']); // all of the order
$divpay->refundTerminalPayment($id, ['refund_type' => 'custom', 'amount' => 700, 'tip_amount' => 200, 'idempotency_key' => 'r-3']);
```

`full` returns everything left; `custom` takes `amount` in all, `tip_amount` of
it from the tip. With no `refund_type` the amount is split between order and tip
in proportion. The charge that comes back says where it stands:
`amount_refunded`, `amount_tip_refunded` and `remaining` (`order`, `tip`). A part
the charge cannot give is a `DivPayError` with status 422 and `apiCode`
`tip_over_refund`, `order_over_refund`, `invalid_tip_split`, `nothing_to_refund`
or `refund_amount_mismatch`; its `body` carries `remaining_order` and
`remaining_tip`.

Refusals from DivPay keep their code in `$error->apiCode`: `terminal_offline`,
`terminal_busy`, `idempotency_conflict`, `currency_mismatch` and the rest. A
decline is not an error: it is a charge whose `status` is `declined`, with
`decline_reason` and, for the same card paying the same amount twice,
`decline_code` `duplicate_charge` (send again with `allow_duplicate` true and a
new key once your cashier confirms).

### `deactivateCheckout(string $id): array`

`POST /payment-links/{id}/deactivate`. The link can no longer be paid. The way
to end a reusable link (`'reusable' => true` on create).

### `getPayment(string $paymentId): array`

`GET /payments/{id}`. The payment as it stands now, refunds included.
`order_id` is the `external_reference` of its link, `payment_link_id` the link.

### `listEvents(array $params = []): array`

`GET /events`, newest first, 30 days back. `type` (one type or a list), `limit`
(1 to 100, default 10), `starting_after` (the last `id` of the page before);
page while `has_more` is true.

### `getEvent(string $id): array`

`GET /events/{id}`.

### `DivPay\Webhooks::verify(string $rawBody, string|array|null $signature, string $secret, int|float|null $toleranceSeconds = 300): bool`

`$signature` is the `DivPay-Signature` value or an array of headers. True when
one `v1` matches (`hash_equals`) and `t` is within `$toleranceSeconds` of now;
`0` or `null` turns the age check off (for a recorded body in a test). Throws
if you pass no secret. Also on the client as `$divpay->verifyWebhook(...)`.

### `DivPay\Webhooks::parse(string $rawBody, string|array|null $signature, string $secret, int|float|null $toleranceSeconds = 300): array`

`verify()`, then the decoded event, or a `DivPayError`: `invalid_signature`
(missing, wrong or too old: answer 401) or `invalid_json` (signed, but not a
DivPay event). Also on the client as `$divpay->parseWebhook(...)`.

### `DivPay\DivPayError`

Every failure, a `RuntimeException`. `$error->status` is the HTTP status DivPay
answered with (400, 401, 403, 404, 429, 5xx), or `0` when nothing was sent: a
timeout, a network fault, or a call this SDK refused to make.
`$error->getMessage()` is the API's `message`; `$error->apiCode` and
`$error->correlationId` carry DivPay's error code and the id to quote when you
ask about a failure. `$error->isRetryable()` is true for a `0`, a 429 and a 5xx —
retry those with the **same** `idempotency_key`.

## Development

```bash
composer install
composer test    # or: vendor/bin/phpunit
```

The tests never open a socket: they drive the client through a fake
`HttpTransport`.

## Changes

- **0.3.0**: card terminals: `pairTerminal`, `listTerminals`, `updateTerminal`,
  `unpairTerminal`, `getTerminalRegistrationQr`, `createTerminalPayment`,
  `getTerminalPayment`, `waitForTerminalPayment`, `cancelTerminalPayment`,
  `refundTerminalPayment`. A transport of your own now also sees `PATCH`
  (with a body) and `DELETE`.
- **0.2.0**: webhooks are checked with the `DivPay-Signature` header and
  return the event as `['id', 'type', 'data' => ['object' => …]]`; repeats
  are recognised by the event `id`. New: `deactivateCheckout`, `getPayment`,
  `listEvents`, `getEvent`. The `X-Signature`-only check of 0.1.0 is gone.
- **0.1.0**: first release.

## Licence

MIT
