<?php

declare(strict_types=1);

namespace DivPay\Tests;

use DivPay\DivPayError;

final class TerminalsTest extends TestCase
{
    /** @return array{int, mixed} */
    private static function terminalReply(array $over = []): array
    {
        return [200, array_merge([
            'object' => 'terminal',
            'id' => 'term-0001',
            'till_ref' => 'Front till',
            'online' => true,
            'android_package' => null,
        ], $over)];
    }

    /** @return array{int, mixed} */
    private static function chargeReply(array $over = [], int $status = 201): array
    {
        return [$status, array_merge([
            'object' => 'terminal_payment',
            'id' => 'tp-0001',
            'status' => 'pending',
            'terminal_id' => 'term-0001',
            'amount' => 2000,
            'currency' => 'USD',
            'reference' => 'ORDER-1042',
        ], $over)];
    }

    private function refused(callable $run, string $code): void
    {
        try {
            $run();
        } catch (DivPayError $error) {
            self::assertSame(0, $error->status);
            self::assertSame($code, $error->apiCode);

            return;
        }
        self::fail('Expected DivPayError ' . $code);
    }

    public function testPairTerminalPostsTheCodeAndTheTillName(): void
    {
        $transport = new FakeTransport([FakeTransport::tokenReply(), self::terminalReply()]);
        $client = $this->client($transport);

        $terminal = $client->pairTerminal(['code' => ' 515623 ', 'till_ref' => 'Front till']);

        $call = $transport->call(1);
        self::assertSame('POST', $call->method);
        self::assertSame(self::BASE_URL . '/terminals/pair', $call->url);
        self::assertSame('{"code":"515623","till_ref":"Front till"}', $call->body);
        self::assertSame('term-0001', $terminal['id']);
    }

    public function testPairTerminalRefusesACodeThatIsNotSixDigits(): void
    {
        $transport = new FakeTransport([]);
        $client = $this->client($transport);
        $this->refused(fn () => $client->pairTerminal(['code' => '12345', 'till_ref' => 'x']), 'invalid_request');
        $this->refused(fn () => $client->pairTerminal(['code' => 515623, 'till_ref' => 'x']), 'invalid_request');
        $this->refused(fn () => $client->pairTerminal(['code' => '515623', 'till_ref' => ' ']), 'invalid_request');
        self::assertSame(0, $transport->callCount());
    }

    public function testListUpdateUnpairAndTheRegistrationQrUseTheirOwnVerbs(): void
    {
        $transport = new FakeTransport([
            FakeTransport::tokenReply(),
            [200, ['object' => 'list', 'data' => []]],
            self::terminalReply(['android_package' => 'com.example.pos']),
            self::terminalReply(),
            self::terminalReply(),
            [200, ['object' => 'terminal_registration_qr', 'payload' => 'x']],
        ]);
        $client = $this->client($transport);

        $client->listTerminals();
        $client->updateTerminal('term-0001', 'com.example.pos');
        $client->updateTerminal('term-0001', null);
        $client->unpairTerminal('term 0001');
        $client->getTerminalRegistrationQr();

        self::assertSame(['GET', self::BASE_URL . '/terminals'], [$transport->call(1)->method, $transport->call(1)->url]);
        self::assertSame('PATCH', $transport->call(2)->method);
        self::assertSame(self::BASE_URL . '/terminals/term-0001', $transport->call(2)->url);
        self::assertSame('{"android_package":"com.example.pos"}', $transport->call(2)->body);
        self::assertSame('{"android_package":null}', $transport->call(3)->body);
        self::assertSame('DELETE', $transport->call(4)->method);
        self::assertSame(self::BASE_URL . '/terminals/term%200001', $transport->call(4)->url);
        self::assertNull($transport->call(4)->body);
        self::assertSame(self::BASE_URL . '/terminals/registration-qr', $transport->call(5)->url);
    }

    public function testCreateTerminalPaymentSendsCentsTheTipAndTheKeyAsAHeader(): void
    {
        $transport = new FakeTransport([FakeTransport::tokenReply(), self::chargeReply()]);
        $client = $this->client($transport);

        $charge = $client->createTerminalPayment([
            'terminal_id' => 'term-0001',
            'amount' => 2000,
            'reference' => 'ORDER-1042',
            'idempotency_key' => 'order-1042-card-1',
            'tip' => ['amount' => 300],
        ]);

        $call = $transport->call(1);
        self::assertSame('POST', $call->method);
        self::assertSame(self::BASE_URL . '/terminal-payments', $call->url);
        self::assertSame('order-1042-card-1', $call->headers['Idempotency-Key']);
        self::assertSame('Bearer token-one', $call->headers['Authorization']);
        // The key travels in the header only, and USD is filled in.
        self::assertSame(
            ['terminal_id' => 'term-0001', 'amount' => 2000, 'reference' => 'ORDER-1042', 'tip' => ['amount' => 300], 'currency' => 'USD'],
            json_decode((string) $call->body, true),
        );
        self::assertSame('pending', $charge['status']);
    }

    public function testCreateTerminalPaymentKeepsACurrencyAndATipPrompt(): void
    {
        $transport = new FakeTransport([FakeTransport::tokenReply(), self::chargeReply()]);
        $client = $this->client($transport);

        $client->createTerminalPayment([
            'terminal_id' => 't',
            'amount' => 2000,
            'currency' => 'CAD',
            'reference' => 'r',
            'idempotency_key' => 'k',
            'tip' => ['prompt' => true],
            'receipt' => 'partner',
        ]);

        $sent = json_decode((string) $transport->call(1)->body, true);
        self::assertSame('CAD', $sent['currency']);
        self::assertSame(['prompt' => true], $sent['tip']);
        self::assertSame('partner', $sent['receipt']);
        self::assertArrayNotHasKey('idempotency_key', $sent);
    }

    public function testCreateTerminalPaymentRefusesWhatCouldNotBeRight(): void
    {
        $transport = new FakeTransport([]);
        $client = $this->client($transport);
        $ok = ['terminal_id' => 't', 'amount' => 2000, 'reference' => 'r', 'idempotency_key' => 'k'];

        $this->refused(fn () => $client->createTerminalPayment(['idempotency_key' => ''] + $ok), 'missing_idempotency_key');
        // Dollars sent by mistake, and a numeric string.
        $this->refused(fn () => $client->createTerminalPayment(['amount' => 20.5] + $ok), 'invalid_amount');
        $this->refused(fn () => $client->createTerminalPayment(['amount' => '2000'] + $ok), 'invalid_amount');
        $this->refused(fn () => $client->createTerminalPayment(['amount' => 0] + $ok), 'invalid_amount');
        $this->refused(fn () => $client->createTerminalPayment($ok + ['tip' => ['amount' => 3.5]]), 'invalid_amount');
        $this->refused(
            fn () => $client->createTerminalPayment($ok + ['tip' => ['amount' => 300, 'prompt' => true]]),
            'invalid_request',
        );
        $this->refused(fn () => $client->createTerminalPayment(['reference' => ''] + $ok), 'invalid_request');
        // A line break in the key would break out of its header.
        $this->refused(fn () => $client->createTerminalPayment(['idempotency_key' => "k\r\nX: y"] + $ok), 'invalid_options');
        self::assertSame(0, $transport->callCount());
    }

    public function testAZeroTipAmountIsAllowed(): void
    {
        $transport = new FakeTransport([FakeTransport::tokenReply(), self::chargeReply()]);
        $client = $this->client($transport);
        $client->createTerminalPayment([
            'terminal_id' => 't', 'amount' => 2000, 'reference' => 'r', 'idempotency_key' => 'k',
            'tip' => ['amount' => 0],
        ]);
        self::assertSame(['amount' => 0], json_decode((string) $transport->call(1)->body, true)['tip']);
    }

    public function testGetAndCancelAddressTheCharge(): void
    {
        $transport = new FakeTransport([
            FakeTransport::tokenReply(),
            self::chargeReply(['status' => 'accepted'], 200),
            self::chargeReply(['status' => 'cancelled', 'cancelled_by' => 'partner'], 200),
        ]);
        $client = $this->client($transport);

        self::assertSame('accepted', $client->getTerminalPayment('tp-0001')['status']);
        self::assertSame('partner', $client->cancelTerminalPayment('tp-0001')['cancelled_by']);
        self::assertSame(self::BASE_URL . '/terminal-payments/tp-0001', $transport->call(1)->url);
        self::assertSame('POST', $transport->call(2)->method);
        self::assertSame(self::BASE_URL . '/terminal-payments/tp-0001/cancel', $transport->call(2)->url);
        self::assertSame('{}', $transport->call(2)->body);
    }

    public function testARefusalFromDivPayKeepsItsCode(): void
    {
        $transport = new FakeTransport([
            FakeTransport::tokenReply(),
            [409, ['code' => 'terminal_busy', 'message' => 'The terminal already has a payment in progress.']],
        ]);
        $client = $this->client($transport);

        try {
            $client->createTerminalPayment(['terminal_id' => 't', 'amount' => 2000, 'reference' => 'r', 'idempotency_key' => 'k']);
            self::fail('Expected a DivPayError');
        } catch (DivPayError $error) {
            self::assertSame(409, $error->status);
            self::assertSame('terminal_busy', $error->apiCode);
        }
    }

    public function testWaitForTerminalPaymentAsksUntilTheChargeHasEnded(): void
    {
        $transport = new FakeTransport([
            FakeTransport::tokenReply(),
            self::chargeReply(['status' => 'accepted'], 200),
            self::chargeReply(['status' => 'card_reading'], 200),
            self::chargeReply(['status' => 'succeeded', 'amount_total' => 2300], 200),
        ]);
        $client = $this->client($transport);

        $done = $client->waitForTerminalPayment('tp-0001', 5.0, 0.25);

        self::assertSame('succeeded', $done['status']);
        self::assertSame(4, $transport->callCount());
    }

    public function testWaitForTerminalPaymentGivesUpAndLeavesTheChargeAlone(): void
    {
        $transport = new FakeTransport([
            FakeTransport::tokenReply(),
            self::chargeReply(['status' => 'accepted'], 200),
            self::chargeReply(['status' => 'accepted'], 200),
            self::chargeReply(['status' => 'accepted'], 200),
        ]);
        $client = $this->client($transport);

        try {
            $client->waitForTerminalPayment('tp-0001', 0.4, 0.25);
            self::fail('Expected wait_timeout');
        } catch (DivPayError $error) {
            self::assertSame('wait_timeout', $error->apiCode);
        }
        for ($i = 1; $i < $transport->callCount(); $i++) {
            self::assertSame('GET', $transport->call($i)->method);
        }
    }

    public function testRefundTerminalPaymentSendsCentsAndTheKeyAsAHeader(): void
    {
        $transport = new FakeTransport([
            FakeTransport::tokenReply(),
            self::chargeReply(['status' => 'succeeded', 'amount_refunded' => 500], 200),
            self::chargeReply(['status' => 'succeeded', 'amount_refunded' => 2300], 200),
        ]);
        $client = $this->client($transport);

        $client->refundTerminalPayment('tp-0001', ['amount' => 500, 'idempotency_key' => 'r-1']);
        $client->refundTerminalPayment('tp-0001', ['idempotency_key' => 'r-2']);

        self::assertSame(self::BASE_URL . '/terminal-payments/tp-0001/refund', $transport->call(1)->url);
        self::assertSame('r-1', $transport->call(1)->headers['Idempotency-Key']);
        self::assertSame('{"amount":500}', $transport->call(1)->body);
        self::assertSame('r-2', $transport->call(2)->headers['Idempotency-Key']);
        // No amount: everything that is left.
        self::assertSame('{}', $transport->call(2)->body);
    }

    public function testRefundTerminalPaymentNamesThePartToReturn(): void
    {
        $transport = new FakeTransport([
            FakeTransport::tokenReply(),
            self::chargeReply(['status' => 'succeeded'], 200),
            self::chargeReply(['status' => 'succeeded'], 200),
            self::chargeReply(['status' => 'succeeded'], 200),
        ]);
        $client = $this->client($transport);

        $client->refundTerminalPayment('tp-0001', ['refund_type' => 'tip_only', 'amount' => 100, 'idempotency_key' => 'r-1']);
        $client->refundTerminalPayment('tp-0001', ['refund_type' => 'order_only', 'idempotency_key' => 'r-2']);
        $client->refundTerminalPayment('tp-0001', [
            'refund_type' => 'custom', 'amount' => 700, 'tip_amount' => 0, 'idempotency_key' => 'r-3',
        ]);

        self::assertSame('{"amount":100,"refund_type":"tip_only"}', $transport->call(1)->body);
        self::assertSame('{"refund_type":"order_only"}', $transport->call(2)->body);
        self::assertSame('{"amount":700,"refund_type":"custom","tip_amount":0}', $transport->call(3)->body);
    }

    public function testRefundTerminalPaymentRefusesAPartThatCouldNotBeRight(): void
    {
        $none = new FakeTransport([]);
        $offline = $this->client($none);
        $this->refused(
            fn () => $offline->refundTerminalPayment('tp-0001', ['refund_type' => 'half', 'idempotency_key' => 'k']),
            'invalid_request',
        );
        $this->refused(
            fn () => $offline->refundTerminalPayment('tp-0001', ['refund_type' => 'custom', 'tip_amount' => 100, 'idempotency_key' => 'k']),
            'invalid_request',
        );
        $this->refused(
            fn () => $offline->refundTerminalPayment('tp-0001', ['amount' => 500, 'tip_amount' => 1.5, 'idempotency_key' => 'k']),
            'invalid_amount',
        );
        self::assertSame(0, $none->callCount());

        $transport = new FakeTransport([
            FakeTransport::tokenReply(),
            [422, ['code' => 'tip_over_refund', 'message' => 'Only 200 of tip is left.', 'remaining_order' => 2000, 'remaining_tip' => 200]],
        ]);
        $client = $this->client($transport);
        try {
            $client->refundTerminalPayment('tp-0001', ['refund_type' => 'tip_only', 'amount' => 300, 'idempotency_key' => 'k']);
            self::fail('Expected a DivPayError');
        } catch (DivPayError $error) {
            self::assertSame(422, $error->status);
            self::assertSame('tip_over_refund', $error->apiCode);
            self::assertSame(200, $error->body['remaining_tip']);
        }
    }

    public function testRefundTerminalPaymentRefusesAMissingKeyAndAnAmountThatIsNotCents(): void
    {
        $transport = new FakeTransport([]);
        $client = $this->client($transport);
        $this->refused(fn () => $client->refundTerminalPayment('tp-0001', []), 'missing_idempotency_key');
        $this->refused(
            fn () => $client->refundTerminalPayment('tp-0001', ['amount' => 5.25, 'idempotency_key' => 'k']),
            'invalid_amount',
        );
        // Present but null is not "everything": it is a mistake.
        $this->refused(
            fn () => $client->refundTerminalPayment('tp-0001', ['amount' => null, 'idempotency_key' => 'k']),
            'invalid_amount',
        );
        self::assertSame(0, $transport->callCount());
    }
}
