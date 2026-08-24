<?php
require 'conexion.php';
require 'auth.php';
// Filtro base: Solo equipos que no estén inactivos ni dados de baja (Adaptado al CSV: inactivo = 'N')
$filtro_activos = "(e.inactivo = 'N' OR e.inactivo = 'No' OR e.inactivo IS NULL) AND (e.estado_equipo != 'De Baja' OR e.estado_equipo IS NULL)";

// Lógica de clasificación de equipos (Adaptada a los datos del CSV importado)
$condicion_mac = "e.tipo_equipo LIKE '%Mac%' OR e.tipo_equipo = 'MAC' OR e.marca_modelo LIKE '%Apple%'";
$condicion_note = "e.tipo_equipo LIKE '%Notebook%' OR e.tipo_equipo LIKE '%Laptop%'";
$condicion_pc = "e.tipo_equipo = 'PC' OR e.tipo_equipo LIKE '%Escritorio%' OR e.tipo_equipo = 'All-in-One'";

// ==========================================
// 1. REPORTE POR ZONAS Y SUCURSALES
// ==========================================
$sql_sucursales = "
    SELECT 
        s.zona, 
        s.nombre AS sucursal, 
        COUNT(e.mac) AS total_equipos,
        SUM(CASE WHEN ($condicion_pc) THEN 1 ELSE 0 END) AS total_pc,
        SUM(CASE WHEN ($condicion_note) THEN 1 ELSE 0 END) AS total_note,
        SUM(CASE WHEN ($condicion_mac) THEN 1 ELSE 0 END) AS total_mac
    FROM sucursales s
    LEFT JOIN usuarios u ON s.nombre = u.sucursal
    LEFT JOIN equipos e ON u.mac_asig = e.mac AND $filtro_activos
    GROUP BY s.zona, s.nombre, s.orden
    ORDER BY s.orden ASC
";
$stmt_suc = $pdo->query($sql_sucursales);
$datos_sucursales = $stmt_suc->fetchAll(PDO::FETCH_ASSOC);

// Atrapar Equipos SIN SUCURSAL (No asignados a un usuario, o el usuario no tiene sucursal)
$sql_sin_sucursal = "
    SELECT 
        COUNT(e.mac) AS total_equipos,
        SUM(CASE WHEN ($condicion_pc) THEN 1 ELSE 0 END) AS total_pc,
        SUM(CASE WHEN ($condicion_note) THEN 1 ELSE 0 END) AS total_note,
        SUM(CASE WHEN ($condicion_mac) THEN 1 ELSE 0 END) AS total_mac
    FROM equipos e
    LEFT JOIN usuarios u ON e.mac = u.mac_asig
    WHERE $filtro_activos AND (u.sucursal IS NULL OR TRIM(u.sucursal) = '' OR u.sucursal NOT IN (SELECT nombre FROM sucursales))
";
$sin_sucursal = $pdo->query($sql_sin_sucursal)->fetch(PDO::FETCH_ASSOC);

$reporte_zonas = [];
$tot_suc_eq = $tot_suc_pc = $tot_suc_no = $tot_suc_ma = 0;

foreach ($datos_sucursales as $row) {
    $reporte_zonas[$row['zona']][] = $row;
    $tot_suc_eq += $row['total_equipos'];
    $tot_suc_pc += $row['total_pc'];
    $tot_suc_no += $row['total_note'];
    $tot_suc_ma += $row['total_mac'];
}

// Sumar los huérfanos al total general
$tot_suc_eq += $sin_sucursal['total_equipos'];
$tot_suc_pc += $sin_sucursal['total_pc'];
$tot_suc_no += $sin_sucursal['total_note'];
$tot_suc_ma += $sin_sucursal['total_mac'];


// ==========================================
// 2. REPORTE POR CENTRO DE COSTO (CARGO)
// ==========================================
$sql_cargos = "
    SELECT 
        IFNULL(NULLIF(TRIM(u.cargo), ''), 'Sin Centro Costo') AS centro_costo,
        COUNT(e.mac) AS total_equipos,
        SUM(CASE WHEN ($condicion_pc) THEN 1 ELSE 0 END) AS total_pc,
        SUM(CASE WHEN ($condicion_note) THEN 1 ELSE 0 END) AS total_note,
        SUM(CASE WHEN ($condicion_mac) THEN 1 ELSE 0 END) AS total_mac
    FROM equipos e
    LEFT JOIN usuarios u ON e.mac = u.mac_asig
    WHERE $filtro_activos
    GROUP BY centro_costo
    ORDER BY CASE WHEN centro_costo = 'Sin Centro Costo' THEN 1 ELSE 0 END, total_equipos DESC
";
$datos_cargos = $pdo->query($sql_cargos)->fetchAll(PDO::FETCH_ASSOC);


// ==========================================
// 3. REPORTE POR ÁREAS
// ==========================================
$sql_areas = "
    SELECT 
        IFNULL(NULLIF(TRIM(u.area), ''), 'Sin Área') AS area,
        COUNT(e.mac) AS total_equipos,
        SUM(CASE WHEN ($condicion_pc) THEN 1 ELSE 0 END) AS total_pc,
        SUM(CASE WHEN ($condicion_note) THEN 1 ELSE 0 END) AS total_note,
        SUM(CASE WHEN ($condicion_mac) THEN 1 ELSE 0 END) AS total_mac
    FROM equipos e
    LEFT JOIN usuarios u ON e.mac = u.mac_asig
    WHERE $filtro_activos
    GROUP BY area
    ORDER BY CASE WHEN area = 'Sin Área' THEN 1 ELSE 0 END, total_equipos DESC
";
$datos_areas = $pdo->query($sql_areas)->fetchAll(PDO::FETCH_ASSOC);


// ==========================================
// 4. LÓGICA DEL DASHBOARD DE INSIGHTS
// ==========================================
$max_val = max($tot_suc_pc, $tot_suc_no, $tot_suc_ma);
if ($tot_suc_eq == 0) {
    $mayoria_hw = "Sin Equipos"; $color_mayoria = "#777"; $icon_mayoria = "fa-box-open";
} elseif ($max_val == $tot_suc_no) { 
    $mayoria_hw = "Mayoría Notebooks"; $color_mayoria = "#3c8dbc"; $icon_mayoria = "fa-laptop"; 
} elseif ($max_val == $tot_suc_pc) { 
    $mayoria_hw = "Mayoría PC Escritorio"; $color_mayoria = "#00c0ef"; $icon_mayoria = "fa-desktop"; 
} else { 
    $mayoria_hw = "Mayoría Mac"; $color_mayoria = "#605ca8"; $icon_mayoria = "fa-apple"; 
}

// Validaciones seguras para evitar errores de Undefined array key si faltan datos
$top_area = null;
if (!empty($datos_areas)) {
    $top_area = ($datos_areas[0]['area'] !== 'Sin Área' || count($datos_areas) == 1) ? $datos_areas[0] : ($datos_areas[1] ?? null);
}

$top_cargo = null;
if (!empty($datos_cargos)) {
    $top_cargo = ($datos_cargos[0]['centro_costo'] !== 'Sin Centro Costo' || count($datos_cargos) == 1) ? $datos_cargos[0] : ($datos_cargos[1] ?? null);
}

$pagina_actual = basename($_SERVER['PHP_SELF']);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Soporte IT - Informe de Equipos</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        :root { --topbar-bg: #009688; --sidebar-bg: #263238; --bg-color: #ecf0f5; --white: #ffffff; }
        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Segoe UI', sans-serif; }
        body { display: flex; height: 100vh; background-color: var(--bg-color); overflow: hidden; }
        
        .sidebar { width: 250px; background: var(--sidebar-bg); color: #fff; flex-shrink: 0; display: flex; flex-direction: column; z-index: 10; }
        .sidebar-header { height: 60px; display: flex; align-items: center; justify-content: center; font-weight: bold; font-size: 18px; background: rgba(0,0,0,0.15); }
        .nav-menu a { display: block; padding: 15px 20px; color: #b8c7ce; text-decoration: none; font-size: 14px; border-left: 4px solid transparent; transition: 0.2s; }
        .nav-menu a:hover, .nav-menu a.active { background: #37474f; color: #fff; border-left-color: var(--topbar-bg); }

        .main-content { flex: 1; display: flex; flex-direction: column; overflow: hidden; }
        .topbar { height: 60px; background: var(--topbar-bg); color: #fff; display: flex; align-items: center; justify-content: space-between; padding: 0 20px; }
        
        .search-box { position: relative; width: 500px; }
        .search-box input { width: 100%; padding: 10px 15px 10px 40px; border-radius: 20px; border: none; background: rgba(255,255,255,0.2); color: #fff; outline: none; }
        .search-box i { position: absolute; left: 15px; top: 50%; transform: translateY(-50%); color: rgba(255,255,255,0.8); }
        #results { position: absolute; top: 45px; width: 100%; background: #fff; border-radius: 5px; box-shadow: 0 5px 15px rgba(0,0,0,0.2); z-index: 100; display: none; max-height: 300px; overflow-y: auto; }
        .item { padding: 10px 15px; border-bottom: 1px solid #eee; cursor: pointer; color: #333; display: flex; justify-content: space-between; font-size: 13px; }
        .item:hover { background: #f4f4f4; }

        .page-content { padding: 20px; overflow-y: auto; height: calc(100vh - 60px); }

        .insights-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 20px; margin-bottom: 25px; }
        .insight-card { background: #fff; border-radius: 6px; padding: 20px; box-shadow: 0 2px 8px rgba(0,0,0,0.06); border-left: 5px solid var(--topbar-bg); display: flex; align-items: center; gap: 15px; }
        .insight-icon { font-size: 40px; color: #e0e0e0; }
        .insight-info { flex: 1; }
        .insight-info h4 { margin: 0 0 5px 0; color: #777; font-size: 12px; text-transform: uppercase; letter-spacing: 1px; }
        .insight-info h2 { margin: 0 0 5px 0; color: #333; font-size: 22px; }
        .insight-stats { display: flex; gap: 15px; font-size: 13px; font-weight: bold; }
        
        .stat-pc { color: #00c0ef; }
        .stat-note { color: #3c8dbc; }
        .stat-mac { color: #605ca8; }

        .report-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
        .report-header h2 { color: #333; font-size: 20px; }
        .btn-back { background: #fff; color: #555; border: 1px solid #ccc; padding: 6px 15px; border-radius: 4px; text-decoration: none; font-size: 13px; font-weight: bold; transition: 0.2s; }
        .btn-back:hover { background: #eee; }

        .reports-grid { display: flex; gap: 20px; align-items: flex-start; flex-wrap: wrap; }
        .report-box { background: #fff; border-radius: 4px; border-top: 3px solid var(--topbar-bg); box-shadow: 0 2px 4px rgba(0,0,0,0.05); overflow: hidden; flex: 1; min-width: 320px; }
        
        table.report-table { width: 100%; border-collapse: collapse; font-size: 12px; }
        table.report-table th, table.report-table td { padding: 8px 10px; border: 1px solid #ddd; text-align: center; }
        table.report-table th { background: #f8f9fa; color: #333; font-weight: bold; }
        table.report-table th.col-left { text-align: left; }
        table.report-table td.col-left { text-align: left; font-weight: 500; color: #444; }
        table.report-table td.col-zone { text-align: left; font-weight: bold; background: #fafafa; vertical-align: top; }
        
        tr.row-total { background: #e0f2f1; font-weight: bold; }
        tr.row-total td { color: #00796b; font-size: 13px; }
        
        th.header-activos { background: #fff; border-bottom: 1px solid #ddd; }
        .row-alert td { color: #dd4b39; font-weight: bold; background: #fffcfc; }
    </style>
</head>
<body>

    <div class="sidebar">
        <div class="sidebar-header">SOPORTE IT</div>
        <div class="nav-menu">
            <a href="index.php"><i class="fas fa-home"></i> Inicio</a>
            <a href="usuarios.php"><i class="fas fa-users"></i> Usuarios</a>
            <a href="impresoras.php"><i class="fas fa-print"></i> Impresoras</a>
            <a href="equipos.php" class="active"><i class="fas fa-laptop"></i> Equipos</a>
            <a href="mapa.php"><i class="fas fa-diagram-project"></i> Mapa</a>
        </div>
    </div>

    <div class="main-content">
        <div class="topbar">
            <div style="font-weight:600; width:200px;">SISTEMA CENTRAL</div>
            
            <div class="search-box">
                <i class="fas fa-search"></i>
                <input type="text" id="q" placeholder="Buscar usuario para ver mapa relacional..." autocomplete="off">
                <div id="results"></div>
            </div>

            <div style="width:200px; text-align:right;"><i class="fas fa-bell"></i></div>
        </div>

        <div class="page-content">
            
            <div class="report-header">
                <h2><i class="fas fa-desktop" style="color:var(--topbar-bg)"></i> Analítica de Equipamiento IT (<?= $tot_suc_eq ?> Activos)</h2>
                <a href="index.php" class="btn-back"><i class="fas fa-arrow-left"></i> Volver al Dashboard</a>
            </div>

            <!-- DASHBOARD DE INSIGHTS -->
            <div class="insights-grid">
                <div class="insight-card" style="border-left-color: <?= $color_mayoria ?>;">
                    <i class="fas <?= $icon_mayoria ?> insight-icon" style="color: <?= $color_mayoria ?>;"></i>
                    <div class="insight-info">
                        <h4>Distribución Hardware</h4>
                        <h2 style="color: <?= $color_mayoria ?>;"><?= $mayoria_hw ?></h2>
                        <div class="insight-stats">
                            <span class="stat-pc"><i class="fas fa-desktop"></i> <?= $tot_suc_pc ?> PC</span>
                            <span class="stat-note"><i class="fas fa-laptop"></i> <?= $tot_suc_no ?> Note</span>
                            <span class="stat-mac"><i class="fab fa-apple"></i> <?= $tot_suc_ma ?> Mac</span>
                        </div>
                    </div>
                </div>

                <?php if($top_area): ?>
                <div class="insight-card" style="border-left-color: #00a65a;">
                    <i class="fas fa-network-wired insight-icon" style="color:#00a65a;"></i>
                    <div class="insight-info">
                        <h4>Área con más Equipos</h4>
                        <h2><?= htmlspecialchars($top_area['area']) ?></h2>
                        <div class="insight-stats">
                            <span><i class="fas fa-microchip"></i> <?= $top_area['total_equipos'] ?> Total</span>
                            <span class="stat-pc"><i class="fas fa-desktop"></i> <?= $top_area['total_pc'] ?></span>
                            <span class="stat-note"><i class="fas fa-laptop"></i> <?= $top_area['total_note'] ?></span>
                            <span class="stat-mac"><i class="fab fa-apple"></i> <?= $top_area['total_mac'] ?></span>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <?php if($top_cargo): ?>
                <div class="insight-card" style="border-left-color: #f39c12;">
                    <i class="fas fa-briefcase insight-icon" style="color:#f39c12;"></i>
                    <div class="insight-info">
                        <h4>Centro Costo / Cargo Principal</h4>
                        <h2><?= htmlspecialchars($top_cargo['centro_costo']) ?></h2>
                        <div class="insight-stats">
                            <span><i class="fas fa-microchip"></i> <?= $top_cargo['total_equipos'] ?> Total</span>
                            <span class="stat-pc"><i class="fas fa-desktop"></i> <?= $top_cargo['total_pc'] ?></span>
                            <span class="stat-note"><i class="fas fa-laptop"></i> <?= $top_cargo['total_note'] ?></span>
                            <span class="stat-mac"><i class="fab fa-apple"></i> <?= $top_cargo['total_mac'] ?></span>
                        </div>
                    </div>
                </div>
                <?php endif; ?>
            </div>

            <!-- CUADRICULA DE TABLAS -->
            <div class="reports-grid">
                
                <!-- TABLA 1: SUCURSALES -->
                <div class="report-box" style="flex: 1.5;">
                    <table class="report-table">
                        <thead>
                            <tr>
                                <th rowspan="2" colspan="2" class="col-left" style="background:#fff; border:none; border-right:1px solid #ddd; border-bottom:1px solid #ddd;">ZONA / SUCURSAL</th>
                                <th colspan="4" class="header-activos">Distribución de Hardware</th>
                            </tr>
                            <tr><th>Total Equipos</th><th>PC Escritorio</th><th>Notebook</th><th>Mac</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($reporte_zonas as $nombre_zona => $sucursales): ?>
                                <?php $filas = count($sucursales); ?>
                                <?php foreach ($sucursales as $index => $sucursal): ?>
                                    <tr>
                                        <?php if ($index === 0): ?><td rowspan="<?= $filas ?>" class="col-zone"><?= htmlspecialchars($nombre_zona) ?></td><?php endif; ?>
                                        <td class="col-left"><?= htmlspecialchars($sucursal['sucursal']) ?></td>
                                        <td><?= $sucursal['total_equipos'] ?></td>
                                        <td><?= $sucursal['total_pc'] ?></td>
                                        <td><?= $sucursal['total_note'] ?></td>
                                        <td><?= $sucursal['total_mac'] ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endforeach; ?>
                            
                            <!-- HUERFANOS SUCURSAL -->
                            <?php if ($sin_sucursal['total_equipos'] > 0): ?>
                            <tr class="row-alert">
                                <td colspan="2" class="col-left"><i class="fas fa-exclamation-triangle"></i> Sin Sucursal Asignada</td>
                                <td><?= $sin_sucursal['total_equipos'] ?></td>
                                <td><?= $sin_sucursal['total_pc'] ?></td>
                                <td><?= $sin_sucursal['total_note'] ?></td>
                                <td><?= $sin_sucursal['total_mac'] ?></td>
                            </tr>
                            <?php endif; ?>

                            <tr class="row-total">
                                <td colspan="2" class="col-left" style="text-align: right;">CUADRATURA TOTAL</td>
                                <td><?= $tot_suc_eq ?></td>
                                <td><?= $tot_suc_pc ?></td>
                                <td><?= $tot_suc_no ?></td>
                                <td><?= $tot_suc_ma ?></td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <!-- TABLA 2: CARGOS -->
                <div class="report-box">
                    <table class="report-table">
                        <thead>
                            <tr>
                                <th rowspan="2" class="col-left" style="background:#fff; border:none; border-right:1px solid #ddd; border-bottom:1px solid #ddd;">CENTRO DE COSTO</th>
                                <th colspan="4" class="header-activos">Distribución de Hardware</th>
                            </tr>
                            <tr><th>Total Equipos</th><th>PC Escritorio</th><th>Notebook</th><th>Mac</th></tr>
                        </thead>
                        <tbody>
                            <?php 
                            $tot_car_eq = $tot_car_pc = $tot_car_no = $tot_car_ma = 0;
                            foreach ($datos_cargos as $cargo): 
                                $tot_car_eq += $cargo['total_equipos'];
                                $tot_car_pc += $cargo['total_pc'];
                                $tot_car_no += $cargo['total_note'];
                                $tot_car_ma += $cargo['total_mac'];
                            ?>
                            <tr class="<?= ($cargo['centro_costo'] == 'Sin Centro Costo') ? 'row-alert' : '' ?>">
                                <td class="col-left"><?= ($cargo['centro_costo'] == 'Sin Centro Costo') ? '<i class="fas fa-exclamation-triangle"></i> ' : '' ?><?= htmlspecialchars($cargo['centro_costo']) ?></td>
                                <td><?= $cargo['total_equipos'] ?></td>
                                <td><?= $cargo['total_pc'] ?></td>
                                <td><?= $cargo['total_note'] ?></td>
                                <td><?= $cargo['total_mac'] ?></td>
                            </tr>
                            <?php endforeach; ?>
                            <tr class="row-total">
                                <td class="col-left" style="text-align: right;">CUADRATURA TOTAL</td>
                                <td><?= $tot_car_eq ?></td>
                                <td><?= $tot_car_pc ?></td>
                                <td><?= $tot_car_no ?></td>
                                <td><?= $tot_car_ma ?></td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <!-- TABLA 3: AREAS -->
                <div class="report-box">
                    <table class="report-table">
                        <thead>
                            <tr>
                                <th rowspan="2" class="col-left" style="background:#fff; border:none; border-right:1px solid #ddd; border-bottom:1px solid #ddd;">ÁREA</th>
                                <th colspan="4" class="header-activos">Distribución de Hardware</th>
                            </tr>
                            <tr><th>Total Equipos</th><th>PC Escritorio</th><th>Notebook</th><th>Mac</th></tr>
                        </thead>
                        <tbody>
                            <?php 
                            $tot_are_eq = $tot_are_pc = $tot_are_no = $tot_are_ma = 0;
                            foreach ($datos_areas as $area): 
                                $tot_are_eq += $area['total_equipos'];
                                $tot_are_pc += $area['total_pc'];
                                $tot_are_no += $area['total_note'];
                                $tot_are_ma += $area['total_mac'];
                            ?>
                            <tr class="<?= ($area['area'] == 'Sin Área') ? 'row-alert' : '' ?>">
                                <td class="col-left"><?= ($area['area'] == 'Sin Área') ? '<i class="fas fa-exclamation-triangle"></i> ' : '' ?><?= htmlspecialchars($area['area']) ?></td>
                                <td><?= $area['total_equipos'] ?></td>
                                <td><?= $area['total_pc'] ?></td>
                                <td><?= $area['total_note'] ?></td>
                                <td><?= $area['total_mac'] ?></td>
                            </tr>
                            <?php endforeach; ?>
                            <tr class="row-total">
                                <td class="col-left" style="text-align: right;">CUADRATURA TOTAL</td>
                                <td><?= $tot_are_eq ?></td>
                                <td><?= $tot_are_pc ?></td>
                                <td><?= $tot_are_no ?></td>
                                <td><?= $tot_are_ma ?></td>
                            </tr>
                        </tbody>
                    </table>
                </div>

            </div>
        </div>
    </div>

    <script>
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