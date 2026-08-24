<?php
require 'conexion.php';
require 'auth.php';
// Filtro base para asegurar cuadratura exacta en todas las consultas
$filtro_activos = "(bloqueado = 'No' OR bloqueado IS NULL)";

// ==========================================
// 1. REPORTE POR ZONAS Y SUCURSALES
// ==========================================
$sql_sucursales = "
    SELECT 
        s.zona, 
        s.nombre AS sucursal, 
        COUNT(u.rut) AS total_usuarios,
        SUM(CASE WHEN u.sexo = 'Femenino' THEN 1 ELSE 0 END) AS total_mujeres,
        SUM(CASE WHEN u.sexo = 'Masculino' THEN 1 ELSE 0 END) AS total_hombres
    FROM sucursales s
    LEFT JOIN usuarios u ON s.nombre = u.sucursal AND $filtro_activos
    GROUP BY s.zona, s.nombre, s.orden
    ORDER BY s.orden ASC
";
$stmt_suc = $pdo->query($sql_sucursales);
$datos_sucursales = $stmt_suc->fetchAll(PDO::FETCH_ASSOC);

// Atrapar usuarios SIN SUCURSAL o con sucursal no registrada en la tabla maestra
$sql_sin_sucursal = "
    SELECT 
        COUNT(rut) AS total_usuarios,
        SUM(CASE WHEN sexo = 'Femenino' THEN 1 ELSE 0 END) AS total_mujeres,
        SUM(CASE WHEN sexo = 'Masculino' THEN 1 ELSE 0 END) AS total_hombres
    FROM usuarios
    WHERE $filtro_activos AND (sucursal IS NULL OR TRIM(sucursal) = '' OR sucursal NOT IN (SELECT nombre FROM sucursales))
";
$sin_sucursal = $pdo->query($sql_sin_sucursal)->fetch(PDO::FETCH_ASSOC);

$reporte_zonas = [];
$tot_suc_u = $tot_suc_m = $tot_suc_h = 0;

foreach ($datos_sucursales as $row) {
    $reporte_zonas[$row['zona']][] = $row;
    $tot_suc_u += $row['total_usuarios'];
    $tot_suc_m += $row['total_mujeres'];
    $tot_suc_h += $row['total_hombres'];
}

// Sumar los huerfanos al total general de la primera tabla
$tot_suc_u += $sin_sucursal['total_usuarios'];
$tot_suc_m += $sin_sucursal['total_mujeres'];
$tot_suc_h += $sin_sucursal['total_hombres'];

// ==========================================
// 2. REPORTE POR CENTRO DE COSTO (CARGO)
// ==========================================
$sql_cargos = "
    SELECT 
        IFNULL(NULLIF(TRIM(cargo), ''), 'Sin Centro Costo') AS centro_costo,
        COUNT(rut) AS total_usuarios,
        SUM(CASE WHEN sexo = 'Femenino' THEN 1 ELSE 0 END) AS total_mujeres,
        SUM(CASE WHEN sexo = 'Masculino' THEN 1 ELSE 0 END) AS total_hombres
    FROM usuarios
    WHERE $filtro_activos
    GROUP BY centro_costo
    ORDER BY CASE WHEN centro_costo = 'Sin Centro Costo' THEN 1 ELSE 0 END, total_usuarios DESC
";
$datos_cargos = $pdo->query($sql_cargos)->fetchAll(PDO::FETCH_ASSOC);

$tot_car_u = $tot_car_m = $tot_car_h = 0;
foreach ($datos_cargos as $c) {
    $tot_car_u += $c['total_usuarios'];
    $tot_car_m += $c['total_mujeres'];
    $tot_car_h += $c['total_hombres'];
}

// ==========================================
// 3. REPORTE POR ÁREAS
// ==========================================
$sql_areas = "
    SELECT 
        IFNULL(NULLIF(TRIM(area), ''), 'Sin Área') AS area,
        COUNT(rut) AS total_usuarios,
        SUM(CASE WHEN sexo = 'Femenino' THEN 1 ELSE 0 END) AS total_mujeres,
        SUM(CASE WHEN sexo = 'Masculino' THEN 1 ELSE 0 END) AS total_hombres
    FROM usuarios
    WHERE $filtro_activos
    GROUP BY area
    ORDER BY CASE WHEN area = 'Sin Área' THEN 1 ELSE 0 END, total_usuarios DESC
";
$datos_areas = $pdo->query($sql_areas)->fetchAll(PDO::FETCH_ASSOC);

$tot_are_u = $tot_are_m = $tot_are_h = 0;
foreach ($datos_areas as $a) {
    $tot_are_u += $a['total_usuarios'];
    $tot_are_m += $a['total_mujeres'];
    $tot_are_h += $a['total_hombres'];
}

// ==========================================
// 4. LÓGICA DEL DASHBOARD DE INSIGHTS
// ==========================================
$mayoria_nacional = ($tot_suc_m > $tot_suc_h) ? "Mayoría Femenina" : (($tot_suc_h > $tot_suc_m) ? "Mayoría Masculina" : "Equidad Exacta");
$color_mayoria = ($tot_suc_m > $tot_suc_h) ? "#e83e8c" : (($tot_suc_h > $tot_suc_m) ? "#3c8dbc" : "#00a65a");

$top_area = $datos_areas[0]['area'] !== 'Sin Área' ? $datos_areas[0] : ($datos_areas[1] ?? null);
$top_cargo = $datos_cargos[0]['centro_costo'] !== 'Sin Centro Costo' ? $datos_cargos[0] : ($datos_cargos[1] ?? null);

$pagina_actual = basename($_SERVER['PHP_SELF']);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Soporte IT - Informe de Usuarios</title>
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
        .page-content { padding: 20px; overflow-y: auto; height: calc(100vh - 60px); }

        /* DASHBOARD INSIGHTS */
        .insights-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 20px; margin-bottom: 25px; }
        .insight-card { background: #fff; border-radius: 6px; padding: 20px; box-shadow: 0 2px 8px rgba(0,0,0,0.06); border-left: 5px solid var(--topbar-bg); display: flex; align-items: center; gap: 15px; }
        .insight-icon { font-size: 40px; color: #e0e0e0; }
        .insight-info { flex: 1; }
        .insight-info h4 { margin: 0 0 5px 0; color: #777; font-size: 12px; text-transform: uppercase; letter-spacing: 1px; }
        .insight-info h2 { margin: 0 0 5px 0; color: #333; font-size: 22px; }
        .insight-stats { display: flex; gap: 15px; font-size: 13px; font-weight: bold; }
        .stat-m { color: #e83e8c; }
        .stat-h { color: #3c8dbc; }

        /* TABLAS DE REPORTE */
        .report-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
        .report-header h2 { color: #333; font-size: 20px; }
        .btn-back { background: #fff; color: #555; border: 1px solid #ccc; padding: 6px 15px; border-radius: 4px; text-decoration: none; font-size: 13px; font-weight: bold; transition: 0.2s; }
        .btn-back:hover { background: #eee; }

        .reports-grid { display: flex; gap: 20px; align-items: flex-start; flex-wrap: wrap; }
        .report-box { background: #fff; border-radius: 4px; border-top: 3px solid var(--topbar-bg); box-shadow: 0 2px 4px rgba(0,0,0,0.05); overflow: hidden; flex: 1; min-width: 300px; }
        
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
            <a href="equipos.php"><i class="fas fa-laptop"></i> Equipos</a>
            <a href="mapa.php"><i class="fas fa-diagram-project"></i> Mapa</a>
        </div>
    </div>

    <div class="main-content">
        <div class="topbar">
            <div style="font-weight:600;">SISTEMA CENTRAL</div>
            <div><i class="fas fa-user-circle"></i> Admin</div>
        </div>

        <div class="page-content">
            
            <div class="report-header">
                <h2><i class="fas fa-chart-pie" style="color:var(--topbar-bg)"></i> Analítica de Personal Activo (<?= $tot_suc_u ?> Trabajadores)</h2>
                <a href="index.php" class="btn-back"><i class="fas fa-arrow-left"></i> Volver al Dashboard</a>
            </div>

            <!-- DASHBOARD DE INSIGHTS -->
            <div class="insights-grid">
                <div class="insight-card" style="border-left-color: <?= $color_mayoria ?>;">
                    <i class="fas fa-venus-mars insight-icon" style="color: <?= $color_mayoria ?>;"></i>
                    <div class="insight-info">
                        <h4>Distribución Nacional</h4>
                        <h2 style="color: <?= $color_mayoria ?>;"><?= $mayoria_nacional ?></h2>
                        <div class="insight-stats">
                            <span class="stat-m"><i class="fas fa-female"></i> <?= $tot_suc_m ?> Mujeres</span>
                            <span class="stat-h"><i class="fas fa-male"></i> <?= $tot_suc_h ?> Hombres</span>
                        </div>
                    </div>
                </div>

                <?php if($top_area): ?>
                <div class="insight-card" style="border-left-color: #00c0ef;">
                    <i class="fas fa-building insight-icon" style="color:#00c0ef;"></i>
                    <div class="insight-info">
                        <h4>Área Principal</h4>
                        <h2><?= htmlspecialchars($top_area['area']) ?></h2>
                        <div class="insight-stats">
                            <span><i class="fas fa-users"></i> <?= $top_area['total_usuarios'] ?> Total</span>
                            <span class="stat-m"><i class="fas fa-female"></i> <?= $top_area['total_mujeres'] ?></span>
                            <span class="stat-h"><i class="fas fa-male"></i> <?= $top_area['total_hombres'] ?></span>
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
                            <span><i class="fas fa-users"></i> <?= $top_cargo['total_usuarios'] ?> Total</span>
                            <span class="stat-m"><i class="fas fa-female"></i> <?= $top_cargo['total_mujeres'] ?></span>
                            <span class="stat-h"><i class="fas fa-male"></i> <?= $top_cargo['total_hombres'] ?></span>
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
                                <th colspan="3" class="header-activos">Activos</th>
                            </tr>
                            <tr><th>Usuarios</th><th>Mujeres</th><th>Hombres</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($reporte_zonas as $nombre_zona => $sucursales): ?>
                                <?php $filas = count($sucursales); ?>
                                <?php foreach ($sucursales as $index => $sucursal): ?>
                                    <tr>
                                        <?php if ($index === 0): ?><td rowspan="<?= $filas ?>" class="col-zone"><?= htmlspecialchars($nombre_zona) ?></td><?php endif; ?>
                                        <td class="col-left"><?= htmlspecialchars($sucursal['sucursal']) ?></td>
                                        <td><?= $sucursal['total_usuarios'] ?></td>
                                        <td><?= $sucursal['total_mujeres'] ?></td>
                                        <td><?= $sucursal['total_hombres'] ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endforeach; ?>
                            
                            <!-- HUERFANOS SUCURSAL -->
                            <?php if ($sin_sucursal['total_usuarios'] > 0): ?>
                            <tr class="row-alert">
                                <td colspan="2" class="col-left"><i class="fas fa-exclamation-triangle"></i> Sin Sucursal</td>
                                <td><?= $sin_sucursal['total_usuarios'] ?></td>
                                <td><?= $sin_sucursal['total_mujeres'] ?></td>
                                <td><?= $sin_sucursal['total_hombres'] ?></td>
                            </tr>
                            <?php endif; ?>

                            <tr class="row-total">
                                <td colspan="2" class="col-left" style="text-align: right;">CUADRATURA TOTAL</td>
                                <td><?= $tot_suc_u ?></td>
                                <td><?= $tot_suc_m ?></td>
                                <td><?= $tot_suc_h ?></td>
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
                                <th colspan="3" class="header-activos">Activos</th>
                            </tr>
                            <tr><th>Usuarios</th><th>Mujeres</th><th>Hombres</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($datos_cargos as $cargo): ?>
                            <tr class="<?= ($cargo['centro_costo'] == 'Sin Centro Costo') ? 'row-alert' : '' ?>">
                                <td class="col-left"><?= ($cargo['centro_costo'] == 'Sin Centro Costo') ? '<i class="fas fa-exclamation-triangle"></i> ' : '' ?><?= htmlspecialchars($cargo['centro_costo']) ?></td>
                                <td><?= $cargo['total_usuarios'] ?></td>
                                <td><?= $cargo['total_mujeres'] ?></td>
                                <td><?= $cargo['total_hombres'] ?></td>
                            </tr>
                            <?php endforeach; ?>
                            <tr class="row-total">
                                <td class="col-left" style="text-align: right;">CUADRATURA TOTAL</td>
                                <td><?= $tot_car_u ?></td>
                                <td><?= $tot_car_m ?></td>
                                <td><?= $tot_car_h ?></td>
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
                                <th colspan="3" class="header-activos">Activos</th>
                            </tr>
                            <tr><th>Usuarios</th><th>Mujeres</th><th>Hombres</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($datos_areas as $area): ?>
                            <tr class="<?= ($area['area'] == 'Sin Área') ? 'row-alert' : '' ?>">
                                <td class="col-left"><?= ($area['area'] == 'Sin Área') ? '<i class="fas fa-exclamation-triangle"></i> ' : '' ?><?= htmlspecialchars($area['area']) ?></td>
                                <td><?= $area['total_usuarios'] ?></td>
                                <td><?= $area['total_mujeres'] ?></td>
                                <td><?= $area['total_hombres'] ?></td>
                            </tr>
                            <?php endforeach; ?>
                            <tr class="row-total">
                                <td class="col-left" style="text-align: right;">CUADRATURA TOTAL</td>
                                <td><?= $tot_are_u ?></td>
                                <td><?= $tot_are_m ?></td>
                                <td><?= $tot_are_h ?></td>
                            </tr>
                        </tbody>
                    </table>
                </div>

            </div>
        </div>
    </div>
</body>
</html>