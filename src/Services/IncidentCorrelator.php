<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

/**
 * Multi-Signal Topology-Aware Alert Correlation Engine.
 *
 * Replaces naïve site-level grouping (`loc:$id`) with Union-Find clustering driven by:
 *  1. Time proximity (within configurable correlation window, default 30 minutes)
 *  2. Alert category (`availability`, `optical_physical`, `power_hardware`, `security_nac`, `routing_wan`, `performance`, `other`)
 *  3. Device dependencies (`device_relationships`: direct parent-child OR shared upstream parent)
 *  4. LLDP/CDP neighbor adjacency (`links` table)
 *  5. Common stack / chassis prefix (e.g., `sw-stack-01` & `sw-stack-02`)
 *  6. Shared infrastructure / same-rule storm within tight time window (e.g., RADIUS failure causing NAC alerts across switches)
 *
 * Unrelated simultaneous events at the same factory (e.g., access switch power loss +
 * unrelated optical RX alert + RADIUS NAC errors) stay cleanly separated into distinct incidents!
 */
final class IncidentCorrelator
{
    public const DEFAULT_WINDOW_SECONDS = 1800; // 30 minutes
    public const SHARED_INFRA_WINDOW_SECONDS = 600; // 10 minutes for same-rule shared infra (e.g. RADIUS/NAC)

    /**
     * Cluster raw alerts into explainable topology-aware incident groups.
     *
     * @param array<int, array<string, mixed>> $rawAlerts
     * @param array{
     *   parents_by_child?: array<int, array<int, int>>,
     *   lldp_neighbors?: array<int, array<int, int>>
     * } $topology
     * @return array<int, array{
     *   fingerprint: string,
     *   location_id: int,
     *   site_name: string,
     *   category: string,
     *   correlation_reasons: array<int, string>,
     *   root_device_id: ?int,
     *   root_hostname: ?string,
     *   raw_alerts: array<int, array<string, mixed>>
     * }>
     */
    public static function cluster(
        array $rawAlerts,
        array $topology = [],
        int $windowSeconds = self::DEFAULT_WINDOW_SECONDS,
    ): array {
        $n = count($rawAlerts);
        if ($n === 0) {
            return [];
        }

        $parentsByChild = $topology['parents_by_child'] ?? [];
        $lldpNeighbors = $topology['lldp_neighbors'] ?? [];

        // Pre-compute per-alert features
        $meta = [];
        for ($i = 0; $i < $n; $i++) {
            $a = $rawAlerts[$i];
            $devId = (int) ($a['device_id'] ?? 0);
            $locId = (int) ($a['location_id'] ?? 0);
            $site = trim((string) ($a['site_name'] ?? '')) ?: 'Unassigned Site';
            $ts = ! empty($a['timestamp']) ? (strtotime((string) $a['timestamp']) ?: 0) : 0;
            $cat = self::classifyAlertCategory($a);
            $rule = strtolower(trim((string) ($a['rule_name'] ?? '')));
            $host = strtolower(trim((string) ($a['hostname'] ?? '')));

            $meta[$i] = [
                'device_id' => $devId,
                'location_id' => $locId,
                'site_name' => $site,
                'ts' => $ts,
                'category' => $cat,
                'rule' => $rule,
                'stack_prefix' => self::extractStackPrefix($host),
                'is_down' => ((int) ($a['device_status'] ?? 1)) === 0,
            ];
        }

        // Union-Find
        $parent = range(0, $n - 1);
        $find = static function (int $x) use (&$parent, &$find): int {
            if ($parent[$x] !== $x) {
                $parent[$x] = $find($parent[$x]);
            }

            return $parent[$x];
        };
        $union = static function (int $a, int $b) use (&$parent, &$find): void {
            $ra = $find($a);
            $rb = $find($b);
            if ($ra !== $rb) {
                $parent[$rb] = $ra;
            }
        };

        $reasonsByPair = [];

        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                $mA = $meta[$i];
                $mB = $meta[$j];

                // Must be at the same site (or directly linked via dependency/LLDP across adjacent records)
                $sameSite = ($mA['location_id'] > 0 && $mA['location_id'] === $mB['location_id'])
                    || ($mA['location_id'] === 0 && $mB['location_id'] === 0 && $mA['site_name'] === $mB['site_name']);
                if (! $sameSite) {
                    continue;
                }

                $timeDiff = ($mA['ts'] > 0 && $mB['ts'] > 0) ? abs($mA['ts'] - $mB['ts']) : 0;
                $reason = self::evaluatePairCorrelation($mA, $mB, $timeDiff, $windowSeconds, $parentsByChild, $lldpNeighbors);
                if ($reason !== null) {
                    $union($i, $j);
                    $reasonsByPair[] = [$i, $reason];
                }
            }
        }

        // Assemble clusters
        $clusters = [];
        $clusterReasons = [];
        for ($i = 0; $i < $n; $i++) {
            $root = $find($i);
            $clusters[$root][] = $i;
        }
        foreach ($reasonsByPair as [$idx, $reason]) {
            $root = $find($idx);
            $clusterReasons[$root][$reason] = true;
        }

        $out = [];
        foreach ($clusters as $root => $indices) {
            $alerts = [];
            $catCounts = [];
            $devIds = [];
            $downDevIds = [];
            $hostByDev = [];

            foreach ($indices as $idx) {
                $a = $rawAlerts[$idx];
                $alerts[] = $a;
                $c = $meta[$idx]['category'];
                $catCounts[$c] = ($catCounts[$c] ?? 0) + 1;
                $dId = $meta[$idx]['device_id'];
                if ($dId > 0) {
                    $devIds[$dId] = true;
                    $hostByDev[$dId] = (string) ($a['hostname'] ?? '');
                    if ($meta[$idx]['is_down']) {
                        $downDevIds[$dId] = true;
                    }
                }
            }

            // Pick dominant category (availability wins ties)
            arsort($catCounts);
            $primaryCategory = isset($catCounts['availability']) && $downDevIds !== []
                ? 'availability'
                : (string) array_key_first($catCounts);

            // Identify probable upstream root device if a dependency parent in this cluster is down
            $rootDevId = null;
            $rootHost = null;
            if (count($devIds) > 1) {
                $parentScores = [];
                foreach (array_keys($devIds) as $dId) {
                    foreach (($parentsByChild[$dId] ?? []) as $pId) {
                        if (isset($devIds[$pId])) {
                            $parentScores[$pId] = ($parentScores[$pId] ?? 0) + (isset($downDevIds[$pId]) ? 10 : 1);
                        }
                    }
                }
                if ($parentScores !== []) {
                    arsort($parentScores);
                    $rootDevId = (int) array_key_first($parentScores);
                    $rootHost = $hostByDev[$rootDevId] ?? null;
                }
            }

            // Deterministic independent fingerprint scoped to site + category + anchor device/rule
            $firstMeta = $meta[$indices[0]];
            $locId = $firstMeta['location_id'];
            $site = $firstMeta['site_name'];
            $sortedDevs = array_keys($devIds);
            sort($sortedDevs);
            $anchor = $rootDevId !== null
                ? 'root:'.$rootDevId
                : (count($sortedDevs) === 1
                    ? 'dev:'.$sortedDevs[0]
                    : 'set:'.substr(md5(implode(',', array_slice($sortedDevs, 0, 8))), 0, 10));
            $fingerprint = sprintf('loc:%d:%s:%s', $locId, $primaryCategory, $anchor);

            $out[] = [
                'fingerprint' => $fingerprint,
                'location_id' => $locId,
                'site_name' => $site,
                'category' => $primaryCategory,
                'correlation_reasons' => array_keys($clusterReasons[$root] ?? []),
                'root_device_id' => $rootDevId,
                'root_hostname' => $rootHost,
                'raw_alerts' => $alerts,
            ];
        }

        return $out;
    }

    /**
     * Classify an alert into a semantic operational category so unrelated events
     * (e.g., power outage vs fiber optical RX vs RADIUS/NAC) never merge blindly.
     *
     * @param array<string, mixed> $alert
     */
    public static function classifyAlertCategory(array $alert): string
    {
        $rule = strtolower(trim((string) ($alert['rule_name'] ?? '')));
        $isDown = ((int) ($alert['device_status'] ?? 1)) === 0;

        if (preg_match('/\b(nac|802\.1x|radius|mab|auth|unauth|dot1x|security)\b/', $rule)) {
            return 'security_nac';
        }
        if (preg_match('/\b(optical|dbm|sfp|transceiver|fiber|rx power|tx power|crc|errors|discards|flapping|lacp|port down|interface)\b/', $rule)) {
            return 'optical_physical';
        }
        if (preg_match('/\b(psu|power|redundan|stack|vfl|chassis|fan|temp|thermal|voltage|hardware)\b/', $rule)) {
            return 'power_hardware';
        }
        if (preg_match('/\b(bgp|ospf|wan|mpls|isp|tunnel|ipsec|vpn|routing|peer)\b/', $rule)) {
            return 'routing_wan';
        }
        if (preg_match('/\b(cpu|processor|memory|mempool|storage|disk|bandwidth|utiliz|saturation)\b/', $rule)) {
            return 'performance';
        }
        if ($isDown || preg_match('/\b(down|unreachable|icmp|ping|reboot|offline|availability|snmp)\b/', $rule)) {
            return 'availability';
        }

        return 'other';
    }

    /**
     * Evaluate whether two same-site alerts should correlate and return the human-readable reason (or null).
     *
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     * @param array<int, array<int, int>> $parentsByChild
     * @param array<int, array<int, int>> $lldpNeighbors
     */
    private static function evaluatePairCorrelation(
        array $a,
        array $b,
        int $timeDiff,
        int $windowSeconds,
        array $parentsByChild,
        array $lldpNeighbors,
    ): ?string {
        $devA = (int) $a['device_id'];
        $devB = (int) $b['device_id'];
        $catA = (string) $a['category'];
        $catB = (string) $b['category'];

        // 1. Same device: merge same category OR availability + power/routing/optical on same box
        if ($devA > 0 && $devA === $devB) {
            if ($catA === $catB) {
                return 'Same device & alert category';
            }
            if ($timeDiff <= $windowSeconds && self::categoriesCompatibleOnSameDevice($catA, $catB)) {
                return 'Same device correlated symptom within '.max(1, (int) round($timeDiff / 60)).'m';
            }

            return null;
        }

        // Cross-device correlation requires time proximity
        if ($timeDiff > $windowSeconds) {
            return null;
        }

        // 2. Direct device dependency (parent -> child) or shared upstream parent
        if ($devA > 0 && $devB > 0) {
            $parentsA = $parentsByChild[$devA] ?? [];
            $parentsB = $parentsByChild[$devB] ?? [];
            $directDep = in_array($devA, $parentsB, true) || in_array($devB, $parentsA, true);
            $sharedParents = array_intersect($parentsA, $parentsB);

            if ($directDep && self::categoriesCompatibleAcrossTopology($catA, $catB)) {
                return 'Device dependency (parent/child)';
            }
            if ($sharedParents !== [] && self::categoriesCompatibleAcrossTopology($catA, $catB)) {
                return 'Shared upstream parent device';
            }

            // 3. Direct LLDP/CDP adjacency (e.g., upstream switch + downstream switch or both ends of a fiber link)
            $adj = in_array($devB, $lldpNeighbors[$devA] ?? [], true) || in_array($devA, $lldpNeighbors[$devB] ?? [], true);
            if ($adj && self::categoriesCompatibleAcrossTopology($catA, $catB)) {
                return 'Direct LLDP/CDP adjacency';
            }
        }

        // 4. Common stack / chassis prefix (same category)
        if ($catA === $catB && $a['stack_prefix'] !== '' && $a['stack_prefix'] === $b['stack_prefix']) {
            return 'Common switch stack / chassis group';
        }

        // 5. Shared infrastructure same-rule storm within 10m (e.g., RADIUS server outage causing NAC errors on multiple switches,
        //    or site-wide power outage causing multiple devices unreachable within minutes)
        if (
            $catA === $catB
            && $timeDiff <= self::SHARED_INFRA_WINDOW_SECONDS
            && (
                ($catA === 'security_nac' && $a['rule'] !== '' && $a['rule'] === $b['rule'])
                || ($catA === 'routing_wan' && $a['rule'] !== '' && $a['rule'] === $b['rule'])
                || ($catA === 'availability' && $a['is_down'] && $b['is_down'])
            )
        ) {
            return $catA === 'availability'
                ? 'Simultaneous multi-device outage (within '.max(1, (int) round($timeDiff / 60)).'m)'
                : 'Shared infrastructure alert burst ('.$catA.')';
        }

        return null;
    }

    private static function categoriesCompatibleOnSameDevice(string $a, string $b): bool
    {
        $pair = [$a, $b];
        sort($pair);

        return in_array($pair, [
            ['availability', 'optical_physical'],
            ['availability', 'power_hardware'],
            ['availability', 'routing_wan'],
            ['optical_physical', 'routing_wan'],
        ], true);
    }

    private static function categoriesCompatibleAcrossTopology(string $a, string $b): bool
    {
        if ($a === $b) {
            return in_array($a, ['availability', 'optical_physical', 'routing_wan', 'power_hardware'], true);
        }

        $pair = [$a, $b];
        sort($pair);

        return in_array($pair, [
            ['availability', 'optical_physical'],
            ['availability', 'routing_wan'],
            ['availability', 'power_hardware'],
        ], true);
    }

    private static function extractStackPrefix(string $hostname): string
    {
        $short = explode('.', $hostname, 2)[0];
        if (preg_match('/^(.+?)[-_](?:sw|stk|stack|mbr|m|u|chassis)?\d{1,2}$/i', $short, $m)) {
            $prefix = trim($m[1], '-_');
            if (strlen($prefix) >= 4 && preg_match('/(stk|stack|vc|chassis|core|dist)/i', $short)) {
                return $prefix;
            }
        }

        return '';
    }
}
