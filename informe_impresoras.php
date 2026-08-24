<?php
require 'conexion.php';
require 'auth.php';
// ==========================================
// 1. REPORTE POR ZONAS Y SUCURSALES
// ==========================================
$sql_sucursales = "
    SELECT 
        s.zona, 
        s.nombre AS sucursal, 
        COUNT(i.id) AS total_impresoras,
        SUM(CASE WHEN i.tipo_uso = 'Producción' THEN 1 ELSE 0 END) AS total_produccion,
        SUM(CASE WHEN i.tipo_uso = 'Respaldo' THEN 1 ELSE 0 END) AS total_respaldo
    FROM sucursales s
    LEFT JOIN impresoras i ON s.nombre = i.sucursal
    GROUP BY s.zona, s.nombre, s.orden
    ORDER BY s.orden ASC
";
$stmt_suc = $pdo->query($sql_sucursales);
$datos_sucursales = $stmt_suc->fetchAll(PDO::FETCH_ASSOC);

// Atrapar Impresoras SIN SUCURSAL
$sql_sin_sucursal = "
    SELECT 
        COUNT(id) AS total_impresoras,
        SUM(CASE WHEN tipo_uso = 'Producción' THEN 1 ELSE 0 END) AS total_produccion,
        SUM(CASE WHEN tipo_uso = 'Respaldo' THEN 1 ELSE 0 END) AS total_respaldo
    FROM impresoras
    WHERE sucursal IS NULL OR TRIM(sucursal) = '' OR sucursal NOT IN (SELECT nombre FROM sucursales)
";
$sin_sucursal = $pdo->query($sql_sin_sucursal)->fetch(PDO::FETCH_ASSOC);

$reporte_zonas = [];
$tot_suc_imp = $tot_suc_pro = $tot_suc_res = 0;

foreach ($datos_sucursales as $row) {
    $reporte_zonas[$row['zona']][] = $row;
    $tot_suc_imp += $row['total_impresoras'];
    $tot_suc_pro += $row['total_produccion'];
    $tot_suc_res += $row['total_respaldo'];
}

// Sumar los huérfanos al total general
$tot_suc_imp += $sin_sucursal['total_impresoras'];
$tot_suc_pro += $sin_sucursal['total_produccion'];
$tot_suc_res += $sin_sucursal['total_respaldo'];

// ==========================================
// 2. REPORTE POR MODELO
// ==========================================
$sql_modelos = "
    SELECT 
        IFNULL(NULLIF(TRIM(modelo), ''), 'Sin Modelo') AS modelo,
        COUNT(id) AS total,
        SUM(CASE WHEN tipo_uso = 'Producción' THEN 1 ELSE 0 END) AS produccion,
        SUM(CASE WHEN tipo_uso = 'Respaldo' THEN 1 ELSE 0 END) AS respaldo
    FROM impresoras
    GROUP BY modelo
    ORDER BY CASE WHEN modelo = 'Sin Modelo' THEN 1 ELSE 0 END, total DESC
";
$datos_modelos = $pdo->query($sql_modelos)->fetchAll(PDO::FETCH_ASSOC);

// ==========================================
// 3. ANÁLISIS DE ANTIGÜEDAD (FECHA COMPRA)
// ==========================================
$sql_antiguedad = "
    SELECT 
        SUM(CASE WHEN fecha_compra >= DATE_SUB(CURDATE(), INTERVAL 1 YEAR) THEN 1 ELSE 0 END) AS menos_1_ano,
        SUM(CASE WHEN fecha_compra >= DATE_SUB(CURDATE(), INTERVAL 2 YEAR) AND fecha_compra < DATE_SUB(CURDATE(), INTERVAL 1 YEAR) THEN 1 ELSE 0 END) AS de_1_a_2_anos,
        SUM(CASE WHEN fecha_compra >= DATE_SUB(CURDATE(), INTERVAL 4 YEAR) AND fecha_compra < DATE_SUB(CURDATE(), INTERVAL 2 YEAR) THEN 1 ELSE 0 END) AS de_2_a_4_anos,
        SUM(CASE WHEN fecha_compra < DATE_SUB(CURDATE(), INTERVAL 4 YEAR) THEN 1 ELSE 0 END) AS mas_4_anos,
        SUM(CASE WHEN fecha_compra IS NULL OR fecha_compra = '0000-00-00' THEN 1 ELSE 0 END) AS sin_fecha
    FROM impresoras
";
$antiguedad = $pdo->query($sql_antiguedad)->fetch(PDO::FETCH_ASSOC);

// ==========================================
// 4. ANÁLISIS DE VIDA ÚTIL (CONTADOR / LÍMITE)
// ==========================================
$sql_vida = "
    SELECT 
        SUM(CASE WHEN vida_util_copias > 0 AND (ultimo_contador / vida_util_copias) < 0.5 THEN 1 ELSE 0 END) AS optimo,
        SUM(CASE WHEN vida_util_copias > 0 AND (ultimo_contador / vida_util_copias) >= 0.5 AND (ultimo_contador / vida_util_copias) < 0.9 THEN 1 ELSE 0 END) AS medio,
        SUM(CASE WHEN vida_util_copias > 0 AND (ultimo_contador / vida_util_copias) >= 0.9 AND (ultimo_contador / vida_util_copias) <= 1.0 THEN 1 ELSE 0 END) AS critico,
        SUM(CASE WHEN vida_util_copias > 0 AND (ultimo_contador / vida_util_copias) > 1.0 THEN 1 ELSE 0 END) AS excedido,
        SUM(CASE WHEN vida_util_copias IS NULL OR vida_util_copias = 0 THEN 1 ELSE 0 END) AS sin_datos
    FROM impresoras
";
$vida = $pdo->query($sql_vida)->fetch(PDO::FETCH_ASSOC);

// Insights
$top_modelo = !empty($datos_modelos) ? $datos_modelos[0]['modelo'] : "N/A";
$equipos_criticos = $vida['critico'] + $vida['excedido'];
$equipos_obsoletos = $antiguedad['mas_4_anos'];

$pagina_actual = basename($_SERVER['PHP_SELF']);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Soporte IT - Informe de Impresoras</title>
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
        
        .stat-p { color: #00c0ef; }
        .stat-r { color: #f39c12; }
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
                <h2><i class="fas fa-print" style="color:var(--topbar-bg)"></i> Analítica de Impresión (<?= $tot_suc_imp ?> Equipos)</h2>
                <a href="index.php" class="btn-back"><i class="fas fa-arrow-left"></i> Volver al Dashboard</a>
            </div>

            <!-- DASHBOARD DE INSIGHTS -->
            <div class="insights-grid">
                <div class="insight-card" style="border-left-color: #00c0ef;">
                    <i class="fas fa-print insight-icon" style="color: #00c0ef;"></i>
                    <div class="insight-info">
                        <h4>Despliegue General</h4>
                        <h2 style="color: #00c0ef;"><?= $tot_suc_imp ?> Equipos</h2>
                        <div class="insight-stats">
                            <span class="stat-p"><i class="fas fa-check-circle"></i> <?= $tot_suc_pro ?> Producción</span>
                            <span class="stat-r"><i class="fas fa-shield-alt"></i> <?= $tot_suc_res ?> Respaldo</span>
                        </div>
                    </div>
                </div>

                <div class="insight-card" style="border-left-color: <?= ($equipos_obsoletos > 0) ? '#dd4b39' : '#00a65a' ?>;">
                    <i class="fas fa-calendar-alt insight-icon" style="color: <?= ($equipos_obsoletos > 0) ? '#dd4b39' : '#00a65a' ?>;"></i>
                    <div class="insight-info">
                        <h4>Antigüedad (> 4 Años)</h4>
                        <h2 style="color: <?= ($equipos_obsoletos > 0) ? '#dd4b39' : '#00a65a' ?>;"><?= $equipos_obsoletos ?> Obsoletos</h2>
                        <div class="insight-stats">
                            <span><i class="fas fa-exclamation-triangle"></i> Revisar plan de renovación</span>
                        </div>
                    </div>
                </div>

                <div class="insight-card" style="border-left-color: <?= ($equipos_criticos > 0) ? '#dd4b39' : '#00a65a' ?>;">
                    <i class="fas fa-tachometer-alt insight-icon" style="color: <?= ($equipos_criticos > 0) ? '#dd4b39' : '#00a65a' ?>;"></i>
                    <div class="insight-info">
                        <h4>Vida Útil (Contador)</h4>
                        <h2 style="color: <?= ($equipos_criticos > 0) ? '#dd4b39' : '#00a65a' ?>;"><?= $equipos_criticos ?> Críticos</h2>
                        <div class="insight-stats">
                            <span class="stat-danger"><i class="fas fa-fire"></i> <?= $vida['excedido'] ?> Excedieron Límite</span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- CUADRICULA DE TABLAS -->
            <div class="reports-grid">
                
                <!-- COLUMNA IZQUIERDA: ZONAS Y SUCURSALES -->
                <div class="column-left">
                    <div class="report-box">
                        <div class="box-title"><i class="fas fa-map-marker-alt"></i> Distribución Geográfica y Uso</div>
                        <table class="report-table">
                            <thead>
                                <tr>
                                    <th rowspan="2" colspan="2" class="col-left" style="background:#fff; border:none; border-right:1px solid #ddd; border-bottom:1px solid #ddd;">ZONA / SUCURSAL</th>
                                    <th colspan="3" class="header-activos">Flota de Impresoras</th>
                                </tr>
                                <tr><th>Total Equipos</th><th>Producción</th><th>Respaldo</th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($reporte_zonas as $nombre_zona => $sucursales): ?>
                                    <?php $filas = count($sucursales); ?>
                                    <?php foreach ($sucursales as $index => $sucursal): ?>
                                        <tr>
                                            <?php if ($index === 0): ?><td rowspan="<?= $filas ?>" class="col-zone"><?= htmlspecialchars($nombre_zona) ?></td><?php endif; ?>
                                            <td class="col-left"><?= htmlspecialchars($sucursal['sucursal']) ?></td>
                                            <td><?= $sucursal['total_impresoras'] ?></td>
                                            <td><?= $sucursal['total_produccion'] ?></td>
                                            <td><?= $sucursal['total_respaldo'] ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endforeach; ?>
                                
                                <!-- HUERFANOS SUCURSAL -->
                                <?php if ($sin_sucursal['total_impresoras'] > 0): ?>
                                <tr class="row-alert">
                                    <td colspan="2" class="col-left"><i class="fas fa-exclamation-triangle"></i> Sin Sucursal Asignada</td>
                                    <td><?= $sin_sucursal['total_impresoras'] ?></td>
                                    <td><?= $sin_sucursal['total_produccion'] ?></td>
                                    <td><?= $sin_sucursal['total_respaldo'] ?></td>
                                </tr>
                                <?php endif; ?>

                                <tr class="row-total">
                                    <td colspan="2" class="col-left" style="text-align: right;">CUADRATURA TOTAL</td>
                                    <td><?= $tot_suc_imp ?></td>
                                    <td><?= $tot_suc_pro ?></td>
                                    <td><?= $tot_suc_res ?></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- COLUMNA DERECHA: MODELOS, ANTIGÜEDAD Y VIDA ÚTIL -->
                <div class="column-right">
                    
                    <!-- TABLA MODELOS -->
                    <div class="report-box">
                        <div class="box-title"><i class="fas fa-cubes"></i> Resumen por Modelo</div>
                        <table class="report-table">
                            <thead>
                                <tr>
                                    <th class="col-left">Modelo</th>
                                    <th>Total</th>
                                    <th>Prod.</th>
                                    <th>Resp.</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($datos_modelos as $mod): ?>
                                <tr>
                                    <td class="col-left"><?= htmlspecialchars($mod['modelo']) ?></td>
                                    <td><strong><?= $mod['total'] ?></strong></td>
                                    <td><?= $mod['produccion'] ?></td>
                                    <td><?= $mod['respaldo'] ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <!-- TABLA ANTIGÜEDAD -->
                    <div class="report-box">
                        <div class="box-title"><i class="fas fa-history"></i> Análisis de Antigüedad (Fecha Compra)</div>
                        <table class="report-table">
                            <tbody>
                                <tr>
                                    <td class="col-left" style="width: 70%;"><span class="badge-status" style="background:#00a65a; width:auto;">Nuevos</span> Menos de 1 año</td>
                                    <td><strong><?= $antiguedad['menos_1_ano'] ?></strong></td>
                                </tr>
                                <tr>
                                    <td class="col-left"><span class="badge-status" style="background:#3c8dbc; width:auto;">Regulares</span> De 1 a 2 años</td>
                                    <td><strong><?= $antiguedad['de_1_a_2_anos'] ?></strong></td>
                                </tr>
                                <tr>
                                    <td class="col-left"><span class="badge-status" style="background:#f39c12; width:auto;">Atención</span> De 2 a 4 años</td>
                                    <td><strong><?= $antiguedad['de_2_a_4_anos'] ?></strong></td>
                                </tr>
                                <tr>
                                    <td class="col-left"><span class="badge-status" style="background:#dd4b39; width:auto;">Obsoletos</span> Más de 4 años</td>
                                    <td><strong><?= $antiguedad['mas_4_anos'] ?></strong></td>
                                </tr>
                                <?php if($antiguedad['sin_fecha'] > 0): ?>
                                <tr class="row-alert">
                                    <td class="col-left"><i class="fas fa-exclamation-triangle"></i> Sin Fecha Registrada</td>
                                    <td><strong><?= $antiguedad['sin_fecha'] ?></strong></td>
                                </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>

                    <!-- TABLA VIDA ÚTIL -->
                    <div class="report-box">
                        <div class="box-title"><i class="fas fa-heartbeat"></i> Desgaste por Vida Útil (Contador Copias)</div>
                        <table class="report-table">
                            <tbody>
                                <tr>
                                    <td class="col-left" style="width: 70%;"><span class="badge-status" style="background:#00a65a;">Óptimo (< 50%)</span></td>
                                    <td><strong><?= $vida['optimo'] ?></strong></td>
                                </tr>
                                <tr>
                                    <td class="col-left"><span class="badge-status" style="background:#f39c12;">Medio (50% - 90%)</span></td>
                                    <td><strong><?= $vida['medio'] ?></strong></td>
                                </tr>
                                <tr>
                                    <td class="col-left"><span class="badge-status" style="background:#dd4b39;">Crítico (90% - 100%)</span></td>
                                    <td><strong><?= $vida['critico'] ?></strong></td>
                                </tr>
                                <tr>
                                    <td class="col-left"><span class="badge-status" style="background:#8b0000;">Excedido (> 100%)</span></td>
                                    <td><strong><?= $vida['excedido'] ?></strong></td>
                                </tr>
                                <?php if($vida['sin_datos'] > 0): ?>
                                <tr class="row-alert">
                                    <td class="col-left"><i class="fas fa-exclamation-triangle"></i> Contador / Límite en 0</td>
                                    <td><strong><?= $vida['sin_datos'] ?></strong></td>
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