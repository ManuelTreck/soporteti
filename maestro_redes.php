<?php
require 'conexion.php';
require 'auth.php';
// ==========================================
// PROCESAMIENTO CRUD - ENLACES (NIVEL 1)
// ==========================================
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['form_type']) && $_POST['form_type'] == 'enlace') {
    $id = $_POST['enlace_id'] ?? '';
    $sucursal = $_POST['sucursal'];
    $servicio = $_POST['servicio'];
    $tipo_enlace = $_POST['tipo_enlace'];
    $configuracion = $_POST['configuracion'];
    $velocidad_subida = $_POST['velocidad_subida'];
    $velocidad_bajada = $_POST['velocidad_bajada'];
    $fin_contrato = !empty($_POST['fin_contrato']) ? $_POST['fin_contrato'] : null;
    $costo_servicio = !empty($_POST['costo_servicio']) ? floatval($_POST['costo_servicio']) : 0;

    if (empty($id)) {
        $sql = "INSERT INTO redes_enlaces (sucursal, servicio, tipo_enlace, configuracion, velocidad_subida, velocidad_bajada, fin_contrato, costo_servicio) 
                VALUES (?,?,?,?,?,?,?,?)";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$sucursal, $servicio, $tipo_enlace, $configuracion, $velocidad_subida, $velocidad_bajada, $fin_contrato, $costo_servicio]);
    } else {
        $sql = "UPDATE redes_enlaces SET sucursal=?, servicio=?, tipo_enlace=?, configuracion=?, velocidad_subida=?, velocidad_bajada=?, fin_contrato=?, costo_servicio=? WHERE id=?";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$sucursal, $servicio, $tipo_enlace, $configuracion, $velocidad_subida, $velocidad_bajada, $fin_contrato, $costo_servicio, $id]);
    }
    header("Location: maestro_redes.php"); exit;
}

// ==========================================
// PROCESAMIENTO CRUD - EQUIPOS (NIVEL 2 Y 3)
// ==========================================
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['form_type']) && $_POST['form_type'] == 'equipo') {
    $id = $_POST['equipo_id'] ?? '';
    $sucursal = $_POST['sucursal_eq'];
    $nivel = $_POST['nivel'];
    $tipo_equipo = $_POST['tipo_equipo'];
    $marca = $_POST['marca'];
    $modelo = $_POST['modelo'];
    $ip_gestion = $_POST['ip_gestion'];
    $costo_licencia = !empty($_POST['costo_licencia']) ? floatval($_POST['costo_licencia']) : 0;
    $vencimiento_licencia = !empty($_POST['vencimiento_licencia']) ? $_POST['vencimiento_licencia'] : null;
    $costo_hardware = !empty($_POST['costo_hardware']) ? floatval($_POST['costo_hardware']) : 0;

    if (empty($id)) {
        $sql = "INSERT INTO redes_equipos (sucursal, nivel, tipo_equipo, marca, modelo, ip_gestion, costo_licencia, vencimiento_licencia, costo_hardware) 
                VALUES (?,?,?,?,?,?,?,?,?)";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$sucursal, $nivel, $tipo_equipo, $marca, $modelo, $ip_gestion, $costo_licencia, $vencimiento_licencia, $costo_hardware]);
    } else {
        $sql = "UPDATE redes_equipos SET sucursal=?, nivel=?, tipo_equipo=?, marca=?, modelo=?, ip_gestion=?, costo_licencia=?, vencimiento_licencia=?, costo_hardware=? WHERE id=?";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$sucursal, $nivel, $tipo_equipo, $marca, $modelo, $ip_gestion, $costo_licencia, $vencimiento_licencia, $costo_hardware, $id]);
    }
    header("Location: maestro_redes.php"); exit;
}

// ==========================================
// ELIMINAR REGISTROS
// ==========================================
if (isset($_GET['delete_enlace'])) {
    $pdo->prepare("DELETE FROM redes_enlaces WHERE id = ?")->execute([$_GET['delete_enlace']]);
    header("Location: maestro_redes.php"); exit;
}
if (isset($_GET['delete_equipo'])) {
    $pdo->prepare("DELETE FROM redes_equipos WHERE id = ?")->execute([$_GET['delete_equipo']]);
    header("Location: maestro_redes.php"); exit;
}

// ==========================================
// OBTENER DATOS PARA LAS TABLAS
// ==========================================
$enlaces = $pdo->query("SELECT * FROM redes_enlaces ORDER BY sucursal ASC, configuracion ASC")->fetchAll();
$equipos = $pdo->query("SELECT * FROM redes_equipos ORDER BY sucursal ASC, nivel ASC, tipo_equipo ASC")->fetchAll();

$pagina_actual = basename($_SERVER['PHP_SELF']);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Soporte IT - Maestro de Redes</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        :root { --topbar-bg: #009688; --sidebar-bg: #263238; --bg-color: #ecf0f5; }
        * { margin:0; padding:0; box-sizing: border-box; font-family: 'Segoe UI', sans-serif; }
        body { display: flex; height: 100vh; background: var(--bg-color); overflow: hidden; }
        
        /* === ESTILOS UNIFICADOS DEL MENÚ Y TOPBAR === */
        .sidebar { width: 250px; background: var(--sidebar-bg); color: #fff; flex-shrink: 0; display: flex; flex-direction: column; z-index: 10; }
        .sidebar-header { height: 60px; display: flex; align-items: center; justify-content: center; font-weight: bold; font-size: 18px; background: rgba(0,0,0,0.15); }
        .nav-menu { padding-top: 10px; overflow-y: auto; flex: 1; }
        .nav-menu a { display: block; padding: 14px 20px; color: #b8c7ce; text-decoration: none; font-size: 14px; border-left: 4px solid transparent; transition: all 0.2s ease; }
        .nav-menu a i { width: 25px; font-size: 16px; text-align: center; display: inline-block; margin-right: 5px; }
        .nav-menu a:hover, .nav-menu a.active { background: #37474f; color: #fff; border-left-color: var(--topbar-bg); }

        .main-content { flex: 1; display: flex; flex-direction: column; overflow: hidden; }
        .topbar { height: 60px; background: var(--topbar-bg); color: #fff; display: flex; align-items: center; justify-content: space-between; padding: 0 20px; flex-shrink: 0; }
        
        /* === ESTILOS DEL BUSCADOR GLOBAL === */
        .search-box { position: relative; width: 500px; }
        .search-box input { width: 100%; padding: 10px 15px 10px 40px; border-radius: 20px; border: none; background: rgba(255,255,255,0.2); color: #fff; outline: none; transition: 0.3s; }
        .search-box input:focus { background: rgba(255,255,255,0.3); }
        .search-box i { position: absolute; left: 15px; top: 50%; transform: translateY(-50%); color: rgba(255,255,255,0.8); }
        #results { position: absolute; top: 45px; width: 100%; background: #fff; border-radius: 5px; box-shadow: 0 5px 15px rgba(0,0,0,0.2); z-index: 1000; display: none; max-height: 300px; overflow-y: auto; }
        .item { padding: 10px 15px; border-bottom: 1px solid #eee; cursor: pointer; color: #333; display: flex; justify-content: space-between; font-size: 13px; }
        .item:hover { background: #f4f4f4; }
        /* ================================================== */
        
        .page-content { padding: 20px; display: flex; flex-direction: column; gap: 20px; height: calc(100vh - 60px); overflow-y: auto;}
        
        /* SISTEMA DE PESTAÑAS (TABS) */
        .tabs-container { display: flex; border-bottom: 2px solid #ddd; margin-bottom: 15px; }
        .tab-btn { background: none; border: none; padding: 12px 25px; font-size: 14px; font-weight: bold; color: #666; cursor: pointer; border-bottom: 3px solid transparent; transition: 0.3s; margin-bottom: -2px;}
        .tab-btn:hover { color: var(--topbar-bg); }
        .tab-btn.active { color: var(--topbar-bg); border-bottom-color: var(--topbar-bg); }
        .tab-content { display: none; gap: 20px; }
        .tab-content.active { display: flex; }

        .form-column { width: 35%; flex-shrink: 0; }
        .table-column { width: 65%; flex-grow: 1; }

        .box { background: #fff; border-top: 3px solid var(--topbar-bg); padding: 20px; border-radius: 3px; box-shadow: 0 1px 3px rgba(0,0,0,0.1); margin-bottom: 20px; }
        .section-header { font-size: 11px; font-weight: bold; text-transform: uppercase; color: #009688; background: #e0f2f1; padding: 6px 10px; margin: 15px 0 10px; border-radius: 3px; border-left: 3px solid #009688; display: flex; justify-content: space-between;}
        .form-group { margin-bottom: 10px; }
        .form-group label { display: block; font-size: 11px; font-weight: 700; color: #555; margin-bottom: 3px; }
        .form-control { width: 100%; padding: 6px; border: 1px solid #ddd; border-radius: 4px; font-size: 12px; outline: none;}
        .form-control:focus { border-color: var(--topbar-bg); }
        .row { display: flex; gap: 10px; }
        
        table { width: 100%; border-collapse: collapse; }
        th { background: #f4f4f4; padding: 10px; text-align: left; font-size: 11px; text-transform: uppercase; color: #555;}
        td { padding: 10px; border-bottom: 1px solid #eee; font-size: 12px; }
        
        .search-list-container { margin-bottom: 15px; position: relative; }
        .search-list-container i { position: absolute; left: 10px; top: 50%; transform: translateY(-50%); color: #888; }
        .search-list-input { width: 100%; padding: 8px 10px 8px 35px; border: 1px solid #ddd; border-radius: 20px; font-size: 13px; outline: none; }
        .search-list-input:focus { border-color: var(--topbar-bg); }

        .btn-save { background: var(--topbar-bg); color: #fff; border: none; padding: 10px; width: 100%; font-weight: bold; cursor: pointer; border-radius: 4px; margin-top: 15px; }
        .btn-action { color: #666; margin: 0 5px; text-decoration: none; cursor: pointer; transition: 0.2s;}
        .btn-action:hover { color: var(--topbar-bg); }
        .badge-status { padding: 3px 6px; border-radius: 3px; font-size: 10px; font-weight: bold; color: #fff; }
    </style>
</head>
<body>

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
            <div style="font-weight:600; width:200px;">Infraestructura de Red</div>
            
            <div class="search-box">
                <i class="fas fa-search"></i>
                <input type="text" id="q" placeholder="Buscar usuario para ver mapa relacional..." autocomplete="off">
                <div id="results"></div>
            </div>

            <div style="width:200px; text-align:right;"><i class="fas fa-bell"></i></div>
        </div>

        <div class="page-content">

            <!-- PESTAÑAS (TABS) -->
            <div class="tabs-container">
                <button class="tab-btn active" onclick="openTab('tab-enlaces')"><i class="fas fa-cloud"></i> Nivel 1: Enlaces WAN (Internet)</button>
                <button class="tab-btn" onclick="openTab('tab-equipos')"><i class="fas fa-network-wired"></i> Nivel 2 y 3: Hardware de Red</button>
            </div>

            <!-- CONTENIDO PESTAÑA 1: ENLACES -->
            <div id="tab-enlaces" class="tab-content active">
                <div class="form-column">
                    <div class="box">
                        <form action="maestro_redes.php" method="POST" id="formEnlace">
                            <input type="hidden" name="form_type" value="enlace">
                            <input type="hidden" name="enlace_id" id="enlace_id">
                            
                            <div class="section-header">Configuración del Enlace</div>
                            <div class="form-group">
                                <label>Sucursal</label>
                                <input type="text" name="sucursal" id="enlace_sucursal" class="form-control" required placeholder="Ej: Casa Matriz">
                            </div>
                            <div class="row">
                                <div class="form-group" style="flex:1"><label>Proveedor / Servicio</label><input type="text" name="servicio" id="enlace_servicio" class="form-control" required placeholder="Ej: Internet Claro, Starlink"></div>
                                <div class="form-group" style="flex:1"><label>Tipo de Enlace</label><input type="text" name="tipo_enlace" id="enlace_tipo" class="form-control" required placeholder="Ej: Fibra, Antena, 5G"></div>
                            </div>
                            
                            <div class="form-group">
                                <label>Rol en la Red</label>
                                <select name="configuracion" id="enlace_configuracion" class="form-control" required>
                                    <option value="Principal">Enlace Principal (Activo)</option>
                                    <option value="Respaldo">Enlace de Respaldo (Backup/Failover)</option>
                                </select>
                            </div>

                            <div class="section-header">Velocidad y Costos</div>
                            <div class="row">
                                <div class="form-group" style="flex:1"><label>Velocidad Subida</label><input type="text" name="velocidad_subida" id="enlace_subida" class="form-control" placeholder="Ej: 100 MB"></div>
                                <div class="form-group" style="flex:1"><label>Velocidad Bajada</label><input type="text" name="velocidad_bajada" id="enlace_bajada" class="form-control" placeholder="Ej: 500 MB"></div>
                            </div>
                            <div class="row">
                                <div class="form-group" style="flex:1"><label>Fin de Contrato</label><input type="date" name="fin_contrato" id="enlace_fin" class="form-control"></div>
                                <div class="form-group" style="flex:1"><label>Costo Servicio ($)</label><input type="number" step="0.01" name="costo_servicio" id="enlace_costo" class="form-control"></div>
                            </div>

                            <button type="submit" class="btn-save"><i class="fas fa-save"></i> GUARDAR ENLACE WAN</button>
                            <button type="reset" class="btn-save" style="background:#f4f4f4; color:#444; margin-top:5px;" onclick="document.getElementById('enlace_id').value=''">LIMPIAR FORMULARIO</button>
                        </form>
                    </div>
                </div>

                <div class="table-column">
                    <div class="box">
                        <div class="search-list-container">
                            <i class="fas fa-search"></i>
                            <input type="text" id="searchEnlaces" class="search-list-input" placeholder="Filtrar enlaces por sucursal o servicio..." onkeyup="filterTable('searchEnlaces', 'tableEnlaces')">
                        </div>
                        <div style="overflow-x:auto">
                            <table id="tableEnlaces">
                                <thead>
                                    <tr>
                                        <th>Sucursal</th>
                                        <th>Servicio / Enlace</th>
                                        <th>Rol</th>
                                        <th>Velocidad (Sub/Baj)</th>
                                        <th style="text-align:center">Acción</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($enlaces as $enl): ?>
                                    <tr>
                                        <td><strong><?= htmlspecialchars($enl['sucursal']) ?></strong></td>
                                        <td><?= htmlspecialchars($enl['servicio']) ?><br><small style="color:#888;"><?= htmlspecialchars($enl['tipo_enlace']) ?></small></td>
                                        <td>
                                            <?php if($enl['configuracion'] == 'Principal'): ?>
                                                <span class="badge-status" style="background:#00a65a;">Principal</span>
                                            <?php else: ?>
                                                <span class="badge-status" style="background:#f39c12;">Respaldo</span>
                                            <?php endif; ?>
                                        </td>
                                        <td><i class="fas fa-arrow-up" style="color:#dd4b39; font-size:10px;"></i> <?= htmlspecialchars($enl['velocidad_subida']) ?> &nbsp; <i class="fas fa-arrow-down" style="color:#00a65a; font-size:10px;"></i> <?= htmlspecialchars($enl['velocidad_bajada']) ?></td>
                                        <td style="text-align:center; white-space: nowrap;">
                                            <a class="btn-action" onclick='editarEnlace(<?= json_encode($enl) ?>)' title="Editar"><i class="fas fa-edit"></i></a>
                                            <a href="maestro_redes.php?delete_enlace=<?= $enl['id'] ?>" style="color:#dd4b39; margin-left:10px;" onclick="return confirm('¿Eliminar este enlace WAN?')"><i class="fas fa-trash"></i></a>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <!-- CONTENIDO PESTAÑA 2: EQUIPOS DE RED -->
            <div id="tab-equipos" class="tab-content">
                <div class="form-column">
                    <div class="box">
                        <form action="maestro_redes.php" method="POST" id="formEquipo">
                            <input type="hidden" name="form_type" value="equipo">
                            <input type="hidden" name="equipo_id" id="equipo_id">
                            
                            <div class="section-header">Identificación del Equipo</div>
                            <div class="form-group">
                                <label>Sucursal</label>
                                <input type="text" name="sucursal_eq" id="equipo_sucursal" class="form-control" required placeholder="Ej: Casa Matriz">
                            </div>
                            <div class="row">
                                <div class="form-group" style="flex:1">
                                    <label>Capa de Red (Nivel)</label>
                                    <select name="nivel" id="equipo_nivel" class="form-control" required>
                                        <option value="2">Nivel 2 (Core / Firewall / Router)</option>
                                        <option value="3">Nivel 3 (Distribución / Switch / AP)</option>
                                    </select>
                                </div>
                                <div class="form-group" style="flex:1"><label>Tipo de Equipo</label><input type="text" name="tipo_equipo" id="equipo_tipo" class="form-control" required placeholder="Ej: Firewall, Switch"></div>
                            </div>
                            <div class="row">
                                <div class="form-group" style="flex:1"><label>Marca</label><input type="text" name="marca" id="equipo_marca" class="form-control" placeholder="Ej: Ubiquiti, Fortinet"></div>
                                <div class="form-group" style="flex:1"><label>Modelo</label><input type="text" name="modelo" id="equipo_modelo" class="form-control"></div>
                            </div>

                            <div class="section-header">Gestión y Costos</div>
                            <div class="form-group">
                                <label>IP de Gestión (Admin)</label>
                                <input type="text" name="ip_gestion" id="equipo_ip" class="form-control" placeholder="Ej: 192.168.1.1">
                            </div>
                            <div class="row">
                                <div class="form-group" style="flex:1"><label>Costo Hardware ($)</label><input type="number" step="0.01" name="costo_hardware" id="equipo_costo_hw" class="form-control"></div>
                                <div class="form-group" style="flex:1"><label>Costo Licencia ($)</label><input type="number" step="0.01" name="costo_licencia" id="equipo_costo_lic" class="form-control"></div>
                            </div>
                            <div class="form-group">
                                <label>Vencimiento Licencia</label>
                                <input type="date" name="vencimiento_licencia" id="equipo_vencimiento" class="form-control">
                            </div>

                            <button type="submit" class="btn-save" style="background:#0073b7;"><i class="fas fa-save"></i> GUARDAR HARDWARE RED</button>
                            <button type="reset" class="btn-save" style="background:#f4f4f4; color:#444; margin-top:5px;" onclick="document.getElementById('equipo_id').value=''">LIMPIAR FORMULARIO</button>
                        </form>
                    </div>
                </div>

                <div class="table-column">
                    <div class="box">
                        <div class="search-list-container">
                            <i class="fas fa-search"></i>
                            <input type="text" id="searchEquipos" class="search-list-input" placeholder="Filtrar hardware por sucursal, marca o tipo..." onkeyup="filterTable('searchEquipos', 'tableEquipos')">
                        </div>
                        <div style="overflow-x:auto">
                            <table id="tableEquipos">
                                <thead>
                                    <tr>
                                        <th>Sucursal</th>
                                        <th>Hardware / Nivel</th>
                                        <th>Marca / Modelo</th>
                                        <th>IP Gestión</th>
                                        <th style="text-align:center">Acción</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($equipos as $eq): ?>
                                    <tr>
                                        <td><strong><?= htmlspecialchars($eq['sucursal']) ?></strong></td>
                                        <td>
                                            <?= htmlspecialchars($eq['tipo_equipo']) ?><br>
                                            <?php if($eq['nivel'] == 2): ?>
                                                <span class="badge-status" style="background:#605ca8;">Nivel 2 (Core)</span>
                                            <?php else: ?>
                                                <span class="badge-status" style="background:#3c8dbc;">Nivel 3 (Dist/Acceso)</span>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= htmlspecialchars($eq['marca']) ?> <br><small><?= htmlspecialchars($eq['modelo']) ?></small></td>
                                        <td style="font-family:monospace; color:#009688; font-weight:bold;"><?= htmlspecialchars($eq['ip_gestion']) ?></td>
                                        <td style="text-align:center; white-space: nowrap;">
                                            <a class="btn-action" onclick='editarEquipo(<?= json_encode($eq) ?>)' title="Editar"><i class="fas fa-edit"></i></a>
                                            <a href="maestro_redes.php?delete_equipo=<?= $eq['id'] ?>" style="color:#dd4b39; margin-left:10px;" onclick="return confirm('¿Eliminar este hardware de la red?')"><i class="fas fa-trash"></i></a>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

        </div>
    </div>

    <script>
    // 1. SISTEMA DE PESTAÑAS
    function openTab(tabName) {
        let i, tabcontent, tablinks;
        tabcontent = document.getElementsByClassName("tab-content");
        for (i = 0; i < tabcontent.length; i++) {
            tabcontent[i].classList.remove("active");
        }
        tablinks = document.getElementsByClassName("tab-btn");
        for (i = 0; i < tablinks.length; i++) {
            tablinks[i].classList.remove("active");
        }
        document.getElementById(tabName).classList.add("active");
        event.currentTarget.classList.add("active");
    }

    // 2. BUSCADOR LOCAL REUTILIZABLE PARA TABLAS
    function filterTable(inputId, tableId) {
        let input = document.getElementById(inputId);
        let filter = input.value.toLowerCase();
        let table = document.getElementById(tableId);
        let tr = table.getElementsByTagName("tr");

        for (let i = 1; i < tr.length; i++) {
            let visible = false;
            let tds = tr[i].getElementsByTagName("td");
            for (let j = 0; j < tds.length - 1; j++) {
                if (tds[j] && tds[j].innerText.toLowerCase().indexOf(filter) > -1) {
                    visible = true;
                }
            }
            tr[i].style.display = visible ? "" : "none";
        }
    }

    // 3. LLENAR FORMULARIOS PARA EDICIÓN
    function editarEnlace(d) {
        document.getElementById('enlace_id').value = d.id;
        document.getElementById('enlace_sucursal').value = d.sucursal;
        document.getElementById('enlace_servicio').value = d.servicio;
        document.getElementById('enlace_tipo').value = d.tipo_enlace;
        document.getElementById('enlace_configuracion').value = d.configuracion;
        document.getElementById('enlace_subida').value = d.velocidad_subida;
        document.getElementById('enlace_bajada').value = d.velocidad_bajada;
        document.getElementById('enlace_fin').value = d.fin_contrato || '';
        document.getElementById('enlace_costo').value = d.costo_servicio || '';
    }

    function editarEquipo(d) {
        document.getElementById('equipo_id').value = d.id;
        document.getElementById('equipo_sucursal').value = d.sucursal;
        document.getElementById('equipo_nivel').value = d.nivel;
        document.getElementById('equipo_tipo').value = d.tipo_equipo;
        document.getElementById('equipo_marca').value = d.marca;
        document.getElementById('equipo_modelo').value = d.modelo;
        document.getElementById('equipo_ip').value = d.ip_gestion;
        document.getElementById('equipo_costo_hw').value = d.costo_hardware || '';
        document.getElementById('equipo_costo_lic').value = d.costo_licencia || '';
        document.getElementById('equipo_vencimiento').value = d.vencimiento_licencia || '';
    }

    // 4. AUTOCOMPLETADO GLOBAL (TOPBAR) APUNTA A MAPA.PHP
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