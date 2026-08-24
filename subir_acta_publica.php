<?php
require 'conexion.php';
require 'auth.php';

if (file_exists(__DIR__ . '/public_api_config.php')) {
    require __DIR__ . '/public_api_config.php';
}

function h($v): string {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

function api_config_ok(): bool {
    return defined('FIRMAS_PUBLIC_API_BASE') && defined('FIRMAS_PUBLIC_API_KEY') && FIRMAS_PUBLIC_API_BASE !== '' && FIRMAS_PUBLIC_API_KEY !== '';
}

function post_json_publico(string $endpoint, array $payload): array {
    $url = rtrim(FIRMAS_PUBLIC_API_BASE, '/') . '/' . ltrim($endpoint, '/');
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $json,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'X-API-Key: ' . FIRMAS_PUBLIC_API_KEY,
        ],
        CURLOPT_TIMEOUT => 20,
    ]);

    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($raw === false || $err !== '') {
        throw new RuntimeException('Error conectando con API publica: ' . $err);
    }

    $data = json_decode((string)$raw, true);
    if (!is_array($data)) {
        throw new RuntimeException('Respuesta publica invalida HTTP ' . $status . ': ' . substr((string)$raw, 0, 300));
    }
    if ($status >= 400 || empty($data['ok'])) {
        throw new RuntimeException($data['error'] ?? ('API publica respondio HTTP ' . $status));
    }

    return $data;
}

if (!api_config_ok()) {
    die('Falta configurar public_api_config.php.');
}

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
if ($id <= 0) {
    die('Falta id de acta.');
}

$stmt = $pdo->prepare("SELECT * FROM actas_entrega WHERE id = ? LIMIT 1");
$stmt->execute([$id]);
$acta = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$acta) {
    die('Acta no encontrada.');
}

$token = trim((string)($acta['token_public'] ?? ''));
if ($token === '') {
    $token = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $token);
    $pdo->prepare("UPDATE actas_entrega SET token_public = ?, token_hash = ? WHERE id = ?")->execute([$token, $tokenHash, $id]);
    $acta['token_public'] = $token;
}

$payload = [
    'folio' => $acta['folio'] ?? '',
    'token_public' => $acta['token_public'] ?? '',
    'usuario_nombre' => $acta['usuario_nombre'] ?? '',
    'usuario_correo' => $acta['usuario_correo'] ?? '',
    'usuario_celular' => $acta['usuario_celular'] ?? '',
    'sucursal' => $acta['sucursal'] ?? '',
    'tipo_equipo' => $acta['tipo_equipo'] ?? '',
    'modelo' => $acta['modelo'] ?? '',
    'numero_serie' => $acta['numero_serie'] ?? '',
    'accesorios' => $acta['accesorios'] ?? '',
    'entregado_por' => $acta['entregado_por'] ?? '',
    'fecha_entrega' => $acta['fecha_entrega'] ?? '',
    'observaciones' => $acta['observaciones'] ?? '',
];

$respuesta = post_json_publico('crear_acta.php', $payload);
$link = $respuesta['link'] ?? (rtrim(FIRMAS_PUBLIC_BASE_URL, '/') . '/firma.php?token=' . rawurlencode($token));

header('Content-Type: text/html; charset=UTF-8');
?>
<!doctype html>
<html lang="es">
<meta charset="UTF-8">
<title>Acta publicada</title>
<body style="font-family:Arial,Helvetica,sans-serif;padding:24px">
    <h2>Acta publicada correctamente</h2>
    <p>Folio: <b><?= h($acta['folio'] ?? '') ?></b></p>
    <p>Link publico:</p>
    <p><input value="<?= h($link) ?>" style="width:100%;max-width:760px;padding:10px" readonly></p>
    <p><a href="actas_entrega.php">Volver a actas</a></p>
</body>
</html>

