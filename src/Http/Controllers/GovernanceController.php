<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use LibreNMS\Plugins\OpsHub\Services\AccessGuard;
use LibreNMS\Plugins\OpsHub\Services\EngineeringWorkloadService;
use LibreNMS\Plugins\OpsHub\Services\GlobalChangeCalendarService;
use LibreNMS\Plugins\OpsHub\Services\SiteReadinessReportService;

/**
 * Governance, Planning & Operational Reporting Controller:
 *  - Monthly Site Readiness & Resilience Report (8 categories per site + CSV/PDF export)
 *  - Global Change Calendar (6 sources + overlapping-infrastructure conflict detection)
 *  - Network Engineering Workload Dashboard (9 team-level metrics for process improvement & capacity planning)
 */
final class GovernanceController extends Controller
{
    public function __construct(
        private readonly SiteReadinessReportService $readiness = new SiteReadinessReportService(),
        private readonly GlobalChangeCalendarService $calendar = new GlobalChangeCalendarService(),
        private readonly EngineeringWorkloadService $workload = new EngineeringWorkloadService(),
    ) {}

    /**
     * Monthly Site Readiness & Resilience Report.
     */
    public function readiness(Request $request): View|JsonResponse|Response
    {
        $user = $request->user();
        $month = trim((string) $request->query('month', gmdate('Y-m')));
        if (! preg_match('/^\d{4}-\d{2}$/', $month)) {
            $month = gmdate('Y-m');
        }
        $locationId = (int) $request->query('location_id', 0);
        $regionFilter = trim((string) $request->query('region', ''));
        $format = strtolower(trim((string) $request->query('format', 'html')));

        $report = $this->readiness->generateMonthlyReport($user, $month, $locationId > 0 ? $locationId : null);

        $availableRegions = array_values(array_unique(array_filter(array_map(
            static fn (array $s): string => (string) ($s['region'] ?? ''),
            (array) ($report['sites'] ?? [])
        ), static fn (string $r): bool => $r !== '')));
        sort($availableRegions);

        if ($regionFilter !== '') {
            $filteredSites = array_values(array_filter(
                (array) ($report['sites'] ?? []),
                static fn (array $s): bool => strcasecmp((string) ($s['region'] ?? ''), $regionFilter) === 0
            ));
            $report = SiteReadinessReportService::summarizeFleetReadiness($filteredSites, $month);
        }

        if ($format === 'csv') {
            $csv = SiteReadinessReportService::exportToCsv($report);

            return response($csv, 200, [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="site-readiness-'.$month.'.csv"',
            ]);
        }

        if ($format === 'json' || $request->wantsJson()) {
            return response()->json($report);
        }

        // Build last 6 selectable months
        $months = [];
        $baseTs = strtotime(gmdate('Y-m-01').' UTC') ?: time();
        for ($i = 0; $i < 6; $i++) {
            $months[] = gmdate('Y-m', strtotime("-{$i} months", $baseTs) ?: $baseTs);
        }

        return view('ops-hub::governance.readiness', [
            'activeTab' => 'governance',
            'govTab' => 'readiness',
            'isAdmin' => AccessGuard::isAdmin($user),
            'report' => $report,
            'categories' => SiteReadinessReportService::CATEGORIES,
            'selectedMonth' => $month,
            'months' => $months,
            'selectedRegion' => $regionFilter,
            'regions' => $availableRegions,
            'selectedLocationId' => $locationId,
        ]);
    }

    /**
     * Global Change Calendar with automatic overlap & shared-infrastructure conflict highlighting.
     */
    public function calendar(Request $request): View|JsonResponse
    {
        $user = $request->user();
        $days = max(7, min(180, (int) $request->query('days', 30)));
        $source = strtolower(trim((string) $request->query('source', '')));
        $locationId = max(0, (int) $request->query('location_id', 0));

        $cal = $this->calendar->getCalendar($user, [
            'days' => $days,
            'source' => $source,
            'location_id' => $locationId,
        ]);

        if ($request->query('format') === 'json' || $request->wantsJson()) {
            return response()->json($cal);
        }

        $canManage = AccessGuard::isAdmin($user) || AccessGuard::can($user, AccessGuard::PERM_INCIDENTS_MANAGE);

        return view('ops-hub::governance.calendar', [
            'activeTab' => 'governance',
            'govTab' => 'calendar',
            'isAdmin' => AccessGuard::isAdmin($user),
            'canManageCalendar' => $canManage,
            'calendar' => $cal,
            'selectedDays' => $days,
            'selectedSource' => $source,
            'selectedLocationId' => $locationId,
        ]);
    }

    /**
     * Store a new planned change entry (Site Shutdown, Firmware Campaign, ServiceNow CHG, Nautobot maint).
     */
    public function storeCalendarEntry(Request $request): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        if (! AccessGuard::isAdmin($user) && ! AccessGuard::can($user, AccessGuard::PERM_INCIDENTS_MANAGE)) {
            if ($request->wantsJson()) {
                return response()->json(['ok' => false, 'error' => 'Unauthorized'], 403);
            }

            return back()->with('ops_hub_error', 'You do not have permission to schedule global change windows.');
        }

        $locId = max(0, (int) $request->input('location_id', 0));
        if ($locId > 0) {
            $allowedLocs = AccessGuard::authorizedLocationIds($user);
            if ($allowedLocs !== null && ! in_array($locId, $allowedLocs, true)) {
                return back()->with('ops_hub_error', 'You are not authorized for the selected site.');
            }
        }

        $createdBy = (string) ($user?->username ?? $user?->realname ?? 'engineer');
        $res = $this->calendar->createEntry([
            'source' => (string) $request->input('source', 'site_shutdown'),
            'external_ref' => (string) $request->input('external_ref', ''),
            'title' => (string) $request->input('title', ''),
            'description' => (string) $request->input('description', ''),
            'location_id' => $locId,
            'region' => (string) $request->input('region', ''),
            'infrastructure_tags' => (string) $request->input('infrastructure_tags', ''),
            'start_at' => (string) $request->input('start_at', ''),
            'end_at' => (string) $request->input('end_at', ''),
            'risk_level' => (string) $request->input('risk_level', 'medium'),
            'owner' => (string) $request->input('owner', $createdBy),
            'url' => (string) $request->input('url', ''),
        ], $createdBy);

        if ($request->wantsJson()) {
            return response()->json($res, ! empty($res['ok']) ? 200 : 422);
        }

        if (empty($res['ok'])) {
            return back()->with('ops_hub_error', (string) ($res['error'] ?? 'Could not schedule change window.'));
        }

        return redirect()->route('ops_hub.calendar.index')
            ->with('ops_hub_ok', 'Change window added to Global Change Calendar.');
    }

    /**
     * Remove a custom-managed calendar entry.
     */
    public function deleteCalendarEntry(Request $request, int $entryId): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        if (! AccessGuard::isAdmin($user) && ! AccessGuard::can($user, AccessGuard::PERM_INCIDENTS_MANAGE)) {
            if ($request->wantsJson()) {
                return response()->json(['ok' => false, 'error' => 'Unauthorized'], 403);
            }

            return back()->with('ops_hub_error', 'Unauthorized.');
        }

        $ok = $this->calendar->deleteEntry($entryId);
        if ($request->wantsJson()) {
            return response()->json(['ok' => $ok]);
        }

        return redirect()->route('ops_hub.calendar.index')
            ->with($ok ? 'ops_hub_ok' : 'ops_hub_error', $ok ? 'Change window removed.' : 'Change window not found.');
    }

    /**
     * 16. Network Engineering Workload Dashboard (team-level process improvement & capacity planning).
     */
    public function workload(Request $request): View|JsonResponse
    {
        $user = $request->user();
        $days = max(7, min(90, (int) $request->query('days', 30)));
        $data = $this->workload->buildDashboard($user, $days);

        if ($request->query('format') === 'json' || $request->wantsJson()) {
            return response()->json($data);
        }

        return view('ops-hub::governance.workload', [
            'activeTab' => 'governance',
            'govTab' => 'workload',
            'isAdmin' => AccessGuard::isAdmin($user),
            'workload' => $data,
            'selectedDays' => $days,
        ]);
    }
}
