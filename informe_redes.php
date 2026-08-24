<?php
require 'conexion.php';
require 'auth.php';
// Obtener lista de sucursales para el filtro
$stmt_suc = $pdo->query("SELECT nombre FROM sucursales ORDER BY orden ASC");
$sucursales_db = $stmt_suc->fetchAll(PDO::FETCH_ASSOC);

// Determinar la sucursal a analizar (Por defecto vacía para forzar selección)
$sucursal_actual = $_GET['sucursal'] ?? '';

// Inicializar variables
$enlaces = [];
$cores = [];
$switches = [];
$equipos_finales = [];
$impresoras = [];
$fijos = [];
$celulares = [];

$total_pcs = 0;
$total_notes = 0;
$total_enlaces = 0;
$total_cores = 0;
$total_switches = 0;
$total_impresoras = 0;
$total_fijos = 0;
$total_celulares = 0;
$total_capa4 = 0;

// Solo ejecutar consultas si se ha seleccionado una sucursal
if (!empty($sucursal_actual)) {
    // 1. OBTENER ENLACES (NIVEL 1)
    $stmt_enl = $pdo->prepare("SELECT * FROM redes_enlaces WHERE sucursal = ?");
    $stmt_enl->execute([$sucursal_actual]);
    $enlaces = $stmt_enl->fetchAll(PDO::FETCH_ASSOC);

    // 2. OBTENER HARDWARE CORE (NIVEL 2)
    $stmt_core = $pdo->prepare("SELECT * FROM redes_equipos WHERE sucursal = ? AND nivel = 2");
    $stmt_core->execute([$sucursal_actual]);
    $cores = $stmt_core->fetchAll(PDO::FETCH_ASSOC);

    // 3. OBTENER SWITCHES/DISTRIBUCIÓN (NIVEL 3)
    $stmt_sw = $pdo->prepare("SELECT * FROM redes_equipos WHERE sucursal = ? AND nivel = 3");
    $stmt_sw->execute([$sucursal_actual]);
    $switches = $stmt_sw->fetchAll(PDO::FETCH_ASSOC);

    // 4. OBTENER EQUIPOS FINALES DETALLADOS (NIVEL 4)
    $filtro_eq_activo = "(e.inactivo = 'N' OR e.inactivo = 'No' OR e.inactivo IS NULL) AND (e.estado_equipo != 'De Baja' OR e.estado_equipo IS NULL)";

    $stmt_eq = $pdo->prepare("
        SELECT e.mac, e.nombre_equipo, e.tipo_equipo, u.nombre as usuario 
        FROM equipos e 
        INNER JOIN usuarios u ON e.mac = u.mac_asig 
        WHERE u.sucursal = ? AND $filtro_eq_activo
    ");
    $stmt_eq->execute([$sucursal_actual]);
    $equipos_finales = $stmt_eq->fetchAll(PDO::FETCH_ASSOC);

    foreach($equipos_finales as $eq) {
        $tipo = strtolower($eq['tipo_equipo']);
        if (strpos($tipo, 'note') !== false || strpos($tipo, 'lap') !== false || strpos($tipo, 'mac') !== false) {
            $total_notes++;
        } else {
            $total_pcs++;
        }
    }

    $stmt_print = $pdo->prepare("SELECT id, modelo, ubicacion FROM impresoras WHERE sucursal = ? AND estado != 'De Baja'");
    $stmt_print->execute([$sucursal_actual]);
    $impresoras = $stmt_print->fetchAll(PDO::FETCH_ASSOC);

    $stmt_fijos = $pdo->prepare("SELECT rut, nombre, anexo, numero_fijo FROM usuarios WHERE sucursal = ? AND ((numero_fijo IS NOT NULL AND numero_fijo != '') OR (anexo IS NOT NULL AND anexo != '')) AND (bloqueado = 'No' OR bloqueado IS NULL)");
    $stmt_fijos->execute([$sucursal_actual]);
    $fijos = $stmt_fijos->fetchAll(PDO::FETCH_ASSOC);

    $stmt_cel = $pdo->prepare("SELECT rut, nombre, modelo_celular FROM usuarios WHERE sucursal = ? AND celular IS NOT NULL AND celular != '' AND (bloqueado = 'No' OR bloqueado IS NULL)");
    $stmt_cel->execute([$sucursal_actual]);
    $celulares = $stmt_cel->fetchAll(PDO::FETCH_ASSOC);

    $total_enlaces = count($enlaces);
    $total_cores = count($cores);
    $total_switches = count($switches);
    $total_impresoras = count($impresoras);
    $total_fijos = count($fijos);
    $total_celulares = count($celulares);
    $total_capa4 = $total_pcs + $total_notes + $total_impresoras + $total_fijos + $total_celulares;
}

function acortarNombre($nombre) {
    $partes = explode(' ', trim($nombre));
    if (count($partes) >= 2) return $partes[0] . ' ' . $partes[1];
    return $nombre;
}

$pagina_actual = basename($_SERVER['PHP_SELF']);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Soporte IT - Topología Detallada</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <script type="text/javascript" src="https://unpkg.com/vis-network/standalone/umd/vis-network.min.js"></script>
    
    <style>
        :root { --topbar-bg: #009688; --sidebar-bg: #263238; --bg-color: #ecf0f5; }
        * { margin:0; padding:0; box-sizing: border-box; font-family: 'Segoe UI', sans-serif; }
        body { display: flex; height: 100vh; background: var(--bg-color); overflow: hidden; }
        
        .sidebar { width: 250px; background: var(--sidebar-bg); color: #fff; flex-shrink: 0; display: flex; flex-direction: column; z-index: 10; }
        .sidebar-header { height: 60px; display: flex; align-items: center; justify-content: center; font-weight: bold; font-size: 18px; background: rgba(0,0,0,0.15); }
        .nav-menu { padding-top: 10px; overflow-y: auto; flex: 1; }
        .nav-menu a { display: block; padding: 14px 20px; color: #b8c7ce; text-decoration: none; font-size: 14px; border-left: 4px solid transparent; transition: all 0.2s ease; }
        .nav-menu a i { width: 25px; font-size: 16px; text-align: center; display: inline-block; margin-right: 5px; }
        .nav-menu a:hover, .nav-menu a.active { background: #37474f; color: #fff; border-left-color: var(--topbar-bg); }

        .main-content { flex: 1; display: flex; flex-direction: column; overflow: hidden; }
        .topbar { height: 60px; background: var(--topbar-bg); color: #fff; display: flex; align-items: center; justify-content: space-between; padding: 0 20px; flex-shrink: 0; }
        
        .search-box { position: relative; width: 500px; }
        .search-box input { width: 100%; padding: 10px 15px 10px 40px; border-radius: 20px; border: none; background: rgba(255,255,255,0.2); color: #fff; outline: none; transition: 0.3s; }
        .search-box input:focus { background: rgba(255,255,255,0.3); }
        .search-box i { position: absolute; left: 15px; top: 50%; transform: translateY(-50%); color: rgba(255,255,255,0.8); }
        #results { position: absolute; top: 45px; width: 100%; background: #fff; border-radius: 5px; box-shadow: 0 5px 15px rgba(0,0,0,0.2); z-index: 1000; display: none; max-height: 300px; overflow-y: auto; }
        .item { padding: 10px 15px; border-bottom: 1px solid #eee; cursor: pointer; color: #333; display: flex; justify-content: space-between; font-size: 13px; }
        .item:hover { background: #f4f4f4; }
        
        .page-content { padding: 20px; display: flex; flex-direction: column; height: calc(100vh - 60px); overflow-y: auto; }

        .header-panel { display: flex; justify-content: space-between; align-items: center; background: #fff; padding: 15px 20px; border-radius: 4px; box-shadow: 0 1px 3px rgba(0,0,0,0.1); margin-bottom: 20px; border-top: 3px solid var(--topbar-bg); flex-shrink: 0;}
        .header-panel h2 { color: #333; font-size: 18px; margin: 0; display: flex; align-items: center; gap: 10px; }
        .select-sucursal { padding: 8px 12px; border: 1px solid #ccc; border-radius: 4px; font-size: 14px; font-weight: bold; color: #444; outline: none; min-width: 250px;}

        /* Contenedor del Diagrama y Panel Resumen */
        .network-wrapper { position: relative; width: 100%; flex-grow: 1; display: flex; flex-direction: column; min-height: 600px; }
        #networkDiagram { width: 100%; height: 100%; border: 1px solid #ddd; background: #ffffff; border-radius: 4px; box-shadow: inset 0 0 15px rgba(0,0,0,0.05); }
        
        /* Panel Resumen Flotante */
        .summary-panel {
            position: absolute;
            top: 20px;
            left: 20px;
            background: rgba(255, 255, 255, 0.95);
            border: 2px solid var(--topbar-bg);
            border-radius: 6px;
            padding: 15px;
            box-shadow: 0 4px 15px rgba(0,0,0,0.15);
            z-index: 10;
            min-width: 240px;
        }
        .summary-panel h4 { margin: 0 0 12px 0; color: #333; font-size: 14px; border-bottom: 2px solid #eee; padding-bottom: 8px; display:flex; align-items:center; gap:8px;}
        .summary-panel ul { list-style: none; padding: 0; margin: 0; }
        .summary-panel > ul > li { margin-bottom: 12px; font-size: 13px; color: #444; }
        .badge-layer { background: #e0f2f1; color: var(--topbar-bg); padding: 3px 6px; border-radius: 4px; font-size: 11px; font-weight: bold; margin-right: 8px; border: 1px solid var(--topbar-bg);}
        .sub-list { padding-left: 10px !important; margin-top: 8px !important; border-left: 2px dashed #ccc; margin-left: 18px !important;}
        .sub-list li { font-size: 12px !important; margin-bottom: 6px !important; display: flex; align-items: center; gap: 8px; color: #666;}
        
        /* Mensaje Inicial */
        .empty-state { display: flex; flex-direction: column; align-items: center; justify-content: center; height: 100%; color: #888; text-align: center;}
        .empty-state i { font-size: 60px; color: #ccc; margin-bottom: 15px; }
        
        /* Leyenda de Iconos */
        .leyenda { display: flex; gap: 20px; margin-top: 15px; justify-content: center; flex-wrap: wrap; background: #fff; padding: 10px; border-radius: 4px; box-shadow: 0 1px 3px rgba(0,0,0,0.1); flex-shrink: 0;}
        .leg-item { display: flex; align-items: center; gap: 8px; font-size: 12px; font-weight: bold; color: #555; }
        .leg-item i { font-size: 16px; }
    </style>
</head>
<body>
    
    <!-- Forzar carga de FontAwesome -->
    <div style="font-family: 'Font Awesome 6 Free'; font-weight: 900; position: absolute; visibility: hidden;">.</div>

    <div class="sidebar">
        <div class="sidebar-header">SOPORTE IT</div>
        <div class="nav-menu">
            <a href="index.php" class="<?= ($pagina_actual == 'index.php') ? 'active' : '' ?>"><i class="fas fa-home"></i> Inicio</a>
            <a href="usuarios.php" class="<?= ($pagina_actual == 'usuarios.php') ? 'active' : '' ?>"><i class="fas fa-users"></i> Usuarios</a>
            <a href="impresoras.php" class="<?= ($pagina_actual == 'impresoras.php') ? 'active' : '' ?>"><i class="fas fa-print"></i> Impresoras</a>
            <a href="equipos.php" class="<?= ($pagina_actual == 'equipos.php') ? 'active' : '' ?>"><i class="fas fa-laptop"></i> Equipos</a>
            <a href="remotos.php" class="<?= ($pagina_actual == 'remotos.php') ? 'active' : '' ?>"><i class="fas fa-desktop"></i> Remotos</a>
            <a href="maestro_redes.php" class="<?= ($pagina_actual == 'maestro_redes.php') ? 'active' : '' ?>"><i class="fas fa-server"></i> Maestro Redes</a>
            <a href="informe_redes.php" class="<?= ($pagina_actual == 'informe_redes.php') ? 'active' : '' ?>"><i class="fas fa-network-wired"></i> Análisis de Redes</a>
        </div>
    </div>

    <div class="main-content">
        <div class="topbar">
            <div style="font-weight:600; width:200px;">Visor de Topología</div>
            <div class="search-box">
                <i class="fas fa-search"></i>
                <input type="text" id="q" placeholder="Buscar usuario para ver mapa relacional..." autocomplete="off">
                <div id="results"></div>
            </div>
            <div style="width:200px; text-align:right;"><i class="fas fa-bell"></i></div>
        </div>

        <div class="page-content">
            <div class="header-panel">
                <h2><i class="fas fa-project-diagram" style="color: var(--topbar-bg);"></i> Topología Física: <?= htmlspecialchars($sucursal_actual) ?></h2>
                <form method="GET" action="informe_redes.php" style="margin: 0;">
                    <select name="sucursal" class="select-sucursal" onchange="this.form.submit()">
                        <option value="">-- Seleccionar Sucursal --</option>
                        <?php foreach($sucursales_db as $s): ?>
                            <option value="<?= htmlspecialchars($s['nombre']) ?>" <?= ($s['nombre'] == $sucursal_actual) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($s['nombre']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </form>
            </div>

            <div class="network-wrapper">
                
                <?php if(empty($sucursal_actual)): ?>
                    <div id="networkDiagram" style="display:flex;">
                        <div class="empty-state">
                            <i class="fas fa-network-wired"></i>
                            <h3>Seleccione una sucursal</h3>
                            <p>Utilice el menú desplegable superior para cargar la topología de red.</p>
                        </div>
                    </div>
                <?php else: ?>
                
                    <!-- PANEL FLOTANTE DETALLE DE TOPOLOGÍA -->
                    <div class="summary-panel">
                        <h4><i class="fas fa-list-ul"></i> Detalle de Infraestructura</h4>
                        <ul>
                            <li><span class="badge-layer">Capa 1</span> <b><?= $total_enlaces ?></b> Enlace(s) WAN</li>
                            <li><span class="badge-layer">Capa 2</span> <b><?= $total_cores ?></b> Firewall / Router</li>
                            <li><span class="badge-layer">Capa 3</span> <b><?= $total_switches ?></b> Switch / AP</li>
                            <li><span class="badge-layer">Capa 4</span> <b><?= $total_capa4 ?></b> Equipos Finales
                                <ul class="sub-list">
                                    <?php if($total_pcs > 0): ?><li><i class="fas fa-desktop" style="color:#605ca8; width:15px; text-align:center;"></i> <?= $total_pcs ?> PC(s)</li><?php endif; ?>
                                    <?php if($total_notes > 0): ?><li><i class="fas fa-laptop" style="color:#605ca8; width:15px; text-align:center;"></i> <?= $total_notes ?> Notebook(s)</li><?php endif; ?>
                                    <?php if($total_impresoras > 0): ?><li><i class="fas fa-print" style="color:#666; width:15px; text-align:center;"></i> <?= $total_impresoras ?> Impresora(s)</li><?php endif; ?>
                                    <?php if($total_fijos > 0): ?><li><i class="fas fa-phone" style="color:#e83e8c; width:15px; text-align:center;"></i> <?= $total_fijos ?> Tel. Fijo(s)</li><?php endif; ?>
                                    <?php if($total_celulares > 0): ?><li><i class="fas fa-mobile-alt" style="color:#333; width:15px; text-align:center;"></i> <?= $total_celulares ?> Celular(es)</li><?php endif; ?>
                                </ul>
                            </li>
                        </ul>
                    </div>

                    <!-- DIAGRAMA -->
                    <div id="networkDiagram"></div>
                <?php endif; ?>
            </div>

            <!-- LEYENDA -->
            <div class="leyenda">
                <div class="leg-item"><i class="fas fa-cloud" style="color:#00c0ef;"></i> Nube / WAN</div>
                <div class="leg-item"><i class="fas fa-globe" style="color:#3c8dbc;"></i> Enlace Principal</div>
                <div class="leg-item"><i class="fas fa-shield-alt" style="color:#f39c12;"></i> Router / Firewall</div>
                <div class="leg-item"><i class="fas fa-network-wired" style="color:#00a65a;"></i> Switch / Distribución</div>
                <div class="leg-item"><i class="fas fa-desktop" style="color:#605ca8;"></i> PC Escritorio</div>
                <div class="leg-item"><i class="fas fa-laptop" style="color:#605ca8;"></i> Notebook</div>
                <div class="leg-item"><i class="fas fa-print" style="color:#666;"></i> Impresora</div>
                <div class="leg-item"><i class="fas fa-phone" style="color:#e83e8c;"></i> Teléfono Fijo</div>
                <div class="leg-item"><i class="fas fa-mobile-alt" style="color:#333;"></i> Celular (WiFi)</div>
            </div>
        </div>
    </div>

    <?php if(!empty($sucursal_actual)): ?>
    <script>
        let nodos = [];
        let conexiones = [];
        let targets = [];

        // 1. INYECTAR DATOS DESDE PHP (USANDO json_encode PARA SEGURIDAD)
        nodos.push({ id: 'nube', label: 'INTERNET', group: 'nube', level: 0 });

        // Enlaces (Nivel 1)
        <?php foreach($enlaces as $i => $enl): ?>
            <?php $label_enl = trim($enl['servicio']) . "\n" . trim($enl['velocidad_subida']) . " / " . trim($enl['velocidad_bajada']); ?>
            nodos.push({ id: 'enl_<?= $i ?>', label: <?= json_encode($label_enl) ?>, group: 'enlace', level: 1 });
            conexiones.push({ from: 'nube', to: 'enl_<?= $i ?>', color:{color:'#bbb'} });
        <?php endforeach; ?>

        // Cores / Firewalls (Nivel 2)
        <?php foreach($cores as $i => $core): ?>
            <?php $label_core = trim($core['tipo_equipo']) . "\n" . trim($core['marca']); ?>
            nodos.push({ id: 'core_<?= $i ?>', label: <?= json_encode($label_core) ?>, group: 'core', level: 2 });
            <?php foreach($enlaces as $j => $enl): ?>
                conexiones.push({ from: 'enl_<?= $j ?>', to: 'core_<?= $i ?>', color:{color:'#777'} });
            <?php endforeach; ?>
        <?php endforeach; ?>

        // Switches (Nivel 3)
        <?php foreach($switches as $i => $sw): ?>
            <?php $label_sw = trim($sw['tipo_equipo']) . "\n" . trim($sw['marca']); ?>
            nodos.push({ id: 'sw_<?= $i ?>', label: <?= json_encode($label_sw) ?>, group: 'switch', level: 3 });
            
            <?php if(count($cores) > 0): ?>
                conexiones.push({ from: 'core_0', to: 'sw_<?= $i ?>', color:{color:'#555'} });
            <?php elseif(count($enlaces) > 0): ?>
                conexiones.push({ from: 'enl_0', to: 'sw_<?= $i ?>', color:{color:'#555'} });
            <?php else: ?>
                conexiones.push({ from: 'nube', to: 'sw_<?= $i ?>', color:{color:'#555'} });
            <?php endif; ?>
            
            targets.push('sw_<?= $i ?>');
        <?php endforeach; ?>

        // Determinar destinos si no hay switches
        <?php if(count($switches) == 0 && count($cores) > 0): ?>
            <?php foreach($cores as $i => $core): ?> targets.push('core_<?= $i ?>'); <?php endforeach; ?>
        <?php elseif(count($switches) == 0 && count($cores) == 0 && count($enlaces) > 0): ?>
            <?php foreach($enlaces as $i => $enl): ?> targets.push('enl_<?= $i ?>'); <?php endforeach; ?>
        <?php elseif(count($switches) == 0 && count($cores) == 0 && count($enlaces) == 0): ?>
            targets.push('nube');
        <?php endif; ?>

        let epIndex = 0;
        function getTarget() {
            if(targets.length === 0) return 'nube';
            let t = targets[epIndex % targets.length];
            epIndex++;
            return t;
        }

        // ===============================================
        // NODOS INDIVIDUALES: EQUIPOS FINALES (NIVEL 4)
        // ===============================================
        
        // PCs y Notebooks
        <?php foreach($equipos_finales as $i => $eq): ?>
            <?php 
                $es_note = (stripos($eq['tipo_equipo'], 'note') !== false || stripos($eq['tipo_equipo'], 'lap') !== false || stripos($eq['tipo_equipo'], 'mac') !== false);
                $grupo = $es_note ? 'note' : 'pc';
                $nombre_corto = acortarNombre($eq['usuario']);
                $label_eq = trim($eq['nombre_equipo']) . "\n" . trim($nombre_corto);
            ?>
            nodos.push({ id: 'eq_<?= $i ?>', label: <?= json_encode($label_eq) ?>, group: '<?= $grupo ?>', level: 4 });
            conexiones.push({ from: getTarget(), to: 'eq_<?= $i ?>', color: {color: '#ccc'} });
        <?php endforeach; ?>

        // Impresoras
        <?php foreach($impresoras as $i => $imp): ?>
            <?php $label_imp = trim($imp['ubicacion']) . "\n" . trim($imp['modelo']); ?>
            nodos.push({ id: 'imp_<?= $i ?>', label: <?= json_encode($label_imp) ?>, group: 'print', level: 4 });
            conexiones.push({ from: getTarget(), to: 'imp_<?= $i ?>', color: {color: '#ccc'} });
        <?php endforeach; ?>

        // Teléfonos Fijos
        <?php foreach($fijos as $i => $fijo): ?>
            <?php 
                $nombre_corto = acortarNombre($fijo['nombre']);
                $val = $fijo['anexo'] ? 'Ext: '.$fijo['anexo'] : $fijo['numero_fijo'];
                $label_fijo = trim($nombre_corto) . "\n" . trim($val); 
            ?>
            nodos.push({ id: 'fijo_<?= $i ?>', label: <?= json_encode($label_fijo) ?>, group: 'phone', level: 4 });
            conexiones.push({ from: getTarget(), to: 'fijo_<?= $i ?>', color: {color: '#ccc'} });
        <?php endforeach; ?>

        // Celulares
        <?php foreach($celulares as $i => $cel): ?>
            <?php 
                $nombre_corto = acortarNombre($cel['nombre']);
                $label_cel = trim($nombre_corto) . "\nCelular"; 
            ?>
            nodos.push({ id: 'cel_<?= $i ?>', label: <?= json_encode($label_cel) ?>, group: 'cel', level: 4 });
            conexiones.push({ from: getTarget(), to: 'cel_<?= $i ?>', dashes: true, color: {color: '#ddd'} });
        <?php endforeach; ?>

        // 2. RENDERIZAR CON VIS.JS
        document.fonts.ready.then(function () {
            const container = document.getElementById('networkDiagram');
            const data = {
                nodes: new vis.DataSet(nodos),
                edges: new vis.DataSet(conexiones)
            };
            
            const options = {
                groups: {
                    nube:   { shape: 'icon', icon: { face: '"Font Awesome 6 Free"', code: '\uf0c2', size: 65, color: '#00c0ef', weight: '900' } },
                    enlace: { shape: 'icon', icon: { face: '"Font Awesome 6 Free"', code: '\uf0ac', size: 45, color: '#3c8dbc', weight: '900' } },
                    core:   { shape: 'icon', icon: { face: '"Font Awesome 6 Free"', code: '\uf132', size: 55, color: '#f39c12', weight: '900' } },
                    switch: { shape: 'icon', icon: { face: '"Font Awesome 6 Free"', code: '\uf6ff', size: 50, color: '#00a65a', weight: '900' } },
                    pc:     { shape: 'icon', icon: { face: '"Font Awesome 6 Free"', code: '\uf108', size: 35, color: '#605ca8', weight: '900' } },
                    note:   { shape: 'icon', icon: { face: '"Font Awesome 6 Free"', code: '\uf109', size: 35, color: '#605ca8', weight: '900' } },
                    print:  { shape: 'icon', icon: { face: '"Font Awesome 6 Free"', code: '\uf02f', size: 30, color: '#666666', weight: '900' } },
                    phone:  { shape: 'icon', icon: { face: '"Font Awesome 6 Free"', code: '\uf095', size: 30, color: '#e83e8c', weight: '900' } },
                    cel:    { shape: 'icon', icon: { face: '"Font Awesome 6 Free"', code: '\uf3cd', size: 30, color: '#333333', weight: '900' } }
                },
                layout: {
                    hierarchical: {
                        direction: 'UD', 
                        sortMethod: 'directed',
                        levelSeparation: 130, 
                        nodeSpacing: 110,      
                        treeSpacing: 150
                    }
                },
                physics: {
                    enabled: false // <-- CLAVE: Desactiva la física tras el dibujado inicial para evitar que el canvas repela los nodos eternamente y cause scroll
                },
                nodes: {
                    font: { size: 11, color: '#444', face: 'Segoe UI', multi: 'html' },
                    margin: 10
                },
                edges: {
                    width: 2,
                    smooth: {
                        type: 'cubicBezier',
                        forceDirection: 'vertical',
                        roundness: 0.4
                    }
                },
                interaction: {
                    hover: true,
                    zoomView: true,
                    dragView: true
                }
            };

            const network = new vis.Network(container, data, options);
            
            // Forzamos un ajuste de cámara para centrar el diagrama al terminar de renderizar
            network.once("afterDrawing", function() {
                network.fit({
                    animation: { duration: 500, easingFunction: "easeInOutQuad" }
                });
            });
        });
    </script>
    <?php endif; ?>

    <script>
        // AUTOCOMPLETADO GLOBAL (TOPBAR)
        const q = document.getElementById('q');
        const res = document.getElementById('results');

        q.addEventListener('input', function() {
            const val = this.value;
            if (val.length < 2) { res.style.display = 'none'; return; }

            fetch('api_buscar.php?q=' + val)
                .then(r => r.json())
                .then(data => {
                    res.innerHTML = '';
                    if (data.length > 0) {
                        data.forEach(user => {
                            const div = document.createElement('div');
                            div.className = 'item';
                            div.innerHTML = `<div>${user.nombre}</div><small style="color:#888">${user.sucursal} - ${user.cargo}</small>`;
                            div.onclick = () => window.location.href = 'mapa.php?rut=' + user.rut;
                            res.appendChild(div);
                        });
                        res.style.display = 'block';
                    } else {
                        res.style.display = 'none';
                    }
                });
        });

        document.addEventListener('click', (e) => { 
            if (e.target !== q) res.style.display = 'none'; 
        });
    </script>
</body>
</html>