<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

use App\Models\Plugin;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 5.4 Authoritative Configuration Compliance (Nautobot Golden Config + Oxidized).
 *
 * Uses Nautobot Golden Config (`/api/plugins/golden-config/config-compliance/`) as the
 * authoritative compliance engine rather than duplicating a rule engine inside Ops Hub,
 * enriched with Oxidized backup freshness (`OxidizedBackupService`) and LibreNMS device
 * inventory context.
 *
 * When Nautobot Golden Config is not installed or unreachable, clearly reports that state
 * and surfaces factual LibreNMS + Oxidized telemetry baseline checks (SNMPv3 vs legacy SNMP,
 * Oxidized backup coverage, firmware standardization) without misrepresenting them as
 * full Golden Config compliance.
 */
final class ConfigComplianceService
{
    public const STATE_COMPLIANT = 'compliant';
    public const STATE_NON_COMPLIANT = 'non_compliant';
    public const STATE_NOT_APPLICABLE = 'not_applicable';
    public const STATE_UNKNOWN = 'unknown';

    /**
     * Explicit 4-state compliance classifier (4.11): never coerces null/missing data into non-compliant.
     *
     * @param array<string, mixed> $row
     */
    public static function classifyComplianceState(array $row): string
    {
        if (array_key_exists('compliance', $row)) {
            if ($row['compliance'] === true || $row['compliance'] === 1 || $row['compliance'] === 'true') {
                return self::STATE_COMPLIANT;
            }
            if ($row['compliance'] === false || $row['compliance'] === 0 || $row['compliance'] === 'false') {
                return self::STATE_NON_COMPLIANT;
            }
        }
        $rawStatus = strtolower(trim((string) ($row['status'] ?? $row['state'] ?? '')));
        if ($rawStatus === 'not_applicable' || $rawStatus === 'n/a' || ! empty($row['not_applicable'])) {
            return self::STATE_NOT_APPLICABLE;
        }

        return self::STATE_UNKNOWN;
    }

    /** Canonical policy catalog surfaced in the Compliance view. */
    public const POLICY_CATALOG = [
        'ntp' => ['label' => 'NTP servers configured', 'keywords' => ['ntp', 'clock', 'time']],
        'radius' => ['label' => 'Dual RADIUS / AAA servers', 'keywords' => ['radius', 'aaa', 'tacacs', 'ise', 'clearpass']],
        'snmpv3' => ['label' => 'SNMPv3 enabled', 'keywords' => ['snmpv3', 'snmp-v3', 'snmp_v3', 'snmp']],
        'legacy_snmp' => ['label' => 'Legacy SNMP disabled', 'keywords' => ['snmpv2', 'snmpv1', 'legacy-snmp', 'community']],
        'ssh_telnet' => ['label' => 'SSH enabled & Telnet disabled', 'keywords' => ['ssh', 'telnet', 'vty', 'transport', 'line']],
        'mgmt_vlan' => ['label' => 'Standard management VLAN', 'keywords' => ['mgmt', 'management', 'vlan']],
        'stp' => ['label' => 'STP parameters & protection', 'keywords' => ['stp', 'spanning', 'bpdu', 'rootguard']],
        'nac' => ['label' => 'NAC / 802.1X on access ports', 'keywords' => ['nac', 'dot1x', '802.1x', 'mab', 'authentication']],
        'syslog' => ['label' => 'Syslog / logging configuration', 'keywords' => ['syslog', 'logging', 'graylog', 'log']],
        'firmware' => ['label' => 'Firmware compliance', 'keywords' => ['firmware', 'software', 'image', 'version', 'os']],
        'hardening' => ['label' => 'Switch hardening baseline', 'keywords' => ['harden', 'security', 'banner', 'acl', 'copp', 'storm', 'dhcp-snoop', 'arp-inspect']],
    ];

    public function __construct(
        private readonly OxidizedBackupService $oxidized = new OxidizedBackupService(),
    ) {}

    /**
     * Load global or site-scoped configuration compliance overview.
     *
     * @param array<int, int>|null $allowedLocationIds
     * @param array<int, int>|null $allowedDeviceIds
     * @return array<string, mixed>
     */
    public function getComplianceOverview(
        ?array $allowedLocationIds = null,
        ?array $allowedDeviceIds = null,
        ?int $filterLocationId = null,
    ): array {
        $devices = $this->loadScopedDevices($allowedLocationIds, $allowedDeviceIds, $filterLocationId);
        $oxIndex = $this->oxidized->loadIndex();
        $gcFetch = $this->fetchGoldenConfigCompliance();

        return self::assembleComplianceReport($devices, $gcFetch, $oxIndex);
    }

    /**
     * Pure compliance aggregation & normalization function (unit-testable).
     *
     * @param array<int, array<string, mixed>> $devices
     * @param array{configured:bool, installed:bool, base_url:string, error:?string, items:array<int, array<string, mixed>>} $gcFetch
     * @param array<string, mixed> $oxIndex
     * @return array<string, mixed>
     */
    public static function assembleComplianceReport(array $devices, array $gcFetch, array $oxIndex): array
    {
        // Build hostname lookup maps (FQDN & shortname -> device record)
        $devByName = [];
        $devById = [];
        foreach ($devices as $d) {
            $did = (int) ($d['device_id'] ?? 0);
            $hn = strtolower(trim((string) ($d['hostname'] ?? '')));
            $sys = strtolower(trim((string) ($d['sysName'] ?? '')));
            $devById[$did] = $d;
            if ($hn !== '') {
                $devByName[$hn] = $d;
                $short = explode('.', $hn)[0];
                if ($short !== '' && ! isset($devByName[$short])) {
                    $devByName[$short] = $d;
                }
            }
            if ($sys !== '' && ! isset($devByName[$sys])) {
                $devByName[$sys] = $d;
                $shortSys = explode('.', $sys)[0];
                if ($shortSys !== '' && ! isset($devByName[$shortSys])) {
                    $devByName[$shortSys] = $d;
                }
            }
        }

        // Index Oxidized freshness per device
        $oxByDeviceId = [];
        $oxSummary = ['ok' => 0, 'stale' => 0, 'failed' => 0, 'missing' => 0, 'changed_24h' => 0];
        $oxNodes = (array) ($oxIndex['nodes'] ?? []);
        $oxConfigured = ! empty($oxIndex['configured']);

        foreach ($devices as $d) {
            $did = (int) $d['device_id'];
            $hn = strtolower(trim((string) ($d['hostname'] ?? '')));
            $short = explode('.', $hn)[0];
            $node = $oxNodes[$hn] ?? ($short !== '' ? ($oxNodes[$short] ?? null) : null);
            if ($node === null) {
                $oxByDeviceId[$did] = ['status' => 'missing', 'age_hours' => null, 'changed_24h' => false];
                $oxSummary['missing']++;
            } else {
                $st = (string) ($node['status'] ?? 'ok');
                $oxByDeviceId[$did] = [
                    'status' => $st,
                    'age_hours' => $node['age_hours'] ?? null,
                    'changed_24h' => ! empty($node['changed_24h']),
                ];
                if (isset($oxSummary[$st])) {
                    $oxSummary[$st]++;
                }
                if (! empty($node['changed_24h'])) {
                    $oxSummary['changed_24h']++;
                }
            }
        }

        $gcInstalled = ! empty($gcFetch['installed']);
        $gcBaseUrl = rtrim((string) ($gcFetch['base_url'] ?? ''), '/');
        $gcItems = (array) ($gcFetch['items'] ?? []);

        // Authoritative path: Nautobot Golden Config is installed and returned compliance rows
        if ($gcInstalled && $gcItems !== []) {
            $policies = [];
            $deviceStates = [];
            $totalChecks = 0;
            $compliantChecks = 0;

            foreach ($gcItems as $row) {
                $rawDev = $row['device'] ?? null;
                $devName = strtolower(trim((string) (is_array($rawDev) ? ($rawDev['name'] ?? $rawDev['display'] ?? '') : $rawDev)));
                $devUuid = is_array($rawDev) ? (string) ($rawDev['id'] ?? '') : '';
                if ($devName === '') {
                    continue;
                }
                $shortDev = explode('.', $devName)[0];
                $matchedDev = $devByName[$devName] ?? $devByName[$shortDev] ?? null;

                // Enforce scope: only include devices in the user's authorized LibreNMS scope
                if ($devices !== [] && $matchedDev === null) {
                    continue;
                }

                $did = $matchedDev !== null ? (int) $matchedDev['device_id'] : 0;
                $hostname = $matchedDev !== null ? (string) $matchedDev['hostname'] : $devName;
                $site = $matchedDev !== null ? (string) ($matchedDev['site'] ?? 'Unassigned') : 'Nautobot';
                $locId = $matchedDev !== null ? (int) ($matchedDev['location_id'] ?? 0) : 0;

                $featureRaw = (string) ($row['rule']['feature']['name'] ?? $row['rule']['name'] ?? $row['rule']['display'] ?? 'Policy');
                $ruleName = (string) ($row['rule']['name'] ?? $featureRaw);
                $state = self::classifyComplianceState($row);
                $isCompliant = $state === self::STATE_COMPLIANT;
                $missing = trim((string) ($row['missing'] ?? ''));
                $extra = trim((string) ($row['extra'] ?? ''));

                $policyKey = self::classifyPolicyKey($featureRaw.' '.$ruleName);
                $policyLabel = self::POLICY_CATALOG[$policyKey]['label'] ?? $featureRaw;

                if (! isset($policies[$policyKey])) {
                    $policies[$policyKey] = [
                        'key' => $policyKey,
                        'label' => $policyLabel,
                        'feature_name' => $featureRaw,
                        'total' => 0,
                        'compliant' => 0,
                        'non_compliant' => 0,
                        'not_applicable' => 0,
                        'unknown' => 0,
                        'pct' => 100.0,
                    ];
                }
                if ($state === self::STATE_COMPLIANT) {
                    $policies[$policyKey]['total']++;
                    $policies[$policyKey]['compliant']++;
                    $totalChecks++;
                    $compliantChecks++;
                } elseif ($state === self::STATE_NON_COMPLIANT) {
                    $policies[$policyKey]['total']++;
                    $policies[$policyKey]['non_compliant']++;
                    $totalChecks++;
                } elseif ($state === self::STATE_NOT_APPLICABLE) {
                    $policies[$policyKey]['not_applicable']++;
                } else {
                    $policies[$policyKey]['unknown']++;
                }

                $dKey = $did > 0 ? 'id:'.$did : 'name:'.$devName;
                if (! isset($deviceStates[$dKey])) {
                    $deviceStates[$dKey] = [
                        'device_id' => $did,
                        'hostname' => $hostname,
                        'location_id' => $locId,
                        'site' => $site,
                        'nautobot_uuid' => $devUuid,
                        'ui_url' => $gcBaseUrl !== ''
                            ? ($devUuid !== ''
                                ? $gcBaseUrl.'/plugins/golden-config/config-compliance/overview/?device_id='.rawurlencode($devUuid)
                                : $gcBaseUrl.'/plugins/golden-config/config-compliance/overview/?q='.rawurlencode($hostname))
                            : '',
                        'compliant_rules' => 0,
                        'non_compliant_rules' => 0,
                        'failed_policies' => [],
                        'diff_preview' => '',
                        'oxidized' => $oxByDeviceId[$did] ?? ['status' => 'missing', 'age_hours' => null, 'changed_24h' => false],
                    ];
                }
                if ($isCompliant) {
                    $deviceStates[$dKey]['compliant_rules']++;
                } else {
                    $deviceStates[$dKey]['non_compliant_rules']++;
                    if (! in_array($featureRaw, $deviceStates[$dKey]['failed_policies'], true)) {
                        $deviceStates[$dKey]['failed_policies'][] = $featureRaw;
                    }
                    if ($deviceStates[$dKey]['diff_preview'] === '' && ($missing !== '' || $extra !== '')) {
                        $snippet = $missing !== '' ? 'Missing: '.mb_substr($missing, 0, 110) : 'Extra: '.mb_substr($extra, 0, 110);
                        $deviceStates[$dKey]['diff_preview'] = $snippet;
                    }
                }
            }

            foreach ($policies as &$p) {
                $p['pct'] = $p['total'] > 0 ? round(($p['compliant'] / $p['total']) * 100, 1) : 100.0;
            }
            unset($p);
            uasort($policies, static fn (array $a, array $b): int => $b['non_compliant'] <=> $a['non_compliant']);

            $devicesCompliant = 0;
            $nonCompliantList = [];
            foreach ($deviceStates as $ds) {
                if ($ds['non_compliant_rules'] === 0) {
                    $devicesCompliant++;
                } else {
                    $nonCompliantList[] = $ds;
                }
            }
            usort($nonCompliantList, static fn (array $a, array $b): int => $b['non_compliant_rules'] <=> $a['non_compliant_rules']);

            return [
                'source' => 'nautobot_golden_config',
                'source_label' => 'Nautobot Golden Config (Authoritative) + Oxidized',
                'nautobot_configured' => true,
                'golden_config_installed' => true,
                'nautobot_ui_url' => $gcBaseUrl !== '' ? $gcBaseUrl.'/plugins/golden-config/config-compliance/overview/' : '',
                'oxidized_configured' => $oxConfigured,
                'is_incomplete' => ! empty($gcFetch['is_incomplete']),
                'pages_fetched' => (int) ($gcFetch['pages_fetched'] ?? 1),
                'error' => $gcFetch['error'] ?? null,
                'summary' => [
                    'compliance_pct' => $totalChecks > 0 ? round(($compliantChecks / $totalChecks) * 100, 1) : 100.0,
                    'total_rules_checked' => $totalChecks,
                    'compliant_rules' => $compliantChecks,
                    'non_compliant_rules' => $totalChecks - $compliantChecks,
                    'not_applicable_rules' => array_sum(array_column($policies, 'not_applicable')),
                    'unknown_rules' => array_sum(array_column($policies, 'unknown')),
                    'devices_evaluated' => count($deviceStates),
                    'devices_compliant' => $devicesCompliant,
                    'devices_non_compliant' => count($nonCompliantList),
                    'oxidized' => $oxSummary,
                ],
                'policies' => array_values($policies),
                'non_compliant_devices' => array_slice($nonCompliantList, 0, 50),
                'total_non_compliant_devices' => count($nonCompliantList),
            ];
        }

        // Fallback path: Nautobot Golden Config plugin not detected — report honestly and surface factual LibreNMS + Oxidized telemetry checks
        return self::buildTelemetryBaselineReport($devices, $oxByDeviceId, $oxSummary, $oxConfigured, $gcFetch);
    }

    /**
     * Map a Nautobot Golden Config feature/rule name to a canonical policy key.
     */
    public static function classifyPolicyKey(string $featureText): string
    {
        $lower = strtolower($featureText);
        // Check legacy_snmp before snmpv3 so v1/v2c rules don't collapse into snmpv3
        foreach (['legacy_snmp', 'snmpv3', 'ntp', 'radius', 'ssh_telnet', 'mgmt_vlan', 'stp', 'nac', 'syslog', 'firmware', 'hardening'] as $key) {
            foreach (self::POLICY_CATALOG[$key]['keywords'] as $kw) {
                if (str_contains($lower, $kw)) {
                    return $key;
                }
            }
        }

        return 'custom_'.substr(md5($lower), 0, 8);
    }

    /**
     * Factual telemetry baseline when Nautobot Golden Config is not installed/configured.
     *
     * @param array<int, array<string, mixed>> $devices
     * @param array<int, array<string, mixed>> $oxByDeviceId
     * @param array<string, int> $oxSummary
     * @param array<string, mixed> $gcFetch
     * @return array<string, mixed>
     */
    private static function buildTelemetryBaselineReport(
        array $devices,
        array $oxByDeviceId,
        array $oxSummary,
        bool $oxConfigured,
        array $gcFetch,
    ): array {
        $totalDevs = count($devices);
        $snmpv3Ok = 0;
        $legacySnmpOff = 0;
        $oxFreshOk = 0;
        $firmwareOk = 0;

        // Determine dominant firmware version per hardware model for drift visibility
        $fwByHw = [];
        foreach ($devices as $d) {
            $hw = trim((string) ($d['hardware'] ?? ''));
            $ver = trim((string) ($d['version'] ?? ''));
            if ($hw !== '' && $ver !== '') {
                $fwByHw[$hw][$ver] = ($fwByHw[$hw][$ver] ?? 0) + 1;
            }
        }
        $dominantFw = [];
        foreach ($fwByHw as $hw => $counts) {
            arsort($counts);
            $dominantFw[$hw] = (string) array_key_first($counts);
        }

        $nonCompliant = [];
        foreach ($devices as $d) {
            $did = (int) $d['device_id'];
            $snmpVer = strtolower(trim((string) ($d['snmpver'] ?? '')));
            $isV3 = $snmpVer === 'v3';
            $isLegacy = in_array($snmpVer, ['v1', 'v2c'], true);
            $ox = $oxByDeviceId[$did] ?? ['status' => 'missing', 'age_hours' => null, 'changed_24h' => false];
            $oxOk = ! $oxConfigured || ($ox['status'] === 'ok');

            $hw = trim((string) ($d['hardware'] ?? ''));
            $ver = trim((string) ($d['version'] ?? ''));
            $fwMatch = $hw === '' || $ver === '' || ($dominantFw[$hw] ?? $ver) === $ver;

            if ($isV3) {
                $snmpv3Ok++;
            }
            if (! $isLegacy) {
                $legacySnmpOff++;
            }
            if ($oxOk) {
                $oxFreshOk++;
            }
            if ($fwMatch) {
                $firmwareOk++;
            }

            $failed = [];
            if ($isLegacy) {
                $failed[] = 'Legacy SNMP ('.$snmpVer.')';
            }
            if ($oxConfigured && ! $oxOk) {
                $failed[] = 'Oxidized backup ('.$ox['status'].')';
            }
            if (! $fwMatch) {
                $failed[] = 'Firmware drift ('.$ver.' vs '.$dominantFw[$hw].')';
            }

            if ($failed !== []) {
                $nonCompliant[] = [
                    'device_id' => $did,
                    'hostname' => (string) $d['hostname'],
                    'location_id' => (int) ($d['location_id'] ?? 0),
                    'site' => (string) ($d['site'] ?? 'Unassigned'),
                    'nautobot_uuid' => '',
                    'ui_url' => '/device/device='.$did,
                    'compliant_rules' => 3 - min(3, count($failed)),
                    'non_compliant_rules' => count($failed),
                    'failed_policies' => $failed,
                    'diff_preview' => '',
                    'oxidized' => $ox,
                ];
            }
        }

        $policies = [
            [
                'key' => 'snmpv3',
                'label' => 'SNMPv3 enabled (LibreNMS telemetry)',
                'feature_name' => 'SNMPv3',
                'total' => $totalDevs,
                'compliant' => $snmpv3Ok,
                'non_compliant' => max(0, $totalDevs - $snmpv3Ok),
                'pct' => $totalDevs > 0 ? round(($snmpv3Ok / $totalDevs) * 100, 1) : 100.0,
            ],
            [
                'key' => 'legacy_snmp',
                'label' => 'Legacy SNMPv1/v2c disabled',
                'feature_name' => 'Legacy SNMP',
                'total' => $totalDevs,
                'compliant' => $legacySnmpOff,
                'non_compliant' => max(0, $totalDevs - $legacySnmpOff),
                'pct' => $totalDevs > 0 ? round(($legacySnmpOff / $totalDevs) * 100, 1) : 100.0,
            ],
            [
                'key' => 'firmware',
                'label' => 'Firmware version consistency (per platform)',
                'feature_name' => 'Firmware',
                'total' => $totalDevs,
                'compliant' => $firmwareOk,
                'non_compliant' => max(0, $totalDevs - $firmwareOk),
                'pct' => $totalDevs > 0 ? round(($firmwareOk / $totalDevs) * 100, 1) : 100.0,
            ],
        ];

        if ($oxConfigured) {
            $policies[] = [
                'key' => 'oxidized',
                'label' => 'Oxidized config backup fresh (< 24h)',
                'feature_name' => 'Config Backup',
                'total' => $totalDevs,
                'compliant' => $oxFreshOk,
                'non_compliant' => max(0, $totalDevs - $oxFreshOk),
                'pct' => $totalDevs > 0 ? round(($oxFreshOk / $totalDevs) * 100, 1) : 100.0,
            ];
        }

        $totalChecks = array_sum(array_column($policies, 'total'));
        $okChecks = array_sum(array_column($policies, 'compliant'));
        $baseUrl = rtrim((string) ($gcFetch['base_url'] ?? ''), '/');

        return [
            'source' => 'telemetry_baseline',
            'source_label' => 'LibreNMS + Oxidized Baseline (Enable Nautobot Golden Config for full policy compliance)',
            'nautobot_configured' => ! empty($gcFetch['configured']),
            'golden_config_installed' => false,
            'nautobot_ui_url' => $baseUrl !== '' ? $baseUrl.'/plugins/golden-config/config-compliance/overview/' : '',
            'oxidized_configured' => $oxConfigured,
            'error' => $gcFetch['error'] ?? null,
            'summary' => [
                'compliance_pct' => $totalChecks > 0 ? round(($okChecks / $totalChecks) * 100, 1) : 100.0,
                'total_rules_checked' => $totalChecks,
                'compliant_rules' => $okChecks,
                'non_compliant_rules' => $totalChecks - $okChecks,
                'devices_evaluated' => $totalDevs,
                'devices_compliant' => max(0, $totalDevs - count($nonCompliant)),
                'devices_non_compliant' => count($nonCompliant),
                'oxidized' => $oxSummary,
            ],
            'policies' => $policies,
            'non_compliant_devices' => array_slice($nonCompliant, 0, 50),
            'total_non_compliant_devices' => count($nonCompliant),
        ];
    }

    /**
     * Load LibreNMS devices within the user's RBAC & site scope.
     *
     * @param array<int, int>|null $allowedLocationIds
     * @param array<int, int>|null $allowedDeviceIds
     * @return array<int, array<string, mixed>>
     */
    private function loadScopedDevices(?array $allowedLocationIds, ?array $allowedDeviceIds, ?int $filterLocationId): array
    {
        try {
            $hasLegacySnmp = SiteAggregatorService::hasDevicesSnmpVerColumn();
            $cols = ['d.device_id', 'd.hostname', 'd.sysName', 'd.os', 'd.hardware', 'd.version', 'd.location_id', 'l.location'];
            if ($hasLegacySnmp) {
                $cols[] = 'd.snmpver';
            }

            $q = DB::table('devices as d')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('d.disabled', 0)
                ->where('d.ignore', 0)
                ->select($cols);

            if ($filterLocationId !== null && $filterLocationId > 0) {
                if ($allowedLocationIds !== null && ! in_array($filterLocationId, $allowedLocationIds, true)) {
                    return [];
                }
                $q->where('d.location_id', $filterLocationId);
            } elseif ($allowedLocationIds !== null) {
                $q->whereIn('d.location_id', $allowedLocationIds === [] ? [-1] : $allowedLocationIds);
            }

            if ($allowedDeviceIds !== null) {
                $q->whereIn('d.device_id', $allowedDeviceIds === [] ? [-1] : $allowedDeviceIds);
            }

            $out = [];
            $deviceIds = [];
            $legacySnmpMap = [];
            foreach ($q->limit(5000)->get() as $r) {
                $did = (int) $r->device_id;
                $deviceIds[] = $did;
                $ver = $hasLegacySnmp ? (string) ($r->snmpver ?? '') : '';
                if ($ver !== '') {
                    $legacySnmpMap[$did] = $ver;
                }
                $out[] = [
                    'device_id' => $did,
                    'hostname' => (string) $r->hostname,
                    'sysName' => (string) ($r->sysName ?? ''),
                    'os' => (string) ($r->os ?? ''),
                    'hardware' => (string) ($r->hardware ?? ''),
                    'version' => (string) ($r->version ?? ''),
                    'snmpver' => $ver,
                    'location_id' => (int) ($r->location_id ?? 0),
                    'site' => (string) ($r->location ?? 'Unassigned'),
                ];
            }

            if ($deviceIds !== []) {
                $resolvedSnmp = SiteAggregatorService::resolveSnmpVersions($deviceIds, $legacySnmpMap)['versions'];
                foreach ($out as &$dev) {
                    $did = (int) $dev['device_id'];
                    if (isset($resolvedSnmp[$did])) {
                        $dev['snmpver'] = $resolvedSnmp[$did];
                    }
                }
                unset($dev);
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Fetch Nautobot Golden Config compliance records (cached 10 minutes).
     *
     * @return array{configured:bool, installed:bool, base_url:string, error:?string, items:array<int, array<string, mixed>>}
     */
    private function fetchGoldenConfigCompliance(): array
    {
        $cfg = $this->resolveNautobotConfig();
        if ($cfg['url'] === '' || $cfg['token'] === '') {
            return [
                'configured' => false,
                'installed' => false,
                'base_url' => $cfg['url'],
                'error' => null,
                'items' => [],
            ];
        }

        $cacheKey = 'ops_hub:nautobot_golden_config:'.md5($cfg['url']);

        try {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }
        } catch (Throwable) {
            // Continue uncached
        }

        $items = [];
        $installed = false;
        $error = null;
        $nextUrl = rtrim($cfg['url'], '/').'/api/plugins/golden-config/config-compliance/?depth=1&limit=250';
        $pages = 0;
        $maxPages = 100; // Up to 25,000 compliance records (4.11)
        $maxRecords = 25000;

        while ($nextUrl !== '' && $pages < $maxPages && count($items) < $maxRecords) {
            $pages++;
            $res = $this->httpGetJson($nextUrl, $cfg['token'], $cfg['verify_ssl']);
            if ($res['status'] === 404 || $res['status'] === 405) {
                $installed = false;
                $error = null;
                $nextUrl = '';
                break;
            }
            if ($res['status'] < 200 || $res['status'] >= 300 || ! is_array($res['json'])) {
                $error = $res['error'] ?? ('HTTP '.$res['status']);
                break;
            }

            $installed = true;
            $batch = $res['json']['results'] ?? [];
            if (is_array($batch)) {
                foreach ($batch as $row) {
                    if (is_array($row)) {
                        $items[] = $row;
                    }
                }
            }
            $nextUrl = is_string($res['json']['next'] ?? null) ? trim($res['json']['next']) : '';
        }

        $isIncomplete = $nextUrl !== '' || $error !== null;

        $payload = [
            'configured' => true,
            'installed' => $installed,
            'base_url' => rtrim($cfg['url'], '/'),
            'error' => $error,
            'items' => $items,
            'pages_fetched' => $pages,
            'is_incomplete' => $isIncomplete,
        ];

        try {
            Cache::put($cacheKey, $payload, $installed ? 600 : 300);
        } catch (Throwable) {
            // Non-fatal
        }

        return $payload;
    }

    /** @return array{url:string, token:string, verify_ssl:bool} */
    private function resolveNautobotConfig(): array
    {
        $url = '';
        $token = '';
        $verifySsl = true;

        try {
            if (class_exists(Plugin::class)) {
                $p = Plugin::where('plugin_name', 'nautobot')->first();
                $s = is_array($p?->settings) ? $p->settings : [];
                $url = trim((string) ($s['url'] ?? ''));
                if (isset($s['verify_ssl'])) {
                    $verifySsl = (bool) $s['verify_ssl'];
                }
                if (! empty($s['token_encrypted']) && is_string($s['token_encrypted'])) {
                    try {
                        $token = trim(Crypt::decryptString($s['token_encrypted']));
                    } catch (Throwable) {
                        $token = '';
                    }
                } elseif (! empty($s['token']) && is_string($s['token'])) {
                    $token = trim($s['token']);
                }
            }
        } catch (Throwable) {
            // Fallback to config/env
        }

        if ($url === '') {
            $url = trim((string) (config('nautobot.url') ?: getenv('NAUTOBOT_URL') ?: ''));
        }
        if ($token === '') {
            $token = trim((string) (config('nautobot.token') ?: getenv('NAUTOBOT_TOKEN') ?: ''));
        }

        return ['url' => rtrim($url, '/'), 'token' => $token, 'verify_ssl' => $verifySsl];
    }

    /** @return array{status:int, json:?array<string, mixed>, error:?string} */
    private function httpGetJson(string $url, string $token, bool $verifySsl): array
    {
        if (! function_exists('curl_init')) {
            return ['status' => 0, 'json' => null, 'error' => 'cURL unavailable'];
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return ['status' => 0, 'json' => null, 'error' => 'cURL init failed'];
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 6,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => $verifySsl,
            CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Authorization: Token '.$token,
            ],
        ]);

        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        unset($ch); // PHP 8.5 safe

        if (! is_string($body) || $body === '') {
            return ['status' => $status, 'json' => null, 'error' => $err !== '' ? $err : 'Empty response'];
        }

        $decoded = json_decode($body, true);

        return ['status' => $status, 'json' => is_array($decoded) ? $decoded : null, 'error' => null];
    }
}
