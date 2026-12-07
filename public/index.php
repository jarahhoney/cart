<?php

declare(strict_types=1);

use App\Application\FixedClock;
use App\Application\SystemClock;
use App\Http\Kernel;
use App\Http\Response;
use App\Infrastructure\JsonCatalogLoader;

// Built-in server: let it serve existing static files (the cart page and its assets) itself.
$requestPath = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (PHP_SAPI === 'cli-server') {
    if ($requestPath === '/') {
        header('Content-Type: text/html; charset=utf-8');
        readfile(__DIR__ . '/index.html');

        return;
    }
    if ($requestPath !== '/index.php' && is_file(__DIR__ . $requestPath)) {
        return false;
    }
}

require __DIR__ . '/../vendor/autoload.php';

try {
    // APP_NOW (e.g. "2026-12-10 12:00", Moscow time) pins the clock so the demo data stays reproducible.
    $appNow = getenv('APP_NOW');
    $clock = is_string($appNow) && $appNow !== '' ? FixedClock::at($appNow) : new SystemClock();

    $kernel = new Kernel((new JsonCatalogLoader())->load(__DIR__ . '/../data/catalog.json'), $clock);
    $response = $kernel->handle(
        $_SERVER['REQUEST_METHOD'] ?? 'GET',
        $requestPath,
        (string) file_get_contents('php://input'),
    );
} catch (Throwable $e) {
    error_log((string) $e);
    $response = Response::internalError();
}

http_response_code($response->status);
header('Content-Type: application/json; charset=utf-8');
foreach ($response->headers as $name => $value) {
    header("$name: $value");
}
echo json_encode($response->body, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
