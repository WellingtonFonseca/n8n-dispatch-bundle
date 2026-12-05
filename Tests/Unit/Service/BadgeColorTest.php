<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Tests\Unit\Service;

use Mautic\CoreBundle\Event\CustomContentEvent;
use MauticPlugin\N8nDispatchBundle\EventListener\BadgeAssetsSubscriber;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('area:appearance')]
#[Group('risk:UI')]
class BadgeColorTest extends TestCase
{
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
