<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Service\Provider;

/**
 * What the other plugin answered to one SMS: it took it ("accepted") or it did not, and why. Delivery reports are not tracked here.
 */
final class SmsSendResult
{
    private function __construct(
        public readonly bool $accepted,
        public readonly ?string $messageId,
        public readonly ?int $httpStatus,
        public readonly ?string $error,
        public readonly ?string $response,
        /** The provider's name for a refusal (e.g. REJECTED_NOT_ENOUGH_CREDITS), when it gave one. */
        public readonly ?string $code = null,
        /** The refusal is about the account (credit, limit, sender), not about this message. */
        public readonly bool $accountError = false,
    ) {
    }

    public static function accepted(?string $messageId, ?int $httpStatus, ?string $response): self
    {
        return new self(true, $messageId, $httpStatus, null, $response);
    }

    public static function refused(string $error, ?int $httpStatus = null, ?string $response = null, ?string $code = null, bool $accountError = false): self
    {
        return new self(false, null, $httpStatus, $error, $response, $code, $accountError);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'accepted'    => $this->accepted,
            'message_id'  => $this->messageId,
            'http_status' => $this->httpStatus,
            'error'       => $this->error,
            'response'    => $this->response,
            'code'        => $this->code,
        ];
    }
}
