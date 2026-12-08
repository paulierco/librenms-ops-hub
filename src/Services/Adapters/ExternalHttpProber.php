<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services\Adapters;

use LibreNMS\Plugins\OpsHub\Services\ToolCatalogStore;

/**
 * Lightweight, timeout-bounded HTTP/HTTPS + TLS certificate expiry prober
 * used for Integration Health and optional Launchpad live reachability dots.
 */
final class ExternalHttpProber
{
    /**
     * Probe an HTTP/HTTPS URL and return status, latency, HTTP code, and optional TLS cert days remaining.
     *
     * @return array{
     *   ok: bool,
     *   status: 'connected'|'degraded'|'down',
     *   http_code: int,
     *   latency_ms: int,
     *   tls_days_remaining: ?int,
     *   error: ?string
     * }
     */
    public function probe(
        string $url,
        int $timeoutSeconds = 3,
        bool $verifySsl = true,
        bool $allowPrivateIps = true,
    ): array {
        $cleanUrl = ToolCatalogStore::sanitizeUrl($url);
        if ($cleanUrl === '') {
            return [
                'ok' => false,
                'status' => 'down',
                'http_code' => 0,
                'latency_ms' => 0,
                'tls_days_remaining' => null,
                'error' => 'Invalid URL',
            ];
        }

        $parsed = parse_url($cleanUrl);
        $host = (string) ($parsed['host'] ?? '');
        if (! $allowPrivateIps && $this->isPrivateHost($host)) {
            return [
                'ok' => false,
                'status' => 'down',
                'http_code' => 0,
                'latency_ms' => 0,
                'tls_days_remaining' => null,
                'error' => 'Private/loopback probe blocked by policy',
            ];
        }

        if (! function_exists('curl_init')) {
            return [
                'ok' => false,
                'status' => 'down',
                'http_code' => 0,
                'latency_ms' => 0,
                'tls_days_remaining' => null,
                'error' => 'PHP curl extension not available',
            ];
        }

        $timeout = max(1, min(15, $timeoutSeconds));
        $start = microtime(true);

        $ch = curl_init($cleanUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_NOBODY => false,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => min(3, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => $verifySsl,
            CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
            CURLOPT_CERTINFO => true,
            CURLOPT_USERAGENT => 'LibreNMS-OpsHub-Prober/0.1',
            CURLOPT_RANGE => '0-2048',
        ]);

        curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $certInfo = curl_getinfo($ch, CURLINFO_CERTINFO);
        curl_close($ch);

        $latencyMs = (int) round((microtime(true) - $start) * 1000);
        $tlsDays = $this->extractTlsDaysRemaining($certInfo);

        if ($errno !== 0 || $httpCode === 0) {
            return [
                'ok' => false,
                'status' => 'down',
                'http_code' => $httpCode,
                'latency_ms' => $latencyMs,
                'tls_days_remaining' => $tlsDays,
                'error' => $error !== '' ? mb_substr($error, 0, 180) : 'Connection failed',
            ];
        }

        // 2xx, 3xx, 401, 403 mean the service is reachable and responding
        $reachable = ($httpCode >= 200 && $httpCode < 400) || $httpCode === 401 || $httpCode === 403;
        $degraded = ($tlsDays !== null && $tlsDays <= 14) || $latencyMs >= 2000 || ($httpCode >= 500);

        if (! $reachable && $httpCode >= 500) {
            return [
                'ok' => false,
                'status' => 'down',
                'http_code' => $httpCode,
                'latency_ms' => $latencyMs,
                'tls_days_remaining' => $tlsDays,
                'error' => 'HTTP '.$httpCode,
            ];
        }

        return [
            'ok' => $reachable,
            'status' => $reachable ? ($degraded ? 'degraded' : 'connected') : 'degraded',
            'http_code' => $httpCode,
            'latency_ms' => $latencyMs,
            'tls_days_remaining' => $tlsDays,
            'error' => $reachable ? null : 'HTTP '.$httpCode,
        ];
    }

    private function isPrivateHost(string $host): bool
    {
        if ($host === '' || strtolower($host) === 'localhost') {
            return true;
        }
        $ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : gethostbyname($host);
        if (! filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    private function extractTlsDaysRemaining(mixed $certInfo): ?int
    {
        if (! is_array($certInfo) || empty($certInfo[0]) || ! is_array($certInfo[0])) {
            return null;
        }

        $expireDate = $certInfo[0]['Expire date'] ?? null;
        if (! is_string($expireDate) || $expireDate === '') {
            return null;
        }

        $ts = strtotime($expireDate);
        if ($ts === false) {
            return null;
        }

        return (int) floor(($ts - time()) / 86400);
    }
}
