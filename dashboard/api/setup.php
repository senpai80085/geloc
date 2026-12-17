<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/system.php';

header('Content-Type: application/json; charset=utf-8');

$rootDir = dirname(__DIR__, 2);
$logDir = $rootDir . '/logs';
$setupLogFile = $logDir . '/setup.log';

if (!is_dir($logDir)) {
    mkdir($logDir, 0755, true);
}

function get_setup_status(string $rootDir): array
{
    $freshPath = get_fresh_system_path();
    $osFamily = PHP_OS_FAMILY;
    $isTermux = str_contains((string) getenv('PREFIX'), 'com.termux');
    $osLabel = $isTermux ? 'Termux' : $osFamily;
    $installer = $osFamily === 'Windows' ? 'install.ps1' : 'install.sh';

    $checks = [
        'php' => find_executable('php', $rootDir, $freshPath) !== '' || PHP_BINARY !== '',
        'openssl_ext' => extension_loaded('openssl'),
        'curl_ext' => extension_loaded('curl'),
        'mbstring_ext' => extension_loaded('mbstring'),
        'cloudflared' => find_executable('cloudflared', $rootDir, $freshPath) !== '',
        'git' => find_executable('git', $rootDir, $freshPath) !== '',
    ];
    if ($osFamily === 'Windows') {
        $checks['powershell'] = find_executable('powershell', $rootDir, $freshPath) !== '';
    } else {
        $checks['wget'] = find_executable('wget', $rootDir, $freshPath) !== '';
    }

    $ready = $checks['php'] && $checks['openssl_ext'] && $checks['cloudflared'];

    return [
        'os' => $osLabel,
        'os_family' => $osFamily,
        'arch' => php_uname('m'),
        'installer' => $installer,
        'ready' => $ready,
        'checks' => $checks,
    ];
}

function extract_log_highlights(string $output): array
{
    $errors = [];
    $warnings = [];
    foreach (preg_split('/\r?\n/', $output) as $line) {
        $trimmed = trim($line);
        if ($trimmed === '') {
            continue;
        }
        if (preg_match('/(\[ERROR\]|\[!\]|error:|failed|exception|fatal|not recognized|cannot find|permission denied)/i', $trimmed) === 1) {
            $errors[] = $trimmed;
        } elseif (preg_match('/(\[WARN\]|warning:|fallback)/i', $trimmed) === 1) {
            $warnings[] = $trimmed;
        }
    }
    return ['errors' => $errors, 'warnings' => $warnings];
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $status = get_setup_status($rootDir);
    $history = is_file($setupLogFile) ? (string) file_get_contents($setupLogFile) : '';
    if (strlen($history) > 20000) {
        $history = substr($history, -20000);
    }
    $status['history_log'] = $history;
    $status['highlights'] = extract_log_highlights($history);
    echo json_encode($status);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'method_not_allowed']);
    exit;
}

$action = (string) ($_GET['action'] ?? 'run');
if ($action === 'clear_logs') {
    @unlink($setupLogFile);
    echo json_encode(['ok' => true]);
    exit;
}

$status = get_setup_status($rootDir);
$installerPath = $rootDir . '/' . $status['installer'];
if (!is_file($installerPath)) {
    http_response_code(404);
    echo json_encode(['error' => 'installer_not_found', 'installer' => $status['installer']]);
    exit;
}

if ($status['os_family'] === 'Windows') {
    $cmd = 'cd /d ' . escapeshellarg($rootDir) . ' && powershell -NoProfile -ExecutionPolicy Bypass -File ' . escapeshellarg($installerPath) . ' 2>&1';
} else {
    $cmd = 'cd ' . escapeshellarg($rootDir) . ' && bash ' . escapeshellarg($installerPath) . ' --yes 2>&1';
}

$outputLines = [];
$exitCode = 0;
@exec($cmd, $outputLines, $exitCode);
$output = implode("\n", $outputLines);
$highlights = extract_log_highlights($output);

$logBlock = "=== Setup Run " . gmdate('c') . " (" . $status['os'] . " / " . $status['installer'] . ") exit=" . $exitCode . " ===\n"
    . $output . "\n\n";
file_put_contents($setupLogFile, $logBlock, FILE_APPEND | LOCK_EX);

$updatedStatus = get_setup_status($rootDir);
$updatedStatus['history_log'] = is_file($setupLogFile) ? (string) file_get_contents($setupLogFile) : '';

echo json_encode([
    'ok' => $exitCode === 0,
    'exit_code' => $exitCode,
    'installer' => $status['installer'],
    'output' => $output,
    'highlights' => $highlights,
    'status' => $updatedStatus,
]);
