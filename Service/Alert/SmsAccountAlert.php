<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Service\Alert;

use Mautic\CampaignBundle\Entity\LeadEventLog;
use MauticPlugin\N8nDispatchBundle\Service\Provider\SmsProviderGateway;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The alert `sms.account_error`: Infobip refused an SMS, or reported it undelivered, because of the ACCOUNT (no credit, a limit,
 * a blocked sender, spam), not because of the contact. Once per number and error in 6 hours: a campaign hits the same wall
 * for every contact.
 */
class SmsAccountAlert
{
    private const COOLDOWN_SECONDS = 21600;

    public function __construct(
        private AlertSender $sender,
        private CampaignLink $link,
        private SmsProviderGateway $gateway,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @param string $code        the provider's error name (e.g. EC_MONTHLY_LIMIT_REACHED)
     * @param string $description the provider's own text, used when the code has no translation
     */
    public function raise(int $numberId, string $code, string $description, ?LeadEventLog $log): void
    {
        $key  = 'mautic.infobip.report.error.'.$code;
        $text = $this->translator->trans($key);
        $data = [
            'number'      => ['id' => $numberId, 'name' => $this->gateway->numberName($numberId)],
            'code'        => $code,
            'description' => $description,
            'text'        => $text !== $key ? $text : $description,
        ];

        if (null !== $log) {
            $step = $log->getEvent();

            $data += [
                'log_id'     => $log->getId(),
                'contact_id' => $log->getLead()->getId(),
                'step'       => ['id' => $step->getId(), 'name' => $step->getName()],
                'campaign'   => $this->link->reference($step->getCampaign()),
            ];
        }

        $this->sender->send('sms.account_error', $data, 'infobip_account:'.$numberId.':'.$code, self::COOLDOWN_SECONDS);
    }
}
