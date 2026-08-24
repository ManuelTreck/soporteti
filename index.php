<?php
/* INDEX_TONER_DIRECTO_SIN_CACHE_2026_06_05: Actualizar hoy lee impresoras en directo, borra cache diario y guarda contador desde BD si aplica. */
/* INDEX_PORTADA_EXPRESS_TOP_IMPRESION_2026_06_04
   Portada del sistema con búsqueda express hacia mapa.php y Top 5 impresoras
   con mayor promedio de impresión de los últimos 6 meses según historial_contadores.
*/
require 'conexion.php';
require 'auth.php';
require 'tablero_lib.php';   /* el motor del tablero de tareas */
require 'toner_lib.php';     /* la lectura del tóner, compartida con la tarea diaria */

function h($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

function nfmt($n) {
    return number_format((float)$n, 0, ',', '.');
}

function scalarSafe(PDO $pdo, string $sql, array $params = [], $fallback = 0) {
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $val = $stmt->fetchColumn();
        return $val === false ? $fallback : $val;
    } catch (Throwable $e) {
        return $fallback;
    }
}

function normalizarMesNombre($mes) {
    $map = [
        '01' => 'Enero', '02' => 'Febrero', '03' => 'Marzo', '04' => 'Abril',
        '05' => 'Mayo', '06' => 'Junio', '07' => 'Julio', '08' => 'Agosto',
        '09' => 'Septiembre', '10' => 'Octubre', '11' => 'Noviembre', '12' => 'Diciembre'
    ];
    $m = str_pad((string)intval($mes), 2, '0', STR_PAD_LEFT);
    return $map[$m] ?? $m;
}

function normalizarSucursalTonerIndex($txt) {
    $txt = trim((string)$txt);
    $txt = preg_replace('/^Treck\s+/i', '', $txt);
    if (stripos($txt, 'Casa Matriz') === 0 || stripos($txt, 'Santiago') === 0 || stripos($txt, 'Sala de Ventas') === 0) {
        $txt = 'Casa Matriz';
    }
    if (stripos($txt, 'CD Valle Grande') === 0 || stripos($txt, 'Centro de Distribucion') === 0 || stripos($txt, 'Centro de Distribución') === 0) {
        $txt = 'Valle Grande';
    }
    $txt = mb_strtolower($txt, 'UTF-8');
    $txt = strtr($txt, [
        'á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ñ'=>'n','ü'=>'u',
        'Á'=>'a','É'=>'e','Í'=>'i','Ó'=>'o','Ú'=>'u','Ñ'=>'n','Ü'=>'u'
    ]);
    return trim(preg_replace('/\s+/', ' ', $txt));
}

function columnaExisteIndex(PDO $pdo, string $tabla, string $columna): bool {
    static $cache = [];
    $key = $tabla . '.' . $columna;
    if (array_key_exists($key, $cache)) return $cache[$key];
    try {
        $stmt = $pdo->prepare("SHOW COLUMNS FROM `$tabla` LIKE ?");
        $stmt->execute([$columna]);
        $cache[$key] = (bool)$stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $cache[$key] = false;
    }
    return $cache[$key];
}

function linkDimacofiDefaultIndex(): string {
    return 'https://soportedimacoficl.custhelp.com/app/sv/supplier/form';
}

function cargarSucursalesTonerConfigIndex(PDO $pdo) {
    $map = [];
    try {
        $campos = ['sucursal', 'correo_acceso', 'clave_acceso', 'direccion_impresoras'];
        if (columnaExisteIndex($pdo, 'toner_destinatarios_sucursal', 'link_solicitud')) {
            $campos[] = 'link_solicitud';
        }

        $select = implode(', ', array_map(fn($c) => "`$c`", $campos));
        $stmt = $pdo->query("SELECT $select FROM toner_destinatarios_sucursal WHERE activo = 1");
        while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $suc = trim((string)($r['sucursal'] ?? ''));
            $key = normalizarSucursalTonerIndex($suc);
            if ($key === '') continue;

            $map[$key] = [
                'sucursal' => $suc,
                'correo_acceso' => trim((string)($r['correo_acceso'] ?? '')),
                'clave_acceso' => trim((string)($r['clave_acceso'] ?? '')),
                'direccion_impresoras' => trim((string)($r['direccion_impresoras'] ?? '')),
                'link_solicitud' => trim((string)($r['link_solicitud'] ?? '')) ?: linkDimacofiDefaultIndex(),
            ];
        }
    } catch (Throwable $e) {
        $map = [];
    }
    return $map;
}

function credencialesPedirTonerIndex($sucursal, array $mapConfig) {
    $key = normalizarSucursalTonerIndex($sucursal);
    if ($key !== '' && isset($mapConfig[$key])) return $mapConfig[$key];

    return [
        'sucursal' => trim((string)$sucursal),
        'correo_acceso' => '',
        'clave_acceso' => '',
        'direccion_impresoras' => '',
        'link_solicitud' => linkDimacofiDefaultIndex(),
    ];
}

// =========================================================
// TABLERO DE TAREAS TIPO JIRA - PORTADA
// =========================================================
/* Ya no hay lista de encargados: la tarea queda a nombre de quien está conectado,
   que se lee de la sesión al guardarla. */

/* El motor del tablero (la tabla, el reloj, los estados y el borrado de las
   terminadas) vive en tablero_lib.php, porque lo comparte con el tablero de
   compras que está dentro de Gestión de compras. */

tableroPreparar($pdo);

/* Agregar, mover y borrar del tablero, más las dos respuestas en JSON que
   usa la pantalla para ponerse al día sola. Responden y cortan. */
tableroAtenderPeticiones($pdo, 'index.php');

/* Las filas del tablero de tareas. Las compras tienen su propio tablero
   dentro de Gestión de compras y salen de la misma tabla. */
$tareas_index = tableroCargarFilas($pdo, 'tarea');

// =========================================================
// MÉTRICAS PRINCIPALES
// =========================================================
$total_activos = (int)scalarSafe($pdo, "
    SELECT COUNT(*)
    FROM usuarios
    WHERE nombre IS NOT NULL
      AND TRIM(nombre) <> ''
      AND (
        bloqueado IS NULL
        OR TRIM(bloqueado) = ''
        OR LOWER(TRIM(bloqueado)) IN ('no','0','activo')
      )
");

$total_bloqueados = (int)scalarSafe($pdo, "
    SELECT COUNT(*)
    FROM usuarios
    WHERE nombre IS NOT NULL
      AND TRIM(nombre) <> ''
      AND LOWER(TRIM(bloqueado)) IN ('si','sí','1','bloqueado')
");

$total_equipos = (int)scalarSafe($pdo, "SELECT COUNT(*) FROM equipos");
$total_impresoras = (int)scalarSafe($pdo, "SELECT COUNT(*) FROM impresoras");
$total_sucursales = (int)scalarSafe($pdo, "
    SELECT COUNT(DISTINCT sucursal)
    FROM usuarios
    WHERE sucursal IS NOT NULL AND TRIM(sucursal) <> ''
");
$total_sin_pc = (int)scalarSafe($pdo, "
    SELECT COUNT(*)
    FROM usuarios
    WHERE nombre IS NOT NULL
      AND TRIM(nombre) <> ''
      AND (
        bloqueado IS NULL
        OR TRIM(bloqueado) = ''
        OR LOWER(TRIM(bloqueado)) IN ('no','0','activo')
      )
      AND (
        (nombre_equipo IS NULL OR TRIM(nombre_equipo) = '')
        AND (mac_asig IS NULL OR TRIM(mac_asig) = '')
      )
");

$total_equipos_libres = (int)scalarSafe($pdo, "
    SELECT COUNT(*)
    FROM equipos
    WHERE
      (usuario_asignado IS NULL OR TRIM(usuario_asignado) = '')
      AND (
        inactivo IS NULL
        OR TRIM(inactivo) = ''
        OR LOWER(TRIM(inactivo)) IN ('n','no','0')
      )
");

// =========================================================
// ÚLTIMOS 6 MESES CON DATOS EN HISTORIAL_CONTADORES
// =========================================================
$periodos = [];
$periodo_titulo = 'Sin historial';
$periodo_inicio = '';
$periodo_fin = '';

try {
    $stmtUlt = $pdo->query("SELECT anio, mes FROM historial_contadores ORDER BY anio DESC, CAST(mes AS UNSIGNED) DESC LIMIT 1");
    $ultimo = $stmtUlt->fetch(PDO::FETCH_ASSOC);

    if ($ultimo) {
        $anioUlt = (int)$ultimo['anio'];
        $mesUlt = (int)$ultimo['mes'];
    } else {
        $anioUlt = (int)date('Y');
        $mesUlt = (int)date('m');
    }

    $dt = new DateTime(sprintf('%04d-%02d-01', $anioUlt, $mesUlt));
    for ($i = 5; $i >= 0; $i--) {
        $p = clone $dt;
        $p->modify('-' . $i . ' months');
        $periodos[] = [
            'anio' => (int)$p->format('Y'),
            'mes' => (int)$p->format('m'),
            'ym' => $p->format('Y-m'),
            'label' => normalizarMesNombre($p->format('m')) . ' ' . $p->format('Y')
        ];
    }

    $periodo_inicio = $periodos[0]['label'] ?? '';
    $periodo_fin = $periodos[count($periodos) - 1]['label'] ?? '';
    $periodo_titulo = $periodo_inicio . ' a ' . $periodo_fin;
} catch (Throwable $e) {
    $periodos = [];
}

// =========================================================
// TOP 5 MAYOR PROMEDIO DE IMPRESIÓN ÚLTIMOS 6 MESES
// =========================================================
$top_promedio_impresion = [];
$max_promedio = 0;

try {
    if ($periodos) {
        $ymList = array_map(fn($p) => $p['ym'], $periodos);
        $placeholders = implode(',', array_fill(0, count($ymList), '?'));

        $sqlTop = "
            SELECT
                i.sucursal,
                i.ubicacion_fisica,
                i.hh,
                i.ip,
                i.tipo_uso,
                i.modelo,
                COALESCE(SUM(CASE WHEN hc.copias_mes > 0 THEN hc.copias_mes ELSE 0 END), 0) AS total_6m,
                ROUND(COALESCE(SUM(CASE WHEN hc.copias_mes > 0 THEN hc.copias_mes ELSE 0 END), 0) / 6, 0) AS promedio_6m,
                MAX(hc.copias_total) AS ultimo_contador
            FROM impresoras i
            LEFT JOIN historial_contadores hc
                ON i.hh COLLATE utf8mb4_general_ci = hc.hh COLLATE utf8mb4_general_ci
                AND CONCAT(hc.anio, '-', LPAD(hc.mes, 2, '0')) IN ($placeholders)
            GROUP BY i.id, i.sucursal, i.ubicacion_fisica, i.hh, i.ip, i.tipo_uso, i.modelo
            HAVING total_6m > 0
            ORDER BY promedio_6m DESC, total_6m DESC
            LIMIT 5
        ";

        $stmtTop = $pdo->prepare($sqlTop);
        $stmtTop->execute($ymList);
        $top_promedio_impresion = $stmtTop->fetchAll(PDO::FETCH_ASSOC);

        foreach ($top_promedio_impresion as $row) {
            $max_promedio = max($max_promedio, (float)($row['promedio_6m'] ?? 0));
        }
    }
} catch (Throwable $e) {
    $top_promedio_impresion = [];
}

// =========================================================
// RESUMEN DEL ÚLTIMO PERIODO DE CONTADORES
// =========================================================
$ultimo_periodo_lectura = [
    'label' => $periodo_fin ?: 'Sin datos',
    'con_lectura' => 0,
    'sin_lectura' => $total_impresoras
];

try {
    if ($periodos) {
        $ult = $periodos[count($periodos) - 1];
        $conLectura = (int)scalarSafe($pdo, "
            SELECT COUNT(DISTINCT i.hh)
            FROM impresoras i
            INNER JOIN historial_contadores hc
                ON i.hh COLLATE utf8mb4_general_ci = hc.hh COLLATE utf8mb4_general_ci
            WHERE hc.anio = ?
              AND CAST(hc.mes AS UNSIGNED) = ?
              AND hc.copias_total IS NOT NULL
              AND hc.copias_total <> ''
        ", [$ult['anio'], $ult['mes']], 0);
        $ultimo_periodo_lectura = [
            'label' => $ult['label'],
            'con_lectura' => $conLectura,
            'sin_lectura' => max(0, $total_impresoras - $conLectura)
        ];
    }
} catch (Throwable $e) {}

// =========================================================
// IMPRESORAS CON MÁS TICKETS 60 DÍAS, SIMPLE PARA PORTADA
// =========================================================
$top_tickets = [];
try {
    $sqlTickets = "
        SELECT
            i.sucursal,
            i.ubicacion_fisica,
            i.hh,
            i.ip,
            i.tipo_uso,
            COUNT(t.id) AS tickets_60d
        FROM impresoras i
        LEFT JOIN tickets t
            ON TRIM(i.hh) = TRIM(t.hh)
            AND STR_TO_DATE(SUBSTRING_INDEX(t.fecha, ' ', 1), '%d-%m-%Y') >= DATE_SUB(CURDATE(), INTERVAL 60 DAY)
        GROUP BY i.id, i.sucursal, i.ubicacion_fisica, i.hh, i.ip, i.tipo_uso
        HAVING tickets_60d > 0
        ORDER BY tickets_60d DESC
        LIMIT 5
    ";
    $top_tickets = $pdo->query($sqlTickets)->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $top_tickets = [];
}

// =========================================================
// RESUMEN TÓNER SIN CARGAR LAS 57 IMPRESORAS
// Lee solo la tabla diaria. tonerNumeroIndex() está en toner_lib.php.
// =========================================================

$toner_fecha = 'Sin datos';
$toner_origen = '';
$toner_hora = '';
$toner_total_registrado = 0;
$toner_bajo = 0;
$toner_critico = 0;
$toner_ok = 0;
$toner_top_bajos = [];
$toner_lista_bajos = [];
$toner_error_debug = '';

try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS toner_historial_diario (
            id INT AUTO_INCREMENT PRIMARY KEY,
            fecha DATE NOT NULL,
            hh VARCHAR(50) NOT NULL,
            ip VARCHAR(50) DEFAULT NULL,
            sucursal VARCHAR(150) DEFAULT NULL,
            ubicacion_fisica VARCHAR(200) DEFAULT NULL,
            tipo_uso VARCHAR(80) DEFAULT NULL,
            toner_porcentaje INT DEFAULT NULL,
            contador_tiempo_real INT DEFAULT NULL,
            estado VARCHAR(120) DEFAULT NULL,
            origen VARCHAR(50) DEFAULT 'index_directo',
            creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            actualizado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_fecha_hh (fecha, hh),
            KEY idx_fecha (fecha),
            KEY idx_hh (hh)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    try { $pdo->exec("ALTER TABLE toner_historial_diario ADD COLUMN contador_tiempo_real INT DEFAULT NULL AFTER toner_porcentaje"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE toner_historial_diario ADD COLUMN origen VARCHAR(50) DEFAULT 'index_directo' AFTER estado"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE toner_historial_diario ADD COLUMN actualizado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER creado_en"); } catch (Throwable $e) {}

    // Lee SIEMPRE desde la tabla. No usa toner_cache.json.
    // Primero toma la última fecha realmente guardada en la tabla, sin filtrar por origen.
    $fechaUltToner = scalarSafe($pdo, "SELECT fecha FROM toner_historial_diario ORDER BY fecha DESC, id DESC LIMIT 1", [], null);

    if ($fechaUltToner) {
        $toner_fecha = date('d-m-Y', strtotime($fechaUltToner));

        /* Quién hizo esta lectura: la tarea que corre sola ('tarea_diaria') o
           alguien apretando el botón ('index_directo'). Se muestra en el panel para
           saber de un vistazo que la automatización está andando. */
        $toner_origen = (string)scalarSafe($pdo, "
            SELECT origen FROM toner_historial_diario
            WHERE fecha = ? ORDER BY id DESC LIMIT 1
        ", [$fechaUltToner], '');
        $toner_hora = (string)scalarSafe($pdo, "
            SELECT DATE_FORMAT(MAX(COALESCE(actualizado_en, creado_en)), '%H:%i')
            FROM toner_historial_diario WHERE fecha = ?
        ", [$fechaUltToner], '');

        $toner_total_registrado = (int)scalarSafe($pdo, "
            SELECT COUNT(*)
            FROM toner_historial_diario
            WHERE fecha = ?
              AND toner_porcentaje IS NOT NULL
        ", [$fechaUltToner], 0);

        $toner_bajo = (int)scalarSafe($pdo, "
            SELECT COUNT(*)
            FROM toner_historial_diario
            WHERE fecha = ?
              AND toner_porcentaje IS NOT NULL
              AND CAST(toner_porcentaje AS UNSIGNED) <= 50
        ", [$fechaUltToner], 0);

        $toner_critico = (int)scalarSafe($pdo, "
            SELECT COUNT(*)
            FROM toner_historial_diario
            WHERE fecha = ?
              AND toner_porcentaje IS NOT NULL
              AND CAST(toner_porcentaje AS UNSIGNED) <= 20
        ", [$fechaUltToner], 0);

        $toner_ok = max(0, $toner_total_registrado - $toner_bajo);

        $stmtTopToner = $pdo->prepare("
            SELECT sucursal, ubicacion_fisica, hh, ip, tipo_uso, toner_porcentaje, contador_tiempo_real
            FROM toner_historial_diario
            WHERE fecha = ?
              AND toner_porcentaje IS NOT NULL
            ORDER BY CAST(toner_porcentaje AS UNSIGNED) ASC, sucursal ASC, ubicacion_fisica ASC
            LIMIT 5
        ");
        $stmtTopToner->execute([$fechaUltToner]);
        $toner_top_bajos = $stmtTopToner->fetchAll(PDO::FETCH_ASSOC);

        // Consulta simple y directa: no hace JOIN para evitar que una diferencia de columnas
        // en impresoras rompa el bloque completo. El contador se muestra desde la misma tabla.
        $stmtListaToner = $pdo->prepare("
            SELECT sucursal, ubicacion_fisica, hh, ip, tipo_uso, toner_porcentaje, contador_tiempo_real
            FROM toner_historial_diario
            WHERE fecha = ?
              AND toner_porcentaje IS NOT NULL
              AND CAST(toner_porcentaje AS UNSIGNED) <= 50
            ORDER BY CAST(toner_porcentaje AS UNSIGNED) ASC, sucursal ASC, ubicacion_fisica ASC
            LIMIT 30
        ");
        $stmtListaToner->execute([$fechaUltToner]);
        $toner_lista_bajos = $stmtListaToner->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {
    $toner_error_debug = $e->getMessage();
    $toner_fecha = 'Sin datos';
    $toner_origen = '';
    $toner_hora = '';
    $toner_total_registrado = 0;
    $toner_bajo = 0;
    $toner_critico = 0;
    $toner_ok = 0;
    $toner_top_bajos = [];
    $toner_lista_bajos = [];
}


// Lista de impresoras para actualización manual de tóner desde el inicio.
// No se consulta automáticamente; solo se usa cuando presionas el botón "Actualizar tóner hoy".
$impresoras_para_toner_js = [];
try {
    $stmtTonerJs = $pdo->query("
        SELECT hh, ip, sucursal, ubicacion_fisica, tipo_uso, ultimo_contador
        FROM impresoras
        WHERE ip IS NOT NULL AND TRIM(ip) <> ''
        ORDER BY sucursal ASC, ubicacion_fisica ASC, hh ASC
    ");
    $impresoras_para_toner_js = $stmtTonerJs->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $impresoras_para_toner_js = [];
}



/* Las funciones que leen el tóner de una impresora viven en toner_lib.php,
   porque las comparte con toner_diario.php, la tarea que corre sola. */

if (isset($_GET['action']) && $_GET['action'] === 'leer_toner_uno_index') {
    header('Content-Type: application/json; charset=utf-8');
    $ip = trim((string)($_GET['ip'] ?? ''));
    $hh = trim((string)($_GET['hh'] ?? ''));
    echo json_encode(leerTonerContadorDirectoIndex($ip, $hh), JSON_UNESCAPED_UNICODE);
    exit;
}

// Guarda en BD los porcentajes de tóner leídos EN DIRECTO desde el botón del index. No usa toner_cache.json.
// Guarda en BD los porcentajes de tóner leídos EN DIRECTO desde el botón del index.
// El trabajo lo hace toner_lib.php, que es el mismo que usa la tarea diaria.
if (isset($_GET['action']) && $_GET['action'] === 'guardar_toner_hoy') {
    header('Content-Type: application/json; charset=utf-8');

    try {
        $items = json_decode($_POST['data'] ?? '[]', true);
        if (!is_array($items)) $items = [];

        /* 'index_directo' queda anotado en cada fila: así después se sabe si la
           lectura la hizo una persona con el botón o la tarea de la mañana. */
        $r = guardarTonerDelDia($pdo, $items, 'index_directo');
        echo json_encode(['ok' => true] + $r, JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

$sucursales_toner_config_index = cargarSucursalesTonerConfigIndex($pdo);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Inicio - Soporte IT</title>
    <link rel="stylesheet" href="css/estilos.css">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet">
    <style>
        :root{
            --black:#0b0b0b;
            --yellow:#ffc107;
            --cyan:#17a2b8;
            --green:#22c55e;
            --red:#ef4444;
            --orange:#f59e0b;
            --bg:#f1f3f6;
            --muted:#6b7280;
            --line:#e5e7eb;
        }
        *{box-sizing:border-box;}
        html{overflow-x:hidden;}
        body{margin:0;background:var(--bg);color:#111;overflow:hidden;overflow-x:hidden;}
        .main-content{height:100vh;display:flex;flex-direction:column;overflow:hidden;overflow-x:hidden;background:var(--bg);max-width:100%;min-width:0;}
        .topbar-index{height:78px;background:#fff;border-bottom:1px solid #ddd;display:flex;align-items:center;justify-content:space-between;padding:0 32px;gap:18px;flex:0 0 auto;}
        .page-title{font-size:22px;font-weight:900;text-transform:uppercase;letter-spacing:.4px;margin:0;}
        .page-subtitle{font-size:12px;color:#666;font-weight:800;margin-top:4px;}
        .online-pill{display:inline-flex;align-items:center;gap:7px;font-size:11px;font-weight:900;color:#16a34a;text-transform:uppercase;white-space:nowrap;}
        .index-content{height:calc(100vh - 78px);overflow-y:auto;overflow-x:hidden;padding:26px 32px 42px;max-width:100%;min-width:0;}
        .hero{background:linear-gradient(135deg,#111 0%,#1a1a1a 55%,#2a2100 100%);border-radius:24px;min-height:230px;padding:28px;display:grid;grid-template-columns:minmax(0,1.25fr) minmax(280px,.75fr);gap:26px;color:#fff;box-shadow:0 18px 40px rgba(0,0,0,.16);position:relative;overflow:visible;margin-bottom:22px;max-width:100%;min-width:0;z-index:20;}
        .hero:before{content:"";position:absolute;right:0;top:-80px;width:260px;height:260px;background:rgba(255,193,7,.14);border-radius:50%;pointer-events:none;}
        .hero h2{margin:0;font-size:30px;font-weight:900;letter-spacing:.2px;line-height:1.1;}
        .hero p{margin:10px 0 0;color:#d7d7d7;font-size:14px;font-weight:700;max-width:660px;line-height:1.45;}
        .hero-search{position:relative;margin-top:22px;max-width:820px;z-index:20;}
        .hero-search i{position:absolute;left:18px;top:50%;transform:translateY(-50%);color:#777;font-size:19px;z-index:2;}
        .hero-search input{width:100%;height:58px;border-radius:16px;border:2px solid rgba(255,255,255,.2);background:#fff;color:#111;padding:0 18px 0 52px;font-size:15px;font-weight:900;outline:none;box-shadow:0 12px 28px rgba(0,0,0,.22);}
        .hero-search input:focus{border-color:var(--yellow);box-shadow:0 0 0 5px rgba(255,193,7,.18),0 12px 28px rgba(0,0,0,.22);}
        .quick-results{position:absolute;left:0;right:0;top:66px;background:#fff;color:#111;border-radius:16px;border:1px solid #eee;box-shadow:0 22px 45px rgba(0,0,0,.28);display:none;overflow:hidden;z-index:99999;max-height:460px;overflow-y:auto;}
        .quick-item{padding:13px 15px;border-bottom:1px solid #eee;display:flex;align-items:center;gap:12px;cursor:pointer;transition:.15s;}
        .quick-item:hover{background:#fff8df;padding-left:20px;}
        .quick-avatar{display:none;}
        .quick-item b{display:block;font-size:13px;font-weight:900;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
        .quick-item small{display:block;margin-top:2px;color:#666;font-size:11px;font-weight:800;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
        .quick-open{margin-left:auto;background:var(--yellow);border-radius:999px;padding:5px 9px;font-size:10px;font-weight:900;text-transform:uppercase;white-space:nowrap;}
        .hero-actions{display:flex;gap:10px;flex-wrap:wrap;margin-top:16px;}
        .hero-btn{height:38px;border-radius:999px;padding:0 14px;text-decoration:none;border:1px solid rgba(255,255,255,.18);display:inline-flex;align-items:center;gap:8px;font-size:11px;font-weight:900;text-transform:uppercase;transition:.16s ease;}
        .hero-btn.yellow{background:var(--yellow);color:#111;border-color:var(--yellow);}
        .hero-btn.dark{background:rgba(255,255,255,.08);color:#fff;}
        .hero-btn.dark:hover,.hero-btn.yellow:hover{background:var(--yellow);color:#111;border-color:var(--yellow);transform:translateY(-1px);box-shadow:0 8px 18px rgba(255,193,7,.22);}
        .hero-side{position:relative;z-index:2;background:rgba(255,255,255,.08);border:1px solid rgba(255,255,255,.12);border-radius:20px;padding:18px;display:grid;gap:12px;align-content:center;}
        .side-row{display:flex;align-items:center;justify-content:space-between;gap:10px;border-bottom:1px solid rgba(255,255,255,.12);padding-bottom:11px;}
        .side-row:last-child{border-bottom:0;padding-bottom:0;}
        .side-row span{font-size:11px;font-weight:900;color:#dcdcdc;text-transform:uppercase;}
        .side-row b{font-size:21px;font-weight:900;color:#fff;}
        .cards{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px;margin-bottom:22px;position:relative;z-index:1;}
        .metric{background:#fff;border-radius:18px;border:1px solid #e9e9e9;box-shadow:0 8px 24px rgba(0,0,0,.045);padding:18px;display:flex;align-items:center;gap:14px;min-height:96px;}
        .metric-icon{width:48px;height:48px;border-radius:14px;background:#111;color:var(--yellow);display:flex;align-items:center;justify-content:center;font-size:20px;flex:0 0 auto;}
        .metric b{font-size:24px;font-weight:900;display:block;line-height:1;}
        .metric span{font-size:10px;font-weight:900;color:#777;text-transform:uppercase;letter-spacing:.8px;margin-top:6px;display:block;}
        /* Una sola columna: al sacar el panel del Top 5 quedaba media pantalla en
           blanco a la derecha. Ahora el tablero de tareas y el tóner bajo usan
           todo el ancho. */
        .main-grid{display:grid;grid-template-columns:minmax(0,1fr);gap:18px;align-items:start;position:relative;z-index:1;}
        /* El tóner al lado, como siempre. Al tablero se le da la parte más ancha
           porque su grilla tiene siete columnas; con mitad y mitad los nombres
           quedaban cortados. */
        .right-stack{display:grid;grid-template-columns:minmax(0,1.5fr) minmax(0,1fr);gap:18px;align-items:start;}
        /* En pantallas chicas no dan las dos columnas: ahí el tablero se pone
           solo y ocupa todo el ancho. */
        @media(max-width:1300px){.right-stack{grid-template-columns:minmax(0,1fr);}}
        .panel{background:#fff;border-radius:20px;border:1px solid #e7e7e7;box-shadow:0 8px 26px rgba(0,0,0,.045);overflow:hidden;}
        .panel-head{min-height:66px;padding:18px 20px;border-bottom:1px solid #eee;display:flex;align-items:center;justify-content:space-between;gap:12px;}
        .panel-title{margin:0;font-size:15px;font-weight:900;text-transform:uppercase;display:flex;align-items:center;gap:9px;letter-spacing:.2px;}
        .panel-title i{color:var(--yellow);}
        .panel-sub{font-size:11px;color:#777;font-weight:900;text-transform:uppercase;}
        .panel-body{padding:18px 20px;}
        .top-print-list{display:grid;gap:12px;}
        .print-row{display:grid;grid-template-columns:minmax(0,1.2fr) 150px 120px;gap:16px;align-items:center;padding:13px;border:1px solid #eee;border-radius:15px;background:#fff;}
        .print-row:hover{background:#fffdf2;border-color:#ffe08a;}
        .rank{width:30px;height:30px;border-radius:10px;background:#111;color:var(--yellow);display:inline-flex;align-items:center;justify-content:center;font-size:12px;font-weight:900;margin-right:9px;}
        .printer-main{display:flex;align-items:flex-start;min-width:0;}
        .printer-name{min-width:0;}
        .printer-name b{font-size:14px;font-weight:900;display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
        .printer-name small{display:block;margin-top:3px;color:#666;font-size:11px;font-weight:800;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
        .bar{height:9px;background:#eee;border-radius:999px;overflow:hidden;}
        .fill{height:100%;border-radius:999px;background:linear-gradient(90deg,var(--yellow),#ff8c00);}
        .print-num{text-align:right;}
        .print-num b{font-size:16px;font-weight:900;display:block;}
        .print-num span{font-size:10px;color:#777;font-weight:900;text-transform:uppercase;}
        .mini-table{width:100%;border-collapse:collapse;}
        .mini-table th{text-align:left;padding:10px 8px;color:#777;font-size:10px;text-transform:uppercase;border-bottom:1px solid #eee;}
        .mini-table td{padding:12px 8px;border-bottom:1px solid #f1f1f1;font-size:12px;vertical-align:middle;}
        .mini-table tr:last-child td{border-bottom:0;}
        .loc b{display:block;font-size:13px;font-weight:900;}
        .loc small{display:block;color:#666;font-size:10.5px;font-weight:800;margin-top:2px;}
        .badge{display:inline-flex;align-items:center;justify-content:center;border-radius:999px;padding:4px 9px;font-size:10px;font-weight:900;text-transform:uppercase;white-space:nowrap;}
        .badge.red{background:#fee2e2;color:#dc2626;border:1px solid #fecaca;}
        .badge.green{background:#dcfce7;color:#15803d;border:1px solid #86efac;}
        .badge.blue{background:#e0f2fe;color:#0369a1;border:1px solid #bae6fd;}
        .empty{padding:26px;text-align:center;color:#777;font-weight:800;}

        <?php tableroEstilos(); ?>

        .toner-box{max-height:265px;overflow-y:auto;border:1px solid #eee;border-radius:14px;background:#fff;scrollbar-gutter:stable;}
        .toner-table{width:100%;border-collapse:collapse;}
        .toner-table th{position:sticky;top:0;background:#fafafa;z-index:2;text-align:left;padding:10px 10px;color:#777;font-size:10px;font-weight:900;text-transform:uppercase;border-bottom:1px solid #eee;}
        /* El panel ahora va a todo el ancho: el porcentaje y el botón se quedan
           angostos y el espacio que sobra se lo lleva la sucursal. */
        .toner-table th:nth-child(2),.toner-table td:nth-child(2){width:110px;}
        .toner-table th:nth-child(3),.toner-table td:nth-child(3){width:150px;}
        .toner-table td{padding:10px;border-bottom:1px solid #f1f1f1;font-size:12px;vertical-align:middle;}
        .toner-table tr:last-child td{border-bottom:0;}
        .toner-sucursal{font-weight:900;color:#111;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:170px;display:inline-block;vertical-align:middle;}
        .toner-cell-main{display:flex;align-items:center;gap:8px;min-width:0;white-space:nowrap;}
        .toner-hh-line{margin-top:0;display:inline-flex;align-items:center;gap:4px;color:#666;font-size:10.5px;font-weight:900;white-space:nowrap;flex:0 0 auto;}
        .toner-hh-label{color:#777;}
        .toner-hh-value{color:#111;}
        .btn-copy-hh{width:22px;height:22px;border:0;border-radius:7px;background:#fff8df;color:#111;display:inline-flex;align-items:center;justify-content:center;cursor:pointer;font-size:10px;border:1px solid #fde68a;}
        .btn-copy-hh:hover{background:#ffc107;border-color:#e0a800;}
        .btn-copy-hh.copiado{background:#dcfce7;border-color:#86efac;color:#15803d;}
        .toner-badge{display:inline-flex;align-items:center;justify-content:center;min-width:58px;border-radius:999px;padding:5px 10px;font-size:11px;font-weight:900;}
        .toner-badge.critico{background:#fee2e2;color:#dc2626;border:1px solid #fecaca;}
        .toner-badge.bajo{background:#fff8df;color:#a16207;border:1px solid #fde68a;}
        .btn-pedir-toner{height:30px;border-radius:8px;background:#ffc107;color:#111;text-decoration:none;display:inline-flex;align-items:center;justify-content:center;padding:0 10px;font-size:10px;font-weight:900;text-transform:uppercase;white-space:nowrap;border:1px solid #e0a800;}
        .btn-pedir-toner:hover{filter:brightness(.96);}
        .toner-head-actions{display:flex;align-items:center;gap:8px;flex-wrap:wrap;justify-content:flex-end;}
        .btn-actualizar-toner{height:30px;border:0;border-radius:999px;background:#111;color:#ffc107;display:inline-flex;align-items:center;gap:7px;padding:0 11px;font-size:10px;font-weight:900;text-transform:uppercase;cursor:pointer;white-space:nowrap;}
        .btn-actualizar-toner:disabled{opacity:.65;cursor:not-allowed;}
        .toner-progress{font-size:10px;font-weight:900;color:#777;text-transform:uppercase;min-width:90px;text-align:right;}

        .dimacofi-modal-backdrop{position:fixed;inset:0;background:rgba(0,0,0,.55);z-index:5000;display:none;align-items:center;justify-content:center;padding:18px;}
        .dimacofi-modal-backdrop.show{display:flex;}
        .dimacofi-modal{width:min(440px,94vw);background:#fff;border-radius:18px;border-top:6px solid #ffc107;box-shadow:0 24px 60px rgba(0,0,0,.35);overflow:hidden;}
        .dimacofi-modal-head{background:#111;color:#ffc107;padding:18px 20px;display:flex;align-items:center;justify-content:space-between;gap:12px;}
        .dimacofi-modal-title{margin:0;font-size:16px;font-weight:900;text-transform:uppercase;letter-spacing:.3px;display:flex;align-items:center;gap:8px;}
        .dimacofi-modal-close{width:34px;height:34px;border:0;border-radius:50%;background:#ffc107;color:#111;font-size:16px;font-weight:900;cursor:pointer;}
        .dimacofi-modal-body{padding:20px;}
        .dimacofi-cred-row{display:grid;grid-template-columns:120px minmax(0,1fr);gap:12px;padding:12px 0;border-bottom:1px dashed #e5e7eb;align-items:center;}
        .dimacofi-cred-row:last-child{border-bottom:0;}
        .dimacofi-cred-label{font-size:12px;font-weight:900;color:#666;text-transform:uppercase;}
        .dimacofi-cred-value{font-size:14px;font-weight:900;color:#111;word-break:break-word;}
        .dimacofi-modal-actions{display:grid;grid-template-columns:1fr 1fr;gap:10px;padding:0 20px 20px;}
        .dimacofi-btn{height:42px;border:0;border-radius:10px;font-size:12px;font-weight:900;text-transform:uppercase;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;gap:8px;text-decoration:none;}
        .dimacofi-btn.cancel{background:#111;color:#fff;}
        .dimacofi-btn.go{background:#ffc107;color:#111;}
        .quick-links{display:grid;grid-template-columns:minmax(0,1fr);gap:12px;margin-top:18px;max-width:300px;}
        .quick-link{border:1px solid #eee;border-radius:16px;background:#fafafa;text-decoration:none;color:#111;padding:14px;display:flex;align-items:center;gap:11px;transition:.15s;}
        .quick-link:hover{background:#fff8df;border-color:#ffe08a;transform:translateY(-1px);}
        .quick-link i{width:34px;height:34px;border-radius:11px;background:#111;color:var(--yellow);display:flex;align-items:center;justify-content:center;}
        .quick-link b{font-size:12px;font-weight:900;text-transform:uppercase;display:block;}
        .quick-link span{font-size:10.5px;color:#666;font-weight:800;display:block;margin-top:2px;}
        @media(max-width:1180px){.hero,.main-grid{grid-template-columns:1fr;}.cards{grid-template-columns:repeat(2,minmax(0,1fr));}.print-row{grid-template-columns:1fr;}.print-num{text-align:left;}.quick-links{grid-template-columns:1fr;}}
        @media(max-width:720px){body{overflow:auto}.main-content{height:auto;overflow:visible}.topbar-index{height:auto;align-items:flex-start;flex-direction:column;padding:18px}.index-content{height:auto;padding:18px}.cards{grid-template-columns:1fr}.hero{padding:20px}.hero h2{font-size:23px}.hero-search input{height:54px}.hero-side{display:none;}}
    
        .topbar-index-empty{
            height:0 !important;
            min-height:0 !important;
            padding:0 !important;
            border:0 !important;
            overflow:hidden !important;
        }
        .index-content{
            height:100vh !important;
            overflow-x:hidden !important;
            max-width:100% !important;
        }

    
        /* Subir el bloque principal del buscador */
        .index-content{
            padding-top:8px !important;
        }
        .hero{
            margin-top:0 !important;
        }

    
        /* HH compacto al lado de la sucursal */
        .toner-cell-main{
            gap:6px !important;
        }

        .toner-hh-line{
            font-size:10px !important;
            gap:3px !important;
            color:#6b7280 !important;
        }

        .toner-hh-label{
            color:#6b7280 !important;
            font-weight:800 !important;
        }

        .toner-hh-value{
            color:#555 !important;
            font-weight:800 !important;
        }

        .btn-copy-hh{
            width:auto !important;
            height:auto !important;
            border:0 !important;
            border-radius:0 !important;
            background:transparent !important;
            padding:0 !important;
            color:#ffc107 !important;
            font-size:12px !important;
            line-height:1 !important;
            display:inline-flex !important;
            align-items:center !important;
            justify-content:center !important;
            cursor:pointer !important;
        }

        .btn-copy-hh:hover{
            background:transparent !important;
            color:#e0a800 !important;
        }

        .btn-copy-hh.copiado{
            background:transparent !important;
            color:#22c55e !important;
        }

    
        /* Sucursal larga + HH estable en la misma línea */
        .toner-table th:first-child,
        .toner-table td:first-child{
            width:52% !important;
            max-width:0 !important;
        }

        .toner-cell-main{
            display:grid !important;
            grid-template-columns:minmax(0,1fr) auto !important;
            align-items:center !important;
            gap:8px !important;
            width:100% !important;
            min-width:0 !important;
            white-space:nowrap !important;
        }

        .toner-sucursal{
            max-width:none !important;
            width:100% !important;
            min-width:0 !important;
            overflow:hidden !important;
            text-overflow:ellipsis !important;
            white-space:nowrap !important;
            display:block !important;
        }

        .toner-hh-line{
            justify-self:end !important;
            flex:0 0 auto !important;
            white-space:nowrap !important;
        }

    
        /* Tóner: ubicación arriba, sucursal/HH abajo */
        .toner-cell-two-lines{
            display:flex !important;
            flex-direction:column !important;
            align-items:flex-start !important;
            gap:2px !important;
            white-space:normal !important;
        }

        .toner-cell-two-lines .toner-sucursal{
            max-width:230px !important;
            width:100% !important;
            font-size:12px !important;
            line-height:1.2 !important;
        }

        .toner-second-line{
            display:flex !important;
            align-items:center !important;
            gap:8px !important;
            min-width:0 !important;
            white-space:nowrap !important;
            line-height:1.1 !important;
        }

        .toner-sucursal-sub{
            color:#777 !important;
            font-size:10px !important;
            font-weight:900 !important;
            max-width:120px !important;
            overflow:hidden !important;
            text-overflow:ellipsis !important;
            white-space:nowrap !important;
            display:inline-block !important;
        }

        .toner-second-line .toner-hh-line{
            justify-self:auto !important;
            font-size:10px !important;
        }

    </style>
</head>
<body>
<?php include 'sidebar.php'; ?>

<div class="main-content">
    <header class="topbar-index">
        <div>
            
            
        </div>
        
    </header>

    <main class="index-content">
        <section class="hero">
            <div>
                <h2>Búsqueda de Usuarios</h2>
                <p>Busca usuarios por nombre, apellido, RUT o sucursal.</p>

                <div class="hero-search" id="expressSearchWrap">
                    <i class="fas fa-search"></i>
                    <input type="text" id="q_express" placeholder="Buscar usuario por nombre o apellido" autocomplete="off">
                    <div class="quick-results" id="expressResults"></div>
                </div>

                <?php /* Los cuatro botones (Ver usuarios, Ver equipos, Acta entrega y
                         Control de firmas) se sacaron: acá queda solo el buscador.
                         Usuarios y equipos se entran por Inventario, en el menú. */ ?>
            </div>

            <aside class="hero-side">
                <div class="side-row"><span>Último historial</span><b><?= h($ultimo_periodo_lectura['label']) ?></b></div>
                <div class="side-row"><span>Con lectura</span><b><?= nfmt($ultimo_periodo_lectura['con_lectura']) ?></b></div>
                <div class="side-row"><span>Sin lectura</span><b><?= nfmt($ultimo_periodo_lectura['sin_lectura']) ?></b></div>
            </aside>
        </section>

        <?php /* Las cuatro tarjetas de totales (usuarios, equipos, impresoras y
                 sucursales) también se sacaron: los mismos números se ven en cada
                 sección de Inventario. */ ?>

        <?php /* El panel "Top 5 mayor promedio de impresión" se sacó de la portada:
                 ocupaba la mitad de la pantalla y no se usaba desde acá. El dato
                 sigue en historial_contadores y se revisa en "Cargar contadores"
                 (ver_contadores.php). */ ?>
        <section class="main-grid">
            <div class="right-stack">
            <div class="panel" id="tablero-tareas">
                <div class="panel-head">
                    <h3 class="panel-title"><i class="fas fa-list-check"></i> Tablero de Soporte</h3>
                </div>
                <div class="panel-body">
                    <?php /* El encargado ya no se elige: es quien está conectado. Como cada
                             uno entra con su propio usuario, la tarea queda a su nombre sola
                             y en la tarjeta se ve arriba, en negro. */ ?>
                    <form method="POST" class="task-add-form">
                        <input type="hidden" name="task_action" value="add">
                        <label class="task-campo task-campo-ancho">
                            <span>Tarea</span>
                            <input type="text" name="titulo_tarea" id="tituloTareaNueva" class="campo-titulo" placeholder="Ej: revisar impresora de Copiapó" maxlength="255" autocomplete="off" required oninput="mostrarBotonAgregar(this)">
                        </label>
                        <label class="task-campo">
                            <span>Para quién</span>
                            <?php /* Campo libre, sin lista de sugerencias: la lista de áreas y
                                     sucursales tapaba el tablero al escribir. */ ?>
                            <input type="text" name="para_quien_tarea" placeholder="Persona, área o sucursal" maxlength="120" autocomplete="off">
                        </label>
                        <?php /* El detalle: no se ve en la tarjeta para no agrandarla; se lee
                                 pasando el mouse por encima. */ ?>
                        <label class="task-campo task-campo-ancho">
                            <span>Descripción <small>opcional</small></span>
                            <input type="text" name="descripcion_tarea" placeholder="Qué hay que hacer, dónde y con quién" maxlength="1000" autocomplete="off">
                        </label>
                        <?php /* El botón aparece recién cuando hay algo escrito en la tarea:
                                 así no invita a guardar una tarea vacía. */ ?>
                        <button type="submit" id="btnAgregarTarea" class="btn-agregar-tablero" title="Agregar tarea" hidden><i class="fas fa-plus"></i> Agregar</button>
                    </form>

                    <?php /* La grilla del sistema: un dato por celda, una línea por
                             fila y la cabecera negra pegada arriba. Ocupa mucho menos
                             que el tablero de tarjetas. El estado se cambia en su
                             propia celda y eso arranca o pausa el reloj. */ ?>

                    <div class="tareas-scroll">
                        <table id="tareasTable" class="tabla-tablero">
                            <thead>
                                <tr>
                                    <?php /* El reparto va en porcentajes, no en píxeles: así las siete
                                             columnas crecen y se achican juntas y ninguna se queda con
                                             todo el espacio que sobra. Está medido con los datos reales:
                                             el título más largo pide 226px, el encargado 135 y para
                                             quién 128. */ ?>
                                    <th class="col-num" style="width:4.5%;">#</th>
                                    <th style="width:33%;">Tarea</th>
                                    <th style="width:18%;">Encargado</th>
                                    <th style="width:17%;">Para quién</th>
                                    <th class="th-estado" style="width:11%;">Estado</th>
                                    <th class="th-tiempo" style="width:13%;">Tiempo</th>
                                    <th style="width:3.5%;"></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                    /* Las tres columnas del tablero, ahora una sola lista:
                                       primero lo que está en curso, después lo por hacer y
                                       al final lo terminado. */
                                    $todasLasTareas = array_merge(
                                        $tareas_index['en_curso'] ?? [],
                                        $tareas_index['por_hacer'] ?? [],
                                        $tareas_index['listo'] ?? []
                                    );
                                    $vacioT = '<span class="vacio">—</span>';
                                    $numT = 0;
                                ?>
                                <?php if (!$todasLasTareas): ?>
                                    <tr class="fila-vacia-tareas"><td colspan="7">No hay tareas. Escribe una arriba y aprieta Agregar.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($todasLasTareas as $tarea): ?>
                                        <?php
                                            $numT++;
                                            $estadoT = trim((string)($tarea['estado'] ?? 'por_hacer'));
                                            $descT   = trim((string)($tarea['descripcion'] ?? ''));
                                            $encT    = trim((string)($tarea['encargado'] ?? ''));
                                            $paraT   = trim((string)($tarea['para_quien'] ?? ''));
                                            $segsT   = max(0, (int)($tarea['segundos_totales'] ?? 0));
                                            $correT  = (int)($tarea['reloj_corriendo'] ?? 0) === 1;
                                            $quedanT = max(0, (int)($tarea['horas_restantes'] ?? 0));
                                        ?>
                                        <tr class="fila-tarea estado-<?= h($estadoT) ?>"
                                            data-task-id="<?= (int)$tarea['id'] ?>"
                                            data-current-estado="<?= h($estadoT) ?>"
                                            <?= $descT !== '' ? 'data-descripcion="' . h($descT) . '"' : '' ?>>
                                            <td class="col-num"><?= $numT ?></td>
                                            <td class="col-tarea" title="<?= h($tarea['titulo'] ?? '') ?>">
                                                <b><?= h($tarea['titulo'] ?? '') ?></b>
                                                <?php if ($descT !== ''): ?><i class="fas fa-note-sticky task-tiene-desc"></i><?php endif; ?>
                                                <?php if ($estadoT === 'listo'): ?>
                                                    <span class="aviso-borra"><?= $quedanT > 0
                                                        ? 'se borra en ' . $quedanT . 'h'
                                                        : 'se borra al recargar' ?></span>
                                                <?php endif; ?>
                                            </td>
                                            <td title="<?= h($encT) ?>"><?= $encT !== '' ? h($encT) : $vacioT ?></td>
                                            <td title="<?= h($paraT) ?>"><?= $paraT !== '' ? h($paraT) : $vacioT ?></td>
                                            <td class="col-estado">
                                                <select class="select-estado-tarea" onchange="cambiarEstadoTareaDesdeGrilla(this)">
                                                    <option value="por_hacer" <?= $estadoT === 'por_hacer' ? 'selected' : '' ?>>Por hacer</option>
                                                    <option value="en_curso" <?= $estadoT === 'en_curso' ? 'selected' : '' ?>>En curso</option>
                                                    <option value="listo" <?= $estadoT === 'listo' ? 'selected' : '' ?>>Terminada</option>
                                                </select>
                                            </td>
                                            <td class="col-tiempo">
                                                <?php if ($segsT > 0 || $correT): ?>
                                                    <span class="task-tiempo<?= $correT ? ' corriendo' : '' ?>"
                                                          data-segundos="<?= $segsT ?>"
                                                          data-corriendo="<?= $correT ? '1' : '0' ?>"
                                                          title="<?= $correT ? 'Corriendo: se detiene al sacarla de En curso' : 'Tiempo dedicado. Sigue contando al volver a En curso' ?>">
                                                        <i class="fas fa-<?= $correT ? 'stopwatch' : 'clock' ?>"></i>
                                                        <b><?= h(tiempoTareaEnPalabras($segsT)) ?></b>
                                                    </span>
                                                <?php else: ?>
                                                    <?= $vacioT ?>
                                                <?php endif; ?>
                                            </td>
                                            <td class="col-borrar">
                                                <form method="POST" onsubmit="return confirm('¿Eliminar esta tarea?');">
                                                    <input type="hidden" name="task_action" value="delete">
                                                    <input type="hidden" name="id_tarea" value="<?= (int)$tarea['id'] ?>">
                                                    <button type="submit" class="btn-borrar-tarea" title="Eliminar esta tarea"><i class="fas fa-trash"></i></button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div class="panel">
                <div class="panel-head">
                    <h3 class="panel-title"><i class="fas fa-droplet"></i> Tóner bajo guardado</h3>
                    <div class="toner-head-actions">
                        <span class="panel-sub"><?= h($toner_fecha) ?><?= $toner_hora !== '' ? ' ' . h($toner_hora) : '' ?> · <?= nfmt($toner_bajo) ?> bajo(s)</span>
                        <button type="button" class="btn-actualizar-toner" id="btnActualizarTonerHoy" onclick="actualizarTonerHoyIndex()">
                            <i class="fas fa-rotate"></i> Actualizar hoy
                        </button>
                        <span class="toner-progress" id="tonerProgressIndex"></span>
                    </div>
                </div>
                <div class="panel-body">
                    <?php if (!$toner_lista_bajos): ?>
                        <div class="empty" style="padding:18px;">No hay tóner bajo guardado para mostrar. Presiona Actualizar hoy para guardar la lectura del día; luego se mostrarán solo los tóner ≤ 50%.<?php if (!empty($toner_error_debug)): ?> Error consulta: <?= h($toner_error_debug) ?><?php endif; ?></div>
                    <?php else: ?>
                        <div class="toner-box">
                            <table class="toner-table">
                                <thead>
                                    <tr>
                                        <th>Sucursal</th>
                                        <th style="text-align:center;">Tóner</th>
                                        <th style="text-align:right;">Acción</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($toner_lista_bajos as $t): ?>
                                        <?php
                                            $suc = trim((string)($t['sucursal'] ?? ''));
                                            $ubi = trim((string)($t['ubicacion_fisica'] ?? ''));
                                            $loc = $suc . (($ubi !== '' && strcasecmp($ubi, $suc) !== 0) ? ' · ' . $ubi : '');
                                            $lineaPrincipalToner = ($ubi !== '' && strcasecmp($ubi, $suc) !== 0) ? $ubi : ($suc ?: 'Sin sucursal');
                                            $lineaSecundariaToner = ($ubi !== '' && strcasecmp($ubi, $suc) !== 0) ? $suc : '';
                                            $hhToner = trim((string)($t['hh'] ?? ''));
                                            $pctToner = (int)($t['toner_porcentaje'] ?? 0);
                                            $claseToner = $pctToner <= 20 ? 'critico' : 'bajo';
                                            $credPedir = credencialesPedirTonerIndex($suc, $sucursales_toner_config_index);
                                            $urlPedir = $credPedir['link_solicitud'] ?: linkDimacofiDefaultIndex();
                                            $contadorModal = isset($t['contador_tiempo_real']) && $t['contador_tiempo_real'] !== null && $t['contador_tiempo_real'] !== '' && (int)$t['contador_tiempo_real'] > 0
                                                ? number_format((int)$t['contador_tiempo_real'], 0, ',', '.')
                                                : 'Sin contador guardado';
                                            $credJson = json_encode([
                                                'correo' => $credPedir['correo_acceso'] ?: 'Sin configurar',
                                                'clave' => $credPedir['clave_acceso'] ?: 'Sin configurar',
                                                'contador' => $contadorModal,
                                                'ip' => trim((string)($t['ip'] ?? '')),
                                                'hh' => trim((string)($t['hh'] ?? '')),
                                                'url' => $urlPedir,
                                            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                                        ?>
                                        <tr>
                                            <td>
                                                <div class="toner-cell-main toner-cell-two-lines">
                                                    <span class="toner-sucursal" title="<?= h($loc ?: 'Sin sucursal') ?>"><?= h($lineaPrincipalToner) ?></span>
                                                    <span class="toner-second-line">
                                                        <?php if ($lineaSecundariaToner !== ''): ?>
                                                            <span class="toner-sucursal-sub"><?= h($lineaSecundariaToner) ?></span>
                                                        <?php endif; ?>
                                                        <?php if ($hhToner !== ''): ?>
                                                            <span class="toner-hh-line">
                                                                <span class="toner-hh-label">HH:</span>
                                                                <span class="toner-hh-value"><?= h($hhToner) ?></span>
                                                                <button type="button" class="btn-copy-hh" title="Copiar HH" onclick="copiarHHIndex('<?= h($hhToner) ?>', this)">
                                                                    <i class="fas fa-copy"></i>
                                                                </button>
                                                            </span>
                                                        <?php endif; ?>
                                                    </span>
                                                </div>
                                            </td>
                                            <td style="text-align:center;"><span class="toner-badge <?= $claseToner ?>"><?= nfmt($pctToner) ?>%</span></td>
                                            <td style="text-align:right;"><button type="button" class="btn-pedir-toner" onclick='abrirDimacofiConCredenciales(<?= h($credJson) ?>);'><i class="fas fa-droplet"></i>&nbsp;Pedir tóner</button></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
            </div>
            </div>
        </section>
    </main>
</div>

<div id="dimacofiCredModal" class="dimacofi-modal-backdrop" aria-hidden="true">
    <div class="dimacofi-modal" role="dialog" aria-modal="true" aria-labelledby="dimacofiModalTitle">
        <div class="dimacofi-modal-head">
            <h3 id="dimacofiModalTitle" class="dimacofi-modal-title"><i class="fas fa-droplet"></i> Credenciales Dimacofi</h3>
            <button type="button" class="dimacofi-modal-close" onclick="cerrarModalDimacofi()">×</button>
        </div>
        <div class="dimacofi-modal-body">
            <div class="dimacofi-cred-row">
                <div class="dimacofi-cred-label">Correo</div>
                <div class="dimacofi-cred-value" id="dimacofiCorreo">Sin configurar</div>
            </div>
            <div class="dimacofi-cred-row">
                <div class="dimacofi-cred-label">Contraseña</div>
                <div class="dimacofi-cred-value" id="dimacofiClave">Sin configurar</div>
            </div>
            <div class="dimacofi-cred-row">
                <div class="dimacofi-cred-label">Contador tiempo real</div>
                <div class="dimacofi-cred-value" id="dimacofiContador">Sin contador guardado</div>
            </div>
        </div>
        <div class="dimacofi-modal-actions">
            <button type="button" class="dimacofi-btn cancel" onclick="cerrarModalDimacofi()">Cancelar</button>
            <button type="button" class="dimacofi-btn go" onclick="abrirPaginaDimacofi()"><i class="fas fa-arrow-up-right-from-square"></i> Aceptar</button>
        </div>
    </div>
</div>

<script>
const impresorasTonerIndex = <?= json_encode($impresoras_para_toner_js, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;

let dimacofiUrlPendiente = '';

function contadorValidoDimacofi(valor){
    const txt = String(valor || '').replace(/[^0-9]/g, '');
    return txt !== '' && parseInt(txt, 10) > 0;
}

function formatearNumeroDimacofi(valor){
    const n = parseInt(String(valor || '').replace(/[^0-9]/g, ''), 10);
    if(!n || n <= 0) return '';
    return new Intl.NumberFormat('es-CL').format(n);
}


function copiarHHIndex(valor, btn){
    const texto = String(valor || '').trim();
    if(!texto) return;

    const marcarCopiado = () => {
        if(!btn) return;
        const icono = btn.innerHTML;
        btn.classList.add('copiado');
        btn.innerHTML = '<i class="fas fa-check"></i>';
        setTimeout(() => {
            btn.classList.remove('copiado');
            btn.innerHTML = icono;
        }, 900);
    };

    if(navigator.clipboard && window.isSecureContext){
        navigator.clipboard.writeText(texto).then(marcarCopiado).catch(() => copiarHHFallbackIndex(texto, marcarCopiado));
    } else {
        copiarHHFallbackIndex(texto, marcarCopiado);
    }
}

function copiarHHFallbackIndex(texto, callback){
    const ta = document.createElement('textarea');
    ta.value = texto;
    ta.style.position = 'fixed';
    ta.style.left = '-9999px';
    ta.style.top = '-9999px';
    document.body.appendChild(ta);
    ta.focus();
    ta.select();
    try { document.execCommand('copy'); } catch(e) {}
    document.body.removeChild(ta);
    if(typeof callback === 'function') callback();
}

function abrirDimacofiConCredenciales(cred){
    cred = cred || {};
    dimacofiUrlPendiente = cred.url || '';

    const correo = document.getElementById('dimacofiCorreo');
    const clave = document.getElementById('dimacofiClave');
    const contador = document.getElementById('dimacofiContador');
    const modal = document.getElementById('dimacofiCredModal');

    if(correo) correo.textContent = cred.correo || 'Sin configurar';
    if(clave) clave.textContent = cred.clave || 'Sin configurar';
    if(contador) contador.textContent = cred.contador || 'Sin contador guardado';
    if(modal){
        modal.classList.add('show');
        modal.setAttribute('aria-hidden', 'false');
    }

    // El contador se muestra desde la base de datos.
    // No se consulta la IP al abrir el modal para evitar esperas y lecturas innecesarias.
}

function cerrarModalDimacofi(){
    const modal = document.getElementById('dimacofiCredModal');
    if(modal){
        modal.classList.remove('show');
        modal.setAttribute('aria-hidden', 'true');
    }
}

function abrirPaginaDimacofi(){
    const url = dimacofiUrlPendiente || 'https://midimacofi.dimacofi.cl/';
    cerrarModalDimacofi();
    window.open(url, '_blank');
}

document.addEventListener('keydown', function(e){
    if(e.key === 'Escape') cerrarModalDimacofi();
});

document.addEventListener('click', function(e){
    const modal = document.getElementById('dimacofiCredModal');
    if(modal && e.target === modal) cerrarModalDimacofi();
});

async function actualizarTonerHoyIndex(){
    const btn = document.getElementById('btnActualizarTonerHoy');
    const progress = document.getElementById('tonerProgressIndex');
    if(!btn || !progress) return;

    if(!impresorasTonerIndex || impresorasTonerIndex.length === 0){
        alert('No hay impresoras con IP para revisar.');
        return;
    }

    if(!confirm('¿Actualizar tóner de hoy? Se revisarán las impresoras con IP y se guardará el porcentaje en la base de datos.')){
        return;
    }

    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Actualizando';
    const resultados = [];

    for(let i = 0; i < impresorasTonerIndex.length; i++){
        const imp = impresorasTonerIndex[i];
        progress.textContent = (i + 1) + '/' + impresorasTonerIndex.length;

        try {
            const resp = await fetch('index.php?action=leer_toner_uno_index&ip=' + encodeURIComponent(imp.ip || '') + '&hh=' + encodeURIComponent(imp.hh || '') + '&nocache=' + Date.now(), {cache:'no-store'});
            const data = await resp.json();
            const estado = data.estado || data.toner || data.nivel || '';
            const contador = data.contador || data.contador_tiempo_real || '';
            resultados.push({hh: imp.hh || '', ip: imp.ip || '', estado: String(estado || ''), contador: String(contador || '')});
        } catch(e) {
            resultados.push({hh: imp.hh || '', ip: imp.ip || '', estado: 'Offline', contador: ''});
        }
    }

    progress.textContent = 'Guardando';
    const fd = new FormData();
    fd.append('data', JSON.stringify(resultados));

    try {
        const save = await fetch('index.php?action=guardar_toner_hoy', {method:'POST', body:fd, cache:'no-store'});
        const out = await save.json();
        if(!out.ok){
            alert('No se pudo guardar el tóner: ' + (out.error || 'Error desconocido'));
            btn.disabled = false;
            btn.innerHTML = '<i class="fas fa-rotate"></i> Actualizar hoy';
            progress.textContent = '';
            return;
        }
        progress.textContent = 'OK';
        alert('Revisión terminada. Procesadas: ' + out.guardados + '. Con tóner leído: ' + (out.lecturas_toner || 0) + '. Ignoradas: ' + out.ignorados + '.');
        location.reload();
    } catch(e) {
        alert('Error al guardar el tóner en la base de datos.');
        btn.disabled = false;
        btn.innerHTML = '<i class="fas fa-rotate"></i> Actualizar hoy';
        progress.textContent = '';
    }
}

const qExpress = document.getElementById('q_express');
const expressResults = document.getElementById('expressResults');
let resultadosExpress = [];

function escapeHtml(v){
    return String(v || '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#039;');
}

function abrirMapaRut(rut){
    if(!rut) return;
    window.location.href = 'mapa.php?rut=' + encodeURIComponent(rut);
}

function abrirResultadoGlobal(item){
    if(!item) return;
    if(item.url){
        window.location.href = item.url;
        return;
    }
    if(item.rut) abrirMapaRut(item.rut);
}

function renderResultados(data){
    resultadosExpress = Array.isArray(data) ? data : [];
    expressResults.innerHTML = '';

    if(resultadosExpress.length === 0){
        expressResults.innerHTML = '<div class="quick-item" style="cursor:default;"><div><b>Sin resultados</b><small>Prueba con el nombre, apellido, RUT o sucursal del usuario.</small></div></div>';
        expressResults.style.display = 'block';
        return;
    }

    // Si todos los resultados son de la misma sucursal y son varios, se avisa arriba
    // que se está viendo el listado completo de esa sucursal.
    const sucursales = new Set(resultadosExpress.map(u => (u.sucursal || '').trim()).filter(s => s !== ''));
    if(resultadosExpress.length > 8 && sucursales.size === 1){
        const sucursalUnica = [...sucursales][0];
        const cabecera = document.createElement('div');
        cabecera.className = 'quick-item';
        cabecera.style.cssText = 'cursor:default;background:#fff8df;position:sticky;top:0;z-index:2;';
        cabecera.innerHTML = `
            <div style="min-width:0;">
                <b>${escapeHtml(sucursalUnica)}</b>
                <small>${resultadosExpress.length} usuarios · orden alfabético</small>
            </div>
        `;
        expressResults.appendChild(cabecera);
    }

    resultadosExpress.slice(0, 300).forEach(u => {
        const tipo = u.tipo || 'usuario';
        const badge = tipo === 'remoto' ? 'Remoto' : (tipo === 'impresora' ? 'Impresora' : 'Usuario');
        const titulo = u.titulo || u.nombre || 'Sin nombre';
        const subtitulo = u.subtitulo || `${u.sucursal || 'Sin sucursal'} · ${u.cargo || 'Sin cargo'}`;
        const item = document.createElement('div');
        item.className = 'quick-item';
        item.innerHTML = `
            <div style="min-width:0;">
                <b>${escapeHtml(titulo)}</b>
                <small>${escapeHtml(subtitulo)}</small>
            </div>
            <span class="quick-open">${badge}</span>
        `;
        item.onclick = () => abrirResultadoGlobal(u);
        expressResults.appendChild(item);
    });

    expressResults.style.display = 'block';
}

let searchTimer = null;
qExpress.addEventListener('input', function(){
    const q = this.value.trim();
    clearTimeout(searchTimer);

    if(q.length < 2){
        expressResults.style.display = 'none';
        expressResults.innerHTML = '';
        resultadosExpress = [];
        return;
    }

    searchTimer = setTimeout(() => {
        expressResults.innerHTML = '<div class="quick-item" style="cursor:default;"><div><b>Buscando...</b><small>Espera un momento.</small></div></div>';
        expressResults.style.display = 'block';

        fetch('api_buscar.php?scope=global&q=' + encodeURIComponent(q), {cache:'no-store'})
            .then(r => r.json())
            .then(renderResultados)
            .catch(() => {
                expressResults.innerHTML = '<div class="quick-item" style="cursor:default;"><div><b>Error al buscar</b><small>Revisa api_buscar.php o la conexión.</small></div></div>';
                expressResults.style.display = 'block';
            });
    }, 220);
});

qExpress.addEventListener('keydown', function(e){
    if(e.key === 'Enter'){
        e.preventDefault();
        if(resultadosExpress.length > 0){
            abrirResultadoGlobal(resultadosExpress[0]);
        }
    }
});

document.addEventListener('click', function(e){
    if(!e.target.closest('#expressSearchWrap')){
        expressResults.style.display = 'none';
    }
});


<?php tableroScript('index.php'); ?>
</script>
</body>
</html>
