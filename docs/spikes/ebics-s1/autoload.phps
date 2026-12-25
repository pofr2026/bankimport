<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

// Minimal PSR-4 autoloader (no composer): library src + test helpers.
spl_autoload_register(static function (string $class): void {
    $map = [
        'EbicsApi\\Ebics\\Tests\\' => __DIR__ . '/../lib/tests/',
        'EbicsApi\\Ebics\\' => __DIR__ . '/../lib/src/',
        'Spike\\' => __DIR__ . '/src/',
    ];
    foreach ($map as $prefix => $dir) {
        if (str_starts_with($class, $prefix)) {
            $file = $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require $file;
            }
            return;
        }
    }
});
