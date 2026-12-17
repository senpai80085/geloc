<?php
declare(strict_types=1);

function get_or_create_visitor_id(): string
{
    $cookie = (string) ($_COOKIE['geloc_vid'] ?? '');
    if (preg_match('/^[a-f0-9]{16,32}$/', $cookie) === 1) {
        return $cookie;
    }

    try {
        $id = bin2hex(random_bytes(8));
    } catch (Throwable $e) {
        $id = substr(hash('sha256', uniqid((string) mt_rand(), true)), 0, 16);
    }

    if (!headers_sent()) {
        setcookie('geloc_vid', $id, [
            'expires' => time() + 86400,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    return $id;
}

function append_locked_line(string $path, string $content): bool
{
    $dir = dirname($path);
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    return file_put_contents($path, $content, FILE_APPEND | LOCK_EX) !== false;
}

function rotate_file_if_needed(string $path, int $maxBytes = 5242880, int $maxFiles = 5): void
{
    clearstatcache(true, $path);
    if (!is_file($path) || filesize($path) < $maxBytes) {
        return;
    }

    for ($i = $maxFiles - 1; $i >= 1; $i--) {
        $src = $path . '.' . $i;
        $dst = $path . '.' . ($i + 1);
        if (is_file($src)) {
            @rename($src, $dst);
        }
    }
    @rename($path, $path . '.1');
}

function append_jsonl_event(string $logDir, string $eventType, string $visitorId, array $payload): bool
{
    if (!is_dir($logDir)) {
        mkdir($logDir, 0755, true);
    }

    $logFile = $logDir . '/events-' . gmdate('Y-m-d') . '.jsonl';
    rotate_file_if_needed($logFile);

    $record = [
        'ts' => gmdate('c'),
        'visitor_id' => $visitorId,
        'event' => $eventType,
        'data' => $payload,
    ];

    $encoded = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($encoded === false) {
        return false;
    }

    return append_locked_line($logFile, $encoded . PHP_EOL);
}
