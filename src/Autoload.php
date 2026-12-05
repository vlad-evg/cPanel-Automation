<?php

declare(strict_types=1);

/**
 * Class loader of the plugin core: SslPlugin\Foo\Bar lives in src/Foo/Bar.php. No Composer at run time, so the
 * plugin has nothing to install besides its own files.
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'SslPlugin\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});
