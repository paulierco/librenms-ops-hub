<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use LibreNMS\Plugins\OpsHub\Services\AccessGuard;
use LibreNMS\Plugins\OpsHub\Services\IncidentHandoverService;

final class IncidentsController extends Controller
{
    public function index(Request $request, IncidentHandoverService $service): View
    {
        $user = $request->user();
        $allowedLocs = AccessGuard::authorizedLocationIds($user);
        $incidents = $service->getCorrelatedIncidents($allowedLocs);
        $maintenance = $service->getActiveMaintenanceWindows();
        $notes = $service->listHandoverNotes(true);
        $direction = in_array($request->query('shift'), IncidentHandoverService::SHIFT_DIRECTIONS, true)
            ? (string) $request->query('shift') : IncidentHandoverService::SHIFT_DIRECTIONS[0];

        return view('ops-hub::incidents.index', [
            'activeTab' => 'incidents',
            'isAdmin' => AccessGuard::isAdmin($user),
            'incidents' => $incidents,
            'maintenance' => $maintenance,
            'notes' => $notes,
            'direction' => $direction,
            'directions' => IncidentHandoverService::SHIFT_DIRECTIONS,
            'markdownBrief' => IncidentHandoverService::buildMarkdownSummary($direction, $incidents, $notes, $maintenance),
        ]);
    }

    public function addNote(Request $request, IncidentHandoverService $service): RedirectResponse
    {
        $user = $request->user();
        $author = (string) ($user?->username ?? $user?->realname ?? 'operator');

        $service->addHandoverNote([
            'shift_direction' => (string) $request->input('shift_direction', IncidentHandoverService::SHIFT_DIRECTIONS[0]),
            'site_name' => (string) $request->input('site_name', ''),
            'owner' => (string) $request->input('owner', $author),
            'severity' => (string) $request->input('severity', 'info'),
            'note' => (string) $request->input('note', ''),
            'author' => $author,
        ]);

        return redirect()->route('ops_hub.incidents.index')->with('ops_hub_ok', 'Handover note added.');
    }

    public function resolveNote(Request $request, int $noteId, IncidentHandoverService $service): RedirectResponse
    {
        $service->resolveHandoverNote($noteId);

        return redirect()->route('ops_hub.incidents.index')->with('ops_hub_ok', 'Handover note resolved.');
    }

    public function updateState(Request $request, IncidentHandoverService $service): RedirectResponse
    {
        $key = trim((string) $request->input('incident_key', ''));
        $state = trim((string) $request->input('state', 'investigating'));
        $user = $request->user();
        $owner = trim((string) $request->input('owner', (string) ($user?->username ?? $user?->realname ?? 'operator')));

        if ($key !== '') {
            $service->updateIncidentState($key, $state, $owner);
        }

        return redirect()->route('ops_hub.incidents.index')->with('ops_hub_ok', 'Incident status updated to '.ucfirst($state).'.');
    }

    public function exportMarkdown(Request $request, IncidentHandoverService $service): Response
    {
        $allowedLocs = AccessGuard::authorizedLocationIds($request->user());
        $direction = in_array($request->query('shift'), IncidentHandoverService::SHIFT_DIRECTIONS, true)
            ? (string) $request->query('shift') : IncidentHandoverService::SHIFT_DIRECTIONS[0];

        $md = IncidentHandoverService::buildMarkdownSummary(
            $direction,
            $service->getCorrelatedIncidents($allowedLocs),
            $service->listHandoverNotes(true),
            $service->getActiveMaintenanceWindows()
        );

        return response($md, 200, [
            'Content-Type' => 'text/markdown; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="noc-shift-handover-'.gmdate('Ymd-Hi').'.md"',
        ]);
    }
}
