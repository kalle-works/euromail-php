<?php

namespace EuroMail\Tests;

use EuroMail\Client;
use EuroMail\Exceptions\ConflictException;
use EuroMail\Exceptions\ServerException;
use EuroMail\Http\Response;
use PHPUnit\Framework\TestCase;

/**
 * The three agent mailbox sends: the caller's idempotency key travels in the
 * JSON body (never a header, never invented by the SDK), a new message sends
 * what it was given, the result carries the whole outbound message, and a
 * 409 for a reused key reaches the caller as a conflict without a retry.
 */
final class AgentMailboxesTest extends TestCase
{
    public function testMailboxSettingsAndTrackingKeepFalse(): void
    {
        [$client, $transport] = $this->clientAnswering(new Response(200, [], '{"data":{"skip_spam_webhooks":false}}'));
        $this->assertFalse($client->agentMailboxes->update('a/b', false)['skip_spam_webhooks']);
        $request = $transport->getLastRequest();
        $this->assertNotNull($request);
        $this->assertSame('PATCH', $request->method);
        $this->assertStringEndsWith('/agent-mailboxes/a%2Fb', $request->url);
        $this->assertSame('{"skip_spam_webhooks":false}', $request->body);
        [$client, $transport] = $this->clientAnswering(new Response(200, [], '{"data":{"open_tracking":false,"click_tracking":true}}'));
        $this->assertFalse($client->account->setTracking(false, true)['open_tracking']);
        $request = $transport->getLastRequest();
        $this->assertNotNull($request);
        $this->assertSame('{"open_tracking":false,"click_tracking":true}', $request->body);
    }

    public function testLeaseAndCompletion(): void
    {
        [$client] = $this->clientAnswering(new Response(408, [], '{"error":{"code":"NO_MESSAGE"}}'));
        $this->assertNull($client->agentMailboxes->waitForNextMessage('mb'));
        [$client] = $this->clientAnswering(new Response(200, [], '{"data":{"id":"m"},"lease_token":"lease"}'));
        $lease = $client->agentMailboxes->waitForNextMessage('mb');
        $this->assertSame('lease', $lease['lease_token'] ?? null);
        foreach (['ack', 'nack'] as $action) {
            [$client, $transport] = $this->clientAnswering(new Response(204, [], ''));
            if ($action === 'ack') {
                $client->agentMailboxes->ackMessage('mb', 'm', 'lease');
            } else {
                $client->agentMailboxes->nackMessage('mb', 'm', 'lease');
            }
            $request = $transport->getLastRequest();
            $this->assertNotNull($request);
            $this->assertStringEndsWith('/mb/messages/m/' . $action, $request->url);
            $this->assertSame('{"lease_token":"lease"}', $request->body);
        }
    }

    private const OUTBOUND = [
        'id' => '0b6f1a52-6f0e-4a8e-9a43-1f2d3c4b5a69',
        'status' => 'queued',
        'message_id' => '<abc123@support.example.com>',
        'to' => 'customer@example.com',
        'cc' => ['other@example.com'],
        'subject' => 'Re: Your question',
        'thread_id' => 'a1b2c3d4-0000-4000-8000-000000000001',
        'mailbox_message_id' => 'a1b2c3d4-0000-4000-8000-000000000002',
        'recorded' => true,
    ];

    /**
     * @return iterable<string, array{callable(Client, array<string, mixed>): mixed, string}>
     */
    public function sendProvider(): iterable
    {
        $mailbox = 'mbx/1';
        $enc = rawurlencode($mailbox);

        yield 'replyToMessage' => [
            fn (Client $c, array $p) => $c->agentMailboxes->replyToMessage($mailbox, 'msg 7', $p),
            "/v1/agent-mailboxes/$enc/messages/msg%207/reply",
        ];
        yield 'replyToThread' => [
            fn (Client $c, array $p) => $c->agentMailboxes->replyToThread($mailbox, 'thr 9', $p),
            "/v1/agent-mailboxes/$enc/threads/thr%209/reply",
        ];
        yield 'sendMessage' => [
            fn (Client $c, array $p) => $c->agentMailboxes->sendMessage($mailbox, ['to' => 'customer@example.com', 'subject' => 'Hello'] + $p),
            "/v1/agent-mailboxes/$enc/messages",
        ];
    }

    /**
     * @dataProvider sendProvider
     * @param callable(Client, array<string, mixed>): mixed $call
     */
    public function testCallerKeyTravelsInTheBodyOnTheRightRoute(callable $call, string $expectedPath): void
    {
        [$client, $transport] = $this->clientAnswering(new Response(201, [], (string) json_encode(['data' => self::OUTBOUND])));

        $call($client, ['text_body' => 'Thanks', 'idempotency_key' => 'reply-42']);

        $request = $transport->getLastRequest();
        $this->assertNotNull($request);
        $this->assertSame('POST', $request->method);
        $this->assertSame('https://api.euromail.dev' . $expectedPath, $request->url);
        $body = json_decode((string) $request->body, true);
        $this->assertSame('reply-42', $body['idempotency_key'] ?? null);
        foreach (array_keys($request->headers) as $name) {
            $this->assertStringNotContainsStringIgnoringCase('idempotency', (string) $name, 'the key is a body field, not a header');
        }
    }

    /**
     * @dataProvider sendProvider
     * @param callable(Client, array<string, mixed>): mixed $call
     */
    public function testWithoutKeyTheBodyHasNoKeyMember(callable $call): void
    {
        [$client, $transport] = $this->clientAnswering(new Response(201, [], (string) json_encode(['data' => self::OUTBOUND])));

        $call($client, ['text_body' => 'Thanks']);

        $request = $transport->getLastRequest();
        $this->assertNotNull($request);
        $body = json_decode((string) $request->body, true);
        $this->assertIsArray($body);
        $this->assertArrayNotHasKey('idempotency_key', $body);
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public function blankKeyProvider(): iterable
    {
        yield 'null' => [null];
        yield 'empty string' => [''];
        yield 'whitespace only' => ['   '];
    }

    /**
     * @dataProvider blankKeyProvider
     */
    public function testBlankKeyCountsAsNoKey(?string $key): void
    {
        [$client, $transport] = $this->clientAnswering(new Response(201, [], (string) json_encode(['data' => self::OUTBOUND])));

        $client->agentMailboxes->replyToMessage('mbx_1', 'msg_1', ['text_body' => 'Thanks', 'idempotency_key' => $key]);

        $request = $transport->getLastRequest();
        $this->assertNotNull($request);
        $body = json_decode((string) $request->body, true);
        $this->assertIsArray($body);
        $this->assertArrayNotHasKey('idempotency_key', $body);
    }

    public function testSendWithoutKeyIsNotRetried(): void
    {
        $transport = $this->transportFailingOnceThenSucceeding();
        $client = new Client('sk_test', ['transport' => $transport, 'max_retries' => 3, 'max_retry_delay' => 0]);

        try {
            $client->agentMailboxes->replyToMessage('mbx_1', 'msg_1', ['text_body' => 'Thanks']);
            $this->fail('the first failure must reach the caller');
        } catch (ServerException $e) {
            $this->assertSame(503, $e->getStatusCode());
        }

        $this->assertSame(1, $transport->getRequestCount(), 'a send without a key could be delivered twice by a retry');
    }

    public function testSendWithKeyIsRetriedWithTheSameKey(): void
    {
        $transport = $this->transportFailingOnceThenSucceeding();
        $client = new Client('sk_test', ['transport' => $transport, 'max_retries' => 3, 'max_retry_delay' => 0]);

        $sent = $client->agentMailboxes->replyToMessage('mbx_1', 'msg_1', ['text_body' => 'Thanks', 'idempotency_key' => 'reply-42']);

        $this->assertSame(self::OUTBOUND['id'], $sent->id);
        $requests = $transport->getRequests();
        $this->assertCount(2, $requests);
        foreach ($requests as $request) {
            $body = json_decode((string) $request->body, true);
            $this->assertSame('reply-42', $body['idempotency_key'] ?? null);
        }
    }

    public function testNewMessageSendsEveryFieldAsGiven(): void
    {
        [$client, $transport] = $this->clientAnswering(new Response(201, [], (string) json_encode(['data' => self::OUTBOUND])));
        $params = [
            'to' => 'Customer <customer@example.com>',
            'cc' => ['other@example.com', 'third@example.com'],
            'subject' => 'Your order',
            'text_body' => 'It shipped.',
            'html_body' => '<p>It shipped.</p>',
            'thread_id' => 'a1b2c3d4-0000-4000-8000-000000000001',
            'idempotency_key' => 'order-1001-shipped',
        ];

        $client->agentMailboxes->sendMessage('mbx_1', $params);

        $request = $transport->getLastRequest();
        $this->assertNotNull($request);
        $this->assertSame($params, json_decode((string) $request->body, true));
    }

    public function testResultExposesTheWholeOutboundMessage(): void
    {
        [$client] = $this->clientAnswering(new Response(201, [], (string) json_encode(['data' => self::OUTBOUND])));

        $sent = $client->agentMailboxes->replyToMessage('mbx_1', 'msg_1', ['text_body' => 'Thanks']);

        $this->assertSame(self::OUTBOUND['id'], $sent->id);
        $this->assertSame('queued', $sent->status);
        $this->assertSame(self::OUTBOUND['message_id'], $sent->messageId);
        $this->assertSame('customer@example.com', $sent->to);
        $this->assertSame(['other@example.com'], $sent->cc);
        $this->assertSame('Re: Your question', $sent->subject);
        $this->assertSame(self::OUTBOUND['thread_id'], $sent->threadId);
        $this->assertSame(self::OUTBOUND['mailbox_message_id'], $sent->mailboxMessageId);
        $this->assertTrue($sent->recorded);
        $this->assertSame(self::OUTBOUND, $sent->raw);
    }

    public function testReusedKeyConflictSurfacesWithServerMessageAndIsNotRetried(): void
    {
        $message = 'idempotency_key was already used for a different request';
        $transport = new MockTransport();
        for ($i = 0; $i < 4; $i++) {
            $transport->queueResponse(new Response(409, [], (string) json_encode(['error' => ['type' => 'conflict', 'message' => $message]])));
        }
        $client = new Client('sk_test', ['transport' => $transport, 'max_retries' => 3]);

        try {
            $client->agentMailboxes->replyToThread('mbx_1', 'thr_1', ['text_body' => 'Hi', 'idempotency_key' => 'k1']);
            $this->fail('a 409 must raise');
        } catch (ConflictException $e) {
            $this->assertSame(409, $e->getStatusCode());
            $this->assertSame($message, $e->getMessage());
        }

        $this->assertSame(1, $transport->getRequestCount(), 'a 409 is final, never retried');
    }

    private function transportFailingOnceThenSucceeding(): MockTransport
    {
        $transport = new MockTransport();
        $transport->queueResponse(new Response(503, [], (string) json_encode(['error' => ['message' => 'Service Unavailable']])));
        $transport->queueResponse(new Response(201, [], (string) json_encode(['data' => self::OUTBOUND])));

        return $transport;
    }

    /**
     * @return array{Client, MockTransport}
     */
    private function clientAnswering(Response $response): array
    {
        $transport = new MockTransport();
        $transport->queueResponse($response);

        return [new Client('sk_test', ['transport' => $transport]), $transport];
    }
}
