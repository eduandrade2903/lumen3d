<?php

declare(strict_types=1);

define('LUMEN_ROOT', dirname(__DIR__));
define('LUMEN_DB_PATH', getenv('LUMEN_DB_PATH') ?: LUMEN_ROOT . '/database/estoque.sqlite');
define('LUMEN_SCHEMA_PATH', LUMEN_ROOT . '/schema.sql');

date_default_timezone_set('America/Sao_Paulo');

if (session_status() === PHP_SESSION_NONE && PHP_SAPI !== 'cli') {
    session_start();
}

// Autoloader PSR-4 nativo (PHP 8.x puro, sem dependência de Composer)
// Namespace Lumen\ -> diretório src/
spl_autoload_register(static function (string $class): void {
    $prefix = 'Lumen\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relativeClass = substr($class, strlen($prefix));
    $file = LUMEN_ROOT . '/src/' . str_replace('\\', '/', $relativeClass) . '.php';

    if (is_file($file)) {
        require_once $file;
    }
});

require_once LUMEN_ROOT . '/src/Core/helpers.php';

// Garante conexão válida e inicialização automática do schema.sql no primeiro acesso
Lumen\Core\Database::connection();
