<?php
require 'conexion.php';
require 'auth.php';
// Filtro base: Solo usuarios activos que tengan un número de celular registrado
$filtro_celulares = "(u.bloqueado = 'No' OR u.bloqueado IS NULL) AND (u.celular IS NOT NULL AND TRIM(u.celular) != '')";

// ==========================================
// 1. REPORTE POR ZONAS Y SUCURSALES
// ==========================================
$sql_sucursales = "
    SELECT 
        s.zona, 
        s.nombre AS sucursal, 
        COUNT(u.celular) AS total_celulares
    FROM sucursales s
    LEFT JOIN usuarios u ON s.nombre = u.sucursal AND (u.bloqueado = 'No' OR u.bloqueado IS NULL) AND (u.celular IS NOT NULL AND TRIM(u.celular) != '')
    GROUP BY s.zona, s.nombre, s.orden
    ORDER BY s.orden ASC
";
$stmt_suc = $pdo->query($sql_sucursales);
$datos_sucursales = $stmt_suc->fetchAll(PDO::FETCH_ASSOC);

// Atrapar Celulares SIN SUCURSAL
$sql_sin_sucursal = "
    SELECT COUNT(celular) AS total_celulares
    FROM usuarios u
    WHERE $filtro_celulares AND (u.sucursal IS NULL OR TRIM(u.sucursal) = '' OR u.sucursal NOT IN (SELECT nombre FROM sucursales))
";
$sin_sucursal = $pdo->query($sql_sin_sucursal)->fetch(PDO::FETCH_ASSOC);

$reporte_zonas = [];
$tot_suc_cel = 0;

foreach ($datos_sucursales as $row) {
    $reporte_zonas[$row['zona']][] = $row;
    $tot_suc_cel += $row['total_celulares'];
}

// Sumar los huérfanos al total general
$tot_suc_cel += $sin_sucursal['total_celulares'];

// ==========================================
// 2. REPORTE POR MODELO DE EQUIPO
// ==========================================
$sql_modelos = "
    SELECT 
        IFNULL(NULLIF(TRIM(modelo_celular), ''), 'Sin Modelo Registrado') AS modelo,
        COUNT(celular) AS total
    FROM usuarios u
    WHERE $filtro_celulares
    GROUP BY modelo
    ORDER BY CASE WHEN modelo = 'Sin Modelo Registrado' THEN 1 ELSE 0 END, total DESC
";
$datos_modelos = $pdo->query($sql_modelos)->fetchAll(PDO::FETCH_ASSOC);

// ==========================================
// 3. ANÁLISIS DE VIDA ÚTIL / ANTIGÜEDAD (FECHA ENTREGA)
// ==========================================
// Para celulares, la vida útil corporativa suele ser de 2 a 3 años máximo.
$sql_antiguedad = "
    SELECT 
        SUM(CASE WHEN fecha_entrega_celular >= DATE_SUB(CURDATE(), INTERVAL 1 YEAR) THEN 1 ELSE 0 END) AS menos_1_ano,
        SUM(CASE WHEN fecha_entrega_celular >= DATE_SUB(CURDATE(), INTERVAL 2 YEAR) AND fecha_entrega_celular < DATE_SUB(CURDATE(), INTERVAL 1 YEAR) THEN 1 ELSE 0 END) AS de_1_a_2_anos,
        SUM(CASE WHEN fecha_entrega_celular >= DATE_SUB(CURDATE(), INTERVAL 3 YEAR) AND fecha_entrega_celular < DATE_SUB(CURDATE(), INTERVAL 2 YEAR) THEN 1 ELSE 0 END) AS de_2_a_3_anos,
        SUM(CASE WHEN fecha_entrega_celular < DATE_SUB(CURDATE(), INTERVAL 3 YEAR) THEN 1 ELSE 0 END) AS mas_3_anos,
        SUM(CASE WHEN fecha_entrega_celular IS NULL OR fecha_entrega_celular = '0000-00-00' THEN 1 ELSE 0 END) AS sin_fecha
    FROM usuarios u
    WHERE $filtro_celulares
";
$antiguedad = $pdo->query($sql_antiguedad)->fetch(PDO::FETCH_ASSOC);

// Insights
$top_modelo = !empty($datos_modelos) ? $datos_modelos[0]['modelo'] : "N/A";
$equipos_obsoletos = $antiguedad['mas_3_anos'];

$pagina_actual = basename($_SERVER['PHP_SELF']);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Soporte IT - Informe de Celulares</title>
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
        
        /* BUSCADOR OMNIPRESENTE */
        .search-box { position: relative; width: 500px; }
        .search-box input { width: 100%; padding: 10px 15px 10px 40px; border-radius: 20px; border: none; background: rgba(255,255,255,0.2); color: #fff; outline: none; }
        .search-box i { position: absolute; left: 15px; top: 50%; transform: translateY(-50%); color: rgba(255,255,255,0.8); }
        #results { position: absolute; top: 45px; width: 100%; background: #fff; border-radius: 5px; box-shadow: 0 5px 15px rgba(0,0,0,0.2); z-index: 100; display: none; max-height: 300px; overflow-y: auto; }
        .item { padding: 10px 15px; border-bottom: 1px solid #eee; cursor: pointer; color: #333; display: flex; justify-content: space-between; font-size: 13px; }
        .item:hover { background: #f4f4f4; }

        .page-content { padding: 20px; overflow-y: auto; height: calc(100vh - 60px); }

        /* DASHBOARD INSIGHTS */
        .insights-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 20px; margin-bottom: 25px; }
        .insight-card { background: #fff; border-radius: 6px; padding: 20px; box-shadow: 0 2px 8px rgba(0,0,0,0.06); border-left: 5px solid var(--topbar-bg); display: flex; align-items: center; gap: 15px; }
        .insight-icon { font-size: 40px; color: #e0e0e0; }
        .insight-info { flex: 1; }
        .insight-info h4 { margin: 0 0 5px 0; color: #777; font-size: 12px; text-transform: uppercase; letter-spacing: 1px; }
        .insight-info h2 { margin: 0 0 5px 0; color: #333; font-size: 22px; }
        .insight-stats { display: flex; gap: 15px; font-size: 13px; font-weight: bold; }
        
        .stat-p { color: #f39c12; }
        .stat-danger { color: #dd4b39; }

        /* TABLAS DE REPORTE */
        .report-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
        .report-header h2 { color: #333; font-size: 20px; }
        .btn-back { background: #fff; color: #555; border: 1px solid #ccc; padding: 6px 15px; border-radius: 4px; text-decoration: none; font-size: 13px; font-weight: bold; transition: 0.2s; }
        .btn-back:hover { background: #eee; }

        .reports-grid { display: flex; gap: 20px; align-items: flex-start; flex-wrap: wrap; }
        .column-left { flex: 1.5; min-width: 350px; }
        .column-right { flex: 1; min-width: 300px; display: flex; flex-direction: column; gap: 20px; }

        .report-box { background: #fff; border-radius: 4px; border-top: 3px solid var(--topbar-bg); box-shadow: 0 2px 4px rgba(0,0,0,0.05); overflow: hidden; }
        .box-title { background: #f8f9fa; padding: 10px 15px; font-size: 13px; font-weight: bold; color: #444; border-bottom: 1px solid #eee; }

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

        .badge-status { padding: 4px 8px; border-radius: 3px; font-weight: bold; color: #fff; font-size: 11px; display: inline-block; width: 100%;}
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
                <h2><i class="fas fa-mobile-alt" style="color:var(--topbar-bg)"></i> Analítica de Telefonía Móvil (<?= $tot_suc_cel ?> Líneas)</h2>
                <a href="index.php" class="btn-back"><i class="fas fa-arrow-left"></i> Volver al Dashboard</a>
            </div>

            <!-- DASHBOARD DE INSIGHTS -->
            <div class="insights-grid">
                <div class="insight-card" style="border-left-color: #f39c12;">
                    <i class="fas fa-mobile-alt insight-icon" style="color: #f39c12;"></i>
                    <div class="insight-info">
                        <h4>Despliegue General</h4>
                        <h2 style="color: #f39c12;"><?= $tot_suc_cel ?> Líneas Activas</h2>
                        <div class="insight-stats">
                            <span class="stat-p"><i class="fas fa-check-circle"></i> Asignadas a Usuarios</span>
                        </div>
                    </div>
                </div>

                <div class="insight-card" style="border-left-color: #00c0ef;">
                    <i class="fas fa-sim-card insight-icon" style="color: #00c0ef;"></i>
                    <div class="insight-info">
                        <h4>Modelo más utilizado</h4>
                        <h2 style="color: #00c0ef;"><?= htmlspecialchars($top_modelo) ?></h2>
                        <div class="insight-stats">
                            <span><i class="fas fa-star"></i> Estándar de la empresa</span>
                        </div>
                    </div>
                </div>

                <div class="insight-card" style="border-left-color: <?= ($equipos_obsoletos > 0) ? '#dd4b39' : '#00a65a' ?>;">
                    <i class="fas fa-battery-quarter insight-icon" style="color: <?= ($equipos_obsoletos > 0) ? '#dd4b39' : '#00a65a' ?>;"></i>
                    <div class="insight-info">
                        <h4>Ciclo de Renovación (> 3 Años)</h4>
                        <h2 style="color: <?= ($equipos_obsoletos > 0) ? '#dd4b39' : '#00a65a' ?>;"><?= $equipos_obsoletos ?> Equipos Críticos</h2>
                        <div class="insight-stats">
                            <span class="<?= ($equipos_obsoletos > 0) ? 'stat-danger' : '' ?>"><i class="fas fa-exclamation-triangle"></i> Superaron su vida útil corporativa</span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- CUADRICULA DE TABLAS -->
            <div class="reports-grid">
                
                <!-- COLUMNA IZQUIERDA: ZONAS Y SUCURSALES -->
                <div class="column-left">
                    <div class="report-box">
                        <div class="box-title"><i class="fas fa-map-marker-alt"></i> Distribución Geográfica de Líneas</div>
                        <table class="report-table">
                            <thead>
                                <tr>
                                    <th rowspan="2" colspan="2" class="col-left" style="background:#fff; border:none; border-right:1px solid #ddd; border-bottom:1px solid #ddd;">ZONA / SUCURSAL</th>
                                    <th class="header-activos">Flota Móvil</th>
                                </tr>
                                <tr><th>Total Celulares</th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($reporte_zonas as $nombre_zona => $sucursales): ?>
                                    <?php $filas = count($sucursales); ?>
                                    <?php foreach ($sucursales as $index => $sucursal): ?>
                                        <tr>
                                            <?php if ($index === 0): ?><td rowspan="<?= $filas ?>" class="col-zone"><?= htmlspecialchars($nombre_zona) ?></td><?php endif; ?>
                                            <td class="col-left"><?= htmlspecialchars($sucursal['sucursal']) ?></td>
                                            <td><strong><?= $sucursal['total_celulares'] ?></strong></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endforeach; ?>
                                
                                <!-- HUERFANOS SUCURSAL -->
                                <?php if ($sin_sucursal['total_celulares'] > 0): ?>
                                <tr class="row-alert">
                                    <td colspan="2" class="col-left"><i class="fas fa-exclamation-triangle"></i> Usuarios Sin Sucursal Asignada</td>
                                    <td><strong><?= $sin_sucursal['total_celulares'] ?></strong></td>
                                </tr>
                                <?php endif; ?>

                                <tr class="row-total">
                                    <td colspan="2" class="col-left" style="text-align: right;">CUADRATURA TOTAL</td>
                                    <td><?= $tot_suc_cel ?></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- COLUMNA DERECHA: MODELOS Y ANTIGÜEDAD -->
                <div class="column-right">
                    
                    <!-- TABLA MODELOS -->
                    <div class="report-box">
                        <div class="box-title"><i class="fas fa-mobile"></i> Resumen por Modelo de Equipo</div>
                        <table class="report-table">
                            <thead>
                                <tr>
                                    <th class="col-left">Modelo del Dispositivo</th>
                                    <th>Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($datos_modelos as $mod): ?>
                                <tr>
                                    <td class="col-left"><?= htmlspecialchars($mod['modelo']) ?></td>
                                    <td><strong><?= $mod['total'] ?></strong></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <!-- TABLA ANTIGÜEDAD -->
                    <div class="report-box">
                        <div class="box-title"><i class="fas fa-history"></i> Análisis de Antigüedad (Fecha Entrega)</div>
                        <table class="report-table">
                            <tbody>
                                <tr>
                                    <td class="col-left" style="width: 70%;"><span class="badge-status" style="background:#00a65a; width:auto;">Óptimos</span> Menos de 1 año</td>
                                    <td><strong><?= $antiguedad['menos_1_ano'] ?></strong></td>
                                </tr>
                                <tr>
                                    <td class="col-left"><span class="badge-status" style="background:#3c8dbc; width:auto;">Regulares</span> De 1 a 2 años</td>
                                    <td><strong><?= $antiguedad['de_1_a_2_anos'] ?></strong></td>
                                </tr>
                                <tr>
                                    <td class="col-left"><span class="badge-status" style="background:#f39c12; width:auto;">Atención</span> De 2 a 3 años</td>
                                    <td><strong><?= $antiguedad['de_2_a_3_anos'] ?></strong></td>
                                </tr>
                                <tr>
                                    <td class="col-left"><span class="badge-status" style="background:#dd4b39; width:auto;">Obsoletos</span> Más de 3 años</td>
                                    <td><strong><?= $antiguedad['mas_3_anos'] ?></strong></td>
                                </tr>
                                <?php if($antiguedad['sin_fecha'] > 0): ?>
                                <tr class="row-alert">
                                    <td class="col-left"><i class="fas fa-exclamation-triangle"></i> Equipos Sin Fecha de Entrega</td>
                                    <td><strong><?= $antiguedad['sin_fecha'] ?></strong></td>
                                </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>

                </div>
            </div>
        </div>
    </div>

    <script>
    // LÓGICA DE AUTO-RELLENO GLOBAL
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