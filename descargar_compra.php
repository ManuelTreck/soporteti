<?php
/*
   Entrega los adjuntos de Control de compras solo a usuarios con sesión.
   Las cotizaciones llevan precios y proveedores, por eso no se enlazan
   directo a la carpeta uploads/ como hace el resto del sistema.

   Uso: descargar_compra.php?id=12&tipo=cotizacion
        tipo: cotizacion | oc | starlink_desglose | starlink_factura
              licencias_usuarios | licencias_productos
*/
require 'conexion.php';
require 'auth.php';   // corta y redirige a login.php si no hay sesión

$id   = (int)($_GET['id'] ?? 0);
$tipo = trim((string)($_GET['tipo'] ?? ''));

$tiposValidos = ['cotizacion', 'oc', 'starlink_desglose', 'starlink_factura', 'licencias_usuarios', 'licencias_productos', 'reparto'];
if ($id <= 0 || !in_array($tipo, $tiposValidos, true)) {
    http_response_code(400);
    exit('Solicitud no válida.');
}

/* Los adjuntos de Starlink y de licencias viven en sus propias tablas, pero
   en la misma carpeta y con las mismas validaciones. */
$esStarlink = strpos($tipo, 'starlink_') === 0;
$esLicencias = strpos($tipo, 'licencias_') === 0;
$esReparto = $tipo === 'reparto';
if ($esReparto) {
    /* Facturas de las secciones creadas desde la página. */
    $consulta = "SELECT f.archivo, CONCAT(s.titulo, '_', COALESCE(f.periodo, '')) AS detalle
                 FROM secciones_reparto_facturas f
                 INNER JOIN secciones_reparto s ON s.id = f.seccion_id
                 WHERE f.id = ? LIMIT 1";
} elseif ($esStarlink) {
    $columna = $tipo === 'starlink_factura' ? 'archivo_factura' : 'archivo_desglose';
    $consulta = "SELECT $columna AS archivo, CONCAT('Starlink_', COALESCE(periodo, '')) AS detalle
                 FROM starlink_cuentas WHERE id = ? LIMIT 1";
} elseif ($esLicencias) {
    $columna = $tipo === 'licencias_productos' ? 'archivo_productos' : 'archivo_csv';
    $consulta = "SELECT $columna AS archivo, CONCAT('Licencias_', COALESCE(periodo, '')) AS detalle
                 FROM licencias_ms_periodos WHERE id = ? LIMIT 1";
} else {
    $columna = $tipo === 'oc' ? 'archivo_oc' : 'archivo_cotizacion';
    $consulta = "SELECT $columna AS archivo, detalle FROM compras_ti WHERE id = ? LIMIT 1";
}

try {
    $stmt = $pdo->prepare($consulta);
    $stmt->execute([$id]);
    $fila = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    http_response_code(500);
    exit('No se pudo leer el registro.');
}

if (!$fila) {
    http_response_code(404);
    exit(($esStarlink || $esLicencias || $esReparto) ? 'El registro no existe.' : 'La compra no existe.');
}

$rutaRelativa = trim((string)($fila['archivo'] ?? ''));

// La ruta viene de la BD, pero igual se valida: debe estar dentro de uploads/compras.
if ($rutaRelativa === '' || strpos($rutaRelativa, 'uploads/compras/') !== 0 || strpos($rutaRelativa, '..') !== false) {
    http_response_code(404);
    exit(($esStarlink || $esLicencias || $esReparto) ? 'Este registro no tiene el documento solicitado.' : 'Esta compra no tiene el documento solicitado.');
}

$rutaAbsoluta = __DIR__ . '/' . $rutaRelativa;
$baseCarpeta  = realpath(__DIR__ . '/uploads/compras');
$rutaReal     = realpath($rutaAbsoluta);

if ($baseCarpeta === false || $rutaReal === false || strpos($rutaReal, $baseCarpeta) !== 0 || !is_file($rutaReal)) {
    http_response_code(404);
    exit('El archivo ya no está disponible.');
}

$ext = strtolower(pathinfo($rutaReal, PATHINFO_EXTENSION));
$tiposMime = [
    'pdf'  => 'application/pdf',
    'jpg'  => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png'  => 'image/png',
    'csv'  => 'text/csv',
    'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'xlsm' => 'application/vnd.ms-excel.sheet.macroEnabled.12',
];
$mime = $tiposMime[$ext] ?? 'application/octet-stream';

$etiquetas = [
    'oc' => 'OC',
    'cotizacion' => 'Cotizacion',
    'starlink_desglose' => 'Starlink_desglose',
    'starlink_factura' => 'Starlink_factura',
    'licencias_usuarios' => 'Licencias_usuarios',
    'licencias_productos' => 'Licencias_productos',
    'reparto' => 'Factura',
];
$etiqueta = $etiquetas[$tipo] ?? 'Documento';
$slug = preg_replace('/[^A-Za-z0-9_\-]+/', '_', (string)($fila['detalle'] ?? 'compra'));
$slug = trim((string)$slug, '_-');
if ($slug === '') $slug = 'compra';
$nombreDescarga = $etiqueta . '_' . $id . '_' . substr($slug, 0, 40) . '.' . $ext;

while (ob_get_level() > 0) { ob_end_clean(); }

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($rutaReal));
header('Content-Disposition: inline; filename="' . $nombreDescarga . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=0, must-revalidate');
readfile($rutaReal);
exit;
