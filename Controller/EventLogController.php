<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Controller;

use Mautic\CoreBundle\Controller\CommonController;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use MauticPlugin\N8nDispatchBundle\Entity\EventLogEntry;
use MauticPlugin\N8nDispatchBundle\Entity\EventLogEntryRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Backs the "Log" tab of the plugin settings: the rows (JSON, for the tab's filter) and the same rows as a text file to download.
 * Same permission as the settings screen itself. Dates typed in the filter are in the system time zone; the table keeps UTC.
 */
class EventLogController extends CommonController
{
    public const PERMISSION = 'plugin:plugins:manage';

    public function rowsAction(Request $request, EventLogEntryRepository $entries, CoreParametersHelper $params): Response
    {
        if (!$this->security->isGranted(self::PERMISSION)) {
            return new JsonResponse(['error' => 'forbidden'], Response::HTTP_FORBIDDEN);
        }

        $zone = $this->zone($params);

        try {
            $rows = $entries->filtered($this->filter($request, $zone), 500);
        } catch (\Throwable) {
            return new JsonResponse(['error' => 'unreadable'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return new JsonResponse(['rows' => array_map(fn (array $row): array => $this->present($row, $zone), array_reverse($rows))]);
    }

    public function downloadAction(Request $request, EventLogEntryRepository $entries, CoreParametersHelper $params): Response
    {
        if (!$this->security->isGranted(self::PERMISSION)) {
            return $this->accessDenied();
        }

        $zone = $this->zone($params);
        $rows = $entries->filtered($this->filter($request, $zone));

        $lines = [
            '# N8N Dispatch log, oldest first, times in '.$zone->getName(),
            '# generated '.(new \DateTimeImmutable('now', $zone))->format('Y-m-d H:i:s'),
            '# filter: '.($this->filterText($request) ?: 'none'),
            '# rows: '.count($rows).(count($rows) >= EventLogEntryRepository::MAX_ROWS ? ' (limit reached: the newest ones; narrow the filter)' : ''),
        ];

        foreach ($rows as $row) {
            $row     = $this->present($row, $zone);
            $lines[] = sprintf(
                '%s [%s] %s | %s | contact=%s dispatch=%s%s',
                $row['date'],
                $row['level'],
                $row['source'],
                $row['step'],
                $row['contact'] ?? '-',
                $row['dispatch'] ?? '-',
                null === $row['message'] || '' === $row['message'] ? '' : ' | '.str_replace(["\r", "\n"], ' ', $row['message'])
            );
        }

        $response = new Response(implode("\n", $lines)."\n");
        $response->headers->set('Content-Type', 'text/plain; charset=UTF-8');
        $response->headers->set('Content-Disposition', 'attachment; filename="n8n-dispatch-log-'.(new \DateTimeImmutable())->format('Ymd-His').'.txt"');

        return $response;
    }

    private function zone(CoreParametersHelper $params): \DateTimeZone
    {
        try {
            return new \DateTimeZone((string) ($params->get('default_timezone') ?: 'UTC'));
        } catch (\Throwable) {
            return new \DateTimeZone('UTC');
        }
    }

    /**
     * @return array{contact: int|null, dispatch: int|null, from: \DateTimeImmutable|null, to: \DateTimeImmutable|null}
     */
    private function filter(Request $request, \DateTimeZone $zone): array
    {
        $contact  = (int) $request->query->get('contact', 0);
        $dispatch = (int) $request->query->get('dispatch', 0);

        return [
            'contact'  => $contact > 0 ? $contact : null,
            'dispatch' => $dispatch > 0 ? $dispatch : null,
            'from'     => $this->moment((string) $request->query->get('from', ''), $zone),
            'to'       => $this->moment((string) $request->query->get('to', ''), $zone),
        ];
    }

    /** A "YYYY-MM-DDTHH:MM" of the filter, in the system time zone, as UTC. */
    private function moment(string $value, \DateTimeZone $zone): ?\DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', trim($value), $zone);

        return false === $date ? null : $date->setTimezone(new \DateTimeZone('UTC'));
    }

    private function filterText(Request $request): string
    {
        $parts = [];

        foreach (['contact', 'dispatch', 'from', 'to'] as $key) {
            $value = trim((string) $request->query->get($key, ''));

            if ('' !== $value) {
                $parts[] = $key.'='.$value;
            }
        }

        return implode(' ', $parts);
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
