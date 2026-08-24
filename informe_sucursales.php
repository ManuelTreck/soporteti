<?php
require 'conexion.php';
require 'auth.php';
// Filtro base: Solo usuarios activos
$filtro_activos = "(u.bloqueado = 'No' OR u.bloqueado IS NULL)";

// ==========================================
// REPORTE POR ZONAS Y SUCURSALES (SÓLO USUARIOS)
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

// Atrapar Usuarios SIN SUCURSAL
$sql_sin_sucursal = "
    SELECT 
        COUNT(rut) AS total_usuarios,
        SUM(CASE WHEN sexo = 'Femenino' THEN 1 ELSE 0 END) AS total_mujeres,
        SUM(CASE WHEN sexo = 'Masculino' THEN 1 ELSE 0 END) AS total_hombres
    FROM usuarios u
    WHERE $filtro_activos AND (u.sucursal IS NULL OR TRIM(u.sucursal) = '' OR u.sucursal NOT IN (SELECT nombre FROM sucursales))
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

$tot_suc_u += $sin_sucursal['total_usuarios'];
$tot_suc_m += $sin_sucursal['total_mujeres'];
$tot_suc_h += $sin_sucursal['total_hombres'];

$pagina_actual = basename($_SERVER['PHP_SELF']);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Soporte IT - Informe de Sucursales</title>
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

        .page-content { padding: 20px; overflow-y: auto; height: calc(100vh - 60px); display: flex; justify-content: center; }

        /* TABLAS DE REPORTE */
        .report-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
        .report-header h2 { color: #333; font-size: 20px; }
        .btn-back { background: #fff; color: #555; border: 1px solid #ccc; padding: 6px 15px; border-radius: 4px; text-decoration: none; font-size: 13px; font-weight: bold; transition: 0.2s; }
        .btn-back:hover { background: #eee; }

        .report-container { width: 100%; max-width: 800px; }

        .report-box { background: #fff; border-radius: 4px; border-top: 3px solid var(--topbar-bg); box-shadow: 0 2px 4px rgba(0,0,0,0.05); overflow: hidden; }

        table.report-table { width: 100%; border-collapse: collapse; font-size: 13px; }
        table.report-table th, table.report-table td { padding: 12px 15px; border: 1px solid #ddd; text-align: center; }
        table.report-table th { background: #f8f9fa; color: #333; font-weight: bold; }
        table.report-table th.col-left { text-align: left; }
        table.report-table td.col-left { text-align: left; font-weight: 500; color: #444; }
        table.report-table td.col-zone { text-align: left; font-weight: bold; background: #fafafa; vertical-align: top; }
        
        tr.row-total { background: #e0f2f1; font-weight: bold; }
        tr.row-total td { color: #00796b; font-size: 14px; }
        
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
            <div style="font-weight:600; width:200px;">SISTEMA CENTRAL</div>
            
            <div class="search-box">
                <i class="fas fa-search"></i>
                <input type="text" id="q" placeholder="Buscar usuario para ver mapa relacional..." autocomplete="off">
                <div id="results"></div>
            </div>

            <div style="width:200px; text-align:right;"><i class="fas fa-bell"></i></div>
        </div>

        <div class="page-content">
            
            <div class="report-container">
                <div class="report-header">
                    <h2><i class="fas fa-building" style="color:var(--topbar-bg)"></i> Reporte de Sucursales y Dotación</h2>
                    <a href="index.php" class="btn-back"><i class="fas fa-arrow-left"></i> Volver al Dashboard</a>
                </div>

                <div class="report-box">
                    <table class="report-table">
                        <thead>
                            <tr>
                                <th rowspan="2" colspan="2" class="col-left" style="background:#fff; border:none; border-right:1px solid #ddd; border-bottom:1px solid #ddd;">ZONA / SUCURSAL</th>
                                <th colspan="3" class="header-activos">Usuarios Activos</th>
                            </tr>
                            <tr><th>Total Personal</th><th>Mujeres</th><th>Hombres</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($reporte_zonas as $nombre_zona => $sucursales): ?>
                                <?php $filas = count($sucursales); ?>
                                <?php foreach ($sucursales as $index => $sucursal): ?>
                                    <tr>
                                        <?php if ($index === 0): ?><td rowspan="<?= $filas ?>" class="col-zone"><?= htmlspecialchars($nombre_zona) ?></td><?php endif; ?>
                                        <td class="col-left"><?= htmlspecialchars($sucursal['sucursal']) ?></td>
                                        <td><strong><?= $sucursal['total_usuarios'] ?></strong></td>
                                        <td><?= $sucursal['total_mujeres'] ?></td>
                                        <td><?= $sucursal['total_hombres'] ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endforeach; ?>
                            
                            <!-- HUERFANOS SUCURSAL -->
                            <?php if ($sin_sucursal['total_usuarios'] > 0): ?>
                            <tr class="row-alert">
                                <td colspan="2" class="col-left"><i class="fas fa-exclamation-triangle"></i> Sin Sucursal Asignada</td>
                                <td><strong><?= $sin_sucursal['total_usuarios'] ?></strong></td>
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