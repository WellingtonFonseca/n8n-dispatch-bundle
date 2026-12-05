<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Service\Provider\Infobip;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\LeadBundle\Entity\DoNotContact;
use Mautic\LeadBundle\Model\DoNotContact as DncModel;
use MauticPlugin\MauticInfobipBundle\Event\SmsReportEvent;
use MauticPlugin\MauticInfobipBundle\InfobipEvents;
use MauticPlugin\MauticInfobipBundle\Service\InfobipErrorCodes;
use MauticPlugin\N8nDispatchBundle\Entity\DispatchTracking;
use MauticPlugin\N8nDispatchBundle\Entity\SmsTemplate;
use MauticPlugin\N8nDispatchBundle\Service\Alert\SmsAccountAlert;
use MauticPlugin\N8nDispatchBundle\Service\Provider\HsmProviderOutcome;
use MauticPlugin\N8nDispatchBundle\Service\StatusTracker;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Applies the delivery report Infobip posted for an SMS of a campaign step to its dispatch log (the callbackData of the message is
 * the log id). Like the gateway it names the Infobip plugin's classes, so Config/services.php registers it only where they exist.
 *
 * - A report that arrives before the log holds the message id is refused with an exception (the webhook answers 503, Infobip retries);
 *   the history entry is not written twice for the same message and state, so a retried batch is harmless.
 * - The card (metadata.n8ndispatch.delivery) says how the message ended; only the report of the message the log holds now counts
 *   (a resend gets a new message id; the report of the old one goes to the history only).
 * - A permanent error about the contact (number gone, STOP) puts the contact on Do Not Contact for sms, as an email bounce does;
 *   that is a fact about the phone, so it is applied even for an old message.
 * - An error about the account raises the alert `sms.account_error`.
 */
final class InfobipReportSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly StatusTracker $statusTracker,
        private readonly DncModel $dncModel,
        private readonly SmsAccountAlert $accountAlert,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [InfobipEvents::SMS_REPORT => 'onReport'];
    }

    public function onReport(SmsReportEvent $event): void
    {
        $logId = ctype_digit((string) $event->getCallbackData()) ? (int) $event->getCallbackData() : 0;
        $log   = $logId > 0 ? $this->em->getRepository(LeadEventLog::class)->find($logId) : null;

        if (!$log instanceof LeadEventLog) {
            $this->logger->warning('N8N Dispatch: an Infobip delivery report names no dispatch log.', ['message_id' => $event->getMessageId()]);

            return;
        }

        $metadata = $log->getMetadata();
        $card     = $metadata['n8ndispatch'] ?? null;

        // The campaign batch writes the card after Infobip accepted the message; a report that wins that race is not lost: the error
        // makes the webhook answer 503 and Infobip sends it again.
        if (!is_array($card)) {
            throw new \RuntimeException(sprintf('Dispatch log %d has no dispatch card yet; the report of %s is retried.', $logId, $event->getMessageId()));
        }

        // Not ours: a log of another channel, or of another Infobip number than the one that sent it.
        if (SmsTemplate::PROVIDER_INFOBIP !== ($card['mode'] ?? null) || (int) ($card['request']['number_id'] ?? 0) !== $event->getNumberId()) {
            $this->logger->warning('N8N Dispatch: an Infobip delivery report does not match its dispatch log.', ['log_id' => $logId, 'message_id' => $event->getMessageId()]);

            return;
        }

        // A card without message id (refused resend) has no current message: history and DNC only.
        $current = '' !== (string) ($card['message_id'] ?? '') && (string) $card['message_id'] === $event->getMessageId();
        $kind    = $event->getKind();
        $failed  = in_array($event->getState(), HsmProviderOutcome::DELIVERY_FAILED_STATES, true);

        $this->statusTracker->recordDelivery(
            $logId,
            'infobip',
            $event->getMessageId(),
            $this->outcomeOf($event->getState()),
            null !== $event->getErrorName() ? $event->getErrorName().': '.$event->getDescription() : $event->getDescription(),
            $event->getRaw(),
        );

        if ($failed && InfobipErrorCodes::isContactKind($kind)) {
            $this->markDoNotContact($log, $event);
        }

        if (!$current) {
            return;
        }

        // A replayed (503) non-final report must not overwrite a final state already on the card.
        $stored = (string) ($card['delivery']['state'] ?? '');
        if ('' !== $stored && 'pending' !== $stored && 'pending' === $event->getState()) {
            return;
        }

        $card['delivery'] = [
            'state'       => $event->getState(),
            'status'      => $event->getStatusName(),
            'error'       => $event->getErrorName(),
            'permanent'   => $event->isPermanent(),
            'kind'        => $kind,
            'text_key'    => $event->getTextKey(),
            'description' => $event->getDescription(),
            'at'          => $event->getDoneAt(),
        ];
        $log->setMetadata(['n8ndispatch' => $card] + $metadata);
        $this->em->persist($log);
        $this->em->flush();

        if ($failed && InfobipErrorCodes::KIND_ACCOUNT === $kind) {
            $this->accountAlert->raise($event->getNumberId(), (string) ($event->getErrorName() ?? $event->getStatusName()), $event->getDescription(), $log);
        }
    }

    private function outcomeOf(string $state): string
    {
        return match ($state) {
            'delivered' => DispatchTracking::OUTCOME_SUCCESS,
            'pending'   => DispatchTracking::OUTCOME_PENDING,
            default     => DispatchTracking::OUTCOME_ERROR,
        };
    }

    /**
     * The contact is not marked when it already is (the model checks), and a contact who unsubscribed by himself stays so.
     */
    private function markDoNotContact(LeadEventLog $log, SmsReportEvent $event): void
    {
        $reason = InfobipErrorCodes::KIND_CONTACT_UNSUBSCRIBE === $event->getKind() ? DoNotContact::UNSUBSCRIBED : DoNotContact::BOUNCED;

        $this->dncModel->addDncForContact((int) $log->getLead()->getId(), 'sms', $reason, 'Infobip: '.($event->getErrorName() ?? $event->getStatusName()));
    }
}
