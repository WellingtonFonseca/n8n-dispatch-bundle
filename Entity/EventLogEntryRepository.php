<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Entity;

use Mautic\CoreBundle\Entity\CommonRepository;

/**
 * @extends CommonRepository<EventLogEntry>
 */
class EventLogEntryRepository extends CommonRepository
{
    public const KEEP_DAYS = 30;

    /** Rows a screen or a downloaded file may hold: the filter narrows it, the cap keeps a file sendable. */
    public const MAX_ROWS = 50000;

    /** The old rows are dropped at most once per this many seconds (a send writes many rows). */
    private const PRUNE_EVERY_SECONDS = 600;

    private static int $lastPrune = 0;

    public function getTableAlias(): string
    {
        return 'el';
    }

    public function record(\DateTimeImmutable $now, string $source, string $step, string $level, ?int $contactId, ?int $dispatchId, ?string $message): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $table      = $this->getTableName();
        $utcNow     = $now->setTimezone(new \DateTimeZone('UTC'));

        if ($utcNow->getTimestamp() - self::$lastPrune >= self::PRUNE_EVERY_SECONDS) {
            self::$lastPrune = $utcNow->getTimestamp();
            $connection->executeStatement(
                "DELETE FROM {$table} WHERE created_at < :oldest",
                ['oldest' => $utcNow->modify('-'.self::KEEP_DAYS.' days')->format('Y-m-d H:i:s')]
            );
        }

        $connection->insert($table, [
            'created_at'  => $utcNow->format('Y-m-d H:i:s'),
            'source'      => mb_substr($source, 0, 191),
            'step'        => mb_substr($step, 0, 191),
            'level'       => $level,
            'contact_id'  => $contactId,
            'dispatch_id' => $dispatchId,
            'message'     => null === $message ? null : mb_substr($message, 0, 2000),
        ]);
    }

    /**
     * Oldest first inside the filter (the order of the facts); with a cap, the newest rows are kept. A limit of MAX_ROWS + 1 lets the caller tell the cap was hit.
     *
     * @param array{contact?: int|null, dispatch?: int|null, from?: \DateTimeImmutable|null, to?: \DateTimeImmutable|null} $filter from/to in UTC
     *
     * @return list<array{id: int|string, created_at: string, source: string, step: string, level: string, contact_id: int|string|null, dispatch_id: int|string|null, message: string|null}>
     */
    public function filtered(array $filter, int $limit = self::MAX_ROWS): array
    {
        $where  = [];
        $params = [];

        if (!empty($filter['contact'])) {
            $where[]           = 'contact_id = :contact';
            $params['contact'] = $filter['contact'];
        }

        if (!empty($filter['dispatch'])) {
            $where[]            = 'dispatch_id = :dispatch';
            $params['dispatch'] = $filter['dispatch'];
        }

        if (($filter['from'] ?? null) instanceof \DateTimeImmutable) {
            $where[]        = 'created_at >= :from';
            $params['from'] = $filter['from']->format('Y-m-d H:i:s');
        }

        if (($filter['to'] ?? null) instanceof \DateTimeImmutable) {
            $where[]      = 'created_at <= :to';
            $params['to'] = $filter['to']->format('Y-m-d H:i:s');
        }

        $sql = 'SELECT id, created_at, source, step, level, contact_id, dispatch_id, message FROM '.$this->getTableName()
            .($where ? ' WHERE '.implode(' AND ', $where) : '')
            .' ORDER BY created_at DESC, id DESC LIMIT '.max(1, min($limit, self::MAX_ROWS + 1));

        return array_reverse($this->getEntityManager()->getConnection()->fetchAllAssociative($sql, $params));
    }
}
