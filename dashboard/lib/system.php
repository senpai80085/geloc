<?php
declare(strict_types=1);

function get_fresh_system_path(): string
{
    $current = (string) getenv('PATH');
    if (PHP_OS_FAMILY !== 'Windows') {
        return $current;
    }
    $machine = trim((string) @shell_exec('powershell -NoProfile -Command "[Environment]::GetEnvironmentVariable(\'Path\',\'Machine\')" 2>NUL'));
    $user = trim((string) @shell_exec('powershell -NoProfile -Command "[Environment]::GetEnvironmentVariable(\'Path\',\'User\')" 2>NUL'));
    $parts = array_filter([$machine, $user, $current], static fn(string $p): bool => $p !== '');
    return implode(';', $parts);
}

function find_executable(string $cmd, string $rootDir, ?string $freshPath = null): string
{
    if ($cmd === 'cloudflared') {
        foreach ([$rootDir . '/cloudflared.exe', $rootDir . '/cloudflared'] as $local) {
            if (is_file($local)) {
                return $local;
            }
        }
    }

    $pathEnv = $freshPath ?? get_fresh_system_path();

    if (PHP_OS_FAMILY === 'Windows') {
        foreach (explode(';', $pathEnv) as $dir) {
            $dir = trim($dir, " \t\r\n\"");
            if ($dir === '') {
                continue;
            }
            foreach (['.exe', '.cmd', '.bat', ''] as $ext) {
                $candidate = $dir . DIRECTORY_SEPARATOR . $cmd . $ext;
                if (is_file($candidate)) {
                    return $candidate;
                }
            }
        }
        return '';
    }

    $out = @shell_exec('PATH=' . escapeshellarg($pathEnv) . ' command -v ' . escapeshellarg($cmd) . ' 2>/dev/null');
    return trim((string) $out);
}
