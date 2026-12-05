<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Tests\Unit\Service\Audit;

use MauticPlugin\N8nDispatchBundle\Service\Audit\AuditFieldFormatter;
use MauticPlugin\N8nDispatchBundle\Service\Audit\TemplateAuditLog;
use MauticPlugin\N8nDispatchBundle\Service\Provider\HsmProviderGateway;
use MauticPlugin\N8nDispatchBundle\Service\Provider\HsmProviderPolicy;
use MauticPlugin\N8nDispatchBundle\Service\Provider\NullSmsProviderGateway;
use MauticPlugin\N8nDispatchBundle\Service\Provider\SmsProviderPolicy;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Group('area:templates')]
#[Group('risk:UI')]
#[Group('risk:DADOS')]
class AuditFieldFormatterTest extends TestCase
{
    private function formatter(): AuditFieldFormatter
    {
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn (string $key): string => 'T:'.$key);
        $gateway = $this->createMock(HsmProviderGateway::class);
        $gateway->method('numberName')->willReturnCallback(static fn (int $id): ?string => 3 === $id ? 'Demo 360' : null);

        return new AuditFieldFormatter($translator, new HsmProviderPolicy($gateway), new SmsProviderPolicy(new NullSmsProviderGateway()));
    }

    public function testAFieldItDoesNotKnowIsShownAsStored(): void
    {
        $this->assertSame('raw', $this->formatter()->value(TemplateAuditLog::HSM_TEMPLATE, 'somethingNew', 'raw'));
    }

    public function testATypeOfAnSmsIsNotTranslatedAsAnHsmType(): void
    {
        $this->assertSame('text', $this->formatter()->value(TemplateAuditLog::SMS_TEMPLATE, 'type', 'text'));
    }

    public function testTheNumberIsTheNameOfTheNumberOrTheMissingWarning(): void
    {
        $this->assertSame('Demo 360', $this->formatter()->value(TemplateAuditLog::HSM_TEMPLATE, 'whatsappNumberId', '3'));
        $this->assertSame('T:mautic.n8ndispatch.hsmtemplate.number.missing', $this->formatter()->value(TemplateAuditLog::HSM_TEMPLATE, 'whatsappNumberId', '9'));
        $this->assertSame('abc', $this->formatter()->value(TemplateAuditLog::HSM_TEMPLATE, 'whatsappNumberId', 'abc'));
    }

    public function testAnEmptyValueStaysEmpty(): void
    {
        $this->assertSame('', $this->formatter()->value(TemplateAuditLog::HSM_TEMPLATE, 'provider', ''));
    }

    public function testAProviderOrTypeWithoutATextIsShownAsStoredNotAsAKey(): void
    {
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);
        $formatter = new AuditFieldFormatter($translator, new HsmProviderPolicy($this->createMock(HsmProviderGateway::class)), new SmsProviderPolicy(new NullSmsProviderGateway()));

        $this->assertSame('future', $formatter->value(TemplateAuditLog::HSM_TEMPLATE, 'provider', 'future'));
        $this->assertSame('video', $formatter->value(TemplateAuditLog::HSM_TEMPLATE, 'type', 'video'));
    }

    public function testTheProviderOfAnSmsUsesTheSmsTexts(): void
    {
        $this->assertSame('T:mautic.n8ndispatch.smstemplate.provider.n8n', $this->formatter()->value(TemplateAuditLog::SMS_TEMPLATE, 'provider', 'n8n'));
    }
}
