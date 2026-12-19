<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Tests\Unit\Service;

use MauticPlugin\N8nDispatchBundle\Service\DispatchExporter;
use MauticPlugin\N8nDispatchBundle\Service\StatusTracker;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('area:dispatch-history')]
#[Group('risk:FLUXO')]
#[Group('risk:CRITICO')]
class DispatchExporterTest extends TestCase
{
    /** @var StatusTracker&\PHPUnit\Framework\MockObject\MockObject */
    private StatusTracker $tracker;

    private DispatchExporter $exporter;

    protected function setUp(): void
    {
        $this->tracker    = $this->createMock(StatusTracker::class);
        $translator       = $this->createMock(\Mautic\CoreBundle\Translation\Translator::class);
        $translator->method('trans')->willReturnCallback(static fn (string $key, array $p = []): string => $key.($p ? '|'.implode(',', $p) : ''));
        $translator->method('getLocale')->willReturn('en_US');
        $this->exporter = new DispatchExporter($this->tracker, $translator);
    }

    /**
     * @param array<string, mixed> $over
     *
     * @return array<string, mixed>
     */
    private function item(array $over = []): array
    {
        return $over + [
            'dispatchedAt' => new \DateTimeImmutable('2026-12-01 10:30:00', new \DateTimeZone('UTC')),
            'mauticState'  => null, 'providerState' => null, 'stepStatus' => 'production', 'channel' => 'sms',
            'campaignName' => 'Camp', 'templateName' => 'Tpl', 'failed' => false, 'metadata' => [], 'contactId' => 7,
            'contact'      => ['email' => 'a@b.c', 'phone' => '+5511999'],
        ];
    }

    public function testHeaderListsTheTableColumnsThenTheChosenContactFieldLabels(): void
    {
        // Arrange
        $labels = ['email' => 'Email', 'enro_academic_record' => 'Matrícula'];

        // Act
        $header = $this->exporter->header($labels);

        // Assert
        $this->assertCount(8 + 2, $header);
        $this->assertSame(['Email', 'Matrícula'], array_slice($header, 8));
    }

    public function testRowCarriesTheChosenContactFieldsInOrderAndBlankForMissingOnes(): void
    {
        // Arrange
        $item = $this->item();

        // Act
        $row = $this->exporter->present($item, ['phone', 'nope', 'email'], new \DateTimeZone('UTC'));

        // Assert
        $this->assertSame(["'+5511999", '', 'a@b.c'], array_slice($row, 8));
        $this->assertSame('7', $row[7]);
        $this->assertSame('Camp', $row[4]);
    }

    public function testFailedDispatchExportsItsRecordedReasonInTheErrorColumn(): void
    {
        // Arrange
        $item = $this->item(['failed' => true, 'metadata' => ['reason' => ' No credit ']]);

        // Act
        $row = $this->exporter->present($item, [], new \DateTimeZone('UTC'));

        // Assert
        $this->assertSame('No credit', $row[6]);
    }

    public function testSuccessfulDispatchHasNoErrorText(): void
    {
        // Arrange
        $item = $this->item(['metadata' => ['reason' => 'old']]);

        // Act
        $row = $this->exporter->present($item, [], new \DateTimeZone('UTC'));

        // Assert
        $this->assertSame('', $row[6]);
    }

    public function testErrorCallbackMessageIsAddedAfterTheReason(): void
    {
        // Arrange
        $this->tracker->method('viewForMetadata')->willReturn([
            ['refType' => 'logSendHsmId', 'outcome' => 'error', 'message' => 'ignored'],
            ['refType' => 'messageId', 'outcome' => 'error', 'message' => 'Rejected by carrier'],
            ['refType' => 'other', 'outcome' => 'delivered', 'message' => 'fine'],
        ]);
        $item = $this->item(['failed' => true, 'metadata' => ['reason' => 'Gateway down']]);

        // Act
        $row = $this->exporter->present($item, [], new \DateTimeZone('UTC'));

        // Assert
        $this->assertSame('Gateway down | Rejected by carrier', $row[6]);
    }

    public function testCsvRowDefusesFormulaCellsButExcelRowKeepsTheTypedText(): void
    {
        // Arrange
        $item = $this->item(['contact' => ['phone' => '+5511999', 'name' => '=HYPERLINK("x")']]);
        $zone = new \DateTimeZone('UTC');

        // Act
        $csv  = $this->exporter->present($item, ['phone', 'name'], $zone);
        $xlsx = $this->exporter->present($item, ['phone', 'name'], $zone, true);

        // Assert
        $this->assertSame(["'+5511999", "'=HYPERLINK(\"x\")"], array_slice($csv, 8));
        $this->assertSame(['+5511999', '=HYPERLINK("x")'], array_slice($xlsx, 8));
    }

    public function testTruncatedNoteFillsTheRowWidthWithTheLimitInTheFirstCell(): void
    {
        // Arrange
        $cap = 5000;

        // Act
        $row = $this->exporter->truncatedNote($cap, 10);

        // Assert
        $this->assertCount(10, $row);
        $this->assertSame('mautic.n8ndispatch.dispatch.export.truncated|5000', $row[0]);
        $this->assertSame('', $row[9]);
    }

    public function testXlsxIsAValidWorkbookWhoseFormulaLookingCellStaysText(): void
    {
        // Arrange
        $header = ['A', 'B'];
        $rows   = [['=1+1', '+55 11']];

        // Act
        $content = $this->exporter->xlsx($header, $rows);

        // Assert
        $path = (string) tempnam(sys_get_temp_dir(), 'dxt');
        file_put_contents($path, $content);

        try {
            $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($path)->getActiveSheet();
            $this->assertSame('A', $sheet->getCell('A1')->getValue());
            $this->assertSame('=1+1', $sheet->getCell('A2')->getValue());
            $this->assertSame(\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING, $sheet->getCell('A2')->getDataType());
            $this->assertSame('+55 11', $sheet->getCell('B2')->getValue());
        } finally {
            @unlink($path);
        }
    }

    public function testLimitsMatchTheEventLogExport(): void
    {
        $this->assertSame(50000, DispatchExporter::CSV_MAX_ROWS);
        $this->assertSame(5000, DispatchExporter::XLSX_MAX_ROWS);
    }
}
