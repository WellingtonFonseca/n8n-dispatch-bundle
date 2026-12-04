<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Tests\Unit\Entity;

use Doctrine\ORM\Mapping\ClassMetadata;
use MauticPlugin\N8nDispatchBundle\Entity\SmsTemplate;
use MauticPlugin\N8nDispatchBundle\Entity\Validation\SmsProviderFields;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

#[Group('area:dispatch-sms')]
#[Group('area:templates')]
#[Group('risk:CRITICO')]
#[Group('risk:DADOS')]
class SmsTemplateInfobipFieldsTest extends TestCase
{
    /**
     * @return array<string, list<string>> the messages of the violations by property
     */
    private function errors(SmsTemplate $template): array
    {
        $validator = Validation::createValidatorBuilder()->addMethodMapping('loadValidatorMetadata')->getValidator();
        $found     = [];

        foreach ($validator->validate($template) as $violation) {
            $found[$violation->getPropertyPath()][] = (string) $violation->getMessage();
        }

        return $found;
    }

    private function template(string $provider, ?int $number): SmsTemplate
    {
        return (new SmsTemplate())->setName('t')->setText('Hi')->setProvider($provider)->setInfobipNumberId($number);
    }

    public function testInfobipWithoutARouterIsRefusedOnTheNumberField(): void
    {
        $this->assertSame([SmsProviderFields::NUMBER_REQUIRED], $this->errors($this->template(SmsTemplate::PROVIDER_INFOBIP, null))['infobipNumberId']);
        $this->assertSame([SmsProviderFields::NUMBER_REQUIRED], $this->errors($this->template(SmsTemplate::PROVIDER_INFOBIP, 0))['infobipNumberId']);
    }

    public function testInfobipWithARouterIsValid(): void
    {
        $this->assertSame([], $this->errors($this->template(SmsTemplate::PROVIDER_INFOBIP, 3)));
    }

    public function testN8nNeedsNoRouter(): void
    {
        $this->assertSame([], $this->errors($this->template(SmsTemplate::PROVIDER_N8N, null)));
    }

    public function testAnUnknownProviderIsRefusedOnTheProviderField(): void
    {
        $this->assertContains(SmsProviderFields::PROVIDER_INVALID, $this->errors($this->template('whatsapp', 3))['provider']);
    }

    public function testOnlyInfobipUsesInfobip(): void
    {
        $this->assertTrue($this->template(SmsTemplate::PROVIDER_INFOBIP, 3)->usesInfobip());
        $this->assertFalse($this->template(SmsTemplate::PROVIDER_N8N, 3)->usesInfobip());
        $this->assertFalse((new SmsTemplate())->usesInfobip());
    }

    public function testTheRouterColumnIsNullableAndKept(): void
    {
        $metadata = new ClassMetadata(SmsTemplate::class);
        SmsTemplate::loadMetadata($metadata);

        $this->assertSame('infobip_number_id', $metadata->getFieldMapping('infobipNumberId')['columnName']);
        $this->assertTrue($metadata->getFieldMapping('infobipNumberId')['nullable']);
        $this->assertSame(7, (new SmsTemplate())->setInfobipNumberId(7)->getInfobipNumberId());
        $this->assertNull((new SmsTemplate())->getInfobipNumberId());
    }
}
