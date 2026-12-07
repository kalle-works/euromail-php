<?php

namespace EuroMail\Types;

/**
 * A message sent from an agent mailbox, as the three mailbox send routes
 * return it.
 */
class OutboundMessage
{
    /** The email's id, as used by `emails->get()`. */
    public ?string $id;
    public ?string $status;
    public ?string $messageId;
    public ?string $to;
    /** @var string[] */
    public array $cc;
    public ?string $subject;
    /** The mailbox conversation this message belongs to. */
    public ?string $threadId;
    /** The message as recorded in the mailbox's thread; null when it could not be recorded. */
    public ?string $mailboxMessageId;
    /** Whether the message was recorded in the mailbox's thread. */
    public bool $recorded;
    /** @var array<string, mixed> the response record exactly as the API returned it */
    public array $raw;

    /**
     * @param string[] $cc
     * @param array<string, mixed> $raw
     */
    public function __construct(
        ?string $id = null,
        ?string $status = null,
        ?string $messageId = null,
        ?string $to = null,
        array $cc = [],
        ?string $subject = null,
        ?string $threadId = null,
        ?string $mailboxMessageId = null,
        bool $recorded = false,
        array $raw = []
    ) {
        $this->id = $id;
        $this->status = $status;
        $this->messageId = $messageId;
        $this->to = $to;
        $this->cc = $cc;
        $this->subject = $subject;
        $this->threadId = $threadId;
        $this->mailboxMessageId = $mailboxMessageId;
        $this->recorded = $recorded;
        $this->raw = $raw;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $cc = $data['cc'] ?? [];

        return new self(
            $data['id'] ?? null,
            $data['status'] ?? null,
            $data['message_id'] ?? null,
            $data['to'] ?? null,
            is_array($cc) ? array_values($cc) : [],
            $data['subject'] ?? null,
            $data['thread_id'] ?? null,
            $data['mailbox_message_id'] ?? null,
            (bool) ($data['recorded'] ?? false),
            $data
        );
    }
}
