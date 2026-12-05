<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Tests\Unit\Service;

use MauticPlugin\N8nDispatchBundle\Entity\DispatchCallback;
use MauticPlugin\N8nDispatchBundle\Entity\DispatchCallbackRepository;
use MauticPlugin\N8nDispatchBundle\Entity\DispatchTracking;
use MauticPlugin\N8nDispatchBundle\Entity\DispatchTrackingRepository;
use MauticPlugin\N8nDispatchBundle\Service\StatusTracker;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('area:status-poll')]
#[Group('risk:DADOS')]
class StatusTrackerDeliveryTest extends TestCase
{
    private const BODY = ['status' => ['name' => 'DELIVERED_TO_HANDSET']];

    public function testADeliveryReportIsSavedOnceAsACallbackEntryOfTheLog(): void
    {
        $callbacks = $this->createMock(DispatchCallbackRepository::class);
        $callbacks->method('findByCampaignLogId')->with(40)->willReturn([]);
        $callbacks->expects($this->once())->method('saveEntity')->with($this->callback(
            static fn (DispatchCallback $e): bool => DispatchCallback::KIND_CALLBACK === $e->getKind()
                && 'infobip' === $e->getRefType() && 'm-1' === $e->getRefValue()
                && DispatchTracking::OUTCOME_SUCCESS === $e->getOutcome() && self::BODY == $e->getBodyArray()
        ));

        (new StatusTracker($this->createStub(DispatchTrackingRepository::class), $callbacks))
            ->recordDelivery(40, 'infobip', 'm-1', DispatchTracking::OUTCOME_SUCCESS, 'ok', self::BODY);
    }

    public function testTheSameMessageInTheSameStateIsNotWrittenTwice(): void
    {
        $existing = DispatchCallback::createReport(40, 'infobip', 'm-1', DispatchTracking::OUTCOME_SUCCESS, 'ok', self::BODY, new \DateTimeImmutable('2026-12-01'));
        $callbacks = $this->createMock(DispatchCallbackRepository::class);
        $callbacks->method('findByCampaignLogId')->willReturn([$existing]);
        $callbacks->expects($this->never())->method('saveEntity');

        (new StatusTracker($this->createStub(DispatchTrackingRepository::class), $callbacks))
            ->recordDelivery(40, 'infobip', 'm-1', DispatchTracking::OUTCOME_SUCCESS, 'ok', self::BODY);
    }

    public function testANewStateOfTheSameMessageIsWritten(): void
    {
        $existing = DispatchCallback::createReport(40, 'infobip', 'm-1', DispatchTracking::OUTCOME_PENDING, 'p', ['s' => 'pending'], new \DateTimeImmutable('2026-12-01'));
        $callbacks = $this->createMock(DispatchCallbackRepository::class);
        $callbacks->method('findByCampaignLogId')->willReturn([$existing]);
        $callbacks->expects($this->once())->method('saveEntity');

        (new StatusTracker($this->createStub(DispatchTrackingRepository::class), $callbacks))
            ->recordDelivery(40, 'infobip', 'm-1', DispatchTracking::OUTCOME_SUCCESS, 'ok', self::BODY);
    }
}
