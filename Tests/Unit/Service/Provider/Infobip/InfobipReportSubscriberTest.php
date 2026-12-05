<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Tests\Unit\Service\Provider\Infobip;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\LeadBundle\Entity\DoNotContact;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\DoNotContact as DncModel;
use MauticPlugin\MauticInfobipBundle\Event\SmsReportEvent;
use MauticPlugin\MauticInfobipBundle\Service\InfobipErrorCodes;
use MauticPlugin\N8nDispatchBundle\Service\Alert\SmsAccountAlert;
use MauticPlugin\N8nDispatchBundle\Service\Provider\Infobip\InfobipReportSubscriber;
use MauticPlugin\N8nDispatchBundle\Service\StatusTracker;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[Group('area:dispatch-hsm')]
#[Group('area:dispatch-history')]
#[Group('risk:CRITICO')]
#[Group('risk:DADOS')]
class InfobipReportSubscriberTest extends TestCase
{
    /** @var StatusTracker&MockObject */
    private StatusTracker $tracker;

    /** @var DncModel&MockObject */
    private DncModel $dnc;

    /** @var SmsAccountAlert&MockObject */
    private SmsAccountAlert $alert;

    private LeadEventLog $log;

    private InfobipReportSubscriber $subscriber;

    /** @var array<string, mixed> */
    private array $stored = [];

    protected function setUp(): void
    {
        $this->tracker = $this->createMock(StatusTracker::class);
        $this->dnc     = $this->createMock(DncModel::class);
        $this->alert   = $this->createMock(SmsAccountAlert::class);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function build(array $metadata, bool $logExists = true): void
    {
        $lead = $this->createStub(Lead::class);
        $lead->method('getId')->willReturn(55);
        $this->log = new class($metadata, $lead) extends LeadEventLog {
            /** @var array<string, mixed> */
            private array $meta;

            public function __construct(array $meta, private Lead $who)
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
                return 140;
            }
        };
        $repo = $this->createStub(EntityRepository::class);
        $repo->method('find')->willReturn($logExists ? $this->log : null);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repo);
        $this->subscriber = new InfobipReportSubscriber($em, $this->tracker, $this->dnc, $this->alert, new NullLogger());
    }

    /**
     * @return array<string, mixed>
     */
    private function card(string $messageId = 'm-1', int $numberId = 3): array
    {
        return ['n8ndispatch' => ['mode' => 'infobip', 'message_id' => $messageId, 'request' => ['number_id' => $numberId], 'outcome' => 'sent']];
    }

    private function event(string $state, ?string $error = null, ?string $kind = null, string $messageId = 'm-1', ?string $callback = '140'): SmsReportEvent
    {
        return new SmsReportEvent(3, $messageId, $callback, $state, 'STATUS', $error, null !== $kind ? InfobipErrorCodes::KIND_TEMPORARY !== $kind : null, $kind, null, 'desc', '2026-12-04T10:00:00', ['raw' => 1]);
    }

    private function delivery(): ?array
    {
        return $this->log->getMetadata()['n8ndispatch']['delivery'] ?? null;
    }

    public function testADeliveredReportWritesTheCardAndTheHistoryWithoutDncOrAlert(): void
    {
        $this->build($this->card());
        $this->tracker->expects($this->once())->method('recordDelivery')->with(140, 'infobip', 'm-1', 'success');
        $this->dnc->expects($this->never())->method('addDncForContact');
        $this->alert->expects($this->never())->method('raise');

        $this->subscriber->onReport($this->event('delivered'));

        $this->assertSame('delivered', $this->delivery()['state']);
    }

    public function testAPermanentErrorAboutThePhonePutsTheContactOnSmsDncAsBounced(): void
    {
        $this->build($this->card());
        $this->dnc->expects($this->once())->method('addDncForContact')->with(55, 'sms', DoNotContact::BOUNCED, $this->stringContains('EC_UNKNOWN_SUBSCRIBER'));

        $this->subscriber->onReport($this->event('undelivered', 'EC_UNKNOWN_SUBSCRIBER', InfobipErrorCodes::KIND_CONTACT_BOUNCE));

        $this->assertSame('contact_bounce', $this->delivery()['kind']);
    }

    public function testAStopReplyKeepsTheContactAsUnsubscribedNotBounced(): void
    {
        $this->build($this->card());
        $this->dnc->expects($this->once())->method('addDncForContact')->with(55, 'sms', DoNotContact::UNSUBSCRIBED, $this->anything());

        $this->subscriber->onReport($this->event('rejected', 'EC_BLACKLISTED_DESTINATIONADDRESS', InfobipErrorCodes::KIND_CONTACT_UNSUBSCRIBE));
    }

    public function testATemporaryErrorNeitherBlocksTheContactNorAlerts(): void
    {
        $this->build($this->card());
        $this->dnc->expects($this->never())->method('addDncForContact');
        $this->alert->expects($this->never())->method('raise');

        $this->subscriber->onReport($this->event('undelivered', 'EC_ABSENT_SUBSCRIBER', InfobipErrorCodes::KIND_TEMPORARY));

        $this->assertSame('temporary', $this->delivery()['kind']);
    }

    public function testAnAccountErrorRaisesTheAlertAndDoesNotBlockTheContact(): void
    {
        $this->build($this->card());
        $this->dnc->expects($this->never())->method('addDncForContact');
        $this->alert->expects($this->once())->method('raise')->with(3, 'EC_MONTHLY_LIMIT_REACHED', 'desc', $this->log);

        $this->subscriber->onReport($this->event('rejected', 'EC_MONTHLY_LIMIT_REACHED', InfobipErrorCodes::KIND_ACCOUNT));
    }

    public function testTheReportOfAnOldMessageGoesToTheHistoryAndDncButNotToTheCard(): void
    {
        $this->build($this->card('m-NEW'));
        $this->tracker->expects($this->once())->method('recordDelivery');
        $this->dnc->expects($this->once())->method('addDncForContact');
        $this->alert->expects($this->never())->method('raise');

        $this->subscriber->onReport($this->event('undelivered', 'EC_UNKNOWN_SUBSCRIBER', InfobipErrorCodes::KIND_CONTACT_BOUNCE, 'm-OLD'));

        $this->assertNull($this->delivery());
    }

    public function testAReplayedPendingReportDoesNotOverwriteAFinalState(): void
    {
        $meta = $this->card();
        $meta['n8ndispatch']['delivery'] = ['state' => 'delivered'];
        $this->build($meta);

        $this->subscriber->onReport($this->event('pending'));

        $this->assertSame('delivered', $this->delivery()['state']);
    }

    public function testAReportThatBeatsTheCardIsRefusedSoTheWebhookIsRetried(): void
    {
        $this->build(['other' => 1]);
        $this->tracker->expects($this->never())->method('recordDelivery');

        $this->expectException(\RuntimeException::class);
        $this->subscriber->onReport($this->event('delivered'));
    }

    public function testAReportOfAnotherNumberOrChannelIsIgnored(): void
    {
        $this->build($this->card('m-1', 9));
        $this->tracker->expects($this->never())->method('recordDelivery');
        $this->dnc->expects($this->never())->method('addDncForContact');

        $this->subscriber->onReport($this->event('undelivered', 'EC_UNKNOWN_SUBSCRIBER', InfobipErrorCodes::KIND_CONTACT_BOUNCE));

        $this->assertNull($this->delivery());
    }

    public function testAReportWithoutAKnownLogChangesNothing(): void
    {
        $this->build([], false);
        $this->tracker->expects($this->never())->method('recordDelivery');
        $this->dnc->expects($this->never())->method('addDncForContact');

        $this->subscriber->onReport($this->event('undelivered', null, null, 'm-1', 'abc'));
    }
}
