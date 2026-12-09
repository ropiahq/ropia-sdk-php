<?php

/**
 * Loads the SDK without Composer, so the suite runs on a fresh checkout. An
 * installed autoloader is used when there is one.
 */

declare(strict_types=1);

$installed = dirname(__DIR__) . '/vendor/autoload.php';
if (is_file($installed)) {
    require $installed;

    return;
}
spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'Ropia\\')) {
        return;
    }
    $path = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen('Ropia\\'))) . '.php';
    if (is_file($path)) {
        require $path;
    }
});
