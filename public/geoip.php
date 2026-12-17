<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/client_ip.php';

header('Content-Type: application/json; charset=utf-8');

$ip = resolve_client_ip($_SERVER);
$isPrivateOrReserved = filter_var(
    $ip,
    FILTER_VALIDATE_IP,
    FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
) === false;

$logDir = dirname(__DIR__) . '/logs';
$cacheDir = $logDir . '/geoip-cache';
if (!is_dir($cacheDir)) {
    mkdir($cacheDir, 0755, true);
}

$cacheKey = hash('sha256', $ip);
$cacheFile = $cacheDir . '/' . $cacheKey . '.json';
$cacheTtlSeconds = 3600;

if (is_file($cacheFile) && (time() - (int) filemtime($cacheFile)) < $cacheTtlSeconds) {
    $cached = file_get_contents($cacheFile);
    if ($cached !== false) {
        $decoded = json_decode($cached, true);
        if (is_array($decoded)) {
            $decoded['cached'] = true;
            echo json_encode($decoded);
            exit;
        }
    }
}

$result = [
    'status' => 'success',
    'ip' => $ip,
    'continent' => '',
    'continentCode' => '',
    'country' => '',
    'countryCode' => '',
    'region' => '',
    'regionName' => '',
    'city' => '',
    'zip' => '',
    'timezone' => '',
    'offset' => '',
    'currency' => '',
    'as' => '',
    'isp' => '',
    'lat' => '',
    'lon' => '',
    'cached' => false,
];

if (!$isPrivateOrReserved) {
    $url = 'https://ipwho.is/' . rawurlencode($ip);
    $ctx = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => 5,
            'header' => "User-Agent: Geloc-GeoIP/1.0\r\nAccept: application/json\r\n",
        ],
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
        ],
    ]);

    $body = @file_get_contents($url, false, $ctx);
    if ($body !== false) {
        $geo = json_decode($body, true);
        if (is_array($geo) && !empty($geo['success'])) {
            $result['continent'] = (string) ($geo['continent'] ?? '');
            $result['continentCode'] = (string) ($geo['continent_code'] ?? '');
            $result['country'] = (string) ($geo['country'] ?? '');
            $result['countryCode'] = (string) ($geo['country_code'] ?? '');
            $result['region'] = (string) ($geo['region_code'] ?? '');
            $result['regionName'] = (string) ($geo['region'] ?? '');
            $result['city'] = (string) ($geo['city'] ?? '');
            $result['zip'] = (string) ($geo['postal'] ?? '');
            $result['timezone'] = (string) ($geo['timezone']['id'] ?? '');
            $result['offset'] = (string) ($geo['timezone']['offset'] ?? '');
            $result['currency'] = (string) ($geo['currency']['code'] ?? '');
            $result['as'] = (string) ($geo['connection']['asn'] ?? '');
            $result['isp'] = (string) ($geo['connection']['isp'] ?? '');
            $result['lat'] = (string) ($geo['latitude'] ?? '');
            $result['lon'] = (string) ($geo['longitude'] ?? '');

            file_put_contents($cacheFile, json_encode($result), LOCK_EX);
        } else {
            $result['status'] = 'lookup_failed';
        }
    } else {
        $result['status'] = 'unavailable';
    }
} else {
    $result['status'] = 'local_or_private_ip';
}

echo json_encode($result);
