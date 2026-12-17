<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/logger.php';

header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    echo json_encode(['error' => 'method_not_allowed']);
    exit;
}

$maxBytes = 65536;
$contentLength = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
if ($contentLength > $maxBytes) {
    http_response_code(413);
    echo json_encode(['error' => 'payload_too_large']);
    exit;
}

$logDir = dirname(__DIR__) . '/logs';
$tokenFile = $logDir . '/.webhook_token';
if (is_file($tokenFile)) {
    $expectedToken = trim((string) file_get_contents($tokenFile));
    $providedToken = (string) ($_SERVER['HTTP_X_GELOC_TOKEN'] ?? '');
    if ($expectedToken === '' || !hash_equals($expectedToken, $providedToken)) {
        http_response_code(401);
        echo json_encode(['error' => 'unauthorized']);
        exit;
    }
}

$raw = file_get_contents('php://input', false, null, 0, $maxBytes + 1);
if ($raw === false || strlen($raw) > $maxBytes) {
    http_response_code(413);
    echo json_encode(['error' => 'payload_too_large']);
    exit;
}

$data = json_decode($raw, true);
if (json_last_error() !== JSON_ERROR_NONE) {
    http_response_code(400);
    echo json_encode(['error' => 'invalid_json']);
    exit;
}

if (!is_string($data)) {
    http_response_code(400);
    echo json_encode(['error' => 'invalid_payload_type']);
    exit;
}

// Strip ANSI escape sequences (CSI, OSC, single-char ESC) and control bytes except \n and \t
$sanitized = str_replace(["\r\n", "\r"], "\n", $data);
$sanitized = preg_replace('/\x1b(?:\[[0-9;?]*[ -\/]*[@-~]|\][^\x07\x1b]*(?:\x07|\x1b\\\\)|[@-Z\\\\-_])/', '', $sanitized);
$sanitized = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', (string) $sanitized);

$visitorId = get_or_create_visitor_id();
$entry = '[' . gmdate('H:i:s') . ' ' . $visitorId . ']' . PHP_EOL . $sanitized . PHP_EOL;
append_locked_line($logDir . '/data.txt', $entry);
append_jsonl_event($logDir, 'telemetry', $visitorId, [
    'text' => $sanitized,
]);
echo json_encode(['ok' => true, 'visitor_id' => $visitorId]);
