<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Tests\Unit\Service\Alert;

use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\LeadBundle\Entity\Lead;
use MauticPlugin\N8nDispatchBundle\Service\Alert\AlertSender;
use MauticPlugin\N8nDispatchBundle\Service\Alert\CampaignLink;
use MauticPlugin\N8nDispatchBundle\Service\Alert\SmsAccountAlert;
use MauticPlugin\N8nDispatchBundle\Service\Provider\SmsProviderGateway;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Group('area:alerts')]
#[Group('risk:CRITICO')]
class SmsAccountAlertTest extends TestCase
{
    private function alert(AlertSender $sender, string $translated, CampaignLink $link): SmsAccountAlert
    {
        $gateway = $this->createStub(SmsProviderGateway::class);
        $gateway->method('numberName')->willReturn('Numero 1');
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn (string $k): string => '' === $translated ? $k : $translated);

        return new SmsAccountAlert($sender, $link, $gateway, $translator);
    }

    public function testWithoutALogTheAlertCarriesTheNumberAndTheTranslatedTextWithCooldownPerNumberAndError(): void
    {
        $sender = $this->createMock(AlertSender::class);
        $sender->expects($this->once())->method('send')->with(
            'sms.account_error',
            ['number' => ['id' => 3, 'name' => 'Numero 1'], 'code' => 'EC_MONTHLY_LIMIT_REACHED', 'description' => 'limit', 'text' => 'Limite mensal atingido'],
            'infobip_account:3:EC_MONTHLY_LIMIT_REACHED',
            21600,
        );

        $this->alert($sender, 'Limite mensal atingido', $this->createStub(CampaignLink::class))->raise(3, 'EC_MONTHLY_LIMIT_REACHED', 'limit', null);
    }

    public function testAnUnknownCodeFallsBackToTheProvidersDescription(): void
    {
        $sender = $this->createMock(AlertSender::class);
        $sender->expects($this->once())->method('send')->with(
            'sms.account_error',
            $this->callback(static fn (array $d): bool => 'Infobip says no' === $d['text']),
            'infobip_account:3:EC_NEW',
            $this->anything(),
        );

        $this->alert($sender, '', $this->createStub(CampaignLink::class))->raise(3, 'EC_NEW', 'Infobip says no', null);
    }

    public function testWithALogTheAlertNamesTheContactStepAndCampaign(): void
    {
        $campaign = $this->createStub(Campaign::class);
        $step = $this->createStub(Event::class);
        $step->method('getId')->willReturn(31);
        $step->method('getName')->willReturn('SMS');
        $step->method('getCampaign')->willReturn($campaign);
        $lead = $this->createStub(Lead::class);
        $lead->method('getId')->willReturn(55);
        $log = $this->createStub(LeadEventLog::class);
        $log->method('getId')->willReturn(140);
        $log->method('getEvent')->willReturn($step);
        $log->method('getLead')->willReturn($lead);
        $link = $this->createStub(CampaignLink::class);
        $link->method('reference')->willReturn(['id' => 7, 'name' => 'C', 'url' => 'u']);
        $sender = $this->createMock(AlertSender::class);
        $sender->expects($this->once())->method('send')->with(
            'sms.account_error',
            $this->callback(static fn (array $d): bool => 140 === $d['log_id'] && 55 === $d['contact_id']
                && ['id' => 31, 'name' => 'SMS'] === $d['step'] && 7 === $d['campaign']['id']),
            $this->anything(),
            $this->anything(),
        );

        $this->alert($sender, 'x', $link)->raise(3, 'REJECTED_SENDER', 'd', $log);
    }
}
