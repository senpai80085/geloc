<?php
declare(strict_types=1);

require __DIR__ . '/ip.php';

$linkFile = dirname(__DIR__) . '/logs/.forwarding_link';
$forwardingLink = is_file($linkFile) ? trim((string) file_get_contents($linkFile)) : '';

$target = '/index.html';
if ($forwardingLink !== '' && filter_var($forwardingLink, FILTER_VALIDATE_URL) !== false) {
    $target = rtrim($forwardingLink, '/') . '/index.html';
}

header('Location: ' . $target);
exit;
