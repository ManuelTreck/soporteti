<?php
/*
   Exporta a Excel el desglose de licencias Microsoft de un mes: una fila por
   sucursal y tipo de licencia con su cantidad, valor unitario y valor total,
   más la matriz de cantidades que se armaba a mano.

   Uso: exportar_licencias_ms.php?periodo_id=<id>
        exportar_licencias_ms.php?periodo=2026-07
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

/* El detalle usuario por usuario se entrega solo de una sucursal, porque son
   cientos de filas. Por defecto Casa Matriz, que es la que se revisa. */
$sucursalUsuarios = trim((string)($_GET['usuarios'] ?? 'Casa Matriz'));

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

    $todosUsuarios = detallePorUsuarioLicenciasMs($lineasPeriodo, $reparto, $catalogo, $centrosPorCorreo);

    $usuarios = [];
    if ($sucursalUsuarios !== '') {
        $buscada = normalizarNombreLic($sucursalUsuarios);
        foreach ($todosUsuarios as $u) {
            if (normalizarNombreLic($u['sucursal']) === $buscada) $usuarios[] = $u;
        }
    }

    $bloques[] = [
        'periodo' => $p,
        'reparto' => $reparto,
        'matriz'  => matrizLicenciasMs($lineasPeriodo, $catalogo),
        'facturas' => facturasGuardadasLicenciasMs($pdo, (int)$p['id']),
        'usuarios' => $usuarios,
        'areas' => costoPorAreaLicenciasMs($todosUsuarios, $catalogo),
        'centros' => costoPorCentroLicenciasMs($todosUsuarios, $catalogo),
        'sin_centro' => sinCentroLicenciasMs($todosUsuarios),
        /* El detalle completo, no solo el de una sucursal: el corte por centro de
           costo cruza sucursales, así que la planilla lo lleva entero. */
        'todos' => $todosUsuarios,
        'dif_areas' => diferenciasAreaLicenciasMs($todosUsuarios),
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
    $detalle = $bloque['reparto']['detalle'];
    $matriz = $bloque['matriz'];
?>
<table>
    <tr><td class="titulo" colspan="8">Licencias Microsoft <?= hx($p['periodo'] ?: '') ?></td></tr>
    <tr><td class="vacio" colspan="8"></td></tr>

    <!-- Detalle: es lo que contabilidad necesita, la plata por sucursal. -->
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
    <?php $totalDet = 0.0; $cantDet = 0; foreach ($detalle as $d):
        $totalDet += (float)$d['valor_total'];
        $cantDet += (int)$d['cantidad'];
    ?>
        <tr>
            <td class="nom"><?= hx($d['sucursal']) ?></td>
            <td class="nom"><?= hx($d['tipo']) ?></td>
            <td class="nom"><?= hx($d['proveedor']) ?><?= !empty($d['proveedor_repartido']) ? ' (*)' : '' ?></td>
            <td class="fc"><?= hx($d['factura_numero'] ?? '') ?></td>
            <td class="cant"><?= (int)$d['cantidad'] > 0 ? (int)$d['cantidad'] : '' ?></td>
            <td class="unit"><?= $d['valor_unitario'] > 0 ? number_format((float)$d['valor_unitario'], 2, '.', '') : '' ?></td>
            <td class="valor"><?= (int)round((float)$d['valor_total']) ?></td>
            <td class="valor"><?= (int)round((float)$d['valor_total'] * (1 + LICMS_IVA)) ?></td>
        </tr>
    <?php endforeach; ?>
    <tr>
        <td class="totrot">Totales</td>
        <td class="totmed"></td>
        <td class="totmed"></td>
        <td class="totmed"></td>
        <td class="totcant"><?= (int)$cantDet ?></td>
        <td class="totmed"></td>
        <td class="totval"><?= (int)round($totalDet) ?></td>
        <td class="totval"><?= (int)round($totalDet * (1 + LICMS_IVA)) ?></td>
    </tr>
    <?php
        /* Los documentos del mes, sacados de lo que se cargó: antes esta nota
           tenía los números de julio escritos a mano en el código y seguía
           mostrándolos en agosto. */
        $docs = [];
        foreach ($bloque['facturas'] as $fc) {
            $prov = trim((string)($fc['proveedor'] ?? ''));
            $num  = trim((string)($fc['factura_numero'] ?? ''));
            if ($prov === '') continue;
            $clave = $prov . '|' . $num;
            if (!isset($docs[$clave])) $docs[$clave] = ['prov' => $prov, 'num' => $num, 'neto' => 0.0];
            $docs[$clave]['neto'] += valorFacturaLicenciasMs($fc['valor_total'] ?? 0);
        }
        $partesDoc = [];
        foreach ($docs as $d) {
            $partesDoc[] = $d['prov'] . ($d['num'] !== '' ? ' ' . $d['num'] : '')
                         . ' neto ' . number_format($d['neto'], 0, ',', '.');
        }
    ?>
    <tr><td class="nota" colspan="8">Las facturas traen el detalle en NETO<?= $partesDoc ? ': ' . hx(implode(' + IVA, ', $partesDoc)) . ' + IVA' : '' ?>. La columna "Valor + IVA" aplica el 19% para comparar contra el total de cada documento.</td></tr>

    <?php $dif = round((float)$p['total_asignado'] - (float)$p['total_facturado']); ?>
    <?php if (abs($dif) > LICMS_TOLERANCIA): ?>
        <tr>
            <td class="avisorot" colspan="7">NO CUADRA con lo facturado — revisar</td>
            <td class="avisoval"><?= (int)$dif ?></td>
        </tr>
    <?php endif; ?>
    <?php if (!empty($bloque['reparto']['mixtos'])): ?>
        <tr><td class="vacio" colspan="8"></td></tr>
        <tr><td class="nota" colspan="8">(*) Estas licencias las venden los dos proveedores y Microsoft las junta en una sola bolsa por producto: no registra de qué compra salió la de cada usuario. Por eso se suma lo que cobran ambos y se divide por las licencias en uso, de modo que todas cuestan lo mismo. La suma sigue calzando exacto con las dos facturas.</td></tr>
        <?php foreach ($bloque['reparto']['mixtos'] as $mx):
            $partes = [];
            foreach ($mx['proveedores'] as $prov => $uds) $partes[] = $prov . ' ' . (int)$uds;
        ?>
            <tr><td class="<?= !empty($mx['sin_factura']) ? 'avisorot' : 'nota' ?>" colspan="8">     <?= hx($mx['tipo']) ?>: <?= hx(implode(' · ', $partes)) ?> de <?= (int)$mx['total'] ?> en total.<?= !empty($mx['sin_factura']) ? '  FALTA la factura de ' . hx(implode(' y ', $mx['sin_factura'])) . ': el valor c/u de esta fila está incompleto.' : '' ?></td></tr>
        <?php endforeach; ?>
    <?php endif; ?>
    <?php foreach ($bloque['reparto']['descalces'] as $dx): ?>
        <tr>
            <td class="avisorot" colspan="8"><?= hx($dx['tipo']) ?>: <?= (int)$dx['facturadas'] ?> facturadas contra <?= (int)$dx['asignadas'] ?> en uso</td>
        </tr>
    <?php endforeach; ?>
</table>

<p></p>

<!-- Matriz de cantidades: la tabla que se armaba a mano. -->
<table>
    <tr><td class="subtit" colspan="<?= count($matriz['tipos']) + 2 ?>">Cantidad de licencias por sucursal</td></tr>
    <tr>
        <th>Sucursal</th>
        <?php foreach ($matriz['tipos'] as $nombreTipo): ?>
            <th><?= hx($nombreTipo) ?></th>
        <?php endforeach; ?>
        <th>Total</th>
    </tr>
    <?php $granTotal = 0; foreach ($matriz['filas'] as $sucursal => $celdas): $filaTotal = 0; ?>
        <tr>
            <td class="nom"><?= hx($sucursal) ?></td>
            <?php foreach ($matriz['tipos'] as $tipoId => $nombreTipo): $n = (int)($celdas[$tipoId] ?? 0); $filaTotal += $n; ?>
                <td class="cant"><?= $n > 0 ? $n : '' ?></td>
            <?php endforeach; ?>
            <td class="cant"><?= $filaTotal ?></td>
        </tr>
        <?php $granTotal += $filaTotal; ?>
    <?php endforeach; ?>
    <tr>
        <td class="totrot">Total general</td>
        <?php foreach ($matriz['tipos'] as $tipoId => $nombreTipo): ?>
            <td class="totcant"><?= (int)($matriz['totales'][$tipoId] ?? 0) ?></td>
        <?php endforeach; ?>
        <td class="totcant"><?= (int)$granTotal ?></td>
    </tr>
</table>

<p></p>

<!-- Lo que cobró cada proveedor, como las tablas de abajo de la planilla. -->
<table>
    <tr><td class="subtit" colspan="6">Facturado por proveedor</td></tr>
    <tr>
        <th>Proveedor</th>
        <th>Tipo de licencia</th>
        <th>N° Factura</th>
        <th>Fecha FC</th>
        <th>Cantidad</th>
        <th>Valor total</th>
    </tr>
    <?php $totalFac = 0.0; foreach ($bloque['facturas'] as $f):
        $totalFac += (float)$f['valor_total'];
        $numero = trim((string)($f['factura_numero'] ?? ''));
        $tipoNombre = ($f['tipo_id'] !== null && isset($catalogo['tipos'][(int)$f['tipo_id']]))
            ? $catalogo['tipos'][(int)$f['tipo_id']]['nombre']
            : (trim((string)($f['concepto'] ?? '')) ?: 'Cargo adicional');
    ?>
        <tr>
            <td class="nom"><?= hx($f['proveedor']) ?></td>
            <td class="nom"><?= hx($tipoNombre) ?></td>
            <td class="fc"><?= hx($numero) ?></td>
            <td class="fc"><?= hx(fechaLic($f['factura_fecha'] ?? '')) ?></td>
            <td class="cant"><?= (int)$f['cantidad'] > 0 ? (int)$f['cantidad'] : '' ?></td>
            <td class="valor"><?= (int)round((float)$f['valor_total']) ?></td>
        </tr>
    <?php endforeach; ?>
    <tr>
        <td class="totrot">Totales</td>
        <td class="totmed"></td><td class="totmed"></td><td class="totmed"></td><td class="totmed"></td>
        <td class="totval"><?= (int)round($totalFac) ?></td>
    </tr>
</table>

<?php if (!empty($bloque['areas']['filas'])): ?>
<p></p>
<p></p>

<!-- Costo por área: la misma plata que por sucursal, agrupada por el área
     de cada persona. -->
<table>
    <tr><td class="subtit" colspan="<?= count($bloque['areas']['tipos']) + 3 ?>">Costo por área</td></tr>
    <tr>
        <th>Área</th>
        <th>Personas</th>
        <?php foreach ($bloque['areas']['tipos'] as $nombreTipo): ?>
            <th><?= hx($nombreTipo) ?></th>
        <?php endforeach; ?>
        <th>Valor total</th>
    </tr>
    <?php $totalAreas = 0.0; $personasTotal = 0; $cantTotal = []; foreach ($bloque['areas']['filas'] as $fa):
        $totalAreas += (float)$fa['total'];
        $personasTotal += (int)$fa['usuarios'];
    ?>
        <tr>
            <td class="nom"><?= hx($fa['area']) ?></td>
            <td class="cant"><?= (int)$fa['usuarios'] ?></td>
            <?php foreach ($bloque['areas']['tipos'] as $tipoId => $nombreTipo):
                $n = (int)($fa['cantidades'][$tipoId] ?? 0);
                $cantTotal[$tipoId] = ($cantTotal[$tipoId] ?? 0) + $n;
            ?>
                <td class="cant"><?= $n > 0 ? $n : '' ?></td>
            <?php endforeach; ?>
            <td class="valor"><?= (int)round((float)$fa['total']) ?></td>
        </tr>
    <?php endforeach; ?>
    <tr>
        <td class="totrot">Totales</td>
        <td class="totcant"><?= (int)$personasTotal ?></td>
        <?php foreach ($bloque['areas']['tipos'] as $tipoId => $nombreTipo): ?>
            <td class="totcant"><?= (int)($cantTotal[$tipoId] ?? 0) ?></td>
        <?php endforeach; ?>
        <td class="totval"><?= (int)round($totalAreas) ?></td>
    </tr>
    <tr><td class="nota" colspan="<?= count($bloque['areas']['tipos']) + 3 ?>">El área sale de <?= hx(areaDesdeLicenciasMs($pdo) === 'csv' ? 'la columna Department del CSV del tenant' : 'usuarios.area del maestro') ?>; si ahí falta, se usa la otra fuente. El total es el mismo que el del desglose por sucursal.</td></tr>
</table>
<?php endif; ?>

<?php if (!empty($bloque['centros'])): ?>
<p></p>
<p></p>

<!-- Costo por centro de costo: el corte que pide contabilidad. La misma plata de
     la factura, agrupada por el centro que definió Recursos Humanos. -->
<table>
    <tr><td class="subtit" colspan="4">Costo por centro de costo — Casa Matriz</td></tr>
    <tr>
        <th>Centro de costo</th>
        <th>Personas</th>
        <th>Licencias</th>
        <th>Valor total</th>
    </tr>
    <?php $totCentros = 0.0; $persCentros = 0; $licCentros = 0; foreach ($bloque['centros'] as $fc):
        $totCentros += (float)$fc['total'];
        $persCentros += (int)$fc['personas'];
        $licCentros += (int)$fc['licencias'];
    ?>
        <tr>
            <td class="<?= $fc['centro'] === 'Sin centro de costo' ? 'ojo' : 'nom' ?>"><?= hx($fc['centro']) ?></td>
            <td class="cant"><?= (int)$fc['personas'] ?></td>
            <td class="cant"><?= (int)$fc['licencias'] ?></td>
            <td class="valor"><?= (int)round((float)$fc['total']) ?></td>
        </tr>
    <?php endforeach; ?>
    <tr>
        <td class="totrot">Totales</td>
        <td class="totcant"><?= (int)$persCentros ?></td>
        <td class="totcant"><?= (int)$licCentros ?></td>
        <td class="totval"><?= (int)round($totCentros) ?></td>
    </tr>
    <tr><td class="nota" colspan="4">El centro de costo lo define Recursos Humanos y se cruza por el correo. Va solo Casa Matriz: las sucursales se cargan por sucursal, no por centro. El total calza con la factura porque sale de la misma plata ya repartida por persona.</td></tr>
</table>
<?php endif; ?>

<?php if (!empty($bloque['sin_centro'])): ?>
<p></p>

<!-- A quién le falta el centro de costo: su plata no queda en ningún centro. -->
<table>
    <tr><td class="subtit" colspan="5">Sin centro de costo — hay que preguntarle a Recursos Humanos</td></tr>
    <tr>
        <th>Usuario</th>
        <th>Correo</th>
        <th>Sucursal</th>
        <th>Licencias</th>
        <th>Valor</th>
    </tr>
    <?php $totSin = 0.0; foreach ($bloque['sin_centro'] as $s): $totSin += (float)$s['total']; ?>
        <tr>
            <td class="nom"><?= hx($s['nombre'] !== '' ? $s['nombre'] : $s['upn']) ?></td>
            <td class="nom"><?= hx($s['upn']) ?></td>
            <td class="nom"><?= hx($s['sucursal']) ?></td>
            <td class="cant"><?= (int)$s['licencias'] ?></td>
            <td class="valor"><?= (int)round((float)$s['total']) ?></td>
        </tr>
    <?php endforeach; ?>
    <tr>
        <td class="totrot">Totales</td>
        <td class="totmed"></td>
        <td class="totmed"></td>
        <td class="totcant"><?= count($bloque['sin_centro']) ?></td>
        <td class="totval"><?= (int)round($totSin) ?></td>
    </tr>
    <tr><td class="nota" colspan="5">Esta plata está dentro del total de la factura pero no se puede cargar a ningún centro hasta que RRHH diga cuál es.</td></tr>
</table>
<?php endif; ?>

<?php if ($bloque['usuarios']): ?>
<p></p>
<p></p>

<!-- Quién tiene cada licencia. Solo de una sucursal: son cientos de filas. -->
<table>
    <tr><td class="subtit" colspan="7">Usuarios de <?= hx($sucursalUsuarios) ?> — quién tiene cada licencia</td></tr>
    <tr>
        <th>Usuario</th>
        <th>Correo</th>
        <th>Centro de costo</th>
        <th>Área</th>
        <th>Área del maestro</th>
        <th>Tipo de licencia</th>
        <th>Valor</th>
    </tr>
    <?php $totalUsuarios = 0.0; foreach ($bloque['usuarios'] as $u): $totalUsuarios += (float)$u['valor']; ?>
        <tr>
            <td class="nom"><?= hx($u['nombre'] !== '' ? $u['nombre'] : $u['upn']) ?></td>
            <td class="nom"><?= hx($u['upn']) ?></td>
            <td class="<?= trim((string)($u['centro_costo'] ?? '')) === '' ? 'ojo' : 'nom' ?>"><?= hx(trim((string)($u['centro_costo'] ?? '')) !== '' ? $u['centro_costo'] : 'Sin centro') ?></td>
            <td class="nom"><?= hx($u['area'] ?? '') ?></td>
            <td class="<?= (trim((string)($u['area_maestro'] ?? '')) !== '' && normalizarNombreLic((string)$u['area_maestro']) !== normalizarNombreLic((string)($u['area_csv'] ?? '')) && trim((string)($u['area_csv'] ?? '')) !== '') ? 'avisorot' : 'nom' ?>"><?= hx($u['area_maestro'] ?? '') ?></td>
            <td class="nom"><?= hx($u['tipo']) ?></td>
            <td class="valor"><?= (int)round((float)$u['valor']) ?></td>
        </tr>
    <?php endforeach; ?>
    <tr>
        <td class="totrot">Totales</td>
        <td class="totmed"></td>
        <td class="totmed"></td>
        <td class="totmed"></td>
        <td class="totmed"></td>
        <td class="totcant"><?= count($bloque['usuarios']) ?></td>
        <td class="totval"><?= (int)round($totalUsuarios) ?></td>
    </tr>
    <tr><td class="nota" colspan="7">Un usuario aparece una vez por cada licencia que tiene. El valor es su parte de la factura, y la suma calza con la fila de <?= hx($sucursalUsuarios) ?> del detalle de arriba.</td></tr>
</table>
<?php endif; ?>

<?php if ($bloque['dif_areas']): ?>
<p></p>
<p></p>

<!-- El área del tenant contra la del maestro. Manda el tenant, pero las
     diferencias hay que verlas para poder corregir el maestro. -->
<table>
    <tr><td class="subtit" colspan="6">Áreas a revisar — tenant contra maestro de usuarios</td></tr>
    <tr>
        <th>Usuario</th>
        <th>Correo</th>
        <th>Sucursal</th>
        <th>Área del tenant</th>
        <th>Área del maestro</th>
        <th>Situación</th>
    </tr>
    <?php foreach ($bloque['dif_areas'] as $dx): ?>
        <tr>
            <td class="nom"><?= hx($dx['nombre'] !== '' ? $dx['nombre'] : $dx['upn']) ?></td>
            <td class="nom"><?= hx($dx['upn']) ?></td>
            <td class="nom"><?= hx($dx['sucursal']) ?></td>
            <td class="nom"><?= hx($dx['area_csv']) ?></td>
            <td class="nom"><?= hx($dx['area_maestro']) ?></td>
            <td class="<?= $dx['caso'] === 'sin área en ninguno' ? 'avisorot' : 'nom' ?>"><?= hx($dx['caso']) ?></td>
        </tr>
    <?php endforeach; ?>
    <tr>
        <td class="totrot">Total a revisar</td>
        <td class="totcant"><?= count($bloque['dif_areas']) ?></td>
        <td class="totmed"></td><td class="totmed"></td><td class="totmed"></td><td class="totmed"></td>
    </tr>
    <tr><td class="nota" colspan="6">Se usa el área del tenant; cuando el tenant no la trae, se usa la del maestro. Esta lista es para ir corrigiendo <b>usuarios.area</b>: solo salen las personas donde las dos fuentes no dicen lo mismo.</td></tr>
</table>
<?php endif; ?>
<p></p>
<?php endforeach; ?>
</body>
</html>
