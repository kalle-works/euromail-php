<?php

namespace EuroMail\Types;

class EmailDetails extends SentEmail
{
    /** @var array<int, array<string, mixed>> */
    public array $events;

    /**
     * @param string[] $to
     * @param array<int, array<string, mixed>> $events
     * @param array<string, mixed> $raw
     */
    public function __construct(
        ?string $id = null,
        ?string $messageId = null,
        ?string $status = null,
        array $to = [],
        bool $sandbox = false,
        ?string $scheduledAt = null,
        ?string $createdAt = null,
        array $events = [],
        array $raw = []
    ) {
        parent::__construct($id, $messageId, $status, $to, $sandbox, $scheduledAt, $createdAt, $raw);
        $this->events = $events;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        // GET returns {email, events}. Older responses put the email fields
        // beside events. Keep the unmodified envelope available through raw.
        $email = is_array($data['email'] ?? null) ? $data['email'] : $data;
        return new self(
            $email['id'] ?? null,
            $email['message_id'] ?? null,
            $email['status'] ?? null,
            self::normalizeTo($email['to_address'] ?? $email['to'] ?? null),
            (bool) ($email['sandbox'] ?? false),
            $email['scheduled_at'] ?? null,
            $email['created_at'] ?? null,
            $data['events'] ?? [],
            $data
        );
    }
}
