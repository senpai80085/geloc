<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

$rootDir = dirname(__DIR__, 2);

function cmd_available(string $cmd, string $rootDir): bool
{
    if ($cmd === 'cloudflared') {
        if (is_file($rootDir . '/cloudflared') || is_file($rootDir . '/cloudflared.exe')) {
            return true;
        }
    }
    $check = PHP_OS_FAMILY === 'Windows'
        ? @shell_exec('where ' . escapeshellarg($cmd) . ' 2>NUL')
        : @shell_exec('command -v ' . escapeshellarg($cmd) . ' 2>/dev/null');
    return trim((string) $check) !== '';
}

function get_setup_status(string $rootDir): array
{
    $osFamily = PHP_OS_FAMILY;
    $isTermux = str_contains((string) getenv('PREFIX'), 'com.termux');
    $osLabel = $isTermux ? 'Termux' : $osFamily;
    $installer = $osFamily === 'Windows' ? 'install.ps1' : 'install.sh';

    $checks = [
        'php' => cmd_available('php', $rootDir) || PHP_BINARY !== '',
        'openssl_ext' => extension_loaded('openssl'),
        'curl_ext' => extension_loaded('curl'),
        'cloudflared' => cmd_available('cloudflared', $rootDir),
        'git' => cmd_available('git', $rootDir),
        'wget' => cmd_available('wget', $rootDir),
    ];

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

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    echo json_encode(get_setup_status($rootDir));
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'method_not_allowed']);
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

echo json_encode([
    'ok' => $exitCode === 0,
    'exit_code' => $exitCode,
    'installer' => $status['installer'],
    'output' => implode("\n", $outputLines),
    'status' => get_setup_status($rootDir),
]);
