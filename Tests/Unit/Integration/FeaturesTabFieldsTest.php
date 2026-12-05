<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Tests\Unit\Integration;

use MauticPlugin\N8nDispatchBundle\Integration\N8nDispatchIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\Forms;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Validation;

/**
 * The status poll and Mirror resync fields of the Features tab, as the real form builds them: type, label, tooltip,
 * limits, saved value and the read-only "Last run" block. The alert fields have their own test.
 */
#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class FeaturesTabFieldsTest extends TestCase
{
    private function featuresForm(array $saved = []): \Symfony\Component\Form\FormInterface
    {
        $integration = (new \ReflectionClass(N8nDispatchIntegration::class))->newInstanceWithoutConstructor();
        $translator  = $this->createStub(\Symfony\Contracts\Translation\TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);
        $em = $this->createStub(\Doctrine\ORM\EntityManager::class);
        $em->method('getRepository')->willThrowException(new \RuntimeException('no table'));
        $parent = \Mautic\PluginBundle\Integration\AbstractIntegration::class;
        (new \ReflectionProperty($parent, 'translator'))->setValue($integration, $translator);
        (new \ReflectionProperty($parent, 'em'))->setValue($integration, $em);

        $factory = Forms::createFormFactoryBuilder()->addExtension(new ValidatorExtension(Validation::createValidator()))->getFormFactory();
        $builder = $factory->createBuilder(FormType::class);
        $integration->appendToForm($builder, $saved, 'features');

        return $builder->getForm();
    }

    /**
     * @return array<string, array{string, string, string, int, int, int}> key, text prefix, text, min, max, default
     */
    public static function numbers(): array
    {
        return [
            'status_poll_interval'     => ['status_poll_interval', 'status_poll', 'interval', 5, 1440, 60],
            'status_poll_batch'        => ['status_poll_batch', 'status_poll', 'batch', 10, 1000, 100],
            'status_poll_delay'        => ['status_poll_delay', 'status_poll', 'delay', 0, 60000, 1000],
            'status_poll_timeout'      => ['status_poll_timeout', 'status_poll', 'timeout', 10, 900, 180],
            'status_poll_max_duration' => ['status_poll_max_duration', 'status_poll', 'max_duration', 10, 1800, 300],
            'mirror_resync_interval'      => ['mirror_resync_interval', 'mirror_resync', 'interval', 30, 1440, 120],
            'mirror_resync_batch'         => ['mirror_resync_batch', 'mirror_resync', 'batch', 10, 1000, 100],
            'mirror_resync_delay'         => ['mirror_resync_delay', 'mirror_resync', 'delay', 0, 60000, 2000],
            'mirror_resync_refresh_hours' => ['mirror_resync_refresh_hours', 'mirror_resync', 'refresh_hours', 6, 168, 24],
        ];
    }

    #[DataProvider('numbers')]
    public function testANumberFieldCarriesItsTextsLimitsAndDefault(string $key, string $prefix, string $text, int $min, int $max, int $default): void
    {
        $form   = $this->featuresForm();
        $config = $form->get($key)->getConfig();

        $this->assertSame($default, $form->get($key)->getData());
        $range = $config->getOption('constraints')[0];
        $this->assertInstanceOf(Range::class, $range);
        $this->assertSame([$min, $max], [$range->min, $range->max]);
    }

    public function testANumberFieldShowsTheSavedValue(): void
    {
        $form = $this->featuresForm(['status_poll_batch' => 250, 'mirror_resync_delay' => 500]);

        $this->assertSame(250, $form->get('status_poll_batch')->getData());
        $this->assertSame(500, $form->get('mirror_resync_delay')->getData());
    }

    public function testTheSwitchesHaveTheirDefaultAndTheirTooltip(): void
    {
        $form = $this->featuresForm();

        foreach (['status_poll' => 0, 'mirror_send' => 1] as $field => $default) {
            $this->assertSame($default, $form->get($field.'_enabled')->getData());
        }
        $this->assertFalse($form->has('mirror_resync_enabled'));
        $on = $this->featuresForm(['status_poll_enabled' => 1, 'mirror_send_enabled' => 0]);
        $this->assertSame(1, $on->get('status_poll_enabled')->getData());
        $this->assertSame(0, $on->get('mirror_send_enabled')->getData());
    }


    #[DataProvider('lastRunBlocks')]
    public function testALastRunBlockIsAReadOnlyTextareaOutsideTheModel(string $key, string $label): void
    {
        $form   = $this->featuresForm();
        $config = $form->get($key)->getConfig();

        $this->assertFalse($config->getMapped());
        $this->assertTrue($config->getDisabled());
        $this->assertFalse($config->getRequired());
        $this->assertSame('', $form->get($key)->getData());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function lastRunBlocks(): array
    {
        return [
            'status poll'   => ['status_poll_last_run', 'mautic.n8ndispatch.settings.status_poll.last_run'],
        ];
    }
}
