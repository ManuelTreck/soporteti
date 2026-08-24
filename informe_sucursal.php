<?php
require 'conexion.php';
require 'auth.php';

function informeH($valor): string {
    return htmlspecialchars((string)($valor ?? ''), ENT_QUOTES, 'UTF-8');
}

function informeNormalizar($valor): string {
    $valor = mb_strtolower(trim((string)$valor), 'UTF-8');
    $valor = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $valor) ?: $valor;
    $valor = preg_replace('/[^a-z0-9]+/', ' ', $valor);
    return trim((string)preg_replace('/\s+/', ' ', $valor));
}

function informeDato($valor, string $fallback = 'Sin registrar'): string {
    $valor = trim((string)($valor ?? ''));
    if ($valor === '' || strtoupper($valor) === 'NULL' || strtoupper($valor) === 'N/A') return $fallback;
    return $valor;
}

function informeFecha($valor): string {
    $valor = trim((string)($valor ?? ''));
    if ($valor === '') return date('d-m-Y');
    $timestamp = strtotime($valor);
    return $timestamp ? date('d-m-Y', $timestamp) : $valor;
}

function informeColeccion(array $data, string $key): array {
    $items = $data[$key] ?? [];
    if (!is_array($items)) return [];
    return array_values(array_filter($items, 'is_array'));
}

function informeLineas($valor, string $fallback = 'Sin observaciones registradas.'): array {
    $valor = trim((string)($valor ?? ''));
    if ($valor === '') return [$fallback];
    $lineas = preg_split('/\r\n|\r|\n|•|\x{2022}/u', $valor);
    $lineas = array_values(array_filter(array_map('trim', $lineas), static fn($linea) => $linea !== ''));
    return $lineas ?: [$fallback];
}

function informeEsFallback(string $linea): bool {
    return in_array($linea, ['Sin observaciones registradas.', 'Sin requerimientos registrados.', 'Sin registrar'], true);
}

function informeClasificarEquipo(array $equipo): string {
    $tipo = informeNormalizar($equipo['tipo_equipo'] ?? '');
    $nombre = informeNormalizar($equipo['nombre_equipo'] ?? '');
    if (
        strpos($tipo, 'notebook') !== false ||
        strpos($tipo, 'laptop') !== false ||
        preg_match('/(^| )nb( |$)/', $tipo . ' ' . $nombre)
    ) {
        return 'notebook';
    }
    return 'computador';
}

function informeValorPcUtil($valor): bool {
    $valor = informeNormalizar($valor);
    return $valor !== '' && !in_array($valor, ['sin registrar', 'n a', 'null'], true);
}

$sucursal = trim((string)($_GET['sucursal'] ?? ''));
if ($sucursal === '') {
    header('Location: sucursales_infra.php');
    exit;
}

$stmtSucursal = $pdo->prepare("SELECT nombre, zona FROM sucursales WHERE nombre = ? LIMIT 1");
$stmtSucursal->execute([$sucursal]);
$sucursalDb = $stmtSucursal->fetch(PDO::FETCH_ASSOC) ?: [];
$nombreSucursal = informeDato($sucursalDb['nombre'] ?? $sucursal, $sucursal);

$stmtAdmin = $pdo->prepare("SELECT data_json FROM sucursales_infra_admin WHERE sucursal = ? LIMIT 1");
$stmtAdmin->execute([$nombreSucursal]);
$infraRaw = $stmtAdmin->fetchColumn();
$infraAdmin = $infraRaw ? json_decode((string)$infraRaw, true) : [];
if (!is_array($infraAdmin)) $infraAdmin = [];
$informe = isset($infraAdmin['informe_tecnico']) && is_array($infraAdmin['informe_tecnico'])
    ? $infraAdmin['informe_tecnico']
    : [];

$stmtUsuarios = $pdo->prepare("
    SELECT rut, nombre, nombre_equipo, mac_asig
    FROM usuarios
    WHERE sucursal = ?
      AND (bloqueado IS NULL OR TRIM(bloqueado) = '' OR LOWER(TRIM(bloqueado)) IN ('no', '0', 'activo'))
    ORDER BY nombre ASC
");
$stmtUsuarios->execute([$nombreSucursal]);
$usuarios = $stmtUsuarios->fetchAll(PDO::FETCH_ASSOC);

$stmtEquipos = $pdo->prepare("
    SELECT id, nombre_equipo, usuario_asignado, tipo_equipo, estado_equipo, inactivo
    FROM equipos
    WHERE sucursal_usuario = ?
    ORDER BY nombre_equipo ASC
");
$stmtEquipos->execute([$nombreSucursal]);
$equipos = $stmtEquipos->fetchAll(PDO::FETCH_ASSOC);

$stmtImpresoras = $pdo->prepare("
    SELECT modelo, ubicacion_fisica, estado, mal_estado, ip, tipo_uso, fecha_compra, ultimo_contador, vida_util_copias
    FROM impresoras
    WHERE sucursal = ?
    ORDER BY ubicacion_fisica ASC, modelo ASC
");
$stmtImpresoras->execute([$nombreSucursal]);
$impresorasDb = $stmtImpresoras->fetchAll(PDO::FETCH_ASSOC);

/*
   Los equipos de red. Se compara sin tildes ni mayúsculas y aceptando los otros
   nombres de la casa matriz: la sucursal se llama "Santiago" en su tabla, pero los
   equipos están cargados como "Casa Matriz" (y algunos como "Santa Rosa", por la
   dirección). Con la comparación exacta que había antes, el informe de esa
   sucursal salía sin ningún equipo de red.
*/
$nombresDeEstaSucursal = [$nombreSucursal];
$claveSucursalRed = mb_strtolower(trim($nombreSucursal), 'UTF-8');
$claveSucursalRed = strtr($claveSucursalRed, ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ñ'=>'n']);
if (in_array($claveSucursalRed, ['santiago', 'casa matriz', 'santa rosa'], true)) {
    $nombresDeEstaSucursal = ['Santiago', 'Casa Matriz', 'Santa Rosa', 'Treck Sta Rosa'];
}

$marcas = implode(',', array_fill(0, count($nombresDeEstaSucursal), '?'));
$stmtRed = $pdo->prepare("
    SELECT id, nombre, tipo_equipo, marca, modelo, numero_serie, firmware, ip_gestion, observaciones
    FROM redes_equipos
    WHERE LOWER(TRIM(sucursal)) IN (" . implode(',', array_fill(0, count($nombresDeEstaSucursal), 'LOWER(TRIM(?))')) . ")
    ORDER BY nivel ASC, tipo_equipo ASC, nombre ASC, id ASC
");
$stmtRed->execute($nombresDeEstaSucursal);
$equiposRed = $stmtRed->fetchAll(PDO::FETCH_ASSOC);

$revisionPc = isset($infraAdmin['pc_revision']) && is_array($infraAdmin['pc_revision'])
    ? $infraAdmin['pc_revision']
    : [];
$pcExcluidos = isset($infraAdmin['pc_excluidos']) && is_array($infraAdmin['pc_excluidos'])
    ? array_fill_keys(array_map('strval', $infraAdmin['pc_excluidos']), true)
    : [];
$pcExtras = isset($infraAdmin['pc_extras']) && is_array($infraAdmin['pc_extras'])
    ? array_values(array_filter($infraAdmin['pc_extras'], 'is_array'))
    : [];
$rutsCambio = [];
foreach ($revisionPc as $rut => $estado) {
    if ($estado === 'cambio') $rutsCambio[(string)$rut] = true;
}

$totalNotebook = 0;
$totalComputadores = 0;
$renovarNotebook = 0;
$renovarComputadores = 0;
$equiposPorNombre = [];
$equiposPorUsuario = [];
foreach ($equipos as $equipo) {
    $nombreEquipoKey = informeNormalizar($equipo['nombre_equipo'] ?? '');
    $usuarioEquipoKey = informeNormalizar($equipo['usuario_asignado'] ?? '');
    if ($nombreEquipoKey !== '') $equiposPorNombre[$nombreEquipoKey] = $equipo;
    if ($usuarioEquipoKey !== '') $equiposPorUsuario[$usuarioEquipoKey] = $equipo;
}

$cambiosSinPc = 0;
foreach ($usuarios as $usuario) {
    $rut = trim((string)($usuario['rut'] ?? ''));
    if ($rut !== '' && isset($pcExcluidos[$rut])) continue;
    $nombreUsuarioKey = informeNormalizar($usuario['nombre'] ?? '');
    $nombreEquipoKey = informeNormalizar($usuario['nombre_equipo'] ?? '');
    $equipo = $equiposPorNombre[$nombreEquipoKey]
        ?? $equiposPorUsuario[$nombreUsuarioKey]
        ?? null;
    $tienePc =
        is_array($equipo)
        || informeValorPcUtil($usuario['nombre_equipo'] ?? '')
        || informeValorPcUtil($usuario['mac_asig'] ?? '');

    if (!$tienePc) {
        if (isset($rutsCambio[$rut])) $cambiosSinPc++;
        continue;
    }

    $equipoParaClasificar = is_array($equipo)
        ? $equipo
        : ['nombre_equipo' => $usuario['nombre_equipo'] ?? '', 'tipo_equipo' => ''];
    $categoria = informeClasificarEquipo($equipoParaClasificar);
    if ($categoria === 'notebook') $totalNotebook++;
    else $totalComputadores++;

    if (!isset($rutsCambio[$rut])) continue;
    if ($categoria === 'notebook') $renovarNotebook++;
    else $renovarComputadores++;
}
$renovarComputadores += $cambiosSinPc;
foreach ($pcExtras as $extraPc) {
    $nombreExtraPc = trim((string)($extraPc['nombre'] ?? ''));
    if ($nombreExtraPc === '') continue;
    $tipoExtraPc = informeNormalizar($extraPc['tipo'] ?? 'computador');
    $esNotebookExtra = strpos($tipoExtraPc, 'notebook') !== false || strpos($tipoExtraPc, 'laptop') !== false;
    if ($esNotebookExtra) $totalNotebook++;
    else $totalComputadores++;
    if (($extraPc['revision'] ?? '') === 'cambio') {
        if ($esNotebookExtra) $renovarNotebook++;
        else $renovarComputadores++;
    }
}

if (isset($infraAdmin['pc_total_notebook'])) $totalNotebook = max(0, (int)$infraAdmin['pc_total_notebook']);
if (isset($infraAdmin['pc_total_computador'])) $totalComputadores = max(0, (int)$infraAdmin['pc_total_computador']);
if (isset($infraAdmin['pc_renovar_notebook'])) $renovarNotebook = max(0, (int)$infraAdmin['pc_renovar_notebook']);
if (isset($infraAdmin['pc_renovar_computador'])) $renovarComputadores = max(0, (int)$infraAdmin['pc_renovar_computador']);

$impresionItems = [];
foreach ($impresorasDb as $impresora) {
    $vidaCopias = (int)($impresora['vida_util_copias'] ?? 0);
    $contadorImp = (int)($impresora['ultimo_contador'] ?? 0);
    $vidaPct = $vidaCopias > 0 ? min(100, max(0, (int)round($contadorImp / $vidaCopias * 100))) . '%' : '';
    $impresionItems[] = [
        'nombre' => informeDato($impresora['modelo'] ?? '', 'Impresora'),
        'tipo' => trim((string)($impresora['tipo_uso'] ?? '')),
        'ubicacion' => informeDato($impresora['ubicacion_fisica'] ?? '', ''),
        'estado' => informeDato($impresora['estado'] ?? '', (int)($impresora['mal_estado'] ?? 0) === 1 ? 'Revisar' : 'Operativa'),
        'ip' => informeDato($impresora['ip'] ?? '', ''),
        'fecha_compra' => trim((string)($impresora['fecha_compra'] ?? '')),
        'vida_util' => $vidaPct,
    ];
}
$impresorasEnUso = array_values(array_filter($impresionItems, static function($item) {
    $estado = informeNormalizar($item['estado'] ?? '');
    return strpos($estado, 'inactiv') === false && strpos($estado, 'baja') === false;
}));
$modelosImpresoras = [];
foreach ($impresorasEnUso as $item) {
    $modelo = informeDato($item['nombre'] ?? '', '');
    if ($modelo !== '') $modelosImpresoras[informeNormalizar($modelo)] = $modelo;
}

$wifiItems = informeColeccion($infraAdmin, 'wifi_items');
if (!$wifiItems) {
    foreach ($equiposRed as $red) {
        $tipo = informeNormalizar($red['tipo_equipo'] ?? '');
        /* "Punto de acceso" es como los llama el inventario de red. Antes solo se
           buscaban "wifi", "unifi", "access point" y la palabra "ap", así que los
           puntos de acceso cargados no entraban al informe. */
        $esPuntoDeAcceso = strpos($tipo, 'punto de acceso') !== false
            || strpos($tipo, 'access point') !== false
            || strpos($tipo, 'wifi') !== false
            || strpos($tipo, 'unifi') !== false
            || preg_match('/(^| )ap( |$)/', $tipo);
        if (!$esPuntoDeAcceso) continue;

        /* En el inventario el nombre del equipo dice dónde está puesto
           ("PASILLO 6 INICIO KL") y observaciones de qué switch y puerto cuelga. */
        $nombreDelAp = trim((string)($red['nombre'] ?? ''));
        $wifiItems[] = [
            'nombre' => informeDato($nombreDelAp, 'Red WiFi'),
            'tipo' => informeDato($red['tipo_equipo'] ?? '', ''),
            'modelo' => informeDato(preg_replace('/\s+/', ' ', trim((string)($red['marca'] ?? '') . ' ' . (string)($red['modelo'] ?? ''))), ''),
            'ssid' => '',
            'proposito' => '',
            'calidad' => informeDato($red['firmware'] ?? '', ''),
            'ubicacion' => informeDato($nombreDelAp, ''),
            'estado' => informeDato($red['observaciones'] ?? '', ''),
        ];
    }
}

$fechaVisita = informeFecha($informe['fecha_visita'] ?? '');
$preparadoPor = informeDato($informe['preparado_por'] ?? '', 'Informática Treck');
$pcProblemas = informeLineas($informe['pc_problemas'] ?? '');
$pcPerifericos = informeLineas($informe['pc_perifericos'] ?? '');
$pcRequerimiento = informeDato($informe['pc_requerimiento'] ?? '', 'Sin requerimientos registrados.');

$puntosRedTotal = max(0, (int)($informe['puntos_red_total'] ?? 0));
$puntosRedNoOperativos = max(0, (int)($informe['puntos_red_no_operativos'] ?? 0));
$puntosElectricosTotal = max(0, (int)($informe['puntos_electricos_total'] ?? 0));
$puntosElectricosNoOperativos = max(0, (int)($informe['puntos_electricos_no_operativos'] ?? 0));
$redRequerimiento = informeDato($informe['red_requerimiento'] ?? '', 'Sin requerimientos registrados.');
$redSwitches = trim((string)($informe['switches'] ?? $infraAdmin['switches'] ?? ''));
$redBocas = trim((string)($informe['bocas'] ?? $infraAdmin['bocas'] ?? ''));
$camarasProblemas = informeLineas($informe['camaras_problemas'] ?? '');
$camarasRequerimiento = informeDato($informe['camaras_requerimiento'] ?? $infraAdmin['camaras_requerimiento'] ?? '', 'Sin requerimientos registrados.');
$observaciones = informeLineas($informe['observaciones'] ?? $infraAdmin['observaciones'] ?? '');
$wifiRequerimiento = informeDato($informe['wifi_requerimiento'] ?? '', 'Sin requerimientos registrados.');
$wifiProblemas = informeLineas($informe['wifi_problemas'] ?? '');

$impresionProblemas = informeLineas($informe['impresion_problemas'] ?? '');
$impresionRequerimiento = informeDato($informe['impresion_requerimiento'] ?? '', 'Sin requerimientos registrados.');
$impresionJustificacion = informeDato($informe['impresion_justificacion'] ?? '', 'Sin justificación registrada.');
$impresionInsumos = informeDato($informe['impresion_insumos'] ?? '', 'Sin observaciones registradas.');
$impresionRespaldo = informeDato($informe['impresion_respaldo'] ?? '', 'Sin observaciones registradas.');
$impresionEscaner = informeDato($informe['impresion_escaner'] ?? '', 'Sin observaciones registradas.');

$pocketTotal = max(0, (int)($informe['pocket_total'] ?? 0));
$pocketOperativas = max(0, (int)($informe['pocket_operativas'] ?? 0));
$pocketDanadas = informeDato($informe['pocket_danadas'] ?? '', '0');
$pocketUtilizacion = informeDato($informe['pocket_utilizacion'] ?? '', 'Sin observaciones registradas.');

$totalRenovacion = $renovarNotebook + $renovarComputadores;
$conclusionComputacion = informeDato(
    $informe['conclusion_computacion'] ?? '',
    $totalRenovacion > 0
        ? 'Compra/Envío de ' . $totalRenovacion . ' computador(es) nuevo(s) para ' . $nombreSucursal . '.'
        : 'Sin renovación de computadores solicitada.'
);
$conclusionRed = informeDato(
    $informe['conclusion_red'] ?? '',
    ($puntosRedNoOperativos + $puntosElectricosNoOperativos) > 0
        ? 'Instalación o reparación de ' . $puntosRedNoOperativos . ' punto(s) de red y ' . $puntosElectricosNoOperativos . ' punto(s) eléctrico(s).'
        : $redRequerimiento
);
$conclusionWifi = informeDato($informe['conclusion_wifi'] ?? '', $wifiRequerimiento);
$conclusionImpresion = informeDato(
    $informe['conclusion_impresion'] ?? '',
    !informeEsFallback($impresionRequerimiento)
        ? $impresionRequerimiento
        : (!informeEsFallback($impresionJustificacion) ? $impresionJustificacion : 'Sin acciones de impresión solicitadas.')
);

$autoprint = isset($_GET['autoprint']) && $_GET['autoprint'] === '1';
$cleanPreview = isset($_GET['preview']) && $_GET['preview'] === '1';
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Informe técnico TI - <?= informeH($nombreSucursal) ?></title>
    <style>
        :root{--navy:#1f416d;--blue:#2a72b8;--line:#c9d6e5;--page:#f3f5f8;--text:#333;--red:#c51d1d}
        *{box-sizing:border-box}
        body{margin:0;background:#dfe4ea;color:var(--text);font-family:Arial,Helvetica,sans-serif}
        .report-toolbar{position:sticky;top:0;z-index:20;min-height:64px;padding:10px 22px;background:#111;display:flex;align-items:center;justify-content:space-between;gap:16px;box-shadow:0 5px 18px rgba(0,0,0,.25)}
        .report-toolbar strong{color:#fff;font-size:15px}.report-toolbar span{display:block;margin-top:3px;color:#aeb7c5;font-size:11px;font-weight:700}
        .report-toolbar-actions{display:flex;align-items:center;gap:8px}
        .report-toolbar a,.report-toolbar button{height:38px;padding:0 14px;border:0;border-radius:6px;display:inline-flex;align-items:center;justify-content:center;background:#30343a;color:#fff;text-decoration:none;font-size:11px;font-weight:900;text-transform:uppercase;cursor:pointer}
        .report-toolbar button{background:#ffc107;color:#111}
        .report-page{width:210mm;margin:14px auto;background:var(--page);padding:14mm 15mm;box-shadow:0 8px 28px rgba(20,31,46,.18)}
        .report-page + .report-page{margin-top:0;padding-top:4mm}
        .report-page.first{padding-top:0}
        .report-cover{height:47mm;margin:0 -15mm 7mm;padding:11mm 5mm 7mm;background:var(--navy);color:#fff;border-bottom:1.5mm solid #d5e0ec}
        .report-cover h1{margin:0 0 7mm;font-size:20pt;line-height:1.05;letter-spacing:.2px}
        .cover-table{width:100%;border-collapse:collapse;color:#fff;font-size:10pt}
        .cover-table td{width:50%;height:9mm;padding:1.5mm 2mm;border:1px solid #d1deeb;vertical-align:middle}
        .cover-table b{display:inline-block;min-width:31mm;margin-right:2mm;font-weight:800}.cover-table span{color:#dce6f1}
        .report-block{margin-bottom:4mm;padding:4mm 5mm 5mm;background:#fff;border-left:1mm solid var(--blue)}
        .report-block h2{break-after:avoid}
        .report-block h2{margin:0 0 4mm;padding-bottom:2.5mm;border-bottom:1px solid #d7e0ea;color:var(--navy);font-size:14pt;line-height:1.15}
        .report-block h3{margin:4mm 0 2mm;color:var(--blue);font-size:11pt}
        .report-block p{margin:0 0 3mm;font-size:10.5pt;line-height:1.45}
        .intro-list,.bullet-list,.conclusion-list{margin:1.5mm 0 0;padding-left:6mm}
        .intro-list li,.bullet-list li,.conclusion-list li{margin:0 0 2mm;font-size:10.5pt;line-height:1.35}
        .muted-item{color:#687b94;font-style:italic}
        .metric-table,.wifi-table,.simple-table{width:100%;border-collapse:collapse;margin:0 0 3mm;font-size:10pt;break-inside:avoid}
        .metric-table th,.metric-table td,.wifi-table th,.wifi-table td,.simple-table th,.simple-table td{padding:3mm;border:1px solid var(--line);text-align:left;vertical-align:top}
        .metric-table th,.wifi-table th,.simple-table th{background:#f8fafc;color:var(--navy);font-weight:800}
        .metric-table th:first-child{width:45%}.metric-table th:nth-child(2){width:25%}
        .wifi-table th:first-child{width:31%}.wifi-table th:nth-child(2){width:19%}
        .callout{margin-top:3mm;padding:3mm 4mm;border:1px solid #ff7070;background:#fff0f0;font-size:10pt;line-height:1.4}
        .callout strong{color:var(--red)}
        .callout.blue{border-color:#a9cff8;background:#eef6ff}.callout.blue strong{color:#333}
        .status-line{margin:0 0 2mm!important;padding-left:4mm}.status-line strong{font-weight:800}.bad-value{color:var(--red);font-weight:800}
        .label-line{margin-bottom:2mm!important}.label-line strong{font-weight:800}
        .conclusion-list{padding-left:7mm}.conclusion-list li{padding-left:1mm}
        .report-page.page-four{padding-top:9mm}
        @media screen and (max-width:900px){
            .report-page{width:100%;min-height:0;margin:0;padding:28px 22px;box-shadow:none}
            .report-cover{height:auto;margin:-28px -22px 24px;padding:28px 22px 24px}
            .cover-table td{display:block;width:100%;height:auto}
            .report-toolbar{position:relative;align-items:flex-start;flex-direction:column}.report-toolbar-actions{width:100%}.report-toolbar a,.report-toolbar button{flex:1}
        }
        @page{size:A4;margin:12mm}
        @media print{
            html,body{background:#fff;print-color-adjust:exact;-webkit-print-color-adjust:exact}
            .report-toolbar{display:none!important}
            .report-page,.report-page.first,.report-page.page-four{width:auto;margin:0;padding:0;box-shadow:none;background:#fff}
            .report-cover{margin:0 0 6mm}
            .report-block{margin-bottom:4mm}
        }
    </style>
</head>
<body>
    <?php if (!$cleanPreview): ?>
        <div class="report-toolbar">
            <div>
                <strong>Informe de <?= informeH($nombreSucursal) ?></strong>
                <span>Vista previa de la plantilla reutilizable</span>
            </div>
            <div class="report-toolbar-actions">
                <a href="sucursales_infra.php?sucursal=<?= rawurlencode($nombreSucursal) ?>">Volver</a>
                <button type="button" onclick="window.print()">Exportar / Guardar PDF</button>
            </div>
        </div>
    <?php endif; ?>

    <section class="report-page first" id="pagina-1">
        <header class="report-cover">
            <h1>Informe de Levantamiento Técnico TI</h1>
            <table class="cover-table">
                <tr>
                    <td><b>Empresa:</b><span>Treck S.A.</span></td>
                    <td><b>Fecha de Visita:</b><span><?= informeH($fechaVisita) ?></span></td>
                </tr>
                <tr>
                    <td><b>Sucursal:</b><span><?= informeH($nombreSucursal) ?></span></td>
                    <td><b>Preparado por:</b><span><?= informeH($preparadoPor) ?></span></td>
                </tr>
            </table>
        </header>

        <article class="report-block">
            <h2>Levantamiento de Infraestructura Tecnológica</h2>
            <p>En este informe se detallan las fallas detectadas en la sucursal <strong><?= informeH($nombreSucursal) ?></strong> respecto a infraestructura tecnológica, con el propósito de mejorar los siguientes aspectos:</p>
            <ul class="intro-list">
                <li>Estado de Computadores.</li>
                <li>Estado de Impresoras.</li>
                <li>Infraestructura de Red.</li>
                <li>Conectividad Inalámbrica WIFI.</li>
            </ul>
        </article>

        <article class="report-block">
            <h2>1. Inventario y Estado de Equipos de Computación</h2>
            <table class="metric-table">
                <thead><tr><th>Métrica</th><th>Cantidad</th><th>Cantidad a renovar</th></tr></thead>
                <tbody>
                    <tr><td>Total Notebook</td><td><?= $totalNotebook ?></td><td><strong><?= $renovarNotebook ?></strong></td></tr>
                    <tr><td>Total Computadores</td><td><?= $totalComputadores ?></td><td><strong><?= $renovarComputadores ?></strong></td></tr>
                </tbody>
            </table>

            <h3>Problemas Detectados (Hardware/Rendimiento)</h3>
            <ul class="bullet-list">
                <?php foreach ($pcProblemas as $linea): ?>
                    <li class="<?= informeEsFallback($linea) ? 'muted-item' : '' ?>"><?= informeH($linea) ?></li>
                <?php endforeach; ?>
            </ul>

            <h3>Estado de Periféricos</h3>
            <ul class="bullet-list">
                <?php foreach ($pcPerifericos as $linea): ?>
                    <li class="<?= informeEsFallback($linea) ? 'muted-item' : '' ?>"><?= informeH($linea) ?></li>
                <?php endforeach; ?>
            </ul>

            <?php if (!informeEsFallback($pcRequerimiento)): ?><div class="callout"><strong>Requerimiento:</strong> <?= informeH($pcRequerimiento) ?></div><?php endif; ?>
        </article>
    </section>

    <section class="report-page" id="pagina-2">
        <article class="report-block">
            <h2>2. Infraestructura de Red</h2>
            <p>Estado de Puntos de Red y Puntos Eléctricos en puestos de trabajo.</p>
            <p class="status-line"><strong>Puntos de red:</strong> <span class="bad-value"><?= $puntosRedNoOperativos ?> no operativo(s)</span></p>
            <p class="status-line"><strong>Puntos eléctricos:</strong> <span class="bad-value"><?= $puntosElectricosNoOperativos ?> no operativo(s)</span></p>
            <?php if (!informeEsFallback($redRequerimiento)): ?><div class="callout"><strong>Requerimiento:</strong> <?= informeH($redRequerimiento) ?></div><?php endif; ?>
        </article>

        <article class="report-block">
            <h2>3. Conectividad Inalámbrica (Wi-Fi)</h2>
            <h3>Problemas Detectados (Calidad WIFI/Alcance de WIFI)</h3>
            <ul class="bullet-list">
                <?php foreach ($wifiProblemas as $linea): ?>
                    <li class="<?= informeEsFallback($linea) ? 'muted-item' : '' ?>"><?= informeH($linea) ?></li>
                <?php endforeach; ?>
            </ul>
            <?php if (!informeEsFallback($wifiRequerimiento)): ?><div class="callout"><strong>Requerimiento:</strong> <?= informeH($wifiRequerimiento) ?></div><?php endif; ?>
        </article>
    </section>

    <section class="report-page" id="pagina-3">
        <article class="report-block">
            <h2>4. Impresión y Escáner</h2>
            <table class="simple-table">
                <thead><tr><th>Tipo impresora</th><th>Años Antigüedad</th><th>Vida útil</th></tr></thead>
                <tbody>
                    <?php if ($impresionItems): ?>
                        <?php foreach ($impresionItems as $imp): ?>
                            <?php
                                $fcImp = trim((string)($imp['fecha_compra'] ?? ''));
                                $anioImp = preg_match('/(\d{4})/', $fcImp, $mImp) ? (int)$mImp[1] : 0;
                                $aniosImp = ($anioImp > 1990 && $anioImp <= (int)date('Y')) ? ((int)date('Y') - $anioImp) : null;
                            ?>
                            <tr>
                                <td><?= informeH(informeDato($imp['tipo'] ?? '', 'Sin registrar')) ?></td>
                                <td><?= $aniosImp !== null ? ($aniosImp . ' año' . ($aniosImp === 1 ? '' : 's')) : 'Sin registrar' ?></td>
                                <td><?= informeH(informeDato($imp['vida_util'] ?? '', 'Sin registrar')) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr><td>Sin registrar</td><td>Sin registrar</td><td>Sin registrar</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>

            <h3>Estado y Problemas Frecuentes</h3>
            <ul class="bullet-list">
                <?php foreach ($impresionProblemas as $linea): ?>
                    <li class="<?= informeEsFallback($linea) ? 'muted-item' : '' ?>"><?= informeH($linea) ?></li>
                <?php endforeach; ?>
            </ul>

            <?php if (!informeEsFallback($impresionRequerimiento)): ?><div class="callout"><strong>Requerimiento:</strong> <?= informeH($impresionRequerimiento) ?></div><?php endif; ?>
        </article>

        <article class="report-block">
            <h2>5. Cámaras de Seguridad</h2>
            <h3>Problemas Detectados</h3>
            <ul class="bullet-list">
                <?php foreach ($camarasProblemas as $linea): ?>
                    <li class="<?= informeEsFallback($linea) ? 'muted-item' : '' ?>"><?= informeH($linea) ?></li>
                <?php endforeach; ?>
            </ul>
            <?php if (!informeEsFallback($camarasRequerimiento)): ?><div class="callout"><strong>Requerimiento:</strong> <?= informeH($camarasRequerimiento) ?></div><?php endif; ?>
        </article>
    </section>

    <section class="report-page page-four" id="pagina-4">
        <article class="report-block">
            <h2>6. Observaciones y Nuevos Requerimientos</h2>
            <h3>Requerimientos de sucursal</h3>
            <ul class="bullet-list">
                <?php foreach ($observaciones as $linea): ?>
                    <li class="<?= informeEsFallback($linea) ? 'muted-item' : '' ?>"><?= informeH($linea) ?></li>
                <?php endforeach; ?>
            </ul>
        </article>
    </section>

    <?php if ($autoprint): ?>
        <script>window.addEventListener('load',function(){setTimeout(function(){window.print();},300);});</script>
    <?php endif; ?>
</body>
</html>
