<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Service\Provider\Infobip;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Service\InfobipClient;
use MauticPlugin\MauticInfobipBundle\Service\SmsReportMapper;
use MauticPlugin\N8nDispatchBundle\Entity\SmsTemplate;
use Psr\Log\LoggerInterface;

/**
 * The redundancy of the report webhook: when Mautic was down while Infobip pushed a delivery report, the report is lost.
 * This asks Infobip for the status of the SMS that still have no final state (GET /sms/3/logs by message id, read-only: it
 * never consumes anything, so the webhook keeps working) and applies each answer through InfobipReportSubscriber, the same
 * path as the webhook (history dedupe, Do Not Contact, account alert, final-state rule). Run hourly by a cron line.
 *
 * Infobip keeps the logs of the last 48 hours, so older messages are not asked about.
 */
final class InfobipStatusRecovery
{
    public const MAX_AGE_HOURS = 48;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly InfobipClient $client,
        private readonly InfobipReportSubscriber $subscriber,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{asked: int, applied: int, unknown: int, calls: int, skipped_numbers: int, errors: int}
     */
    public function run(int $maxAgeHours = self::MAX_AGE_HOURS, ?\DateTimeImmutable $now = null): array
    {
        $now     = $now ?? new \DateTimeImmutable();
        $hours   = max(1, min($maxAgeHours, self::MAX_AGE_HOURS));
        $summary = ['asked' => 0, 'applied' => 0, 'unknown' => 0, 'calls' => 0, 'skipped_numbers' => 0, 'errors' => 0];

        foreach ($this->pendingByNumber($now->modify(sprintf('-%d hours', $hours))) as $numberId => $logIds) {
            $number = $this->em->getRepository(InfobipNumber::class)->find($numberId);

            if (!$number instanceof InfobipNumber || !$number->getIsPublished()) {
                continue;
            }

            $this->recoverNumber($number, $logIds, $summary);
        }

        return $summary;
    }

    /**
     * @param array<string, int> $logIds message id => log id
     * @param array<string, int> $summary
     */
    private function recoverNumber(InfobipNumber $number, array $logIds, array &$summary): void
    {
        $numberId = (int) $number->getId();

        foreach (array_chunk($logIds, InfobipClient::LOGS_MAX_IDS, true) as $chunk) {
            $answer = $this->client->fetchLogs($number, array_map('strval', array_keys($chunk)));
            ++$summary['calls'];
            $summary['asked'] += count($chunk);

            if (!$answer['ok']) {
                // 403: the key lacks the scope sms:logs:read. One warning per number, the other numbers go on.
                if (403 === $answer['status']) {
                    ++$summary['skipped_numbers'];
                    $this->logger->warning('N8N Dispatch: the Infobip key of the number cannot read message logs (scope sms:logs:read); delivery status recovery skipped.', ['number_id' => $numberId]);

                    return;
                }

                ++$summary['errors'];
                $this->logger->warning('N8N Dispatch: Infobip message logs could not be read.', ['number_id' => $numberId, 'status' => $answer['status']]);

                return;
            }

            $found = [];

            foreach ($answer['results'] as $result) {
                $messageId = (string) ($result['messageId'] ?? '');

                // The logs do not echo callbackData: the log id is what we selected the message by.
                $event = isset($chunk[$messageId]) ? SmsReportMapper::toEvent($numberId, $result, (string) $chunk[$messageId]) : null;

                if (null === $event) {
                    continue;
                }

                $found[$messageId] = true;

                try {
                    $this->subscriber->onReport($event);
                    ++$summary['applied'];
                } catch (\Throwable $e) {
                    ++$summary['errors'];
                    $this->logger->warning('N8N Dispatch: an Infobip logged status could not be applied.', ['message_id' => $messageId, 'error' => $e->getMessage()]);
                }
            }

            $summary['unknown'] += count($chunk) - count($found);
        }
    }

    /**
     * The Infobip SMS of the window that hold a message id and no final delivery state yet.
     *
     * @return array<int, array<string, int>> number id => message id => log id
     */
    private function pendingByNumber(\DateTimeImmutable $since): array
    {
        $logs = $this->em->getRepository(LeadEventLog::class)->createQueryBuilder('l')
            ->select('l.id', 'l.metadata')
            ->where('l.dateTriggered >= :since')
            ->andWhere('l.metadata LIKE :marker')
            ->setParameter('since', $since)
            ->setParameter('marker', '%'.SmsTemplate::PROVIDER_INFOBIP.'%')
            ->getQuery()
            ->toIterable([], \Doctrine\ORM\Query::HYDRATE_ARRAY);

        $pending = [];

        foreach ($logs as $log) {
            $card      = (is_array($log['metadata']) ? $log['metadata'] : [])['n8ndispatch'] ?? null;
            $messageId = is_array($card) ? (string) ($card['message_id'] ?? '') : '';
            $state     = is_array($card) ? (string) ($card['delivery']['state'] ?? '') : '';

            if ('' === $messageId || SmsTemplate::PROVIDER_INFOBIP !== ($card['mode'] ?? null) || ('' !== $state && 'pending' !== $state)) {
                continue;
            }

            $numberId = (int) ($card['request']['number_id'] ?? 0);

            if ($numberId > 0) {
                $pending[$numberId][$messageId] = (int) $log['id'];
            }
        }

        return $pending;
    }
}
