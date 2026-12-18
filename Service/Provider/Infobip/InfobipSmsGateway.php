<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Service\Provider\Infobip;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\PluginBundle\Helper\IntegrationHelper;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Integration\MauticInfobipIntegration;
use MauticPlugin\MauticInfobipBundle\Service\InfobipSmsSender;
use MauticPlugin\MauticInfobipBundle\Service\InfobipErrorCodes;
use MauticPlugin\N8nDispatchBundle\Entity\EventLogEntry;
use MauticPlugin\N8nDispatchBundle\Service\Log\EventLog;
use MauticPlugin\N8nDispatchBundle\Service\Provider\SmsProviderGateway;
use MauticPlugin\N8nDispatchBundle\Service\Provider\SmsSendRequest;
use MauticPlugin\N8nDispatchBundle\Service\Provider\SmsSendResult;
use Psr\Log\LoggerInterface;

/**
 * The gateway of an instance that has the Infobip plugin. It is the only class of this plugin that names that plugin's
 * classes, and Config/services.php registers it only where they exist (the folder is also kept out of the automatic
 * service loading).
 *
 * "Available" = its integration is published. The numbers are the published ones of its own table, read through Doctrine;
 * the send is InfobipSmsSender::send(): from there the send log, reports, DNC, alerts and recovery belong to that plugin.
 */
final class InfobipSmsGateway implements SmsProviderGateway
{
    private ?bool $available = null;

    public function __construct(
        private readonly IntegrationHelper $integrations,
        private readonly EntityManagerInterface $entityManager,
        private readonly InfobipSmsSender $sender,
        private readonly LoggerInterface $logger,
        private readonly ?EventLog $eventLog = null,
    ) {
    }

    public function isAvailable(): bool
    {
        return $this->available ??= $this->integrationIsPublished();
    }

    public function numbers(): array
    {
        if (!$this->isAvailable()) {
            return [];
        }

        $numbers = [];

        foreach ($this->entityManager->getRepository(InfobipNumber::class)->findBy(['isPublished' => true], ['name' => 'ASC']) as $number) {
            $numbers[(int) $number->getId()] = (string) $number->getName();
        }

        return $numbers;
    }

    public function numberName(int $id): ?string
    {
        if (!$this->isAvailable()) {
            return null;
        }

        $number = $this->entityManager->getRepository(InfobipNumber::class)->find($id);

        return null !== $number && $number->getIsPublished() ? (string) $number->getName() : null;
    }

    public function send(SmsSendRequest $request): SmsSendResult
    {
        EventLog::note($this->eventLog, EventLogEntry::SOURCE_INFOBIP, 'sms send to Infobip plugin (number #'.$request->numberId.', '.$request->origin.')', $request->contactId, $request->logId, 'campaign log #'.($request->logId ?? '-'));
        try {
            $result = $this->deliver($request);
        } catch (\Throwable $e) {
            EventLog::note($this->eventLog, EventLogEntry::SOURCE_INFOBIP, 'sms send failed with an error', $request->contactId, $request->logId, $e->getMessage(), true);

            throw $e;
        }

        EventLog::note(
            $this->eventLog,
            EventLogEntry::SOURCE_INFOBIP,
            $result->accepted ? 'sms accepted by Infobip' : 'sms refused by Infobip',
            $request->contactId,
            $request->logId,
            $result->accepted ? 'message id '.($result->messageId ?? '-').', HTTP '.($result->httpStatus ?? '-') : trim(($result->code ? $result->code.': ' : '').($result->error ?? '').' HTTP '.($result->httpStatus ?? '-')),
            !$result->accepted,
        );

        return $result;
    }

    private function deliver(SmsSendRequest $request): SmsSendResult
    {
        if (!$this->isAvailable()) {
            return SmsSendResult::refused('The Infobip plugin is not available on this instance.');
        }

        try {
            $number = $this->entityManager->getRepository(InfobipNumber::class)->find($request->numberId);

            if (null === $number || !$number->getIsPublished()) {
                return SmsSendResult::refused(sprintf('The Infobip number #%d does not exist or is not published.', $request->numberId));
            }

            $answer = $this->sender->send($number, $request->contactId, $request->phone, $request->text, ['source' => 'n8n-dispatch', 'origin' => $request->origin, 'campaignLogId' => $request->logId]);
        } catch (\Throwable $e) {
            $this->logger->error('N8N Dispatch: the Infobip plugin failed while sending an SMS.', ['error' => $e->getMessage(), 'contact_id' => $request->contactId]);

            return SmsSendResult::refused($e->getMessage());
        }

        if ($answer['accepted']) {
            return SmsSendResult::accepted($answer['messageId'], $answer['status'], $answer['response']);
        }

        $code = $answer['code'] ?? null;

        return SmsSendResult::refused(
            $answer['error'] ?? 'Infobip refused the message.',
            $answer['status'],
            $answer['response'],
            $code,
            null !== $code && InfobipErrorCodes::KIND_ACCOUNT === InfobipErrorCodes::kindOf($code),
        );
    }

    private function integrationIsPublished(): bool
    {
        $integration = $this->integrations->getIntegrationObject(MauticInfobipIntegration::NAME);

        return false !== $integration && null !== $integration && (bool) $integration->getIntegrationSettings()->getIsPublished();
    }
}
