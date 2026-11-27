<?php

declare(strict_types=1);

/**
 * Test bootstrap. Prefers Composer's autoloader; falls back to a minimal PSR-4
 * loader so pure-logic unit tests can run without a full `composer install`.
 */
$root = dirname(__DIR__);
$vendorAutoload = $root . '/vendor/autoload.php';
if (is_file($vendorAutoload)) {
    require $vendorAutoload;
} else {
    spl_autoload_register(static function (string $class) use ($root) {
        $prefix = 'AX\\ApiScheduling\\';
        if (strpos($class, $prefix) === 0) {
            $relative = substr($class, strlen($prefix));
            $file = $root . '/src/' . str_replace('\\', '/', $relative) . '.php';
            if (is_file($file)) {
                require $file;
            }
            return;
        }
        // Minimal stubs so pure-logic classes can load without hyperf/guzzle
        // (heavy dependencies are only installed via composer install).
        if (strpos($class, 'Psr\\Log\\') === 0 && !interface_exists($class, false)) {
            eval('namespace Psr\\Log; interface LoggerInterface {}');
            return;
        }
        if (strpos($class, 'Hyperf\\') === 0 && !class_exists($class, false) && !interface_exists($class, false)) {
            $short = substr($class, strrpos($class, '\\') + 1);
            eval('namespace ' . substr($class, 0, strrpos($class, '\\')) . '; class ' . $short . ' {}');
            return;
        }
    });
}
