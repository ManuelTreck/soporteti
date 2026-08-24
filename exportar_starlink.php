<?php
/*
   Exporta a Excel el desglose Starlink de un mes: una fila por sucursal con
   el número de antenas y el gasto con IVA, y la fila de totales al pie.
   Es la misma planilla que antes se armaba a mano.

   Uso: exportar_starlink.php?cuenta=<id>
        exportar_starlink.php?periodo=2026-07   (todas las cuentas del mes)
*/
require 'conexion.php';
require 'auth.php';
require_once 'starlink_lib.php';

function hx($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

/* Fecha en formato chileno para la columna "Fecha FC". */
function fechaStl($fecha): string {
    $f = trim((string)($fecha ?? ''));
    if ($f === '' || $f === '0000-00-00') return '';
    $d = DateTime::createFromFormat('Y-m-d', substr($f, 0, 10));
    return $d ? $d->format('d-m-Y') : $f;
}

$cuentaId = (int)($_GET['cuenta'] ?? 0);
$periodo  = trim((string)($_GET['periodo'] ?? ''));

try {
    asegurarTablasStarlink($pdo);

    if ($cuentaId > 0) {
        $st = $pdo->prepare("SELECT * FROM starlink_cuentas WHERE id = ?");
        $st->execute([$cuentaId]);
    } elseif (preg_match('/^\d{4}-\d{2}$/', $periodo)) {
        $st = $pdo->prepare("SELECT * FROM starlink_cuentas WHERE periodo = ? ORDER BY fecha_recibo ASC, id ASC");
        $st->execute([$periodo]);
    } else {
        $st = $pdo->query("SELECT * FROM starlink_cuentas ORDER BY periodo DESC, id DESC LIMIT 1");
    }
    $cuentas = $st->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    http_response_code(500);
    exit('No se pudo generar el informe: ' . hx($e->getMessage()));
}

if (!$cuentas) {
    http_response_code(404);
    exit('No hay desglose Starlink para exportar.');
}

/* Cada cuenta con su desglose ya agrupado. */
$bloques = [];
foreach ($cuentas as $c) {
    $bloques[] = ['cuenta' => $c, 'grupos' => desgloseGuardadoStarlink($pdo, (int)$c['id'])];
}

$etiqueta = $cuentaId > 0
    ? trim((string)($cuentas[0]['periodo'] ?? ''))
    : (preg_match('/^\d{4}-\d{2}$/', $periodo) ? $periodo : trim((string)($cuentas[0]['periodo'] ?? '')));
if ($etiqueta === '') $etiqueta = date('Y-m');

header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
header('Content-Disposition: attachment; filename="Starlink_' . $etiqueta . '.xls"');
header('Pragma: no-cache');
header('Expires: 0');

echo "\xEF\xBB\xBF"; // BOM para que Excel respete los acentos
?>
<html xmlns:x="urn:schemas-microsoft-com:office:excel">
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=UTF-8">
    <style>
        /* Cada celda lleva UNA sola clase: Excel no aplica bien dos a la vez
           y el formato de número se pierde (el total salía como 1214008). */
        table { border-collapse: collapse; font-family: Calibri, Arial, sans-serif; font-size: 11pt; }
        .titulo  { background:#DDEBF7; color:#1F4E79; font-size:12pt; font-weight:bold; text-align:center; height:28px; border:1px solid #5B9BD5; }
        th       { background:#DDEBF7; color:#1F4E79; font-weight:bold; text-align:center; border:1px solid #5B9BD5; height:24px; }
        td       { border:1px solid #9DC3E6; color:#1F4E79; vertical-align:middle; }
        .nom     { border:1px solid #9DC3E6; color:#1F4E79; }
        .cant    { border:1px solid #9DC3E6; color:#1F4E79; text-align:right; mso-number-format:"\#\,\#\#0"; }
        .fc      { border:1px solid #9DC3E6; color:#1F4E79; text-align:center; mso-number-format:"\@"; }
        .fecha   { border:1px solid #9DC3E6; color:#1F4E79; text-align:center; mso-number-format:"\@"; }
        .valor   { border:1px solid #9DC3E6; color:#1F4E79; text-align:right; mso-number-format:"\#\,\#\#0"; }
        .totrot  { background:#DDEBF7; color:#1F4E79; font-weight:bold; text-align:center; border:1px solid #5B9BD5; }
        .totcant { background:#DDEBF7; color:#1F4E79; font-weight:bold; text-align:right; border:1px solid #5B9BD5; mso-number-format:"\#\,\#\#0"; }
        .totmed  { background:#DDEBF7; border:1px solid #5B9BD5; }
        .totval  { background:#DDEBF7; color:#1F4E79; font-weight:bold; text-align:right; border:1px solid #5B9BD5; mso-number-format:"\$\ \#\,\#\#0"; }
        .subrot  { color:#1F4E79; font-weight:bold; text-align:right; border:0; }
        .subval  { color:#1F4E79; font-weight:bold; text-align:right; border:0; mso-number-format:"\$\ \#\,\#\#0"; }
        .avisorot{ background:#FFC7CE; color:#9C0006; font-weight:bold; border:1px solid #9C0006; }
        .avisoval{ background:#FFC7CE; color:#9C0006; font-weight:bold; text-align:right; border:1px solid #9C0006; mso-number-format:"\$\ \#\,\#\#0"; }
        .recibo  { background:#F2F2F2; color:#1F4E79; font-weight:bold; border:1px solid #9DC3E6; }
        .vacio   { border:0; }
    </style>
</head>
<body>
<table>
    <tr><td class="titulo" colspan="5">Pago Internet Starlink</td></tr>
    <tr><td class="vacio" colspan="5"></td></tr>
    <?php foreach ($bloques as $bloque):
        $c = $bloque['cuenta'];
        $grupos = $bloque['grupos'];
        /* En la planilla el número de factura va con el prefijo FC. */
        $numFactura = trim((string)($c['factura_numero'] ?? ''));
        if ($numFactura !== '' && !preg_match('/^FC/i', $numFactura)) $numFactura = 'FC' . $numFactura;
        $fechaFc = fechaStl($c['factura_fecha'] ?? '');
        $totalBloque = 0.0;
        $antenasBloque = 0;
    ?>
        <?php if (count($bloques) > 1): ?>
            <tr><td class="recibo" colspan="5">Recibo <?= hx($c['recibo_numero'] ?: '—') ?> · cuenta <?= hx($c['cuenta'] ?: '—') ?></td></tr>
        <?php endif; ?>
        <tr>
            <th>Sucursales</th>
            <th>N° Antenas</th>
            <th>N° Factura</th>
            <th>Fecha FC</th>
            <th>Valor + IVA</th>
        </tr>
        <?php foreach ($grupos as $g):
            $totalBloque += (float)$g['importe'];
            $antenasBloque += (int)$g['antenas'];
        ?>
            <tr>
                <td class="nom"><?= hx($g['sucursal']) ?></td>
                <td class="cant"><?= (int)$g['antenas'] ?></td>
                <td class="fc"><?= hx($numFactura) ?></td>
                <td class="fecha"><?= hx($fechaFc) ?></td>
                <td class="valor"><?= (int)round((float)$g['importe']) ?></td>
            </tr>
        <?php endforeach; ?>
        <tr>
            <td class="totrot">Totales</td>
            <td class="totcant"><?= $antenasBloque ?></td>
            <td class="totmed"></td>
            <td class="totmed"></td>
            <td class="totval"><?= (int)round($totalBloque) ?></td>
        </tr>
        <?php
        /* La conciliación solo se imprime cuando hay algo que revisar: si
           cuadra, la planilla queda igual a la que se hacía a mano. */
        $facturado = ($c['factura_monto'] !== null) ? (float)$c['factura_monto'] : null;
        $dif = ($facturado !== null) ? round($totalBloque - $facturado) : 0;
        ?>
        <?php if ($facturado !== null && abs($dif) > STARLINK_TOLERANCIA): ?>
            <tr>
                <td class="subrot" colspan="4">Facturado por el proveedor</td>
                <td class="subval"><?= (int)round($facturado) ?></td>
            </tr>
            <tr>
                <td class="avisorot" colspan="4">NO CUADRA con la factura — revisar</td>
                <td class="avisoval"><?= (int)$dif ?></td>
            </tr>
        <?php endif; ?>
        <tr><td class="vacio" colspan="5"></td></tr>
    <?php endforeach; ?>
</table>
</body>
</html>
