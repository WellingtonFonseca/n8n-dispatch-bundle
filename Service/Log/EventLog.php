<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Service\Log;

use MauticPlugin\N8nDispatchBundle\Entity\EventLogEntry;
use MauticPlugin\N8nDispatchBundle\Entity\EventLogEntryRepository;
use Psr\Log\LoggerInterface;

/**
 * Writes the step-by-step log of the "Log" tab. A failure to write is logged and goes no further: the log is a view,
 * it must never break a send, a Resend or a job. Nothing secret goes in: callers pass ids, statuses and short reasons,
 * and URLs are masked here.
 */
class EventLog
{
    public function __construct(
        private EventLogEntryRepository $entries,
        private LoggerInterface $logger,
    ) {
    }

    public function info(string $source, string $step, ?int $contactId = null, ?int $dispatchId = null, ?string $message = null): void
    {
        $this->write($source, $step, EventLogEntry::LEVEL_INFO, $contactId, $dispatchId, $message);
    }

    public function error(string $source, string $step, ?int $contactId = null, ?int $dispatchId = null, ?string $message = null): void
    {
        $this->write($source, $step, EventLogEntry::LEVEL_ERROR, $contactId, $dispatchId, $message);
    }

    private function write(string $source, string $step, string $level, ?int $contactId, ?int $dispatchId, ?string $message): void
    {
        try {
            // a webhook address (its path is a secret in n8n) never stays in the log
            $message = null === $message ? null : preg_replace('#https?://[^\s"\']+#', '[url]', $message);
            $this->entries->record(new \DateTimeImmutable(), $source, $step, $level, $contactId, $dispatchId, $message);
        } catch (\Throwable $e) {
            $this->logger->error('N8nDispatch: event log not written: '.$e->getMessage());
        }
    }

    /**
     * Same as info()/error() for a caller that may have no log (a service built without it): does nothing then.
     */
    public static function note(?self $log, string $source, string $step, ?int $contactId = null, ?int $dispatchId = null, ?string $message = null, bool $error = false): void
    {
        if (null === $log) {
            return;
        }

        $error ? $log->error($source, $step, $contactId, $dispatchId, $message) : $log->info($source, $step, $contactId, $dispatchId, $message);
    }
}
