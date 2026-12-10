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
            // A leftover report of the old tracking: it must change nothing now.
            $card['delivery'] = ['state' => $state, 'kind' => $kind];
        }

        return ['n8ndispatch' => $card];
    }

    public function testTheShownOutcomeIsWhatTheProviderAnsweredAtSendTime(): void
    {
        foreach (['undelivered', 'expired', 'rejected', 'delivered', 'pending'] as $state) {
            $this->assertSame('sent', HsmProviderOutcome::shownOutcomeOf($this->meta('sent', $state, 'temporary')), $state);
        }
        $this->assertSame('sent', HsmProviderOutcome::shownOutcomeOf($this->meta('sent')));
        $this->assertSame('failed', HsmProviderOutcome::shownOutcomeOf($this->meta('failed')));
    }

    public function testResendIsOpenOnlyForAMessageTheProviderRefused(): void
    {
        $this->assertTrue(HsmProviderOutcome::canResend($this->meta('failed')));
        $this->assertFalse(HsmProviderOutcome::canResend($this->meta('sent')));
        $this->assertFalse(HsmProviderOutcome::canResend($this->meta('sent', 'undelivered', 'temporary')));
    }
}
