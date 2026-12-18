<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Tests\Integration\Service;

use Doctrine\ORM\EntityManagerInterface;
use MauticPlugin\N8nDispatchBundle\Entity\EventLogEntry;
use MauticPlugin\N8nDispatchBundle\Entity\EventLogEntryRepository;
use MauticPlugin\N8nDispatchBundle\Tests\Integration\RollbackDatabaseTestCase;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/../RollbackDatabaseTestCase.php';

/**
 * The SQL of EventLogEntryRepository (write, prune, filter, window, stream) against the stack's real MySQL, in a
 * transaction rolled back at the end. Rows carry the source name below so the test reads only its own.
 */
#[Group('area:plugin-settings')]
#[Group('risk:DADOS')]
class EventLogEntryRepositoryDbTest extends RollbackDatabaseTestCase
{
    private const SOURCE = 'event-log-entry-repository-db-test';

    private EventLogEntryRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($this->db);
        $this->repository = new class($em) extends EventLogEntryRepository {
            public function __construct(private EntityManagerInterface $manager)
            {
            }

            protected function getEntityManager(): EntityManagerInterface
            {
                return $this->manager;
            }

            public function getTableName(): string
            {
                return EventLogEntry::TABLE_NAME;
            }
        };
        $this->db->executeStatement('DELETE FROM '.EventLogEntry::TABLE_NAME.' WHERE source = ?', [self::SOURCE]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function mine(array $filter = []): array
    {
        return array_values(array_filter($this->repository->filtered($filter), fn (array $row): bool => self::SOURCE === $row['source']));
    }

    private function write(string $at, string $step, ?int $contact = null, ?int $dispatch = null, string $level = EventLogEntry::LEVEL_INFO, ?string $message = null): void
    {
        $this->repository->record(new \DateTimeImmutable($at, new \DateTimeZone('UTC')), self::SOURCE, $step, $level, $contact, $dispatch, $message);
    }

    public function testRowsComeBackOldestFirstWithTheirFieldsAndLongTextIsCut(): void
    {
        // Arrange
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->write($now->format('Y-m-d H:i:s'), 'second', 5, 6, EventLogEntry::LEVEL_ERROR, str_repeat('m', 3000));
        $this->write($now->modify('-1 hour')->format('Y-m-d H:i:s'), 'first');

        // Act
        $rows = $this->mine();

        // Assert
        $this->assertSame(['first', 'second'], array_column($rows, 'step'));
        $this->assertSame(EventLogEntry::LEVEL_ERROR, $rows[1]['level']);
        $this->assertSame(5, (int) $rows[1]['contact_id']);
        $this->assertSame(6, (int) $rows[1]['dispatch_id']);
        $this->assertSame(2000, mb_strlen($rows[1]['message']));
        $this->assertNull($rows[0]['contact_id']);
    }

    public function testTheFilterKeepsOnlyTheContactDispatchAndPeriodAsked(): void
    {
        // Arrange
        $base = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->write($base->modify('-3 days')->format('Y-m-d H:i:s'), 'old', 1, 10);
        $this->write($base->modify('-1 hour')->format('Y-m-d H:i:s'), 'mine', 1, 10);
        $this->write($base->modify('-1 hour')->format('Y-m-d H:i:s'), 'other-contact', 2, 10);
        $this->write($base->modify('-1 hour')->format('Y-m-d H:i:s'), 'other-dispatch', 1, 11);

        // Act
        $byContact  = $this->mine(['contact' => 2]);
        $byDispatch = $this->mine(['dispatch' => 11]);
        $byPeriod   = $this->mine(['from' => $base->modify('-1 day'), 'to' => $base]);
        $both       = $this->mine(['contact' => 1, 'dispatch' => 10, 'from' => $base->modify('-1 day')]);

        // Assert
        $this->assertSame(['other-contact'], array_column($byContact, 'step'));
        $this->assertSame(['other-dispatch'], array_column($byDispatch, 'step'));
        $this->assertEqualsCanonicalizing(['mine', 'other-contact', 'other-dispatch'], array_column($byPeriod, 'step'));
        $this->assertSame(['mine'], array_column($both, 'step'));
    }

    public function testWindowAndStreamKeepTheNewestRowsWhenTheCapIsHitAndStayInOrder(): void
    {
        // Arrange
        $base = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        foreach ([4, 3, 2, 1] as $minutes) {
            $this->write($base->modify("-{$minutes} minutes")->format('Y-m-d H:i:s'), "step-{$minutes}", 77);
        }
        $filter = ['contact' => 77];

        // Act
        $capped   = $this->repository->window($filter, 3);
        $uncapped = $this->repository->window($filter, 10);
        $kept     = iterator_to_array($this->repository->stream($filter, $capped['start'], 3), false);
        $all      = iterator_to_array($this->repository->stream($filter, $uncapped['start'], 10), false);

        // Assert
        $this->assertTrue($capped['truncated']);
        $this->assertSame(['step-3', 'step-2', 'step-1'], array_column($kept, 'step'));
        $this->assertFalse($uncapped['truncated']);
        $this->assertSame(['step-4', 'step-3', 'step-2', 'step-1'], array_column($all, 'step'));
    }

    public function testStreamReadsMoreRowsThanOneChunkWithoutLosingOrRepeatingAny(): void
    {
        // Arrange: 1,200 rows with the same second (ties are broken by id)
        $at = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        for ($i = 1; $i <= 1200; ++$i) {
            $this->write($at, sprintf('n%04d', $i), 88);
        }

        // Act
        $rows = iterator_to_array($this->repository->stream(['contact' => 88], null, 5000), false);

        // Assert
        $this->assertCount(1200, $rows);
        $this->assertSame(1200, count(array_unique(array_column($rows, 'step'))));
        $this->assertSame('n0001', $rows[0]['step']);
        $this->assertSame('n1200', $rows[1199]['step']);
    }

    public function testARowOlderThanTheKeepPeriodIsPrunedOnAWrite(): void
    {
        // Arrange
        $this->db->insert(EventLogEntry::TABLE_NAME, [
            'created_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('-'.(EventLogEntryRepository::KEEP_DAYS + 2).' days')->format('Y-m-d H:i:s'),
            'source'     => self::SOURCE, 'step' => 'expired', 'level' => EventLogEntry::LEVEL_INFO,
        ]);
        $this->assertCount(1, $this->mine());

        // Act: the prune runs at most every 10 minutes, so reset its clock
        (new \ReflectionProperty(EventLogEntryRepository::class, 'lastPrune'))->setValue(null, 0);
        $this->write('now', 'fresh');

        // Assert
        $this->assertSame(['fresh'], array_column($this->mine(), 'step'));
    }
}
