<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

$rootDir = dirname(__DIR__, 2);
$logDir = $rootDir . '/logs';
if (!is_dir($logDir)) {
    mkdir($logDir, 0755, true);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && (($_GET['action'] ?? '') === 'clear')) {
    @file_put_contents($logDir . '/app.log', '', LOCK_EX);
    echo json_encode(['ok' => true]);
    exit;
}

function tail_lines(string $file, int $maxLines = 120): string
{
    if (!is_file($file)) {
        return '';
    }
    $lines = @file($file, FILE_IGNORE_NEW_LINES);
    if (!is_array($lines)) {
        return '';
    }
    if (count($lines) > $maxLines) {
        $lines = array_slice($lines, -$maxLines);
    }
    return implode("\n", $lines);
}

function extract_highlights(string $text): array
{
    $errors = [];
    $warnings = [];
    foreach (preg_split('/\r?\n/', $text) as $line) {
        $trimmed = trim($line);
        if ($trimmed === '') {
            continue;
        }
        if (preg_match('/(\[ERROR\]|\[!\]|error:|failed|nxdomain|exception|fatal|timeout)/i', $trimmed) === 1) {
            $errors[] = $trimmed;
        } elseif (preg_match('/(\[WARN\]|warning:|fallback|paused|slowed)/i', $trimmed) === 1) {
            $warnings[] = $trimmed;
        }
    }
    return [
        'errors' => array_slice(array_unique($errors), -15),
        'warnings' => array_slice(array_unique($warnings), -15),
    ];
}

$source = (string) ($_GET['source'] ?? 'app');
$map = [
    'app' => $logDir . '/app.log',
    'cf' => $logDir . '/cf.log',
    'ssh' => $logDir . '/ssh_tunnel.log',
    'setup' => $logDir . '/setup.log',
];

$targetFile = $map[$source] ?? $map['app'];
$content = tail_lines($targetFile, 120);
if ($source === 'ssh' && is_file($logDir . '/ssh_tunnel.err.log')) {
    $errText = tail_lines($logDir . '/ssh_tunnel.err.log', 40);
    if ($errText !== '') {
        $content = trim($content . "\n--- stderr ---\n" . $errText);
    }
}

$appContent = tail_lines($map['app'], 120);
$highlights = extract_highlights($source === 'app' ? $appContent : $content);

echo json_encode([
    'source' => $source,
    'content' => $content,
    'highlights' => $highlights,
]);
