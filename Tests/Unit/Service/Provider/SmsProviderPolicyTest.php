<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Tests\Unit\Service\Provider;

use MauticPlugin\N8nDispatchBundle\Entity\SmsTemplate;
use MauticPlugin\N8nDispatchBundle\Service\Provider\NullSmsProviderGateway;
use MauticPlugin\N8nDispatchBundle\Service\Provider\SmsProviderGateway;
use MauticPlugin\N8nDispatchBundle\Service\Provider\SmsProviderPolicy;
use MauticPlugin\N8nDispatchBundle\Service\Provider\SmsSendRequest;
use MauticPlugin\N8nDispatchBundle\Service\Provider\SmsSendResult;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('area:dispatch-sms')]
#[Group('area:templates')]
#[Group('risk:CRITICO')]
#[Group('risk:FLUXO')]
class SmsProviderPolicyTest extends TestCase
{
    /**
     * @param array<int, string> $numbers the published numbers of the other plugin
     */
    private function policy(bool $available, array $numbers = []): SmsProviderPolicy
    {
        return new SmsProviderPolicy(new class($available, $numbers) implements SmsProviderGateway {
            /**
             * @param array<int, string> $numbers
             */
            public function __construct(private bool $available, private array $numbers)
            {
            }

            public function isAvailable(): bool
            {
                return $this->available;
            }

            public function numbers(): array
            {
                return $this->available ? $this->numbers : [];
            }

            public function numberName(int $id): ?string
            {
                return $this->available ? ($this->numbers[$id] ?? null) : null;
            }

            public function send(SmsSendRequest $request): SmsSendResult
            {
                return SmsSendResult::refused('not used by the policy');
            }
        });
    }

    public function testWithoutTheInfobipPluginOnlyN8nIsOffered(): void
    {
        $this->assertSame(
            ['mautic.n8ndispatch.smstemplate.provider.n8n' => SmsTemplate::PROVIDER_N8N],
            (new SmsProviderPolicy(new NullSmsProviderGateway()))->providerChoices(SmsTemplate::PROVIDER_N8N)
        );
    }

    public function testWithTheInfobipPluginBothAreOffered(): void
    {
        $this->assertSame(
            [
                'mautic.n8ndispatch.smstemplate.provider.n8n'     => SmsTemplate::PROVIDER_N8N,
                'mautic.n8ndispatch.smstemplate.provider.infobip' => SmsTemplate::PROVIDER_INFOBIP,
            ],
            $this->policy(true)->providerChoices(SmsTemplate::PROVIDER_N8N)
        );
    }

    public function testATemplateAlreadyOnInfobipKeepsItsChoiceWhenThePluginIsGone(): void
    {
        // Otherwise the edit form would refuse the template's own saved value as an invalid choice.
        $choices = (new SmsProviderPolicy(new NullSmsProviderGateway()))->providerChoices(SmsTemplate::PROVIDER_INFOBIP);

        $this->assertContains(SmsTemplate::PROVIDER_INFOBIP, $choices);
    }

    public function testTheRouterSelectListsTheActiveNumbersByName(): void
    {
        $this->assertSame(
            ['Router A' => 3, 'Router B' => 5],
            $this->policy(true, [3 => 'Router A', 5 => 'Router B'])->numberChoices(null, '#%id% missing')
        );
    }

    public function testASavedNumberThatIsNoLongerActiveStaysInTheListWithAWarningLabel(): void
    {
        $this->assertSame(
            ['Router A' => 3, '#9 missing' => 9],
            $this->policy(true, [3 => 'Router A'])->numberChoices(9, '#%id% missing')
        );
    }

    public function testASavedNumberThatIsActiveIsNotListedTwice(): void
    {
        $this->assertSame(['Router A' => 3], $this->policy(true, [3 => 'Router A'])->numberChoices(3, '#%id% missing'));
    }

    public function testWithoutThePluginTheListIsEmpty(): void
    {
        $this->assertSame([], (new SmsProviderPolicy(new NullSmsProviderGateway()))->numberChoices(null, '#%id% missing'));
    }

    public function testN8nIsAlwaysAccepted(): void
    {
        $this->assertNull($this->policy(false)->problem(SmsTemplate::PROVIDER_N8N, null));
        $this->assertNull($this->policy(false)->problem(SmsTemplate::PROVIDER_N8N, 99));
    }

    public function testInfobipWithoutThePluginIsRefusedOnTheProviderField(): void
    {
        $this->assertSame(
            [SmsProviderPolicy::FIELD_PROVIDER, SmsProviderPolicy::UNAVAILABLE],
            $this->policy(false)->problem(SmsTemplate::PROVIDER_INFOBIP, 3)
        );
    }

    public function testANumberThatIsDeletedOrUnpublishedIsRefusedOnTheNumberField(): void
    {
        $this->assertSame(
            [SmsProviderPolicy::FIELD_NUMBER, SmsProviderPolicy::NUMBER_MISSING],
            $this->policy(true, [3 => 'Router A'])->problem(SmsTemplate::PROVIDER_INFOBIP, 9)
        );
    }

    public function testAnActiveNumberIsAccepted(): void
    {
        $this->assertNull($this->policy(true, [3 => 'Router A'])->problem(SmsTemplate::PROVIDER_INFOBIP, 3));
    }

    public function testNoNumberIsLeftToTheRequiredRuleOfTheEntity(): void
    {
        $this->assertNull($this->policy(true, [3 => 'Router A'])->problem(SmsTemplate::PROVIDER_INFOBIP, null));
        $this->assertNull($this->policy(true, [3 => 'Router A'])->problem(SmsTemplate::PROVIDER_INFOBIP, 0));
    }

    public function testTheNumberLabelIsTheNameOrTheWarningWithTheId(): void
    {
        $policy = $this->policy(true, [3 => 'Router A']);

        $this->assertSame('Router A', $policy->numberLabel(3, '#%id% missing'));
        $this->assertSame('#9 missing', $policy->numberLabel(9, '#%id% missing'));
        $this->assertSame('#3 missing', (new SmsProviderPolicy(new NullSmsProviderGateway()))->numberLabel(3, '#%id% missing'));
    }

    public function testTheNullGatewayRefusesEverySend(): void
    {
        $result = (new NullSmsProviderGateway())->send(new SmsSendRequest(1, '5511999990001', 'Hi', 3, null, null));

        $this->assertFalse($result->accepted);
        $this->assertNotSame('', (string) $result->error);
    }
}
