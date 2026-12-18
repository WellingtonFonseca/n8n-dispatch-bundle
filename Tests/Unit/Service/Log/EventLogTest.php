<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Tests\Unit\Service\Log;

use MauticPlugin\N8nDispatchBundle\Entity\EventLogEntry;
use MauticPlugin\N8nDispatchBundle\Entity\EventLogEntryRepository;
use MauticPlugin\N8nDispatchBundle\Service\Log\EventLog;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[Group('area:plugin-settings')]
#[Group('risk:DADOS')]
#[Group('risk:FLUXO')]
class EventLogTest extends TestCase
{
    public function testAWebhookAddressInTheMessageNeverReachesTheTable(): void
    {
        // Arrange
        $entries = $this->createMock(EventLogEntryRepository::class);
        $entries->expects($this->once())->method('record')->with(
            $this->anything(), 'n8n', 'sent', EventLogEntry::LEVEL_ERROR, 7, 9,
            'POST [url] failed, retry [url]'
        );
        $log = new EventLog($entries, $this->createMock(LoggerInterface::class));

        // Act
        $log->error('n8n', 'sent', 7, 9, 'POST https://n8n.example.com/webhook/secret-path failed, retry http://x.io/a?b=1');
    }

    public function testAFailureToWriteTheLogIsSwallowedAndLoggedSoTheSendGoesOn(): void
    {
        // Arrange
        $entries = $this->createMock(EventLogEntryRepository::class);
        $entries->method('record')->willThrowException(new \RuntimeException('db gone'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with($this->stringContains('db gone'));
        $log = new EventLog($entries, $logger);

        // Act
        $log->info('mautic', 'step');

        // Assert: no exception reached the caller
        $this->addToAssertionCount(1);
    }

    public function testNoteWithoutALogDoesNothingAndWithALogWritesTheRightLevel(): void
    {
        // Arrange
        $entries = $this->createMock(EventLogEntryRepository::class);
        $levels  = [];
        $entries->method('record')->willReturnCallback(function ($now, $src, $step, $level) use (&$levels): void {
            $levels[] = $level;
        });
        $log = new EventLog($entries, $this->createMock(LoggerInterface::class));

        // Act
        EventLog::note(null, 'a', 'b');
        EventLog::note($log, 'a', 'b');
        EventLog::note($log, 'a', 'b', null, null, 'boom', true);

        // Assert
        $this->assertSame([EventLogEntry::LEVEL_INFO, EventLogEntry::LEVEL_ERROR], $levels);
    }
}
