<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Tests\Unit\Service;

use Mautic\CoreBundle\Event\CustomContentEvent;
use MauticPlugin\N8nDispatchBundle\EventListener\BadgeAssetsSubscriber;
use MauticPlugin\N8nDispatchBundle\Service\BadgeColor;
use MauticPlugin\N8nDispatchBundle\Twig\BadgeColorExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('area:appearance')]
#[Group('risk:UI')]
class BadgeColorTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function meanings(): iterable
    {
        yield 'production is green' => ['production', 'green'];
        yield 'failed is red' => ['failed', 'red'];
        yield 'paused is orange' => ['paused', 'orange'];
        yield 'translation is blue' => ['translation', 'blue'];
        yield 'test is purple' => ['test', 'purple'];
        yield 'draft is cool-gray' => ['draft', 'cool-gray'];
        yield 'unknown falls back to gray' => ['no-such-meaning', 'gray'];
    }

    #[DataProvider('meanings')]
    public function testMeaningMapsToColor(string $meaning, string $color): void
    {
        $this->assertSame($color, BadgeColor::of($meaning));
        $this->assertSame('badge-'.$color, BadgeColor::cssClass($meaning));
    }

    public function testTwigFilterBadgeColorReturnsTheCssClass(): void
    {
        $filters = (new BadgeColorExtension())->getFilters();

        $this->assertCount(1, $filters);
        $this->assertSame('badge_color', $filters[0]->getName());
        $this->assertSame('badge-green', ($filters[0]->getCallable())('success'));
    }

    public function testEveryColorOfTheMapHasItsCssClass(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 3).'/Assets/css/badges.css');
        $ref = new \ReflectionClassConstant(BadgeColor::class, 'MAP');

        foreach (array_keys($ref->getValue()) as $color) {
            $this->assertStringContainsString('.badge-'.$color, $css, "badges.css has no .badge-$color");
        }
    }

    public function testSubscriberInjectsAssetsOnlyOnPageHeaderLeft(): void
    {
        $subscriber = new BadgeAssetsSubscriber();

        $other = new CustomContentEvent('some.view', 'some.other.context');
        $subscriber->injectViewCustomContent($other);
        $this->assertSame([], $other->getContent());

        $header = new CustomContentEvent('some.view', 'page.header.left');
        $subscriber->injectViewCustomContent($header);
        $html = implode('', $header->getContent());
        $this->assertStringContainsString('/plugins/N8nDispatchBundle/Assets/css/badges.css?v=', $html);
        $this->assertStringContainsString('/plugins/N8nDispatchBundle/Assets/js/badge-color.js?v=', $html);
    }
}
