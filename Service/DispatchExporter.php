<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Service;

use Mautic\CoreBundle\Helper\DateTimeHelper;
use MauticPlugin\N8nDispatchBundle\Controller\EventLogController;
use MauticPlugin\N8nDispatchBundle\Resolver\LocaleConventions;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\StringValueBinder;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The file of the Dispatches screen's "Exportar": one row per contact dispatch, the columns of the table, the error text, then
 * the contact fields. Limits and cell guard are the Log export's (EventLogController).
 */
class DispatchExporter
{
    public const CSV_MAX_ROWS  = 50000;
    public const XLSX_MAX_ROWS = 5000;


    public function __construct(
        private StatusTracker $tracker,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @param array<string, string> $labels alias => label of the contact fields in the file
     *
     * @return list<string>
     */
    public function header(array $labels): array
    {
        $t = fn (string $key): string => $this->translator->trans('mautic.n8ndispatch.dispatch.column.'.$key);

        return array_merge(
            [$t('date'), $t('callback'), $t('step_status'), $t('type'), $t('campaign'), $t('template'), $t('error'), $t('contact_id'), $t('name'), $t('email')],
            array_values($labels),
        );
    }

    /**
     * @param array<string, mixed> $item   a DispatchListReader row with 'contact' (alias => value)
     * @param list<string>         $aliases
     *
     * @return list<string>
     */
    public function present(array $item, array $aliases, \DateTimeZone $zone, bool $xlsx = false): array
    {
        $callbacks = null === $item['mauticState'] ? array_values(array_filter($this->tracker->viewForMetadata($item['metadata']), static fn (array $c): bool => 'logSendHsmId' !== $c['refType'])) : [];

        $row = [
            $this->date($item['dispatchedAt'], $zone),
            $this->callbackText($item, $callbacks),
            $item['stepStatus'] ? $this->translator->trans('mautic.n8ndispatch.campaign.event.status.'.$item['stepStatus']) : '',
            $this->translator->trans('mautic.n8ndispatch.dispatch.filter.channel.'.$item['channel']),
            $item['campaignName'],
            $item['templateName'],
            $this->errorText($item, $callbacks),
            (string) $item['contactId'],
            $item['contactName'],
            $item['contactEmail'],
        ];

        foreach ($aliases as $alias) {
            $row[] = (string) ($item['contact'][$alias] ?? '');
        }

        // XLSX stores every cell as text (StringValueBinder): no guard, so '+55...' stays as typed. CSV keeps it.
        return $xlsx ? $row : array_map(static fn ($value): string => EventLogController::safeCell($value), $row);
    }

    /** The note that closes a cut file (newest rows are kept). */
    public function truncatedNote(int $cap, int $columns): array
    {
        $row    = array_fill(0, $columns, '');
        $row[0] = $this->translator->trans('mautic.n8ndispatch.dispatch.export.truncated', ['%limit%' => $cap]);

        return $row;
    }

    /**
     * @param list<string>       $header
     * @param list<list<string>> $rows
     */
    public function xlsx(array $header, array $rows): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet       = $spreadsheet->getActiveSheet();
        $sheet->setTitle('dispatches');
        $binder = Cell::getValueBinder();
        Cell::setValueBinder(new StringValueBinder()); // a string starting with '=' stays text, never a formula

        try {
            $sheet->fromArray(array_merge([$header], $rows), null, 'A1', true);
        } finally {
            Cell::setValueBinder($binder);
        }

        $last = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count($header));
        $sheet->getStyle('A1:'.$last.'1')->getFont()->setBold(true);
        foreach (range(1, count($header)) as $index) {
            $sheet->getColumnDimensionByColumn($index)->setAutoSize(true);
        }

        $path = (string) tempnam(sys_get_temp_dir(), 'n8ndsp');
        (new Xlsx($spreadsheet))->save($path);
        $content = (string) file_get_contents($path);
        @unlink($path);

        return $content;
    }

    private function date(?\DateTimeImmutable $date, \DateTimeZone $zone): string
    {
        if (null === $date) {
            return '';
        }

        $utc = $date->setTimezone(new \DateTimeZone('UTC'));

        return (new DateTimeHelper($utc->format('Y-m-d H:i:s'), 'Y-m-d H:i:s', 'UTC'))
            ->toLocalString(LocaleConventions::dateFormat($this->translator->getLocale(), 'datetime_minutes'));
    }

    /**
     * Same text as the callback badges of the table.
     *
     * @param array<string, mixed>       $item
     * @param list<array<string, mixed>> $callbacks
     */
    private function callbackText(array $item, array $callbacks): string
    {
        if (null !== $item['mauticState']) {
            return $this->translator->trans('mautic.n8ndispatch.timeline.mautic.state.'.$item['mauticState']);
        }

        if (null !== $item['providerState']) {
            return $this->translator->trans('mautic.n8ndispatch.timeline.status.'.('sent' === $item['providerState'] ? 'success' : 'failed'));
        }

        if ([] !== $callbacks) {
            return implode(' / ', array_map(fn (array $c): string => $this->translator->trans('mautic.n8ndispatch.timeline.callback.outcome.'.$c['outcome']), $callbacks));
        }

        return $item['failed'] ? $this->translator->trans('mautic.n8ndispatch.timeline.status.failed') : '';
    }

    /**
     * Why it failed: the reason the dispatch recorded, else what n8n's callbacks said when they ended in error. Empty when nothing failed.
     *
     * @param array<string, mixed>       $item
     * @param list<array<string, mixed>> $callbacks
     */
    private function errorText(array $item, array $callbacks): string
    {
        $parts = [];

        if ($item['failed'] && is_scalar($item['metadata']['reason'] ?? null) && '' !== trim((string) $item['metadata']['reason'])) {
            $parts[] = trim((string) $item['metadata']['reason']);
        }

        foreach ($callbacks as $callback) {
            $message = $callback['message'] ?? null;

            if ('error' === $callback['outcome'] && is_string($message) && '' !== trim($message)) {
                $parts[] = trim($message);
            }
        }

        return implode(' | ', array_unique($parts));
    }
}
