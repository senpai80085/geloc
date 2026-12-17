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
$tunnelStateFile = $logDir . '/.tunnel_state.json';
$dnsVerifiedFile = $logDir . '/.dns_verified';
$linkFile = $logDir . '/.forwarding_link';
$shortFile = $logDir . '/.short_link';
$trackingFile = $logDir . '/.tracking_enabled';
$appLogFile = $logDir . '/app.log';

function app_log(string $appLogFile, string $level, string $msg): void
{
    $line = '[' . gmdate('H:i:s') . '] [' . $level . '] ' . $msg . PHP_EOL;
    @file_put_contents($appLogFile, $line, FILE_APPEND | LOCK_EX);
}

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

function quick_dns_check(string $url): bool
{
    $host = (string) parse_url($url, PHP_URL_HOST);
    if ($host === '') {
        return false;
    }
    $resolved = gethostbyname($host);
    if ($resolved !== $host && filter_var($resolved, FILTER_VALIDATE_IP) !== false) {
        return true;
    }
    $recs = @dns_get_record($host, DNS_A | DNS_AAAA);
    return is_array($recs) && count($recs) > 0;
}

function launch_ssh_process(string $sshBin, int $port, string $rootDir, string $logDir): int
{
    $outLog = $logDir . '/ssh_tunnel.log';
    $errLog = $logDir . '/ssh_tunnel.err.log';
    @unlink($outLog);
    @unlink($errLog);
    $nullHosts = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    return spawn_binary(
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
}

function launch_cf_process(string $cfBin, int $port, string $rootDir, string $logDir): int
{
    $cfLog = $logDir . '/cf.log';
    @unlink($cfLog);
    return spawn_binary(
        $cfBin,
        ['tunnel', '--protocol', 'http2', '--edge-ip-version', '4', '--url', '127.0.0.1:' . $port, '--logfile', $cfLog],
        $rootDir
    );
}

function advance_tunnel_state(
    string $rootDir,
    string $logDir,
    string $tunnelPidFile,
    string $tunnelProviderFile,
    string $tunnelStateFile,
    string $dnsVerifiedFile,
    string $linkFile,
    string $appLogFile
): array {
    if (!is_file($tunnelStateFile)) {
        return ['status' => 'idle', 'stage' => 'idle', 'error' => ''];
    }
    $st = json_decode((string) file_get_contents($tunnelStateFile), true);
    if (!is_array($st) || ($st['status'] ?? '') !== 'starting') {
        return is_array($st) ? $st : ['status' => 'idle', 'stage' => 'idle', 'error' => ''];
    }

    $stage = (string) ($st['stage'] ?? '');
    $pid = (int) ($st['pid'] ?? 0);
    $startedAt = (int) ($st['started_at'] ?? time());
    $mode = (string) ($st['mode'] ?? 'auto');
    $port = (int) ($st['port'] ?? 8080);

    if ($stage === 'starting_cf') {
        $cfLog = $logDir . '/cf.log';
        $url = '';
        if (is_file($cfLog)) {
            $txt = (string) file_get_contents($cfLog);
            if (preg_match('/https:\/\/[-0-9a-z]+\.trycloudflare\.com/i', $txt, $m) === 1) {
                $url = $m[0];
            }
        }
        if ($url !== '') {
            $st['stage'] = 'verifying_cf_dns';
            $st['candidate_url'] = $url;
            $st['dns_checks'] = 0;
            app_log($appLogFile, 'STEP', 'Cloudflare URL assigned (' . $url . '); verifying DNS...');
            file_put_contents($tunnelStateFile, json_encode($st), LOCK_EX);
            return $st;
        }
        if (!is_pid_alive($pid) || (time() - $startedAt) > 12) {
            kill_pid($pid);
            @unlink($tunnelPidFile);
            if ($mode === 'auto') {
                $sshBin = find_executable('ssh', $rootDir);
                if ($sshBin !== '') {
                    app_log($appLogFile, 'WARN', 'Cloudflare tunnel did not produce a URL in time; falling back to localhost.run (SSH)...');
                    $sshPid = launch_ssh_process($sshBin, $port, $rootDir, $logDir);
                    $st['stage'] = 'starting_ssh';
                    $st['pid'] = $sshPid;
                    $st['started_at'] = time();
                    file_put_contents($tunnelPidFile, (string) $sshPid, LOCK_EX);
                    file_put_contents($tunnelStateFile, json_encode($st), LOCK_EX);
                    return $st;
                }
            }
            $st = ['status' => 'error', 'stage' => 'error', 'error' => 'cloudflared_timeout'];
            app_log($appLogFile, 'ERROR', 'Cloudflare tunnel timed out.');
            file_put_contents($tunnelStateFile, json_encode($st), LOCK_EX);
            return $st;
        }
        return $st;
    }

    if ($stage === 'verifying_cf_dns') {
        $url = (string) ($st['candidate_url'] ?? '');
        if (quick_dns_check($url)) {
            file_put_contents($tunnelPidFile, (string) $pid, LOCK_EX);
            file_put_contents($tunnelProviderFile, 'cloudflared', LOCK_EX);
            file_put_contents($dnsVerifiedFile, '1', LOCK_EX);
            file_put_contents($linkFile, $url, LOCK_EX);
            $st = ['status' => 'ready', 'stage' => 'ready', 'error' => ''];
            app_log($appLogFile, 'OK', 'Cloudflare tunnel ready & DNS verified: ' . $url);
            file_put_contents($tunnelStateFile, json_encode($st), LOCK_EX);
            return $st;
        }
        $checks = ((int) ($st['dns_checks'] ?? 0)) + 1;
        $st['dns_checks'] = $checks;
        if ($checks >= 4) {
            kill_pid($pid);
            @unlink($tunnelPidFile);
            app_log($appLogFile, 'WARN', 'trycloudflare.com returned NXDOMAIN on DNS check.');
            if ($mode === 'auto') {
                $sshBin = find_executable('ssh', $rootDir);
                if ($sshBin !== '') {
                    app_log($appLogFile, 'STEP', 'Switching automatically to localhost.run (SSH) tunnel...');
                    $sshPid = launch_ssh_process($sshBin, $port, $rootDir, $logDir);
                    $st = ['status' => 'starting', 'stage' => 'starting_ssh', 'pid' => $sshPid, 'started_at' => time(), 'mode' => $mode, 'port' => $port];
                    file_put_contents($tunnelPidFile, (string) $sshPid, LOCK_EX);
                    file_put_contents($tunnelStateFile, json_encode($st), LOCK_EX);
                    return $st;
                }
            }
            $st = ['status' => 'error', 'stage' => 'error', 'error' => 'trycloudflare_nxdomain'];
            app_log($appLogFile, 'ERROR', 'trycloudflare.com DNS returned NXDOMAIN. Use Auto or localhost.run (SSH).');
        }
        file_put_contents($tunnelStateFile, json_encode($st), LOCK_EX);
        return $st;
    }

    if ($stage === 'starting_ssh') {
        $outLog = $logDir . '/ssh_tunnel.log';
        $url = '';
        if (is_file($outLog)) {
            $txt = (string) file_get_contents($outLog);
            if (preg_match('/https:\/\/[a-z0-9.-]+\.lhr\.life/i', $txt, $m) === 1) {
                $url = $m[0];
            }
        }
        if ($url !== '') {
            file_put_contents($tunnelPidFile, (string) $pid, LOCK_EX);
            file_put_contents($tunnelProviderFile, 'localhost_run', LOCK_EX);
            file_put_contents($dnsVerifiedFile, '1', LOCK_EX);
            file_put_contents($linkFile, $url, LOCK_EX);
            $st = ['status' => 'ready', 'stage' => 'ready', 'error' => ''];
            app_log($appLogFile, 'OK', 'localhost.run (SSH) tunnel ready: ' . $url);
            file_put_contents($tunnelStateFile, json_encode($st), LOCK_EX);
            return $st;
        }
        if (!is_pid_alive($pid) || (time() - $startedAt) > 15) {
            kill_pid($pid);
            @unlink($tunnelPidFile);
            $st = ['status' => 'error', 'stage' => 'error', 'error' => 'localhost_run_timeout'];
            app_log($appLogFile, 'ERROR', 'localhost.run SSH tunnel failed or timed out. Check logs/ssh_tunnel.err.log.');
            file_put_contents($tunnelStateFile, json_encode($st), LOCK_EX);
            return $st;
        }
        return $st;
    }

    return $st;
}

function get_state(
    string $servicePidFile,
    string $servicePortFile,
    string $tunnelPidFile,
    string $tunnelProviderFile,
    string $dnsVerifiedFile,
    string $linkFile,
    string $shortFile,
    string $trackingFile,
    array $tunnelState = ['status' => 'idle', 'stage' => 'idle', 'error' => '']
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

    $tunnelStatus = $tunnelUrl !== '' ? 'ready' : (string) ($tunnelState['status'] ?? 'idle');

    return [
        'service_running' => $servicePid > 0,
        'service_pid' => $servicePid,
        'service_port' => $port,
        'service_url' => $serviceUrl,
        'tunnel_running' => $tunnelPid > 0,
        'tunnel_status' => $tunnelStatus,
        'tunnel_stage' => (string) ($tunnelState['stage'] ?? 'idle'),
        'tunnel_error' => (string) ($tunnelState['error'] ?? ''),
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
    $tState = advance_tunnel_state($rootDir, $logDir, $tunnelPidFile, $tunnelProviderFile, $tunnelStateFile, $dnsVerifiedFile, $linkFile, $appLogFile);
    echo json_encode(get_state($servicePidFile, $servicePortFile, $tunnelPidFile, $tunnelProviderFile, $dnsVerifiedFile, $linkFile, $shortFile, $trackingFile, $tState));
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
        usleep(300000);
        if ($pid <= 0 || !is_pid_alive($pid)) {
            app_log($appLogFile, 'ERROR', 'Failed to start PHP service on port ' . $port);
            http_response_code(500);
            echo json_encode(['error' => 'failed_to_start_service', 'message' => 'Failed to start PHP service on port ' . $port]);
            exit;
        }
        file_put_contents($servicePidFile, (string) $pid, LOCK_EX);
        file_put_contents($servicePortFile, (string) $port, LOCK_EX);
        app_log($appLogFile, 'OK', 'Target PHP service started on http://127.0.0.1:' . $port);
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
    @unlink($tunnelStateFile);
    @unlink($dnsVerifiedFile);

    $servicePid = read_pid($servicePidFile);
    if ($servicePid > 0) {
        kill_pid($servicePid);
    }
    @unlink($servicePidFile);
    @file_put_contents($linkFile, '', LOCK_EX);
    @file_put_contents($shortFile, '', LOCK_EX);
    app_log($appLogFile, 'WARN', 'Target PHP service stopped.');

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
        usleep(300000);
        if ($servicePid <= 0 || !is_pid_alive($servicePid)) {
            app_log($appLogFile, 'ERROR', 'Failed to start local service on port ' . $port);
            http_response_code(500);
            echo json_encode(['error' => 'failed_to_start_service', 'message' => 'Failed to start local service on port ' . $port]);
            exit;
        }
        file_put_contents($servicePidFile, (string) $servicePid, LOCK_EX);
        file_put_contents($servicePortFile, (string) $port, LOCK_EX);
        app_log($appLogFile, 'OK', 'Auto-started target PHP service on http://127.0.0.1:' . $port);
    }

    $existingTunnel = read_pid($tunnelPidFile);
    $tState = ['status' => 'idle', 'stage' => 'idle', 'error' => ''];
    if ($existingTunnel <= 0) {
        $requestedProvider = (string) ($body['provider'] ?? 'auto');
        $cfBin = find_executable('cloudflared', $rootDir);
        $sshBin = find_executable('ssh', $rootDir);
        @file_put_contents($linkFile, '', LOCK_EX);
        @file_put_contents($shortFile, '', LOCK_EX);
        @unlink($tunnelProviderFile);
        @unlink($dnsVerifiedFile);

        if ($requestedProvider === 'localhost_run' || ($requestedProvider === 'auto' && $cfBin === '')) {
            if ($sshBin === '') {
                app_log($appLogFile, 'ERROR', 'OpenSSH client (ssh) is not installed.');
                http_response_code(502);
                echo json_encode(['error' => 'ssh_not_installed', 'message' => 'OpenSSH client (ssh) is not installed.']);
                exit;
            }
            $pid = launch_ssh_process($sshBin, $port, $rootDir, $logDir);
            $tState = ['status' => 'starting', 'stage' => 'starting_ssh', 'pid' => $pid, 'started_at' => time(), 'mode' => $requestedProvider, 'port' => $port];
            app_log($appLogFile, 'STEP', 'Starting localhost.run (SSH) tunnel...');
        } else {
            if ($cfBin === '') {
                app_log($appLogFile, 'ERROR', 'cloudflared is not installed.');
                http_response_code(502);
                echo json_encode(['error' => 'cloudflared_not_installed', 'message' => 'cloudflared is not installed.']);
                exit;
            }
            $pid = launch_cf_process($cfBin, $port, $rootDir, $logDir);
            $tState = ['status' => 'starting', 'stage' => 'starting_cf', 'pid' => $pid, 'started_at' => time(), 'mode' => $requestedProvider, 'port' => $port];
            app_log($appLogFile, 'STEP', 'Starting Cloudflare quick tunnel...');
        }

        file_put_contents($tunnelPidFile, (string) $pid, LOCK_EX);
        file_put_contents($tunnelStateFile, json_encode($tState), LOCK_EX);
    } else {
        $tState = advance_tunnel_state($rootDir, $logDir, $tunnelPidFile, $tunnelProviderFile, $tunnelStateFile, $dnsVerifiedFile, $linkFile, $appLogFile);
    }

    echo json_encode(get_state($servicePidFile, $servicePortFile, $tunnelPidFile, $tunnelProviderFile, $dnsVerifiedFile, $linkFile, $shortFile, $trackingFile, $tState));
    exit;
}

if ($action === 'stop_tunnel') {
    $tunnelPid = read_pid($tunnelPidFile);
    if ($tunnelPid > 0) {
        kill_pid($tunnelPid);
    }
    @unlink($tunnelPidFile);
    @unlink($tunnelProviderFile);
    @unlink($tunnelStateFile);
    @unlink($dnsVerifiedFile);
    @file_put_contents($linkFile, '', LOCK_EX);
    @file_put_contents($shortFile, '', LOCK_EX);
    app_log($appLogFile, 'WARN', 'Tunnel stopped.');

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
                CURLOPT_TIMEOUT => 4,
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
        app_log($appLogFile, 'WARN', $note);
    } else {
        app_log($appLogFile, 'OK', 'Shortened URL: ' . $cleanShort);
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
    app_log($appLogFile, $enabled ? 'OK' : 'WARN', $enabled ? 'Telemetry tracking started.' : 'Telemetry tracking paused.');
    echo json_encode(get_state($servicePidFile, $servicePortFile, $tunnelPidFile, $tunnelProviderFile, $dnsVerifiedFile, $linkFile, $shortFile, $trackingFile));
    exit;
}

http_response_code(400);
echo json_encode(['error' => 'unknown_action']);
