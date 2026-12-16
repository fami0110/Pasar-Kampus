<?php
declare(strict_types=1);

// Define project basepath
define('BASE_PATH', __DIR__);

// Autoload composer library
$autoloadPath = BASE_PATH . '/vendor/autoload.php';
if (is_file($autoloadPath)) {
    require_once $autoloadPath;
}

// Load ENV
if (class_exists('Dotenv\\Dotenv')) {
    $dotenv = Dotenv\Dotenv::createImmutable(BASE_PATH);
    $dotenv->safeLoad();
}

// Define BASEURL
$appUrl = $_ENV['APP_URL'] ?? getenv('APP_URL');
if ($appUrl === false || $appUrl === null) {
    $appUrl = '';
}
define('BASEURL', (string) $appUrl);

// Debug switches (APP_DEBUG: PHP errors + d/dd/v/vd, DB_DEBUG: SQL logging + PDO detail)
define('APP_DEBUG', filter_var($_ENV['APP_DEBUG'] ?? getenv('APP_DEBUG'), FILTER_VALIDATE_BOOLEAN));
define('DB_DEBUG', filter_var($_ENV['DB_DEBUG'] ?? getenv('DB_DEBUG'), FILTER_VALIDATE_BOOLEAN));

if (APP_DEBUG) {
    ini_set('display_errors', '1');
    ini_set('display_startup_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
    ini_set('display_startup_errors', '0');
    ini_set('log_errors', '1');
    error_reporting(E_ALL & ~E_DEPRECATED);
}

// Require Core Modules
require_once BASE_PATH . '/core/debug.php';
require_once BASE_PATH . '/core/utils.php';
require_once BASE_PATH . '/core/session.php';
require_once BASE_PATH . '/core/flash.php';
require_once BASE_PATH . '/core/database.php';
require_once BASE_PATH . '/core/storage.php';
require_once BASE_PATH . '/core/component.php';

// Start session
session_start();

// Routing Logic
$notFound = static function (): never {
    redirect('404', 404);
    exit;
};

$rawRoute = $_GET['url'] ?? '';
if (!is_string($rawRoute)) {
    $notFound();
}

$route = trim(rawurldecode($rawRoute), '/');
$segments = [];

if ($route !== '') {
    if (str_contains($route, "\\") || str_contains($route, "\0")) {
        $notFound();
    }

    $segments = explode('/', $route);
    $lastSegment = array_key_last($segments);
    foreach ($segments as $index => $segment) {
        if ($segment === '' || $segment === '.' || $segment === '..') {
            $notFound();
        }

        $isExplicitPhp = $index === $lastSegment
            && preg_match('/\\A[A-Za-z0-9_-]+\\.php\\z/', $segment) === 1;
        $isSafeSegment = preg_match('/\\A[A-Za-z0-9_-]+\\z/', $segment) === 1;

        if (!$isSafeSegment && !$isExplicitPhp) {
            $notFound();
        }
    }
}

$pagesPath = BASE_PATH . '/pages';
$realPagesPath = realpath($pagesPath);
if ($realPagesPath === false) {
    $notFound();
}

$candidates = [];
if ($route === '') {
    $candidates[] = $pagesPath . '/index.php';
} elseif (preg_match('/\\.php\\z/', $route) === 1) {
    $candidates[] = $pagesPath . '/' . $route;
} else {
    $candidates[] = $pagesPath . '/' . $route . '.php';
    $candidates[] = $pagesPath . '/' . $route . '/index.php';
}

$selectedPage = null;
$pagesPrefix = rtrim($realPagesPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
foreach ($candidates as $candidate) {
    if (!is_file($candidate)) {
        continue;
    }

    $realCandidate = realpath($candidate);
    if ($realCandidate !== false && str_starts_with($realCandidate, $pagesPrefix)) {
        $selectedPage = $realCandidate;
        break;
    }
}
if ($selectedPage === null) {
    $notFound();
}

// Buffer the page so components can still set response headers after output
// has been written (the user header emits the CSP this way).
ob_start();

require_once $selectedPage;
