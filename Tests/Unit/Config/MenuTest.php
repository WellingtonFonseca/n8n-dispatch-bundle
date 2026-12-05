<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Tests\Unit\Config;

use MauticPlugin\N8nDispatchBundle\Controller\DispatchController;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The plugin's own entry in Mautic's main menu (not under Channels), with the
 * Dispatches, SMS template and HSM template pages as its submenu. The Email page
 * of core joins it through EmailMenuSubscriber.
 */
#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
#[Group('risk:INFRA')]
class MenuTest extends TestCase
{
    private array $config;

    protected function setUp(): void
    {
        $this->config = require __DIR__.'/../../../Config/config.php';
    }

    public function testDispatchesIsASubmenuOfTheRootAndPointsToARealRoute(): void
    {
        $item = $this->config['menu']['main']['mautic.n8ndispatch.dispatch.menu.index'] ?? null;

        $this->assertNotNull($item);
        $this->assertSame('mautic.n8ndispatch.menu.root', $item['parent']);
        $this->assertArrayHasKey($item['route'], $this->config['routes']['main']);
    }

    public function testTheTemplateScreensAreSubmenusOfTheRoot(): void
    {
        $main = $this->config['menu']['main'];

        $this->assertSame('mautic.n8ndispatch.menu.root', $main['mautic.n8ndispatch.smstemplate.menu.index']['parent']);
        $this->assertSame('mautic.n8ndispatch.menu.root', $main['mautic.n8ndispatch.hsmtemplate.menu.index']['parent']);
        $this->assertArrayHasKey($main['mautic.n8ndispatch.smstemplate.menu.index']['route'], $this->config['routes']['main']);
        $this->assertArrayHasKey($main['mautic.n8ndispatch.hsmtemplate.menu.index']['route'], $this->config['routes']['main']);
    }

    public function testTheMenuAsksForTheSamePermissionAsTheScreen(): void
    {
        $main = $this->config['menu']['main'];

        $this->assertSame('campaign:campaigns:full', DispatchController::PERMISSION);
        $this->assertSame(DispatchController::PERMISSION, $main['mautic.n8ndispatch.dispatch.menu.index']['access']);
        $this->assertSame('sms:smses:viewown', $main['mautic.n8ndispatch.smstemplate.menu.index']['access']);
        $this->assertSame('sms:smses:viewown', $main['mautic.n8ndispatch.hsmtemplate.menu.index']['access']);
    }

    public function testTheRootIsShownToAnyUserWhoCanOpenOneOfItsSubmenus(): void
    {
        $main   = $this->config['menu']['main'];
        $access = $main['mautic.n8ndispatch.menu.root']['access'];

        // core drops a submenu whose parent is hidden and shows it at the top of the menu instead
        $this->assertIsArray($access);
        foreach ([DispatchController::PERMISSION, 'sms:smses:viewown', 'email:emails:viewown', 'email:emails:viewother'] as $permission) {
            $this->assertContains($permission, $access);
        }
    }
}
