<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Unified LAN Endpoint Finder (IP / MAC -> Site, Switch, Access Interface, VLAN, NAC, Port Status).
 *
 * Uses LibreNMS native ARP (`ipv4_mac`), FDB (`ports_fdb`), LLDP/CDP uplinks (`links`),
 * VLANs (`vlans`), and 802.1X NAC (`ports_nac`) tables — filtering out inter-switch trunk/uplink ports
 * to pinpoint the exact access edge switchport in a single query.
 */
final class EndpointFinderService
{
    /**
     * Locate an endpoint by IPv4 address or MAC address (any format: aa:bb:cc:dd:ee:ff, aabb.ccdd.eeff, aabbccddeeff).
     *
     * @param array<int, int>|null $allowedLocationIds Null = all locations allowed.
     * @return array{
     *   query: string,
     *   type: 'ip'|'mac'|'unknown',
     *   results: array<int, array<string, mixed>>
     * }
     */
    public function find(string $query, ?array $allowedLocationIds = null): array
    {
        $q = trim($query);
        if ($q === '' || $allowedLocationIds === []) {
            return ['query' => $q, 'type' => 'unknown', 'results' => []];
        }

        $isIp = filter_var($q, FILTER_VALIDATE_IP) !== false;
        $macNorm = self::normalizeMac($q);
        $type = $isIp ? 'ip' : ($macNorm !== null ? 'mac' : 'unknown');

        if ($type === 'unknown') {
            return ['query' => $q, 'type' => 'unknown', 'results' => []];
        }

        $macCandidates = [];
        $ipByMac = [];

        // 1. Resolve IP <-> MAC via LibreNMS ipv4_mac (ARP table)
        try {
            if ($isIp && Schema::hasTable('ipv4_mac')) {
                $arpRows = DB::table('ipv4_mac')
                    ->where('ipv4_address', $q)
                    ->limit(10)
                    ->get(['mac_address', 'ipv4_address', 'port_id', 'device_id']);
                foreach ($arpRows as $ar) {
                    $m = self::normalizeMac((string) ($ar->mac_address ?? ''));
                    if ($m !== null) {
                        $macCandidates[$m] = $m;
                        $ipByMac[$m] = (string) $ar->ipv4_address;
                    }
                }
            } elseif ($macNorm !== null) {
                $macCandidates[$macNorm] = $macNorm;
                if (Schema::hasTable('ipv4_mac')) {
                    $arp = DB::table('ipv4_mac')
                        ->whereRaw("REPLACE(REPLACE(LOWER(mac_address), ':', ''), '-', '') = ?", [$macNorm])
                        ->first(['ipv4_address']);
                    if ($arp !== null && ! empty($arp->ipv4_address)) {
                        $ipByMac[$macNorm] = (string) $arp->ipv4_address;
                    }
                }
            }
        } catch (Throwable) {
            // Non-fatal
        }

        if ($macCandidates === []) {
            return ['query' => $q, 'type' => $type, 'results' => []];
        }

        // Collect known LLDP/CDP inter-switch uplink port IDs to deprioritize trunks
        $uplinkPortIds = [];
        try {
            if (Schema::hasTable('links')) {
                $uplinkPortIds = DB::table('links')
                    ->whereNotNull('local_port_id')
                    ->distinct()
                    ->pluck('local_port_id')
                    ->map(static fn ($id): int => (int) $id)
                    ->flip()
                    ->all();
            }
        } catch (Throwable) {
            // Non-fatal
        }

        $results = [];

        // 2. Query FDB (`ports_fdb`) joined with ports, devices, locations, vlans
        try {
            if (Schema::hasTable('ports_fdb')) {
                $fdbQuery = DB::table('ports_fdb as f')
                    ->join('ports as p', 'p.port_id', '=', 'f.port_id')
                    ->join('devices as d', 'd.device_id', '=', 'f.device_id')
                    ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                    ->leftJoin('vlans as v', 'v.vlan_id', '=', 'f.vlan_id')
                    ->whereIn(DB::raw("REPLACE(REPLACE(LOWER(f.mac_address), ':', ''), '-', '')"), array_values($macCandidates))
                    ->limit(30);

                if ($allowedLocationIds !== null) {
                    $fdbQuery->whereIn('d.location_id', $allowedLocationIds);
                }

                $rows = $fdbQuery->get([
                    'f.mac_address',
                    'd.device_id',
                    'd.hostname',
                    'd.location_id',
                    'l.location as site_name',
                    'p.port_id',
                    'p.ifName',
                    'p.ifAlias',
                    'p.ifOperStatus',
                    'v.vlan_vlan',
                    'v.vlan_name',
                ]);

                foreach ($rows as $r) {
                    $mNorm = self::normalizeMac((string) $r->mac_address) ?? '';
                    $portId = (int) $r->port_id;
                    $isUplink = isset($uplinkPortIds[$portId]);
                    $nac = $this->lookupNac($portId, $mNorm);

                    $sources = ['LibreNMS FDB'];
                    if (isset($ipByMac[$mNorm])) {
                        $sources[] = 'LibreNMS ARP';
                    }
                    if ($nac !== null) {
                        $sources[] = '802.1X / NAC';
                    }

                    $results[] = [
                        'ip' => $ipByMac[$mNorm] ?? ($isIp ? $q : null),
                        'mac' => self::formatMac($mNorm),
                        'site' => (string) ($r->site_name ?? 'Unassigned'),
                        'location_id' => (int) ($r->location_id ?? 0),
                        'switch' => (string) $r->hostname,
                        'device_id' => (int) $r->device_id,
                        'interface' => (string) ($r->ifName ?? ''),
                        'if_alias' => (string) ($r->ifAlias ?? ''),
                        'port_id' => $portId,
                        'vlan' => $r->vlan_vlan !== null ? (string) $r->vlan_vlan.(! empty($r->vlan_name) ? ' ('.$r->vlan_name.')' : '') : null,
                        'nac_status' => $nac['status'] ?? null,
                        'nac_user' => $nac['username'] ?? null,
                        'port_status' => ucfirst((string) ($r->ifOperStatus ?? 'unknown')),
                        'is_edge_port' => ! $isUplink,
                        'sources' => $sources,
                    ];
                }
            }
        } catch (Throwable) {
            // Non-fatal
        }

        // Edge access ports first, then active ports
        usort($results, static fn (array $a, array $b): int => ($b['is_edge_port'] ? 1 : 0) <=> ($a['is_edge_port'] ? 1 : 0)
            ?: ($b['port_status'] === 'Up' ? 1 : 0) <=> ($a['port_status'] === 'Up' ? 1 : 0));

        return [
            'query' => $q,
            'type' => $type,
            'results' => $results,
        ];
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

    /** @return array{status:string, username:?string}|null */
    private function lookupNac(int $portId, string $macNorm): ?array
    {
        try {
            if (! Schema::hasTable('ports_nac')) {
                return null;
            }
            $row = DB::table('ports_nac')
                ->where('port_id', $portId)
                ->whereRaw("REPLACE(REPLACE(LOWER(mac_address), ':', ''), '-', '') = ?", [$macNorm])
                ->first(['authz_status', 'authc_status', 'username']);
            if ($row === null) {
                return null;
            }

            return [
                'status' => trim((string) ($row->authz_status ?: $row->authc_status ?: 'Known')),
                'username' => ! empty($row->username) ? (string) $row->username : null,
            ];
        } catch (Throwable) {
            return null;
        }
    }
}
