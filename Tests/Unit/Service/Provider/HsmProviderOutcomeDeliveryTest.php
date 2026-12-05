<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Tests\Unit\Service\Provider;

use MauticPlugin\N8nDispatchBundle\Service\Provider\HsmProviderOutcome;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('area:dispatch-hsm')]
#[Group('area:dispatch-history')]
#[Group('risk:CRITICO')]
class HsmProviderOutcomeDeliveryTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function meta(string $outcome, ?string $state = null, ?string $kind = null): array
    {
        $card = ['mode' => 'infobip', 'outcome' => $outcome];
        if (null !== $state) {
            $card['delivery'] = ['state' => $state, 'kind' => $kind];
        }

        return ['n8ndispatch' => $card];
    }

    public function testDeliveryOfIsNullWithoutAReport(): void
    {
        $this->assertNull(HsmProviderOutcome::deliveryOf($this->meta('sent')));
        $this->assertNull(HsmProviderOutcome::deliveryOf(['n8ndispatch' => ['delivery' => 'x']]));
        $this->assertSame('delivered', HsmProviderOutcome::deliveryOf($this->meta('sent', 'delivered'))['state']);
    }

    public function testAnAcceptedMessageThatWasNotDeliveredShowsAsFailed(): void
    {
        foreach (['undelivered', 'expired', 'rejected'] as $state) {
            $this->assertSame('failed', HsmProviderOutcome::shownOutcomeOf($this->meta('sent', $state, 'temporary')), $state);
        }
    }

    public function testDeliveredOrPendingKeepsSent(): void
    {
        $this->assertSame('sent', HsmProviderOutcome::shownOutcomeOf($this->meta('sent', 'delivered')));
        $this->assertSame('sent', HsmProviderOutcome::shownOutcomeOf($this->meta('sent', 'pending')));
        $this->assertSame('sent', HsmProviderOutcome::shownOutcomeOf($this->meta('sent')));
    }

    public function testResendIsOpenForARefusalAndForATemporaryDeliveryError(): void
    {
        $this->assertTrue(HsmProviderOutcome::canResend($this->meta('failed')));
        $this->assertTrue(HsmProviderOutcome::canResend($this->meta('sent', 'undelivered', 'temporary')));
    }

    public function testResendIsClosedForAPermanentOrAccountDeliveryErrorAndForDeliveredMessages(): void
    {
        foreach (['contact_bounce', 'contact_unsubscribe', 'permanent_other', 'account'] as $kind) {
            $this->assertFalse(HsmProviderOutcome::canResend($this->meta('sent', 'undelivered', $kind)), $kind);
        }
        $this->assertFalse(HsmProviderOutcome::canResend($this->meta('sent', 'delivered')));
        $this->assertFalse(HsmProviderOutcome::canResend($this->meta('sent', 'pending')));
        $this->assertFalse(HsmProviderOutcome::canResend($this->meta('sent')));
    }
}
