<?php
/*
   Exporta a Excel el detalle de compras de un mes, con una fila por artículo,
   siguiendo la planilla que se informa: Descripción / Precio / Área / Sucursal /
   Motivo / Usuario final, y el total del mes al pie.

   El mes se define por la FECHA DE LA ORDEN DE COMPRA e incluye solo las
   compras que ya tienen OC (con OC y recibidas).

   Uso: exportar_compras.php?mes=2026-05
*/
require 'conexion.php';
require 'auth.php';

function hx($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

$mes = trim((string)($_GET['mes'] ?? ''));
if (!preg_match('/^\d{4}-\d{2}$/', $mes)) {
    $mes = date('Y-m');
}
$anio = (int)substr($mes, 0, 4);
$numeroMes = (int)substr($mes, 5, 2);

$nombresMes = [
    1 => 'ENERO', 2 => 'FEBRERO', 3 => 'MARZO', 4 => 'ABRIL', 5 => 'MAYO', 6 => 'JUNIO',
    7 => 'JULIO', 8 => 'AGOSTO', 9 => 'SEPTIEMBRE', 10 => 'OCTUBRE', 11 => 'NOVIEMBRE', 12 => 'DICIEMBRE',
];
$nombreMes = $nombresMes[$numeroMes] ?? '';

try {
    $stmt = $pdo->prepare("
        SELECT i.cantidad, i.descripcion, i.precio, i.sucursal, i.motivo, i.usuario_final,
               c.numero_oc, c.fecha_oc, c.proveedor, c.estado
        FROM compras_items i
        INNER JOIN compras_ti c ON c.id = i.compra_id
        WHERE c.estado IN ('con_oc', 'recibida')
          AND c.fecha_oc IS NOT NULL
          AND YEAR(c.fecha_oc) = ?
          AND MONTH(c.fecha_oc) = ?
        ORDER BY i.sucursal ASC, c.fecha_oc ASC, i.compra_id ASC, i.orden ASC
    ");
    $stmt->execute([$anio, $numeroMes]);
    $filas = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    http_response_code(500);
    exit('No se pudo generar el informe: ' . hx($e->getMessage()));
}

$total = 0.0;
foreach ($filas as $f) { $total += (float)($f['precio'] ?? 0); }

/* Se entrega como HTML con cabeceras de Excel: es el mismo método que usa el
   resto del sistema para exportar, y Excel lo abre respetando el formato. */
$nombreArchivo = 'Detalle_compras_' . $mes . '.xls';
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
        table { border-collapse: collapse; font-family: Calibri, Arial, sans-serif; font-size: 11pt; }
        .titulo { background:#000000; color:#FFFFFF; font-size:16pt; font-weight:bold; text-align:center; height:34px; }
        th { background:#FFFFFF; color:#000000; font-weight:bold; text-align:center; border:1px solid #000000; height:26px; }
        td { border:1px solid #000000; vertical-align:middle; }
        .num { mso-number-format:"\#\,\#\#0"; text-align:right; }
        .centro { text-align:center; }
        .totrot { font-weight:bold; text-align:right; }
        .totval { font-weight:bold; mso-number-format:"\#\,\#\#0"; text-align:right; }
        .vacio { border:0; }
        .destacado { background:#FFF2CC; font-size:12pt; }
    </style>
</head>
<body>
<table>
    <tr><td class="titulo" colspan="5">DETALLE DE COMPRAS <?= hx($nombreMes . ' ' . $anio) ?></td></tr>
    <tr><td class="vacio" colspan="5"></td></tr>
    <tr>
        <th>Descripción artículo</th>
        <th>Precio</th>
        <th>Sucursal</th>
        <th>Motivo</th>
        <th>Usuario Final</th>
    </tr>
    <?php if (!$filas): ?>
        <tr><td colspan="5" class="centro">No hay compras con orden de compra en este mes.</td></tr>
    <?php else: ?>
        <?php foreach ($filas as $f): ?>
            <?php
                $cantidad = max(1, (int)($f['cantidad'] ?? 1));
                $descripcion = trim((string)($f['descripcion'] ?? ''));
            ?>
            <tr>
                <td><?= hx($cantidad . ' ' . $descripcion) ?></td>
                <td class="num"><?= $f['precio'] !== null ? (int)round((float)$f['precio']) : '' ?></td>
                <td><?= hx($f['sucursal']) ?></td>
                <td><?= hx($f['motivo']) ?></td>
                <td><?= hx($f['usuario_final']) ?></td>
            </tr>
        <?php endforeach; ?>
        <tr><td class="vacio" colspan="5"></td></tr>
        <?php $ivaMes = (int)round($total * 0.19); ?>
        <tr>
            <td class="totrot">TOTAL NETO $</td>
            <td class="totval"><?= (int)round($total) ?></td>
            <td class="vacio"></td><td class="vacio"></td><td class="vacio"></td>
        </tr>
        <tr>
            <td class="totrot">IVA 19% $</td>
            <td class="totval"><?= $ivaMes ?></td>
            <td class="vacio"></td><td class="vacio"></td><td class="vacio"></td>
        </tr>
        <tr>
            <td class="totrot destacado">TOTAL MES $</td>
            <td class="totval destacado"><?= (int)round($total) + $ivaMes ?></td>
            <td class="vacio"></td><td class="vacio"></td><td class="vacio"></td>
        </tr>
    <?php endif; ?>
</table>
</body>
</html>
