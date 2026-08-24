<?php
/*
   Entrega los PDF del anexo de Gestión de compras solo a quien tenga sesión.
   Las cotizaciones traen precios y proveedores, así que no se enlazan directo
   a la carpeta uploads/ (que además está bloqueada por su .htaccess).

   Uso: descargar_gestion_compra.php?cot=12                  (una cotización)
        descargar_gestion_compra.php?compra=5&tipo=oc        (la orden de compra)
        descargar_gestion_compra.php?compra=5&tipo=factura   (la factura)

   Mismas validaciones que descargar_compra.php, que no se toca.
*/
require 'conexion.php';
require 'auth.php';   // corta y redirige a login.php si no hay sesión
require_once 'gestion_compras_lib.php';

$cot    = (int)($_GET['cot'] ?? 0);
$compra = (int)($_GET['compra'] ?? 0);
$tipo   = trim((string)($_GET['tipo'] ?? ''));

/* Whitelist: la columna nunca se arma con lo que llega en la URL. */
$columnasPorTipo = ['oc' => 'archivo_oc', 'factura' => 'archivo_factura'];

if ($cot <= 0 && ($compra <= 0 || !isset($columnasPorTipo[$tipo]))) {
    http_response_code(400);
    exit('Solicitud no válida.');
}

try {
    if ($cot > 0) {
        $stmt = $pdo->prepare("
            SELECT c.archivo, c.proveedor, c.numero_cotizacion, g.producto
            FROM compras_gestion_cotizaciones c
            INNER JOIN compras_gestion g ON g.id = c.compra_id
            WHERE c.id = ?
            LIMIT 1
        ");
        $stmt->execute([$cot]);
    } else {
        /* De la OC y la factura se guarda solo el archivo, sin número. */
        $columna = $columnasPorTipo[$tipo];
        $stmt = $pdo->prepare("
            SELECT $columna AS archivo, proveedor, '' AS numero_cotizacion, producto
            FROM compras_gestion
            WHERE id = ?
            LIMIT 1
        ");
        $stmt->execute([$compra]);
    }
    $fila = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    http_response_code(500);
    exit('No se pudo leer el registro.');
}

if (!$fila) {
    http_response_code(404);
    exit($cot > 0 ? 'Esa cotización no existe.' : 'Esa compra no existe.');
}

$rutaRelativa = trim((string)($fila['archivo'] ?? ''));

/* La ruta sale de la base, pero igual se valida: tiene que estar dentro de la
   carpeta del módulo y no puede tener saltos de directorio. */
if ($rutaRelativa === ''
    || strpos($rutaRelativa, GC_DIR_ARCHIVOS . '/') !== 0
    || strpos($rutaRelativa, '..') !== false) {
    http_response_code(404);
    exit($cot > 0 ? 'Esta cotización no tiene archivo adjunto.' : 'Esta compra no tiene ese documento cargado.');
}

$rutaAbsoluta = __DIR__ . '/' . $rutaRelativa;
$baseCarpeta  = realpath(__DIR__ . '/' . GC_DIR_ARCHIVOS);
$rutaReal     = realpath($rutaAbsoluta);

if ($baseCarpeta === false || $rutaReal === false
    || strpos($rutaReal, $baseCarpeta) !== 0 || !is_file($rutaReal)) {
    http_response_code(404);
    exit('El archivo ya no está disponible.');
}

$ext = strtolower(pathinfo($rutaReal, PATHINFO_EXTENSION));
$tiposMime = [
    'pdf'  => 'application/pdf',
    'jpg'  => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png'  => 'image/png',
];
$mime = $tiposMime[$ext] ?? 'application/octet-stream';

/* Nombre con el que se ve al abrirlo: proveedor y producto, para que no queden
   veinte archivos llamados igual en la carpeta de descargas. */
$partes = [];
if (trim((string)$fila['proveedor']) !== '') $partes[] = (string)$fila['proveedor'];
if (trim((string)($fila['numero_cotizacion'] ?? '')) !== '') $partes[] = (string)$fila['numero_cotizacion'];
if (trim((string)($fila['producto'] ?? '')) !== '') $partes[] = (string)$fila['producto'];
$slug = nombreArchivoSeguroGc(implode('_', $partes));

$etiquetas = ['oc' => 'OC', 'factura' => 'Factura'];
$etiqueta = $cot > 0 ? 'Cotizacion' : ($etiquetas[$tipo] ?? 'Documento');
$nombreDescarga = $etiqueta . '_' . ($cot > 0 ? $cot : $compra) . '_' . $slug . '.' . $ext;

while (ob_get_level() > 0) { ob_end_clean(); }

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($rutaReal));
header('Content-Disposition: inline; filename="' . $nombreDescarga . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=0, must-revalidate');
readfile($rutaReal);
exit;
