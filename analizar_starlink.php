<?php
/*
   Lee un PDF de Starlink y devuelve lo que trae, en JSON. No guarda nada:
   quien decide qué se guarda es compras.php.

   POST multipart:
     archivo  -> el PDF
     tipo     -> "desglose" (recibo de la cuenta Starlink) o "factura" (la del proveedor)
*/
require 'conexion.php';
require 'auth.php';
require_once 'starlink_lib.php';

header('Content-Type: application/json; charset=UTF-8');

function responderStarlink(array $datos, int $codigo = 200): void {
    http_response_code($codigo);
    echo json_encode($datos, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!function_exists('esAdmin') || !esAdmin()) {
    responderStarlink(['ok' => false, 'error' => 'Necesitas permisos de administrador.'], 403);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    responderStarlink(['ok' => false, 'error' => 'Método no permitido.'], 405);
}

$tipo = ($_POST['tipo'] ?? 'desglose') === 'factura' ? 'factura' : 'desglose';
$archivo = $_FILES['archivo'] ?? null;

if (!$archivo || (int)($archivo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$archivo['tmp_name'])) {
    responderStarlink(['ok' => false, 'error' => 'No llegó el archivo.'], 400);
}
$ext = strtolower(pathinfo((string)($archivo['name'] ?? ''), PATHINFO_EXTENSION));
if ($ext !== 'pdf') {
    responderStarlink(['ok' => false, 'error' => 'Tiene que ser un PDF.'], 400);
}
if ((int)($archivo['size'] ?? 0) > 25 * 1024 * 1024) {
    responderStarlink(['ok' => false, 'error' => 'El PDF pesa más de 25 MB.'], 400);
}

/* pdftotext necesita el archivo en disco con extensión .pdf. */
$temporal = tempnam(sys_get_temp_dir(), 'stl_') . '.pdf';
if (!@copy((string)$archivo['tmp_name'], $temporal)) {
    responderStarlink(['ok' => false, 'error' => 'No se pudo leer el archivo subido.'], 500);
}
$hash = sha1_file($temporal) ?: '';
$texto = textoPdfStarlink($temporal, $tipo === 'factura' ? '-layout' : '-table');
if ($texto === '') {
    $texto = textoPdfStarlink($temporal, $tipo === 'factura' ? '-table' : '-layout');
}
@unlink($temporal);

if ($texto === '') {
    responderStarlink([
        'ok' => false,
        'error' => 'No se pudo leer texto del PDF. Puede ser un escaneo, o falta pdftexto (pdftotext) en el servidor.',
    ], 422);
}

if ($tipo === 'factura') {
    $datos = parsearFacturaProveedor($texto, (string)($archivo['name'] ?? ''));
    $datos['ok'] = true;
    $datos['hash'] = $hash;
    responderStarlink($datos);
}

/* ---------- Desglose ---------- */
$desglose = parsearDesgloseStarlink($texto);
if (!$desglose['lineas']) {
    responderStarlink([
        'ok' => false,
        'error' => 'El PDF no trae la tabla de líneas de servicio. Revisa que sea el recibo de la cuenta Starlink y no la factura.',
    ], 422);
}

/* Los nombres salen del propio recibo; el maestro de sucursales no se usa
   porque hay antenas que son casas del dueño. */
$nombresConocidos = nombresConocidosStarlink($pdo);
$resuelto = resolverSucursalesStarlink($pdo, $desglose['lineas']);

/* Al desplegable se le suman los nombres de este PDF, por si hay que
   asignarle a mano una antena que vino sin nombre. */
foreach ($resuelto['lineas'] as $l) {
    $nombre = trim((string)($l['sucursal'] ?? ''));
    if ($nombre === '') continue;
    $repetido = false;
    foreach ($nombresConocidos as $ya) {
        if (normalizarSucursalStarlink($ya) === normalizarSucursalStarlink($nombre)) { $repetido = true; break; }
    }
    if (!$repetido) $nombresConocidos[] = $nombre;
}
usort($nombresConocidos, function ($a, $b) { return strcasecmp($a, $b); });

/* ¿Ya se importó este mismo PDF? */
asegurarTablasStarlink($pdo);
$yaEsta = null;
if ($hash !== '') {
    $st = $pdo->prepare("SELECT id, periodo, recibo_numero FROM starlink_cuentas WHERE hash_desglose = ? LIMIT 1");
    $st->execute([$hash]);
    $yaEsta = $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

responderStarlink([
    'ok' => true,
    'hash' => $hash,
    'recibo_numero' => $desglose['recibo_numero'],
    'cuenta' => $desglose['cuenta'],
    'fecha_recibo' => $desglose['fecha_recibo'],
    'periodo' => $desglose['periodo'],
    'total_pdf' => $desglose['total_pdf'],
    'total_lineas' => $desglose['total_lineas'],
    /* Los dos totales salen del mismo documento: si no calzan, el parseo falló. */
    'parseo_ok' => abs($desglose['total_pdf'] - $desglose['total_lineas']) < 1 || $desglose['total_pdf'] <= 0,
    'lineas' => $resuelto['lineas'],
    'sin_resolver' => $resuelto['sin_resolver'],
    'por_sucursal' => agruparPorSucursalStarlink($resuelto['lineas']),
    'sucursales' => $nombresConocidos,
    'ya_importado' => $yaEsta,
]);
