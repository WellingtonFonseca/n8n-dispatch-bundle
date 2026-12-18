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

    /** Rows of the Excel file: the whole sheet is built in memory, so it holds far fewer than the CSV. */
    public const XLSX_MAX_ROWS = 5000;

    private const CHUNK = 1000;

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
     * @param array{contact?: int|null, dispatch?: int|null, from?: \DateTimeImmutable|null, to?: \DateTimeImmutable|null} $filter from/to in UTC
     *
     * @return array{list<string>, array<string, mixed>}
     */
    private function conditions(array $filter): array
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

        return [$where, $params];
    }

    /**
     * Oldest first inside the filter (the order of the facts); with a cap, the newest rows are kept. A limit of MAX_ROWS + 1 lets the caller tell the cap was hit.
     * Loads every row in memory: for a small cap only (the Excel file); the CSV reads stream().
     *
     * @param array{contact?: int|null, dispatch?: int|null, from?: \DateTimeImmutable|null, to?: \DateTimeImmutable|null} $filter from/to in UTC
     *
     * @return list<array{id: int|string, created_at: string, source: string, step: string, level: string, contact_id: int|string|null, dispatch_id: int|string|null, message: string|null}>
     */
    public function filtered(array $filter, int $limit = self::MAX_ROWS): array
    {
        [$where, $params] = $this->conditions($filter);

        $sql = 'SELECT id, created_at, source, step, level, contact_id, dispatch_id, message FROM '.$this->getTableName()
            .($where ? ' WHERE '.implode(' AND ', $where) : '')
            .' ORDER BY created_at DESC, id DESC LIMIT '.max(1, min($limit, self::MAX_ROWS + 1));

        return array_reverse($this->getEntityManager()->getConnection()->fetchAllAssociative($sql, $params));
    }

    /**
     * Where the newest $limit rows of the filter start, and whether older rows were left out.
     *
     * @param array{contact?: int|null, dispatch?: int|null, from?: \DateTimeImmutable|null, to?: \DateTimeImmutable|null} $filter
     *
     * @return array{truncated: bool, start: array{string, int}|null} start: [created_at, id] of the oldest kept row; null = from the first row
     */
    public function window(array $filter, int $limit): array
    {
        $limit            = max(1, $limit);
        [$where, $params] = $this->conditions($filter);

        $sql = 'SELECT created_at, id FROM '.$this->getTableName()
            .($where ? ' WHERE '.implode(' AND ', $where) : '')
            .' ORDER BY created_at DESC, id DESC LIMIT 2 OFFSET '.($limit - 1);

        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative($sql, $params);

        if ([] === $rows) {
            return ['truncated' => false, 'start' => null];
        }

        return ['truncated' => isset($rows[1]), 'start' => [(string) $rows[0]['created_at'], (int) $rows[0]['id']]];
    }

    /**
     * The rows from $start on, oldest first, read in small chunks (never the whole set in memory): for the CSV.
     *
     * @param array{contact?: int|null, dispatch?: int|null, from?: \DateTimeImmutable|null, to?: \DateTimeImmutable|null} $filter
     * @param array{string, int}|null                                                                                       $start from window()
     *
     * @return \Generator<int, array{id: int|string, created_at: string, source: string, step: string, level: string, contact_id: int|string|null, dispatch_id: int|string|null, message: string|null}>
     */
    public function stream(array $filter, ?array $start, int $limit): \Generator
    {
        $connection       = $this->getEntityManager()->getConnection();
        [$where, $params] = $this->conditions($filter);
        $after            = null;
        $sent             = 0;

        while ($sent < $limit) {
            $conditions = $where;
            $bound      = $params;

            if (null !== $after) {
                $conditions[]    = '(created_at > :c OR (created_at = :c AND id > :i))';
                $bound['c']      = $after[0];
                $bound['i']      = $after[1];
            } elseif (null !== $start) {
                $conditions[]    = '(created_at > :c OR (created_at = :c AND id >= :i))';
                $bound['c']      = $start[0];
                $bound['i']      = $start[1];
            }

            $want = min(self::CHUNK, $limit - $sent);
            $sql  = 'SELECT id, created_at, source, step, level, contact_id, dispatch_id, message FROM '.$this->getTableName()
                .($conditions ? ' WHERE '.implode(' AND ', $conditions) : '')
                .' ORDER BY created_at ASC, id ASC LIMIT '.min(self::CHUNK, $limit - $sent);

            $rows = $connection->fetchAllAssociative($sql, $bound);

            foreach ($rows as $row) {
                ++$sent;
                $after = [(string) $row['created_at'], (int) $row['id']];

                yield $row;
            }

            if (count($rows) < $want) {
                return;
            }
        }
    }
}
