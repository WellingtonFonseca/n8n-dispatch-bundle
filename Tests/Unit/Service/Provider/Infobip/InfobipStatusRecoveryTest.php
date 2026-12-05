<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Tests\Unit\Service\Provider\Infobip;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\DoNotContact as DncModel;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Service\InfobipClient;
use MauticPlugin\N8nDispatchBundle\Service\Alert\SmsAccountAlert;
use MauticPlugin\N8nDispatchBundle\Service\Provider\Infobip\InfobipRecoverCommand;
use MauticPlugin\N8nDispatchBundle\Service\Provider\Infobip\InfobipReportSubscriber;
use MauticPlugin\N8nDispatchBundle\Service\Provider\Infobip\InfobipStatusRecovery;
use MauticPlugin\N8nDispatchBundle\Service\StatusTracker;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[Group('area:dispatch-hsm')]
#[Group('area:dispatch-history')]
#[Group('risk:CRITICO')]
#[Group('risk:DADOS')]
class InfobipStatusRecoveryTest extends TestCase
{
    /** @var InfobipClient&MockObject */
    private InfobipClient $client;

    /** @var StatusTracker&MockObject */
    private StatusTracker $tracker;

    /** @var DncModel&MockObject */
    private DncModel $dnc;

    /** @var array<int, LeadEventLog> */
    private array $logs = [];

    /** @var array<int, InfobipNumber> */
    private array $numbers = [];

    /** @var list<array<string, mixed>> rows the pending query returns */
    private array $rows = [];

    /** @var array<string, mixed> parameters the pending query received */
    private array $params = [];

    protected function setUp(): void
    {
        $this->client  = $this->createMock(InfobipClient::class);
        $this->tracker = $this->createMock(StatusTracker::class);
        $this->dnc     = $this->createMock(DncModel::class);
        $this->logs    = [];
        $this->numbers = [];
        $this->rows    = [];
        $this->params  = [];
    }

    private function number(int $id, bool $published = true): void
    {
        $number = new class($id) extends InfobipNumber {
            public function __construct(private int $fakeId)
            {
            }

            public function getId(): ?int
            {
                return $this->fakeId;
            }
        };
        $number->setIsPublished($published);
        $this->numbers[$id] = $number;
    }

    /**
     * @param array<string, mixed>|null $delivery
     */
    private function log(int $id, string $messageId, int $numberId = 3, ?array $delivery = null, string $mode = 'infobip'): void
    {
        $card = ['mode' => $mode, 'message_id' => $messageId, 'request' => ['number_id' => $numberId], 'outcome' => 'sent'];

        if (null !== $delivery) {
            $card['delivery'] = $delivery;
        }

        $lead = $this->createStub(Lead::class);
        $lead->method('getId')->willReturn(55);
        $this->logs[$id] = new class(['n8ndispatch' => $card], $lead, $id) extends LeadEventLog {
            /** @var array<string, mixed> */
            private array $meta;

            public function __construct(array $meta, private Lead $who, private int $fakeId)
            {
                $this->meta = $meta;
            }

            public function getMetadata()
            {
                return $this->meta;
            }

            public function setMetadata($metadata)
            {
                $this->meta = $metadata;

                return $this;
            }

            public function getLead()
            {
                return $this->who;
            }

            public function getId(): int
            {
                return $this->fakeId;
            }
        };
        $this->rows[] = ['id' => $id, 'metadata' => $this->logs[$id]->getMetadata()];
    }

    private function recovery(?LoggerInterface $logger = null): InfobipStatusRecovery
    {
        $query = $this->createStub(Query::class);
        $query->method('toIterable')->willReturnCallback(fn () => new \ArrayIterator($this->rows));
        $qb = $this->createMock(QueryBuilder::class);
        $qb->method('select')->willReturnSelf();
        $qb->method('where')->willReturnSelf();
        $qb->method('andWhere')->willReturnSelf();
        $qb->method('setParameter')->willReturnCallback(function (string $k, mixed $v) use ($qb) {
            $this->params[$k] = $v;

            return $qb;
        });
        $qb->method('getQuery')->willReturn($query);

        $logRepo = $this->createStub(EntityRepository::class);
        $logRepo->method('createQueryBuilder')->willReturn($qb);
        $logRepo->method('find')->willReturnCallback(fn (int $id) => $this->logs[$id] ?? null);
        $numberRepo = $this->createStub(EntityRepository::class);
        $numberRepo->method('find')->willReturnCallback(fn (int $id) => $this->numbers[$id] ?? null);

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(fn (string $class) => LeadEventLog::class === $class ? $logRepo : $numberRepo);

        $subscriber = new InfobipReportSubscriber($em, $this->tracker, $this->dnc, $this->createMock(SmsAccountAlert::class), new NullLogger());

        return new InfobipStatusRecovery($em, $this->client, $subscriber, $logger ?? new NullLogger());
    }

    /**
     * @return array<string, mixed>
     */
    private function logItem(string $messageId, string $group, string $name): array
    {
        return ['messageId' => $messageId, 'status' => ['groupName' => $group, 'name' => $name, 'description' => 'd'], 'error' => ['name' => 'NO_ERROR', 'permanent' => false]];
    }

    private function delivery(int $logId): ?array
    {
        return $this->logs[$logId]->getMetadata()['n8ndispatch']['delivery'] ?? null;
    }

    public function testALoggedDeliveredStatusIsWrittenOnTheCardLikeTheWebhookWould(): void
    {
        $this->number(3);
        $this->log(140, 'm-1');
        $this->client->expects($this->once())->method('fetchLogs')->with($this->numbers[3], ['m-1'])
            ->willReturn(['ok' => true, 'status' => 200, 'results' => [$this->logItem('m-1', 'DELIVERED', 'DELIVERED_TO_HANDSET')]]);
        $this->tracker->expects($this->once())->method('recordDelivery')->with(140, 'infobip', 'm-1', 'success');

        $summary = $this->recovery()->run();

        $this->assertSame('delivered', $this->delivery(140)['state']);
        $this->assertSame(['asked' => 1, 'applied' => 1, 'unknown' => 0, 'calls' => 1, 'skipped_numbers' => 0, 'errors' => 0], $summary);
    }

    public function testAnSmsAlreadyInAFinalStateIsNotAskedAboutAgain(): void
    {
        $this->number(3);
        $this->log(140, 'm-1', 3, ['state' => 'delivered']);
        $this->log(141, 'm-2', 3, ['state' => 'undelivered']);
        $this->log(142, 'm-3', 3, ['state' => 'pending']);
        $this->client->expects($this->once())->method('fetchLogs')->with($this->numbers[3], ['m-3'])
            ->willReturn(['ok' => true, 'status' => 200, 'results' => []]);

        $summary = $this->recovery()->run();

        $this->assertSame(1, $summary['asked']);
        $this->assertSame(1, $summary['unknown']);
    }

    public function testOnlyInfobipLogsWithAMessageIdAreAsked(): void
    {
        $this->number(3);
        $this->log(140, 'm-1', 3, null, 'n8n');
        $this->log(141, '', 3);
        $this->client->expects($this->never())->method('fetchLogs');

        $summary = $this->recovery()->run();

        $this->assertSame(0, $summary['calls']);
    }

    public function testAMessageInfobipDoesNotKnowCountsAsUnknownAndLeavesTheCardAlone(): void
    {
        $this->number(3);
        $this->log(140, 'm-1');
        $this->client->method('fetchLogs')->willReturn(['ok' => true, 'status' => 200, 'results' => []]);
        $this->tracker->expects($this->never())->method('recordDelivery');

        $summary = $this->recovery()->run();

        $this->assertNull($this->delivery(140));
        $this->assertSame(1, $summary['unknown']);
        $this->assertSame(0, $summary['applied']);
    }

    public function testAnAnswerForAMessageWeDidNotAskAboutIsIgnored(): void
    {
        $this->number(3);
        $this->log(140, 'm-1');
        $this->client->method('fetchLogs')->willReturn(['ok' => true, 'status' => 200, 'results' => [$this->logItem('other', 'DELIVERED', 'DELIVERED_TO_HANDSET')]]);
        $this->tracker->expects($this->never())->method('recordDelivery');

        $summary = $this->recovery()->run();

        $this->assertNull($this->delivery(140));
        $this->assertSame(1, $summary['unknown']);
    }

    public function testAKeyWithoutTheLogsScopeSkipsThatNumberWithOneWarningAndTheOtherNumbersGoOn(): void
    {
        $this->number(3);
        $this->number(4);
        $this->log(140, 'm-1', 3);
        $this->log(141, 'm-2', 3);
        $this->log(142, 'm-9', 4);
        $this->client->method('fetchLogs')->willReturnCallback(function (InfobipNumber $n) {
            return 3 === $n->getId()
                ? ['ok' => false, 'status' => 403, 'results' => []]
                : ['ok' => true, 'status' => 200, 'results' => [$this->logItem('m-9', 'DELIVERED', 'DELIVERED_TO_HANDSET')]];
        });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with($this->stringContains('sms:logs:read'));

        $summary = $this->recovery($logger)->run();

        $this->assertSame(1, $summary['skipped_numbers']);
        $this->assertSame(0, $summary['errors']);
        $this->assertSame(1, $summary['applied']);
        $this->assertNull($this->delivery(140));
        $this->assertSame('delivered', $this->delivery(142)['state']);
    }

    public function testAnUnreachableInfobipIsAnErrorNotASkippedNumber(): void
    {
        $this->number(3);
        $this->log(140, 'm-1');
        $this->client->method('fetchLogs')->willReturn(['ok' => false, 'status' => null, 'results' => []]);

        $summary = $this->recovery()->run();

        $this->assertSame(1, $summary['errors']);
        $this->assertSame(0, $summary['skipped_numbers']);
    }

    public function testAnUnpublishedOrMissingNumberIsNotAsked(): void
    {
        $this->number(3, false);
        $this->log(140, 'm-1', 3);
        $this->log(141, 'm-2', 77);
        $this->client->expects($this->never())->method('fetchLogs');

        $this->assertSame(0, $this->recovery()->run()['calls']);
    }

    public function testMoreThanTheUrlLimitOfMessagesIsAskedInChunks(): void
    {
        $this->number(3);
        $total = InfobipClient::LOGS_MAX_IDS + 5;

        for ($i = 1; $i <= $total; ++$i) {
            $this->log(1000 + $i, 'm-'.$i);
        }

        $sizes = [];
        $this->client->method('fetchLogs')->willReturnCallback(function (InfobipNumber $n, array $ids) use (&$sizes) {
            $sizes[] = count($ids);

            return ['ok' => true, 'status' => 200, 'results' => []];
        });

        $summary = $this->recovery()->run();

        $this->assertSame([InfobipClient::LOGS_MAX_IDS, 5], $sizes);
        $this->assertSame($total, $summary['asked']);
        $this->assertSame(2, $summary['calls']);
    }

    public function testTheWindowIsCappedAtTheFortyEightHoursInfobipKeeps(): void
    {
        $now = new \DateTimeImmutable('2026-12-05 12:00:00');

        $this->recovery()->run(500, $now);
        $this->assertEquals($now->modify('-48 hours'), $this->params['since']);

        $this->recovery()->run(0, $now);
        $this->assertEquals($now->modify('-1 hours'), $this->params['since']);

        $this->recovery()->run(6, $now);
        $this->assertEquals($now->modify('-6 hours'), $this->params['since']);
    }

    public function testAFailureAppliedFromTheLogsPutsTheContactOnDoNotContactThroughTheSharedPath(): void
    {
        $this->number(3);
        $this->log(140, 'm-1');
        $this->client->method('fetchLogs')->willReturn(['ok' => true, 'status' => 200, 'results' => [[
            'messageId' => 'm-1',
            'status'    => ['groupName' => 'UNDELIVERABLE', 'name' => 'UNDELIVERABLE_NOT_DELIVERED', 'description' => 'd'],
            'error'     => ['name' => 'EC_UNKNOWN_SUBSCRIBER', 'permanent' => true, 'description' => 'gone'],
        ]]]);

        $this->dnc->expects($this->once())->method('addDncForContact')->with(55, 'sms', $this->anything(), $this->stringContains('EC_UNKNOWN_SUBSCRIBER'));

        $this->recovery()->run();

        $this->assertSame('undelivered', $this->delivery(140)['state']);
    }

    public function testTheCommandPrintsTheSummaryAndSucceeds(): void
    {
        $this->number(3);
        $this->log(140, 'm-1');
        $this->client->method('fetchLogs')->willReturn(['ok' => true, 'status' => 200, 'results' => [$this->logItem('m-1', 'DELIVERED', 'DELIVERED_TO_HANDSET')]]);
        $tester = new CommandTester(new InfobipRecoverCommand($this->recovery()));

        $code = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $code);
        $this->assertStringContainsString('asked 1, applied 1, unknown 0, 1 calls, 0 numbers without logs scope, 0 errors', $tester->getDisplay());
    }

    public function testTheCommandFailsWhenInfobipCouldNotBeReadSoCronSeesIt(): void
    {
        $this->number(3);
        $this->log(140, 'm-1');
        $this->client->method('fetchLogs')->willReturn(['ok' => false, 'status' => 500, 'results' => []]);

        $this->assertSame(Command::FAILURE, (new CommandTester(new InfobipRecoverCommand($this->recovery())))->execute([]));
    }

    public function testAKeyWithoutTheScopeIsNotAFailedCronRun(): void
    {
        $this->number(3);
        $this->log(140, 'm-1');
        $this->client->method('fetchLogs')->willReturn(['ok' => false, 'status' => 403, 'results' => []]);

        $this->assertSame(Command::SUCCESS, (new CommandTester(new InfobipRecoverCommand($this->recovery())))->execute([]));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badHours(): array
    {
        return ['zero' => ['0'], 'above 48' => ['49'], 'text' => ['abc'], 'decimal' => ['1.5']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badHours')]
    public function testTheCommandRefusesAWindowOutsideOneToFortyEightHoursWithoutCallingInfobip(string $hours): void
    {
        $this->client->expects($this->never())->method('fetchLogs');
        $tester = new CommandTester(new InfobipRecoverCommand($this->recovery()));

        $this->assertSame(Command::INVALID, $tester->execute(['--max-age-hours' => $hours]));
    }
}
