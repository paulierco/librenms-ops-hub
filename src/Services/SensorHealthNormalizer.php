<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

/**
 * Pure, vendor-aware state sensor normalizer for mixed Cisco (IOS/IOS-XE/NX-OS)
 * and Alcatel-Lucent (AOS6/AOS7/AOS8 OmniSwitch) environments.
 *
 * Uses LibreNMS's `state_translations` (`state_generic_value`: 0=ok, 1=warning, 2=critical, 3=unknown
 * + human `state_descr`) instead of `sensors.sensor_alert = 1` (which only indicates alerting is enabled!).
 *
 * Normalized taxonomy:
 *  - Stack member:      online | missing | failed | unknown
 *  - Stack link / VFL:  operational | degraded | failed | unknown
 *  - Stack topology:    ring | chain | disconnected | unknown
 *  - Power supply:      present | absent | failed | unknown
 *  - Power redundancy:  redundant | redundancy_lost | unavailable | unknown
 */
final class SensorHealthNormalizer
{
    public const GENERIC_OK = 0;
    public const GENERIC_WARNING = 1;
    public const GENERIC_CRITICAL = 2;
    public const GENERIC_UNKNOWN = 3;

    /**
     * Evaluate stack / virtual chassis / VFL state sensors into normalized non-nominal findings.
     * Healthy sensors (state_generic_value === 0 / online / operational / ring) are never emitted.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    public static function evaluateStackSensors(array $rows): array
    {
        $findings = [];

        foreach ($rows as $row) {
            $descr = (string) ($row['sensor_descr'] ?? '');
            $stateDescr = trim((string) ($row['state_descr'] ?? ''));
            $generic = isset($row['state_generic_value']) && is_numeric($row['state_generic_value'])
                ? (int) $row['state_generic_value']
                : null;

            $classified = self::classifyStackSensor($descr, $stateDescr, $generic);
            if ($classified['severity'] === 'ok') {
                continue;
            }

            $findings[] = [
                'device_id' => (int) ($row['device_id'] ?? 0),
                'hostname' => (string) ($row['hostname'] ?? ''),
                'site' => (string) ($row['site'] ?? '—'),
                'sensor_descr' => $descr,
                'component' => $classified['component'],
                'normalized_state' => $classified['state'],
                'severity' => $classified['severity'],
                'raw_state' => $stateDescr !== '' ? $stateDescr : (string) ($row['sensor_current'] ?? 'unknown'),
                'message' => $classified['reason'],
            ];
        }

        usort($findings, static fn (array $a, array $b): int => self::severityRank($b['severity']) <=> self::severityRank($a['severity'])
            ?: strcmp($a['hostname'], $b['hostname']));

        return $findings;
    }

    /**
     * Classify a single stack / VFL / topology sensor row.
     *
     * @return array{component:'stack_member'|'stack_link'|'stack_topology', state:string, severity:'ok'|'warning'|'critical', reason:string}
     */
    public static function classifyStackSensor(string $sensorDescr, string $stateDescr, ?int $genericValue): array
    {
        $d = strtolower($sensorDescr);
        $s = strtolower(trim($stateDescr));

        $component = 'stack_member';
        if (str_contains($d, 'topology') || str_contains($d, 'ring') || str_contains($s, 'ring') || str_contains($s, 'chain')) {
            $component = 'stack_topology';
        } elseif (
            str_contains($d, 'vfl')
            || str_contains($d, 'stack link')
            || str_contains($d, 'stackport')
            || str_contains($d, 'stack port')
            || str_contains($d, 'stackwise')
            || str_contains($d, 'cswstackport')
        ) {
            $component = 'stack_link';
        }

        // Explicit OK via LibreNMS generic value (unless topology text specifically flags degraded chain)
        if ($component === 'stack_topology') {
            if (str_contains($s, 'full') || str_contains($s, 'ring') && ! str_contains($s, 'half') && ! str_contains($s, 'broken')) {
                return ['component' => $component, 'state' => 'ring', 'severity' => 'ok', 'reason' => 'Stack ring intact'];
            }
            if (str_contains($s, 'half') || str_contains($s, 'chain') || str_contains($s, 'degraded') || $genericValue === self::GENERIC_WARNING) {
                return ['component' => $component, 'state' => 'chain', 'severity' => 'warning', 'reason' => 'Stack topology degraded to chain ('.$stateDescr.')'];
            }
            if (str_contains($s, 'disconnect') || str_contains($s, 'split') || str_contains($s, 'down') || str_contains($s, 'broken') || $genericValue === self::GENERIC_CRITICAL) {
                return ['component' => $component, 'state' => 'disconnected', 'severity' => 'critical', 'reason' => 'Stack topology disconnected ('.$stateDescr.')'];
            }
            if ($genericValue === self::GENERIC_OK) {
                return ['component' => $component, 'state' => 'ring', 'severity' => 'ok', 'reason' => 'Nominal'];
            }

            return ['component' => $component, 'state' => 'unknown', 'severity' => 'warning', 'reason' => 'Unknown stack topology state ('.$stateDescr.')'];
        }

        if ($component === 'stack_link') {
            if ($genericValue === self::GENERIC_OK || preg_match('/\b(up|ok|operational|active|ready|normal|full)\b/', $s)) {
                return ['component' => $component, 'state' => 'operational', 'severity' => 'ok', 'reason' => 'Link operational'];
            }
            if (preg_match('/\b(degraded|half|warning|partial|mismatch)\b/', $s) || $genericValue === self::GENERIC_WARNING) {
                return ['component' => $component, 'state' => 'degraded', 'severity' => 'warning', 'reason' => 'Stack/VFL link degraded ('.$stateDescr.')'];
            }
            if (preg_match('/\b(down|fail|error|critical|disconnect|disabled|notpresent)\b/', $s) || $genericValue === self::GENERIC_CRITICAL) {
                return ['component' => $component, 'state' => 'failed', 'severity' => 'critical', 'reason' => 'Stack/VFL link failed ('.$stateDescr.')'];
            }

            return ['component' => $component, 'state' => 'unknown', 'severity' => 'warning', 'reason' => 'Unknown stack/VFL link state'];
        }

        // Stack member / chassis / NI / CMM
        if ($genericValue === self::GENERIC_OK) {
            return ['component' => $component, 'state' => 'online', 'severity' => 'ok', 'reason' => 'Member online'];
        }
        if (preg_match('/\b(ready|active|standby|primary|secondary|running|normal|ok|up|master|member|online)\b/', $s) && $genericValue === null) {
            return ['component' => $component, 'state' => 'online', 'severity' => 'ok', 'reason' => 'Member online'];
        }
        if (preg_match('/\b(missing|not ?present|absent|removed|provisioned|unplugged)\b/', $s)) {
            return ['component' => $component, 'state' => 'missing', 'severity' => 'critical', 'reason' => 'Stack member missing ('.$stateDescr.')'];
        }
        if (preg_match('/\b(fail|fault|down|error|invalid|mismatch|version|crashed|dead|critical)\b/', $s) || $genericValue === self::GENERIC_CRITICAL) {
            return ['component' => $component, 'state' => 'failed', 'severity' => 'critical', 'reason' => 'Stack member failed ('.$stateDescr.')'];
        }
        if ($genericValue === self::GENERIC_WARNING) {
            return ['component' => $component, 'state' => 'failed', 'severity' => 'warning', 'reason' => 'Stack member warning ('.$stateDescr.')'];
        }

        return ['component' => $component, 'state' => 'unknown', 'severity' => 'warning', 'reason' => 'Stack member state unknown'];
    }

    /**
     * Evaluate PSU & Power Redundancy sensors grouped per device.
     *
     * Key rule: An operational switch that has lost 1 of 2 redundant PSUs generates a
     * `redundancy_lost` WARNING (never a critical/device-down incident). Only total PSU
     * failure / unavailable power raises CRITICAL.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    public static function evaluatePowerSensors(array $rows): array
    {
        $byDevice = [];
        foreach ($rows as $row) {
            $devId = (int) ($row['device_id'] ?? 0);
            $byDevice[$devId][] = $row;
        }

        $findings = [];
        foreach ($byDevice as $devId => $devRows) {
            $hostname = (string) ($devRows[0]['hostname'] ?? '');
            $site = (string) ($devRows[0]['site'] ?? '—');

            $psuPresent = 0;
            $psuTotal = 0;
            $psuIssues = [];
            $redundancyIssues = [];

            foreach ($devRows as $row) {
                $descr = (string) ($row['sensor_descr'] ?? '');
                $stateDescr = trim((string) ($row['state_descr'] ?? ''));
                $generic = isset($row['state_generic_value']) && is_numeric($row['state_generic_value'])
                    ? (int) $row['state_generic_value']
                    : null;

                $cls = self::classifyPowerSensor($descr, $stateDescr, $generic);
                if ($cls['component'] === 'power_redundancy') {
                    if ($cls['severity'] !== 'ok') {
                        $redundancyIssues[] = [
                            'sensor_descr' => $descr,
                            'state' => $cls['state'],
                            'severity' => $cls['severity'],
                            'raw_state' => $stateDescr !== '' ? $stateDescr : (string) ($row['sensor_current'] ?? ''),
                            'reason' => $cls['reason'],
                        ];
                    }
                    continue;
                }

                $psuTotal++;
                if ($cls['state'] === 'present') {
                    $psuPresent++;
                } elseif ($cls['severity'] !== 'ok') {
                    $psuIssues[] = [
                        'sensor_descr' => $descr,
                        'state' => $cls['state'],
                        'severity' => $cls['severity'],
                        'raw_state' => $stateDescr !== '' ? $stateDescr : (string) ($row['sensor_current'] ?? ''),
                        'reason' => $cls['reason'],
                    ];
                }
            }

            if ($psuIssues !== []) {
                // If at least one PSU on the switch is still present/healthy, downgrade to redundancy_lost (warning)!
                $stillPowered = $psuPresent > 0;
                $failedNames = array_map(static fn (array $p): string => $p['sensor_descr'].' ('.$p['state'].')', $psuIssues);

                $findings[] = [
                    'device_id' => $devId,
                    'hostname' => $hostname,
                    'site' => $site,
                    'sensor_descr' => $stillPowered
                        ? sprintf('Power Redundancy (%d/%d PSUs healthy)', $psuPresent, $psuTotal)
                        : ($psuIssues[0]['sensor_descr'] ?? 'Power Supply'),
                    'component' => $stillPowered ? 'power_redundancy' : 'power_supply',
                    'normalized_state' => $stillPowered ? 'redundancy_lost' : ($psuIssues[0]['state'] ?? 'failed'),
                    'severity' => $stillPowered ? 'warning' : ($psuIssues[0]['severity'] ?? 'critical'),
                    'raw_state' => implode(', ', array_map(static fn (array $p): string => $p['raw_state'], $psuIssues)),
                    'message' => $stillPowered
                        ? sprintf('Redundancy lost (%d/%d PSUs online): %s', $psuPresent, $psuTotal, implode(', ', $failedNames))
                        : sprintf('Power supply failure (0/%d PSUs healthy): %s', $psuTotal, implode(', ', $failedNames)),
                ];
                continue;
            }

            foreach ($redundancyIssues as $ri) {
                $findings[] = [
                    'device_id' => $devId,
                    'hostname' => $hostname,
                    'site' => $site,
                    'sensor_descr' => $ri['sensor_descr'],
                    'component' => 'power_redundancy',
                    'normalized_state' => $ri['state'],
                    'severity' => $ri['severity'],
                    'raw_state' => $ri['raw_state'],
                    'message' => $ri['reason'],
                ];
            }
        }

        usort($findings, static fn (array $a, array $b): int => self::severityRank($b['severity']) <=> self::severityRank($a['severity'])
            ?: strcmp($a['hostname'], $b['hostname']));

        return $findings;
    }

    /**
     * Classify a single PSU or power redundancy state sensor.
     *
     * @return array{component:'power_supply'|'power_redundancy', state:string, severity:'ok'|'warning'|'critical', reason:string}
     */
    public static function classifyPowerSensor(string $sensorDescr, string $stateDescr, ?int $genericValue): array
    {
        $d = strtolower($sensorDescr);
        $s = strtolower(trim($stateDescr));

        if (str_contains($d, 'redundan')) {
            if ($genericValue === self::GENERIC_OK || (str_contains($s, 'redundant') && ! str_contains($s, 'non') && ! str_contains($s, 'lost') && ! str_contains($s, 'not'))) {
                return ['component' => 'power_redundancy', 'state' => 'redundant', 'severity' => 'ok', 'reason' => 'Power redundant'];
            }
            if (str_contains($s, 'non-redundant') || str_contains($s, 'nonredundant') || str_contains($s, 'lost') || str_contains($s, 'degraded') || $genericValue === self::GENERIC_WARNING) {
                return ['component' => 'power_redundancy', 'state' => 'redundancy_lost', 'severity' => 'warning', 'reason' => 'Power redundancy lost ('.$stateDescr.')'];
            }
            if ($genericValue === self::GENERIC_CRITICAL || str_contains($s, 'unavailable') || str_contains($s, 'fail')) {
                return ['component' => 'power_redundancy', 'state' => 'unavailable', 'severity' => 'critical', 'reason' => 'Power redundancy unavailable ('.$stateDescr.')'];
            }

            return ['component' => 'power_redundancy', 'state' => 'unknown', 'severity' => 'warning', 'reason' => 'Power redundancy state unknown'];
        }

        // Individual PSU sensor
        if ($genericValue === self::GENERIC_OK) {
            return ['component' => 'power_supply', 'state' => 'present', 'severity' => 'ok', 'reason' => 'PSU operational'];
        }
        if (preg_match('/\b(normal|ok|up|good|present|active|operational|online)\b/', $s) && ! preg_match('/\b(not ?present|not ?ok|fail|fault|absent)\b/', $s) && $genericValue === null) {
            return ['component' => 'power_supply', 'state' => 'present', 'severity' => 'ok', 'reason' => 'PSU operational'];
        }
        if (preg_match('/\b(not ?present|absent|empty|unplugged|removed|missing|not ?installed)\b/', $s)) {
            // An empty/unplugged slot is absent (redundancy warning if another PSU is present, not necessarily broken hardware)
            return ['component' => 'power_supply', 'state' => 'absent', 'severity' => 'warning', 'reason' => 'PSU absent/not present ('.$stateDescr.')'];
        }
        if (preg_match('/\b(fail|fault|down|critical|bad|shutdown|error|no ?input|no ?ac|not ?functioning)\b/', $s) || $genericValue === self::GENERIC_CRITICAL) {
            return ['component' => 'power_supply', 'state' => 'failed', 'severity' => 'critical', 'reason' => 'PSU failed ('.$stateDescr.')'];
        }
        if ($genericValue === self::GENERIC_WARNING) {
            return ['component' => 'power_supply', 'state' => 'failed', 'severity' => 'warning', 'reason' => 'PSU warning ('.$stateDescr.')'];
        }

        return ['component' => 'power_supply', 'state' => 'unknown', 'severity' => 'warning', 'reason' => 'PSU state unknown'];
    }

    private static function severityRank(string $severity): int
    {
        return match ($severity) {
            'critical' => 3,
            'warning' => 2,
            default => 1,
        };
    }
}
