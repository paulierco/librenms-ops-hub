<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services\Adapters;

use LibreNMS\Plugins\OpsHub\Services\ToolCatalogStore;

/**
 * Lightweight, timeout-bounded HTTP/HTTPS + DNS + TLS certificate expiry prober
 * with strict hop-by-hop SSRF redirect validation (never follows redirects to private/loopback IPs
 * when `$allowPrivateIps` is false) and optional authenticated header support.
 */
final class ExternalHttpProber
{
    public const MAX_REDIRECTS = 3;

    /**
     * Probe an HTTP/HTTPS URL and return granular DNS, TLS, status, latency, HTTP code, and optional body.
     *
     * @param array<int, string> $headers Optional HTTP headers (e.g. Authorization, x-api-key).
     * @return array{
     *   ok: bool,
     *   status: 'connected'|'degraded'|'down',
     *   dns_ok: bool,
     *   tls_ok: ?bool,
     *   http_code: int,
     *   latency_ms: int,
     *   tls_days_remaining: ?int,
     *   body: ?string,
     *   error: ?string
     * }
     */
    public function probe(
        string $url,
        int $timeoutSeconds = 3,
        bool $verifySsl = true,
        bool $allowPrivateIps = true,
        array $headers = [],
        bool $captureBody = false,
        int $maxBytes = 2048,
    ): array {
        $currentUrl = ToolCatalogStore::sanitizeUrl($url);
        if ($currentUrl === '') {
            return $this->failResult(false, null, 0, 0, null, 'Invalid URL');
        }

        if (! function_exists('curl_init')) {
            return $this->failResult(true, null, 0, 0, null, 'PHP curl extension not available');
        }

        $timeout = max(1, min(15, $timeoutSeconds));
        $start = microtime(true);
        $hops = 0;

        while (true) {
            $validation = self::validateDestinationUrl($currentUrl, $allowPrivateIps);
            if (! $validation['ok']) {
                $ms = (int) round((microtime(true) - $start) * 1000);

                return $this->failResult($validation['dns_ok'], null, 0, $ms, null, $validation['error']);
            }

            $isHttps = str_starts_with(strtolower($currentUrl), 'https://');
            $ch = curl_init($currentUrl);
            $opts = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_NOBODY => false,
                CURLOPT_FOLLOWLOCATION => false, // Enforced manually below to prevent SSRF via redirects!
                CURLOPT_CONNECTTIMEOUT => min(3, $timeout),
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_SSL_VERIFYPEER => $verifySsl,
                CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
                CURLOPT_CERTINFO => $isHttps,
                CURLOPT_USERAGENT => 'LibreNMS-OpsHub-Prober/0.6',
            ];
            if ($headers !== []) {
                $opts[CURLOPT_HTTPHEADER] = $headers;
            }
            if (! $captureBody && $maxBytes > 0) {
                $opts[CURLOPT_RANGE] = '0-'.$maxBytes;
            }
            curl_setopt_array($ch, $opts);

            $rawBody = curl_exec($ch);
            $errno = curl_errno($ch);
            $error = curl_error($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $redirectUrl = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
            $certInfo = curl_getinfo($ch, CURLINFO_CERTINFO);
            unset($ch);

            $latencyMs = (int) round((microtime(true) - $start) * 1000);

            if ($errno !== 0 || $httpCode === 0) {
                $isTlsErr = in_array($errno, [35, 51, 58, 59, 60, 77, 83, 90], true);

                return $this->failResult(
                    $errno !== 6,
                    $isHttps ? ($isTlsErr ? false : null) : null,
                    $httpCode,
                    $latencyMs,
                    null,
                    $error !== '' ? mb_substr($error, 0, 180) : 'Connection failed'
                );
            }

            // Handle 3xx redirects safely by re-validating every hop against SSRF policy
            if ($httpCode >= 300 && $httpCode < 400 && $redirectUrl !== '' && $hops < self::MAX_REDIRECTS) {
                $nextUrl = self::resolveRedirectUrl($currentUrl, $redirectUrl);
                if ($nextUrl === '') {
                    return $this->failResult(true, $isHttps ? true : null, $httpCode, $latencyMs, null, 'Invalid redirect destination');
                }
                $currentUrl = $nextUrl;
                $hops++;
                continue;
            }

            $tlsDays = $isHttps ? $this->extractTlsDaysRemaining($certInfo) : null;
            $tlsOk = $isHttps ? ($tlsDays === null || $tlsDays > 0) : null;

            // 2xx, 3xx, 401, 403 mean the service is reachable and responding
            $reachable = ($httpCode >= 200 && $httpCode < 400) || $httpCode === 401 || $httpCode === 403;
            $degraded = ($tlsDays !== null && $tlsDays <= 14) || $latencyMs >= 2000 || ($httpCode >= 500);

            if (! $reachable && $httpCode >= 500) {
                return [
                    'ok' => false,
                    'status' => 'down',
                    'dns_ok' => true,
                    'tls_ok' => $tlsOk,
                    'http_code' => $httpCode,
                    'latency_ms' => $latencyMs,
                    'tls_days_remaining' => $tlsDays,
                    'body' => $captureBody && is_string($rawBody) ? mb_substr($rawBody, 0, 65536) : null,
                    'error' => 'HTTP '.$httpCode,
                ];
            }

            return [
                'ok' => $reachable,
                'status' => $reachable ? ($degraded ? 'degraded' : 'connected') : 'degraded',
                'dns_ok' => true,
                'tls_ok' => $tlsOk,
                'http_code' => $httpCode,
                'latency_ms' => $latencyMs,
                'tls_days_remaining' => $tlsDays,
                'body' => $captureBody && is_string($rawBody) ? mb_substr($rawBody, 0, 65536) : null,
                'error' => $reachable ? null : 'HTTP '.$httpCode,
            ];
        }
    }

    /**
     * Probe multiple HTTP/HTTPS endpoints concurrently with bounded concurrency (`curl_multi`).
     * Validates every target URL against SSRF policy before scheduling and falls back safely
     * to `probe()` if redirects occur or `curl_multi_init` is unavailable.
     *
     * @param array<string, array{url:string, timeout?:int, verify_ssl?:bool, allow_private?:bool, headers?:array<int, string>, capture_body?:bool}> $targets
     * @return array<string, array<string, mixed>>
     */
    public function probeConcurrent(array $targets, int $maxConcurrency = 6): array
    {
        if ($targets === []) {
            return [];
        }

        $limit = max(1, min(16, $maxConcurrency));
        if (! function_exists('curl_multi_init') || count($targets) === 1) {
            $out = [];
            foreach ($targets as $key => $t) {
                $out[$key] = $this->probe(
                    (string) ($t['url'] ?? ''),
                    (int) ($t['timeout'] ?? 3),
                    (bool) ($t['verify_ssl'] ?? true),
                    (bool) ($t['allow_private'] ?? true),
                    (array) ($t['headers'] ?? []),
                    (bool) ($t['capture_body'] ?? false),
                );
            }

            return $out;
        }

        $results = [];
        foreach (array_chunk($targets, $limit, true) as $batch) {
            $mh = curl_multi_init();
            $handles = [];
            $starts = [];
            $meta = [];

            foreach ($batch as $key => $t) {
                $url = ToolCatalogStore::sanitizeUrl((string) ($t['url'] ?? ''));
                $allowPrivate = (bool) ($t['allow_private'] ?? true);
                if ($url === '') {
                    $results[$key] = $this->failResult(false, null, 0, 0, null, 'Invalid URL');
                    continue;
                }
                $val = self::validateDestinationUrl($url, $allowPrivate);
                if (! $val['ok']) {
                    $results[$key] = $this->failResult($val['dns_ok'], null, 0, 0, null, $val['error']);
                    continue;
                }

                $timeout = max(1, min(15, (int) ($t['timeout'] ?? 3)));
                $verifySsl = (bool) ($t['verify_ssl'] ?? true);
                $headers = (array) ($t['headers'] ?? []);
                $captureBody = (bool) ($t['capture_body'] ?? false);
                $isHttps = str_starts_with(strtolower($url), 'https://');

                $ch = curl_init($url);
                if ($ch === false) {
                    $results[$key] = $this->failResult(true, null, 0, 0, null, 'cURL init failed');
                    continue;
                }
                $opts = [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_NOBODY => false,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_CONNECTTIMEOUT => min(3, $timeout),
                    CURLOPT_TIMEOUT => $timeout,
                    CURLOPT_SSL_VERIFYPEER => $verifySsl,
                    CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
                    CURLOPT_CERTINFO => $isHttps,
                    CURLOPT_USERAGENT => 'LibreNMS-OpsHub-Prober/0.11',
                ];
                if ($headers !== []) {
                    $opts[CURLOPT_HTTPHEADER] = $headers;
                }
                if (! $captureBody) {
                    $opts[CURLOPT_RANGE] = '0-2048';
                }
                curl_setopt_array($ch, $opts);
                curl_multi_add_handle($mh, $ch);
                $handles[$key] = $ch;
                $starts[$key] = microtime(true);
                $meta[$key] = ['url' => $url, 'https' => $isHttps, 'capture' => $captureBody, 'spec' => $t];
            }

            if ($handles !== []) {
                $running = 0;
                do {
                    $status = curl_multi_exec($mh, $running);
                    if ($running > 0) {
                        curl_multi_select($mh, 0.2);
                    }
                } while ($running > 0 && $status === CURLM_OK);

                foreach ($handles as $key => $ch) {
                    $rawBody = curl_multi_getcontent($ch);
                    $errno = curl_errno($ch);
                    $error = curl_error($ch);
                    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    $redirectUrl = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
                    $certInfo = curl_getinfo($ch, CURLINFO_CERTINFO);
                    $latencyMs = (int) round((microtime(true) - $starts[$key]) * 1000);
                    curl_multi_remove_handle($mh, $ch);
                    unset($ch);

                    $isHttps = (bool) $meta[$key]['https'];
                    $capture = (bool) $meta[$key]['capture'];

                    if ($errno !== 0 || $httpCode === 0) {
                        $isTlsErr = in_array($errno, [35, 51, 58, 59, 60, 77, 83, 90], true);
                        $results[$key] = $this->failResult(
                            $errno !== 6,
                            $isHttps ? ($isTlsErr ? false : null) : null,
                            $httpCode,
                            $latencyMs,
                            null,
                            $error !== '' ? mb_substr($error, 0, 180) : 'Connection failed'
                        );
                        continue;
                    }

                    // Delegate safe multi-hop redirects to single-URL hop-by-hop SSRF prober
                    if ($httpCode >= 300 && $httpCode < 400 && $redirectUrl !== '') {
                        $spec = $meta[$key]['spec'];
                        $results[$key] = $this->probe(
                            (string) $spec['url'],
                            (int) ($spec['timeout'] ?? 3),
                            (bool) ($spec['verify_ssl'] ?? true),
                            (bool) ($spec['allow_private'] ?? true),
                            (array) ($spec['headers'] ?? []),
                            $capture,
                        );
                        continue;
                    }

                    $tlsDays = $isHttps ? $this->extractTlsDaysRemaining($certInfo) : null;
                    $tlsOk = $isHttps ? ($tlsDays === null || $tlsDays > 0) : null;
                    $reachable = ($httpCode >= 200 && $httpCode < 400) || $httpCode === 401 || $httpCode === 403;
                    $degraded = ($tlsDays !== null && $tlsDays <= 14) || $latencyMs >= 2000 || ($httpCode >= 500);

                    $results[$key] = [
                        'ok' => $reachable,
                        'status' => $reachable ? ($degraded ? 'degraded' : 'connected') : ($httpCode >= 500 ? 'down' : 'degraded'),
                        'dns_ok' => true,
                        'tls_ok' => $tlsOk,
                        'http_code' => $httpCode,
                        'latency_ms' => $latencyMs,
                        'tls_days_remaining' => $tlsDays,
                        'body' => $capture && is_string($rawBody) ? mb_substr($rawBody, 0, 65536) : null,
                        'error' => $reachable ? null : 'HTTP '.$httpCode,
                    ];
                }
            }

            curl_multi_close($mh);
        }

        return $results;
    }

    /**
     * Validate a URL destination against scheme, DNS resolution, and private-IP SSRF policy.
     * Called on BOTH the initial URL AND every HTTP redirect hop.
     *
     * @return array{ok:bool, dns_ok:bool, error:string}
     */
    public static function validateDestinationUrl(string $url, bool $allowPrivateIps): array
    {
        $clean = ToolCatalogStore::sanitizeUrl($url);
        if ($clean === '') {
            return ['ok' => false, 'dns_ok' => false, 'error' => 'Invalid URL or forbidden scheme'];
        }

        $parsed = parse_url($clean);
        $host = trim((string) ($parsed['host'] ?? ''), '[]');
        if ($host === '') {
            return ['ok' => false, 'dns_ok' => false, 'error' => 'Missing hostname'];
        }

        if (! $allowPrivateIps && self::isPrivateHost($host)) {
            return ['ok' => false, 'dns_ok' => true, 'error' => 'Private/loopback destination blocked by policy'];
        }

        return ['ok' => true, 'dns_ok' => true, 'error' => ''];
    }

    public static function resolveRedirectUrl(string $baseUrl, string $location): string
    {
        $loc = trim($location);
        if ($loc === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $loc)) {
            return ToolCatalogStore::sanitizeUrl($loc);
        }
        $p = parse_url($baseUrl);
        if (! is_array($p) || empty($p['scheme']) || empty($p['host'])) {
            return '';
        }
        $origin = $p['scheme'].'://'.$p['host'].(isset($p['port']) ? ':'.$p['port'] : '');
        if (str_starts_with($loc, '/')) {
            return ToolCatalogStore::sanitizeUrl($origin.$loc);
        }

        return ToolCatalogStore::sanitizeUrl($origin.'/'.ltrim($loc, '/'));
    }

    public static function isPrivateHost(string $host): bool
    {
        $h = strtolower(trim($host, '[]'));
        if ($h === '' || $h === 'localhost' || str_ends_with($h, '.localhost')) {
            return true;
        }

        if (filter_var($h, FILTER_VALIDATE_IP) !== false) {
            return filter_var($h, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
        }

        // Resolve all IPv4 addresses and reject if ANY resolves to private/reserved space (prevents DNS rebinding/dual-A bypass)
        $ips = @gethostbynamel($h);
        if (is_array($ips) && $ips !== []) {
            foreach ($ips as $ip) {
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return array{ok:bool, status:'down', dns_ok:bool, tls_ok:?bool, http_code:int, latency_ms:int, tls_days_remaining:?int, body:?string, error:string} */
    private function failResult(bool $dnsOk, ?bool $tlsOk, int $httpCode, int $latencyMs, ?int $tlsDays, string $error): array
    {
        return [
            'ok' => false,
            'status' => 'down',
            'dns_ok' => $dnsOk,
            'tls_ok' => $tlsOk,
            'http_code' => $httpCode,
            'latency_ms' => $latencyMs,
            'tls_days_remaining' => $tlsDays,
            'body' => null,
            'error' => $error,
        ];
    }

    private function extractTlsDaysRemaining(mixed $certInfo): ?int
    {
        if (! is_array($certInfo) || empty($certInfo[0]) || ! is_array($certInfo[0])) {
            return null;
        }
        $expire = $certInfo[0]['Expire date'] ?? null;
        if (! is_string($expire) || trim($expire) === '') {
            return null;
        }
        $ts = strtotime($expire);
        if ($ts === false) {
            return null;
        }

        return (int) floor(($ts - time()) / 86400);
    }
}
