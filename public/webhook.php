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
$trackingFile = $logDir . '/.tracking_enabled';
if (is_file($trackingFile) && trim((string) file_get_contents($trackingFile)) === '0') {
    echo json_encode(['ok' => true, 'tracking' => false]);
    exit;
}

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

function sanitize_text_value(string $value): string
{
    $clean = str_replace(["\r\n", "\r"], "\n", $value);
    $clean = preg_replace('/\x1b(?:\[[0-9;?]*[ -\/]*[@-~]|\][^\x07\x1b]*(?:\x07|\x1b\\\\)|[@-Z\\\\-_])/', '', $clean);
    $clean = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', (string) $clean);
    return (string) $clean;
}

function sanitize_recursive(mixed $item): mixed
{
    if (is_string($item)) {
        return sanitize_text_value($item);
    }
    if (is_array($item)) {
        $out = [];
        foreach ($item as $k => $v) {
            $safeKey = is_string($k) ? sanitize_text_value($k) : $k;
            $out[$safeKey] = sanitize_recursive($v);
        }
        return $out;
    }
    if (is_int($item) || is_float($item) || is_bool($item) || $item === null) {
        return $item;
    }
    return sanitize_text_value((string) $item);
}

$eventType = 'telemetry';
$sanitizedText = '';
$fields = [];

if (is_string($data)) {
    $sanitizedText = sanitize_text_value($data);
} elseif (is_array($data) && isset($data['text']) && is_string($data['text'])) {
    $sanitizedText = sanitize_text_value($data['text']);
    if (isset($data['type']) && is_string($data['type'])) {
        $candidateType = preg_replace('/[^a-z0-9_-]/i', '', $data['type']);
        if ($candidateType !== '') {
            $eventType = $candidateType;
        }
    }
    if (isset($data['fields']) && is_array($data['fields'])) {
        $fields = sanitize_recursive($data['fields']);
    }
} else {
    http_response_code(400);
    echo json_encode(['error' => 'invalid_payload_type']);
    exit;
}

$visitorId = get_or_create_visitor_id();
$entry = '[' . gmdate('H:i:s') . ' ' . $visitorId . ']' . PHP_EOL . $sanitizedText . PHP_EOL;
append_locked_line($logDir . '/data.txt', $entry);
append_jsonl_event($logDir, $eventType, $visitorId, [
    'text' => $sanitizedText,
    'fields' => $fields,
]);

echo json_encode(['ok' => true, 'visitor_id' => $visitorId]);
