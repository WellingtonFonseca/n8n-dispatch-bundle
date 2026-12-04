<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Tests\Unit\Service\Provider;

use MauticPlugin\N8nDispatchBundle\Service\Provider\HsmProviderOutcome;
use MauticPlugin\N8nDispatchBundle\Service\Provider\SmsSendRequest;
use MauticPlugin\N8nDispatchBundle\Service\Provider\SmsSendResult;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('area:dispatch-sms')]
#[Group('area:dispatch-history')]
#[Group('risk:CRITICO')]
#[Group('risk:DADOS')]
class SmsSendRequestTest extends TestCase
{
    public function testThePhoneGoesAsDigitsOnly(): void
    {
        $this->assertSame('5511999990001', SmsSendRequest::digitsOf('+55 (11) 99999-0001'));
    }

    public function testTheRequestSurvivesTheLogForAResend(): void
    {
        $request = new SmsSendRequest(7, '5511999990001', 'Hi Ana', 3, 11, 22);

        $again = SmsSendRequest::fromArray($request->toArray(), 11, 22);

        $this->assertEquals($request, $again);
    }

    public function testALogWithoutAUsableRequestGivesNone(): void
    {
        $this->assertNull(SmsSendRequest::fromArray([], 1, 2));
        $this->assertNull(SmsSendRequest::fromArray(['contact_id' => 1, 'phone' => '55', 'text' => 'x'], 1, 2));
    }

    public function testTheCardOfAnAcceptedSmsSaysSent(): void
    {
        $card = HsmProviderOutcome::smsCard(new SmsSendRequest(7, '55', 'Hi', 3, 1, 2), 'production', SmsSendResult::accepted('m-1', 200, '{}'));

        $this->assertSame('infobip', $card['mode']);
        $this->assertSame('sent', $card['outcome']);
        $this->assertSame('m-1', $card['message_id']);
        $this->assertSame('Hi', $card['request']['text']);
    }

    public function testTheCardOfARefusedSmsSaysFailedAndKeepsTheReason(): void
    {
        $card = HsmProviderOutcome::smsCard(new SmsSendRequest(7, '55', 'Hi', 3, 1, 2), 'production', SmsSendResult::refused('no credit', 402));

        $this->assertSame('failed', $card['outcome']);
        $this->assertSame('no credit', $card['result']['error']);
        $this->assertSame(402, $card['result']['http_status']);
    }

    public function testATestStepCardHasNoOutcome(): void
    {
        $card = HsmProviderOutcome::smsCard(new SmsSendRequest(7, '55', 'Hi', 3, null, null), 'test', null);

        $this->assertArrayNotHasKey('outcome', $card);
        $this->assertSame('test', $card['status']);
    }

    public function testAnInfobipLogIsAProviderDispatchWithItsOutcome(): void
    {
        $sent = ['n8ndispatch' => ['mode' => 'infobip', 'outcome' => 'sent']];

        $this->assertTrue(HsmProviderOutcome::isProviderDispatch($sent));
        $this->assertSame('sent', HsmProviderOutcome::outcomeOf($sent));
        $this->assertFalse(HsmProviderOutcome::isProviderDispatch(['n8ndispatch' => ['mode' => 'n8n']]));
        $this->assertNull(HsmProviderOutcome::outcomeOf(['n8ndispatch' => ['mode' => 'infobip', 'status' => 'test']]));
    }

    public function testAResendKeepsTheNoteAndMarksARefusalFailedAgain(): void
    {
        $request = new SmsSendRequest(7, '55', 'Hi', 3, 1, 2);
        $old     = ['keep' => 'me', 'failed' => 1, 'reason' => 'old', 'n8ndispatch' => ['mode' => 'infobip']];

        $ok = HsmProviderOutcome::smsMetadataAfterResend($old, $request, SmsSendResult::accepted('m', 200, null), 'NOTE');
        $this->assertSame('sent', $ok['n8ndispatch']['outcome']);
        $this->assertSame('NOTE', $ok['n8ndispatch_resend']);
        $this->assertSame('me', $ok['keep']);
        $this->assertArrayNotHasKey('failed', $ok);

        $bad = HsmProviderOutcome::smsMetadataAfterResend($old, $request, SmsSendResult::refused('boom'), 'NOTE');
        $this->assertSame('boom', $bad['reason']);
    }
}
