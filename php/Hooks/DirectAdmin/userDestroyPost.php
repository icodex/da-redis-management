#!/usr/local/bin/php
<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

// Even a stale or manually configured root hook must not load plugin code as root.
$redis = function_exists('posix_getpwnam') ? posix_getpwnam('redis') : false;
if (!$redis || !function_exists('posix_geteuid') || posix_geteuid() === 0 || posix_geteuid() !== $redis['uid']) {
    fwrite(STDERR, "Redis cleanup must run as the redis service account with PHP POSIX enabled.\n");
    exit(1);
}
if ($argc !== 2 || !preg_match('/^[a-zA-Z0-9_][a-zA-Z0-9_-]{0,31}$/D', $argv[1])) {
    fwrite(STDERR, "Redis cleanup requires one valid DirectAdmin username.\n");
    exit(2);
}

try {
    require_once dirname(__DIR__, 2) . '/Controllers/RedisController.php';
    $controller = new \DirectAdmin\RedisManagement\Controllers\RedisController();
    if (!$controller->deleteAllUserInstances($argv[1])) {
        throw new \RuntimeException('One or more instances could not be removed.');
    }
} catch (\Throwable $error) {
    error_log('Redis user cleanup failed: ' . $error->getMessage());
    fwrite(STDERR, "Redis cleanup failed; check the plugin PHP error log.\n");
    exit(1);
}
exit(0);
