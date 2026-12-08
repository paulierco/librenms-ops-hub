<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Enterprise LAN Endpoint Finder v2.0 (IPv4, IPv6, MAC, or 802.1X Username).
 *
 * Improvements over v1:
 *  - Supports IPv4 (`ipv4_mac`), IPv6 (`ipv6_nd`), MAC (index-friendly variant lookup — no SQL function scans!), and 802.1X username (`ports_nac`).
 *  - Independent ARP/ND, FDB, and NAC searches so NAC-only and ARP-only endpoints are always found.
 *  - Strict RBAC (`$allowedLocationIds` + `$allowedDeviceIds`) plus Site, VLAN, and VRF (`context_name`) scoping to handle overlapping industrial private IPs cleanly.
 *  - Scoped LLDP/CDP trunk check ONLY on candidate ports, distinguishing true switch-to-switch trunks from edge LLDP neighbors (IP phones, APs, workstations).
 *  - Returns last-seen timestamp, movement count, local LibreNMS `vendor_ouis` manufacturer lookup, VRF context, and an explainable 0–100 confidence score.
 */
final class EndpointFinderService
{
    /**
     * Locate an endpoint by IPv4, IPv6, MAC address, or 802.1X username.
     *
     * @param array<int, int>|null $allowedLocationIds Null = all locations allowed.
     * @param array<int, int>|null $allowedDeviceIds Null = all devices allowed.
     * @param array{location_id?:?int, vlan?:?int, vrf?:?string} $filters
     * @return array{
     *   query: string,
     *   type: 'ipv4'|'ipv6'|'mac'|'username'|'unknown',
     *   filters: array{location_id:?int, vlan:?int, vrf:?string},
     *   results: array<int, array<string, mixed>>
     * }
     */
    public function find(
        string $query,
        ?array $allowedLocationIds = null,
        ?array $allowedDeviceIds = null,
        array $filters = [],
    ): array {
        $q = trim($query);
        $siteFilter = ! empty($filters['location_id']) ? (int) $filters['location_id'] : null;
        $vlanFilter = isset($filters['vlan']) && $filters['vlan'] !== '' && is_numeric($filters['vlan']) ? (int) $filters['vlan'] : null;
        $vrfFilter = isset($filters['vrf']) && trim((string) $filters['vrf']) !== '' ? trim((string) $filters['vrf']) : null;

        $normFilters = ['location_id' => $siteFilter, 'vlan' => $vlanFilter, 'vrf' => $vrfFilter];

        if ($q === '' || $allowedLocationIds === [] || $allowedDeviceIds === []) {
            return ['query' => $q, 'type' => 'unknown', 'filters' => $normFilters, 'results' => []];
        }

        // Enforce site filter against allowed locations
        $effectiveLocations = $allowedLocationIds;
        if ($siteFilter !== null && $siteFilter > 0) {
            if ($allowedLocationIds !== null && ! in_array($siteFilter, $allowedLocationIds, true)) {
                return ['query' => $q, 'type' => 'unknown', 'filters' => $normFilters, 'results' => []];
            }
            $effectiveLocations = [$siteFilter];
        }

        $isIpv4 = filter_var($q, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        $isIpv6 = ! $isIpv4 && filter_var($q, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        $macNorm = (! $isIpv4 && ! $isIpv6) ? self::normalizeMac($q) : null;
        $isUsername = ! $isIpv4 && ! $isIpv6 && $macNorm === null && strlen($q) >= 2 && preg_match('/^[a-zA-Z0-9._@\\\\-]{2,64}$/', $q);

        $type = $isIpv4 ? 'ipv4' : ($isIpv6 ? 'ipv6' : ($macNorm !== null ? 'mac' : ($isUsername ? 'username' : 'unknown')));
        if ($type === 'unknown') {
            return ['query' => $q, 'type' => 'unknown', 'filters' => $normFilters, 'results' => []];
        }

        $macCandidates = [];
        $ipByMac = [];
        $vrfByMac = [];
        $arpSeenByMac = [];
        $arpFallbackRows = [];

        // 1. Independent ARP (IPv4) / Neighbor Discovery (IPv6) lookup — strictly scoped by RBAC, site & VRF!
        try {
            if ($isIpv4 && Schema::hasTable('ipv4_mac')) {
                $aq = DB::table('ipv4_mac as am')
                    ->join('devices as d', 'd.device_id', '=', 'am.device_id')
                    ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                    ->leftJoin('ports as p', 'p.port_id', '=', 'am.port_id')
                    ->where('am.ipv4_address', $q);
                $this->applyScope($aq, $effectiveLocations, $allowedDeviceIds);
                if ($vrfFilter !== null) {
                    $aq->where('am.context_name', $vrfFilter);
                }
                foreach ($aq->limit(50)->get(['am.mac_address', 'am.ipv4_address', 'am.context_name', 'am.port_id', 'd.device_id', 'd.hostname', 'd.location_id', 'd.last_polled', 'l.location as site_name', 'p.ifName', 'p.ifAlias', 'p.ifOperStatus']) as $ar) {
                    $m = self::normalizeMac((string) ($ar->mac_address ?? ''));
                    if ($m !== null) {
                        $macCandidates[$m] = $m;
                        $ipByMac[$m] = (string) $ar->ipv4_address;
                        if (! empty($ar->context_name)) {
                            $vrfByMac[$m] = (string) $ar->context_name;
                        }
                        $arpSeenByMac[$m] = $ar->last_polled ? (string) $ar->last_polled : null;
                        $arpFallbackRows[] = (array) $ar;
                    }
                }
            } elseif ($isIpv6 && Schema::hasTable('ipv6_nd')) {
                $v6Variants = self::ipv6Variants($q);
                $nq = DB::table('ipv6_nd as nd')
                    ->join('devices as d', 'd.device_id', '=', 'nd.device_id')
                    ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                    ->leftJoin('ports as p', 'p.port_id', '=', 'nd.port_id')
                    ->whereIn('nd.ipv6_address', $v6Variants);
                $this->applyScope($nq, $effectiveLocations, $allowedDeviceIds);
                if ($vrfFilter !== null) {
                    $nq->where('nd.context_name', $vrfFilter);
                }
                foreach ($nq->limit(50)->get(['nd.mac_address', 'nd.ipv6_address as ipv4_address', 'nd.context_name', 'nd.port_id', 'nd.updated_at', 'd.device_id', 'd.hostname', 'd.location_id', 'd.last_polled', 'l.location as site_name', 'p.ifName', 'p.ifAlias', 'p.ifOperStatus']) as $nr) {
                    $m = self::normalizeMac((string) ($nr->mac_address ?? ''));
                    if ($m !== null) {
                        $macCandidates[$m] = $m;
                        $ipByMac[$m] = (string) $nr->ipv4_address;
                        if (! empty($nr->context_name)) {
                            $vrfByMac[$m] = (string) $nr->context_name;
                        }
                        $arpSeenByMac[$m] = $nr->updated_at ? (string) $nr->updated_at : ($nr->last_polled ? (string) $nr->last_polled : null);
                        $arpFallbackRows[] = (array) $nr;
                    }
                }
            } elseif ($macNorm !== null) {
                $macCandidates[$macNorm] = $macNorm;
                $variants = self::macVariants($macNorm);
                if (Schema::hasTable('ipv4_mac')) {
                    $aq = DB::table('ipv4_mac as am')
                        ->join('devices as d', 'd.device_id', '=', 'am.device_id')
                        ->whereIn('am.mac_address', $variants);
                    $this->applyScope($aq, $effectiveLocations, $allowedDeviceIds);
                    if ($vrfFilter !== null) {
                        $aq->where('am.context_name', $vrfFilter);
                    }
                    $ar = $aq->first(['am.ipv4_address', 'am.context_name', 'd.last_polled']);
                    if ($ar !== null && ! empty($ar->ipv4_address)) {
                        $ipByMac[$macNorm] = (string) $ar->ipv4_address;
                        if (! empty($ar->context_name)) {
                            $vrfByMac[$macNorm] = (string) $ar->context_name;
                        }
                        $arpSeenByMac[$macNorm] = $ar->last_polled ? (string) $ar->last_polled : null;
                    }
                }
                if (! isset($ipByMac[$macNorm]) && Schema::hasTable('ipv6_nd')) {
                    $nq = DB::table('ipv6_nd as nd')
                        ->join('devices as d', 'd.device_id', '=', 'nd.device_id')
                        ->whereIn('nd.mac_address', $variants);
                    $this->applyScope($nq, $effectiveLocations, $allowedDeviceIds);
                    if ($vrfFilter !== null) {
                        $nq->where('nd.context_name', $vrfFilter);
                    }
                    $nr = $nq->first(['nd.ipv6_address', 'nd.context_name', 'nd.updated_at']);
                    if ($nr !== null && ! empty($nr->ipv6_address)) {
                        $ipByMac[$macNorm] = (string) $nr->ipv6_address;
                        if (! empty($nr->context_name)) {
                            $vrfByMac[$macNorm] = (string) $nr->context_name;
                        }
                        $arpSeenByMac[$macNorm] = $nr->updated_at ? (string) $nr->updated_at : null;
                    }
                }
            }
        } catch (Throwable) {
            // Non-fatal
        }

        // 2. Independent 802.1X / NAC search (finds NAC-only endpoints and username queries!)
        $nacByPortMac = [];
        $nacStandaloneRows = [];
        try {
            if (Schema::hasTable('ports_nac')) {
                $nacQ = DB::table('ports_nac as n')
                    ->join('devices as d', 'd.device_id', '=', 'n.device_id')
                    ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                    ->leftJoin('ports as p', 'p.port_id', '=', 'n.port_id');
                $this->applyScope($nacQ, $effectiveLocations, $allowedDeviceIds);

                if ($isUsername) {
                    $nacQ->where('n.username', 'like', '%'.$q.'%');
                } elseif ($isIpv4 || $isIpv6) {
                    $nacQ->where(static function ($w) use ($q, $macCandidates): void {
                        $w->where('n.ip_address', $q);
                        if ($macCandidates !== []) {
                            $allVariants = [];
                            foreach ($macCandidates as $m) {
                                $allVariants = array_merge($allVariants, self::macVariants($m));
                            }
                            $w->orWhereIn('n.mac_address', array_values(array_unique($allVariants)));
                        }
                    });
                } elseif ($macCandidates !== []) {
                    $allVariants = [];
                    foreach ($macCandidates as $m) {
                        $allVariants = array_merge($allVariants, self::macVariants($m));
                    }
                    $nacQ->whereIn('n.mac_address', array_values(array_unique($allVariants)));
                }

                if ($vlanFilter !== null) {
                    $nacQ->where('n.vlan', (string) $vlanFilter);
                }

                foreach ($nacQ->limit(100)->get(['n.port_id', 'n.mac_address', 'n.ip_address', 'n.username', 'n.authz_status', 'n.authc_status', 'n.vlan', 'd.device_id', 'd.hostname', 'd.location_id', 'd.last_polled', 'l.location as site_name', 'p.ifName', 'p.ifAlias', 'p.ifOperStatus']) as $nr) {
                    $m = self::normalizeMac((string) ($nr->mac_address ?? ''));
                    if ($m !== null) {
                        $macCandidates[$m] = $m;
                        if (! empty($nr->ip_address) && ! isset($ipByMac[$m])) {
                            $ipByMac[$m] = (string) $nr->ip_address;
                        }
                        $status = trim((string) ($nr->authz_status ?: $nr->authc_status ?: 'authenticated'));
                        $nacByPortMac[((int) $nr->port_id).'|'.$m] = [
                            'status' => $status,
                            'username' => ! empty($nr->username) ? (string) $nr->username : null,
                        ];
                        $nacStandaloneRows[] = (array) $nr;
                    }
                }
            }
        } catch (Throwable) {
            // Non-fatal
        }

        if ($macCandidates === []) {
            return ['query' => $q, 'type' => $type, 'filters' => $normFilters, 'results' => []];
        }

        // Build index-friendly MAC variant list for FDB lookup
        $fdbVariants = [];
        foreach ($macCandidates as $m) {
            $fdbVariants = array_merge($fdbVariants, self::macVariants($m));
        }
        $fdbVariants = array_values(array_unique($fdbVariants));

        // 3. Query FDB (`ports_fdb`) with index-friendly `whereIn`, high pre-rank cap (250), and timestamps
        $fdbRows = [];
        try {
            if (Schema::hasTable('ports_fdb')) {
                $fdbQ = DB::table('ports_fdb as f')
                    ->join('ports as p', 'p.port_id', '=', 'f.port_id')
                    ->join('devices as d', 'd.device_id', '=', 'f.device_id')
                    ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                    ->leftJoin('vlans as v', 'v.vlan_id', '=', 'f.vlan_id')
                    ->whereIn('f.mac_address', $fdbVariants);
                $this->applyScope($fdbQ, $effectiveLocations, $allowedDeviceIds);
                if ($vlanFilter !== null) {
                    $fdbQ->where('v.vlan_vlan', $vlanFilter);
                }

                $fdbRows = $fdbQ
                    ->orderByDesc('f.updated_at')
                    ->limit(250)
                    ->get([
                        'f.mac_address',
                        'f.updated_at as fdb_updated_at',
                        'd.device_id',
                        'd.hostname',
                        'd.location_id',
                        'd.last_polled',
                        'l.location as site_name',
                        'p.port_id',
                        'p.ifName',
                        'p.ifAlias',
                        'p.ifOperStatus',
                        'v.vlan_vlan',
                        'v.vlan_name',
                    ])->map(static fn ($r): array => (array) $r)->all();
            }
        } catch (Throwable) {
            // Non-fatal
        }

        // 4. Scoped LLDP/CDP trunk detection ONLY for candidate ports (never full-table links scan!),
        //    distinguishing true switch-to-switch trunks from edge LLDP neighbors (IP phones, APs, PCs).
        $candidatePortIds = array_values(array_unique(array_filter(array_map(
            static fn (array $r): int => (int) ($r['port_id'] ?? 0),
            array_merge($fdbRows, $nacStandaloneRows, $arpFallbackRows)
        ))));
        $trunkInfoByPort = $this->classifyLldpTrunks($candidatePortIds);

        // 5. Local OUI vendor lookup (from LibreNMS native `vendor_ouis` table)
        $vendorByMac = $this->lookupVendors(array_values($macCandidates));

        $results = self::assembleEndpointResults(
            query: $q,
            isIpv4: $isIpv4,
            isIpv6: $isIpv6,
            fdbRows: $fdbRows,
            nacStandaloneRows: $nacStandaloneRows,
            arpFallbackRows: $arpFallbackRows,
            ipByMac: $ipByMac,
            vrfByMac: $vrfByMac,
            nacByPortMac: $nacByPortMac,
            trunkInfoByPort: $trunkInfoByPort,
            vendorByMac: $vendorByMac,
        );

        return [
            'query' => $q,
            'type' => $type,
            'filters' => $normFilters,
            'results' => array_slice($results, 0, 50),
        ];
    }

    /**
     * Pure endpoint result assembly & ranking across FDB, 802.1X NAC, and ARP / IPv6 ND (unit/integration testable).
     *
     * @param array<int, array<string, mixed>> $fdbRows
     * @param array<int, array<string, mixed>> $nacStandaloneRows
     * @param array<int, array<string, mixed>> $arpFallbackRows
     * @param array<string, string> $ipByMac
     * @param array<string, string> $vrfByMac
     * @param array<string, array{status:string, username:?string}> $nacByPortMac
     * @param array<int, array{is_trunk:bool, neighbor_type:?string, neighbor_host:?string}> $trunkInfoByPort
     * @param array<string, string> $vendorByMac
     * @return array<int, array<string, mixed>>
     */
    public static function assembleEndpointResults(
        string $query,
        bool $isIpv4,
        bool $isIpv6,
        array $fdbRows,
        array $nacStandaloneRows,
        array $arpFallbackRows,
        array $ipByMac = [],
        array $vrfByMac = [],
        array $nacByPortMac = [],
        array $trunkInfoByPort = [],
        array $vendorByMac = [],
    ): array {
        // Track distinct switchports per MAC for movement history indicator
        $portsPerMac = [];
        foreach ($fdbRows as $r) {
            $mNorm = self::normalizeMac((string) ($r['mac_address'] ?? '')) ?? '';
            if ($mNorm !== '') {
                $portsPerMac[$mNorm][(int) $r['port_id']] = true;
            }
        }

        $results = [];
        $seenPortMac = [];

        foreach ($fdbRows as $r) {
            $mNorm = self::normalizeMac((string) ($r['mac_address'] ?? '')) ?? '';
            $portId = (int) $r['port_id'];
            $seenPortMac[$portId.'|'.$mNorm] = true;

            $trunkInfo = $trunkInfoByPort[$portId] ?? ['is_trunk' => false, 'neighbor_type' => null, 'neighbor_host' => null];
            $nac = $nacByPortMac[$portId.'|'.$mNorm] ?? null;
            $lastSeen = ! empty($r['fdb_updated_at']) ? (string) $r['fdb_updated_at'] : (! empty($r['last_polled']) ? (string) $r['last_polled'] : null);
            $portUp = strtolower((string) ($r['ifOperStatus'] ?? '')) === 'up';
            $hasArp = isset($ipByMac[$mNorm]);

            $sources = ['LibreNMS FDB'];
            if ($hasArp) {
                $sources[] = $isIpv6 ? 'IPv6 ND' : 'LibreNMS ARP';
            }
            if ($nac !== null) {
                $sources[] = '802.1X / NAC';
            }

            $confidence = self::computeConfidence(
                isTrunk: $trunkInfo['is_trunk'],
                portUp: $portUp,
                hasNac: $nac !== null,
                hasFdb: true,
                hasArp: $hasArp,
                lastSeen: $lastSeen,
            );

            $results[] = [
                'ip' => $ipByMac[$mNorm] ?? (($isIpv4 || $isIpv6) ? $query : null),
                'mac' => self::formatMac($mNorm),
                'vendor' => $vendorByMac[$mNorm] ?? null,
                'vrf' => $vrfByMac[$mNorm] ?? null,
                'site' => (string) ($r['site_name'] ?? 'Unassigned'),
                'location_id' => (int) ($r['location_id'] ?? 0),
                'switch' => (string) $r['hostname'],
                'device_id' => (int) $r['device_id'],
                'interface' => (string) ($r['ifName'] ?? ''),
                'if_alias' => (string) ($r['ifAlias'] ?? ''),
                'port_id' => $portId,
                'vlan' => ($r['vlan_vlan'] ?? null) !== null ? (string) $r['vlan_vlan'].(! empty($r['vlan_name']) ? ' ('.$r['vlan_name'].')' : '') : null,
                'nac_status' => $nac['status'] ?? null,
                'nac_user' => $nac['username'] ?? null,
                'port_status' => ucfirst((string) ($r['ifOperStatus'] ?? 'unknown')),
                'is_edge_port' => ! $trunkInfo['is_trunk'],
                'lldp_neighbor' => $trunkInfo['neighbor_host'],
                'last_seen' => $lastSeen,
                'last_seen_human' => self::humanAge($lastSeen),
                'observed_ports_count' => count($portsPerMac[$mNorm] ?? []),
                'confidence' => $confidence,
                'sources' => $sources,
            ];
        }

        // Add NAC-only endpoints not already matched via FDB
        foreach ($nacStandaloneRows as $nr) {
            $mNorm = self::normalizeMac((string) ($nr['mac_address'] ?? '')) ?? '';
            $portId = (int) ($nr['port_id'] ?? 0);
            if (isset($seenPortMac[$portId.'|'.$mNorm])) {
                continue;
            }
            $seenPortMac[$portId.'|'.$mNorm] = true;
            $trunkInfo = $trunkInfoByPort[$portId] ?? ['is_trunk' => false, 'neighbor_type' => null, 'neighbor_host' => null];
            $lastSeen = ! empty($nr['last_polled']) ? (string) $nr['last_polled'] : null;
            $portUp = strtolower((string) ($nr['ifOperStatus'] ?? '')) === 'up';
            $hasArp = isset($ipByMac[$mNorm]);

            $results[] = [
                'ip' => ($nr['ip_address'] ?? '') ?: ($ipByMac[$mNorm] ?? null),
                'mac' => self::formatMac($mNorm),
                'vendor' => $vendorByMac[$mNorm] ?? null,
                'vrf' => $vrfByMac[$mNorm] ?? null,
                'site' => (string) ($nr['site_name'] ?? 'Unassigned'),
                'location_id' => (int) ($nr['location_id'] ?? 0),
                'switch' => (string) ($nr['hostname'] ?? ''),
                'device_id' => (int) ($nr['device_id'] ?? 0),
                'interface' => (string) ($nr['ifName'] ?? ''),
                'if_alias' => (string) ($nr['ifAlias'] ?? ''),
                'port_id' => $portId,
                'vlan' => ! empty($nr['vlan']) ? (string) $nr['vlan'] : null,
                'nac_status' => (string) (($nr['authz_status'] ?? '') ?: ($nr['authc_status'] ?? '') ?: 'authenticated'),
                'nac_user' => ! empty($nr['username']) ? (string) $nr['username'] : null,
                'port_status' => ucfirst((string) ($nr['ifOperStatus'] ?? 'unknown')),
                'is_edge_port' => ! $trunkInfo['is_trunk'],
                'lldp_neighbor' => $trunkInfo['neighbor_host'],
                'last_seen' => $lastSeen,
                'last_seen_human' => self::humanAge($lastSeen),
                'observed_ports_count' => 1,
                'confidence' => self::computeConfidence($trunkInfo['is_trunk'], $portUp, true, false, $hasArp, $lastSeen),
                'sources' => array_values(array_filter(['802.1X / NAC', $hasArp ? 'LibreNMS ARP' : null])),
            ];
        }

        // If neither FDB nor NAC matched, still surface ARP / IPv6 ND observations!
        if ($results === [] && $arpFallbackRows !== []) {
            foreach ($arpFallbackRows as $ar) {
                $mNorm = self::normalizeMac((string) ($ar['mac_address'] ?? '')) ?? '';
                $lastSeen = ! empty($ar['updated_at']) ? (string) $ar['updated_at'] : (! empty($ar['last_polled']) ? (string) $ar['last_polled'] : null);
                $results[] = [
                    'ip' => (string) ($ar['ipv4_address'] ?? $query),
                    'mac' => self::formatMac($mNorm),
                    'vendor' => $vendorByMac[$mNorm] ?? null,
                    'vrf' => ! empty($ar['context_name']) ? (string) $ar['context_name'] : null,
                    'site' => (string) ($ar['site_name'] ?? 'Unassigned'),
                    'location_id' => (int) ($ar['location_id'] ?? 0),
                    'switch' => (string) ($ar['hostname'] ?? ''),
                    'device_id' => (int) ($ar['device_id'] ?? 0),
                    'interface' => (string) ($ar['ifName'] ?? 'L3 SVI/ARP'),
                    'if_alias' => (string) ($ar['ifAlias'] ?? ''),
                    'port_id' => (int) ($ar['port_id'] ?? 0),
                    'vlan' => null,
                    'nac_status' => null,
                    'nac_user' => null,
                    'port_status' => ucfirst((string) ($ar['ifOperStatus'] ?? 'unknown')),
                    'is_edge_port' => false,
                    'lldp_neighbor' => null,
                    'last_seen' => $lastSeen,
                    'last_seen_human' => self::humanAge($lastSeen),
                    'observed_ports_count' => 0,
                    'confidence' => self::computeConfidence(false, true, false, false, true, $lastSeen),
                    'sources' => [$isIpv6 ? 'IPv6 ND' : 'LibreNMS ARP'],
                ];
            }
        }

        // Rank by confidence descending, then edge access port, then active port
        usort($results, static fn (array $a, array $b): int => ($b['confidence'] ?? 0) <=> ($a['confidence'] ?? 0)
            ?: (($b['is_edge_port'] ?? false) ? 1 : 0) <=> (($a['is_edge_port'] ?? false) ? 1 : 0)
            ?: ($b['port_status'] === 'Up' ? 1 : 0) <=> ($a['port_status'] === 'Up' ? 1 : 0));

        return $results;
    }

    /**
     * Explainable 0–100 confidence score for an endpoint port observation.
     */
    public static function computeConfidence(
        bool $isTrunk,
        bool $portUp,
        bool $hasNac,
        bool $hasFdb,
        bool $hasArp,
        ?string $lastSeen,
        ?int $now = null,
    ): int {
        $score = 20;
        if ($hasFdb) {
            $score += 20;
        }
        if (! $isTrunk) {
            $score += 25;
        } else {
            $score -= 30;
        }
        if ($portUp) {
            $score += 10;
        }
        if ($hasNac) {
            $score += 20;
        }
        if ($hasArp) {
            $score += 5;
        }

        if ($lastSeen !== null) {
            $ts = strtotime($lastSeen);
            if ($ts !== false) {
                $ageSec = max(0, ($now ?? time()) - $ts);
                if ($ageSec <= 900) {
                    $score += 10;
                } elseif ($ageSec > 86400) {
                    $score -= 20;
                } elseif ($ageSec > 3600) {
                    $score -= 8;
                }
            }
        }

        return max(5, min(100, $score));
    }

    public static function normalizeMac(string $raw): ?string
    {
        $hex = strtolower(preg_replace('/[^a-fA-F0-9]/', '', $raw) ?? '');

        return strlen($hex) === 12 ? $hex : null;
    }

    public static function formatMac(string $hex12): string
    {
        return strlen($hex12) === 12 ? implode(':', str_split(strtoupper($hex12), 2)) : $hex12;
    }

    /**
     * Index-friendly MAC string variants so SQL queries use `WHERE mac_address IN (...)`
     * instead of unindexed `REPLACE(LOWER(mac_address))` table scans.
     *
     * @return array<int, string>
     */
    public static function macVariants(string $hex12): array
    {
        if (strlen($hex12) !== 12) {
            return [$hex12];
        }
        $low = strtolower($hex12);
        $up = strtoupper($hex12);
        $colonLow = implode(':', str_split($low, 2));
        $colonUp = strtoupper($colonLow);
        $dashLow = implode('-', str_split($low, 2));
        $dotLow = implode('.', str_split($low, 4));

        return [$low, $up, $colonLow, $colonUp, $dashLow, $dotLow];
    }

    /** @return array<int, string> */
    public static function ipv6Variants(string $ip): array
    {
        $out = [$ip, strtolower($ip)];
        $packed = @inet_pton($ip);
        if ($packed !== false) {
            $comp = @inet_ntop($packed);
            if (is_string($comp)) {
                $out[] = $comp;
            }
            $hex = bin2hex($packed);
            if (strlen($hex) === 32) {
                $out[] = implode(':', str_split($hex, 4));
            }
        }

        return array_values(array_unique($out));
    }

    /** @param array<int, int>|null $allowedLocs @param array<int, int>|null $allowedDevs */
    private function applyScope(object $query, ?array $allowedLocs, ?array $allowedDevs): void
    {
        if ($allowedLocs !== null) {
            $query->whereIn('d.location_id', $allowedLocs);
        }
        if ($allowedDevs !== null) {
            $query->whereIn('d.device_id', $allowedDevs);
        }
    }

    /**
     * Query `links` ONLY for candidate ports, marking a port as an inter-switch trunk ONLY
     * when the LLDP/CDP neighbor is an actual infrastructure device (not an IP phone or AP).
     *
     * @param array<int, int> $portIds
     * @return array<int, array{is_trunk:bool, neighbor_type:?string, neighbor_host:?string}>
     */
    private function classifyLldpTrunks(array $portIds): array
    {
        if ($portIds === []) {
            return [];
        }

        $out = [];
        try {
            if (! Schema::hasTable('links')) {
                return [];
            }
            $rows = DB::table('links as lk')
                ->leftJoin('devices as rd', 'rd.device_id', '=', 'lk.remote_device_id')
                ->whereIn('lk.local_port_id', $portIds)
                ->where('lk.active', 1)
                ->get(['lk.local_port_id', 'lk.remote_device_id', 'lk.remote_hostname', 'lk.remote_platform', 'rd.type as remote_type']);

            foreach ($rows as $r) {
                $pid = (int) $r->local_port_id;
                $rType = strtolower(trim((string) ($r->remote_type ?? '')));
                $rPlat = strtolower(trim((string) ($r->remote_platform ?? '')));
                $rHost = trim((string) ($r->remote_hostname ?? ''));

                $isEndpointNeighbor = (bool) preg_match('/\b(phone|voip|polycom|yealink|sip|camera|printer|ap|access point|aruba ap|workstation)\b/', $rPlat.' '.$rType);
                $isInfraTrunk = ! $isEndpointNeighbor && (
                    ((int) ($r->remote_device_id ?? 0)) > 0
                    && in_array($rType, ['network', 'firewall', 'loadbalancer', ''], true)
                );

                $out[$pid] = [
                    'is_trunk' => $isInfraTrunk,
                    'neighbor_type' => $rType ?: null,
                    'neighbor_host' => $rHost !== '' ? $rHost : null,
                ];
            }
        } catch (Throwable) {
            // Non-fatal
        }

        return $out;
    }

    /**
     * Look up hardware manufacturer from LibreNMS's locally stored `vendor_ouis` table.
     *
     * @param array<int, string> $hex12List
     * @return array<string, string>
     */
    private function lookupVendors(array $hex12List): array
    {
        if ($hex12List === []) {
            return [];
        }

        $out = [];
        try {
            if (! Schema::hasTable('vendor_ouis')) {
                return [];
            }
            $prefixes = [];
            foreach ($hex12List as $m) {
                $p6 = strtoupper(substr($m, 0, 6));
                $prefixes[$p6] = $p6;
                $prefixes[strtolower($p6)] = strtolower($p6);
            }
            $rows = DB::table('vendor_ouis')
                ->whereIn('oui', array_values($prefixes))
                ->get(['oui', 'vendor']);

            $map = [];
            foreach ($rows as $r) {
                $map[strtoupper((string) $r->oui)] = (string) $r->vendor;
            }
            foreach ($hex12List as $m) {
                $p6 = strtoupper(substr($m, 0, 6));
                if (isset($map[$p6])) {
                    $out[$m] = $map[$p6];
                }
            }
        } catch (Throwable) {
            // Non-fatal
        }

        return $out;
    }

    private static function humanAge(?string $tsStr): string
    {
        if ($tsStr === null || trim($tsStr) === '') {
            return 'unknown';
        }
        $ts = strtotime($tsStr);
        if ($ts === false) {
            return $tsStr;
        }
        $sec = max(0, time() - $ts);

        return $sec < 60 ? $sec.'s ago' : IncidentHandoverService::formatDuration((int) floor($sec / 60)).' ago';
    }
}
