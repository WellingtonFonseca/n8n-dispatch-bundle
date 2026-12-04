<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Tests\Unit\EventListener;

use Doctrine\Common\Collections\ArrayCollection;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CampaignBundle\Event\PendingEvent;
use Mautic\CampaignBundle\EventCollector\Accessor\Event\ActionAccessor;
use Mautic\LeadBundle\Entity\DoNotContact;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\DoNotContact as DncModel;
use Mautic\PluginBundle\Helper\IntegrationHelper;
use MauticPlugin\N8nDispatchBundle\Entity\SmsTemplate;
use MauticPlugin\N8nDispatchBundle\EventListener\SmsCampaignTriggerSubscriber;
use MauticPlugin\N8nDispatchBundle\Model\SmsTemplateModel;
use MauticPlugin\N8nDispatchBundle\Resolver\VariableResolver;
use MauticPlugin\N8nDispatchBundle\Service\DispatchFailureReasons;
use MauticPlugin\N8nDispatchBundle\Service\Provider\SmsProviderGateway;
use MauticPlugin\N8nDispatchBundle\Service\Provider\SmsSendRequest;
use MauticPlugin\N8nDispatchBundle\Service\Provider\SmsSendResult;
use MauticPlugin\N8nDispatchBundle\Service\StatusTracker;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The "Send SMS via n8n" step of a template that is sent through Infobip: the plugin hands the SMS over and its answer is the
 * end of our part. No webhook is read, nothing is posted.
 */
#[Group('area:dispatch-sms')]
#[Group('area:dispatch-history')]
#[Group('risk:CRITICO')]
#[Group('risk:FLUXO')]
class SmsCampaignTriggerSubscriberProviderTest extends TestCase
{
    private IntegrationHelper&MockObject $integrationHelper;

    private HttpClientInterface&MockObject $httpClient;

    private SmsProviderGateway&MockObject $gateway;

    private SmsTemplate $template;

    private SmsCampaignTriggerSubscriber $subscriber;

    protected function setUp(): void
    {
        $this->integrationHelper = $this->createMock(IntegrationHelper::class);
        $this->httpClient        = $this->createMock(HttpClientInterface::class);
        $this->gateway           = $this->createMock(SmsProviderGateway::class);
        $dnc                     = $this->createMock(DncModel::class);
        $dnc->method('isContactable')->willReturn(DoNotContact::IS_CONTACTABLE);
        $resolver = $this->createMock(VariableResolver::class);
        $resolver->method('resolveAll')->willReturn(['1' => 'Ana']);
        $model = $this->createMock(SmsTemplateModel::class);

        $this->template = (new SmsTemplate())
            ->setName('sms-infobip-provider · step')
            ->setText('Hi {{1}}')
            ->setProvider(SmsTemplate::PROVIDER_INFOBIP)
            ->setInfobipNumberId(3)
            ->setVariablesJson('{"1":{"source":"field","field":"firstname"}}');
        $model->method('getEntity')->with(7)->willReturn($this->template);

        $this->subscriber = new SmsCampaignTriggerSubscriber(
            $this->integrationHelper,
            $this->httpClient,
            $this->createMock(LoggerInterface::class),
            $resolver,
            $dnc,
            $model,
            new DispatchFailureReasons(new EnUsTranslator()),
            $this->gateway,
            $this->createMock(StatusTracker::class),
        );
    }

    private function pendingEvent(string $status, ?string $phone = '+55 (11) 99999-0001'): PendingEvent
    {
        $campaign = new Campaign();
        (new \ReflectionProperty(Campaign::class, 'id'))->setValue($campaign, 11);

        $event = new Event();
        $event->setType('n8ndispatch.sms.send');
        $event->setCampaign($campaign);
        $event->setProperties(['smsTemplate' => '7', 'status' => $status]);
        (new \ReflectionProperty(Event::class, 'id'))->setValue($event, 22);

        $contact = new Lead();
        (new \ReflectionProperty(Lead::class, 'id'))->setValue($contact, 5);
        if (null !== $phone) {
            $contact->setPhone($phone);
        }

        $log = new LeadEventLog();
        $log->setLead($contact);

        return new PendingEvent(new ActionAccessor([]), $event, new ArrayCollection([$log]));
    }

    public function testAProductionStepHandsTheSmsToInfobipWithTheRouterAndPasses(): void
    {
        $this->gateway->expects($this->once())->method('send')
            ->with($this->callback(static fn (SmsSendRequest $r): bool => 5 === $r->contactId
                && '5511999990001' === $r->phone
                && 'Hi Ana' === $r->text
                && 3 === $r->numberId
                && 11 === $r->campaignId
                && 22 === $r->campaignEventId))
            ->willReturn(SmsSendResult::accepted('m-1', 200, '{}'));
        // n8n's webhook is not read and nothing is posted.
        $this->integrationHelper->expects($this->never())->method('getIntegrationObject');
        $this->httpClient->expects($this->never())->method('request');

        $pending = $this->pendingEvent('production');
        $this->subscriber->onSmsSend($pending);

        $this->assertCount(0, $pending->getFailures());
        $this->assertCount(1, $pending->getSuccessful());
        $card = $pending->getSuccessful()->first()->getMetadata()['n8ndispatch'];
        $this->assertSame('infobip', $card['mode']);
        $this->assertSame('sent', $card['outcome']);
        $this->assertSame('m-1', $card['message_id']);
    }

    public function testAnSmsInfobipRefusesFailsTheContactWithItsReason(): void
    {
        $this->gateway->method('send')->willReturn(SmsSendResult::refused('Infobip says: no credit', 402, '{}'));

        $pending = $this->pendingEvent('production');
        $this->subscriber->onSmsSend($pending);

        $this->assertCount(0, $pending->getSuccessful());
        $this->assertCount(1, $pending->getFailures());
        $log = $pending->getFailures()->first();
        $this->assertSame('N8nDispatch: Infobip says: no credit', $log->getFailedLog()->getReason());
        $this->assertSame('failed', $log->getMetadata()['n8ndispatch']['outcome']);
    }

    public function testAnEmptyTextIsNeverHandedToInfobip(): void
    {
        $this->template->setText('   ');
        $this->gateway->expects($this->never())->method('send');

        $pending = $this->pendingEvent('production');
        $this->subscriber->onSmsSend($pending);

        $this->assertCount(1, $pending->getFailures());
        $this->assertCount(0, $pending->getSuccessful());
    }

    public function testAContactWithoutAPhoneIsNotSent(): void
    {
        $this->gateway->expects($this->never())->method('send');

        $pending = $this->pendingEvent('production', null);
        $this->subscriber->onSmsSend($pending);

        $this->assertCount(0, $pending->getSuccessful());
        $this->assertCount(1, $pending->getFailures());
    }

    public function testATestStepShowsWhatWouldGoWithoutSending(): void
    {
        $this->gateway->expects($this->never())->method('send');
        $this->httpClient->expects($this->never())->method('request');

        $pending = $this->pendingEvent('test');
        $this->subscriber->onSmsSend($pending);

        $this->assertCount(1, $pending->getSuccessful());
        $card = $pending->getSuccessful()->first()->getMetadata()['n8ndispatch'];
        $this->assertSame('infobip', $card['mode']);
        $this->assertSame('test', $card['status']);
        $this->assertSame('Hi Ana', $card['request']['text']);
        $this->assertSame(3, $card['request']['number_id']);
        $this->assertArrayNotHasKey('outcome', $card);
    }

    public function testAnN8nTemplateNeverTouchesTheInfobipGateway(): void
    {
        $this->template->setProvider(SmsTemplate::PROVIDER_N8N)->setInfobipNumberId(null);
        $this->gateway->expects($this->never())->method('send');

        // Without a published n8n integration the step fails on the webhook, proving it took the n8n path.
        $pending = $this->pendingEvent('production');
        $this->subscriber->onSmsSend($pending);

        $this->assertCount(0, $pending->getSuccessful());
    }
}
