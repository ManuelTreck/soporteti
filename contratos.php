<?php
ob_start();
require 'conexion.php';
require 'auth.php';

function h($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

function moneyFmt($n) {
    if ($n === null || $n === '' || !is_numeric($n)) return 'N/A';
    return '$' . number_format((float)$n, 0, ',', '.');
}

function fechaValidaContrato($fecha) {
    $fecha = trim((string)($fecha ?? ''));
    if ($fecha === '' || $fecha === '0000-00-00' || strtoupper($fecha) === 'NULL' || strtoupper($fecha) === 'N/A') return false;
    return strtotime($fecha) !== false;
}

function fechaCL($fecha) {
    if (!fechaValidaContrato($fecha)) return 'Sin fecha';
    return date('d-m-Y', strtotime($fecha));
}


function claveCredencialContrato() {
    /*
       IMPORTANTE:
       Cambia esta clave por una propia o define la variable de entorno CONTRATOS_SECRET_KEY.
       Si cambias la clave después, no podrás leer las claves guardadas anteriormente.
    */
    $raw = getenv('CONTRATOS_SECRET_KEY');
    if (!$raw) $raw = 'CAMBIAR_ESTA_CLAVE_LOCAL_TRECK_CONTRATOS_2026';
    return hash('sha256', $raw, true);
}

function cifrarCredencialContrato($texto) {
    $texto = (string)($texto ?? '');
    if ($texto === '') return '';
    $iv = random_bytes(16);
    $cipher = openssl_encrypt($texto, 'AES-256-CBC', claveCredencialContrato(), OPENSSL_RAW_DATA, $iv);
    if ($cipher === false) return '';
    return base64_encode($iv) . '::' . base64_encode($cipher);
}

function descifrarCredencialContrato($textoCifrado) {
    $textoCifrado = trim((string)($textoCifrado ?? ''));
    if ($textoCifrado === '' || strpos($textoCifrado, '::') === false) return '';

    [$ivB64, $cipherB64] = explode('::', $textoCifrado, 2);
    $iv = base64_decode($ivB64, true);
    $cipher = base64_decode($cipherB64, true);

    if ($iv === false || $cipher === false || strlen($iv) !== 16) return '';

    $plain = openssl_decrypt($cipher, 'AES-256-CBC', claveCredencialContrato(), OPENSSL_RAW_DATA, $iv);
    return $plain === false ? '' : $plain;
}

function estadoContrato($fecha_termino, $estado_manual = 'Activo') {
    $estado_manual = trim((string)($estado_manual ?? 'Activo'));
    if (in_array(mb_strtolower($estado_manual, 'UTF-8'), ['finalizado', 'cancelado', 'rechazado'], true)) return 'Finalizado';
    if (!fechaValidaContrato($fecha_termino)) return 'Sin fecha';

    $hoy = new DateTime(date('Y-m-d'));
    $fin = new DateTime(date('Y-m-d', strtotime($fecha_termino)));
    $diff = (int)$hoy->diff($fin)->format('%r%a');

    if ($diff < 0) return 'Vencido';
    if ($diff <= 60) return 'Por vencer';
    return 'Activo';
}

function diasRestantesContrato($fecha_termino) {
    if (!fechaValidaContrato($fecha_termino)) return null;
    $hoy = new DateTime(date('Y-m-d'));
    $fin = new DateTime(date('Y-m-d', strtotime($fecha_termino)));
    return (int)$hoy->diff($fin)->format('%r%a');
}

function valorPostContrato($campo) {
    return trim((string)($_POST[$campo] ?? ''));
}

function limpiarTextoMicrosoftCsv($valor) {
    $valor = (string)($valor ?? '');
    $valor = preg_replace('/^\xEF\xBB\xBF/', '', $valor);
    $valor = str_replace(["\xEF\xBB\xBF", "\xE2\x80\x8E", "\xE2\x80\x8F", "\u{FEFF}"], '', $valor);
    return trim($valor, " \t\n\r\0\x0B\"");
}

function normalizarHeaderMicrosoftCsv($valor) {
    $valor = limpiarTextoMicrosoftCsv($valor);
    $valor = mb_strtolower($valor, 'UTF-8');
    $valor = str_replace(
        ['á','é','í','ó','ú','ü','ñ'],
        ['a','e','i','o','u','u','n'],
        $valor
    );
    $valor = preg_replace('/\s+/', ' ', $valor);
    return trim($valor);
}

function numeroMicrosoftCsv($valor) {
    $valor = limpiarTextoMicrosoftCsv($valor);
    if (preg_match('/\d+/', $valor, $m)) return (int)$m[0];
    return 0;
}

function fechaMicrosoftCsv($valor) {
    $valor = limpiarTextoMicrosoftCsv($valor);
    if ($valor === '' || mb_strtolower($valor, 'UTF-8') === 'no disponible') return null;
    foreach (['j/n/Y', 'd/m/Y', 'j/m/Y', 'd/n/Y'] as $formato) {
        $dt = DateTime::createFromFormat($formato, $valor);
        if ($dt instanceof DateTime) return $dt->format('Y-m-d');
    }
    $ts = strtotime(str_replace('/', '-', $valor));
    return $ts ? date('Y-m-d', $ts) : null;
}

function periodicidadMicrosoftCsv($valor) {
    $valor = mb_strtolower(limpiarTextoMicrosoftCsv($valor), 'UTF-8');
    if (strpos($valor, 'mensual') !== false) return 'Mensual';
    if (strpos($valor, 'anual') !== false || strpos($valor, 'año') !== false) return 'Anual';
    return 'Sin definir';
}

function hashFilaMicrosoftCsv($fila) {
    $partes = [
        limpiarTextoMicrosoftCsv($fila[normalizarHeaderMicrosoftCsv('Nombre del producto (incluye nombres personalizados)')] ?? ''),
        limpiarTextoMicrosoftCsv($fila[normalizarHeaderMicrosoftCsv('Fecha de compra')] ?? ''),
        limpiarTextoMicrosoftCsv($fila[normalizarHeaderMicrosoftCsv('Fecha de renovación o expiración')] ?? ''),
        limpiarTextoMicrosoftCsv($fila[normalizarHeaderMicrosoftCsv('Cantidad comprada')] ?? ''),
        limpiarTextoMicrosoftCsv($fila[normalizarHeaderMicrosoftCsv('Perfil de facturación')] ?? ''),
    ];
    return hash('sha256', implode('|', $partes));
}

function fechaContratoCsvGenerico($valor) {
    $valor = limpiarTextoMicrosoftCsv($valor);
    if ($valor === '' || strtoupper($valor) === 'NULL' || strtoupper($valor) === 'N/A' || $valor === '0000-00-00') return null;

    foreach (['Y-m-d', 'd-m-Y', 'd/m/Y', 'j-n-Y', 'j/n/Y', 'Y/m/d'] as $formato) {
        $dt = DateTime::createFromFormat($formato, $valor);
        if ($dt instanceof DateTime) {
            $errores = DateTime::getLastErrors();
            if ($errores === false || (($errores['warning_count'] ?? 0) === 0 && ($errores['error_count'] ?? 0) === 0)) {
                return $dt->format('Y-m-d');
            }
        }
    }

    $ts = strtotime(str_replace('/', '-', $valor));
    return $ts ? date('Y-m-d', $ts) : null;
}

function intContratoCsvGenerico($valor) {
    $valor = limpiarTextoMicrosoftCsv($valor);
    if ($valor === '' || strtoupper($valor) === 'NULL' || strtoupper($valor) === 'N/A') return null;
    if (preg_match('/-?\d+/', $valor, $m)) return (int)$m[0];
    return null;
}

function montoContratoCsvGenerico($valor) {
    $valor = limpiarTextoMicrosoftCsv($valor);
    if ($valor === '' || strtoupper($valor) === 'NULL' || strtoupper($valor) === 'N/A') return 0;
    $valor = str_replace(['$', ' ', '.'], '', $valor);
    $valor = str_replace(',', '.', $valor);
    return is_numeric($valor) ? (float)$valor : 0;
}

function valorContratoCsvGenerico($fila, $campo, $default = '') {
    $key = normalizarHeaderMicrosoftCsv($campo);
    return limpiarTextoMicrosoftCsv($fila[$key] ?? $default);
}

function hashFilaContratoGenerico($fila) {
    $hashCsv = valorContratoCsvGenerico($fila, 'hash_importacion');
    if ($hashCsv !== '') return $hashCsv;

    $partes = [
        valorContratoCsvGenerico($fila, 'nombre'),
        valorContratoCsvGenerico($fila, 'categoria'),
        valorContratoCsvGenerico($fila, 'proveedor'),
        valorContratoCsvGenerico($fila, 'fecha_inicio'),
        valorContratoCsvGenerico($fila, 'fecha_termino'),
        valorContratoCsvGenerico($fila, 'tipo_item'),
        valorContratoCsvGenerico($fila, 'plan_servicio')
    ];
    return hash('sha256', implode('|', $partes));
}


function nombreArchivoSeguroContrato($nombre) {
    $nombre = trim((string)($nombre ?? 'documento'));
    $nombre = preg_replace('/\.[^.]+$/', '', $nombre);
    $nombre = str_replace(
        ['á','é','í','ó','ú','Á','É','Í','Ó','Ú','ñ','Ñ','ü','Ü'],
        ['a','e','i','o','u','A','E','I','O','U','n','N','u','U'],
        $nombre
    );
    $nombre = preg_replace('/[^A-Za-z0-9_\-]+/', '_', $nombre);
    $nombre = trim($nombre, '_-');
    return $nombre !== '' ? $nombre : 'documento';
}

function fechaContratoDesdePdfStarlink($fecha) {
    $fecha = trim((string)($fecha ?? ''));
    if ($fecha === '') return null;

    foreach (['Y-m-d', 'd-m-Y', 'd/m/Y', 'j-n-Y', 'j/n/Y'] as $formato) {
        $dt = DateTime::createFromFormat($formato, $fecha);
        if ($dt instanceof DateTime) {
            $errores = DateTime::getLastErrors();
            if ($errores === false || (($errores['warning_count'] ?? 0) === 0 && ($errores['error_count'] ?? 0) === 0)) {
                return $dt->format('Y-m-d');
            }
        }
    }

    $ts = strtotime(str_replace('/', '-', $fecha));
    return $ts ? date('Y-m-d', $ts) : null;
}

function montoContratoDesdePdfStarlink($valor) {
    $valor = trim((string)($valor ?? ''));
    if ($valor === '') return 0;
    $valor = str_replace(['$', ' ', '.'], '', $valor);
    $valor = str_replace(',', '.', $valor);
    return is_numeric($valor) ? (float)$valor : 0;
}

function mesNombreContrato($mes) {
    $map = [
        '01' => 'Enero', '02' => 'Febrero', '03' => 'Marzo', '04' => 'Abril',
        '05' => 'Mayo', '06' => 'Junio', '07' => 'Julio', '08' => 'Agosto',
        '09' => 'Septiembre', '10' => 'Octubre', '11' => 'Noviembre', '12' => 'Diciembre'
    ];
    $m = str_pad((string)intval($mes), 2, '0', STR_PAD_LEFT);
    return $map[$m] ?? $m;
}

function extraerTextoPdfContrato($archivoPdf) {
    $archivoPdf = (string)$archivoPdf;
    if ($archivoPdf === '' || !is_file($archivoPdf)) return '';

    $autoload = __DIR__ . '/vendor/autoload.php';
    if (is_file($autoload)) {
        try {
            require_once $autoload;
            if (class_exists('\\Smalot\\PdfParser\\Parser')) {
                $parser = new \Smalot\PdfParser\Parser();
                $pdf = $parser->parseFile($archivoPdf);
                $texto = (string)$pdf->getText();
                if (trim($texto) !== '') return $texto;
            }
        } catch (Throwable $e) {
            // Continúa al fallback por consola.
        }
    }

    if (function_exists('shell_exec')) {
        $cmd = 'pdftotext -layout ' . escapeshellarg($archivoPdf) . ' - 2>&1';
        $salida = shell_exec($cmd);
        if (is_string($salida) && trim($salida) !== '' && stripos($salida, 'not recognized') === false && stripos($salida, 'not found') === false) {
            return $salida;
        }
    }

    return '';
}

function parsearFacturaStarlinkContrato($texto, $nombreArchivo = '') {
    $textoOriginal = (string)$texto;
    $texto = preg_replace('/[ \t]+/', ' ', $textoOriginal);
    $texto = str_replace("\r", "\n", $texto);

    $numeroFactura = '';
    if (preg_match('/FACTURA\s+ELECTR[ÓO]NICA\s+N[°º]?\s*([0-9]+)/iu', $texto, $m)) {
        $numeroFactura = trim($m[1]);
    } elseif (preg_match('/\bN[°º]\s*([0-9]{5,})\b/u', $texto, $m)) {
        $numeroFactura = trim($m[1]);
    } elseif (preg_match('/FC\s*([0-9]{5,})/iu', $nombreArchivo, $m)) {
        $numeroFactura = trim($m[1]);
    }

    $fechaEmision = null;
    if (preg_match('/Fecha\s+de\s+emisi[oó]n:\s*([0-9]{4}-[0-9]{2}-[0-9]{2}|[0-9]{1,2}[\/-][0-9]{1,2}[\/-][0-9]{4})/iu', $texto, $m)) {
        $fechaEmision = fechaContratoDesdePdfStarlink($m[1]);
    }

    $fechaVencimiento = null;
    if (preg_match('/Fecha\s+de\s+vencimiento:\s*([0-9]{4}-[0-9]{2}-[0-9]{2}|[0-9]{1,2}[\/-][0-9]{1,2}[\/-][0-9]{4})/iu', $texto, $m)) {
        $fechaVencimiento = fechaContratoDesdePdfStarlink($m[1]);
    }

    $fechaCorte = null;
    if (preg_match('/Fecha\s+de\s+Corte:\s*([0-9]{4}-[0-9]{2}-[0-9]{2}|[0-9]{1,2}[\/-][0-9]{1,2}[\/-][0-9]{4})/iu', $texto, $m)) {
        $fechaCorte = fechaContratoDesdePdfStarlink($m[1]);
    }

    $total = 0;
    if (preg_match_all('/\bTOTAL\b\s*\$?\s*([0-9\.\,]+)/iu', $texto, $matches) && !empty($matches[1])) {
        $total = montoContratoDesdePdfStarlink(end($matches[1]));
    }

    $items = [];
    foreach (preg_split('/\n+/', $textoOriginal) as $linea) {
        $linea = trim(preg_replace('/\s+/', ' ', (string)$linea));
        if ($linea === '') continue;
        if (preg_match('/^(.+?)\s+([0-9]+)\s+\$\s*([0-9\.\,]+)\s+\$\s*([0-9\.\,]+)\s+\$\s*([0-9\.\,]+)$/u', $linea, $m)) {
            $items[] = trim($m[1]) . ' x' . (int)$m[2] . ' ($' . trim($m[5]) . ')';
        }
    }

    $mesTexto = $fechaEmision ? mesNombreContrato(date('m', strtotime($fechaEmision))) . ' ' . date('Y', strtotime($fechaEmision)) : date('m-Y');
    $nombreBase = $numeroFactura !== '' ? 'Starlink - Factura N° ' . $numeroFactura . ' - ' . $mesTexto : 'Starlink - Factura por validar - ' . pathinfo((string)$nombreArchivo, PATHINFO_FILENAME);

    $observaciones = [
        'Importado automáticamente desde PDF Starlink.',
        'Ubicación/antena pendiente de validar por la persona con acceso al portal Starlink.'
    ];
    if ($fechaCorte) $observaciones[] = 'Fecha de corte: ' . fechaCL($fechaCorte) . '.';
    if ($items) $observaciones[] = 'Detalle detectado: ' . implode(' | ', array_slice($items, 0, 8)) . (count($items) > 8 ? ' | ...' : '');

    return [
        'numero_factura' => $numeroFactura,
        'fecha_emision' => $fechaEmision,
        'fecha_vencimiento' => $fechaVencimiento,
        'fecha_corte' => $fechaCorte,
        'total' => $total,
        'nombre' => $nombreBase,
        'observaciones' => implode("\n", $observaciones),
        'items' => $items
    ];
}

function agruparLicenciasMicrosoft($items) {
    $grupos = [];
    foreach ($items as $c) {
        $nombre = trim((string)($c['tipo_item'] ?? ''));
        if ($nombre === '') $nombre = trim((string)($c['nombre'] ?? 'Sin licencia'));
        if ($nombre === '') $nombre = 'Sin licencia';

        $key = mb_strtolower($nombre, 'UTF-8');
        if (!isset($grupos[$key])) {
            $grupos[$key] = [
                'nombre' => $nombre,
                'proveedores' => [],
                'total' => 0,
                'en_uso' => null,
                'disponible' => null,
                'fechas' => [],
                'fecha_min' => null,
                'cantidad_registros' => 0,
                'primer_registro' => $c,
            ];
        }

        $grupos[$key]['cantidad_registros']++;
        if (isset($c['proveedor']) && trim((string)$c['proveedor']) !== '') {
            $grupos[$key]['proveedores'][trim((string)$c['proveedor'])] = true;
        }
        if (isset($c['cantidad_total']) && is_numeric($c['cantidad_total'])) {
            $grupos[$key]['total'] += (int)$c['cantidad_total'];
        }
        if (isset($c['cantidad_en_uso']) && is_numeric($c['cantidad_en_uso'])) {
            $uso = (int)$c['cantidad_en_uso'];
            $grupos[$key]['en_uso'] = $grupos[$key]['en_uso'] === null ? $uso : max($grupos[$key]['en_uso'], $uso);
        }
        if (isset($c['cantidad_disponible']) && is_numeric($c['cantidad_disponible'])) {
            $disp = (int)$c['cantidad_disponible'];
            $grupos[$key]['disponible'] = $grupos[$key]['disponible'] === null ? $disp : max($grupos[$key]['disponible'], $disp);
        }
        if (fechaValidaContrato($c['fecha_termino'] ?? '')) {
            $fecha = $c['fecha_termino'];
            $grupos[$key]['fechas'][$fecha] = true;
            if ($grupos[$key]['fecha_min'] === null || strtotime($fecha) < strtotime($grupos[$key]['fecha_min'])) {
                $grupos[$key]['fecha_min'] = $fecha;
            }
        }
    }

    foreach ($grupos as &$g) {
        $proveedores = array_keys($g['proveedores']);
        $fechas = array_keys($g['fechas']);
        sort($fechas);
        $g['proveedor_txt'] = $proveedores ? implode(' / ', array_slice($proveedores, 0, 2)) : 'Sin proveedor';
        if (count($proveedores) > 2) $g['proveedor_txt'] .= ' +' . (count($proveedores) - 2);
        $g['fechas_txt'] = $fechas ? implode(', ', array_map('fechaCL', $fechas)) : 'Sin fecha';
    }
    unset($g);

    uasort($grupos, function($a, $b) {
        return strcmp($a['nombre'], $b['nombre']);
    });

    return array_values($grupos);
}

$alerta = '';
$alerta_tipo = 'ok';
$puedeEditarContratos = function_exists('esAdmin') ? esAdmin() : false;

try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS contratos_ti (
        id INT AUTO_INCREMENT PRIMARY KEY,
        nombre VARCHAR(200) NOT NULL,
        categoria VARCHAR(100) DEFAULT NULL,
        proveedor VARCHAR(160) DEFAULT NULL,
        sucursal VARCHAR(160) DEFAULT NULL,
        fecha_inicio DATE DEFAULT NULL,
        fecha_termino DATE DEFAULT NULL,
        monto DECIMAL(14,2) DEFAULT 0,
        periodicidad VARCHAR(50) DEFAULT NULL,
        cantidad VARCHAR(80) DEFAULT NULL,
        tipo_item VARCHAR(120) DEFAULT NULL,
        plan_servicio VARCHAR(160) DEFAULT NULL,
        cantidad_total INT DEFAULT NULL,
        cantidad_en_uso INT DEFAULT NULL,
        cantidad_disponible INT DEFAULT NULL,
        responsable VARCHAR(160) DEFAULT NULL,
        contacto_nombre VARCHAR(160) DEFAULT NULL,
        contacto_correo VARCHAR(180) DEFAULT NULL,
        contacto_telefono VARCHAR(80) DEFAULT NULL,
        portal_url VARCHAR(255) DEFAULT NULL,
        usuario_referencia VARCHAR(160) DEFAULT NULL,
        ubicacion_archivo VARCHAR(255) DEFAULT NULL,
        observaciones TEXT DEFAULT NULL,
        credencial_usuario VARCHAR(180) DEFAULT NULL,
        credencial_clave_enc TEXT DEFAULT NULL,
        credencial_referencia VARCHAR(255) DEFAULT NULL,
        fuente_importacion VARCHAR(80) DEFAULT NULL,
        hash_importacion VARCHAR(64) DEFAULT NULL,
        orden_importacion INT DEFAULT NULL,
        estado VARCHAR(60) DEFAULT 'Activo',
        creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        actualizado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_categoria (categoria),
        INDEX idx_proveedor (proveedor),
        INDEX idx_sucursal (sucursal),
        INDEX idx_fecha_termino (fecha_termino)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

    try { $pdo->exec("ALTER TABLE contratos_ti ADD COLUMN tipo_item VARCHAR(120) DEFAULT NULL AFTER cantidad"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE contratos_ti ADD COLUMN plan_servicio VARCHAR(160) DEFAULT NULL AFTER tipo_item"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE contratos_ti ADD COLUMN cantidad_total INT DEFAULT NULL AFTER plan_servicio"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE contratos_ti ADD COLUMN cantidad_en_uso INT DEFAULT NULL AFTER cantidad_total"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE contratos_ti ADD COLUMN cantidad_disponible INT DEFAULT NULL AFTER cantidad_en_uso"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE contratos_ti ADD COLUMN credencial_usuario VARCHAR(180) DEFAULT NULL AFTER observaciones"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE contratos_ti ADD COLUMN credencial_clave_enc TEXT DEFAULT NULL AFTER credencial_usuario"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE contratos_ti ADD COLUMN credencial_referencia VARCHAR(255) DEFAULT NULL AFTER credencial_clave_enc"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE contratos_ti ADD COLUMN fuente_importacion VARCHAR(80) DEFAULT NULL AFTER credencial_referencia"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE contratos_ti ADD COLUMN hash_importacion VARCHAR(64) DEFAULT NULL AFTER fuente_importacion"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE contratos_ti ADD COLUMN orden_importacion INT DEFAULT NULL AFTER hash_importacion"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE contratos_ti ADD UNIQUE KEY uk_hash_importacion (hash_importacion)"); } catch (Throwable $e) {}


    $pdo->exec("CREATE TABLE IF NOT EXISTS contratos_documentos (
        id INT AUTO_INCREMENT PRIMARY KEY,
        contrato_id INT NOT NULL,
        nombre_documento VARCHAR(255) NOT NULL,
        tipo_documento VARCHAR(100) DEFAULT NULL,
        archivo_pdf VARCHAR(255) NOT NULL,
        observacion TEXT DEFAULT NULL,
        creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_contrato_id (contrato_id),
        INDEX idx_tipo_documento (tipo_documento)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
} catch (Throwable $e) {
    $alerta = 'Error al preparar tabla contratos_ti: ' . $e->getMessage();
    $alerta_tipo = 'bad';
}

if (($_GET['accion'] ?? '') === 'ver_clave_credencial') {
    header('Content-Type: application/json; charset=utf-8');

    if (!$puedeEditarContratos) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Sin permisos.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $idCredencial = (int)($_GET['id'] ?? 0);
    if ($idCredencial <= 0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'ID inválido.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    try {
        $stmtClave = $pdo->prepare("SELECT credencial_clave_enc FROM contratos_ti WHERE id = ? LIMIT 1");
        $stmtClave->execute([$idCredencial]);
        $claveEnc = (string)($stmtClave->fetchColumn() ?: '');
        $clavePlano = descifrarCredencialContrato($claveEnc);

        if ($clavePlano === '') {
            echo json_encode(['ok' => false, 'error' => 'No hay contraseña guardada o no se pudo leer.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        echo json_encode(['ok' => true, 'clave' => $clavePlano], JSON_UNESCAPED_UNICODE);
        exit;
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'Error al leer la contraseña.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

$categorias = [
    'Microsoft 365 / Licencias',
    'Contratos de impresoras',
    'Contrato Dimacofi',
    'Firewall',
    'Internet / Compañías',
    'Enlaces',
    'SAP',
    'AnyDesk',
    'FX / Contratos',
    'Proveedor TI',
    'Otro'
];

$tiposItemContrato = [
    'Licencia con Teams',
    'Licencia sin Teams',
    'Licencia básica',
    'Licencia correo',
    'Firewall',
    'Starlink',
    'Internet principal',
    'Internet respaldo',
    'Enlace dedicado',
    'Contrato general',
    'Contrato de impresoras',
    'Contrato Dimacofi N° 80675',
    'Otro'
];

$periodicidades = ['Mensual', 'Anual', '24 meses', '36 meses', 'Sin definir'];
$estadosManual = ['Activo', 'Finalizado'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$puedeEditarContratos) {
        if (function_exists('bloquearSiNoAdmin')) {
            bloquearSiNoAdmin();
        }
        http_response_code(403);
        die('No tienes permisos para realizar esta acción.');
    }

    $accion = $_POST['accion'] ?? '';

    if ($accion === 'validar_ubicacion_starlink_ajax') {
        header('Content-Type: application/json; charset=utf-8');

        try {
            $contratoId = (int)($_POST['contrato_id'] ?? 0);
            $ubicacion = valorPostContrato('ubicacion_starlink');

            if ($contratoId <= 0) {
                throw new RuntimeException('ID de contrato inválido.');
            }
            if ($ubicacion === '') {
                throw new RuntimeException('Debes ingresar una ubicación o punto Starlink.');
            }

            $stmtContratoStarlink = $pdo->prepare("SELECT id, nombre, proveedor, observaciones FROM contratos_ti WHERE id = ? LIMIT 1");
            $stmtContratoStarlink->execute([$contratoId]);
            $contratoStarlink = $stmtContratoStarlink->fetch(PDO::FETCH_ASSOC);

            if (!$contratoStarlink) {
                throw new RuntimeException('No se encontró el registro Starlink.');
            }

            $textoStarlink = mb_strtolower(
                trim((string)($contratoStarlink['proveedor'] ?? '') . ' ' . (string)($contratoStarlink['nombre'] ?? '')),
                'UTF-8'
            );

            if (strpos($textoStarlink, 'starlink') === false) {
                throw new RuntimeException('Este registro no corresponde a Starlink.');
            }

            $observacionesActuales = trim((string)($contratoStarlink['observaciones'] ?? ''));
            $notaValidacion = 'Ubicación Starlink validada: ' . $ubicacion . ' (' . date('d-m-Y H:i') . ').';
            $observacionesNuevas = trim($observacionesActuales . "\n" . $notaValidacion);

            $stmtUpdateUbicacion = $pdo->prepare("UPDATE contratos_ti SET sucursal = ?, observaciones = ? WHERE id = ?");
            $stmtUpdateUbicacion->execute([$ubicacion, $observacionesNuevas, $contratoId]);

            echo json_encode(['ok' => true, 'ubicacion' => $ubicacion], JSON_UNESCAPED_UNICODE);
        } catch (Throwable $e) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
        exit;
    }

    if ($accion === 'importar_microsoft_csv') {
        if (empty($_FILES['csv_microsoft']['tmp_name'] ?? '') || !is_uploaded_file($_FILES['csv_microsoft']['tmp_name'])) {
            $alerta = 'Debes seleccionar el CSV exportado desde Microsoft 365.';
            $alerta_tipo = 'bad';
        } else {
            try {
                $tmpCsv = $_FILES['csv_microsoft']['tmp_name'];
                $contenidoCsv = file_get_contents($tmpCsv);
                if ($contenidoCsv === false) {
                    throw new RuntimeException('No se pudo leer el archivo CSV.');
                }
                $contenidoCsv = preg_replace('/^\xEF\xBB\xBF/', '', $contenidoCsv);
                $fh = fopen('php://temp', 'r+');
                if (!$fh) {
                    throw new RuntimeException('No se pudo abrir el archivo CSV.');
                }
                fwrite($fh, $contenidoCsv);
                rewind($fh);

                $primeraLinea = fgets($fh);
                $delimitador = substr_count((string)$primeraLinea, ';') > substr_count((string)$primeraLinea, ',') ? ';' : ',';
                rewind($fh);

                $headers = fgetcsv($fh, 0, $delimitador);
                if (!$headers) {
                    throw new RuntimeException('El CSV está vacío o no tiene encabezados.');
                }

                $headers = array_map(function($h) {
                    return limpiarTextoMicrosoftCsv($h);
                }, $headers);

                $requeridas = [
                    'Nombre del producto (incluye nombres personalizados)',
                    'Licencias asignadas',
                    'Licencias disponibles',
                    'Perfil de facturación',
                    'Fecha de compra',
                    'Cantidad comprada',
                    'Frecuencia de facturación',
                    'Fecha de renovación o expiración',
                    'Estado de la suscripción'
                ];

                $headersNormalizados = array_map('normalizarHeaderMicrosoftCsv', $headers);
                $mapHeaders = [];
                foreach ($headersNormalizados as $idx => $headerNorm) {
                    $mapHeaders[$headerNorm] = $headers[$idx];
                }

                foreach ($requeridas as $col) {
                    if (!isset($mapHeaders[normalizarHeaderMicrosoftCsv($col)])) {
                        throw new RuntimeException('El CSV no trae la columna requerida: ' . $col);
                    }
                }

                $stmtFind = $pdo->prepare("SELECT id FROM contratos_ti WHERE hash_importacion = ? LIMIT 1");
                $stmtInsert = $pdo->prepare("INSERT INTO contratos_ti
                    (nombre, categoria, proveedor, sucursal, fecha_inicio, fecha_termino, monto, periodicidad, cantidad, tipo_item, plan_servicio, cantidad_total, cantidad_en_uso, cantidad_disponible, responsable, contacto_nombre, contacto_correo, contacto_telefono, portal_url, usuario_referencia, ubicacion_archivo, observaciones, credencial_usuario, credencial_clave_enc, credencial_referencia, fuente_importacion, hash_importacion, orden_importacion, estado)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
                $stmtUpdate = $pdo->prepare("UPDATE contratos_ti SET
                    nombre=?, categoria=?, proveedor=?, sucursal=?, fecha_inicio=?, fecha_termino=?, monto=?, periodicidad=?, cantidad=?, tipo_item=?, plan_servicio=?, cantidad_total=?, cantidad_en_uso=?, cantidad_disponible=?, responsable=?, contacto_nombre=?, contacto_correo=?, contacto_telefono=?, portal_url=?, usuario_referencia=?, ubicacion_archivo=?, observaciones=?, credencial_usuario=?, credencial_referencia=?, fuente_importacion=?, orden_importacion=?, estado=?
                    WHERE id=?");

                $insertados = 0;
                $actualizados = 0;
                $omitidos = 0;
                $ordenImportacion = 0;

                /*
                   Microsoft repite "Licencias asignadas" como TOTAL del producto cuando
                   el mismo producto tiene varias suscripciones/renovaciones.
                   Ejemplo real:
                   - Business Standard fila 1: compradas 10, asignadas "254, de 3 suscripciones..."
                   - Business Standard fila 2: compradas 90, asignadas "254, de 3 suscripciones..."
                   - Business Standard fila 3: compradas 154, asignadas "254, de 3 suscripciones..."

                   Si guardamos 254 en cada fila, queda ilógico: 10 compradas / 254 en uso.
                   Por eso primero leemos todas las filas y luego repartimos el uso total del
                   producto por cada compra, respetando el orden del CSV.
                */
                $filasImportacion = [];
                $usoTotalPorProducto = [];

                while (($data = fgetcsv($fh, 0, $delimitador)) !== false) {
                    if (count(array_filter($data, fn($v) => trim((string)$v) !== '')) === 0) {
                        continue;
                    }
                    $ordenImportacion++;

                    $fila = [];
                    foreach ($headers as $idx => $header) {
                        $fila[normalizarHeaderMicrosoftCsv($header)] = limpiarTextoMicrosoftCsv($data[$idx] ?? '');
                    }

                    $producto = $fila[normalizarHeaderMicrosoftCsv('Nombre del producto (incluye nombres personalizados)')] ?? '';
                    if ($producto === '') {
                        $omitidos++;
                        continue;
                    }

                    $productoKey = normalizarHeaderMicrosoftCsv($producto);
                    $compradasCsv = numeroMicrosoftCsv($fila[normalizarHeaderMicrosoftCsv('Cantidad comprada')] ?? '');
                    $asignadasTotalProductoCsv = numeroMicrosoftCsv($fila[normalizarHeaderMicrosoftCsv('Licencias asignadas')] ?? '');

                    if (!isset($usoTotalPorProducto[$productoKey])) {
                        $usoTotalPorProducto[$productoKey] = $asignadasTotalProductoCsv;
                    } else {
                        $usoTotalPorProducto[$productoKey] = max($usoTotalPorProducto[$productoKey], $asignadasTotalProductoCsv);
                    }

                    $filasImportacion[] = [
                        'orden' => $ordenImportacion,
                        'fila' => $fila,
                        'producto' => $producto,
                        'producto_key' => $productoKey,
                        'compradas' => $compradasCsv,
                        'asignadas_total_producto' => $asignadasTotalProductoCsv,
                        'asignadas_raw' => $fila[normalizarHeaderMicrosoftCsv('Licencias asignadas')] ?? '',
                        'disponibles_raw' => $fila[normalizarHeaderMicrosoftCsv('Licencias disponibles')] ?? ''
                    ];
                }
                fclose($fh);

                $usoPendientePorProducto = $usoTotalPorProducto;

                foreach ($filasImportacion as $itemImportacion) {
                    $ordenImportacion = (int)$itemImportacion['orden'];
                    $fila = $itemImportacion['fila'];
                    $producto = $itemImportacion['producto'];
                    $productoKey = $itemImportacion['producto_key'];

                    $hash = hashFilaMicrosoftCsv($fila);
                    $proveedor = ($fila[normalizarHeaderMicrosoftCsv('Perfil de facturación')] ?? '') ?: ($fila[normalizarHeaderMicrosoftCsv('Cuenta de facturación')] ?? 'Microsoft');
                    $fechaCompra = fechaMicrosoftCsv($fila[normalizarHeaderMicrosoftCsv('Fecha de compra')] ?? '');
                    $fechaRenovacion = fechaMicrosoftCsv($fila[normalizarHeaderMicrosoftCsv('Fecha de renovación o expiración')] ?? '');
                    $compradas = (int)$itemImportacion['compradas'];

                    $usoPendiente = (int)($usoPendientePorProducto[$productoKey] ?? 0);
                    $asignadas = min($compradas, max(0, $usoPendiente));
                    $usoPendientePorProducto[$productoKey] = max(0, $usoPendiente - $asignadas);

                    $disponibles = max(0, $compradas - $asignadas);

                    $periodicidadCsv = periodicidadMicrosoftCsv($fila[normalizarHeaderMicrosoftCsv('Frecuencia de facturación')] ?? '');
                    $estadoCsv = mb_strtolower($fila[normalizarHeaderMicrosoftCsv('Estado de la suscripción')] ?? '', 'UTF-8') === 'activo' ? 'Activo' : 'Finalizado';
                    $cantidadTxt = $compradas . ' licencias compradas';
                    $planServicio = trim(($fila[normalizarHeaderMicrosoftCsv('Canal de compra')] ?? '') . ' · ' . ($fila[normalizarHeaderMicrosoftCsv('Tipo de producto')] ?? ''), " ·");
                    if ($planServicio === '') $planServicio = 'Microsoft 365';

                    $observaciones = "Importado desde CSV Microsoft 365.\n"
                        . "Cuenta de facturación: " . ($fila[normalizarHeaderMicrosoftCsv('Cuenta de facturación')] ?? 'N/A') . "\n"
                        . "Perfil de facturación: " . ($fila[normalizarHeaderMicrosoftCsv('Perfil de facturación')] ?? 'N/A') . "\n"
                        . "Modelo de precios: " . ($fila[normalizarHeaderMicrosoftCsv('Modelo de precios')] ?? 'N/A') . "\n"
                        . "Canal de compra: " . ($fila[normalizarHeaderMicrosoftCsv('Canal de compra')] ?? 'N/A') . "\n"
                        . "Siguiente factura: " . ($fila[normalizarHeaderMicrosoftCsv('Siguiente número de factura')] ?? 'N/A') . "\n"
                        . "Estado suscripción: " . ($fila[normalizarHeaderMicrosoftCsv('Estado de la suscripción')] ?? 'N/A') . "\n"
                        . "Licencias asignadas según CSV/Tenant: " . ($itemImportacion['asignadas_raw'] ?: 'N/A') . "\n"
                        . "Licencias disponibles según CSV/Tenant: " . ($itemImportacion['disponibles_raw'] ?: 'N/A') . "\n"
                        . "Uso distribuido por compra para control interno: " . $asignadas . " en uso / " . $disponibles . " disponibles.";

                    $stmtFind->execute([$hash]);
                    $idExistente = (int)($stmtFind->fetchColumn() ?: 0);

                    if ($idExistente > 0) {
                        $stmtUpdate->execute([
                            $producto, 'Microsoft 365 / Licencias', $proveedor, 'Todas', $fechaCompra, $fechaRenovacion, 0, $periodicidadCsv, $cantidadTxt, $producto, $planServicio, $compradas, $asignadas, $disponibles, 'Soporte TI',
                            '', '', '', '', 'Microsoft Admin Center', '', $observaciones, '', '', 'microsoft_365_csv', $ordenImportacion, $estadoCsv, $idExistente
                        ]);
                        $actualizados++;
                    } else {
                        $stmtInsert->execute([
                            $producto, 'Microsoft 365 / Licencias', $proveedor, 'Todas', $fechaCompra, $fechaRenovacion, 0, $periodicidadCsv, $cantidadTxt, $producto, $planServicio, $compradas, $asignadas, $disponibles, 'Soporte TI',
                            '', '', '', '', 'Microsoft Admin Center', '', $observaciones, '', '', '', 'microsoft_365_csv', $hash, $ordenImportacion, $estadoCsv
                        ]);
                        $insertados++;
                    }
                }

                $alerta = 'CSV Microsoft importado. Nuevos: ' . $insertados . ' · Actualizados: ' . $actualizados . ' · Omitidos: ' . $omitidos . '.';
            } catch (Throwable $e) {
                $alerta = 'Error al importar CSV Microsoft: ' . $e->getMessage();
                $alerta_tipo = 'bad';
            }
        }
    }


    if ($accion === 'importar_contratos_csv') {
        if (empty($_FILES['csv_contratos']['tmp_name'] ?? '') || !is_uploaded_file($_FILES['csv_contratos']['tmp_name'])) {
            $alerta = 'Debes seleccionar el CSV de contratos.';
            $alerta_tipo = 'bad';
        } else {
            try {
                $tmpCsv = $_FILES['csv_contratos']['tmp_name'];
                $contenidoCsv = file_get_contents($tmpCsv);
                if ($contenidoCsv === false) {
                    throw new RuntimeException('No se pudo leer el archivo CSV.');
                }

                $contenidoCsv = preg_replace('/^\xEF\xBB\xBF/', '', $contenidoCsv);
                $fh = fopen('php://temp', 'r+');
                if (!$fh) {
                    throw new RuntimeException('No se pudo abrir el archivo CSV.');
                }

                fwrite($fh, $contenidoCsv);
                rewind($fh);

                $primeraLinea = fgets($fh);
                $delimitador = substr_count((string)$primeraLinea, ';') > substr_count((string)$primeraLinea, ',') ? ';' : ',';
                rewind($fh);

                $headers = fgetcsv($fh, 0, $delimitador);
                if (!$headers) {
                    throw new RuntimeException('El CSV está vacío o no tiene encabezados.');
                }

                $headers = array_map(function($h) {
                    return limpiarTextoMicrosoftCsv($h);
                }, $headers);

                $headersNormalizados = array_map('normalizarHeaderMicrosoftCsv', $headers);
                $tieneNombre = in_array(normalizarHeaderMicrosoftCsv('nombre'), $headersNormalizados, true);
                $tieneCategoria = in_array(normalizarHeaderMicrosoftCsv('categoria'), $headersNormalizados, true);
                $tieneProveedor = in_array(normalizarHeaderMicrosoftCsv('proveedor'), $headersNormalizados, true);
                $tieneFechaTermino = in_array(normalizarHeaderMicrosoftCsv('fecha_termino'), $headersNormalizados, true);

                if (!$tieneNombre || !$tieneCategoria || !$tieneProveedor || !$tieneFechaTermino) {
                    throw new RuntimeException('El CSV debe traer como mínimo las columnas: nombre, categoria, proveedor y fecha_termino.');
                }

                $stmtFind = $pdo->prepare("SELECT id FROM contratos_ti WHERE hash_importacion = ? LIMIT 1");
                $stmtInsert = $pdo->prepare("INSERT INTO contratos_ti
                    (nombre, categoria, proveedor, sucursal, fecha_inicio, fecha_termino, monto, periodicidad, cantidad, tipo_item, plan_servicio, cantidad_total, cantidad_en_uso, cantidad_disponible, responsable, contacto_nombre, contacto_correo, contacto_telefono, portal_url, usuario_referencia, ubicacion_archivo, observaciones, credencial_usuario, credencial_clave_enc, credencial_referencia, fuente_importacion, hash_importacion, orden_importacion, estado)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
                $stmtUpdate = $pdo->prepare("UPDATE contratos_ti SET
                    nombre=?, categoria=?, proveedor=?, sucursal=?, fecha_inicio=?, fecha_termino=?, monto=?, periodicidad=?, cantidad=?, tipo_item=?, plan_servicio=?, cantidad_total=?, cantidad_en_uso=?, cantidad_disponible=?, responsable=?,
                    contacto_nombre=?, contacto_correo=?, contacto_telefono=?, portal_url=?, usuario_referencia=?, ubicacion_archivo=?, observaciones=?, credencial_usuario=?, credencial_referencia=?, fuente_importacion=?, orden_importacion=?, estado=?
                    WHERE id=?");

                $insertados = 0;
                $actualizados = 0;
                $omitidos = 0;
                $ordenImportacion = 0;

                while (($data = fgetcsv($fh, 0, $delimitador)) !== false) {
                    if (count(array_filter($data, fn($v) => trim((string)$v) !== '')) === 0) {
                        continue;
                    }

                    $ordenImportacion++;

                    $fila = [];
                    foreach ($headers as $idx => $header) {
                        $fila[normalizarHeaderMicrosoftCsv($header)] = limpiarTextoMicrosoftCsv($data[$idx] ?? '');
                    }

                    $nombre = valorContratoCsvGenerico($fila, 'nombre');
                    $categoria = valorContratoCsvGenerico($fila, 'categoria') ?: 'Otro';
                    $proveedor = valorContratoCsvGenerico($fila, 'proveedor');
                    $sucursal = valorContratoCsvGenerico($fila, 'sucursal') ?: 'Todas';

                    if ($nombre === '' || $proveedor === '') {
                        $omitidos++;
                        continue;
                    }

                    $fechaInicio = fechaContratoCsvGenerico(valorContratoCsvGenerico($fila, 'fecha_inicio'));
                    $fechaTermino = fechaContratoCsvGenerico(valorContratoCsvGenerico($fila, 'fecha_termino'));
                    $monto = montoContratoCsvGenerico(valorContratoCsvGenerico($fila, 'monto'));
                    $periodicidad = valorContratoCsvGenerico($fila, 'periodicidad') ?: 'Sin definir';
                    $cantidad = valorContratoCsvGenerico($fila, 'cantidad');
                    $tipoItem = valorContratoCsvGenerico($fila, 'tipo_item');
                    $planServicio = valorContratoCsvGenerico($fila, 'plan_servicio');
                    $cantidadTotal = intContratoCsvGenerico(valorContratoCsvGenerico($fila, 'cantidad_total'));
                    $cantidadEnUso = intContratoCsvGenerico(valorContratoCsvGenerico($fila, 'cantidad_en_uso'));
                    $cantidadDisponible = intContratoCsvGenerico(valorContratoCsvGenerico($fila, 'cantidad_disponible'));
                    if ($cantidadDisponible === null && $cantidadTotal !== null && $cantidadEnUso !== null) {
                        $cantidadDisponible = max(0, $cantidadTotal - $cantidadEnUso);
                    }

                    $responsable = valorContratoCsvGenerico($fila, 'responsable') ?: 'Soporte TI';
                    $contactoNombre = valorContratoCsvGenerico($fila, 'contacto_nombre');
                    $contactoCorreo = valorContratoCsvGenerico($fila, 'contacto_correo');
                    $contactoTelefono = valorContratoCsvGenerico($fila, 'contacto_telefono');
                    $portalUrl = valorContratoCsvGenerico($fila, 'portal_url');
                    $usuarioReferencia = valorContratoCsvGenerico($fila, 'usuario_referencia');
                    $ubicacionArchivo = valorContratoCsvGenerico($fila, 'ubicacion_archivo');
                    $observaciones = valorContratoCsvGenerico($fila, 'observaciones');
                    $credencialUsuario = valorContratoCsvGenerico($fila, 'credencial_usuario');
                    $credencialClavePlano = valorContratoCsvGenerico($fila, 'credencial_clave');
                    $credencialClaveEncCsv = valorContratoCsvGenerico($fila, 'credencial_clave_enc');
                    $credencialClaveEnc = $credencialClavePlano !== '' ? cifrarCredencialContrato($credencialClavePlano) : $credencialClaveEncCsv;
                    $credencialReferencia = valorContratoCsvGenerico($fila, 'credencial_referencia');
                    $fuenteImportacion = valorContratoCsvGenerico($fila, 'fuente_importacion') ?: 'contratos_csv';
                    $hash = hashFilaContratoGenerico($fila);
                    $ordenCsv = intContratoCsvGenerico(valorContratoCsvGenerico($fila, 'orden_importacion'));
                    $orden = $ordenCsv !== null ? $ordenCsv : $ordenImportacion;
                    $estado = valorContratoCsvGenerico($fila, 'estado') ?: 'Activo';

                    $stmtFind->execute([$hash]);
                    $idExistente = (int)($stmtFind->fetchColumn() ?: 0);

                    if ($idExistente > 0) {
                        $stmtUpdate->execute([
                            $nombre, $categoria, $proveedor, $sucursal, $fechaInicio, $fechaTermino, $monto, $periodicidad, $cantidad, $tipoItem, $planServicio, $cantidadTotal, $cantidadEnUso, $cantidadDisponible, $responsable,
                            $contactoNombre, $contactoCorreo, $contactoTelefono, $portalUrl, $usuarioReferencia, $ubicacionArchivo, $observaciones, $credencialUsuario, $credencialReferencia, $fuenteImportacion, $orden, $estado, $idExistente
                        ]);

                        if ($credencialClaveEnc !== '') {
                            $pdo->prepare("UPDATE contratos_ti SET credencial_clave_enc=? WHERE id=?")->execute([$credencialClaveEnc, $idExistente]);
                        }

                        $actualizados++;
                    } else {
                        $stmtInsert->execute([
                            $nombre, $categoria, $proveedor, $sucursal, $fechaInicio, $fechaTermino, $monto, $periodicidad, $cantidad, $tipoItem, $planServicio, $cantidadTotal, $cantidadEnUso, $cantidadDisponible, $responsable,
                            $contactoNombre, $contactoCorreo, $contactoTelefono, $portalUrl, $usuarioReferencia, $ubicacionArchivo, $observaciones, $credencialUsuario, $credencialClaveEnc, $credencialReferencia, $fuenteImportacion, $hash, $orden, $estado
                        ]);
                        $insertados++;
                    }
                }

                fclose($fh);

                $alerta = 'CSV contratos importado. Nuevos: ' . $insertados . ' · Actualizados: ' . $actualizados . ' · Omitidos: ' . $omitidos . '.';
            } catch (Throwable $e) {
                $alerta = 'Error al importar CSV contratos: ' . $e->getMessage();
                $alerta_tipo = 'bad';
            }
        }
    }


    if ($accion === 'importar_starlink_pdf') {
        $archivos = $_FILES['starlink_pdfs'] ?? null;

        if (!$archivos || empty($archivos['name'])) {
            $alerta = 'Debes seleccionar uno o más PDF de Starlink.';
            $alerta_tipo = 'bad';
        } else {
            $insertados = 0;
            $actualizados = 0;
            $omitidos = 0;
            $erroresImportacion = [];

            $nombres = is_array($archivos['name']) ? $archivos['name'] : [$archivos['name']];
            $tmps = is_array($archivos['tmp_name']) ? $archivos['tmp_name'] : [$archivos['tmp_name']];
            $sizes = is_array($archivos['size']) ? $archivos['size'] : [$archivos['size']];
            $errors = is_array($archivos['error']) ? $archivos['error'] : [$archivos['error']];

            $dir = __DIR__ . '/uploads/contratos';
            if (!is_dir($dir)) {
                @mkdir($dir, 0777, true);
            }

            for ($i = 0; $i < count($nombres); $i++) {
                $nombreOriginal = basename((string)($nombres[$i] ?? ''));
                $tmpPdf = (string)($tmps[$i] ?? '');
                $sizePdf = (int)($sizes[$i] ?? 0);
                $errorPdf = (int)($errors[$i] ?? UPLOAD_ERR_NO_FILE);

                if ($nombreOriginal === '' || $errorPdf === UPLOAD_ERR_NO_FILE) {
                    continue;
                }

                try {
                    if ($errorPdf !== UPLOAD_ERR_OK || !is_uploaded_file($tmpPdf)) {
                        throw new RuntimeException('No se pudo recibir el archivo.');
                    }
                    if (strtolower(pathinfo($nombreOriginal, PATHINFO_EXTENSION)) !== 'pdf') {
                        throw new RuntimeException('Solo se permiten archivos PDF.');
                    }
                    if ($sizePdf > 25 * 1024 * 1024) {
                        throw new RuntimeException('El PDF supera el tamaño máximo de 25 MB.');
                    }
                    if (!is_dir($dir)) {
                        throw new RuntimeException('No se pudo crear la carpeta uploads/contratos.');
                    }

                    $textoPdf = extraerTextoPdfContrato($tmpPdf);
                    if (trim($textoPdf) === '') {
                        throw new RuntimeException('No se pudo leer el texto del PDF. Instala smalot/pdfparser en vendor/ o pdftotext en el servidor.');
                    }

                    $datosFactura = parsearFacturaStarlinkContrato($textoPdf, $nombreOriginal);
                    $numeroFactura = trim((string)($datosFactura['numero_factura'] ?? ''));
                    $totalFactura = (float)($datosFactura['total'] ?? 0);

                    if ($numeroFactura === '' && $totalFactura <= 0) {
                        throw new RuntimeException('No se detectó número de factura ni total.');
                    }

                    $hashBase = $numeroFactura !== ''
                        ? 'starlink_factura_' . $numeroFactura
                        : 'starlink_pdf_' . hash_file('sha256', $tmpPdf);
                    $hashImportacion = hash('sha256', $hashBase);

                    $fechaInicio = $datosFactura['fecha_emision'] ?? null;
                    $fechaTermino = $datosFactura['fecha_vencimiento'] ?? null;
                    $nombreContrato = trim((string)($datosFactura['nombre'] ?? ''));
                    if ($nombreContrato === '') {
                        $nombreContrato = 'Starlink - Factura por validar - ' . pathinfo($nombreOriginal, PATHINFO_FILENAME);
                    }

                    $observaciones = trim((string)($datosFactura['observaciones'] ?? ''));
                    $observaciones .= "\nArchivo original: " . $nombreOriginal;

                    $stmtFindStarlink = $pdo->prepare("SELECT id FROM contratos_ti WHERE hash_importacion = ? LIMIT 1");
                    $stmtFindStarlink->execute([$hashImportacion]);
                    $contratoId = (int)($stmtFindStarlink->fetchColumn() ?: 0);

                    if ($contratoId > 0) {
                        $stmtUpdateStarlink = $pdo->prepare("
                            UPDATE contratos_ti
                            SET nombre=?, categoria=?, proveedor=?,
                                sucursal = CASE
                                    WHEN sucursal IS NULL OR TRIM(sucursal) = '' OR sucursal = 'General / Por validar' THEN ?
                                    ELSE sucursal
                                END,
                                fecha_inicio=?, fecha_termino=?, monto=?, periodicidad=?,
                                tipo_item=?, plan_servicio=?, responsable=?, observaciones=?, fuente_importacion=?, estado=?
                            WHERE id=?
                        ");
                        $stmtUpdateStarlink->execute([
                            $nombreContrato,
                            'Internet / Compañías',
                            'Starlink Chile SPA',
                            'General / Por validar',
                            $fechaInicio,
                            $fechaTermino,
                            $totalFactura,
                            'Mensual',
                            'Starlink',
                            'Factura Starlink',
                            'Soporte TI',
                            $observaciones,
                            'PDF Starlink',
                            'Activo',
                            $contratoId
                        ]);
                        $actualizados++;
                    } else {
                        $stmtInsertStarlink = $pdo->prepare("
                            INSERT INTO contratos_ti
                                (nombre, categoria, proveedor, sucursal, fecha_inicio, fecha_termino, monto, periodicidad, tipo_item, plan_servicio, responsable, observaciones, fuente_importacion, hash_importacion, estado)
                            VALUES
                                (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
                        ");
                        $stmtInsertStarlink->execute([
                            $nombreContrato,
                            'Internet / Compañías',
                            'Starlink Chile SPA',
                            'General / Por validar',
                            $fechaInicio,
                            $fechaTermino,
                            $totalFactura,
                            'Mensual',
                            'Starlink',
                            'Factura Starlink',
                            'Soporte TI',
                            $observaciones,
                            'PDF Starlink',
                            $hashImportacion,
                            'Activo'
                        ]);
                        $contratoId = (int)$pdo->lastInsertId();
                        $insertados++;
                    }

                    $nombreDocumento = $numeroFactura !== ''
                        ? 'Factura Starlink N° ' . $numeroFactura
                        : 'Factura Starlink - ' . pathinfo($nombreOriginal, PATHINFO_FILENAME);
                    if ($fechaInicio) {
                        $nombreDocumento .= ' - ' . mesNombreContrato(date('m', strtotime($fechaInicio))) . ' ' . date('Y', strtotime($fechaInicio));
                    }

                    $safeDoc = nombreArchivoSeguroContrato($nombreDocumento);
                    $nuevoNombre = 'starlink_' . $contratoId . '_' . date('Ymd_His') . '_' . $safeDoc . '.pdf';
                    $destino = $dir . '/' . $nuevoNombre;

                    if (!move_uploaded_file($tmpPdf, $destino)) {
                        throw new RuntimeException('Se creó el registro, pero no se pudo guardar el PDF.');
                    }

                    $rutaRelativa = 'uploads/contratos/' . $nuevoNombre;
                    $stmtDocStarlink = $pdo->prepare("INSERT INTO contratos_documentos (contrato_id, nombre_documento, tipo_documento, archivo_pdf, observacion) VALUES (?,?,?,?,?)");
                    $stmtDocStarlink->execute([
                        $contratoId,
                        $nombreDocumento,
                        'Factura Starlink',
                        $rutaRelativa,
                        'Importado automáticamente desde PDF Starlink. Pendiente de validar ubicación/antena.'
                    ]);

                    $pdo->prepare("UPDATE contratos_ti SET ubicacion_archivo = ? WHERE id = ?")->execute([$rutaRelativa, $contratoId]);
                } catch (Throwable $e) {
                    $omitidos++;
                    $erroresImportacion[] = $nombreOriginal . ': ' . $e->getMessage();
                }
            }

            $alerta = 'Importación Starlink terminada. Nuevos: ' . $insertados . ' · Actualizados: ' . $actualizados . ' · Omitidos: ' . $omitidos . '.';
            if ($erroresImportacion) {
                $alerta .= ' Errores: ' . implode(' | ', array_slice($erroresImportacion, 0, 3));
                if (count($erroresImportacion) > 3) $alerta .= ' | ...';
            }
            $alerta_tipo = $omitidos > 0 && ($insertados + $actualizados) === 0 ? 'bad' : 'ok';
        }
    }


    if ($accion === 'subir_documento_contrato') {
        $contrato_id = (int)($_POST['contrato_id'] ?? 0);
        $nombre_documento = valorPostContrato('nombre_documento');
        $tipo_documento = valorPostContrato('tipo_documento') ?: 'Documento';
        $observacion_doc = valorPostContrato('observacion_documento');

        if ($contrato_id <= 0) {
            $alerta = 'Primero selecciona un contrato válido para asociar el documento.';
            $alerta_tipo = 'bad';
        } elseif (empty($_FILES['documento_pdf']['tmp_name'] ?? '') || !is_uploaded_file($_FILES['documento_pdf']['tmp_name'])) {
            $alerta = 'Debes seleccionar un PDF para subir.';
            $alerta_tipo = 'bad';
        } else {
            try {
                $stmtExisteContrato = $pdo->prepare("SELECT id, nombre FROM contratos_ti WHERE id = ? LIMIT 1");
                $stmtExisteContrato->execute([$contrato_id]);
                $contratoBase = $stmtExisteContrato->fetch(PDO::FETCH_ASSOC);
                if (!$contratoBase) {
                    throw new RuntimeException('El contrato seleccionado no existe.');
                }

                $nombreOriginal = basename((string)$_FILES['documento_pdf']['name']);
                $ext = strtolower(pathinfo($nombreOriginal, PATHINFO_EXTENSION));
                if ($ext !== 'pdf') {
                    throw new RuntimeException('Solo se permiten documentos PDF.');
                }
                if ((int)($_FILES['documento_pdf']['size'] ?? 0) > 25 * 1024 * 1024) {
                    throw new RuntimeException('El PDF supera el tamaño máximo permitido de 25 MB.');
                }

                if ($nombre_documento === '') {
                    $nombre_documento = pathinfo($nombreOriginal, PATHINFO_FILENAME);
                }

                $dir = __DIR__ . '/uploads/contratos';
                if (!is_dir($dir) && !mkdir($dir, 0777, true)) {
                    throw new RuntimeException('No se pudo crear la carpeta uploads/contratos.');
                }

                $safeContrato = nombreArchivoSeguroContrato($contratoBase['nombre'] ?? ('contrato_' . $contrato_id));
                $safeDoc = nombreArchivoSeguroContrato($nombre_documento);
                $nuevoNombre = 'contrato_' . $contrato_id . '_' . date('Ymd_His') . '_' . $safeDoc . '.pdf';
                $destino = $dir . '/' . $nuevoNombre;

                if (!move_uploaded_file($_FILES['documento_pdf']['tmp_name'], $destino)) {
                    throw new RuntimeException('No se pudo guardar el PDF en uploads/contratos.');
                }

                $rutaRelativa = 'uploads/contratos/' . $nuevoNombre;
                $stmtDoc = $pdo->prepare("INSERT INTO contratos_documentos (contrato_id, nombre_documento, tipo_documento, archivo_pdf, observacion) VALUES (?,?,?,?,?)");
                $stmtDoc->execute([$contrato_id, $nombre_documento, $tipo_documento, $rutaRelativa, $observacion_doc]);

                $alerta = 'PDF asociado correctamente al contrato.';
            } catch (Throwable $e) {
                $alerta = 'Error al subir PDF del contrato: ' . $e->getMessage();
                $alerta_tipo = 'bad';
            }
        }
    }

    if ($accion === 'eliminar_documento_contrato') {
        $doc_id = (int)($_POST['documento_id'] ?? 0);
        if ($doc_id > 0) {
            try {
                $stmtDoc = $pdo->prepare("SELECT archivo_pdf FROM contratos_documentos WHERE id = ? LIMIT 1");
                $stmtDoc->execute([$doc_id]);
                $archivoDoc = (string)($stmtDoc->fetchColumn() ?: '');

                $pdo->prepare("DELETE FROM contratos_documentos WHERE id = ?")->execute([$doc_id]);

                if ($archivoDoc !== '' && strpos($archivoDoc, 'uploads/contratos/') === 0) {
                    $pathDoc = __DIR__ . '/' . $archivoDoc;
                    if (is_file($pathDoc)) @unlink($pathDoc);
                }

                $alerta = 'Documento eliminado correctamente.';
            } catch (Throwable $e) {
                $alerta = 'Error al eliminar documento: ' . $e->getMessage();
                $alerta_tipo = 'bad';
            }
        }
    }


    if ($accion === 'guardar_contrato') {
        $id = (int)($_POST['id'] ?? 0);
        $nombre = valorPostContrato('nombre');
        $categoria = valorPostContrato('categoria');
        $proveedor = valorPostContrato('proveedor');
        $sucursal = valorPostContrato('sucursal');
        $fecha_inicio = valorPostContrato('fecha_inicio');
        $fecha_termino = valorPostContrato('fecha_termino');
        $monto = valorPostContrato('monto');
        $periodicidad = valorPostContrato('periodicidad');
        $cantidad = valorPostContrato('cantidad');
        $tipo_item = valorPostContrato('tipo_item');
        $plan_servicio = valorPostContrato('plan_servicio');
        $cantidad_total = valorPostContrato('cantidad_total');
        $cantidad_en_uso = valorPostContrato('cantidad_en_uso');
        $cantidad_disponible = valorPostContrato('cantidad_disponible');
        $cantidad_total = $cantidad_total !== '' ? (int)$cantidad_total : null;
        $cantidad_en_uso = $cantidad_en_uso !== '' ? (int)$cantidad_en_uso : null;
        $cantidad_disponible = $cantidad_disponible !== '' ? (int)$cantidad_disponible : null;

        if ($cantidad_disponible === null && $cantidad_total !== null && $cantidad_en_uso !== null) {
            $cantidad_disponible = max(0, $cantidad_total - $cantidad_en_uso);
        }
        $responsable = valorPostContrato('responsable');
        $contacto_nombre = valorPostContrato('contacto_nombre');
        $contacto_correo = valorPostContrato('contacto_correo');
        $contacto_telefono = valorPostContrato('contacto_telefono');
        $portal_url = valorPostContrato('portal_url');
        $usuario_referencia = valorPostContrato('usuario_referencia');
        $ubicacion_archivo = valorPostContrato('ubicacion_archivo');
        $observaciones = valorPostContrato('observaciones');
        $credencial_usuario = valorPostContrato('credencial_usuario');
        $credencial_clave = valorPostContrato('credencial_clave');
        $credencial_referencia = valorPostContrato('credencial_referencia');
        $estado = valorPostContrato('estado') ?: 'Activo';

        if ($fecha_inicio === '') $fecha_inicio = null;
        if ($fecha_termino === '') $fecha_termino = null;
        $monto = $monto !== '' ? (float)$monto : 0;

        if ($nombre === '' && mb_strtolower($categoria, 'UTF-8') === mb_strtolower('Microsoft 365 / Licencias', 'UTF-8')) {
            $nombre = $tipo_item !== '' ? $tipo_item : 'Licencia Microsoft 365';
            if ($plan_servicio !== '') {
                $nombre .= ' - ' . $plan_servicio;
            }
        }

        if ($nombre === '' && mb_strtolower($categoria, 'UTF-8') === mb_strtolower('Otro', 'UTF-8')) {
            $nombre = $proveedor !== '' ? $proveedor : 'Credencial';
        }

        if (!empty($_FILES['archivo_contrato']['name'] ?? '')) {
            $dir = __DIR__ . '/uploads/contratos';
            if (!is_dir($dir)) @mkdir($dir, 0777, true);

            $nombreOriginal = basename((string)$_FILES['archivo_contrato']['name']);
            $ext = strtolower(pathinfo($nombreOriginal, PATHINFO_EXTENSION));
            $permitidas = ['pdf','doc','docx','xls','xlsx','png','jpg','jpeg','txt'];
            if (in_array($ext, $permitidas, true)) {
                $safeBase = preg_replace('/[^A-Za-z0-9_\-\.]/', '_', pathinfo($nombreOriginal, PATHINFO_FILENAME));
                $nuevoNombre = date('Ymd_His') . '_' . $safeBase . '.' . $ext;
                $destino = $dir . '/' . $nuevoNombre;
                if (move_uploaded_file($_FILES['archivo_contrato']['tmp_name'], $destino)) {
                    $ubicacion_archivo = 'uploads/contratos/' . $nuevoNombre;
                }
            }
        }

        if ($nombre === '') {
            $alerta = 'Debes ingresar al menos proveedor o nombre del registro.';
            $alerta_tipo = 'bad';
        } else {
            try {
                if ($id > 0) {
                    $setClave = '';
                    $paramsClave = [];
                    if ($credencial_clave !== '') {
                        $setClave = ', credencial_clave_enc=?';
                        $paramsClave[] = cifrarCredencialContrato($credencial_clave);
                    }

                    $stmt = $pdo->prepare("UPDATE contratos_ti SET
                        nombre=?, categoria=?, proveedor=?, sucursal=?, fecha_inicio=?, fecha_termino=?, monto=?, periodicidad=?, cantidad=?, tipo_item=?, plan_servicio=?, cantidad_total=?, cantidad_en_uso=?, cantidad_disponible=?, responsable=?,
                        contacto_nombre=?, contacto_correo=?, contacto_telefono=?, portal_url=?, usuario_referencia=?, ubicacion_archivo=?, observaciones=?, credencial_usuario=?, credencial_referencia=?, estado=? $setClave
                        WHERE id=?");
                    $params = [$nombre,$categoria,$proveedor,$sucursal,$fecha_inicio,$fecha_termino,$monto,$periodicidad,$cantidad,$tipo_item,$plan_servicio,$cantidad_total,$cantidad_en_uso,$cantidad_disponible,$responsable,$contacto_nombre,$contacto_correo,$contacto_telefono,$portal_url,$usuario_referencia,$ubicacion_archivo,$observaciones,$credencial_usuario,$credencial_referencia,$estado];
                    $params = array_merge($params, $paramsClave, [$id]);
                    $stmt->execute($params);
                    $alerta = 'Contrato actualizado correctamente.';
                } else {
                    $stmt = $pdo->prepare("INSERT INTO contratos_ti
                        (nombre, categoria, proveedor, sucursal, fecha_inicio, fecha_termino, monto, periodicidad, cantidad, tipo_item, plan_servicio, cantidad_total, cantidad_en_uso, cantidad_disponible, responsable, contacto_nombre, contacto_correo, contacto_telefono, portal_url, usuario_referencia, ubicacion_archivo, observaciones, credencial_usuario, credencial_clave_enc, credencial_referencia, estado)
                        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
                    $stmt->execute([$nombre,$categoria,$proveedor,$sucursal,$fecha_inicio,$fecha_termino,$monto,$periodicidad,$cantidad,$tipo_item,$plan_servicio,$cantidad_total,$cantidad_en_uso,$cantidad_disponible,$responsable,$contacto_nombre,$contacto_correo,$contacto_telefono,$portal_url,$usuario_referencia,$ubicacion_archivo,$observaciones,$credencial_usuario,cifrarCredencialContrato($credencial_clave),$credencial_referencia,$estado]);
                    $alerta = 'Contrato registrado correctamente.';
                }
            } catch (Throwable $e) {
                $alerta = 'Error al guardar contrato: ' . $e->getMessage();
                $alerta_tipo = 'bad';
            }
        }
    }

    if ($accion === 'eliminar_contrato') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) {
            try {
                $pdo->prepare("DELETE FROM contratos_ti WHERE id = ?")->execute([$id]);
                $alerta = 'Contrato eliminado.';
            } catch (Throwable $e) {
                $alerta = 'Error al eliminar contrato: ' . $e->getMessage();
                $alerta_tipo = 'bad';
            }
        }
    }
}

$contratos = [];
try {
    $stmt = $pdo->query("SELECT * FROM contratos_ti ORDER BY 
        CASE WHEN categoria = 'Microsoft 365 / Licencias' AND orden_importacion IS NOT NULL THEN 0 ELSE 1 END ASC,
        CASE WHEN categoria = 'Microsoft 365 / Licencias' AND orden_importacion IS NOT NULL THEN orden_importacion ELSE 999999 END ASC,
        CASE WHEN fecha_termino IS NULL OR fecha_termino = '0000-00-00' THEN 1 ELSE 0 END ASC,
        fecha_termino ASC,
        categoria ASC,
        nombre ASC");
    $contratos = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $contratos = [];
    if ($alerta === '') {
        $alerta = 'Error al leer contratos: ' . $e->getMessage();
        $alerta_tipo = 'bad';
    }
}

$total = count($contratos);
$activos = 0;
$por_vencer = 0;
$vencidos = 0;
$sin_fecha = 0;
$sin_responsable = 0;

foreach ($contratos as $c) {
    $estadoCalc = estadoContrato($c['fecha_termino'] ?? '', $c['estado'] ?? 'Activo');
    if ($estadoCalc === 'Activo') $activos++;
    if ($estadoCalc === 'Por vencer') $por_vencer++;
    if ($estadoCalc === 'Vencido') $vencidos++;
    if ($estadoCalc === 'Sin fecha') $sin_fecha++;
    if (trim((string)($c['responsable'] ?? '')) === '') $sin_responsable++;
}

$sucursales = [];
try {
    $stmtSuc = $pdo->query("SELECT nombre FROM sucursales ORDER BY orden ASC, nombre ASC");
    $sucursales = $stmtSuc->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $e) {
    $sucursales = [];
}

foreach ($contratos as &$contratoTmp) {
    $contratoTmp['credencial_tiene_clave'] = !empty($contratoTmp['credencial_clave_enc']) ? '1' : '0';
    $contratoTmp['credencial_clave_visible'] = '';
    if ($puedeEditarContratos && !empty($contratoTmp['credencial_clave_enc'])) {
        $contratoTmp['credencial_clave_visible'] = descifrarCredencialContrato($contratoTmp['credencial_clave_enc']);
    }
    unset($contratoTmp['credencial_clave_enc']);
}
unset($contratoTmp);


$documentosContratos = [];
try {
    $stmtDocs = $pdo->query("SELECT id, contrato_id, nombre_documento, tipo_documento, archivo_pdf, observacion, creado_en FROM contratos_documentos ORDER BY contrato_id ASC, creado_en DESC, id DESC");
    foreach ($stmtDocs->fetchAll(PDO::FETCH_ASSOC) as $doc) {
        $cid = (int)($doc['contrato_id'] ?? 0);
        if ($cid <= 0) continue;
        if (!isset($documentosContratos[$cid])) $documentosContratos[$cid] = [];
        $documentosContratos[$cid][] = $doc;
    }
} catch (Throwable $e) {
    $documentosContratos = [];
}

foreach ($contratos as &$contratoTmpDocs) {
    $cidDocs = (int)($contratoTmpDocs['id'] ?? 0);
    $contratoTmpDocs['documentos_count'] = isset($documentosContratos[$cidDocs]) ? count($documentosContratos[$cidDocs]) : 0;
}
unset($contratoTmpDocs);

$vistaRapida = [
    'licencias' => [],
    'contratos' => [],
    'firewall' => [],
    'internet' => [],
    'otros' => []
];

foreach ($contratos as $c) {
    $catNorm = mb_strtolower(trim((string)($c['categoria'] ?? '')), 'UTF-8');
    if (strpos($catNorm, 'microsoft') !== false || strpos($catNorm, 'office') !== false || strpos($catNorm, 'licencia') !== false) {
        $vistaRapida['licencias'][] = $c;
    } elseif (strpos($catNorm, 'impresora') !== false || strpos($catNorm, 'dimacofi') !== false) {
        $vistaRapida['contratos'][] = $c;
    } elseif (strpos($catNorm, 'firewall') !== false) {
        $vistaRapida['firewall'][] = $c;
    } elseif (strpos($catNorm, 'internet') !== false || strpos($catNorm, 'enlace') !== false) {
        $vistaRapida['internet'][] = $c;
    } else {
        $vistaRapida['otros'][] = $c;
    }
}

function normalizarGrupoInternetContrato($txt) {
    $txt = mb_strtolower(trim((string)$txt), 'UTF-8');
    $txt = str_replace(
        ['á','é','í','ó','ú','ü','ñ'],
        ['a','e','i','o','u','u','n'],
        $txt
    );
    $txt = preg_replace('/[^a-z0-9]+/u', ' ', $txt);
    return trim(preg_replace('/\s+/', ' ', $txt));
}

function proveedorGrupoInternetContrato(array $c) {
    $proveedor = trim((string)($c['proveedor'] ?? ''));
    $texto = normalizarGrupoInternetContrato(
        $proveedor . ' ' .
        (string)($c['nombre'] ?? '') . ' ' .
        (string)($c['tipo_item'] ?? '') . ' ' .
        (string)($c['plan_servicio'] ?? '')
    );

    if (strpos($texto, 'starlink') !== false) {
        return ['key' => 'starlink', 'nombre' => 'Starlink', 'icono' => 'fa-satellite-dish'];
    }
    if (strpos($texto, 'entel') !== false) {
        return ['key' => 'entel', 'nombre' => 'Entel', 'icono' => 'fa-wifi'];
    }
    if (strpos($texto, 'movistar') !== false || strpos($texto, 'telefonica') !== false) {
        return ['key' => 'movistar', 'nombre' => 'Movistar Empresas', 'icono' => 'fa-wifi'];
    }
    if (strpos($texto, 'gtd') !== false || strpos($texto, 'telsur') !== false) {
        return ['key' => 'gtd', 'nombre' => 'GTD / Telsur', 'icono' => 'fa-wifi'];
    }
    if (strpos($texto, 'claro') !== false) {
        return ['key' => 'claro', 'nombre' => 'Claro', 'icono' => 'fa-wifi'];
    }
    if (strpos($texto, 'vtr') !== false) {
        return ['key' => 'vtr', 'nombre' => 'VTR', 'icono' => 'fa-wifi'];
    }
    if (strpos($texto, 'mundo') !== false) {
        return ['key' => 'mundo', 'nombre' => 'Mundo', 'icono' => 'fa-wifi'];
    }

    $nombre = $proveedor !== '' ? $proveedor : 'Sin proveedor';
    return [
        'key' => 'proveedor_' . md5(normalizarGrupoInternetContrato($nombre)),
        'nombre' => $nombre,
        'icono' => 'fa-wifi'
    ];
}

$vistaInternetAgrupada = [];

foreach ($vistaRapida['internet'] as $c) {
    $grupoInfo = proveedorGrupoInternetContrato($c);
    $keyGrupo = $grupoInfo['key'];

    if (!isset($vistaInternetAgrupada[$keyGrupo])) {
        $vistaInternetAgrupada[$keyGrupo] = [
            'tipo' => 'grupo_internet',
            'key' => $keyGrupo,
            'proveedor' => $grupoInfo['nombre'],
            'icono' => $grupoInfo['icono'],
            'items' => [],
            'documentos_count' => 0,
            'fecha_termino' => '',
            'monto_total' => 0
        ];
    }

    $vistaInternetAgrupada[$keyGrupo]['items'][] = $c;
    $vistaInternetAgrupada[$keyGrupo]['documentos_count'] += (int)($c['documentos_count'] ?? 0);
    if (isset($c['monto']) && is_numeric($c['monto'])) {
        $vistaInternetAgrupada[$keyGrupo]['monto_total'] += (float)$c['monto'];
    }

    if (fechaValidaContrato($c['fecha_termino'] ?? '')) {
        $fechaActualGrupo = $vistaInternetAgrupada[$keyGrupo]['fecha_termino'];
        if ($fechaActualGrupo === '' || strtotime((string)$c['fecha_termino']) < strtotime((string)$fechaActualGrupo)) {
            $vistaInternetAgrupada[$keyGrupo]['fecha_termino'] = (string)$c['fecha_termino'];
        }
    }
}

foreach ($vistaInternetAgrupada as &$grupoInternetTmp) {
    usort($grupoInternetTmp['items'], function($a, $b) {
        $cmpSucursal = strcasecmp((string)($a['sucursal'] ?? ''), (string)($b['sucursal'] ?? ''));
        if ($cmpSucursal !== 0) return $cmpSucursal;
        $fechaA = fechaValidaContrato($a['fecha_inicio'] ?? '') ? strtotime((string)$a['fecha_inicio']) : (fechaValidaContrato($a['fecha_termino'] ?? '') ? strtotime((string)$a['fecha_termino']) : 0);
        $fechaB = fechaValidaContrato($b['fecha_inicio'] ?? '') ? strtotime((string)$b['fecha_inicio']) : (fechaValidaContrato($b['fecha_termino'] ?? '') ? strtotime((string)$b['fecha_termino']) : 0);
        if ($fechaA !== $fechaB) return $fechaB <=> $fechaA;
        return ((int)($b['id'] ?? 0)) <=> ((int)($a['id'] ?? 0));
    });
}
unset($grupoInternetTmp);

uasort($vistaInternetAgrupada, function($a, $b) {
    $prioridad = ['starlink' => 0, 'entel' => 1, 'movistar' => 2];
    $pa = $prioridad[$a['key'] ?? ''] ?? 50;
    $pb = $prioridad[$b['key'] ?? ''] ?? 50;
    if ($pa !== $pb) return $pa <=> $pb;
    return strcasecmp((string)($a['proveedor'] ?? ''), (string)($b['proveedor'] ?? ''));
});

$vistaInternetAgrupada = array_values($vistaInternetAgrupada);

function resumenCantidadContrato($c) {
    $total = $c['cantidad_total'] ?? null;
    $disp = $c['cantidad_disponible'] ?? null;
    if ($total !== null && $total !== '' && is_numeric($total)) {
        $txt = number_format((int)$total, 0, ',', '.');
        if ($disp !== null && $disp !== '' && is_numeric($disp)) {
            $txt .= ' compradas · ' . number_format((int)$disp, 0, ',', '.') . ' disponibles';
        } else {
            $txt .= ' compradas';
        }
        return $txt;
    }
    return trim((string)($c['cantidad'] ?? '')) ?: 'Sin cantidad';
}

function limiteVistaRapida($items, $limite = 6) {
    return array_slice($items, 0, $limite);
}

?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Contratos TI - Soporte IT</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="stylesheet" href="css/estilos.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        :root{--black:#111;--yellow:#ffc107;--cyan:#17a2b8;--red:#dc3545;--green:#22c55e;--orange:#f59e0b;--bg:#f1f3f6;--muted:#666;--line:#e5e7eb;}
        *{box-sizing:border-box;}
        body{margin:0;background:var(--bg);color:#111;overflow:hidden;}
        .main-content{height:100vh;display:flex;flex-direction:column;overflow:hidden;background:var(--bg);}
        .topbar{height:76px;background:#fff;border-bottom:1px solid #ddd;display:flex;align-items:center;justify-content:space-between;padding:0 30px;gap:16px;flex:0 0 auto;}
        .topbar h1{margin:0;font-size:22px;font-weight:900;text-transform:uppercase;letter-spacing:.3px;}.topbar p{margin:4px 0 0;font-size:13px;color:#555;font-weight:700;}
        .top-actions{display:flex;gap:10px;align-items:center;flex-wrap:wrap;justify-content:flex-end;}
        .csv-import-form{margin:0;display:inline-flex;align-items:center;}
        .csv-import-form input[type=file]{display:none;}
        .top-pill{height:40px;border-radius:999px;border:none;padding:0 16px;display:inline-flex;align-items:center;gap:8px;text-decoration:none;font-size:12px;font-weight:900;text-transform:uppercase;cursor:pointer;white-space:nowrap;}
        .top-pill.black{background:#111;color:#ffc107;border:1px solid #ffc107;}.top-pill.yellow{background:#ffc107;color:#111;}.top-pill.green{background:#dcfce7;color:#15803d;border:1px solid #86efac;}.top-pill.red{background:#fee2e2;color:#dc2626;border:1px solid #fecaca;}
        .content{height:calc(100vh - 76px);overflow-y:auto;padding:24px 30px 34px;background:var(--bg);}
        .summary-grid{display:none;}
        .summary-card{background:#fff;border:1px solid #e5e7eb;border-left:5px solid var(--yellow);border-radius:14px;min-height:74px;padding:14px 16px;box-shadow:0 6px 18px rgba(0,0,0,.04);display:flex;flex-direction:column;justify-content:center;}
        .summary-card.danger{border-left-color:var(--red);}.summary-card.warn{border-left-color:var(--orange);}.summary-card.green{border-left-color:var(--green);}.summary-card.cyan{border-left-color:var(--cyan);}
        .summary-card b{font-size:24px;font-weight:900;line-height:1;}.summary-card span{margin-top:7px;color:#555;font-size:11px;font-weight:900;text-transform:uppercase;}
        .workspace{display:grid;grid-template-columns:420px minmax(0,1fr);gap:18px;align-items:start;}
        .panel{background:#fff;border-radius:18px;border:1px solid #e6e6e6;box-shadow:0 8px 26px rgba(0,0,0,.045);overflow:hidden;}
        .panel-head{min-height:64px;padding:17px 20px;border-bottom:1px solid #eee;display:flex;align-items:center;justify-content:space-between;gap:12px;}
        .panel-title{margin:0;font-size:16px;font-weight:900;text-transform:uppercase;display:flex;align-items:center;gap:9px;letter-spacing:.2px;}.panel-title i{color:var(--yellow);}.panel-sub{font-size:11px;color:#777;font-weight:900;text-transform:uppercase;}
        .panel-body{padding:18px 20px;}
        .filters{display:grid;grid-template-columns:minmax(280px,1fr) 190px 160px 150px;gap:10px;margin-bottom:14px;align-items:center;}
        .search-wrap{position:relative;}.search-wrap i{position:absolute;left:15px;top:50%;transform:translateY(-50%);font-size:17px;color:#888;}.search-wrap input{padding-left:44px;}
        .form-control{width:100%;height:43px;border:1px solid #d7d7d7;border-radius:11px;padding:0 13px;font-weight:800;outline:none;background:#fff;}
        .form-control:focus{border-color:var(--yellow);box-shadow:0 0 0 4px rgba(255,193,7,.14);} textarea.form-control{height:auto;min-height:76px;padding-top:10px;resize:vertical;}
        .btn-reset{height:43px;border:1px solid #d7d7d7;border-radius:999px;background:#fff;font-weight:900;text-transform:uppercase;cursor:pointer;}
        .table-scroll{height:calc(100vh - 340px);min-height:420px;overflow-y:auto;padding-right:6px;}
        .contract-row{border:2px solid #111;border-radius:14px;background:#fff;margin-bottom:10px;padding:12px 13px;display:grid;grid-template-columns:minmax(0,1.2fr) 190px 165px 105px;gap:14px;align-items:center;cursor:pointer;transition:.15s;}
        .contract-row:hover{background:#fff8df;transform:translateY(-1px);}.contract-row.selected{background:#fff4c7;border-color:#ffc107;box-shadow:0 0 0 3px rgba(255,193,7,.18);}
        .contract-main b{font-size:14px;font-weight:900;display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}.contract-main small,.contract-cell small{display:block;margin-top:3px;font-size:11px;color:#555;font-weight:800;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
        .contract-cell b{font-size:13px;font-weight:900;display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}.mono{font-family:Consolas,monospace;font-weight:900;}
        .badge{display:inline-flex;align-items:center;justify-content:center;border-radius:999px;padding:6px 10px;font-size:10px;font-weight:900;text-transform:uppercase;white-space:nowrap;}
        .badge.activo{background:#dcfce7;color:#15803d;border:1px solid #86efac;}.badge.porvencer{background:#fff8df;color:#a16207;border:1px solid #fde68a;}.badge.vencido{background:#fee2e2;color:#dc2626;border:1px solid #fecaca;}.badge.sinfecha{background:#f3f4f6;color:#4b5563;border:1px solid #d1d5db;}.badge.finalizado{background:#e5e7eb;color:#111;border:1px solid #cbd5e1;}
        .form-panel{border-top:5px solid var(--yellow);position:sticky;top:0;order:-1;}
        .form-grid{display:grid;grid-template-columns:1fr 1fr;gap:12px;}.form-group{min-width:0;}.span-2{grid-column:1/-1;}.form-group label{display:block;font-size:11px;font-weight:900;text-transform:uppercase;color:#555;margin-bottom:6px;}
        .section-title{grid-column:1/-1;background:#f8f9fa;border-left:4px solid var(--yellow);padding:9px 10px;font-size:12px;font-weight:900;text-transform:uppercase;margin-top:4px;}
        .btn-row{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:12px;}.btn{height:44px;border:none;border-radius:10px;font-weight:900;text-transform:uppercase;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;gap:7px;text-decoration:none;}.btn-save{background:var(--yellow);color:#111;}.btn-clear{background:#111;color:#fff;}.btn-delete{background:#fee2e2;color:#dc2626;border:1px solid #fecaca;}.btn-file{height:36px;border-radius:9px;background:#f3f4f6;color:#111;border:1px solid #d1d5db;font-size:11px;padding:0 10px;}
        .alerta-toast{position:fixed;top:18px;left:50%;transform:translateX(-50%);z-index:99999;padding:14px 22px;border-radius:13px;background:#fff;border:2px solid #111;border-left:8px solid var(--green);box-shadow:0 15px 35px rgba(0,0,0,.22);font-weight:900;display:flex;gap:10px;align-items:center;}.alerta-toast.bad{border-left-color:var(--red);}
        .empty{padding:28px;text-align:center;color:#777;font-weight:900;border:1px dashed #d5d5d5;border-radius:14px;background:#fafafa;}
        .small-note{font-size:11px;color:#666;font-weight:800;line-height:1.35;margin-top:6px;}.archivo-link{display:inline-flex;align-items:center;gap:6px;color:#111;font-weight:900;text-decoration:none;background:#fff8df;border:1px solid #fde68a;border-radius:9px;padding:7px 9px;font-size:11px;margin-top:6px;}
        .inline-delete{display:none;}.form-panel.editing .inline-delete{display:block;}

        /* Layout tipo maestro + bloques laterales */
        .quick-dashboard{
            display:grid;
            grid-template-columns:repeat(2,minmax(0,1fr));
            gap:14px;
            margin-bottom:0;
        }

        /* ---- Pestañas: se muestra una tarjeta a la vez ---- */
        .pestanas{display:flex;gap:8px;margin:0 0 16px;flex-wrap:wrap}
        .pestana{display:inline-flex;align-items:center;gap:9px;border:1px solid #e6e6e6;background:#fff;color:#475569;border-radius:10px;padding:11px 17px;font-size:12px;font-weight:900;text-transform:uppercase;letter-spacing:.3px;cursor:pointer;box-shadow:0 3px 10px rgba(0,0,0,.04);transition:.15s ease}
        .pestana i{color:#94a3b8}
        .pestana b{background:#f1f5f9;color:#334155;border-radius:999px;padding:2px 9px;font-size:11px}
        .pestana:hover{border-color:var(--yellow);color:#111}
        .pestana.activa{background:#111;color:var(--yellow);border-color:#111}
        .pestana.activa i{color:var(--yellow)}
        .pestana.activa b{background:var(--yellow);color:#111}
        .pestana-ayuda{margin:-6px 0 14px;padding:0 2px;font-size:12px;font-weight:800;color:#64748b}
        .pestana-ayuda:empty{display:none}
        /* Con pestañas la tarjeta abierta ocupa todo el ancho. */
        body.con-pestanas .dashboard-total{grid-template-columns:1fr !important}
        body.con-pestanas .dashboard-total .quick-card{display:none !important}
        body.con-pestanas .dashboard-total .quick-card.abierto{display:flex !important}
        body.con-pestanas .dashboard-total .quick-card.abierto,
        body.con-pestanas .dashboard-total .quick-card.abierto.otros{height:auto !important;min-height:420px !important}
        body.con-pestanas .dashboard-total .quick-card.abierto .dash-table-wrap{max-height:none !important}
        @media(max-width:820px){.pestanas{flex-direction:column}.pestana{width:100%;justify-content:flex-start}}
        .quick-card{
            background:#fff;
            border:1px solid #e6e6e6;
            border-top:5px solid var(--yellow);
            border-radius:18px;
            box-shadow:0 8px 26px rgba(0,0,0,.045);
            overflow:hidden;
            min-height:190px;
            cursor:pointer;
            transition:.15s ease;
        }
        .quick-card:hover{
            transform:translateY(-2px);
            box-shadow:0 12px 28px rgba(0,0,0,.08);
        }
        .quick-card.selected{
            border-color:#ffc107;
            box-shadow:0 0 0 4px rgba(255,193,7,.18), 0 12px 28px rgba(0,0,0,.08);
        }
        .quick-card.firewall{border-top-color:#dc3545;}
        .quick-card.internet{border-top-color:#17a2b8;}
        .quick-card.contratos{border-top-color:#ffc107;}
        .quick-card.otros{border-top-color:#111;}
        .quick-head{
            height:58px;
            padding:0 16px;
            border-bottom:1px solid #eee;
            display:flex;
            align-items:center;
            justify-content:space-between;
            gap:10px;
        }
        .quick-head h3{
            margin:0;
            font-size:13px;
            font-weight:900;
            text-transform:uppercase;
            display:flex;
            align-items:center;
            gap:8px;
        }
        .quick-head h3 i{color:var(--yellow);}
        .quick-count{
            min-width:28px;
            height:28px;
            border-radius:999px;
            background:#111;
            color:#ffc107;
            font-size:11px;
            font-weight:900;
            display:inline-flex;
            align-items:center;
            justify-content:center;
        }
        .quick-list{
            padding:12px;
            display:grid;
            gap:9px;
            max-height:190px;
            overflow:auto;
        }
        .quick-mini{
            border:1px solid #eee;
            border-radius:12px;
            background:#fafafa;
            padding:10px;
            cursor:pointer;
            transition:.15s;
        }
        .quick-mini:hover{
            background:#fff8df;
            border-color:#ffd75c;
        }
        .quick-mini b{
            display:block;
            font-size:12px;
            font-weight:900;
            white-space:nowrap;
            overflow:hidden;
            text-overflow:ellipsis;
        }
        .quick-mini small{
            display:block;
            margin-top:4px;
            color:#666;
            font-size:10.5px;
            font-weight:800;
            line-height:1.3;
        }
        .quick-empty{
            padding:22px 12px;
            color:#888;
            text-align:center;
            font-size:11px;
            font-weight:900;
        }
        .workspace{
            display:grid;
            grid-template-columns:420px minmax(0,1fr);
            gap:18px;
            align-items:start;
        }
        .right-workspace{
            display:grid;
            gap:18px;
        }
        .campo-microsoft,
        .campo-firewall,
        .campo-internet,
        .campo-contratos,
        .campo-otros{
            display:none;
        }
        body.modo-microsoft .campo-microsoft,
        body.modo-firewall .campo-firewall,
        body.modo-internet .campo-internet,
        body.modo-contratos .campo-contratos,
        body.modo-otros .campo-otros{
            display:block;
        }
        body.modo-microsoft .titulo-dinamico::after{content:" Microsoft 365";}
        body.modo-firewall .titulo-dinamico::after{content:" Firewall";}
        body.modo-internet .titulo-dinamico::after{content:" Internet / enlaces";}
        body.modo-contratos .titulo-dinamico::after{content:" contratos";}
        body.modo-otros .titulo-dinamico::after{content:" credenciales";}
        .tipo-chip-row{
            display:grid;
            grid-template-columns:repeat(5,minmax(0,1fr));
            gap:8px;
            margin-bottom:18px;
        }
        .tipo-chip{
            border:2px solid #111;
            border-radius:12px;
            background:#fff;
            color:#111;
            height:42px;
            display:flex;
            align-items:center;
            justify-content:center;
            gap:7px;
            font-size:11px;
            font-weight:900;
            text-transform:uppercase;
            cursor:pointer;
        }
        .tipo-chip.active{
            background:#ffc107;
            border-color:#111;
        }
        .listado-panel{
            min-height:300px;
        }
        @media(max-width:1350px){
            .workspace{grid-template-columns:1fr}
            .form-panel{position:static}
            .table-scroll{height:520px}
            .filters{grid-template-columns:1fr 1fr}
            .contract-row{grid-template-columns:1fr 170px 140px 100px;}
        }
        @media(max-width:900px){
            .quick-dashboard{grid-template-columns:1fr}
            .tipo-chip-row{grid-template-columns:1fr 1fr}
        }

@media(max-width:1350px){.workspace{grid-template-columns:1fr}.form-panel{position:static}.table-scroll{height:520px}.summary-grid{grid-template-columns:repeat(2,minmax(0,1fr));}.filters{grid-template-columns:1fr 1fr}.contract-row{grid-template-columns:1fr 170px 140px 100px;}}
        @media(max-width:760px){body{overflow:auto}.main-content{height:auto;overflow:visible}.content{height:auto;padding:18px}.topbar{height:auto;align-items:flex-start;flex-direction:column;padding:18px}.summary-grid,.filters,.form-grid{grid-template-columns:1fr}.contract-row{grid-template-columns:1fr}.table-scroll{height:auto;max-height:650px}.btn-row{grid-template-columns:1fr}}
    
        /* Vista general: todo visible en pantalla, sin navegar por partes */
        .workspace{
            display:grid !important;
            grid-template-columns:420px minmax(0,1fr) !important;
            gap:18px !important;
            align-items:start !important;
        }
        .right-workspace{
            display:block !important;
        }
        .dashboard-total{
            display:grid !important;
            grid-template-columns:repeat(2,minmax(0,1fr)) !important;
            gap:14px !important;
            margin:0 !important;
        }
        .dashboard-total .quick-card{
            min-height:275px !important;
            height:275px !important;
            cursor:pointer;
            display:flex !important;
            flex-direction:column !important;
        }
        .dashboard-total .quick-card.otros{
            min-height:275px !important;
            height:275px !important;
        }
        .dash-table-wrap{
            padding:12px;
            overflow:auto;
            flex:1;
        }
        .dash-table{
            width:100%;
            border-collapse:collapse;
        }
        .dash-table th{
            position:sticky;
            top:0;
            background:#fafafa;
            z-index:2;
            text-align:left;
            padding:9px 8px;
            border-bottom:1px solid #e5e7eb;
            color:#555;
            font-size:10px;
            font-weight:900;
            text-transform:uppercase;
        }
        .dash-table td{
            padding:10px 8px;
            border-bottom:1px solid #f0f0f0;
            font-size:11px;
            font-weight:800;
            vertical-align:top;
        }
        .dash-table tr{
            cursor:pointer;
        }
        .dash-table tr:hover td{
            background:#fff8df;
        }
        .dash-table b{
            display:block;
            font-size:12px;
            font-weight:900;
            white-space:nowrap;
            overflow:hidden;
            text-overflow:ellipsis;
            max-width:210px;
        }
        .dash-table small{
            display:block;
            color:#666;
            font-size:10px;
            font-weight:800;
            margin-top:3px;
            white-space:nowrap;
            overflow:hidden;
            text-overflow:ellipsis;
            max-width:210px;
        }
        .dash-table b.licencia-nombre-completa{
            white-space:normal;
            overflow:visible;
            text-overflow:unset;
            max-width:none;
            line-height:1.25;
        }
        .form-panel{
            max-height:calc(100vh - 118px);
            overflow-y:auto;
        }
        .quick-card.selected{
            box-shadow:0 0 0 4px rgba(255,193,7,.18), 0 8px 26px rgba(0,0,0,.045);
        }
        @media(max-width:1350px){
            .workspace{
                grid-template-columns:1fr !important;
            }
            .dashboard-total{
                grid-template-columns:1fr !important;
            }
            .dashboard-total .quick-card{
                height:auto !important;
                min-height:240px !important;
            }
            .form-panel{
                max-height:none;
            }
        }

    
        /* Paneles de servicios en una sola columna vertical */
        .dashboard-total{
            grid-template-columns:1fr !important;
        }
        .dashboard-total .quick-card,
        .dashboard-total .quick-card.otros{
            height:190px !important;
            min-height:190px !important;
        }
        .dash-table-wrap{
            max-height:130px !important;
        }

    
        /* Alinear campos del maestro en la misma altura */
        .form-grid{
            align-items:start !important;
        }

        .form-group{
            display:flex !important;
            flex-direction:column !important;
            justify-content:flex-start !important;
        }

        .form-group label{
            min-height:28px !important;
            display:flex !important;
            align-items:flex-start !important;
            line-height:1.15 !important;
            margin-bottom:6px !important;
        }

        .form-group .form-control,
        .form-group input,
        .form-group select{
            height:48px !important;
        }

        .form-group textarea.form-control{
            height:auto !important;
            min-height:92px !important;
        }

    
        /* Reducir espacio entre título del bloque y listado */
        .dashboard-total .quick-head{
            height:46px !important;
            min-height:46px !important;
            padding:0 14px !important;
        }

        .dash-table-wrap{
            padding:4px 12px 8px !important;
        }

        .dash-table th{
            padding:6px 8px !important;
        }

        .dash-table td{
            padding:8px 8px !important;
        }

    
        /* Quitar espacio real entre encabezado y tabla dentro de cada bloque */
        .dashboard-total .quick-card{
            gap:0 !important;
        }

        .dashboard-total .quick-head{
            height:38px !important;
            min-height:38px !important;
            max-height:38px !important;
            padding:0 14px !important;
            margin:0 !important;
            border-bottom:1px solid #eee !important;
        }

        .dashboard-total .quick-head h3{
            margin:0 !important;
            padding:0 !important;
            line-height:1 !important;
        }

        .dashboard-total .dash-table-wrap{
            padding:0 12px 8px !important;
            margin:0 !important;
        }

        .dashboard-total .dash-table{
            margin:0 !important;
        }

        .dashboard-total .dash-table thead,
        .dashboard-total .dash-table tbody,
        .dashboard-total .dash-table tr{
            margin:0 !important;
            padding:0 !important;
        }

        .dashboard-total .dash-table th{
            padding:5px 8px !important;
            height:28px !important;
            line-height:1 !important;
        }

        .dashboard-total .dash-table td{
            padding:7px 8px !important;
        }

        /* Maestro Microsoft más claro */
        body.modo-microsoft #labelNombre,
        body.modo-microsoft #labelCantidadTotal,
        body.modo-microsoft #labelCantidadUso,
        body.modo-microsoft #labelCantidadDisponible{
            color:#111 !important;
        }

        body.modo-microsoft #cantidad_total,
        body.modo-microsoft #cantidad_en_uso,
        body.modo-microsoft #cantidad_disponible{
            font-size:16px !important;
            font-weight:900 !important;
            text-align:center;
        }

        body.modo-microsoft .campo-microsoft{
            background:#fffdf4;
            border:1px solid #fde68a;
            border-radius:12px;
            padding:8px;
        }

        .dashboard-total .dash-table th:nth-child(2),
        .dashboard-total .dash-table th:nth-child(3),
        .dashboard-total .dash-table th:nth-child(4),
        .dashboard-total .dash-table td:nth-child(2),
        .dashboard-total .dash-table td:nth-child(3),
        .dashboard-total .dash-table td:nth-child(4){
            text-align:center;
        }

    
        /* Maestro Microsoft simplificado */
        body.modo-microsoft .campo-no-microsoft{
            display:none !important;
        }

        body.modo-microsoft .form-grid{
            gap:10px !important;
        }

        body.modo-microsoft .section-title{
            margin-top:2px !important;
            padding:8px 10px !important;
        }

        body.modo-microsoft .form-group.campo-microsoft{
            background:#fffdf4;
            border:1px solid #fde68a;
            border-radius:12px;
            padding:8px;
        }

        body.modo-microsoft #tipo_item,
        body.modo-microsoft #cantidad_total,
        body.modo-microsoft #cantidad_en_uso,
        body.modo-microsoft #cantidad_disponible{
            font-size:15px !important;
            font-weight:900 !important;
            text-align:center;
        }

        body.modo-microsoft #cantidad_disponible{
            background:#f8fafc !important;
        }

    
        /* Maestro más compacto: inputs y cuadros más chicos */
        .form-panel .panel-head{
            min-height:52px !important;
            padding:12px 18px !important;
        }

        .form-panel .panel-body{
            padding:14px 18px !important;
        }

        .tipo-chip-row{
            gap:6px !important;
            margin-bottom:12px !important;
        }

        .tipo-chip{
            height:34px !important;
            border-radius:10px !important;
            font-size:10px !important;
            padding:0 8px !important;
        }

        .form-grid{
            gap:9px !important;
        }

        .section-title{
            padding:7px 9px !important;
            margin-top:2px !important;
            font-size:11px !important;
        }

        .form-group label{
            min-height:18px !important;
            margin-bottom:4px !important;
            font-size:10px !important;
            line-height:1.1 !important;
        }

        .form-group .form-control,
        .form-group input,
        .form-group select{
            height:38px !important;
            min-height:38px !important;
            padding:0 10px !important;
            border-radius:9px !important;
            font-size:12px !important;
        }

        .form-group textarea.form-control{
            min-height:72px !important;
            padding-top:8px !important;
        }

        body.modo-microsoft .form-group.campo-microsoft{
            padding:5px !important;
            border-radius:10px !important;
        }

        body.modo-microsoft #tipo_item,
        body.modo-microsoft #cantidad_total,
        body.modo-microsoft #cantidad_en_uso,
        body.modo-microsoft #cantidad_disponible{
            font-size:13px !important;
        }

        .btn-row{
            gap:8px !important;
            margin-top:9px !important;
        }

        .btn{
            height:38px !important;
            border-radius:9px !important;
            font-size:12px !important;
        }

        .btn-delete{
            height:38px !important;
            margin-top:8px !important;
        }

        /* Forzar que en Microsoft no aparezcan campos de otros modos */
        body.modo-microsoft .campo-no-microsoft,
        body.modo-microsoft .campo-firewall:not(.campo-microsoft),
        body.modo-microsoft .campo-internet:not(.campo-microsoft),
        body.modo-microsoft .campo-otros:not(.campo-microsoft){
            display:none !important;
        }

        body.modo-microsoft .campo-microsoft{
            display:flex !important;
        }

    
        /* Quitar fondo/borde amarillo de los campos del maestro */
        body.modo-microsoft .form-group.campo-microsoft{
            background:transparent !important;
            border:0 !important;
            padding:0 !important;
            border-radius:0 !important;
        }

        body.modo-microsoft .form-group.campo-microsoft .form-control,
        body.modo-microsoft .form-group.campo-microsoft input,
        body.modo-microsoft .form-group.campo-microsoft select{
            background:#fff !important;
            border:1px solid #d7d7d7 !important;
            box-shadow:none !important;
        }

        body.modo-microsoft .form-group.campo-microsoft .form-control:focus,
        body.modo-microsoft .form-group.campo-microsoft input:focus,
        body.modo-microsoft .form-group.campo-microsoft select:focus{
            border-color:#ffc107 !important;
            box-shadow:0 0 0 3px rgba(255,193,7,.14) !important;
        }

        body.modo-microsoft #cantidad_disponible{
            background:#f8fafc !important;
        }

    
        /* Credenciales compactas */
        .cred-note{
            background:#f8fafc;
            border:1px solid #d1d5db;
            border-radius:9px;
            padding:8px 10px;
            margin-top:0 !important;
        }

        .cred-pass-box{
            display:flex;
            align-items:center;
            gap:6px;
            flex-wrap:wrap;
        }

        .cred-pass-value{
            display:none;
            max-width:260px;
            padding:5px 8px;
            border:1px solid #d1d5db;
            border-radius:8px;
            background:#fff;
            font-family:Consolas, monospace;
            font-size:12px;
            font-weight:900;
            color:#111;
            word-break:break-all;
        }

        .cred-mini-btn{
            border:0;
            border-radius:8px;
            background:#111;
            color:#fff;
            height:25px;
            padding:0 9px;
            font-size:10px;
            font-weight:900;
            text-transform:uppercase;
            cursor:pointer;
        }

        .cred-mini-btn.yellow{
            background:#ffc107;
            color:#111;
        }

        .cred-mini-btn.gray{
            background:#e5e7eb;
            color:#111;
        }

        .cred-pass-inline{
            display:inline-block;
            max-width:320px;
            font-family:Consolas, monospace;
            font-size:12px;
            font-weight:900;
            color:#111;
            word-break:break-all;
        }

    
        /* Credenciales solo dentro de Otros */
        body:not(.modo-otros) .campo-otros #credencial_usuario,
        body:not(.modo-otros) .campo-otros #credencial_clave,
        body:not(.modo-otros) .campo-otros #credencial_referencia{
            display:none !important;
        }

        .cred-note{
            background:#f8fafc;
            border:1px solid #d1d5db;
            border-radius:9px;
            padding:8px 10px;
            margin-top:0 !important;
        }

    
        /* Maestro simple para Credenciales / Otros */
        .campo-credencial{
            display:none !important;
        }

        body.modo-otros .campo-credencial{
            display:flex !important;
        }

        body.modo-otros .campo-no-credencial,
        body.modo-otros .campo-no-microsoft,
        body.modo-otros .section-title:not(.campo-credencial),
        body.modo-otros .form-group:not(.campo-credencial){
            display:none !important;
        }

        body.modo-otros .form-grid{
            gap:10px !important;
        }

        body.modo-otros .campo-credencial{
            flex-direction:column !important;
        }

        body.modo-otros #claveGuardadaAviso{
            display:none;
        }

        body.modo-otros #claveGuardadaAviso[style*="block"]{
            display:flex !important;
        }

    
        /* FIX: credenciales solo en el maestro Credenciales/Otros */
        .campo-credencial{
            display:none !important;
        }

        body.modo-otros .campo-credencial{
            display:flex !important;
        }

        body.modo-microsoft .campo-credencial,
        body.modo-firewall .campo-credencial,
        body.modo-internet .campo-credencial,
        body.modo-contratos .campo-credencial,
        body.modo-microsoft #claveGuardadaAviso,
        body.modo-firewall #claveGuardadaAviso,
        body.modo-internet #claveGuardadaAviso,
        body.modo-contratos #claveGuardadaAviso{
            display:none !important;
        }

        body.modo-otros .section-title.campo-credencial{
            display:block !important;
        }

        body.modo-otros .campo-credencial{
            flex-direction:column !important;
        }

    
        /* FIX DEFINITIVO: credenciales NO aparecen en Microsoft */
        .section-title.campo-credencial,
        .form-group.campo-credencial{
            display:none !important;
        }

        body.modo-otros .section-title.campo-credencial{
            display:block !important;
        }

        body.modo-otros .form-group.campo-credencial{
            display:flex !important;
            flex-direction:column !important;
        }

        body.modo-microsoft .section-title.campo-credencial,
        body.modo-microsoft .form-group.campo-credencial,
        body.modo-firewall .section-title.campo-credencial,
        body.modo-firewall .form-group.campo-credencial,
        body.modo-internet .section-title.campo-credencial,
        body.modo-internet .form-group.campo-credencial,
        body.modo-contratos .section-title.campo-credencial,
        body.modo-contratos .form-group.campo-credencial{
            display:none !important;
        }

    

        /* Documentos asociados a contratos */
        .td-docs{
            text-align:center !important;
            vertical-align:middle !important;
            width:68px;
        }
        .doc-icon-btn{
            position:relative;
            width:42px;
            height:42px;
            border-radius:10px;
            border:1px solid #d8d8d8;
            background:#fff;
            color:#111;
            display:inline-flex;
            align-items:center;
            justify-content:center;
            padding:4px;
            cursor:pointer;
            transition:.15s ease;
            box-shadow:0 2px 6px rgba(0,0,0,.08);
        }
        .doc-icon-btn:hover{
            transform:translateY(-1px);
            box-shadow:0 5px 12px rgba(0,0,0,.14);
            background:#fffdf5;
            border-color:#ffc107;
        }
        .doc-icon-btn.empty{
            background:#f9fafb;
            border-color:#d1d5db;
            opacity:.92;
        }
        .doc-icon-btn img{
            width:28px;
            height:28px;
            object-fit:contain;
            display:block;
        }
        .doc-icon-btn .doc-fallback{
            display:none;
            width:28px;
            height:28px;
            align-items:center;
            justify-content:center;
            font-size:25px;
            color:#dc2626;
        }
        .doc-count-badge{
            position:absolute;
            top:-7px;
            right:-7px;
            min-width:19px;
            height:19px;
            padding:0 5px;
            border-radius:999px;
            background:#111;
            color:#ffc107;
            font-size:10px;
            font-weight:900;
            line-height:19px;
            text-align:center;
            border:1px solid #ffc107;
        }
        .doc-count-badge.empty{
            background:#ffc107;
            color:#111;
            border-color:#111;
        }
        .row-internet-group td,
        .row-starlink-group td{
            background:#fff8df !important;
            cursor:pointer;
        }
        .row-internet-group b,
        .row-starlink-group b{
            display:flex;
            align-items:center;
            gap:7px;
        }
        .internet-detail-row td,
        .starlink-detail-row td{
            background:#fff !important;
            padding:10px 12px !important;
        }
        .internet-detail-box,
        .starlink-detail-box{
            display:grid;
            gap:8px;
            border:1px solid #f4d35e;
            border-radius:12px;
            background:#fffdf2;
            padding:10px;
        }
        .internet-location-item,
        .starlink-location-item{
            display:grid;
            grid-template-columns:minmax(0,1fr) auto;
            gap:10px;
            align-items:center;
            background:#fff;
            border:1px solid #e5e7eb;
            border-radius:10px;
            padding:9px 10px;
        }
        .internet-location-main,
        .starlink-location-main{
            border:0;
            background:transparent;
            text-align:left;
            padding:0;
            cursor:pointer;
            display:grid;
            gap:2px;
            font:inherit;
            color:#111;
        }
        .internet-location-main b,
        .starlink-location-main b{
            font-size:12px;
            font-weight:900;
        }
        .internet-location-main span,
        .starlink-location-main span{
            font-size:12px;
            font-weight:800;
            color:#333;
        }
        .internet-location-main small,
        .starlink-location-main small{
            font-size:10.5px;
            font-weight:800;
            color:#666;
        }
        .internet-location-actions,
        .starlink-location-actions{
            display:flex;
            align-items:center;
            justify-content:flex-end;
            gap:8px;
            flex-wrap:wrap;
        }
        .btn-validar-ubicacion{
            height:30px;
            border:1px solid #111;
            border-radius:999px;
            background:#111;
            color:#ffc107;
            padding:0 10px;
            font-size:10px;
            font-weight:900;
            text-transform:uppercase;
            cursor:pointer;
            display:inline-flex;
            align-items:center;
            gap:6px;
            white-space:nowrap;
        }
        .btn-validar-ubicacion:hover{
            background:#ffc107;
            color:#111;
        }
        .btn-subir-pago{
            height:30px;
            border:1px solid #16a34a;
            border-radius:999px;
            background:#dcfce7;
            color:#166534;
            padding:0 10px;
            font-size:10px;
            font-weight:900;
            text-transform:uppercase;
            cursor:pointer;
            display:inline-flex;
            align-items:center;
            gap:6px;
            white-space:nowrap;
        }
        .btn-subir-pago:hover{
            background:#16a34a;
            color:#fff;
        }
        .internet-modal-backdrop{
            position:fixed;
            inset:0;
            background:rgba(0,0,0,.55);
            z-index:999998;
            display:none;
            align-items:center;
            justify-content:center;
            padding:22px;
        }
        .internet-modal{
            width:min(920px,96vw);
            max-height:90vh;
            overflow:auto;
            background:#fff;
            border-radius:18px;
            border-top:6px solid #17a2b8;
            box-shadow:0 24px 70px rgba(0,0,0,.35);
            padding:22px;
            position:relative;
        }
        .internet-modal h2{
            margin:0 42px 6px 0;
            font-size:22px;
            font-weight:900;
            text-transform:uppercase;
            display:flex;
            align-items:center;
            gap:9px;
        }
        .internet-modal-sub{
            margin:0 0 16px;
            color:#666;
            font-size:12px;
            font-weight:800;
        }
        .internet-modal-list{
            display:grid;
            gap:10px;
        }
        .internet-modal-item{
            display:grid;
            grid-template-columns:minmax(0,1fr) auto;
            gap:12px;
            align-items:center;
            border:1px solid #e5e7eb;
            border-radius:14px;
            background:#fff;
            padding:12px;
        }
        .internet-modal-item:hover{
            background:#fffdf2;
            border-color:#fde68a;
        }
        .internet-modal-main{
            border:0;
            background:transparent;
            text-align:left;
            padding:0;
            color:#111;
            cursor:pointer;
            display:grid;
            gap:3px;
            font:inherit;
        }
        .internet-modal-main b{
            font-size:14px;
            font-weight:900;
        }
        .internet-modal-main span{
            font-size:12px;
            font-weight:850;
            color:#333;
        }
        .internet-modal-main small{
            font-size:11px;
            font-weight:800;
            color:#666;
            line-height:1.35;
        }
        .internet-doc-number{
            display:inline-flex;
            align-items:center;
            gap:6px;
            width:max-content;
            max-width:100%;
            border-radius:999px;
            background:#111;
            color:#ffc107;
            padding:5px 10px;
            font-size:11px;
            font-weight:900;
            text-transform:uppercase;
        }
        .internet-period-row{
            display:flex;
            align-items:center;
            gap:8px;
            flex-wrap:wrap;
        }
        .internet-period-badge{
            display:inline-flex;
            align-items:center;
            gap:6px;
            width:max-content;
            max-width:100%;
            border-radius:999px;
            background:#fff8df;
            color:#7c4a03;
            border:1px solid #fbbf24;
            padding:5px 10px;
            font-size:11px;
            font-weight:900;
            text-transform:uppercase;
        }
        .internet-files-inline{
            display:flex;
            gap:7px;
            flex-wrap:wrap;
            margin-top:5px;
        }
        .internet-file-pill{
            min-height:26px;
            border-radius:999px;
            border:1px solid #e5e7eb;
            background:#f9fafb;
            color:#111;
            text-decoration:none;
            padding:5px 9px;
            display:inline-flex;
            align-items:center;
            gap:6px;
            font-size:10.5px;
            font-weight:900;
            max-width:230px;
        }
        .internet-file-pill span{
            overflow:hidden;
            text-overflow:ellipsis;
            white-space:nowrap;
        }
        .internet-file-pill.pago{
            background:#dcfce7;
            border-color:#86efac;
            color:#166534;
        }
        .internet-file-pill.factura{
            background:#fff8df;
            border-color:#fde68a;
            color:#7c4a03;
        }
        .internet-modal-actions{
            display:flex;
            align-items:center;
            justify-content:flex-end;
            gap:8px;
            flex-wrap:wrap;
        }
        .btn-gestionar-archivos{
            height:34px;
            border:1px solid #111;
            border-radius:999px;
            background:#111;
            color:#ffc107;
            padding:0 12px;
            font-size:10.5px;
            font-weight:900;
            text-transform:uppercase;
            cursor:pointer;
            display:inline-flex;
            align-items:center;
            gap:7px;
            white-space:nowrap;
        }
        .btn-gestionar-archivos:hover{
            background:#ffc107;
            color:#111;
        }
        @media(max-width:760px){
            .internet-modal-item{grid-template-columns:1fr;}
            .internet-modal-actions{justify-content:flex-start;}
        }
        .ubicacion-modal-backdrop{
            position:fixed;
            inset:0;
            background:rgba(0,0,0,.62);
            z-index:1000000;
            display:none;
            align-items:center;
            justify-content:center;
            padding:22px;
        }
        .ubicacion-modal{
            width:min(520px,94vw);
            background:#fff;
            border-radius:18px;
            border-top:6px solid #ffc107;
            box-shadow:0 24px 70px rgba(0,0,0,.38);
            padding:22px;
            position:relative;
        }
        .ubicacion-modal h2{
            margin:0 42px 8px 0;
            font-size:20px;
            font-weight:900;
            text-transform:uppercase;
            display:flex;
            align-items:center;
            gap:9px;
        }
        .ubicacion-modal p{
            margin:0 0 16px;
            color:#666;
            font-size:12px;
            font-weight:800;
            line-height:1.45;
        }
        .ubicacion-modal label{
            display:block;
            margin:0 0 7px;
            font-size:11px;
            font-weight:900;
            text-transform:uppercase;
            color:#333;
        }
        .ubicacion-modal input{
            width:100%;
            height:44px;
            border:1px solid #d1d5db;
            border-radius:12px;
            padding:0 12px;
            font-size:13px;
            font-weight:850;
            outline:none;
            background:#fff;
        }
        .ubicacion-modal input:focus{
            border-color:#ffc107;
            box-shadow:0 0 0 4px rgba(255,193,7,.18);
        }
        .ubicacion-actions{
            display:flex;
            justify-content:flex-end;
            gap:10px;
            margin-top:16px;
            flex-wrap:wrap;
        }
        .ubicacion-actions .btn-cancelar{
            height:40px;
            border:0;
            border-radius:999px;
            background:#111;
            color:#fff;
            padding:0 16px;
            font-size:12px;
            font-weight:900;
            cursor:pointer;
        }
        .ubicacion-actions .btn-guardar{
            height:40px;
            border:0;
            border-radius:999px;
            background:#ffc107;
            color:#111;
            padding:0 16px;
            font-size:12px;
            font-weight:900;
            cursor:pointer;
        }
        .docs-modal-backdrop{
            position:fixed;
            inset:0;
            background:rgba(0,0,0,.55);
            z-index:999999;
            display:none;
            align-items:center;
            justify-content:center;
            padding:22px;
        }
        .docs-modal{
            width:min(820px,96vw);
            max-height:90vh;
            overflow:auto;
            background:#fff;
            border-radius:18px;
            border-top:6px solid #ffc107;
            box-shadow:0 24px 70px rgba(0,0,0,.35);
            padding:22px;
            position:relative;
        }
        .docs-modal h2{
            margin:0 40px 6px 0;
            font-size:22px;
            font-weight:900;
            text-transform:uppercase;
        }
        .docs-modal-sub{
            margin:0 0 16px;
            color:#555;
            font-size:13px;
            font-weight:800;
        }
        .docs-close{
            position:absolute;
            top:14px;
            right:14px;
            width:36px;
            height:36px;
            border:none;
            border-radius:999px;
            background:#111;
            color:#ffc107;
            font-weight:900;
            cursor:pointer;
        }
        .docs-list{
            display:grid;
            gap:10px;
            margin-bottom:18px;
        }
        .doc-row{
            border:1px solid #e5e7eb;
            border-radius:13px;
            background:#fafafa;
            padding:12px;
            display:grid;
            grid-template-columns:minmax(0,1fr) auto;
            gap:12px;
            align-items:center;
        }
        .doc-row-main{
            display:grid;
            gap:5px;
            min-width:0;
        }
        .doc-kind{
            width:max-content;
            max-width:100%;
            border-radius:999px;
            background:#111;
            color:#ffc107;
            padding:4px 9px;
            font-size:10px;
            font-weight:900;
            text-transform:uppercase;
        }
        .doc-row b{
            display:block;
            font-size:13px;
            font-weight:900;
            overflow:hidden;
            text-overflow:ellipsis;
            white-space:nowrap;
        }
        .doc-row small{
            display:block;
            margin-top:3px;
            color:#666;
            font-size:11px;
            font-weight:800;
        }
        .doc-actions{
            display:flex;
            gap:7px;
            align-items:center;
            flex-wrap:wrap;
            justify-content:flex-end;
        }
        .doc-mini-btn{
            height:31px;
            border-radius:8px;
            border:none;
            background:#111;
            color:#ffc107;
            font-weight:900;
            font-size:11px;
            padding:0 10px;
            text-decoration:none;
            display:inline-flex;
            align-items:center;
            gap:6px;
            cursor:pointer;
        }
        .doc-mini-btn.red{
            background:#fee2e2;
            color:#dc2626;
            border:1px solid #fecaca;
        }
        .docs-upload{
            border:1px solid #fde68a;
            background:#fffdf0;
            border-radius:14px;
            padding:14px;
        }
        .docs-upload-grid{
            display:grid;
            grid-template-columns:220px minmax(0,1fr) auto;
            gap:10px;
            align-items:end;
        }
        .docs-upload-grid .form-group{
            margin:0;
        }
        .docs-upload-btn{
            height:39px;
            border:none;
            border-radius:10px;
            background:#ffc107;
            color:#111;
            padding:0 16px;
            font-size:11px;
            font-weight:900;
            text-transform:uppercase;
            cursor:pointer;
            white-space:nowrap;
        }
        .docs-upload-btn:hover{
            filter:brightness(.96);
        }
        @media(max-width:760px){
            .doc-row{grid-template-columns:1fr;}
            .doc-actions{justify-content:flex-start;}
            .docs-upload-grid{grid-template-columns:1fr;}
        }

        /* ===== Mejora visual tabs del maestro/CRUD ===== */
        .form-panel .tipo-chip-row{
            display:grid !important;
            grid-template-columns:repeat(2, minmax(0, 1fr)) !important;
            gap:8px !important;
            margin:0 0 16px 0 !important;
            padding:8px !important;
            background:#f8f9fa !important;
            border:1px solid #e5e7eb !important;
            border-radius:18px !important;
            box-shadow:inset 0 1px 0 rgba(255,255,255,.8) !important;
        }

        .form-panel .tipo-chip{
            width:100% !important;
            min-width:0 !important;
            height:40px !important;
            padding:0 12px !important;
            border:1.5px solid #d6d6d6 !important;
            border-radius:999px !important;
            background:#fff !important;
            color:#111 !important;
            display:inline-flex !important;
            align-items:center !important;
            justify-content:flex-start !important;
            gap:8px !important;
            font-size:10.5px !important;
            font-weight:900 !important;
            line-height:1 !important;
            text-transform:uppercase !important;
            white-space:nowrap !important;
            overflow:hidden !important;
            text-overflow:ellipsis !important;
            box-shadow:0 2px 6px rgba(0,0,0,.05) !important;
            transition:all .16s ease !important;
        }

        .form-panel .tipo-chip i{
            width:22px !important;
            height:22px !important;
            min-width:22px !important;
            border-radius:999px !important;
            background:#f1f3f6 !important;
            color:#111 !important;
            display:inline-flex !important;
            align-items:center !important;
            justify-content:center !important;
            font-size:11px !important;
        }

        .form-panel .tipo-chip:hover{
            transform:translateY(-1px) !important;
            border-color:#ffc107 !important;
            box-shadow:0 6px 14px rgba(0,0,0,.09) !important;
            background:#fffdf3 !important;
        }

        .form-panel .tipo-chip.active{
            background:#111 !important;
            color:#ffc107 !important;
            border-color:#ffc107 !important;
            box-shadow:0 6px 16px rgba(0,0,0,.16) !important;
        }

        .form-panel .tipo-chip.active i{
            background:#ffc107 !important;
            color:#111 !important;
        }

        .form-panel .tipo-chip[data-modo-chip="otros"]{
            grid-column:1 / -1 !important;
            justify-content:center !important;
        }

        @media(max-width:760px){
            .form-panel .tipo-chip-row{
                grid-template-columns:1fr !important;
            }
            .form-panel .tipo-chip[data-modo-chip="otros"]{
                grid-column:auto !important;
            }
        }



        /* Permisos: soporte solo visualiza contratos/accesos, manteniendo el diseño del panel derecho */
        body.rol-soporte .form-panel{
            display:none !important;
        }
        body.rol-soporte .workspace{
            grid-template-columns:minmax(0,1fr) !important;
            max-width:1180px !important;
            margin:0 auto !important;
            width:100% !important;
        }
        body.rol-soporte .right-workspace{
            width:100% !important;
            max-width:100% !important;
        }
        body.rol-soporte .dashboard-total{
            grid-template-columns:1fr !important;
            width:100% !important;
        }
        body.rol-soporte .dashboard-total .quick-card{
            width:100% !important;
        }
        body.rol-soporte .content{
            padding-left:30px !important;
            padding-right:30px !important;
        }
        body.rol-soporte .dash-table tr{
            cursor:default !important;
        }
        body.rol-soporte .dash-table tr:hover td{
            background:transparent !important;
        }
        body.rol-soporte .doc-count-badge.empty{
            background:#f3f4f6 !important;
            color:#4b5563 !important;
            border-color:#d1d5db !important;
        }
        @media(max-width:1350px){
            body.rol-soporte .workspace{
                max-width:100% !important;
            }
        }

        /* Vista tipo maestro: el formulario se abre como modal, no como columna fija */
        body.rol-admin .workspace{
            grid-template-columns:minmax(0,1fr) !important;
            max-width:1600px;
            margin:0 auto;
            width:100%;
        }
        body.rol-admin .right-workspace{
            width:100%;
            max-width:100%;
        }
        body.rol-admin .dashboard-total{
            grid-template-columns:1fr !important;
            width:100%;
        }
        body.rol-admin .form-panel{
            display:none;
            position:fixed !important;
            left:50%;
            top:50%;
            transform:translate(-50%, -50%);
            z-index:10020;
            width:min(760px, calc(100vw - 42px));
            max-height:92vh;
            overflow:auto;
            border-radius:10px !important;
            box-shadow:0 24px 70px rgba(0,0,0,.38) !important;
            order:0 !important;
        }
        body.rol-admin .form-panel.open{
            display:block !important;
        }
        body.rol-admin.form-modal-open::before{
            content:"";
            position:fixed;
            inset:0;
            background:rgba(0,0,0,.58);
            z-index:10010;
        }
        .form-close-btn{
            width:38px;
            height:34px;
            border:0;
            border-radius:8px;
            background:#e5e7eb;
            color:#111;
            display:inline-flex;
            align-items:center;
            justify-content:center;
            cursor:pointer;
            font-size:14px;
            font-weight:900;
            flex:0 0 auto;
        }
        .form-close-btn:hover{
            background:#d1d5db;
        }
        .quick-tools{
            display:flex;
            align-items:center;
            gap:8px;
            margin-left:auto;
        }
        .quick-import-form{
            margin:0;
            display:inline-flex;
            align-items:center;
        }
        .quick-import-form input[type=file]{
            display:none;
        }
        .top-actions > .csv-import-form{
            display:none !important;
        }
        .quick-import-btn{
            height:30px;
            border-radius:8px;
            border:1px solid #d1d5db;
            background:#fff;
            color:#111;
            padding:0 10px;
            display:inline-flex;
            align-items:center;
            justify-content:center;
            gap:7px;
            font-size:10px;
            font-weight:900;
            text-transform:uppercase;
            cursor:pointer;
            white-space:nowrap;
        }
        .quick-import-btn.green{
            background:#dcfce7;
            color:#15803d;
            border-color:#86efac;
        }
        .quick-import-btn.yellow{
            background:#ffc107;
            color:#111;
            border-color:#ffc107;
        }
        #cardFirewall{
            display:none !important;
        }

        /* BUSCADOR GLOBAL DE CONTRATOS Y SERVICIOS */
        .contratos-search-panel{
            position:sticky;
            top:0;
            z-index:120;
            display:flex;
            align-items:center;
            gap:14px;
            margin:0 0 16px;
            padding:10px 12px;
            background:rgba(241,243,246,.96);
            backdrop-filter:blur(8px);
            border-radius:16px;
        }
        .contratos-search-box{
            position:relative;
            flex:1;
            min-width:260px;
        }
        .contratos-search-box > i{
            position:absolute;
            left:17px;
            top:50%;
            transform:translateY(-50%);
            color:#777;
            font-size:17px;
            pointer-events:none;
        }
        .contratos-search-box input{
            width:100%;
            height:48px;
            border:2px solid #111;
            border-radius:999px;
            background:#fff;
            padding:0 52px 0 47px;
            color:#111;
            font-size:13px;
            font-weight:800;
            outline:none;
            box-shadow:0 5px 16px rgba(0,0,0,.05);
        }
        .contratos-search-box input:focus{
            border-color:#ffc107;
            box-shadow:0 0 0 4px rgba(255,193,7,.18);
        }
        .contratos-search-clear{
            position:absolute;
            right:8px;
            top:50%;
            transform:translateY(-50%);
            width:34px;
            height:34px;
            border:0;
            border-radius:50%;
            background:#111;
            color:#ffc107;
            cursor:pointer;
            display:none;
            align-items:center;
            justify-content:center;
        }
        .contratos-search-clear.visible{display:inline-flex;}
        .contratos-search-status{
            min-width:190px;
            color:#555;
            font-size:11px;
            font-weight:900;
            text-align:right;
            text-transform:uppercase;
            line-height:1.3;
        }
        .contratos-search-empty{
            display:none;
            margin:-4px 0 16px;
            padding:16px 18px;
            border:2px dashed #b8b8b8;
            border-radius:14px;
            background:#fff;
            color:#555;
            font-size:13px;
            font-weight:900;
            text-align:center;
        }
        .contratos-search-empty.visible{display:block;}
        @media(max-width:760px){
            .contratos-search-panel{
                position:static;
                flex-direction:column;
                align-items:stretch;
            }
            .contratos-search-status{
                min-width:0;
                text-align:left;
                padding:0 8px;
            }
        }
        body.rol-admin .form-panel .panel-head{
            background:#111;
            color:#fff;
            border-top:5px solid var(--yellow);
            border-bottom:0;
        }
        body.rol-admin .form-panel .panel-title i{
            color:#fff;
        }
        body.rol-admin .form-panel .panel-sub{
            color:#e5e7eb;
        }
    </style>
</head>
<body class="modo-microsoft <?= $puedeEditarContratos ? 'rol-admin' : 'rol-soporte' ?>">
<?php include 'sidebar.php'; ?>

<div class="main-content">
    <div class="topbar">
        <div>
            <h1>Control de servicios TI</h1>
            <p>Vista general de licencias, firewall, internet, enlaces y contratos.</p>
        </div>
        <div class="top-actions">
            <?php if ($puedeEditarContratos): ?>
                <button type="button" class="top-pill yellow" onclick="nuevoContrato()"><i class="fas fa-plus"></i> Nuevo contrato</button>
                <form method="POST" enctype="multipart/form-data" class="csv-import-form">
                    <input type="hidden" name="accion" value="importar_contratos_csv">
                    <label class="top-pill yellow" for="csv_contratos"><i class="fas fa-file-arrow-up"></i> Importar CSV contratos</label>
                    <input type="file" name="csv_contratos" id="csv_contratos" accept=".csv,text/csv" onchange="if(confirm('¿Importar este CSV de contratos al sistema?')){this.form.submit();}else{this.value='';}">
                </form>
                <form method="POST" enctype="multipart/form-data" class="csv-import-form">
                    <input type="hidden" name="accion" value="importar_starlink_pdf">
                    <label class="top-pill yellow" for="starlink_pdfs"><i class="fas fa-satellite-dish"></i> Importar PDF Starlink</label>
                    <input type="file" name="starlink_pdfs[]" id="starlink_pdfs" accept="application/pdf,.pdf" multiple onchange="if(confirm('¿Importar automáticamente los PDF de Starlink seleccionados?')){this.form.submit();}else{this.value='';}">
                </form>
            <?php endif; ?>
            <a href="index.php" class="top-pill black"><i class="fas fa-house"></i> Inicio</a>
        </div>
    </div>

    <div class="content">
        <?php if ($alerta): ?>
            <div class="alerta-toast <?= $alerta_tipo === 'bad' ? 'bad' : '' ?>">
                <i class="fas <?= $alerta_tipo === 'bad' ? 'fa-triangle-exclamation' : 'fa-check-circle' ?>"></i>
                <?= h($alerta) ?>
            </div>
        <?php endif; ?>

        <section class="contratos-search-panel" aria-label="Buscador de contratos y servicios">
            <div class="contratos-search-box">
                <i class="fas fa-magnifying-glass"></i>
                <input
                    type="search"
                    id="buscadorGlobalContratos"
                    placeholder="Buscar contrato, proveedor, licencia, ubicación, plan o usuario..."
                    autocomplete="off"
                    oninput="filtrarVistaContratos()"
                    aria-label="Buscar contratos y servicios"
                >
                <button type="button" class="contratos-search-clear" id="limpiarBuscadorContratosBtn" onclick="limpiarBuscadorGlobalContratos()" title="Limpiar búsqueda">
                    <i class="fas fa-xmark"></i>
                </button>
            </div>
            <div class="contratos-search-status" id="resultadoBusquedaContratos">Mostrando todos los registros</div>
        </section>
        <div class="contratos-search-empty" id="sinResultadosContratos">
            <i class="fas fa-magnifying-glass"></i> No se encontraron contratos o servicios que coincidan con la búsqueda.
        </div>

        <section class="workspace">
<?php if ($puedeEditarContratos): ?>
<aside class="panel form-panel" id="formPanel">
                <div class="panel-head">
                    <h3 class="panel-title"><i class="fas fa-file-signature"></i> <span class="titulo-dinamico">Maestro</span></h3>
                    <span class="panel-sub" id="formModo">Nuevo</span>
                    <button type="button" class="form-close-btn" onclick="cerrarFormularioContrato()" title="Cerrar"><i class="fas fa-xmark"></i></button>
                </div>
                <div class="panel-body">
                    <form method="POST" enctype="multipart/form-data" id="formContrato">
                        <div class="tipo-chip-row">
                            <button type="button" class="tipo-chip active" data-modo-chip="microsoft" onclick="seleccionarTipoMaestro('microsoft')"><i class="fab fa-microsoft"></i> Microsoft</button>
                            <button type="button" class="tipo-chip" data-modo-chip="firewall" onclick="seleccionarTipoMaestro('firewall')"><i class="fas fa-shield-halved"></i> Firewall</button>
                            <button type="button" class="tipo-chip" data-modo-chip="internet" onclick="seleccionarTipoMaestro('internet')"><i class="fas fa-wifi"></i> Internet</button>
                            <button type="button" class="tipo-chip" data-modo-chip="contratos" onclick="seleccionarTipoMaestro('contratos')"><i class="fas fa-print"></i> Contratos</button>
                            <button type="button" class="tipo-chip" data-modo-chip="otros" onclick="seleccionarTipoMaestro('otros')"><i class="fas fa-folder"></i> Credenciales</button>
                        </div>
                        
                        <input type="hidden" name="accion" value="guardar_contrato">
                        <input type="hidden" name="id" id="id">
                        <input type="hidden" name="portal_url" id="portal_url">

                        <div class="form-grid">
                            <div class="section-title"><i class="fas fa-circle-info"></i> Información principal</div>
                            <div class="form-group span-2 campo-no-microsoft"><label id="labelNombre">Nombre del registro</label><input class="form-control" type="text" name="nombre" id="nombre" placeholder="Ej: Licencias con Teams, Firewall Casa Matriz, Internet Entel Talca..."></div>
                            <div class="form-group campo-no-microsoft"><label>Categoría</label><select class="form-control" name="categoria" id="categoria"><option value="">-- Seleccionar --</option><?php foreach ($categorias as $cat): ?><option value="<?= h($cat) ?>"><?= h($cat) ?></option><?php endforeach; ?></select></div>
                            <div class="form-group campo-no-credencial"><label>Proveedor / empresa</label><input class="form-control" type="text" name="proveedor" id="proveedor" placeholder="Ej: Microsoft, Dimacofi, Entel..."></div>
                            <div class="form-group campo-microsoft campo-firewall campo-internet campo-contratos campo-otros"><label id="labelTipoItem">Tipo / servicio</label>
                                <select class="form-control" name="tipo_item" id="tipo_item" onchange="sincronizarNombreMicrosoft()">
                                    <option value="">-- Seleccionar --</option>
                                    <?php foreach ($tiposItemContrato as $t): ?><option value="<?= h($t) ?>"><?= h($t) ?></option><?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group campo-microsoft campo-firewall campo-internet campo-contratos campo-otros"><label id="labelPlanServicio">Plan / detalle</label><input class="form-control" type="text" name="plan_servicio" id="plan_servicio" placeholder="Ej: Business Basic, fibra 600MB..." oninput="sincronizarNombreMicrosoft()"></div>
                            <div class="form-group campo-no-microsoft"><label id="labelSucursal">Sucursal / ubicación relacionada</label><input class="form-control" list="listaSucursales" name="sucursal" id="sucursal" placeholder="Todas / Casa Matriz / Talca / Casa particular..."></div>
                            <datalist id="listaSucursales"><?php foreach ($sucursales as $s): ?><option value="<?= h($s) ?>"><?php endforeach; ?></datalist>
                            <div class="form-group campo-no-microsoft"><label>Responsable interno</label><input class="form-control" type="text" name="responsable" id="responsable" placeholder="Ej: Soporte TI / nombre encargado"></div>

                            <div class="section-title"><i class="fas fa-calendar-days"></i> Fechas / periodo / valor</div>
                            <div class="form-group"><label>Fecha inicio</label><input class="form-control" type="date" name="fecha_inicio" id="fecha_inicio"></div>
                            <div class="form-group"><label>Fecha término / renovación</label><input class="form-control" type="date" name="fecha_termino" id="fecha_termino"></div>
                            <div class="form-group"><label>Monto</label><input class="form-control" type="number" step="1" name="monto" id="monto" placeholder="Ej: 2500000"></div>
                            <div class="form-group"><label>Periodo</label><select class="form-control" name="periodicidad" id="periodicidad"><?php foreach ($periodicidades as $p): ?><option value="<?= h($p) ?>"><?= h($p) ?></option><?php endforeach; ?></select></div>
                            <div class="form-group campo-microsoft"><label id="labelCantidadTotal">Total compradas</label><input class="form-control" type="number" step="1" name="cantidad_total" id="cantidad_total" placeholder="Ej: 60" oninput="calcularDisponibleMicrosoft()"></div>
                            <div class="form-group campo-microsoft"><label id="labelCantidadUso">En uso</label><input class="form-control" type="number" step="1" name="cantidad_en_uso" id="cantidad_en_uso" placeholder="Ej: 35" oninput="calcularDisponibleMicrosoft()"></div>
                            <div class="form-group campo-microsoft"><label id="labelCantidadDisponible">Disponibles</label><input class="form-control" type="number" step="1" name="cantidad_disponible" id="cantidad_disponible" placeholder="Ej: 25"></div>
                            <div class="form-group campo-contratos campo-otros"><label>Detalle cantidad</label><input class="form-control" type="text" name="cantidad" id="cantidad" placeholder="Ej: 150 licencias / 57 impresoras"></div>
                            <input type="hidden" name="estado" id="estado" value="Activo">


                            <div class="section-title campo-credencial"><i class="fas fa-key"></i> Credencial</div>
                            <div class="form-group campo-credencial"><label>Proveedor</label><input class="form-control" type="text" name="proveedor" id="proveedor_credencial" placeholder="Ej: Entel, Dimacofi, Microsoft"></div>
                            <div class="form-group campo-credencial"><label>URL</label><input class="form-control" type="url" name="portal_url" id="portal_url_credencial" placeholder="https://..."></div>
                            <div class="form-group campo-credencial"><label>Usuario / correo</label><input class="form-control" type="text" name="credencial_usuario" id="credencial_usuario" placeholder="usuario@proveedor.cl"></div>
                            <div class="form-group campo-credencial"><label>Contraseña</label><input class="form-control" type="text" name="credencial_clave" id="credencial_clave" placeholder="Contraseña guardada"></div>
                            <input type="hidden" name="credencial_referencia" id="credencial_referencia">
                            <div class="form-group span-2 campo-credencial" id="claveGuardadaAviso" style="display:none;">
                                <div class="small-note cred-note"><i class="fas fa-lock"></i> Este registro ya tiene contraseña guardada. Puedes modificarla y guardar para reemplazarla.</div>
                            </div>

                            <div class="section-title"><i class="fas fa-note-sticky"></i> Observaciones</div>
                            <div class="form-group span-2"><label>Detalle / notas importantes</label><textarea class="form-control" name="observaciones" id="observaciones" placeholder="Qué cubre, condiciones, renovación, cláusulas importantes, dónde se guarda la clave, etc."></textarea><div class="small-note">Recomendación: no guardar claves en texto plano. Deja referencia a KeePass/Bitwarden o al responsable.</div></div>
                        </div>

                        <div class="btn-row">
                            <button type="button" class="btn btn-clear" onclick="nuevoContrato()"><i class="fas fa-broom"></i> Limpiar</button>
                            <button type="submit" class="btn btn-save"><i class="fas fa-save"></i> Guardar</button>
                        </div>
                    </form>
                    <form method="POST" id="formEliminar" class="inline-delete" onsubmit="return confirm('¿Seguro que quieres eliminar este contrato?');">
                        <input type="hidden" name="accion" value="eliminar_contrato">
                        <input type="hidden" name="id" id="idEliminar">
                        <button type="submit" class="btn btn-delete" style="width:100%;margin-top:10px;"><i class="fas fa-trash"></i> Eliminar contrato</button>
                    </form>
                </div>
            </aside>
<?php endif; ?>

            <div class="right-workspace">
                <?php
                /* ==========================================================
                   LAS PESTAÑAS DE ESTA PÁGINA

                   Igual que en Control de compras: cada tarjeta se muestra de
                   a una. Para AGREGAR UNA SECCIÓN NUEVA son dos cosas:

                     1. Sumar una entrada acá abajo.
                     2. Que su <article class="quick-card"> tenga
                        data-modo="LA CLAVE".

                   La clave es el "modo" que ya usaba la página, así que al
                   pulsar la pestaña el formulario de la izquierda también se
                   pone en ese tipo.

                     clave     -> el data-modo de la tarjeta
                     titulo    -> lo que dice el botón
                     icono     -> ícono de Font Awesome
                     cantidad  -> el número del botón
                     ayuda     -> una línea en palabras simples
                     ocultar_si_vacio -> no mostrar la pestaña cuando no hay
                                         registros (Firewall venía así)
                   ========================================================== */
                $panelesContratos = [
                    'microsoft' => [
                        'titulo' => 'Microsoft 365',
                        'icono' => 'fab fa-microsoft',
                        'cantidad' => count($vistaRapida['licencias']),
                        'ayuda' => 'Licencias Microsoft: cuántas se compraron, cuántas se usan y cuándo vencen.',
                    ],
                    'contratos' => [
                        'titulo' => 'Impresoras',
                        'icono' => 'fas fa-print',
                        'cantidad' => count($vistaRapida['contratos']),
                        'ayuda' => 'Contratos de impresoras con su proveedor, vencimiento y PDF.',
                    ],
                    'internet' => [
                        'titulo' => 'Internet / enlaces',
                        'icono' => 'fas fa-wifi',
                        'cantidad' => count($vistaInternetAgrupada),
                        'ayuda' => 'Enlaces e internet por ubicación, con su plan y su contrato.',
                    ],
                    'firewall' => [
                        'titulo' => 'Firewall',
                        'icono' => 'fas fa-shield-halved',
                        'cantidad' => count($vistaRapida['firewall']),
                        'ayuda' => 'Equipos de firewall y sus licencias.',
                        'ocultar_si_vacio' => true,
                    ],
                    'otros' => [
                        'titulo' => 'Credenciales / Otros',
                        'icono' => 'fas fa-folder-open',
                        'cantidad' => count($vistaRapida['otros']),
                        'ayuda' => 'Accesos, portales y contraseñas que no caen en las otras.',
                    ],
                ];
                foreach ($panelesContratos as $clave => $panel) {
                    if (!empty($panel['ocultar_si_vacio']) && (int)$panel['cantidad'] === 0) {
                        unset($panelesContratos[$clave]);
                    }
                }
                $panelContratosInicial = (string)array_key_first($panelesContratos);
                $panelPedidoContratos = trim((string)($_GET['panel'] ?? ''));
                if ($panelPedidoContratos !== '' && isset($panelesContratos[$panelPedidoContratos])) {
                    $panelContratosInicial = $panelPedidoContratos;
                }
                ?>
                <nav class="pestanas" id="pestanasContratos" data-inicial="<?= h($panelContratosInicial) ?>">
                    <?php foreach ($panelesContratos as $clave => $panel): ?>
                        <button type="button" class="pestana" data-panel="<?= h($clave) ?>"
                            data-ayuda="<?= h($panel['ayuda'] ?? '') ?>"
                            title="<?= h($panel['ayuda'] ?? '') ?>"
                            onclick="mostrarPanelContratos('<?= h($clave) ?>')">
                            <i class="<?= h($panel['icono'] ?? 'fas fa-folder') ?>"></i> <?= h($panel['titulo']) ?>
                            <b><?= (int)($panel['cantidad'] ?? 0) ?></b>
                        </button>
                    <?php endforeach; ?>
                </nav>
                <p class="pestana-ayuda" id="pestanaAyudaContratos"></p>

                <section class="quick-dashboard dashboard-total">
                    <article class="quick-card" id="cardMicrosoft" data-modo="microsoft" onclick="seleccionarTipoMaestro('microsoft')">
                        <div class="quick-head">
                            <h3><i class="fab fa-microsoft"></i> Microsoft 365</h3>
                            <?php if ($puedeEditarContratos): ?>
                                <div class="quick-tools" onclick="event.stopPropagation();">
                                    <form method="POST" enctype="multipart/form-data" class="quick-import-form">
                                        <input type="hidden" name="accion" value="importar_microsoft_csv">
                                        <label class="quick-import-btn green" for="csv_microsoft_card"><i class="fas fa-file-csv"></i> Importar CSV</label>
                                        <input type="file" name="csv_microsoft" id="csv_microsoft_card" accept=".csv,text/csv" onchange="this.form.submit()">
                                    </form>
                                </div>
                            <?php endif; ?>
                            <span class="quick-count"><?= count($vistaRapida['licencias']) ?></span>
                        </div>
                        <div class="dash-table-wrap">
                            <?php if (empty($vistaRapida['licencias'])): ?>
                                <div class="quick-empty">Sin licencias registradas.</div>
                            <?php else: ?>
                                <table class="dash-table">
                                    <thead>
                                        <tr>
                                            <th>Licencia</th>
                                            <th>Compradas</th>
                                            <th>En uso</th>
                                            <th>Disponible</th>
                                            <th>Vence</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($vistaRapida['licencias'] as $c): ?>
                                            <?php $json = json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>
                                            <?php $nombreLicenciaVista = $c['tipo_item'] ?: ($c['nombre'] ?? 'Sin licencia'); ?>
                                            <tr onclick='event.stopPropagation(); editarContrato(<?= h($json) ?>, null)'>
                                                <td>
                                                    <b class="licencia-nombre-completa" title="<?= h($nombreLicenciaVista) ?>"><?= h($nombreLicenciaVista) ?></b>
                                                    <small><?= h($c['proveedor'] ?: 'Sin proveedor') ?></small>
                                                </td>
                                                <td><?= h(($c['cantidad_total'] !== null && $c['cantidad_total'] !== '') ? $c['cantidad_total'] : 'N/A') ?></td>
                                                <td><?= h(($c['cantidad_en_uso'] !== null && $c['cantidad_en_uso'] !== '') ? $c['cantidad_en_uso'] : 'N/A') ?></td>
                                                <td><?= h(($c['cantidad_disponible'] !== null && $c['cantidad_disponible'] !== '') ? $c['cantidad_disponible'] : 'N/A') ?></td>
                                                <td><?= h(fechaCL($c['fecha_termino'] ?? '')) ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            <?php endif; ?>
                        </div>
                    </article>

                    <article class="quick-card contratos" id="cardContratos" data-modo="contratos" onclick="seleccionarTipoMaestro('contratos')">
                        <div class="quick-head">
                            <h3><i class="fas fa-print"></i> Contratos de impresoras</h3>
                            <?php if ($puedeEditarContratos): ?>
                                <div class="quick-tools" onclick="event.stopPropagation();">
                                    <form method="POST" enctype="multipart/form-data" class="quick-import-form">
                                        <input type="hidden" name="accion" value="importar_contratos_csv">
                                        <label class="quick-import-btn yellow" for="csv_contratos_card"><i class="fas fa-file-arrow-up"></i> Importar CSV</label>
                                        <input type="file" name="csv_contratos" id="csv_contratos_card" accept=".csv,text/csv" onchange="if(confirm('Importar este CSV de contratos al sistema?')){this.form.submit();}else{this.value='';}">
                                    </form>
                                </div>
                            <?php endif; ?>
                            <span class="quick-count"><?= count($vistaRapida['contratos']) ?></span>
                        </div>
                        <div class="dash-table-wrap">
                            <?php if (empty($vistaRapida['contratos'])): ?>
                                <div class="quick-empty">Sin contratos de impresoras registrados.</div>
                            <?php else: ?>
                                <table class="dash-table">
                                    <thead>
                                        <tr>
                                            <th>Contrato</th>
                                            <th>Proveedor</th>
                                            <th>Vence / renueva</th>
                                            <th>Estado</th>
                                            <th class="td-docs">PDF</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($vistaRapida['contratos'] as $c): ?>
                                            <?php $json = json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>
                                            <?php $estadoTmp = estadoContrato($c['fecha_termino'] ?? '', $c['estado'] ?? 'Activo'); ?>
                                            <tr onclick='event.stopPropagation(); editarContrato(<?= h($json) ?>, null)'>
                                                <td>
                                                    <b><?= h($c['nombre'] ?? 'Sin nombre') ?></b>
                                                    <small><?= h($c['tipo_item'] ?: ($c['plan_servicio'] ?: 'Contrato')) ?></small>
                                                </td>
                                                <td><?= h($c['proveedor'] ?: 'N/A') ?></td>
                                                <td><?= h(fechaCL($c['fecha_termino'] ?? '')) ?></td>
                                                <td><?= h($estadoTmp) ?></td>
                                                <td class="td-docs">
                                                    <?php $docsCount = (int)($c['documentos_count'] ?? 0); ?>
                                                    <button type="button" class="doc-icon-btn <?= $docsCount > 0 ? '' : 'empty' ?>" title="<?= $docsCount > 0 ? 'Ver / descargar documentos' : ($puedeEditarContratos ? 'Subir documento PDF' : 'Sin documentos PDF') ?>" onclick='abrirDocumentosContrato(event, <?= (int)$c["id"] ?>, <?= h(json_encode($c["nombre"] ?? "Contrato", JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>)'>
                                                        <img src="img/icono_pdf_descarga.png" alt="PDF" onerror="this.style.display='none'; this.nextElementSibling.style.display='inline-flex';">
                                                        <i class="fas fa-file-pdf doc-fallback" aria-hidden="true"></i>
                                                        <span class="doc-count-badge <?= $docsCount > 0 ? '' : 'empty' ?>"><?= $docsCount > 0 ? $docsCount : ($puedeEditarContratos ? '+' : '0') ?></span>
                                                    </button>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            <?php endif; ?>
                        </div>
                    </article>

                    <?php /* Firewall solo aparece cuando hay algo registrado: su
                             pestaña se saca de la lista si está vacío. */ ?>
                    <article class="quick-card firewall" id="cardFirewall" data-modo="firewall" onclick="seleccionarTipoMaestro('firewall')">
                        <div class="quick-head">
                            <h3><i class="fas fa-shield-halved"></i> Firewall</h3>
                            <span class="quick-count"><?= count($vistaRapida['firewall']) ?></span>
                        </div>
                        <div class="dash-table-wrap">
                            <?php if (empty($vistaRapida['firewall'])): ?>
                                <div class="quick-empty">Sin firewall registrado.</div>
                            <?php else: ?>
                                <table class="dash-table">
                                    <thead>
                                        <tr>
                                            <th>Equipo / servicio</th>
                                            <th>Proveedor</th>
                                            <th>Sucursal</th>
                                            <th>Vence</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($vistaRapida['firewall'] as $c): ?>
                                            <?php $json = json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>
                                            <tr onclick='event.stopPropagation(); editarContrato(<?= h($json) ?>, null)'>
                                                <td>
                                                    <b><?= h($c['nombre'] ?? 'Sin nombre') ?></b>
                                                    <small><?= h($c['plan_servicio'] ?: ($c['tipo_item'] ?: 'Firewall')) ?></small>
                                                </td>
                                                <td><?= h($c['proveedor'] ?: 'N/A') ?></td>
                                                <td><?= h($c['sucursal'] ?: 'Todas') ?></td>
                                                <td><?= h(fechaCL($c['fecha_termino'] ?? '')) ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            <?php endif; ?>
                        </div>
                    </article>

                    <article class="quick-card internet" id="cardInternet" data-modo="internet" onclick="seleccionarTipoMaestro('internet')">
                        <div class="quick-head">
                            <h3><i class="fas fa-wifi"></i> Internet / enlaces</h3>
                            <?php if ($puedeEditarContratos): ?>
                                <div class="quick-tools" onclick="event.stopPropagation();">
                                    <form method="POST" enctype="multipart/form-data" class="quick-import-form">
                                        <input type="hidden" name="accion" value="importar_starlink_pdf">
                                        <label class="quick-import-btn yellow" for="starlink_pdfs_card"><i class="fas fa-satellite-dish"></i> Importar PDF Starlink</label>
                                        <input type="file" name="starlink_pdfs[]" id="starlink_pdfs_card" accept="application/pdf,.pdf" multiple onchange="if(confirm('Importar automaticamente los PDF de Starlink seleccionados?')){this.form.submit();}else{this.value='';}">
                                    </form>
                                </div>
                            <?php endif; ?>
                            <span class="quick-count"><?= count($vistaInternetAgrupada) ?></span>
                        </div>
                        <div class="dash-table-wrap">
                            <?php if (empty($vistaInternetAgrupada)): ?>
                                <div class="quick-empty">Sin internet o enlaces registrados.</div>
                            <?php else: ?>
                                <table class="dash-table">
                                    <thead>
                                        <tr>
                                            <th>Ubicación / punto</th>
                                            <th>Proveedor</th>
                                            <th>Plan</th>
                                            <th>Vence</th>
                                            <th class="td-docs">PDF</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($vistaInternetAgrupada as $idxInternet => $grupoInternet): ?>
                                            <?php
                                                $internetItems = $grupoInternet['items'] ?? [];
                                                $docsCountGrupo = (int)($grupoInternet['documentos_count'] ?? 0);
                                                $montoGrupo = (float)($grupoInternet['monto_total'] ?? 0);
                                            ?>
                                            <tr class="row-internet-group" onclick="abrirInternetGrupo(event, <?= (int)$idxInternet ?>)">
                                                <td>
                                                    <b><i class="fas <?= h($grupoInternet['icono'] ?? 'fa-wifi') ?>"></i> <?= h($grupoInternet['proveedor'] ?? 'Sin proveedor') ?></b>
                                                    <small><?= count($internetItems) ?> ubicación(es) / enlace(s)</small>
                                                </td>
                                                <td><?= h($grupoInternet['proveedor'] ?? 'N/A') ?></td>
                                                <td>
                                                    Ver ubicaciones y PDFs
                                                    <?php if ($montoGrupo > 0): ?>
                                                        <small>Total ref.: $<?= h(number_format($montoGrupo, 0, ',', '.')) ?></small>
                                                    <?php endif; ?>
                                                </td>
                                                <td><?= h(fechaCL($grupoInternet['fecha_termino'] ?? '')) ?></td>
                                                <td class="td-docs">
                                                    <button type="button" class="doc-icon-btn <?= $docsCountGrupo > 0 ? '' : 'empty' ?>" title="Ver ubicaciones de <?= h($grupoInternet['proveedor'] ?? 'Internet') ?>" onclick="abrirInternetGrupo(event, <?= (int)$idxInternet ?>)">
                                                        <i class="fas fa-chevron-down doc-fallback" aria-hidden="true" style="display:inline-flex;"></i>
                                                        <span class="doc-count-badge <?= $docsCountGrupo > 0 ? '' : 'empty' ?>"><?= $docsCountGrupo > 0 ? $docsCountGrupo : count($internetItems) ?></span>
                                                    </button>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            <?php endif; ?>
                        </div>
                    </article>

                    <article class="quick-card otros" id="cardOtros" data-modo="otros" onclick="seleccionarTipoMaestro('otros')">
                        <div class="quick-head">
                            <h3><i class="fas fa-folder-open"></i> Credenciales / Otros</h3>
                            <span class="quick-count"><?= count($vistaRapida['otros']) ?></span>
                        </div>
                        <div class="dash-table-wrap">
                            <?php if (empty($vistaRapida['otros'])): ?>
                                <div class="quick-empty">Sin credenciales u otros registros.</div>
                            <?php else: ?>
                                <table class="dash-table">
                                    <thead>
                                        <tr>
                                            <th>Proveedor</th>
                                            <th>URL</th>
                                            <th>Usuario / correo</th>
                                            <th>Contraseña</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($vistaRapida['otros'] as $c): ?>
                                            <?php
                                                $cJson = $c;
                                                if (!$puedeEditarContratos) {
                                                    unset($cJson['credencial_clave_visible']);
                                                }
                                                $json = json_encode($cJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                                            ?>
                                            <tr onclick='event.stopPropagation(); editarContrato(<?= h($json) ?>, null)'>
                                                <td><b><?= h($c['proveedor'] ?: ($c['nombre'] ?? 'Sin proveedor')) ?></b><small>Credencial</small></td>
                                                <td><?= h($c['portal_url'] ?: 'Sin URL') ?></td>
                                                <td><?= h($c['credencial_usuario'] ?: 'Sin usuario') ?></td>
                                                <td>
                                                    <?php if (!empty($c['credencial_tiene_clave']) && $c['credencial_tiene_clave'] === '1'): ?>
                                                        <?php if ($puedeEditarContratos): ?>
                                                            <span class="cred-pass-inline"><?= h($c['credencial_clave_visible'] ?: 'No se pudo leer') ?></span>
                                                        <?php else: ?>
                                                            Guardada
                                                        <?php endif; ?>
                                                    <?php else: ?>
                                                        Sin clave
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            <?php endif; ?>
                        </div>
                    </article>
                </section>


            </div>
        </section>
    </div>
</div>

<div class="internet-modal-backdrop" id="modalInternetGrupo" onclick="cerrarInternetGrupo(event)">
    <div class="internet-modal" onclick="event.stopPropagation();">
        <button type="button" class="docs-close" onclick="cerrarInternetGrupo()"><i class="fas fa-xmark"></i></button>
        <h2 id="internetGrupoTitulo"><i class="fas fa-wifi"></i> Internet / enlaces</h2>
        <p class="internet-modal-sub" id="internetGrupoSubtitulo">Ubicaciones y documentos asociados</p>
        <div class="internet-modal-list" id="internetGrupoLista"></div>
    </div>
</div>

<div class="ubicacion-modal-backdrop" id="modalUbicacionStarlink" onclick="cerrarModalUbicacionStarlink(event)">
    <div class="ubicacion-modal" onclick="event.stopPropagation();">
        <button type="button" class="docs-close" onclick="cerrarModalUbicacionStarlink()"><i class="fas fa-xmark"></i></button>
        <h2><i class="fas fa-location-dot"></i> Validar ubicación</h2>
        <p>Ingresa la ubicación real del punto/antena Starlink. Puede ser una sucursal, casa, faena o referencia interna.</p>
        <input type="hidden" id="ubicacionStarlinkContratoId">
        <label for="ubicacionStarlinkInput">Ubicación / punto / antena</label>
        <input type="text" id="ubicacionStarlinkInput" placeholder="Ej: Casa gerente / Antena Valle Grande / Faena Antofagasta">
        <div class="ubicacion-actions">
            <button type="button" class="btn-cancelar" onclick="cerrarModalUbicacionStarlink()">Cancelar</button>
            <button type="button" class="btn-guardar" onclick="guardarUbicacionStarlink()">Guardar ubicación</button>
        </div>
    </div>
</div>

<div class="docs-modal-backdrop" id="modalDocsContrato" onclick="cerrarDocumentosContrato(event)">
    <div class="docs-modal" onclick="event.stopPropagation();">
        <button type="button" class="docs-close" onclick="cerrarDocumentosContrato()"><i class="fas fa-xmark"></i></button>
        <h2><i class="fas fa-file-pdf"></i> Documentos asociados</h2>
        <p class="docs-modal-sub" id="docsContratoTitulo">Contrato seleccionado</p>
        <div class="docs-list" id="docsContratoLista"></div>

        <?php if ($puedeEditarContratos): ?>
        <form method="POST" enctype="multipart/form-data" class="docs-upload">
            <input type="hidden" name="accion" value="subir_documento_contrato">
            <input type="hidden" name="contrato_id" id="docsContratoId">
            <input type="hidden" name="nombre_documento" id="docsNombreDocumento">
            <input type="hidden" name="observacion_documento" id="docsObservacionDocumento">
            <div class="section-title" style="margin:0 0 12px;"><i class="fas fa-cloud-arrow-up"></i> Agregar archivo asociado</div>
            <div class="docs-upload-grid">
                <div class="form-group">
                    <label>Archivo asociado</label>
                    <select class="form-control" name="tipo_documento" id="docsTipoDocumento">
                        <option value="Factura">Factura</option>
                        <option value="Comprobante de pago">Comprobante de pago</option>
                        <option value="Respaldo de pago">Respaldo de pago</option>
                        <option value="Contrato principal">Contrato principal</option>
                        <option value="Anexo">Anexo</option>
                        <option value="Renovación">Renovación</option>
                        <option value="Orden de compra">Orden de compra</option>
                        <option value="Otro">Otro</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>PDF</label>
                    <input class="form-control" type="file" name="documento_pdf" accept="application/pdf,.pdf" required>
                </div>
                <button type="submit" class="docs-upload-btn"><i class="fas fa-upload"></i> Subir</button>
            </div>
        </form>
        <?php endif; ?>
    </div>
</div>


<script>

const puedeEditarContratos = <?= $puedeEditarContratos ? 'true' : 'false' ?>;
let modoMaestroActual = 'microsoft';

function filtrarVistaContratos(){
    const input = document.getElementById('buscadorGlobalContratos');
    const estado = document.getElementById('resultadoBusquedaContratos');
    const vacio = document.getElementById('sinResultadosContratos');
    const btnLimpiar = document.getElementById('limpiarBuscadorContratosBtn');
    if(!input) return;

    const consulta = normalizar(input.value);
    let filasTotales = 0;
    let filasVisibles = 0;
    let seccionesVisibles = 0;

    document.querySelectorAll('.dashboard-total .quick-card').forEach(card => {
        // Firewall está oculto de forma permanente en esta vista.
        if(card.id === 'cardFirewall') return;

        const titulo = normalizar(card.querySelector('.quick-head h3')?.innerText || '');
        const filas = Array.from(card.querySelectorAll('tbody tr'));
        let coincidenciasCard = 0;

        filas.forEach(fila => {
            filasTotales++;
            const textoFila = normalizar(`${fila.dataset.search || ''} ${fila.innerText || ''}`);
            const coincide = !consulta || titulo.includes(consulta) || textoFila.includes(consulta);
            fila.style.display = coincide ? '' : 'none';
            if(coincide){
                coincidenciasCard++;
                filasVisibles++;
            }
        });

        let mostrarCard;
        if(filas.length > 0){
            mostrarCard = !consulta || coincidenciasCard > 0 || titulo.includes(consulta);
        }else{
            const textoCard = normalizar(card.innerText || '');
            mostrarCard = !consulta || titulo.includes(consulta) || textoCard.includes(consulta);
        }

        card.style.display = mostrarCard ? '' : 'none';
        if(mostrarCard) seccionesVisibles++;
    });

    if(btnLimpiar){
        btnLimpiar.classList.toggle('visible', consulta !== '');
    }

    if(estado){
        estado.textContent = consulta
            ? `${filasVisibles} resultado${filasVisibles === 1 ? '' : 's'} en ${seccionesVisibles} sección${seccionesVisibles === 1 ? '' : 'es'}`
            : `Mostrando ${filasTotales} registro${filasTotales === 1 ? '' : 's'}`;
    }

    if(vacio){
        vacio.classList.toggle('visible', consulta !== '' && seccionesVisibles === 0);
    }
}

function limpiarBuscadorGlobalContratos(){
    const input = document.getElementById('buscadorGlobalContratos');
    if(!input) return;
    input.value = '';
    filtrarVistaContratos();
    input.focus();
}

document.addEventListener('keydown', function(event){
    if((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k'){
        event.preventDefault();
        const input = document.getElementById('buscadorGlobalContratos');
        if(input){
            input.focus();
            input.select();
        }
    }
    if(event.key === 'Escape'){
        const input = document.getElementById('buscadorGlobalContratos');
        if(input && document.activeElement === input && input.value){
            limpiarBuscadorGlobalContratos();
        }
    }
});

document.addEventListener('DOMContentLoaded', filtrarVistaContratos);

const documentosPorContrato = <?= json_encode($documentosContratos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
const gruposInternetDetalle = <?= json_encode($vistaInternetAgrupada, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;

function toggleInternetGrupo(id){
    const row = document.getElementById(id);
    if(!row) return;
    row.style.display = row.style.display === 'none' || row.style.display === '' ? 'table-row' : 'none';
}

function toggleStarlinkGrupo(id){
    toggleInternetGrupo(id);
}

function validarUbicacionStarlink(event, contratoId, ubicacionActual){
    if(event) event.stopPropagation();
    if(!puedeEditarContratos) return;

    const actual = (ubicacionActual && ubicacionActual !== 'General / Por validar') ? ubicacionActual : '';
    const modal = document.getElementById('modalUbicacionStarlink');
    const inputId = document.getElementById('ubicacionStarlinkContratoId');
    const inputUbicacion = document.getElementById('ubicacionStarlinkInput');
    if(!modal || !inputId || !inputUbicacion) return;

    inputId.value = contratoId || '';
    inputUbicacion.value = actual;
    modal.style.display = 'flex';

    setTimeout(() => {
        inputUbicacion.focus();
        inputUbicacion.select();
    }, 80);
}

function cerrarModalUbicacionStarlink(event){
    if(event && event.target && event.target.id !== 'modalUbicacionStarlink') return;
    const modal = document.getElementById('modalUbicacionStarlink');
    if(modal) modal.style.display = 'none';
}

async function guardarUbicacionStarlink(){
    const inputId = document.getElementById('ubicacionStarlinkContratoId');
    const inputUbicacion = document.getElementById('ubicacionStarlinkInput');
    if(!inputId || !inputUbicacion) return;

    const contratoId = parseInt(inputId.value || '0', 10);
    const ubicacion = inputUbicacion.value || '';

    const limpia = ubicacion.trim();
    if(!contratoId){
        alert('No se encontró el registro Starlink para validar.');
        return;
    }
    if(!limpia){
        alert('Debes ingresar una ubicación para validar.');
        inputUbicacion.focus();
        return;
    }

    const formData = new FormData();
    formData.append('accion', 'validar_ubicacion_starlink_ajax');
    formData.append('contrato_id', contratoId);
    formData.append('ubicacion_starlink', limpia);

    try{
        const resp = await fetch('contratos.php', {
            method: 'POST',
            body: formData,
            headers: {'Accept': 'application/json'}
        });
        const data = await resp.json().catch(() => ({}));

        if(!resp.ok || !data.ok){
            alert(data.error || 'No se pudo validar la ubicación Starlink.');
            return;
        }

        location.reload();
    }catch(e){
        alert('No se pudo conectar con contratos.php para validar la ubicación.');
    }
}

async function obtenerClaveCredencial(id){
    if(!puedeEditarContratos) return '';

    const box = document.getElementById('credPass' + id);
    if(box && box.dataset.clave) return box.dataset.clave;

    const resp = await fetch(`contratos.php?accion=ver_clave_credencial&id=${encodeURIComponent(id)}`, {
        headers: {'Accept': 'application/json'}
    });
    const data = await resp.json().catch(() => ({}));

    if(!resp.ok || !data.ok){
        alert(data.error || 'No se pudo leer la contraseña.');
        return '';
    }

    if(box) box.dataset.clave = data.clave || '';
    return data.clave || '';
}

async function verClaveCredencial(id){
    const box = document.getElementById('credPass' + id);
    if(!box) return;

    const clave = await obtenerClaveCredencial(id);
    if(!clave) return;

    box.textContent = clave;
    box.style.display = 'inline-flex';
}

function ocultarClaveCredencial(id){
    const box = document.getElementById('credPass' + id);
    if(!box) return;
    box.textContent = '';
    box.style.display = 'none';
}

async function copiarClaveCredencial(id){
    const clave = await obtenerClaveCredencial(id);
    if(!clave) return;

    if(navigator.clipboard && window.isSecureContext){
        await navigator.clipboard.writeText(clave);
        alert('Contraseña copiada.');
        return;
    }

    const temp = document.createElement('textarea');
    temp.value = clave;
    temp.style.position = 'fixed';
    temp.style.left = '-9999px';
    document.body.appendChild(temp);
    temp.focus();
    temp.select();
    document.execCommand('copy');
    temp.remove();
    alert('Contraseña copiada.');
}

function escapeHtmlDocs(valor){
    return String(valor ?? '').replace(/[&<>'"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#039;','"':'&quot;'}[c]));
}

function formatoMontoInternet(valor){
    const num = Number(valor || 0);
    if(!Number.isFinite(num) || num <= 0) return '';
    return '$' + Math.round(num).toLocaleString('es-CL');
}

function fechaInternet(valor){
    const txt = String(valor || '').trim();
    if(!txt || txt === '0000-00-00') return 'Sin fecha';
    const partes = txt.split('-');
    if(partes.length === 3) return `${partes[2]}-${partes[1]}-${partes[0]}`;
    return txt;
}

function itemInternet(grupoIndex, itemIndex){
    const grupo = gruposInternetDetalle[grupoIndex] || {};
    const items = Array.isArray(grupo.items) ? grupo.items : [];
    return items[itemIndex] || null;
}

function esItemStarlink(item){
    const texto = `${item?.proveedor || ''} ${item?.nombre || ''} ${item?.tipo_item || ''} ${item?.plan_servicio || ''}`.toLowerCase();
    return texto.includes('starlink');
}

function docsDeContratoInternet(item){
    if(!item || !item.id) return [];
    return documentosPorContrato[String(item.id)] || documentosPorContrato[item.id] || [];
}

function numeroDocumentoInternet(item, docs){
    const partes = [
        item?.nombre || '',
        item?.plan_servicio || '',
        item?.observaciones || '',
        ...(Array.isArray(docs) ? docs.flatMap(doc => [
            doc?.nombre_documento || '',
            doc?.tipo_documento || '',
            doc?.observacion || ''
        ]) : [])
    ].join(' ');

    const patrones = [
        /FC\s*([0-9]{4,})/i,
        /Factura\s*(?:Starlink)?\s*N[°º]?\s*([0-9]{4,})/i,
        /N[°º]?\s*([0-9]{4,})/i
    ];

    for(const patron of patrones){
        const match = partes.match(patron);
        if(match && match[1]) return 'Documento N° ' + match[1];
    }

    return item?.id ? 'Registro #' + item.id : 'Documento sin número';
}

function mesNombreInternet(mes){
    const nombres = ['Enero','Febrero','Marzo','Abril','Mayo','Junio','Julio','Agosto','Septiembre','Octubre','Noviembre','Diciembre'];
    const idx = Number(mes) - 1;
    return nombres[idx] || '';
}

function periodoDesdeFechaInternet(fecha){
    const txt = String(fecha || '').trim();
    if(!txt || txt === '0000-00-00') return '';
    const iso = txt.match(/^([0-9]{4})-([0-9]{2})-[0-9]{2}$/);
    if(iso) return `${mesNombreInternet(iso[2])} ${iso[1]}`.trim();
    const cl = txt.match(/^[0-9]{1,2}[\/-]([0-9]{1,2})[\/-]([0-9]{4})$/);
    if(cl) return `${mesNombreInternet(cl[1])} ${cl[2]}`.trim();
    return '';
}

function valorPeriodoDesdeFechaInternet(fecha){
    const txt = String(fecha || '').trim();
    if(!txt || txt === '0000-00-00') return 0;
    const iso = txt.match(/^([0-9]{4})-([0-9]{2})-[0-9]{2}$/);
    if(iso) return (Number(iso[1]) * 100) + Number(iso[2]);
    const cl = txt.match(/^[0-9]{1,2}[\/-]([0-9]{1,2})[\/-]([0-9]{4})$/);
    if(cl) return (Number(cl[2]) * 100) + Number(cl[1]);
    return 0;
}

function textoPeriodoInternet(item, docs){
    return [
        item?.nombre || '',
        item?.observaciones || '',
        item?.ubicacion_archivo || '',
        ...(Array.isArray(docs) ? docs.flatMap(doc => [
            doc?.nombre_documento || '',
            doc?.observacion || '',
            doc?.archivo_pdf || ''
        ]) : [])
    ].join(' ');
}

function periodoFacturaInternet(item, docs){
    const desdeFecha = periodoDesdeFechaInternet(item?.fecha_inicio);
    if(desdeFecha) return desdeFecha;

    const texto = textoPeriodoInternet(item, docs);

    const mesTexto = texto.match(/\b(Enero|Febrero|Marzo|Abril|Mayo|Junio|Julio|Agosto|Septiembre|Octubre|Noviembre|Diciembre)\s+(20[0-9]{2})\b/i);
    if(mesTexto) {
        const nombre = mesTexto[1].charAt(0).toUpperCase() + mesTexto[1].slice(1).toLowerCase();
        return `${nombre} ${mesTexto[2]}`;
    }

    const fechaCompleta = texto.match(/(?:^|[^0-9])([0-9]{1,2})[\/-]([0-9]{1,2})[\/-](20[0-9]{2})(?:[^0-9]|$)/);
    if(fechaCompleta) return `${mesNombreInternet(fechaCompleta[2])} ${fechaCompleta[3]}`.trim();

    const mesAno = texto.match(/(?:^|[^0-9])([0-9]{1,2})[\/-](20[0-9]{2})(?:[^0-9]|$)/);
    if(mesAno) return `${mesNombreInternet(mesAno[1])} ${mesAno[2]}`.trim();

    return 'Mes por validar';
}

function valorPeriodoFacturaInternet(item, docs){
    const desdeFecha = valorPeriodoDesdeFechaInternet(item?.fecha_inicio);
    if(desdeFecha) return desdeFecha;

    const texto = textoPeriodoInternet(item, docs);
    const meses = {
        enero: 1,
        febrero: 2,
        marzo: 3,
        abril: 4,
        mayo: 5,
        junio: 6,
        julio: 7,
        agosto: 8,
        septiembre: 9,
        octubre: 10,
        noviembre: 11,
        diciembre: 12
    };

    const mesTexto = texto.match(/\b(Enero|Febrero|Marzo|Abril|Mayo|Junio|Julio|Agosto|Septiembre|Octubre|Noviembre|Diciembre)\s+(20[0-9]{2})\b/i);
    if(mesTexto) return (Number(mesTexto[2]) * 100) + (meses[mesTexto[1].toLowerCase()] || 0);

    const fechaCompleta = texto.match(/(?:^|[^0-9])([0-9]{1,2})[\/-]([0-9]{1,2})[\/-](20[0-9]{2})(?:[^0-9]|$)/);
    if(fechaCompleta) return (Number(fechaCompleta[3]) * 100) + Number(fechaCompleta[2]);

    const mesAno = texto.match(/(?:^|[^0-9])([0-9]{1,2})[\/-](20[0-9]{2})(?:[^0-9]|$)/);
    if(mesAno) return (Number(mesAno[2]) * 100) + Number(mesAno[1]);

    return 0;
}

function tipoArchivoInternet(doc){
    const texto = `${doc?.tipo_documento || ''} ${doc?.nombre_documento || ''} ${doc?.observacion || ''}`.toLowerCase();
    if(texto.includes('pago') || texto.includes('comprobante')){
        return {label:'Pago', className:'pago', icon:'fa-receipt'};
    }
    if(texto.includes('factura')){
        return {label:'Factura', className:'factura', icon:'fa-file-invoice'};
    }
    return {
        label: doc?.tipo_documento || doc?.nombre_documento || 'PDF',
        className: '',
        icon: 'fa-file-pdf'
    };
}

function opcionesTipoDocumento(modo){
    if(modo === 'starlink'){
        return [
            {value:'Factura', label:'Factura'},
            {value:'Comprobante de pago', label:'Pago'}
        ];
    }

    return [
        {value:'Factura', label:'Factura'},
        {value:'Comprobante de pago', label:'Comprobante de pago'},
        {value:'Respaldo de pago', label:'Respaldo de pago'},
        {value:'Contrato principal', label:'Contrato principal'},
        {value:'Anexo', label:'Anexo'},
        {value:'Renovación', label:'Renovación'},
        {value:'Orden de compra', label:'Orden de compra'},
        {value:'Otro', label:'Otro'}
    ];
}

function cargarOpcionesTipoDocumento(select, modo, valorActual){
    if(!select) return;
    const opciones = opcionesTipoDocumento(modo);
    select.innerHTML = opciones.map(op => `<option value="${escapeHtmlDocs(op.value)}">${escapeHtmlDocs(op.label)}</option>`).join('');

    const valorExiste = opciones.some(op => op.value === valorActual);
    select.value = valorExiste ? valorActual : opciones[0].value;
}

function editarInternetItem(event, grupoIndex, itemIndex){
    if(event) event.stopPropagation();
    const item = itemInternet(grupoIndex, itemIndex);
    if(item) editarContrato(item, null);
}

function abrirDocsInternetItem(event, grupoIndex, itemIndex){
    if(event) event.stopPropagation();
    const item = itemInternet(grupoIndex, itemIndex);
    if(!item) return;
    const docs = docsDeContratoInternet(item);
    const tieneFactura = docs.some(doc => tipoArchivoInternet(doc).className === 'factura');
    const tienePago = docs.some(doc => tipoArchivoInternet(doc).className === 'pago');
    const titulo = `${numeroDocumentoInternet(item, docs)} · ${periodoFacturaInternet(item, docs)} · ${item.sucursal || 'Sin ubicación'}`;

    abrirDocumentosContrato(event, item.id, titulo, {
        tipo: tieneFactura && !tienePago ? 'Comprobante de pago' : 'Factura',
        modo_documento: esItemStarlink(item) ? 'starlink' : 'general'
    });
}

function subirPagoInternetItem(event, grupoIndex, itemIndex){
    if(event) event.stopPropagation();
    const item = itemInternet(grupoIndex, itemIndex);
    if(!item) return;

    abrirDocumentosContrato(event, item.id, item.nombre || 'Internet', {
        tipo: 'Comprobante de pago',
        nombre: 'Comprobante de pago - ' + (item.nombre || item.sucursal || 'Internet'),
        observacion: 'Comprobante de pago asociado a la factura/servicio.',
        modo_documento: esItemStarlink(item) ? 'starlink' : 'general'
    });
}

function validarInternetItemStarlink(event, grupoIndex, itemIndex){
    if(event) event.stopPropagation();
    const item = itemInternet(grupoIndex, itemIndex);
    if(!item) return;
    validarUbicacionStarlink(event, item.id, item.sucursal || '');
}

function abrirInternetGrupo(event, grupoIndex){
    if(event) event.stopPropagation();

    const grupo = gruposInternetDetalle[grupoIndex] || {};
    const items = Array.isArray(grupo.items) ? grupo.items : [];
    const modal = document.getElementById('modalInternetGrupo');
    const titulo = document.getElementById('internetGrupoTitulo');
    const subtitulo = document.getElementById('internetGrupoSubtitulo');
    const lista = document.getElementById('internetGrupoLista');
    if(!modal || !titulo || !subtitulo || !lista) return;

    const proveedor = grupo.proveedor || 'Internet / enlaces';
    const icono = grupo.icono || 'fa-wifi';
    const docsTotal = Number(grupo.documentos_count || 0);

    titulo.innerHTML = `<i class="fas ${escapeHtmlDocs(icono)}"></i> ${escapeHtmlDocs(proveedor)}`;
    subtitulo.textContent = `${items.length} ubicación(es) / enlace(s) · ${docsTotal} PDF(s) asociado(s)`;

    if(!items.length){
        lista.innerHTML = '<div class="quick-empty" style="border:1px dashed #d1d5db;border-radius:12px;">Sin ubicaciones registradas.</div>';
    }else{
        const itemsOrdenados = items.map((item, idx) => {
            const docsLista = docsDeContratoInternet(item);
            return {
                item,
                idx,
                docsLista,
                periodoValor: valorPeriodoFacturaInternet(item, docsLista)
            };
        }).sort((a, b) => {
            if(b.periodoValor !== a.periodoValor) return b.periodoValor - a.periodoValor;
            return Number(b.item?.id || 0) - Number(a.item?.id || 0);
        });

        lista.innerHTML = itemsOrdenados.map(({item, idx, docsLista}) => {
            const ubicacion = escapeHtmlDocs(item.sucursal || 'Sin ubicación');
            const plan = escapeHtmlDocs(item.plan_servicio || item.nombre || 'Internet');
            const tipo = escapeHtmlDocs(item.tipo_item || 'Internet / enlace');
            const monto = formatoMontoInternet(item.monto);
            const vence = fechaInternet(item.fecha_termino);
            const docNumber = escapeHtmlDocs(numeroDocumentoInternet(item, docsLista));
            const periodo = escapeHtmlDocs(periodoFacturaInternet(item, docsLista));
            const detalle = `${tipo}${monto ? ' · ' + monto : ''}${vence !== 'Sin fecha' ? ' · vence ' + escapeHtmlDocs(vence) : ''}`;
            const archivosHtml = docsLista.length
                ? `<div class="internet-files-inline">${docsLista.map(doc => {
                    const meta = tipoArchivoInternet(doc);
                    const archivo = escapeHtmlDocs(doc.archivo_pdf || '#');
                    const nombre = escapeHtmlDocs(doc.nombre_documento || meta.label);
                    const label = escapeHtmlDocs(meta.label);
                    return `<a class="internet-file-pill ${meta.className}" href="${archivo}" target="_blank" title="${nombre}" onclick="event.stopPropagation()"><i class="fas ${meta.icon}"></i><span>${label}</span></a>`;
                }).join('')}</div>`
                : `<div class="internet-files-inline"><span class="internet-file-pill"><i class="fas fa-circle-info"></i><span>Sin archivos</span></span></div>`;

            return `
                <div class="internet-modal-item">
                    <div class="internet-modal-main" role="button" tabindex="0" onclick="editarInternetItem(event, ${grupoIndex}, ${idx})">
                        <div class="internet-period-row">
                            <b class="internet-doc-number"><i class="fas fa-hashtag"></i> ${docNumber}</b>
                            <b class="internet-period-badge"><i class="fas fa-calendar-days"></i> ${periodo}</b>
                        </div>
                        <span>Ubicación / punto: ${ubicacion}</span>
                        <small>${detalle}</small>
                        ${archivosHtml}
                    </div>
                    <div class="internet-modal-actions">
                        <button type="button" class="btn-gestionar-archivos" onclick="abrirDocsInternetItem(event, ${grupoIndex}, ${idx})"><i class="fas fa-folder-open"></i> Archivos</button>
                    </div>
                </div>
            `;
        }).join('');
    }

    modal.style.display = 'flex';
}

function cerrarInternetGrupo(event){
    if(event && event.target && event.target.id !== 'modalInternetGrupo') return;
    const modal = document.getElementById('modalInternetGrupo');
    if(modal) modal.style.display = 'none';
}

function abrirDocumentosContrato(event, contratoId, contratoNombre, defaults = {}){
    if(event) event.stopPropagation();
    contratoId = parseInt(contratoId || 0, 10);
    const modal = document.getElementById('modalDocsContrato');
    const titulo = document.getElementById('docsContratoTitulo');
    const lista = document.getElementById('docsContratoLista');
    const inputId = document.getElementById('docsContratoId');
    if(!modal || !lista || !inputId) return;

    inputId.value = contratoId;
    if(titulo) titulo.textContent = contratoNombre ? contratoNombre : 'Contrato #' + contratoId;

    const tipoDoc = document.getElementById('docsTipoDocumento');
    const nombreDoc = document.getElementById('docsNombreDocumento');
    const obsDoc = document.getElementById('docsObservacionDocumento');

    cargarOpcionesTipoDocumento(tipoDoc, defaults.modo_documento || 'general', defaults.tipo || 'Factura');
    if(nombreDoc) nombreDoc.value = defaults.nombre || '';
    if(obsDoc) obsDoc.value = defaults.observacion || '';

    const docs = documentosPorContrato[String(contratoId)] || documentosPorContrato[contratoId] || [];
    if(!docs.length){
        lista.innerHTML = '<div class="quick-empty" style="border:1px dashed #d1d5db;border-radius:12px;">Este contrato todavía no tiene PDFs asociados.</div>';
    }else{
        lista.innerHTML = docs.map(doc => {
            const nombre = escapeHtmlDocs(doc.nombre_documento || 'Documento');
            const tipo = escapeHtmlDocs(doc.tipo_documento || 'Documento');
            const fecha = escapeHtmlDocs(doc.creado_en || '');
            const obs = escapeHtmlDocs(doc.observacion || '');
            const archivo = escapeHtmlDocs(doc.archivo_pdf || '#');
            const idDoc = parseInt(doc.id || 0, 10);
            const meta = tipoArchivoInternet(doc);
            const tipoSimple = escapeHtmlDocs(meta.label || tipo);
            return `
                <div class="doc-row">
                    <div class="doc-row-main">
                        <span class="doc-kind"><i class="fas ${meta.icon}"></i> ${tipoSimple}</span>
                        <b>${nombre}</b>
                        <small>${tipo}${fecha ? ' · Subido: ' + fecha : ''}</small>
                        ${obs ? `<small>${obs}</small>` : ''}
                    </div>
                    <div class="doc-actions">
                        <a class="doc-mini-btn" href="${archivo}" target="_blank"><i class="fas fa-eye"></i> Abrir</a>
                        ${puedeEditarContratos ? `<form method="POST" style="margin:0;" onsubmit="return confirm('¿Eliminar este PDF asociado al contrato?');">
                            <input type="hidden" name="accion" value="eliminar_documento_contrato">
                            <input type="hidden" name="documento_id" value="${idDoc}">
                            <button type="submit" class="doc-mini-btn red"><i class="fas fa-trash"></i></button>
                        </form>` : ''}
                    </div>
                </div>`;
        }).join('');
    }

    modal.style.display = 'flex';
}

function cerrarDocumentosContrato(event){
    if(event && event.target && event.target.id !== 'modalDocsContrato') return;
    const modal = document.getElementById('modalDocsContrato');
    if(modal) modal.style.display = 'none';
}

function categoriaPorModo(modo){
    if(modo === 'microsoft') return 'Microsoft 365 / Licencias';
    if(modo === 'firewall') return 'Firewall';
    if(modo === 'internet') return 'Internet / Compañías';
    if(modo === 'contratos') return 'Contratos de impresoras';
    return 'Otro';
}


function setTextIfExists(id, texto){
    const el = document.getElementById(id);
    if(el) el.textContent = texto;
}


function opcionesTipoPorModo(modo){
    const base = {
        microsoft: ['Licencia con Teams', 'Licencia sin Teams'],
        firewall: ['Firewall', 'Contrato firewall', 'Licencia firewall', 'Soporte firewall'],
        internet: ['Internet principal', 'Internet respaldo', 'Enlace dedicado'],
        contratos: ['Contrato general', 'Contrato de impresoras', 'Contrato Dimacofi N° 80675', 'Mantención impresoras', 'Servicio técnico impresoras'],
        otros: ['Credencial proveedor', 'Portal internet', 'Portal impresoras', 'Microsoft admin', 'AnyDesk', 'SAP', 'Firewall', 'Otro']
    };
    return base[modo] || base.otros;
}

function actualizarOpcionesTipo(modo, valorActual = ''){
    const select = document.getElementById('tipo_item');
    if(!select) return;

    const actual = valorActual || select.value || '';
    const opciones = opcionesTipoPorModo(modo);
    select.innerHTML = '<option value="">-- Seleccionar --</option>';

    opciones.forEach(op => {
        const opt = document.createElement('option');
        opt.value = op;
        opt.textContent = op;
        select.appendChild(opt);
    });

    if(actual && !opciones.includes(actual)){
        const opt = document.createElement('option');
        opt.value = actual;
        opt.textContent = actual;
        select.appendChild(opt);
    }

    select.value = actual;
}

function sincronizarNombreMicrosoft(){
    if(modoMaestroActual !== 'microsoft') return;
    const tipo = document.getElementById('tipo_item')?.value || '';
    const plan = document.getElementById('plan_servicio')?.value || '';
    const nombre = document.getElementById('nombre');
    if(nombre){
        nombre.value = tipo ? (plan ? tipo + ' - ' + plan : tipo) : '';
    }
}

function aplicarLabelsMaestro(modo){
    actualizarOpcionesTipo(modo);

    if(modo === 'microsoft'){
        setTextIfExists('labelTipoItem', 'Licencia');
        setTextIfExists('labelPlanServicio', 'Plan Microsoft');
        setTextIfExists('labelCantidadTotal', 'Total compradas');
        setTextIfExists('labelCantidadUso', 'En uso');
        setTextIfExists('labelCantidadDisponible', 'Disponibles');

        const plan = document.getElementById('plan_servicio');
        if(plan) plan.placeholder = 'Ej: Business Standard / Business Basic';
    } else if(modo === 'firewall'){
        setTextIfExists('labelNombre', 'Nombre firewall / servicio');
        setTextIfExists('labelSucursal', 'Sucursal relacionada');
        setTextIfExists('labelTipoItem', 'Tipo de firewall');
        setTextIfExists('labelPlanServicio', 'Equipo / plan');
    } else if(modo === 'internet'){
        setTextIfExists('labelNombre', 'Nombre del enlace');
        setTextIfExists('labelSucursal', 'Ubicación / punto / antena');
        setTextIfExists('labelTipoItem', 'Tipo de enlace');
        setTextIfExists('labelPlanServicio', 'Velocidad / plan');
    } else if(modo === 'contratos'){
        setTextIfExists('labelNombre', 'Nombre del contrato');
        setTextIfExists('labelSucursal', 'Sucursal relacionada');
        setTextIfExists('labelTipoItem', 'Tipo de contrato');
        setTextIfExists('labelPlanServicio', 'Servicio / detalle');
    } else {
        setTextIfExists('labelNombre', 'Nombre del acceso / proveedor');
        setTextIfExists('labelSucursal', 'Sucursal / ubicación relacionada');
        setTextIfExists('labelTipoItem', 'Tipo de credencial');
        setTextIfExists('labelPlanServicio', 'Portal / detalle');
    }
}

function calcularDisponibleMicrosoft(){
    const total = parseInt((document.getElementById('cantidad_total')?.value || '').trim(), 10);
    const uso = parseInt((document.getElementById('cantidad_en_uso')?.value || '').trim(), 10);
    const disp = document.getElementById('cantidad_disponible');
    if(disp && !Number.isNaN(total) && !Number.isNaN(uso)){
        disp.value = Math.max(0, total - uso);
    }
}



function sincronizarCredencialOtros(){
    if(modoMaestroActual !== 'otros') return;
    const provVisible = document.getElementById('proveedor_credencial');
    const urlVisible = document.getElementById('portal_url_credencial');
    const prov = document.getElementById('proveedor');
    const url = document.getElementById('portal_url');
    const nombre = document.getElementById('nombre');
    const cat = document.getElementById('categoria');

    if(cat) cat.value = 'Otro';
    if(prov && provVisible) prov.value = provVisible.value || '';
    if(url && urlVisible) url.value = urlVisible.value || '';
    if(nombre) nombre.value = (provVisible && provVisible.value) ? provVisible.value : 'Credencial';
}

/* ==========================================================
   PESTAÑAS
   No hay ninguna sección escrita acá adentro: se guía por los data-modo de
   las tarjetas, así que agregar una sección no obliga a tocar este código.
   Al abrir una pestaña también se pone el formulario en ese tipo, que es el
   "modo" que la página ya manejaba.
   ========================================================== */
function mostrarPanelContratos(modo){
    document.querySelectorAll('.dashboard-total .quick-card').forEach(function(c){
        c.classList.toggle('abierto', c.dataset.modo === modo);
    });
    let ayuda = '';
    document.querySelectorAll('.pestana').forEach(function(b){
        const suya = b.getAttribute('data-panel') === modo;
        b.classList.toggle('activa', suya);
        if(suya) ayuda = b.getAttribute('data-ayuda') || '';
    });
    const linea = document.getElementById('pestanaAyudaContratos');
    if(linea) linea.textContent = ayuda;
    try { localStorage.setItem('contratosPanel', modo); } catch(e){}

    /* El formulario de la izquierda queda en el mismo tipo. */
    if(typeof seleccionarTipoMaestro === 'function') seleccionarTipoMaestro(modo);
}

(function(){
    const nav = document.getElementById('pestanasContratos');
    if(!nav) return;
    document.body.classList.add('con-pestanas');
    const paneles = [...nav.querySelectorAll('.pestana')].map(function(b){ return b.getAttribute('data-panel'); });
    if(!paneles.length) return;

    let inicial = nav.getAttribute('data-inicial') || paneles[0];
    if(inicial === paneles[0]){
        let guardado = null;
        try { guardado = localStorage.getItem('contratosPanel'); } catch(e){}
        if(guardado && paneles.indexOf(guardado) >= 0) inicial = guardado;
    }
    if(paneles.indexOf(inicial) < 0) inicial = paneles[0];
    mostrarPanelContratos(inicial);
})();

function seleccionarTipoMaestro(modo){
    modo = modo || 'microsoft';
    modoMaestroActual = modo;

    document.body.classList.remove('modo-microsoft','modo-firewall','modo-internet','modo-contratos','modo-otros');
    document.body.classList.add('modo-' + modo);

    document.querySelectorAll('.tipo-chip').forEach(b => {
        b.classList.toggle('active', b.dataset.modoChip === modo);
    });

    document.querySelectorAll('.quick-card').forEach(c => {
        c.classList.toggle('selected', c.dataset.modo === modo);
    });

    aplicarLabelsMaestro(modo);

    const cat = document.getElementById('categoria');
    const idActual = document.getElementById('id');
    if(cat && idActual && !idActual.value){
        cat.value = categoriaPorModo(modo);
    }

    const nombre = document.getElementById('nombre');
    if(nombre && idActual && !idActual.value){
        if(modo === 'microsoft') nombre.placeholder = 'Ej: Microsoft 365 - Licencias con Teams';
        if(modo === 'firewall') nombre.placeholder = 'Ej: Firewall Casa Matriz';
        if(modo === 'internet') nombre.placeholder = 'Ej: Internet Entel Talca';
        if(modo === 'contratos') nombre.placeholder = 'Ej: Convenio de Servicio N° 80675';
        if(modo === 'otros') nombre.placeholder = 'Credencial';
    }
}

function modoDesdeCategoria(cat){
    cat = normalizar(cat);
    if(cat.includes('microsoft') || cat.includes('office') || cat.includes('licencia')) return 'microsoft';
    if(cat.includes('impresora') || cat.includes('dimacofi')) return 'contratos';
    if(cat.includes('firewall')) return 'firewall';
    if(cat.includes('internet') || cat.includes('enlace')) return 'internet';
    return 'otros';
}

function normalizar(v){return String(v || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g,'').trim();}

function filtrarContratos(){
    const q = normalizar(document.getElementById('buscarContrato').value);
    const cat = normalizar(document.getElementById('filtroCategoria').value);
    const est = normalizar(document.getElementById('filtroEstado').value);
    document.querySelectorAll('.contract-row').forEach(row => {
        const txt = normalizar(row.dataset.search || '');
        const rowCat = normalizar(row.dataset.categoria || '');
        const rowEst = normalizar(row.dataset.estado || '');
        let show = true;
        if(q && !txt.includes(q)) show = false;
        if(cat && rowCat !== cat) show = false;
        if(est && rowEst !== est) show = false;
        row.style.display = show ? 'grid' : 'none';
    });
}

function limpiarFiltros(){
    document.getElementById('buscarContrato').value = '';
    document.getElementById('filtroCategoria').value = '';
    document.getElementById('filtroEstado').value = '';
    filtrarContratos();
}

function setVal(id, val){
    const el = document.getElementById(id);
    if(el) el.value = val || '';
}

function abrirFormularioContrato(){
    const panel = document.getElementById('formPanel');
    if(!panel) return;
    panel.classList.add('open');
    document.body.classList.add('form-modal-open');
}

function cerrarFormularioContrato(){
    const panel = document.getElementById('formPanel');
    if(panel) panel.classList.remove('open');
    document.body.classList.remove('form-modal-open');
}

function nuevoContrato(){
    if(!puedeEditarContratos) return;
    const formContrato = document.getElementById('formContrato');
    if(!formContrato) return;
    formContrato.reset();
    setVal('id','');
    setVal('periodicidad','Mensual');
    setVal('estado','Activo');
    document.getElementById('formModo').textContent = 'Nuevo';
    document.getElementById('formPanel').classList.remove('editing');
    document.getElementById('idEliminar').value = '';
    if(document.getElementById('archivoActual')) document.getElementById('archivoActual').innerHTML = '';
    setVal('credencial_usuario','');
    setVal('credencial_clave','');
    setVal('credencial_referencia','');
    setVal('proveedor_credencial','');
    setVal('portal_url_credencial','');
    if(document.getElementById('claveGuardadaAviso')) document.getElementById('claveGuardadaAviso').style.display = 'none';
    document.querySelectorAll('.contract-row').forEach(r => r.classList.remove('selected'));
    seleccionarTipoMaestro(modoMaestroActual);
    abrirFormularioContrato();
    setTimeout(() => document.getElementById('nombre')?.focus(), 80);
}

function editarContrato(c, row){
    if(!puedeEditarContratos) return;
    c = c || {};
    seleccionarTipoMaestro(modoDesdeCategoria(c.categoria || ''));
    setVal('id', c.id);
    setVal('nombre', c.nombre);
    setVal('categoria', c.categoria);
    setVal('proveedor', c.proveedor);
    setVal('sucursal', c.sucursal);
    setVal('fecha_inicio', c.fecha_inicio && c.fecha_inicio !== '0000-00-00' ? c.fecha_inicio : '');
    setVal('fecha_termino', c.fecha_termino && c.fecha_termino !== '0000-00-00' ? c.fecha_termino : '');
    setVal('monto', c.monto && Number(c.monto) > 0 ? parseInt(c.monto, 10) : '');
    setVal('periodicidad', c.periodicidad || 'Mensual');
    setVal('cantidad', c.cantidad);
    actualizarOpcionesTipo(modoDesdeCategoria(c.categoria || ''), c.tipo_item || '');
    setVal('plan_servicio', c.plan_servicio);
    setVal('cantidad_total', c.cantidad_total);
    setVal('cantidad_en_uso', c.cantidad_en_uso);
    setVal('cantidad_disponible', c.cantidad_disponible);
    setVal('responsable', c.responsable);
    setVal('contacto_nombre', c.contacto_nombre);
    setVal('contacto_correo', c.contacto_correo);
    setVal('contacto_telefono', c.contacto_telefono);
    setVal('portal_url', c.portal_url);
    setVal('usuario_referencia', c.usuario_referencia);
    setVal('ubicacion_archivo', c.ubicacion_archivo);
    setVal('observaciones', c.observaciones);
    setVal('proveedor_credencial', c.proveedor);
    setVal('portal_url_credencial', c.portal_url);
    setVal('credencial_usuario', c.credencial_usuario);
    setVal('credencial_clave', c.credencial_clave_visible || '');
    setVal('credencial_referencia', c.credencial_referencia);
    if(document.getElementById('claveGuardadaAviso')) document.getElementById('claveGuardadaAviso').style.display = (String(c.credencial_tiene_clave || '') === '1') ? 'block' : 'none';
    setVal('estado', c.estado || 'Activo');
    document.getElementById('formModo').textContent = 'Editando #' + (c.id || '');
    document.getElementById('formPanel').classList.add('editing');
    document.getElementById('idEliminar').value = c.id || '';

    const archivo = String(c.ubicacion_archivo || '').trim();
    if(document.getElementById('archivoActual')) document.getElementById('archivoActual').innerHTML = archivo ? `<a class="archivo-link" href="${archivo}" target="_blank"><i class="fas fa-paperclip"></i> Abrir archivo / ruta guardada</a>` : '';

    document.querySelectorAll('.contract-row').forEach(r => r.classList.remove('selected'));
    if(row) row.classList.add('selected');

    abrirFormularioContrato();
}


document.getElementById('formContrato')?.addEventListener('submit', function(){
    sincronizarNombreMicrosoft();
    sincronizarCredencialOtros();
});

document.getElementById('ubicacionStarlinkInput')?.addEventListener('keydown', function(e){
    if(e.key === 'Enter'){
        e.preventDefault();
        guardarUbicacionStarlink();
    }
});

document.addEventListener('keydown', function(e){
    if(e.key === 'Escape') cerrarFormularioContrato();
});

seleccionarTipoMaestro('microsoft');

setTimeout(() => {
    document.querySelectorAll('.alerta-toast').forEach(el => el.style.display = 'none');
}, 4500);
</script>
</body>
</html>
