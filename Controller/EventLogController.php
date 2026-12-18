<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Controller;

use Mautic\CoreBundle\Controller\CommonController;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use MauticPlugin\N8nDispatchBundle\Entity\EventLogEntry;
use MauticPlugin\N8nDispatchBundle\Entity\EventLogEntryRepository;
use MauticPlugin\N8nDispatchBundle\Resolver\LocaleConventions;
use MauticPlugin\N8nDispatchBundle\Service\DispatchFilters;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\StringValueBinder;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Backs the "Log" tab of the plugin settings: the rows of the step-by-step log as a CSV or an Excel file, oldest first.
 * Same permission as the settings screen itself. The period is whole days typed in the system language's date format, in
 * the system time zone; the table keeps UTC. No period = everything kept (30 days).
 */
class EventLogController extends CommonController
{
    public const PERMISSION = 'plugin:plugins:manage';

    private const HEADER = ['date', 'level', 'source', 'step', 'contact', 'dispatch', 'message'];

    public function downloadAction(Request $request, EventLogEntryRepository $entries, CoreParametersHelper $params, TranslatorInterface $translator): Response
    {
        if (!$this->security->isGranted(self::PERMISSION)) {
            return $this->accessDenied();
        }

        try {
            $zone = new \DateTimeZone((string) ($params->get('default_timezone') ?: 'UTC'));
        } catch (\Throwable) {
            $zone = new \DateTimeZone('UTC');
        }

        $dateFormat = LocaleConventions::dateFormat($translator->getLocale(), 'date');
        $period     = DispatchFilters::fromQuery($request->query->all(), $zone, $dateFormat);

        foreach (['from', 'to'] as $key) {
            $typed = $request->query->get($key);

            if (is_string($typed) && '' !== trim($typed) && null === $period->{$key}) {
                return new Response($translator->trans('mautic.n8ndispatch.settings.event_log.bad_date', ['%format%' => $dateFormat]), Response::HTTP_BAD_REQUEST, ['Content-Type' => 'text/plain; charset=UTF-8']);
            }
        }

        $name   = 'n8n-dispatch-log-'.(new \DateTimeImmutable('now', $zone))->format('Ymd-His');
        $filter = ['from' => $period->from, 'to' => $period->to];

        if ('xlsx' === $request->query->get('format')) {
            $cap       = EventLogEntryRepository::XLSX_MAX_ROWS;
            $found     = $entries->filtered($filter, $cap + 1);
            $truncated = count($found) > $cap;
            $rows      = array_map(fn (array $row): array => $this->present($row, $zone), $truncated ? array_slice($found, 1) : $found);

            if ($truncated) {
                array_unshift($rows, $this->truncatedRow($cap));
            }

            return $this->excel($rows, $name);
        }

        return $this->csv($entries, $filter, $zone, $name);
    }

    /**
     * Streamed: the rows are read in chunks and written to the output as they come, so a busy instance never holds the file in memory.
     *
     * @param array{from: \DateTimeImmutable|null, to: \DateTimeImmutable|null} $filter
     */
    private function csv(EventLogEntryRepository $entries, array $filter, \DateTimeZone $zone, string $name): Response
    {
        $cap    = EventLogEntryRepository::MAX_ROWS;
        $window = $entries->window($filter, $cap);

        $response = new StreamedResponse(function () use ($entries, $filter, $window, $zone, $cap): void {
            $out = fopen('php://output', 'w');

            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM: Excel reads the accents right
            fputcsv($out, self::HEADER);

            if ($window['truncated']) {
                fputcsv($out, array_map(static fn ($value): string => self::safeCell($value), $this->truncatedRow($cap)));
            }

            foreach ($entries->stream($filter, $window['start'], $cap) as $row) {
                fputcsv($out, array_map(static fn ($value): string => self::safeCell($value), $this->present($row, $zone)));
            }

            fclose($out);
        });

        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', 'attachment; filename="'.$name.'.csv"');

        return $response;
    }

    /**
     * @return array{date: string, level: string, source: string, step: string, contact: null, dispatch: null, message: string}
     */
    private function truncatedRow(int $cap): array
    {
        return ['date' => '', 'level' => 'info', 'source' => 'log', 'step' => 'truncated', 'contact' => null, 'dispatch' => null, 'message' => sprintf('Only the newest %d rows are included; older rows of this period were left out. Narrow the period to see them.', $cap)];
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function excel(array $rows, string $name): Response
    {
        $spreadsheet = new Spreadsheet();
        $sheet       = $spreadsheet->getActiveSheet();
        $sheet->setTitle('log');
        $data        = array_merge([self::HEADER], array_map(static fn (array $row): array => array_map(static fn ($value) => is_string($value) ? self::safeCell($value) : $value, array_values($row)), $rows));
        $binder      = Cell::getValueBinder();
        Cell::setValueBinder(new StringValueBinder()); // a string starting with '=' stays text, never a formula

        try {
            $sheet->fromArray($data, null, 'A1', true);
        } finally {
            Cell::setValueBinder($binder);
        }

        $sheet->getStyle('A1:G1')->getFont()->setBold(true);

        foreach (['A' => 20, 'B' => 8, 'C' => 10, 'D' => 50, 'E' => 10, 'F' => 10, 'G' => 100] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }

        $path = (string) tempnam(sys_get_temp_dir(), 'n8nlog');
        (new Xlsx($spreadsheet))->save($path);
        $content = (string) file_get_contents($path);
        @unlink($path);

        return $this->attachment($content, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $name.'.xlsx');
    }

    /**
     * Spreadsheet formula injection guard: text that starts with = + - @ tab or CR/LF gets a leading quote.
     *
     * @param mixed $value
     */
    public static function safeCell($value): string
    {
        $text = (string) ($value ?? '');

        return '' !== $text && 1 === preg_match('/^[=+\-@\t\r\n]/', $text) ? "'".$text : $text;
    }

    private function attachment(string $content, string $type, string $filename): Response
    {
        $response = new Response($content);
        $response->headers->set('Content-Type', $type);
        $response->headers->set('Content-Disposition', 'attachment; filename="'.$filename.'"');

        return $response;
    }

    /**
     * @param array{id: int|string, created_at: string, source: string, step: string, level: string, contact_id: int|string|null, dispatch_id: int|string|null, message: string|null} $row
     *
     * @return array{date: string, level: string, source: string, step: string, contact: int|null, dispatch: int|null, message: string|null}
     */
    private function present(array $row, \DateTimeZone $zone): array
    {
        $date = (new \DateTimeImmutable($row['created_at'], new \DateTimeZone('UTC')))->setTimezone($zone);

        return [
            'date'     => $date->format('Y-m-d H:i:s'),
            'level'    => EventLogEntry::LEVEL_ERROR === $row['level'] ? 'error' : 'info',
            'source'   => $row['source'],
            'step'     => $row['step'],
            'contact'  => null === $row['contact_id'] ? null : (int) $row['contact_id'],
            'dispatch' => null === $row['dispatch_id'] ? null : (int) $row['dispatch_id'],
            'message'  => $row['message'],
        ];
    }
}
