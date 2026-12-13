<?php

declare(strict_types=1);

namespace DivPay\Tests;

use DivPay\DivPayError;

final class MoreCallsTest extends TestCase
{
    public function testDeactivatePostsAnEmptyObject(): void
    {
        $transport = new FakeTransport([FakeTransport::tokenReply(), [200, ['id' => 'link-0001', 'status' => 'CANCELLED']]]);
        $link = $this->client($transport)->deactivateCheckout('link 1/x');
        self::assertSame('POST', $transport->call(1)->method);
        self::assertSame(self::BASE_URL . '/payment-links/link%201%2Fx/deactivate', $transport->call(1)->url);
        self::assertSame('{}', $transport->call(1)->body);
        self::assertSame('CANCELLED', $link['status']);
    }

    public function testGetPayment(): void
    {
        $transport = new FakeTransport([FakeTransport::tokenReply(), [200, ['id' => 'payment-0001', 'order_id' => 'ORDER-1042', 'payment_link_id' => 'link-0001']]]);
        $payment = $this->client($transport)->getPayment('payment-0001');
        self::assertSame('GET', $transport->call(1)->method);
        self::assertSame(self::BASE_URL . '/payments/payment-0001', $transport->call(1)->url);
        self::assertNull($transport->call(1)->body);
        self::assertSame('ORDER-1042', $payment['order_id']);
    }

    public function testListEventsSendsTheFiltersAsAQuery(): void
    {
        $page = [200, ['object' => 'list', 'data' => [], 'has_more' => false]];
        $transport = new FakeTransport([FakeTransport::tokenReply(), $page, $page]);
        $client = $this->client($transport);
        $client->listEvents();
        self::assertSame(self::BASE_URL . '/events', $transport->call(1)->url);
        $client->listEvents(['type' => ['payment.refunded', 'dispute.created'], 'limit' => 50, 'starting_after' => 'evt_abc']);
        self::assertSame(
            self::BASE_URL . '/events?type=payment.refunded%2Cdispute.created&limit=50&starting_after=evt_abc',
            $transport->call(2)->url,
        );
    }

    public function testListEventsRefusesABadLimitAndSendsNothing(): void
    {
        $transport = new FakeTransport();
        $client = $this->client($transport);
        foreach ([0, 101, '10'] as $limit) {
            try {
                $client->listEvents(['limit' => $limit]);
                self::fail('Expected invalid_request');
            } catch (DivPayError $e) {
                self::assertSame('invalid_request', $e->apiCode);
            }
        }
        self::assertSame(0, $transport->callCount());
    }

    public function testGetEvent(): void
    {
        $transport = new FakeTransport([FakeTransport::tokenReply(), [200, ['id' => 'evt_abc', 'type' => 'payment.completed']]]);
        $event = $this->client($transport)->getEvent('evt_abc');
        self::assertSame(self::BASE_URL . '/events/evt_abc', $transport->call(1)->url);
        self::assertSame('payment.completed', $event['type']);
    }
}
