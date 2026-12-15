<?php
/*
   EL EXCEL DE LICENCIAS MICROSOFT DE UN MES: TRES TABLAS Y NADA MAS

     1. Costo por sucursal        cuanto le toca a cada sucursal y por que
                                  licencia.
     2. Detalle por centro de costo  una fila por persona y licencia, con el
                                  subtotal de cada centro. Es la que va a
                                  contabilidad; antes se armaba a mano.
     3. Facturado por proveedor   lo que cobra cada uno, tal cual llega.

   Las dos primeras salen de la MISMA fuente —la plata repartida persona por
   persona—, asi que el valor unitario es uno solo y las tablas cuadran entre
   si y con la factura. Antes no: la de sucursal dividia por las licencias
   compradas y la de centro de costo por las entregadas, y la misma licencia
   aparecia a dos precios distintos en el mismo archivo.

   Uso: exportar_licencias_ms.php?periodo_id=<id>
        exportar_licencias_ms.php?periodo=2026-09
*/
require 'conexion.php';
require 'auth.php';
require_once 'licencias_ms_lib.php';

function hx($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

/* Fecha en formato chileno para la columna "Fecha FC". */
function fechaLic($fecha): string {
    $f = trim((string)($fecha ?? ''));
    if ($f === '' || $f === '0000-00-00') return '';
    $d = DateTime::createFromFormat('Y-m-d', substr($f, 0, 10));
    return $d ? $d->format('d-m-Y') : $f;
}

$periodoId = (int)($_GET['periodo_id'] ?? 0);
$periodo   = trim((string)($_GET['periodo'] ?? ''));

try {
    asegurarTablasLicenciasMs($pdo);
    if ($periodoId > 0) {
        $st = $pdo->prepare("SELECT * FROM licencias_ms_periodos WHERE id = ?");
        $st->execute([$periodoId]);
    } elseif (preg_match('/^\d{4}-\d{2}$/', $periodo)) {
        $st = $pdo->prepare("SELECT * FROM licencias_ms_periodos WHERE periodo = ? ORDER BY id DESC");
        $st->execute([$periodo]);
    } else {
        $st = $pdo->query("SELECT * FROM licencias_ms_periodos ORDER BY periodo DESC, id DESC LIMIT 1");
    }
    $periodos = $st->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    http_response_code(500);
    exit('No se pudo generar el informe: ' . hx($e->getMessage()));
}

if (!$periodos) {
    http_response_code(404);
    exit('No hay desglose de licencias para exportar.');
}

$catalogo = catalogoLicenciasMs($pdo);

/* Los detalles de las facturas vienen en NETO. Se muestra también con IVA
   porque es lo que suma el total del documento y ahí es donde se confunde. */
const LICMS_IVA = 0.19;

/* El centro de costo de cada persona, que lo define Recursos Humanos y se
   guardó desde su planilla. Se lee una sola vez para todos los periodos. */
$centrosPorCorreo = centroDeCorreoLicenciasMs($pdo);
$bloques = [];
foreach ($periodos as $p) {
    $lineasPeriodo = lineasGuardadasLicenciasMs($pdo, (int)$p['id']);
    $reparto = desgloseGuardadoLicenciasMs($pdo, (int)$p['id']);
    $facturas = facturasGuardadasLicenciasMs($pdo, (int)$p['id']);

    /* La plata repartida persona por persona. De aquí salen las dos primeras
       tablas, así que las dos usan el mismo valor unitario y cuadran entre sí. */
    $todosUsuarios = detallePorUsuarioLicenciasMs($lineasPeriodo, $reparto, $catalogo, $centrosPorCorreo);

    $bloques[] = [
        'periodo'  => $p,
        'facturas' => $facturas,
        /* 1. Costo por sucursal. */
        'por_sucursal' => costoPorSucursalLicenciasMs($todosUsuarios, $facturas),
        /* Lo que se paga y no lo tiene nadie, para la nota al pie. */
        'sin_usar' => licenciasSinUsarLicenciasMs($facturas, $todosUsuarios, $catalogo),
        /* 2. Una fila por persona y licencia, ordenada por centro de costo: es la
              tabla que se armaba a mano para contabilidad. Va solo de las
              sucursales que trabajan con centro (sucursalesConCentroLicenciasMs). */
        'por_centro' => detallePorCentroLicenciasMs($todosUsuarios),
    ];
}

$etiqueta = trim((string)($periodos[0]['periodo'] ?? '')) ?: date('Y-m');

header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
header('Content-Disposition: attachment; filename="Licencias_Microsoft_' . $etiqueta . '.xls"');
header('Pragma: no-cache');
header('Expires: 0');

echo "\xEF\xBB\xBF"; // BOM para que Excel respete los acentos
?>
<html xmlns:x="urn:schemas-microsoft-com:office:excel">
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=UTF-8">
    <style>
        /* Cada celda lleva UNA sola clase: Excel no aplica bien dos a la vez
           y el formato de número se pierde. */
        table { border-collapse: collapse; font-family: Calibri, Arial, sans-serif; font-size: 11pt; }
        .titulo  { background:#DDEBF7; color:#1F4E79; font-size:12pt; font-weight:bold; text-align:center; height:28px; border:1px solid #5B9BD5; }
        .subtit  { background:#F2F2F2; color:#1F4E79; font-weight:bold; border:1px solid #9DC3E6; }
        th       { background:#DDEBF7; color:#1F4E79; font-weight:bold; text-align:center; border:1px solid #5B9BD5; height:24px; }
        td       { border:1px solid #9DC3E6; color:#1F4E79; vertical-align:middle; }
        .nom     { border:1px solid #9DC3E6; color:#1F4E79; }
        /* Lo que hay que ir a preguntar: fondo amarillo claro y letra oscura, el
           mismo aviso que usa el resto del sistema. */
        .ojo { mso-number-format:"\@"; background:#fff8e1; color:#6b5200; font-weight:bold; }
        .cant    { border:1px solid #9DC3E6; color:#1F4E79; text-align:right; mso-number-format:"\#\,\#\#0"; }
        .fc      { border:1px solid #9DC3E6; color:#1F4E79; text-align:center; mso-number-format:"\@"; }
        .valor   { border:1px solid #9DC3E6; color:#1F4E79; text-align:right; mso-number-format:"\#\,\#\#0"; }
        .unit    { border:1px solid #9DC3E6; color:#1F4E79; text-align:right; mso-number-format:"\#\,\#\#0\.\#\#"; }
        .totrot  { background:#DDEBF7; color:#1F4E79; font-weight:bold; text-align:center; border:1px solid #5B9BD5; }
        .totcant { background:#DDEBF7; color:#1F4E79; font-weight:bold; text-align:right; border:1px solid #5B9BD5; mso-number-format:"\#\,\#\#0"; }
        .totmed  { background:#DDEBF7; border:1px solid #5B9BD5; }
        .totval  { background:#DDEBF7; color:#1F4E79; font-weight:bold; text-align:right; border:1px solid #5B9BD5; mso-number-format:"\$\ \#\,\#\#0"; }
        .avisorot{ background:#FFC7CE; color:#9C0006; font-weight:bold; border:1px solid #9C0006; }
        .avisoval{ background:#FFC7CE; color:#9C0006; font-weight:bold; text-align:right; border:1px solid #9C0006; mso-number-format:"\#\,\#\#0"; }
        .vacio   { border:0; }
        .nota    { border:0; color:#595959; font-size:9pt; font-style:italic; }
    </style>
</head>
<body>
<?php foreach ($bloques as $bloque):
    $p = $bloque['periodo'];
?>
<table>
    <?php
        /* "Licencias Microsoft Septiembre 2026 · FC N° 16584678 / 2465", como se manda. */
        $mesesLic = [1 => 'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];
        $perLic = (string)($p['periodo'] ?? '');
        $mesLic = preg_match('/^(\d{4})-(\d{2})$/', $perLic, $mmLic) ? ($mesesLic[(int)$mmLic[2]] ?? '') . ' ' . $mmLic[1] : $perLic;
        $numerosLic = [];
        foreach ($bloque['facturas'] as $fLic) {
            $nLic = trim((string)($fLic['factura_numero'] ?? ''));
            if ($nLic !== '') $numerosLic[$nLic] = true;
        }
    ?>
    <tr><td class="titulo" colspan="8">Licencias Microsoft <?= hx($mesLic) ?><?= $numerosLic ? ' &middot; FC N&deg; ' . hx(implode(' / ', array_keys($numerosLic))) : '' ?></td></tr>
    <tr><td class="vacio" colspan="8"></td></tr>

    <!-- 1. COSTO POR SUCURSAL.
         Sale de la plata ya repartida persona por persona, igual que la tabla
         por centro de costo: un solo valor unitario en todo el Excel. -->
    <tr><td class="subtit" colspan="8">Costo por sucursal</td></tr>
    <tr>
        <th>Sucursal</th>
        <th>Tipo de licencia</th>
        <th>Proveedor</th>
        <th>N° Factura</th>
        <th>Cantidad</th>
        <th>Valor c/u</th>
        <th>Valor neto</th>
        <th>Valor + IVA</th>
    </tr>
    <?php
        /* Los totales se acumulan con el valor YA redondeado de cada fila,
           para que la fila de Totales sea exactamente lo que da sumar la
           columna en Excel. */
        $totalDet = 0; $totalIva = 0; $cantDet = 0;
        foreach ($bloque['por_sucursal'] as $d):
            $neto = (int)round((float)$d['valor_total']);
            $conIva = (int)round((float)$d['valor_total'] * (1 + LICMS_IVA));
            $totalDet += $neto;
            $totalIva += $conIva;
            $cantDet  += (int)$d['cantidad'];
    ?>
        <tr>
            <td class="nom"><?= hx($d['sucursal']) ?></td>
            <td class="nom"><?= hx($d['tipo']) ?></td>
            <td class="nom"><?= hx($d['proveedor']) ?></td>
            <td class="fc"><?= hx($d['factura_numero']) ?></td>
            <td class="cant"><?= (int)$d['cantidad'] ?></td>
            <td class="unit"><?= number_format((float)$d['valor_unitario'], 2, '.', '') ?></td>
            <td class="valor"><?= $neto ?></td>
            <td class="valor"><?= $conIva ?></td>
        </tr>
    <?php endforeach; ?>
    <tr>
        <td class="totrot">Total Neto</td>
        <td class="totmed"></td>
        <td class="totmed"></td>
        <td class="totmed"></td>
        <td class="totcant"><?= (int)$cantDet ?></td>
        <td class="totmed"></td>
        <td class="totval"><?= (int)$totalDet ?></td>
        <td class="totval"><?= (int)$totalIva ?></td>
    </tr>

    <?php /* Sin notas al pie: el Excel va tal cual a contabilidad. Lo que se paga y no lo
             tiene nadie se ve en la pantalla de Compras. Solo queda el aviso de que no cuadra. */ ?>

    <?php $dif = round((float)$p['total_asignado'] - (float)$p['total_facturado']); ?>
    <?php if (abs($dif) > LICMS_TOLERANCIA): ?>
        <tr>
            <td class="avisorot" colspan="7">NO CUADRA con lo facturado &mdash; revisar</td>
            <td class="avisoval"><?= (int)$dif ?></td>
        </tr>
    <?php endif; ?>
</table>

<p></p>
<p></p>

<!-- 2. DETALLE POR CENTRO DE COSTO.
     Una fila por persona y por licencia, ordenada por centro, con el subtotal
     de cada uno. Es la tabla que se armaba a mano para contabilidad. -->
<?php if (!empty($bloque['por_centro'])): ?>
<table>
    <tr><td class="subtit" colspan="5">Detalle por centro de costo &mdash; <?= hx(implode(" y ", sucursalesConCentroLicenciasMs())) ?></td></tr>
    <tr>
        <th>Usuario</th>
        <th>Correo</th>
        <th>Tipo de licencia</th>
        <th>Valor Neto</th>
        <th>Centro de costo</th>
    </tr>
    <?php
        $centroAnterior = null;
        $subtotal = 0.0;
        $subLic = 0;
        $totalDetalle = 0.0;
        $totalLineas = 0;
        $n = count($bloque['por_centro']);
        foreach ($bloque['por_centro'] as $i => $u):
            $centro = (string)$u['centro_costo'];
            /* Sin subtotal por centro: va ordenado por centro y un solo Total Neto al final. */
            $centroAnterior = $centro;
            $subtotal += (float)$u['valor'];
            $subLic++;
            $totalDetalle += (float)$u['valor'];
            $totalLineas++;
    ?>
        <tr>
            <td class="nom"><?= hx($u['nombre'] !== '' ? $u['nombre'] : $u['upn']) ?></td>
            <td class="nom"><?= hx($u['upn']) ?></td>
            <td class="nom"><?= hx($u['tipo']) ?></td>
            <td class="valor"><?= (int)round((float)$u['valor']) ?></td>
            <td class="<?= $centro === 'Sin centro de costo' ? 'ojo' : 'nom' ?>"><?= hx($centro) ?></td>
        </tr>
    <?php endforeach; ?>
    <tr>
        <td class="totrot" colspan="2">Total Neto</td>
        <td class="totcant"><?= (int)$totalLineas ?> licencia(s)</td>
        <td class="totval"><?= (int)round($totalDetalle) ?></td>
        <td class="totmed"></td>
    </tr>
</table>

<p></p>
<p></p>
<?php endif; ?>

<!-- 3. FACTURADO POR PROVEEDOR. Lo que cobra cada uno, tal cual llega. -->
<table>
    <tr><td class="subtit" colspan="5">Facturado por proveedor</td></tr>
    <tr>
        <th>Proveedor</th>
        <th>Tipo de licencia</th>
        <th>N° Factura</th>
        <th>Cantidad</th>
        <th>Valor total</th>
    </tr>
    <?php $totalFac = 0.0; $porProveedorFac = []; foreach ($bloque['facturas'] as $f):
        $totalFac += (float)$f['valor_total'];
        $porProveedorFac[(string)$f['proveedor']] = ($porProveedorFac[(string)$f['proveedor']] ?? 0) + (float)$f['valor_total'];
        $numero = trim((string)($f['factura_numero'] ?? ''));
        $tipoNombre = ($f['tipo_id'] !== null && isset($catalogo['tipos'][(int)$f['tipo_id']]))
            ? $catalogo['tipos'][(int)$f['tipo_id']]['nombre']
            : (trim((string)($f['concepto'] ?? '')) ?: 'Cargo adicional');
    ?>
        <tr>
            <td class="nom"><?= hx($f['proveedor']) ?></td>
            <td class="nom"><?= hx($tipoNombre) ?></td>
            <td class="fc"><?= hx($numero) ?></td>
            <td class="cant"><?= (int)$f['cantidad'] > 0 ? (int)$f['cantidad'] : '' ?></td>
            <td class="valor"><?= (int)round((float)$f['valor_total']) ?></td>
        </tr>
    <?php endforeach; ?>
    <?php /* El total de cada proveedor y después el de todo, como se arma a mano. */ ?>
    <?php foreach ($porProveedorFac as $provFac => $montoFac): ?>
    <tr>
        <td class="totrot">Total <?= hx($provFac) ?></td>
        <td class="totmed"></td><td class="totmed"></td><td class="totmed"></td>
        <td class="totval"><?= (int)round($montoFac) ?></td>
    </tr>
    <?php endforeach; ?>
    <tr>
        <td class="totrot">Total Neto</td>
        <td class="totmed"></td><td class="totmed"></td><td class="totmed"></td>
        <td class="totval"><?= (int)round($totalFac) ?></td>
    </tr>
</table>
<p></p>
<?php endforeach; ?>
</body>
</html>
