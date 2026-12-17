<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

$rootDir = dirname(__DIR__, 2);
$customDir = $rootDir . '/custom_pages';
$logDir = $rootDir . '/logs';
$publicDir = $rootDir . '/public';

if (!is_dir($customDir)) {
    mkdir($customDir, 0755, true);
}
if (!is_dir($logDir)) {
    mkdir($logDir, 0755, true);
}
if (!is_dir($publicDir)) {
    mkdir($publicDir, 0755, true);
}

function get_active_page_id(string $logDir): string
{
    $file = $logDir . '/.active_page';
    if (!is_file($file)) {
        return 'default';
    }
    $val = trim((string) file_get_contents($file));
    return $val !== '' ? $val : 'default';
}

function inject_telemetry_into_html(string $html, string $token): string
{
    if (stripos($html, 'name="geloc-token"') === false && stripos($html, "name='geloc-token'") === false) {
        $metaTag = '<meta name="geloc-token" content="' . htmlspecialchars($token, ENT_QUOTES, 'UTF-8') . '">';
        if (stripos($html, '</head>') !== false) {
            $html = (string) preg_replace('/<\/head>/i', "  " . $metaTag . "\n</head>", $html, 1);
        } else {
            $html = $metaTag . "\n" . $html;
        }
    } else {
        $html = str_replace('__GELOC_TOKEN__', $token, $html);
    }

    if (stripos($html, 'telemetry.js') === false) {
        $scriptTag = '<script src="./telemetry.js"></script>';
        if (stripos($html, '</body>') !== false) {
            $html = (string) preg_replace('/<\/body>/i', $scriptTag . "\n</body>", $html, 1);
        } else {
            $html .= "\n" . $scriptTag . "\n";
        }
    }

    return $html;
}

function sanitize_page_slug(string $rawName): string
{
    $base = pathinfo($rawName, PATHINFO_FILENAME);
    $slug = preg_replace('/[^a-zA-Z0-9_-]+/', '-', $base);
    $slug = trim((string) $slug, '-_');
    return $slug;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    $active = get_active_page_id($logDir);
    $pages = [
        [
            'id' => 'default',
            'name' => 'Location ChatGPT 4 (Built-in)',
            'filename' => 'index_chat.html',
            'builtin' => true,
            'active' => $active === 'default',
            'size' => is_file($rootDir . '/index_chat.html') ? (int) filesize($rootDir . '/index_chat.html') : 0,
        ],
    ];

    $files = glob($customDir . '/*.html') ?: [];
    sort($files);
    foreach ($files as $f) {
        $id = basename($f, '.html');
        $pages[] = [
            'id' => $id,
            'name' => $id,
            'filename' => basename($f),
            'builtin' => false,
            'active' => $active === $id,
            'size' => (int) filesize($f),
            'updated_at' => gmdate('c', (int) filemtime($f)),
        ];
    }

    echo json_encode(['active' => $active, 'pages' => $pages]);
    exit;
}

if ($method !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'method_not_allowed']);
    exit;
}

$action = (string) ($_GET['action'] ?? $_POST['action'] ?? '');
$jsonBody = null;
if ($action === '') {
    $raw = file_get_contents('php://input');
    $jsonBody = $raw ? json_decode($raw, true) : null;
    if (is_array($jsonBody)) {
        $action = (string) ($jsonBody['action'] ?? '');
    }
}

if ($action === 'upload') {
    $maxBytes = 2 * 1024 * 1024;
    $filename = '';
    $content = '';

    if (!empty($_FILES['page']) && is_array($_FILES['page'])) {
        $file = $_FILES['page'];
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            http_response_code(400);
            echo json_encode(['error' => 'upload_failed']);
            exit;
        }
        if (($file['size'] ?? 0) > $maxBytes) {
            http_response_code(413);
            echo json_encode(['error' => 'file_too_large']);
            exit;
        }
        $filename = (string) ($file['name'] ?? '');
        $content = (string) file_get_contents((string) $file['tmp_name']);
    } else {
        if (!is_array($jsonBody)) {
            $raw = file_get_contents('php://input');
            $jsonBody = $raw ? json_decode($raw, true) : null;
        }
        if (!is_array($jsonBody) || empty($jsonBody['filename']) || !isset($jsonBody['content'])) {
            http_response_code(400);
            echo json_encode(['error' => 'missing_file_or_content']);
            exit;
        }
        $filename = (string) $jsonBody['filename'];
        $content = (string) $jsonBody['content'];
        if (strlen($content) > $maxBytes) {
            http_response_code(413);
            echo json_encode(['error' => 'file_too_large']);
            exit;
        }
    }

    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    if (!in_array($ext, ['html', 'htm'], true)) {
        http_response_code(400);
        echo json_encode(['error' => 'only_html_allowed']);
        exit;
    }

    $slug = sanitize_page_slug($filename);
    if ($slug === '' || $slug === 'default') {
        http_response_code(400);
        echo json_encode(['error' => 'invalid_filename']);
        exit;
    }

    file_put_contents($customDir . '/' . $slug . '.html', $content, LOCK_EX);
    echo json_encode(['ok' => true, 'id' => $slug, 'filename' => $slug . '.html']);
    exit;
}

if ($action === 'activate') {
    if (!is_array($jsonBody)) {
        $raw = file_get_contents('php://input');
        $jsonBody = $raw ? json_decode($raw, true) : null;
    }
    $id = (string) ($_POST['id'] ?? $jsonBody['id'] ?? '');
    if ($id === 'default') {
        $src = $rootDir . '/index_chat.html';
    } else {
        $slug = sanitize_page_slug($id);
        $src = $customDir . '/' . $slug . '.html';
        $id = $slug;
    }

    if ($id === '' || !is_file($src)) {
        http_response_code(404);
        echo json_encode(['error' => 'page_not_found']);
        exit;
    }

    $tokenFile = $logDir . '/.webhook_token';
    $token = is_file($tokenFile) ? trim((string) file_get_contents($tokenFile)) : '';
    $html = (string) file_get_contents($src);
    $rendered = inject_telemetry_into_html($html, $token);

    file_put_contents($publicDir . '/index.html', $rendered, LOCK_EX);
    file_put_contents($logDir . '/.active_page', $id, LOCK_EX);

    echo json_encode(['ok' => true, 'active' => $id]);
    exit;
}

if ($action === 'delete') {
    if (!is_array($jsonBody)) {
        $raw = file_get_contents('php://input');
        $jsonBody = $raw ? json_decode($raw, true) : null;
    }
    $id = sanitize_page_slug((string) ($_POST['id'] ?? $jsonBody['id'] ?? ''));
    if ($id === '' || $id === 'default') {
        http_response_code(400);
        echo json_encode(['error' => 'cannot_delete_default']);
        exit;
    }

    $target = $customDir . '/' . $id . '.html';
    if (!is_file($target)) {
        http_response_code(404);
        echo json_encode(['error' => 'page_not_found']);
        exit;
    }

    @unlink($target);
    if (get_active_page_id($logDir) === $id) {
        $tokenFile = $logDir . '/.webhook_token';
        $token = is_file($tokenFile) ? trim((string) file_get_contents($tokenFile)) : '';
        $defaultHtml = (string) file_get_contents($rootDir . '/index_chat.html');
        file_put_contents($publicDir . '/index.html', inject_telemetry_into_html($defaultHtml, $token), LOCK_EX);
        file_put_contents($logDir . '/.active_page', 'default', LOCK_EX);
    }

    echo json_encode(['ok' => true]);
    exit;
}

http_response_code(400);
echo json_encode(['error' => 'unknown_action']);
