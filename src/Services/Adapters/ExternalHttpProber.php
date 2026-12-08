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

    /** @var array<int, string> Sensitive headers that must never leak across origins or HTTPS->HTTP downgrades (4.8). */
    private const SENSITIVE_HEADER_NAMES = [
        'authorization',
        'proxy-authorization',
        'cookie',
        'x-api-key',
        'api-key',
        'x-auth-token',
    ];

    /**
     * Probe an HTTP/HTTPS URL and return granular DNS, TLS, status, latency, HTTP code, and optional body.
     * Hardened (4.8): IPv4+IPv6 DNS validation, CURLOPT_RESOLVE IP pinning, cross-origin/downgrade auth
     * redirect protection, hard CURLOPT_WRITEFUNCTION byte cap, and optional proxy/no_proxy support.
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
        ?string $proxy = null,
        ?string $noProxy = null,
    ): array {
        $currentUrl = ToolCatalogStore::sanitizeUrl($url);
        if ($currentUrl === '') {
            return $this->failResult(false, null, 0, 0, null, 'Invalid URL');
        }

        if (! function_exists('curl_init')) {
            return $this->failResult(true, null, 0, 0, null, 'PHP curl extension not available');
        }

        $timeout = max(1, min(15, $timeoutSeconds));
        $hardCap = $captureBody
            ? max(4096, min(65536, $maxBytes > 2048 ? $maxBytes : 65536))
            : max(512, min(8192, $maxBytes));
        $activeHeaders = $headers;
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
            if ($ch === false) {
                $ms = (int) round((microtime(true) - $start) * 1000);

                return $this->failResult(true, null, 0, $ms, null, 'cURL init failed');
            }

            // Hard response byte cap enforced via CURLOPT_WRITEFUNCTION (never trusts server Range support)
            $bodyBuffer = '';
            $truncatedByCap = false;

            $opts = [
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_NOBODY => false,
                CURLOPT_FOLLOWLOCATION => false, // Enforced manually below to prevent SSRF & credential leaks!
                CURLOPT_CONNECTTIMEOUT => min(3, $timeout),
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_SSL_VERIFYPEER => $verifySsl,
                CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
                CURLOPT_CERTINFO => $isHttps,
                CURLOPT_USERAGENT => 'LibreNMS-OpsHub-Prober/0.13',
                CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$bodyBuffer, &$truncatedByCap, $hardCap): int {
                    $len = strlen($chunk);
                    $remaining = $hardCap - strlen($bodyBuffer);
                    if ($remaining <= 0) {
                        $truncatedByCap = true;

                        return 0; // Abort transfer cleanly at hard byte cap
                    }
                    if ($len <= $remaining) {
                        $bodyBuffer .= $chunk;

                        return $len;
                    }
                    $bodyBuffer .= substr($chunk, 0, $remaining);
                    $truncatedByCap = true;

                    return 0; // Abort transfer cleanly at hard byte cap
                },
            ];
            if ($activeHeaders !== []) {
                $opts[CURLOPT_HTTPHEADER] = $activeHeaders;
            }
            if (! $captureBody && $hardCap > 0) {
                $opts[CURLOPT_RANGE] = '0-'.$hardCap;
            }

            $proxyClean = trim((string) $proxy);
            if ($proxyClean !== '') {
                $opts[CURLOPT_PROXY] = $proxyClean;
                $noProxyClean = trim((string) $noProxy);
                if ($noProxyClean !== '') {
                    $opts[CURLOPT_NOPROXY] = $noProxyClean;
                }
            } elseif (! empty($validation['pin_resolve'])) {
                // Pin the validated DNS IP to eliminate DNS rebinding TOCTOU between validation and connect (4.8)
                $opts[CURLOPT_RESOLVE] = [$validation['pin_resolve']];
            }

            curl_setopt_array($ch, $opts);

            curl_exec($ch);
            $errno = curl_errno($ch);
            $error = curl_error($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $redirectUrl = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
            $certInfo = curl_getinfo($ch, CURLINFO_CERTINFO);
            unset($ch);

            $latencyMs = (int) round((microtime(true) - $start) * 1000);

            // CURLE_WRITE_ERROR (23) caused by our own hard byte cap is expected and safe
            $isCapAbort = $errno === 23 && $truncatedByCap && $httpCode > 0;
            if ((! $isCapAbort && $errno !== 0) || $httpCode === 0) {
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

            // Handle 3xx redirects safely: enforce SSRF + credential/downgrade policy on every hop (4.8)
            if ($httpCode >= 300 && $httpCode < 400 && $redirectUrl !== '' && $hops < self::MAX_REDIRECTS) {
                $nextUrl = self::resolveRedirectUrl($currentUrl, $redirectUrl);
                if ($nextUrl === '') {
                    return $this->failResult(true, $isHttps ? true : null, $httpCode, $latencyMs, null, 'Invalid redirect destination');
                }
                $redirPolicy = self::evaluateRedirectPolicy($currentUrl, $nextUrl, $activeHeaders);
                if (! $redirPolicy['allowed']) {
                    return $this->failResult(true, $isHttps ? true : null, $httpCode, $latencyMs, null, (string) $redirPolicy['error']);
                }
                $activeHeaders = $redirPolicy['headers'];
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
                    'body' => $captureBody ? $bodyBuffer : null,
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
                'body' => $captureBody ? $bodyBuffer : null,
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
                    (int) ($t['max_bytes'] ?? 2048),
                    isset($t['proxy']) ? (string) $t['proxy'] : null,
                    isset($t['no_proxy']) ? (string) $t['no_proxy'] : null,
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
                    CURLOPT_USERAGENT => 'LibreNMS-OpsHub-Prober/0.13',
                ];
                if ($headers !== []) {
                    $opts[CURLOPT_HTTPHEADER] = $headers;
                }
                if (! $captureBody) {
                    $opts[CURLOPT_RANGE] = '0-2048';
                }
                $proxyClean = trim((string) ($t['proxy'] ?? ''));
                if ($proxyClean !== '') {
                    $opts[CURLOPT_PROXY] = $proxyClean;
                    $noProxyClean = trim((string) ($t['no_proxy'] ?? ''));
                    if ($noProxyClean !== '') {
                        $opts[CURLOPT_NOPROXY] = $noProxyClean;
                    }
                } elseif (! empty($val['pin_resolve'])) {
                    $opts[CURLOPT_RESOLVE] = [$val['pin_resolve']];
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
                            (int) ($spec['max_bytes'] ?? 2048),
                            isset($spec['proxy']) ? (string) $spec['proxy'] : null,
                            isset($spec['no_proxy']) ? (string) $spec['no_proxy'] : null,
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
    /**
     * Evaluate redirect security policy (4.8):
     *  - Blocks HTTPS -> HTTP protocol downgrades when sensitive auth headers are present.
     *  - Blocks cross-origin redirects when sensitive auth headers are present (preventing API key leakage).
     *  - Strips sensitive headers across origins as defense-in-depth.
     *
     * @param array<int, string> $headers
     * @return array{allowed:bool, headers:array<int, string>, error:?string, stripped_credentials:bool}
     */
    public static function evaluateRedirectPolicy(string $fromUrl, string $toUrl, array $headers): array
    {
        $from = parse_url($fromUrl);
        $to = parse_url($toUrl);
        if (! is_array($from) || ! is_array($to) || empty($to['scheme']) || empty($to['host'])) {
            return ['allowed' => false, 'headers' => [], 'error' => 'Invalid redirect URL', 'stripped_credentials' => false];
        }

        $fromScheme = strtolower((string) ($from['scheme'] ?? ''));
        $toScheme = strtolower((string) ($to['scheme'] ?? ''));
        $fromHost = strtolower(trim((string) ($from['host'] ?? ''), '[]'));
        $toHost = strtolower(trim((string) ($to['host'] ?? ''), '[]'));
        $fromPort = (int) ($from['port'] ?? ($fromScheme === 'https' ? 443 : 80));
        $toPort = (int) ($to['port'] ?? ($toScheme === 'https' ? 443 : 80));

        $hasAuthHeaders = false;
        $safeHeaders = [];
        foreach ($headers as $h) {
            $name = strtolower(trim((string) strtok($h, ':')));
            if (in_array($name, self::SENSITIVE_HEADER_NAMES, true)) {
                $hasAuthHeaders = true;
            } else {
                $safeHeaders[] = $h;
            }
        }

        if ($fromScheme === 'https' && $toScheme === 'http' && $hasAuthHeaders) {
            return [
                'allowed' => false,
                'headers' => [],
                'error' => 'Blocked HTTPS-to-HTTP redirect downgrade on authenticated probe',
                'stripped_credentials' => true,
            ];
        }

        $sameOrigin = ($fromScheme === $toScheme) && ($fromHost === $toHost) && ($fromPort === $toPort);
        if (! $sameOrigin && $hasAuthHeaders) {
            return [
                'allowed' => false,
                'headers' => $safeHeaders,
                'error' => 'Blocked cross-origin redirect on authenticated probe (credential leak prevention)',
                'stripped_credentials' => true,
            ];
        }

        return [
            'allowed' => true,
            'headers' => $sameOrigin ? $headers : $safeHeaders,
            'error' => null,
            'stripped_credentials' => ! $sameOrigin && $hasAuthHeaders,
        ];
    }

    /**
     * Validate a URL destination against scheme, IPv4+IPv6 DNS resolution, private-IP SSRF policy,
     * and compute a `CURLOPT_RESOLVE` IP pin to prevent DNS rebinding TOCTOU (4.8).
     *
     * @return array{ok:bool, dns_ok:bool, error:string, pin_resolve:?string}
     */
    public static function validateDestinationUrl(string $url, bool $allowPrivateIps): array
    {
        $clean = ToolCatalogStore::sanitizeUrl($url);
        if ($clean === '') {
            return ['ok' => false, 'dns_ok' => false, 'error' => 'Invalid URL or forbidden scheme', 'pin_resolve' => null];
        }

        $parsed = parse_url($clean);
        $host = trim((string) ($parsed['host'] ?? ''), '[]');
        $scheme = strtolower((string) ($parsed['scheme'] ?? 'http'));
        $port = (int) ($parsed['port'] ?? ($scheme === 'https' ? 443 : 80));
        if ($host === '') {
            return ['ok' => false, 'dns_ok' => false, 'error' => 'Missing hostname', 'pin_resolve' => null];
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (! $allowPrivateIps && self::isPrivateIp($host)) {
                return ['ok' => false, 'dns_ok' => true, 'error' => 'Private/loopback destination blocked by policy', 'pin_resolve' => null];
            }

            return ['ok' => true, 'dns_ok' => true, 'error' => '', 'pin_resolve' => null];
        }

        $lowerHost = strtolower($host);
        if (! $allowPrivateIps && ($lowerHost === 'localhost' || str_ends_with($lowerHost, '.localhost'))) {
            return ['ok' => false, 'dns_ok' => true, 'error' => 'Private/loopback destination blocked by policy', 'pin_resolve' => null];
        }

        $ips = self::resolveHostIps($lowerHost);
        if (! $allowPrivateIps) {
            foreach ($ips as $ip) {
                if (self::isPrivateIp($ip)) {
                    return ['ok' => false, 'dns_ok' => true, 'error' => 'Private/loopback destination blocked by policy', 'pin_resolve' => null];
                }
            }
        }

        $pin = null;
        if ($ips !== []) {
            $firstIp = $ips[0];
            $pin = $host.':'.$port.':'.(str_contains($firstIp, ':') ? '['.$firstIp.']' : $firstIp);
        }

        return ['ok' => true, 'dns_ok' => true, 'error' => '', 'pin_resolve' => $pin];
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

    /**
     * Check whether an IPv4 or IPv6 literal is private, loopback, link-local, ULA, or reserved (4.8).
     */
    public static function isPrivateIp(string $ip): bool
    {
        $clean = trim($ip, '[]');
        if (filter_var($clean, FILTER_VALIDATE_IP) === false) {
            return true;
        }
        if (filter_var($clean, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return true;
        }
        // Catch IPv4-mapped IPv6 addresses (e.g. ::ffff:127.0.0.1 or ::ffff:10.0.0.1)
        if (str_contains($clean, ':') && preg_match('/^::ffff:(\d+\.\d+\.\d+\.\d+)$/i', $clean, $m) === 1) {
            return self::isPrivateIp($m[1]);
        }

        return false;
    }

    /**
     * Resolve both IPv4 (A) and IPv6 (AAAA) addresses for a hostname (4.8).
     *
     * @return array<int, string>
     */
    public static function resolveHostIps(string $host): array
    {
        $ips = [];
        if (function_exists('dns_get_record')) {
            $recs = @dns_get_record($host, DNS_A | DNS_AAAA);
            if (is_array($recs)) {
                foreach ($recs as $r) {
                    if (! empty($r['ip']) && is_string($r['ip'])) {
                        $ips[] = $r['ip'];
                    } elseif (! empty($r['ipv6']) && is_string($r['ipv6'])) {
                        $ips[] = $r['ipv6'];
                    }
                }
            }
        }
        if ($ips === []) {
            $v4 = @gethostbynamel($host);
            if (is_array($v4)) {
                $ips = array_merge($ips, $v4);
            }
        }

        return array_values(array_unique($ips));
    }

    public static function isPrivateHost(string $host): bool
    {
        $h = strtolower(trim($host, '[]'));
        if ($h === '' || $h === 'localhost' || str_ends_with($h, '.localhost')) {
            return true;
        }

        if (filter_var($h, FILTER_VALIDATE_IP) !== false) {
            return self::isPrivateIp($h);
        }

        // Resolve ALL IPv4 + IPv6 records and reject if ANY resolves to private/reserved space (4.8)
        foreach (self::resolveHostIps($h) as $ip) {
            if (self::isPrivateIp($ip)) {
                return true;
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
