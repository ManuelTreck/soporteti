<?php
require_once __DIR__ . '/_api.php';

api_auth();

$desde = trim((string)($_GET['desde'] ?? ''));
$params = [];
$where = "estado = 'firmada'";

if ($desde !== '') {
    $where .= " AND firmado_en >= ?";
    $params[] = $desde;
}

$stmt = $pdo->prepare("
    SELECT
        folio, estado, codigo_validacion, firmado_en, ip_firma,
        navegador_firma, hash_documento, usuario_correo
    FROM actas_publicas
    WHERE $where
    ORDER BY firmado_en ASC
    LIMIT 500
");
$stmt->execute($params);

api_json(['ok' => true, 'actas' => $stmt->fetchAll()]);

