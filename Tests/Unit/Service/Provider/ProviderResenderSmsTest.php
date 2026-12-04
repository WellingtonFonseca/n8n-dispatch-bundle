<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Tests\Unit\Service\Provider;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\FailedLeadEventLog;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\LeadBundle\Entity\DoNotContact;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\DoNotContact as DncModel;
use MauticPlugin\N8nDispatchBundle\Service\DispatchFailureReasons;
use MauticPlugin\N8nDispatchBundle\Service\Provider\HsmProviderGateway;
use MauticPlugin\N8nDispatchBundle\Service\Provider\ProviderResender;
use MauticPlugin\N8nDispatchBundle\Service\Provider\SmsProviderGateway;
use MauticPlugin\N8nDispatchBundle\Service\Provider\SmsSendRequest;
use MauticPlugin\N8nDispatchBundle\Service\Provider\SmsSendResult;
use MauticPlugin\N8nDispatchBundle\Tests\Unit\EventListener\EnUsTranslator;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Resend of an SMS that Infobip refused: the log keeps the final text, so it goes again as it was.
 */
#[Group('area:dispatch-sms')]
#[Group('area:dispatch-history')]
#[Group('risk:CRITICO')]
#[Group('risk:FLUXO')]
class ProviderResenderSmsTest extends TestCase
{
    private ?SmsSendRequest $sent = null;

    /**
     * @return array{ProviderResender, LeadEventLog, EntityManagerInterface&\PHPUnit\Framework\MockObject\MockObject}
     */
    private function resender(?SmsSendResult $answer, bool $available = true, int $contactable = DoNotContact::IS_CONTACTABLE, ?array $request = ['contact_id' => 7, 'phone' => '5511999990001', 'text' => 'Hi Ana', 'number_id' => 3]): array
    {
        $event = new Event();
        (new \ReflectionProperty($event, 'id'))->setValue($event, 66);
        $campaign = new Campaign();
        (new \ReflectionProperty($campaign, 'id'))->setValue($campaign, 11);
        $event->setCampaign($campaign);

        $log = new LeadEventLog();
        $log->setEvent($event);
        $log->setLead(new Lead());
        $log->setMetadata(['failed' => 1, 'reason' => 'old', 'keep' => 'me', 'n8ndispatch' => ['mode' => 'infobip', 'status' => 'production', 'outcome' => 'failed', 'request' => $request]]);
        $log->setFailedLog(new FailedLeadEventLog());

        $gateway = $this->createMock(SmsProviderGateway::class);
        $gateway->method('isAvailable')->willReturn($available);
        if (null === $answer) {
            $gateway->expects($this->never())->method('send');
        } else {
            $gateway->method('send')->willReturnCallback(function (SmsSendRequest $r) use ($answer): SmsSendResult {
                $this->sent = $r;

                return $answer;
            });
        }

        $dnc = $this->createMock(DncModel::class);
        $dnc->method('isContactable')->willReturn($contactable);
        $em = $this->createMock(EntityManagerInterface::class);

        return [new ProviderResender($em, $this->createMock(HsmProviderGateway::class), $gateway, $dnc, new DispatchFailureReasons(new EnUsTranslator()), new EnUsTranslator()), $log, $em];
    }

    public function testARefusedSmsIsHandedAgainAsTheLogKeptItAndTheFailureIsCleared(): void
    {
        [$resender, $log, $em] = $this->resender(SmsSendResult::accepted('m-2', 200, null));
        $em->expects($this->once())->method('remove')->with($this->isInstanceOf(FailedLeadEventLog::class));

        $result = $resender->resend($log, null, 'NOTE', 'a@b.com');

        $this->assertTrue($result['ok']);
        $this->assertSame('Hi Ana', $this->sent->text);
        $this->assertSame(3, $this->sent->numberId);
        $this->assertSame(11, $this->sent->campaignId);
        $this->assertSame(66, $this->sent->campaignEventId);
        $metadata = $log->getMetadata();
        $this->assertSame('sent', $metadata['n8ndispatch']['outcome']);
        $this->assertSame('NOTE', $metadata['n8ndispatch_resend']);
        $this->assertSame('me', $metadata['keep']);
        $this->assertArrayNotHasKey('failed', $metadata);
        $this->assertNull($log->getFailedLog());
    }

    public function testAnSmsInfobipRefusesAgainStaysFailedWithTheReason(): void
    {
        [$resender, $log] = $this->resender(SmsSendResult::refused('no credit'));

        $result = $resender->resend($log, null, 'NOTE', null);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('no credit', $result['message']);
        $this->assertSame('no credit', $log->getMetadata()['reason']);
        $this->assertSame('failed', $log->getMetadata()['n8ndispatch']['outcome']);
    }

    public function testWithoutTheInfobipPluginNothingIsSent(): void
    {
        [$resender, $log] = $this->resender(null, false);

        $this->assertFalse($resender->resend($log, null, 'N', null)['ok']);
    }

    public function testALogWithoutItsRequestCannotBeResent(): void
    {
        [$resender, $log] = $this->resender(null, true, DoNotContact::IS_CONTACTABLE, []);

        $this->assertFalse($resender->resend($log, null, 'N', null)['ok']);
    }

    public function testAContactWhoOptedOutIsNotSentAgain(): void
    {
        [$resender, $log] = $this->resender(null, true, DoNotContact::UNSUBSCRIBED);

        $this->assertFalse($resender->resend($log, null, 'N', null)['ok']);
    }
}
