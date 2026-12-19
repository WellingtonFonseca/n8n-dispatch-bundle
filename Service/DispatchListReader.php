<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use MauticPlugin\N8nDispatchBundle\Entity\DispatchTracking;
use MauticPlugin\N8nDispatchBundle\Entity\HsmTemplate;
use MauticPlugin\N8nDispatchBundle\Entity\SmsTemplate;
use MauticPlugin\N8nDispatchBundle\Service\Provider\HsmProviderOutcome;

/**
 * Feeds the N8N Dispatch > Dispatches table: one row per campaign log of the
 * three n8n actions that really tried to dispatch (its metadata carries the
 * 'n8ndispatch' block), newest first, with the template's name and the
 * contact's name.
 *
 * The template is not on the log: it is a property of the campaign event
 * the log belongs to ('email', 'smsTemplate' or 'hsmTemplateId'), so it is
 * read from there and its name looked up in one query per channel for the
 * whole page.
 *
 * @phpstan-type DispatchRow array{id: int, channel: string, dispatchedAt: ?\DateTimeImmutable, campaignId: int, campaignName: string, stepStatus: ?string, templateName: string, templateRoute: array{name: string, params: array<string, int|string>}|null, contactId: int, contactEmail: string, contactName: string, failed: bool, mauticState: ?string, providerState: ?string, providerResend: bool, metadata: array<string, mixed>}
 */
class DispatchListReader
{
    private const TEMPLATE_KEY = [
        'n8ndispatch.email.send' => [DispatchTracking::CHANNEL_EMAIL, 'email'],
        'n8ndispatch.sms.send'   => [DispatchTracking::CHANNEL_SMS, 'smsTemplate'],
        'n8ndispatch.hsm.send'   => [DispatchTracking::CHANNEL_HSM, 'hsmTemplateId'],
    ];

    /**
     * The table is always newest first by the dispatch date shown in its first column (the log's date_triggered: a resend keeps its
     * log and gets a new date, so the log number is not the order); the log number breaks a tie. The user cannot change it.
     */
    private const ORDER_BY     = 'l.date_triggered';
    private const NEWEST_FIRST = 'DESC';

    private const COLUMNS = 'l.id, l.event_id, l.date_triggered, l.metadata, e.type, e.properties, c.id AS campaign_id, c.name AS campaign_name, l.lead_id, ld.firstname, ld.lastname, ld.email';

    public function __construct(
        private EntityManagerInterface $em,
        private ?MauticEmailOutcome $mautic = null,
    ) {
    }

    /** @var array<int, string>|null campaign id => prefix, read once per request */
    private ?array $prefixes = null;

    /**
     * Candidates read into memory when the status filter is on (it depends on
     * the tracking rows, which the log's serialized metadata does not let SQL
     * join). Past this, the screen asks the user to narrow the dates.
     */
    public const STATUS_SCAN_LIMIT = 5000;

    /**
     * One page of the table and the total that matches the filters.
     *
     * @return array{items: list<array<string, mixed>>, total: int, capped: bool}
     */
    public function search(DispatchFilters $filters, int $page, int $limit): array
    {
        $offset = max(0, ($page - 1) * $limit);

        if (null === $filters->status) {
            $total = (int) $this->filtered($filters)->select('COUNT(l.id)')->executeQuery()->fetchOne();
            $rows  = $this->filtered($filters)
                ->select(self::COLUMNS)
                ->orderBy(self::ORDER_BY, self::NEWEST_FIRST)
                ->addOrderBy('l.id', self::NEWEST_FIRST)
                ->setFirstResult($offset)
                ->setMaxResults($limit)
                ->executeQuery()
                ->fetchAllAssociative();

            return ['items' => $this->mapRows($rows), 'total' => $total, 'capped' => false];
        }

        $rows = $this->filtered($filters)
            ->select(self::COLUMNS)
            ->orderBy(self::ORDER_BY, self::NEWEST_FIRST)
            ->addOrderBy('l.id', self::NEWEST_FIRST)
            ->setMaxResults(self::STATUS_SCAN_LIMIT + 1)
            ->executeQuery()
            ->fetchAllAssociative();

        $capped = count($rows) > self::STATUS_SCAN_LIMIT;
        $rows   = array_slice($rows, 0, self::STATUS_SCAN_LIMIT);
        $rows   = $this->withStatus($rows, $filters->status);

        return ['items' => $this->mapRows(array_slice($rows, $offset, $limit)), 'total' => count($rows), 'capped' => $capped];
    }

    /** True after exportChunks() when the status filter hit STATUS_SCAN_LIMIT: the file is cut at that many rows. */
    public bool $exportScanCapped = false;

    /** Contact columns the export always carries (when the instance has the field), before the ones the user picks. */
    public const EXPORT_DEFAULT_FIELDS = ['phone', 'enro_academic_record'];

    /**
     * The published contact fields the export picker offers (and the only aliases an export may select).
     *
     * @return array<string, string> alias => label
     */
    public function contactFields(): array
    {
        $rows = $this->em->getConnection()->createQueryBuilder()
            ->select('f.alias, f.label')
            ->from(MAUTIC_TABLE_PREFIX.'lead_fields', 'f')
            ->where('f.object = :object')
            ->andWhere('f.is_published = 1')
            ->andWhere('f.column_is_not_created = 0') // a field whose column is still pending would break the SELECT
            ->setParameter('object', 'lead')
            ->orderBy('f.label', 'ASC')
            ->executeQuery()
            ->fetchAllAssociative();

        $fields = [];
        foreach ($rows as $row) {
            if (1 === preg_match('/^[a-z][a-z0-9_]*$/', (string) $row['alias'])) {
                $fields[(string) $row['alias']] = (string) $row['label'];
            }
        }

        return $fields;
    }

    /**
     * Every row that matches the filters (newest first, at most $cap + 1 so the caller can tell the file was cut), in chunks,
     * each item carrying 'contact' => alias => value for the given contact fields. Chunks keep the memory flat for a big export.
     *
     * @param list<string> $aliases already checked against contactFields()
     *
     * @return \Generator<int, list<array<string, mixed>>>
     */
    public function exportChunks(DispatchFilters $filters, array $aliases, int $cap): \Generator
    {
        $this->exportScanCapped = false;
        $connection             = $this->em->getConnection();
        $select                 = self::COLUMNS;
        foreach ($aliases as $alias) {
            $select .= ', ld.'.$connection->quoteIdentifier($alias).' AS '.$connection->quoteIdentifier('cf_'.$alias);
        }

        $attach = function (array $rows) use ($aliases): array {
            $items = $this->mapRows($rows);
            foreach ($items as $i => $item) {
                foreach ($aliases as $alias) {
                    $items[$i]['contact'][$alias] = $rows[$i]['cf_'.$alias] ?? null;
                }
            }

            return $items;
        };

        if (null !== $filters->status) {
            $rows = $this->filtered($filters)
                ->select($select)
                ->orderBy(self::ORDER_BY, self::NEWEST_FIRST)
                ->addOrderBy('l.id', self::NEWEST_FIRST)
                ->setMaxResults(self::STATUS_SCAN_LIMIT + 1)
                ->executeQuery()
                ->fetchAllAssociative();
            $this->exportScanCapped = count($rows) > self::STATUS_SCAN_LIMIT;
            $rows                   = $this->withStatus(array_slice($rows, 0, self::STATUS_SCAN_LIMIT), $filters->status);

            foreach (array_chunk(array_slice($rows, 0, $cap + 1), 500) as $chunk) {
                yield $attach($chunk);
                $this->em->clear();
            }

            return;
        }

        for ($offset = 0; $offset <= $cap; $offset += 1000) {
            $rows = $this->filtered($filters)
                ->select($select)
                ->orderBy(self::ORDER_BY, self::NEWEST_FIRST)
                ->addOrderBy('l.id', self::NEWEST_FIRST)
                ->setFirstResult($offset)
                ->setMaxResults(min(1000, $cap + 1 - $offset))
                ->executeQuery()
                ->fetchAllAssociative();

            if ([] === $rows) {
                return;
            }

            yield $attach($rows);
            $this->em->clear(); // the tracker loads ORM entities per row; keep the unit of work flat

            if (count($rows) < min(1000, $cap + 1 - $offset)) {
                return;
            }
        }
    }

    /**
     * What the filter bar offers: the campaigns and templates that have
     * dispatches steps, ready for <select>s.
     *
     * @return array{campaigns: array<int, string>, templates: array<string, array<string, string>>} templates by channel, "<channel>:<id>" => name
     */
    public function filterOptions(): array
    {
        $events = $this->em->getConnection()->createQueryBuilder()
            ->select('e.type, e.properties, c.id AS campaign_id, c.name AS campaign_name')
            ->from(MAUTIC_TABLE_PREFIX.'campaign_events', 'e')
            ->innerJoin('e', MAUTIC_TABLE_PREFIX.'campaigns', 'c', 'c.id = e.campaign_id')
            ->where('e.type IN (:types)')
            ->setParameter('types', DispatchLogReader::eventTypes(), ArrayParameterType::STRING)
            ->executeQuery()
            ->fetchAllAssociative();

        $campaigns = [];
        $refs      = [];

        foreach ($events as $event) {
            $campaigns[(int) $event['campaign_id']] = $this->campaignName((int) $event['campaign_id'], (string) $event['campaign_name']);
            $refs[]                                 = self::templateRef((string) $event['type'], (string) $event['properties']);
        }

        asort($campaigns, SORT_NATURAL | SORT_FLAG_CASE);

        $templates = [];
        foreach ($this->templateNames($refs) as $channel => $names) {
            asort($names, SORT_NATURAL | SORT_FLAG_CASE);

            foreach ($names as $id => $name) {
                $templates[$channel][$channel.':'.$id] = $name;
            }
        }

        return ['campaigns' => $campaigns, 'templates' => $templates];
    }

    /**
     * The campaign name as the rest of the admin shows it, "PREFIX - Name" (the prefix of MauticPatchesBundle, table
     * campaign_prefix); the name itself when the campaign has none.
     */
    public static function campaignDisplayName(string $name, ?string $prefix): string
    {
        $prefix = trim((string) $prefix);

        return '' === $prefix ? $name : $prefix.' - '.$name;
    }

    /**
     * campaign id => prefix. The table belongs to MauticPatchesBundle: without that plugin (no table) nobody has a prefix.
     *
     * @return array<int, string>
     */
    private function campaignPrefixes(): array
    {
        if (null !== $this->prefixes) {
            return $this->prefixes;
        }

        $this->prefixes = [];
        $connection     = $this->em->getConnection();
        $table          = MAUTIC_TABLE_PREFIX.'campaign_prefix';

        if ($connection->createSchemaManager()->tablesExist([$table])) {
            foreach ($connection->fetchAllAssociative('SELECT campaign_id, prefix FROM '.$table) as $row) {
                $this->prefixes[(int) $row['campaign_id']] = (string) $row['prefix'];
            }
        }

        return $this->prefixes;
    }

    private function campaignName(int $id, string $name): string
    {
        return self::campaignDisplayName($name, $this->campaignPrefixes()[$id] ?? null);
    }

    /**
     * One dispatch of the table by its log id, for the details modal; null
     * when it is not one of them (another event type, no dispatch attempted).
     *
     * @return DispatchRow|null
     */
    public function find(int $id): ?array
    {
        return $this->findMany([$id])[$id] ?? null;
    }

    /**
     * The dispatches of several logs in one read (the contact's Timeline page), keyed by log id; a log that is not one of them is left out.
     *
     * @param list<int> $ids
     *
     * @return array<int, DispatchRow>
     */
    public function findMany(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        $rows = $this->baseQuery()
            ->select(self::COLUMNS)
            ->andWhere('l.id IN (:ids)')
            ->setParameter('ids', $ids, ArrayParameterType::INTEGER)
            ->executeQuery()
            ->fetchAllAssociative();

        return array_column($this->mapRows($rows), null, 'id');
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<DispatchRow>
     */
    private function mapRows(array $rows): array
    {
        $refs = [];
        foreach ($rows as $i => $row) {
            $refs[$i] = self::templateRef((string) $row['type'], (string) $row['properties']);
        }

        $names = $this->templateNames($refs);

        // An Email that went out through Mautic's own mailer: what Mautic knows of it (Stat, clicks, Do Not Contact), one read for the page.
        $metadata     = array_map(static fn (array $row): array => self::metadataOf($row['metadata']), $rows);
        $mauticStates = $this->mauticStates($rows, $metadata);

        $items = [];
        foreach ($rows as $i => $row) {
            $ref     = $refs[$i];
            $channel = DispatchLogReader::channelOf((string) $row['type']) ?? '';

            $found = null !== $ref && isset($names[$ref[0]][$ref[1]]);

            $items[] = [
                'id'            => (int) $row['id'],
                'channel'       => $channel,
                'dispatchedAt'  => self::dispatchedAt($row['date_triggered']),
                'campaignId'    => (int) $row['campaign_id'],
                'campaignName'  => $this->campaignName((int) $row['campaign_id'], (string) $row['campaign_name']),
                'stepStatus'    => self::dispatchStatus($metadata[$i]),
                'templateName'  => null !== $ref ? ($names[$ref[0]][$ref[1]] ?? '#'.$ref[1]) : '-',
                'templateRoute' => $found ? self::templateRoute($ref[0], $ref[1]) : null,
                'contactId'     => (int) $row['lead_id'],
                'contactEmail'  => trim((string) $row['email']),
                'contactName'   => self::contactName($row['firstname'], $row['lastname'], $row['email'], (int) $row['lead_id']),
                'failed'        => DispatchResender::isFailed($metadata[$i]),
                'mauticState'   => $mauticStates[$i] ?? null,
                'providerState' => HsmProviderOutcome::shownOutcomeOf($metadata[$i]),
                'providerResend' => HsmProviderOutcome::canResend($metadata[$i]),
                'metadata'      => $metadata[$i],
            ];
        }

        return $items;
    }

    /**
     * The mode the step was in when this dispatch ran: the 'status' its log
     * recorded in the 'n8ndispatch' block; null when the log has none (older rows).
     *
     * @param array<string, mixed> $metadata
     */
    public static function dispatchStatus(array $metadata): ?string
    {
        $status = $metadata['n8ndispatch']['status'] ?? null;

        return in_array($status, ['test', 'production', 'paused'], true) ? $status : null;
    }

    /**
     * The mode the campaign step is in ('test', 'production' or 'paused'), the
     * 'status' property its builder dropdown writes; 'test' when it has none
     * (what the dispatch listeners do).
     */
    public static function stepStatus(string $properties): string
    {
        $data = @unserialize($properties, ['allowed_classes' => false]);
        $status = is_array($data) ? ($data['status'] ?? null) : null;

        return in_array($status, ['test', 'production', 'paused'], true) ? $status : 'test';
    }

    /**
     * @return array{0: string, 1: int}|null channel and template id the event points at
     */
    public static function templateRef(string $eventType, string $properties): ?array
    {
        if (!isset(self::TEMPLATE_KEY[$eventType])) {
            return null;
        }

        $data = @unserialize($properties, ['allowed_classes' => false]);

        if (!is_array($data)) {
            return null;
        }

        [$channel, $key] = self::TEMPLATE_KEY[$eventType];
        $id              = (int) ($data[$key] ?? 0);

        return $id > 0 ? [$channel, $id] : null;
    }

    /**
     * Where the template's own screen is: the native Email view, and the
     * plugin's edit page for an SMS or HSM template (their lists link there
     * too). Null for an unknown channel.
     *
     * @return array{name: string, params: array<string, int|string>}|null
     */
    public static function templateRoute(string $channel, int $id): ?array
    {
        return match ($channel) {
            DispatchTracking::CHANNEL_EMAIL => ['name' => 'mautic_email_action', 'params' => ['objectAction' => 'view', 'objectId' => $id]],
            DispatchTracking::CHANNEL_SMS   => ['name' => 'mautic_n8ndispatch.smstemplate_action', 'params' => ['objectAction' => 'edit', 'objectId' => $id]],
            DispatchTracking::CHANNEL_HSM   => ['name' => 'mautic_n8ndispatch.hsmtemplate_action', 'params' => ['objectAction' => 'edit', 'objectId' => $id]],
            default                         => null,
        };
    }

    /**
     * The log's date_triggered is stored in UTC; null when it has none.
     */
    public static function dispatchedAt(?string $dateTriggered): ?\DateTimeImmutable
    {
        if (null === $dateTriggered || '' === trim($dateTriggered)) {
            return null;
        }

        try {
            return new \DateTimeImmutable($dateTriggered, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * The log's metadata is a PHP-serialized array; the Timeline's callback
     * lookup (n8ndispatch_status) reads the tracked ids out of it.
     *
     * @return array<string, mixed>
     */
    public static function metadataOf(?string $metadata): array
    {
        $data = null === $metadata || '' === $metadata ? null : @unserialize($metadata, ['allowed_classes' => false]);

        return is_array($data) ? $data : [];
    }

    public static function contactName(?string $firstName, ?string $lastName, ?string $email, int $leadId): string
    {
        $name = trim(trim((string) $firstName).' '.trim((string) $lastName));

        if ('' !== $name) {
            return $name;
        }

        return '' !== trim((string) $email) ? trim((string) $email) : '#'.$leadId;
    }

    private function filtered(DispatchFilters $filters): \Doctrine\DBAL\Query\QueryBuilder
    {
        $qb = $this->baseQuery();

        if (null !== $filters->campaignId) {
            $qb->andWhere('e.campaign_id = :campaignId')->setParameter('campaignId', $filters->campaignId);
        }

        if (null !== $filters->template) {
            $ids = $this->eventIdsOfTemplate($filters->template[0], $filters->template[1]);

            // No step points at it: nothing can match.
            $qb->andWhere([] === $ids ? '1 = 0' : 'e.id IN (:eventIds)');

            if ([] !== $ids) {
                $qb->setParameter('eventIds', $ids, ArrayParameterType::INTEGER);
            }
        }

        if (null !== $filters->from) {
            $qb->andWhere('l.date_triggered >= :from')->setParameter('from', $filters->from->format('Y-m-d H:i:s'));
        }

        if (null !== $filters->to) {
            $qb->andWhere('l.date_triggered <= :to')->setParameter('to', $filters->to->format('Y-m-d H:i:s'));
        }

        return $qb;
    }

    /**
     * @return list<int> ids of the campaign steps that send with the template
     */
    private function eventIdsOfTemplate(string $channel, int $templateId): array
    {
        $type = array_search($channel, array_map(static fn (array $entry): string => $entry[0], self::TEMPLATE_KEY), true);

        if (false === $type) {
            return [];
        }

        $rows = $this->em->getConnection()->createQueryBuilder()
            ->select('e.id, e.properties')
            ->from(MAUTIC_TABLE_PREFIX.'campaign_events', 'e')
            ->where('e.type = :type')
            ->setParameter('type', $type)
            ->executeQuery()
            ->fetchAllAssociative();

        $ids = [];
        foreach ($rows as $row) {
            if ([$channel, $templateId] === self::templateRef((string) $type, (string) $row['properties'])) {
                $ids[] = (int) $row['id'];
            }
        }

        return $ids;
    }

    /**
     * Keeps the rows whose callback column would show the given status.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function withStatus(array $rows, string $status): array
    {
        $metadata = [];
        $values   = [];

        foreach ($rows as $i => $row) {
            $metadata[$i] = self::metadataOf($row['metadata']);
            $channel      = DispatchLogReader::channelOf((string) $row['type']) ?? '';
            $refType      = DispatchFilters::shownRefType($channel);

            if (null !== $refType && isset($metadata[$i][$refType]) && '' !== (string) $metadata[$i][$refType]) {
                $values[$refType][(string) $metadata[$i][$refType]] = true;
            }
        }

        $outcomes = [];
        foreach ($values as $refType => $refValues) {
            foreach (array_chunk(array_keys($refValues), 1000) as $chunk) {
                $found = $this->em->getConnection()->createQueryBuilder()
                    ->select('ref_value, outcome')
                    ->from(MAUTIC_TABLE_PREFIX.DispatchTracking::TABLE_NAME)
                    ->where('ref_type = :type')
                    ->andWhere('ref_value IN (:values)')
                    ->setParameter('type', $refType)
                    ->setParameter('values', array_map('strval', $chunk), ArrayParameterType::STRING)
                    ->executeQuery()
                    ->fetchAllKeyValue();

                foreach ($found as $value => $outcome) {
                    $outcomes[$refType.'|'.$value] = (string) $outcome;
                }
            }
        }

        $mauticStates = $this->mauticStates($rows, $metadata);

        $kept = [];
        foreach ($rows as $i => $row) {
            $channel = DispatchLogReader::channelOf((string) $row['type']) ?? '';

            $rowStatus = $this->statusOfRow($channel, $metadata[$i], $mauticStates[$i] ?? null, $outcomes);

            if ($status === $rowStatus) {
                $kept[] = $row;
            }
        }

        return $kept;
    }

    /**
     * The status a row has for the filter: the state Mautic reports for an Email sent through its mailer, the answer of the other
     * plugin for an HSM handed to it, else the callback n8n reported.
     *
     * @param array<string, mixed>  $metadata
     * @param array<string, string> $outcomes "<refType>|<refValue>" => outcome
     */
    private function statusOfRow(string $channel, array $metadata, ?string $mauticState, array $outcomes): ?string
    {
        if (null !== $mauticState) {
            return DispatchFilters::mauticStatusOf($metadata, $mauticState);
        }

        $providerOutcome = HsmProviderOutcome::shownOutcomeOf($metadata);

        if (null !== $providerOutcome) {
            return DispatchFilters::providerStatusOf($metadata, $providerOutcome);
        }

        return DispatchFilters::statusOf($channel, $metadata, $outcomes);
    }

    /**
     * The state Mautic reports for each row that went out through its own mailer, by the row's position; rows of n8n are not in it.
     *
     * @param list<array<string, mixed>>         $rows
     * @param array<int, array<string, mixed>>   $metadata the rows' metadata, already decoded
     *
     * @return array<int, string>
     */
    private function mauticStates(array $rows, array $metadata): array
    {
        if (null === $this->mautic) {
            return [];
        }

        $logs = [];
        foreach ($rows as $i => $row) {
            if (MauticEmailOutcome::isDirect($metadata[$i])) {
                $logs[$i] = [
                    'lead'    => (int) $row['lead_id'],
                    'statIds' => MauticEmailOutcome::statIdsOf($metadata[$i]),
                    'outcome' => MauticEmailOutcome::outcomeOf($metadata[$i]),
                    'event'   => (int) $row['event_id'],
                    'since'   => null === $row['date_triggered'] ? null : (string) $row['date_triggered'],
                ];
            }
        }

        return [] === $logs ? [] : $this->mautic->states($logs);
    }

    private function baseQuery(): \Doctrine\DBAL\Query\QueryBuilder
    {
        return $this->em->getConnection()->createQueryBuilder()
            ->from(MAUTIC_TABLE_PREFIX.'campaign_lead_event_log', 'l')
            ->innerJoin('l', MAUTIC_TABLE_PREFIX.'campaign_events', 'e', 'e.id = l.event_id')
            ->innerJoin('e', MAUTIC_TABLE_PREFIX.'campaigns', 'c', 'c.id = e.campaign_id')
            ->innerJoin('l', MAUTIC_TABLE_PREFIX.'leads', 'ld', 'ld.id = l.lead_id')
            ->where('e.type IN (:types)')
            ->andWhere('l.metadata LIKE :marker')
            ->setParameter('types', DispatchLogReader::eventTypes(), ArrayParameterType::STRING)
            ->setParameter('marker', '%n8ndispatch%');
    }

    /**
     * @param array<int, array{0: string, 1: int}|null> $refs
     *
     * @return array<string, array<int, string>> channel => template id => name
     */
    private function templateNames(array $refs): array
    {
        $ids = [];
        foreach ($refs as $ref) {
            if (null !== $ref) {
                $ids[$ref[0]][$ref[1]] = $ref[1];
            }
        }

        $tables = [
            DispatchTracking::CHANNEL_EMAIL => MAUTIC_TABLE_PREFIX.'emails',
            DispatchTracking::CHANNEL_SMS   => MAUTIC_TABLE_PREFIX.SmsTemplate::TABLE_NAME,
            DispatchTracking::CHANNEL_HSM   => MAUTIC_TABLE_PREFIX.HsmTemplate::TABLE_NAME,
        ];

        $names = [];
        foreach ($ids as $channel => $channelIds) {
            $found = $this->em->getConnection()->createQueryBuilder()
                ->select('id, name')
                ->from($tables[$channel])
                ->where('id IN (:ids)')
                ->setParameter('ids', array_values($channelIds), ArrayParameterType::INTEGER)
                ->executeQuery()
                ->fetchAllKeyValue();

            foreach ($found as $id => $name) {
                $names[$channel][(int) $id] = (string) $name;
            }
        }

        return $names;
    }
}
