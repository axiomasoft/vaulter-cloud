<?php

declare(strict_types=1);

use App\OfficeApi;
use App\Providers\AppServiceProvider;

require __DIR__.'/../vendor/autoload.php';
header('Content-Type: application/json');
header('Cache-Control: private, no-store');

try {
    $method = $_SERVER['REQUEST_METHOD'];
    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    $account = $_SERVER['REMOTE_USER'] ?? '';
    if ($method === 'GET' && $path === '/health') {
        [$status, $response] = [200, ['status' => 'ok', 'service' => 'vaulter-cloud']];
    } elseif ($account === '') {
        [$status, $response] = [401, ['error_code' => 'session_required']];
    } elseif ($method === 'POST' && strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
        [$status, $response] = [415, ['error_code' => 'json_required']];
    } else {
        $payload = $method === 'POST'
            ? json_decode(file_get_contents('php://input', false, null, 0, 65537), true, 16, JSON_THROW_ON_ERROR)
            : [];
        [$status, $response] = is_array($payload)
            ? (new OfficeApi(AppServiceProvider::connection()))->handle($method, $path, $account, $payload)
            : [400, ['error_code' => 'invalid_body']];
    }
} catch (JsonException) {
    [$status, $response] = [400, ['error_code' => 'invalid_json']];
} catch (Throwable) {
    [$status, $response] = [503, ['error_code' => 'service_unavailable']];
}

http_response_code($status);
echo json_encode($response, JSON_THROW_ON_ERROR);
