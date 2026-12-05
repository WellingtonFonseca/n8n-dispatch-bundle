<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Tests\Unit\Service\Alert;

use MauticPlugin\N8nDispatchBundle\Service\Alert\AlertSettings;
use MauticPlugin\N8nDispatchBundle\Service\Alert\AlertSettingsForm;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\FormBuilderInterface;

#[Group('area:alerts')]
#[Group('risk:FLUXO')]
#[Group('risk:UI')]
class AlertSettingsFormTest extends TestCase
{
    public function testItAddsTheSwitchAndTheSevenNumbersWithTheirLimits(): void
    {
        $added   = [];
        $builder = $this->createMock(FormBuilderInterface::class);
        $builder->method('add')->willReturnCallback(function (string $name, string $type, array $options) use (&$added, $builder) {
            $added[$name] = [$type, $options];

            return $builder;
        });

        AlertSettingsForm::addTo($builder, AlertSettings::fromArray([AlertSettings::KEY_ENABLED => 1, AlertSettings::KEY_INSTANCE_NAME => 'Mautic Vendas', AlertSettings::KEY_BOUNCE_WINDOW => 90, AlertSettings::KEY_FAILING_THRESHOLD => 4]), 'Alertas');

        $this->assertSame(
            [AlertSettings::KEY_ENABLED, AlertSettings::KEY_INSTANCE_NAME, AlertSettings::KEY_WARNING_PERCENT, AlertSettings::KEY_WARNING_MIN, AlertSettings::KEY_BOUNCE_PERCENT, AlertSettings::KEY_BOUNCE_WINDOW, AlertSettings::KEY_BOUNCE_MIN_SENDS, AlertSettings::KEY_FAILING_THRESHOLD, AlertSettings::KEY_FAILING_INTERVAL],
            array_keys($added)
        );
        $switch = $added[AlertSettings::KEY_ENABLED][1];
        $this->assertSame(1, $switch['data']);

        [, $instance] = $added[AlertSettings::KEY_INSTANCE_NAME];
        $this->assertSame('Mautic Vendas', $instance['data']);
        $this->assertFalse($instance['required']);
        $this->assertSame(100, $instance['attr']['maxlength']);
        $this->assertSame(100, $instance['constraints'][0]->max);

        [, $window] = $added[AlertSettings::KEY_BOUNCE_WINDOW];
        $this->assertSame(90, $window['data']);
        $this->assertSame([5, 1440], [$window['attr']['min'], $window['attr']['max']]);
        $this->assertSame(5, $window['constraints'][0]->min);
        $this->assertSame(1440, $window['constraints'][0]->max);
        $this->assertSame([1, 9], [$added[AlertSettings::KEY_WARNING_PERCENT][1]['attr']['min'], $added[AlertSettings::KEY_WARNING_PERCENT][1]['attr']['max']]);
        $this->assertSame([1, 100], [$added[AlertSettings::KEY_BOUNCE_PERCENT][1]['attr']['min'], $added[AlertSettings::KEY_BOUNCE_PERCENT][1]['attr']['max']]);

        [, $threshold] = $added[AlertSettings::KEY_FAILING_THRESHOLD];
        $this->assertSame(4, $threshold['data']);
        $this->assertSame([1, 1000], [$threshold['attr']['min'], $threshold['attr']['max']]);
        [, $interval] = $added[AlertSettings::KEY_FAILING_INTERVAL];
        $this->assertSame(60, $interval['data']);
        $this->assertSame([15, 1440], [$interval['attr']['min'], $interval['attr']['max']]);
    }

    public function testTheSwitchIsOffUntilTheChannelIsTurnedOn(): void
    {
        $data    = null;
        $builder = $this->createMock(FormBuilderInterface::class);
        $builder->method('add')->willReturnCallback(function (string $name, string $type, array $options) use (&$data, $builder) {
            if (AlertSettings::KEY_ENABLED === $name) {
                $data = $options['data'];
            }

            return $builder;
        });

        AlertSettingsForm::addTo($builder, AlertSettings::fromArray([]), 'Alertas');

        $this->assertSame(0, $data);
    }
}
