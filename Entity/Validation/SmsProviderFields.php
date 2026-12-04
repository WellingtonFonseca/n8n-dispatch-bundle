<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Entity\Validation;

use MauticPlugin\N8nDispatchBundle\Entity\SmsTemplate;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Class-level rule for the fields that depend on how the SMS template is sent (SmsTemplate::provider).
 *
 * n8n: no number (any value the template had before is dropped by the form). Infobip: the number (the Router) is required.
 * Whether the plugin is installed and the number is still active is checked by the form, which has the gateway.
 *
 * Used as a callable array in the entity's validator metadata (not a closure: the validator caches that metadata).
 */
final class SmsProviderFields
{
    public const PROVIDER_INVALID = 'mautic.n8ndispatch.smstemplate.error.provider_invalid';
    public const NUMBER_REQUIRED  = 'mautic.n8ndispatch.smstemplate.error.infobip_number_required';

    public static function validate(SmsTemplate $template, ExecutionContextInterface $context): void
    {
        match ($template->getProvider()) {
            SmsTemplate::PROVIDER_N8N     => null,
            SmsTemplate::PROVIDER_INFOBIP => self::validateInfobip($template, $context),
            default                       => $context->buildViolation(self::PROVIDER_INVALID)->atPath('provider')->addViolation(),
        };
    }

    private static function validateInfobip(SmsTemplate $template, ExecutionContextInterface $context): void
    {
        $number = $template->getInfobipNumberId();

        if (null === $number || $number < 1) {
            $context->buildViolation(self::NUMBER_REQUIRED)->atPath('infobipNumberId')->addViolation();
        }
    }
}
