<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/client_ip.php';
require_once __DIR__ . '/lib/logger.php';

$visitorId = get_or_create_visitor_id();
$ip = resolve_client_ip($_SERVER);

$rawAgent = (string) ($_SERVER['HTTP_USER_AGENT'] ?? 'unknown');
$userAgent = preg_replace('/[\x00-\x1F\x7F]/', '', $rawAgent);
if ($userAgent === null || $userAgent === '') {
    $userAgent = 'unknown';
}

$logDir = dirname(__DIR__) . '/logs';
$trackingFile = $logDir . '/.tracking_enabled';
if (is_file($trackingFile) && trim((string) file_get_contents($trackingFile)) === '0') {
    return;
}

$line = 'IP: ' . $ip . ' [' . $visitorId . ']' . PHP_EOL . ' User-Agent: ' . $userAgent . PHP_EOL;
append_locked_line($logDir . '/ip.txt', $line);
append_jsonl_event($logDir, 'visit', $visitorId, [
    'ip' => $ip,
    'user_agent' => $userAgent,
]);
