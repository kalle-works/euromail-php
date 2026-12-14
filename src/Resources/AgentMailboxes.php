<?php

namespace EuroMail\Resources;

use EuroMail\Exceptions\EuroMailException;
use EuroMail\Types\OutboundMessage;

/**
 * Sending from an agent mailbox: a reply to a received message, a reply in a
 * thread, or a new message.
 *
 * Every send takes an optional `idempotency_key` in `$params`, sent as a
 * field of the JSON body. It is a different key from the one
 * {@see Emails::send()} uses:
 *
 * - `emails->send()` always sends a key, generating a UUID when the caller
 *   gives none, and that key belongs to `POST /v1/emails`.
 * - The mailbox key is only ever the caller's own. The SDK never invents
 *   one, so a send without a key carries no `idempotency_key` member at all.
 *   It is scoped to the mailbox: the same key on another mailbox, or on
 *   `emails->send()`, is a separate send.
 *
 * With a key (at most 255 bytes; a blank key counts as none), the same
 * request again from the same mailbox within 7 days sends nothing, uses no
 * quota and returns the first send (same `id`, `messageId`, `threadId`).
 * The same key with a different request, or on another of the three sends,
 * raises {@see \EuroMail\Exceptions\ConflictException} (409) and sends
 * nothing.
 *
 * A send with a key may be retried under the client's `max_retries`; a send
 * without one never is, because a retry after a timeout could deliver the
 * message twice.
 */
final class AgentMailboxes extends Resource
{
    /** @return array<string, mixed> */
    public function get(string $mailboxId): array
    {
        return $this->unwrap($this->client->request('GET', '/v1/agent-mailboxes/' . $this->segment($mailboxId)));
    }

    /** @return array<string, mixed> */
    public function update(string $mailboxId, bool $skipSpamWebhooks): array
    {
        return $this->unwrap($this->client->request('PATCH', '/v1/agent-mailboxes/' . $this->segment($mailboxId), [
            'skip_spam_webhooks' => $skipSpamWebhooks,
        ]));
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function messages(string $mailboxId, array $filters = []): array
    {
        $path = '/v1/agent-mailboxes/' . $this->segment($mailboxId) . '/messages';
        return $this->client->request('GET', $this->path($path, $filters));
    }

    /**
     * Set the client timeout higher than the long poll. A poll can lease
     * a message even when the response is lost, so never retry it here.
     *
     * @return array<string, mixed>|null
     */
    public function waitForNextMessage(string $mailboxId, int $timeout = 10): ?array
    {
        if ($timeout < 1 || $timeout > 60) {
            throw new \InvalidArgumentException('Timeout must be between 1 and 60 seconds.');
        }
        $path = '/v1/agent-mailboxes/' . $this->segment($mailboxId) . '/messages/next';
        try {
            $result = $this->client->request('GET', $this->path($path, ['timeout' => $timeout]), null, ['retry' => false]);
        } catch (EuroMailException $e) {
            if ($e->getStatusCode() === 408 && $e->getErrorCode() === 'NO_MESSAGE') {
                return null;
            }
            throw $e;
        }
        $this->unwrap($result);
        if (!is_string($result['lease_token'] ?? null) || $result['lease_token'] === '') {
            throw new EuroMailException('Missing lease token.');
        }
        return $result;
    }

    public function ackMessage(string $mailboxId, string $messageId, string $leaseToken): void
    {
        $this->finishLease($mailboxId, $messageId, $leaseToken, 'ack');
    }

    public function nackMessage(string $mailboxId, string $messageId, string $leaseToken): void
    {
        $this->finishLease($mailboxId, $messageId, $leaseToken, 'nack');
    }

    private function finishLease(string $mailboxId, string $messageId, string $leaseToken, string $action): void
    {
        $path = '/v1/agent-mailboxes/' . $this->segment($mailboxId) . '/messages/' . $this->segment($messageId);
        $this->client->request('POST', $path . '/' . $action, ['lease_token' => $leaseToken], ['retry' => false]);
    }

    /**
     * Reply to a message the mailbox received.
     *
     * The request is "the same" for the idempotency key when the message id
     * and both bodies match.
     *
     * @param array{text_body?: string, html_body?: string, idempotency_key?: string|null} $params
     *        at least one of `text_body` and `html_body`
     */
    public function replyToMessage(string $mailboxId, string $messageId, array $params): OutboundMessage
    {
        return $this->send(
            '/v1/agent-mailboxes/' . $this->segment($mailboxId) . '/messages/' . $this->segment($messageId) . '/reply',
            $params
        );
    }

    /**
     * Reply in one of the mailbox's threads.
     *
     * The request is "the same" for the idempotency key when the thread id
     * and both bodies match.
     *
     * @param array{text_body?: string, html_body?: string, idempotency_key?: string|null} $params
     *        at least one of `text_body` and `html_body`
     */
    public function replyToThread(string $mailboxId, string $threadId, array $params): OutboundMessage
    {
        return $this->send(
            '/v1/agent-mailboxes/' . $this->segment($mailboxId) . '/threads/' . $this->segment($threadId) . '/reply',
            $params
        );
    }

    /**
     * Send a new message from the mailbox. `to` is one address, bare or as
     * `Name <address>`; `thread_id` continues a conversation of this mailbox.
     *
     * The request is "the same" for the idempotency key when `to`, `cc`,
     * `subject`, both bodies and `thread_id` match.
     *
     * @param array{
     *     to: string,
     *     subject: string,
     *     cc?: string[],
     *     text_body?: string,
     *     html_body?: string,
     *     thread_id?: string,
     *     idempotency_key?: string|null
     * } $params at least one of `text_body` and `html_body`
     */
    public function sendMessage(string $mailboxId, array $params): OutboundMessage
    {
        return $this->send('/v1/agent-mailboxes/' . $this->segment($mailboxId) . '/messages', $params);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function send(string $path, array $params): OutboundMessage
    {
        $key = $params['idempotency_key'] ?? null;
        $hasKey = !($key === null || (is_string($key) && trim($key) === ''));

        if (!$hasKey) {
            unset($params['idempotency_key']);
        }

        $response = $this->client->request('POST', $path, $params, ['retry' => $hasKey]);

        return OutboundMessage::fromArray($this->unwrap($response));
    }
}
