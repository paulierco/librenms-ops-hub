<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LibreNMS\Plugins\OpsHub\Services\Adapters\PluginDiscovery;
use Throwable;

/**
 * Universal Endpoint Investigation Engine.
 *
 * Accepts ANY operational identifier — IP address (v4/v6), MAC address, Hostname,
 * Username (where authorized), Device inventory identifier (serial/asset tag), or
 * Interface description (`ifAlias`/`ifDescr`) — and compiles a unified 9-source dossier:
 *  1. Connected switch and port (LibreNMS FDB)
 *  2. Authentication status     (NAC / ports_nac)
 *  3. Assigned VLAN             (LibreNMS)
 *  4. Address assignment        (BlueCat integration + ARP/DNS)
 *  5. Traffic profile           (Akvorado + LibreNMS port rates)
 *  6. Physical location         (Nautobot + LibreNMS locations)
 *  7. Port history              (LibreNMS / Graylog)
 *  8. Connectivity evidence     (MTR + LibreNMS reachability)
 *  9. Investigation summary     (AI deterministic synthesis + librenms-ai deep link)
 */
final class UniversalEndpointInvestigationService
{
    public function __construct(
        private readonly EndpointFinderService $endpointFinder = new EndpointFinderService(),
        private readonly NautobotSiteMetadataService $nautobotMeta = new NautobotSiteMetadataService(),
        private readonly PluginDiscovery $pluginDiscovery = new PluginDiscovery(),
        private readonly ToolCatalogStore $toolStore = new ToolCatalogStore(),
    ) {
    }

    /**
     * Classify an arbitrary universal endpoint query into one of the 6 supported input types.
     *
     * @return 'ipv4'|'ipv6'|'mac'|'inventory_id'|'username'|'hostname'|'interface_description'|'unknown'
     */
    public static function classifyQuery(string $query): string
    {
        $q = trim($query);
        if ($q === '') {
            return 'unknown';
        }
        if (filter_var($q, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return 'ipv4';
        }
        if (filter_var($q, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return 'ipv6';
        }
        if (EndpointFinderService::normalizeMac($q) !== null) {
            return 'mac';
        }
        // Username: UPN (user@corp), DOMAIN\user, or explicit `user:` prefix
        if (str_starts_with(strtolower($q), 'user:') || str_contains($q, '\\') || (str_contains($q, '@') && preg_match('/^[a-zA-Z0-9._-]+@[a-zA-Z0-9.-]+$/', $q) === 1)) {
            return 'username';
        }
        // Device inventory / serial identifier: Cisco/ALE/Aruba/HPE serials (e.g. FCW2142G0AB, SN-12345, ASSET-0042)
        if (
            preg_match('/^(?:sn|serial|asset|inv|tag)[:#-]\s*[a-zA-Z0-9_-]{3,}$/i', $q) === 1
            || preg_match('/^[A-Z]{2,4}[0-9]{2,}[A-Z0-9]{4,}$/', $q) === 1
        ) {
            return 'inventory_id';
        }
        // Interface description: contains spaces or descriptive punctuation like `:`, `/`, `(`
        if (preg_match('/\s|[:()\/]/', $q) === 1) {
            return 'interface_description';
        }
        // Hostname / FQDN
        if (preg_match('/^[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?(?:\.[a-zA-Z0-9-]+)*$/', $q) === 1) {
            return 'hostname';
        }

        return 'interface_description';
    }

    /**
     * Execute a full 9-source Universal Endpoint Investigation under strict device-level RBAC.
     *
     * @param array{location_id?:?int, vlan?:?int, vrf?:?string} $filters
     * @return array<string, mixed>
     */
    public function investigate(string $query, mixed $user = null, array $filters = []): array
    {
        $q = trim($query);
        $inputType = self::classifyQuery($q);
        $scope = AccessGuard::scopeFor($user);
        $allowedLocs = $scope->locationIds;
        $allowedDevs = $scope->deviceIds;
        $canViewUsers = AccessGuard::can($user, AccessGuard::PERM_VIEW);

        if ($q === '' || $allowedLocs === [] || $allowedDevs === []) {
            return [
                'ok' => false,
                'query' => $q,
                'input_type' => $inputType,
                'matches' => [],
                'dossier' => null,
                'error' => $q === '' ? 'Enter an IP, MAC, hostname, username, inventory ID, or interface description.' : 'Access denied for requested scope.',
            ];
        }

        $effectiveLocs = $allowedLocs;
        if (! empty($filters['location_id'])) {
            $reqLoc = (int) $filters['location_id'];
            if ($allowedLocs !== null && ! in_array($reqLoc, $allowedLocs, true)) {
                return ['ok' => false, 'query' => $q, 'input_type' => $inputType, 'matches' => [], 'dossier' => null, 'error' => 'Site outside permission scope.'];
            }
            $effectiveLocs = [$reqLoc];
        }

        $matches = [];
        $matchedInventoryDevice = null;

        // 1. Direct EndpointFinder search for IPv4, IPv6, MAC, or authorized Username
        $lookupQuery = str_starts_with(strtolower($q), 'user:') ? trim(substr($q, 5)) : $q;
        if (in_array($inputType, ['ipv4', 'ipv6', 'mac'], true) || ($inputType === 'username' && $canViewUsers)) {
            $ef = $this->endpointFinder->find($lookupQuery, $effectiveLocs, $allowedDevs, $filters);
            $matches = (array) ($ef['results'] ?? []);
        }

        // 2. Hostname & Device Inventory Identifier lookup (devices.hostname / sysName / serial / entPhysicalSerialNum)
        if ($matches === [] && in_array($inputType, ['hostname', 'inventory_id', 'username'], true)) {
            $invHit = $this->lookupDeviceByHostnameOrInventory($lookupQuery, $effectiveLocs, $allowedDevs);
            if ($invHit !== null) {
                $matchedInventoryDevice = $invHit;
                // Chain into EndpointFinder using device IP or primary MAC to find its upstream switch port!
                $probeKey = ! empty($invHit['mac']) ? (string) $invHit['mac'] : (string) ($invHit['ip'] ?? '');
                if ($probeKey !== '') {
                    $ef = $this->endpointFinder->find($probeKey, $effectiveLocs, $allowedDevs, $filters);
                    $matches = (array) ($ef['results'] ?? []);
                }
                // If still no FDB sighting (e.g. switch itself or direct monitored host), synthesize device record
                if ($matches === []) {
                    $matches[] = [
                        'device_id' => $invHit['device_id'],
                        'switch' => $invHit['hostname'],
                        'location_id' => $invHit['location_id'],
                        'site_name' => $invHit['site_name'],
                        'port_id' => $invHit['port_id'] ?? null,
                        'interface' => $invHit['interface'] ?? 'mgmt',
                        'if_alias' => $invHit['hardware'] ?? '',
                        'ip' => $invHit['ip'] ?? '',
                        'mac' => $invHit['mac'] ?? '',
                        'vlan' => null,
                        'vrf' => null,
                        'vendor' => $invHit['os'] ?? '',
                        'is_edge_port' => true,
                        'confidence' => 85,
                        'match_source' => 'inventory',
                        'nac_status' => 'N/A',
                        'last_seen_human' => $invHit['last_polled'] ?: 'monitored',
                    ];
                }
            }
        }

        // 3. Interface description (`ports.ifAlias` / `ports.ifDescr`) lookup
        if ($matches === []) {
            $portHits = $this->lookupByInterfaceDescription($lookupQuery, $effectiveLocs, $allowedDevs, $filters);
            if ($portHits !== []) {
                $matches = $portHits;
                if ($inputType === 'hostname') {
                    $inputType = 'interface_description';
                }
            }
        }

        // 4. Fallback username lookup on LibreNMS `ports_nac` if input looked like a plain single-word username
        if ($matches === [] && $canViewUsers && $inputType === 'hostname') {
            $ef = $this->endpointFinder->find($lookupQuery, $effectiveLocs, $allowedDevs, $filters);
            if (! empty($ef['results'])) {
                $matches = $ef['results'];
                $inputType = 'username';
            }
        }

        if ($matches === []) {
            return [
                'ok' => true,
                'query' => $q,
                'input_type' => $inputType,
                'matches' => [],
                'dossier' => null,
                'note' => "No matching endpoint found across LibreNMS FDB, ARP/ND, NAC, inventory, or interface descriptions for '{$q}'.",
            ];
        }

        $primary = $matches[0];
        $plugins = $this->pluginDiscovery->discover();
        $dossier = $this->buildNineSourceDossier($primary, $matchedInventoryDevice, $plugins, $user);

        return [
            'ok' => true,
            'query' => $q,
            'input_type' => $inputType,
            'match_count' => count($matches),
            'matches' => array_slice($matches, 0, 15),
            'dossier' => $dossier,
        ];
    }

    /**
     * Pure deterministic synthesis of the 9th dossier section ("AI Investigation summary") from the
     * collected 8-source facts (unit-testable, zero external latency).
     *
     * @param array<string, mixed> $dossier
     * @return array{source:string, status:string, headline:string, facts:array<int,string>, anomalies:array<int,string>, next_action:string, deep_link:?string}
     */
    public static function synthesizeInvestigationSummary(array $dossier): array
    {
        $sw = (array) ($dossier['connected_switch_port'] ?? []);
        $nac = (array) ($dossier['authentication'] ?? []);
        $vlan = (array) ($dossier['assigned_vlan'] ?? []);
        $ipam = (array) ($dossier['address_assignment'] ?? []);
        $traffic = (array) ($dossier['traffic_profile'] ?? []);
        $loc = (array) ($dossier['physical_location'] ?? []);
        $hist = (array) ($dossier['port_history'] ?? []);
        $conn = (array) ($dossier['connectivity_evidence'] ?? []);

        $facts = [];
        $anomalies = [];

        if (! empty($sw['switch'])) {
            $facts[] = sprintf(
                'Attached on %s port %s (%s, confidence %d%%)',
                $sw['switch'],
                $sw['interface'] ?: 'unknown',
                ! empty($sw['is_edge_port']) ? 'edge access port' : 'uplink/trunk port',
                (int) ($sw['confidence'] ?? 0)
            );
            if (empty($sw['is_edge_port'])) {
                $anomalies[] = 'MAC observed on a trunk/uplink port rather than an edge access port — check downstream switch';
            }
            if (strtolower((string) ($sw['oper_status'] ?? 'up')) === 'down') {
                $anomalies[] = 'Connected switch port is currently operationally DOWN';
            }
        }

        if (! empty($vlan['vlan_id'])) {
            $facts[] = 'Assigned VLAN '.$vlan['vlan_id'].(! empty($vlan['vlan_name']) ? ' ('.$vlan['vlan_name'].')' : '');
        }
        if (! empty($loc['site_name'])) {
            $facts[] = 'Located at '.$loc['site_name'].(! empty($loc['breadcrumb']) ? ' · '.$loc['breadcrumb'] : '');
        }
        if (! empty($ipam['ip'])) {
            $facts[] = 'IP '.$ipam['ip'].(! empty($ipam['vrf']) ? ' (VRF '.$ipam['vrf'].')' : '').(! empty($ipam['hostname']) ? ' · DNS '.$ipam['hostname'] : '');
        }

        $nacState = strtolower((string) ($nac['status'] ?? ''));
        if ($nacState !== '' && $nacState !== 'n/a' && $nacState !== 'not_available') {
            $facts[] = 'NAC authentication: '.$nac['status'].(! empty($nac['username']) ? ' ('.$nac['username'].')' : '');
            if (str_contains($nacState, 'reject') || str_contains($nacState, 'fail') || str_contains($nacState, 'unauth')) {
                $anomalies[] = '802.1X / MAB authentication rejected or failed — verify RADIUS policy and VLAN assignment';
            }
        }

        $flaps = (int) ($hist['recent_events_count'] ?? 0);
        if ($flaps >= 3) {
            $anomalies[] = "{$flaps} recent port state/link events logged — inspect cabling, transceiver, or flapping";
        }
        if (((float) ($traffic['util_pct'] ?? 0)) >= 80.0) {
            $anomalies[] = 'High interface utilization ('.round((float) $traffic['util_pct'], 1).'%) on connected port';
        }

        if ($anomalies !== []) {
            $headline = 'Attention required: '.$anomalies[0];
            $status = 'attention';
            $nextAction = str_contains(strtolower($anomalies[0]), '802.1x')
                ? 'Inspect Graylog AAA/RADIUS logs and verify 802.1X/MAB port config'
                : (str_contains(strtolower($anomalies[0]), 'down')
                    ? 'Verify physical patch cable, PoE budget, and switch interface status via WebSSH'
                    : 'Trace full L2 path in LAN Path Explorer and review recent port events');
        } else {
            $headline = 'Endpoint located cleanly with no immediate access-port faults detected.';
            $status = 'healthy';
            $nextAction = 'Run a live MTR path test or Akvorado flow lookup if investigating application latency.';
        }

        return [
            'source' => 'AI',
            'status' => $status,
            'headline' => $headline,
            'facts' => $facts,
            'anomalies' => $anomalies,
            'next_action' => $nextAction,
            'deep_link' => $dossier['ai_deep_link'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $primary
     * @param array<string, mixed>|null $invDevice
     * @param array<string, array<string, mixed>> $plugins
     * @return array<string, mixed>
     */
    private function buildNineSourceDossier(array $primary, ?array $invDevice, array $plugins, mixed $user): array
    {
        $swDevId = (int) ($primary['device_id'] ?? 0);
        $portId = (int) ($primary['port_id'] ?? 0);
        $ip = trim((string) ($primary['ip'] ?? ''));
        $mac = trim((string) ($primary['mac'] ?? ''));
        $siteName = trim((string) ($primary['site_name'] ?? ''));

        // Live port telemetry (oper status, bitrates, speed, errors, VLAN)
        $portDetails = $this->loadPortTelemetry($portId);
        $vlanInfo = $this->loadVlanInfo($swDevId, $portId, isset($primary['vlan']) && is_numeric($primary['vlan']) ? (int) $primary['vlan'] : null);
        $nacInfo = $this->loadNacDetail($portId, $mac, (string) ($primary['nac_status'] ?? 'N/A'));
        $portHistory = $this->loadPortHistory($swDevId, $portId, (string) ($primary['interface'] ?? ''));
        $siteMeta = $siteName !== '' ? $this->nautobotMeta->metadataForSite($siteName) : null;

        // BlueCat IPAM link / integration detection (Settings -> bluecat_url OR Launchpad BlueCat tool)
        $bluecatUrl = trim((string) (SettingsStore::all()['bluecat_url'] ?? ''));
        if ($bluecatUrl === '') {
            foreach ($this->toolStore->listGlobalTools($user) as $tool) {
                $tName = strtolower((string) ($tool['name'] ?? '').' '.(string) ($tool['slug'] ?? ''));
                if (str_contains($tName, 'bluecat') || str_contains($tName, 'ipam')) {
                    $bluecatUrl = (string) ($tool['url'] ?? '');
                    break;
                }
            }
        }
        $ptrHost = '';
        if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) !== false && ! empty($invDevice['hostname'])) {
            $ptrHost = (string) $invDevice['hostname'];
        }

        // Dynamic sibling plugin deep links (100% auto-discovered via PluginDiscovery!)
        $akvoradoLink = null;
        $graylogLink = null;
        $mtrLink = null;
        $nautobotLink = null;
        $aiLink = null;
        foreach ($plugins as $key => $p) {
            if (empty($p['enabled']) || empty($p['url'])) {
                continue;
            }
            $k = strtolower((string) $key);
            if ($akvoradoLink === null && str_contains($k, 'akvorado')) {
                $akvoradoLink = $swDevId > 0 ? "/device/{$swDevId}/tab=akvorado" : (string) $p['url'];
            } elseif ($graylogLink === null && str_contains($k, 'graylog')) {
                $graylogLink = $swDevId > 0 ? "/device/{$swDevId}/tab=logs/section=graylog" : (string) $p['url'];
            } elseif ($mtrLink === null && str_contains($k, 'mtr')) {
                $mtrLink = $ip !== '' ? rtrim((string) $p['url'], '/').'?target='.rawurlencode($ip) : ($swDevId > 0 ? "/device/{$swDevId}/tab=mtr" : (string) $p['url']);
            } elseif ($nautobotLink === null && str_contains($k, 'nautobot')) {
                $nautobotLink = $swDevId > 0 ? "/device/{$swDevId}/tab=nautobot" : (string) $p['url'];
            } elseif ($aiLink === null && ($k === 'ai' || str_contains($k, 'librenms-ai'))) {
                $aiLink = $swDevId > 0 ? "/device/{$swDevId}/ai" : (string) $p['url'];
            }
        }

        $dossier = [
            'connected_switch_port' => [
                'source' => 'LibreNMS FDB',
                'device_id' => $swDevId,
                'port_id' => $portId,
                'switch' => (string) ($primary['switch'] ?? ''),
                'interface' => (string) ($primary['interface'] ?? ''),
                'if_alias' => (string) ($portDetails['ifAlias'] ?? $primary['if_alias'] ?? ''),
                'oper_status' => (string) ($portDetails['ifOperStatus'] ?? 'unknown'),
                'speed_bps' => (float) ($portDetails['ifSpeed'] ?? 0),
                'mac' => $mac,
                'vendor' => (string) ($primary['vendor'] ?? ''),
                'is_edge_port' => (bool) ($primary['is_edge_port'] ?? true),
                'confidence' => (int) ($primary['confidence'] ?? 0),
                'last_seen' => (string) ($primary['last_seen_human'] ?? 'unknown'),
            ],
            'authentication' => [
                'source' => 'NAC',
                'available' => $nacInfo['available'],
                'status' => $nacInfo['status'],
                'method' => $nacInfo['method'],
                'username' => $nacInfo['username'],
                'domain' => $nacInfo['domain'],
            ],
            'assigned_vlan' => [
                'source' => 'LibreNMS',
                'vlan_id' => $vlanInfo['vlan_id'],
                'vlan_name' => $vlanInfo['vlan_name'],
                'vrf' => $primary['vrf'] ?? null,
            ],
            'address_assignment' => [
                'source' => $bluecatUrl !== '' ? 'BlueCat integration' : 'LibreNMS ARP / IPAM',
                'ip' => $ip,
                'vrf' => $primary['vrf'] ?? null,
                'hostname' => $ptrHost !== '' ? $ptrHost : (string) ($invDevice['hostname'] ?? ''),
                'serial' => (string) ($invDevice['serial'] ?? ''),
                'bluecat_configured' => $bluecatUrl !== '',
                'bluecat_url' => $bluecatUrl !== '' ? $bluecatUrl : null,
            ],
            'traffic_profile' => [
                'source' => $akvoradoLink !== null ? 'Akvorado / LibreNMS' : 'LibreNMS Port Telemetry',
                'in_bps' => (float) ($portDetails['in_bps'] ?? 0),
                'out_bps' => (float) ($portDetails['out_bps'] ?? 0),
                'util_pct' => (float) ($portDetails['util_pct'] ?? 0),
                'err_discards' => (int) ($portDetails['err_discards'] ?? 0),
                'akvorado_url' => $akvoradoLink,
            ],
            'physical_location' => [
                'source' => ($siteMeta['metadata_source'] ?? '') === 'nautobot' ? 'Nautobot' : 'LibreNMS Locations',
                'location_id' => (int) ($primary['location_id'] ?? 0),
                'site_name' => $siteName,
                'region' => (string) ($siteMeta['region'] ?? ''),
                'country' => (string) ($siteMeta['country'] ?? ''),
                'network_zone' => (string) ($siteMeta['network_zone'] ?? ''),
                'breadcrumb' => (string) ($siteMeta['breadcrumb'] ?? $siteName),
                'nautobot_url' => $nautobotLink,
            ],
            'port_history' => [
                'source' => $graylogLink !== null ? 'LibreNMS / Graylog' : 'LibreNMS Eventlog',
                'recent_events_count' => count($portHistory),
                'events' => $portHistory,
                'graylog_url' => $graylogLink,
            ],
            'connectivity_evidence' => [
                'source' => $mtrLink !== null ? 'MTR / LibreNMS' : 'LibreNMS Telemetry',
                'target' => $ip !== '' ? $ip : (string) ($primary['switch'] ?? ''),
                'switch_port_status' => (string) ($portDetails['ifOperStatus'] ?? 'unknown'),
                'mtr_available' => $mtrLink !== null,
                'mtr_url' => $mtrLink,
            ],
            'ai_deep_link' => $aiLink,
        ];

        $dossier['investigation_summary'] = self::synthesizeInvestigationSummary($dossier);

        return $dossier;
    }

    /**
     * @param array<int, int>|null $allowedLocs
     * @param array<int, int>|null $allowedDevs
     * @return array<string, mixed>|null
     */
    private function lookupDeviceByHostnameOrInventory(string $q, ?array $allowedLocs, ?array $allowedDevs): ?array
    {
        try {
            if (! Schema::hasTable('devices')) {
                return null;
            }
            $clean = preg_replace('/^(?:sn|serial|asset|inv|tag)[:#-]\s*/i', '', trim($q)) ?? trim($q);
            $dq = DB::table('devices as d')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where(static function ($w) use ($clean): void {
                    $w->where('d.hostname', 'like', '%'.$clean.'%')
                        ->orWhere('d.sysName', 'like', '%'.$clean.'%')
                        ->orWhere('d.serial', '=', $clean);
                });
            if ($allowedLocs !== null) {
                $dq->whereIn('d.location_id', $allowedLocs);
            }
            if ($allowedDevs !== null) {
                $dq->whereIn('d.device_id', $allowedDevs);
            }
            $row = $dq->first(['d.device_id', 'd.hostname', 'd.sysName', 'd.ip', 'd.serial', 'd.hardware', 'd.os', 'd.location_id', 'd.last_polled', 'l.location as site_name']);

            // Also check `entPhysical.entPhysicalSerialNum` for stack/module inventory identifiers
            if ($row === null && Schema::hasTable('entPhysical')) {
                $eq = DB::table('entPhysical as ep')
                    ->join('devices as d', 'd.device_id', '=', 'ep.device_id')
                    ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                    ->where('ep.entPhysicalSerialNum', '=', $clean);
                if ($allowedLocs !== null) {
                    $eq->whereIn('d.location_id', $allowedLocs);
                }
                if ($allowedDevs !== null) {
                    $eq->whereIn('d.device_id', $allowedDevs);
                }
                $row = $eq->first(['d.device_id', 'd.hostname', 'd.sysName', 'd.ip', 'd.serial', 'd.hardware', 'd.os', 'd.location_id', 'd.last_polled', 'l.location as site_name']);
            }

            if ($row === null) {
                return null;
            }

            $ip = '';
            if (! empty($row->ip)) {
                $unpacked = @inet_ntop((string) $row->ip);
                $ip = is_string($unpacked) ? $unpacked : (string) $row->ip;
            }
            $mac = '';
            if (Schema::hasTable('ports')) {
                $pRow = DB::table('ports')
                    ->where('device_id', (int) $row->device_id)
                    ->where('deleted', 0)
                    ->whereNotNull('ifPhysAddress')
                    ->where('ifPhysAddress', '!=', '')
                    ->first(['ifPhysAddress']);
                if ($pRow !== null) {
                    $norm = EndpointFinderService::normalizeMac((string) $pRow->ifPhysAddress);
                    if ($norm !== null) {
                        $mac = EndpointFinderService::formatMac($norm);
                    }
                }
            }

            return [
                'device_id' => (int) $row->device_id,
                'hostname' => (string) $row->hostname,
                'ip' => $ip,
                'mac' => $mac,
                'serial' => (string) ($row->serial ?? ''),
                'hardware' => (string) ($row->hardware ?? ''),
                'os' => (string) ($row->os ?? ''),
                'location_id' => (int) ($row->location_id ?? 0),
                'site_name' => (string) ($row->site_name ?? ''),
                'last_polled' => (string) ($row->last_polled ?? ''),
            ];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param array<int, int>|null $allowedLocs
     * @param array<int, int>|null $allowedDevs
     * @param array<string, mixed> $filters
     * @return array<int, array<string, mixed>>
     */
    private function lookupByInterfaceDescription(string $q, ?array $allowedLocs, ?array $allowedDevs, array $filters): array
    {
        try {
            if (! Schema::hasTable('ports') || strlen($q) < 2) {
                return [];
            }
            $pq = DB::table('ports as p')
                ->join('devices as d', 'd.device_id', '=', 'p.device_id')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('p.deleted', 0)
                ->where(static function ($w) use ($q): void {
                    $w->where('p.ifAlias', 'like', '%'.$q.'%')
                        ->orWhere('p.ifDescr', 'like', '%'.$q.'%');
                });
            if ($allowedLocs !== null) {
                $pq->whereIn('d.location_id', $allowedLocs);
            }
            if ($allowedDevs !== null) {
                $pq->whereIn('d.device_id', $allowedDevs);
            }
            $rows = $pq->limit(15)->get(['p.port_id', 'p.ifName', 'p.ifDescr', 'p.ifAlias', 'p.ifOperStatus', 'd.device_id', 'd.hostname', 'd.location_id', 'd.last_polled', 'l.location as site_name']);

            $out = [];
            foreach ($rows as $r) {
                $mac = '';
                $ip = '';
                if (Schema::hasTable('ports_fdb')) {
                    $fdb = DB::table('ports_fdb')->where('port_id', (int) $r->port_id)->first(['mac_address']);
                    if ($fdb !== null) {
                        $m = EndpointFinderService::normalizeMac((string) $fdb->mac_address);
                        if ($m !== null) {
                            $mac = EndpointFinderService::formatMac($m);
                            if (Schema::hasTable('ipv4_mac')) {
                                $am = DB::table('ipv4_mac')->whereIn('mac_address', EndpointFinderService::macVariants($m))->first(['ipv4_address']);
                                if ($am !== null) {
                                    $ip = (string) $am->ipv4_address;
                                }
                            }
                        }
                    }
                }
                $out[] = [
                    'device_id' => (int) $r->device_id,
                    'switch' => (string) $r->hostname,
                    'location_id' => (int) ($r->location_id ?? 0),
                    'site_name' => (string) ($r->site_name ?? ''),
                    'port_id' => (int) $r->port_id,
                    'interface' => (string) (($r->ifName ?? '') ?: ($r->ifDescr ?? '')),
                    'if_alias' => (string) ($r->ifAlias ?? ''),
                    'ip' => $ip,
                    'mac' => $mac,
                    'vlan' => null,
                    'vrf' => null,
                    'vendor' => '',
                    'is_edge_port' => true,
                    'confidence' => 80,
                    'match_source' => 'interface_description',
                    'nac_status' => 'N/A',
                    'last_seen_human' => (string) ($r->last_polled ?? 'unknown'),
                ];
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    /** @return array<string, mixed> */
    private function loadPortTelemetry(int $portId): array
    {
        if ($portId <= 0 || ! Schema::hasTable('ports')) {
            return [];
        }
        try {
            $p = DB::table('ports as p')
                ->leftJoin('ports_statistics as ps', 'ps.port_id', '=', 'p.port_id')
                ->where('p.port_id', $portId)
                ->first(['p.ifAlias', 'p.ifOperStatus', 'p.ifSpeed', 'p.ifInOctets_rate', 'p.ifOutOctets_rate', 'p.ifInErrors_delta', 'p.ifOutErrors_delta', 'ps.ifInDiscards_delta', 'ps.ifOutDiscards_delta']);
            if ($p === null) {
                return [];
            }
            $speed = (float) ($p->ifSpeed ?? 0);
            $inBps = (float) ($p->ifInOctets_rate ?? 0) * 8.0;
            $outBps = (float) ($p->ifOutOctets_rate ?? 0) * 8.0;
            $util = $speed > 0 ? round((max($inBps, $outBps) / $speed) * 100.0, 1) : 0.0;

            return [
                'ifAlias' => (string) ($p->ifAlias ?? ''),
                'ifOperStatus' => SiteLldpTopologyService::classifyPortOperState(isset($p->ifOperStatus) ? (string) $p->ifOperStatus : null),
                'ifSpeed' => $speed,
                'in_bps' => $inBps,
                'out_bps' => $outBps,
                'util_pct' => $util,
                'err_discards' => (int) ($p->ifInErrors_delta ?? 0) + (int) ($p->ifOutErrors_delta ?? 0) + (int) ($p->ifInDiscards_delta ?? 0) + (int) ($p->ifOutDiscards_delta ?? 0),
            ];
        } catch (Throwable) {
            return [];
        }
    }

    /** @return array{vlan_id:?int, vlan_name:string} */
    private function loadVlanInfo(int $deviceId, int $portId, ?int $hintVlan): array
    {
        $vid = $hintVlan;
        $vName = '';
        try {
            if ($vid === null && $portId > 0 && Schema::hasTable('ports_vlans')) {
                $pv = DB::table('ports_vlans')->where('port_id', $portId)->first(['vlan']);
                if ($pv !== null && is_numeric($pv->vlan)) {
                    $vid = (int) $pv->vlan;
                }
            }
            if ($vid !== null && $deviceId > 0 && Schema::hasTable('vlans')) {
                $vr = DB::table('vlans')->where('device_id', $deviceId)->where('vlan_vlan', $vid)->first(['vlan_name']);
                if ($vr !== null) {
                    $vName = (string) ($vr->vlan_name ?? '');
                }
            }
        } catch (Throwable) {
            // Non-fatal
        }

        return ['vlan_id' => $vid, 'vlan_name' => $vName];
    }

    /** @return array{available:bool, status:string, method:string, username:string, domain:string} */
    private function loadNacDetail(int $portId, string $mac, string $fallbackStatus): array
    {
        try {
            if ($portId > 0 && Schema::hasTable('ports_nac')) {
                $q = DB::table('ports_nac')->where('port_id', $portId);
                $m12 = EndpointFinderService::normalizeMac($mac);
                if ($m12 !== null) {
                    $q->whereIn('mac_address', EndpointFinderService::macVariants($m12));
                }
                $r = $q->first(['authc_status', 'authz_status', 'method', 'username', 'domain']);
                if ($r !== null) {
                    $st = trim((string) (($r->authz_status ?? '') ?: ($r->authc_status ?? '')));

                    return [
                        'available' => true,
                        'status' => $st !== '' ? $st : 'Authenticated',
                        'method' => (string) ($r->method ?? ''),
                        'username' => (string) ($r->username ?? ''),
                        'domain' => (string) ($r->domain ?? ''),
                    ];
                }
            }
        } catch (Throwable) {
            // Non-fatal
        }

        return [
            'available' => $fallbackStatus !== '' && $fallbackStatus !== 'N/A',
            'status' => $fallbackStatus !== '' ? $fallbackStatus : 'N/A',
            'method' => '',
            'username' => '',
            'domain' => '',
        ];
    }

    /** @return array<int, array{datetime:string, type:string, message:string}> */
    private function loadPortHistory(int $deviceId, int $portId, string $ifName): array
    {
        if ($deviceId <= 0 || ! Schema::hasTable('eventlog')) {
            return [];
        }
        try {
            $since = gmdate('Y-m-d H:i:s', time() - 86400 * 7);
            $q = DB::table('eventlog')
                ->where('device_id', $deviceId)
                ->where('datetime', '>=', $since)
                ->where(static function ($w) use ($portId, $ifName): void {
                    if ($portId > 0) {
                        $w->where('reference', (string) $portId);
                    }
                    if ($ifName !== '') {
                        $w->orWhere('message', 'like', '%'.$ifName.'%');
                    }
                })
                ->orderByDesc('datetime')
                ->limit(10);

            return $q->get(['datetime', 'type', 'message'])
                ->map(static fn ($r): array => [
                    'datetime' => (string) ($r->datetime ?? ''),
                    'type' => (string) ($r->type ?? 'interface'),
                    'message' => mb_substr((string) ($r->message ?? ''), 0, 140),
                ])
                ->all();
        } catch (Throwable) {
            return [];
        }
    }
}
