<?php
require_once __DIR__ . '/_api.php';

api_auth();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    api_json(['ok' => false, 'error' => 'Metodo no permitido'], 405);
}

$data = api_body();
$token = api_str($data, 'token_public', 160);
$folio = api_str($data, 'folio', 80);
$nombre = api_str($data, 'usuario_nombre', 150);

if ($token === '' || $folio === '' || $nombre === '') {
    api_json(['ok' => false, 'error' => 'Faltan token_public, folio o usuario_nombre'], 422);
}

$tokenHash = hash('sha256', $token);

$stmt = $pdo->prepare("
    INSERT INTO actas_publicas (
        folio, token_hash, usuario_nombre, usuario_correo, usuario_celular,
        sucursal, tipo_equipo, modelo, numero_serie, accesorios, entregado_por,
        fecha_entrega, observaciones, estado
    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pendiente')
    ON DUPLICATE KEY UPDATE
        token_hash = VALUES(token_hash),
        usuario_nombre = VALUES(usuario_nombre),
        usuario_correo = VALUES(usuario_correo),
        usuario_celular = VALUES(usuario_celular),
        sucursal = VALUES(sucursal),
        tipo_equipo = VALUES(tipo_equipo),
        modelo = VALUES(modelo),
        numero_serie = VALUES(numero_serie),
        accesorios = VALUES(accesorios),
        entregado_por = VALUES(entregado_por),
        fecha_entrega = VALUES(fecha_entrega),
        observaciones = VALUES(observaciones),
        estado = CASE WHEN estado = 'firmada' THEN estado ELSE 'pendiente' END
");

$stmt->execute([
    $folio,
    $tokenHash,
    $nombre,
    api_str($data, 'usuario_correo', 180),
    api_str($data, 'usuario_celular', 50),
    api_str($data, 'sucursal', 150),
    api_str($data, 'tipo_equipo', 50),
    api_str($data, 'modelo', 180),
    api_str($data, 'numero_serie', 120),
    trim((string)($data['accesorios'] ?? '')),
    api_str($data, 'entregado_por', 150),
    api_str($data, 'fecha_entrega', 10) ?: null,
    trim((string)($data['observaciones'] ?? '')),
]);

$base = rtrim(defined('FIRMAS_PUBLIC_BASE_URL') ? FIRMAS_PUBLIC_BASE_URL : '', '/');
api_json([
    'ok' => true,
    'folio' => $folio,
    'link' => $base . '/firma.php?token=' . rawurlencode($token),
]);

