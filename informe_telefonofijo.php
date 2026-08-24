<?php
require 'conexion.php';
require 'auth.php';
// Filtro base: Solo usuarios activos
$filtro_activos = "(u.bloqueado = 'No' OR u.bloqueado IS NULL)";

// ==========================================
// 1. REPORTE POR SUCURSAL: USUARIOS VS TELÉFONOS FIJOS
// ==========================================
$sql_sucursales = "
    SELECT 
        s.zona, 
        s.nombre AS sucursal, 
        COUNT(u.rut) AS total_usuarios,
        SUM(CASE WHEN (u.numero_fijo IS NOT NULL AND TRIM(u.numero_fijo) != '') OR (u.anexo IS NOT NULL AND TRIM(u.anexo) != '') THEN 1 ELSE 0 END) AS total_fijos
    FROM sucursales s
    LEFT JOIN usuarios u ON s.nombre = u.sucursal AND $filtro_activos
    GROUP BY s.zona, s.nombre, s.orden
    ORDER BY s.orden ASC
";
$stmt_suc = $pdo->query($sql_sucursales);
$datos_sucursales = $stmt_suc->fetchAll(PDO::FETCH_ASSOC);

// Atrapar Usuarios/Teléfonos SIN SUCURSAL
$sql_sin_sucursal = "
    SELECT 
        COUNT(rut) AS total_usuarios,
        SUM(CASE WHEN (numero_fijo IS NOT NULL AND TRIM(numero_fijo) != '') OR (anexo IS NOT NULL AND TRIM(anexo) != '') THEN 1 ELSE 0 END) AS total_fijos
    FROM usuarios u
    WHERE $filtro_activos AND (u.sucursal IS NULL OR TRIM(u.sucursal) = '' OR u.sucursal NOT IN (SELECT nombre FROM sucursales))
";
$sin_sucursal = $pdo->query($sql_sin_sucursal)->fetch(PDO::FETCH_ASSOC);

$reporte_zonas = [];
$tot_suc_u = $tot_suc_fijos = 0;

foreach ($datos_sucursales as $row) {
    // Calculamos la brecha: Cuántos teléfonos faltan para cubrir a todos los usuarios de la sucursal (mínimo 0)
    $row['brecha'] = max(0, $row['total_usuarios'] - $row['total_fijos']); 
    $reporte_zonas[$row['zona']][] = $row;
    $tot_suc_u += $row['total_usuarios'];
    $tot_suc_fijos += $row['total_fijos'];
}

// Sumar los huérfanos
$tot_suc_u += $sin_sucursal['total_usuarios'];
$tot_suc_fijos += $sin_sucursal['total_fijos'];
$brecha_total = max(0, $tot_suc_u - $tot_suc_fijos);

// ==========================================
// 2. REPORTE POR CÓDIGO DE ANEXO Y SUCURSAL
// ==========================================
// Extrae el prefijo del anexo (ej. '900' de '901') asumiendo 3 o 4 dígitos
$sql_anexos = "
    SELECT 
        u.sucursal,
        CASE 
            WHEN LENGTH(TRIM(u.anexo)) >= 3 THEN SUBSTRING(TRIM(u.anexo), 1, LENGTH(TRIM(u.anexo)) - 2) || '00' 
            ELSE 'Otros' 
        END AS serie_anexo,
        COUNT(u.rut) AS cantidad
    FROM usuarios u
    WHERE $filtro_activos AND u.anexo IS NOT NULL AND TRIM(u.anexo) != ''
    GROUP BY u.sucursal, serie_anexo
    ORDER BY u.sucursal ASC, cantidad DESC
";
$datos_anexos = $pdo->query($sql_anexos)->fetchAll(PDO::FETCH_ASSOC);

// ==========================================
// 3. REPORTE POR MODELO DE TELÉFONO FIJO
// ==========================================
$sql_modelos = "
    SELECT 
        IFNULL(NULLIF(TRIM(modelo_telefono_fijo), ''), 'Sin Modelo') AS modelo,
        COUNT(rut) AS total
    FROM usuarios u
    WHERE $filtro_activos AND ((numero_fijo IS NOT NULL AND TRIM(numero_fijo) != '') OR (anexo IS NOT NULL AND TRIM(anexo) != ''))
    GROUP BY modelo
    ORDER BY CASE WHEN modelo = 'Sin Modelo' THEN 1 ELSE 0 END, total DESC
";
$datos_modelos = $pdo->query($sql_modelos)->fetchAll(PDO::FETCH_ASSOC);


$pagina_actual = basename($_SERVER['PHP_SELF']);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Soporte IT - Informe Telefonía Fija</title>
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
                <h2><i class="fas fa-phone-alt" style="color:var(--topbar-bg)"></i> Analítica de Telefonía Fija (<?= $tot_suc_fijos ?> Equipos)</h2>
                <a href="index.php" class="btn-back"><i class="fas fa-arrow-left"></i> Volver al Dashboard</a>
            </div>

            <!-- DASHBOARD DE INSIGHTS -->
            <div class="insights-grid">
                <div class="insight-card" style="border-left-color: #ff851b;">
                    <i class="fas fa-phone-square-alt insight-icon" style="color: #ff851b;"></i>
                    <div class="insight-info">
                        <h4>Despliegue General</h4>
                        <h2 style="color: #ff851b;"><?= $tot_suc_fijos ?> Equipos Instalados</h2>
                        <div class="insight-stats">
                            <span><i class="fas fa-users"></i> De <?= $tot_suc_u ?> Usuarios Activos</span>
                        </div>
                    </div>
                </div>

                <div class="insight-card" style="border-left-color: <?= ($brecha_total > 0) ? '#dd4b39' : '#00a65a' ?>;">
                    <i class="fas fa-exclamation-triangle insight-icon" style="color: <?= ($brecha_total > 0) ? '#dd4b39' : '#00a65a' ?>;"></i>
                    <div class="insight-info">
                        <h4>Brecha de Equipamiento</h4>
                        <h2 style="color: <?= ($brecha_total > 0) ? '#dd4b39' : '#00a65a' ?>;">Faltan <?= $brecha_total ?> Equipos</h2>
                        <div class="insight-stats">
                            <span class="<?= ($brecha_total > 0) ? 'stat-danger' : '' ?>"><i class="fas fa-info-circle"></i> Para cobertura 100% (1 a 1)</span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- CUADRICULA DE TABLAS -->
            <div class="reports-grid">
                
                <!-- COLUMNA IZQUIERDA: ZONAS Y SUCURSALES -->
                <div class="column-left">
                    <div class="report-box">
                        <div class="box-title"><i class="fas fa-map-marker-alt"></i> Distribución y Brecha por Sucursal</div>
                        <table class="report-table">
                            <thead>
                                <tr>
                                    <th rowspan="2" colspan="2" class="col-left" style="background:#fff; border:none; border-right:1px solid #ddd; border-bottom:1px solid #ddd;">ZONA / SUCURSAL</th>
                                    <th colspan="3" class="header-activos">Cobertura Fija</th>
                                </tr>
                                <tr><th>Usuarios Activos</th><th>Fijos Instalados</th><th>Brecha (Faltan)</th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($reporte_zonas as $nombre_zona => $sucursales): ?>
                                    <?php $filas = count($sucursales); ?>
                                    <?php foreach ($sucursales as $index => $sucursal): ?>
                                        <tr>
                                            <?php if ($index === 0): ?><td rowspan="<?= $filas ?>" class="col-zone"><?= htmlspecialchars($nombre_zona) ?></td><?php endif; ?>
                                            <td class="col-left"><?= htmlspecialchars($sucursal['sucursal']) ?></td>
                                            <td><?= $sucursal['total_usuarios'] ?></td>
                                            <td><strong><?= $sucursal['total_fijos'] ?></strong></td>
                                            <td style="<?= ($sucursal['brecha'] > 0) ? 'color:#dd4b39; font-weight:bold;' : 'color:#00a65a;' ?>"><?= $sucursal['brecha'] ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endforeach; ?>
                                
                                <!-- HUERFANOS SUCURSAL -->
                                <?php if ($sin_sucursal['total_usuarios'] > 0): ?>
                                <?php $brecha_sin = max(0, $sin_sucursal['total_usuarios'] - $sin_sucursal['total_fijos']); ?>
                                <tr class="row-alert">
                                    <td colspan="2" class="col-left"><i class="fas fa-exclamation-triangle"></i> Usuarios Sin Sucursal</td>
                                    <td><?= $sin_sucursal['total_usuarios'] ?></td>
                                    <td><strong><?= $sin_sucursal['total_fijos'] ?></strong></td>
                                    <td><?= $brecha_sin ?></td>
                                </tr>
                                <?php endif; ?>

                                <tr class="row-total">
                                    <td colspan="2" class="col-left" style="text-align: right;">CUADRATURA TOTAL</td>
                                    <td><?= $tot_suc_u ?></td>
                                    <td><?= $tot_suc_fijos ?></td>
                                    <td style="color:#dd4b39;"><?= $brecha_total ?></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- COLUMNA DERECHA: ANEXOS Y MODELOS -->
                <div class="column-right">
                    
                    <!-- TABLA SERIES ANEXOS -->
                    <div class="report-box">
                        <div class="box-title"><i class="fas fa-list-ol"></i> Codificación de Anexos por Sucursal</div>
                        <table class="report-table">
                            <thead>
                                <tr>
                                    <th class="col-left">Sucursal</th>
                                    <th>Serie Detectada</th>
                                    <th>Cant. Anexos</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($datos_anexos as $anexo): ?>
                                <tr>
                                    <td class="col-left"><?= htmlspecialchars($anexo['sucursal']) ?></td>
                                    <td><span style="background:#e0f2f1; padding:3px 8px; border-radius:3px; color:#00796b; font-weight:bold;"><?= htmlspecialchars($anexo['serie_anexo']) ?></span></td>
                                    <td><?= $anexo['cantidad'] ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <!-- TABLA MODELOS -->
                    <div class="report-box">
                        <div class="box-title"><i class="fas fa-phone"></i> Resumen por Modelo de Teléfono</div>
                        <table class="report-table">
                            <thead>
                                <tr>
                                    <th class="col-left">Modelo de Equipo</th>
                                    <th>Total Instalados</th>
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