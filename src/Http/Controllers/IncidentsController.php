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
use LibreNMS\Plugins\OpsHub\Services\Adapters\PluginDiscovery;
use LibreNMS\Plugins\OpsHub\Services\AiInvestigationBridgeService;
use LibreNMS\Plugins\OpsHub\Services\ChangeIntelligenceService;
use LibreNMS\Plugins\OpsHub\Services\IncidentHandoverService;
use LibreNMS\Plugins\OpsHub\Services\SiteAggregatorService;

final class IncidentsController extends Controller
{
    public function index(
        Request $request,
        IncidentHandoverService $service,
        ChangeIntelligenceService $changeIntel,
        AiInvestigationBridgeService $aiBridge,
        PluginDiscovery $discovery,
    ): View {
        $user = $request->user();
        $allowedLocs = AccessGuard::authorizedLocationIds($user);
        $allowedDevs = AccessGuard::authorizedDeviceIds($user);
        $page = max(1, (int) $request->query('page', 1));
        $incidents = $service->getCorrelatedIncidents($allowedLocs, $allowedDevs, $page, 25);
        if (! empty($incidents['incidents'])) {
            $incidents['incidents'] = $changeIntel->enrichIncidentsWithChangeCorrelation($incidents['incidents']);
            $keys = array_values(array_filter(array_map(static fn (array $i): string => (string) ($i['incident_key'] ?? ''), $incidents['incidents'])));
            $ids = array_values(array_filter(array_map(static fn (array $i): int => (int) ($i['id'] ?? 0), $incidents['incidents'])));
            $aiMap = $aiBridge->getLatestForIncidents($keys, $ids);
            foreach ($incidents['incidents'] as &$inc) {
                $k = (string) ($inc['incident_key'] ?? '');
                $id = (int) ($inc['id'] ?? 0);
                $inc['ai_investigation'] = ($id > 0 ? ($aiMap['id:'.$id] ?? null) : null) ?? ($k !== '' ? ($aiMap[$k] ?? null) : null);
            }
            unset($inc);
        }
        $maintenance = $service->getActiveMaintenanceWindows();
        $notes = $service->listHandoverNotes(true, $allowedLocs);
        $direction = in_array($request->query('shift'), IncidentHandoverService::SHIFT_DIRECTIONS, true)
            ? (string) $request->query('shift') : IncidentHandoverService::SHIFT_DIRECTIONS[0];

        return view('ops-hub::incidents.index', [
            'activeTab' => 'incidents',
            'isAdmin' => AccessGuard::isAdmin($user),
            'canDiagnose' => AccessGuard::can($user, AccessGuard::PERM_DIAGNOSTICS_EXECUTE),
            'canManageIncidents' => AccessGuard::can($user, AccessGuard::PERM_INCIDENTS_MANAGE),
            'incidents' => $incidents,
            'maintenance' => $maintenance,
            'notes' => $notes,
            'direction' => $direction,
            'directions' => IncidentHandoverService::SHIFT_DIRECTIONS,
            'plugins' => $discovery->discover(),
            'markdownBrief' => IncidentHandoverService::buildMarkdownSummary($direction, $incidents, $notes, $maintenance),
        ]);
    }

    public function runAiInvestigation(
        Request $request,
        IncidentHandoverService $incidentService,
        ChangeIntelligenceService $changeIntel,
        SiteAggregatorService $siteService,
        AiInvestigationBridgeService $aiBridge,
    ): JsonResponse|RedirectResponse {
        $user = $request->user();
        if (! AccessGuard::can($user, AccessGuard::PERM_DIAGNOSTICS_EXECUTE)) {
            if ($request->expectsJson()) {
                return response()->json(['ok' => false, 'error' => 'Permission ops_hub.diagnostics.execute required.'], 403);
            }
            abort(403, 'Permission ops_hub.diagnostics.execute required.');
        }

        $incidentDbId = $request->filled('incident_db_id') ? (int) $request->input('incident_db_id') : null;
        $incidentKey = trim((string) $request->input('incident_key', ''));
        $locationId = (int) $request->input('location_id', 0);

        $context = [
            'incident_db_id' => $incidentDbId,
            'incident_key' => $incidentKey,
            'location_id' => $locationId,
            'site_name' => trim((string) $request->input('site_name', '')),
            'title' => trim((string) $request->input('title', '')),
            'confirmed_symptom' => trim((string) $request->input('confirmed_symptom', '')),
            'category' => trim((string) $request->input('category', '')),
            'device_ids' => [],
            'device_hostnames' => [],
            'recent_changes' => [],
        ];

        $allowedLocs = AccessGuard::authorizedLocationIds($user);
        $allowedDevs = AccessGuard::authorizedDeviceIds($user);

        if ($incidentKey !== '' || $incidentDbId !== null) {
            if (! $incidentService->canUserAccessIncident($user, $incidentDbId, $incidentKey)) {
                abort(403, 'Access denied for this incident.');
            }
            $active = $incidentService->getCorrelatedIncidents($allowedLocs, $allowedDevs, 1, 50);
            foreach ((array) ($active['incidents'] ?? []) as $inc) {
                $match = ($incidentDbId !== null && (int) ($inc['id'] ?? 0) === $incidentDbId)
                    || ($incidentKey !== '' && (string) ($inc['incident_key'] ?? '') === $incidentKey);
                if (! $match) {
                    continue;
                }
                $enriched = $changeIntel->enrichIncidentsWithChangeCorrelation([$inc])[0] ?? $inc;
                $context['incident_db_id'] = ! empty($enriched['id']) ? (int) $enriched['id'] : $incidentDbId;
                $context['incident_key'] = (string) ($enriched['incident_key'] ?? $incidentKey);
                $context['location_id'] = (int) ($enriched['location_id'] ?? $locationId);
                $context['site_name'] = (string) ($enriched['site_name'] ?? $context['site_name']);
                $context['title'] = (string) ($enriched['title'] ?? $context['title']);
                $context['confirmed_symptom'] = (string) ($enriched['confirmed_symptom'] ?? $context['confirmed_symptom']);
                $context['category'] = (string) ($enriched['category'] ?? $context['category']);
                foreach ((array) ($enriched['devices'] ?? []) as $d) {
                    if (! empty($d['device_id'])) {
                        $context['device_ids'][] = (int) $d['device_id'];
                    }
                    if (! empty($d['hostname'])) {
                        $context['device_hostnames'][] = (string) $d['hostname'];
                    }
                }
                $context['recent_changes'] = (array) ($enriched['change_correlation']['timeline'] ?? []);
                break;
            }
        } elseif ($locationId > 0) {
            $site = $siteService->getSiteOverview($locationId, $user, false);
            if ($site === null) {
                abort(403, 'Site not found or access denied.');
            }
            $context['site_name'] = (string) ($site['location_name'] ?? 'Site #'.$locationId);
            $context['title'] = $context['title'] !== '' ? $context['title'] : ($context['site_name'].' — Site 360° Read-Only AI Investigation');
            $context['confirmed_symptom'] = (string) ($site['summary_sentence'] ?? ($site['status'].' site status (score '.$site['score'].'/100)'));
            foreach (array_slice((array) ($site['devices'] ?? []), 0, 20) as $d) {
                if (! empty($d['device_id'])) {
                    $context['device_ids'][] = (int) $d['device_id'];
                }
                if (! empty($d['hostname'])) {
                    $context['device_hostnames'][] = (string) $d['hostname'];
                }
            }
            $ci = $changeIntel->getSiteChangeIntelligence($context['device_ids'], 48);
            $context['recent_changes'] = (array) ($ci['events'] ?? []);
        } else {
            abort(400, 'Specify an incident or site to investigate.');
        }

        $result = $aiBridge->queueInvestigation($user, $context);

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'investigation' => $result]);
        }

        $msg = match ((string) ($result['status'] ?? '')) {
            'running' => "Read-only AI investigation {$result['investigation_ref']} started in background. Results will appear automatically when ready.",
            'completed' => "Read-only AI investigation {$result['investigation_ref']} completed via {$result['engine']} (pending engineer review).",
            default => "AI investigation {$result['investigation_ref']} recorded with deterministic Ops Hub evidence ({$result['status']}).",
        };

        return redirect()->back()->with('ops_hub_ok', $msg);
    }

    public function aiInvestigationStatus(
        Request $request,
        int $investigationId,
        AiInvestigationBridgeService $aiBridge,
    ): JsonResponse {
        $existing = $aiBridge->findById($investigationId);
        if ($existing === null) {
            return response()->json(['ok' => false, 'error' => 'Not found'], 404);
        }
        $scope = AccessGuard::scopeFor($request->user());
        if (! AiInvestigationBridgeService::canScopeAccessInvestigation($scope, $existing)) {
            return response()->json(['ok' => false, 'error' => 'Forbidden'], 403);
        }

        return response()->json([
            'ok' => true,
            'id' => (int) ($existing['id'] ?? 0),
            'investigation_ref' => (string) ($existing['investigation_ref'] ?? ''),
            'status' => (string) ($existing['status'] ?? 'completed'),
            'confidence_level' => (string) ($existing['confidence_level'] ?? 'medium'),
            'confidence_pct' => (int) ($existing['confidence_pct'] ?? 0),
        ]);
    }

    public function reviewAiInvestigation(
        Request $request,
        int $investigationId,
        AiInvestigationBridgeService $aiBridge,
    ): RedirectResponse {
        $user = $request->user();
        if (! AccessGuard::can($user, AccessGuard::PERM_INCIDENTS_MANAGE)) {
            abort(403, 'Permission ops_hub.incidents.manage required.');
        }

        $existing = $aiBridge->findById($investigationId);
        if ($existing === null) {
            abort(404, 'Investigation not found.');
        }
        $scope = AccessGuard::scopeFor($user);
        if (! AiInvestigationBridgeService::canScopeAccessInvestigation($scope, $existing)) {
            abort(403, 'Access denied for this investigation (device/site scope).');
        }

        $reviewStatus = trim((string) $request->input('review_status', AiInvestigationBridgeService::REVIEW_NO_ACTION));
        $notes = trim((string) $request->input('review_notes', ''));
        $reviewer = (string) ($user?->username ?? $user?->realname ?? 'engineer');

        $ok = $aiBridge->recordEngineerReview($investigationId, $reviewStatus, $reviewer, $notes);

        return redirect()->back()->with(
            $ok ? 'ops_hub_ok' : 'ops_hub_error',
            $ok
                ? "Engineer review recorded for {$existing['investigation_ref']}: ".AiInvestigationBridgeService::reviewStatusLabel($reviewStatus).'.'
                : 'Invalid engineer review status.'
        );
    }

    public function addNote(Request $request, IncidentHandoverService $service): RedirectResponse
    {
        $user = $request->user();
        if (! AccessGuard::can($user, AccessGuard::PERM_HANDOVER_MANAGE)) {
            abort(403, 'Permission ops_hub.handover.manage required.');
        }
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
        if (! AccessGuard::can($request->user(), AccessGuard::PERM_HANDOVER_MANAGE)) {
            abort(403, 'Permission ops_hub.handover.manage required.');
        }
        $service->resolveHandoverNote($noteId);

        return redirect()->route('ops_hub.incidents.index')->with('ops_hub_ok', 'Handover note resolved.');
    }

    public function updateState(Request $request, IncidentHandoverService $service): RedirectResponse
    {
        $user = $request->user();
        if (! AccessGuard::can($user, AccessGuard::PERM_INCIDENTS_MANAGE)) {
            abort(403, 'Permission ops_hub.incidents.manage required.');
        }

        $incidentId = $request->filled('incident_db_id') ? (int) $request->input('incident_db_id') : null;
        $key = trim((string) $request->input('incident_key', ''));
        if (! $service->canUserAccessIncident($user, $incidentId, $key)) {
            abort(403, 'Access denied for this incident.');
        }

        $state = trim((string) $request->input('state', IncidentHandoverService::STATE_INVESTIGATING));
        $actor = (string) ($user?->username ?? $user?->realname ?? 'operator');
        $owner = $request->has('assigned_engineer') ? trim((string) $request->input('assigned_engineer')) : null;
        $snow = $request->has('servicenow_ticket') ? trim((string) $request->input('servicenow_ticket')) : null;
        $note = $request->has('note') ? trim((string) $request->input('note')) : null;

        if ($incidentId !== null || $key !== '') {
            $ok = $service->transitionIncident($incidentId, $key, $state, $actor, $owner, $snow, $note);
            if (! $ok) {
                return redirect()->route('ops_hub.incidents.index')->with('ops_hub_error', 'Invalid incident state transition.');
            }
        }

        return redirect()->route('ops_hub.incidents.index')->with('ops_hub_ok', 'Incident status updated to '.IncidentHandoverService::stateLabel($state).'.');
    }

    public function exportMarkdown(Request $request, IncidentHandoverService $service): Response
    {
        $user = $request->user();
        $allowedLocs = AccessGuard::authorizedLocationIds($user);
        $allowedDevs = AccessGuard::authorizedDeviceIds($user);
        $direction = in_array($request->query('shift'), IncidentHandoverService::SHIFT_DIRECTIONS, true)
            ? (string) $request->query('shift') : IncidentHandoverService::SHIFT_DIRECTIONS[0];

        $md = IncidentHandoverService::buildMarkdownSummary(
            $direction,
            $service->getCorrelatedIncidents($allowedLocs, $allowedDevs),
            $service->listHandoverNotes(true, $allowedLocs),
            $service->getActiveMaintenanceWindows()
        );

        return response($md, 200, [
            'Content-Type' => 'text/markdown; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="noc-shift-handover-'.gmdate('Ymd-Hi').'.md"',
        ]);
    }
}
