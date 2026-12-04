<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Service\Provider;

use MauticPlugin\N8nDispatchBundle\Entity\SmsTemplate;

/**
 * What the SMS template form offers and refuses about the send provider, from what the gateway says about the Infobip plugin.
 * Same role as HsmProviderPolicy; the entity (Entity/Validation/SmsProviderFields) checks what it knows alone.
 */
class SmsProviderPolicy
{
    public const FIELD_PROVIDER = 'provider';
    public const FIELD_NUMBER   = 'infobipNumberId';

    public const UNAVAILABLE    = 'mautic.n8ndispatch.smstemplate.error.infobip_unavailable';
    public const NUMBER_MISSING = 'mautic.n8ndispatch.smstemplate.error.infobip_number_missing';

    public function __construct(private readonly SmsProviderGateway $gateway)
    {
    }

    public function isAvailable(): bool
    {
        return $this->gateway->isAvailable();
    }

    /**
     * Label key => value for the provider select. Infobip is offered when its plugin is available, and also to a template
     * already saved on it (without its own value in the list the edit form would refuse it).
     *
     * @return array<string, string>
     */
    public function providerChoices(string $current): array
    {
        $choices = ['mautic.n8ndispatch.smstemplate.provider.n8n' => SmsTemplate::PROVIDER_N8N];

        if ($this->gateway->isAvailable() || SmsTemplate::PROVIDER_INFOBIP === $current) {
            $choices['mautic.n8ndispatch.smstemplate.provider.infobip'] = SmsTemplate::PROVIDER_INFOBIP;
        }

        return $choices;
    }

    /**
     * Name => id for the Router select: the published numbers. A saved number that is no longer there (deleted or unpublished)
     * stays in the list under a warning label, so the form shows it and refuses the save with a clear message.
     *
     * @param string $missingLabel the label of that case, with %id% for the number
     *
     * @return array<string, int>
     */
    public function numberChoices(?int $current, string $missingLabel): array
    {
        $choices = array_flip($this->gateway->numbers());

        if (null !== $current && !in_array($current, $choices, true)) {
            $choices[str_replace('%id%', (string) $current, $missingLabel)] = $current;
        }

        return $choices;
    }

    /**
     * The name of a number, or the warning label with its id when it is gone (or the plugin is not there).
     *
     * @param string $missingLabel the label of that case, with %id% for the number
     */
    public function numberLabel(int $id, string $missingLabel): string
    {
        return $this->gateway->numberName($id) ?? str_replace('%id%', (string) $id, $missingLabel);
    }

    /**
     * The first thing the Infobip plugin says is wrong, as [field, message key], or null. A missing number is left to the
     * entity's own required rule.
     *
     * @return array{0: string, 1: string}|null
     */
    public function problem(string $provider, ?int $number): ?array
    {
        if (SmsTemplate::PROVIDER_INFOBIP !== $provider) {
            return null;
        }

        if (!$this->gateway->isAvailable()) {
            return [self::FIELD_PROVIDER, self::UNAVAILABLE];
        }

        if (null === $number || $number < 1) {
            return null;
        }

        return null === $this->gateway->numberName($number) ? [self::FIELD_NUMBER, self::NUMBER_MISSING] : null;
    }
}
