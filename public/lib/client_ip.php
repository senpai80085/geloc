<?php
declare(strict_types=1);

/**
 * Resolve the client IP address safely, honoring proxy headers only
 * when the direct socket peer is a trusted local reverse proxy.
 */
function resolve_client_ip(array $server): string
{
    $remoteAddr = (string) ($server['REMOTE_ADDR'] ?? '');
    $ip = filter_var($remoteAddr, FILTER_VALIDATE_IP) !== false ? $remoteAddr : '0.0.0.0';

    $trustedProxies = ['127.0.0.1', '::1'];
    if (in_array($remoteAddr, $trustedProxies, true)) {
        $candidates = [];
        if (!empty($server['HTTP_CF_CONNECTING_IP'])) {
            $candidates[] = trim((string) $server['HTTP_CF_CONNECTING_IP']);
        }
        if (!empty($server['HTTP_X_FORWARDED_FOR'])) {
            foreach (explode(',', (string) $server['HTTP_X_FORWARDED_FOR']) as $part) {
                $candidates[] = trim($part);
            }
        }
        foreach ($candidates as $candidate) {
            if (filter_var($candidate, FILTER_VALIDATE_IP) !== false) {
                return $candidate;
            }
        }
    }

    return $ip;
}
