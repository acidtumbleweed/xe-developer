<?php

/*
 * __NAME__'s front controller: every request that isn't a file in public/ comes here (on Apache, through .htaccess;
 * with PHP's own server, as its router: php -S 127.0.0.1:8000 -t public public/index.php).
 */

use Acidtumbleweed\Phpxe\Assembly\AssemblyLoader;
use Acidtumbleweed\Phpxe\Assembly\Pipeline\Import\PhpImporter;

// PHP's own server: files in public/ as they are.
if (PHP_SAPI === 'cli-server' && is_file(__DIR__ . parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH)) && !str_ends_with(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '.php'))
    return false;

require __DIR__ . '/../vendor/autoload.php';

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$pages = ['/' => 'index', '/about' => 'about'];
if (!isset($pages[$path]))
{
    http_response_code(404);
    echo 'Not found';
    exit;
}

session_start();
$_SESSION['visits'] = ($_SESSION['visits'] ?? 0) + 1;

(new AssemblyLoader(__DIR__ . '/../build', new PhpImporter()))
    ->Context($pages[$path])
    ->Set('php', PHP_VERSION)
    ->Set('visits', $_SESSION['visits'])
    ->Execute();
