<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Tests\Unit\Controller;

use MauticPlugin\N8nDispatchBundle\Controller\EventLogController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('area:plugin-settings')]
#[Group('risk:CRITICO')]
class EventLogControllerTest extends TestCase
{
    #[DataProvider('cells')]
    public function testACellThatCouldRunAsAFormulaIsDefusedInTheDownloadedFile(string $text, string $expected): void
    {
        // Arrange: $text is a campaign name / provider error that ends in the file

        // Act
        $cell = EventLogController::safeCell($text);

        // Assert
        $this->assertSame($expected, $cell);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function cells(): array
    {
        return [
            'formula'    => ['=HYPERLINK("http://evil","x")', "'=HYPERLINK(\"http://evil\",\"x\")"],
            'plus'       => ['+1+1', "'+1+1"],
            'minus'      => ['-2', "'-2"],
            'at'         => ['@SUM(A1)', "'@SUM(A1)"],
            'tab'        => ["\tcmd", "'\tcmd"],
            'plain text' => ['Sent to Infobip', 'Sent to Infobip'],
            'empty'      => ['', ''],
        ];
    }

    public function testANullCellBecomesEmptyText(): void
    {
        $this->assertSame('', EventLogController::safeCell(null));
    }
}
