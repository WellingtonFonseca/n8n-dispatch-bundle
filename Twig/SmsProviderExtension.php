<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Twig;

use MauticPlugin\N8nDispatchBundle\Service\Provider\SmsProviderPolicy;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * What the screens show of an Infobip number picked by an SMS template (details of the template, card of a dispatch): its name,
 * or the warning label with its id when it is gone. Rules in Service/Provider/SmsProviderPolicy.php.
 */
class SmsProviderExtension extends AbstractExtension
{
    public function __construct(
        private readonly SmsProviderPolicy $policy,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('n8ndispatch_sms_number_label', [$this, 'numberLabel'])];
    }

    public function numberLabel(int $id): string
    {
        return $this->policy->numberLabel($id, $this->translator->trans('mautic.n8ndispatch.smstemplate.infobip_number.missing'));
    }
}
