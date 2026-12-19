<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Tests\Unit\Controller;

use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use MauticPlugin\N8nDispatchBundle\Controller\DispatchController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The gate of "Exportar" (bulk contact data): the screen permission plus the core contact export permissions, admin bypasses the contact ones.
 */
#[Group('area:dispatch-history')]
#[Group('risk:CRITICO')]
class DispatchExportPermissionTest extends TestCase
{
    /**
     * @param array<string, bool> $granted
     */
    #[DataProvider('users')]
    public function testExportIsAllowedOnlyWhenTheUserHoldsEveryRequiredPermission(array $granted, bool $admin, bool $expected): void
    {
        // Arrange
        $security = $this->createMock(CorePermissions::class);
        $security->method('isAdmin')->willReturn($admin);
        $security->method('isGranted')->willReturnCallback(static fn (string $perm): bool => $granted[$perm] ?? false);
        $controller = (new \ReflectionClass(DispatchController::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($controller, 'security'))->setValue($controller, $security);
        $method = new \ReflectionMethod($controller, 'canExport');

        // Act
        $allowed = $method->invoke($controller);

        // Assert
        $this->assertSame($expected, $allowed);
    }

    /**
     * @return array<string, array{array<string, bool>, bool, bool}>
     */
    public static function users(): array
    {
        $screen = DispatchController::PERMISSION;

        return [
            'screen + export + view all'      => [[$screen => true, 'lead:export:enable' => true, 'lead:leads:viewother' => true], false, true],
            'screen only'                     => [[$screen => true], false, false],
            'screen + export, own contacts'   => [[$screen => true, 'lead:export:enable' => true], false, false],
            'screen + view all, no export'    => [[$screen => true, 'lead:leads:viewother' => true], false, false],
            'export perms but no screen'      => [['lead:export:enable' => true, 'lead:leads:viewother' => true], false, false],
            'admin with the screen'           => [[$screen => true], true, true],
            'admin without the screen right'  => [[], true, false],
        ];
    }
}
