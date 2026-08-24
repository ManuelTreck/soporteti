<?php
require 'conexion.php';
require 'auth.php';

if (file_exists(__DIR__ . '/public_api_config.php')) {
    require __DIR__ . '/public_api_config.php';
}

function h($v): string {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

function volverActas(array $params): void {
    header('Location: actas_entrega.php?' . http_build_query($params));
    exit;
}

if (
    !defined('FIRMAS_PUBLIC_API_BASE')
    || !defined('FIRMAS_PUBLIC_API_KEY')
    || trim((string)FIRMAS_PUBLIC_API_BASE) === ''
    || trim((string)FIRMAS_PUBLIC_API_KEY) === ''
    || trim((string)FIRMAS_PUBLIC_API_KEY) === 'CAMBIAR_POR_LA_MISMA_CLAVE_DEL_HOSTING'
) {
    volverActas(['sync_error' => 'Falta configurar public_api_config.php.']);
}

$url = rtrim(FIRMAS_PUBLIC_API_BASE, '/') . '/listar_firmadas.php';
$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => ['X-API-Key: ' . FIRMAS_PUBLIC_API_KEY],
    CURLOPT_TIMEOUT => 20,
]);

$raw = curl_exec($ch);
$err = curl_error($ch);
$status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($raw === false || $err !== '') {
    volverActas(['sync_error' => 'Error conectando con API publica: ' . $err]);
}

$data = json_decode((string)$raw, true);
if (!is_array($data) || $status >= 400 || empty($data['ok'])) {
    volverActas(['sync_error' => 'Respuesta publica invalida. HTTP ' . $status]);
}

$actualizadas = 0;
$omitidas = 0;
$recibidas = 0;

foreach (($data['actas'] ?? []) as $firma) {
    $recibidas++;
    $folio = trim((string)($firma['folio'] ?? ''));
    if ($folio === '') {
        $omitidas++;
        continue;
    }

    $stmt = $pdo->prepare("
        UPDATE actas_entrega
        SET estado = 'firmada',
            codigo_validacion = ?,
            firmado_en = ?,
            ip_firma = ?,
            navegador_firma = ?,
            hash_documento = ?,
            usuario_correo = COALESCE(NULLIF(?, ''), usuario_correo)
        WHERE folio = ? AND LOWER(TRIM(COALESCE(estado,''))) <> 'firmada'
    ");
    $stmt->execute([
        $firma['codigo_validacion'] ?? '',
        $firma['firmado_en'] ?? null,
        $firma['ip_firma'] ?? '',
        $firma['navegador_firma'] ?? '',
        $firma['hash_documento'] ?? '',
        $firma['usuario_correo'] ?? '',
        $folio,
    ]);

    $actualizadas += $stmt->rowCount();
}

volverActas([
    'sync_ok' => 1,
    'sync_actualizadas' => $actualizadas,
    'sync_recibidas' => $recibidas,
    'sync_omitidas' => $omitidas,
]);
