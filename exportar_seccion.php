<?php
/*
   Exporta a Excel el reparto de una sección creada desde la página: una fila
   por sucursal con lo que le corresponde, más el detalle de cada factura.

   Uso: exportar_seccion.php?seccion=<id>
        exportar_seccion.php?seccion=<id>&periodo=2026-08
*/
require 'conexion.php';
require 'auth.php';
require_once 'secciones_reparto_lib.php';

function hx($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

/* Fecha en formato chileno. */
function fechaSec($fecha): string {
    $f = trim((string)($fecha ?? ''));
    if ($f === '' || $f === '0000-00-00') return '';
    $d = DateTime::createFromFormat('Y-m-d', substr($f, 0, 10));
    return $d ? $d->format('d-m-Y') : $f;
}

$seccionId = (int)($_GET['seccion'] ?? 0);
$periodo   = trim((string)($_GET['periodo'] ?? ''));

try {
    asegurarTablasSecciones($pdo);
    $seccion = seccionRepartoPorId($pdo, $seccionId);
    if (!$seccion) {
        http_response_code(404);
        exit('No se encontró la sección.');
    }
    $facturas = facturasSeccion($pdo, $seccionId, $periodo);
    $resumen = resumenSeccion($facturas);
} catch (Throwable $e) {
    http_response_code(500);
    exit('No se pudo generar el informe: ' . hx($e->getMessage()));
}

$etiqueta = preg_match('/^\d{4}-\d{2}$/', $periodo) ? $periodo : 'todos';
$nombreArchivo = preg_replace('/[^A-Za-z0-9_\-]+/', '_', $seccion['titulo']) . '_' . $etiqueta . '.xls';

header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $nombreArchivo . '"');
header('Pragma: no-cache');
header('Expires: 0');

echo "\xEF\xBB\xBF"; // BOM para que Excel respete los acentos
?>
<html xmlns:x="urn:schemas-microsoft-com:office:excel">
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=UTF-8">
    <style>
        /* Una sola clase por celda: Excel no aplica bien dos y se pierde el
           formato de número. */
        table { border-collapse: collapse; font-family: Calibri, Arial, sans-serif; font-size: 11pt; }
        .titulo  { background:#DDEBF7; color:#1F4E79; font-size:12pt; font-weight:bold; text-align:center; height:28px; border:1px solid #5B9BD5; }
        .subtit  { background:#F2F2F2; color:#1F4E79; font-weight:bold; border:1px solid #9DC3E6; }
        th       { background:#DDEBF7; color:#1F4E79; font-weight:bold; text-align:center; border:1px solid #5B9BD5; height:24px; }
        td       { border:1px solid #9DC3E6; color:#1F4E79; vertical-align:middle; }
        .nom     { border:1px solid #9DC3E6; color:#1F4E79; }
        .fc      { border:1px solid #9DC3E6; color:#1F4E79; text-align:center; mso-number-format:"\@"; }
        .valor   { border:1px solid #9DC3E6; color:#1F4E79; text-align:right; mso-number-format:"\#\,\#\#0"; }
        .totrot  { background:#DDEBF7; color:#1F4E79; font-weight:bold; text-align:center; border:1px solid #5B9BD5; }
        .totmed  { background:#DDEBF7; border:1px solid #5B9BD5; }
        .totval  { background:#DDEBF7; color:#1F4E79; font-weight:bold; text-align:right; border:1px solid #5B9BD5; mso-number-format:"\$\ \#\,\#\#0"; }
        .avisorot{ background:#FFC7CE; color:#9C0006; font-weight:bold; border:1px solid #9C0006; }
        .avisoval{ background:#FFC7CE; color:#9C0006; font-weight:bold; text-align:right; border:1px solid #9C0006; mso-number-format:"\#\,\#\#0"; }
        .vacio   { border:0; }
        .nota    { border:0; color:#595959; font-size:9pt; font-style:italic; }
    </style>
</head>
<body>
<table>
    <tr><td class="titulo" colspan="5"><?= hx($seccion['titulo']) ?><?= preg_match('/^\d{4}-\d{2}$/', $periodo) ? ' · ' . hx($periodo) : '' ?></td></tr>
    <tr><td class="vacio" colspan="5"></td></tr>

    <!-- Lo que necesita contabilidad: el total por sucursal. -->
    <tr><td class="subtit" colspan="5">Total por sucursal</td></tr>
    <tr>
        <th>Sucursal</th>
        <th>Monto</th>
        <th class="vacio"></th>
        <th class="vacio"></th>
        <th class="vacio"></th>
    </tr>
    <?php foreach ($resumen['por_sucursal'] as $sucursal => $monto): ?>
        <tr>
            <td class="nom"><?= hx($sucursal) ?></td>
            <td class="valor"><?= (int)round((float)$monto) ?></td>
            <td class="vacio"></td><td class="vacio"></td><td class="vacio"></td>
        </tr>
    <?php endforeach; ?>
    <tr>
        <td class="totrot">Total</td>
        <td class="totval"><?= (int)round((float)$resumen['total']) ?></td>
        <td class="vacio"></td><td class="vacio"></td><td class="vacio"></td>
    </tr>
</table>

<p></p>

<!-- El detalle factura por factura, para poder amarrar cada peso al documento. -->
<table>
    <tr><td class="subtit" colspan="5">Detalle por factura</td></tr>
    <tr>
        <th>Mes</th>
        <th>Proveedor</th>
        <th>N° Factura</th>
        <th>Fecha</th>
        <th>Total factura</th>
    </tr>
    <?php if (!$facturas): ?>
        <tr><td class="nom" colspan="5">Sin facturas cargadas.</td></tr>
    <?php endif; ?>
    <?php foreach ($facturas as $f): ?>
        <tr>
            <td class="fc"><?= hx($f['periodo']) ?></td>
            <td class="nom"><?= hx($f['proveedor']) ?></td>
            <td class="fc"><?= hx($f['factura_numero']) ?></td>
            <td class="fc"><?= hx(fechaSec($f['factura_fecha'] ?? '')) ?></td>
            <td class="valor"><?= (int)round((float)$f['monto_total']) ?></td>
        </tr>
        <?php foreach ($f['detalle'] as $d): ?>
            <tr>
                <td class="vacio"></td>
                <td class="nom" colspan="3"><?= hx($d['sucursal']) ?></td>
                <td class="valor"><?= (int)round((float)$d['monto']) ?></td>
            </tr>
        <?php endforeach; ?>
        <tr>
            <td class="totmed"></td>
            <td class="totrot" colspan="3">Repartido de esta factura</td>
            <td class="totval"><?= (int)round((float)$f['repartido']) ?></td>
        </tr>
        <?php $dif = round((float)$f['monto_total'] - (float)$f['repartido']); ?>
        <?php if (abs($dif) > SECREP_TOLERANCIA): ?>
            <tr>
                <td class="avisorot" colspan="4">NO CUADRA con el total de la factura — revisar</td>
                <td class="avisoval"><?= (int)$dif ?></td>
            </tr>
        <?php endif; ?>
        <?php if (trim((string)($f['observacion'] ?? '')) !== ''): ?>
            <tr><td class="nota" colspan="5"><?= hx($f['observacion']) ?></td></tr>
        <?php endif; ?>
        <tr><td class="vacio" colspan="5"></td></tr>
    <?php endforeach; ?>
    <tr><td class="nota" colspan="5">Los montos por sucursal se escriben a mano desde el documento del proveedor: el sistema no los calcula, solo comprueba que sumen el total de la factura.</td></tr>
</table>
</body>
</html>
