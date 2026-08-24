<?php
require_once __DIR__ . '/../conexion_publica.php';

function api_json(array $payload, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function api_body(): array {
    $raw = file_get_contents('php://input');
    $data = json_decode((string)$raw, true);
    if (!is_array($data)) {
        api_json(['ok' => false, 'error' => 'JSON invalido'], 400);
    }
    return $data;
}

function api_auth(): void {
    $header = $_SERVER['HTTP_X_API_KEY'] ?? '';
    $configured = defined('FIRMAS_API_KEY') ? FIRMAS_API_KEY : '';
    if ($configured === '' || !hash_equals((string)$configured, (string)$header)) {
        api_json(['ok' => false, 'error' => 'No autorizado'], 401);
    }
}

function api_str(array $data, string $key, int $max = 255): string {
    return mb_substr(trim((string)($data[$key] ?? '')), 0, $max, 'UTF-8');
}

