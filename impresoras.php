<?php
/* EXPORT_EXCEL_CRITICAS_NO_CAMBIO_2026_06_04: agrega Excel compacto con críticas del PDF y equipos marcados sin cambio. */
/* FIX_EXCEL_CRITICAS_FECHA_COMPRA_2026_06_04: agrega fecha de compra al Excel compacto de críticas y sin cambio. */
/* FIX_PDF_CRITICAS_TOTAL_CON_IVA_2026_06_04: agrega total neto, IVA 19% y valor final con IVA al PDF de críticas. */
/* FIX_CONFIRMACION_QUITAR_COTIZACION: alerta X sobre modal cotización */
/* AJUSTE_CHATGPT_COTIZACION_LIMPIA_SCROLL_2026_06_02 */
/* MODIFICADO_COTIZACION_CRITICAS: cotización y PDF críticas usan la misma lista; importación CSV por HH para modelo nuevo y valor. */
// Incluimos la conexión a la base de datos
require 'conexion.php';
require 'auth.php';
// Normaliza textos para comparar HH aunque la web tenga espacios, puntos o guiones.
function normalizarHHParaComparar($valor) {
    return preg_replace('/\D+/', '', (string)$valor);
}

function validarIpCorrespondeHH($ip, $expected_hh) {
    $expected_hh_norm = normalizarHHParaComparar($expected_hh);

    if ($ip === '' || $expected_hh_norm === '') {
        return false;
    }

    // Páginas donde Ricoh suele mostrar identidad / información del equipo.
    $rutas_identidad = [
        "/web/guest/es/websys/webArch/topPage.cgi",
        "/web/guest/en/websys/webArch/topPage.cgi",
        "/web/guest/es/websys/webArch/mainFrame.cgi",
        "/web/guest/en/websys/webArch/mainFrame.cgi",
        "/"
    ];

    $hubo_respuesta = false;
    $texto_total = '';

    foreach ($rutas_identidad as $ruta) {
        $ch_id = curl_init("http://" . $ip . $ruta);
        curl_setopt($ch_id, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch_id, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch_id, CURLOPT_TIMEOUT, 5);
        curl_setopt($ch_id, CURLOPT_CONNECTTIMEOUT, 3);
        curl_setopt($ch_id, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch_id, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch_id, CURLOPT_USERAGENT, "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36");

        $html_id = curl_exec($ch_id);
        $code_id = curl_getinfo($ch_id, CURLINFO_HTTP_CODE);
        curl_close($ch_id);

        if ($code_id == 200 && $html_id) {
            $hubo_respuesta = true;
            $texto_total .= ' ' . strip_tags(html_entity_decode($html_id));

            // Si encuentra el HH esperado, la IP sí corresponde a esa impresora.
            if (strpos(normalizarHHParaComparar($html_id), $expected_hh_norm) !== false) {
                return true;
            }
        }
    }

    // Si respondió, pero no apareció el HH esperado, la IP no corresponde a ese HH.
    // Si no respondió nada, también queda como Offline.
    return false;
}



// ==========================================
// 1. MOTOR AUTOMÁTICO (IDENTIDAD + TÓNER + CONTADOR + SISTEMA)
// ==========================================
if (isset($_GET['action']) && $_GET['action'] == 'check_toner') {
    header('Content-Type: application/json');
    $ip = trim($_GET['ip'] ?? '');
    $expected_hh = trim($_GET['hh'] ?? '');

    if ($ip) {
        
        // PASO 1: VALIDACIÓN ESTRICTA IP + HH
        // Si la IP no muestra el HH esperado, se considera Offline para evitar leer datos de otra impresora.
        if ($expected_hh !== '') {
            if (!validarIpCorrespondeHH($ip, $expected_hh)) {
                echo json_encode([
                    'status' => 'success',
                    'estado' => 'Offline',
                    'contador' => 'N/A',
                    'sistema' => 'N/A',
                    'validacion' => 'IP_NO_CORRESPONDE_HH'
                ]);
                exit;
            }
        }

        // PASO 2: LECTURA DE TÓNER, CONTADOR Y ESTADO DEL SISTEMA
        $rutas = [
            "/web/guest/es/websys/webArch/getStatus.cgi",
            "/web/guest/en/websys/webArch/getStatus.cgi",
            "/web/guest/es/websys/status/getUnificationCounter.cgi", 
            "/web/guest/es/websys/webArch/topPage.cgi", 
            "/"
        ];

        $estado_texto = "Offline";
        $contador_texto = "N/A";
        $sistema_texto = "Desconocido"; 
        
        $toner_encontrado = false;
        $contador_encontrado = false;
        $sistema_encontrado = false;

        foreach ($rutas as $path) {
            $url = "http://" . $ip . $path;

            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true); 
            curl_setopt($ch, CURLOPT_TIMEOUT, 10);        
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);  
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
            curl_setopt($ch, CURLOPT_USERAGENT, "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36");
            
            $html = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($code == 200 && $html) {
                if ($estado_texto == "Offline") $estado_texto = "Error Lectura";

                // A. LECTURA DE TÓNER
                if (!$toner_encontrado) {
                    $es_porcentaje_directo = false;
                    $encontrado = preg_match('/class="tonerArea"[^>]*>\s*<img[^>]+width="(\d+)"/is', $html, $matches);
                    if (!$encontrado) $encontrado = preg_match('/deviceStTnB[a-zA-Z0-9_.]*?width="(\d+)"/is', $html, $matches);
                    if (!$encontrado) {
                        $encontrado = preg_match('/alt="\s*(\d{1,3})\s*%"/is', $html, $matches);
                        if ($encontrado) $es_porcentaje_directo = true; 
                    }

                    if ($encontrado) {
                        $valor = intval($matches[1]);
                        $porcentaje_real = $es_porcentaje_directo ? $valor : round(($valor / 160) * 100);
                        if ($porcentaje_real > 100) $porcentaje_real = 100;
                        $estado_texto = $porcentaje_real . "%";
                        $toner_encontrado = true;
                    }
                }

                $texto_plano = strip_tags(html_entity_decode($html));
                $texto_plano_limpio = preg_replace('/\s+/', ' ', $texto_plano);

                // B. LECTURA DE CONTADOR (PÁGINAS TOTALES)
                if (!$contador_encontrado) {
                    if (preg_match('/(?:Contador total|Total counter|Total)\s*:\s*(\d+)/i', $texto_plano_limpio, $matches)) {
                        $contador_texto = $matches[1];
                        $contador_encontrado = true;
                    }
                }

                // C. LECTURA DE ESTADO DE MÁQUINA
                if (!$sistema_encontrado) {
                    if (preg_match('/(?:Sistema|System)\s+(.{1,50}?)\s+(?:Tóner|Toner)/i', $texto_plano_limpio, $matchSys)) {
                        $sys_val = trim(ltrim(trim($matchSys[1]), ':> -'));
                        if (!empty($sys_val)) {
                            $sistema_texto = $sys_val;
                            $sistema_encontrado = true;
                        }
                    }
                }

                if ($toner_encontrado && $contador_encontrado && $sistema_encontrado) break;
            }
        }
        echo json_encode(['status' => 'success', 'estado' => $estado_texto, 'contador' => $contador_texto, 'sistema' => $sistema_texto]);
    }
    exit;
}

// ==========================================
// PROCESAMIENTO CACHÉ MASIVO
// ==========================================
if (isset($_GET['action']) && $_GET['action'] == 'save_cache_bulk') {
    $json_in = $_POST['data'] ?? '{}';
    $nuevos_datos = json_decode($json_in, true);
    
    if (is_array($nuevos_datos)) {
        $cache_file = 'toner_cache.json';
        $cache_data = file_exists($cache_file) ? json_decode(file_get_contents($cache_file), true) : [];
        if (!is_array($cache_data)) $cache_data = [];
        
        foreach ($nuevos_datos as $ip => $val) {
            $est = is_array($val) ? ($val['estado'] ?? 'Offline') : $val;
            $sys = is_array($val) ? ($val['sistema'] ?? 'Desconocido') : 'Desconocido';
            $cache_data[$ip] = [
                'estado' => $est,
                'sistema' => $sys,
                'time' => time()
            ];
        }
        file_put_contents($cache_file, json_encode($cache_data), LOCK_EX);
    }
    exit;
}

// ==========================================
// 2. LECTURA DE TICKETS DIMACOFI (Desde SQL)
// ==========================================
$tickets_hh = [];
try {
    $stmt_t = $pdo->query("SELECT hh, fecha, disposicion, referencia FROM tickets 
                           WHERE disposicion LIKE '%Servicio Técnico%'
                              OR disposicion LIKE '%Soporte Técnico%'
                              OR disposicion LIKE '%Servicio Tecnico%'
                              OR disposicion LIKE '%Soporte Tecnico%'"); 
    while ($data_t = $stmt_t->fetch(PDO::FETCH_ASSOC)) {
        $hh_ticket = trim($data_t['hh'] ?? '');
        if ($hh_ticket !== '') {
            if (!isset($tickets_hh[$hh_ticket])) {
                $tickets_hh[$hh_ticket] = [];
            }
            $tickets_hh[$hh_ticket][] = [
                'fecha' => $data_t['fecha'] ?? 'Sin fecha',
                'falla' => $data_t['disposicion'] ?? 'Revisión',
                'tecnico' => $data_t['referencia'] ?? 'N/A'
            ];
        }
    }
} catch (PDOException $e) {}

// ==========================================
// COLUMNA MANUAL: IMPRESORA EN MAL ESTADO
// Si no existe, se crea automáticamente para poder marcar equipos
// que deben aparecer como "Requiere cambio" en el listado y PDF.
// ==========================================
try {
    $pdo->exec("ALTER TABLE impresoras ADD COLUMN mal_estado TINYINT(1) NOT NULL DEFAULT 0");
} catch (PDOException $e) {
    // Si la columna ya existe, no hacemos nada.
}

// ==========================================
// 3. PROCESAMIENTO CRUD BASE DE DATOS (IMPRESORAS EN SQL)
// ==========================================
if (isset($_GET['eliminar'])) {
    $id = intval($_GET['eliminar']);
    /* No se borra de inmediato: pasa a la papelera y se puede recuperar
       durante 30 días. */
    require_once 'papelera_lib.php';
    $impBorrar = $pdo->prepare("SELECT sucursal, modelo, hh FROM impresoras WHERE id = ? LIMIT 1");
    $impBorrar->execute([$id]);
    $datosImpBorrar = $impBorrar->fetch(PDO::FETCH_ASSOC) ?: [];
    $etiquetaImp = trim(($datosImpBorrar['modelo'] ?? 'Impresora') . ' · HH ' . ($datosImpBorrar['hh'] ?? ''));
    enviarAPapelera($pdo, 'impresoras', 'impresoras', $id, $etiquetaImp, (string)($datosImpBorrar['sucursal'] ?? ''));
    /* Si se borró desde la ventana de una sucursal, se vuelve a la ventana para
       que avise y se cierre, en vez de cargar la página completa dentro. */
    if (($_GET['embed'] ?? '') === '1') {
        header("Location: impresoras.php?embed=1&guardado=1"); exit;
    }
    header("Location: impresoras.php"); exit;
}

/* Se puede llegar acá desde la vista de sucursal para editar una impresora
   puntual (?editar=ID) y volver después a esa sucursal (&volver=NOMBRE). */
$editar_impresora_get = isset($_GET['editar']) ? intval($_GET['editar']) : 0;
$volver_sucursal_imp = trim((string)($_POST['volver_sucursal'] ?? ($_GET['volver'] ?? '')));
/* Con &embed=1 se muestra solo el formulario, para abrirlo en una ventana
   encima de la vista de sucursal (igual que el maestro de equipos). */
$embed_impresora = (($_POST['embed'] ?? ($_GET['embed'] ?? '')) === '1');
$impresora_guardada_embed = isset($_GET['guardado']);

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $id = $_POST['id'] ?? '';
    $sucursal = trim($_POST['sucursal'] ?? '');
    $ubicacion_fisica = trim($_POST['ubicacion_fisica'] ?? '');
    $ip = trim($_POST['ip'] ?? ''); 
    $hh = trim($_POST['hh'] ?? ''); 
    $tipo_uso = trim($_POST['tipo_uso'] ?? 'Produccion');
    $numero_serie = trim($_POST['numero_serie'] ?? '');
    $fecha_compra = trim($_POST['fecha_compra'] ?? '');
    $ultimo_contador = intval($_POST['ultimo_contador'] ?? 0);
    $vida_util_copias = intval($_POST['vida_util_copias'] ?? 500000);
    $mal_estado = intval($_POST['mal_estado'] ?? 0) === 1 ? 1 : 0;
    if ($vida_util_copias <= 0) $vida_util_copias = 500000;

    if ($id === '') {
        $stmt = $pdo->prepare("INSERT INTO impresoras 
            (hh, sucursal, ubicacion_fisica, ip, tipo_uso, numero_serie, fecha_compra, ultimo_contador, vida_util_copias, mal_estado)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$hh, $sucursal, $ubicacion_fisica, $ip, $tipo_uso, $numero_serie, $fecha_compra ?: null, $ultimo_contador, $vida_util_copias, $mal_estado]);
    } else {
        $stmt = $pdo->prepare("UPDATE impresoras SET 
            hh = ?, 
            sucursal = ?, 
            ubicacion_fisica = ?, 
            ip = ?, 
            tipo_uso = ?, 
            numero_serie = ?, 
            fecha_compra = ?, 
            ultimo_contador = ?, 
            vida_util_copias = ?,
            mal_estado = ?
            WHERE id = ?");
        $stmt->execute([$hh, $sucursal, $ubicacion_fisica, $ip, $tipo_uso, $numero_serie, $fecha_compra ?: null, $ultimo_contador, $vida_util_copias, $mal_estado, intval($id)]);
    }
    /* En la ventana incrustada no se navega: se avisa a la página de atrás. */
    if ($embed_impresora) {
        header("Location: impresoras.php?embed=1&guardado=1"); exit;
    }
    if ($volver_sucursal_imp !== '') {
        header("Location: sucursales_infra.php?sucursal=" . rawurlencode($volver_sucursal_imp)); exit;
    }
    header("Location: impresoras.php"); exit;
}

/* Panel "Impresoras críticas" del costado: oculto. Se vuelve a mostrar
   cambiando esto a true. */
$mostrarCriticasImpresora = false;

/* Sucursales para el desplegable del formulario: las del maestro, en su orden
   de norte a sur. En los datos la casa matriz se llama "Casa Matriz", no
   "Santiago", que es como quedó escrita en esa tabla. */
$sucursalesImpresora = [];
try {
    foreach ($pdo->query("SELECT nombre FROM sucursales ORDER BY orden, nombre") as $filaSucImp) {
        $nomSucImp = trim((string)$filaSucImp['nombre']);
        if ($nomSucImp === '') continue;
        if (strcasecmp($nomSucImp, 'Santiago') === 0) $nomSucImp = 'Casa Matriz';
        if (!in_array($nomSucImp, $sucursalesImpresora, true)) $sucursalesImpresora[] = $nomSucImp;
    }
} catch (Throwable $e) {
    // Sin maestro de sucursales el desplegable queda con lo que ya exista.
}

// ==========================================
// 4. LECTURA DATOS IMPRESORAS Y CACHE
// ==========================================
$impresoras = [];
$cache_file = 'toner_cache.json';
$cache_data = file_exists($cache_file) ? json_decode(file_get_contents($cache_file), true) : [];
$horas_memoria = 24;

$stmt = $pdo->query("SELECT * FROM impresoras ORDER BY id DESC");
$filas = $stmt->fetchAll(PDO::FETCH_ASSOC);

foreach ($filas as $row) {
    $hh_val = trim($row['hh'] ?? '');
    $suc_val = trim($row['sucursal'] ?? '');
    $tipo_uso_val = trim($row['tipo_uso'] ?? 'Produccion'); 
    $ip_val = trim($row['ip'] ?? '');
    
    if ($hh_val !== '' || $suc_val !== '') {
        $estado_memoria = "Esperando...";
        $sistema_memoria = "Esperando...";
        
        $cache_key = $ip_val . '|' . $hh_val;

        if (isset($cache_data[$cache_key])) {
            if ((time() - $cache_data[$cache_key]['time']) < ($horas_memoria * 3600)) {
                $estado_memoria = $cache_data[$cache_key]['estado'] ?? 'Offline';
                $sistema_memoria = $cache_data[$cache_key]['sistema'] ?? 'Desconocido';
            }
        } elseif ($hh_val === '' && isset($cache_data[$ip_val])) {
            // Compatibilidad solo para registros sin HH.
            if ((time() - $cache_data[$ip_val]['time']) < ($horas_memoria * 3600)) {
                $estado_memoria = $cache_data[$ip_val]['estado'] ?? 'Offline';
                $sistema_memoria = $cache_data[$ip_val]['sistema'] ?? 'Desconocido';
            }
        }

        $impresoras[] = [
            'id' => $row['id'], 
            'hh' => $hh_val, 
            'sucursal' => $suc_val,
            'ubicacion_fisica' => trim($row['ubicacion_fisica'] ?? ''),
            'tipo_uso' => $tipo_uso_val, 
            'modelo' => trim($row['modelo'] ?? ''),
            'ip' => $ip_val,
            'numero_serie' => trim($row['numero_serie'] ?? ''),
            'fecha_compra' => trim($row['fecha_compra'] ?? ''),
            'ultimo_contador' => intval($row['ultimo_contador'] ?? 0),
            'vida_util_copias' => intval($row['vida_util_copias'] ?? 500000),
            'mal_estado' => intval($row['mal_estado'] ?? 0),
            'estado_cache' => $estado_memoria,
            'sistema_cache' => $sistema_memoria
        ];
    }
}

// ==========================================
// ORDEN DE SUCURSALES
// Usa la tabla sucursales para que los PDF salgan en el mismo orden oficial.
// Si Casa Matriz no existe en la tabla, se ubica en el orden de Santiago.
// ==========================================
function claveOrdenSucursal($valor) {
    $txt = strtolower(trim((string)$valor));
    $txt = strtr($txt, [
        'á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ñ'=>'n',
        'Á'=>'a','É'=>'e','Í'=>'i','Ó'=>'o','Ú'=>'u','Ñ'=>'n'
    ]);
    if (strpos($txt, 'casa matriz') === 0) return 'santiago';
    return preg_replace('/\s+/', ' ', $txt);
}

$sucursales_orden_map = [];
try {
    $stmt_suc = $pdo->query("SELECT nombre, orden FROM sucursales ORDER BY orden ASC, nombre ASC");
    while ($suc_db = $stmt_suc->fetch(PDO::FETCH_ASSOC)) {
        $nombre_suc_db = trim($suc_db['nombre'] ?? '');
        if ($nombre_suc_db === '') continue;
        $orden_suc_db = intval($suc_db['orden'] ?? 9999);
        $sucursales_orden_map[claveOrdenSucursal($nombre_suc_db)] = $orden_suc_db;
    }
} catch (PDOException $e) {
    $sucursales_orden_map = [];
}

// Alias importante: en el maestro aparece Casa Matriz, pero en la tabla sucursales suele venir como Santiago.
if (isset($sucursales_orden_map['santiago']) && !isset($sucursales_orden_map['casa matriz'])) {
    $sucursales_orden_map['casa matriz'] = $sucursales_orden_map['santiago'];
}

$sucursales_unicas = [];
foreach ($impresoras as $imp) {
    $nombre_sucursal = trim($imp['sucursal']);
    if (stripos($nombre_sucursal, 'Casa Matriz') === 0) $nombre_sucursal = 'Casa Matriz';
    if (!empty($nombre_sucursal) && !in_array($nombre_sucursal, $sucursales_unicas)) $sucursales_unicas[] = $nombre_sucursal;
}

usort($sucursales_unicas, function($a, $b) use ($sucursales_orden_map) {
    $oa = $sucursales_orden_map[claveOrdenSucursal($a)] ?? 9999;
    $ob = $sucursales_orden_map[claveOrdenSucursal($b)] ?? 9999;
    if ($oa !== $ob) return $oa <=> $ob;
    return strnatcasecmp((string)$a, (string)$b);
});

$sucursales_orden_pdf = $sucursales_orden_map;

// ==========================================
// 5. IMPRESORAS CRÍTICAS PARA PANEL LATERAL
// Se muestra bajo el CRUD para orientar rápido sin abrir el listado completo.
// Cruza: tickets totales, tickets últimos 60 días, fecha de compra y vida útil.
// ==========================================
function fechaTicketTs($fecha) {
    $fecha = trim((string)$fecha);
    if ($fecha === '' || strtolower($fecha) === 'sin fecha') return false;

    $fecha = trim(explode(' ', $fecha)[0]);
    $p = preg_split('/[-\/]/', $fecha);
    if (count($p) === 3) {
        // dd-mm-yyyy o dd/mm/yyyy
        if (strlen($p[2]) === 4) return strtotime($p[2] . '-' . $p[1] . '-' . $p[0]);
        // yyyy-mm-dd o yyyy/mm/dd
        if (strlen($p[0]) === 4) return strtotime($p[0] . '-' . $p[1] . '-' . $p[2]);
    }

    return strtotime($fecha);
}

$impresoras_criticas_panel = [];
$hace_60_dias_panel = strtotime('-60 days');

foreach ($impresoras as $imp_tmp) {
    $hh_tmp = trim($imp_tmp['hh'] ?? '');
    $tickets_total_tmp = isset($tickets_hh[$hh_tmp]) ? count($tickets_hh[$hh_tmp]) : 0;
    $tickets_60_tmp = 0;

    if ($hh_tmp !== '' && isset($tickets_hh[$hh_tmp])) {
        foreach ($tickets_hh[$hh_tmp] as $tk_tmp) {
            $ts_tmp = fechaTicketTs($tk_tmp['fecha'] ?? '');
            if ($ts_tmp !== false && $ts_tmp >= $hace_60_dias_panel) {
                $tickets_60_tmp++;
            }
        }
    }

    $contador_tmp = intval($imp_tmp['ultimo_contador'] ?? 0);
    $meta_tmp = intval($imp_tmp['vida_util_copias'] ?? 500000);
    if ($meta_tmp <= 0) $meta_tmp = 500000;
    $vida_tmp = $contador_tmp > 0 ? round(($contador_tmp / $meta_tmp) * 100) : 0;

    $anios_tmp = 0;
    $fecha_tmp = trim($imp_tmp['fecha_compra'] ?? '');
    if ($fecha_tmp !== '' && $fecha_tmp !== '0000-00-00') {
        try {
            $dt_tmp = new DateTime($fecha_tmp);
            $diff_tmp = $dt_tmp->diff(new DateTime());
            $anios_tmp = $diff_tmp->y + ($diff_tmp->m / 12);
        } catch (Exception $e) {}
    }

    $score_tmp = 0;
    $motivo_tmp = [];

    if ($vida_tmp >= 100 || $contador_tmp >= $meta_tmp) {
        $score_tmp += 55;
        $motivo_tmp[] = 'vida útil superada';
    } elseif ($vida_tmp >= 90) {
        $score_tmp += 42;
        $motivo_tmp[] = 'vida útil sobre 90%';
    } elseif ($vida_tmp >= 75) {
        $score_tmp += 28;
        $motivo_tmp[] = 'vida útil sobre 75%';
    }

    if ($tickets_60_tmp >= 4) {
        $score_tmp += 45;
        $motivo_tmp[] = $tickets_60_tmp . ' visitas en 60 días';
    } elseif ($tickets_60_tmp >= 2) {
        $score_tmp += 30;
        $motivo_tmp[] = $tickets_60_tmp . ' visitas en 60 días';
    } elseif ($tickets_60_tmp == 1) {
        $score_tmp += 15;
        $motivo_tmp[] = '1 visita en 60 días';
    }

    if ($tickets_total_tmp >= 20) {
        $score_tmp += 30;
        $motivo_tmp[] = $tickets_total_tmp . ' tickets totales';
    } elseif ($tickets_total_tmp >= 10) {
        $score_tmp += 22;
        $motivo_tmp[] = $tickets_total_tmp . ' tickets totales';
    } elseif ($tickets_total_tmp >= 5) {
        $score_tmp += 12;
        $motivo_tmp[] = $tickets_total_tmp . ' tickets totales';
    }

    if ($anios_tmp >= 8) {
        $score_tmp += 24;
        $motivo_tmp[] = 'más de 8 años';
    } elseif ($anios_tmp >= 5) {
        $score_tmp += 14;
        $motivo_tmp[] = 'más de 5 años';
    }

    if ($contador_tmp <= 0) {
        $score_tmp += 6;
        $motivo_tmp[] = 'sin contador';
    }

    if ($score_tmp >= 35 || $vida_tmp >= 75 || $tickets_total_tmp >= 10 || $tickets_60_tmp >= 2) {
        $imp_tmp['tickets_total_panel'] = $tickets_total_tmp;
        $imp_tmp['tickets_60_panel'] = $tickets_60_tmp;
        $imp_tmp['vida_pct_panel'] = $vida_tmp;
        $imp_tmp['score_panel'] = $score_tmp;
        $imp_tmp['motivo_panel'] = !empty($motivo_tmp) ? implode(' · ', array_slice($motivo_tmp, 0, 3)) : 'requiere revisión';
        $imp_tmp['anios_panel'] = $anios_tmp;
        $impresoras_criticas_panel[] = $imp_tmp;
    }
}

usort($impresoras_criticas_panel, function($a, $b) {
    return intval($b['score_panel'] ?? 0) <=> intval($a['score_panel'] ?? 0);
});

$impresoras_criticas_panel_top = array_slice($impresoras_criticas_panel, 0, 7);

// ==========================================
// ORDEN OFICIAL PARA EXCEL DE CONTADORES
// Mantiene el mismo orden del archivo antiguo según Identificador HH.
// ==========================================
$orden_hh_excel = [
    '201632','390170','201630','199541','434725','431110','201636','390161','432111','201428',
    '390155','390154','196579','201635','434724','434723','434705','434711','434713','434726',
    '434721','196530','434732','199580','434738','199579','390156','197922','199585','432107',
    '434729','199586','390157','390166','431113','196581','201634','197978','432110','201637',
    '414323','197524','432180','197579','434727','390167','235987','434733','197986','434731',
    '199527','390168','432112','207622','434739'
];

$orden_hh_excel_map = [];
foreach ($orden_hh_excel as $pos_excel => $hh_excel) {
    $orden_hh_excel_map[preg_replace('/\D+/', '', (string)$hh_excel)] = $pos_excel;
}

usort($impresoras, function($a, $b) use ($orden_hh_excel_map) {
    $hha = preg_replace('/\D+/', '', (string)($a['hh'] ?? ''));
    $hhb = preg_replace('/\D+/', '', (string)($b['hh'] ?? ''));

    $ia = array_key_exists($hha, $orden_hh_excel_map) ? $orden_hh_excel_map[$hha] : 99999;
    $ib = array_key_exists($hhb, $orden_hh_excel_map) ? $orden_hh_excel_map[$hhb] : 99999;

    if ($ia !== $ib) return $ia <=> $ib;

    return strnatcasecmp((string)($a['sucursal'] ?? ''), (string)($b['sucursal'] ?? ''))
        ?: strnatcasecmp((string)($a['ubicacion_fisica'] ?? ''), (string)($b['ubicacion_fisica'] ?? ''))
        ?: strnatcasecmp($hha, $hhb);
});


// ==========================================
// PROMEDIO MENSUAL DE COPIAS - ÚLTIMOS 6 MESES
// Tabla usada: historial_contadores
// Columnas esperadas: hh, mes, anio, copias_total, copias_mes, fecha_registro.
// Calcula el promedio por impresora tomando las últimas 6 filas mensuales disponibles.
// Ejemplo: si lo último cargado es abril 2026, usa abril 2026 y los 5 meses anteriores.
// ==========================================
$promedios_copias_6m = [];
$detalle_promedios_copias_6m = [];
$meta_dimacofi_mensual = 16600; // Máximo mensual práctico/recomendado del modelo MP 501 SPF / IM 550F

function normalizarMesHistorial($valor) {
    if (is_numeric($valor)) return intval($valor);
    $meses = [
        'enero'=>1,'febrero'=>2,'marzo'=>3,'abril'=>4,'mayo'=>5,'junio'=>6,
        'julio'=>7,'agosto'=>8,'septiembre'=>9,'setiembre'=>9,'octubre'=>10,'noviembre'=>11,'diciembre'=>12
    ];
    $key = strtolower(trim((string)$valor));
    $key = strtr($key, ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ñ'=>'n']);
    return $meses[$key] ?? 0;
}


function nombreMesCortoHistorial($mes) {
    $nombres = [1=>'Ene',2=>'Feb',3=>'Mar',4=>'Abr',5=>'May',6=>'Jun',7=>'Jul',8=>'Ago',9=>'Sep',10=>'Oct',11=>'Nov',12=>'Dic'];
    $mes = intval($mes);
    return $nombres[$mes] ?? '';
}

function numeroHistorial($valor) {
    if ($valor === null || $valor === '') return 0;
    $txt = trim((string)$valor);
    $txt = str_replace(['.', ' '], '', $txt);
    $txt = str_replace(',', '.', $txt);
    return intval(floatval($txt));
}

try {
    $hh_inventario = [];
    foreach ($impresoras as $imp_prom) {
        $hh_norm_prom = preg_replace('/\D+/', '', (string)($imp_prom['hh'] ?? ''));
        if ($hh_norm_prom !== '') $hh_inventario[$hh_norm_prom] = true;
    }

    // Consulta directa a la tabla real que mostraste en phpMyAdmin.
    // No depende de DESCRIBE ni de nombres alternativos, para evitar que quede "Sin historial".
    $stmt_hist = $pdo->query("SELECT id, hh, mes, anio, copias_total, copias_mes, fecha_registro FROM historial_contadores ORDER BY hh ASC, anio ASC, mes ASC, id ASC");
    $lecturas_por_hh = [];

    if ($stmt_hist) {
        while ($r_hist = $stmt_hist->fetch(PDO::FETCH_ASSOC)) {
            $hh_norm = preg_replace('/\D+/', '', (string)($r_hist['hh'] ?? ''));
            if ($hh_norm === '') continue;

            $anio = intval($r_hist['anio'] ?? 0);
            $mes = normalizarMesHistorial($r_hist['mes'] ?? 0);
            if ($anio < 2000 || $mes < 1 || $mes > 12) continue;

            $copias_mes = numeroHistorial($r_hist['copias_mes'] ?? 0);
            $copias_total = numeroHistorial($r_hist['copias_total'] ?? 0);
            if ($copias_mes <= 0 && $copias_total <= 0) continue;

            $mes_key = sprintf('%04d-%02d', $anio, $mes);
            $orden = ($anio * 100) + $mes;
            $id_val = intval($r_hist['id'] ?? 0);
            $fecha_ts = !empty($r_hist['fecha_registro']) ? strtotime((string)$r_hist['fecha_registro']) : 0;
            if ($fecha_ts === false) $fecha_ts = 0;

            if (!isset($lecturas_por_hh[$hh_norm])) $lecturas_por_hh[$hh_norm] = [];

            // Si por error existen duplicados del mismo HH + mes + año, deja el más nuevo.
            $actual = $lecturas_por_hh[$hh_norm][$mes_key] ?? null;
            $es_mas_reciente = !$actual || $id_val > intval($actual['id'] ?? 0) || $fecha_ts > intval($actual['fecha_ts'] ?? 0);

            if ($es_mas_reciente) {
                $lecturas_por_hh[$hh_norm][$mes_key] = [
                    'orden' => $orden,
                    'id' => $id_val,
                    'fecha_ts' => $fecha_ts,
                    'mes' => $mes,
                    'anio' => $anio,
                    'copias_mes' => $copias_mes,
                    'copias_total' => $copias_total
                ];
            }
        }
    }

    foreach ($lecturas_por_hh as $hh_norm => $lecturas_mensuales) {
        uasort($lecturas_mensuales, function($a, $b) {
            return intval($a['orden']) <=> intval($b['orden']);
        });

        $lecturas = array_values($lecturas_mensuales);
        if (count($lecturas) === 0) continue;

        // Se trabaja con las últimas 6 lecturas mensuales reales del historial.
        // Si esas 6 lecturas tienen consumo 0, se informa "Sin uso últimos 6 meses"
        // y además se muestra el último mes donde sí hubo consumo.
        $consumos_mensuales = [];
        $ultimo_uso = null;

        for ($i = 0; $i < count($lecturas); $i++) {
            $lectura = $lecturas[$i];
            $cm = intval($lectura['copias_mes'] ?? 0);

            // Respaldo: si copias_mes viene vacío/0, intenta calcular por diferencia de contador total.
            if ($cm <= 0 && $i > 0) {
                $dif = intval($lectura['copias_total'] ?? 0) - intval($lecturas[$i - 1]['copias_total'] ?? 0);
                if ($dif > 0) $cm = $dif;
            }

            $item_consumo = [
                'valor' => max(0, $cm),
                'mes' => intval($lectura['mes'] ?? 0),
                'anio' => intval($lectura['anio'] ?? 0),
                'orden' => intval($lectura['orden'] ?? 0)
            ];
            $consumos_mensuales[] = $item_consumo;

            if ($cm > 0) {
                $ultimo_uso = $item_consumo;
            }
        }

        $ultimas_6 = array_slice($consumos_mensuales, -6);
        if (count($ultimas_6) === 0) continue;

        $valores = array_map(function($x) { return intval($x['valor'] ?? 0); }, $ultimas_6);
        $promedio = round(array_sum($valores) / count($valores));
        $sin_uso_ultimos_6 = array_sum($valores) <= 0;

        $ultimo_uso_label = '';
        if ($ultimo_uso && intval($ultimo_uso['mes'] ?? 0) > 0 && intval($ultimo_uso['anio'] ?? 0) > 0) {
            $ultimo_uso_label = nombreMesCortoHistorial($ultimo_uso['mes']) . ' ' . intval($ultimo_uso['anio']);
        }

        $detalle_base = [
            'promedio' => $promedio,
            'meses_usados' => count($ultimas_6),
            'max_modelo_mensual' => $meta_dimacofi_mensual,
            'diferencia_max_modelo' => $promedio - $meta_dimacofi_mensual,
            'sin_uso_ultimos_6' => $sin_uso_ultimos_6 ? 1 : 0,
            'ultimo_uso' => $ultimo_uso_label
        ];

        // Guarda el promedio con varias llaves posibles para evitar que quede "Sin historial"
        // cuando el HH viene como texto, número o con ceros/puntos en alguna tabla.
        $hh_aliases = array_unique(array_filter([
            $hh_norm,
            ltrim($hh_norm, '0'),
            (string)intval($hh_norm)
        ]));

        foreach ($hh_aliases as $hh_alias) {
            if ($hh_alias === '') continue;
            $promedios_copias_6m[$hh_alias] = $promedio;
            $detalle_promedios_copias_6m[$hh_alias] = $detalle_base;
        }

        // Alias extra por sufijo para casos donde el HH quedó cargado con ceros/prefijos
        // distintos entre impresoras e historial_contadores. Solo se usa si es único.
        if (strlen($hh_norm) >= 5) {
            $sufijo5 = substr($hh_norm, -5);
            if (!isset($detalle_promedios_copias_6m[$sufijo5])) {
                $promedios_copias_6m[$sufijo5] = $promedio;
                $detalle_promedios_copias_6m[$sufijo5] = $detalle_base;
            }
        }
    }
} catch (Exception $e) {
    $promedios_copias_6m = [];
    $detalle_promedios_copias_6m = [];
}

?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Soporte IT Treck - Impresoras</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <link rel="stylesheet" href="css/estilos.css">
    
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf-autotable/3.5.31/jspdf.plugin.autotable.min.js"></script>

    <style>
        .box { background: #fff; border: 1px solid #e0e0e0; border-top: 6px solid #1a1a1a; padding: 25px; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.05); margin-bottom: 20px; }
        .box-title { font-size: 16px; font-weight: 800; text-transform: uppercase; margin-bottom: 20px; color: #1a1a1a; border-bottom: 2px solid #eee; padding-bottom: 10px; }
        .form-group { margin-bottom: 20px; }
        .form-group label { display: block; font-size: 12px; font-weight: bold; color: #444; margin-bottom: 8px; text-transform: uppercase; letter-spacing: 0.5px;}
        .form-control { width: 100%; padding: 12px 15px; border: 1px solid #ccc; border-radius: 6px; font-size: 14px; outline: none; transition: 0.3s; background: #fdfdfd;}
        .form-control:focus { border-color: #ffc107; box-shadow: 0 0 5px rgba(255, 193, 7, 0.3); background: #fff;}
        .btn-guardar { background: #ffc107; color: #000; border: none; padding: 12px; width: 100%; font-weight: 800; cursor: pointer; border-radius: 6px; transition: 0.2s; font-size: 14px; text-transform: uppercase;}
        .btn-guardar:hover { background: #e0a800; }
        .btn-limpiar { background: #1a1a1a; color: #fff; border: none; padding: 12px; width: 100%; font-weight: 800; cursor: pointer; border-radius: 6px; transition: 0.2s; font-size: 14px; text-transform: uppercase;}
        .btn-limpiar:hover { background: #000; }
        
        table { width: 100%; border-collapse: separate; border-spacing: 0 15px; }
        th { padding: 10px 15px; text-align: left; font-size: 11px; text-transform: uppercase; color: #777; background: transparent; }
        tbody tr { box-shadow: 0 4px 10px rgba(0,0,0,0.04); }
        tbody td { padding: 15px; font-size: 12px; background: #fff; border-top: 3px solid #1a1a1a; border-bottom: 3px solid #1a1a1a; }
        tbody td:first-child { border-left: 3px solid #1a1a1a; border-top-left-radius: 8px; border-bottom-left-radius: 8px; }
        tbody td:last-child { border-right: 3px solid #1a1a1a; border-top-right-radius: 8px; border-bottom-right-radius: 8px; }
        
        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; background-color: rgba(0,0,0,0.7); }
        .modal-content { background-color: #fff; margin: 3% auto; border-radius: 8px; width: 75%; max-height: 90vh; overflow-y: auto; border-top: 5px solid #ffc107; position: relative; }
        .modal-header { background: #1a1a1a; color: white; padding: 20px; display: flex; justify-content: space-between; align-items: center; }
        .close-modal { color: #fff; font-size: 28px; font-weight: bold; cursor: pointer; transition: 0.3s; }
        .close-modal:hover { color: #ffc107; }
        .modal-body { padding: 25px; }
        
        .analisis-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-bottom: 20px; }
        .analisis-box { border: 1px solid #eee; border-radius: 8px; padding: 20px; background: #fdfdfd; }
        .progreso-vida { width: 100%; height: 15px; background: #e9ecef; border-radius: 10px; overflow: hidden; margin-top: 10px; }
        .progreso-barra { height: 100%; transition: 1s; }
        .diag-alerta { border-left: 5px solid #dc3545; background: #fff5f5; padding: 15px; border-radius: 4px; margin-top: 20px; }
        .diag-ok { border-left: 5px solid #28a745; background: #f4fff5; padding: 15px; border-radius: 4px; margin-top: 20px; }
        
        #m_tickets_content { max-height: 250px !important; overflow-y: auto; border: 1px solid #eee; border-radius: 4px; padding: 5px; }
        .tickets-table { width: 100%; margin-top: 0; border-collapse: collapse; }
        .tickets-table th { position: sticky; top: 0; background: #f8f9fa; padding: 10px 8px; font-size: 11px; border-bottom: 2px solid #dee2e6; }
        .tickets-table td { padding: 12px 8px; border-bottom: 1px solid #eee; font-size: 12px; color: #333; }
        
        .action-stack { display: flex; flex-direction: column; align-items: center; gap: 6px; justify-content: center; }
        .btn-stacked { width: 85px; text-align: center; padding: 6px 0; border-radius: 4px; font-size: 10px; font-weight: 800; cursor: pointer; text-decoration: none; border: 1px solid transparent; transition: 0.2s; text-transform: uppercase; display: block; }
        .btn-stacked.pedido { background: #ffc107; color: #000; border-color: #d39e00; display: none; }
        .btn-stacked.pedido:hover { background: #e0a800; }
        .btn-stacked.analisis { background: #1a1a1a; color: #ffc107; }
        .btn-stacked.analisis:hover { background: #000; color: #fff; }
        .btn-stacked.editar { background: #fff; color: #333; border-color: #ccc; }
        .btn-stacked.editar:hover { background: #eee; border-color: #000; }
        
        .btn-filtro { background: transparent; color: #000; border: 1px solid #ccc; padding: 10px 15px; border-radius: 25px; font-size: 12px; font-weight: bold; cursor: pointer; transition: 0.3s; white-space: nowrap; }
        .btn-filtro.activo { background: #ffc107; color: #000; border-color: #d39e00; }
        
        .copy-icon { cursor: pointer; color: #aaa; transition: 0.2s; margin-left: 5px; font-size: 13px; }
        .copy-icon:hover { color: #ffc107; }
        .copy-icon.copied { color: #28a745 !important; }
        .copy-msg { position: absolute; left: 100%; margin-left: 8px; background: #28a745; color: white; padding: 2px 6px; border-radius: 4px; font-size: 9px; font-weight: bold; opacity: 0; visibility: hidden; transition: 0.3s; white-space: nowrap; }
        .copy-msg.show { opacity: 1; visibility: visible; }
        
        .badge-tipo { color: white; padding: 4px 8px; border-radius: 4px; font-size: 10px; font-weight: bold; text-transform: uppercase; letter-spacing: 0.5px; }
        .badge-produccion { background: #17a2b8; } 
        .badge-respaldo { background: #6c757d; }
    
/* =========================================================
   REINICIO SIMPLE - PÁGINA PRINCIPAL IMPRESORAS
   Objetivo: que alguien nuevo entienda la pantalla rápido.
   ========================================================= */

.simple-topbar {
    align-items: center !important;
    gap: 16px !important;
}
.topbar-subtitle {
    display: block;
    margin-top: 3px;
    color: #666;
    font-size: 12px;
    font-weight: 600;
}
.topbar-actions-simple {
    display: flex;
    gap: 8px;
    align-items: center;
    justify-content: flex-end;
    flex-wrap: wrap;
}
.btn-top-simple {
    min-height: 36px;
    border: none;
    border-radius: 999px;
    padding: 0 13px;
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: .2px;
    cursor: pointer;
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    white-space: nowrap;
    box-shadow: 0 8px 18px rgba(0,0,0,.08);
    transition: transform .15s ease, filter .15s ease;
}
.btn-top-simple i { font-size: 11px; }
.btn-top-simple:hover { transform: translateY(-1px); filter: brightness(.96); }
.btn-top-simple,
.btn-top-simple.yellow,
.btn-top-simple.blue,
.btn-top-simple.green,
.btn-top-simple.orange {
    background: #111 !important;
    color: #ffc107 !important;
    border: 1px solid #ffc107 !important;
}
.btn-top-simple.orange {
    color: #ff9800 !important;
    border-color: #ff9800 !important;
}
.btn-top-simple.orange:hover {
    background: #ff9800 !important;
    color: #111 !important;
}

/* Modal de Cotización Premium */
#modalCotizacion {
    display: none;
    position: fixed;
    z-index: 5000;
    left: 0;
    top: 0;
    width: 100%;
    height: 100%;
    background-color: rgba(0,0,0,0.6);
    backdrop-filter: blur(4px);
}
.modal-cot-box {
    background: #fdfdfd;
    margin: 3% auto;
    padding: 0;
    border: none;
    width: 90%;
    max-width: 1050px;
    border-radius: 20px;
    box-shadow: 0 25px 60px rgba(0,0,0,0.25);
    overflow: hidden;
    display: flex;
    flex-direction: column;
    max-height: 88vh;
}
.modal-cot-head {
    background: #111;
    color: #fff;
    padding: 22px 30px;
    display: flex;
    justify-content: space-between;
    align-items: center;
}
.modal-cot-head h2 { margin:0; font-size: 20px; font-weight: 900; text-transform: uppercase; color: #ffc107; letter-spacing: 1px; }
.modal-cot-close { color: #fff; font-size: 28px; cursor: pointer; opacity: 0.7; transition: .2s; }
.modal-cot-close:hover { opacity: 1; transform: rotate(90deg); }

.modal-cot-body {
    padding: 30px;
    overflow-y: auto;
    display: grid;
    grid-template-columns: 1fr 400px;
    gap: 30px;
    background: #f9fafc;
}

.cot-selector-list {
    background: #fff;
    border-radius: 14px;
    border: 1px solid #eee;
    padding: 20px;
    max-height: 500px;
    overflow-y: auto;
}
.cot-selector-item {
    display: flex;
    align-items: center;
    gap: 15px;
    padding: 12px;
    border-bottom: 1px solid #f5f5f5;
    transition: .2s;
}
.cot-selector-item:hover { background: #fdfdfd; }
.cot-selector-item input[type="checkbox"] {
    width: 20px;
    height: 20px;
    cursor: pointer;
    accent-color: #111;
}
.cot-selector-info { flex: 1; }
.cot-selector-info b { display: block; font-size: 13px; color: #111; }
.cot-selector-info small { font-size: 11px; color: #888; }

.cot-summary-panel {
    background: #fff;
    border-radius: 14px;
    border: 2px solid #111;
    padding: 25px;
    box-shadow: 0 10px 25px rgba(0,0,0,0.05);
    display: flex;
    flex-direction: column;
}
.cot-summary-panel h3 { margin: 0 0 20px; font-size: 15px; font-weight: 900; text-transform: uppercase; border-bottom: 2px solid #ffc107; padding-bottom: 10px; }

/* Reutilizamos estilos de cotización pero ajustados */
.cot-mini-table { width: 100%; border-collapse: collapse; }
.cot-mini-table td { padding: 10px 0; border-bottom: 1px solid #eee; font-size: 13px; }
.cot-mini-table b { color: #111; }
.cot-mini-total {
    margin-top: auto;
    padding-top: 20px;
    border-top: 2px dashed #ddd;
    text-align: right;
}
.cot-mini-total span { display: block; font-size: 11px; font-weight: 800; color: #999; text-transform: uppercase; }
.cot-mini-total b { font-size: 26px; font-weight: 900; color: #111; }

.btn-top-simple:hover,
.btn-top-simple.green:hover {
    background: #ffc107 !important;
    color: #111 !important;
    filter: none;
}
.btn-filtro {
    background: #111 !important;
    color: #ffc107 !important;
    border: 1px solid #ffc107 !important;
    padding: 8px 14px !important;
}
.btn-filtro:hover,
.btn-filtro.activo {
    background: #ffc107 !important;
    color: #111 !important;
    border-color: #ffc107 !important;
}
#btnActualizarDatos {
    min-height: 36px;
    padding: 0 14px;
}
#status-carga {
    min-height: 36px;
    display: none;
    align-items: center;
}


/* Modo ventana: solo el formulario, ocupando todo el ancho de la ventana.
   La hoja general centra el contenido y fija el ancho de la columna, por eso
   van los !important. */
body.embed-impresora .main-content{margin:0 !important;padding:0 !important;height:auto !important;min-height:0 !important;overflow:visible !important}
body.embed-impresora .page-content{margin:0 !important;padding:12px 14px !important;width:auto !important;max-width:none !important;height:auto !important;overflow:visible !important}
body.embed-impresora .form-column{width:auto !important;max-width:none !important;flex:1 1 auto !important;padding:0 !important}
body.embed-impresora .box{width:auto !important;margin:0 !important;padding:14px !important;box-shadow:none !important;border-top:0 !important}
body.embed-impresora .form-group{width:auto !important}
body.embed-impresora .volver-sucursal-imp{display:none !important}
/* Los campos alcanzaban justo para la letra y el texto salía cortado. */
body.embed-impresora #formImpresora .form-control{width:100% !important;height:auto !important;min-height:38px;padding:9px 12px !important;font-size:13px !important}
/* Los botones se quedaban abajo del todo: se fijan al pie de la ventana. */
body.embed-impresora{overflow:auto !important}
/* Los tres botones en una sola fila: guardar · eliminar · cerrar. */
body.embed-impresora .form-crud-actions{position:sticky !important;bottom:0;z-index:5;display:grid !important;grid-template-columns:repeat(3,minmax(0,1fr)) !important;gap:7px !important;margin:0 !important;padding:10px 0 4px !important;background:#fff;border-top:1px solid #e5e7eb}
body.embed-impresora .form-crud-actions .btn-guardar{order:1}
/* El display lo maneja el JS: solo aparece cuando se está editando.
   La hoja general lo hace ocupar la fila completa, acá va en su columna. */
body.embed-impresora .form-crud-actions .btn-eliminar-form{order:2;grid-column:auto !important;align-items:center;justify-content:center;gap:6px}
body.embed-impresora .form-crud-actions .btn-limpiar{order:3}
body.embed-impresora .form-crud-actions .btn-guardar,
body.embed-impresora .form-crud-actions .btn-limpiar,
body.embed-impresora .form-crud-actions .btn-eliminar-form{height:45px !important;align-self:stretch;font-size:12px !important;padding:0 6px !important}

.page-content {
    display: block !important;
    padding: 22px !important;
}
.form-column,
.table-column {
    width: 100% !important;
    max-width: none !important;
}
.form-column .box {
    margin-bottom: 16px !important;
    padding: 18px !important;
    border-top: 5px solid #ffc107 !important;
}
.form-column .box-title {
    display: flex !important;
    align-items: center !important;
    justify-content: space-between !important;
    gap: 10px !important;
    margin-bottom: 14px !important;
    padding-bottom: 8px !important;
}
/* Botón para empezar una impresora nueva, al lado del título. */
.btn-nueva-impresora {
    flex: 0 0 auto;
    border: 0;
    border-radius: 7px;
    background: #ffc107;
    color: #111;
    padding: 7px 12px;
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: .3px;
    cursor: pointer;
    white-space: nowrap;
}
.btn-nueva-impresora:hover { background: #e0a800; }
#formImpresora {
    display: grid !important;
    grid-template-columns: 1.3fr .8fr .9fr .75fr auto !important;
    gap: 12px !important;
    align-items: end !important;
}
#formImpresora input[type="hidden"] { display: none !important; }
#formImpresora .form-group {
    margin-bottom: 0 !important;
}
#formImpresora > div[style*="display: flex"] {
    display: grid !important;
    grid-template-columns: 1fr 1fr !important;
    gap: 8px !important;
    min-width: 210px !important;
}
#formImpresora .btn-guardar,
#formImpresora .btn-limpiar {
    height: 43px !important;
    padding: 0 12px !important;
    width: 100% !important;
    margin: 0 !important;
    font-size: 12px !important;
}
.table-column {
    background: #fff !important;
    border: 2px solid #111 !important;
    border-top: 6px solid #111 !important;
    border-radius: 14px !important;
    padding: 18px !important;
    box-shadow: 0 6px 18px rgba(0,0,0,.08) !important;
}
.table-column::before {
    content: "Listado general de impresoras";
    display: block;
    font-size: 19px;
    font-weight: 900;
    text-transform: uppercase;
    margin-bottom: 6px;
    color: #111;
}
.table-column::after {
    content: "Usa los filtros para encontrar una impresora. El botón INFO abre el análisis completo.";
    display: block;
    margin-top: -2px;
    margin-bottom: 14px;
    color: #666;
    font-size: 12px;
    font-weight: 600;
}
.search-input {
    min-height: 42px !important;
}
#printerTable {
    border-spacing: 0 10px !important;
}
#printerTable th {
    padding: 8px 12px !important;
    color: #555 !important;
    border-bottom: 2px solid #111 !important;
}
#printerTable tbody td {
    padding: 13px 14px !important;
    border-top: 2px solid #111 !important;
    border-bottom: 2px solid #111 !important;
}
#printerTable tbody td:first-child {
    border-left: 2px solid #111 !important;
}
#printerTable tbody td:last-child {
    border-right: 2px solid #111 !important;
}
.action-stack {
    flex-direction: row !important;
    flex-wrap: wrap !important;
    gap: 6px !important;
}
.btn-stacked {
    width: auto !important;
    min-width: 68px !important;
    padding: 7px 10px !important;
    border-radius: 999px !important;
    font-size: 9.5px !important;
}
.btn-stacked.pedido {
    min-width: 92px !important;
}
#status-carga {
    display: none;
}
@media (max-width: 1150px) {
    #formImpresora {
        grid-template-columns: 1fr 1fr !important;
    }
}
@media (max-width: 760px) {
    #formImpresora {
        grid-template-columns: 1fr !important;
    }
    .topbar-actions-simple {
        width: 100%;
    }
    .btn-top-simple {
        flex: 1;
    }
}


/* =========================================================
   AJUSTE CRUD SIMPLE - NO PEGADO, MISMO DISEÑO
   Mantiene: formulario izquierda + listado derecha.
   Mejora: aire, márgenes, filas más angostas y pantalla entendible.
   ========================================================= */

body {
    background: #f3f5f8 !important;
}

.main-content {
    background: #f3f5f8 !important;
    min-height: 100vh !important;
}

.topbar {
    min-height: 74px !important;
    padding: 0 34px !important;
    background: #fff !important;
    border-bottom: 1px solid #e8e8e8 !important;
}

.page-content {
    display: grid !important;
    grid-template-columns: 360px minmax(0, 1fr) !important;
    gap: 24px !important;
    padding: 28px 34px 40px 34px !important;
    max-width: 1680px !important;
    margin: 0 auto !important;
    align-items: start !important;
}

/* Columna izquierda tipo CRUD */
.form-column {
    width: 100% !important;
    max-width: 360px !important;
    position: sticky !important;
    top: 92px !important;
}

.form-column .box {
    margin: 0 !important;
    padding: 24px !important;
    border-radius: 12px !important;
    border: 1px solid #e2e2e2 !important;
    border-top: 6px solid #111 !important;
    box-shadow: 0 8px 22px rgba(0,0,0,.06) !important;
}

.form-column .box-title {
    font-size: 16px !important;
    margin-bottom: 20px !important;
}

#formImpresora {
    display: block !important;
}

#formImpresora .form-group {
    margin-bottom: 18px !important;
}

#formImpresora .form-control {
    height: 44px !important;
    border-radius: 7px !important;
}

#formImpresora > div[style*="display: flex"] {
    display: grid !important;
    grid-template-columns: 1fr 130px !important;
    gap: 10px !important;
}

#formImpresora .btn-guardar,
#formImpresora .btn-limpiar {
    height: 45px !important;
    margin: 0 !important;
    width: 100% !important;
    border-radius: 7px !important;
}

/* Columna derecha */
.table-column {
    min-width: 0 !important;
    background: transparent !important;
    border: none !important;
    box-shadow: none !important;
    padding: 0 !important;
}

/* Barra de filtros más respirada */
.table-column > div:first-child {
    background: transparent !important;
    margin-bottom: 18px !important;
    gap: 12px !important;
}

.search-input,
#sucursalFilter {
    height: 42px !important;
    border-radius: 999px !important;
    border: 1px solid #d7d7d7 !important;
    background: #fff !important;
}

/* Estado procesando y botones */
#status-carga {
    height: 38px !important;
    padding: 0 16px !important;
    align-items: center !important;
}

/* Barra superior del listado: buscador a la izquierda y controles fijos a la derecha */
.printer-toolbar-fixed {
    display: grid !important;
    grid-template-columns: minmax(340px, 760px) auto !important;
    gap: 16px !important;
    margin-bottom: 20px !important;
    align-items: center !important;
    width: 100% !important;
}

.printer-toolbar-fixed .crud-filters-panel {
    width: 100% !important;
    min-width: 0 !important;
}

.printer-toolbar-fixed .filter-search {
    width: 100% !important;
    max-width: 760px !important;
}

.printer-actions-fixed {
    display: flex !important;
    justify-content: flex-end !important;
    align-items: center !important;
    gap: 10px !important;
    white-space: nowrap !important;
}

.refresh-status-slot {
    width: 188px !important;
    min-width: 188px !important;
    display: flex !important;
    justify-content: flex-end !important;
    align-items: center !important;
}

#btnActualizarDatos,
#status-carga {
    width: 188px !important;
    min-width: 188px !important;
    justify-content: center !important;
    margin: 0 !important;
}

#btnFiltroCritico {
    min-width: 130px !important;
    margin: 0 !important;
}

@media (max-width: 1100px) {
    .printer-toolbar-fixed {
        grid-template-columns: 1fr !important;
    }
    .printer-actions-fixed {
        justify-content: flex-start !important;
    }
}

.btn-filtro,
.btn-pdf {
    height: 38px !important;
    padding: 0 14px !important;
    border-radius: 999px !important;
}

/* Tabla como listado CRUD */
#printerTable {
    width: 100% !important;
    border-collapse: separate !important;
    border-spacing: 0 10px !important;
}

#printerTable thead th {
    padding: 8px 14px !important;
    font-size: 11px !important;
    color: #666 !important;
    border-bottom: 2px solid #111 !important;
    white-space: nowrap !important;
}

#printerTable tbody tr {
    box-shadow: none !important;
}

#printerTable tbody td {
    height: 72px !important;
    padding: 10px 14px !important;
    background: #fff !important;
    border-top: 2px solid #111 !important;
    border-bottom: 2px solid #111 !important;
    vertical-align: middle !important;
}

#printerTable tbody td:first-child {
    border-left: 2px solid #111 !important;
    border-top-left-radius: 10px !important;
    border-bottom-left-radius: 10px !important;
}

#printerTable tbody td:last-child {
    border-right: 2px solid #111 !important;
    border-top-right-radius: 10px !important;
    border-bottom-right-radius: 10px !important;
}

/* Hace las filas más angostas sin perder lectura */
#printerTable tbody td strong {
    font-size: 13px !important;
}

#printerTable tbody td small {
    font-size: 11px !important;
}

.badge-tipo,
.toner-badge {
    min-width: 76px !important;
    height: 26px !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    padding: 0 10px !important;
    border-radius: 5px !important;
}

/* Acciones tipo CRUD, pero ordenadas */
.action-stack {
    display: grid !important;
    grid-template-columns: 94px 74px !important;
    gap: 6px !important;
    justify-content: end !important;
    align-items: center !important;
}

.btn-stacked {
    width: 100% !important;
    min-width: 0 !important;
    height: 28px !important;
    padding: 0 8px !important;
    border-radius: 5px !important;
    font-size: 10px !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
}

.btn-stacked.pedido {
    grid-column: 1 / 2 !important;
}

.btn-stacked.analisis {
    grid-column: 1 / 2 !important;
}

.btn-stacked.editar {
    grid-column: 1 / 2 !important;
}

.action-stack a[style*="background:#dc3545"] {
    grid-column: 2 / 3 !important;
    grid-row: 1 / 4 !important;
    height: 96px !important;
}

/* Evita que el listado quede pegado al borde derecho */
.table-column {
    padding-right: 8px !important;
}

/* Responsive */
@media (max-width: 1180px) {
    .page-content {
        grid-template-columns: 1fr !important;
        padding: 22px !important;
    }

    .form-column {
        max-width: none !important;
        position: static !important;
    }

    #formImpresora {
        display: grid !important;
        grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
        gap: 12px !important;
    }

    #formImpresora > div[style*="display: flex"] {
        grid-column: 1 / -1 !important;
    }
}

@media (max-width: 760px) {
    .topbar {
        padding: 14px 18px !important;
        height: auto !important;
        flex-direction: column !important;
        align-items: flex-start !important;
    }

    .page-content {
        padding: 16px !important;
    }

    #formImpresora {
        display: block !important;
    }

    #printerTable {
        min-width: 850px !important;
    }

    .table-column {
        overflow-x: auto !important;
    }
}


/* =========================================================
   LISTADO CRUD CON DATOS RELEVANTES
   Agrega fecha compra, serie y vida útil sin volver pesada la página.
   ========================================================= */

#printerTable {
    table-layout: fixed !important;
}

#printerTable th:nth-child(1), #printerTable td:nth-child(1) { width: 21% !important; }
#printerTable th:nth-child(2), #printerTable td:nth-child(2) { width: 17% !important; }
#printerTable th:nth-child(3), #printerTable td:nth-child(3) { width: 12% !important; }
#printerTable th:nth-child(4), #printerTable td:nth-child(4) { width: 10% !important; }
#printerTable th:nth-child(5), #printerTable td:nth-child(5) { width: 10% !important; }
#printerTable th:nth-child(6), #printerTable td:nth-child(6) { width: 10% !important; }
#printerTable th:nth-child(7), #printerTable td:nth-child(7) { width: 20% !important; }

#printerTable tbody td {
    height: 78px !important;
}

.cell-printer,
.cell-ip-serie,
.cell-date {
    display: flex !important;
    flex-direction: column !important;
    gap: 4px !important;
    min-width: 0 !important;
}

.cell-printer strong,
.cell-ip-serie a,
.cell-date b {
    color: #111 !important;
    font-size: 13px !important;
    font-weight: 900 !important;
    line-height: 1.1 !important;
    white-space: nowrap !important;
    overflow: hidden !important;
    text-overflow: ellipsis !important;
}

.cell-ip-serie a {
    text-decoration: underline !important;
}

.cell-printer small,
.cell-ip-serie small,
.cell-date small,
.muted {
    color: #666 !important;
    font-size: 10.5px !important;
    font-weight: 600 !important;
    line-height: 1.1 !important;
}

.cell-printer .badge-tipo {
    margin-top: 2px !important;
    width: fit-content !important;
    min-width: 72px !important;
    height: 23px !important;
    font-size: 9px !important;
}

.vida-mini {
    width: 86px !important;
    margin: 0 auto !important;
}

.vida-mini b {
    display: block !important;
    font-size: 13px !important;
    margin-bottom: 5px !important;
}

.vida-bar {
    width: 100% !important;
    height: 6px !important;
    background: #e9ecef !important;
    border-radius: 999px !important;
    overflow: hidden !important;
}

.vida-bar span {
    display: block !important;
    height: 100% !important;
    border-radius: 999px !important;
}

/* Acciones más compactas con la nueva columna */
.action-stack {
    grid-template-columns: 88px 64px !important;
}

.action-stack a[style*="background:#dc3545"] {
    height: 92px !important;
}

@media (max-width: 1200px) {
    #printerTable {
        min-width: 1120px !important;
    }
}


/* =========================================================
   FIX SCROLL PRINCIPAL
   Permite bajar por el listado completo sin perder el diseño CRUD.
   ========================================================= */

html,
body {
    height: auto !important;
    min-height: 100% !important;
    overflow-y: auto !important;
    overflow-x: hidden !important;
}

body {
    padding-bottom: 90px !important; /* deja espacio sobre la barra de Windows */
}

.main-content {
    height: auto !important;
    min-height: 100vh !important;
    overflow: visible !important;
}

.page-content {
    height: auto !important;
    min-height: calc(100vh - 80px) !important;
    overflow: visible !important;
    padding-bottom: 120px !important;
}

.table-column {
    height: auto !important;
    max-height: none !important;
    overflow: visible !important;
    padding-bottom: 80px !important;
}

.table-column .table-responsive,
.table-responsive {
    height: auto !important;
    max-height: none !important;
    overflow-y: visible !important;
    overflow-x: auto !important;
    padding-bottom: 30px !important;
}

/* Mantiene el formulario visible, pero sin bloquear el scroll */
.form-column {
    align-self: start !important;
}

/* Si css/estilos.css tenía wrappers con alto fijo, los libero */
.content,
.container,
.wrapper,
.dashboard-content {
    height: auto !important;
    min-height: auto !important;
    overflow: visible !important;
}

/* Scroll lateral solo dentro del listado cuando la pantalla es chica */
@media (max-width: 1200px) {
    .table-column {
        overflow-x: auto !important;
        overflow-y: visible !important;
    }
}


/* =========================================================
   VIDA ÚTIL + ÚLTIMO CONTADOR SUBIDO AL SISTEMA
   La vida útil se calcula con ultimo_contador de la BD,
   no con la lectura web temporal.
   ========================================================= */

.vida-mini {
    width: 104px !important;
    margin: 0 auto !important;
    text-align: center !important;
}

.vida-mini b {
    display: block !important;
    font-size: 13px !important;
    line-height: 1 !important;
    margin-bottom: 3px !important;
}

.vida-mini small {
    display: block !important;
    font-size: 10px !important;
    line-height: 1.1 !important;
    color: #555 !important;
    font-weight: 800 !important;
    margin-bottom: 5px !important;
    white-space: nowrap !important;
}

.vida-bar {
    width: 94px !important;
    height: 6px !important;
    margin: 0 auto !important;
}


/* =========================================================
   PÁGINAS TIEMPO REAL CLICKEABLE
   - La columna se marca al pasar el mouse.
   - Click abre el mismo detalle que antes abría INFO.
   - Se oculta el botón INFO para dejar menos botones.
   ========================================================= */

#printerTable th.col-paginas-tiempo-real {
    line-height: 1.05 !important;
    cursor: default !important;
}

#printerTable th.col-paginas-tiempo-real small {
    display: block !important;
    font-size: 9px !important;
    color: #666 !important;
    font-weight: 900 !important;
    text-transform: uppercase !important;
    margin-top: 2px !important;
}

#printerTable td.td-paginas-tiempo-real {
    cursor: pointer !important;
    position: relative !important;
    transition: background .15s ease, box-shadow .15s ease, transform .15s ease !important;
}

#printerTable td.td-paginas-tiempo-real .contador-num {
    display: inline-block !important;
    font-size: 13px !important;
    font-weight: 900 !important;
    color: #111 !important;
}

#printerTable td.td-paginas-tiempo-real .click-hint {
    display: block !important;
    margin-top: 4px !important;
    font-size: 9px !important;
    font-weight: 900 !important;
    color: #999 !important;
    text-transform: uppercase !important;
    opacity: 0 !important;
    transform: translateY(-2px) !important;
    transition: .15s ease !important;
}

#printerTable td.td-paginas-tiempo-real:hover {
    background: #fff8df !important;
    box-shadow: inset 0 0 0 2px #ffc107 !important;
}

#printerTable td.td-paginas-tiempo-real:hover .contador-num {
    color: #000 !important;
    text-decoration: underline !important;
}

#printerTable td.td-paginas-tiempo-real:hover .click-hint {
    opacity: 1 !important;
    transform: translateY(0) !important;
    color: #111 !important;
}

/* Marca visual tipo columna al pasar por cualquier celda de páginas */
#printerTable tbody tr:hover td.td-paginas-tiempo-real {
    background: #fffdf2 !important;
}

/* Ocultar botón INFO si quedó en el HTML */
.action-stack .analisis,
.action-stack a[title*="Info"],
.action-stack a[title*="INFO"],
.action-stack button[title*="Info"],
.action-stack button[title*="INFO"] {
    display: none !important;
}

/* Como se elimina INFO, las acciones quedan más simples */
.action-stack {
    grid-template-columns: 96px 64px !important;
    gap: 6px !important;
}

.action-stack a[style*="background:#dc3545"] {
    grid-column: 2 / 3 !important;
    grid-row: 1 / 3 !important;
    height: 64px !important;
}


/* =========================================================
   COLUMNA PÁGINAS TIEMPO REAL: HOVER GRIS + CLICK A INFO
   ========================================================= */

#printerTable.hover-paginas-col th:nth-child(5),
#printerTable.hover-paginas-col td:nth-child(5) {
    background: #eef0f3 !important;
}

#printerTable.hover-paginas-col th:nth-child(5) {
    box-shadow: inset 0 -3px 0 #ffc107 !important;
}

#printerTable td.td-paginas-tiempo-real {
    cursor: pointer !important;
    background: transparent !important;
}

#printerTable td.td-paginas-tiempo-real:hover {
    background: #dfe3e8 !important;
    box-shadow: inset 0 0 0 2px #ffc107 !important;
}

#printerTable td.td-paginas-tiempo-real:hover .contador-num {
    text-decoration: underline !important;
    color: #111 !important;
}

#printerTable td.td-paginas-tiempo-real .click-hint {
    display: block !important;
    margin-top: 4px !important;
    font-size: 9px !important;
    font-weight: 900 !important;
    color: #555 !important;
    text-transform: uppercase !important;
    opacity: 0 !important;
}

#printerTable td.td-paginas-tiempo-real:hover .click-hint {
    opacity: 1 !important;
}


/* =========================================================
   CLICK EN TODA LA FILA PARA VER INFO
   ========================================================= */

#printerTable tbody tr.fila-impresora-click {
    cursor: pointer !important;
    transition: transform .12s ease, box-shadow .12s ease !important;
}

#printerTable tbody tr.fila-impresora-click:hover td {
    background: #eef0f3 !important;
}

#printerTable tbody tr.fila-impresora-click:hover td:first-child {
    box-shadow: inset 5px 0 0 #ffc107 !important;
}

#printerTable tbody tr.fila-impresora-click:hover .contador-num,
#printerTable tbody tr.fila-impresora-click:hover .cell-ip-serie a {
    text-decoration: underline !important;
}

#printerTable tbody tr.fila-impresora-click:hover .td-paginas-tiempo-real .click-hint {
    opacity: 1 !important;
    color: #111 !important;
}

/* La columna páginas sigue marcada suave, pero la acción es toda la fila */
#printerTable.hover-paginas-col th:nth-child(5),
#printerTable.hover-paginas-col td:nth-child(5) {
    background: #eef0f3 !important;
}

/* Que los botones sigan funcionando normal */
#printerTable tbody tr.fila-impresora-click .action-stack,
#printerTable tbody tr.fila-impresora-click .action-stack *,
#printerTable tbody tr.fila-impresora-click a,
#printerTable tbody tr.fila-impresora-click button,
#printerTable tbody tr.fila-impresora-click .copy-icon {
    cursor: pointer !important;
}


/* =========================================================
   FIX FINAL: SOLO SE MARCA LA FILA, NO LA COLUMNA PÁGINAS
   ========================================================= */

/* Anula el sombreado de columna que venía de la versión anterior */
#printerTable.hover-paginas-col th:nth-child(5),
#printerTable.hover-paginas-col td:nth-child(5),
#printerTable td.td-paginas-tiempo-real,
#printerTable td.td-paginas-tiempo-real:hover {
    background: #fff !important;
    box-shadow: none !important;
    border-color: inherit !important;
}

/* Quita el borde amarillo solo de páginas */
#printerTable td.td-paginas-tiempo-real:hover {
    outline: none !important;
}

/* Oculta el texto "ver detalle" dentro de páginas para que no parezca acción individual */
#printerTable td.td-paginas-tiempo-real .click-hint {
    display: none !important;
}

/* La acción visual ahora es la fila completa */
#printerTable tbody tr.fila-impresora-click:hover td {
    background: #eef0f3 !important;
}

#printerTable tbody tr.fila-impresora-click:hover td:first-child {
    box-shadow: inset 5px 0 0 #ffc107 !important;
}

/* El cursor de toda la fila indica que abre información */
#printerTable tbody tr.fila-impresora-click td {
    cursor: pointer !important;
}

/* Pero botones, links e iconos siguen con su acción propia */
#printerTable tbody tr.fila-impresora-click a,
#printerTable tbody tr.fila-impresora-click button,
#printerTable tbody tr.fila-impresora-click .copy-icon,
#printerTable tbody tr.fila-impresora-click .action-stack,
#printerTable tbody tr.fila-impresora-click .action-stack * {
    cursor: pointer !important;
}

/* Al pasar por fila se subraya IP y páginas como referencia, pero sin marcar columna */
#printerTable tbody tr.fila-impresora-click:hover .cell-ip-serie a,
#printerTable tbody tr.fila-impresora-click:hover .contador-num {
    text-decoration: underline !important;
}


/* =========================================================
   ELIMINAR SOLO DESDE FORMULARIO AL EDITAR
   ========================================================= */

.form-crud-actions {
    display: grid !important;
    grid-template-columns: 1fr 130px !important;
    gap: 10px !important;
    align-items: center !important;
}

.form-crud-actions .btn-guardar,
.form-crud-actions .btn-limpiar,
.form-crud-actions .btn-eliminar-form {
    width: 100% !important;
    height: 45px !important;
    margin: 0 !important;
    border-radius: 7px !important;
}

.btn-eliminar-form {
    grid-column: 1 / -1 !important;
    border: none !important;
    background: #dc3545 !important;
    color: #fff !important;
    font-weight: 900 !important;
    cursor: pointer !important;
    justify-content: center !important;
    align-items: center !important;
    gap: 8px !important;
    text-transform: uppercase !important;
    font-size: 13px !important;
}

.btn-eliminar-form:hover {
    background: #bd2130 !important;
}

.btn-mal-estado-toggle {
    width: 100% !important;
    min-height: 42px !important;
    margin: 2px 0 6px 0 !important;
    border-radius: 9px !important;
    border: 2px solid #dc3545 !important;
    background: #fff !important;
    color: #dc3545 !important;
    font-weight: 900 !important;
    cursor: pointer !important;
    text-transform: uppercase !important;
    font-size: 12px !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    gap: 8px !important;
}
.btn-mal-estado-toggle.activo {
    background: #dc3545 !important;
    color: #fff !important;
}
.mal-estado-help {
    display: block !important;
    margin: -2px 0 12px 0 !important;
    color: #666 !important;
    font-size: 11px !important;
    font-weight: 700 !important;
    line-height: 1.25 !important;
}
.badge-mal-estado {
    display: inline-flex !important;
    align-items: center !important;
    width: fit-content !important;
    margin-top: 2px !important;
    padding: 3px 8px !important;
    border-radius: 999px !important;
    background: #dc3545 !important;
    color: #fff !important;
    font-size: 9px !important;
    font-weight: 900 !important;
    text-transform: uppercase !important;
}

.form-column .box.modo-edicion {
    border-top-color: #ffc107 !important;
    box-shadow: 0 0 0 3px rgba(255,193,7,.18), 0 8px 22px rgba(0,0,0,.08) !important;
}

/* Como sacamos el basurero de la tabla, las acciones quedan compactas */
.action-stack {
    display: grid !important;
    grid-template-columns: 112px !important;
    gap: 6px !important;
    justify-content: end !important;
}

.action-stack .btn-stacked {
    width: 112px !important;
}

.action-stack a[style*="background:#dc3545"] {
    display: none !important;
}

/* Modal de confirmación al centro de la pantalla */
.modal-delete-center {
    display: none;
    position: fixed;
    inset: 0;
    z-index: 99999;
    background: rgba(0,0,0,.58);
    align-items: center;
    justify-content: center;
    padding: 22px;
}

.modal-delete-box {
    width: min(440px, 94vw);
    background: #fff;
    border-radius: 18px;
    border-top: 7px solid #dc3545;
    box-shadow: 0 18px 50px rgba(0,0,0,.35);
    padding: 28px;
    text-align: center;
    animation: deletePop .16s ease-out;
}

@keyframes deletePop {
    from { transform: scale(.96); opacity: 0; }
    to { transform: scale(1); opacity: 1; }
}

.modal-delete-icon {
    width: 58px;
    height: 58px;
    border-radius: 50%;
    margin: 0 auto 14px auto;
    background: #ffe4e8;
    color: #dc3545;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 26px;
}

.modal-delete-box h2 {
    margin: 0 0 8px 0;
    font-size: 22px;
    font-weight: 900;
    color: #111;
}

.modal-delete-box p {
    margin: 0 auto 16px auto;
    color: #555;
    font-size: 14px;
    line-height: 1.35;
    max-width: 340px;
}

.delete-selected-info {
    background: #f5f6f8;
    border: 1px solid #e2e2e2;
    border-radius: 12px;
    padding: 12px;
    font-weight: 900;
    color: #111;
    margin-bottom: 18px;
}

.modal-delete-actions {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 10px;
}

.btn-cancel-delete,
.btn-confirm-delete {
    height: 44px;
    border-radius: 9px;
    border: none;
    font-weight: 900;
    text-transform: uppercase;
    cursor: pointer;
    font-size: 12px;
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
}

.btn-cancel-delete {
    background: #111;
    color: #fff;
}

.btn-confirm-delete {
    background: #dc3545;
    color: #fff;
}

.btn-confirm-delete:hover {
    background: #bd2130;
}

@media (max-width: 760px) {
    .form-crud-actions {
        grid-template-columns: 1fr !important;
    }
    .modal-delete-actions {
        grid-template-columns: 1fr;
    }
}


/* =========================================================
   FILTROS CRUD: SUCURSAL + FECHA + VIDA ÚTIL
   Casa Matriz agrupa todas sus ubicaciones internas.
   ========================================================= */

.crud-filters-panel {
    display: grid !important;
    grid-template-columns: 190px minmax(250px, 1fr) 190px 210px !important;
    gap: 10px !important;
    align-items: center !important;
    width: 100% !important;
}

.crud-filters-panel .filter-select,
.crud-filters-panel .search-input {
    height: 42px !important;
    border-radius: 999px !important;
    border: 1px solid #d7d7d7 !important;
    background: #fff !important;
    padding: 0 14px !important;
    font-size: 12px !important;
    font-weight: 700 !important;
    color: #111 !important;
}

.crud-filters-panel .filter-search {
    position: relative !important;
    max-width: none !important;
}

.crud-filters-panel .filter-search i {
    position: absolute !important;
    left: 14px !important;
    top: 50% !important;
    transform: translateY(-50%) !important;
    color: #888 !important;
}

.crud-filters-panel .filter-search input {
    width: 100% !important;
    padding-left: 38px !important;
}

@media (max-width: 1350px) {
    .crud-filters-panel {
        grid-template-columns: 1fr 1.4fr 1fr 1fr !important;
    }
}

@media (max-width: 1050px) {
    .crud-filters-panel {
        grid-template-columns: 1fr 1fr !important;
    }
}

@media (max-width: 680px) {
    .crud-filters-panel {
        grid-template-columns: 1fr !important;
    }
}


/* =========================================================
   FILTROS DENTRO DE LAS COLUMNAS
   Fecha compra y Vida útil quedan igual que un filtro de columna.
   ========================================================= */

.crud-filters-panel {
    grid-template-columns: 190px minmax(260px, 1fr) !important;
    max-width: 680px !important;
}

.th-filter-col {
    padding-top: 7px !important;
    padding-bottom: 7px !important;
    vertical-align: middle !important;
}

.th-filter-col > div {
    font-size: 11px !important;
    font-weight: 900 !important;
    color: #555 !important;
    text-transform: uppercase !important;
    line-height: 1.05 !important;
    margin-bottom: 5px !important;
}

.column-filter {
    height: 28px !important;
    max-width: 150px !important;
    width: 100% !important;
    border: 1px solid #d8d8d8 !important;
    border-radius: 999px !important;
    background: #fff !important;
    color: #111 !important;
    font-size: 10.5px !important;
    font-weight: 800 !important;
    padding: 0 10px !important;
    cursor: pointer !important;
    outline: none !important;
}

.column-filter:hover,
.column-filter:focus {
    border-color: #ffc107 !important;
    box-shadow: 0 0 0 2px rgba(255,193,7,.18) !important;
}

#printerTable thead th {
    vertical-align: middle !important;
}

/* Evita que los filtros de columna agranden demasiado la tabla */
#printerTable thead th:nth-child(3),
#printerTable thead th:nth-child(6) {
    min-width: 135px !important;
}

@media (max-width: 1050px) {
    .crud-filters-panel {
        grid-template-columns: 1fr !important;
        max-width: none !important;
    }
}


/* =========================================================
   FIX VISUAL FILTROS EN COLUMNAS
   Evita que los selects se corten y se vean apretados.
   ========================================================= */

#printerTable thead th {
    height: 58px !important;
    padding: 8px 10px !important;
    vertical-align: middle !important;
    overflow: visible !important;
}

.th-filter-col {
    min-width: 145px !important;
    width: 145px !important;
    overflow: visible !important;
}

.th-filter-col > div {
    display: block !important;
    width: 100% !important;
    margin-bottom: 6px !important;
    text-align: center !important;
    font-size: 10.5px !important;
    line-height: 1.05 !important;
    white-space: normal !important;
}

.column-filter {
    display: block !important;
    width: 132px !important;
    max-width: 132px !important;
    height: 30px !important;
    margin: 0 auto !important;
    padding: 0 26px 0 10px !important;
    border-radius: 999px !important;
    border: 1px solid #d6d6d6 !important;
    background-color: #fff !important;
    color: #111 !important;
    font-size: 10px !important;
    font-weight: 900 !important;
    line-height: 30px !important;
    cursor: pointer !important;
    overflow: hidden !important;
    text-overflow: ellipsis !important;
    white-space: nowrap !important;
    box-sizing: border-box !important;
}

.column-filter option {
    font-size: 12px !important;
    font-weight: 700 !important;
}

/* Ajuste específico para que Fecha y Vida útil tengan espacio real */
#printerTable th:nth-child(3),
#printerTable td:nth-child(3) {
    width: 145px !important;
    min-width: 145px !important;
}

#printerTable th:nth-child(6),
#printerTable td:nth-child(6) {
    width: 145px !important;
    min-width: 145px !important;
}

/* Mantiene el encabezado alineado y no comprimido */
#printerTable th:nth-child(5) {
    min-width: 115px !important;
}

/* En pantallas chicas, permitimos scroll horizontal sin romper campos */
@media (max-width: 1200px) {
    #printerTable {
        min-width: 1120px !important;
    }
}


/* =========================================================
   FORMULARIO CRUD COMPLETO
   Agrega datos maestros sin volver pesada la pantalla.
   ========================================================= */

.form-column {
    max-width: 390px !important;
}

.form-column .box {
    padding: 20px !important;
}

#formImpresora {
    display: grid !important;
    grid-template-columns: 1fr 1fr !important;
    gap: 12px !important;
}

#formImpresora .form-group {
    margin-bottom: 0 !important;
}

#formImpresora .form-group:first-of-type,
#formImpresora .form-group:nth-of-type(2),
#formImpresora .form-crud-actions {
    grid-column: 1 / -1 !important;
}

#formImpresora label {
    font-size: 11px !important;
    margin-bottom: 6px !important;
}

#formImpresora .form-control {
    height: 40px !important;
    font-size: 13px !important;
}

.form-crud-actions {
    margin-top: 6px !important;
}

/* El formulario completo usa un poco más de ancho, sin aplastar el listado */
.page-content {
    grid-template-columns: 390px minmax(0, 1fr) !important;
}

@media (max-width: 1180px) {
    .page-content {
        grid-template-columns: 1fr !important;
    }
    .form-column {
        max-width: none !important;
    }
}

@media (max-width: 620px) {
    #formImpresora {
        grid-template-columns: 1fr !important;
    }
}


/* =========================================================
   PANEL LATERAL: IMPRESORAS CRÍTICAS BAJO EL CRUD
   Mismo ancho del CRUD, lectura rápida y sin ensuciar el listado.
   ========================================================= */
.critical-side-box {
    margin-top: 16px !important;
    border-top-color: #dc3545 !important;
}

.critical-side-head {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 10px;
    margin-bottom: 12px;
    border-bottom: 1px solid #eee;
    padding-bottom: 10px;
}

.critical-side-head h3 {
    margin: 0;
    font-size: 15px;
    font-weight: 900;
    text-transform: uppercase;
    color: #111;
}

.critical-side-head p {
    margin: 3px 0 0 0;
    font-size: 11px;
    color: #666;
    line-height: 1.25;
}

.critical-count-pill {
    min-width: 42px;
    height: 34px;
    border-radius: 999px;
    background: #111;
    color: #ffc107;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 13px;
    font-weight: 900;
    border: 1px solid #ffc107;
}

.critical-side-list {
    display: grid;
    gap: 8px;
    max-height: 430px;
    overflow-y: auto;
    padding-right: 4px;
}

.critical-mini-card {
    border: 1px solid #e8e8e8;
    border-left: 5px solid #dc3545;
    border-radius: 12px;
    background: #fff;
    padding: 10px;
}

.critical-mini-card.warning {
    border-left-color: #ffc107;
}

.critical-mini-top {
    display: grid;
    grid-template-columns: 28px minmax(0, 1fr);
    gap: 8px;
    align-items: center;
    margin-bottom: 8px;
}

.critical-rank {
    width: 26px;
    height: 26px;
    border-radius: 50%;
    background: #111;
    color: #ffc107;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 11px;
    font-weight: 900;
}

.critical-device b {
    display: block;
    font-size: 12.5px;
    line-height: 1.15;
    color: #111;
    font-weight: 900;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.critical-device span {
    display: block;
    font-size: 10px;
    color: #666;
    margin-top: 2px;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.critical-reason {
    background: #f8f9fa;
    border: 1px solid #eee;
    border-radius: 8px;
    padding: 7px 8px;
    color: #333;
    font-size: 10.5px;
    line-height: 1.25;
    margin-bottom: 8px;
}

.critical-tags {
    display: flex;
    flex-wrap: wrap;
    gap: 5px;
    margin-bottom: 8px;
}

.critical-tag {
    border-radius: 999px;
    padding: 4px 7px;
    font-size: 9px;
    font-weight: 900;
    background: #eef0f2;
    color: #111;
}

.critical-tag.red {
    background: #fdecef;
    color: #dc3545;
}

.critical-tag.yellow {
    background: #fff3cd;
    color: #8a6500;
}

.critical-tag.blue {
    background: #e6f8fb;
    color: #0d7180;
}

.critical-actions {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 6px;
}

.critical-actions .simple-btn {
    min-height: 30px !important;
    height: 30px !important;
    font-size: 9.5px !important;
    padding: 0 8px !important;
}

.critical-empty {
    border: 1px dashed #ccc;
    border-radius: 10px;
    padding: 14px;
    text-align: center;
    color: #666;
    font-size: 12px;
    background: #fafafa;
}


/* =========================================================
   LISTADO CON SCROLL INTERNO
   La pantalla llega aprox. hasta Temuco y el resto baja dentro de la caja.
   ========================================================= */
.printer-list-scroll {
    max-height: 720px !important;
    overflow-y: auto !important;
    overflow-x: hidden !important;
    padding-right: 8px !important;
    margin-top: 6px !important;
    scrollbar-gutter: stable !important;
}

.printer-list-scroll #printerTable {
    margin: 0 !important;
}

/* Encabezado fijo dentro de la caja de scroll */
.printer-list-scroll #printerTable thead th {
    position: sticky !important;
    top: 0 !important;
    z-index: 20 !important;
    background: #f3f5f8 !important;
}

/* Scroll visual igual al sistema */
.printer-list-scroll::-webkit-scrollbar {
    width: 10px !important;
}

.printer-list-scroll::-webkit-scrollbar-track {
    background: #f1f1f1 !important;
    border-radius: 999px !important;
}

.printer-list-scroll::-webkit-scrollbar-thumb {
    background: #9fa4aa !important;
    border-radius: 999px !important;
    border: 2px solid #f1f1f1 !important;
}

.printer-list-scroll::-webkit-scrollbar-thumb:hover {
    background: #6f757b !important;
}

/* Ajuste fino: filas compactas para que entren más sin agrandar toda la página */
.printer-list-scroll #printerTable tbody td {
    height: 70px !important;
    padding-top: 8px !important;
    padding-bottom: 8px !important;
}

@media (max-width: 1180px) {
    .printer-list-scroll {
        max-height: 620px !important;
        overflow-x: auto !important;
    }
}


/* =========================================================
   FIX ESPACIO BLANCO INFERIOR
   La página ya no baja eternamente: el scroll queda dentro del listado.
   ========================================================= */

html,
body {
    min-height: 100% !important;
    height: auto !important;
    overflow-x: hidden !important;
}

body {
    padding-bottom: 0 !important;
}

.main-content {
    min-height: auto !important;
    height: auto !important;
    overflow: visible !important;
}

.page-content {
    min-height: auto !important;
    height: auto !important;
    padding-bottom: 18px !important;
    margin-bottom: 0 !important;
    align-items: start !important;
}

/* La columna izquierda no debe generar alto extra */
.form-column {
    height: auto !important;
    min-height: 0 !important;
    align-self: start !important;
}

.form-column .box:last-child {
    margin-bottom: 0 !important;
}

/* La columna derecha queda como caja con scroll interno */
.table-column {
    height: auto !important;
    min-height: 0 !important;
    max-height: none !important;
    overflow: visible !important;
    padding-bottom: 12px !important;
    margin-bottom: 0 !important;
}

/* Caja real del listado: aquí vive el scroll */
.printer-list-scroll {
    height: 720px !important;
    max-height: 720px !important;
    overflow-y: auto !important;
    overflow-x: hidden !important;
    padding-right: 8px !important;
    margin-top: 6px !important;
    margin-bottom: 0 !important;
    scrollbar-gutter: stable !important;
}

/* Si la pantalla es más baja, se ajusta al alto visible */
@media (max-height: 850px) {
    .printer-list-scroll {
        height: 620px !important;
        max-height: 620px !important;
    }
}

@media (max-height: 760px) {
    .printer-list-scroll {
        height: 540px !important;
        max-height: 540px !important;
    }
}

/* Evita que reglas antiguas vuelvan a crear espacio de 100vh + padding */
.content,
.container,
.wrapper,
.dashboard-content {
    min-height: 0 !important;
    height: auto !important;
    padding-bottom: 0 !important;
    margin-bottom: 0 !important;
}

/* En pantallas chicas, se permite scroll horizontal sin agrandar el body */
@media (max-width: 1180px) {
    .printer-list-scroll {
        overflow-x: auto !important;
        height: 620px !important;
        max-height: 620px !important;
    }
}


/* =========================================================
   FIX FINAL: RECORTAR TODO EL BLANCO SOBRANTE ABAJO
   La página toma solo el alto del contenido visible.
   El listado y críticas mantienen scroll interno.
   ========================================================= */

html,
body {
    height: auto !important;
    min-height: 0 !important;
    overflow-x: hidden !important;
    overflow-y: auto !important;
}

body {
    padding-bottom: 0 !important;
    margin-bottom: 0 !important;
}

.main-content {
    height: auto !important;
    min-height: 0 !important;
    overflow: visible !important;
    padding-bottom: 0 !important;
    margin-bottom: 0 !important;
}

.page-content {
    height: auto !important;
    min-height: 0 !important;
    padding-bottom: 8px !important;
    margin-bottom: 0 !important;
    align-items: start !important;
}

/* Evita que alguna regla antigua fuerce alto grande */
.content,
.container,
.wrapper,
.dashboard-content,
.table-column,
.form-column {
    height: auto !important;
    min-height: 0 !important;
    max-height: none !important;
    padding-bottom: 0 !important;
    margin-bottom: 0 !important;
}

/* La caja de listado manda el alto, no la página completa */
.printer-list-scroll {
    height: 585px !important;
    max-height: 585px !important;
    overflow-y: auto !important;
    overflow-x: hidden !important;
    padding-right: 8px !important;
    margin-bottom: 0 !important;
}

/* Caja de críticas compacta, también con scroll propio */
.critical-side-list {
    max-height: 310px !important;
    overflow-y: auto !important;
}

/* La tarjeta izquierda no debe dejar aire extra */
.form-column .box,
.critical-side-box {
    margin-bottom: 12px !important;
}

.form-column .box:last-child {
    margin-bottom: 0 !important;
}

/* En pantallas más bajas, achica las cajas para que no deje blanco */
@media (max-height: 850px) {
    .printer-list-scroll {
        height: 520px !important;
        max-height: 520px !important;
    }

    .critical-side-list {
        max-height: 260px !important;
    }
}

@media (max-height: 760px) {
    .printer-list-scroll {
        height: 460px !important;
        max-height: 460px !important;
    }

    .critical-side-list {
        max-height: 220px !important;
    }
}

/* Si hay scroll horizontal, que no aumente el alto general */
@media (max-width: 1180px) {
    .printer-list-scroll {
        overflow-x: auto !important;
    }
}


/* =========================================================
   FIX DEFINITIVO: SIN SCROLL EN LA PÁGINA COMPLETA
   El blanco aparecía porque el body seguía scrolleando.
   Ahora la página queda fija al alto de la pantalla y solo
   scrollean las cajas internas: listado y críticas.
   ========================================================= */

html,
body {
    width: 100% !important;
    height: 100vh !important;
    min-height: 100vh !important;
    max-height: 100vh !important;
    overflow: hidden !important;
    margin: 0 !important;
    padding: 0 !important;
}

.main-content {
    height: 100vh !important;
    min-height: 100vh !important;
    max-height: 100vh !important;
    overflow: hidden !important;
    padding-bottom: 0 !important;
    margin-bottom: 0 !important;
}

/* La barra superior queda fija en su espacio normal */
.topbar {
    flex: 0 0 auto !important;
}

/* Área principal: ocupa solo lo visible, no genera blanco hacia abajo */
.page-content {
    height: calc(100vh - 78px) !important;
    min-height: 0 !important;
    max-height: calc(100vh - 78px) !important;
    overflow: hidden !important;
    padding-top: 24px !important;
    padding-bottom: 16px !important;
    margin-bottom: 0 !important;
    align-items: start !important;
}

/* Columna izquierda con su propio scroll si llegara a necesitarlo */
.form-column {
    height: calc(100vh - 118px) !important;
    max-height: calc(100vh - 118px) !important;
    overflow-y: auto !important;
    overflow-x: hidden !important;
    padding-right: 6px !important;
    align-self: start !important;
}

/* Columna derecha fija, el listado scrollea dentro */
.table-column {
    height: calc(100vh - 118px) !important;
    max-height: calc(100vh - 118px) !important;
    overflow: hidden !important;
    padding-bottom: 0 !important;
    margin-bottom: 0 !important;
}

/* Esta es la caja que debe scrollear, no la página completa */
.printer-list-scroll {
    height: calc(100vh - 285px) !important;
    max-height: calc(100vh - 285px) !important;
    min-height: 420px !important;
    overflow-y: auto !important;
    overflow-x: hidden !important;
    padding-right: 8px !important;
    margin-bottom: 0 !important;
}

/* Críticas: scroll interno compacto */
.critical-side-list {
    max-height: 300px !important;
    overflow-y: auto !important;
    overflow-x: hidden !important;
}

/* Evita que wrappers antiguos vuelvan a crear alto sobrante */
.content,
.container,
.wrapper,
.dashboard-content {
    height: auto !important;
    min-height: 0 !important;
    max-height: none !important;
    overflow: visible !important;
    padding-bottom: 0 !important;
    margin-bottom: 0 !important;
}

/* En pantallas bajas, se achica el listado para que no empuje nada */
@media (max-height: 850px) {
    .page-content {
        height: calc(100vh - 74px) !important;
        max-height: calc(100vh - 74px) !important;
    }

    .form-column,
    .table-column {
        height: calc(100vh - 108px) !important;
        max-height: calc(100vh - 108px) !important;
    }

    .printer-list-scroll {
        height: calc(100vh - 265px) !important;
        max-height: calc(100vh - 265px) !important;
        min-height: 360px !important;
    }

    .critical-side-list {
        max-height: 245px !important;
    }
}

@media (max-height: 760px) {
    .printer-list-scroll {
        height: calc(100vh - 245px) !important;
        max-height: calc(100vh - 245px) !important;
        min-height: 300px !important;
    }

    .critical-side-list {
        max-height: 205px !important;
    }
}

/* En pantallas angostas, permitimos scroll horizontal solo dentro del listado */
@media (max-width: 1180px) {
    .page-content {
        overflow-y: auto !important;
    }

    .printer-list-scroll {
        overflow-x: auto !important;
    }
}


/* =========================================================
   FIX: QUE SE VEAN LAS IMPRESORAS CRÍTICAS BAJO EL CRUD
   La página no deja blanco abajo, pero la columna izquierda
   sí puede bajar internamente para ver las críticas completas.
   ========================================================= */

/* La página completa queda fija, sin blanco sobrante */
html,
body {
    height: 100vh !important;
    max-height: 100vh !important;
    overflow: hidden !important;
}

/* El contenido no genera scroll global */
.main-content,
.page-content {
    overflow: hidden !important;
    min-height: 0 !important;
}

/* La columna izquierda ahora es la que scrollea */
.form-column {
    height: calc(100vh - 105px) !important;
    max-height: calc(100vh - 105px) !important;
    overflow-y: auto !important;
    overflow-x: hidden !important;
    padding-right: 8px !important;
    padding-bottom: 80px !important; /* espacio por barra inferior de Windows */
    box-sizing: border-box !important;
}

/* Scroll visible y cómodo en la columna izquierda */
.form-column::-webkit-scrollbar {
    width: 9px !important;
}

.form-column::-webkit-scrollbar-track {
    background: #f1f1f1 !important;
    border-radius: 999px !important;
}

.form-column::-webkit-scrollbar-thumb {
    background: #9fa4aa !important;
    border-radius: 999px !important;
    border: 2px solid #f1f1f1 !important;
}

.form-column::-webkit-scrollbar-thumb:hover {
    background: #6f757b !important;
}

/* El formulario queda un poco más compacto para que aparezcan más críticas */
.form-column .box {
    padding: 18px !important;
    margin-bottom: 14px !important;
}

#formImpresora {
    gap: 10px !important;
}

#formImpresora .form-control {
    height: 38px !important;
}

#formImpresora label {
    margin-bottom: 5px !important;
}

/* La caja de críticas tiene su propio listado con scroll interno */
.critical-side-box {
    margin-top: 14px !important;
    margin-bottom: 20px !important;
}

.critical-side-list {
    max-height: 360px !important;
    overflow-y: auto !important;
    overflow-x: hidden !important;
    padding-right: 6px !important;
}

/* En pantallas bajas, reduce un poco el formulario y mantiene críticas visibles */
@media (max-height: 850px) {
    .form-column {
        height: calc(100vh - 92px) !important;
        max-height: calc(100vh - 92px) !important;
        padding-bottom: 95px !important;
    }

    .form-column .box {
        padding: 16px !important;
    }

    #formImpresora .form-control {
        height: 36px !important;
    }

    .critical-side-list {
        max-height: 320px !important;
    }
}

@media (max-height: 760px) {
    .form-column {
        height: calc(100vh - 85px) !important;
        max-height: calc(100vh - 85px) !important;
        padding-bottom: 105px !important;
    }

    .critical-side-list {
        max-height: 280px !important;
    }
}


/* =========================================================
   BOTÓN PDF EN IMPRESORAS CRÍTICAS
   ========================================================= */
.critical-head-actions {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-shrink: 0;
}

.btn-critical-pdf {
    height: 34px;
    border: none;
    border-radius: 999px;
    background: #dc3545;
    color: #fff;
    font-weight: 900;
    font-size: 11px;
    padding: 0 12px;
    cursor: pointer;
    text-transform: uppercase;
    display: inline-flex;
    align-items: center;
    gap: 6px;
    box-shadow: 0 3px 8px rgba(220,53,69,.18);
}

.btn-critical-pdf:hover {
    background: #bd2130;
}


/* =========================================================
   CONFIRMACIÓN ANTES DE GUARDAR
   ========================================================= */
.modal-save-center {
    display: none;
    position: fixed;
    inset: 0;
    z-index: 99998;
    background: rgba(0,0,0,.58);
    align-items: center;
    justify-content: center;
    padding: 22px;
}

.modal-save-box {
    width: min(460px, 94vw);
    background: #fff;
    border-radius: 18px;
    border-top: 7px solid #ffc107;
    box-shadow: 0 18px 50px rgba(0,0,0,.35);
    padding: 28px;
    text-align: center;
    animation: savePop .16s ease-out;
}

@keyframes savePop {
    from { transform: scale(.96); opacity: 0; }
    to { transform: scale(1); opacity: 1; }
}

.modal-save-icon {
    width: 58px;
    height: 58px;
    border-radius: 50%;
    margin: 0 auto 14px auto;
    background: #fff3cd;
    color: #111;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 25px;
}

.modal-save-box h2 {
    margin: 0 0 8px 0;
    font-size: 22px;
    font-weight: 900;
    color: #111;
}

.modal-save-box p {
    margin: 0 auto 16px auto;
    color: #555;
    font-size: 14px;
    line-height: 1.35;
    max-width: 360px;
}

.save-selected-info {
    background: #f5f6f8;
    border: 1px solid #e2e2e2;
    border-radius: 12px;
    padding: 12px;
    font-weight: 900;
    color: #111;
    margin-bottom: 18px;
    line-height: 1.3;
}

.modal-save-actions {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 10px;
}

.btn-cancel-save,
.btn-confirm-save {
    height: 44px;
    border-radius: 9px;
    border: none;
    font-weight: 900;
    text-transform: uppercase;
    cursor: pointer;
    font-size: 12px;
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
}

.btn-cancel-save {
    background: #111;
    color: #fff;
}

.btn-confirm-save {
    background: #ffc107;
    color: #111;
}

.btn-confirm-save:hover {
    background: #e0a800;
}


/* =========================================================
   COPIAR PÁGINAS TIEMPO REAL
   Botón chico igual al copiar HH, pensado para pedir tóner.
   ========================================================= */
.contador-copy-wrap {
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    gap: 6px !important;
}

.copy-contador-btn {
    border: none !important;
    background: transparent !important;
    color: #aeb4bb !important;
    cursor: pointer !important;
    font-size: 13px !important;
    padding: 3px !important;
    line-height: 1 !important;
    border-radius: 5px !important;
}

.copy-contador-btn:hover {
    color: #111 !important;
    background: #eef0f3 !important;
}

.copy-contador-btn.copiado {
    color: #28a745 !important;
    background: #e8f7ee !important;
}

.td-paginas-tiempo-real .contador-num {
    text-decoration: underline;
    text-underline-offset: 2px;
}


/* =========================================================
   COPIAR CONTADOR IGUAL AL COPIAR HH
   ========================================================= */
.contador-copy-wrap {
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    gap: 4px !important;
}

.copy-contador-icon {
    margin-left: 4px !important;
    color: #aaa !important;
    font-size: 13px !important;
    cursor: pointer !important;
    transition: 0.2s !important;
}

.copy-contador-icon:hover {
    color: #ffc107 !important;
}

.copy-contador-icon.copied {
    color: #28a745 !important;
}

/* Anula el diseño anterior tipo botón, para que no se vea distinto */
.copy-contador-btn {
    display: none !important;
}


/* =========================================================
   FIX FINAL PEDIR TÓNER
   El botón solo aparece cuando el tóner leído es 50% o menor.
   Gana contra cualquier display:flex anterior.
   ========================================================= */
.btn-pedido-lista.toner-hidden {
    display: none !important;
    visibility: hidden !important;
    pointer-events: none !important;
}


/* =========================================================
   FILTRO SUCURSAL EN COLUMNA + BUSCADOR MÁS LARGO
   Sucursal queda igual que Fecha compra y Vida útil.
   ========================================================= */

/* Arriba queda solo el buscador, por eso puede crecer más */
.crud-filters-panel {
    grid-template-columns: minmax(520px, 1fr) !important;
    max-width: 760px !important;
    width: min(760px, 100%) !important;
}

.crud-filters-panel .filter-search {
    width: 100% !important;
    max-width: none !important;
}

.crud-filters-panel .filter-search input {
    width: 100% !important;
}

/* Sucursal ahora vive en la primera columna */
.th-sucursal-filter {
    min-width: 165px !important;
    width: 165px !important;
}

.th-sucursal-filter .column-filter {
    width: 145px !important;
    max-width: 145px !important;
}

/* Los 3 filtros de columna quedan del mismo estilo */
#printerTable thead th.th-filter-col {
    text-align: center !important;
}

#printerTable thead th.th-filter-col > div {
    text-align: center !important;
    margin-bottom: 6px !important;
}

/* Evita que el encabezado se vea apretado */
#printerTable th:nth-child(1),
#printerTable td:nth-child(1) {
    width: 190px !important;
    min-width: 190px !important;
}

/* Reajuste: antes Fecha era la columna 3 y Vida la 6; ahora Sucursal también tiene filtro */
#printerTable th:nth-child(3),
#printerTable td:nth-child(3),
#printerTable th:nth-child(6),
#printerTable td:nth-child(6) {
    min-width: 145px !important;
}

/* En pantallas medianas, el buscador no se rompe */
@media (max-width: 1250px) {
    .crud-filters-panel {
        grid-template-columns: minmax(360px, 1fr) !important;
        max-width: 620px !important;
    }
}

@media (max-width: 780px) {
    .crud-filters-panel {
        grid-template-columns: 1fr !important;
        max-width: none !important;
        width: 100% !important;
    }
}


/* =========================================================
   CASA MATRIZ: NOMBRES MÁS LEGIBLES EN EL LISTADO
   En vez de cortar "Casa Matriz - Recepción...", muestra:
   Casa Matriz
   Recepción Gerencia
   ========================================================= */

.cell-printer .site-label {
    display: inline-flex !important;
    width: fit-content !important;
    max-width: 100% !important;
    padding: 2px 7px !important;
    border-radius: 999px !important;
    background: #f2f4f6 !important;
    color: #555 !important;
    font-size: 9px !important;
    font-weight: 900 !important;
    text-transform: uppercase !important;
    letter-spacing: .2px !important;
    line-height: 1.15 !important;
}

.cell-printer strong.location-main {
    white-space: normal !important;
    overflow: visible !important;
    text-overflow: clip !important;
    display: -webkit-box !important;
    -webkit-line-clamp: 2 !important;
    -webkit-box-orient: vertical !important;
    line-height: 1.12 !important;
    max-height: 32px !important;
}

/* Da un poco más de aire a la primera columna sin tocar el resto del diseño */
#printerTable th:nth-child(1),
#printerTable td:nth-child(1) {
    width: 205px !important;
    min-width: 205px !important;
}

/* Cuando la ubicación es larga, la fila puede crecer un poquito sin desordenar */
#printerTable tbody td {
    height: 82px !important;
}



/* =========================================================
   MAPA CASA MATRIZ EN CRUD IMPRESORAS
   Solo aparece cuando la sucursal inicia con Casa Matriz.
   ========================================================= */
.mapa-casa-group {
    grid-column: 1 / -1 !important;
    display: none !important;
    margin-top: 2px !important;
}

.mapa-casa-group.show {
    display: block !important;
}

/* El botón del mapa dentro del panel lateral. Va en el amarillo del sistema
   y con los 40px de alto de los campos, para que calce al lado de la fecha
   de compra. Sin !important: eso hacía falta en el formulario viejo, acá no. */
.btn-mapa-panel {
    width: 100%;
    /* Los 40px de los campos del panel, para que quede a la misma altura que
       la fecha de compra que tiene al lado. */
    height: 40px;
    border: 0;
    border-radius: 8px;
    background: #ffc107;
    color: #111;
    font-family: inherit;
    font-size: 11.5px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: .3px;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
}
.btn-mapa-panel:hover { background: #e0a800; }

.btn-mapa-casa {
    width: 100% !important;
    height: 40px !important;
    border: none !important;
    border-radius: 8px !important;
    background: #17a2b8 !important;
    color: #fff !important;
    font-weight: 900 !important;
    font-size: 12px !important;
    cursor: pointer !important;
    text-transform: uppercase !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    gap: 8px !important;
}

.btn-mapa-casa:hover {
    background: #138496 !important;
}

.mapa-casa-help {
    display: block !important;
    margin-top: 5px !important;
    color: #666 !important;
    font-size: 10.5px !important;
    font-weight: 700 !important;
    line-height: 1.2 !important;
}

.modal-mapa-casa {
    display: none;
    position: fixed;
    inset: 0;
    z-index: 999999;
    background: rgba(0,0,0,.72);
    align-items: center;
    justify-content: center;
    padding: 20px;
}

.modal-mapa-casa.show {
    display: flex;
}

.modal-mapa-caja {
    width: min(1180px, 96vw);
    max-height: 92vh;
    background: #fff;
    border-radius: 16px;
    border-top: 7px solid #ffc107;
    box-shadow: 0 18px 55px rgba(0,0,0,.42);
    overflow: hidden;
    display: flex;
    flex-direction: column;
}

.modal-mapa-head {
    background: #111;
    color: #fff;
    padding: 16px 20px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
}

.modal-mapa-head h2 {
    margin: 0;
    font-size: 17px;
    font-weight: 900;
    text-transform: uppercase;
}

.modal-mapa-head span {
    display: block;
    margin-top: 3px;
    color: #cfd3d7;
    font-size: 12px;
    font-weight: 700;
}

.btn-cerrar-mapa {
    width: 38px;
    height: 38px;
    border: none;
    border-radius: 50%;
    background: #ffc107;
    color: #111;
    font-size: 22px;
    font-weight: 900;
    cursor: pointer;
    line-height: 1;
}

.btn-cerrar-mapa:hover {
    background: #e0a800;
}

.modal-mapa-body {
    padding: 14px;
    overflow: auto;
    background: #f3f5f8;
}

.modal-mapa-body img {
    display: block;
    width: 100%;
    height: auto;
    background: #fff;
    border-radius: 10px;
    border: 1px solid #ddd;
}



/* =========================================================
   INFORME DETALLADO DE IMPRESORAS POR SUCURSAL
   Botón + modal + salida imprimible similar al reporte enviado.
   ========================================================= */
.btn-informe-sucursal {
    background: #111 !important;
    color: #ffc107 !important;
    border: 1px solid #ffc107 !important;
}

.btn-listado-pdf {
    background: #111 !important;
    color: #ffc107 !important;
    border: 1px solid #ffc107 !important;
    min-width: 145px !important;
}
.btn-listado-pdf:hover {
    background: #ffc107 !important;
    color: #111 !important;
}


.modal-informe-center {
    display: none;
    position: fixed;
    inset: 0;
    z-index: 999999;
    background: rgba(0,0,0,.58);
    align-items: center;
    justify-content: center;
    padding: 22px;
}

.modal-informe-box {
    width: min(520px, 94vw);
    background: #fff;
    border-radius: 18px;
    border-top: 7px solid #ffc107;
    box-shadow: 0 18px 50px rgba(0,0,0,.35);
    padding: 26px;
}

.modal-informe-head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 12px;
    border-bottom: 1px solid #eee;
    padding-bottom: 14px;
    margin-bottom: 18px;
}

.modal-informe-head h2 {
    margin: 0;
    font-size: 20px;
    font-weight: 900;
    color: #111;
    text-transform: uppercase;
}

.modal-informe-head p {
    margin: 4px 0 0 0;
    color: #666;
    font-size: 12px;
    line-height: 1.35;
    font-weight: 700;
}

.btn-cerrar-informe {
    width: 34px;
    height: 34px;
    border: none;
    border-radius: 50%;
    background: #111;
    color: #ffc107;
    font-size: 20px;
    font-weight: 900;
    cursor: pointer;
}

.informe-form-row { margin-bottom: 16px; }
.informe-form-row label {
    display: block;
    font-size: 12px;
    font-weight: 900;
    text-transform: uppercase;
    color: #444;
    margin-bottom: 7px;
}
.informe-select,
.informe-input {
    width: 100%;
    height: 44px;
    border: 1px solid #d8d8d8;
    border-radius: 10px;
    padding: 0 13px;
    font-weight: 800;
    color: #111;
    background: #fff;
    outline: none;
}
.informe-hint {
    background: #fff8df;
    border: 1px solid #ffe08a;
    border-radius: 12px;
    padding: 11px 12px;
    font-size: 12px;
    color: #5d4700;
    font-weight: 700;
    line-height: 1.35;
    margin-bottom: 16px;
}
.informe-actions {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 10px;
}
.btn-informe-cancel,
.btn-informe-generar {
    height: 44px;
    border-radius: 9px;
    border: none;
    font-weight: 900;
    text-transform: uppercase;
    cursor: pointer;
    font-size: 12px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
}
.btn-informe-cancel { background: #111; color: #fff; }
.btn-informe-generar { background: #ffc107; color: #111; }
.btn-informe-generar:hover { background: #e0a800; }



/* =========================================================
   COTIZACIÓN PROYECTADA DE RENOVACIÓN
   Agrupa impresoras críticas por tipo de uso y modelo actual.
   ========================================================= */
.cotizacion-renovacion-box {
    background: #fff !important;
    border: 1px solid #e1e1e1 !important;
    border-left: 5px solid #ffc107 !important;
    border-radius: 12px !important;
    padding: 14px !important;
    margin: 0 0 16px 0 !important;
    box-shadow: 0 6px 16px rgba(0,0,0,.05) !important;
}
.cotizacion-renovacion-head {
    display: flex !important;
    justify-content: space-between !important;
    gap: 12px !important;
    align-items: flex-start !important;
    margin-bottom: 10px !important;
}
.cotizacion-renovacion-head h3 {
    margin: 0 !important;
    font-size: 15px !important;
    font-weight: 900 !important;
    text-transform: uppercase !important;
    color: #111 !important;
}
.cotizacion-renovacion-head p {
    margin: 3px 0 0 0 !important;
    color: #666 !important;
    font-size: 11px !important;
    font-weight: 600 !important;
    line-height: 1.25 !important;
}
.cotizacion-total-global {
    min-width: 170px !important;
    text-align: right !important;
    font-size: 12px !important;
    color: #555 !important;
    font-weight: 800 !important;
}
.cotizacion-total-global b {
    display: block !important;
    font-size: 18px !important;
    color: #111 !important;
    line-height: 1.1 !important;
}
.tabla-cotizacion-renovacion {
    width: 100% !important;
    border-collapse: collapse !important;
    margin: 0 !important;
}
.tabla-cotizacion-renovacion th {
    background: #111 !important;
    color: #fff !important;
    font-size: 10px !important;
    padding: 8px 7px !important;
    text-transform: uppercase !important;
    border: 1px solid #111 !important;
}
.tabla-cotizacion-renovacion td {
    border: 1px solid #e2e2e2 !important;
    padding: 7px !important;
    font-size: 11px !important;
    background: #fff !important;
    vertical-align: middle !important;
}
.tabla-cotizacion-renovacion td b { font-size: 12px !important; }
.tabla-cotizacion-renovacion .td-center { text-align: center !important; font-weight: 900 !important; }
.tabla-cotizacion-renovacion .td-right { text-align: right !important; font-weight: 900 !important; }
.cotizacion-input {
    width: 100% !important;
    height: 34px !important;
    border: 1px solid #d6d6d6 !important;
    border-radius: 7px !important;
    padding: 0 9px !important;
    font-size: 11px !important;
    font-weight: 800 !important;
    outline: none !important;
}
.cotizacion-input:focus {
    border-color: #ffc107 !important;
    box-shadow: 0 0 0 2px rgba(255,193,7,.18) !important;
}
.cotizacion-vacio {
    padding: 12px !important;
    border: 1px dashed #ccc !important;
    border-radius: 10px !important;
    color: #666 !important;
    font-size: 12px !important;
    font-weight: 800 !important;
    text-align: center !important;
    background: #fafafa !important;
}
@media (max-width: 900px) {
    .cotizacion-renovacion-head { flex-direction: column !important; }
    .cotizacion-total-global { text-align: left !important; }
    .tabla-cotizacion-renovacion { min-width: 780px !important; }
    .cotizacion-renovacion-box { overflow-x: auto !important; }
}



/* Cotización debajo del maestro izquierdo */
.form-column .cotizacion-renovacion-box {
    margin: 0 0 16px 0 !important;
    padding: 16px !important;
    border-radius: 12px !important;
    border-left: 5px solid #ffc107 !important;
    background: #fff !important;
    box-shadow: 0 8px 22px rgba(0,0,0,.06) !important;
    max-width: 360px !important;
    overflow-x: auto !important;
}
.form-column .cotizacion-renovacion-head {
    display: block !important;
}
.form-column .cotizacion-renovacion-head h3 {
    font-size: 14px !important;
    line-height: 1.15 !important;
    margin-bottom: 6px !important;
}
.form-column .cotizacion-renovacion-head p {
    font-size: 11px !important;
    line-height: 1.25 !important;
    margin-bottom: 10px !important;
}
.form-column .cotizacion-total-global {
    margin: 8px 0 12px 0 !important;
    text-align: left !important;
    background: #f7f7f7 !important;
    border-radius: 10px !important;
    padding: 8px 10px !important;
}
.form-column .tabla-cotizacion-renovacion {
    min-width: 720px !important;
}

.form-column .cotizacion-total-abajo {
    margin: 10px 0 0 0 !important;
    border-top: 2px solid #111 !important;
    border-radius: 0 0 10px 10px !important;
}


/* =========================================================
   COTIZACIÓN EN MODAL - NO REEMPLAZA MENÚ DE PDF
   El botón vive bajo Agregar/editar impresora y la pantalla
   se abre por encima, sin tocar Descargar informes PDF.
   ========================================================= */
.btn-abrir-cotizacion-crud {
    grid-column: 1 / -1 !important;
    width: 100% !important;
    height: 43px !important;
    margin-top: 10px !important;
    border-radius: 9px !important;
    border: 1px solid #ffc107 !important;
    background: #111 !important;
    color: #ffc107 !important;
    font-size: 12px !important;
    font-weight: 900 !important;
    text-transform: uppercase !important;
    cursor: pointer !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    gap: 8px !important;
}
.btn-abrir-cotizacion-crud:hover {
    background: #ffc107 !important;
    color: #111 !important;
}
#modalCotizacion {
    display: none;
    position: fixed;
    inset: 0;
    z-index: 999999;
    background: rgba(0,0,0,.62);
    align-items: center;
    justify-content: center;
    padding: 22px;
    backdrop-filter: blur(3px);
}
#modalCotizacion.show {
    display: flex !important;
}
.modal-cot-box {
    width: min(1180px, 96vw) !important;
    max-height: 92vh !important;
    margin: 0 !important;
    background: #fff !important;
    border-radius: 18px !important;
    border-top: 7px solid #ffc107 !important;
    box-shadow: 0 22px 65px rgba(0,0,0,.36) !important;
    overflow: hidden !important;
    display: flex !important;
    flex-direction: column !important;
}
.modal-cot-head {
    background: #111 !important;
    color: #fff !important;
    padding: 18px 22px !important;
    display: flex !important;
    align-items: center !important;
    justify-content: space-between !important;
    gap: 12px !important;
}
.modal-cot-head h2 {
    margin: 0 !important;
    color: #ffc107 !important;
    font-size: 19px !important;
    font-weight: 900 !important;
    text-transform: uppercase !important;
}
.modal-cot-head p {
    margin: 3px 0 0 0 !important;
    color: #d7d7d7 !important;
    font-size: 12px !important;
    font-weight: 700 !important;
    line-height: 1.25 !important;
}
.modal-cot-close {
    width: 38px !important;
    height: 38px !important;
    border-radius: 50% !important;
    background: #ffc107 !important;
    color: #111 !important;
    border: none !important;
    font-size: 24px !important;
    font-weight: 900 !important;
    cursor: pointer !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    opacity: 1 !important;
}
.modal-cot-body {
    display: block !important;
    padding: 22px !important;
    overflow: auto !important;
    background: #f3f5f8 !important;
}
.modal-cot-toolbar {
    display: flex !important;
    justify-content: space-between !important;
    align-items: center !important;
    gap: 12px !important;
    margin-top: 14px !important;
    padding-top: 14px !important;
    border-top: 1px solid #ddd !important;
}
.modal-cot-total {
    background: #fff !important;
    border: 1px solid #ddd !important;
    border-left: 5px solid #ffc107 !important;
    border-radius: 12px !important;
    padding: 10px 14px !important;
    font-size: 12px !important;
    font-weight: 900 !important;
    color: #555 !important;
}
.modal-cot-total b {
    display: block !important;
    color: #111 !important;
    font-size: 22px !important;
    line-height: 1.1 !important;
}
.modal-cot-actions {
    display: flex !important;
    gap: 8px !important;
    flex-wrap: wrap !important;
    justify-content: flex-end !important;
}
.btn-cot-cerrar,
.btn-cot-guardar,
.btn-cot-pdf {
    height: 42px !important;
    border-radius: 999px !important;
    border: none !important;
    padding: 0 16px !important;
    font-size: 11px !important;
    font-weight: 900 !important;
    text-transform: uppercase !important;
    cursor: pointer !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    gap: 7px !important;
}
.btn-cot-cerrar { background: #111 !important; color: #fff !important; }
.btn-cot-guardar { background: #ffc107 !important; color: #111 !important; }
.btn-cot-pdf { background: #dc3545 !important; color: #fff !important; }
#cotizacionRenovacionContenido {
    background: #fff !important;
    border-radius: 14px !important;
    border: 1px solid #e1e1e1 !important;
    padding: 14px !important;
    overflow-x: auto !important;
}
#cotizacionRenovacionContenido .tabla-cotizacion-renovacion {
    min-width: 1240px !important;
}
@media (max-width: 760px) {
    .modal-cot-toolbar { align-items: stretch !important; flex-direction: column !important; }
    .modal-cot-actions { justify-content: stretch !important; }
    .btn-cot-cerrar, .btn-cot-guardar, .btn-cot-pdf { flex: 1 !important; }
}



/* =========================================================
   FIX SCROLL FLUIDO MODAL COTIZACIÓN
   Mantiene la pantalla por encima, pero el scroll vive solo en la tabla.
   ========================================================= */
#modalCotizacion {
    backdrop-filter: none !important;
    -webkit-backdrop-filter: none !important;
    overflow: hidden !important;
}
#modalCotizacion.show {
    display: flex !important;
}
#modalCotizacion .modal-cot-box {
    width: min(1160px, 94vw) !important;
    height: min(820px, 90vh) !important;
    max-height: 90vh !important;
    overflow: hidden !important;
    display: flex !important;
    flex-direction: column !important;
    transform: translateZ(0) !important;
}
#modalCotizacion .modal-cot-head {
    flex: 0 0 auto !important;
    min-height: 82px !important;
}
#modalCotizacion .modal-cot-body {
    flex: 1 1 auto !important;
    min-height: 0 !important;
    overflow: hidden !important;
    padding: 18px 22px !important;
    display: flex !important;
    flex-direction: column !important;
    gap: 14px !important;
}
#modalCotizacion #cotizacionRenovacionContenido {
    flex: 1 1 auto !important;
    min-height: 0 !important;
    overflow: hidden !important;
    background: #fff !important;
    border: 1px solid #e1e1e1 !important;
    border-radius: 14px !important;
}
#modalCotizacion .cotizacion-scroll-wrap {
    height: 100% !important;
    max-height: 100% !important;
    overflow-y: auto !important;
    overflow-x: auto !important;
    overscroll-behavior: contain !important;
    scrollbar-gutter: stable !important;
    -webkit-overflow-scrolling: touch !important;
    scroll-behavior: auto !important;
}
#modalCotizacion .cotizacion-scroll-wrap::-webkit-scrollbar {
    width: 10px !important;
    height: 10px !important;
}
#modalCotizacion .cotizacion-scroll-wrap::-webkit-scrollbar-track {
    background: #f1f1f1 !important;
    border-radius: 999px !important;
}
#modalCotizacion .cotizacion-scroll-wrap::-webkit-scrollbar-thumb {
    background: #8b8f94 !important;
    border-radius: 999px !important;
    border: 2px solid #f1f1f1 !important;
}
#modalCotizacion .cotizacion-scroll-wrap::-webkit-scrollbar-thumb:hover {
    background: #5f646a !important;
}
#modalCotizacion .tabla-cotizacion-renovacion {
    min-width: 1240px !important;
    border-collapse: collapse !important;
    margin: 0 !important;
}
#modalCotizacion .tabla-cotizacion-renovacion thead th {
    position: sticky !important;
    top: 0 !important;
    z-index: 5 !important;
    background: #111 !important;
    color: #fff !important;
}
#modalCotizacion .tabla-cotizacion-renovacion td,
#modalCotizacion .tabla-cotizacion-renovacion th {
    border: 1px solid #dedede !important;
}
#modalCotizacion .tabla-cotizacion-renovacion tbody tr:hover td {
    background: #fff8df !important;
}
#modalCotizacion .cotizacion-input {
    height: 38px !important;
}


/* Ajustes de cotización: quitar/agregar impresoras al informe */
.cotizacion-manual-panel {
    background: #fff8df !important;
    border: 1px solid #ffe08a !important;
    border-left: 5px solid #ffc107 !important;
    border-radius: 12px !important;
    padding: 12px !important;
    margin-bottom: 12px !important;
    display: grid !important;
    grid-template-columns: 1.4fr 1fr auto auto !important;
    gap: 10px !important;
    align-items: end !important;
}
.cotizacion-manual-panel label {
    display: block !important;
    color: #554000 !important;
    font-size: 10px !important;
    font-weight: 900 !important;
    text-transform: uppercase !important;
    margin-bottom: 5px !important;
}
.cotizacion-manual-panel select,
.cotizacion-manual-panel input {
    width: 100% !important;
    height: 38px !important;
    border: 1px solid #d9d9d9 !important;
    border-radius: 8px !important;
    padding: 0 10px !important;
    font-size: 12px !important;
    font-weight: 800 !important;
    background: #fff !important;
}
.btn-cot-agregar-manual,
.btn-cot-restaurar {
    height: 38px !important;
    border-radius: 8px !important;
    border: none !important;
    padding: 0 12px !important;
    font-size: 10px !important;
    font-weight: 900 !important;
    text-transform: uppercase !important;
    cursor: pointer !important;
    white-space: nowrap !important;
}
.btn-cot-agregar-manual { background: #111 !important; color: #ffc107 !important; }
.btn-cot-restaurar { background: #fff !important; color: #111 !important; border: 1px solid #111 !important; }
.btn-cot-quitar {
    height: 30px !important;
    border-radius: 999px !important;
    border: 1px solid #dc3545 !important;
    background: #fff !important;
    color: #dc3545 !important;
    font-size: 10px !important;
    font-weight: 900 !important;
    cursor: pointer !important;
    padding: 0 9px !important;
    text-transform: uppercase !important;
}
.btn-cot-quitar:hover { background: #dc3545 !important; color: #fff !important; }
.badge-manual-cotizacion {
    display: inline-block !important;
    margin-top: 4px !important;
    padding: 2px 6px !important;
    border-radius: 999px !important;
    background: #111 !important;
    color: #ffc107 !important;
    font-size: 9px !important;
    font-weight: 900 !important;
    text-transform: uppercase !important;
}
.cotizacion-info-ajustes {
    margin: 0 0 10px 0 !important;
    color: #555 !important;
    font-size: 11px !important;
    font-weight: 800 !important;
}


/* Importador de cotización: permite cargar CSV con HH, modelo nuevo y valor */
.cotizacion-import-box {
    background: #fff8df;
    border: 1px solid #ffe08a;
    border-left: 5px solid #ffc107;
    border-radius: 12px;
    padding: 12px 14px;
    margin-bottom: 12px;
    display: grid;
    grid-template-columns: minmax(220px, 1fr) auto;
    gap: 12px;
    align-items: center;
}
.cotizacion-import-box b {
    display: block;
    font-size: 12px;
    font-weight: 900;
    color: #111;
    text-transform: uppercase;
}
.cotizacion-import-box small {
    display: block;
    margin-top: 3px;
    color: #5d4700;
    font-size: 11px;
    font-weight: 800;
    line-height: 1.25;
}
.cotizacion-import-box input[type="file"] {
    max-width: 320px;
    background: #fff;
    border: 1px solid #e5c15b;
    border-radius: 9px;
    padding: 8px;
    font-size: 12px;
    font-weight: 800;
}
@media (max-width: 780px) {
    .cotizacion-import-box { grid-template-columns: 1fr; }
    .cotizacion-import-box input[type="file"] { max-width: 100%; width: 100%; }
}
@media (max-width: 900px) {
    .cotizacion-manual-panel { grid-template-columns: 1fr !important; }
    .btn-cot-agregar-manual, .btn-cot-restaurar { width: 100% !important; }
}

#modalCotizacion .modal-cot-toolbar {
    flex: 0 0 auto !important;
    margin-top: 0 !important;
    padding-top: 0 !important;
    border-top: 0 !important;
    background: #f3f5f8 !important;
}
@media (max-height: 780px) {
    #modalCotizacion .modal-cot-box {
        height: 88vh !important;
    }
    #modalCotizacion .modal-cot-head {
        min-height: 74px !important;
        padding: 14px 18px !important;
    }
    #modalCotizacion .modal-cot-body {
        padding: 14px 18px !important;
    }
}



/* =========================================================
   FIX FINAL MODAL COTIZACIÓN - SCROLL REAL
   Permite bajar dentro del modal para completar todas las impresoras.
   El scroll principal queda en la tabla y, si la pantalla es baja,
   también puede bajar el modal completo.
   ========================================================= */
#modalCotizacion {
    overflow-y: auto !important;
    overflow-x: hidden !important;
    align-items: flex-start !important;
    justify-content: center !important;
    padding: 18px 18px 28px 18px !important;
}
#modalCotizacion.show {
    display: flex !important;
}
#modalCotizacion .modal-cot-box {
    width: min(1180px, 96vw) !important;
    height: auto !important;
    min-height: 0 !important;
    max-height: none !important;
    margin: 0 auto !important;
    overflow: visible !important;
    display: flex !important;
    flex-direction: column !important;
}
#modalCotizacion .modal-cot-head {
    flex: 0 0 auto !important;
}
#modalCotizacion .modal-cot-body {
    display: block !important;
    flex: none !important;
    min-height: 0 !important;
    max-height: none !important;
    overflow: visible !important;
    padding: 18px 22px 22px 22px !important;
}
#modalCotizacion #cotizacionRenovacionContenido {
    display: block !important;
    max-height: none !important;
    overflow: visible !important;
}
#modalCotizacion .cotizacion-scroll-wrap {
    display: block !important;
    height: auto !important;
    min-height: 300px !important;
    max-height: calc(100vh - 395px) !important;
    overflow-y: auto !important;
    overflow-x: auto !important;
    overscroll-behavior: contain !important;
    -webkit-overflow-scrolling: touch !important;
    border: 1px solid #dedede !important;
    border-radius: 10px !important;
    background: #fff !important;
}
#modalCotizacion .modal-cot-toolbar {
    position: sticky !important;
    bottom: 0 !important;
    z-index: 8 !important;
    background: #f3f5f8 !important;
    padding: 14px 0 0 0 !important;
}
#modalCotizacion .tabla-cotizacion-renovacion thead th {
    position: sticky !important;
    top: 0 !important;
    z-index: 7 !important;
}
@media (max-height: 720px) {
    #modalCotizacion .cotizacion-scroll-wrap {
        max-height: 42vh !important;
        min-height: 230px !important;
    }
}



/* AJUSTE FINAL COTIZACIÓN LIMPIA: sin CSV, sin motivo, botón X y scroll real */
#modalCotizacion.show {
    display: flex !important;
}
#modalCotizacion {
    position: fixed !important;
    inset: 0 !important;
    overflow: hidden !important;
    align-items: center !important;
    justify-content: center !important;
    padding: 14px !important;
}
#modalCotizacion .modal-cot-box {
    width: min(1180px, 96vw) !important;
    height: min(900px, 94vh) !important;
    max-height: 94vh !important;
    overflow: hidden !important;
    display: flex !important;
    flex-direction: column !important;
}
#modalCotizacion .modal-cot-head {
    flex: 0 0 auto !important;
    min-height: auto !important;
    padding: 16px 22px !important;
}
#modalCotizacion .modal-cot-body {
    flex: 1 1 auto !important;
    min-height: 0 !important;
    overflow: hidden !important;
    display: flex !important;
    flex-direction: column !important;
    gap: 12px !important;
    padding: 16px 22px !important;
}
#modalCotizacion #cotizacionRenovacionContenido {
    flex: 1 1 auto !important;
    min-height: 0 !important;
    overflow: hidden !important;
    display: flex !important;
    flex-direction: column !important;
    gap: 8px !important;
    padding: 12px !important;
}
#modalCotizacion .cotizacion-scroll-wrap {
    flex: 1 1 auto !important;
    min-height: 0 !important;
    max-height: none !important;
    height: auto !important;
    overflow-y: auto !important;
    overflow-x: auto !important;
    border: 1px solid #dedede !important;
    border-radius: 10px !important;
    background: #fff !important;
}
#modalCotizacion .modal-cot-toolbar {
    flex: 0 0 auto !important;
    position: static !important;
    background: #f3f5f8 !important;
    padding: 8px 0 0 0 !important;
}
#modalCotizacion .cotizacion-manual-panel {
    grid-template-columns: minmax(360px, 1fr) auto auto !important;
    margin-bottom: 6px !important;
    padding: 10px 12px !important;
}
#modalCotizacion .btn-cot-quitar {
    width: 32px !important;
    height: 32px !important;
    min-width: 32px !important;
    padding: 0 !important;
    border-radius: 50% !important;
    font-size: 22px !important;
    line-height: 1 !important;
    font-weight: 900 !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
}
#modalCotizacion .cotizacion-import-box {
    display: none !important;
}
@media (max-height: 720px) {
    #modalCotizacion .modal-cot-box { height: 96vh !important; max-height: 96vh !important; }
    #modalCotizacion .modal-cot-head { padding: 12px 18px !important; }
    #modalCotizacion .modal-cot-body { padding: 12px 18px !important; }
}
@media (max-width: 900px) {
    #modalCotizacion .cotizacion-manual-panel { grid-template-columns: 1fr !important; }
}



/* Confirmación al quitar impresora de la cotización */
#modalConfirmQuitarCotizacion {
    display: none;
    position: fixed;
    inset: 0;
    z-index: 1000005 !important;
    background: rgba(0,0,0,.62);
    align-items: center;
    justify-content: center;
    padding: 20px;
}
#modalConfirmQuitarCotizacion.show {
    display: flex;
}
.confirm-quitar-cot-box {
    position: relative;
    z-index: 1000006 !important;
    width: min(430px, 94vw);
    background: #fff;
    border-radius: 18px;
    border-top: 7px solid #dc3545;
    box-shadow: 0 22px 60px rgba(0,0,0,.35);
    padding: 26px;
    text-align: center;
}
.confirm-quitar-cot-icon {
    width: 58px;
    height: 58px;
    border-radius: 50%;
    background: #fff1f2;
    color: #dc3545;
    border: 2px solid #dc3545;
    display: flex;
    align-items: center;
    justify-content: center;
    margin: 0 auto 14px;
    font-size: 26px;
}
.confirm-quitar-cot-box h2 {
    margin: 0 0 8px;
    font-size: 21px;
    font-weight: 900;
    color: #111;
    text-transform: uppercase;
}
.confirm-quitar-cot-box p {
    margin: 0 auto 14px;
    color: #555;
    font-size: 13px;
    font-weight: 700;
    line-height: 1.35;
}
.confirm-quitar-cot-info {
    background: #f6f7f9;
    border: 1px solid #e1e1e1;
    border-radius: 12px;
    padding: 12px;
    margin-bottom: 18px;
    font-size: 13px;
    font-weight: 900;
    color: #111;
    line-height: 1.35;
}
.confirm-quitar-cot-actions {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 10px;
}
.btn-cancelar-quitar-cot,
.btn-confirmar-quitar-cot {
    height: 44px;
    border: none;
    border-radius: 10px;
    font-size: 12px;
    font-weight: 900;
    text-transform: uppercase;
    cursor: pointer;
}
.btn-cancelar-quitar-cot {
    background: #111;
    color: #fff;
}
.btn-confirmar-quitar-cot {
    background: #dc3545;
    color: #fff;
}
.btn-confirmar-quitar-cot:hover { filter: brightness(.95); }

/* =========================================================
   FORMULARIO DEL MAESTRO: un campo por fila y casillas cómodas,
   igual que en la ventana que se abre desde la vista de sucursal.
   Va al final para ganarle a las reglas de más arriba.
   ========================================================= */
.form-column #formImpresora {
    display: grid !important;
    grid-template-columns: 1fr !important;
    gap: 12px !important;
    align-items: stretch !important;
}
.form-column #formImpresora .form-group { margin-bottom: 0 !important; width: auto !important; }
.form-column #formImpresora label {
    display: block !important;
    margin-bottom: 5px !important;
    font-size: 11px !important;
    font-weight: 900 !important;
    text-transform: uppercase !important;
    color: #555 !important;
}
/* Las casillas alcanzaban justo para la letra y el texto salía cortado. */
.form-column #formImpresora .form-control {
    width: 100% !important;
    height: auto !important;
    min-height: 40px !important;
    padding: 9px 12px !important;
    font-size: 13px !important;
    line-height: 1.3 !important;
}
.form-column .box-title { flex-wrap: wrap !important; font-size: 14px !important; }


/* =========================================================
   LA GRILLA
   Antes cada fila era una tarjeta alta con varias líneas por celda. Acá se pasa
   a una grilla tipo planilla: un dato por celda, una línea por celda, líneas
   finas y filas del alto de una línea, igual que en usuarios.php y equipos.php.

   Va al final de la hoja a propósito: arriba hay reglas con !important que
   habría que pelear una por una.
   ========================================================= */
body:not(.embed-impresora) #printerTable {
    border-collapse: collapse !important;
    border-spacing: 0 !important;
    table-layout: fixed !important;
    width: 100% !important;
    font-size: 12px !important;
    /* Ancho mínimo para que las columnas queden legibles; si la pantalla da
       menos, la tabla se corre de lado en vez de apretar todo. */
    min-width: 1180px !important;
}

/* Cabecera fija: al bajar por las impresoras se sigue viendo qué es cada
   columna. Va pegada en el thead y no solo en cada th: con las reglas que ya
   traía la tabla, el sticky por celda no tomaba. */
body:not(.embed-impresora) #printerTable thead {
    position: sticky !important;
    top: 0 !important;
    z-index: 6 !important;
}
body:not(.embed-impresora) #printerTable thead th {
    position: sticky !important;
    top: 0 !important;
    z-index: 5 !important;
    background: #111 !important;
    color: #fff !important;
    height: auto !important;
    padding: 4px 8px !important;
    font-size: 10px !important;
    font-weight: 900 !important;
    text-transform: uppercase !important;
    letter-spacing: .3px !important;
    text-align: left !important;
    border: 1px solid #2b2b2b !important;
    border-bottom: 2px solid var(--yellow, #ffc107) !important;
    white-space: nowrap !important;
    box-shadow: none !important;
}
/* Los rótulos de Sucursal, Compra y Vida útil van dentro de un div que se
   pintaba gris oscuro de cuando la cabecera era clara: sobre negro no se leían. */
body:not(.embed-impresora) #printerTable thead th div,
body:not(.embed-impresora) #printerTable thead th.th-filter-col > div {
    margin: 0 !important;
    color: #fff !important;
    text-align: left !important;
    font-size: 10px !important;
    font-weight: 900 !important;
    text-transform: uppercase !important;
    letter-spacing: .3px !important;
    white-space: nowrap !important;
}
/* Y esas columnas no necesitan los 145 px mínimos que traían. */
body:not(.embed-impresora) #printerTable thead th.th-filter-col {
    min-width: 0 !important;
    width: auto !important;
    text-align: left !important;
}
body:not(.embed-impresora) #printerTable thead th.col-compra { width: 96px !important; }
body:not(.embed-impresora) #printerTable thead th.col-vida { width: 118px !important; }
body:not(.embed-impresora) #printerTable thead th.th-sucursal-filter { width: 15% !important; }
body:not(.embed-impresora) #printerTable thead th .column-filter {
    display: block !important;
    width: 100% !important;
    height: 20px !important;
    margin: 3px 0 0 !important;
    border: 1px solid #444 !important;
    border-radius: 4px !important;
    background: #fff !important;
    color: #111 !important;
    font-size: 10px !important;
    font-weight: 800 !important;
    padding: 0 2px !important;
}

body:not(.embed-impresora) #printerTable tbody tr {
    background: #fff !important;
    transform: none !important;
    box-shadow: none !important;
    cursor: pointer !important;
}
body:not(.embed-impresora) #printerTable tbody tr:nth-child(even) { background: #fafbfc !important; }
body:not(.embed-impresora) #printerTable tbody tr:hover { background: #fff8e1 !important; }

body:not(.embed-impresora) #printerTable tbody td {
    height: 26px !important;
    padding: 3px 8px !important;
    border: 1px solid #e9edf2 !important;
    border-radius: 0 !important;
    vertical-align: middle !important;
    font-size: 12px !important;
    font-weight: 700 !important;
    color: #111 !important;
    white-space: nowrap !important;
    overflow: hidden !important;
    text-overflow: ellipsis !important;
    line-height: 1.2 !important;
    text-align: left !important;
}
body:not(.embed-impresora) #printerTable tbody td b { font-weight: 900 !important; font-size: 12px !important; }
body:not(.embed-impresora) #printerTable .mono { font-family: Consolas, monospace !important; font-weight: 800 !important; font-size: 11px !important; }
body:not(.embed-impresora) #printerTable .vacio { color: #c4cad1 !important; font-weight: 700 !important; }
body:not(.embed-impresora) #printerTable .icono-extra { margin-left: 5px !important; color: #9aa3ad !important; font-size: 10px !important; }
body:not(.embed-impresora) #printerTable .icono-malo { color: #dc3545 !important; }
body:not(.embed-impresora) #printerTable .copy-icon { margin-left: 4px !important; font-size: 10px !important; }

/* Columnas angostas, en píxeles. */
body:not(.embed-impresora) #printerTable thead th.col-num    { width: 40px !important; }
body:not(.embed-impresora) #printerTable thead th.col-hh     { width: 108px !important; }
body:not(.embed-impresora) #printerTable thead th.col-ip     { width: 118px !important; }
body:not(.embed-impresora) #printerTable thead th.col-compra { width: 96px !important; }
body:not(.embed-impresora) #printerTable thead th.col-toner  { width: 74px !important; }
body:not(.embed-impresora) #printerTable thead th.col-paginas{ width: 104px !important; }
body:not(.embed-impresora) #printerTable thead th.col-vida   { width: 118px !important; }

/* Solo las celdas del cuerpo: en la cabecera el "#" tiene que quedar blanco
   como los demás rótulos. */
body:not(.embed-impresora) #printerTable tbody .col-num {
    text-align: right !important;
    color: #9aa3ad !important;
    font-weight: 700 !important;
    background: #f4f6f8 !important;
}
body:not(.embed-impresora) #printerTable tbody tr:hover .col-num { background: #f3e7c0 !important; }
body:not(.embed-impresora) #printerTable .col-compra,
body:not(.embed-impresora) #printerTable .col-paginas { font-variant-numeric: tabular-nums !important; }

/* El tipo de uso y el tóner, en pastillas chicas de una línea. */
body:not(.embed-impresora) #printerTable .badge-tipo {
    display: inline-block !important;
    margin: 0 !important;
    padding: 1px 7px !important;
    font-size: 9px !important;
    border-radius: 4px !important;
    /* Venían con alto y ancho mínimos de cuando la fila era una tarjeta: eso
       estiraba la fila a 37 px. */
    height: auto !important;
    min-height: 0 !important;
    min-width: 0 !important;
    width: auto !important;
    line-height: 15px !important;
}
body:not(.embed-impresora) #printerTable .toner-badge,
body:not(.embed-impresora) #printerTable .badge {
    display: inline-block !important;
    min-width: 40px !important;
    padding: 1px 6px !important;
    border-radius: 4px !important;
    font-size: 10px !important;
    font-weight: 900 !important;
    text-align: center !important;
    height: auto !important;
    min-height: 0 !important;
    border: 0 !important;
    line-height: 15px !important;
}

/* Vida útil: el porcentaje y una barrita fina al lado, en la misma línea. El
   porcentaje venía como bloque y empujaba la barra abajo, estirando la fila. */
body:not(.embed-impresora) #printerTable .col-vida { display: table-cell !important; width: 118px !important; margin: 0 !important; }
body:not(.embed-impresora) #printerTable .col-vida b { display: inline-block !important; }
/* El aviso "Copiado" va encima, no ocupando su propia línea. */
body:not(.embed-impresora) #printerTable .copy-msg {
    position: absolute !important;
    display: inline-block !important;
    height: auto !important;
}
body:not(.embed-impresora) #printerTable .vida-bar {
    display: inline-block !important;
    width: 52px !important;
    height: 5px !important;
    margin-left: 6px !important;
    border-radius: 999px !important;
    background: #e9edf2 !important;
    overflow: hidden !important;
    vertical-align: middle !important;
}
body:not(.embed-impresora) #printerTable .vida-bar span {
    display: block !important;
    height: 100% !important;
    border-radius: 999px !important;
}

/* La fila que se está editando queda marcada. */
body:not(.embed-impresora) #printerTable tbody tr.fila-en-maestro td {
    background: #fff8e1 !important;
    box-shadow: inset 0 0 0 1px var(--yellow, #ffc107);
}


/* =========================================================
   EL MAESTRO, FIJO Y A LA ALTURA DEL LISTADO
   Misma idea que en usuarios.php y equipos.php: la columna toma el alto de la
   pantalla, los campos se desplazan dentro y los botones quedan pegados abajo.
   ========================================================= */
/* La pantalla venía limitada a 1680 px y centrada, así que en monitores anchos
   quedaba una franja blanca a la izquierda del maestro y la tabla perdía ese
   ancho. Se pega a la izquierda y usa todo lo que hay. */
body:not(.embed-impresora) .page-content {
    align-items: stretch !important;
    max-width: none !important;
    margin: 0 !important;
    padding: 16px 16px 14px !important;
    gap: 16px !important;
}

/* El botón de cotización de renovación queda oculto. La ventana sigue existiendo
   por si hay que volver a mostrarlo: basta con borrar esta regla. */
.btn-abrir-cotizacion-crud { display: none !important; }



/*
   De los botones de arriba queda solo el de los tóner: el que los va leyendo y
   muestra "PROCESANDO: x/57" mientras carga los porcentajes. Los demás se
   esconden porque eran demasiados:
     - Excel mensual y Excel críticas (barra del título)
     - Descargar PDF y Tóner ≤ 50% (barra del listado)
   Todo sigue existiendo y funcionando; para volver a mostrar alguno basta con
   sacarlo de estas reglas.
*/
body:not(.embed-impresora) .topbar-actions-simple { display: none !important; }
body:not(.embed-impresora) #btnPDFListadoGeneral,
body:not(.embed-impresora) #btnFiltroCritico { display: none !important; }
/* La barra del listado queda con una sola cosa, alineada a la derecha. */
body:not(.embed-impresora) .printer-actions-fixed { justify-content: flex-end !important; }
body:not(.embed-impresora) .page-content .form-column {
    height: 100% !important;
    min-height: 0 !important;
    overflow: hidden !important;
}
body:not(.embed-impresora) .form-column .box {
    display: flex !important;
    flex-direction: column !important;
    max-height: 100% !important;
    min-height: 0 !important;
    overflow: hidden !important;
    margin-bottom: 0 !important;
}
body:not(.embed-impresora) .form-column .box-title { flex: 0 0 auto !important; }
body:not(.embed-impresora) #formImpresora {
    flex: 1 1 auto !important;
    min-height: 0 !important;
    overflow-y: auto !important;
    padding-bottom: 0 !important;
    align-content: start !important;
}
body:not(.embed-impresora) #formImpresora .form-crud-actions {
    position: sticky !important;
    bottom: 0 !important;
    background: #fff !important;
    padding-top: 10px !important;
    padding-bottom: 12px !important;
    margin-top: 2px !important;
    border-top: 1px solid #e5e7eb !important;
    display: flex !important;
    flex-wrap: nowrap !important;
    align-items: center !important;
    gap: 7px !important;
}
/* Los tres botones en una línea, repartiéndose el ancho. Con flex y no con
   grilla: cuando Eliminar está oculto, los otros dos ocupan todo. */
body:not(.embed-impresora) #formImpresora .form-crud-actions button {
    flex: 1 1 0 !important;
    min-width: 0 !important;
    width: auto !important;
    margin: 0 !important;
    height: 40px !important;
    padding: 0 6px !important;
    font-size: 11px !important;
    letter-spacing: 0 !important;
    white-space: nowrap !important;
    overflow: hidden !important;
    gap: 6px !important;
    grid-column: auto !important;
}

/* El subtítulo con la impresora cargada, igual que en los otros maestros. */
.form-column .box-title .maestro-sub {
    display: block;
    margin-top: 4px;
    font-size: 11px;
    font-weight: 800;
    text-transform: none;
    letter-spacing: 0;
    color: #666;
    line-height: 1.3;
}
/* Análisis y pedir tóner de la impresora cargada. Con el nombre escrito: un
   icono suelto no le dice nada a quien entra por primera vez. */
.maestro-acciones-fila {
    flex: 0 0 auto;
    display: flex;
    gap: 7px;
    padding: 0 16px 10px;
    border-bottom: 1px solid #f0f0f0;
    margin-bottom: 2px;
}
.btn-maestro-texto {
    flex: 1 1 0;
    min-width: 0;
    height: 34px;
    border: 1px solid #d6d6d6;
    border-radius: 7px;
    background: #fff;
    color: #111;
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: .2px;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    white-space: nowrap;
    overflow: hidden;
}
.btn-maestro-texto i { font-size: 11px; color: #94a3b8; }
.btn-maestro-texto:hover:not(:disabled) { background: #111; color: var(--yellow, #ffc107); border-color: #111; }
.btn-maestro-texto:hover:not(:disabled) i { color: var(--yellow, #ffc107); }
.btn-maestro-texto.pedir:hover:not(:disabled) { background: #dc3545; color: #fff; border-color: #dc3545; }
.btn-maestro-texto.pedir:hover:not(:disabled) i { color: #fff; }
.btn-maestro-texto:disabled { opacity: .45; cursor: default; }
/* En la ventana incrustada el maestro va solo: estos dos no tienen listado de
   dónde tomar la impresora. */
body.embed-impresora .maestro-acciones-fila { display: none !important; }

/* La tabla toma el espacio que queda, sin pasarse del borde de la pantalla. */
body:not(.embed-impresora) .printer-list-scroll {
    overflow-x: auto !important;
    scrollbar-gutter: stable !important;
}

@media (max-width: 1500px) {
    body:not(.embed-impresora) .page-content { grid-template-columns: 330px minmax(0, 1fr) !important; }
}

/* =========================================================
   LA FICHA DE LA IMPRESORA
   Lo mismo que en usuarios y equipos: el maestro fijo de la izquierda ya no se
   muestra y al apretar una fila entra este panel por la derecha con los datos de
   esa impresora. El formulario sigue en la página, escondido, porque de ahí
   salen la lista de sucursales, el análisis, el pedido de tóner y el borrado.
   En la ventana incrustada (impresoras.php?embed=1) el maestro SÍ se muestra:
   es lo único que se ve ahí.
   ========================================================= */
body:not(.embed-impresora) .page-content .form-column { display: none !important; }
body:not(.embed-impresora) .page-content {
    grid-template-columns: minmax(0, 1fr) !important;
    height: 100vh !important;
    max-height: 100vh !important;
}
body:not(.embed-impresora) .table-column {
    height: 100% !important;
    max-height: 100% !important;
    display: flex !important;
    flex-direction: column !important;
    min-height: 0 !important;
}
/* El título de la caja venía puesto con CSS (::before/::after). Ahora es un
   encabezado de verdad, para poder ponerle el botón de crear al lado. */
body:not(.embed-impresora) .table-column::before,
body:not(.embed-impresora) .table-column::after { content: none !important; display: none !important; }
body:not(.embed-impresora) .printer-toolbar-fixed { flex: 0 0 auto !important; }
body:not(.embed-impresora) .printer-list-scroll {
    flex: 1 1 auto !important;
    min-height: 0 !important;
    max-height: none !important;
    height: auto !important;
    overflow-y: auto !important;
}

.imp-list-header {
    flex: 0 0 auto;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 14px;
    flex-wrap: wrap;
    margin-bottom: 10px;
}
.imp-list-header h2 {
    margin: 0;
    font-size: 19px;
    font-weight: 900;
    text-transform: uppercase;
    color: #111;
}
.imp-list-header p { margin: 3px 0 0; font-size: 12px; font-weight: 600; color: #666; }
.btn-nueva-impresora-listado {
    flex: 0 0 auto;
    height: 36px;
    border: 1px solid #111;
    border-radius: 8px;
    background: #111;
    color: var(--yellow, #ffc107);
    font-family: inherit;
    font-size: 11.5px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: .3px;
    padding: 0 15px;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    white-space: nowrap;
}
.btn-nueva-impresora-listado:hover { background: var(--yellow, #ffc107); color: #111; }

.panel-impresora {
    position: fixed;
    top: 0;
    right: 0;
    bottom: 0;
    width: min(760px, 58vw);
    background: #f3f5f8;
    border-left: 1px solid #d7dde5;
    box-shadow: -18px 0 40px rgba(0,0,0,.18);
    z-index: 1400;
    display: none;
    flex-direction: column;
}
.panel-impresora.abierto { display: flex; }

.panel-imp-head {
    flex: 0 0 auto;
    background: #111;
    border-bottom: 3px solid var(--yellow, #ffc107);
    padding: 14px 18px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
}
.panel-imp-quien { display: flex; align-items: center; gap: 13px; min-width: 0; }
.panel-imp-icono {
    flex: 0 0 auto;
    width: 46px;
    height: 46px;
    border-radius: 999px;
    background: var(--yellow, #ffc107);
    color: #111;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 18px;
}
.panel-imp-head h2 {
    margin: 0;
    font-size: 18px;
    font-weight: 900;
    color: #fff;
    line-height: 1.15;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.panel-imp-head .sub {
    display: block;
    margin-top: 3px;
    font-size: 11px;
    font-weight: 800;
    color: #cbd5e1;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.imp-acciones-cabecera { display: flex; gap: 14px; margin-top: 6px; flex-wrap: wrap; }
.imp-accion-cabecera {
    background: none;
    border: 0;
    padding: 0;
    font-family: inherit;
    font-size: 11px;
    font-weight: 900;
    color: #ffd66b;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    gap: 6px;
}
.imp-accion-cabecera:hover:not(:disabled) { color: #fff; text-decoration: underline; }
.imp-accion-cabecera.borrar { color: #ff9b9b; }
.imp-accion-cabecera:disabled { color: #6b7280; cursor: default; }

.panel-imp-cerrar {
    background: none;
    border: 0;
    color: #fff;
    font-size: 30px;
    line-height: 1;
    cursor: pointer;
    padding: 0 4px;
}
.panel-imp-cerrar:hover { color: var(--yellow, #ffc107); }

#formFichaImpresora { flex: 1 1 auto; min-height: 0; display: flex; flex-direction: column; }
.panel-imp-cuerpo { flex: 1 1 auto; min-height: 0; overflow-y: auto; padding: 18px; }
.panel-imp-pie {
    flex: 0 0 auto;
    display: flex;
    gap: 9px;
    padding: 12px 18px;
    border-top: 1px solid #e5e7eb;
    background: #fff;
}
.btn-imp-guardar,
.btn-imp-cancelar {
    height: 34px;
    border-radius: 6px;
    padding: 0 16px;
    font-family: inherit;
    font-size: 12.5px;
    font-weight: 800;
    cursor: pointer;
    white-space: nowrap;
}
.btn-imp-guardar { border: 1px solid #111; background: #111; color: var(--yellow, #ffc107); }
.btn-imp-guardar:hover { background: var(--yellow, #ffc107); border-color: var(--yellow, #ffc107); color: #111; }
.btn-imp-cancelar { border: 1px solid #cfd6de; background: #fff; color: #4b5563; }
.btn-imp-cancelar:hover { background: #f3f5f8; color: #111; }

.imp-grupo { background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; padding: 14px 16px; margin-bottom: 13px; }
.imp-grupo-titulo {
    margin: 0 0 12px;
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: .5px;
    color: #111;
    border-left: 4px solid var(--yellow, #ffc107);
    padding-left: 9px;
}
.imp-datos { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px 18px; }
.imp-dato { min-width: 0; }
.imp-dato.ancho { grid-column: 1 / -1; }
.imp-dato .rotulo {
    display: block;
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: .4px;
    color: #6b7684;
    margin-bottom: 3px;
}
.imp-dato input,
.imp-dato select {
    width: 100%;
    height: 40px;
    border: 1px solid #d5dae1;
    border-radius: 8px;
    padding: 0 11px;
    font-size: 13px;
    font-weight: 800;
    color: #111;
    background: #fff;
    outline: none;
    font-family: inherit;
    box-sizing: border-box;
}
.imp-dato input:focus,
.imp-dato select:focus { border-color: var(--yellow, #ffc107); box-shadow: 0 0 0 3px rgba(255,193,7,.18); }
.imp-dato .mono-campo { font-family: Consolas, monospace; }
/* Lo que no se edita a mano se ve gris y con el cursor de "no se toca". */
.imp-dato input[readonly] { background: #f4f6f8; color: #5b6675; cursor: not-allowed; }
.imp-dato input[readonly]:focus { border-color: #d5dae1; box-shadow: none; }
.imp-pista { display: block; margin-top: 5px; font-size: 11px; font-weight: 800; color: #7c8797; line-height: 1.3; }

.imp-aviso {
    display: flex;
    align-items: center;
    gap: 9px;
    border: 1px solid var(--yellow, #ffc107);
    border-left: 5px solid var(--yellow, #ffc107);
    background: #fffdf3;
    border-radius: 10px;
    padding: 10px 13px;
    margin-bottom: 12px;
    font-size: 12.5px;
    font-weight: 800;
    color: #4a4a4a;
    line-height: 1.35;
}
.imp-aviso i { color: #b58900; }
.imp-aviso b { color: #111; }
.imp-aviso.sin { border-color: #d7dde5; border-left-color: #98a3b1; background: #f7f9fb; color: #56606d; }
.imp-aviso.sin i { color: #98a3b1; }

@media (max-width: 1100px) {
    .panel-impresora { width: 100%; }
    .imp-datos { grid-template-columns: minmax(0, 1fr); }
}

    </style>
</head>
<body class="<?= $embed_impresora ? 'embed-impresora' : '' ?>">

    <?php if (!$embed_impresora) include 'sidebar.php'; ?>

    <div class="main-content">

        <div class="page-content">
            <div class="form-column">

                <!-- SOLO QUEDA EL REGISTRO MANUAL, ELIMINAMOS LA CARGA POR CSV -->
                <div class="box">
                    <?php if (!$embed_impresora): ?>
                        <div class="box-title">
                            <div>
                                <span><i class="fas fa-keyboard"></i> Agregar / editar impresora</span>
                                <small class="maestro-sub" id="impMaestroSub">Aprieta una fila del listado para cargarla acá.</small>
                            </div>
                            <?php /* Deja el formulario en blanco para cargar una impresora nueva. */ ?>
                            <button type="button" class="btn-nueva-impresora" onclick="nuevaImpresora()" title="Dejar el formulario en blanco para cargar una impresora nueva">
                                <i class="fas fa-plus"></i> Nueva
                            </button>
                        </div>

                        <?php /* Del listado se sacaron estos dos botones: ahora trabajan sobre la
                                 impresora que está cargada acá. Van con su nombre escrito y no
                                 solo con un icono: quien entre por primera vez tiene que entender
                                 qué hace cada uno sin preguntar. */ ?>
                        <div class="maestro-acciones-fila">
                            <button type="button" id="btnInfoMaestro" class="btn-maestro-texto" onclick="infoDesdeMaestro()" title="Ver el análisis de rendimiento de la impresora cargada" disabled>
                                <i class="fas fa-chart-pie"></i> Ver análisis
                            </button>
                            <button type="button" id="btnPedirTonerMaestro" class="btn-maestro-texto pedir" onclick="pedirTonerDesdeMaestro()" title="Abrir el sitio de Dimacofi para pedir tóner de la impresora cargada" disabled>
                                <i class="fas fa-fill-drip"></i> Pedir tóner
                            </button>
                        </div>
                    <?php endif; ?>
                    <?php if ($volver_sucursal_imp !== ''): ?>
                        <a class="volver-sucursal-imp" href="sucursales_infra.php?sucursal=<?= rawurlencode($volver_sucursal_imp) ?>">
                            <i class="fas fa-arrow-left"></i> Volver a <?= htmlspecialchars($volver_sucursal_imp, ENT_QUOTES, 'UTF-8') ?>
                        </a>
                        <style>
                            .volver-sucursal-imp{display:inline-flex;align-items:center;gap:6px;margin:0 14px 10px;padding:6px 11px;border-radius:7px;background:#111;color:#ffc107;text-decoration:none;font-size:10px;font-weight:900;text-transform:uppercase}
                        </style>
                    <?php endif; ?>
                    <form action="impresoras.php" method="POST" id="formImpresora" onsubmit="return confirmarGuardarCambios(event)">
                        <input type="hidden" name="id" id="imp_id">
                        <?php if ($embed_impresora): ?>
                            <input type="hidden" name="embed" value="1">
                        <?php elseif ($volver_sucursal_imp !== ''): ?>
                            <input type="hidden" name="volver_sucursal" value="<?= htmlspecialchars($volver_sucursal_imp, ENT_QUOTES, 'UTF-8') ?>">
                        <?php endif; ?>
                        <input type="hidden" name="mal_estado" id="imp_mal_estado" value="0">
                        <div class="form-group"><label>Sucursal</label>
                            <select name="sucursal" id="imp_sucursal" class="form-control" required onchange="if(typeof actualizarBotonMapaCasaMatriz==='function')actualizarBotonMapaCasaMatriz()">
                                <option value="">— Seleccionar —</option>
                                <?php foreach ($sucursalesImpresora as $sucOpcImp): ?>
                                    <option value="<?= htmlspecialchars($sucOpcImp, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($sucOpcImp, ENT_QUOTES, 'UTF-8') ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group"><label>Ubicación física</label><input type="text" name="ubicacion_fisica" id="imp_ubicacion_fisica" class="form-control" placeholder="Ej: Recepción Gerencia"></div>
                        <div class="mapa-casa-group" id="mapaCasaGroup">
                            <button type="button" class="btn-mapa-casa" onclick="abrirMapaCasaMatriz()">
                                <i class="fas fa-map-location-dot"></i> Ver mapa Casa Matriz
                            </button>
                            <span class="mapa-casa-help" id="mapaCasaHelp">Disponible solo para impresoras de Casa Matriz.</span>
                        </div>
                        <div class="form-group"><label>Tipo de Uso</label><select name="tipo_uso" id="imp_tipo_uso" class="form-control"><option value="Produccion">Producción</option><option value="Respaldo">Respaldo</option></select></div>
                        <div class="form-group"><label>IP del Equipo</label><input type="text" name="ip" id="imp_ip" class="form-control" placeholder="10.100.x.x"></div>
                        <div class="form-group"><label>Identificador HH</label><input type="text" name="hh" id="imp_hh" class="form-control"></div>
                        <div class="form-group"><label>N° Serie</label><input type="text" name="numero_serie" id="imp_numero_serie" class="form-control"></div>
                        <div class="form-group"><label>Fecha compra</label><input type="date" name="fecha_compra" id="imp_fecha_compra" class="form-control"></div>
                        <div class="form-group"><label>Último contador</label><input type="number" min="0" name="ultimo_contador" id="imp_ultimo_contador" class="form-control" placeholder="Ej: 176793"></div>
                        <div class="form-group"><label>Meta vida útil</label><input type="number" min="1" name="vida_util_copias" id="imp_vida_util_copias" class="form-control" value="500000"></div>
                        <?php /* El botón de "mal estado" se sacó del formulario; el campo
                                 sigue existiendo y conserva lo que tuviera cada impresora. */ ?>
                        <div class="form-crud-actions">
                            <button type="submit" class="btn-guardar">GUARDAR</button>
                            <?php if ($embed_impresora): ?>
                                <button type="button" class="btn-limpiar" onclick="cerrarVentanaImpresora()">CERRAR</button>
                            <?php else: ?>
                                <button type="button" class="btn-limpiar" onclick="limpiarFormulario()">LIMPIAR</button>
                            <?php endif; ?>
                            <button type="button" id="btnEliminarFormulario" class="btn-eliminar-form" onclick="abrirConfirmacionEliminarDesdeFormulario()" style="display:none;">
                                <i class="fas fa-trash"></i> ELIMINAR
                            </button>
                        </div>
                    </form>
                </div>

                <?php if (!$embed_impresora): ?>
                <button type="button" class="btn-abrir-cotizacion-crud" onclick="abrirModalCotizacion()">
                    <i class="fas fa-calculator"></i> Abrir cotización de renovación
                </button>
                <?php endif; ?>

                <?php /* El panel de impresoras críticas queda oculto. Para volver a
                         mostrarlo, poner $mostrarCriticasImpresora = true; más arriba. */ ?>
                <?php if (!$embed_impresora && $mostrarCriticasImpresora): ?>
                <div class="box critical-side-box">
                    <div class="critical-side-head">
                        <div>
                            <h3><i class="fas fa-triangle-exclamation"></i> Impresoras críticas</h3>
                            <p>Resumen rápido según tickets, últimos 60 días, fecha y vida útil.</p>
                        </div>

                        <div class="critical-head-actions">
                            <button type="button" class="btn-critical-pdf" onclick="imprimirCriticasPDF()">
                                <i class="fas fa-file-pdf"></i> PDF
                            </button>
                            <span class="critical-count-pill"><?= count($impresoras_criticas_panel_top) ?></span>
                        </div>
                    </div>

                    <div class="critical-side-list">
                        <?php if (empty($impresoras_criticas_panel_top)): ?>
                            <div class="critical-empty">
                                No hay impresoras críticas con los criterios actuales.
                            </div>
                        <?php else: ?>
                            <?php foreach ($impresoras_criticas_panel_top as $kcrit => $crit): 
                                $crit_nombre = trim($crit['sucursal'] ?? '');
                                $crit_ubi = trim($crit['ubicacion_fisica'] ?? '');
                                if (stripos($crit_nombre, 'Casa Matriz') === 0 && $crit_ubi !== '') {
                                    $crit_nombre = 'Casa Matriz - ' . $crit_ubi;
                                }

                                $crit_vida = intval($crit['vida_pct_panel'] ?? 0);
                                $crit_tickets = intval($crit['tickets_total_panel'] ?? 0);
                                $crit_60 = intval($crit['tickets_60_panel'] ?? 0);
                                $crit_contador = intval($crit['ultimo_contador'] ?? 0);
                                $crit_class = ($crit_vida >= 100 || intval($crit['score_panel'] ?? 0) >= 70) ? 'critical' : 'warning';
                            ?>
                                <div class="critical-mini-card <?= $crit_class ?>">
                                    <div class="critical-mini-top">
                                        <span class="critical-rank"><?= $kcrit + 1 ?></span>
                                        <div class="critical-device">
                                            <b><?= htmlspecialchars($crit_nombre ?: 'Sin sucursal') ?></b>
                                            <span>HH <?= htmlspecialchars($crit['hh'] ?? '') ?> · IP <?= htmlspecialchars($crit['ip'] ?: 'Sin IP') ?></span>
                                        </div>
                                    </div>

                                    <div class="critical-reason">
                                        <?= htmlspecialchars($crit['motivo_panel'] ?? 'requiere revisión') ?>
                                    </div>

                                    <div class="critical-tags">
                                        <span class="critical-tag <?= $crit_60 > 0 ? 'red' : '' ?>"><?= $crit_60 ?> últ. 60 días</span>
                                        <span class="critical-tag <?= $crit_tickets >= 10 ? 'red' : '' ?>"><?= $crit_tickets ?> tickets</span>
                                        <span class="critical-tag <?= $crit_vida >= 100 ? 'red' : ($crit_vida >= 75 ? 'yellow' : '') ?>"><?= $crit_vida ?>% vida</span>
                                        <span class="critical-tag blue"><?= $crit_contador > 0 ? number_format($crit_contador, 0, ',', '.') : 'sin contador' ?></span>
                                    </div>

                                    <div class="critical-actions">
                                        <?php if (!empty($crit['ip'])): ?>
                                            <button type="button" class="simple-btn black" onclick='abrirAnalisis(<?= json_encode($crit) ?>)'>
                                                <i class="fas fa-circle-info"></i> Detalle
                                            </button>
                                        <?php else: ?>
                                            <button type="button" class="simple-btn black" disabled>
                                                <i class="fas fa-circle-info"></i> Detalle
                                            </button>
                                        <?php endif; ?>

                                        <button type="button" class="simple-btn yellow" onclick='editarImpresora(<?= json_encode($crit) ?>)'>
                                            <i class="fas fa-edit"></i> Editar
                                        </button>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>
            </div>

            <?php /* En la ventana solo va el formulario. */ ?>
            <?php if (!$embed_impresora): ?>
            <div class="table-column">
                <?php /* Un solo título arriba, como en usuarios y equipos: antes lo
                         ponía el CSS y encima la página tenía otro título en su barra.
                         El botón de crear va en esta misma línea. */ ?>
                <?php if (!$embed_impresora): ?>
                <div class="imp-list-header">
                    <div>
                        <h2>Listado de Impresoras</h2>
                        <p>Aprieta una fila y se abre la ficha de esa impresora para verla y modificarla.</p>
                    </div>
                    <button type="button" class="btn-nueva-impresora-listado" onclick="nuevaFichaImpresora()">
                        <i class="fas fa-plus"></i> Nueva impresora
                    </button>
                </div>
                <?php endif; ?>

                <div class="printer-toolbar-fixed">
                    <div class="crud-filters-panel">
                        <div class="search-container filter-search">
                            <i class="fas fa-search"></i>
                            <input type="text" id="searchPrinter" class="search-input" onkeyup="filterPrinters()" placeholder="Filtrar por HH, IP o serie...">
                        </div>
                    </div>

                    <div class="printer-actions-fixed">
                        <button type="button" id="btnPDFListadoGeneral" onclick="abrirModalInformeImpresoras()" class="btn-top-simple btn-listado-pdf" title="Descargar PDF del listado general o por sucursal">
                            <i class="fas fa-file-pdf"></i> Descargar PDF
                        </button>
                        <div class="refresh-status-slot">
                            <button id="btnActualizarDatos" onclick="refrescarTodoElToner()" class="btn-top-simple" title="Actualizar tóner y contadores en tiempo real">
                                <i class="fas fa-sync-alt"></i> Actualizar datos
                            </button>
                            <div id="status-carga" style="display: none; background: #111; color: #ffc107; padding: 0 14px; border-radius: 25px; font-size: 12px; font-weight: 900; border: 1px solid #ffc107; white-space: nowrap;">
                                <i class="fas fa-circle-notch fa-spin" style="color: #ffc107;"></i>
                                PROCESANDO: <span id="impresoras-completadas">0</span> / <span id="impresoras-totales">0</span>
                            </div>
                        </div>
                        <button id="btnFiltroCritico" onclick="toggleCriticos()" class="btn-filtro" title="Mostrar solo impresoras con tóner igual o menor a 50%">
                            <i class="fas fa-exclamation-triangle"></i> Tóner ≤ 50%
                        </button>
                    </div>
                </div>


                <div class="printer-list-scroll">
                    <table id="printerTable">
                    <thead>
                        <tr>
                            <?php /* Un dato por celda y una línea por celda, igual que en el
                                     listado de usuarios y de equipos. Las columnas angostas van
                                     en píxeles desde el CSS; el resto en porcentaje. */ ?>
                            <th class="col-num">#</th>
                            <th class="th-filter-col th-sucursal-filter" style="width:15%;">
                                <div>Sucursal</div>
                                <select id="sucursalFilter" class="column-filter" onchange="filterPrinters()" onclick="event.stopPropagation()">
                                    <option value="">Todas</option>
                                    <?php foreach($sucursales_unicas as $suc): ?>
                                        <option value="<?= htmlspecialchars($suc) ?>"><?= htmlspecialchars($suc) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </th>
                            <th style="width:17%;">Ubicación</th>
                            <th class="col-hh">HH</th>
                            <th class="col-ip">IP</th>
                            <th style="width:15%;">N° Serie</th>
                            <th style="width:11%;">Uso</th>
                            <th class="th-filter-col col-compra">
                                <div>Compra</div>
                                <select id="fechaFilter" class="column-filter" onchange="filterPrinters()" onclick="event.stopPropagation()">
                                    <option value="">Normal</option>
                                    <option value="fecha_antigua">Antigua a nueva</option>
                                    <option value="fecha_nueva">Nueva a antigua</option>
                                </select>
                            </th>
                            <th class="col-toner" style="cursor:pointer;" onclick="ordenarPorToner()">Tóner <i class="fas fa-sort"></i></th>
                            <th class="col-paginas-tiempo-real col-paginas">Páginas</th>
                            <th class="th-filter-col col-vida">
                                <div>Vida útil</div>
                                <select id="vidaFilter" class="column-filter" onchange="filterPrinters()" onclick="event.stopPropagation()">
                                    <option value="">Normal</option>
                                    <option value="vida_mayor">Mayor primero</option>
                                    <option value="vida_menor">Menor primero</option>
                                    <option value="vida_75">≥ 75%</option>
                                    <option value="vida_100">≥ 100%</option>
                                </select>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($impresoras as $idx => $imp): 
                            $nombre_mostrado = trim($imp['sucursal'] ?? '');
                            $ubicacion_fisica = trim($imp['ubicacion_fisica'] ?? '');
                            $es_casa_matriz = (stripos($nombre_mostrado, 'Casa Matriz') === 0);

                            if ($es_casa_matriz && $ubicacion_fisica !== '') {
                                // Para que no se corte como "Casa Matriz - Recepcio..."
                                // se muestra Casa Matriz como etiqueta y la ubicación como nombre principal.
                                $nombre_mostrado = $ubicacion_fisica;
                            }

                            $serie_mostrada = trim($imp['numero_serie'] ?? '');
                            $fecha_raw = trim($imp['fecha_compra'] ?? '');
                            $fecha_mostrada = 'Sin fecha';
                            $antiguedad_mostrada = '';
                            if ($fecha_raw !== '' && $fecha_raw !== '0000-00-00') {
                                try {
                                    $dt_compra = new DateTime($fecha_raw);
                                    $fecha_mostrada = $dt_compra->format('d-m-Y');
                                    $diff_compra = $dt_compra->diff(new DateTime());
                                    $antiguedad_mostrada = $diff_compra->y . ' años';
                                    if ($diff_compra->m > 0) $antiguedad_mostrada .= ', ' . $diff_compra->m . ' meses';
                                } catch (Exception $e) {
                                    $fecha_mostrada = $fecha_raw;
                                }
                            }

                            $contador_base = intval($imp['ultimo_contador'] ?? 0);
                            $meta_vida = intval($imp['vida_util_copias'] ?? 500000);
                            if ($meta_vida <= 0) $meta_vida = 500000;
                            $vida_pct = $contador_base > 0 ? round(($contador_base / $meta_vida) * 100) : 0;
                            $vida_color = $vida_pct >= 100 ? '#dc3545' : ($vida_pct >= 75 ? '#ffc107' : '#28a745');

                            $estado_cache_texto = trim((string)($imp['estado_cache'] ?? 'N/A'));
                            $toner_bg = '#6c757d';
                            $toner_text = '#fff';
                            $mostrar_pedir_toner = false;

                            if (is_numeric($estado_cache_texto)) {
                                $toner_num = intval($estado_cache_texto);

                                if ($toner_num >= 30 && $toner_num <= 50) {
                                    $toner_bg = '#ffc107';
                                    $toner_text = '#000';
                                    $mostrar_pedir_toner = true;
                                } elseif ($toner_num >= 0 && $toner_num <= 29) {
                                    $toner_bg = '#dc3545';
                                    $toner_text = '#fff';
                                    $mostrar_pedir_toner = true;
                                } elseif ($toner_num > 50) {
                                    $toner_bg = '#28a745';
                                    $toner_text = '#fff';
                                    $mostrar_pedir_toner = false;
                                }
                            }
                        ?>
                        <tr class="fila-impresora-click"
                            data-sucursal="<?= htmlspecialchars(stripos($imp['sucursal'], 'Casa Matriz') === 0 ? 'Casa Matriz' : $imp['sucursal']) ?>"
                            data-sucursal-real="<?= htmlspecialchars($imp['sucursal'] ?? '') ?>"
                            data-ubicacion="<?= htmlspecialchars($imp['ubicacion_fisica'] ?? '') ?>"
                            data-tipo="<?= htmlspecialchars($imp['tipo_uso'] ?? '') ?>"
                            data-modelo="<?= htmlspecialchars($imp['modelo'] ?? '') ?>"
                            data-mal-estado="<?= intval($imp['mal_estado'] ?? 0) ?>"
                            data-hh="<?= htmlspecialchars($imp['hh'] ?? '') ?>"
                            data-ip="<?= htmlspecialchars($imp['ip'] ?? '') ?>"
                            data-serie="<?= htmlspecialchars($imp['numero_serie'] ?? '') ?>"
                            data-fecha-compra="<?= htmlspecialchars($fecha_raw) ?>"
                            data-fecha="<?= htmlspecialchars($fecha_raw) ?>"
                            data-vida="<?= intval($vida_pct) ?>"
                            data-contador="<?= intval($contador_base) ?>"
                            data-promedio-6m="<?= intval($promedios_copias_6m[preg_replace('/\D+/', '', (string)($imp['hh'] ?? ''))] ?? 0) ?>"
                            onclick='cargarImpresoraDesdeFila(event, <?= json_encode($imp, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>)'
                            title="Click para cargar esta impresora en el formulario">
                            <?php
                                /* Una celda, un dato. Lo que no hay va en gris tenue, y lo que
                                   no alcanza a mostrarse queda en el tooltip de su celda. */
                                $vacioImp = '<span class="vacio">—</span>';
                                $sucursalFila = trim((string)($imp['sucursal'] ?? ''));
                                $hhFila = trim((string)($imp['hh'] ?? ''));
                                $ipFila = trim((string)($imp['ip'] ?? ''));
                                $usoFila = trim((string)($imp['tipo_uso'] ?? ''));
                                $modeloFila = trim((string)($imp['modelo'] ?? ''));
                            ?>
                            <td class="col-num"><?= (int)$idx + 1 ?></td>

                            <td title="<?= htmlspecialchars($sucursalFila) ?>">
                                <?= $sucursalFila !== '' ? '<b>' . htmlspecialchars($sucursalFila) . '</b>' : $vacioImp ?>
                            </td>

                            <td title="<?= htmlspecialchars($ubicacion_fisica) ?><?= $modeloFila !== '' ? ' · ' . htmlspecialchars($modeloFila) : '' ?>">
                                <?= $ubicacion_fisica !== '' ? htmlspecialchars($ubicacion_fisica) : $vacioImp ?>
                                <?php if(!empty($imp['mal_estado'])): ?>
                                    <i class="fas fa-triangle-exclamation icono-extra icono-malo" title="Marcada en mal estado"></i>
                                <?php endif; ?>
                            </td>

                            <td class="col-hh" title="HH <?= htmlspecialchars($hhFila) ?>">
                                <?php if ($hhFila !== ''): ?>
                                    <span class="mono"><?= htmlspecialchars($hhFila) ?></span>
                                    <i class="fas fa-copy copy-icon" onclick="copiarHH('<?= htmlspecialchars($hhFila) ?>', this)" title="Copiar HH"></i>
                                    <span class="copy-msg">Copiado</span>
                                <?php else: ?>
                                    <?= $vacioImp ?>
                                <?php endif; ?>
                            </td>

                            <td class="col-ip" title="<?= htmlspecialchars($ipFila) ?>">
                                <?= $ipFila !== ''
                                    ? '<a class="mono" href="http://' . htmlspecialchars($ipFila) . '/web/guest/es/websys/webArch/mainFrame.cgi" target="_blank">' . htmlspecialchars($ipFila) . '</a>'
                                    : $vacioImp ?>
                            </td>

                            <td title="<?= htmlspecialchars($serie_mostrada) ?>">
                                <?= $serie_mostrada !== '' ? '<span class="mono">' . htmlspecialchars($serie_mostrada) . '</span>' : $vacioImp ?>
                            </td>

                            <?php /* El uso va como texto, sin pastilla de color: son solo dos
                                     valores y con la pastilla la columna se veía cargada. */ ?>
                            <td title="<?= htmlspecialchars($usoFila) ?>">
                                <?= $usoFila !== '' ? htmlspecialchars($usoFila) : $vacioImp ?>
                            </td>

                            <td class="col-compra" title="<?= htmlspecialchars($fecha_mostrada) ?><?= $antiguedad_mostrada !== '' ? ' · ' . htmlspecialchars($antiguedad_mostrada) : '' ?>">
                                <?= $fecha_raw !== '' && $fecha_raw !== '0000-00-00' ? htmlspecialchars($fecha_mostrada) : $vacioImp ?>
                            </td>

                            <td class="col-toner"><?= !empty($imp['ip']) ? '<span class="badge toner-badge" data-id="'.$imp['id'].'" data-ip="'.$imp['ip'].'" data-hh="'.$imp['hh'].'" style="background-color: '.$toner_bg.'; color:'.$toner_text.';">'.htmlspecialchars($estado_cache_texto).'</span>' : '<span class="badge" style="background-color:#e9edf2; color:#94a3b8;">N/A</span>' ?></td>

                            <td class="td-paginas-tiempo-real col-paginas" title="Páginas en tiempo real">
                                <?php if (!empty($imp['ip'])): ?>
                                    <span class="contador-num" id="contador-<?= intval($imp['id']) ?>" data-raw="<?= intval($contador_base) ?>"><?= $contador_base > 0 ? number_format($contador_base, 0, ',', '.') : '---' ?></span>
                                    <i class="fas fa-copy copy-icon copy-contador-icon"
                                       title="Copiar páginas para pedir tóner"
                                       onclick="copiarContadorTiempoReal(event, <?= intval($imp['id']) ?>)"></i>
                                <?php else: ?>
                                    <?= $vacioImp ?>
                                <?php endif; ?>
                            </td>

                            <?php /* La barra queda de una línea: el porcentaje con su color y el
                                     avance como una barrita fina al lado. */ ?>
                            <td class="col-vida vida-mini" data-id="<?= intval($imp['id']) ?>" data-meta="<?= intval($meta_vida) ?>" data-contador-sistema="<?= intval($contador_base) ?>"
                                title="<?= $vida_pct ?>% de la meta (<?= number_format($meta_vida, 0, ',', '.') ?>) · último cierre <?= $contador_base > 0 ? number_format($contador_base, 0, ',', '.') : 'sin cierre' ?>">
                                <b style="color:<?= $vida_color ?>"><?= $vida_pct ?>%</b>
                                <span class="vida-bar"><span style="width:<?= min($vida_pct, 100) ?>%; background:<?= $vida_color ?>"></span></span>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                    </table>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!$embed_impresora): ?>
    <?php /*
       LA FICHA DE LA IMPRESORA
       Se aprieta una fila y entra este panel por la derecha, igual que en usuarios
       y equipos. Los datos ya vienen con la fila, así que no se pide nada al
       servidor. Guarda por el mismo POST de siempre.
    */ ?>
    <aside id="panelImpresora" class="panel-impresora" aria-hidden="true">
        <div class="panel-imp-head">
            <div class="panel-imp-quien">
                <span class="panel-imp-icono"><i class="fas fa-print"></i></span>
                <div>
                    <h2 id="impFichaNombre">Ficha de la impresora</h2>
                    <span class="sub" id="impFichaSub"></span>
                    <div class="imp-acciones-cabecera">
                        <button type="button" class="imp-accion-cabecera" id="impFichaAnalisis" onclick="analisisDesdeLaFichaImpresora()">
                            <i class="fas fa-chart-pie"></i> Ver análisis
                        </button>
                        <button type="button" class="imp-accion-cabecera" id="impFichaToner" onclick="pedirTonerDesdeLaFichaImpresora()">
                            <i class="fas fa-fill-drip"></i> Pedir tóner
                        </button>
                        <button type="button" class="imp-accion-cabecera borrar" id="impFichaBorrar" onclick="eliminarDesdeLaFichaImpresora()">
                            <i class="fas fa-trash"></i> Eliminar impresora
                        </button>
                    </div>
                </div>
            </div>
            <button type="button" class="panel-imp-cerrar" onclick="cerrarFichaImpresora()" title="Cerrar la ficha (Esc)">&times;</button>
        </div>

        <form action="impresoras.php" method="POST" id="formFichaImpresora" onsubmit="return confirmarGuardarFichaImpresora(event)">
            <input type="hidden" name="id" id="impf_id">
            <?php /* El guardado escribe siempre las mismas diez columnas, así que
                     todas tienen que viajar: las que no se editan van escondidas
                     para no perderlas. */ ?>
            <input type="hidden" name="mal_estado" id="impf_mal_estado" value="0">

            <div class="panel-imp-cuerpo" id="impPanelCuerpo"></div>

            <div class="panel-imp-pie">
                <button type="submit" class="btn-imp-guardar">Guardar cambios</button>
                <button type="button" class="btn-imp-cancelar" onclick="cerrarFichaImpresora()">Cancelar cambios</button>
            </div>
        </form>
    </aside>
    <?php endif; ?>





    <!-- MODAL MAPA CASA MATRIZ -->
    <div id="modalMapaCasaMatriz" class="modal-mapa-casa" onclick="cerrarMapaCasaMatriz(event)">
        <div class="modal-mapa-caja" onclick="event.stopPropagation()">
            <div class="modal-mapa-head">
                <div>
                    <h2><i class="fas fa-map-location-dot"></i> Mapa Casa Matriz</h2>
                    <span id="mapaCasaTitulo">Plano de ubicación de impresoras</span>
                </div>
                <button type="button" class="btn-cerrar-mapa" onclick="cerrarMapaCasaMatriz()">&times;</button>
            </div>
            <div class="modal-mapa-body">
                <img src="img/mapa_casa_matriz.png" alt="Mapa Casa Matriz">
            </div>
        </div>
    </div>

    <!-- MODAL CONFIRMAR GUARDADO -->
    <div id="modalConfirmGuardar" class="modal-save-center">
        <div class="modal-save-box">
            <div class="modal-save-icon">
                <i class="fas fa-floppy-disk"></i>
            </div>
            <h2>¿Guardar cambios?</h2>
            <p id="saveConfirmText">
                Revisa bien los datos antes de guardar en el maestro de impresoras.
            </p>
            <div class="save-selected-info" id="saveSelectedInfo">
                Impresora seleccionada
            </div>
            <div class="modal-save-actions">
                <button type="button" class="btn-cancel-save" onclick="cerrarConfirmacionGuardar()">Cancelar</button>
                <button type="button" class="btn-confirm-save" onclick="enviarFormularioConfirmado()">
                    <i class="fas fa-check"></i> Sí, guardar
                </button>
            </div>
        </div>
    </div>

    <!-- MODAL CONFIRMAR ELIMINACIÓN -->
    <div id="modalConfirmEliminar" class="modal-delete-center">
        <div class="modal-delete-box">
            <div class="modal-delete-icon">
                <i class="fas fa-triangle-exclamation"></i>
            </div>
            <h2>¿Eliminar impresora?</h2>
            <p>
                Esta acción eliminará el registro seleccionado del maestro de impresoras.
            </p>
            <div class="delete-selected-info" id="deleteSelectedInfo">
                Sin impresora seleccionada
            </div>
            <div class="modal-delete-actions">
                <button type="button" class="btn-cancel-delete" onclick="cerrarConfirmacionEliminar()">Cancelar</button>
                <a href="#" id="confirmDeleteLink" class="btn-confirm-delete">
                    <i class="fas fa-trash"></i> Sí, eliminar
                </a>
            </div>
        </div>
    </div>

    <!-- MODAL COTIZACIÓN DE RENOVACIÓN -->
    <div id="modalCotizacion" onclick="cerrarModalCotizacion(event)">
        <div class="modal-cot-box" onclick="event.stopPropagation()">
            <div class="modal-cot-head">
                <div>
                    <h2><i class="fas fa-calculator"></i> Cotización proyectada de renovación</h2>
                    <p>Completa el modelo nuevo y el valor unitario por cada impresora crítica. La lista coincide con el PDF de críticas y se guarda para usarla después en ese PDF.</p>
                </div>
                <button type="button" class="modal-cot-close" onclick="cerrarModalCotizacion()">&times;</button>
            </div>
            <div class="modal-cot-body">
                <div id="cotizacionRenovacionContenido">
                    <div class="cotizacion-vacio">Calculando impresoras críticas...</div>
                </div>
                <div class="modal-cot-toolbar">
                    <div class="modal-cot-total">
                        Total estimado
                        <b id="cotizacionTotalGlobal">$0</b>
                    </div>
                    <div class="modal-cot-actions">
                        <button type="button" class="btn-cot-cerrar" onclick="cerrarModalCotizacion()">
                            Cancelar
                        </button>
                        <button type="button" class="btn-cot-guardar" onclick="guardarCotizacionRenovacion(); alert('Valores de cotización guardados. Ahora el PDF de críticas usará estos datos.');">
                            <i class="fas fa-save"></i> Guardar valores
                        </button>
                        <button type="button" class="btn-cot-pdf" onclick="guardarCotizacionRenovacion(); cerrarModalCotizacion(); abrirModalInformeImpresoras(); setTimeout(function(){ generarInformeDetalladoSucursal('criticas'); }, 150);">
                            <i class="fas fa-file-pdf"></i> PDF críticas
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- MODAL CONFIRMAR QUITAR DE COTIZACIÓN -->
    <div id="modalConfirmQuitarCotizacion" onclick="cerrarConfirmacionQuitarCotizacion(event)">
        <div class="confirm-quitar-cot-box" onclick="event.stopPropagation()">
            <div class="confirm-quitar-cot-icon">
                <i class="fas fa-triangle-exclamation"></i>
            </div>
            <h2>¿Quitar impresora?</h2>
            <p>Esta impresora saldrá de la cotización y del PDF de críticas cuando guardes los valores.</p>
            <div class="confirm-quitar-cot-info" id="confirmQuitarCotizacionInfo">
                Impresora seleccionada
            </div>
            <div class="confirm-quitar-cot-actions">
                <button type="button" class="btn-cancelar-quitar-cot" onclick="cerrarConfirmacionQuitarCotizacion()">Cancelar</button>
                <button type="button" class="btn-confirmar-quitar-cot" onclick="confirmarQuitarCotizacion()">
                    <i class="fas fa-xmark"></i> Sí, quitar
                </button>
            </div>
        </div>
    </div>

    <!-- MODAL INFORME DETALLADO POR SUCURSAL -->
    <div id="modalInformeSucursal" class="modal-informe-center">
        <div class="modal-informe-box">
            <div class="modal-informe-head">
                <div>
                    <h2><i class="fas fa-file-pdf"></i> Descargar informes PDF</h2>
                    <p>Selecciona una sucursal o deja “Todas las sucursales”. Puedes generar el PDF del listado general o el PDF separado de impresoras críticas.</p>
                </div>
                <button type="button" class="btn-cerrar-informe" onclick="cerrarModalInformeImpresoras()">&times;</button>
            </div>

            <div class="informe-form-row">
                <label>Sucursal a informar</label>
                <select id="informeSucursalSelect" class="informe-select">
                    <option value="">Todas las sucursales</option>
                    <?php foreach($sucursales_unicas as $suc): ?>
                        <option value="<?= htmlspecialchars($suc) ?>"><?= htmlspecialchars($suc) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="informe-form-row">
                <label>Título opcional</label>
                <input type="text" id="informeTituloExtra" class="informe-input" placeholder="Ej: Revisión mensual, renovación, auditoría...">
            </div>

            <div class="informe-hint">
                El informe toma el <b>contador real</b> que se ve en pantalla. Si una máquina queda Offline, usa el <b>último contador registrado</b> en el sistema. Para datos frescos, primero presiona <b>Actualizar datos</b> y luego descarga el PDF.
            </div>

            <div class="informe-actions">
                <button type="button" class="btn-informe-cancel" onclick="cerrarModalInformeImpresoras()">Cancelar</button>
                <button type="button" class="btn-informe-generar" onclick="generarInformeDetalladoSucursal('general')">
                    <i class="fas fa-file-pdf"></i> PDF listado general
                </button>
                <button type="button" class="btn-informe-generar" onclick="generarInformeDetalladoSucursal('criticas')">
                    <i class="fas fa-file-pdf"></i> PDF críticas
                </button>
            </div>
        </div>
    </div>

    <!-- MODAL DE ANÁLISIS DE VIDA ÚTIL -->
    <div id="modalAnalisis" class="modal">
        <div class="modal-content" id="printContent">
            <div class="modal-header">
                <div style="display: flex; align-items: center; gap: 15px;">
                    <i class="fas fa-print" style="font-size: 30px; color: #ffc107;"></i>
                    <div>
                        <h2 id="m_sucursal" style="margin: 0; font-size: 20px;">Sucursal</h2>
                        <span id="m_hh" style="font-size: 14px; color: #aaa;">HH: 00000 | IP: 0.0.0.0</span>
                    </div>
                </div>
                <div>
                    <button onclick="exportarReportePDF()" class="btn-guardar" style="margin-right: 15px; font-size: 12px; padding: 8px 15px; width:auto; display:inline-block;"><i class="fas fa-download"></i> Guardar Reporte PDF</button>
                    <span class="close-modal" onclick="cerrarAnalisis()">&times;</span>
                </div>
            </div>
            
            <div class="modal-body">
                <div class="analisis-grid">
                    <div class="analisis-box">
                        <h3 style="color: #000; font-size: 15px; border-bottom: 2px solid #ffc107; padding-bottom: 8px; margin-bottom: 15px;">
                            <i class="fas fa-tachometer-alt"></i> Ciclo de Vida (Dimacofi)
                        </h3>
                        <p style="font-size: 12px; color: #666; margin-bottom: 10px;">Límite sugerido por el proveedor: <b>500.000 páginas</b>.</p>
                        
                        <div style="display: flex; justify-content: space-between; font-weight: bold; font-size: 22px; color: #000;">
                            <span id="m_impresiones">0</span> <span style="font-size:12px; align-self:flex-end; color:#888;">Páginas Impresas</span>
                        </div>
                        
                        <div class="progreso-vida">
                            <div id="m_barra_vida" class="progreso-barra" style="width: 0%; background: #28a745;"></div>
                        </div>
                        <div style="text-align: right; font-size: 11px; font-weight: bold; color: #555; margin-top: 5px;" id="m_porcentaje">0% de desgaste</div>
                    </div>

                    <div class="analisis-box">
                        <h3 style="color: #000; font-size: 15px; border-bottom: 2px solid #ffc107; padding-bottom: 8px; margin-bottom: 15px;">
                            <i class="fas fa-tools"></i> Historial de Tickets Técnicos
                        </h3>
                        <div id="m_tickets_content"></div>
                    </div>
                </div>

                <h3 style="color: #000; font-size: 16px;"><i class="fas fa-robot"></i> Recomendación del Sistema</h3>
                <div id="m_diagnostico"></div>
                
            </div>
        </div>
    </div>

    <script>
        const baseTickets = <?= json_encode($tickets_hh) ?>;
        const promediosCopias6M = <?= json_encode($promedios_copias_6m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
        const detallePromediosCopias6M = <?= json_encode($detalle_promedios_copias_6m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
        const maxModeloMensual = <?= intval($meta_dimacofi_mensual) ?>;
        const LIMITE_DIMACOFI = 500000;
        
        let mostrarSoloCriticos = false;
        
        function toggleCriticos() {
            mostrarSoloCriticos = !mostrarSoloCriticos;
            let btn = document.getElementById("btnFiltroCritico");
            if(mostrarSoloCriticos) btn.classList.add("activo");
            else btn.classList.remove("activo");
            filterPrinters();
        }

        function filterPrinters() {
            const textoBuscado = (document.getElementById("searchPrinter")?.value || "").toLowerCase().trim();
            const sucursalSeleccionada = (document.getElementById("sucursalFilter")?.value || "").toLowerCase().trim();
            const fechaOrden = document.getElementById("fechaFilter")?.value || "";
            const vidaOrden = document.getElementById("vidaFilter")?.value || "";

            const tbody = document.querySelector("#printerTable tbody");
            if (!tbody) return;

            let filas = Array.from(tbody.querySelectorAll("tr"));

            filas.forEach(tr => {
                const sucursalFila = (tr.dataset.sucursal || "").toLowerCase().trim();
                const textoFila = tr.innerText.toLowerCase();

                const badge = tr.querySelector(".toner-badge");
                const tonerVal = badge ? badge.innerText : "";

                let cumpleSucursal = true;
                if (sucursalSeleccionada !== "") {
                    if (sucursalSeleccionada === "casa matriz") {
                        cumpleSucursal = sucursalFila === "casa matriz" || textoFila.includes("casa matriz");
                    } else {
                        cumpleSucursal = sucursalFila.includes(sucursalSeleccionada) || textoFila.includes(sucursalSeleccionada);
                    }
                }

                const cumpleTexto = textoBuscado === "" || textoFila.includes(textoBuscado);

                let cumpleTonerCritico = true;
                if (mostrarSoloCriticos) {
                    if (tonerVal.includes("%")) {
                        const num = parseInt(tonerVal.replace("%", ""), 10);
                        cumpleTonerCritico = num <= 50;
                    } else {
                        cumpleTonerCritico = false;
                    }
                }

                const vida = parseInt(tr.dataset.vida || "0", 10);
                let cumpleVida = true;
                if (vidaOrden === "vida_75") cumpleVida = vida >= 75;
                if (vidaOrden === "vida_100") cumpleVida = vida >= 100;

                tr.style.display = (cumpleSucursal && cumpleTexto && cumpleTonerCritico && cumpleVida) ? "" : "none";
            });

            const visibles = filas.filter(tr => tr.style.display !== "none");
            const ocultas = filas.filter(tr => tr.style.display === "none");

            if (fechaOrden === "fecha_antigua" || fechaOrden === "fecha_nueva") {
                visibles.sort((a, b) => {
                    const fa = Date.parse(a.dataset.fecha || "") || 0;
                    const fb = Date.parse(b.dataset.fecha || "") || 0;
                    return fechaOrden === "fecha_antigua" ? fa - fb : fb - fa;
                });
            }

            if (vidaOrden === "vida_mayor" || vidaOrden === "vida_menor") {
                visibles.sort((a, b) => {
                    const va = parseInt(a.dataset.vida || "0", 10);
                    const vb = parseInt(b.dataset.vida || "0", 10);
                    return vidaOrden === "vida_mayor" ? vb - va : va - vb;
                });
            }

            visibles.concat(ocultas).forEach(tr => tbody.appendChild(tr));
        }


        const criticasPDFData = <?= json_encode($impresoras_criticas_panel, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>;
        const ordenSucursalesPDF = <?= json_encode($sucursales_orden_pdf, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>;

        function claveOrdenSucursalPDF(valor) {
            let txt = String(valor || '').trim().toLowerCase();
            txt = txt.normalize('NFD').replace(/[\u0300-\u036f]/g, '');
            if (txt.startsWith('casa matriz')) return 'santiago';
            return txt.replace(/\s+/g, ' ');
        }

        function ordenSucursalPDF(valor) {
            const key = claveOrdenSucursalPDF(valor);
            if (Object.prototype.hasOwnProperty.call(ordenSucursalesPDF || {}, key)) {
                return parseInt(ordenSucursalesPDF[key], 10) || 9999;
            }
            return 9999;
        }

        function compararSucursalNombrePDF(a, b) {
            const oa = ordenSucursalPDF(a);
            const ob = ordenSucursalPDF(b);
            if (oa !== ob) return oa - ob;
            return String(a || '').localeCompare(String(b || ''), 'es', { sensitivity: 'base', numeric: true });
        }

        function compararItemsInformePDF(a, b) {
            const nombreA = a && a.nombre ? a.nombre : '';
            const nombreB = b && b.nombre ? b.nombre : '';
            const os = compararSucursalNombrePDF(nombreA, nombreB);
            if (os !== 0) return os;
            return String((a && a.hh) || '').localeCompare(String((b && b.hh) || ''), 'es', { numeric: true });
        }

        function escaparHTML(valor) {
            return String(valor ?? '')
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#039;');
        }

        function nombreCriticaPDF(item) {
            let suc = item.sucursal || 'Sin sucursal';
            let ubi = item.ubicacion_fisica || '';

            if (suc.toLowerCase().startsWith('casa matriz') && ubi.trim() !== '') {
                return 'Casa Matriz - ' + ubi;
            }

            return suc;
        }


        function abrirModalInformeImpresoras() {
            const modal = document.getElementById('modalInformeSucursal');
            const selectInforme = document.getElementById('informeSucursalSelect');
            const sucursalActual = document.getElementById('sucursalFilter')?.value || '';
            if (selectInforme) selectInforme.value = sucursalActual;
            if (modal) modal.style.display = 'flex';
        }

        function cerrarModalInformeImpresoras() {
            const modal = document.getElementById('modalInformeSucursal');
            if (modal) modal.style.display = 'none';
        }

        function normalizarSucursalInforme(valor) {
            const txt = String(valor || '').trim().toLowerCase();
            if (txt.startsWith('casa matriz')) return 'casa matriz';
            return txt;
        }

        function fechaCompraInforme(raw) {
            raw = String(raw || '').trim();
            if (!raw || raw === '0000-00-00') return 'Sin fecha';
            const p = raw.split('-');
            if (p.length === 3 && p[0].length === 4) return `${p[2]}-${p[1]}-${p[0]}`;
            return raw;
        }

        function antiguedadCompraInforme(raw) {
            raw = String(raw || '').trim();
            if (!raw || raw === '0000-00-00') return 'Sin fecha';

            let fechaCompra = null;
            const p = raw.split(/[\/-]/);

            if (p.length === 3) {
                // Formato BD: yyyy-mm-dd
                if (p[0].length === 4) {
                    fechaCompra = new Date(parseInt(p[0], 10), parseInt(p[1], 10) - 1, parseInt(p[2], 10));
                }
                // Formato visual: dd-mm-yyyy o dd/mm/yyyy
                else if (p[2].length === 4) {
                    fechaCompra = new Date(parseInt(p[2], 10), parseInt(p[1], 10) - 1, parseInt(p[0], 10));
                }
            }

            if (!fechaCompra || isNaN(fechaCompra.getTime())) return 'Sin fecha';

            const hoy = new Date();
            let años = hoy.getFullYear() - fechaCompra.getFullYear();
            let meses = hoy.getMonth() - fechaCompra.getMonth();

            if (hoy.getDate() < fechaCompra.getDate()) meses--;
            if (meses < 0) {
                años--;
                meses += 12;
            }
            if (años < 0) return 'Fecha futura';

            const partes = [];
            if (años > 0) partes.push(años + ' ' + (años === 1 ? 'año' : 'años'));
            if (meses > 0) partes.push(meses + ' ' + (meses === 1 ? 'mes' : 'meses'));
            if (!partes.length) return 'Menos de 1 mes';
            return partes.join(', ');
        }

        function timestampFechaTicketInforme(fecha) {
            fecha = String(fecha || '').trim();
            if (!fecha || fecha.toLowerCase() === 'sin fecha') return 0;
            fecha = fecha.split(' ')[0];
            const p = fecha.split(/[\/-]/);
            if (p.length === 3) {
                if (p[2].length === 4) return new Date(`${p[2]}-${p[1]}-${p[0]}T00:00:00`).getTime() || 0;
                if (p[0].length === 4) return new Date(`${p[0]}-${p[1]}-${p[2]}T00:00:00`).getTime() || 0;
            }
            return new Date(fecha).getTime() || 0;
        }

        function ticketsInformePorHH(hh) {
            const lista = baseTickets && baseTickets[hh] ? baseTickets[hh] : [];
            const limite60 = Date.now() - (60 * 24 * 60 * 60 * 1000);
            const tickets60 = [];

            lista.forEach(t => {
                const ts = timestampFechaTicketInforme(t.fecha || '');
                if (ts && ts >= limite60) {
                    tickets60.push({ ...t, ts });
                }
            });

            tickets60.sort((a, b) => b.ts - a.ts);

            return {
                total: lista.length,
                ult60: tickets60.length,
                fechas60: tickets60.map(t => t.fecha || 'Sin fecha')
            };
        }

        function nombreImpresoraInforme(tr) {
            const sucursalReal = String(tr.dataset.sucursalReal || tr.dataset.sucursal || '').trim();
            const ubicacion = String(tr.dataset.ubicacion || '').trim();
            if (normalizarSucursalInforme(sucursalReal) === 'casa matriz' && ubicacion !== '') {
                return 'Casa Matriz - ' + ubicacion;
            }
            return sucursalReal || 'Sin sucursal';
        }

        function obtenerContadorTiempoRealInforme(tr) {
            const span = tr.querySelector('.contador-num');
            if (!span) return 0;
            const raw = String(span.getAttribute('data-raw') || span.textContent || '').replace(/\./g, '').replace(/[^0-9]/g, '').trim();
            return raw ? parseInt(raw, 10) : 0;
        }

        function estadoInformeImpresora(vida, tickets60, ticketsTotal, contadorTiempoReal) {
            if (vida >= 100) return 'Reemplazo urgente';
            if (vida >= 90 || tickets60 >= 2 || ticketsTotal >= 20) return 'Atención alta';
            if (vida >= 75 || ticketsTotal >= 10) return 'Seguimiento';
            return 'Operativa';
        }

        function motivoInformeImpresora(vida, tickets60, ticketsTotal, contadorSistema, contadorTiempoReal) {
            const motivos = [];
            if (vida >= 100) motivos.push('vida útil superada');
            else if (vida >= 90) motivos.push('vida útil sobre 90%');
            else if (vida >= 75) motivos.push('vida útil sobre 75%');
            if (tickets60 > 0) motivos.push(`${tickets60} visitas en 60 días`);
            if (ticketsTotal > 0) motivos.push(`${ticketsTotal} tickets totales`);
            if (contadorTiempoReal && contadorSistema && contadorTiempoReal < contadorSistema) motivos.push('contador real menor al registrado');
            return motivos.length ? motivos.join(' · ') : 'sin alertas críticas visibles';
        }

        function requiereCambioInforme(vida, tickets60, ticketsTotal, promedio, malEstado, contadorActual) {
            // Regla manual: si soporte marca la impresora en mal estado,
            // siempre debe aparecer como "Requiere cambio" en el listado/PDF.
            if (malEstado) return 'Requiere cambio';

            // Si no hay consumo en historial, pero la impresora ya tiene contador real/registrado,
            // no se muestra como "Sin uso 6m" porque puede haber empezado a usarse recién
            // y todavía no existe consumo mensual cargado en historial_contadores.
            const tieneContadorActual = parseInt(contadorActual || '0', 10) > 0;
            if (promedio && (promedio.sinUsoUltimos6 || (promedio.tieneDetalle && !promedio.valor)) && !tieneContadorActual) {
                return 'Sin uso 6m';
            }

            return (vida >= 90 || tickets60 >= 2 || ticketsTotal >= 10) ? 'Requiere cambio' : 'No requiere cambio';
        }

        function claseCambioInforme(texto) {
            if (texto === 'Requiere cambio') return 'cambio si';
            if (texto === 'Sin uso 6m') return 'cambio sin-uso';
            return 'cambio no';
        }

        function buscarLlavePromedioHH(hh) {
            const hhNorm = String(hh || '').replace(/\D+/g, '');
            if (!hhNorm) return '';

            const candidatos = [
                hhNorm,
                String(parseInt(hhNorm, 10) || ''),
                hhNorm.replace(/^0+/, '')
            ].filter(Boolean);

            for (const k of candidatos) {
                if (promediosCopias6M && Object.prototype.hasOwnProperty.call(promediosCopias6M, k)) return k;
            }

            // Respaldo: busca coincidencia flexible por si en historial_contadores el HH quedó
            // con prefijo, ceros o un formato distinto. La coincidencia por sufijo se acepta
            // solamente cuando encuentra una sola llave, para no mezclar impresoras.
            const keys = Object.keys(promediosCopias6M || {});
            const exacta = keys.find(k => String(k).replace(/\D+/g, '') === hhNorm);
            if (exacta) return exacta;

            const flexibles = keys.filter(k => {
                const limpio = String(k).replace(/\D+/g, '');
                return limpio && (limpio.endsWith(hhNorm) || hhNorm.endsWith(limpio));
            });
            if (flexibles.length === 1) return flexibles[0];

            const sufijo5 = hhNorm.length >= 5 ? hhNorm.slice(-5) : '';
            if (sufijo5) {
                const porSufijo5 = keys.filter(k => String(k).replace(/\D+/g, '').endsWith(sufijo5));
                if (porSufijo5.length === 1) return porSufijo5[0];
            }

            return '';
        }

        function promedioCopiasInforme(tr, hh) {
            const hhNorm = String(hh || '').replace(/\D+/g, '');
            const llave = buscarLlavePromedioHH(hhNorm);
            const detalle = llave && detallePromediosCopias6M && detallePromediosCopias6M[llave] ? detallePromediosCopias6M[llave] : {};
            const desdeData = parseInt(tr.dataset.promedio6m || '0', 10) || 0;
            const desdeObjeto = llave ? (parseInt(promediosCopias6M[llave] || '0', 10) || 0) : 0;
            const valor = desdeData > 0 ? desdeData : desdeObjeto;
            const maxModelo = parseInt(detalle.max_modelo_mensual || maxModeloMensual || '16600', 10) || 16600;
            const tieneDetalle = !!(llave && detallePromediosCopias6M && Object.prototype.hasOwnProperty.call(detallePromediosCopias6M, llave));
            return {
                valor: valor,
                meta: maxModelo,
                diferencia: valor ? (valor - maxModelo) : 0,
                meses: parseInt(detalle.meses_usados || '0', 10) || 0,
                sinUsoUltimos6: parseInt(detalle.sin_uso_ultimos_6 || '0', 10) === 1,
                ultimoUso: String(detalle.ultimo_uso || ''),
                tieneDetalle: tieneDetalle
            };
        }


        function normalizarModeloInforme(modelo) {
            return String(modelo || '')
                .toUpperCase()
                .replace(/RICOH/g, '')
                .replace(/\s+/g, ' ')
                .trim();
        }

        function normalizarModeloParaCotizacion(modelo) {
            let m = normalizarModeloInforme(modelo)
                .replace(/\s+/g, ' ')
                .trim();

            // Para cotización se agrupan las variantes eléctricas como el mismo modelo base.
            // Ej: "IM 550F 220V" y "IM 550F 220 V" quedan como "IM 550F".
            if (m.includes('IM 550') || m.includes('IM550')) return 'IM 550F';
            if (m.includes('MP 501') || m.includes('MP501') || m.includes('501 SPF') || m.includes('501SPF')) return 'MP 501 SPF';

            return m || 'Modelo no definido';
        }

        // Alias usado por el PDF de críticas para evitar error al generar el informe.
        function normalizarModeloCotizacion(modelo) {
            return normalizarModeloParaCotizacion(modelo);
        }

        function evaluacionModeloInforme(modelo) {
            const m = normalizarModeloInforme(modelo);
            if (!m) return { texto: 'Modelo no definido', clase: 'modelo-revisar' };

            // Línea MP 501: referencia comercial 2016; generación anterior frente a la familia IM.
            // Se deja corto para no agrandar el PDF.
            if (m.includes('MP 501') || m.includes('MP501') || m.includes('501 SPF') || m.includes('501SPF')) {
                return { texto: `${m} · 2016 · renovar`, clase: 'modelo-antiguo' };
            }

            // Línea IM 550: generación posterior, referencia comercial 2019.
            if (m.includes('IM 550') || m.includes('IM550')) {
                return { texto: `${m} · 2019 · actual`, clase: 'modelo-actual' };
            }

            return { texto: `${m} · evaluar`, clase: 'modelo-revisar' };
        }

        function textoPromedioCopiasInforme(promedio, contadorActual) {
            const contador = parseInt(contadorActual || '0', 10) || 0;

            // Si todavía no hay promedio mensual, pero ya existe contador, se muestra el último contador.
            // Esto evita que una impresora recién puesta en uso aparezca como "Sin uso 6m".
            if (contador > 0 && (!promedio || !promedio.valor || promedio.sinUsoUltimos6)) {
                return `<b>Últ. cont. ${contador.toLocaleString('es-CL')}</b><small>Sin prom. 6m</small>`;
            }

            if (!promedio || !promedio.tieneDetalle) return '<b>Sin historial</b>';
            if (promedio.sinUsoUltimos6) {
                const ultimo = promedio.ultimoUso ? `<small>Últ. uso: ${escaparHTML(promedio.ultimoUso)}</small>` : '<small>Sin uso registrado</small>';
                return `<b>Sin uso 6m</b>${ultimo}`;
            }
            if (!promedio.valor) return '<b>Sin uso 6m</b>';
            const valor = promedio.valor.toLocaleString('es-CL');
            const maxModelo = (promedio.meta || maxModeloMensual || 16600).toLocaleString('es-CL');
            const marcaSobre = promedio.valor > (promedio.meta || maxModeloMensual || 16600) ? ' · sobre' : '';
            return `<b>Prom. ${valor}/mes</b><small>Máx. modelo ${maxModelo}${marcaSobre}</small>`;
        }



        function obtenerDatosImpresorasInforme(filtroNormalizado) {
            const filas = Array.from(document.querySelectorAll('#printerTable tbody tr'));
            return filas
                .filter(tr => {
                    if (!filtroNormalizado) return true;
                    return normalizarSucursalInforme(tr.dataset.sucursal || tr.dataset.sucursalReal || '') === filtroNormalizado;
                })
                .map((tr, idx) => {
                    const hh = String(tr.dataset.hh || '').trim();
                    const fechaCompraRaw = String(tr.dataset.fechaCompra || tr.dataset.fecha || '').trim();
                    const contadorSistema = parseInt(tr.dataset.contador || '0', 10) || 0;
                    const contadorTiempoReal = obtenerContadorTiempoRealInforme(tr);
                    const contadorParaPDF = contadorTiempoReal > 0 ? contadorTiempoReal : contadorSistema;
                    const vida = parseInt(tr.dataset.vida || '0', 10) || 0;
                    const tk = ticketsInformePorHH(hh);
                    const promedio6m = promedioCopiasInforme(tr, hh);
                    const malEstado = String(tr.dataset.malEstado || '0') === '1';
                    const cambio = requiereCambioInforme(vida, tk.ult60, tk.total, promedio6m, malEstado, contadorParaPDF);

                    return {
                        idx: idx + 1,
                        nombre: nombreImpresoraInforme(tr),
                        sucursalGrupo: normalizarSucursalInforme(nombreImpresoraInforme(tr)) === 'casa matriz' ? 'Casa Matriz' : nombreImpresoraInforme(tr),
                        hh,
                        tipoUso: String(tr.dataset.tipo || '').trim() || 'Produccion',
                        tipoUsoCorto: String(tr.dataset.tipo || '').toLowerCase().includes('respaldo') ? 'RESPALDO' : 'PRODUCCION',
                        modelo: String(tr.dataset.modelo || '').trim(),
                        modeloCompacto: normalizarModeloInforme(String(tr.dataset.modelo || '').trim()),
                        modeloCotizacion: normalizarModeloParaCotizacion(String(tr.dataset.modelo || '').trim()),
                        evaluacionModelo: evaluacionModeloInforme(String(tr.dataset.modelo || '').trim()),
                        fechaCompraRaw,
                        antiguedadCompra: antiguedadCompraInforme(fechaCompraRaw),
                        contadorParaPDF,
                        vida,
                        tickets60: tk.ult60,
                        ticketsTotal: tk.total,
                        cambio,
                        malEstado,
                        promedio6m
                    };
                })
                .sort((a, b) => compararItemsInformePDF(a, b));
        }

        function normalizarClaveCotizacion(texto) {
            return String(texto || '')
                .toUpperCase()
                .normalize('NFD').replace(/[\u0300-\u036f]/g, '')
                .replace(/[^A-Z0-9]+/g, '_')
                .replace(/^_+|_+$/g, '') || 'SIN_DATO';
        }

        function claveCotizacionRenovacion(tipoUsoCorto, modeloCompacto) {
            return normalizarClaveCotizacion(tipoUsoCorto) + '__' + normalizarClaveCotizacion(modeloCompacto || 'MODELO_NO_DEFINIDO');
        }

        function claveCotizacionImpresora(item) {
            const hh = normalizarClaveCotizacion(item && item.hh ? item.hh : '');
            const nombre = normalizarClaveCotizacion(item && item.nombre ? item.nombre : '');
            const modelo = normalizarClaveCotizacion(item && (item.modeloCotizacion || item.modeloCompacto || item.modelo) ? (item.modeloCotizacion || item.modeloCompacto || item.modelo) : 'MODELO_NO_DEFINIDO');
            return 'IMP__' + (hh || nombre || 'SIN_HH') + '__' + modelo;
        }

        function leerCotizacionesRenovacionGuardadas() {
            try {
                return JSON.parse(localStorage.getItem('cotizacionRenovacionImpresoras') || '{}') || {};
            } catch (e) {
                return {};
            }
        }

        function guardarCotizacionesRenovacionGuardadas(data) {
            localStorage.setItem('cotizacionRenovacionImpresoras', JSON.stringify(data || {}));
        }

        function leerAjustesCotizacionRenovacion() {
            try {
                const raw = JSON.parse(localStorage.getItem('cotizacionRenovacionAjustes') || '{}') || {};
                return {
                    excluidas: raw.excluidas || {},
                    manuales: raw.manuales || {}
                };
            } catch (e) {
                return { excluidas: {}, manuales: {} };
            }
        }

        function guardarAjustesCotizacionRenovacion(ajustes) {
            localStorage.setItem('cotizacionRenovacionAjustes', JSON.stringify({
                excluidas: (ajustes && ajustes.excluidas) || {},
                manuales: (ajustes && ajustes.manuales) || {}
            }));
        }

        function obtenerKeyCotizacionItem(item) {
            return claveCotizacionImpresora(item || {});
        }

        function aplicarAjustesCriticasCotizacion(datos) {
            const listaDatos = Array.isArray(datos) ? datos : [];
            const ajustes = leerAjustesCotizacionRenovacion();
            const excluidas = ajustes.excluidas || {};
            const manuales = ajustes.manuales || {};
            const porKey = {};

            listaDatos.forEach(item => {
                porKey[obtenerKeyCotizacionItem(item)] = item;
            });

            const salida = [];
            const usadas = new Set();

            listaDatos.forEach(item => {
                const key = obtenerKeyCotizacionItem(item);
                if (item.cambio === 'Requiere cambio' && !excluidas[key]) {
                    salida.push({ ...item, cotizacionKey: key, agregadoManual: false });
                    usadas.add(key);
                }
            });

            Object.keys(manuales).forEach(key => {
                if (excluidas[key]) return;
                if (usadas.has(key)) return;
                const base = porKey[key];
                if (!base) return;
                salida.push({
                    ...base,
                    cambio: 'Requiere cambio',
                    cotizacionKey: key,
                    agregadoManual: true,
                    motivoManual: manuales[key].motivo || 'Agregada manualmente a cotización'
                });
                usadas.add(key);
            });

            return salida.sort((a, b) => compararItemsInformePDF(a, b));
        }

        let cotizacionKeyPendienteQuitar = '';

        function excluirImpresoraCotizacion(key) {
            guardarCotizacionRenovacion();
            cotizacionKeyPendienteQuitar = key;

            const modal = document.getElementById('modalConfirmQuitarCotizacion');
            if (modal && modal.parentElement !== document.body) {
                document.body.appendChild(modal);
            }
            const info = document.getElementById('confirmQuitarCotizacionInfo');
            const row = document.querySelector(`[data-cotizacion-row="${CSS.escape(key)}"]`);

            if (info) {
                let texto = 'Impresora seleccionada';
                if (row) {
                    const celdaImpresora = row.children && row.children[1] ? row.children[1].innerText.trim() : '';
                    const celdaTipo = row.children && row.children[2] ? row.children[2].innerText.trim() : '';
                    texto = celdaImpresora + (celdaTipo ? ' · ' + celdaTipo : '');
                }
                info.textContent = texto || 'Impresora seleccionada';
            }

            if (modal) modal.classList.add('show');
        }

        function cerrarConfirmacionQuitarCotizacion(event) {
            if (event && event.target && event.target.id !== 'modalConfirmQuitarCotizacion') return;
            const modal = document.getElementById('modalConfirmQuitarCotizacion');
            if (modal) modal.classList.remove('show');
            cotizacionKeyPendienteQuitar = '';
        }

        function confirmarQuitarCotizacion() {
            const key = cotizacionKeyPendienteQuitar;
            if (!key) {
                cerrarConfirmacionQuitarCotizacion();
                return;
            }

            const ajustes = leerAjustesCotizacionRenovacion();
            if (!ajustes.excluidas) ajustes.excluidas = {};
            ajustes.excluidas[key] = true;
            if (ajustes.manuales && ajustes.manuales[key]) delete ajustes.manuales[key];
            guardarAjustesCotizacionRenovacion(ajustes);
            cerrarConfirmacionQuitarCotizacion();
            renderTablaCotizacionRenovacion();
        }

        function restaurarExcluidasCotizacion() {
            guardarCotizacionRenovacion();
            const ajustes = leerAjustesCotizacionRenovacion();
            ajustes.excluidas = {};
            guardarAjustesCotizacionRenovacion(ajustes);
            renderTablaCotizacionRenovacion();
        }

        function agregarImpresoraManualCotizacion() {
            guardarCotizacionRenovacion();
            const select = document.getElementById('cotizacionManualSelect');
            const key = select ? select.value : '';
            if (!key) {
                alert('Selecciona una impresora para agregarla a la cotización.');
                return;
            }
            const ajustes = leerAjustesCotizacionRenovacion();
            if (!ajustes.manuales) ajustes.manuales = {};
            if (!ajustes.excluidas) ajustes.excluidas = {};
            ajustes.manuales[key] = { motivo: '' };
            delete ajustes.excluidas[key];
            guardarAjustesCotizacionRenovacion(ajustes);
            renderTablaCotizacionRenovacion();
        }

        function htmlPanelAgregarManualCotizacion(datos, keysActuales) {
            const ajustes = leerAjustesCotizacionRenovacion();
            const excluidasCount = Object.keys(ajustes.excluidas || {}).length;
            const manualesCount = Object.keys(ajustes.manuales || {}).length;
            const opciones = (datos || [])
                .filter(item => !keysActuales.has(obtenerKeyCotizacionItem(item)))
                .sort((a, b) => compararItemsInformePDF(a, b))
                .map(item => {
                    const key = obtenerKeyCotizacionItem(item);
                    const etiqueta = `${item.nombre || 'Sin sucursal'} | HH ${item.hh || 'N/A'} | ${item.tipoUsoCorto || ''} | ${item.modeloCompacto || item.modelo || 'Sin modelo'} | ${item.cambio || 'Operativa'}`;
                    return `<option value="${escaparHTML(key)}">${escaparHTML(etiqueta)}</option>`;
                }).join('');

            return `
                <div class="cotizacion-manual-panel">
                    <div>
                        <label>Agregar impresora a la cotización</label>
                        <select id="cotizacionManualSelect">
                            <option value="">— Seleccionar impresora registrada —</option>
                            ${opciones}
                        </select>
                    </div>
                    <button type="button" class="btn-cot-agregar-manual" onclick="agregarImpresoraManualCotizacion()">
                        <i class="fas fa-plus"></i> Agregar
                    </button>
                    <button type="button" class="btn-cot-restaurar" onclick="restaurarExcluidasCotizacion()">
                        Restaurar quitadas
                    </button>
                </div>
                <div class="cotizacion-info-ajustes">
                    ${manualesCount} agregada(s) extra · ${excluidasCount} quitada(s). Al guardar, el PDF críticas usará exactamente esta lista.
                </div>`;
        }


        function normalizarHHCotizacion(valor) {
            return String(valor || '').replace(/\D+/g, '').trim();
        }

        function detectarSeparadorCSV(linea) {
            const candidatos = [';', ',', '\t'];
            let mejor = ';';
            let max = -1;
            candidatos.forEach(sep => {
                const n = String(linea || '').split(sep).length;
                if (n > max) { max = n; mejor = sep; }
            });
            return mejor;
        }

        function parsearLineaCSV(linea, sep) {
            const out = [];
            let actual = '';
            let comillas = false;
            const s = String(linea || '');
            for (let i = 0; i < s.length; i++) {
                const c = s[i];
                if (c === '"') {
                    if (comillas && s[i + 1] === '"') { actual += '"'; i++; }
                    else comillas = !comillas;
                } else if (c === sep && !comillas) {
                    out.push(actual.trim());
                    actual = '';
                } else {
                    actual += c;
                }
            }
            out.push(actual.trim());
            return out;
        }

        function normalizarHeaderCSV(valor) {
            return String(valor || '')
                .toLowerCase()
                .normalize('NFD').replace(/[\u0300-\u036f]/g, '')
                .replace(/[^a-z0-9]+/g, '_')
                .replace(/^_+|_+$/g, '');
        }

        function buscarValorCSV(row, nombres) {
            for (const n of nombres) {
                if (Object.prototype.hasOwnProperty.call(row, n) && String(row[n] || '').trim() !== '') return String(row[n] || '').trim();
            }
            return '';
        }

        function importarCotizacionRenovacionCSV(input) {
            const file = input && input.files ? input.files[0] : null;
            if (!file) return;

            const reader = new FileReader();
            reader.onload = function(e) {
                const texto = String(e.target.result || '').replace(/^\uFEFF/, '');
                const lineas = texto.split(/\r?\n/).filter(l => l.trim() !== '');
                if (lineas.length < 2) {
                    alert('El CSV está vacío o no tiene filas para importar.');
                    input.value = '';
                    return;
                }

                const sep = detectarSeparadorCSV(lineas[0]);
                const headers = parsearLineaCSV(lineas[0], sep).map(normalizarHeaderCSV);
                const datos = obtenerDatosImpresorasInforme('');
                const criticas = aplicarAjustesCriticasCotizacion(datos);
                const porHH = {};
                criticas.forEach(item => {
                    const hh = normalizarHHCotizacion(item.hh);
                    if (hh) porHH[hh] = obtenerKeyCotizacionItem(item);
                });

                const guardadas = leerCotizacionesRenovacionGuardadas();
                let importadas = 0;
                let noEncontradas = 0;
                const ejemplosNoEncontrados = [];

                for (let i = 1; i < lineas.length; i++) {
                    const cols = parsearLineaCSV(lineas[i], sep);
                    const row = {};
                    headers.forEach((h, idx) => row[h] = cols[idx] || '');

                    const hh = normalizarHHCotizacion(buscarValorCSV(row, ['hh','h_h','identificador_hh','identificador','codigo_hh','impresora_hh']));
                    const modeloNuevo = buscarValorCSV(row, ['modelo_nuevo','cambiar_por','modelo_a_cotizar','modelo','equipo_nuevo','impresora_nueva']);
                    const valorTxt = buscarValorCSV(row, ['valor_unitario','valor_nuevo','valor','costo_unitario','precio','precio_unitario']);
                    const valor = parseValorCLP(valorTxt);

                    if (!hh) continue;
                    const key = porHH[hh];
                    if (!key) {
                        noEncontradas++;
                        if (ejemplosNoEncontrados.length < 5) ejemplosNoEncontrados.push(hh);
                        continue;
                    }
                    if (!guardadas[key]) guardadas[key] = {};
                    if (modeloNuevo) guardadas[key].modeloNuevo = modeloNuevo;
                    if (valor > 0) guardadas[key].valorUnitario = valor;
                    importadas++;
                }

                guardarCotizacionesRenovacionGuardadas(guardadas);
                renderTablaCotizacionRenovacion();
                input.value = '';

                let msg = 'Cotización importada: ' + importadas + ' impresora(s) actualizada(s) por HH.';
                if (noEncontradas > 0) msg += '\nNo se encontraron en la lista crítica: ' + noEncontradas + (ejemplosNoEncontrados.length ? '\nEjemplos HH: ' + ejemplosNoEncontrados.join(', ') : '');
                alert(msg);
            };
            reader.readAsText(file, 'UTF-8');
        }

        function parseValorCLP(valor) {
            const limpio = String(valor || '').replace(/\./g, '').replace(/[^0-9]/g, '');
            return limpio ? parseInt(limpio, 10) : 0;
        }

        function formatearCLP(valor) {
            const n = parseInt(valor || 0, 10) || 0;
            return '$' + n.toLocaleString('es-CL');
        }

        function agruparCriticasParaCotizacion(datos) {
            // Esta lista es la base final del PDF críticas:
            // automáticas - quitadas + agregadas manualmente.
            return aplicarAjustesCriticasCotizacion(datos || [])
                .map(item => {
                    const sucursalBase = item.sucursalGrupo || (normalizarSucursalInforme(item.nombre || '') === 'casa matriz' ? 'Casa Matriz' : (item.nombre || 'Sin sucursal'));
                    const impresora = item.nombre || sucursalBase || 'Sin sucursal';
                    const tipo = item.tipoUsoCorto || (String(item.tipoUso || '').toLowerCase().includes('respaldo') ? 'RESPALDO' : 'PRODUCCION');
                    const modelo = item.modeloCotizacion || normalizarModeloParaCotizacion(item.modelo || item.modeloCompacto || '') || 'Modelo no definido';
                    const hh = String(item.hh || '').trim();
                    const ip = String(item.ip || '').trim();
                    const key = item.cotizacionKey || claveCotizacionImpresora(item);
                    return {
                        key,
                        sucursal: impresora,
                        sucursalBase,
                        impresora,
                        hh,
                        ip,
                        tipo,
                        modelo,
                        cantidad: 1,
                        agregadoManual: !!item.agregadoManual,
                        motivoManual: item.motivoManual || ''
                    };
                })
                .sort((a, b) => {
                    const os = compararSucursalNombrePDF(a.sucursalBase, b.sucursalBase);
                    if (os !== 0) return os;
                    const oi = String(a.impresora).localeCompare(String(b.impresora), 'es', { sensitivity: 'base', numeric: true });
                    if (oi !== 0) return oi;
                    return String(a.hh || '').localeCompare(String(b.hh || ''), 'es', { numeric: true });
                });
        }

        function guardarCotizacionRenovacion() {
            const guardadas = leerCotizacionesRenovacionGuardadas();
            document.querySelectorAll('[data-cotizacion-key]').forEach(input => {
                const key = input.getAttribute('data-cotizacion-key');
                if (!key) return;
                if (!guardadas[key]) guardadas[key] = {};
                if (input.classList.contains('input-modelo-reemplazo')) {
                    guardadas[key].modeloNuevo = input.value.trim();
                }
                if (input.classList.contains('input-valor-unitario')) {
                    guardadas[key].valorUnitario = parseValorCLP(input.value);
                }
            });
            guardarCotizacionesRenovacionGuardadas(guardadas);
            actualizarTotalesCotizacionRenovacion();
        }

        function actualizarTotalesCotizacionRenovacion() {
            let totalGlobal = 0;
            document.querySelectorAll('[data-cotizacion-row]').forEach(row => {
                const cantidad = parseInt(row.getAttribute('data-cantidad') || '0', 10) || 0;
                const valorInput = row.querySelector('.input-valor-unitario');
                const totalCell = row.querySelector('[data-cotizacion-total]');
                const valorUnitario = parseValorCLP(valorInput ? valorInput.value : 0);
                const totalFila = cantidad * valorUnitario;
                totalGlobal += totalFila;
                if (totalCell) totalCell.textContent = formatearCLP(totalFila);
            });

            const totalBox = document.getElementById('cotizacionTotalGlobal');
            if (totalBox) totalBox.textContent = formatearCLP(totalGlobal);
        }

        function formatearInputCotizacionValor(input) {
            if (!input) return;
            const valor = parseValorCLP(input.value);
            input.value = valor ? valor.toLocaleString('es-CL') : '';
            guardarCotizacionRenovacion();
        }

        function abrirModalCotizacion() {
            renderTablaCotizacionRenovacion();
            const modal = document.getElementById('modalCotizacion');
            if (modal) {
                modal.classList.add('show');
                setTimeout(function() {
                    const scrollBox = modal.querySelector('.cotizacion-scroll-wrap');
                    if (scrollBox) scrollBox.focus({ preventScroll: true });
                }, 50);
            }
        }

        function cerrarModalCotizacion(event) {
            if (event && event.target && event.target.id !== 'modalCotizacion') return;
            guardarCotizacionRenovacion();
            const modal = document.getElementById('modalCotizacion');
            if (modal) modal.classList.remove('show');
        }

        function renderTablaCotizacionRenovacion(recrearInputs = true) {
            const cont = document.getElementById('cotizacionRenovacionContenido');
            const totalBox = document.getElementById('cotizacionTotalGlobal');
            if (!cont) return;

            const datos = obtenerDatosImpresorasInforme('');
            const grupos = agruparCriticasParaCotizacion(datos);
            const guardadas = leerCotizacionesRenovacionGuardadas();
            const keysActuales = new Set(grupos.map(g => g.key));
            const panelManual = htmlPanelAgregarManualCotizacion(datos, keysActuales);

            if (!grupos.length) {
                cont.innerHTML = panelManual + '<div class="cotizacion-vacio">No hay impresoras incluidas para cotizar. Puedes agregar una manualmente desde el selector superior.</div>';
                if (totalBox) totalBox.textContent = '$0';
                return;
            }

            let totalGlobal = 0;
            const filas = grupos.map(g => {
                const cfg = guardadas[g.key] || {};
                const modeloNuevo = cfg.modeloNuevo || '';
                const valorUnitario = parseInt(cfg.valorUnitario || '0', 10) || 0;
                const total = valorUnitario * g.cantidad;
                totalGlobal += total;
                const badgeManual = g.agregadoManual ? '<span class="badge-manual-cotizacion">Manual</span>' : '';
                const motivoManual = '';
                return `
                    <tr data-cotizacion-row="${escaparHTML(g.key)}" data-cantidad="${g.cantidad}">
                        <td class="td-center">
                            <button type="button" class="btn-cot-quitar" title="Quitar de la cotización" onclick="excluirImpresoraCotizacion('${escaparHTML(g.key)}')">×</button>
                        </td>
                        <td>
                            <b>${escaparHTML(g.impresora || g.sucursal)}</b>
                            <small>HH ${escaparHTML(g.hh || 'N/A')}</small>
                            ${motivoManual}
                            ${badgeManual}
                        </td>
                        <td><b>${escaparHTML(g.tipo)}</b></td>
                        <td>${escaparHTML(g.modelo)}</td>
                        <td class="td-center">${g.cantidad}</td>
                        <td><input type="text" class="cotizacion-input input-modelo-reemplazo" data-cotizacion-key="${escaparHTML(g.key)}" value="${escaparHTML(modeloNuevo)}" placeholder="Ej: IM 600F" oninput="guardarCotizacionRenovacion()" onclick="event.stopPropagation()"></td>
                        <td><input type="text" class="cotizacion-input input-valor-unitario" data-cotizacion-key="${escaparHTML(g.key)}" value="${valorUnitario ? valorUnitario.toLocaleString('es-CL') : ''}" placeholder="Ej: 2000000" oninput="guardarCotizacionRenovacion()" onblur="formatearInputCotizacionValor(this)" onclick="event.stopPropagation()"></td>
                        <td class="td-right" data-cotizacion-total>${formatearCLP(total)}</td>
                    </tr>`;
            }).join('');

            cont.innerHTML = `
                ${panelManual}
                <div class="cotizacion-scroll-wrap" tabindex="0">
                    <table class="tabla-cotizacion-renovacion">
                        <thead>
                            <tr>
                                <th>Acción</th>
                                <th>Impresora / HH</th>
                                <th>Tipo</th>
                                <th>Modelo actual</th>
                                <th>Cant.</th>
                                <th>Modelo nuevo</th>
                                <th>Valor</th>
                                <th>Total</th>
                            </tr>
                        </thead>
                        <tbody>${filas}</tbody>
                    </table>
                </div>`;

            if (totalBox) totalBox.textContent = formatearCLP(totalGlobal);
        }

        function bloqueCotizacionRenovacionPDF(datos) {
            const grupos = agruparCriticasParaCotizacion(datos || []);
            const guardadas = leerCotizacionesRenovacionGuardadas();
            if (!grupos.length) return '';

            let totalGlobal = 0;
            const filas = grupos.map(g => {
                const cfg = guardadas[g.key] || {};
                const modeloNuevo = cfg.modeloNuevo || 'Pendiente definir';
                const valorUnitario = parseInt(cfg.valorUnitario || '0', 10) || 0;
                const total = valorUnitario * g.cantidad;
                totalGlobal += total;
                return `
                    <tr>
                        <td><b>${escaparHTML(g.impresora || g.sucursal)}</b><small>HH ${escaparHTML(g.hh || 'N/A')}</small></td>
                        <td><b>${escaparHTML(g.tipo)}</b></td>
                        <td>${escaparHTML(g.modelo)}</td>
                        <td class="center"><b>${g.cantidad}</b></td>
                        <td>${escaparHTML(modeloNuevo)}</td>
                        <td class="right"><b>${valorUnitario ? formatearCLP(valorUnitario) : 'Pendiente'}</b></td>
                        <td class="right"><b>${valorUnitario ? formatearCLP(total) : 'Pendiente'}</b></td>
                    </tr>`;
            }).join('');

            return `
                <div class="seccion-cotizacion-final">
                    <h2>Cotización proyectada por impresora crítica <span>Total ${formatearCLP(totalGlobal)}</span></h2>
                    <table class="tabla-cotizacion-final">
                        <colgroup><col style="width:25%"><col style="width:10%"><col style="width:14%"><col style="width:6%"><col style="width:22%"><col style="width:11%"><col style="width:12%"></colgroup>
                        <thead><tr><th>Impresora / HH</th><th>Tipo</th><th>Modelo actual</th><th>Cant.</th><th>Modelo nuevo</th><th>Valor unit.</th><th>Total</th></tr></thead>
                        <tbody>${filas}</tbody>
                        <tfoot>
                            <tr><td colspan="6" class="right"><b>Total renovación proyectada neta / sin IVA</b></td><td class="right"><b>${formatearCLP(totalGlobal)}</b></td></tr>
                            <tr><td colspan="6" class="right"><b>IVA 19%</b></td><td class="right"><b>${formatearCLP(Math.round(totalGlobal * 0.19))}</b></td></tr>
                            <tr><td colspan="6" class="right"><b>Valor final con IVA incluido</b></td><td class="right"><b>${formatearCLP(Math.round(totalGlobal * 1.19))}</b></td></tr>
                        </tfoot>
                    </table>
                </div>`;
        }

        function bloqueResumenCriticasSucursalPDF(datos) {
            const resumen = {};
            aplicarAjustesCriticasCotizacion(datos || []).forEach(item => {
                if (item.cambio !== 'Requiere cambio') return;
                const sucursal = item.sucursalGrupo || (normalizarSucursalInforme(item.nombre || '') === 'casa matriz' ? 'Casa Matriz' : (item.nombre || 'Sin sucursal'));
                if (!resumen[sucursal]) resumen[sucursal] = { sucursal, produccion: 0, respaldo: 0, total: 0, totalProyectado: 0 };
                const esRespaldo = String(item.tipoUso || item.tipoUsoCorto || '').toLowerCase().includes('respaldo');
                if (esRespaldo) resumen[sucursal].respaldo++;
                else resumen[sucursal].produccion++;
                resumen[sucursal].total++;
            });

            const guardadas = leerCotizacionesRenovacionGuardadas();
            agruparCriticasParaCotizacion(datos || []).forEach(g => {
                const cfg = guardadas[g.key] || {};
                const valorUnitario = parseInt(cfg.valorUnitario || '0', 10) || 0;
                const sucBase = g.sucursalBase || g.sucursal;
                if (!resumen[sucBase]) resumen[sucBase] = { sucursal: sucBase, produccion: 0, respaldo: 0, total: 0, totalProyectado: 0 };
                resumen[sucBase].totalProyectado += valorUnitario * g.cantidad;
            });

            const filasResumen = Object.values(resumen).sort((a, b) => compararSucursalNombrePDF(a.sucursal, b.sucursal));
            if (!filasResumen.length) return '';

            const totalProd = filasResumen.reduce((acc, x) => acc + x.produccion, 0);
            const totalResp = filasResumen.reduce((acc, x) => acc + x.respaldo, 0);
            const totalCrit = filasResumen.reduce((acc, x) => acc + x.total, 0);
            const totalProy = filasResumen.reduce((acc, x) => acc + x.totalProyectado, 0);

            return `
                <div class="seccion-resumen-sucursal-final">
                    <h2>Resumen de impresoras críticas por sucursal</h2>
                    <table class="tabla-resumen-sucursal-final">
                        <colgroup><col style="width:34%"><col style="width:16%"><col style="width:16%"><col style="width:14%"><col style="width:20%"></colgroup>
                        <thead><tr><th>Sucursal</th><th>Producción críticas</th><th>Respaldo críticas</th><th>Total críticas</th><th>Total proyectado</th></tr></thead>
                        <tbody>${filasResumen.map(r => `
                            <tr>
                                <td><b>${escaparHTML(r.sucursal)}</b></td>
                                <td class="center">${r.produccion}</td>
                                <td class="center">${r.respaldo}</td>
                                <td class="center"><b>${r.total}</b></td>
                                <td class="right"><b>${r.totalProyectado ? formatearCLP(r.totalProyectado) : 'Pendiente'}</b></td>
                            </tr>`).join('')}</tbody>
                        <tfoot><tr><td class="right"><b>Total</b></td><td class="center"><b>${totalProd}</b></td><td class="center"><b>${totalResp}</b></td><td class="center"><b>${totalCrit}</b></td><td class="right"><b>${totalProy ? formatearCLP(totalProy) : 'Pendiente'}</b></td></tr></tfoot>
                    </table>
                </div>`;
        }

        function bloqueCriticasPorSucursalCotizacionPDF(datos) {
            const gruposCotizacion = agruparCriticasParaCotizacion(datos || []);
            const guardadas = leerCotizacionesRenovacionGuardadas();
            const criticas = aplicarAjustesCriticasCotizacion(datos || []);

            if (!criticas.length) {
                return `<div class="seccion-resumen-sucursal-final"><h2>IMPRESORAS CRÍTICAS POR SUCURSAL</h2><table class="tabla-resumen-sucursal-final"><tbody><tr><td class="sin-criticas">No hay impresoras críticas para cotizar.</td></tr></tbody></table></div>`;
            }

            function nombreSucursalItem(item) {
                const suc = item.sucursalGrupo || (normalizarSucursalInforme(item.nombre || '') === 'casa matriz' ? 'Casa Matriz' : (item.nombre || 'Sin sucursal'));
                return suc || 'Sin sucursal';
            }

            function tipoItemPDF(item) {
                return String(item.tipoUso || item.tipoUsoCorto || '').toLowerCase().includes('respaldo') ? 'RESPALDO' : 'PRODUCCION';
            }

            function modeloItemPDF(item) {
                return normalizarModeloParaCotizacion(item.modelo || item.modeloCompacto || '') || 'Modelo no definido';
            }

            function keyGrupoItemPDF(item) {
                return claveCotizacionImpresora(item);
            }

            const cotizacionPorKey = {};
            gruposCotizacion.forEach(g => {
                const cfg = guardadas[g.key] || {};
                const modeloNuevo = cfg.modeloNuevo || 'Pendiente definir';
                const valorUnitario = parseInt(cfg.valorUnitario || '0', 10) || 0;
                cotizacionPorKey[g.key] = {
                    modeloNuevo,
                    valorUnitario,
                    totalGrupo: valorUnitario * g.cantidad,
                    cantidad: g.cantidad
                };
            });

            const mapa = {};
            criticas.forEach(item => {
                const suc = nombreSucursalItem(item);
                if (!mapa[suc]) {
                    mapa[suc] = { sucursal: suc, equipos: [], produccion: 0, respaldo: 0, total: 0, totalProyectado: 0 };
                }
                mapa[suc].equipos.push(item);
                if (tipoItemPDF(item) === 'RESPALDO') mapa[suc].respaldo++;
                else mapa[suc].produccion++;
                mapa[suc].total++;

                const cfg = cotizacionPorKey[keyGrupoItemPDF(item)] || { valorUnitario: 0 };
                mapa[suc].totalProyectado += parseInt(cfg.valorUnitario || 0, 10) || 0;
            });

            const sucursales = Object.values(mapa).sort((a, b) => compararSucursalNombrePDF(a.sucursal, b.sucursal));
            const totalGlobal = sucursales.reduce((acc, s) => acc + (s.totalProyectado || 0), 0);

            const bloques = sucursales.map(suc => {
                const equipos = (suc.equipos || []).slice().sort((a, b) => {
                    const t = tipoItemPDF(a).localeCompare(tipoItemPDF(b), 'es');
                    if (t !== 0) return t;
                    const m = modeloItemPDF(a).localeCompare(modeloItemPDF(b), 'es');
                    if (m !== 0) return m;
                    return String(a.hh || '').localeCompare(String(b.hh || ''), 'es', { numeric: true });
                });

                const filas = equipos.map((item, idx) => {
                    const key = keyGrupoItemPDF(item);
                    const cfg = cotizacionPorKey[key] || { modeloNuevo: 'Pendiente definir', valorUnitario: 0 };
                    const contador = item.contadorParaPDF ? item.contadorParaPDF.toLocaleString('es-CL') : 'Sin contador';
                    const promedioTxt = textoPromedioCopiasInforme(item.promedio6m, item.contadorParaPDF);
                    const cambioPor = cfg.modeloNuevo || 'Pendiente definir';
                    const valorNuevo = parseInt(cfg.valorUnitario || 0, 10) || 0;

                    return `
                        <tr>
                            <td class="rank">${idx + 1}</td>
                            <td class="impresora-legible-pdf">
                                <b>${escaparHTML(item.nombre || suc.sucursal)}</b>
                                <small>HH ${escaparHTML(item.hh || 'N/A')}</small>
                            </td>
                            <td class="center"><b>${escaparHTML(tipoItemPDF(item))}</b></td>
                            <td><b>${escaparHTML(modeloItemPDF(item))}</b></td>
                            <td class="center"><b>${escaparHTML(item.antiguedadCompra || '')}</b></td>
                            <td class="right"><b>${contador}</b></td>
                            <td class="center"><b>${item.ticketsTotal}</b></td>
                            <td class="center vida-pdf"><b>${item.vida}% usado</b></td>
                            <td class="right prom-compacto-pdf">${promedioTxt}</td>
                            <td><b>${escaparHTML(cambioPor)}</b></td>
                            <td class="right"><b>${valorNuevo ? formatearCLP(valorNuevo) : 'Pendiente'}</b></td>
                        </tr>`;
                }).join('');

                const totalTexto = suc.totalProyectado ? formatearCLP(suc.totalProyectado) : 'Pendiente';
                return `
                    <div class="seccion-sucursal-cotizacion seccion-criticas-listado">
                        <h2>${escaparHTML(suc.sucursal)} <span>${suc.total} crítica(s): ${suc.produccion} producción · ${suc.respaldo} respaldo · Total sucursal ${totalTexto}</span></h2>
                        <table class="tabla-cotizacion-final tabla-criticas-costo-sucursal">
                            <colgroup>
                                <col style="width:3%"><col style="width:16%"><col style="width:8%"><col style="width:10%"><col style="width:8%"><col style="width:8%"><col style="width:6%"><col style="width:8%"><col style="width:10%"><col style="width:13%"><col style="width:10%">
                            </colgroup>
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>Impresora</th>
                                    <th>Tipo</th>
                                    <th>Modelo actual</th>
                                    <th>Antigüedad</th>
                                    <th>Contador</th>
                                    <th>Tickets históricos</th>
                                    <th>Vida útil usada</th>
                                    <th>Prom. mensual</th>
                                    <th>Cambiar por</th>
                                    <th>Valor nuevo</th>
                                </tr>
                            </thead>
                            <tbody>${filas}</tbody>
                            <tfoot>
                                <tr>
                                    <td colspan="10" class="right"><b>Total renovación ${escaparHTML(suc.sucursal)}</b></td>
                                    <td class="right"><b>${totalTexto}</b></td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>`;
            }).join('');

            const ivaGlobal = totalGlobal ? Math.round(totalGlobal * 0.19) : 0;
            const totalGlobalConIva = totalGlobal ? Math.round(totalGlobal * 1.19) : 0;

            return `
                <div class="seccion-resumen-sucursal-final">
                    <h2>IMPRESORAS CRÍTICAS Y COSTO PROYECTADO POR SUCURSAL <span>Total general neto ${totalGlobal ? formatearCLP(totalGlobal) : 'Pendiente'}</span></h2>
                </div>
                ${bloques}
                <div class="seccion-cotizacion-final">
                    <table class="tabla-cotizacion-final">
                        <tfoot>
                            <tr>
                                <td class="right"><b>Total renovación proyectada neta / sin IVA</b></td>
                                <td class="right"><b>${totalGlobal ? formatearCLP(totalGlobal) : 'Pendiente'}</b></td>
                            </tr>
                            <tr>
                                <td class="right"><b>IVA 19%</b></td>
                                <td class="right"><b>${ivaGlobal ? formatearCLP(ivaGlobal) : 'Pendiente'}</b></td>
                            </tr>
                            <tr>
                                <td class="right"><b>Valor final con IVA incluido</b></td>
                                <td class="right"><b>${totalGlobalConIva ? formatearCLP(totalGlobalConIva) : 'Pendiente'}</b></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>`;
        }


        function textoPlanoExcel(valor) {
            const tmp = document.createElement('div');
            tmp.innerHTML = String(valor ?? '');
            return String(tmp.textContent || tmp.innerText || '').replace(/\s+/g, ' ').trim();
        }

        function celdaExcel(valor) {
            return escaparHTML(String(valor ?? ''));
        }

        function numeroExcel(valor) {
            const n = parseInt(valor || '0', 10) || 0;
            return n;
        }

        function textoPromedioExcel(item) {
            const promedio = item && item.promedio6m ? item.promedio6m : null;
            const contador = numeroExcel(item && item.contadorParaPDF);

            if (contador > 0 && (!promedio || !promedio.valor || promedio.sinUsoUltimos6)) {
                return 'Últ. contador ' + contador.toLocaleString('es-CL') + ' / Sin promedio 6m';
            }
            if (!promedio || !promedio.tieneDetalle) return 'Sin historial';
            if (promedio.sinUsoUltimos6) return promedio.ultimoUso ? 'Sin uso 6m / Últ. uso ' + promedio.ultimoUso : 'Sin uso 6m';
            if (!promedio.valor) return 'Sin uso 6m';
            return 'Prom. ' + numeroExcel(promedio.valor).toLocaleString('es-CL') + '/mes';
        }

        function descargarArchivoExcelHTML(nombreArchivo, html) {
            const blob = new Blob(['\ufeff' + html], { type: 'application/vnd.ms-excel;charset=utf-8;' });
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = nombreArchivo;
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
            URL.revokeObjectURL(url);
        }

        function exportarExcelCriticasNoCambio() {
            // Guarda lo que esté escrito en el modal de cotización, si está abierto,
            // para que el Excel use la misma información que el PDF de críticas.
            try { guardarCotizacionRenovacion(); } catch (e) {}

            const datos = obtenerDatosImpresorasInforme('');
            if (!datos.length) {
                alert('No hay impresoras para exportar.');
                return;
            }

            const criticasMismoPDF = aplicarAjustesCriticasCotizacion(datos);
            const guardadas = leerCotizacionesRenovacionGuardadas();
            const clavesPDF = new Set(criticasMismoPDF.map(item => item.cotizacionKey || obtenerKeyCotizacionItem(item)));

            const filas = datos.map(item => {
                const key = obtenerKeyCotizacionItem(item);
                const enPDF = clavesPDF.has(key);
                const cfg = guardadas[key] || {};
                const modeloNuevo = String(cfg.modeloNuevo || '').trim();
                const valorNeto = numeroExcel(cfg.valorUnitario);
                const valorIva = valorNeto ? Math.round(valorNeto * 1.19) : 0;

                let decision = 'No se cambia';
                let cambiarPor = 'No aplica';

                if (enPDF) {
                    if (valorNeto > 0 && modeloNuevo && !/por\s*revisar|pendiente/i.test(modeloNuevo)) {
                        decision = 'Cambiar';
                        cambiarPor = modeloNuevo;
                    } else {
                        decision = 'Por revisar';
                        cambiarPor = modeloNuevo || 'Por revisar';
                    }
                }

                return {
                    orden: decision === 'Cambiar' ? 1 : (decision === 'Por revisar' ? 2 : 3),
                    sucursal: item.sucursalGrupo || item.nombre || 'Sin sucursal',
                    impresora: item.nombre || 'Sin sucursal',
                    hh: item.hh || '',
                    tipo: item.tipoUsoCorto || item.tipoUso || '',
                    modeloActual: item.modeloCompacto || item.modelo || '',
                    fechaCompra: fechaExcelDMY(item.fechaCompraRaw || ''),
                    contador: numeroExcel(item.contadorParaPDF),
                    vida: numeroExcel(item.vida),
                    tickets: numeroExcel(item.ticketsTotal),
                    promedio: textoPromedioExcel(item),
                    decision,
                    cambiarPor,
                    valorNeto,
                    valorIva
                };
            }).sort((a, b) => {
                if (a.orden !== b.orden) return a.orden - b.orden;
                const os = compararSucursalNombrePDF(a.sucursal, b.sucursal);
                if (os !== 0) return os;
                return String(a.hh || '').localeCompare(String(b.hh || ''), 'es', { numeric: true });
            });

            const totalCambiarNeto = filas.filter(f => f.decision === 'Cambiar').reduce((acc, f) => acc + f.valorNeto, 0);
            const totalCambiarIva = filas.filter(f => f.decision === 'Cambiar').reduce((acc, f) => acc + f.valorIva, 0);
            const totalCambiar = filas.filter(f => f.decision === 'Cambiar').length;
            const totalRevisar = filas.filter(f => f.decision === 'Por revisar').length;
            const totalNoCambio = filas.filter(f => f.decision === 'No se cambia').length;
            const fecha = new Date().toLocaleString('es-CL');

            const filasHTML = filas.map(f => `
                <tr class="${f.decision === 'Cambiar' ? 'cambiar' : (f.decision === 'Por revisar' ? 'revisar' : 'no-cambio')}">
                    <td>${celdaExcel(f.decision)}</td>
                    <td>${celdaExcel(f.sucursal)}</td>
                    <td>${celdaExcel(f.impresora)}</td>
                    <td>${celdaExcel(f.hh)}</td>
                    <td>${celdaExcel(f.tipo)}</td>
                    <td>${celdaExcel(f.modeloActual)}</td>
                    <td class="txt">${celdaExcel(f.fechaCompra)}</td>
                    <td class="num">${f.contador || ''}</td>
                    <td class="num">${f.vida}%</td>
                    <td class="num">${f.tickets}</td>
                    <td>${celdaExcel(f.promedio)}</td>
                    <td>${celdaExcel(f.cambiarPor)}</td>
                    <td class="num">${f.valorNeto || ''}</td>
                    <td class="num">${f.valorIva || ''}</td>
                </tr>`).join('');

            const html = `<!doctype html>
                <html lang="es">
                <head>
                    <meta charset="utf-8">
                    <style>
                        body{font-family:Arial,Helvetica,sans-serif;font-size:10px;color:#111;}
                        h1{font-size:16px;margin:0 0 4px 0;}
                        .sub{font-size:10px;color:#555;margin-bottom:8px;}
                        table{border-collapse:collapse;width:100%;}
                        th{background:#111;color:#ffc107;font-weight:900;border:1px solid #333;padding:5px 6px;text-align:left;}
                        td{border:1px solid #d9d9d9;padding:4px 6px;vertical-align:middle;}
                        .num{text-align:right;mso-number-format:"#,##0";}
                        .txt{mso-number-format:"\@";}
                        .resumen td{font-weight:900;background:#f7f7f7;}
                        .cambiar td{background:#eaf6ee;}
                        .revisar td{background:#fff8df;}
                        .no-cambio td{background:#fff;}
                    </style>
                </head>
                <body>
                    <h1>Excel compacto - Impresoras críticas y sin cambio</h1>
                    <div class="sub">Generado: ${celdaExcel(fecha)} · Incluye las críticas del mismo PDF y el resto como “No se cambia”.</div>
                    <table class="resumen">
                        <tr><td>Total impresoras</td><td class="num">${filas.length}</td><td>Cambiar</td><td class="num">${totalCambiar}</td><td>Por revisar</td><td class="num">${totalRevisar}</td><td>No se cambia</td><td class="num">${totalNoCambio}</td></tr>
                        <tr><td>Total neto cambiar</td><td class="num">${totalCambiarNeto}</td><td>Total con IVA cambiar</td><td class="num">${totalCambiarIva}</td><td colspan="4">Valores solo para filas marcadas como Cambiar.</td></tr>
                    </table>
                    <br>
                    <table>
                        <thead>
                            <tr>
                                <th>Decisión</th>
                                <th>Sucursal</th>
                                <th>Impresora</th>
                                <th>HH</th>
                                <th>Tipo</th>
                                <th>Modelo actual</th>
                                <th>Fecha compra</th>
                                <th>Contador</th>
                                <th>Vida</th>
                                <th>Tickets</th>
                                <th>Prom. mensual</th>
                                <th>Cambiar por</th>
                                <th>Valor neto</th>
                                <th>Valor c/IVA</th>
                            </tr>
                        </thead>
                        <tbody>${filasHTML}</tbody>
                    </table>
                </body>
                </html>`;

            const stamp = new Date().toISOString().slice(0, 10);
            descargarArchivoExcelHTML('impresoras_criticas_y_sin_cambio_' + stamp + '.xls', html);
        }

        function generarInformeDetalladoSucursal(tipoPDF = 'general') {
            // Abre la ventana inmediatamente al hacer click para evitar bloqueo del navegador.
            const ventanaPDF = window.open('', '_blank', 'width=1250,height=850');
            if (!ventanaPDF) {
                alert('El navegador bloqueó la ventana del PDF. Permite ventanas emergentes para localhost y vuelve a intentarlo.');
                return;
            }
            ventanaPDF.document.open();
            ventanaPDF.document.write('<!doctype html><html><head><meta charset="utf-8"><title>Generando PDF...</title></head><body style="font-family:Arial;padding:24px"><b>Generando informe...</b></body></html>');
            ventanaPDF.document.close();

            const select = document.getElementById('informeSucursalSelect');
            const sucursalElegida = select ? select.value : '';
            const tituloExtra = (document.getElementById('informeTituloExtra')?.value || '').trim();
            const filtroNormalizado = normalizarSucursalInforme(sucursalElegida);
            const datos = obtenerDatosImpresorasInforme(filtroNormalizado);

            if (!datos.length) {
                alert('No hay impresoras para la sucursal seleccionada.');
                ventanaPDF.close();
                return;
            }

            const fecha = new Date().toLocaleString('es-CL');
            const datosCriticosAjustados = aplicarAjustesCriticasCotizacion(datos);
            const totalTickets = datos.reduce((acc, x) => acc + x.ticketsTotal, 0);
            const totalRequiereCambio = (tipoPDF === 'criticas' ? datosCriticosAjustados : datos.filter(x => x.cambio === 'Requiere cambio')).length;
            const totalCriticasProduccion = (tipoPDF === 'criticas' ? datosCriticosAjustados : datos).filter(x => x.cambio === 'Requiere cambio' && String(x.tipoUso || '').toLowerCase().includes('produccion')).length;
            const totalCriticasRespaldo = (tipoPDF === 'criticas' ? datosCriticosAjustados : datos).filter(x => x.cambio === 'Requiere cambio' && String(x.tipoUso || '').toLowerCase().includes('respaldo')).length;
            const totalSinUso6m = datos.filter(x => x.cambio === 'Sin uso 6m').length;
            const totalNoRequiereCambio = datos.length - totalRequiereCambio - totalSinUso6m;
            const tituloSucursal = sucursalElegida || 'Todas las sucursales';

            function filaGeneralInformePDF(item, indice) {
                return `
                    <tr>
                        <td class="rank">${indice}</td>
                        <td>
                            <b>${escaparHTML(item.nombre)}</b>
                            <small class="linea-identidad-pdf">HH ${escaparHTML(item.hh || 'N/A')} · ${escaparHTML(item.tipoUsoCorto || '')}${item.modeloCompacto ? ' · ' + escaparHTML(item.modeloCompacto) : ''}</small>
                        </td>
                        <td class="center"><b>${escaparHTML(item.antiguedadCompra)}</b></td>
                        <td class="right"><b>${item.contadorParaPDF ? item.contadorParaPDF.toLocaleString('es-CL') : 'Sin contador'}</b></td>
                        <td class="center"><b>${item.ticketsTotal}</b></td>
                        <td class="center vida-pdf"><b>${item.vida}% usado</b><small>de vida útil</small></td>
                        <td class="center ${claseCambioInforme(item.cambio)}"><b>${escaparHTML(item.cambio)}</b></td>
                        <td class="right">${textoPromedioCopiasInforme(item.promedio6m, item.contadorParaPDF)}</td>
                    </tr>`;
            }

            const gruposSucursalPDF = {};
            datos.forEach(item => {
                // Casa Matriz se agrupa como una sola sucursal, aunque tenga distintas ubicaciones internas.
                const nombreItem = item.nombre || 'Sin sucursal';
                const suc = normalizarSucursalInforme(nombreItem) === 'casa matriz' ? 'Casa Matriz' : nombreItem;
                if (!gruposSucursalPDF[suc]) gruposSucursalPDF[suc] = [];
                gruposSucursalPDF[suc].push(item);
            });

            let correlativoGeneralPDF = 0;
            const filasHtml = Object.keys(gruposSucursalPDF)
                .sort((a, b) => compararSucursalNombrePDF(a, b))
                .map(suc => {
                    const lista = gruposSucursalPDF[suc].sort((a, b) => {
                        const ca = (a.cambio === 'Requiere cambio') ? 0 : (a.cambio === 'Sin uso 6m' ? 2 : 1);
                        const cb = (b.cambio === 'Requiere cambio') ? 0 : (b.cambio === 'Sin uso 6m' ? 2 : 1);
                        return ca - cb || String(a.tipoUsoCorto || '').localeCompare(String(b.tipoUsoCorto || ''), 'es') || String(a.hh || '').localeCompare(String(b.hh || ''), 'es', { numeric: true });
                    });
                    const criticasSucursal = lista.filter(x => x.cambio === 'Requiere cambio').length;
                    const resumenSucursal = criticasSucursal ? ` · ${criticasSucursal} crítica(s)` : '';
                    const filas = lista.map(item => filaGeneralInformePDF(item, ++correlativoGeneralPDF)).join('');
                    return `<tr class="fila-sucursal-pdf"><td colspan="8">${escaparHTML(suc)} <span>${lista.length} equipo(s)${resumenSucursal}</span></td></tr>${filas}`;
                }).join('');

            const criticasProduccionDetalle = datosCriticosAjustados.filter(x => x.cambio === 'Requiere cambio' && String(x.tipoUso || '').toLowerCase().includes('produccion'));
            const criticasRespaldoDetalle = datosCriticosAjustados.filter(x => x.cambio === 'Requiere cambio' && String(x.tipoUso || '').toLowerCase().includes('respaldo'));

            function filasCriticasFinal(lista) {
                if (!lista.length) return '<tr><td colspan="7" class="sin-criticas">Sin impresoras críticas en esta categoría.</td></tr>';
                return lista
                    .sort((a, b) => compararItemsInformePDF(a, b))
                    .map((item, i) => `
                    <tr>
                        <td class="rank">${i + 1}</td>
                        <td><b>${escaparHTML(item.nombre)}</b><small class="linea-identidad-pdf">HH ${escaparHTML(item.hh || 'N/A')}${item.modeloCompacto ? ' · ' + escaparHTML(item.modeloCompacto) : ''}</small></td>
                        <td class="center"><b>${escaparHTML(item.antiguedadCompra)}</b></td>
                        <td class="right"><b>${item.contadorParaPDF ? item.contadorParaPDF.toLocaleString('es-CL') : 'Sin contador'}</b></td>
                        <td class="center"><b>${item.ticketsTotal}</b></td>
                        <td class="center vida-pdf"><b>${item.vida}% usado</b></td>
                        <td class="right">${textoPromedioCopiasInforme(item.promedio6m, item.contadorParaPDF)}</td>
                    </tr>`).join('');
            }

            const bloqueCriticasFinal = `
                <div class="seccion-criticas-final">
                    <h2>IMPRESORAS CRÍTICAS PRODUCCIÓN <span>${criticasProduccionDetalle.length}</span></h2>
                    <table class="tabla-criticas-final"><colgroup><col style="width:4%"><col style="width:34%"><col style="width:10%"><col style="width:14%"><col style="width:8%"><col style="width:10%"><col style="width:20%"></colgroup><thead><tr><th>#</th><th>Sucursal / HH / Modelo</th><th>Antigüedad</th><th>Contador</th><th>Tickets históricos</th><th>Vida útil</th><th>Prom. mensual</th></tr></thead><tbody>${filasCriticasFinal(criticasProduccionDetalle)}</tbody></table>

                    <h2>IMPRESORAS CRÍTICAS RESPALDO <span>${criticasRespaldoDetalle.length}</span></h2>
                    <table class="tabla-criticas-final"><colgroup><col style="width:4%"><col style="width:34%"><col style="width:10%"><col style="width:14%"><col style="width:8%"><col style="width:10%"><col style="width:20%"></colgroup><thead><tr><th>#</th><th>Sucursal / HH / Modelo</th><th>Antigüedad</th><th>Contador</th><th>Tickets históricos</th><th>Vida útil</th><th>Prom. mensual</th></tr></thead><tbody>${filasCriticasFinal(criticasRespaldoDetalle)}</tbody></table>
                </div>`;

            const bloqueCotizacionFinal = bloqueCotizacionRenovacionPDF(datos);
            const bloqueResumenSucursalFinal = bloqueResumenCriticasSucursalPDF(datos);
            const bloqueCriticasSucursalCotizacionFinal = bloqueCriticasPorSucursalCotizacionPDF(datos);

            const html = `<!doctype html><html lang="es"><head><meta charset="utf-8"><title>Informe impresoras - ${escaparHTML(tituloSucursal)}</title>
                <style>
                    *{box-sizing:border-box} body{font-family:Arial,Helvetica,sans-serif;color:#111;margin:16px;font-size:9.2px}.header{display:flex;justify-content:space-between;gap:14px;align-items:flex-start;border-bottom:3px solid #111;padding-bottom:9px;margin-bottom:10px}h1{margin:0;font-size:18px;text-transform:uppercase;letter-spacing:.2px}.subtitle{margin-top:4px;color:#555;font-size:9.5px;line-height:1.25}.badge{background:#111;color:#ffc107;border:2px solid #ffc107;border-radius:999px;padding:7px 12px;font-weight:900;text-align:center;min-width:85px}.summary{display:grid;grid-template-columns:repeat(5,1fr);gap:5px;margin-bottom:8px}.summary-card{border:1px solid #ddd;border-left:4px solid #ffc107;border-radius:6px;padding:5px 6px;background:#fafafa}.summary-card b{display:block;font-size:13px;margin-bottom:1px}.summary-card span{color:#555;font-size:7.7px;line-height:1.05}.titulo-tabla-pdf{margin:9px 0 5px 0;font-size:11px;text-transform:uppercase;border-left:4px solid #ffc107;padding:4px 6px;background:#f6f6f6}.titulo-tabla-pdf span{float:right;color:#555;text-transform:none;font-size:8px;font-weight:700}.fila-sucursal-pdf td{background:#f2f2f2!important;color:#111!important;font-weight:900;text-transform:uppercase;border-top:2px solid #111!important;border-bottom:1px solid #111!important;padding:4px 6px!important}.fila-sucursal-pdf span{float:right;color:#555;font-size:7.5px;font-weight:800;text-transform:none}table{width:100%;border-collapse:collapse;page-break-inside:auto}thead{display:table-header-group}th{background:#111;color:#fff;padding:5px 4px;font-size:7.4px;text-transform:uppercase;border:1px solid #111;line-height:1.05}td{padding:4px 4px;border:1px solid #d9d9d9;vertical-align:top;line-height:1.04}tr{page-break-inside:avoid}td b{display:block;font-size:8.7px;line-height:1.02}td small{display:block;color:#555;margin-top:2px;line-height:1.02;font-size:7.5px}.linea-identidad-pdf{color:rgba(0,0,0,.58)!important;font-size:6.9px!important;font-weight:800!important;text-transform:uppercase;white-space:nowrap!important;letter-spacing:-.28px!important;margin-top:4px!important;line-height:1.05!important}.tipo-uso-pdf{display:inline-block!important;margin-top:3px!important;padding:1px 5px;border-radius:999px;background:#eef0f3;color:#111!important;font-size:7.3px!important;font-weight:900;text-transform:uppercase}.modelo-pdf{display:block!important;margin-top:2px!important;font-size:7.1px!important;font-weight:900!important;line-height:1.12!important}.modelo-antiguo{color:#b00020!important}.modelo-actual{color:#0b6b2b!important}.modelo-revisar{color:#555!important}.rank{width:22px;text-align:center;font-weight:900;background:#fff3cd}.center{text-align:center}.right{text-align:right}.cambio{font-weight:900;border-radius:4px}.cambio.si{background:#fdecef;color:#b00020}.cambio.no{background:#eef7ee;color:#0b6b2b}.cambio.sin-uso{background:#fff8df;color:#856404}.vida-pdf b{font-size:8.3px!important}.vida-pdf small{font-size:7.1px!important;color:#666!important}.seccion-criticas-final{margin-top:12px;page-break-before:auto}.seccion-criticas-final h2{margin:10px 0 5px 0;font-size:11px;text-transform:uppercase;border-left:4px solid #ffc107;padding:4px 6px;background:#f6f6f6}.seccion-criticas-final h2 span{float:right;color:#b00020}.tabla-criticas-final th{font-size:7px;padding:4px}.tabla-criticas-final td{font-size:8px;padding:3px 4px}.tabla-criticas-final td b{font-size:8.1px}.sin-criticas{text-align:center;color:#666;font-weight:800;padding:7px!important}.seccion-cotizacion-final{margin-top:12px;page-break-before:auto}.seccion-cotizacion-final h2{margin:10px 0 5px 0;font-size:11px;text-transform:uppercase;border-left:4px solid #ffc107;padding:4px 6px;background:#f6f6f6}.seccion-cotizacion-final h2 span{float:right;color:#111}.tabla-cotizacion-final th{font-size:7px;padding:4px}.tabla-cotizacion-final td{font-size:8px;padding:3px 4px}.tabla-cotizacion-final tfoot td,.tabla-resumen-sucursal-final tfoot td{background:#f6f6f6;border-top:2px solid #111;font-size:8.5px;padding:5px 4px}.seccion-resumen-sucursal-final{margin-top:8px}.seccion-resumen-sucursal-final h2{margin:10px 0 5px 0;font-size:11px;text-transform:uppercase;border-left:4px solid #ffc107;padding:4px 6px;background:#f6f6f6}.tabla-resumen-sucursal-final th{font-size:7px;padding:4px}.tabla-resumen-sucursal-final td{font-size:8px;padding:3px 4px}.seccion-sucursal-cotizacion{margin-top:10px;page-break-inside:avoid}.seccion-sucursal-cotizacion h2{margin:10px 0 5px 0;font-size:11px;text-transform:uppercase;border-left:4px solid #ffc107;padding:4px 6px;background:#f6f6f6}.seccion-sucursal-cotizacion h2 span{float:right;color:#555;text-transform:none;font-size:8px;font-weight:800}.tabla-cotizacion-sucursal{margin-bottom:4px}.tabla-detalle-sucursal{margin-bottom:8px}.tabla-criticas-costo-sucursal th{font-size:6.6px;padding:3px 3px}.tabla-criticas-costo-sucursal td{font-size:7.8px;padding:3px 4px;line-height:1.12}.impresora-legible-pdf b{font-size:8.4px!important;line-height:1.08!important}.impresora-legible-pdf small{font-size:7.2px!important;color:#555!important;margin-top:3px!important}.prom-compacto-pdf b{font-size:8px!important}.prom-compacto-pdf small{font-size:7px!important}.seccion-criticas-listado{page-break-inside:auto}.footer{margin-top:8px;border-top:1px solid #ddd;padding-top:6px;color:#666;font-size:8.5px;line-height:1.25}@media print{body{margin:7mm}.no-print{display:none}}
        
#modalCotizacion .tabla-cotizacion-renovacion td small,
.tabla-cotizacion-final td small {
    display: block;
    margin-top: 3px;
    color: #666;
    font-size: 10px;
    font-weight: 800;
}

        </style></head><body>
                ${(() => {
                    const esCriticas = tipoPDF === 'criticas';
                    const tituloPrincipal = esCriticas ? 'IMPRESORAS CRÍTICAS POR SUCURSAL' : 'LISTADO GENERAL POR SUCURSAL';
                    const badgeNumero = esCriticas ? (totalCriticasProduccion + totalCriticasRespaldo) : datos.length;
                    const badgeTexto = esCriticas ? 'críticas' : 'impresoras';
                    const resumenHTML = `<div class="summary"><div class="summary-card"><b>${datos.length}</b><span>Total impresoras activas</span></div><div class="summary-card"><b>${totalCriticasProduccion}</b><span>Requieren cambio y son de producción</span></div><div class="summary-card"><b>${totalCriticasRespaldo}</b><span>Requieren cambio y son de respaldo</span></div><div class="summary-card"><b>${totalNoRequiereCambio}</b><span>No requieren cambio</span></div><div class="summary-card"><b>${totalTickets}</b><span>Tickets totales históricos</span></div></div>`;
                    const tablaGeneralHTML = `<div class="titulo-tabla-pdf">LISTADO GENERAL POR SUCURSAL</div><table><colgroup><col style="width:3%"><col style="width:34%"><col style="width:8%"><col style="width:12%"><col style="width:6%"><col style="width:8%"><col style="width:10%"><col style="width:19%"></colgroup><thead><tr><th>#</th><th>Impresora</th><th>Antigüedad</th><th>Contador real / último registrado</th><th>Tickets históricos</th><th>Vida útil usada</th><th>Cambio</th><th>Prom. mensual<br>Máx. modelo</th></tr></thead><tbody>${filasHtml}</tbody></table>`;
                    return `<div class="header"><div><h1>${tituloPrincipal}</h1><div class="subtitle">Sucursal: <b>${escaparHTML(tituloSucursal)}</b> · Generado: ${escaparHTML(fecha)}${tituloExtra ? '<br>Motivo: <b>' + escaparHTML(tituloExtra) + '</b>' : ''}</div></div><div class="badge">${badgeNumero}<br><small>${badgeTexto}</small></div></div>
                    ${resumenHTML}
                    ${esCriticas ? bloqueCriticasSucursalCotizacionFinal : tablaGeneralHTML}
                    <div class="footer">Treck S.A.</div>`;
                })()}
                <script>window.onload=function(){window.print();};<\/script></body></html>`;

            ventanaPDF.document.open();
            ventanaPDF.document.write(html);
            ventanaPDF.document.close();
            cerrarModalInformeImpresoras();
        }

        function imprimirCriticasPDF() {
            const ajustesCriticasRapidas = leerAjustesCotizacionRenovacion();
            const datos = (Array.isArray(criticasPDFData) ? criticasPDFData : []).filter(item => !((ajustesCriticasRapidas.excluidas || {})[claveCotizacionImpresora(item)])).slice().sort((a, b) => {
                const na = nombreCriticaPDF(a);
                const nb = nombreCriticaPDF(b);
                return compararSucursalNombrePDF(na, nb) || String(a.hh || '').localeCompare(String(b.hh || ''), 'es', { numeric: true });
            });
            const fecha = new Date().toLocaleString('es-CL');

            const filas = datos.map((item, idx) => {
                const nombre = nombreCriticaPDF(item);
                const hh = item.hh || '';
                const ip = item.ip || 'Sin IP';
                const motivo = item.motivo_panel || 'requiere revisión';
                const tickets60 = parseInt(item.tickets_60_panel || 0, 10);
                const ticketsTotal = parseInt(item.tickets_total_panel || 0, 10);
                const vida = parseInt(item.vida_pct_panel || 0, 10);
                const contador = parseInt(item.ultimo_contador || 0, 10);
                const score = parseInt(item.score_panel || 0, 10);

                const estado = vida >= 100 ? 'Reemplazo urgente' : (score >= 70 ? 'Atención alta' : 'Seguimiento');

                return `
                    <tr>
                        <td class="rank">${idx + 1}</td>
                        <td>
                            <b>${escaparHTML(nombre)}</b>
                            <small>HH ${escaparHTML(hh)} · IP ${escaparHTML(ip)}</small>
                        </td>
                        <td>${escaparHTML(motivo)}</td>
                        <td class="center">${tickets60}</td>
                        <td class="center">${ticketsTotal}</td>
                        <td class="center">${vida}%</td>
                        <td class="right">${contador > 0 ? contador.toLocaleString('es-CL') : 'Sin contador'}</td>
                        <td class="center">${escaparHTML(estado)}</td>
                    </tr>
                `;
            }).join('');

            const html = `
                <!doctype html>
                <html lang="es">
                <head>
                    <meta charset="utf-8">
                    <title>Informe impresoras críticas</title>
                    <style>
                        * { box-sizing: border-box; }
                        body {
                            font-family: Arial, Helvetica, sans-serif;
                            color: #111;
                            margin: 24px;
                            font-size: 12px;
                        }
                        .header {
                            display: flex;
                            justify-content: space-between;
                            align-items: flex-start;
                            border-bottom: 3px solid #111;
                            padding-bottom: 12px;
                            margin-bottom: 18px;
                        }
                        h1 {
                            margin: 0;
                            font-size: 22px;
                            text-transform: uppercase;
                            letter-spacing: .3px;
                        }
                        .subtitle {
                            margin-top: 5px;
                            color: #555;
                            font-size: 12px;
                        }
                        .badge {
                            background: #111;
                            color: #ffc107;
                            border-radius: 999px;
                            padding: 10px 16px;
                            font-weight: 900;
                            border: 2px solid #ffc107;
                            text-align: center;
                        }
                        .summary {
                            display: grid;
                            grid-template-columns: repeat(4, 1fr);
                            gap: 10px;
                            margin-bottom: 18px;
                        }
                        .summary-card {
                            border: 1px solid #ddd;
                            border-left: 5px solid #dc3545;
                            border-radius: 8px;
                            padding: 10px;
                            background: #fafafa;
                        }
                        .summary-card b {
                            display: block;
                            font-size: 18px;
                            margin-bottom: 3px;
                        }
                        .summary-card span {
                            color: #555;
                            font-size: 11px;
                        }
                        table {
                            width: 100%;
                            border-collapse: collapse;
                            page-break-inside: auto;
                        }
                        thead {
                            display: table-header-group;
                        }
                        th {
                            background: #111;
                            color: #fff;
                            padding: 8px;
                            font-size: 10px;
                            text-transform: uppercase;
                            border: 1px solid #111;
                        }
                        td {
                            padding: 8px;
                            border: 1px solid #ddd;
                            vertical-align: top;
                        }
                        tr {
                            page-break-inside: avoid;
                        }
                        td b {
                            display: block;
                            font-size: 12px;
                        }
                        td small {
                            display: block;
                            color: #555;
                            margin-top: 3px;
                        }
                        .rank {
                            width: 30px;
                            text-align: center;
                            font-weight: 900;
                            background: #fff3cd;
                        }
                        .center { text-align: center; }
                        .right { text-align: right; }
                        .footer {
                            margin-top: 16px;
                            font-size: 10px;
                            color: #666;
                            border-top: 1px solid #ddd;
                            padding-top: 8px;
                        }
                        @media print {
                            body { margin: 12mm; }
                        }
                    </style>
                </head>
                <body>
                    <div class="header">
                        <div>
                            <h1>Informe TOP 7 impresoras críticas</h1>
                            <div class="subtitle">Generado: ${escaparHTML(fecha)} · Se muestran solo las 7 primeras según prioridad: tickets, últimos 60 días, fecha de compra y vida útil.</div>
                        </div>
                        <div class="badge">${datos.length}<br><small>críticas</small></div>
                    </div>

                    <div class="summary">
                        <div class="summary-card"><b>${datos.length}</b><span>Mostradas en informe</span></div>
                        <div class="summary-card"><b>${datos.filter(x => parseInt(x.vida_pct_panel || 0, 10) >= 100).length}</b><span>Vida útil superada</span></div>
                        <div class="summary-card"><b>${datos.filter(x => parseInt(x.tickets_60_panel || 0, 10) > 0).length}</b><span>Con visitas últimos 60 días</span></div>
                        <div class="summary-card"><b>${datos.filter(x => parseInt(x.tickets_total_panel || 0, 10) >= 10).length}</b><span>10+ tickets históricos</span></div>
                    </div>

                    <table>
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>Impresora</th>
                                <th>Motivo principal</th>
                                <th>Últ. 60 días</th>
                                <th>Tickets históricos</th>
                                <th>Vida útil</th>
                                <th>Contador</th>
                                <th>Estado</th>
                            </tr>
                        </thead>
                        <tbody>
                            ${filas || '<tr><td colspan="8" class="center">No hay impresoras críticas dentro del TOP 7 para imprimir.</td></tr>'}
                        </tbody>
                    </table>

                    <div class="footer">
                        Este informe muestra solo el TOP 7 de impresoras críticas. Revisar detalle técnico antes de solicitar baja o reemplazo.
                    </div>

                    <script>
                        window.onload = function() {
                            window.print();
                        };
                    <\/script>
                </body>
                </html>
            `;

            const w = window.open('', '_blank', 'width=1100,height=800');

            if (!w) {
                alert('El navegador bloqueó la ventana emergente. Permite ventanas emergentes para imprimir el PDF.');
                return;
            }

            w.document.open();
            w.document.write(html);
            w.document.close();
        }

        function abrirAnalisis(impresora) {
            const spanContador = document.getElementById('contador-' + impresora.id);
            const impresiones = parseInt(spanContador.getAttribute('data-raw')) || 0;
            
            if (impresiones === 0) {
                alert("Por favor, espera la actualización o haz clic en 'Actualizar Niveles'.");
                return;
            }

            document.getElementById('m_sucursal').innerText = impresora.sucursal;
            document.getElementById('m_hh').innerText = `HH: ${impresora.hh} | IP: ${impresora.ip}`;
            document.getElementById('m_impresiones').innerText = impresiones.toLocaleString('es-CL');

            let porcentaje = (impresiones / LIMITE_DIMACOFI) * 100;
            let barraColor = "#28a745"; 
            if(porcentaje > 70) barraColor = "#ffc107"; 
            if(porcentaje >= 95) barraColor = "#dc3545"; 

            document.getElementById('m_barra_vida').style.width = Math.min(porcentaje, 100) + '%';
            document.getElementById('m_barra_vida').style.background = barraColor;
            document.getElementById('m_porcentaje').innerText = porcentaje.toFixed(1) + '% consumido';

            let ticketsHtml = "";
            let numTickets = 0;
            if (baseTickets[impresora.hh]) {
                const susTickets = baseTickets[impresora.hh];
                numTickets = susTickets.length;
                ticketsHtml = `<table class="tickets-table"><tr><th>FECHA</th><th>ENCARGADO</th><th>Nº DE REFERENCIA</th></tr>`;
                susTickets.forEach(t => {
                    ticketsHtml += `<tr><td>${t.fecha}</td><td>${t.falla}</td><td>${t.tecnico}</td></tr>`;
                });
                ticketsHtml += `</table>`;
            } else {
                ticketsHtml = "<p style='font-size:12px; color:#888;'>No se registran visitas técnicas en la base de datos para este equipo.</p>";
            }
            document.getElementById('m_tickets_content').innerHTML = ticketsHtml;

            let diagHtml = "";
            if (impresiones >= LIMITE_DIMACOFI && numTickets >= 2) {
                diagHtml = `<div class="diag-alerta"><b><i class="fas fa-exclamation-triangle"></i> REEMPLAZO SUGERIDO:</b> La impresora ha superado su vida útil técnica (${impresiones.toLocaleString('es-CL')} págs) y presenta un historial de fallas recurrentes (${numTickets} tickets). Mantener este equipo generará costos ocultos por inactividad operativa en sucursal.</div>`;
            } else if (impresiones >= LIMITE_DIMACOFI) {
                diagHtml = `<div class="diag-alerta" style="border-color:#ffc107; background:#fffdf5;"><b><i class="fas fa-info-circle"></i> VIDA ÚTIL CUMPLIDA:</b> El equipo superó la garantía de impresiones de Dimacofi. Operativo por ahora, pero se sugiere presupuestar recambio para el próximo trimestre.</div>`;
            } else if (numTickets >= 3) {
                diagHtml = `<div class="diag-alerta"><b><i class="fas fa-exclamation-triangle"></i> REVISIÓN DE CONTRATO:</b> El equipo está dentro del margen de vida útil, pero presenta demasiadas caídas técnicas (${numTickets} tickets). Exigir a Dimacofi revisión integral o cambio de unidad por ley de garantías.</div>`;
            } else {
                diagHtml = `<div class="diag-ok"><b><i class="fas fa-check"></i> ESTADO ÓPTIMO:</b> El equipo se encuentra operando dentro de los parámetros de desgaste normal y no presenta un índice preocupante de fallas técnicas.</div>`;
            }
            document.getElementById('m_diagnostico').innerHTML = diagHtml;

            document.getElementById('modalAnalisis').style.display = 'block';
        }

        function cerrarAnalisis() { document.getElementById('modalAnalisis').style.display = 'none'; }

        function exportarReportePDF() {
            const { jsPDF } = window.jspdf; 
            const doc = new jsPDF();
            
            let hh = document.getElementById('m_hh').innerText;
            let sucursal = document.getElementById('m_sucursal').innerText;
            let impresiones = document.getElementById('m_impresiones').innerText;
            let desgaste = document.getElementById('m_porcentaje').innerText;
            
            doc.setFont("helvetica", "bold");
            doc.setFontSize(18);
            doc.text("REPORTE DE RENDIMIENTO IT - TRECK S.A.", 14, 20);
            
            doc.setFontSize(12);
            doc.setTextColor(100);
            doc.text(`Sucursal: ${sucursal}`, 14, 30);
            doc.text(`Equipo: ${hh}`, 14, 37);
            
            doc.setDrawColor(255, 193, 7); 
            doc.line(14, 42, 196, 42);

            doc.setTextColor(0);
            doc.text(`Contador Actual: ${impresiones} páginas.`, 14, 52);
            doc.text(`Desgaste Vida Útil: ${desgaste}`, 14, 59);

            let reco = document.getElementById('m_diagnostico').innerText;
            doc.setFont("helvetica", "italic");
            doc.text("Recomendación del Sistema:", 14, 72);
            doc.setFont("helvetica", "normal");
            let splitReco = doc.splitTextToSize(reco, 180);
            doc.text(splitReco, 14, 79);

            doc.save(`Analisis_Impresora_${sucursal.replace(/\s+/g, '')}.pdf`);
        }

        function refrescarTodoElToner() {
            mostrarSoloCriticos = false;
            const btnCritico = document.getElementById("btnFiltroCritico");
            if (btnCritico) btnCritico.classList.remove("activo");

            let resultadosCache = {};
            const filasInventario = Array.from(document.querySelectorAll('#printerTable tbody tr'));
            const badgesProcesables = Array.from(document.querySelectorAll('.toner-badge'));

            // Total real del inventario: incluye apagadas, offline y también las que no tienen IP.
            const totalInventario = filasInventario.length;
            const totalProcesables = badgesProcesables.length;
            const totalSinLectura = Math.max(totalInventario - totalProcesables, 0);

            // Las que no tienen IP no se pueden consultar por web, pero sí cuentan en el total del inventario.
            let todasTerminadas = totalSinLectura;

            const contadorContenedor = document.getElementById('status-carga');
            const btnActualizarDatos = document.getElementById('btnActualizarDatos');

            if (btnActualizarDatos) btnActualizarDatos.style.display = 'none';

            if (contadorContenedor) {
                contadorContenedor.style.display = 'inline-flex';
                contadorContenedor.innerHTML = `
                    <i class="fas fa-circle-notch fa-spin" style="color: #ffc107;"></i>
                    PROCESANDO: <span id="impresoras-completadas">${todasTerminadas}</span> / <span id="impresoras-totales">${totalInventario}</span>
                `;
            }

            function actualizarContadorCarga() {
                const spanCompletadas = document.getElementById('impresoras-completadas');
                const spanTotales = document.getElementById('impresoras-totales');

                if (spanCompletadas) spanCompletadas.innerText = todasTerminadas;
                if (spanTotales) spanTotales.innerText = totalInventario;
            }

            function finalizarCargaSiCorresponde() {
                actualizarContadorCarga();

                if (todasTerminadas >= totalInventario) {
                    if (contadorContenedor) {
                        contadorContenedor.innerHTML = '<i class="fas fa-check-circle" style="color: #28a745;"></i> COMPLETADO: ' + totalInventario + ' / ' + totalInventario;
                        setTimeout(() => {
                            contadorContenedor.style.display = 'none';
                            contadorContenedor.innerHTML = '<i class="fas fa-circle-notch fa-spin" style="color: #ffc107;"></i> PROCESANDO: <span id="impresoras-completadas">0</span> / <span id="impresoras-totales">0</span>';
                            if (btnActualizarDatos) btnActualizarDatos.style.display = 'inline-flex';
                        }, 1200);
                    }

                    let formData = new FormData();
                    formData.append('data', JSON.stringify(resultadosCache));
                    fetch('impresoras.php?action=save_cache_bulk', { method: 'POST', body: formData });
                }
            }

            actualizarContadorCarga();

            if (totalInventario === 0 || totalProcesables === 0) {
                finalizarCargaSiCorresponde();
                return;
            }

            /*
               Las impresoras se consultan de a poco y no todas juntas. Antes se
               lanzaban las 46 de una: el navegador solo abre unas 6 conexiones
               por sitio, así que las demás quedaban en fila y con ellas todo lo
               que pidiera la página (o las otras pestañas de Inventario, que
               comparten el mismo sitio). Por eso se sentía pegado.
            */
            const POR_TANDA = 5;
            let siguienteBadge = 0;

            function lanzarSiguienteToner() {
                if (siguienteBadge >= badgesProcesables.length) return;
                consultarToner(badgesProcesables[siguienteBadge++]);
            }

            /* Se parte con una tanda; cada una que termina llama a la siguiente. */
            for (let i = 0; i < POR_TANDA; i++) lanzarSiguienteToner();

            function consultarToner(badge) {
                let id = badge.dataset.id, ip = badge.dataset.ip, hh = badge.dataset.hh;
                let fila = badge.closest('tr');
                let btnPedir = fila ? fila.querySelector('.btn-pedido-lista') : null;
                let celdaContador = document.getElementById('contador-' + id);

                badge.innerHTML = '<i class="fas fa-circle-notch fa-spin"></i>';
                if (celdaContador) {
                    celdaContador.innerHTML = '<i class="fas fa-spinner fa-spin" style="color:#ccc;"></i>';
                    celdaContador.setAttribute('data-raw', "0");
                }

                fetch('impresoras.php?action=check_toner&id=' + encodeURIComponent(id) + '&ip=' + encodeURIComponent(ip) + '&hh=' + encodeURIComponent(hh))
                    .then(r => r.json())
                    .then(d => {
                        badge.innerText = d.estado;
                        let v = parseInt(d.estado);

                        resultadosCache[ip + '|' + hh] = { estado: d.estado, sistema: d.sistema };

                        // Actualizar Contador
                        if (celdaContador) {
                            if (d.contador !== "N/A" && !isNaN(d.contador)) {
                                celdaContador.innerText = parseInt(d.contador).toLocaleString('es-CL');
                                celdaContador.setAttribute('data-raw', d.contador); 
                            } else {
                                celdaContador.innerText = "---";
                                celdaContador.setAttribute('data-raw', "0");
                            }
                        }

                        // Actualizar colores de Tóner y Botón Pedir
                        if (isNaN(v)) {
                            badge.style.backgroundColor = '#6c757d';
                            badge.style.color = '#fff';
                            if (btnPedir) {
                                btnPedir.classList.add('toner-hidden');
                                btnPedir.style.display = 'none';
                            } 
                        } else {
                            if (v >= 30 && v <= 50) {
                                badge.style.backgroundColor = '#ffc107';
                                badge.style.color = '#000';
                            } else if (v >= 0 && v <= 29) {
                                badge.style.backgroundColor = '#dc3545';
                                badge.style.color = '#fff';
                            } else {
                                badge.style.backgroundColor = '#28a745';
                                badge.style.color = '#fff';
                            }

                            if (btnPedir) {
                                if (v <= 50) {
                                    btnPedir.classList.remove('toner-hidden');
                                    btnPedir.style.display = 'inline-flex';
                                } else {
                                    btnPedir.classList.add('toner-hidden');
                                    btnPedir.style.display = 'none';
                                }
                            }
                        }
                    })
                    .catch(() => {
                        badge.innerText = 'Offline';
                        badge.style.backgroundColor = '#6c757d';
                        badge.style.color = '#fff';
                        if (celdaContador) celdaContador.innerText = "---";
                        if (btnPedir) {
                            btnPedir.classList.add('toner-hidden');
                            btnPedir.style.display = 'none';
                        }
                    })
                    .finally(() => {
                        todasTerminadas++;
                        actualizarContadorCarga();
                        filterPrinters();
                        finalizarCargaSiCorresponde();
                        lanzarSiguienteToner();
                    });
            }
        }


        let guardarConfirmado = false;

        function confirmarGuardarCambios(event) {
            if (guardarConfirmado) {
                guardarConfirmado = false;
                return true;
            }

            if (event) event.preventDefault();

            const id = document.getElementById('imp_id')?.value || '';
            const sucursal = document.getElementById('imp_sucursal')?.value || '';
            const ubicacion = document.getElementById('imp_ubicacion_fisica')?.value || '';
            const hh = document.getElementById('imp_hh')?.value || '';
            const ip = document.getElementById('imp_ip')?.value || '';
            const serie = document.getElementById('imp_numero_serie')?.value || '';

            const accion = id ? 'modificar esta impresora' : 'crear una nueva impresora';
            const nombre = [
                sucursal || 'Sin sucursal',
                ubicacion ? ' - ' + ubicacion : '',
                hh ? ' · HH ' + hh : '',
                ip ? ' · IP ' + ip : '',
                serie ? ' · S/N ' + serie : ''
            ].join('');

            const modal = document.getElementById('modalConfirmGuardar');
            const info = document.getElementById('saveSelectedInfo');
            const texto = document.getElementById('saveConfirmText');

            if (texto) {
                texto.innerHTML = 'Estás a punto de <b>' + accion + '</b> en el maestro. ¿Seguro que quieres guardar?';
            }

            if (info) {
                info.textContent = nombre.trim() || 'Impresora sin datos completos';
            }

            if (modal) {
                modal.style.display = 'flex';
            } else {
                if (confirm('¿Seguro que quieres guardar los cambios?')) {
                    guardarConfirmado = true;
                    document.getElementById('formImpresora').submit();
                }
            }

            return false;
        }

        function cerrarConfirmacionGuardar() {
            const modal = document.getElementById('modalConfirmGuardar');
            if (modal) modal.style.display = 'none';
        }

        function enviarFormularioConfirmado() {
            cerrarConfirmacionGuardar();
            guardarConfirmado = true;
            document.getElementById('formImpresora').submit();
        }

        /* La sucursal es un desplegable: se elige la opción que calce sin mirar
           mayúsculas, y si la impresora tiene una que no está en la lista se
           agrega para no perderla al guardar. */
        function ponerSucursalImpresora(valor) {
            const sel = document.getElementById('imp_sucursal');
            if (!sel) return;
            const v = String(valor || '').trim();
            sel.querySelectorAll('option[data-guardada]').forEach(o => o.remove());
            const opcion = Array.from(sel.options).find(o => o.value.trim().toLowerCase() === v.toLowerCase());
            if (opcion) { sel.value = opcion.value; return; }
            if (v === '') { sel.value = ''; return; }
            const nueva = document.createElement('option');
            nueva.value = v; nueva.textContent = v; nueva.dataset.guardada = '1';
            sel.appendChild(nueva);
            sel.value = v;
        }

        function editarImpresora(d) {
            document.getElementById('imp_id').value = d.id;
            ponerSucursalImpresora(d.sucursal);
            document.getElementById('imp_ip').value = d.ip;
            document.getElementById('imp_hh').value = d.hh;
            document.getElementById('imp_tipo_uso').value = d.tipo_uso || 'Produccion';
            document.getElementById('imp_ubicacion_fisica').value = d.ubicacion_fisica || '';
            document.getElementById('imp_numero_serie').value = d.numero_serie || '';
            document.getElementById('imp_fecha_compra').value = d.fecha_compra || '';
            document.getElementById('imp_ultimo_contador').value = d.ultimo_contador || 0;
            document.getElementById('imp_vida_util_copias').value = d.vida_util_copias || 500000;
            document.getElementById('imp_mal_estado').value = parseInt(d.mal_estado || 0, 10) === 1 ? '1' : '0';
            actualizarBotonMalEstado();

            const btnEliminar = document.getElementById('btnEliminarFormulario');
            if (btnEliminar) {
                btnEliminar.style.display = 'inline-flex';
                btnEliminar.dataset.id = d.id;
                btnEliminar.dataset.nombre = (d.sucursal || 'Sin sucursal') + ' · HH ' + (d.hh || 'N/A');
            }

            const formBox = document.querySelector('.form-column .box');
            if (formBox) {
                formBox.classList.add('modo-edicion');
                /* El maestro está fijo al lado: se sube su propio scroll, sin mover
                   la página. */
                const form = document.getElementById('formImpresora');
                if (form) form.scrollTo({ top: 0, behavior: 'smooth' });
            }

            actualizarBotonMapaCasaMatriz();

            /* Se recuerda cuál está cargada para los botones del encabezado. */
            impresoraEnMaestro = d;
            marcarFilaImpresora(d.id);
            textoMaestroImpresora(d);
            habilitarBotonesMaestroImpresora(true);
        }

        /* La impresora que está cargada en el maestro. */
        let impresoraEnMaestro = null;

        function habilitarBotonesMaestroImpresora(hay) {
            const info = document.getElementById('btnInfoMaestro');
            const pedir = document.getElementById('btnPedirTonerMaestro');
            const conIp = hay && impresoraEnMaestro && String(impresoraEnMaestro.ip || '').trim() !== '';
            if (info) info.disabled = !conIp;
            if (pedir) pedir.disabled = !hay;
        }

        /* Marca en el listado la fila que se está editando. */
        function marcarFilaImpresora(id) {
            document.querySelectorAll('#printerTable tbody tr.fila-en-maestro')
                .forEach(tr => tr.classList.remove('fila-en-maestro'));
            const clave = String(id || '').trim();
            if (clave === '') return;
            const badge = document.querySelector('#printerTable .toner-badge[data-id="' + clave + '"]');
            const contador = document.getElementById('contador-' + clave);
            const fila = (badge && badge.closest('tr')) || (contador && contador.closest('tr'));
            if (fila) fila.classList.add('fila-en-maestro');
        }

        /* Deja dicho arriba del maestro qué impresora se está editando. */
        function textoMaestroImpresora(d) {
            const sub = document.getElementById('impMaestroSub');
            if (!sub) return;
            if (!d) {
                sub.textContent = 'Aprieta una fila del listado para cargarla acá.';
                return;
            }
            const partes = [];
            if (d.sucursal) partes.push(d.sucursal);
            if (d.ubicacion_fisica) partes.push(d.ubicacion_fisica);
            if (d.hh) partes.push('HH ' + d.hh);
            sub.textContent = 'Editando: ' + (partes.length ? partes.join(' · ') : 'impresora sin datos');
        }

        /* El análisis de la impresora cargada. */
        function infoDesdeMaestro() {
            if (!impresoraEnMaestro) return;
            abrirAnalisis(impresoraEnMaestro);
        }

        /* Pedir tóner para la impresora cargada: mismo enlace y mismas credenciales
           que tenía el botón del listado. */
        function pedirTonerDesdeMaestro() {
            if (!impresoraEnMaestro) return;
            alert('Credenciales Dimacofi:\n\nCorreo: admin@treck.cl\nContraseña: Dimacofi1+');
            window.open('https://soportedimacoficl.custhelp.com/app/sv/supplier/form', '_blank');
        }

        /*
           Misma regla que en usuarios.php y equipos.php: el maestro se baja hasta
           quedar a la altura de la tabla, pero solo con lo que sobre. Si el
           formulario es largo y no alcanza, se queda arriba.
        */
        function alinearMaestroImpresoras() {
            const col = document.querySelector('.page-content .form-column');
            const caja = col ? col.querySelector('.box') : null;
            const form = document.getElementById('formImpresora');
            const tabla = document.querySelector('.printer-list-scroll');
            if (!col || !caja || !form || !tabla) return;

            col.style.paddingTop = '0px';
            const dif = Math.round(tabla.getBoundingClientRect().top - col.getBoundingClientRect().top);
            if (dif <= 0) return;

            const necesita = caja.clientHeight + (form.scrollHeight - form.clientHeight);
            const sobra = Math.round(col.clientHeight - necesita);
            col.style.paddingTop = Math.max(0, Math.min(dif, sobra)) + 'px';
        }

        document.addEventListener('DOMContentLoaded', alinearMaestroImpresoras);
        window.addEventListener('load', alinearMaestroImpresoras);
        window.addEventListener('resize', alinearMaestroImpresoras);

        function limpiarFormulario() { 
            document.getElementById('formImpresora').reset(); 
            document.getElementById('imp_id').value = ''; 
            document.getElementById('imp_tipo_uso').value = 'Produccion';
            document.getElementById('imp_vida_util_copias').value = 500000;
            document.getElementById('imp_mal_estado').value = '0';
            actualizarBotonMalEstado();

            const btnEliminar = document.getElementById('btnEliminarFormulario');
            if (btnEliminar) {
                btnEliminar.style.display = 'none';
                btnEliminar.dataset.id = '';
                btnEliminar.dataset.nombre = '';
            }

            const formBox = document.querySelector('.form-column .box');
            if (formBox) formBox.classList.remove('modo-edicion');

            impresoraEnMaestro = null;
            marcarFilaImpresora('');
            textoMaestroImpresora(null);
            habilitarBotonesMaestroImpresora(false);

            /* Una sucursal que se hubiera agregado al vuelo no queda pegada. */
            const selSuc = document.getElementById('imp_sucursal');
            if (selSuc) {
                selSuc.querySelectorAll('option[data-guardada]').forEach(o => o.remove());
                selSuc.value = '';
            }

            actualizarBotonMapaCasaMatriz();
        }

        /* Botón "Nueva impresora": deja el formulario en blanco y listo para escribir. */
        function nuevaImpresora() {
            limpiarFormulario();
            const form = document.getElementById('formImpresora');
            if (form) form.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            const sel = document.getElementById('imp_sucursal');
            if (sel) sel.focus();
        }

        /* =========================================================
           LA FICHA DE LA IMPRESORA
           El panel ancho que se abre encima del listado, igual que en usuarios y
           equipos. Los datos vienen con la fila, así que abrir es instantáneo. El
           maestro escondido se sigue cargando porque de ahí salen el análisis, el
           pedido de tóner y el borrado, que ya estaban hechos.
           ========================================================= */
        const SUCURSALES_IMP = <?= json_encode(array_values($sucursalesImpresora), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
        let impresoraEnFicha = null;

        function escaparImp(v) {
            return String(v == null ? '' : v).replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
        }

        function valorImp(v) {
            const t = String(v ?? '').trim();
            if (t === '' || ['NULL', 'N/A', '-', '—', '0000-00-00'].includes(t.toUpperCase())) return '';
            return t;
        }

        function grupoImp(titulo, html) {
            return '<div class="imp-grupo"><h3 class="imp-grupo-titulo">' + escaparImp(titulo) + '</h3>' +
                   '<div class="imp-datos">' + html + '</div></div>';
        }

        function campoImp(rotulo, nombre, valor, opciones) {
            const o = opciones || {};
            const v = String(valor ?? '').trim();
            const id = 'impf_' + nombre;
            const valorMostrado = o.tipo === 'date'
                ? (v.substring(0, 10) === '0000-00-00' ? '' : v.substring(0, 10))
                : v;

            return '<div class="imp-dato' + (o.ancho ? ' ancho' : '') + '">' +
                   '<label class="rotulo" for="' + id + '">' + escaparImp(rotulo) + '</label>' +
                   '<input type="' + (o.tipo || 'text') + '" name="' + nombre + '" id="' + id + '"' +
                   (o.min !== undefined ? ' min="' + o.min + '"' : '') +
                   ' class="' + (o.mono ? 'mono-campo' : '') + '"' +
                   ' value="' + escaparImp(valorMostrado) + '"' +
                   ' placeholder="' + escaparImp(o.pista || '') + '"' +
                   (o.requerido ? ' required' : '') +
                   (o.soloLectura ? ' readonly' : '') + '>' +
                   (o.ayuda ? '<small class="imp-pista">' + escaparImp(o.ayuda) + '</small>' : '') +
                   '</div>';
        }

        /* Un desplegable con su lista. Si lo guardado no está en la lista se agrega,
           para no perder lo que tenía la impresora. */
        function selectImp(rotulo, nombre, valor, lista, opciones) {
            const o = opciones || {};
            const v = valorImp(valor);
            const opts = lista.slice();
            const plano = (x) => String(x || '').trim().toLowerCase();
            if (v !== '' && !opts.some(x => plano(x.valor ?? x) === plano(v))) {
                opts.push({ valor: v, texto: v + ' (lo que tiene guardado)' });
            }

            return '<div class="imp-dato' + (o.ancho ? ' ancho' : '') + '">' +
                   '<label class="rotulo" for="impf_' + nombre + '">' + escaparImp(rotulo) + '</label>' +
                   '<select name="' + nombre + '" id="impf_' + nombre + '"' + (o.requerido ? ' required' : '') + '>' +
                   (o.sinVacio ? '' : '<option value="">— Seleccionar —</option>') +
                   opts.map(x => {
                       const val = x.valor ?? x;
                       const txt = x.texto ?? x;
                       const esta = v !== '' && plano(val) === plano(v);
                       return '<option value="' + escaparImp(esta ? v : val) + '"' + (esta ? ' selected' : '') + '>' +
                              escaparImp(txt) + '</option>';
                   }).join('') +
                   '</select></div>';
        }

        function pintarFichaImpresora(d) {
            const datos = d || {};
            document.getElementById('impf_id').value = datos.id || '';
            document.getElementById('impf_mal_estado').value = parseInt(datos.mal_estado || 0, 10) === 1 ? '1' : '0';

            let html = grupoImp('Dónde está',
                selectImp('Sucursal', 'sucursal', datos.sucursal, SUCURSALES_IMP, {requerido: true}) +
                campoImp('Ubicación física', 'ubicacion_fisica', datos.ubicacion_fisica, {pista: 'Ej: Recepción Gerencia'}) +
                selectImp('Tipo de uso', 'tipo_uso', datos.tipo_uso || 'Produccion',
                          [{valor: 'Produccion', texto: 'Producción'}, {valor: 'Respaldo', texto: 'Respaldo'}],
                          {sinVacio: true, ancho: true})
            );

            html += grupoImp('Cómo se identifica',
                campoImp('IP del equipo', 'ip', datos.ip, {mono: true, pista: '10.100.x.x'}) +
                campoImp('Identificador HH', 'hh', datos.hh, {mono: true}) +
                campoImp('N° de serie', 'numero_serie', datos.numero_serie, {ancho: true, mono: true})
            );

            html += grupoImp('Contador y vida útil',
                /* Es el contador que se lee de la impresora en tiempo real, así que no
                   se escribe a mano: se muestra bloqueado. Igual viaja al guardar
                   para que quede tal como está. En la base la columna sigue
                   llamándose ultimo_contador. */
                campoImp('Contador en tiempo real', 'ultimo_contador', datos.ultimo_contador || 0,
                         {tipo: 'number', min: 0, soloLectura: true,
                          ayuda: 'Lo lee el sistema desde la impresora. No se edita a mano.'}) +
                campoImp('Meta vida útil', 'vida_util_copias', datos.vida_util_copias || 500000, {tipo: 'number', min: 1,
                         ayuda: 'Cuántas copias se espera que dure.'}) +
                campoImp('Fecha de compra', 'fecha_compra', datos.fecha_compra, {tipo: 'date'}) +
                /* El plano de la oficina, en la celda que queda al lado de la fecha.
                   Solo en Casa Matriz: es la única sucursal con mapa de dónde está
                   cada impresora. */
                (esCasaMatrizTexto(valorImp(datos.sucursal)) ? celdaMapaImpresora() : '')
            );

            document.getElementById('impPanelCuerpo').innerHTML = html;
        }

        /*
           Si en el panel se cambia la sucursal, la celda del mapa tiene que
           aparecer o irse en el momento: si no, alguien pasa una impresora a
           Copiapó y le sigue ofreciendo el plano de Casa Matriz.
        */
        document.addEventListener('change', function (e) {
            if (!e.target || e.target.id !== 'impf_sucursal') return;
            const cuerpo = document.getElementById('impPanelCuerpo');
            if (!cuerpo) return;

            const esMatriz = esCasaMatrizTexto(e.target.value);
            const celda = cuerpo.querySelector('.btn-mapa-panel')?.closest('.imp-dato');
            /* La fecha de compra es la última celda del grupo del contador: el botón
               va justo después, en el hueco que ella deja. */
            const laFecha = document.getElementById('impf_fecha_compra')?.closest('.imp-dato');

            if (esMatriz && !celda && laFecha) {
                laFecha.insertAdjacentHTML('afterend', celdaMapaImpresora());
            } else if (!esMatriz && celda) {
                celda.remove();
            }
        });

        /*
           LA CELDA DEL MAPA
           Va al lado de la fecha de compra, en el hueco que ella deja: es media
           fila, sin la clase "ancho". Se define acá una sola vez porque la usan
           dos lugares: al dibujar la ficha y al cambiar la sucursal en el panel.
        */
        function celdaMapaImpresora() {
            return '<div class="imp-dato">' +
                       '<label class="rotulo">Dónde está en la oficina</label>' +
                       '<button type="button" class="btn-mapa-panel" onclick="verUbicacionEnElMapa()">' +
                           '<i class="fas fa-map-location-dot"></i> Ver ubicación' +
                       '</button>' +
                       '<small class="imp-pista">El plano de Casa Matriz.</small>' +
                   '</div>';
        }

        function tituloImpresoraFicha(d) {
            const suc = valorImp(d.sucursal);
            const ubi = valorImp(d.ubicacion_fisica);
            return (suc + (ubi ? ' - ' + ubi : '')).trim() || 'Impresora sin sucursal';
        }

        function abrirFichaImpresora(d) {
            const panel = document.getElementById('panelImpresora');
            if (!panel) { editarImpresora(d); return; }

            editarImpresora(d);
            impresoraEnFicha = d || {};

            document.getElementById('impFichaNombre').textContent = tituloImpresoraFicha(impresoraEnFicha);
            document.getElementById('impFichaSub').textContent =
                [valorImp(d.hh) ? 'HH ' + valorImp(d.hh) : '', valorImp(d.ip), valorImp(d.numero_serie)]
                    .filter(Boolean).join(' · ') || 'Sin HH ni IP registrados';

            habilitarAccionesFichaImpresora(true);
            pintarFichaImpresora(d);

            panel.classList.add('abierto');
            panel.setAttribute('aria-hidden', 'false');
        }

        /* Una impresora nueva: la misma ficha en blanco. Sin id, el servidor la crea. */
        function nuevaFichaImpresora() {
            const panel = document.getElementById('panelImpresora');
            if (!panel) { nuevaImpresora(); return; }

            limpiarFormulario();
            impresoraEnFicha = null;
            document.getElementById('impFichaNombre').textContent = 'Impresora nueva';
            document.getElementById('impFichaSub').textContent = 'Llena los datos y aprieta Guardar cambios';
            habilitarAccionesFichaImpresora(false);

            pintarFichaImpresora({ tipo_uso: 'Produccion', vida_util_copias: 500000, ultimo_contador: 0 });
            panel.classList.add('abierto');
            panel.setAttribute('aria-hidden', 'false');

            const sel = document.getElementById('impf_sucursal');
            if (sel) sel.focus();
        }

        function habilitarAccionesFichaImpresora(hay) {
            const conIp = hay && impresoraEnFicha && String(impresoraEnFicha.ip || '').trim() !== '';
            const analisis = document.getElementById('impFichaAnalisis');
            const toner = document.getElementById('impFichaToner');
            const borrar = document.getElementById('impFichaBorrar');
            if (analisis) analisis.disabled = !conIp;
            if (toner) toner.disabled = !hay;
            if (borrar) borrar.disabled = !hay;
        }

        function cerrarFichaImpresora() {
            const panel = document.getElementById('panelImpresora');
            if (!panel) return;
            panel.classList.remove('abierto');
            panel.setAttribute('aria-hidden', 'true');
            marcarFilaImpresora('');
        }

        function analisisDesdeLaFichaImpresora() {
            if (!impresoraEnFicha) return;
            abrirAnalisis(impresoraEnFicha);
        }

        function pedirTonerDesdeLaFichaImpresora() {
            if (!impresoraEnFicha) return;
            pedirTonerDesdeMaestro();
        }

        function eliminarDesdeLaFichaImpresora() {
            if (!impresoraEnFicha) {
                alert('Esta impresora todavía no está guardada, así que no hay nada que borrar.');
                return;
            }
            abrirConfirmacionEliminarDesdeFormulario();
        }

        function confirmarGuardarFichaImpresora(event) {
            const suc = document.getElementById('impf_sucursal');
            if (!suc || String(suc.value || '').trim() === '') {
                event.preventDefault();
                alert('Falta la sucursal: es el dato con el que se ubica la impresora.');
                suc && suc.focus();
                return false;
            }

            const resumen = tituloImpresoraFicha({
                sucursal: suc.value,
                ubicacion_fisica: document.getElementById('impf_ubicacion_fisica').value
            }) + ' · HH ' + (document.getElementById('impf_hh').value || 'sin HH');

            if (!confirm('¿Guardar los cambios de esta impresora?\n\n' + resumen)) {
                event.preventDefault();
                return false;
            }
            return true;
        }

        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') cerrarFichaImpresora();
        });

        function actualizarBotonMalEstado() {
            const input = document.getElementById('imp_mal_estado');
            const btn = document.getElementById('btnMalEstado');
            const help = document.getElementById('malEstadoHelp');
            const activo = input && input.value === '1';

            if (btn) {
                btn.classList.toggle('activo', activo);
                btn.innerHTML = activo
                    ? '<i class="fas fa-circle-xmark"></i> Quitar marca de mal estado'
                    : '<i class="fas fa-triangle-exclamation"></i> Marcar impresora en mal estado';
            }
            if (help) {
                help.textContent = activo
                    ? 'Esta impresora quedará como "Requiere cambio" en el listado y en el PDF.'
                    : 'Si la marcas, aparecerá como "Requiere cambio" en el informe.';
            }
        }

        function toggleMalEstado() {
            const input = document.getElementById('imp_mal_estado');
            if (!input) return;
            input.value = input.value === '1' ? '0' : '1';
            actualizarBotonMalEstado();
        }

        function abrirConfirmacionEliminarDesdeFormulario() {
            const btnEliminar = document.getElementById('btnEliminarFormulario');
            const id = btnEliminar ? btnEliminar.dataset.id : '';
            const nombre = btnEliminar ? btnEliminar.dataset.nombre : '';

            if (!id) {
                alert('Primero debes seleccionar una impresora con el botón EDITAR.');
                return;
            }

            abrirConfirmacionEliminar(id, nombre);
        }

        function abrirConfirmacionEliminar(id, nombre) {
            const modal = document.getElementById('modalConfirmEliminar');
            const info = document.getElementById('deleteSelectedInfo');
            const link = document.getElementById('confirmDeleteLink');

            if (info) info.textContent = nombre || 'Impresora seleccionada';
            /* En la ventana se avisa que viene de ahí, para no cargar la página
               completa dentro del recuadro al terminar de borrar. */
            const enVentana = document.body.classList.contains('embed-impresora');
            if (link) link.href = 'impresoras.php?eliminar=' + encodeURIComponent(id) + (enVentana ? '&embed=1' : '');
            if (modal) modal.style.display = 'flex';
        }

        function cerrarConfirmacionEliminar() {
            const modal = document.getElementById('modalConfirmEliminar');
            if (modal) modal.style.display = 'none';
        }

        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') { cerrarConfirmacionEliminar(); cerrarMapaCasaMatriz(); cerrarModalInformeImpresoras(); }
        });



        function esCasaMatrizTexto(valor) {
            return String(valor || '').trim().toLowerCase().startsWith('casa matriz');
        }

        function actualizarBotonMapaCasaMatriz() {
            const sucursal = document.getElementById('imp_sucursal')?.value || '';
            const ubicacion = document.getElementById('imp_ubicacion_fisica')?.value || '';
            const group = document.getElementById('mapaCasaGroup');
            const help = document.getElementById('mapaCasaHelp');

            if (!group) return;

            const mostrar = esCasaMatrizTexto(sucursal);
            group.classList.toggle('show', mostrar);

            if (help) {
                help.textContent = mostrar
                    ? 'Mapa disponible para Casa Matriz' + (ubicacion ? ' · ' + ubicacion : '') + '.'
                    : 'Disponible solo para impresoras de Casa Matriz.';
            }
        }

        function abrirMapaCasaMatriz() {
            const sucursal = document.getElementById('imp_sucursal')?.value || '';
            const ubicacion = document.getElementById('imp_ubicacion_fisica')?.value || '';

            if (!esCasaMatrizTexto(sucursal)) {
                alert('El mapa solo está disponible para impresoras de Casa Matriz.');
                return;
            }

            const titulo = document.getElementById('mapaCasaTitulo');
            if (titulo) {
                titulo.textContent = ubicacion
                    ? 'Ubicación seleccionada: ' + ubicacion
                    : 'Plano de ubicación de impresoras';
            }

            const modal = document.getElementById('modalMapaCasaMatriz');
            if (modal) modal.classList.add('show');
        }

        /*
           El mismo mapa, pero abierto desde el panel lateral. Va aparte de
           abrirMapaCasaMatriz() porque esa lee los campos del formulario viejo
           (imp_sucursal) y el panel usa los suyos (impf_sucursal).
        */
        function verUbicacionEnElMapa() {
            const sucursal = document.getElementById('impf_sucursal')?.value || '';
            const ubicacion = document.getElementById('impf_ubicacion_fisica')?.value || '';

            if (!esCasaMatrizTexto(sucursal)) {
                alert('El mapa solo está disponible para las impresoras de Casa Matriz.');
                return;
            }

            const titulo = document.getElementById('mapaCasaTitulo');
            if (titulo) {
                titulo.textContent = ubicacion
                    ? 'Ubicación de esta impresora: ' + ubicacion
                    : 'Plano de ubicación de impresoras';
            }

            const modal = document.getElementById('modalMapaCasaMatriz');
            if (modal) modal.classList.add('show');
        }

        function cerrarMapaCasaMatriz(event) {
            if (event && event.target && event.target.id !== 'modalMapaCasaMatriz') return;
            const modal = document.getElementById('modalMapaCasaMatriz');
            if (modal) modal.classList.remove('show');
        }

        function descargarPDFLista() {
            const { jsPDF } = window.jspdf; const doc = new jsPDF();
            doc.text("Inventario General de Impresoras", 14, 20);
            let data = [];
            /* Se arma con los datos de la fila y no con el número de celda: al
               pasar a la grilla las columnas cambiaron de orden y el PDF salía
               con la información corrida. */
            document.querySelectorAll("#printerTable tbody tr").forEach(tr => {
                if (tr.style.display !== "none") {
                    const sucursal = String(tr.dataset.sucursalReal || tr.dataset.sucursal || '').trim();
                    const hh = String(tr.dataset.hh || '').trim();
                    const badge = tr.querySelector('.toner-badge');
                    const contador = tr.querySelector('.contador-num');
                    data.push([
                        (sucursal || 'Sin sucursal') + (hh ? ' · HH ' + hh : ''),
                        String(tr.dataset.ip || '').trim() || 'Sin IP',
                        badge ? badge.innerText.trim() : 'N/A',
                        contador ? contador.innerText.trim() : '---'
                    ]);
                }
            });
            doc.autoTable({ head: [['Sucursal / HH', 'IP', 'Tóner', 'Contador']], body: data, startY: 30 });
            doc.save("inventario_impresoras.pdf");
        }

        function ordenarPorToner() {
            let tbody = document.querySelector("#printerTable tbody");
            let filas = Array.from(tbody.querySelectorAll("tr"));
            filas.sort((a, b) => {
                let valA = a.querySelector(".badge").innerText.trim();
                let valB = b.querySelector(".badge").innerText.trim();
                let numA = valA.includes("%") ? parseInt(valA) : 999;
                let numB = valB.includes("%") ? parseInt(valB) : 999;
                return numA - numB;
            });
            filas.forEach(f => tbody.appendChild(f));
        }

        
        


        function nombreMesActualExcel() {
            const meses = ['Enero','Febrero','Marzo','Abril','Mayo','Junio','Julio','Agosto','Septiembre','Octubre','Noviembre','Diciembre'];
            return meses[new Date().getMonth()] || 'Mes';
        }

        function normalizarHHExcel(valor) {
            return String(valor || '').replace(/\D+/g, '').trim();
        }

        function numeroExcel(valor) {
            const limpio = String(valor ?? '')
                .replace(/\./g, '')
                .replace(/,/g, '')
                .replace(/[^0-9\-]/g, '')
                .trim();
            if (limpio === '' || limpio === '-') return '';
            const n = parseInt(limpio, 10);
            return Number.isFinite(n) ? n : '';
        }

        function textoExcel(valor) {
            return String(valor ?? '')
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;');
        }

        function fechaExcelDMY(fechaISO) {
            const raw = String(fechaISO || '').trim();
            if (!raw || raw === '0000-00-00') return '';
            const p = raw.split('-');
            if (p.length === 3 && p[0].length === 4) return `${p[2]}-${p[1]}-${p[0]}`;
            return raw;
        }

        function descargarExcelContadoresTiempoReal() {
            const tabla = document.getElementById('printerTable');
            const tbody = tabla ? tabla.querySelector('tbody') : null;
            if (!tbody) {
                alert('No se encontró el listado de impresoras.');
                return;
            }

            const filasBase = Array.from(tbody.querySelectorAll('tr'));
            if (!filasBase.length) {
                alert('No hay impresoras para exportar.');
                return;
            }

            // Orden exacto del Excel antiguo. No usa el orden visible de la tabla
            // porque la tabla puede quedar ordenada por tóner después de actualizar niveles.
            const ordenHH = [
                '2014632', '3901570', '2014630', '1999541', '4347225', '4311110', '2014636', '3901561',
                '4321121', '2014628', '3901565', '3901554', '1966579', '2014635', '4321111', '4347224',
                '4347223', '4347205', '4347211', '4347213', '4347226', '4347210', '1960530', '4347232',
                '1999580', '4347238', '1999579', '3901556', '1979522', '1999585', '4321107', '4347259',
                '1999586', '3901557', '3901566', '4311113', '1966581', '2014634', '1979578', '4321110',
                '2014637', '4143923', '1979524', '4321108', '1979579', '4347227', '1979587', '3901567',
                '2359587', '4347233', '1979586', '4347231', '1979527', '3901568', '4321112', '2071622',
                '4347239'
            ];

            const ordenMap = new Map();
            ordenHH.forEach((hh, i) => ordenMap.set(normalizarHHExcel(hh), i));

            // Sucursal exacta del Excel antiguo por HH.
            // Aquí viene Casa Matriz + ubicación física en una sola columna.
            const sucursalOrdenPorHH = {
                '2014632': "Casa Matriz",
                '3901570': "Casa Matriz",
                '2014630': "Casa Matriz B2B",
                '1999541': "Casa Matriz B2B Respaldo",
                '4347225': "Casa Matriz Contabilidad",
                '4311110': "Casa Matriz Despacho",
                '2014636': "Casa Matriz Ecommerce",
                '3901561': "Casa Matriz Gerencia Ventas",
                '4321121': "Casa Matriz Impresora Oficinas",
                '2014628': "Casa Matriz Informatica",
                '3901565': "Casa Matriz Oficinas Antigua",
                '3901554': "Casa Matriz Recepcion Gerencia",
                '1966579': "Casa Matriz Recepcion Ventas",
                '2014635': "Casa Matriz RRHH",
                '4321111': "Casa Matriz Sala de Ventas",
                '4347224': "Casa Matriz Taller Corporativo",
                '4347223': "Casa Matriz Vendedores",
                '4347205': "Valle Grande",
                '4347211': "Valle Grande",
                '4347213': "Valle Grande",
                '4347226': "Valle Grande",
                '4347210': "Quilicura",
                '1960530': "Arica",
                '4347232': "Arica",
                '1999580': "Iquique",
                '4347238': "Iquique",
                '1999579': "Calama",
                '3901556': "Calama",
                '1979522': "Antofagasta",
                '1999585': "Antofagasta",
                '4321107': "Antofagasta",
                '4347259': "Antofagasta",
                '1999586': "Copiapo",
                '3901557': "Copiapo",
                '3901566': "La Serena",
                '4311113': "La Serena",
                '1966581': "Salamanca",
                '2014634': "Salamanca",
                '1979578': "Los Andes",
                '4321110': "Los Andes",
                '2014637': "Viña del Mar",
                '4143923': "Viña del Mar",
                '1979524': "Rancagua",
                '4321108': "Rancagua",
                '1979579': "Talca",
                '4347227': "Talca",
                '1979587': "Concepcion",
                '3901567': "Concepcion",
                '2359587': "Los Angeles",
                '4347233': "Los Angeles",
                '1979586': "Temuco",
                '4347231': "Temuco",
                '1979527': "Puerto Montt",
                '3901568': "Puerto Montt",
                '4321112': "Puerto Montt",
                '2071622': "Punta Arenas",
                '4347239': "Punta Arenas"
            };

            function hhDesdeFilaExcel(tr) {
                const desdeData = normalizarHHExcel(tr.dataset.hh || '');
                if (desdeData) return desdeData;

                /* Respaldo por si a la fila le faltara el data-hh: se lee de la
                   celda de HH, que en la grilla es la cuarta. */
                const celdaHH = tr.querySelector('.col-hh');
                const texto = celdaHH ? celdaHH.innerText : '';
                const match = String(texto).match(/([0-9]{5,})/);
                return match ? normalizarHHExcel(match[1]) : '';
            }

            function indiceOrdenHH(hh) {
                const limpio = normalizarHHExcel(hh);
                if (ordenMap.has(limpio)) return ordenMap.get(limpio);

                // Ayuda si algún HH viene digitado corto o con un dígito menos.
                const candidato = ordenHH.find(x => x.startsWith(limpio) || limpio.startsWith(x));
                return candidato ? ordenMap.get(candidato) : 99999;
            }

            const filas = filasBase.slice().sort((a, b) => {
                const hha = hhDesdeFilaExcel(a);
                const hhb = hhDesdeFilaExcel(b);

                const ia = indiceOrdenHH(hha);
                const ib = indiceOrdenHH(hhb);

                if (ia !== ib) return ia - ib;

                // Los HH que no estén en el Excel antiguo quedan al final,
                // sin usar tóner ni contador como criterio.
                const sa = String(a.dataset.sucursalReal || a.dataset.sucursal || '').localeCompare(String(b.dataset.sucursalReal || b.dataset.sucursal || ''), 'es');
                if (sa !== 0) return sa;

                return hha.localeCompare(hhb, 'es', { numeric: true });
            });

            const fecha = new Date();
            const fechaTitulo = fecha.toLocaleDateString('es-CL') + ', ' + fecha.toLocaleTimeString('es-CL');
            const mes = nombreMesActualExcel();
            const costoPorImpresion = 9.73;
            const nombreArchivoMes = mes.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');

            const columnas = [
                'Identificador HH',
                'Sucursal',
                'Tipo impresora',
                'IP impresora',
                'N/S',
                'Fecha compra',
                'Último contador Dimacofi',
                'Contador tiempo real',
                'Cantidad impresión ' + mes,
                'Costo mes'
            ];

            let html = `<!doctype html>
<html>
<head>
<meta charset="UTF-8">
<style>
    table { border-collapse: collapse; font-family: Arial, Helvetica, sans-serif; }
    td, th { border: 1px solid #bfc8cf; padding: 4px 6px; font-size: 11px; }
    .titulo { background: #ffc107; color: #111; font-size: 16px; font-weight: 900; text-align: center; }
    .head { background: #111; color: #fff; font-weight: 900; text-align: center; }
    .row-ok td { background: #e8f4ed; }
    .row-revisar td { background: #fff4cc; }
    .txt { mso-number-format:"\\@"; }
    .num { mso-number-format:"0"; text-align: right; }
    .money { mso-number-format:"\@"; text-align: right; }


/* =========================================================
   AJUSTE CHATGPT: cotización compacta sin scroll horizontal
   La tabla usa todo el ancho disponible y solo queda scroll vertical.
   ========================================================= */
#modalCotizacion .modal-cot-box {
    width: min(1160px, 98vw) !important;
    height: min(900px, 96vh) !important;
    max-height: 96vh !important;
}
#modalCotizacion .modal-cot-body {
    padding: 14px 18px !important;
    gap: 10px !important;
}
#modalCotizacion #cotizacionRenovacionContenido {
    padding: 10px !important;
}
#modalCotizacion .cotizacion-scroll-wrap {
    overflow-y: auto !important;
    overflow-x: hidden !important;
    width: 100% !important;
}
#modalCotizacion .tabla-cotizacion-renovacion {
    width: 100% !important;
    min-width: 0 !important;
    table-layout: fixed !important;
    border-collapse: collapse !important;
}
#modalCotizacion #cotizacionRenovacionContenido .tabla-cotizacion-renovacion {
    min-width: 0 !important;
}
#cotizacionRenovacionContenido .tabla-cotizacion-renovacion {
    min-width: 0 !important;
}
#modalCotizacion .tabla-cotizacion-renovacion th,
#modalCotizacion .tabla-cotizacion-renovacion td {
    padding: 6px 7px !important;
    font-size: 11px !important;
    line-height: 1.15 !important;
    white-space: normal !important;
    word-break: break-word !important;
    overflow-wrap: anywhere !important;
}
#modalCotizacion .tabla-cotizacion-renovacion td b {
    font-size: 11px !important;
    line-height: 1.15 !important;
}
#modalCotizacion .tabla-cotizacion-renovacion td small {
    font-size: 9px !important;
    line-height: 1.1 !important;
}
#modalCotizacion .tabla-cotizacion-renovacion th:nth-child(1),
#modalCotizacion .tabla-cotizacion-renovacion td:nth-child(1) {
    width: 42px !important;
    min-width: 42px !important;
    max-width: 42px !important;
    text-align: center !important;
}
#modalCotizacion .tabla-cotizacion-renovacion th:nth-child(2),
#modalCotizacion .tabla-cotizacion-renovacion td:nth-child(2) { width: 28% !important; }
#modalCotizacion .tabla-cotizacion-renovacion th:nth-child(3),
#modalCotizacion .tabla-cotizacion-renovacion td:nth-child(3) { width: 10% !important; }
#modalCotizacion .tabla-cotizacion-renovacion th:nth-child(4),
#modalCotizacion .tabla-cotizacion-renovacion td:nth-child(4) { width: 12% !important; }
#modalCotizacion .tabla-cotizacion-renovacion th:nth-child(5),
#modalCotizacion .tabla-cotizacion-renovacion td:nth-child(5) { width: 44px !important; text-align: center !important; }
#modalCotizacion .tabla-cotizacion-renovacion th:nth-child(6),
#modalCotizacion .tabla-cotizacion-renovacion td:nth-child(6) { width: 22% !important; }
#modalCotizacion .tabla-cotizacion-renovacion th:nth-child(7),
#modalCotizacion .tabla-cotizacion-renovacion td:nth-child(7) { width: 12% !important; }
#modalCotizacion .tabla-cotizacion-renovacion th:nth-child(8),
#modalCotizacion .tabla-cotizacion-renovacion td:nth-child(8) { width: 12% !important; }
#modalCotizacion .cotizacion-input {
    width: 100% !important;
    min-width: 0 !important;
    height: 34px !important;
    padding: 0 8px !important;
    font-size: 11px !important;
}
#modalCotizacion .btn-cot-quitar {
    width: 28px !important;
    height: 28px !important;
    min-width: 28px !important;
    font-size: 20px !important;
}
#modalCotizacion .cotizacion-manual-panel {
    grid-template-columns: minmax(0, 1fr) auto auto !important;
    padding: 9px 10px !important;
    margin-bottom: 6px !important;
}
#modalCotizacion .cotizacion-manual-panel select,
#modalCotizacion .cotizacion-manual-panel input {
    height: 34px !important;
    font-size: 11px !important;
}
#modalCotizacion .btn-cot-agregar-manual,
#modalCotizacion .btn-cot-restaurar {
    height: 34px !important;
    padding: 0 10px !important;
}
#modalCotizacion .modal-cot-toolbar {
    padding-top: 8px !important;
}
#modalCotizacion .modal-cot-total {
    padding: 8px 12px !important;
}
#modalCotizacion .modal-cot-total b {
    font-size: 20px !important;
}
@media (max-width: 900px) {
    #modalCotizacion .cotizacion-scroll-wrap {
        overflow-x: auto !important;
    }
    #modalCotizacion .tabla-cotizacion-renovacion {
        min-width: 760px !important;
    }
}



/* =========================================================
   AJUSTE FINAL CHATGPT - COTIZACION SIN SCROLL HORIZONTAL
   La tabla se comprime al ancho del modal. Se oculta TOTAL en pantalla
   porque el total global ya aparece abajo, y así queda todo visible.
   ========================================================= */
#modalCotizacion .modal-cot-box{
    width: calc(100vw - 24px) !important;
    max-width: 1280px !important;
}
#modalCotizacion .modal-cot-body{
    padding: 12px 16px !important;
}
#modalCotizacion #cotizacionRenovacionContenido{
    padding: 8px !important;
}
#modalCotizacion .cotizacion-scroll-wrap{
    overflow-x: hidden !important;
    overflow-y: auto !important;
    width: 100% !important;
}
#modalCotizacion .tabla-cotizacion-renovacion{
    width: 100% !important;
    min-width: 0 !important;
    max-width: 100% !important;
    table-layout: fixed !important;
    border-collapse: collapse !important;
    border-spacing: 0 !important;
}
#modalCotizacion .tabla-cotizacion-renovacion th,
#modalCotizacion .tabla-cotizacion-renovacion td{
    padding: 6px 7px !important;
    font-size: 11px !important;
    line-height: 1.15 !important;
    white-space: normal !important;
    word-break: break-word !important;
    overflow: hidden !important;
}
#modalCotizacion .tabla-cotizacion-renovacion th:nth-child(1),
#modalCotizacion .tabla-cotizacion-renovacion td:nth-child(1){width: 6% !important; text-align:center !important;}
#modalCotizacion .tabla-cotizacion-renovacion th:nth-child(2),
#modalCotizacion .tabla-cotizacion-renovacion td:nth-child(2){width: 32% !important;}
#modalCotizacion .tabla-cotizacion-renovacion th:nth-child(3),
#modalCotizacion .tabla-cotizacion-renovacion td:nth-child(3){width: 11% !important;}
#modalCotizacion .tabla-cotizacion-renovacion th:nth-child(4),
#modalCotizacion .tabla-cotizacion-renovacion td:nth-child(4){width: 13% !important;}
#modalCotizacion .tabla-cotizacion-renovacion th:nth-child(5),
#modalCotizacion .tabla-cotizacion-renovacion td:nth-child(5){width: 5% !important; text-align:center !important;}
#modalCotizacion .tabla-cotizacion-renovacion th:nth-child(6),
#modalCotizacion .tabla-cotizacion-renovacion td:nth-child(6){width: 22% !important;}
#modalCotizacion .tabla-cotizacion-renovacion th:nth-child(7),
#modalCotizacion .tabla-cotizacion-renovacion td:nth-child(7){width: 11% !important;}
#modalCotizacion .tabla-cotizacion-renovacion th:nth-child(8),
#modalCotizacion .tabla-cotizacion-renovacion td:nth-child(8){display:none !important;}
#modalCotizacion .cotizacion-input{
    width: 100% !important;
    min-width: 0 !important;
    max-width: 100% !important;
    height: 34px !important;
    padding: 5px 7px !important;
    font-size: 11px !important;
    border-radius: 7px !important;
}
#modalCotizacion .btn-cot-quitar{
    width: 28px !important;
    height: 28px !important;
    min-width: 28px !important;
    font-size: 20px !important;
    padding: 0 !important;
}
#modalCotizacion .cotizacion-total-abajo{
    padding: 8px 14px !important;
}
#modalCotizacion .modal-cot-toolbar{
    padding-top: 8px !important;
}
</style>
</head>
<body>
<table>
<tr><th class="titulo" colspan="${columnas.length}">Contadores impresora automático - ${textoExcel(fechaTitulo)}</th></tr>
<tr>${columnas.map(c => `<th class="head">${textoExcel(c)}</th>`).join('')}</tr>`;

            filas.forEach(tr => {
                const hh = normalizarHHExcel(tr.dataset.hh || '');
                const sucursalRaw = String(tr.dataset.sucursalReal || '').trim();
                const ubicacionRaw = String(tr.dataset.ubicacion || '').trim();
                const sucursalDesdeOrden = sucursalOrdenPorHH[hh] || '';
                const sucursal = sucursalDesdeOrden || [sucursalRaw, ubicacionRaw]
                    .filter(Boolean)
                    .join(' ')
                    .replace(/\s+/g, ' ')
                    .trim();
                const tipo = String(tr.dataset.tipo || '').trim();
                const ip = String(tr.dataset.ip || '').trim();
                const serie = String(tr.dataset.serie || '').trim();
                const fechaCompra = fechaExcelDMY(tr.dataset.fechaCompra || tr.dataset.fecha || '');
                const ultimoDimacofi = numeroExcel(tr.dataset.contador || '');

                const spanContador = tr.querySelector('.contador-num');
                const contadorActual = spanContador ? numeroExcel(spanContador.getAttribute('data-raw') || spanContador.textContent || '') : '';
                const cantidadMes = (contadorActual !== '' && ultimoDimacofi !== '') ? (contadorActual - ultimoDimacofi) : '';
                const costoMes = (cantidadMes !== '' && cantidadMes > 0) ? Math.round(cantidadMes * costoPorImpresion) : '';
                const costoMesTexto = costoMes !== '' ? ('$ ' + Number(costoMes).toLocaleString('es-CL')) : '';

                const tonerBadge = tr.querySelector('.toner-badge');
                const tonerTexto = tonerBadge ? tonerBadge.textContent.trim() : '';
                const estadoRevisar = contadorActual === '' || cantidadMes === '' || cantidadMes < 0 || /offline|n\/a|esperando/i.test(tonerTexto);
                const claseFila = estadoRevisar ? 'row-revisar' : 'row-ok';

                html += `<tr class="${claseFila}">
                    <td class="txt">${textoExcel(hh)}</td>
                    <td class="txt">${textoExcel(sucursal)}</td>
                    <td class="txt">${textoExcel(tipo)}</td>
                    <td class="txt">${textoExcel(ip)}</td>
                    <td class="txt">${textoExcel(serie)}</td>
                    <td class="txt">${textoExcel(fechaCompra)}</td>
                    <td class="num">${ultimoDimacofi}</td>
                    <td class="num">${contadorActual}</td>
                    <td class="num">${cantidadMes}</td>
                    <td class="money">${textoExcel(costoMesTexto)}</td>
                </tr>`;
            });

            html += `</table></body></html>`;

            const blob = new Blob(['\ufeff' + html], { type: 'application/vnd.ms-excel;charset=utf-8;' });
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = 'contadores_impresoras_' + nombreArchivoMes + '_' + fecha.getFullYear() + '.xls';
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
            URL.revokeObjectURL(url);
        }

        function copiarContadorTiempoReal(event, id) {
            if (event) {
                event.preventDefault();
                event.stopPropagation();
            }

            const celda = document.getElementById('contador-' + id);
            if (!celda) return false;

            let valor = celda.getAttribute('data-raw') || celda.textContent || '';
            valor = String(valor).replace(/\./g, '').replace(/\s/g, '').trim();

            if (!valor || valor === '0' || valor === '---' || valor.toUpperCase() === 'N/A') {
                alert('Esta impresora no tiene contador válido para copiar.');
                return false;
            }

            const icono = event && event.target ? event.target.closest('.copy-contador-icon') : null;

            function mostrarCopiado() {
                if (icono) {
                    icono.classList.remove('fa-copy');
                    icono.classList.add('fa-check', 'copied');
                    setTimeout(() => {
                        icono.classList.remove('fa-check', 'copied');
                        icono.classList.add('fa-copy');
                    }, 900);
                }
            }

            function copiarFallback(texto) {
                const temp = document.createElement('textarea');
                temp.value = texto;
                temp.setAttribute('readonly', '');
                temp.style.position = 'fixed';
                temp.style.left = '-9999px';
                temp.style.top = '-9999px';
                document.body.appendChild(temp);
                temp.focus();
                temp.select();

                try {
                    document.execCommand('copy');
                    mostrarCopiado();
                } catch (e) {
                    alert('No se pudo copiar el contador. Copia manualmente: ' + texto);
                }

                document.body.removeChild(temp);
            }

            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(valor)
                    .then(mostrarCopiado)
                    .catch(() => copiarFallback(valor));
            } else {
                copiarFallback(valor);
            }

            return false;
        }

        function cargarImpresoraDesdeFila(event, datosImpresora) {
            const target = event.target;

            // Mantiene funcionando enlaces, botones, selects e iconos de copiar.
            if (target.closest('a, button, input, select, textarea, .btn-stacked, .copy-icon, .action-stack')) {
                return;
            }

            abrirFichaImpresora(datosImpresora);
        }

        function abrirInfoDesdeFila(event, id) {
            const target = event.target;

            // No abrir info si el usuario hizo click en botones, enlaces, selects, inputs o iconos de acción.
            if (target.closest('a, button, input, select, textarea, .btn-stacked, .copy-icon, .action-stack')) {
                return;
            }

            abrirInfoDesdePaginas(id);
        }

function abrirInfoDesdePaginas(id) {
            id = parseInt(id, 10);
            if (!id) return;

            const fila = document.querySelector('#printerTable tbody tr[onclick*="' + id + '"]');
            const btnInfo = fila ? fila.querySelector('.btn-stacked.analisis') : null;

            if (btnInfo) {
                btnInfo.click();
                return;
            }

            const btn = document.querySelector('[onclick*="abrirAnalisis({"][onclick*="\"id\":" + id + ""], [onclick*="abrirAnalisis("][onclick*="\'id\':" + id + ""]');
            if (btn) {
                btn.click();
                return;
            }

            alert('No se pudo abrir el detalle de esta impresora. Usa el botón EDITAR o revisa que el registro tenga IP.');
        }


function copiarHH(texto, elemento) {
            let tempInput = document.createElement("input");
            tempInput.value = texto;
            document.body.appendChild(tempInput);
            tempInput.select();
            document.execCommand("copy");
            document.body.removeChild(tempInput);

            elemento.classList.remove('fa-copy');
            elemento.classList.add('fa-check', 'copied');
            
            let msg = elemento.nextElementSibling;
            if(msg && msg.classList.contains('copy-msg')) {
                msg.classList.add('show');
            }
            
            setTimeout(() => {
                elemento.classList.remove('fa-check', 'copied');
                elemento.classList.add('fa-copy');
                if(msg && msg.classList.contains('copy-msg')) {
                    msg.classList.remove('show');
                }
            }, 2000); 
        }

        // CARGA AUTOMÁTICA AL ENTRAR
        document.addEventListener("DOMContentLoaded", function() {
            const sucursalInput = document.getElementById('imp_sucursal');
            const ubicacionInput = document.getElementById('imp_ubicacion_fisica');
            const filtroInicial = new URLSearchParams(window.location.search).get('buscar');
            const searchPrinter = document.getElementById('searchPrinter');

            if (sucursalInput) {
                sucursalInput.addEventListener('input', actualizarBotonMapaCasaMatriz);
                sucursalInput.addEventListener('change', actualizarBotonMapaCasaMatriz);
            }

            if (ubicacionInput) {
                ubicacionInput.addEventListener('input', actualizarBotonMapaCasaMatriz);
                ubicacionInput.addEventListener('change', actualizarBotonMapaCasaMatriz);
            }

            actualizarBotonMapaCasaMatriz();
            renderTablaCotizacionRenovacion();
            if (filtroInicial && searchPrinter) {
                searchPrinter.value = filtroInicial;
                filterPrinters();
            }
            refrescarTodoElToner();
        });

        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                cerrarModalCotizacion();
                cerrarModalInformeImpresoras();
            }
        });


        actualizarBotonMalEstado();


        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                cerrarConfirmacionQuitarCotizacion();
            }
        });

        <?php if ($editar_impresora_get > 0 || $volver_sucursal_imp !== ''): ?>
        /* Se llegó desde la vista de sucursal: se abre esa impresora y el listado
           queda filtrado en su sucursal, para no mostrar las 57. */
        (function(){
            const datos = <?php
                $filaEditarImp = null;
                if ($editar_impresora_get > 0) {
                    $stmtEditarImp = $pdo->prepare("SELECT * FROM impresoras WHERE id = ? LIMIT 1");
                    $stmtEditarImp->execute([$editar_impresora_get]);
                    $filaEditarImp = $stmtEditarImp->fetch(PDO::FETCH_ASSOC) ?: null;
                }
                echo json_encode($filaEditarImp, JSON_UNESCAPED_UNICODE);
            ?>;
            const sucursalVuelta = <?= json_encode($volver_sucursal_imp, JSON_UNESCAPED_UNICODE) ?>;
            const filtro = document.getElementById('sucursalFilter');
            const objetivo = (datos && datos.sucursal) ? datos.sucursal : sucursalVuelta;
            if(filtro && objetivo){
                const opcion = Array.from(filtro.options).find(o => o.value.trim().toLowerCase() === String(objetivo).trim().toLowerCase());
                if(opcion){
                    filtro.value = opcion.value;
                    if(typeof filterPrinters === 'function') filterPrinters();
                }
            }
            if(datos) editarImpresora(datos);
        })();
        <?php endif; ?>

        <?php if ($embed_impresora): ?>
        /* Ventana incrustada sobre la vista de sucursal: avisa a la página de atrás. */
        function cerrarVentanaImpresora(){
            if (window.parent !== window) window.parent.postMessage({tipo: 'impresora-cerrar'}, '*');
        }
        <?php if ($impresora_guardada_embed): ?>
        if (window.parent !== window) window.parent.postMessage({tipo: 'impresora-guardada'}, '*');
        <?php endif; ?>
        <?php endif; ?>
</script>
</body>
</html>
