<?php

require_once dirname(__DIR__) . '/vendor/autoload.php';

if (class_exists(\DG\BypassFinals::class)) {
    \DG\BypassFinals::allowPaths(['*/lib/Plugin/Abstract.php']);
    \DG\BypassFinals::enable();
}

require_once dirname(__DIR__) . '/app/bootstrap.php';

spl_autoload_register(static function (string $class): void {
    $file = str_replace('_', DS, $class) . '.php';
    foreach ([BP . DS . 'lib', BP . DS . 'app' . DS . 'code' . DS . 'community'] as $dir) {
        $path = $dir . DS . $file;
        if (is_file($path)) {
            require_once $path;
            return;
        }
    }
});
