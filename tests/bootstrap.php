<?php
declare(strict_types=1);

// Standalone (CI): the package's own vendor directory. Inside a host project (packages/<bundle>):
// the project's vendor directory. DATA_HUB_PHP_ADAPTER_AUTOLOAD overrides both.
$candidates = [
    getenv('DATA_HUB_PHP_ADAPTER_AUTOLOAD') ?: null,
    dirname(__DIR__) . '/vendor/autoload.php',
    dirname(__DIR__, 3) . '/vendor/autoload.php',
];

foreach ($candidates as $autoload) {
    if (is_string($autoload) && is_file($autoload)) {
        require $autoload;
        break;
    }
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'Watza\\DataHubPhpAdapterBundle\\';
    if (str_starts_with($class, $prefix)) {
        $path = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($path)) {
            require $path;
        }
    }
});
