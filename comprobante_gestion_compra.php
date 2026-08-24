<?php
/*
   COMPROBANTE DE UNA COMPRA

   La hoja que respalda por qué se le compró a un proveedor y no a otro: el
   producto, todas las cotizaciones que se pidieron, cuál se eligió, el motivo
   escrito y los totales.

   Se imprime o se guarda como PDF con el botón de arriba (Ctrl+P también),
   igual que las actas de entrega: el proyecto no usa librerías de PDF, así que
   el documento es HTML con @media print.

   Uso: comprobante_gestion_compra.php?id=20
*/
require 'conexion.php';
require 'auth.php';
require_once 'gestion_compras_lib.php';

date_default_timezone_set('America/Santiago');

function h($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) {
    http_response_code(400);
    exit('Solicitud no válida.');
}

try {
    asegurarTablasGestionCompras($pdo);

    $stmt = $pdo->prepare("SELECT * FROM compras_gestion WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $compra = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$compra) {
        http_response_code(404);
        exit('Esa compra no existe.');
    }

    /* La elegida primero y después de la más barata a la más cara. */
    $stmtCot = $pdo->prepare("SELECT * FROM compras_gestion_cotizaciones
                              WHERE compra_id = ?
                              ORDER BY elegida DESC, precio ASC, id ASC");
    $stmtCot->execute([$id]);
    $cotizaciones = $stmtCot->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    http_response_code(500);
    exit('No se pudo armar el comprobante: ' . h($e->getMessage()));
}

/* El precio neto que se guarda es el TOTAL de la línea, igual que la columna
   "Total" de la cotización: si se compraron 40 rollos, son los 40. El precio por
   unidad se saca dividiendo, no multiplicando. */
$cantidad = max(1, (int)$compra['cantidad']);
$totalNeto = $compra['precio_neto'] === null ? null : (float)$compra['precio_neto'];
$neto = $totalNeto === null ? null : $totalNeto / $cantidad;
$iva = $totalNeto === null ? null : round($totalNeto * 0.19);
$totalConIva = $totalNeto === null ? null : $totalNeto + $iva;

/* La cotización elegida y la comparación que respalda la decisión. */
$elegida = null;
$precios = [];
foreach ($cotizaciones as $c) {
    if ((int)($c['elegida'] ?? 0) === 1) $elegida = $c;
    if ($c['precio'] !== null) $precios[] = (float)$c['precio'];
}
/* Sirve para la columna "diferencia" de la tabla de cotizaciones. */
$precioElegido = ($elegida && $elegida['precio'] !== null) ? (float)$elegida['precio'] : null;

$motivo = trim((string)($compra['motivo_eleccion'] ?? ''));
$proveedorFinal = trim((string)($compra['proveedor'] ?? ''));
if ($proveedorFinal === '' && $elegida) $proveedorFinal = (string)$elegida['proveedor'];

$mesesEs = [1=>'enero',2=>'febrero',3=>'marzo',4=>'abril',5=>'mayo',6=>'junio',
            7=>'julio',8=>'agosto',9=>'septiembre',10=>'octubre',11=>'noviembre',12=>'diciembre'];
$tsCompra = strtotime((string)$compra['fecha']) ?: time();
$fechaLarga = (int)date('j', $tsCompra) . ' de ' . ($mesesEs[(int)date('n', $tsCompra)] ?? '') . ' de ' . date('Y', $tsCompra);
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<title>Comprobante de compra <?= (int)$compra['id'] ?> - Treck</title>
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
    :root { --yellow:#ffd200; --tinta:#111; --gris:#6b7280; --linea:#e5e7eb; }
    * { box-sizing:border-box; }
    body { margin:0; background:#eef0f3; color:var(--tinta);
           font-family:Arial,Helvetica,sans-serif; font-size:13px; }

    .barra { display:flex; gap:9px; justify-content:flex-end; padding:14px 20px; }
    .barra a, .barra button {
        height:32px; padding:0 14px; border:1px solid var(--linea); border-radius:7px; background:#fff;
        color:#374151; font-family:inherit; font-size:11px; font-weight:900; text-transform:uppercase;
        letter-spacing:.3px; text-decoration:none; display:inline-flex; align-items:center; gap:7px; cursor:pointer;
    }
    .barra button { background:var(--tinta); color:var(--yellow); border-color:var(--tinta); }

    /* La hoja: tamaño carta/A4 con márgenes de documento. */
    .hoja { width:210mm; min-height:297mm; margin:0 auto 28px; padding:16mm 15mm;
            background:#fff; box-shadow:0 8px 26px rgba(15,23,42,.14); }

    .cabeza { display:flex; align-items:flex-start; justify-content:space-between; gap:24px; margin-bottom:16px; }
    .doc-meta { flex:0 0 auto; text-align:right; font-size:11.5px; color:var(--gris); font-weight:700; line-height:1.6; }
    .doc-meta b { color:var(--tinta); font-size:13px; }

    h1 { margin:0 0 3px; font-size:17px; font-weight:900; text-transform:uppercase; letter-spacing:.4px; }
    .bajada { margin:0; font-size:11.5px; color:var(--gris); font-weight:700; }

    h2 { margin:22px 0 8px; font-size:11px; font-weight:900; text-transform:uppercase;
         letter-spacing:.6px; color:var(--gris); border-bottom:1px solid var(--linea); padding-bottom:5px; }

    .datos { display:grid; grid-template-columns:repeat(2, minmax(0,1fr)); gap:7px 22px; }
    .datos div { display:flex; gap:7px; font-size:12.5px; }
    .datos span { flex:0 0 108px; color:var(--gris); font-weight:700; }
    .datos b { font-weight:900; }

    table { width:100%; border-collapse:collapse; font-size:12.5px; }
    thead th { background:var(--tinta); color:#fff; font-size:10px; font-weight:900; text-transform:uppercase;
               letter-spacing:.4px; text-align:left; padding:8px 10px; }
    thead th.der { text-align:right; }
    tbody td { padding:8px 10px; border-bottom:1px solid var(--linea); }
    tbody tr:nth-child(even) td { background:#fafbfc; }
    tbody tr.elegido td { background:#fff8dc; font-weight:900; }
    td.der { text-align:right; font-variant-numeric:tabular-nums; white-space:nowrap; }
    .marca { display:inline-block; padding:2px 8px; border-radius:999px; background:var(--yellow);
             color:var(--tinta); font-size:9px; font-weight:900; text-transform:uppercase; }
    .sin { color:#b9c0c8; }

    .totales { margin-top:14px; margin-left:auto; width:min(300px,100%); }
    .totales div { display:flex; justify-content:space-between; padding:5px 10px; font-size:12.5px; }
    .totales div span { color:var(--gris); font-weight:700; }
    .totales div b { font-variant-numeric:tabular-nums; }
    .totales .final { background:var(--tinta); color:#fff; border-radius:5px; margin-top:4px; padding:9px 10px; }
    .totales .final span, .totales .final b { color:#fff; font-weight:900; }

    .motivo { border:1px solid var(--linea); border-left:4px solid var(--yellow); border-radius:6px;
              padding:11px 13px; font-size:12.5px; line-height:1.6; background:#fffdf5; }
    .motivo .vacio { color:var(--gris); font-style:italic; font-weight:700; }

    .pie { margin-top:30px; padding-top:11px; border-top:1px solid var(--linea);
           font-size:10.5px; color:var(--gris); font-weight:700; line-height:1.6;
           display:flex; justify-content:space-between; gap:14px; }

    @media print {
        body { background:#fff; }
        .barra { display:none; }
        .hoja { width:auto; min-height:0; margin:0; padding:0; box-shadow:none; }
        /* Los fondos de la fila elegida y de los totales tienen que salir en el papel. */
        thead th, tbody tr.elegido td, tbody tr:nth-child(even) td, .totales .final, .marca, .motivo {
            -webkit-print-color-adjust:exact; print-color-adjust:exact;
        }
        table { page-break-inside:avoid; }
    }
    @page { size:A4; margin:14mm; }
</style>
</head>
<body>

<div class="barra">
    <a href="gestion_compras.php"><i class="fas fa-arrow-left"></i> Volver</a>
    <button type="button" onclick="window.print()"><i class="fas fa-print"></i> Descargar / imprimir</button>
</div>

<main class="hoja">

    <?php /* Sin logo: el título a la izquierda y los datos del documento a la
             derecha. */ ?>
    <div class="cabeza">
        <div>
            <h1>Respaldo de decisión de compra</h1>
            <p class="bajada">
                Detalle de las cotizaciones recibidas y del proveedor al que se le compró.
            </p>
        </div>
        <div class="doc-meta">
            <b>Comprobante de compra N° <?= (int)$compra['id'] ?></b><br>
            <?= h($fechaLarga) ?><br>
            Treck S.A.
        </div>
    </div>

    <h2>La compra</h2>
    <div class="datos">
        <div><span>Producto</span><b><?= h($compra['producto']) ?></b></div>
        <div><span>Cantidad</span><b><?= number_format($cantidad, 0, ',', '.') ?></b></div>
        <div><span>Proveedor</span><b><?= $proveedorFinal !== '' ? h($proveedorFinal) : '<span class="sin">sin definir</span>' ?></b></div>
        <div><span>N° cotización</span><b><?= trim((string)$compra['numero_cotizacion']) !== '' ? h($compra['numero_cotizacion']) : '<span class="sin">—</span>' ?></b></div>
        <div><span>Usuario final</span><b><?= trim((string)$compra['usuario']) !== '' ? h($compra['usuario']) : '<span class="sin">sin asignar</span>' ?></b></div>
        <div><span>Fecha</span><b><?= h(fechaGc((string)$compra['fecha'])) ?></b></div>
    </div>

    <h2>Cotizaciones recibidas<?= $cotizaciones ? ' (' . count($cotizaciones) . ')' : '' ?></h2>
    <?php if (!$cotizaciones): ?>
        <p class="bajada" style="margin:0">
            Esta compra todavía no tiene cotizaciones cargadas en el anexo.
        </p>
    <?php else: ?>
        <table>
            <thead>
                <tr>
                    <th style="width:34%">Proveedor</th>
                    <th style="width:20%">N° cotización</th>
                    <th style="width:18%" class="der">Precio neto</th>
                    <th style="width:16%" class="der">Diferencia</th>
                    <th style="width:12%"></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($cotizaciones as $c):
                $esElegida = (int)($c['elegida'] ?? 0) === 1;
                $p = $c['precio'] === null ? null : (float)$c['precio'];
                $dif = ($p !== null && $precioElegido !== null) ? $p - $precioElegido : null;
            ?>
                <tr class="<?= $esElegida ? 'elegido' : '' ?>">
                    <td><?= h($c['proveedor']) ?></td>
                    <td><?= trim((string)$c['numero_cotizacion']) !== '' ? h($c['numero_cotizacion']) : '<span class="sin">—</span>' ?></td>
                    <td class="der"><?= $p === null ? '<span class="sin">—</span>' : h(moneyGc($p)) ?></td>
                    <td class="der">
                        <?php if ($dif === null): ?>
                            <span class="sin">—</span>
                        <?php elseif (abs($dif) < 0.5): ?>
                            <span class="sin">—</span>
                        <?php else: ?>
                            +<?= h(moneyGc($dif)) ?>
                        <?php endif; ?>
                    </td>
                    <td><?= $esElegida ? '<span class="marca">Elegido</span>' : '' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

    <h2>Por qué se le compró a <?= $proveedorFinal !== '' ? h($proveedorFinal) : 'este proveedor' ?></h2>
    <div class="motivo">
        <?php if ($motivo !== ''): ?>
            <?= nl2br(h($motivo)) ?>
        <?php else: ?>
            <span class="vacio">No se escribió un motivo en el anexo de esta compra.</span>
        <?php endif; ?>
    </div>

    <h2>Totales</h2>
    <div class="totales">
        <?php /* El unitario solo aporta cuando se compró más de uno. */ ?>
        <?php if ($cantidad > 1): ?>
            <div><span>Cantidad</span><b><?= number_format($cantidad, 0, ',', '.') ?></b></div>
            <div><span>Precio neto por unidad</span><b><?= $neto === null ? '—' : h(moneyGc($neto)) ?></b></div>
        <?php endif; ?>
        <div><span>Total neto</span><b><?= $totalNeto === null ? '—' : h(moneyGc($totalNeto)) ?></b></div>
        <div><span>IVA 19%</span><b><?= $iva === null ? '—' : h(moneyGc($iva)) ?></b></div>
        <div class="final"><span>Total con IVA</span><b><?= $totalConIva === null ? '—' : h(moneyGc($totalConIva)) ?></b></div>
    </div>

    <div class="pie">
        <span>
            Registrado por <?= h(trim((string)($compra['creado_por'] ?? '')) !== '' ? $compra['creado_por'] : 'Soporte IT') ?>
            · Comprobante generado el <?= h(date('d-m-Y')) ?> a las <?= h(date('H:i')) ?>
        </span>
        <span>Gestión de compras · Treck S.A.</span>
    </div>

</main>
</body>
</html>
