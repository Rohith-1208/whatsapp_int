<?php
declare(strict_types=1);

require_once __DIR__ . '/config/env.php';
require_once __DIR__ . '/services/WhatsAppService.php';
require_once __DIR__ . '/controllers/WhatsAppController.php';

// Load environment variables from .env if present
loadEnv(__DIR__ . '/.env');

// Security headers
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');

$startTime = microtime(true);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$requestUri = $_SERVER['REQUEST_URI'] ?? '/';
$path = parse_url($requestUri, PHP_URL_PATH) ?: '/';

// Strip subdirectory base path if hosted in a subfolder (e.g., sacasai.in/whatsapp-api/...)
$scriptDir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? ''));
if ($scriptDir !== '/' && $scriptDir !== '.' && str_starts_with($path, $scriptDir)) {
    $path = substr($path, strlen($scriptDir)) ?: '/';
}
$path = '/' . trim($path, '/');
if ($path !== '/') {
    $path = rtrim($path, '/');
}

$service = new WhatsAppService();
$controller = new WhatsAppController($service);

try {
    // Health check endpoint
    if ($method === 'GET' && $path === '/health') {
        http_response_code(200);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'status' => 'ok',
            'service' => 'sacasai-whatsapp-api',
            'runtime' => 'PHP ' . PHP_VERSION,
            'environment' => envValue('APP_ENV', 'development'),
            'timestamp' => gmdate('c'),
        ], JSON_UNESCAPED_SLASHES);
    } elseif ($method === 'GET' && $path === '/webhook/whatsapp') {
        // Meta Webhook verification
        $controller->verifyWebhook();
    } elseif ($method === 'POST' && $path === '/webhook/whatsapp') {
        // Incoming WhatsApp messages & delivery status updates
        $rawBody = file_get_contents('php://input') ?: '';
        $controller->handleWebhookEvent($rawBody);
    } elseif ($method === 'POST' && $path === '/api/whatsapp/send-message') {
        // Send WhatsApp message via Meta Cloud API
        $rawBody = file_get_contents('php://input') ?: '';
        $controller->sendMessage($rawBody);
    } else {
        http_response_code(404);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => "Route not found: {$method} {$path}"]);
    }
} catch (WhatsAppApiException $e) {
    error_log('[Error] ' . json_encode([
        'message' => $e->getMessage(),
        'statusCode' => $e->statusCode,
        'details' => $e->details,
    ]));

    http_response_code($e->statusCode);
    header('Content-Type: application/json; charset=utf-8');
    $isProd = envValue('APP_ENV', 'development') === 'production';
    $response = [
        'error' => ($e->statusCode >= 500 && $isProd) ? 'Internal server error.' : $e->getMessage(),
    ];
    if (!$isProd && $e->details !== null) {
        $response['details'] = $e->details;
    }
    echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    error_log('[Fatal] ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    $isProd = envValue('APP_ENV', 'development') === 'production';
    echo json_encode([
        'error' => $isProd ? 'Internal server error.' : $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} finally {
    $durationMs = (int) round((microtime(true) - $startTime) * 1000);
    $statusCode = http_response_code() ?: 200;
    error_log("[HTTP] {$method} {$path} -> {$statusCode} ({$durationMs}ms)");
}
