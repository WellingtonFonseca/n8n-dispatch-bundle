<?php

declare(strict_types=1);

namespace MauticPlugin\N8nDispatchBundle\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CoreBundle\Controller\CommonController;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use MauticPlugin\N8nDispatchBundle\Resolver\LocaleConventions;
use MauticPlugin\N8nDispatchBundle\Service\DispatchExporter;
use MauticPlugin\N8nDispatchBundle\Service\DispatchFilters;
use MauticPlugin\N8nDispatchBundle\Service\DispatchListReader;
use MauticPlugin\N8nDispatchBundle\Service\ResendVariables;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * N8N Dispatch (main menu) > Disparos: the table of dispatches the three n8n
 * campaign actions made. Page size follows core's own convention, the
 * 'mautic.<sessionVar>.limit' session key the pagination helper's limit
 * selector writes.
 */
class DispatchController extends CommonController
{
    /** Campaigns > Full: who sees the screen, its details and may resend (the menu in Config/config.php asks for the same). */
    public const PERMISSION = 'campaign:campaigns:full';

    private const SESSION_VAR   = 'n8ndispatch.dispatch';
    private const DEFAULT_LIMIT = 30;

    /**
     * Single gate for the export: used by exportAction and by the list (button hidden when it would be denied).
     */
    private function canExport(): bool
    {
        return $this->security->isGranted(self::PERMISSION)
            && ($this->security->isAdmin() || ($this->security->isGranted('lead:export:enable', 'MATCH_ONE') && $this->security->isGranted('lead:leads:viewother')));
    }

    public function indexAction(Request $request, DispatchListReader $reader, CoreParametersHelper $params, TranslatorInterface $translator, int $page = 1): Response
    {
        if (!$this->security->isGranted(self::PERMISSION)) {
            return $this->accessDenied();
        }

        // The pagination helper's limit selector sends ?name=<sessionVar>&limit=N; this is what stores it in the session.
        $this->setListFilters(self::SESSION_VAR);

        $session  = $request->getSession();
        $limit    = (int) $session->get('mautic.'.self::SESSION_VAR.'.limit', self::DEFAULT_LIMIT);
        $limit    = $limit > 0 ? $limit : self::DEFAULT_LIMIT;
        $timeZone = new \DateTimeZone((string) ($params->get('default_timezone') ?: 'UTC'));
        // Dates are typed in the system language's format (dd/mm/yyyy in pt_BR), like the rest of the screen.
        $dateFormat = LocaleConventions::dateFormat($translator->getLocale(), 'date');
        $filters    = DispatchFilters::fromQuery($request->query->all(), $timeZone, $dateFormat);
        $query      = $filters->toQuery($timeZone, $dateFormat);

        $result = $reader->search($filters, $page, $limit);

        // A page past the end (rows gone, the filters or the limit changed) goes back to the last one.
        $last = (int) ceil($result['total'] / $limit) ?: 1;
        if ($page > $last) {
            $page   = $last;
            $result = $reader->search($filters, $page, $limit);
        }

        return $this->delegateView([
            'viewParameters' => [
                'items'       => $result['items'],
                'totalItems'  => $result['total'],
                'capped'      => $result['capped'],
                'scanLimit'   => DispatchListReader::STATUS_SCAN_LIMIT,
                'page'        => max(1, $page),
                'limit'       => $limit,
                'tmpl'        => $request->get('tmpl', 'index'),
                'filters'     => $query,
                'dateFormat'  => $dateFormat,
                'hasFilters'  => !$filters->isEmpty(),
                'queryString' => [] === $query ? '' : '&'.http_build_query($query),
                'options'     => $reader->filterOptions(),
                'contactFields' => $reader->contactFields(),
                'statuses'    => DispatchFilters::STATUSES,
                'canExport'   => $this->canExport(),
            ],
            'contentTemplate' => '@N8nDispatch/Dispatch/list.html.twig',
            'passthroughVars' => [
                'activeLink'    => '#mautic_n8ndispatch.dispatch_index',
                'mauticContent' => 'n8ndispatch.dispatch',
                'route'         => $this->generateUrl('mautic_n8ndispatch.dispatch_index', ['page' => max(1, $page)] + $query),
            ],
        ]);
    }

    /**
     * "Exportar": the rows the filters of the screen match (all pages) as CSV or Excel, with the contact fields picked (?fields=a,b).
     * Screen permission plus the core contact export permissions.
     */
    public function exportAction(Request $request, DispatchListReader $reader, DispatchExporter $exporter, CoreParametersHelper $params, TranslatorInterface $translator): Response
    {
        // Bulk PII: same gate as the core contact export (lead:export:enable + view of all contacts), besides the screen permission.
        if (!$this->canExport()) {
            return $this->accessDenied();
        }

        try {
            $zone = new \DateTimeZone((string) ($params->get('default_timezone') ?: 'UTC'));
        } catch (\Throwable) {
            $zone = new \DateTimeZone('UTC');
        }

        $filters = DispatchFilters::fromQuery($request->query->all(), $zone, LocaleConventions::dateFormat($translator->getLocale(), 'date'));
        $fields  = $reader->contactFields();
        $picked  = array_filter(array_map('trim', explode(',', (string) $request->query->get('fields', ''))), static fn (string $alias): bool => isset($fields[$alias]));
        $aliases = array_values(array_unique($picked));
        $header  = $exporter->header(array_combine($aliases, array_map(static fn (string $alias): string => $fields[$alias], $aliases)));
        $xlsx    = 'xlsx' === $request->query->get('format');
        $cap     = $xlsx ? DispatchExporter::XLSX_MAX_ROWS : DispatchExporter::CSV_MAX_ROWS;
        $name    = 'n8n-dispatches-'.(new \DateTimeImmutable('now', $zone))->format('Ymd-His');

        // Rows come in chunks; one past the cap tells the file was cut (the newest rows are kept, a note closes the file).
        $rows = function () use ($reader, $exporter, $filters, $aliases, $zone, $cap, $header, $xlsx): \Generator {
            $count = 0;
            foreach ($reader->exportChunks($filters, $aliases, $cap) as $chunk) {
                foreach ($chunk as $item) {
                    if (++$count > $cap) {
                        yield $exporter->truncatedNote($cap, count($header));

                        return;
                    }

                    yield $exporter->present($item, $aliases, $zone, $xlsx);
                }
            }

            if ($reader->exportScanCapped) { // status filter scans at most STATUS_SCAN_LIMIT rows: say the file was cut
                yield $exporter->truncatedNote(DispatchListReader::STATUS_SCAN_LIMIT, count($header), 'mautic.n8ndispatch.dispatch.export.scan_capped');
            }
        };

        if ($xlsx) {
            $response = new Response($exporter->xlsx($header, iterator_to_array($rows(), false)));
            $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            $response->headers->set('Content-Disposition', 'attachment; filename="'.$name.'.xlsx"');

            return $response;
        }

        $response = new StreamedResponse(function () use ($rows, $header): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM: Excel reads the accents right
            fputcsv($out, array_map(static fn ($value): string => EventLogController::safeCell($value), $header));

            foreach ($rows() as $row) {
                fputcsv($out, $row);
            }

            fclose($out);
        });
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', 'attachment; filename="'.$name.'.csv"');

        return $response;
    }

    /**
     * Body of the details modal: the dispatch's card, opened by
     * data-toggle="ajaxmodal" from the table's options menu.
     */
    public function detailsAction(DispatchListReader $reader, int $id): Response
    {
        if (!$this->security->isGranted(self::PERMISSION)) {
            return $this->accessDenied();
        }

        $dispatch = $reader->find($id);

        if (null === $dispatch) {
            return $this->notFound();
        }

        return $this->delegateView([
            'viewParameters'  => ['dispatch' => $dispatch],
            'contentTemplate' => '@N8nDispatch/Dispatch/details.html.twig',
            'passthroughVars' => [
                'route' => false,
            ],
        ]);
    }

    /**
     * Body of the resend modal: every variable of the template with the value the first dispatch sent and the value of
     * today, each in an input the user can correct before confirming (assets/js/dispatch-resend.js posts it to
     * AjaxController::resendDispatchAction).
     */
    public function resendFormAction(DispatchListReader $reader, EntityManagerInterface $em, ResendVariables $variables, int $id): Response
    {
        if (!$this->security->isGranted(self::PERMISSION)) {
            return $this->accessDenied();
        }

        $dispatch = $reader->find($id);
        $log      = $em->find(LeadEventLog::class, $id);

        if (null === $dispatch || null === $log) {
            return $this->notFound();
        }

        return $this->delegateView([
            'viewParameters'  => ['dispatch' => $dispatch] + $variables->form($log),
            'contentTemplate' => '@N8nDispatch/Dispatch/resend.html.twig',
            'passthroughVars' => [
                'route' => false,
            ],
        ]);
    }
}
