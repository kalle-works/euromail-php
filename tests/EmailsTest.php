<?php

namespace EuroMail\Tests;

use EuroMail\Client;
use EuroMail\Exceptions\TransportException;
use EuroMail\Http\Response;
use EuroMail\Types\EmailDetails;
use EuroMail\Types\SentEmail;
use PHPUnit\Framework\TestCase;

final class EmailsTest extends TestCase
{
    private function makeClient(MockTransport $transport): Client
    {
        return new Client('sk_test', ['transport' => $transport]);
    }

    public function testSendPostsToEmailsEndpointWithJsonBody(): void
    {
        $transport = new MockTransport();
        $transport->queueResponse(new Response(202, [], json_encode([
            'data' => [
                'id' => 'em_1',
                'message_id' => 'msg_1',
                'status' => 'queued',
                'to' => ['a@example.com'],
                'sandbox' => false,
                'scheduled_at' => null,
                'created_at' => '2026-08-08T00:00:00Z',
            ],
        ])));

        $client = $this->makeClient($transport);
        $params = [
            'from' => 'sender@example.com',
            'to' => 'a@example.com',
            'subject' => 'Hello',
            'html_body' => '<p>Hi</p>',
            'idempotency_key' => 'idem-12345',
        ];

        $client->emails->send($params);

        $request = $transport->getLastRequest();
        $this->assertSame('POST', $request->method);
        $this->assertSame('https://api.euromail.dev/v1/emails', $request->url);
        $this->assertSame($params, json_decode($request->body, true));
    }

    /**
     * `send()` takes a raw associative array with no parameter whitelist, so
     * send_at/stream/tracking/transactional already work without any SDK
     * change on this end — this locks that passthrough behavior in, since
     * it's easy for a future refactor toward typed parameters to silently
     * drop a field nobody wrote an explicit accessor for.
     */
    public function testSendPassesThroughSchedulingAndTrackingParams(): void
    {
        $transport = new MockTransport();
        $transport->queueResponse(new Response(202, [], json_encode(['data' => ['id' => 'em_1']])));

        $client = $this->makeClient($transport);
        $params = [
            'from' => 'sender@example.com',
            'to' => 'a@example.com',
            'subject' => 'Hello',
            'text_body' => 'Hi',
            'send_at' => '2026-08-01T00:00:00Z',
            'stream' => 'marketing',
            'tracking' => true,
            'transactional' => false,
            'idempotency_key' => 'idem-scheduling',
        ];

        $client->emails->send($params);

        $body = json_decode($transport->getLastRequest()->body, true);
        $this->assertSame('2026-08-01T00:00:00Z', $body['send_at']);
        $this->assertSame('marketing', $body['stream']);
        $this->assertTrue($body['tracking']);
        $this->assertFalse($body['transactional']);
    }

    public function testSendAutoGeneratesIdempotencyKeyWhenNotProvided(): void
    {
        $transport = new MockTransport();
        $transport->queueResponse(new Response(202, [], json_encode(['data' => ['id' => 'em_1']])));

        $client = $this->makeClient($transport);
        $client->emails->send(['from' => 'x@example.com', 'to' => 'a@example.com']);

        $body = json_decode($transport->getLastRequest()->body, true);
        $this->assertArrayHasKey('idempotency_key', $body);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $body['idempotency_key']
        );
    }

    public function testSendPreservesCallerProvidedIdempotencyKeyVerbatim(): void
    {
        $transport = new MockTransport();
        $transport->queueResponse(new Response(202, [], json_encode(['data' => ['id' => 'em_1']])));

        $client = $this->makeClient($transport);
        $client->emails->send([
            'from' => 'x@example.com',
            'to' => 'a@example.com',
            'idempotency_key' => 'caller-supplied-key',
        ]);

        $body = json_decode($transport->getLastRequest()->body, true);
        $this->assertSame('caller-supplied-key', $body['idempotency_key']);
    }

    public function testSendReusesSameIdempotencyKeyAcrossRetries(): void
    {
        $transport = new MockTransport();
        $transport->queueException(new TransportException('connection reset'));
        $transport->queueResponse(new Response(202, [], json_encode(['data' => ['id' => 'em_1']])));

        $client = new Client('sk_test', ['transport' => $transport, 'max_retries' => 1]);
        $client->emails->send(['from' => 'x@example.com', 'to' => 'a@example.com']);

        $this->assertSame(2, $transport->getRequestCount());

        $requests = $transport->getRequests();
        $firstKey = json_decode($requests[0]->body, true)['idempotency_key'];
        $secondKey = json_decode($requests[1]->body, true)['idempotency_key'];

        $this->assertSame($firstKey, $secondKey);
    }

    public function testSendBatchAddsIdempotencyKeyOnlyToItemsMissingOne(): void
    {
        $transport = new MockTransport();
        $transport->queueResponse(new Response(202, [], json_encode([
            'operation_id' => 'op_1',
            'data' => [['id' => 'em_1'], ['id' => 'em_2']],
            'errors' => [],
        ])));

        $client = $this->makeClient($transport);
        $client->emails->sendBatch([
            ['from' => 'x@example.com', 'to' => 'a@example.com'],
            ['from' => 'x@example.com', 'to' => 'b@example.com', 'idempotency_key' => 'caller-key'],
        ]);

        $body = json_decode($transport->getLastRequest()->body, true);
        $this->assertArrayHasKey('idempotency_key', $body['emails'][0]);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $body['emails'][0]['idempotency_key']
        );
        $this->assertSame('caller-key', $body['emails'][1]['idempotency_key']);
        $this->assertNotSame($body['emails'][0]['idempotency_key'], $body['emails'][1]['idempotency_key']);
    }

    public function testSendUnwrapsDataEnvelopeIntoSentEmail(): void
    {
        $transport = new MockTransport();
        $transport->queueResponse(new Response(202, [], json_encode([
            'data' => [
                'id' => 'em_1',
                'message_id' => 'msg_1',
                'status' => 'queued',
                'to' => ['a@example.com'],
                'sandbox' => true,
                'scheduled_at' => '2026-08-09T00:00:00Z',
                'created_at' => '2026-08-08T00:00:00Z',
            ],
        ])));

        $client = $this->makeClient($transport);
        $sentEmail = $client->emails->send(['from' => 'x@example.com', 'to' => 'a@example.com']);

        $this->assertInstanceOf(SentEmail::class, $sentEmail);
        $this->assertSame('em_1', $sentEmail->id);
        $this->assertSame('msg_1', $sentEmail->messageId);
        $this->assertSame('queued', $sentEmail->status);
        $this->assertSame(['a@example.com'], $sentEmail->to);
        $this->assertTrue($sentEmail->sandbox);
        $this->assertSame('2026-08-09T00:00:00Z', $sentEmail->scheduledAt);
        $this->assertSame('2026-08-08T00:00:00Z', $sentEmail->createdAt);
    }

    public function testToFieldAsStringIsNormalizedToArray(): void
    {
        $transport = new MockTransport();
        $transport->queueResponse(new Response(202, [], json_encode([
            'data' => ['id' => 'em_1', 'to' => 'single@example.com'],
        ])));

        $client = $this->makeClient($transport);
        $sentEmail = $client->emails->send(['from' => 'x@example.com', 'to' => 'single@example.com']);

        $this->assertSame(['single@example.com'], $sentEmail->to);
    }

    public function testToFieldAsArrayIsPreserved(): void
    {
        $transport = new MockTransport();
        $transport->queueResponse(new Response(202, [], json_encode([
            'data' => ['id' => 'em_1', 'to' => ['a@example.com', 'b@example.com']],
        ])));

        $client = $this->makeClient($transport);
        $sentEmail = $client->emails->send(['from' => 'x@example.com', 'to' => ['a@example.com', 'b@example.com']]);

        $this->assertSame(['a@example.com', 'b@example.com'], $sentEmail->to);
    }

    public function testSendBatchThrowsInvalidArgumentExceptionWhenExceeding500Items(): void
    {
        $transport = new MockTransport();
        $client = $this->makeClient($transport);

        $emails = array_fill(0, 501, ['from' => 'x@example.com', 'to' => 'a@example.com']);

        try {
            $client->emails->sendBatch($emails);
            $this->fail('Expected InvalidArgumentException was not thrown.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('500', $exception->getMessage());
        }

        $this->assertSame(0, $transport->getRequestCount());
    }

    public function testSendBatchAllowsExactly500Items(): void
    {
        $transport = new MockTransport();
        $transport->queueResponse(new Response(202, [], json_encode([
            'operation_id' => 'op_123',
            'data' => array_fill(0, 500, ['id' => 'em_1', 'to' => ['a@example.com']]),
            'errors' => [],
        ])));

        $client = $this->makeClient($transport);
        $emails = array_fill(0, 500, ['from' => 'x@example.com', 'to' => 'a@example.com']);

        $result = $client->emails->sendBatch($emails);

        $this->assertCount(500, $result['data']);
        $this->assertContainsOnlyInstancesOf(SentEmail::class, $result['data']);
        $this->assertSame('POST', $transport->getLastRequest()->method);
        $this->assertSame('https://api.euromail.dev/v1/emails/batch', $transport->getLastRequest()->url);
    }

    public function testSendBatchWrapsEmailsInEnvelopeAndReturnsPartialFailures(): void
    {
        $transport = new MockTransport();
        $transport->queueResponse(new Response(202, [], json_encode([
            'operation_id' => 'op_456',
            'data' => [['id' => 'em_1', 'to' => ['a@example.com']]],
            'errors' => [['index' => 1, 'error' => 'Invalid email address']],
        ])));

        $client = $this->makeClient($transport);
        $emails = [
            ['from' => 'x@example.com', 'to' => 'a@example.com'],
            ['from' => 'x@example.com', 'to' => 'not-an-email'],
        ];

        $result = $client->emails->sendBatch($emails);

        $body = json_decode($transport->getLastRequest()->body, true);
        $this->assertSame(['emails'], array_keys($body));
        $this->assertCount(2, $body['emails']);

        $this->assertSame('op_456', $result['operation_id']);
        $this->assertCount(1, $result['data']);
        $this->assertSame([['index' => 1, 'error' => 'Invalid email address']], $result['errors']);
    }

    public function testGetReadsNestedEmailAndPreservesEventsAndRawEnvelope(): void
    {
        $transport = new MockTransport();
        $record = [
            'email' => [
                'id' => 'em_1',
                'message_id' => '<msg@example.org>',
                'to_address' => 'bounced@sandbox.euromail.dev',
                'status' => 'bounced',
                'scheduled_at' => null,
                'created_at' => '2026-12-14T08:00:00Z',
                'attempts' => 1,
            ],
            'events' => [
                ['event_type' => 'queued'],
                ['event_type' => 'bounced', 'raw_payload' => ['simulated' => true]],
            ],
        ];
        $transport->queueResponse(new Response(200, [], (string) json_encode(['data' => $record])));
        $details = $this->makeClient($transport)->emails->get('em_1');

        $this->assertSame('em_1', $details->id);
        $this->assertSame('<msg@example.org>', $details->messageId);
        $this->assertSame('bounced', $details->status);
        $this->assertSame(['bounced@sandbox.euromail.dev'], $details->to);
        $this->assertNull($details->scheduledAt);
        $this->assertSame('2026-12-14T08:00:00Z', $details->createdAt);
        $this->assertSame($record['events'], $details->events);
        $this->assertSame($record, $details->raw);
    }

    public function testNestedEmailWithNoEventsDoesNotInventDelivery(): void
    {
        $details = EmailDetails::fromArray([
            'email' => ['id' => 'em_2', 'status' => 'queued', 'to_address' => 'test@example.org'],
            'events' => [],
        ]);

        $this->assertSame('queued', $details->status);
        $this->assertSame([], $details->events);
    }

    public function testGetUnwrapsIntoEmailDetailsWithEvents(): void
    {
        $transport = new MockTransport();
        $transport->queueResponse(new Response(200, [], json_encode([
            'data' => [
                'id' => 'em_1',
                'to' => ['a@example.com'],
                'events' => [
                    ['type' => 'delivered', 'timestamp' => '2026-08-08T00:00:01Z'],
                ],
            ],
        ])));

        $client = $this->makeClient($transport);
        $details = $client->emails->get('em_1');

        $this->assertInstanceOf(EmailDetails::class, $details);
        $this->assertSame('em_1', $details->id);
        $this->assertCount(1, $details->events);
        $this->assertSame('delivered', $details->events[0]['type']);

        $request = $transport->getLastRequest();
        $this->assertSame('GET', $request->method);
        $this->assertSame('https://api.euromail.dev/v1/emails/em_1', $request->url);
    }

    public function testListReadsStoredRecipientAddress(): void
    {
        $transport = new MockTransport();
        $transport->queueResponse(new Response(200, [], (string) json_encode([
            'data' => [['id' => 'em_1', 'to_address' => 'one@example.org']],
        ])));
        $page = $this->makeClient($transport)->emails->all();
        $this->assertSame(['one@example.org'], $page['data'][0]->to);
    }

    public function testAllBuildsQueryStringAndReturnsDataWithPagination(): void
    {
        $transport = new MockTransport();
        $transport->queueResponse(new Response(200, [], json_encode([
            'data' => [
                ['id' => 'em_1', 'to' => ['a@example.com']],
                ['id' => 'em_2', 'to' => ['b@example.com']],
            ],
            'pagination' => ['page' => 1, 'per_page' => 20, 'total' => 2],
        ])));

        $client = $this->makeClient($transport);
        $result = $client->emails->all(['status' => 'delivered', 'tag' => 'welcome', 'page' => 1, 'per_page' => 20]);

        $request = $transport->getLastRequest();
        $this->assertSame('GET', $request->method);
        $this->assertStringStartsWith('https://api.euromail.dev/v1/emails?', $request->url);
        $this->assertStringContainsString('status=delivered', $request->url);
        $this->assertStringContainsString('tag=welcome', $request->url);
        $this->assertStringContainsString('page=1', $request->url);
        $this->assertStringContainsString('per_page=20', $request->url);

        $this->assertCount(2, $result['data']);
        $this->assertContainsOnlyInstancesOf(SentEmail::class, $result['data']);
        $this->assertSame(['page' => 1, 'per_page' => 20, 'total' => 2], $result['pagination']);
    }

    public function testCancelPostsToCancelEndpointAndUnwrapsSentEmail(): void
    {
        $transport = new MockTransport();
        $transport->queueResponse(new Response(200, [], json_encode([
            'data' => ['id' => 'em_1', 'status' => 'cancelled', 'to' => ['a@example.com']],
        ])));

        $client = $this->makeClient($transport);
        $sentEmail = $client->emails->cancel('em_1');

        $this->assertInstanceOf(SentEmail::class, $sentEmail);
        $this->assertSame('cancelled', $sentEmail->status);

        $request = $transport->getLastRequest();
        $this->assertSame('POST', $request->method);
        $this->assertSame('https://api.euromail.dev/v1/emails/em_1/cancel', $request->url);
    }

    public function testSendBatchSendsAJsonListEvenWhenGivenAnAssociativeArray(): void
    {
        $transport = new MockTransport();
        $transport->queueResponse(new Response(202, [], (string) json_encode(['data' => []])));
        $client = $this->makeClient($transport);

        $client->emails->sendBatch([
            'welcome' => ['from' => 'a@b.c', 'to' => 'x@y.z', 'subject' => 'Hi', 'idempotency_key' => 'k1'],
            'reset' => ['from' => 'a@b.c', 'to' => 'x@y.z', 'subject' => 'Reset', 'idempotency_key' => 'k2'],
        ]);

        $this->assertStringStartsWith('{"emails":[{', $transport->getLastRequest()->body ?? '');
    }
}
