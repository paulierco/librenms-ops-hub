<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

use App\Models\Plugin;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * Zero-hard-dependency Nautobot Site Metadata Enrichment Service.
 *
 * Fetches authoritative site metadata from Nautobot (`/api/dcim/locations/?limit=1000`, cached 15m):
 *  - region        (e.g. EMEA, Americas, APAC)
 *  - country       (e.g. Romania, Germany, Mexico)
 *  - business_unit (tenant or custom field `business_unit`)
 *  - site_type     (e.g. Production plant, Office, Warehouse, Datacenter)
 *  - criticality   (e.g. Tier 1 / Critical, Tier 2 / Standard, Tier 3 / Branch)
 *  - network_zone  (IT, OT, IT/OT)
 *
 * Gracefully degrades to derived metadata when Nautobot is not configured or a location
 * has not yet been onboarded into Nautobot.
 */
final class NautobotSiteMetadataService
{
    /**
     * Enrich an array of LibreNMS site summaries with Nautobot metadata (or derived fallback).
     *
     * @param array<int, array<string, mixed>> $sites
     * @return array<int, array<string, mixed>>
     */
    public function enrichSites(array $sites): array
    {
        $nbMap = $this->loadNautobotLocationMap();

        return self::applyMetadata($sites, $nbMap);
    }

    /**
     * Enrich a single site record by name.
     *
     * @return array{region:string, country:string, business_unit:string, site_type:string, criticality:string, network_zone:string, metadata_source:'nautobot'|'derived', breadcrumb:string}
     */
    public function metadataForSite(string $locationName): array
    {
        $nbMap = $this->loadNautobotLocationMap();
        $enriched = self::applyMetadata([['location_name' => $locationName]], $nbMap);

        return $enriched[0]['metadata'] ?? self::deriveFallbackMetadata($locationName);
    }

    /**
     * Pure enrichment function (unit-testable).
     *
     * @param array<int, array<string, mixed>> $sites
     * @param array<string, array<string, string>> $nautobotByNameLower
     * @return array<int, array<string, mixed>>
     */
    public static function applyMetadata(array $sites, array $nautobotByNameLower): array
    {
        foreach ($sites as &$s) {
            $name = trim((string) ($s['location_name'] ?? ''));
            $key = strtolower($name);
            $shortKey = strtolower(trim(explode(' - ', $name, 2)[0]));

            $meta = $nautobotByNameLower[$key]
                ?? ($shortKey !== '' ? ($nautobotByNameLower[$shortKey] ?? null) : null)
                ?? self::deriveFallbackMetadata($name);

            $parts = array_values(array_filter([
                $meta['region'] !== 'Unassigned' ? $meta['region'] : null,
                $meta['country'] !== 'Unassigned' ? $meta['country'] : null,
                $meta['site_type'] !== 'Site' ? $meta['site_type'] : null,
            ]));
            $meta['breadcrumb'] = $parts !== [] ? implode(' / ', $parts) : $meta['region'];

            $s['metadata'] = $meta;
            $s['region'] = $meta['region'];
            $s['country'] = $meta['country'];
            $s['business_unit'] = $meta['business_unit'];
            $s['site_type'] = $meta['site_type'];
            $s['criticality'] = $meta['criticality'];
            $s['network_zone'] = $meta['network_zone'];
            $s['metadata_source'] = $meta['metadata_source'];
        }
        unset($s);

        return $sites;
    }

    /**
     * Parse Nautobot `/api/dcim/locations/` results into normalized metadata indexed by lowercase name.
     *
     * @param array<int, array<string, mixed>> $results
     * @return array<string, array{region:string, country:string, business_unit:string, site_type:string, criticality:string, network_zone:string, metadata_source:'nautobot'}>
     */
    public static function normalizeNautobotLocations(array $results): array
    {
        // Index by ID so parent hierarchy can be walked cleanly (Site -> Country -> Region)
        $byId = [];
        foreach ($results as $loc) {
            if (is_array($loc) && ! empty($loc['id'])) {
                $byId[(string) $loc['id']] = $loc;
            }
        }

        $out = [];
        foreach ($results as $loc) {
            if (! is_array($loc) || empty($loc['name'])) {
                continue;
            }
            $name = trim((string) $loc['name']);
            $cf = is_array($loc['custom_fields'] ?? null) ? $loc['custom_fields'] : [];
            $tags = array_map(
                static fn ($t): string => strtolower((string) (is_array($t) ? ($t['name'] ?? '') : $t)),
                is_array($loc['tags'] ?? null) ? $loc['tags'] : []
            );

            $region = (string) ($cf['region'] ?? '');
            $country = (string) ($cf['country'] ?? '');

            // Walk parent chain to find Region & Country location types
            $cursor = $loc;
            $guard = 0;
            while (isset($cursor['parent']['id']) && $guard < 5) {
                $guard++;
                $pid = (string) $cursor['parent']['id'];
                $parent = $byId[$pid] ?? $cursor['parent'];
                if (! is_array($parent)) {
                    break;
                }
                $pType = strtolower((string) ($parent['location_type']['name'] ?? ''));
                $pName = trim((string) ($parent['name'] ?? ''));
                if ($pName !== '') {
                    if ($country === '' && str_contains($pType, 'country')) {
                        $country = $pName;
                    } elseif ($region === '' && (str_contains($pType, 'region') || str_contains($pType, 'geo') || str_contains($pType, 'area'))) {
                        $region = $pName;
                    } elseif ($region === '' && ! isset($parent['parent']['id'])) {
                        $region = $pName;
                    }
                }
                $cursor = $parent;
            }

            $siteType = trim((string) ($cf['site_type'] ?? ($loc['location_type']['name'] ?? 'Site'))) ?: 'Site';
            $bu = trim((string) ($cf['business_unit'] ?? ($loc['tenant']['name'] ?? 'General'))) ?: 'General';
            $crit = trim((string) ($cf['criticality'] ?? $cf['tier'] ?? ''));
            if ($crit === '') {
                $crit = in_array('tier1', $tags, true) || in_array('critical', $tags, true)
                    ? 'Tier 1 — Critical'
                    : (in_array('tier2', $tags, true) ? 'Tier 2 — Standard' : 'Standard');
            }

            $zone = trim((string) ($cf['network_zone'] ?? $cf['it_ot'] ?? ''));
            if ($zone === '') {
                $hasOt = in_array('ot', $tags, true) || str_contains(strtolower($siteType), 'plant') || str_contains(strtolower($siteType), 'factory');
                $hasIt = in_array('it', $tags, true) || ! $hasOt;
                $zone = ($hasIt && $hasOt) ? 'IT / OT' : ($hasOt ? 'OT' : 'IT');
            }

            $out[strtolower($name)] = [
                'region' => $region !== '' ? $region : 'Unassigned',
                'country' => $country !== '' ? $country : 'Unassigned',
                'business_unit' => $bu,
                'site_type' => $siteType,
                'criticality' => $crit,
                'network_zone' => $zone,
                'metadata_source' => 'nautobot',
            ];
        }

        return $out;
    }

    /**
     * Sensible derived metadata when Nautobot is unavailable or site isn't in Nautobot yet.
     *
     * @return array{region:string, country:string, business_unit:string, site_type:string, criticality:string, network_zone:string, metadata_source:'derived', breadcrumb:string}
     */
    public static function deriveFallbackMetadata(string $locationName): array
    {
        $lower = strtolower($locationName);
        $siteType = match (true) {
            str_contains($lower, 'plant') || str_contains($lower, 'factory') || str_contains($lower, 'fab') => 'Production plant',
            str_contains($lower, 'dc') || str_contains($lower, 'datacenter') || str_contains($lower, 'colo') => 'Datacenter',
            str_contains($lower, 'warehouse') || str_contains($lower, 'logistics') => 'Warehouse',
            str_contains($lower, 'hotel') || str_contains($lower, 'branch') || str_contains($lower, 'office') || str_contains($lower, 'hq') => 'Office',
            default => 'Site',
        };
        $zone = $siteType === 'Production plant' ? 'IT / OT' : 'IT';
        $crit = in_array($siteType, ['Production plant', 'Datacenter'], true) ? 'Tier 1 — Critical' : 'Standard';

        $prefix = str_contains($locationName, ' - ')
            ? trim(explode(' - ', $locationName, 2)[0])
            : (str_contains($locationName, '/') ? trim(explode('/', $locationName, 2)[0]) : 'Global');

        return [
            'region' => $prefix !== '' ? $prefix : 'Global',
            'country' => 'Unassigned',
            'business_unit' => 'General',
            'site_type' => $siteType,
            'criticality' => $crit,
            'network_zone' => $zone,
            'metadata_source' => 'derived',
            'breadcrumb' => $prefix.' / '.$siteType,
        ];
    }

    /** @return array<string, array<string, string>> */
    private function loadNautobotLocationMap(): array
    {
        $creds = $this->resolveNautobotCredentials();
        if ($creds['url'] === '' || $creds['token'] === '') {
            return [];
        }

        $cacheKey = 'ops_hub:nautobot_locations:'.md5($creds['url']);
        try {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }
        } catch (Throwable) {
            // Non-fatal
        }

        if (! function_exists('curl_init')) {
            return [];
        }

        $settings = SettingsStore::all();
        $timeout = max(2, min(10, (int) ($settings['probe_timeout_seconds'] ?? 3) + 2));
        $verifySsl = (bool) ($settings['probe_verify_ssl'] ?? true);

        $allResults = [];
        $nextUrl = rtrim($creds['url'], '/').'/api/dcim/locations/?limit=500';
        $pages = 0;
        $maxPages = 50; // Up to 25,000 Nautobot locations (4.11 full pagination)

        while ($nextUrl !== '' && $pages < $maxPages) {
            $pages++;
            $ch = curl_init($nextUrl);
            if ($ch === false) {
                break;
            }
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => min(3, $timeout),
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_SSL_VERIFYPEER => $verifySsl,
                CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
                CURLOPT_HTTPHEADER => [
                    'Authorization: Token '.$creds['token'],
                    'Accept: application/json',
                ],
                CURLOPT_USERAGENT => 'LibreNMS-OpsHub-Nautobot/0.13',
            ]);
            $body = curl_exec($ch);
            $errno = curl_errno($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            unset($ch);

            if ($errno !== 0 || $code < 200 || $code >= 300 || ! is_string($body)) {
                break;
            }

            $decoded = json_decode($body, true);
            if (! is_array($decoded) || ! is_array($decoded['results'] ?? null)) {
                break;
            }
            foreach ($decoded['results'] as $row) {
                if (is_array($row)) {
                    $allResults[] = $row;
                }
            }
            $nextUrl = is_string($decoded['next'] ?? null) ? trim($decoded['next']) : '';
        }

        if ($allResults === []) {
            return [];
        }

        $normalized = self::normalizeNautobotLocations($allResults);
        try {
            Cache::put($cacheKey, $normalized, 900);
        } catch (Throwable) {
            // Non-fatal
        }

        return $normalized;
    }

    /** @return array{url:string, token:string} */
    private function resolveNautobotCredentials(): array
    {
        $url = '';
        $token = '';

        try {
            if (class_exists(Plugin::class)) {
                $row = Plugin::query()->where('plugin_name', 'nautobot')->first(['settings']);
                if ($row !== null) {
                    $st = is_array($row->settings)
                        ? $row->settings
                        : (is_string($row->settings) ? (json_decode($row->settings, true) ?: []) : []);
                    $url = trim((string) ($st['url'] ?? ''));
                    if (! empty($st['token_encrypted']) && is_string($st['token_encrypted']) && class_exists(Crypt::class)) {
                        try {
                            $token = trim(Crypt::decryptString($st['token_encrypted']));
                        } catch (Throwable) {
                            // Ignore
                        }
                    } elseif (! empty($st['token'])) {
                        $token = trim((string) $st['token']);
                    }
                }
            }
        } catch (Throwable) {
            // Non-fatal
        }

        if ($url === '' && function_exists('config')) {
            $url = trim((string) config('nautobot.url', ''));
        }
        if ($token === '' && function_exists('config')) {
            $token = trim((string) config('nautobot.token', ''));
        }

        return ['url' => rtrim($url, '/'), 'token' => $token];
    }
}
