<?php
declare(strict_types=1);

$uriPath = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);

if (preg_match('#^/s/([a-zA-Z0-9_-]{3,32})$#', $uriPath, $m) === 1) {
    $code = $m[1];
    $mapFile = dirname(__DIR__) . '/logs/.short_map.json';
    if (is_file($mapFile)) {
        $map = json_decode((string) file_get_contents($mapFile), true);
        if (is_array($map) && isset($map[$code])) {
            require __DIR__ . '/index.php';
            return true;
        }
    }
    http_response_code(404);
    echo 'Short link not found';
    return true;
}

return false;
