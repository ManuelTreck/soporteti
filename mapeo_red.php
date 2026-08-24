<?php
// Módulo de Mapeo de Red Analítico (Agrupado por Segmento y Sucursal)
require 'conexion.php';
require 'auth.php';
// 1. Aprender la topología de la red desde la base de datos
// Extraemos todas las IPs y Sucursales de las impresoras para mapear qué segmento es de dónde
$stmt = $pdo->query("SELECT sucursal, ip FROM impresoras WHERE ip IS NOT NULL AND ip != ''");
$impresoras_db = $stmt->fetchAll();

$mapa_segmentos = []; // Guardará el formato: ['10.100.1' => 'Santiago']
foreach ($impresoras_db as $row) {
    $ip_limpia = trim($row['ip']);
    $partes = explode('.', $ip_limpia);
    // Verificamos que sea una IP IPv4 válida
    if (count($partes) == 4) {
        $red = $partes[0] . '.' . $partes[1] . '.' . $partes[2];
        $mapa_segmentos[$red] = $row['sucursal'];
    }
}

// 2. Escaneo en vivo de la caché ARP local
$arp_output = shell_exec('arp -a');
$dispositivos_vivos = [];

if (preg_match_all('/([0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3})\s+([0-9a-fA-F\-]{17})\s+(\S+)/i', $arp_output, $matches)) {
    $ips = $matches[1];
    $macs = $matches[2];

    for ($i = 0; $i < count($ips); $i++) {
        // Filtramos broadcasts e IPs locales del sistema
        if ($ips[$i] == '255.255.255.255' || strpos($ips[$i], '224.') === 0 || strpos($ips[$i], '239.') === 0 || $ips[$i] == '127.0.0.1') continue;
        
        $mac_limpia = strtoupper(str_replace('-', ':', $macs[$i]));
        $prefijo_mac = substr($mac_limpia, 0, 8); 

        $dispositivos_vivos[] = [
            'ip' => $ips[$i],
            'mac' => $mac_limpia,
            'prefijo' => $prefijo_mac
        ];
    }
}

// 3. Base de datos de Fabricantes orientada a clasificar en tus columnas específicas
$fabricantes = [
    // Impresoras
    '00:1E:8F' => 'Canon', '00:80:77' => 'Brother', '00:00:74' => 'Ricoh',
    '00:26:73' => 'Ricoh', 'FC:2A:9C' => 'Ricoh', '34:C3:D2' => 'Ricoh',
    '00:11:0A' => 'HP', '3C:D9:2B' => 'HP', '00:1B:A8' => 'Epson',
    // Móviles y Tablets
    '28:CF:E9' => 'Apple', '00:25:00' => 'Apple', '00:1A:11' => 'Google',
    'CC:FA:00' => 'Samsung', '04:18:0F' => 'Samsung', 'A4:9A:58' => 'Xiaomi',
    // Access Points y Switches (Infraestructura)
    'F4:C2:B3' => 'Ubiquiti', 'B4:FB:E4' => 'Ubiquiti', '00:21:CC' => 'Cisco',
    '00:1D:7E' => 'Cisco', '00:25:9C' => 'Cisco (Meraki)',
    // PCs y Notebooks
    '00:14:22' => 'Dell', '00:15:5D' => 'Microsoft', '00:50:56' => 'VMware',
    '08:00:27' => 'VirtualBox', 'E0:DB:55' => 'Dell'
];

function clasificarDispositivo($ip, $prefijo, $fabricantes) {
    $fab = $fabricantes[$prefijo] ?? 'Desconocido';
    $columna_destino = 'Otros dispositivos'; // Valor por defecto

    // Lógica de asignación a columnas
    if (strpos($fab, 'Ricoh') !== false || strpos($fab, 'HP') !== false || strpos($fab, 'Epson') !== false || strpos($fab, 'Brother') !== false || strpos($fab, 'Canon') !== false) {
        $columna_destino = 'Impresoras';
    } elseif (strpos($fab, 'Apple') !== false || strpos($fab, 'Samsung') !== false || strpos($fab, 'Xiaomi') !== false || strpos($fab, 'Google') !== false) {
        $columna_destino = 'Teléfonos Móviles';
    } elseif (strpos($fab, 'Dell') !== false || strpos($fab, 'Microsoft') !== false || strpos($fab, 'VMware') !== false || strpos($fab, 'VirtualBox') !== false) {
        $columna_destino = 'Pc Conectados';
    } elseif (strpos($fab, 'Ubiquiti') !== false || strpos($fab, 'Cisco') !== false) {
        $columna_destino = 'Ap';
    }

    // Doble validación por puertos para mayor precisión
    // Si asume que es móvil/desconocido, pero tiene el puerto 9100 abierto, lo corregimos a Impresora
    if ($columna_destino == 'Otros dispositivos' || $columna_destino == 'Teléfonos Móviles') {
        $conexion_imp = @fsockopen($ip, 9100, $errno, $errstr, 0.1);
        if (is_resource($conexion_imp)) {
            fclose($conexion_imp);
            $columna_destino = 'Impresoras';
        } else {
            // Si es la IP .1 o .254 y responde al puerto 80, suele ser el Router/AP
            if (strpos($ip, '.1') === strlen($ip) - 2 || strpos($ip, '.254') === strlen($ip) - 4) {
                $conexion_web = @fsockopen($ip, 80, $errno, $errstr, 0.1);
                if (is_resource($conexion_web)) {
                    fclose($conexion_web);
                    $columna_destino = 'Ap'; 
                }
            }
        }
    }

    return $columna_destino;
}

// 4. Preparar la tabla de resultados pre-poblando con las sucursales conocidas
$resumen_red = [];

foreach ($mapa_segmentos as $red => $sucursal) {
    $resumen_red[$red] = [
        'desde' => $red . '.1',
        'hasta' => $red . '.255', // Según tu imagen, el límite superior usado
        'sucursal' => $sucursal,
        'Pc Conectados' => 0,
        'Impresoras' => 0,
        'Ap' => 0,
        'Teléfonos Móviles' => 0,
        'Otros dispositivos' => 0,
        'Total Conexiones' => 0
    ];
}

// 5. Contar y sumar equipos vivos
foreach ($dispositivos_vivos as $disp) {
    $partes = explode('.', $disp['ip']);
    $red = $partes[0] . '.' . $partes[1] . '.' . $partes[2];
    
    $categoria = clasificarDispositivo($disp['ip'], $disp['prefijo'], $fabricantes);

    // Si encontramos tráfico de un segmento que NO está registrado en la base de datos
    if (!isset($resumen_red[$red])) {
        $resumen_red[$red] = [
            'desde' => $red . '.1',
            'hasta' => $red . '.255',
            'sucursal' => 'Segmento No Registrado (VPN/Local)',
            'Pc Conectados' => 0,
            'Impresoras' => 0,
            'Ap' => 0,
            'Teléfonos Móviles' => 0,
            'Otros dispositivos' => 0,
            'Total Conexiones' => 0
        ];
    }

    $resumen_red[$red][$categoria]++;
    $resumen_red[$red]['Total Conexiones']++;
}

// Ordenar por sucursal alfabéticamente
uasort($resumen_red, function($a, $b) {
    return strcmp($a['sucursal'], $b['sucursal']);
});

?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Soporte - Resumen de Red</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        :root {
            --topbar-bg: #009688; 
            --sidebar-bg: #263238; 
            --sidebar-hover: #37474f;
            --bg-color: #ecf0f5; 
            --text-main: #333;
            --border-color: #d2d6de;
            --white: #ffffff;
        }

        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
        body { display: flex; height: 100vh; background-color: var(--bg-color); color: var(--text-main); overflow: hidden; }
        
        .sidebar { width: 250px; background-color: var(--sidebar-bg); display: flex; flex-direction: column; color: var(--white); z-index: 10; }
        .sidebar-header { height: 60px; background-color: rgba(0,0,0,0.1); display: flex; align-items: center; justify-content: center; font-size: 20px; font-weight: bold; }
        .user-panel { padding: 20px; display: flex; align-items: center; gap: 15px; border-bottom: 1px solid rgba(255,255,255,0.1); }
        .user-panel img { width: 40px; height: 40px; border-radius: 50%; background: #ccc; }
        .user-panel .info p { font-weight: bold; font-size: 14px; margin-bottom: 3px; }
        .user-panel .info small { font-size: 11px; color: #a0a0a0; }
        .nav-menu { list-style: none; padding-top: 10px; }
        .nav-menu a { display: flex; align-items: center; padding: 12px 20px; color: #b8c7ce; text-decoration: none; font-size: 14px; transition: 0.2s; }
        .nav-menu a i { width: 25px; font-size: 16px; }
        .nav-menu a:hover, .nav-menu a.active { background-color: var(--sidebar-hover); color: var(--white); border-left: 4px solid var(--topbar-bg); }

        .main-content { flex: 1; display: flex; flex-direction: column; overflow: hidden; }
        .topbar { height: 60px; background-color: var(--topbar-bg); display: flex; align-items: center; justify-content: space-between; padding: 0 20px; color: var(--white); box-shadow: 0 2px 4px rgba(0,0,0,0.1); }
        .page-content { padding: 20px; overflow-y: auto; height: calc(100vh - 60px); }
        
        .box { background: var(--white); border-radius: 3px; border-top: 3px solid var(--topbar-bg); box-shadow: 0 1px 1px rgba(0,0,0,0.1); padding: 20px; margin-bottom: 20px;}
        .box-title { font-size: 18px; font-weight: 600; margin-bottom: 20px; padding-bottom: 10px; border-bottom: 1px solid var(--border-color); display: flex; align-items: center; justify-content: space-between;}
        
        /* Estilos de Tabla adaptados a la solicitud */
        .table-responsive { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; text-align: center; }
        th, td { padding: 12px 10px; border: 1px solid #ddd; font-size: 13px; }
        th { background-color: #f0f0f0; font-weight: bold; color: #333; text-transform: uppercase; font-size: 12px;}
        tr:hover { background-color: #f9f9f9; }
        
        /* Celdas con alto tráfico resaltadas */
        .highlight-red { background-color: #ffeaea; font-weight: bold; color: #d32f2f; }
        .highlight-yellow { background-color: #fff8e1; font-weight: bold; color: #f57c00; }
        
        .btn-refresh { background-color: var(--topbar-bg); color: white; border: none; padding: 8px 15px; border-radius: 4px; cursor: pointer; font-weight: bold; text-decoration: none;}
        .btn-refresh:hover { background-color: #00796b; }
    </style>
</head>
<body>

    <div class="sidebar">
        <div class="sidebar-header"><span>SOPORTE</span></div>
        <div class="user-panel">
            <img src="https://ui-avatars.com/api/?name=Admin&background=009688&color=fff" alt="User Image">
            <div class="info"><p>Administrador</p><small><i class="fas fa-circle" style="color: #3c763d; font-size: 8px;"></i> Online</small></div>
        </div>
        <ul class="nav-menu">
            <li><a href="index.php"><i class="fas fa-tachometer-alt"></i> Panel de Control</a></li>
            <li><a href="impresoras.php"><i class="fas fa-print"></i> Impresoras</a></li>
            <li><a href="mapeo_red.php" class="active"><i class="fas fa-network-wired"></i> Rastreo de Red</a></li>
        </ul>
    </div>

    <div class="main-content">
        <div class="topbar">
            <div><i class="fas fa-bars"></i> <span style="font-weight: 600; margin-left:15px;">Sistema de Soporte</span></div>
            <div><i class="fas fa-bell"></i></div>
        </div>

        <div class="page-content">

            <div class="box">
                <div class="box-title">
                    <div><i class="fas fa-server" style="color: var(--topbar-bg);"></i> Estado y Recarga de Conexiones por Sucursal</div>
                    <a href="mapeo_red.php" class="btn-refresh"><i class="fas fa-sync-alt"></i> Analizar Red Local</a>
                </div>
                
                <div class="table-responsive">
                    <table>
                        <thead>
                            <tr>
                                <th>Segmento (Desde)</th>
                                <th>Segmento (Hasta)</th>
                                <th>Sucursal</th>
                                <th>Pc Conectados</th>
                                <th>Impresoras</th>
                                <th>Ap</th>
                                <th>Teléfonos Móviles</th>
                                <th>Otros dispositivos</th>
                                <th style="background-color: #e0e0e0;">Total Conexiones</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($resumen_red as $datos): ?>
                            <tr>
                                <td><?= htmlspecialchars($datos['desde']) ?></td>
                                <td><?= htmlspecialchars($datos['hasta']) ?></td>
                                <td style="font-weight: bold; text-align: left; padding-left: 15px; color: #009688;"><?= htmlspecialchars($datos['sucursal']) ?></td>
                                
                                <td><?= $datos['Pc Conectados'] == 0 ? '-' : $datos['Pc Conectados'] ?></td>
                                <td><?= $datos['Impresoras'] == 0 ? '-' : $datos['Impresoras'] ?></td>
                                <td><?= $datos['Ap'] == 0 ? '-' : $datos['Ap'] ?></td>
                                <td><?= $datos['Teléfonos Móviles'] == 0 ? '-' : $datos['Teléfonos Móviles'] ?></td>
                                <td><?= $datos['Otros dispositivos'] == 0 ? '-' : $datos['Otros dispositivos'] ?></td>
                                
                                <?php 
                                    // Logica visual rápida para identificar redes saturadas
                                    $clase_total = "";
                                    if ($datos['Total Conexiones'] > 50) $clase_total = "highlight-red";
                                    elseif ($datos['Total Conexiones'] > 20) $clase_total = "highlight-yellow";
                                ?>
                                <td class="<?= $clase_total ?>" style="font-size: 15px;">
                                    <?= $datos['Total Conexiones'] ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                            
                            <?php if(empty($resumen_red)): ?>
                            <tr>
                                <td colspan="9" style="padding: 20px; color: #888;">
                                    No hay segmentos registrados en la base de datos de impresoras ni tráfico detectado localmente.
                                </td>
                            </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div style="background-color: #e8f4f8; border-left: 4px solid #00c0ef; padding: 15px; border-radius: 4px; font-size: 13px; color: #444;">
                <strong><i class="fas fa-info-circle"></i> ¿Cómo funciona este análisis?</strong><br>
                El sistema lee tu tabla de <code>impresoras</code> para construir automáticamente el mapa de segmentos de IP vinculados a cada sucursal. Luego, monitorea la caché de red del servidor (ARP) y clasifica el tráfico cruzando las direcciones MAC y puertos abiertos de los equipos para identificar PCs, routers móviles y otros periféricos, calculando así el peso y saturación de la red.
            </div>

        </div>
    </div>
</body>
</html>