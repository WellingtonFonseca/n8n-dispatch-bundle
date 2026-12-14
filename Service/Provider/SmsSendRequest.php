<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Service\Provider;

/**
 * What one SMS needs to be handed to another plugin: the contact, the phone (digits only), the final text and the number.
 * toArray() is also what the log shows as the body of the dispatch.
 */
final class SmsSendRequest
{
    /** What the send is, told to the provider so it can tell campaign sends from segment sends (the Infobip plugin requires it). */
    public const ORIGIN_CAMPAIGN = 'campaign';
    public const ORIGIN_SEGMENT  = 'segment';

    public function __construct(
        public readonly int $contactId,
        public readonly string $phone,
        public readonly string $text,
        public readonly int $numberId,
        public readonly ?int $campaignId,
        public readonly ?int $campaignEventId,
        /** The campaign log of the dispatch: the provider sends it back with the delivery report. Not part of the body the log shows. */
        public readonly ?int $logId = null,
        /** ORIGIN_*: this plugin only sends from a campaign step today. Not part of the body the log shows. */
        public readonly string $origin = self::ORIGIN_CAMPAIGN,
    ) {
    }

    public function withLogId(?int $logId): self
    {
        return new self($this->contactId, $this->phone, $this->text, $this->numberId, $this->campaignId, $this->campaignEventId, $logId, $this->origin);
    }

    /**
     * The phone as Infobip wants it: digits only (no +, spaces, parentheses or dashes).
     */
    public static function digitsOf(string $phone): string
    {
        return (string) preg_replace('/\D+/', '', $phone);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'contact_id' => $this->contactId,
            'phone'      => $this->phone,
            'text'       => $this->text,
            'number_id'  => $this->numberId,
        ];
    }

    /**
     * The request again from what the log kept of it (toArray()), for a resend. Null when the log has no usable request.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data, ?int $campaignId, ?int $campaignEventId): ?self
    {
        foreach (['contact_id', 'phone', 'text', 'number_id'] as $key) {
            if (!isset($data[$key]) || !is_scalar($data[$key])) {
                return null;
            }
        }

        return new self((int) $data['contact_id'], (string) $data['phone'], (string) $data['text'], (int) $data['number_id'], $campaignId, $campaignEventId);
    }
}
