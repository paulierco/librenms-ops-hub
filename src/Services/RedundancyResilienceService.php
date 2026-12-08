<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * 5.3 Network Redundancy & Resilience Module.
 *
 * Answers "Can the network survive the next failure?" across 8 operational checks:
 *  1. Core redundancy        — Only one core/distribution switch remains available
 *  2. LACP redundancy        — LAG/Port-Channel operating with degraded member count (e.g. 1 of 2)
 *  3. Stack redundancy       — Stack ring operating as chain / missing member / failed VFL
 *  4. PSU redundancy         — Second power supply failed / power redundancy lost
 *  5. Firewall HA            — Firewall HA peer unavailable / single firewall active
 *  6. STP root redundancy    — Backup STP root bridge unavailable or missing
 *  7. RADIUS redundancy      — Secondary authentication server unreachable
 *  8. Uplink redundancy      — Access switch connected through only a single uplink path
 */
final class RedundancyResilienceService
{
    /** @var array<string, array{label:string, icon:string, description:string, example:string}> */
    public const CHECKS = [
        'core' => [
            'label' => 'Core redundancy',
            'icon' => 'fa-sitemap',
            'description' => 'Sites with fewer than two operational core/distribution switches',
            'example' => 'Only one core switch remains available',
        ],
        'lacp' => [
            'label' => 'LACP redundancy',
            'icon' => 'fa-link',
            'description' => 'LAG / Port-Channel bundles with at least one member link down',
            'example' => '1 of 2 members operational',
        ],
        'stack' => [
            'label' => 'Stack redundancy',
            'icon' => 'fa-cubes',
            'description' => 'Switch stacks operating as a chain, disconnected, or with failed VFL/member',
            'example' => 'Stack ring operating as chain',
        ],
        'psu' => [
            'label' => 'PSU redundancy',
            'icon' => 'fa-plug',
            'description' => 'Switches or chassis operating on a single power supply',
            'example' => 'Second power supply failed',
        ],
        'firewall_ha' => [
            'label' => 'Firewall HA',
            'icon' => 'fa-shield',
            'description' => 'Firewalls with an unavailable HA peer or degraded cluster state',
            'example' => 'Peer unavailable',
        ],
        'stp_root' => [
            'label' => 'STP root redundancy',
            'icon' => 'fa-code-fork',
            'description' => 'Sites lacking a configured or reachable secondary STP root bridge',
            'example' => 'Backup root unavailable',
        ],
        'radius' => [
            'label' => 'RADIUS redundancy',
            'icon' => 'fa-key',
            'description' => 'Authentication / NAC server pool missing a redundant secondary node',
            'example' => 'Secondary authentication server unreachable',
        ],
        'uplink' => [
            'label' => 'Uplink redundancy',
            'icon' => 'fa-arrow-up',
            'description' => 'Access switches connected upstream through only one active path',
            'example' => 'Access switch connected through one path',
        ],
    ];

    /**
     * Run all 8 redundancy & resilience checks scoped to permitted locations & devices.
     *
     * @param array<int, int>|null $allowedLocationIds
     * @param array<int, int>|null $allowedDeviceIds
     * @return array<string, mixed>
     */
    public function getDashboard(?array $allowedLocationIds = null, ?array $allowedDeviceIds = null, ?int $filterLocationId = null): array
    {
        $scopedLocs = $allowedLocationIds;
        if ($filterLocationId !== null && $filterLocationId > 0) {
            if ($allowedLocationIds !== null && ! in_array($filterLocationId, $allowedLocationIds, true)) {
                return self::summarizeChecks([]);
            }
            $scopedLocs = [$filterLocationId];
        }

        $checks = [
            'core' => $this->checkCoreRedundancy($scopedLocs, $allowedDeviceIds),
            'lacp' => $this->checkLacpRedundancy($scopedLocs, $allowedDeviceIds),
            'stack' => $this->checkStackRedundancy($scopedLocs, $allowedDeviceIds),
            'psu' => $this->checkPsuRedundancy($scopedLocs, $allowedDeviceIds),
            'firewall_ha' => $this->checkFirewallHa($scopedLocs, $allowedDeviceIds),
            'stp_root' => $this->checkStpRootRedundancy($scopedLocs, $allowedDeviceIds),
            'radius' => $this->checkRadiusRedundancy($scopedLocs, $allowedDeviceIds),
            'uplink' => $this->checkUplinkRedundancy($scopedLocs, $allowedDeviceIds),
        ];

        return self::summarizeChecks($checks);
    }

    /**
     * Pure summary & resilience score calculator (unit-testable).
     *
     * @param array<string, array{total:int, critical:int, warning:int, has_telemetry:bool, items:array<int, array<string, mixed>>}> $checks
     * @return array<string, mixed>
     */
    public static function summarizeChecks(array $checks): array
    {
        $outChecks = [];
        $totalFindings = 0;
        $criticalFindings = 0;
        $warningFindings = 0;
        $checksEvaluated = 0;
        $checksPassing = 0;
        $allFindings = [];

        foreach (self::CHECKS as $key => $meta) {
            $res = $checks[$key] ?? ['total' => 0, 'critical' => 0, 'warning' => 0, 'has_telemetry' => false, 'items' => []];
            $total = (int) ($res['total'] ?? 0);
            $crit = (int) ($res['critical'] ?? 0);
            $warn = (int) ($res['warning'] ?? max(0, $total - $crit));
            $hasTelemetry = (bool) ($res['has_telemetry'] ?? false);
            $items = (array) ($res['items'] ?? []);

            $status = ! $hasTelemetry && $total === 0
                ? 'no_telemetry'
                : ($crit > 0 ? 'critical' : ($total > 0 ? 'degraded' : 'resilient'));

            if ($hasTelemetry || $total > 0) {
                $checksEvaluated++;
                if ($total === 0) {
                    $checksPassing++;
                }
            }

            $totalFindings += $total;
            $criticalFindings += $crit;
            $warningFindings += $warn;

            $outChecks[$key] = [
                'key' => $key,
                'label' => $meta['label'],
                'icon' => $meta['icon'],
                'description' => $meta['description'],
                'example' => $meta['example'],
                'status' => $status,
                'has_telemetry' => $hasTelemetry,
                'total' => $total,
                'returned' => count($items),
                'has_more' => $total > count($items),
                'critical' => $crit,
                'warning' => $warn,
                'items' => $items,
            ];

            foreach ($items as $it) {
                $it['check_key'] = $key;
                $it['check_label'] = $meta['label'];
                $allFindings[] = $it;
            }
        }

        // Prioritize critical single-points-of-failure first
        usort($allFindings, static function (array $a, array $b): int {
            $rank = static fn (string $s): int => match ($s) {
                'critical' => 0,
                'warning', 'degraded' => 1,
                default => 2,
            };
            $cmp = $rank((string) ($a['severity'] ?? 'warning')) <=> $rank((string) ($b['severity'] ?? 'warning'));

            return $cmp !== 0 ? $cmp : strcmp((string) ($a['site'] ?? ''), (string) ($b['site'] ?? ''));
        });

        // Resilience score: 100 when all evaluated checks pass; deduct 12 per critical, 4 per warning (capped smoothly)
        $score = $checksEvaluated === 0
            ? 100
            : max(0, min(100, 100 - min(60, $criticalFindings * 12) - min(40, $warningFindings * 4)));

        $overallStatus = $criticalFindings > 0 ? 'at_risk' : ($totalFindings > 0 ? 'degraded' : 'resilient');

        return [
            'generated_at' => gmdate('c'),
            'resilience_score' => $score,
            'status' => $overallStatus,
            'checks_evaluated' => $checksEvaluated,
            'checks_passing' => $checksPassing,
            'total_findings' => $totalFindings,
            'critical_findings' => $criticalFindings,
            'warning_findings' => $warningFindings,
            'checks' => $outChecks,
            'findings' => array_slice($allFindings, 0, 100),
        ];
    }

    /**
     * Pure evaluator for access-switch uplink redundancy (unit-testable).
     *
     * @param array<int, array{device_id:int, hostname:string, location_id:int, site:string, role:string, status:int}> $devices
     * @param array<int, array{local_device_id:int, remote_device_id:int, local_port_id:int, ifName:string, ifOperStatus:string}> $links
     * @return array{total:int, critical:int, warning:int, has_telemetry:bool, items:array<int, array<string, mixed>>}
     */
    public static function evaluateUplinkRedundancy(array $devices, array $links): array
    {
        $roleById = [];
        $devById = [];
        foreach ($devices as $d) {
            $did = (int) $d['device_id'];
            $roleById[$did] = (string) ($d['role'] ?? 'access');
            $devById[$did] = $d;
        }

        // Map each access switch to its active upstream links (to core/distribution/firewall or any switch when peer role is higher)
        $upstreamsByDev = [];
        $portsByDev = [];
        foreach ($links as $l) {
            $ld = (int) ($l['local_device_id'] ?? 0);
            $rd = (int) ($l['remote_device_id'] ?? 0);
            if ($ld <= 0 || $rd <= 0 || $ld === $rd) {
                continue;
            }
            if (! isset($devById[$ld])) {
                continue;
            }
            $oper = strtolower((string) ($l['ifOperStatus'] ?? 'up'));
            if ($oper !== 'up') {
                continue;
            }

            $lRole = $roleById[$ld] ?? 'access';
            $rRole = $roleById[$rd] ?? 'network';
            // Consider an edge an uplink if local is access and remote is core/distribution/firewall/router, or remote hostname isn't an AP/phone
            if ($lRole === 'access' && in_array($rRole, ['core', 'distribution', 'firewall', 'router', 'network', 'access'], true)) {
                $upstreamsByDev[$ld][$rd] = true;
                $portsByDev[$ld][(int) ($l['local_port_id'] ?? 0)] = (string) ($l['ifName'] ?? 'uplink');
            }
        }

        $items = [];
        $accessCount = 0;
        foreach ($devices as $d) {
            $did = (int) $d['device_id'];
            if (($d['role'] ?? '') !== 'access' || (int) ($d['status'] ?? 0) !== 1) {
                continue;
            }
            $accessCount++;
            if (! isset($upstreamsByDev[$did])) {
                continue; // No LLDP neighbor discovered at all — avoid noisy false positives on unmanaged/non-LLDP links
            }
            $distinctPeers = count($upstreamsByDev[$did]);
            $distinctPorts = count($portsByDev[$did]);
            if ($distinctPeers === 1 && $distinctPorts === 1) {
                $portName = (string) reset($portsByDev[$did]);
                $peerId = (int) array_key_first($upstreamsByDev[$did]);
                $peerHost = (string) ($devById[$peerId]['hostname'] ?? ('device #'.$peerId));
                $items[] = [
                    'device_id' => $did,
                    'hostname' => (string) $d['hostname'],
                    'location_id' => (int) ($d['location_id'] ?? 0),
                    'site' => (string) ($d['site'] ?? 'Unassigned'),
                    'severity' => 'warning',
                    'summary' => 'Access switch connected through one path',
                    'detail' => "Single active uplink ({$portName} → {$peerHost}); losing this link or upstream switch isolates the switch.",
                    'recommendation' => 'Verify dual-homed uplink cabling / LACP member status',
                ];
            }
        }

        return [
            'total' => count($items),
            'critical' => 0,
            'warning' => count($items),
            'has_telemetry' => $accessCount > 0 && $links !== [],
            'items' => array_slice($items, 0, 50),
        ];
    }

    /**
     * 1. Core redundancy: sites with < 2 online core/distribution switches.
     *
     * @param array<int, int>|null $allowedLocationIds
     * @param array<int, int>|null $allowedDeviceIds
     * @return array{total:int, critical:int, warning:int, has_telemetry:bool, items:array<int, array<string, mixed>>}
     */
    private function checkCoreRedundancy(?array $allowedLocationIds, ?array $allowedDeviceIds): array
    {
        try {
            $q = DB::table('devices as d')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('d.disabled', 0)
                ->where('d.ignore', 0)
                ->select(['d.device_id', 'd.hostname', 'd.sysName', 'd.type', 'd.os', 'd.hardware', 'd.status', 'd.location_id', 'l.location']);
            $this->applyScope($q, $allowedLocationIds, $allowedDeviceIds);
            $rows = $q->get();

            $bySite = [];
            foreach ($rows as $r) {
                $lid = (int) ($r->location_id ?? 0);
                if ($lid <= 0) {
                    continue;
                }
                $role = SiteTopologyBuilder::classifyRole((array) $r);
                $bySite[$lid]['site'] = (string) ($r->location ?? 'Site #'.$lid);
                $bySite[$lid]['total_devices'] = ($bySite[$lid]['total_devices'] ?? 0) + 1;
                if (in_array($role, ['core', 'distribution'], true)) {
                    $bySite[$lid]['core_total'] = ($bySite[$lid]['core_total'] ?? 0) + 1;
                    if ((int) $r->status === 1) {
                        $bySite[$lid]['core_up'] = ($bySite[$lid]['core_up'] ?? 0) + 1;
                        $bySite[$lid]['core_up_hosts'][] = (string) $r->hostname;
                        $bySite[$lid]['sample_device_id'] = (int) $r->device_id;
                    } else {
                        $bySite[$lid]['core_down_hosts'][] = (string) $r->hostname;
                        $bySite[$lid]['sample_device_id'] = (int) $r->device_id;
                    }
                }
            }

            $items = [];
            $crit = 0;
            $warn = 0;
            $sitesWithCore = 0;

            foreach ($bySite as $lid => $s) {
                $coreTotal = (int) ($s['core_total'] ?? 0);
                $coreUp = (int) ($s['core_up'] ?? 0);
                if ($coreTotal === 0) {
                    continue;
                }
                $sitesWithCore++;

                if ($coreUp === 0) {
                    $crit++;
                    $items[] = [
                        'device_id' => (int) ($s['sample_device_id'] ?? 0),
                        'hostname' => implode(', ', (array) ($s['core_down_hosts'] ?? [])),
                        'location_id' => $lid,
                        'site' => (string) $s['site'],
                        'severity' => 'critical',
                        'summary' => 'No core/distribution switch available',
                        'detail' => "0 of {$coreTotal} core/distribution switches online at {$s['site']}.",
                        'recommendation' => 'Immediate site-level outage triage required',
                    ];
                } elseif ($coreUp === 1 && ($coreTotal >= 2 || (int) ($s['total_devices'] ?? 0) >= 4)) {
                    $isDegradedPair = $coreTotal >= 2;
                    if ($isDegradedPair) {
                        $crit++;
                    } else {
                        $warn++;
                    }
                    $items[] = [
                        'device_id' => (int) ($s['sample_device_id'] ?? 0),
                        'hostname' => implode(', ', (array) ($s['core_up_hosts'] ?? [])),
                        'location_id' => $lid,
                        'site' => (string) $s['site'],
                        'severity' => $isDegradedPair ? 'critical' : 'warning',
                        'summary' => 'Only one core switch remains available',
                        'detail' => $isDegradedPair
                            ? "1 of {$coreTotal} core/distribution switches online (down: ".implode(', ', (array) ($s['core_down_hosts'] ?? [])).').'
                            : "Single core/distribution switch serving {$s['total_devices']} monitored devices (no redundant peer).",
                        'recommendation' => $isDegradedPair ? 'Restore failed core peer before maintenance or next fault' : 'Evaluate dual-core resilience for site',
                    ];
                }
            }

            return [
                'total' => count($items),
                'critical' => $crit,
                'warning' => $warn,
                'has_telemetry' => $sitesWithCore > 0,
                'items' => array_slice($items, 0, 50),
            ];
        } catch (Throwable) {
            return ['total' => 0, 'critical' => 0, 'warning' => 0, 'has_telemetry' => false, 'items' => []];
        }
    }

    /**
     * 2. LACP / LAG redundancy via `ports_stack`.
     *
     * @param array<int, int>|null $allowedLocationIds
     * @param array<int, int>|null $allowedDeviceIds
     * @return array{total:int, critical:int, warning:int, has_telemetry:bool, items:array<int, array<string, mixed>>}
     */
    private function checkLacpRedundancy(?array $allowedLocationIds, ?array $allowedDeviceIds): array
    {
        try {
            if (! Schema::hasTable('ports_stack')) {
                return ['total' => 0, 'critical' => 0, 'warning' => 0, 'has_telemetry' => false, 'items' => []];
            }

            $q = DB::table('ports_stack as ps')
                ->join('devices as d', 'd.device_id', '=', 'ps.device_id')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->join('ports as hp', function ($j): void {
                    $j->on('hp.device_id', '=', 'ps.device_id')->on('hp.ifIndex', '=', 'ps.high_ifIndex');
                })
                ->join('ports as lp', function ($j): void {
                    $j->on('lp.device_id', '=', 'ps.device_id')->on('lp.ifIndex', '=', 'ps.low_ifIndex');
                })
                ->where('d.disabled', 0)
                ->where('d.ignore', 0)
                ->where('hp.deleted', 0)
                ->where('lp.deleted', 0)
                ->where('hp.ifAdminStatus', 'up')
                ->where('ps.high_ifIndex', '>', 0)
                ->where('ps.low_ifIndex', '>', 0)
                ->whereColumn('ps.high_ifIndex', '!=', 'ps.low_ifIndex')
                ->select([
                    'd.device_id', 'd.hostname', 'd.location_id', 'l.location',
                    'hp.port_id as lag_port_id', 'hp.ifName as lag_name', 'hp.ifAlias as lag_alias', 'hp.ifOperStatus as lag_oper',
                    'lp.ifName as member_name', 'lp.ifOperStatus as member_oper', 'lp.ifAdminStatus as member_admin',
                ]);
            $this->applyScope($q, $allowedLocationIds, $allowedDeviceIds);
            $rows = $q->limit(3000)->get();

            $bundles = [];
            foreach ($rows as $r) {
                $lagName = (string) ($r->lag_name ?? '');
                // Filter to actual LAG/Port-Channel/AE/Bond aggregates (skip subinterfaces / VLAN stacks)
                if (! preg_match('/^(po|port-channel|ae|lag|bond|eth-trunk|trk|bge|aggr)/i', $lagName)) {
                    continue;
                }
                $key = ((int) $r->device_id).':'.((int) $r->lag_port_id);
                if (! isset($bundles[$key])) {
                    $bundles[$key] = [
                        'device_id' => (int) $r->device_id,
                        'hostname' => (string) $r->hostname,
                        'location_id' => (int) ($r->location_id ?? 0),
                        'site' => (string) ($r->location ?? 'Unassigned'),
                        'lag_name' => $lagName,
                        'lag_alias' => (string) ($r->lag_alias ?? ''),
                        'lag_oper' => strtolower((string) ($r->lag_oper ?? '')),
                        'total_members' => 0,
                        'up_members' => 0,
                        'down_members' => [],
                    ];
                }
                $bundles[$key]['total_members']++;
                if (strtolower((string) ($r->member_oper ?? '')) === 'up') {
                    $bundles[$key]['up_members']++;
                } else {
                    $bundles[$key]['down_members'][] = (string) $r->member_name;
                }
            }

            $items = [];
            $crit = 0;
            $warn = 0;
            foreach ($bundles as $b) {
                if ($b['total_members'] < 2) {
                    continue;
                }
                if ($b['up_members'] < $b['total_members']) {
                    $isCrit = $b['up_members'] <= 1;
                    if ($isCrit) {
                        $crit++;
                    } else {
                        $warn++;
                    }
                    $items[] = [
                        'device_id' => $b['device_id'],
                        'hostname' => $b['hostname'],
                        'location_id' => $b['location_id'],
                        'site' => $b['site'],
                        'severity' => $isCrit ? 'critical' : 'warning',
                        'summary' => "{$b['lag_name']}: {$b['up_members']} of {$b['total_members']} members operational",
                        'detail' => ($b['lag_alias'] !== '' ? $b['lag_alias'].' · ' : '').'Down member(s): '.implode(', ', $b['down_members']),
                        'recommendation' => 'Inspect optic, cable, or peer LACP state on down member interface(s)',
                    ];
                }
            }

            return [
                'total' => count($items),
                'critical' => $crit,
                'warning' => $warn,
                'has_telemetry' => $bundles !== [],
                'items' => array_slice($items, 0, 50),
            ];
        } catch (Throwable) {
            return ['total' => 0, 'critical' => 0, 'warning' => 0, 'has_telemetry' => false, 'items' => []];
        }
    }

    /**
     * 3. Stack redundancy (ring vs chain, missing member, failed VFL) via SensorHealthNormalizer.
     *
     * @param array<int, int>|null $allowedLocationIds
     * @param array<int, int>|null $allowedDeviceIds
     * @return array{total:int, critical:int, warning:int, has_telemetry:bool, items:array<int, array<string, mixed>>}
     */
    private function checkStackRedundancy(?array $allowedLocationIds, ?array $allowedDeviceIds): array
    {
        try {
            $rawRows = $this->loadRawStateSensors($allowedLocationIds, $allowedDeviceIds, [
                '%stack%', '%vfl%', '%virtual chassis%', '%chas%', '%member%', '%ring%', '%chain%', '%redund%',
            ]);
            if ($rawRows === []) {
                return ['total' => 0, 'critical' => 0, 'warning' => 0, 'has_telemetry' => false, 'items' => []];
            }

            $locByDev = [];
            foreach ($rawRows as $r) {
                $locByDev[(int) $r['device_id']] = (int) ($r['location_id'] ?? 0);
            }

            $findings = SensorHealthNormalizer::evaluateStackSensors($rawRows);
            $items = [];
            $crit = 0;
            $warn = 0;
            foreach ($findings as $f) {
                $sev = (string) ($f['severity'] ?? 'warning');
                $state = (string) ($f['normalized_state'] ?? '');
                $isCrit = $sev === 'critical' || $state === 'disconnected';
                if ($isCrit) {
                    $crit++;
                } else {
                    $warn++;
                }
                $headline = match (true) {
                    $state === 'chain' => 'Stack ring operating as chain',
                    $state === 'disconnected' => 'Stack topology disconnected / split',
                    ($f['component'] ?? '') === 'stack_member' => 'Stack member failed or missing',
                    ($f['component'] ?? '') === 'stack_link' => 'Stack / VFL link degraded or failed',
                    default => 'Stack redundancy degraded',
                };
                $did = (int) ($f['device_id'] ?? 0);
                $items[] = [
                    'device_id' => $did,
                    'hostname' => (string) ($f['hostname'] ?? ''),
                    'location_id' => $locByDev[$did] ?? 0,
                    'site' => (string) ($f['site'] ?? 'Unassigned'),
                    'severity' => $isCrit ? 'critical' : 'warning',
                    'summary' => $headline,
                    'detail' => (string) ($f['message'] ?? $f['sensor_descr'] ?? 'Check stack cabling and member state'),
                    'recommendation' => 'Inspect stackwise / VFL cabling and member status before next reboot',
                ];
            }

            return [
                'total' => count($items),
                'critical' => $crit,
                'warning' => $warn,
                'has_telemetry' => true,
                'items' => array_slice($items, 0, 50),
            ];
        } catch (Throwable) {
            return ['total' => 0, 'critical' => 0, 'warning' => 0, 'has_telemetry' => false, 'items' => []];
        }
    }

    /**
     * 4. PSU / Power redundancy via SensorHealthNormalizer.
     *
     * @param array<int, int>|null $allowedLocationIds
     * @param array<int, int>|null $allowedDeviceIds
     * @return array{total:int, critical:int, warning:int, has_telemetry:bool, items:array<int, array<string, mixed>>}
     */
    private function checkPsuRedundancy(?array $allowedLocationIds, ?array $allowedDeviceIds): array
    {
        try {
            $rawRows = $this->loadRawStateSensors($allowedLocationIds, $allowedDeviceIds, [
                '%power%', '%psu%', '%supply%', '%rps%', '%pem%',
            ]);
            if ($rawRows === []) {
                return ['total' => 0, 'critical' => 0, 'warning' => 0, 'has_telemetry' => false, 'items' => []];
            }

            $locByDev = [];
            foreach ($rawRows as $r) {
                $locByDev[(int) $r['device_id']] = (int) ($r['location_id'] ?? 0);
            }

            $findings = SensorHealthNormalizer::evaluatePowerSensors($rawRows);
            $items = [];
            $crit = 0;
            $warn = 0;
            foreach ($findings as $f) {
                $sev = (string) ($f['severity'] ?? 'warning');
                $state = (string) ($f['normalized_state'] ?? '');
                $isCrit = $sev === 'critical';
                if ($isCrit) {
                    $crit++;
                } else {
                    $warn++;
                }
                $did = (int) ($f['device_id'] ?? 0);
                $items[] = [
                    'device_id' => $did,
                    'hostname' => (string) ($f['hostname'] ?? ''),
                    'location_id' => $locByDev[$did] ?? 0,
                    'site' => (string) ($f['site'] ?? 'Unassigned'),
                    'severity' => $isCrit ? 'critical' : 'warning',
                    'summary' => $state === 'redundancy_lost' ? 'Second power supply failed / redundancy lost' : 'Power supply fault detected',
                    'detail' => (string) ($f['message'] ?? $f['sensor_descr'] ?? 'Check PSU feeds and power modules'),
                    'recommendation' => 'Verify PDU circuit and replace failed PSU module',
                ];
            }

            return [
                'total' => count($items),
                'critical' => $crit,
                'warning' => $warn,
                'has_telemetry' => true,
                'items' => array_slice($items, 0, 50),
            ];
        } catch (Throwable) {
            return ['total' => 0, 'critical' => 0, 'warning' => 0, 'has_telemetry' => false, 'items' => []];
        }
    }

    /**
     * 5. Firewall HA redundancy (peer status sensors + dual-firewall site check).
     *
     * @param array<int, int>|null $allowedLocationIds
     * @param array<int, int>|null $allowedDeviceIds
     * @return array{total:int, critical:int, warning:int, has_telemetry:bool, items:array<int, array<string, mixed>>}
     */
    private function checkFirewallHa(?array $allowedLocationIds, ?array $allowedDeviceIds): array
    {
        try {
            $q = DB::table('devices as d')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('d.disabled', 0)
                ->where('d.ignore', 0)
                ->where(function ($w): void {
                    $w->where('d.type', 'firewall')
                        ->orWhereIn('d.os', ['fortigate', 'panos', 'asa', 'ftd', 'checkpoint', 'pfsense', 'opnsense', 'sophos', 'junos-srx'])
                        ->orWhere('d.hostname', 'like', '%fw%')
                        ->orWhere('d.hostname', 'like', '%forti%')
                        ->orWhere('d.hostname', 'like', '%palo%');
                })
                ->select(['d.device_id', 'd.hostname', 'd.status', 'd.os', 'd.location_id', 'l.location']);
            $this->applyScope($q, $allowedLocationIds, $allowedDeviceIds);
            $firewalls = $q->get();

            if ($firewalls->isEmpty()) {
                return ['total' => 0, 'critical' => 0, 'warning' => 0, 'has_telemetry' => false, 'items' => []];
            }

            $fwIds = [];
            $bySite = [];
            foreach ($firewalls as $fw) {
                $did = (int) $fw->device_id;
                $fwIds[] = $did;
                $lid = (int) ($fw->location_id ?? 0);
                $bySite[$lid]['site'] = (string) ($fw->location ?? 'Unassigned');
                $bySite[$lid]['total'] = ($bySite[$lid]['total'] ?? 0) + 1;
                if ((int) $fw->status === 1) {
                    $bySite[$lid]['up'] = ($bySite[$lid]['up'] ?? 0) + 1;
                    $bySite[$lid]['up_hosts'][] = (string) $fw->hostname;
                } else {
                    $bySite[$lid]['down_hosts'][] = (string) $fw->hostname;
                }
                $bySite[$lid]['sample_id'] = $did;
            }

            $items = [];
            $crit = 0;
            $warn = 0;
            $flaggedDevices = [];

            // Check HA / cluster state sensors on firewalls
            $haSensors = $this->loadRawStateSensors($allowedLocationIds, $fwIds, [
                '%ha%', '%failover%', '%cluster%', '%sync%', '%peer%', '%standby%',
            ]);
            foreach ($haSensors as $s) {
                $gen = isset($s['state_generic_value']) && is_numeric($s['state_generic_value']) ? (int) $s['state_generic_value'] : null;
                $descrLower = strtolower((string) ($s['state_descr'] ?? ''));
                $sev = match (true) {
                    $gen === SensorHealthNormalizer::GENERIC_CRITICAL || str_contains($descrLower, 'fail') || str_contains($descrLower, 'down') || str_contains($descrLower, 'out of sync') || str_contains($descrLower, 'split') => 'critical',
                    $gen === SensorHealthNormalizer::GENERIC_WARNING || str_contains($descrLower, 'degrad') || str_contains($descrLower, 'standalone') => 'warning',
                    default => 'ok',
                };
                if ($sev === 'ok') {
                    continue;
                }
                $did = (int) $s['device_id'];
                $flaggedDevices[$did] = true;
                if ($sev === 'critical') {
                    $crit++;
                } else {
                    $warn++;
                }
                $items[] = [
                    'device_id' => $did,
                    'hostname' => (string) $s['hostname'],
                    'location_id' => (int) $s['location_id'],
                    'site' => (string) $s['site'],
                    'severity' => $sev,
                    'summary' => 'Firewall HA peer unavailable or degraded',
                    'detail' => (string) ($s['sensor_descr'] ?? 'HA Sensor').': '.(string) ($s['state_descr'] ?? $sev),
                    'recommendation' => 'Check HA heartbeat interface and config sync on peer firewall',
                ];
            }

            // Also flag sites where 1 of 2 firewalls is down
            foreach ($bySite as $lid => $s) {
                $total = (int) ($s['total'] ?? 0);
                $up = (int) ($s['up'] ?? 0);
                if ($total >= 2 && $up < $total && ! isset($flaggedDevices[(int) ($s['sample_id'] ?? 0)])) {
                    $crit++;
                    $items[] = [
                        'device_id' => (int) ($s['sample_id'] ?? 0),
                        'hostname' => implode(', ', (array) ($s['down_hosts'] ?? [])),
                        'location_id' => $lid,
                        'site' => (string) $s['site'],
                        'severity' => 'critical',
                        'summary' => 'Peer unavailable',
                        'detail' => "{$up} of {$total} firewalls online (down: ".implode(', ', (array) ($s['down_hosts'] ?? [])).').',
                        'recommendation' => 'Investigate unreachable HA peer firewall immediately',
                    ];
                }
            }

            return [
                'total' => count($items),
                'critical' => $crit,
                'warning' => $warn,
                'has_telemetry' => true,
                'items' => array_slice($items, 0, 50),
            ];
        } catch (Throwable) {
            return ['total' => 0, 'critical' => 0, 'warning' => 0, 'has_telemetry' => false, 'items' => []];
        }
    }

    /**
     * 6. STP root redundancy per site.
     *
     * @param array<int, int>|null $allowedLocationIds
     * @param array<int, int>|null $allowedDeviceIds
     * @return array{total:int, critical:int, warning:int, has_telemetry:bool, items:array<int, array<string, mixed>>}
     */
    private function checkStpRootRedundancy(?array $allowedLocationIds, ?array $allowedDeviceIds): array
    {
        try {
            if (! Schema::hasTable('stp')) {
                return ['total' => 0, 'critical' => 0, 'warning' => 0, 'has_telemetry' => false, 'items' => []];
            }

            $q = DB::table('stp as stp')
                ->join('devices as d', 'd.device_id', '=', 'stp.device_id')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('d.disabled', 0)
                ->where('d.ignore', 0)
                ->select([
                    'd.device_id', 'd.hostname', 'd.status', 'd.location_id', 'l.location',
                    'stp.rootBridge', 'stp.priority', 'stp.designatedRoot', 'stp.topChanges',
                ]);
            $this->applyScope($q, $allowedLocationIds, $allowedDeviceIds);
            $rows = $q->get();

            if ($rows->isEmpty()) {
                return ['total' => 0, 'critical' => 0, 'warning' => 0, 'has_telemetry' => false, 'items' => []];
            }

            $bySite = [];
            foreach ($rows as $r) {
                $lid = (int) ($r->location_id ?? 0);
                if ($lid <= 0) {
                    continue;
                }
                $bySite[$lid]['site'] = (string) ($r->location ?? 'Site #'.$lid);
                $bySite[$lid]['total_bridges'] = ($bySite[$lid]['total_bridges'] ?? 0) + 1;
                $prio = (int) ($r->priority ?? 32768);
                if ((int) ($r->rootBridge ?? 0) === 1) {
                    $bySite[$lid]['root_host'] = (string) $r->hostname;
                    $bySite[$lid]['root_device_id'] = (int) $r->device_id;
                    $bySite[$lid]['root_priority'] = $prio;
                }
                // Bridges with intentional root/secondary priority (<= 16384) and currently online
                if ($prio <= 16384 && (int) $r->status === 1) {
                    $bySite[$lid]['low_prio_up'] = ($bySite[$lid]['low_prio_up'] ?? 0) + 1;
                }
                if (! isset($bySite[$lid]['sample_device_id'])) {
                    $bySite[$lid]['sample_device_id'] = (int) $r->device_id;
                    $bySite[$lid]['sample_host'] = (string) $r->hostname;
                }
            }

            $items = [];
            $warn = 0;
            foreach ($bySite as $lid => $s) {
                if ((int) ($s['total_bridges'] ?? 0) < 2) {
                    continue;
                }
                $lowPrioUp = (int) ($s['low_prio_up'] ?? 0);
                if ($lowPrioUp === 1) {
                    $warn++;
                    $items[] = [
                        'device_id' => (int) ($s['root_device_id'] ?? $s['sample_device_id']),
                        'hostname' => (string) ($s['root_host'] ?? $s['sample_host']),
                        'location_id' => $lid,
                        'site' => (string) $s['site'],
                        'severity' => 'warning',
                        'summary' => 'Backup root unavailable',
                        'detail' => "Only 1 switch at {$s['site']} has root/secondary STP priority (<= 16384) across {$s['total_bridges']} STP bridges.",
                        'recommendation' => 'Configure a deterministic secondary STP root priority (e.g. 8192) on the backup core/distribution switch',
                    ];
                } elseif ($lowPrioUp === 0 && (int) ($s['total_bridges'] ?? 0) >= 3) {
                    $warn++;
                    $items[] = [
                        'device_id' => (int) ($s['root_device_id'] ?? $s['sample_device_id']),
                        'hostname' => (string) ($s['root_host'] ?? $s['sample_host']),
                        'location_id' => $lid,
                        'site' => (string) $s['site'],
                        'severity' => 'warning',
                        'summary' => 'Default STP priorities across site',
                        'detail' => "All {$s['total_bridges']} switches use default STP priority (> 16384); root election is non-deterministic.",
                        'recommendation' => 'Pin primary (4096) and secondary (8192) STP root bridges on core switches',
                    ];
                }
            }

            return [
                'total' => count($items),
                'critical' => 0,
                'warning' => $warn,
                'has_telemetry' => true,
                'items' => array_slice($items, 0, 50),
            ];
        } catch (Throwable) {
            return ['total' => 0, 'critical' => 0, 'warning' => 0, 'has_telemetry' => false, 'items' => []];
        }
    }

    /**
     * 7. RADIUS / NAC authentication server redundancy.
     *
     * @param array<int, int>|null $allowedLocationIds
     * @param array<int, int>|null $allowedDeviceIds
     * @return array{total:int, critical:int, warning:int, has_telemetry:bool, items:array<int, array<string, mixed>>}
     */
    private function checkRadiusRedundancy(?array $allowedLocationIds, ?array $allowedDeviceIds): array
    {
        try {
            $q = DB::table('devices as d')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('d.disabled', 0)
                ->where('d.ignore', 0)
                ->where(function ($w): void {
                    $w->where('d.hostname', 'like', '%radius%')
                        ->orWhere('d.hostname', 'like', '%ise%')
                        ->orWhere('d.hostname', 'like', '%clearpass%')
                        ->orWhere('d.hostname', 'like', '%cppm%')
                        ->orWhere('d.hostname', 'like', '%nac%')
                        ->orWhere('d.hostname', 'like', '%nps%')
                        ->orWhere('d.purpose', 'like', '%radius%')
                        ->orWhere('d.purpose', 'like', '%nac%');
                })
                ->select(['d.device_id', 'd.hostname', 'd.status', 'd.location_id', 'l.location']);
            // RADIUS servers are often central — apply device RBAC only if restricted, not location filter unless empty
            if ($allowedDeviceIds !== null) {
                $q->whereIn('d.device_id', $allowedDeviceIds === [] ? [-1] : $allowedDeviceIds);
            }
            $servers = $q->get();

            if ($servers->isEmpty()) {
                return ['total' => 0, 'critical' => 0, 'warning' => 0, 'has_telemetry' => false, 'items' => []];
            }

            $up = [];
            $down = [];
            foreach ($servers as $s) {
                if ((int) $s->status === 1) {
                    $up[] = $s;
                } else {
                    $down[] = $s;
                }
            }

            $items = [];
            $crit = 0;
            $warn = 0;

            foreach ($down as $d) {
                $isCrit = count($up) <= 1;
                if ($isCrit) {
                    $crit++;
                } else {
                    $warn++;
                }
                $items[] = [
                    'device_id' => (int) $d->device_id,
                    'hostname' => (string) $d->hostname,
                    'location_id' => (int) ($d->location_id ?? 0),
                    'site' => (string) ($d->location ?? 'Central AAA'),
                    'severity' => $isCrit ? 'critical' : 'warning',
                    'summary' => 'Secondary authentication server unreachable',
                    'detail' => count($up).' of '.count($servers).' monitored RADIUS/NAC servers online.',
                    'recommendation' => 'Verify RADIUS/ISE/ClearPass node availability before 802.1X re-auth window',
                ];
            }

            if ($down === [] && count($up) === 1) {
                $only = $up[0];
                $warn++;
                $items[] = [
                    'device_id' => (int) $only->device_id,
                    'hostname' => (string) $only->hostname,
                    'location_id' => (int) ($only->location_id ?? 0),
                    'site' => (string) ($only->location ?? 'Central AAA'),
                    'severity' => 'warning',
                    'summary' => 'Single RADIUS/NAC authentication server monitored',
                    'detail' => 'Only 1 authentication server is present; failure will impact 802.1X / MAB access.',
                    'recommendation' => 'Ensure secondary RADIUS server is deployed and monitored in LibreNMS',
                ];
            }

            return [
                'total' => count($items),
                'critical' => $crit,
                'warning' => $warn,
                'has_telemetry' => true,
                'items' => array_slice($items, 0, 50),
            ];
        } catch (Throwable) {
            return ['total' => 0, 'critical' => 0, 'warning' => 0, 'has_telemetry' => false, 'items' => []];
        }
    }

    /**
     * 8. Access switch uplink redundancy via LLDP/CDP links.
     *
     * @param array<int, int>|null $allowedLocationIds
     * @param array<int, int>|null $allowedDeviceIds
     * @return array{total:int, critical:int, warning:int, has_telemetry:bool, items:array<int, array<string, mixed>>}
     */
    private function checkUplinkRedundancy(?array $allowedLocationIds, ?array $allowedDeviceIds): array
    {
        try {
            if (! Schema::hasTable('links')) {
                return ['total' => 0, 'critical' => 0, 'warning' => 0, 'has_telemetry' => false, 'items' => []];
            }

            $dq = DB::table('devices as d')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('d.disabled', 0)
                ->where('d.ignore', 0)
                ->select(['d.device_id', 'd.hostname', 'd.sysName', 'd.type', 'd.os', 'd.hardware', 'd.status', 'd.location_id', 'l.location']);
            $this->applyScope($dq, $allowedLocationIds, $allowedDeviceIds);
            $devRows = $dq->get();

            $devices = [];
            $devIds = [];
            foreach ($devRows as $r) {
                $did = (int) $r->device_id;
                $devIds[] = $did;
                $devices[] = [
                    'device_id' => $did,
                    'hostname' => (string) $r->hostname,
                    'location_id' => (int) ($r->location_id ?? 0),
                    'site' => (string) ($r->location ?? 'Unassigned'),
                    'role' => SiteTopologyBuilder::classifyRole((array) $r),
                    'status' => (int) $r->status,
                ];
            }

            if ($devIds === []) {
                return ['total' => 0, 'critical' => 0, 'warning' => 0, 'has_telemetry' => false, 'items' => []];
            }

            $linkRows = DB::table('links as lk')
                ->join('ports as p', 'p.port_id', '=', 'lk.local_port_id')
                ->whereIn('lk.local_device_id', $devIds)
                ->where('lk.remote_device_id', '>', 0)
                ->where('p.deleted', 0)
                ->limit(8000)
                ->get(['lk.local_device_id', 'lk.remote_device_id', 'lk.local_port_id', 'p.ifName', 'p.ifOperStatus']);

            $links = [];
            foreach ($linkRows as $lr) {
                $links[] = [
                    'local_device_id' => (int) $lr->local_device_id,
                    'remote_device_id' => (int) $lr->remote_device_id,
                    'local_port_id' => (int) $lr->local_port_id,
                    'ifName' => (string) ($lr->ifName ?? ''),
                    'ifOperStatus' => (string) ($lr->ifOperStatus ?? 'up'),
                ];
            }

            return self::evaluateUplinkRedundancy($devices, $links);
        } catch (Throwable) {
            return ['total' => 0, 'critical' => 0, 'warning' => 0, 'has_telemetry' => false, 'items' => []];
        }
    }

    /**
     * Load normalized LibreNMS state sensors matching description patterns.
     *
     * @param array<int, int>|null $allowedLocationIds
     * @param array<int, int>|null $allowedDeviceIds
     * @param array<int, string> $likePatterns
     * @return array<int, array<string, mixed>>
     */
    /**
     * Load raw LibreNMS state sensors joined with `state_translations` for SensorHealthNormalizer.
     *
     * @param array<int, int>|null $allowedLocationIds
     * @param array<int, int>|null $allowedDeviceIds
     * @param array<int, string> $likePatterns
     * @return array<int, array<string, mixed>>
     */
    private function loadRawStateSensors(?array $allowedLocationIds, ?array $allowedDeviceIds, array $likePatterns): array
    {
        if (! Schema::hasTable('sensors')) {
            return [];
        }

        $q = DB::table('sensors as s')
            ->join('devices as d', 'd.device_id', '=', 's.device_id')
            ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
            ->leftJoin('sensors_to_state_indexes as stsi', 'stsi.sensor_id', '=', 's.sensor_id')
            ->leftJoin('state_translations as st', function ($j): void {
                $j->on('st.state_index_id', '=', 'stsi.state_index_id')
                    ->on('st.state_value', '=', 's.sensor_current');
            })
            ->where('s.sensor_deleted', 0)
            ->where('s.sensor_class', 'state')
            ->where('d.disabled', 0)
            ->where('d.ignore', 0)
            ->where(function ($w) use ($likePatterns): void {
                foreach ($likePatterns as $pat) {
                    $w->orWhere('s.sensor_descr', 'like', $pat)
                        ->orWhere('s.sensor_type', 'like', $pat);
                }
            })
            ->select([
                's.sensor_id', 's.device_id', 'd.hostname', 'd.os', 'd.location_id', 'l.location',
                's.sensor_descr', 's.sensor_type', 's.sensor_current',
                'st.state_generic_value', 'st.state_descr',
            ]);
        $this->applyScope($q, $allowedLocationIds, $allowedDeviceIds);

        $out = [];
        foreach ($q->limit(3000)->get() as $r) {
            $out[] = [
                'sensor_id' => (int) $r->sensor_id,
                'device_id' => (int) $r->device_id,
                'hostname' => (string) $r->hostname,
                'os' => (string) ($r->os ?? ''),
                'location_id' => (int) ($r->location_id ?? 0),
                'site' => (string) ($r->location ?? 'Unassigned'),
                'sensor_descr' => (string) ($r->sensor_descr ?? ''),
                'sensor_type' => (string) ($r->sensor_type ?? ''),
                'sensor_current' => $r->sensor_current,
                'state_generic_value' => $r->state_generic_value,
                'state_descr' => (string) ($r->state_descr ?? ''),
            ];
        }

        return $out;
    }

    /**
     * @param \Illuminate\Database\Query\Builder $q
     * @param array<int, int>|null $allowedLocationIds
     * @param array<int, int>|null $allowedDeviceIds
     */
    private function applyScope(object $q, ?array $allowedLocationIds, ?array $allowedDeviceIds): void
    {
        if ($allowedLocationIds !== null) {
            $q->whereIn('d.location_id', $allowedLocationIds === [] ? [-1] : $allowedLocationIds);
        }
        if ($allowedDeviceIds !== null) {
            $q->whereIn('d.device_id', $allowedDeviceIds === [] ? [-1] : $allowedDeviceIds);
        }
    }
}
