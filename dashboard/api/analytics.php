<?php
declare(strict_types=1);

$rootDir = dirname(__DIR__, 2);
$logDir = $rootDir . '/logs';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && (($_GET['action'] ?? '') === 'clear')) {
    header('Content-Type: application/json; charset=utf-8');
    $files = glob($logDir . '/events-*.jsonl*') ?: [];
    foreach ($files as $f) {
        @unlink($f);
    }
    if (is_file($logDir . '/data.txt')) {
        file_put_contents($logDir . '/data.txt', '', LOCK_EX);
    }
    echo json_encode(['ok' => true]);
    exit;
}

$sessions = [];
$totalEvents = 0;
$files = glob($logDir . '/events-*.jsonl') ?: [];
sort($files);

foreach ($files as $file) {
    $handle = @fopen($file, 'r');
    if (!$handle) {
        continue;
    }
    while (($line = fgets($handle)) !== false) {
        $trimmed = trim($line);
        if ($trimmed === '') {
            continue;
        }
        $row = json_decode($trimmed, true);
        if (!is_array($row)) {
            continue;
        }
        $totalEvents++;
        $vid = (string) ($row['visitor_id'] ?? 'unknown');
        $ts = (string) ($row['ts'] ?? '');
        $ev = (string) ($row['event'] ?? 'telemetry');
        $data = is_array($row['data'] ?? null) ? $row['data'] : [];
        $fields = is_array($data['fields'] ?? null) ? $data['fields'] : [];

        if (!isset($sessions[$vid])) {
            $sessions[$vid] = [
                'visitor_id' => $vid,
                'first_seen' => $ts,
                'last_seen' => $ts,
                'ip' => '',
                'user_agent' => '',
                'device' => [],
                'geoip' => [],
                'gps' => null,
                'gps_history' => [],
                'location_status' => 'pending',
                'events' => [],
            ];
        }

        if ($ts !== '' && ($sessions[$vid]['first_seen'] === '' || $ts < $sessions[$vid]['first_seen'])) {
            $sessions[$vid]['first_seen'] = $ts;
        }
        if ($ts !== '' && $ts > $sessions[$vid]['last_seen']) {
            $sessions[$vid]['last_seen'] = $ts;
        }

        if ($ev === 'visit') {
            $sessions[$vid]['ip'] = (string) ($data['ip'] ?? $sessions[$vid]['ip']);
            $sessions[$vid]['user_agent'] = (string) ($data['user_agent'] ?? $sessions[$vid]['user_agent']);
        } elseif ($ev === 'device' && !empty($fields)) {
            $sessions[$vid]['device'] = $fields;
            if (!empty($fields['userAgent']) && $sessions[$vid]['user_agent'] === '') {
                $sessions[$vid]['user_agent'] = (string) $fields['userAgent'];
            }
        } elseif ($ev === 'geoip' && !empty($fields)) {
            $sessions[$vid]['geoip'] = $fields;
            if (!empty($fields['ip']) && $sessions[$vid]['ip'] === '') {
                $sessions[$vid]['ip'] = (string) $fields['ip'];
            }
        } elseif ($ev === 'gps' && !empty($fields)) {
            $gpsEntry = array_merge($fields, ['ts' => $ts]);
            $sessions[$vid]['gps'] = $gpsEntry;
            $sessions[$vid]['gps_history'][] = $gpsEntry;
            $sessions[$vid]['location_status'] = 'granted';
        } elseif ($ev === 'gps_error' || $ev === 'permission') {
            if ($sessions[$vid]['location_status'] !== 'granted') {
                $sessions[$vid]['location_status'] = (string) ($fields['state'] ?? 'denied');
            }
        }

        $sessions[$vid]['events'][] = [
            'ts' => $ts,
            'event' => $ev,
            'text' => (string) ($data['text'] ?? ''),
            'fields' => $fields,
        ];
    }
    fclose($handle);
}

$sessionList = array_values($sessions);
usort($sessionList, static fn(array $a, array $b): int => strcmp($b['last_seen'], $a['last_seen']));

$export = (string) ($_GET['export'] ?? '');
if ($export === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="geloc-analytics.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['visitor_id', 'first_seen', 'last_seen', 'ip', 'country', 'city', 'isp', 'lat', 'lon', 'accuracy_m', 'location_status', 'user_agent']);
    foreach ($sessionList as $s) {
        fputcsv($out, [
            $s['visitor_id'],
            $s['first_seen'],
            $s['last_seen'],
            $s['ip'],
            $s['geoip']['country'] ?? '',
            $s['geoip']['city'] ?? '',
            $s['geoip']['isp'] ?? '',
            $s['gps']['lat'] ?? '',
            $s['gps']['lon'] ?? '',
            $s['gps']['accuracy'] ?? '',
            $s['location_status'],
            $s['user_agent'],
        ]);
    }
    fclose($out);
    exit;
}

$countries = [];
$isps = [];
$ips = [];
$gpsCount = 0;

foreach ($sessionList as $s) {
    if ($s['ip'] !== '') {
        $ips[$s['ip']] = true;
    }
    if (!empty($s['geoip']['country'])) {
        $c = (string) $s['geoip']['country'];
        $countries[$c] = ($countries[$c] ?? 0) + 1;
    }
    if (!empty($s['geoip']['isp'])) {
        $isp = (string) $s['geoip']['isp'];
        $isps[$isp] = ($isps[$isp] ?? 0) + 1;
    }
    if ($s['gps'] !== null) {
        $gpsCount++;
    }
}

arsort($countries);
arsort($isps);

$forwardingLink = is_file($logDir . '/.forwarding_link') ? trim((string) file_get_contents($logDir . '/.forwarding_link')) : '';
$activePage = is_file($logDir . '/.active_page') ? trim((string) file_get_contents($logDir . '/.active_page')) : 'default';

$payload = [
    'kpis' => [
        'total_events' => $totalEvents,
        'unique_visitors' => count($sessionList),
        'unique_ips' => count($ips),
        'gps_captures' => $gpsCount,
        'countries_count' => count($countries),
    ],
    'breakdowns' => [
        'countries' => $countries,
        'isps' => $isps,
    ],
    'status' => [
        'forwarding_link' => $forwardingLink,
        'active_page' => $activePage,
    ],
    'sessions' => $sessionList,
];

if ($export === 'json') {
    header('Content-Disposition: attachment; filename="geloc-analytics.json"');
}
header('Content-Type: application/json; charset=utf-8');
echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
