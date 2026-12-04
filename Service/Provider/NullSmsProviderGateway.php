<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Service\Provider;

/**
 * The gateway of an instance without the Infobip plugin: nothing is available, nothing is listed.
 */
final class NullSmsProviderGateway implements SmsProviderGateway
{
    public function isAvailable(): bool
    {
        return false;
    }

    public function numbers(): array
    {
        return [];
    }

    public function numberName(int $id): ?string
    {
        return null;
    }

    public function send(SmsSendRequest $request): SmsSendResult
    {
        return SmsSendResult::refused('The Infobip plugin is not available on this instance.');
    }
}
