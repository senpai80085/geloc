<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/system.php';

header('Content-Type: application/json; charset=utf-8');

$rootDir = dirname(__DIR__, 2);
$logDir = $rootDir . '/logs';
$publicDir = $rootDir . '/public';

if (!is_dir($logDir)) {
    mkdir($logDir, 0755, true);
}
if (!is_dir($publicDir)) {
    mkdir($publicDir, 0755, true);
}

$servicePidFile = $logDir . '/.service.pid';
$servicePortFile = $logDir . '/.service_port';
$tunnelPidFile = $logDir . '/.tunnel.pid';
$tunnelProviderFile = $logDir . '/.tunnel_provider';
$dnsVerifiedFile = $logDir . '/.dns_verified';
$linkFile = $logDir . '/.forwarding_link';
$shortFile = $logDir . '/.short_link';
$trackingFile = $logDir . '/.tracking_enabled';

function is_pid_alive(int $pid): bool
{
    if ($pid <= 0) {
        return false;
    }
    if (PHP_OS_FAMILY === 'Windows') {
        $out = [];
        @exec('tasklist /FI "PID eq ' . $pid . '" /NH 2>NUL', $out);
        foreach ($out as $line) {
            if (preg_match('/\b' . $pid . '\b/', $line) === 1) {
                return true;
            }
        }
        return false;
    }
    if (function_exists('posix_kill')) {
        return @posix_kill($pid, 0);
    }
    @exec('kill -0 ' . $pid . ' >/dev/null 2>&1', $_, $code);
    return $code === 0;
}

function kill_pid(int $pid): void
{
    if ($pid <= 0) {
        return;
    }
    if (PHP_OS_FAMILY === 'Windows') {
        @exec('taskkill /PID ' . $pid . ' /T /F >NUL 2>&1');
        return;
    }
    @exec('kill -15 ' . $pid . ' >/dev/null 2>&1');
    usleep(200000);
    if (is_pid_alive($pid)) {
        @exec('kill -9 ' . $pid . ' >/dev/null 2>&1');
    }
}

function read_pid(string $file): int
{
    if (!is_file($file)) {
        return 0;
    }
    $pid = (int) trim((string) file_get_contents($file));
    if ($pid > 0 && is_pid_alive($pid)) {
        return $pid;
    }
    @unlink($file);
    return 0;
}

function spawn_binary(string $exe, array $args, string $cwd, ?string $stdoutFile = null, ?string $stderrFile = null): int
{
    if (PHP_OS_FAMILY === 'Windows') {
        $psArgs = array_map(
            static fn(string $a): string => "'" . str_replace("'", "''", $a) . "'",
            $args
        );
        $psScript = '$p = Start-Process -FilePath \'' . str_replace("'", "''", $exe) . '\''
            . ' -ArgumentList @(' . implode(',', $psArgs) . ')'
            . ' -WorkingDirectory \'' . str_replace("'", "''", $cwd) . '\'';
        if ($stdoutFile !== null) {
            $psScript .= ' -RedirectStandardOutput \'' . str_replace("'", "''", $stdoutFile) . '\'';
        }
        if ($stderrFile !== null) {
            $psScript .= ' -RedirectStandardError \'' . str_replace("'", "''", $stderrFile) . '\'';
        }
        $psScript .= ' -WindowStyle Hidden -PassThru; Write-Output $p.Id';
        $encoded = base64_encode(mb_convert_encoding($psScript, 'UTF-16LE', 'UTF-8'));
        $pidOut = trim((string) @shell_exec('powershell -NoProfile -EncodedCommand ' . $encoded . ' 2>NUL'));
        return (int) $pidOut;
    }

    $outTarget = $stdoutFile !== null ? escapeshellarg($stdoutFile) : '/dev/null';
    $errTarget = $stderrFile !== null ? escapeshellarg($stderrFile) : '/dev/null';
    $escapedArgs = implode(' ', array_map('escapeshellarg', $args));
    $full = 'cd ' . escapeshellarg($cwd) . ' && nohup ' . escapeshellarg($exe) . ' ' . $escapedArgs . ' >' . $outTarget . ' 2>' . $errTarget . ' & echo $!';
    $pidOut = trim((string) @shell_exec($full));
    return (int) $pidOut;
}

function ensure_landing_files(string $rootDir, string $logDir, string $publicDir): void
{
    if (!is_file($publicDir . '/index.php') && is_file($rootDir . '/template.php')) {
        @copy($rootDir . '/template.php', $publicDir . '/index.php');
    }
    $tokenFile = $logDir . '/.webhook_token';
    if (!is_file($tokenFile)) {
        @file_put_contents($tokenFile, bin2hex(random_bytes(16)), LOCK_EX);
    }
    if (!is_file($publicDir . '/index.html') && is_file($rootDir . '/index_chat.html')) {
        $token = trim((string) file_get_contents($tokenFile));
        $html = str_replace('__GELOC_TOKEN__', $token, (string) file_get_contents($rootDir . '/index_chat.html'));
        @file_put_contents($publicDir . '/index.html', $html, LOCK_EX);
    }
}

function verify_tunnel_dns(string $url, int $maxAttempts = 4): bool
{
    $host = (string) parse_url($url, PHP_URL_HOST);
    if ($host === '') {
        return false;
    }
    for ($i = 0; $i < $maxAttempts; $i++) {
        $resolved = gethostbyname($host);
        if ($resolved !== $host && filter_var($resolved, FILTER_VALIDATE_IP) !== false) {
            return true;
        }
        usleep(400000);
    }
    return false;
}

function start_cloudflared_tunnel(string $cfBin, int $port, string $rootDir, string $logDir): array
{
    $cfLog = $logDir . '/cf.log';
    @unlink($cfLog);
    $pid = spawn_binary($cfBin, ['tunnel', '--protocol', 'http2', '--edge-ip-version', '4', '--url', '127.0.0.1:' . $port, '--logfile', $cfLog], $rootDir);
    if ($pid <= 0) {
        return ['ok' => false, 'reason' => 'failed_to_start_cloudflared'];
    }

    $foundUrl = '';
    for ($i = 0; $i < 30; $i++) {
        if (!is_pid_alive($pid)) {
            break;
        }
        if (is_file($cfLog)) {
            $cfText = (string) file_get_contents($cfLog);
            if (preg_match('/https:\/\/[-0-9a-z]+\.trycloudflare\.com/i', $cfText, $m) === 1) {
                $foundUrl = $m[0];
                break;
            }
        }
        usleep(500000);
    }

    if ($foundUrl === '') {
        kill_pid($pid);
        return ['ok' => false, 'reason' => 'cloudflared_timeout'];
    }

    if (!verify_tunnel_dns($foundUrl, 4)) {
        kill_pid($pid);
        return ['ok' => false, 'reason' => 'trycloudflare_nxdomain'];
    }

    return ['ok' => true, 'pid' => $pid, 'url' => $foundUrl, 'provider' => 'cloudflared'];
}

function start_ssh_tunnel(string $sshBin, int $port, string $rootDir, string $logDir): array
{
    $outLog = $logDir . '/ssh_tunnel.log';
    $errLog = $logDir . '/ssh_tunnel.err.log';
    @unlink($outLog);
    @unlink($errLog);
    $nullHosts = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $pid = spawn_binary(
        $sshBin,
        [
            '-T',
            '-o', 'StrictHostKeyChecking=no',
            '-o', 'UserKnownHostsFile=' . $nullHosts,
            '-o', 'ServerAliveInterval=30',
            '-o', 'ExitOnForwardFailure=yes',
            '-R', '80:127.0.0.1:' . $port,
            'nokey@localhost.run',
        ],
        $rootDir,
        $outLog,
        $errLog
    );

    if ($pid <= 0) {
        return ['ok' => false, 'reason' => 'failed_to_start_ssh'];
    }

    $foundUrl = '';
    for ($i = 0; $i < 30; $i++) {
        if (!is_pid_alive($pid)) {
            break;
        }
        if (is_file($outLog)) {
            $txt = (string) file_get_contents($outLog);
            if (preg_match('/https:\/\/[a-z0-9.-]+\.lhr\.life/i', $txt, $m) === 1) {
                $foundUrl = $m[0];
                break;
            }
        }
        usleep(500000);
    }

    if ($foundUrl === '') {
        kill_pid($pid);
        return ['ok' => false, 'reason' => 'localhost_run_timeout'];
    }

    if (!verify_tunnel_dns($foundUrl, 4)) {
        kill_pid($pid);
        return ['ok' => false, 'reason' => 'localhost_run_dns_failed'];
    }

    return ['ok' => true, 'pid' => $pid, 'url' => $foundUrl, 'provider' => 'localhost_run'];
}

function get_state(
    string $servicePidFile,
    string $servicePortFile,
    string $tunnelPidFile,
    string $tunnelProviderFile,
    string $dnsVerifiedFile,
    string $linkFile,
    string $shortFile,
    string $trackingFile
): array {
    $servicePid = read_pid($servicePidFile);
    $tunnelPid = read_pid($tunnelPidFile);
    $port = is_file($servicePortFile) ? (int) trim((string) file_get_contents($servicePortFile)) : 8080;
    if ($port < 1 || $port > 65535) {
        $port = 8080;
    }
    $serviceUrl = $servicePid > 0 ? 'http://127.0.0.1:' . $port : '';
    $tunnelUrl = ($tunnelPid > 0 && is_file($linkFile)) ? trim((string) file_get_contents($linkFile)) : '';
    $shortUrl = is_file($shortFile) ? trim((string) file_get_contents($shortFile)) : '';
    $provider = ($tunnelPid > 0 && is_file($tunnelProviderFile)) ? trim((string) file_get_contents($tunnelProviderFile)) : '';
    $dnsVerified = $tunnelPid > 0 && is_file($dnsVerifiedFile) && trim((string) file_get_contents($dnsVerifiedFile)) === '1';
    $tracking = is_file($trackingFile) && trim((string) file_get_contents($trackingFile)) === '1';

    return [
        'service_running' => $servicePid > 0,
        'service_pid' => $servicePid,
        'service_port' => $port,
        'service_url' => $serviceUrl,
        'tunnel_running' => $tunnelPid > 0,
        'tunnel_pid' => $tunnelPid,
        'tunnel_provider' => $provider,
        'dns_verified' => $dnsVerified,
        'tunnel_url' => $tunnelUrl,
        'short_url' => $shortUrl,
        'active_url' => $tunnelUrl !== '' ? $tunnelUrl : $serviceUrl,
        'tracking_enabled' => $tracking,
    ];
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    echo json_encode(get_state($servicePidFile, $servicePortFile, $tunnelPidFile, $tunnelProviderFile, $dnsVerifiedFile, $linkFile, $shortFile, $trackingFile));
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'method_not_allowed']);
    exit;
}

$raw = file_get_contents('php://input');
$body = $raw ? json_decode($raw, true) : [];
if (!is_array($body)) {
    $body = [];
}
$action = (string) ($_GET['action'] ?? $body['action'] ?? '');

if ($action === 'start_service') {
    $port = (int) ($body['port'] ?? (is_file($servicePortFile) ? file_get_contents($servicePortFile) : 8080));
    if ($port < 1 || $port > 65535) {
        http_response_code(400);
        echo json_encode(['error' => 'invalid_port', 'message' => 'Port must be between 1 and 65535.']);
        exit;
    }

    $existingPid = read_pid($servicePidFile);
    if ($existingPid <= 0) {
        ensure_landing_files($rootDir, $logDir, $publicDir);
        @file_put_contents($linkFile, '', LOCK_EX);
        @file_put_contents($shortFile, '', LOCK_EX);
        $pid = spawn_binary(PHP_BINARY, ['-S', '127.0.0.1:' . $port, '-t', $publicDir, $publicDir . '/router.php'], $rootDir);
        usleep(450000);
        if ($pid <= 0 || !is_pid_alive($pid)) {
            http_response_code(500);
            echo json_encode(['error' => 'failed_to_start_service', 'message' => 'Failed to start PHP service on port ' . $port]);
            exit;
        }
        file_put_contents($servicePidFile, (string) $pid, LOCK_EX);
        file_put_contents($servicePortFile, (string) $port, LOCK_EX);
    }

    echo json_encode(get_state($servicePidFile, $servicePortFile, $tunnelPidFile, $tunnelProviderFile, $dnsVerifiedFile, $linkFile, $shortFile, $trackingFile));
    exit;
}

if ($action === 'stop_service') {
    $tunnelPid = read_pid($tunnelPidFile);
    if ($tunnelPid > 0) {
        kill_pid($tunnelPid);
    }
    @unlink($tunnelPidFile);
    @unlink($tunnelProviderFile);
    @unlink($dnsVerifiedFile);

    $servicePid = read_pid($servicePidFile);
    if ($servicePid > 0) {
        kill_pid($servicePid);
    }
    @unlink($servicePidFile);
    @file_put_contents($linkFile, '', LOCK_EX);
    @file_put_contents($shortFile, '', LOCK_EX);

    echo json_encode(get_state($servicePidFile, $servicePortFile, $tunnelPidFile, $tunnelProviderFile, $dnsVerifiedFile, $linkFile, $shortFile, $trackingFile));
    exit;
}

if ($action === 'start_tunnel') {
    $servicePid = read_pid($servicePidFile);
    $port = is_file($servicePortFile) ? (int) trim((string) file_get_contents($servicePortFile)) : 8080;
    if ($port < 1 || $port > 65535) {
        $port = 8080;
    }

    if ($servicePid <= 0) {
        ensure_landing_files($rootDir, $logDir, $publicDir);
        $servicePid = spawn_binary(PHP_BINARY, ['-S', '127.0.0.1:' . $port, '-t', $publicDir, $publicDir . '/router.php'], $rootDir);
        usleep(450000);
        if ($servicePid <= 0 || !is_pid_alive($servicePid)) {
            http_response_code(500);
            echo json_encode(['error' => 'failed_to_start_service', 'message' => 'Failed to start local service on port ' . $port]);
            exit;
        }
        file_put_contents($servicePidFile, (string) $servicePid, LOCK_EX);
        file_put_contents($servicePortFile, (string) $port, LOCK_EX);
    }

    $existingTunnel = read_pid($tunnelPidFile);
    $note = '';

    if ($existingTunnel <= 0) {
        $requestedProvider = (string) ($body['provider'] ?? 'auto');
        $cfBin = find_executable('cloudflared', $rootDir);
        $sshBin = find_executable('ssh', $rootDir);
        $res = ['ok' => false, 'reason' => 'no_tunnel_provider'];

        if ($requestedProvider === 'cloudflared') {
            $res = $cfBin !== ''
                ? start_cloudflared_tunnel($cfBin, $port, $rootDir, $logDir)
                : ['ok' => false, 'reason' => 'cloudflared_not_installed'];
        } elseif ($requestedProvider === 'localhost_run') {
            $res = $sshBin !== ''
                ? start_ssh_tunnel($sshBin, $port, $rootDir, $logDir)
                : ['ok' => false, 'reason' => 'ssh_not_installed'];
        } else {
            if ($cfBin !== '') {
                $res = start_cloudflared_tunnel($cfBin, $port, $rootDir, $logDir);
            }
            if (!$res['ok'] && $sshBin !== '') {
                $prevReason = $res['reason'];
                $res = start_ssh_tunnel($sshBin, $port, $rootDir, $logDir);
                if ($res['ok']) {
                    $note = 'Cloudflare quick tunnel failed DNS check (' . $prevReason . '); switched automatically to localhost.run';
                }
            }
        }

        if (!$res['ok']) {
            $msgMap = [
                'trycloudflare_nxdomain' => 'trycloudflare.com returned NXDOMAIN on Cloudflare DNS. Try localhost.run (SSH) provider or Auto mode.',
                'cloudflared_not_installed' => 'cloudflared is not installed.',
                'ssh_not_installed' => 'OpenSSH client (ssh) is not installed.',
            ];
            http_response_code(502);
            echo json_encode([
                'error' => $res['reason'],
                'message' => $msgMap[$res['reason']] ?? ('Tunnel failed: ' . $res['reason']),
            ]);
            exit;
        }

        file_put_contents($tunnelPidFile, (string) $res['pid'], LOCK_EX);
        file_put_contents($tunnelProviderFile, (string) $res['provider'], LOCK_EX);
        file_put_contents($dnsVerifiedFile, '1', LOCK_EX);
        file_put_contents($linkFile, (string) $res['url'], LOCK_EX);
        @file_put_contents($shortFile, '', LOCK_EX);
    }

    $out = get_state($servicePidFile, $servicePortFile, $tunnelPidFile, $tunnelProviderFile, $dnsVerifiedFile, $linkFile, $shortFile, $trackingFile);
    if ($note !== '') {
        $out['note'] = $note;
    }
    echo json_encode($out);
    exit;
}

if ($action === 'stop_tunnel') {
    $tunnelPid = read_pid($tunnelPidFile);
    if ($tunnelPid > 0) {
        kill_pid($tunnelPid);
    }
    @unlink($tunnelPidFile);
    @unlink($tunnelProviderFile);
    @unlink($dnsVerifiedFile);
    @file_put_contents($linkFile, '', LOCK_EX);
    @file_put_contents($shortFile, '', LOCK_EX);

    echo json_encode(get_state($servicePidFile, $servicePortFile, $tunnelPidFile, $tunnelProviderFile, $dnsVerifiedFile, $linkFile, $shortFile, $trackingFile));
    exit;
}

if ($action === 'shorten') {
    $state = get_state($servicePidFile, $servicePortFile, $tunnelPidFile, $tunnelProviderFile, $dnsVerifiedFile, $linkFile, $shortFile, $trackingFile);
    $targetUrl = $state['active_url'];
    if ($targetUrl === '' || filter_var($targetUrl, FILTER_VALIDATE_URL) === false) {
        http_response_code(400);
        echo json_encode(['error' => 'no_active_url', 'message' => 'Start the service or tunnel first before shortening.']);
        exit;
    }

    $providers = [
        'https://is.gd/create.php?format=simple&url=' . rawurlencode($targetUrl),
        'https://v.gd/create.php?format=simple&url=' . rawurlencode($targetUrl),
        'https://tinyurl.com/api-create.php?url=' . rawurlencode($targetUrl),
    ];

    $cleanShort = '';
    if (function_exists('curl_init')) {
        foreach ($providers as $apiUrl) {
            $ch = curl_init($apiUrl);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 5,
                CURLOPT_USERAGENT => 'Geloc/1.0',
            ]);
            $resp = trim((string) curl_exec($ch));
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($httpCode >= 200 && $httpCode < 300 && stripos($resp, 'http') === 0 && filter_var($resp, FILTER_VALIDATE_URL) !== false) {
                $cleanShort = $resp;
                break;
            }
        }
    }

    $note = '';
    if ($cleanShort === '') {
        $mapFile = $logDir . '/.short_map.json';
        $map = is_file($mapFile) ? json_decode((string) file_get_contents($mapFile), true) : [];
        if (!is_array($map)) {
            $map = [];
        }
        $code = substr(bin2hex(random_bytes(4)), 0, 6);
        $map[$code] = $targetUrl;
        file_put_contents($mapFile, json_encode($map, JSON_PRETTY_PRINT), LOCK_EX);
        $cleanShort = rtrim($targetUrl, '/') . '/s/' . $code;
        $note = 'External shorteners blocked this domain; created local short link /s/' . $code;
    }

    file_put_contents($shortFile, $cleanShort, LOCK_EX);
    $out = get_state($servicePidFile, $servicePortFile, $tunnelPidFile, $tunnelProviderFile, $dnsVerifiedFile, $linkFile, $shortFile, $trackingFile);
    if ($note !== '') {
        $out['note'] = $note;
    }
    echo json_encode($out);
    exit;
}

if ($action === 'set_tracking') {
    $enabled = !empty($body['enabled']);
    file_put_contents($trackingFile, $enabled ? '1' : '0', LOCK_EX);
    echo json_encode(get_state($servicePidFile, $servicePortFile, $tunnelPidFile, $tunnelProviderFile, $dnsVerifiedFile, $linkFile, $shortFile, $trackingFile));
    exit;
}

http_response_code(400);
echo json_encode(['error' => 'unknown_action']);
