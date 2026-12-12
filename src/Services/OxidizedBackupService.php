<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

use App\Facades\LibrenmsConfig;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Real Configuration Backup Compliance Engine powered by Oxidized.
 *
 * Completely independent of Inventory Completeness (serial/role/asset checks).
 * Distinguishes:
 *  - ok:      Last successful backup within freshness threshold (default 48h)
 *  - stale:   Last successful backup older than threshold (e.g. 30 days ago)
 *  - failed:  Last Oxidized backup attempt failed (no_connection, timeout, etc.)
 *  - missing: Eligible network device not present in Oxidized or never backed up
 *  - changed: Recent configuration change recorded in LibreNMS eventlog (24h)
 *
 * When Oxidized is not configured or unreachable, returns `has_telemetry = false`
 * so Ops Hub honestly displays `N/A` instead of guessing or substituting serial numbers.
 */
final class OxidizedBackupService
{
    public const DEFAULT_STALE_HOURS = 48;

    /** Default LibreNMS device types excluded from network config backup checks when LibreNMS config is absent. */
    private const DEFAULT_IGNORE_TYPES = ['server', 'workstation', 'printer', 'power', 'environment', 'storage', 'camera', 'appliance'];

    /**
     * Evaluate Oxidized backup health across all monitored devices in the allowed locations.
     *
     * @param array<int, int>|null $allowedLocationIds Null = all locations.
     * @return array{
     *   has_telemetry: bool,
     *   source: string,
     *   stale_hours: int,
     *   total_devices: int,
     *   compliant_count: int,
     *   failed_count: int,
     *   stale_count: int,
     *   missing_count: int,
     *   changed_24h_count: int,
     *   compliance_pct: ?float,
     *   by_location: array<int, array{total:int, compliant:int, failed:int, stale:int, missing:int, pct:?float}>,
     *   items: array<int, array<string, mixed>>
     * }
     */
    public function getBackupStatus(?array $allowedLocationIds = null, bool $forceRefresh = false, int $page = 1, int $perPage = 40): array
    {
        $staleHours = self::DEFAULT_STALE_HOURS;
        $baseUrl = $this->resolveOxidizedBaseUrl();

        if ($baseUrl === '') {
            return $this->emptyResult('Oxidized (not configured)', $staleHours, false, $page, $perPage);
        }

        $nodes = $this->fetchNodes($baseUrl, $forceRefresh);
        if ($nodes === null) {
            return $this->emptyResult('Oxidized (unreachable)', $staleHours, false, $page, $perPage);
        }

        if ($allowedLocationIds === []) {
            return $this->emptyResult('Oxidized', $staleHours, true, $page, $perPage);
        }

        try {
            $q = DB::table('devices as d')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('d.disabled', 0)
                ->where('d.ignore', 0);

            if ($allowedLocationIds !== null) {
                $q->whereIn('d.location_id', $allowedLocationIds);
            }

            $devices = $q->get(['d.device_id', 'd.location_id', 'd.hostname', 'd.sysName', 'd.ip', 'd.os', 'd.type', 'd.status', 'l.location as site'])
                ->map(static fn ($r): array => (array) $r)
                ->all();

            $changedIds = [];
            try {
                $since = gmdate('Y-m-d H:i:s', time() - 86400);
                $changedIds = DB::table('eventlog')
                    ->where('type', 'oxidized')
                    ->where('datetime', '>=', $since)
                    ->distinct()
                    ->pluck('device_id')
                    ->map(static fn ($v): int => (int) $v)
                    ->all();
            } catch (Throwable) {
                // Non-fatal
            }

            $ignoreTypes = $this->getIgnoredTypes();
            $ignoreOs = $this->getIgnoredOs();

            return self::evaluateDevices($devices, $nodes, $changedIds, $staleHours, null, $ignoreTypes, $ignoreOs, $page, $perPage);
        } catch (Throwable) {
            return $this->emptyResult('Oxidized (query error)', $staleHours, false, $page, $perPage);
        }
    }

    /**
     * Load a lightweight hostname-keyed Oxidized freshness index for ConfigCompliance,
     * ChangeIntelligence, and SiteReadinessReport services.
     *
     * @return array{configured:bool, nodes:array<string, array<string, mixed>>}
     */
    public function loadIndex(bool $forceRefresh = false, int $staleHours = self::DEFAULT_STALE_HOURS): array
    {
        $baseUrl = $this->resolveOxidizedBaseUrl();
        if ($baseUrl === '') {
            return ['configured' => false, 'nodes' => []];
        }

        $rawNodes = $this->fetchNodes($baseUrl, $forceRefresh);
        if ($rawNodes === null) {
            return ['configured' => false, 'nodes' => []];
        }

        $nowTs = time();
        $staleCutoff = $nowTs - (max(1, $staleHours) * 3600);
        $changedCutoff = $nowTs - 86400;
        $index = [];

        foreach ($rawNodes as $node) {
            if (! is_array($node)) {
                continue;
            }
            $rawName = trim((string) ($node['name'] ?? ''));
            $nameLower = strtolower($rawName);
            if ($nameLower === '') {
                continue;
            }

            $oxStatus = strtolower(trim((string) ($node['status'] ?? ($node['last']['status'] ?? 'never'))));
            $lastTimeStr = (string) ($node['last']['end'] ?? $node['last']['time'] ?? $node['time'] ?? '');
            $lastTs = $lastTimeStr !== '' ? strtotime($lastTimeStr) : false;
            $ageHours = $lastTs !== false ? round(max(0, $nowTs - $lastTs) / 3600.0, 1) : null;
            $isStale = $lastTs !== false && $lastTs < $staleCutoff;

            if ($oxStatus === 'never' || ($lastTs === false && $oxStatus !== 'success')) {
                $normStatus = 'missing';
            } elseif ($oxStatus !== 'success') {
                $normStatus = 'failed';
            } elseif ($isStale) {
                $normStatus = 'stale';
            } else {
                $normStatus = 'ok';
            }

            $entry = [
                'name' => $rawName,
                'status' => $normStatus,
                'oxidized_status' => $oxStatus,
                'is_stale' => $isStale,
                'age_hours' => $ageHours,
                'last_end_ts' => $lastTs !== false ? $lastTs : null,
                'changed_24h' => $oxStatus === 'success' && $lastTs !== false && $lastTs >= $changedCutoff,
            ];

            $index[$nameLower] = $entry;
            $short = explode('.', $nameLower, 2)[0];
            if ($short !== '' && ! isset($index[$short])) {
                $index[$short] = $entry;
            }
        }

        return ['configured' => true, 'nodes' => $index];
    }

    /**
     * Pure, deterministic evaluator comparing monitored devices against Oxidized `/nodes.json`.
     *
     * @param array<int, array<string, mixed>> $devices
     * @param array<int, array<string, mixed>> $oxidizedNodes
     * @param array<int, int> $changedDeviceIds
     * @param array<int, string> $ignoreTypes
     * @param array<int, string> $ignoreOs
     * @return array{
     *   has_telemetry: bool,
     *   source: string,
     *   stale_hours: int,
     *   total_devices: int,
     *   compliant_count: int,
     *   failed_count: int,
     *   stale_count: int,
     *   missing_count: int,
     *   changed_24h_count: int,
     *   compliance_pct: ?float,
     *   by_location: array<int, array{total:int, compliant:int, failed:int, stale:int, missing:int, pct:?float}>,
     *   items: array<int, array<string, mixed>>
     * }
     */
    public static function evaluateDevices(
        array $devices,
        array $oxidizedNodes,
        array $changedDeviceIds = [],
        int $staleAfterHours = self::DEFAULT_STALE_HOURS,
        ?int $now = null,
        array $ignoreTypes = self::DEFAULT_IGNORE_TYPES,
        array $ignoreOs = [],
        int $page = 1,
        int $perPage = 40,
    ): array {
        $nowTs = $now ?? time();
        $staleCutoff = $nowTs - (max(1, $staleAfterHours) * 3600);
        $changedLookup = array_fill_keys($changedDeviceIds, true);
        $ignoreTypesLower = array_map('strtolower', $ignoreTypes);
        $ignoreOsLower = array_map('strtolower', $ignoreOs);

        // Index Oxidized nodes by lowercase name, shortname, and IP
        $nodeMap = [];
        foreach ($oxidizedNodes as $node) {
            if (! is_array($node)) {
                continue;
            }
            $name = strtolower(trim((string) ($node['name'] ?? '')));
            $ip = strtolower(trim((string) ($node['ip'] ?? '')));
            if ($name !== '') {
                $nodeMap[$name] = $node;
                $short = explode('.', $name, 2)[0];
                if ($short !== '' && ! isset($nodeMap[$short])) {
                    $nodeMap[$short] = $node;
                }
            }
            if ($ip !== '' && ! isset($nodeMap[$ip])) {
                $nodeMap[$ip] = $node;
            }
        }

        $total = 0;
        $compliant = 0;
        $failed = 0;
        $stale = 0;
        $missing = 0;
        $changedCount = 0;
        $byLocation = [];
        $issues = [];

        foreach ($devices as $dev) {
            $devId = (int) ($dev['device_id'] ?? 0);
            $locId = (int) ($dev['location_id'] ?? 0);
            $host = strtolower(trim((string) ($dev['hostname'] ?? '')));
            $shortHost = explode('.', $host, 2)[0];
            $sysName = strtolower(trim((string) ($dev['sysName'] ?? '')));
            $ip = strtolower(trim((string) ($dev['ip'] ?? '')));
            $type = strtolower(trim((string) ($dev['type'] ?? '')));
            $os = strtolower(trim((string) ($dev['os'] ?? '')));

            $node = $nodeMap[$host]
                ?? ($shortHost !== '' ? ($nodeMap[$shortHost] ?? null) : null)
                ?? ($sysName !== '' ? ($nodeMap[$sysName] ?? null) : null)
                ?? ($ip !== '' ? ($nodeMap[$ip] ?? null) : null);

            // Skip devices excluded from Oxidized (servers, printers, UPS, etc.) unless they are explicitly tracked in Oxidized
            if ($node === null && (in_array($type, $ignoreTypesLower, true) || in_array($os, $ignoreOsLower, true))) {
                continue;
            }

            $total++;
            if ($locId > 0 && ! isset($byLocation[$locId])) {
                $byLocation[$locId] = ['total' => 0, 'compliant' => 0, 'failed' => 0, 'stale' => 0, 'missing' => 0, 'pct' => null];
            }
            if ($locId > 0) {
                $byLocation[$locId]['total']++;
            }

            $wasChanged = isset($changedLookup[$devId]);
            if ($wasChanged) {
                $changedCount++;
            }

            if ($node === null) {
                $missing++;
                if ($locId > 0) {
                    $byLocation[$locId]['missing']++;
                }
                $issues[] = [
                    'device_id' => $devId,
                    'location_id' => $locId,
                    'hostname' => (string) ($dev['hostname'] ?? ''),
                    'site' => (string) ($dev['site'] ?? '—'),
                    'os' => (string) ($dev['os'] ?? ''),
                    'backup_status' => 'missing',
                    'severity' => 'warning',
                    'oxidized_status' => 'not_in_oxidized',
                    'last_backup_at' => null,
                    'age_human' => 'Never',
                    'config_changed_24h' => $wasChanged,
                    'message' => 'Missing from Oxidized inventory (never backed up)',
                ];
                continue;
            }

            $oxStatus = strtolower(trim((string) ($node['status'] ?? ($node['last']['status'] ?? 'never'))));
            $lastTimeStr = (string) ($node['last']['end'] ?? $node['last']['time'] ?? $node['time'] ?? '');
            $lastTs = $lastTimeStr !== '' ? strtotime($lastTimeStr) : false;

            if ($oxStatus === 'never' || ($lastTs === false && $oxStatus !== 'success')) {
                $missing++;
                if ($locId > 0) {
                    $byLocation[$locId]['missing']++;
                }
                $issues[] = [
                    'device_id' => $devId,
                    'location_id' => $locId,
                    'hostname' => (string) ($dev['hostname'] ?? ''),
                    'site' => (string) ($dev['site'] ?? '—'),
                    'os' => (string) ($dev['os'] ?? ''),
                    'backup_status' => 'missing',
                    'severity' => 'warning',
                    'oxidized_status' => $oxStatus ?: 'never',
                    'last_backup_at' => null,
                    'age_human' => 'Never',
                    'config_changed_24h' => $wasChanged,
                    'message' => 'In Oxidized but never backed up successfully',
                ];
                continue;
            }

            $ageMinutes = $lastTs !== false ? max(0, (int) floor(($nowTs - $lastTs) / 60)) : null;
            $ageHuman = $ageMinutes !== null ? IncidentHandoverService::formatDuration($ageMinutes).' ago' : 'Unknown';

            if ($oxStatus !== 'success') {
                $failed++;
                if ($locId > 0) {
                    $byLocation[$locId]['failed']++;
                }
                $issues[] = [
                    'device_id' => $devId,
                    'location_id' => $locId,
                    'hostname' => (string) ($dev['hostname'] ?? ''),
                    'site' => (string) ($dev['site'] ?? '—'),
                    'os' => (string) ($dev['os'] ?? ''),
                    'backup_status' => 'failed',
                    'severity' => 'critical',
                    'oxidized_status' => $oxStatus,
                    'last_backup_at' => $lastTs !== false ? gmdate('Y-m-d H:i', $lastTs).' UTC' : null,
                    'age_human' => $ageHuman,
                    'config_changed_24h' => $wasChanged,
                    'message' => sprintf('Last backup failed (%s · %s)', $oxStatus, $ageHuman),
                ];
                continue;
            }

            if ($lastTs !== false && $lastTs < $staleCutoff) {
                $stale++;
                if ($locId > 0) {
                    $byLocation[$locId]['stale']++;
                }
                $issues[] = [
                    'device_id' => $devId,
                    'location_id' => $locId,
                    'hostname' => (string) ($dev['hostname'] ?? ''),
                    'site' => (string) ($dev['site'] ?? '—'),
                    'os' => (string) ($dev['os'] ?? ''),
                    'backup_status' => 'stale',
                    'severity' => 'warning',
                    'oxidized_status' => 'success',
                    'last_backup_at' => gmdate('Y-m-d H:i', $lastTs).' UTC',
                    'age_human' => $ageHuman,
                    'config_changed_24h' => $wasChanged,
                    'message' => sprintf('Backup outdated — last succeeded %s (>%dh)', $ageHuman, $staleAfterHours),
                ];
                continue;
            }

            $compliant++;
            if ($locId > 0) {
                $byLocation[$locId]['compliant']++;
            }
        }

        foreach ($byLocation as $locId => $stats) {
            $byLocation[$locId]['pct'] = $stats['total'] > 0
                ? round(($stats['compliant'] / $stats['total']) * 100.0, 1)
                : null;
        }

        $rank = ['failed' => 3, 'missing' => 2, 'stale' => 1];
        usort($issues, static fn (array $a, array $b): int => ($rank[$b['backup_status']] ?? 0) <=> ($rank[$a['backup_status']] ?? 0)
            ?: strcmp($a['hostname'], $b['hostname']));

        $totalIssues = count($issues);
        $safePerPage = max(1, min(200, $perPage));
        $safePage = max(1, $page);
        $offset = ($safePage - 1) * $safePerPage;
        $pageItems = array_slice($issues, $offset, $safePerPage);

        return [
            'has_telemetry' => true,
            'source' => 'Oxidized',
            'stale_hours' => $staleAfterHours,
            'total_devices' => $total,
            'compliant_count' => $compliant,
            'failed_count' => $failed,
            'stale_count' => $stale,
            'missing_count' => $missing,
            'changed_24h_count' => $changedCount,
            'compliance_pct' => $total > 0 ? round(($compliant / $total) * 100.0, 1) : null,
            'by_location' => $byLocation,
            'total' => $totalIssues,
            'returned' => count($pageItems),
            'has_more' => ($offset + count($pageItems)) < $totalIssues,
            'page' => $safePage,
            'per_page' => $safePerPage,
            'items' => $pageItems,
        ];
    }

    public function resolveOxidizedBaseUrl(): string
    {
        $explicit = trim((string) (SettingsStore::all()['oxidized_url'] ?? ''));
        if ($explicit !== '') {
            return self::normalizeOxidizedBaseUrl($explicit);
        }

        if (class_exists(LibrenmsConfig::class)) {
            try {
                if (LibrenmsConfig::get('oxidized.enabled') === true) {
                    $url = trim((string) (LibrenmsConfig::get('oxidized.url') ?? ''));
                    if ($url !== '') {
                        return self::normalizeOxidizedBaseUrl($url);
                    }
                }
            } catch (Throwable) {
                // Non-fatal
            }
        }

        $env = getenv('OXIDIZED_URL');

        return is_string($env) && trim($env) !== '' ? self::normalizeOxidizedBaseUrl($env) : '';
    }

    public static function normalizeOxidizedBaseUrl(string $url): string
    {
        $clean = rtrim(trim($url), '/');
        if (str_ends_with($clean, '/nodes.json')) {
            return substr($clean, 0, -11);
        }

        return $clean;
    }

    /** @return array<int, array<string, mixed>>|null */
    private function fetchNodes(string $baseUrl, bool $forceRefresh = false): ?array
    {
        $cacheKey = 'ops_hub:oxidized_nodes:'.md5($baseUrl);
        if (! $forceRefresh) {
            try {
                $cached = Cache::get($cacheKey);
                if (is_array($cached)) {
                    return $cached;
                }
            } catch (Throwable) {
                // Non-fatal
            }
        }

        if (! function_exists('curl_init')) {
            return null;
        }

        $settings = SettingsStore::all();
        $timeout = max(2, min(15, (int) ($settings['probe_timeout_seconds'] ?? 3) + 2));
        $verifySsl = (bool) ($settings['probe_verify_ssl'] ?? true);

        $ch = curl_init($baseUrl.'/nodes.json');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => min(3, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => $verifySsl,
            CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
            CURLOPT_USERAGENT => 'LibreNMS-OpsHub-Oxidized/0.4',
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ]);
        $body = curl_exec($ch);
        $errno = curl_errno($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        unset($ch);

        if ($errno !== 0 || $code < 200 || $code >= 300 || ! is_string($body)) {
            return null;
        }

        $decoded = json_decode($body, true);
        if (! is_array($decoded)) {
            return null;
        }

        try {
            Cache::put($cacheKey, $decoded, 300);
        } catch (Throwable) {
            // Non-fatal
        }

        return $decoded;
    }

    /** @return array<int, string> */
    private function getIgnoredTypes(): array
    {
        if (class_exists(LibrenmsConfig::class)) {
            try {
                $cfg = LibrenmsConfig::get('oxidized.ignore_types');
                if (is_array($cfg) && $cfg !== []) {
                    return array_values(array_map('strval', $cfg));
                }
            } catch (Throwable) {
                // Fallback to default
            }
        }

        return self::DEFAULT_IGNORE_TYPES;
    }

    /** @return array<int, string> */
    private function getIgnoredOs(): array
    {
        if (class_exists(LibrenmsConfig::class)) {
            try {
                $cfg = LibrenmsConfig::get('oxidized.ignore_os');
                if (is_array($cfg)) {
                    return array_values(array_map('strval', $cfg));
                }
            } catch (Throwable) {
                // Non-fatal
            }
        }

        return [];
    }

    /** @return array<string, mixed> */
    private function emptyResult(string $source, int $staleHours, bool $hasTelemetry = false, int $page = 1, int $perPage = 40): array
    {
        return [
            'has_telemetry' => $hasTelemetry,
            'source' => $source,
            'stale_hours' => $staleHours,
            'total_devices' => 0,
            'compliant_count' => 0,
            'failed_count' => 0,
            'stale_count' => 0,
            'missing_count' => 0,
            'changed_24h_count' => 0,
            'compliance_pct' => null,
            'by_location' => [],
            'total' => 0,
            'returned' => 0,
            'has_more' => false,
            'page' => max(1, $page),
            'per_page' => max(1, min(200, $perPage)),
            'items' => [],
        ];
    }
}
