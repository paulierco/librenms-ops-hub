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
        $incidentId = $request->filled('incident_db_id') ? (int) $request->input('incident_db_id') : null;
        $key = trim((string) $request->input('incident_key', ''));
        $state = trim((string) $request->input('state', IncidentHandoverService::STATE_INVESTIGATING));
        $user = $request->user();
        $actor = (string) ($user?->username ?? $user?->realname ?? 'operator');
        $owner = $request->has('assigned_engineer') ? trim((string) $request->input('assigned_engineer')) : null;
        $snow = $request->has('servicenow_ticket') ? trim((string) $request->input('servicenow_ticket')) : null;
        $note = $request->has('note') ? trim((string) $request->input('note')) : null;

        if ($incidentId !== null || $key !== '') {
            $ok = $service->transitionIncident($incidentId, $key, $state, $actor, $owner, $snow, $note);
            if (! $ok) {
                return redirect()->route('ops_hub.incidents.index')->with('ops_hub_err', 'Invalid incident state transition.');
            }
        }

        return redirect()->route('ops_hub.incidents.index')->with('ops_hub_ok', 'Incident status updated to '.IncidentHandoverService::stateLabel($state).'.');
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
