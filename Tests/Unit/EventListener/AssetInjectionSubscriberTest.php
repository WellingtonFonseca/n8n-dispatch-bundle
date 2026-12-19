<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Tests\Unit\EventListener;

use Mautic\CoreBundle\Event\CustomContentEvent;
use MauticPlugin\N8nDispatchBundle\EventListener\AssetInjectionSubscriber;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('area:appearance')]
#[Group('area:plugin-settings')]
#[Group('risk:INFRA')]
#[Group('risk:UI')]
#[Group('risk:FLUXO')]
class AssetInjectionSubscriberTest extends TestCase
{
    public function testIgnoresContextsOtherThanPageHeaderLeft(): void
    {
        $subscriber = new AssetInjectionSubscriber();
        $event      = new CustomContentEvent('some.view', 'some.other.context');

        $subscriber->injectViewCustomContent($event);

        $this->assertSame([], $event->getContent());
    }

    public function testInjectsEveryAssetOnceInTheOrderTheScriptsDependOn(): void
    {
        $event = new CustomContentEvent('some.view', 'page.header.left');

        (new AssetInjectionSubscriber())->injectViewCustomContent($event);

        $scripts = ['n8ndispatch-shared', 'email-tab-variables', 'email-provider-field', 'email-list-provider', 'email-sender-alert', 'campaign-sms-dispatch', 'campaign-hsm-dispatch', 'campaign-timeline-scheduled', 'campaign-preview-icons', 'status-poll-check-now', 'plugin-about-tab', 'plugin-changelog-tab', 'plugin-alerts-tab', 'plugin-mirror-tab', 'plugin-log-tab', 'dispatch-export', 'dispatch-resend', 'template-modal-middle-click', 'template-status-toggle'];
        $expected = '';
        foreach ($scripts as $name) {
            $expected .= '<script src="/plugins/N8nDispatchBundle/Assets/js/'.$name.'.js?v='.filemtime(__DIR__.'/../../../Assets/js/'.$name.'.js').'"></script>';
        }
        $expected .= '<link rel="stylesheet" href="/plugins/N8nDispatchBundle/Assets/css/n8ndispatch.css?v='.filemtime(__DIR__.'/../../../Assets/css/n8ndispatch.css').'">';

        $this->assertSame($expected, implode('', $event->getContent()));
    }

    public function testItListensToTheInjectionEvent(): void
    {
        $this->assertSame([\Mautic\CoreBundle\CoreEvents::VIEW_INJECT_CUSTOM_CONTENT => 'injectViewCustomContent'], AssetInjectionSubscriber::getSubscribedEvents());
    }
}
