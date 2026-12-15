<?php
require 'conexion.php';
require 'auth.php';

if (file_exists(__DIR__ . '/public_api_config.php')) {
    require __DIR__ . '/public_api_config.php';
}

$esAdminModulo = function_exists('esAdmin') ? esAdmin() : false;

date_default_timezone_set('America/Santiago');

try {
    // Chile continental en horario de invierno: UTC-04:00.
    $pdo->exec("SET time_zone = '-04:00'");
} catch (Throwable $e) {
    // Si MySQL no permite cambiar la zona horaria, el sistema sigue funcionando.
}

function h($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

function fechaInput($fecha) {
    $fecha = trim((string)$fecha);
    if ($fecha === '' || strtoupper($fecha) === 'NULL' || $fecha === '0000-00-00') return '';
    $ts = strtotime($fecha);
    return $ts ? date('Y-m-d', $ts) : '';
}

function normalizarMacEquipo($mac) {
    $mac = strtoupper(trim((string)$mac));
    $raw = preg_replace('/[^A-F0-9]/', '', $mac);
    if (strlen($raw) !== 12) return $mac;
    return implode('-', str_split($raw, 2));
}

function valorPost($campo) {
    return trim((string)($_POST[$campo] ?? ''));
}

function fechaCompraPcValida($fecha) {
    $fecha = trim((string)($fecha ?? ''));
    if ($fecha === '' || $fecha === '0000-00-00' || strtoupper($fecha) === 'NULL' || strtoupper($fecha) === 'N/A') return false;
    return strtotime($fecha) !== false;
}

function fechaCompraPc($fecha) {
    if (!fechaCompraPcValida($fecha)) return 'N/A';
    return date('d-m-Y', strtotime($fecha));
}

function antiguedadPcTexto($fecha) {
    if (!fechaCompraPcValida($fecha)) return 'N/A';
    $inicio = new DateTime(date('Y-m-d', strtotime($fecha)));
    $hoy = new DateTime(date('Y-m-d'));
    if ($inicio > $hoy) return '0 meses';
    $diff = $inicio->diff($hoy);
    $partes = [];
    if ($diff->y > 0) $partes[] = $diff->y . ' año' . ($diff->y === 1 ? '' : 's');
    if ($diff->m > 0) $partes[] = $diff->m . ' mes' . ($diff->m === 1 ? '' : 'es');
    return $partes ? implode(', ', array_slice($partes, 0, 2)) : 'Menos de 1 mes';
}

function macKeyHistorialEquipo($mac) {
    return strtoupper(preg_replace('/[^A-F0-9]/', '', (string)$mac));
}

function asegurarTablaHistorialEquipos(PDO $pdo) {
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS equipos_historial_asignaciones (
                id INT AUTO_INCREMENT PRIMARY KEY,
                equipo_mac VARCHAR(60) NOT NULL,
                equipo_mac_key VARCHAR(40) DEFAULT NULL,
                equipo_nombre VARCHAR(160) DEFAULT NULL,
                usuario_anterior VARCHAR(160) DEFAULT NULL,
                usuario_nuevo VARCHAR(160) DEFAULT NULL,
                sucursal_anterior VARCHAR(160) DEFAULT NULL,
                sucursal_nueva VARCHAR(160) DEFAULT NULL,
                area_anterior VARCHAR(160) DEFAULT NULL,
                area_nueva VARCHAR(160) DEFAULT NULL,
                accion VARCHAR(80) DEFAULT NULL,
                origen VARCHAR(80) DEFAULT NULL,
                observacion TEXT DEFAULT NULL,
                creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_equipo_mac_key (equipo_mac_key),
                INDEX idx_creado_en (creado_en)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    } catch (Throwable $e) {
        // El modulo sigue funcionando aunque no se pueda crear el historial.
    }
}

function registrarHistorialEquipo(PDO $pdo, array $anterior, array $nuevo, $accion, $origen, $observacion = '') {
    $mac = trim((string)($nuevo['mac'] ?? ($anterior['mac'] ?? '')));
    $macKey = macKeyHistorialEquipo($mac);
    if ($macKey === '') return;

    $usuarioAnterior = trim((string)($anterior['usuario_asignado'] ?? ''));
    $usuarioNuevo = trim((string)($nuevo['usuario_asignado'] ?? ''));
    $sucursalAnterior = trim((string)($anterior['sucursal_usuario'] ?? ''));
    $sucursalNueva = trim((string)($nuevo['sucursal_usuario'] ?? ''));
    $areaAnterior = trim((string)($anterior['area_usuario'] ?? ''));
    $areaNueva = trim((string)($nuevo['area_usuario'] ?? ''));

    if (
        $usuarioAnterior === $usuarioNuevo &&
        $sucursalAnterior === $sucursalNueva &&
        $areaAnterior === $areaNueva
    ) {
        return;
    }

    try {
        $stmt = $pdo->prepare("
            INSERT INTO equipos_historial_asignaciones
                (equipo_mac, equipo_mac_key, equipo_nombre, usuario_anterior, usuario_nuevo, sucursal_anterior, sucursal_nueva, area_anterior, area_nueva, accion, origen, observacion)
            VALUES
                (?,?,?,?,?,?,?,?,?,?,?,?)
        ");
        $stmt->execute([
            $mac,
            $macKey,
            trim((string)($nuevo['nombre_equipo'] ?? ($anterior['nombre_equipo'] ?? ''))),
            $usuarioAnterior,
            $usuarioNuevo,
            $sucursalAnterior,
            $sucursalNueva,
            $areaAnterior,
            $areaNueva,
            $accion,
            $origen,
            trim((string)$observacion)
        ]);
    } catch (Throwable $e) {
        // No bloquea el guardado principal del equipo.
    }
}

asegurarTablaHistorialEquipos($pdo);

function normalizarClaveActaUsuario($valor): string {
    $valor = mb_strtolower(trim((string)($valor ?? '')), 'UTF-8');
    $valor = str_replace(['á','é','í','ó','ú','ü','ñ'], ['a','e','i','o','u','u','n'], $valor);
    $valor = preg_replace('/\s+/', ' ', $valor);
    return trim((string)$valor);
}

$sucursales_acta = [
    ['sucursal' => 'Arica', 'direccion' => 'Santa Maria N° 1115', 'ciudad' => 'Arica - Chile'],
    ['sucursal' => 'Iquique', 'direccion' => 'Amunategui N° 65', 'ciudad' => 'Iquique - Chile'],
    ['sucursal' => 'Calama', 'direccion' => 'Aconcagua N°2690', 'ciudad' => 'Calama - Chile'],
    ['sucursal' => 'Antofagasta', 'direccion' => 'Acantatita 424', 'ciudad' => 'Antofagasta - Chile'],
    ['sucursal' => 'Copiapo', 'direccion' => 'Av. Panamericana Acceso Sur N° 200 local A-15', 'ciudad' => 'Copiapo - Chile'],
    ['sucursal' => 'Salamanca', 'direccion' => 'Blas Vial N° 100', 'ciudad' => 'Salamanca - Chile'],
    ['sucursal' => 'La Serena', 'direccion' => 'El Trapiche N° 1221, Barrio Industrial', 'ciudad' => 'Coquimbo - Chile'],
    ['sucursal' => 'Los Andes', 'direccion' => 'Av. Circunvalación Juan Pablo II N° 601', 'ciudad' => 'Los Andes - Chile'],
    ['sucursal' => 'Viña Del Mar', 'direccion' => 'Limache N° 3132, Sector El Salto', 'ciudad' => 'Viña del Mar - Chile'],
    ['sucursal' => 'Rancagua', 'direccion' => 'Av. Cachapoal N° 1179, Sito 21-B', 'ciudad' => 'Rancagua - Chile'],
    ['sucursal' => 'Talca', 'direccion' => 'Siete Oriente N° 1599', 'ciudad' => 'Talca - Chile'],
    ['sucursal' => 'Concepcion', 'direccion' => 'Av. Comodoro Parraguez N° 3054', 'ciudad' => 'Concepcion - Chile'],
    ['sucursal' => 'Los Angeles', 'direccion' => 'Av. Las Industrias N° 10445, Local 4', 'ciudad' => 'Los Angeles - Chile'],
    ['sucursal' => 'Temuco', 'direccion' => 'Av. Las Rosas 104, Población Imperial', 'ciudad' => 'Temuco - Chile'],
    ['sucursal' => 'Puerto Montt', 'direccion' => 'Palermo N° 2011, Bodega 9', 'ciudad' => 'Puerto Montt - Chile'],
    ['sucursal' => 'Punta Arenas', 'direccion' => 'Av. Enrique Abello N° 01249', 'ciudad' => 'Punta Arenas - Chile'],
    ['sucursal' => 'Valle Grande', 'direccion' => 'Av. El Roble 970 Bodega10/11, Lampa', 'ciudad' => 'Santiago - Chile'],
    ['sucursal' => 'Quilicura', 'direccion' => 'Av. El Roble 970 Bodega3, Lampa', 'ciudad' => 'Santiago - Chile'],
    ['sucursal' => 'Santa Rosa', 'direccion' => 'Av. Santa Rosa 5220, San Joaquín', 'ciudad' => 'Santiago - Chile'],
    ['sucursal' => 'PERU', 'direccion' => 'Av. Manuel Olguín 211, Of 903', 'ciudad' => 'Lima - Perú'],
];

$campos_equipo = [
    'mac',
    'wifi',
    'windows',
    'nlicencia',
    'memoria',
    'procesador',
    'tipo_disco',
    'nombre_equipo',
    'marca_modelo',
    'tipo_equipo',
    'oc_sap',
    'costo',
    'fecha_compra',
    'numero_serie',
    'en_dominio',
    'impresora_asig',
    'conexion_remota',
    'estado_equipo',
    'categoria',
    'ultimo_formateo',
    'ultima_mantencion',
    'inactivo',
    'usuario_asignado',
    'sucursal_usuario',
    'area_usuario'
];

$usuarios_activos = [];
try {
    $stmtUsuarios = $pdo->query("
        SELECT rut, dv, nombre, correo, sucursal, area, cargo
        FROM usuarios
        WHERE (
            bloqueado IS NULL
            OR TRIM(bloqueado) = ''
            OR LOWER(TRIM(bloqueado)) NOT IN ('si', 'sí', 's', '1', 'true', 'bloqueado', 'bloqueada', 'inactivo', 'inactiva', 'desvinculado', 'desvinculada')
        )
        AND (f_desvinculado IS NULL OR TRIM(f_desvinculado) = '' OR f_desvinculado = '0000-00-00')
        ORDER BY nombre ASC
    ");
    $usuarios_activos = $stmtUsuarios->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $usuarios_activos = [];
}

/* Sucursales para el maestro de equipos: las del maestro de sucursales más las
   que ya aparecen en equipos y usuarios, para no perder ninguna. */
$sucursalesEquipoMaestro = [];
try {
    $consultasSuc = [
        "SELECT nombre AS s FROM sucursales",
        "SELECT DISTINCT sucursal_usuario AS s FROM equipos WHERE TRIM(COALESCE(sucursal_usuario,'')) <> ''",
        "SELECT DISTINCT sucursal AS s FROM usuarios WHERE TRIM(COALESCE(sucursal,'')) <> ''",
    ];
    foreach ($consultasSuc as $sqlSuc) {
        foreach ($pdo->query($sqlSuc) as $filaSuc) {
            $nombreSuc = trim((string)$filaSuc['s']);
            if ($nombreSuc === '') continue;
            $claveSuc = mb_strtolower($nombreSuc, 'UTF-8');
            if (!isset($sucursalesEquipoMaestro[$claveSuc])) $sucursalesEquipoMaestro[$claveSuc] = $nombreSuc;
        }
    }
} catch (Throwable $e) {
    // Si algo falla, el select queda solo con la opción vacía.
}
ksort($sucursalesEquipoMaestro);
$sucursalesEquipoMaestro = array_values($sucursalesEquipoMaestro);

/* Se puede llegar desde la vista de sucursal para editar un equipo puntual
   (?editar=MAC) y volver después a esa sucursal (&volver=NOMBRE).
   Con &embed=1 se muestra solo el formulario, para abrirlo en una ventana
   encima de la vista de sucursal sin salir de ella. */
$editar_equipo_get = trim((string)($_GET['editar'] ?? ''));
$volver_sucursal_equipo = trim((string)($_POST['volver_sucursal'] ?? ($_GET['volver'] ?? '')));
$embed_equipo = (($_POST['embed'] ?? ($_GET['embed'] ?? '')) === '1');
$equipo_guardado_embed = isset($_GET['guardado']);
$equipo_a_editar = null;
if ($editar_equipo_get !== '') {
    try {
        $stmtEditarEq = $pdo->prepare("SELECT * FROM equipos WHERE mac = ? LIMIT 1");
        $stmtEditarEq->execute([$editar_equipo_get]);
        $equipo_a_editar = $stmtEditarEq->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) {
        $equipo_a_editar = null;
    }
}

/* Usuarios para asignar un equipo desde el maestro: al elegir uno de la lista
   el equipo queda enlazado a su ficha (y hereda su sucursal y área). */
$usuariosEquipoMaestro = [];
try {
    $stmtUsrEq = $pdo->query("
        SELECT rut, nombre, sucursal, area
        FROM usuarios
        WHERE TRIM(COALESCE(nombre,'')) <> ''
          AND (bloqueado IS NULL OR TRIM(bloqueado) = '' OR LOWER(TRIM(bloqueado)) IN ('no','0','activo'))
        ORDER BY nombre ASC
    ");
    foreach ($stmtUsrEq as $filaUsrEq) {
        $usuariosEquipoMaestro[] = [
            'rut' => trim((string)$filaUsrEq['rut']),
            'nombre' => trim((string)$filaUsrEq['nombre']),
            'sucursal' => trim((string)$filaUsrEq['sucursal']),
            'area' => trim((string)$filaUsrEq['area']),
        ];
    }
} catch (Throwable $e) {
    // Sin lista, el campo sigue funcionando como texto libre.
}

/* Códigos PC: el nombre del equipo es "código - área - iniciales - tipo". */
$codigosPcEquipoMaestro = [
    '2' => 'Antofagasta', '3' => 'Copiapo', '4' => 'La Serena', '5' => 'Viña del mar',
    '6' => 'Rancagua', '7' => 'Talca', '8' => 'Concepcion', '9' => 'Temuco',
    '10' => 'Puerto Montt', '11' => 'Arica', '12' => 'Punta Arenas', '13' => 'Casa Matriz',
    '14' => 'Sala de Ventas', '15' => 'Los Andes', '16' => 'Iquique', '17' => 'Quilicura',
    '18' => 'Los Angeles', '20' => 'Valle Grande', '21' => 'Calama', '41' => 'Salamanca',
    'UY' => 'Uruguay', 'PE' => 'Peru',
];

$equipos_acta_por_usuario = [];
try {
    $stmtEquiposActa = $pdo->query("
        SELECT usuario_asignado, sucursal_usuario, tipo_equipo, marca_modelo, numero_serie, nombre_equipo, mac, estado_equipo
        FROM equipos
        WHERE usuario_asignado IS NOT NULL
          AND TRIM(usuario_asignado) <> ''
        ORDER BY
          CASE
            WHEN LOWER(TRIM(COALESCE(estado_equipo,''))) IN ('activo','nuevo') THEN 0
            WHEN LOWER(TRIM(COALESCE(estado_equipo,''))) = 'inactivo' THEN 2
            ELSE 1
          END,
          id DESC
    ");

    while ($eqActa = $stmtEquiposActa->fetch(PDO::FETCH_ASSOC)) {
        $nombreAsignado = normalizarClaveActaUsuario($eqActa['usuario_asignado'] ?? '');
        if ($nombreAsignado === '' || isset($equipos_acta_por_usuario[$nombreAsignado])) {
            continue;
        }

        $equipos_acta_por_usuario[$nombreAsignado] = $eqActa;
    }
} catch (PDOException $e) {
    $equipos_acta_por_usuario = [];
}





/* =========================================================
   ACTA DE ENTREGA DE EQUIPO / FIRMA ELECTRÓNICA SIMPLE
   ========================================================= */
function asegurarTablaActasEntrega(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS actas_entrega (
            id INT AUTO_INCREMENT PRIMARY KEY,
            folio VARCHAR(80) NOT NULL,
            token_hash CHAR(64) NOT NULL UNIQUE,
            token_public VARCHAR(160) DEFAULT NULL,
            usuario_nombre VARCHAR(150) NOT NULL,
            usuario_correo VARCHAR(180) DEFAULT NULL,
            sucursal VARCHAR(150) DEFAULT NULL,
            tipo_equipo VARCHAR(50) DEFAULT NULL,
            modelo VARCHAR(180) DEFAULT NULL,
            numero_serie VARCHAR(120) DEFAULT NULL,
            accesorios TEXT DEFAULT NULL,
            entregado_por VARCHAR(150) DEFAULT NULL,
            fecha_entrega DATE DEFAULT NULL,
            observaciones TEXT DEFAULT NULL,
            estado VARCHAR(30) NOT NULL DEFAULT 'pendiente',
            codigo_hash VARCHAR(255) DEFAULT NULL,
            codigo_expira DATETIME DEFAULT NULL,
            codigo_validacion VARCHAR(90) DEFAULT NULL,
            acepto_firma_en DATETIME DEFAULT NULL,
            ultimo_recordatorio_en DATETIME DEFAULT NULL,
            recordatorios_enviados INT NOT NULL DEFAULT 0,
            firmado_en DATETIME DEFAULT NULL,
            ip_firma VARCHAR(80) DEFAULT NULL,
            navegador_firma TEXT DEFAULT NULL,
            hash_documento CHAR(64) DEFAULT NULL,
            creado_en DATETIME DEFAULT CURRENT_TIMESTAMP,
            actualizado_en DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_estado (estado),
            KEY idx_folio (folio),
            KEY idx_usuario (usuario_nombre)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $alteraciones = [
        "ALTER TABLE actas_entrega ADD COLUMN token_public VARCHAR(160) DEFAULT NULL AFTER token_hash",
        "ALTER TABLE actas_entrega ADD COLUMN usuario_celular VARCHAR(50) DEFAULT NULL AFTER usuario_correo",
        "ALTER TABLE actas_entrega ADD COLUMN acepto_firma_en DATETIME DEFAULT NULL AFTER codigo_validacion",
        "ALTER TABLE actas_entrega ADD COLUMN ultimo_recordatorio_en DATETIME DEFAULT NULL AFTER acepto_firma_en",
        "ALTER TABLE actas_entrega ADD COLUMN recordatorios_enviados INT NOT NULL DEFAULT 0 AFTER ultimo_recordatorio_en"
    ];

    foreach ($alteraciones as $sqlAlter) {
        try {
            $pdo->exec($sqlAlter);
        } catch (PDOException $e) {
            $msg = strtolower($e->getMessage());
            if (strpos($msg, 'duplicate column') === false && strpos($msg, 'duplicado') === false && strpos($msg, 'ya existe') === false) {
                throw $e;
            }
        }
    }
}

function urlBaseSoporte(): string {
    $host = trim((string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $scriptDir = str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/soporte/equipos.php')));
    $scriptDir = rtrim($scriptDir, '/');
    if ($scriptDir === '' || $scriptDir === '.' || $scriptDir === '/') {
        $scriptDir = '/soporte';
    }

    $forwardedProto = strtolower(trim((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')));
    $esHttps = (
        (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') ||
        $forwardedProto === 'https' ||
        stripos($host, 'trycloudflare.com') !== false
    );

    $scheme = $esHttps ? 'https' : 'http';
    $baseUrl = $scheme . '://' . $host . $scriptDir;

    // Guarda la última URL pública usada (Cloudflare / dominio), para que tareas programadas por CLI puedan enviar links correctos.
    try {
        $hostPlano = preg_replace('/:\d+$/', '', $host);
        $esLocal = in_array(strtolower($hostPlano), ['localhost', '127.0.0.1', '::1'], true)
            || preg_match('/^(10\.|192\.168\.|172\.(1[6-9]|2[0-9]|3[0-1])\.)/', $hostPlano);
        if (!$esLocal) {
            $dirData = __DIR__ . '/data';
            if (!is_dir($dirData)) @mkdir($dirData, 0777, true);
            @file_put_contents($dirData . '/url_publica_soporte.txt', $baseUrl);
        }
    } catch (Throwable $e) {}

    return $baseUrl;
}

function linkFirmaActaGenerada(string $tokenPublic): string {
    if (defined('FIRMAS_PUBLIC_BASE_URL') && trim((string)FIRMAS_PUBLIC_BASE_URL) !== '') {
        return rtrim((string)FIRMAS_PUBLIC_BASE_URL, '/') . '/firma.php?token=' . urlencode($tokenPublic);
    }

    return urlBaseSoporte() . '/firmar_acta.php?token=' . urlencode($tokenPublic);
}

function apiFirmasPublicasDisponible(): bool {
    return defined('FIRMAS_PUBLIC_API_BASE')
        && defined('FIRMAS_PUBLIC_API_KEY')
        && trim((string)FIRMAS_PUBLIC_API_BASE) !== ''
        && trim((string)FIRMAS_PUBLIC_API_KEY) !== ''
        && trim((string)FIRMAS_PUBLIC_API_KEY) !== 'CAMBIAR_POR_LA_MISMA_CLAVE_DEL_HOSTING';
}

function publicarActaPublica(array $payload): array {
    if (!function_exists('curl_init')) {
        throw new RuntimeException('La extension cURL de PHP no esta habilitada.');
    }

    $url = rtrim((string)FIRMAS_PUBLIC_API_BASE, '/') . '/crear_acta.php';
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $json,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'X-API-Key: ' . FIRMAS_PUBLIC_API_KEY,
        ],
        CURLOPT_TIMEOUT => 20,
    ]);

    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($raw === false || $err !== '') {
        throw new RuntimeException('Error conectando con API publica: ' . $err);
    }

    $data = json_decode((string)$raw, true);
    if (!is_array($data)) {
        throw new RuntimeException('Respuesta publica invalida HTTP ' . $status . ': ' . substr((string)$raw, 0, 300));
    }

    if ($status >= 400 || empty($data['ok'])) {
        throw new RuntimeException($data['error'] ?? ('API publica respondio HTTP ' . $status));
    }

    return $data;
}

function folioActaEntrega(): string {
    return 'ACTA-' . date('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
}

if (isset($_REQUEST['acta_entrega'])) {
    if (function_exists('bloquearSiNoAdmin')) {
        bloquearSiNoAdmin();
    }

    $fechaEntrega = fechaInput($_REQUEST['fecha_entrega'] ?? '') ?: date('Y-m-d');
    $fechaEntregaTexto = date('d-m-Y', strtotime($fechaEntrega));

    $entregaPor = trim((string)($_REQUEST['entrega_por'] ?? ($_SESSION['nombre_usuario'] ?? 'Soporte TI')));

    // Colaborador: se puede buscar por nombre o escribir manualmente.
    $receptorNombre = trim((string)($_REQUEST['receptor_nombre'] ?? ''));
    $receptorCorreo = trim((string)($_REQUEST['receptor_correo'] ?? ''));
    $receptorSucursal = trim((string)($_REQUEST['receptor_sucursal'] ?? ''));

    // Equipo nuevo: datos mínimos solicitados.
    $tipoEquipo = trim((string)($_REQUEST['tipo_equipo_manual'] ?? 'Notebook'));
    if ($tipoEquipo === '') {
        $tipoEquipo = 'Notebook';
    }

    $marcaModelo = trim((string)($_REQUEST['marca_modelo_manual'] ?? ''));
    $numeroSerie = trim((string)($_REQUEST['serie_manual'] ?? ''));
    $observacionesActa = trim((string)($_REQUEST['observaciones_acta'] ?? ''));

    $accesorios = $_REQUEST['accesorios'] ?? [];
    if (!is_array($accesorios)) $accesorios = [];
    $accesorios = array_values(array_filter(array_map('trim', array_map('strval', $accesorios))));
    if (!$accesorios) $accesorios = ['Cargador PC'];

    $tituloActa = 'ACTA DE ENTREGA DE EQUIPO';
    $modeloTexto = trim($tipoEquipo . ($marcaModelo !== '' ? ' ' . $marcaModelo : ''));

    if ($modeloTexto === '') {
        $modeloTexto = 'Equipo';
    }

    $accionActa = trim((string)($_REQUEST['accion_acta'] ?? 'crear_link'));

    if ($accionActa === 'crear_link') {
        try {
            asegurarTablaActasEntrega($pdo);

            $tokenFirma = bin2hex(random_bytes(32));
            $tokenHash = hash('sha256', $tokenFirma);
            $folio = folioActaEntrega();
            $accesoriosTexto = implode(', ', $accesorios);

            $stmtActa = $pdo->prepare("
                INSERT INTO actas_entrega (
                    folio,
                    token_hash,
                    token_public,
                    usuario_nombre,
                    usuario_correo,
                    sucursal,
                    tipo_equipo,
                    modelo,
                    numero_serie,
                    accesorios,
                    entregado_por,
                    fecha_entrega,
                    observaciones,
                    estado
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pendiente')
            ");

            $stmtActa->execute([
                $folio,
                $tokenHash,
                $tokenFirma,
                $receptorNombre,
                $receptorCorreo,
                $receptorSucursal,
                $tipoEquipo,
                $marcaModelo,
                $numeroSerie,
                $accesoriosTexto,
                $entregaPor,
                $fechaEntrega,
                $observacionesActa
            ]);

            $linkFirma = linkFirmaActaGenerada($tokenFirma);

            if (apiFirmasPublicasDisponible()) {
                $respuestaPublica = publicarActaPublica([
                    'folio' => $folio,
                    'token_public' => $tokenFirma,
                    'usuario_nombre' => $receptorNombre,
                    'usuario_correo' => $receptorCorreo,
                    'sucursal' => $receptorSucursal,
                    'tipo_equipo' => $tipoEquipo,
                    'modelo' => $marcaModelo,
                    'numero_serie' => $numeroSerie,
                    'accesorios' => $accesoriosTexto,
                    'entregado_por' => $entregaPor,
                    'fecha_entrega' => $fechaEntrega,
                    'observaciones' => $observacionesActa,
                ]);

                if (!empty($respuestaPublica['link'])) {
                    $linkFirma = (string)$respuestaPublica['link'];
                }
            }
        } catch (Throwable $e) {
            die('Error al crear link de firma: ' . h($e->getMessage()));
        }

        header('Content-Type: text/html; charset=UTF-8');
        ?>
        <!DOCTYPE html>
        <html lang="es">
        <head>
            <meta charset="UTF-8">
            <title>Link de firma generado</title>
            <style>
                *{box-sizing:border-box;}
                body{font-family:Arial,Helvetica,sans-serif;margin:0;background:#eef2f7;color:#111;padding:28px;}
                .wrap{max-width:920px;margin:0 auto;background:#fff;border-radius:18px;border-top:7px solid #ffc107;box-shadow:0 14px 34px rgba(0,0,0,.12);overflow:hidden;}
                .head{padding:22px 26px;background:#111;color:#fff;}
                .head h1{margin:0;font-size:24px;text-transform:uppercase;}
                .head p{margin:8px 0 0;color:#d6d6d6;font-weight:700;}
                .body{padding:24px 26px;}
                .ok{background:#d1fae5;border:1px solid #a7f3d0;color:#065f46;border-radius:12px;padding:13px 14px;font-weight:900;margin-bottom:18px;}
                .grid{display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:18px;}
                .box{border:1px solid #e5e7eb;border-radius:12px;padding:12px;background:#fafafa;}
                .box span{display:block;font-size:11px;text-transform:uppercase;color:#555;font-weight:900;margin-bottom:5px;}
                .box b{font-size:15px;}
                .linkbox{border:2px dashed #ffc107;border-radius:14px;background:#fff8dd;padding:14px;margin:16px 0;}
                .linkbox label{display:block;font-size:12px;font-weight:900;text-transform:uppercase;margin-bottom:8px;color:#555;}
                .linkrow{display:flex;gap:10px;}
                .linkrow input{flex:1;height:44px;border:1px solid #ddd;border-radius:10px;padding:0 12px;font-weight:800;}
                .btn{height:36px;border:0;border-radius:9px;padding:0 13px;font-weight:900;text-transform:uppercase;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;justify-content:center;gap:7px;font-size:12px;line-height:1;}
                .btn.yellow{background:#ffc107;color:#111;}
                .btn.green{background:#25D366;color:#fff;}
                .btn.outlook{background:#edf3ff;color:#111;}
                .btn.icononly{width:40px;min-width:40px;padding:0;}
                .btn img{width:22px;height:22px;object-fit:contain;display:block;}
                .actions{display:flex;gap:10px;flex-wrap:wrap;margin-top:16px;align-items:center;}
                .sendbox{border:1px solid #e5e7eb;border-radius:14px;background:#fafafa;padding:14px;margin-top:16px;}
                .sendbox label{display:block;font-size:12px;font-weight:900;text-transform:uppercase;color:#555;margin-bottom:8px;}
                .sendbox textarea{width:100%;min-height:92px;border:1px solid #d0d0d0;border-radius:10px;padding:10px 12px;font-weight:800;resize:vertical;font-family:Arial,Helvetica,sans-serif;}
                .note{font-size:12px;color:#555;font-weight:700;line-height:1.45;margin-top:14px;}
                @media(max-width:760px){.grid{grid-template-columns:1fr}.linkrow{flex-direction:column}.btn{width:100%;}}
            </style>
        </head>
        <body>
            <div class="wrap">
                <div class="head">
                    <h1>Acta generada</h1>
                    <p>El acta quedó registrada y lista para enviar a firma electrónica.</p>
                </div>

                <div class="body">
                    <div class="ok">✓ Acta generada correctamente. Copia este link y envíalo al colaborador para que firme electrónicamente.</div>

                    <div class="grid">
                        <div class="box"><span>Folio</span><b><?= h($folio) ?></b></div>
                        <div class="box"><span>Estado</span><b>Pendiente de firma</b></div>
                        <div class="box"><span>Colaborador</span><b><?= h($receptorNombre ?: 'N/A') ?></b></div>
                        <div class="box"><span>Sucursal</span><b><?= h($receptorSucursal ?: 'N/A') ?></b></div>
                        <div class="box"><span>Equipo</span><b><?= h($modeloTexto ?: 'N/A') ?></b></div>
                        <div class="box"><span>Número de serie</span><b><?= h($numeroSerie ?: 'N/A') ?></b></div>
                    </div>

                    <div class="linkbox">
                        <label>Link único para firmar</label>
                        <div class="linkrow">
                            <input type="text" id="linkFirma" value="<?= h($linkFirma) ?>" readonly>
                        </div>
                    </div>

                    <div class="sendbox">
                        <label>Mensaje listo para enviar</label>
                        <textarea id="mensajeFirma" readonly>Hola <?= h($receptorNombre ?: ''); ?>, te envío el acta de entrega del equipo <?= h($modeloTexto ?: ''); ?> para que puedas revisarla y firmarla electrónicamente.

Para abrir y firmar, haz clic en este enlace:
<?= h($linkFirma); ?>

Importante:
Si el enlace no abre al hacer clic, copia y pega la URL completa en el navegador.</textarea>
                    </div>

                    <div class="actions">
                        <button class="btn yellow" type="button" onclick="copiarLink()">Copiar link</button>
                        <button class="btn green icononly" type="button" onclick="enviarWhatsApp()" title="Enviar por WhatsApp" aria-label="Enviar por WhatsApp">
                            <img src="img/whatsapp.png" alt="WhatsApp">
                        </button>
                        <a class="btn outlook icononly" href="#" onclick="enviarCorreo();return false;" title="Enviar por correo" aria-label="Enviar por correo">
                            <img src="img/outlook.png" alt="Outlook">
                        </a>
                    </div>

                    <p class="note">
                        El correo no se envía automáticamente. Usa Outlook o WhatsApp para mandarlo manualmente.
                    </p>
                </div>
            </div>

            <script>
                function copiarTexto(valor, aviso){
                    if (navigator.clipboard && window.isSecureContext) {
                        navigator.clipboard.writeText(valor).then(function(){
                            alert(aviso);
                        }).catch(function(){
                            copiarTextoFallback(valor, aviso);
                        });
                    } else {
                        copiarTextoFallback(valor, aviso);
                    }
                }

                function copiarTextoFallback(valor, aviso){
                    const temp = document.createElement('textarea');
                    temp.value = valor;
                    temp.style.position = 'fixed';
                    temp.style.left = '-9999px';
                    document.body.appendChild(temp);
                    temp.focus();
                    temp.select();
                    document.execCommand('copy');
                    document.body.removeChild(temp);
                    alert(aviso);
                }

                function copiarLink(){
                    const input = document.getElementById('linkFirma');
                    copiarTexto(input.value, 'Link copiado.');
                }

                function enviarWhatsApp(){
                    const mensaje = document.getElementById('mensajeFirma').value;
                    window.open('https://wa.me/?text=' + encodeURIComponent(mensaje), '_blank');
                }

                function enviarCorreo(){
                    const mensaje = document.getElementById('mensajeFirma').value.trim();
                    const asunto = 'Firma de acta de entrega de equipo';
                    window.location.href = 'mailto:?subject=' + encodeURIComponent(asunto) + '&body=' + encodeURIComponent(mensaje);
                }
            </script>
        </body>
        </html>
        <?php
        exit;
    }

    header('Content-Type: text/html; charset=UTF-8');
    ?>
    <!DOCTYPE html>
    <html lang="es">
    <head>
        <meta charset="UTF-8">
        <title><?= h($tituloActa) ?></title>
        <style>
            @page{size:A4;margin:0;}
            *{box-sizing:border-box;}
            body{font-family:Arial,Helvetica,sans-serif;margin:0;background:#f1f3f6;color:#111;padding:24px;}
            .acta-page{width:816px;min-height:1056px;margin:0 auto;background:#fff;padding:54px 62px 46px;box-shadow:0 10px 28px rgba(0,0,0,.12);display:flex;flex-direction:column;}
            .actions{width:816px;margin:0 auto 14px;display:flex;justify-content:flex-end;align-items:center;gap:10px;}.screen-tip{font-size:12px;color:#555;font-weight:700;margin-right:auto;}
            .btn{height:38px;border:none;border-radius:8px;padding:0 14px;font-weight:900;text-transform:uppercase;cursor:pointer;}
            .btn.print{background:#ffc107;color:#111;}.btn.close{background:#111;color:#fff;}
            .doc-top{display:flex;justify-content:flex-end;margin-bottom:18px;}
            .doc-meta{text-align:right;font-size:11px;color:#444;font-weight:800;line-height:1.45;}
            .title{margin:18px auto 24px;text-align:center;border:1.5px solid #111;background:#fff;font-weight:900;font-size:14px;text-transform:uppercase;padding:7px 12px;width:430px;}
            .intro{font-size:13px;text-align:justify;line-height:1.65;margin:0 0 18px;}
            .section-title{font-weight:900;margin:18px 0 10px;font-size:13px;}
            .bullets{font-size:13px;line-height:1.55;margin:0 0 14px 22px;padding:0;}
            .bullets li{margin:5px 0;}
            .note{font-size:13px;text-align:justify;line-height:1.55;margin:12px 0;}
            .small{font-size:11px;color:#555;font-weight:700;}
            .firma-simple{display:grid;grid-template-columns:1fr 1fr;gap:72px;margin-top:auto;padding-top:34px;align-items:end;}
            .firma-box{min-height:130px;font-size:11px;color:#111;}
            .firma-info{min-height:42px;line-height:1.55;margin-bottom:34px;}
            .firma-line{border-top:1.5px solid #111;width:230px;margin:0 auto 6px;}
            .firma-name{text-align:center;font-weight:900;text-transform:uppercase;font-size:10.5px;}
            .firma-role{text-align:center;font-size:9px;color:#333;font-weight:800;text-transform:uppercase;margin-top:2px;}
            .firma-date{text-align:center;font-size:10px;color:#555;margin-top:10px;}
            @media print{
                body{background:#fff;padding:0;}
                .actions{display:none;}.screen-tip{display:none;}
                .acta-page{box-shadow:none;width:100%;min-height:100vh;margin:0;padding:38px 52px;display:flex;flex-direction:column;}
                .title{background:#fff !important;}
            }
        </style>
    </head>
    <body>
        <div class="actions">
            <span class="screen-tip">En imprimir, deja desactivado “Encabezados y pies de página”.</span>
            <button class="btn print" onclick="window.print()">Descargar / imprimir PDF</button>
            <button class="btn close" onclick="window.close()">Cerrar</button>
        </div>

        <main class="acta-page">
            <div class="doc-top">
                <div class="doc-meta">
                    Fecha: <?= h($fechaEntregaTexto) ?><br>
                    Sucursal: <?= h($receptorSucursal ?: '________________') ?>
                </div>
            </div>

            <div class="title"><?= h($tituloActa) ?></div>

            <p class="intro">
                Mediante el presente documento, <b>Treck S.A.</b>, con domicilio en <b>Santa Rosa N° 5220</b>,
                comuna de <b>San Joaquín</b>, ciudad de <b>Santiago</b>, a través del área de <b>Soporte TI</b>,
                hace entrega al colaborador <b><?= h($receptorNombre ?: '____________________________') ?></b>,
                perteneciente a la sucursal <b><?= h($receptorSucursal ?: '____________________________') ?></b>,
                de un equipo computacional para el desarrollo de sus funciones laborales, quien declara recibirlo
                en conformidad.
            </p>
            <div class="section-title">Características del equipo:</div>
            <ul class="bullets">
                <li>1 unidad de <b><?= h(mb_strtoupper($modeloTexto, 'UTF-8')) ?></b>.</li>
                <?php if ($numeroSerie !== ''): ?><li><b>Número de serie:</b> <?= h($numeroSerie) ?></li><?php endif; ?>
                <li><b>Accesorios entregados:</b> <?= h(implode(', ', $accesorios)) ?>.</li>
            </ul>

            <p class="note">
                Se deja constancia de que el equipo y sus accesorios son entregados bajo cuidado y custodia del colaborador,
                comprometiéndose a utilizarlos correctamente para fines laborales, mantenerlos en buen estado y no instalar
                software no autorizado por la empresa.
            </p>

            <p class="note">
                Asimismo, el colaborador se compromete a devolver el equipo y los accesorios en condiciones adecuadas cuando
                sean requeridos por la empresa o al término de su relación laboral.
            </p>

            <?php if ($observacionesActa !== ''): ?>
                <p class="note"><b>Observaciones:</b> <?= nl2br(h($observacionesActa)) ?></p>
            <?php endif; ?>

            <div class="firma-simple">
                <div class="firma-box">
                    <div class="firma-info">
                        <b>Treck S.A.</b><br>
                        RUT: 96.542.490-3
                    </div>

                    <div class="firma-line"></div>
                    <div class="firma-name"><?= h($entregaPor ?: 'Soporte TI') ?></div>
                    <div class="firma-role">Soporte TI</div>
                    <div class="firma-date">Fecha: <?= h($fechaEntregaTexto) ?></div>
                </div>

                <div class="firma-box">
                    <div class="firma-info">
                        <b><?= h($receptorNombre ?: '________________') ?></b><br>
                        Sucursal: <?= h($receptorSucursal ?: '________________') ?>
                    </div>

                    <div class="firma-line"></div>
                    <div class="firma-name"><?= h($receptorNombre ?: '________________') ?></div>
                    <div class="firma-role">Colaborador que recibe</div>
                    <div class="firma-date">Fecha: <?= h($fechaEntregaTexto) ?></div>
                </div>
            </div>

            <p class="small" style="margin-top:18px;">
                Documento generado desde el sistema de Soporte TI.
            </p>
        </main>
    </body>
    </html>
    <?php
    exit;
}

/* =========================================================
   INFORME: PC MÁS ANTIGUOS POR SUCURSAL
   ========================================================= */
if (isset($_GET['informe_pc_antiguos'])) {
    $sucursalInforme = trim((string)($_GET['sucursal'] ?? ''));
    $tituloInforme = trim((string)($_GET['titulo'] ?? ''));
    $limiteInforme = (int)($_GET['limite'] ?? 0);
    if ($limiteInforme < 0) $limiteInforme = 0;

    $where = [];
    $params = [];
    $where[] = "e.usuario_asignado IS NOT NULL AND TRIM(e.usuario_asignado) <> ''";
    $where[] = "(e.inactivo IS NULL OR TRIM(e.inactivo) = '' OR LOWER(TRIM(e.inactivo)) NOT IN ('si','sí','s','y','1','true','inactivo'))";
    $where[] = "e.fecha_compra IS NOT NULL AND TRIM(e.fecha_compra) <> '' AND e.fecha_compra <> '0000-00-00'";
    $where[] = "EXISTS (
        SELECT 1 FROM usuarios u
        WHERE LOWER(TRIM(u.nombre)) COLLATE utf8mb4_unicode_ci = LOWER(TRIM(e.usuario_asignado)) COLLATE utf8mb4_unicode_ci
          AND u.nombre IS NOT NULL AND TRIM(u.nombre) <> ''
          AND (u.bloqueado IS NULL OR TRIM(u.bloqueado) = '' OR LOWER(TRIM(u.bloqueado)) IN ('no','0','activo'))
          AND (u.f_desvinculado IS NULL OR TRIM(u.f_desvinculado) = '' OR u.f_desvinculado = '0000-00-00')
    )";

    if ($sucursalInforme !== '') {
        $where[] = "LOWER(TRIM(CONVERT(e.sucursal_usuario USING utf8mb4))) COLLATE utf8mb4_unicode_ci = LOWER(TRIM(CONVERT(? USING utf8mb4))) COLLATE utf8mb4_unicode_ci";
        $params[] = $sucursalInforme;
    }

    $sqlInforme = "SELECT e.* FROM equipos e WHERE " . implode(" AND ", $where) . " ORDER BY e.fecha_compra ASC, e.usuario_asignado ASC, e.nombre_equipo ASC";
    if ($limiteInforme > 0) $sqlInforme .= " LIMIT " . $limiteInforme;

    try {
        $stmtInf = $pdo->prepare($sqlInforme);
        $stmtInf->execute($params);
        $pcAntiguos = $stmtInf->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $pcAntiguos = [];
        $errorInforme = $e->getMessage();
    }

    $totalInforme = count($pcAntiguos);
    $sucursalTitulo = $sucursalInforme !== '' ? $sucursalInforme : 'Todas las sucursales';
    $tituloFinal = $tituloInforme !== '' ? $tituloInforme : 'PC más antiguos por sucursal';

    header('Content-Type: text/html; charset=UTF-8');
    ?>
    <!DOCTYPE html>
    <html lang="es">
    <head>
        <meta charset="UTF-8">
        <title><?= h($tituloFinal) ?></title>
        <style>
            *{box-sizing:border-box;} body{font-family:Arial,Helvetica,sans-serif;margin:0;background:#f1f3f6;color:#111;padding:26px;}
            .report{max-width:1180px;margin:0 auto;background:#fff;border-radius:16px;box-shadow:0 10px 30px rgba(0,0,0,.08);overflow:hidden;border-top:7px solid #111;}
            .head{padding:24px 28px;border-bottom:1px solid #e6e6e6;display:flex;justify-content:space-between;gap:20px;align-items:flex-start;}
            h1{margin:0;font-size:24px;text-transform:uppercase;letter-spacing:.4px;}.sub{margin-top:6px;color:#555;font-size:13px;font-weight:700;line-height:1.35;}
            .meta{text-align:right;font-size:12px;color:#555;font-weight:800;line-height:1.45;white-space:nowrap;}.summary{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;padding:18px 28px;background:#fafafa;border-bottom:1px solid #e6e6e6;}
            .card{border:1px solid #e5e5e5;border-left:5px solid #ffc107;border-radius:12px;background:#fff;padding:12px;}.card b{display:block;font-size:22px;margin-bottom:3px;}.card span{font-size:12px;color:#555;font-weight:800;text-transform:uppercase;}
            .content{padding:22px 28px;} table{width:100%;border-collapse:collapse;font-size:12px;} th{background:#111;color:#ffc107;text-align:left;padding:10px 9px;text-transform:uppercase;font-size:11px;} td{border-bottom:1px solid #ddd;padding:10px 9px;vertical-align:top;line-height:1.3;} tr:nth-child(even) td{background:#fafafa;}
            .strong{font-weight:900;}.muted{color:#666;font-size:11px;font-weight:700;}.mono{font-family:Consolas,monospace;font-weight:900;}.old{font-weight:900;color:#b36b00;}.empty{padding:22px;border:1px dashed #bbb;border-radius:12px;background:#fafafa;text-align:center;font-weight:900;color:#555;}.actions{display:flex;gap:10px;justify-content:flex-end;margin:0 0 16px;}.btn{height:38px;border:none;border-radius:9px;padding:0 14px;font-weight:900;text-transform:uppercase;cursor:pointer;}.btn.print{background:#ffc107;color:#111;}.btn.close{background:#111;color:#fff;}

            .firma-simple{display:grid;grid-template-columns:1fr 1fr;gap:72px;margin-top:auto;padding-top:34px;align-items:end;}
            .firma-box{min-height:130px;font-size:11px;color:#111;}
            .firma-info{min-height:42px;line-height:1.55;margin-bottom:34px;}
            .firma-line{border-top:1.5px solid #111;width:230px;margin:0 auto 6px;}
            .firma-name{text-align:center;font-weight:900;text-transform:uppercase;font-size:10.5px;}
            .firma-role{text-align:center;font-size:9px;color:#333;font-weight:800;text-transform:uppercase;margin-top:2px;}
            .firma-date{text-align:center;font-size:10px;color:#555;margin-top:10px;}

            @media print{body{background:#fff;padding:0}.report{box-shadow:none;border-radius:0}.actions{display:none}th{background:#111!important;color:#ffc107!important;-webkit-print-color-adjust:exact;print-color-adjust:exact;}}
    

        /* === AJUSTE SOLO LISTADO, MISMO ESTILO QUE usuarios.php === */
        .topbar{
            min-height:78px;
            height:auto;
            padding:16px 30px;
            gap:18px;
        }
        .topbar h1{font-size:22px;line-height:1.1;}
        .topbar p{font-size:13px;font-weight:500;color:#555;}
        .top-actions{gap:10px;flex-wrap:wrap;}
        .top-pill{height:40px;border-radius:999px;padding:0 16px;font-size:12px;}
        .page{
            height:calc(100vh - 78px);
            overflow-y:auto;
            padding:28px 32px 34px;
            display:block;
        }
        .right-column{
            height:auto;
            min-height:0;
            overflow:visible;
        }
        .list-box{
            height:auto;
            overflow:visible;
        }
        .list-header{
            margin-bottom:12px;
        }
        .list-header h2{
            font-size:22px;
            letter-spacing:.3px;
        }
        .list-header p{
            font-size:13px;
            color:#555;
            font-weight:500;
        }
        .equipos-summary-grid{
            display:grid;
            grid-template-columns:repeat(4,minmax(0,1fr));
            gap:14px;
            margin:10px 0 16px;
        }
        .equipos-summary-card{
            background:#fff;
            border:1px solid #e5e7eb;
            border-left:4px solid var(--yellow);
            border-radius:12px;
            box-shadow:0 6px 18px rgba(0,0,0,.04);
            min-height:72px;
            padding:14px 16px;
            display:flex;
            flex-direction:column;
            justify-content:center;
        }
        .equipos-summary-card b{
            font-size:23px;
            font-weight:900;
            line-height:1;
        }
        .equipos-summary-card span{
            margin-top:7px;
            color:#555;
            font-size:11px;
            font-weight:900;
            text-transform:uppercase;
        }
        .filters-top{
            display:grid;
            grid-template-columns:minmax(420px,1fr) 180px 190px;
            gap:12px;
            align-items:center;
            margin:14px 0 18px;
        }
        .search-wrap input,
        #filterLibres,
        .btn-reset{
            height:46px;
            border-radius:999px !important;
        }
        #filterLibres{
            width:100% !important;
        }
        .table-scroll{
            height:calc(100vh - 342px);
            overflow-y:auto;
            overflow-x:hidden;
            padding-right:8px;
        }
        #eqTable{
            width:100%;
            border-collapse:separate;
            border-spacing:0 8px;
            table-layout:fixed;
        }
        #eqTable thead th{
            top:0;
            background:var(--gray-bg);
            border-bottom:2px solid #111;
            color:#555;
            padding:8px 12px 9px;
            font-size:11px;
        }
        #eqTable tbody tr{cursor:default;}
        #eqTable tbody tr:hover{background:#fff8dd;transform:none;}
        #eqTable tbody td{
            height:58px;
            background:#fff;
            border-top:2px solid #111;
            border-bottom:2px solid #111;
            padding:9px 12px;
        }
        #eqTable tbody td:first-child{border-left:2px solid #111;border-radius:10px 0 0 10px;}
        #eqTable tbody td:last-child{border-right:2px solid #111;border-radius:0 10px 10px 0;}
        .main-cell b{font-size:14px;}
        .main-cell span,.cell-small{font-size:11px;color:#444;}

        .btn-row-delete {
            width:32px !important;
            height:32px !important;
            min-width:32px !important;
            border:2px solid #111 !important;
            border-radius:9px !important;
            background:#dc3545 !important;
            color:#111 !important;
            font-size:0 !important;
            font-weight:900 !important;
            cursor:pointer;
            display:inline-flex !important;
            align-items:center;
            justify-content:center;
            padding:0 !important;
            box-shadow:none !important;
            line-height:1;
        }
        .btn-row-delete i { color:#111 !important; font-size:15px !important; margin:0 !important; }
        .btn-row-delete:hover { background:#c92f3f !important; color:#111 !important; filter:none; transform:translateY(-1px); }
        @media (max-width:1250px){
            .page{height:auto;overflow-y:visible;}
            .filters-top{grid-template-columns:1fr;}
            .equipos-summary-grid{grid-template-columns:repeat(2,minmax(0,1fr));}
            .table-scroll{height:650px;overflow-x:auto;}
            #eqTable{min-width:980px;}
        }
        @media (max-width:720px){
            .topbar{align-items:flex-start;flex-direction:column;padding:18px;}
            .page{padding:18px;}
            .equipos-summary-grid{grid-template-columns:1fr;}
        }

    
/* TOPBAR EQUIPOS INLINE FIX */
@media (max-width:1180px){
    .equipos-topbar{
        height:auto !important;
        min-height:72px !important;
        flex-direction:column !important;
        align-items:flex-start !important;
        padding:14px 18px !important;
    }
    .equipos-actions{
        margin-left:0 !important;
        width:100% !important;
        flex-wrap:wrap !important;
        justify-content:flex-start !important;
    }
}

</style>
    </head>
    <body>
        <div class="report">
            <div class="head"><div><h1><?= h($tituloFinal) ?></h1><div class="sub">Sucursal: <b><?= h($sucursalTitulo) ?></b><br>Solo considera usuarios activos con PC asignado, equipo activo y fecha de compra válida.</div></div><div class="meta">Generado: <?= h(date('d-m-Y H:i')) ?><br>Total encontrados: <?= (int)$totalInforme ?></div></div>
            <div class="summary"><div class="card"><b><?= (int)$totalInforme ?></b><span>PC listados</span></div><div class="card"><b><?= h($sucursalTitulo) ?></b><span>Sucursal</span></div><div class="card"><b><?= $limiteInforme > 0 ? (int)$limiteInforme : 'Todos' ?></b><span>Límite</span></div></div>
            <div class="content"><div class="actions"><button class="btn print" onclick="window.print()">Descargar / imprimir PDF</button><button class="btn close" onclick="window.close()">Cerrar</button></div>
                <?php if (!empty($errorInforme ?? '')): ?><div class="empty">Error al generar informe: <?= h($errorInforme) ?></div>
                <?php elseif (!$pcAntiguos): ?><div class="empty">No se encontraron PC activos con usuario activo y fecha de compra para esta sucursal.</div>
                <?php else: ?>
                    <table><thead><tr><th>#</th><th>Usuario activo</th><th>Sucursal / área</th><th>Equipo</th><th>MAC / S/N</th><th>Compra</th><th>Antigüedad</th><th>Hardware</th></tr></thead><tbody>
                    <?php foreach ($pcAntiguos as $i => $pc): ?>
                        <tr><td class="strong"><?= $i + 1 ?></td><td><div class="strong"><?= h($pc['usuario_asignado'] ?? 'Sin usuario') ?></div><div class="muted"><?= h($pc['estado_equipo'] ?? '') ?></div></td><td><div class="strong"><?= h($pc['sucursal_usuario'] ?? 'Sin sucursal') ?></div><div class="muted"><?= h($pc['area_usuario'] ?? '') ?></div></td><td><div class="strong"><?= h($pc['nombre_equipo'] ?? 'Sin nombre') ?></div><div class="muted"><?= h(($pc['tipo_equipo'] ?? '') . ' · ' . ($pc['marca_modelo'] ?? '')) ?></div></td><td><div class="mono"><?= h($pc['mac'] ?? '') ?></div><div class="muted">S/N: <?= h($pc['numero_serie'] ?? 'N/A') ?></div></td><td class="strong"><?= h(fechaCompraPc($pc['fecha_compra'] ?? '')) ?></td><td class="old"><?= h(antiguedadPcTexto($pc['fecha_compra'] ?? '')) ?></td><td><div><?= h(($pc['procesador'] ?? 'N/A') . ' | RAM ' . ($pc['memoria'] ?? 'N/A')) ?></div><div class="muted"><?= h(($pc['tipo_disco'] ?? 'N/A') . ' | ' . ($pc['windows'] ?? 'N/A')) ?></div></td></tr>
                    <?php endforeach; ?>
                    </tbody></table>
                <?php endif; ?>
            </div>
        </div>
    </body>
    </html>
    <?php
    exit;
}

/* =========================================================
   EXPORTAR EXCEL: PC ASIGNADOS A USUARIOS ACTIVOS
   - Solo considera equipos que actualmente tienen un usuario asignado.
   - El usuario debe existir en la tabla usuarios y estar activo.
   - Incluye equipos aunque su fecha de compra esté vacía, para poder
     detectar qué registros deben completarse antes de la renovación.
   ========================================================= */
if (isset($_GET['exportar_pc_usuarios_activos'])) {
    if (function_exists('bloquearSiNoAdmin')) {
        bloquearSiNoAdmin();
    }

    $sqlPcUsuariosActivos = "
        SELECT e.*
        FROM equipos e
        WHERE e.usuario_asignado IS NOT NULL
          AND TRIM(e.usuario_asignado) <> ''
          AND EXISTS (
              SELECT 1
              FROM usuarios u
              WHERE LOWER(TRIM(CONVERT(u.nombre USING utf8mb4))) COLLATE utf8mb4_unicode_ci
                    = LOWER(TRIM(CONVERT(e.usuario_asignado USING utf8mb4))) COLLATE utf8mb4_unicode_ci
                AND u.nombre IS NOT NULL
                AND TRIM(u.nombre) <> ''
                AND (
                    u.bloqueado IS NULL
                    OR TRIM(u.bloqueado) = ''
                    OR LOWER(TRIM(u.bloqueado)) NOT IN (
                        'si','sí','s','1','true',
                        'bloqueado','bloqueada',
                        'inactivo','inactiva',
                        'desvinculado','desvinculada'
                    )
                )
                AND (
                    u.f_desvinculado IS NULL
                    OR TRIM(u.f_desvinculado) = ''
                    OR u.f_desvinculado = '0000-00-00'
                )
          )
        ORDER BY
          CASE
              WHEN e.fecha_compra IS NULL
                OR TRIM(e.fecha_compra) = ''
                OR e.fecha_compra = '0000-00-00'
              THEN 1
              ELSE 0
          END ASC,
          e.fecha_compra ASC,
          e.sucursal_usuario ASC,
          e.usuario_asignado ASC,
          e.nombre_equipo ASC,
          e.mac ASC
    ";

    try {
        $stmtPcUsuariosActivos = $pdo->query($sqlPcUsuariosActivos);
        $rowsPcUsuariosActivos = $stmtPcUsuariosActivos->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $rowsPcUsuariosActivos = [];
    }

    $nombreArchivo = 'pc_usuarios_activos_' . date('Ymd_His') . '.xls';

    header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $nombreArchivo . '"');
    header('Cache-Control: max-age=0');

    echo "\xEF\xBB\xBF";
    ?>
    <html>
    <head>
        <meta charset="UTF-8">
        <style>
            body{font-family:Arial,sans-serif;font-size:11px;color:#111;}
            h2{margin:0 0 5px;font-size:18px;}
            .meta{margin:0 0 12px;color:#444;font-weight:bold;}
            table{border-collapse:collapse;font-family:Arial,sans-serif;font-size:11px;}
            th{background:#111;color:#ffc107;font-weight:bold;border:1px solid #333;padding:7px;}
            td{border:1px solid #999;padding:5px;mso-number-format:"\@";}
            .date{mso-number-format:"dd-mm-yyyy";}
            .sin-fecha{background:#fff3cd;font-weight:bold;}
        </style>
    </head>
    <body>
        <h2>PC ASIGNADOS A USUARIOS ACTIVOS</h2>
        <div class="meta">
            Generado: <?= h(date('d-m-Y H:i')) ?> |
            Total de PC encontrados: <?= count($rowsPcUsuariosActivos) ?>
        </div>

        <table>
            <thead>
                <tr>
                    <th>Usuario activo</th>
                    <th>Sucursal</th>
                    <th>Área</th>
                    <th>Fecha compra</th>
                    <th>Antigüedad</th>
                    <th>Nombre equipo</th>
                    <th>MAC</th>
                    <th>Tipo equipo</th>
                    <th>Marca / modelo</th>
                    <th>Número serie</th>
                    <th>Estado equipo</th>
                    <th>Activo / Inactivo</th>
                    <th>Procesador</th>
                    <th>Memoria RAM</th>
                    <th>Tipo disco</th>
                    <th>Windows</th>
                    <th>Licencia Windows</th>
                    <th>OC SAP</th>
                    <th>Costo</th>
                    <th>Último formateo</th>
                    <th>Última mantención</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rowsPcUsuariosActivos as $e): ?>
                    <?php
                        $inactivo = strtolower(trim((string)($e['inactivo'] ?? '')));
                        $estadoActivo = in_array(
                            $inactivo,
                            ['si','sí','s','y','1','true','inactivo'],
                            true
                        ) ? 'Inactivo' : 'Activo';

                        $fechaCompraValida = fechaCompraPcValida($e['fecha_compra'] ?? '');
                    ?>
                    <tr>
                        <td><?= h($e['usuario_asignado'] ?? '') ?></td>
                        <td><?= h($e['sucursal_usuario'] ?? '') ?></td>
                        <td><?= h($e['area_usuario'] ?? '') ?></td>
                        <td class="<?= $fechaCompraValida ? 'date' : 'sin-fecha' ?>">
                            <?= $fechaCompraValida
                                ? h(fechaInput($e['fecha_compra'] ?? ''))
                                : 'SIN FECHA REGISTRADA' ?>
                        </td>
                        <td><?= h(antiguedadPcTexto($e['fecha_compra'] ?? '')) ?></td>
                        <td><?= h($e['nombre_equipo'] ?? '') ?></td>
                        <td><?= h($e['mac'] ?? '') ?></td>
                        <td><?= h($e['tipo_equipo'] ?? '') ?></td>
                        <td><?= h($e['marca_modelo'] ?? '') ?></td>
                        <td><?= h($e['numero_serie'] ?? '') ?></td>
                        <td><?= h($e['estado_equipo'] ?? '') ?></td>
                        <td><?= h($estadoActivo) ?></td>
                        <td><?= h($e['procesador'] ?? '') ?></td>
                        <td><?= h($e['memoria'] ?? '') ?></td>
                        <td><?= h($e['tipo_disco'] ?? '') ?></td>
                        <td><?= h($e['windows'] ?? '') ?></td>
                        <td><?= h($e['nlicencia'] ?? '') ?></td>
                        <td><?= h($e['oc_sap'] ?? '') ?></td>
                        <td><?= h($e['costo'] ?? '') ?></td>
                        <td class="date"><?= h(fechaInput($e['ultimo_formateo'] ?? '')) ?></td>
                        <td class="date"><?= h(fechaInput($e['ultima_mantencion'] ?? '')) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </body>
    </html>
    <?php
    exit;
}

/* =========================================================
   EXPORTAR EXCEL: LISTADO GENERAL DE PC
   ========================================================= */
if (isset($_GET['exportar_excel'])) {
    if (function_exists('bloquearSiNoAdmin')) {
        bloquearSiNoAdmin();
    }

    $estadoExcel = trim((string)($_GET['estado'] ?? ''));
    $sucursalExcel = trim((string)($_GET['sucursal'] ?? ''));
    $compraDesde = trim((string)($_GET['compra_desde'] ?? ''));
    $compraHasta = trim((string)($_GET['compra_hasta'] ?? ''));

    $whereExcel = [];
    $paramsExcel = [];

    if ($estadoExcel === 'activos') {
        $whereExcel[] = "(inactivo IS NULL OR TRIM(inactivo) = '' OR LOWER(TRIM(inactivo)) NOT IN ('si','sí','s','y','1','true','inactivo'))";
    } elseif ($estadoExcel === 'inactivos') {
        $whereExcel[] = "LOWER(TRIM(COALESCE(inactivo,''))) IN ('si','sí','s','y','1','true','inactivo')";
    } elseif ($estadoExcel === 'asignados') {
        $whereExcel[] = "usuario_asignado IS NOT NULL AND TRIM(usuario_asignado) <> ''";
    } elseif ($estadoExcel === 'libres') {
        $whereExcel[] = "(usuario_asignado IS NULL OR TRIM(usuario_asignado) = '')";
    }

    if ($sucursalExcel !== '') {
        $whereExcel[] = "LOWER(TRIM(CONVERT(sucursal_usuario USING utf8mb4))) COLLATE utf8mb4_unicode_ci = LOWER(TRIM(CONVERT(? USING utf8mb4))) COLLATE utf8mb4_unicode_ci";
        $paramsExcel[] = $sucursalExcel;
    }

    if ($compraDesde !== '') {
        $whereExcel[] = "fecha_compra >= ?";
        $paramsExcel[] = $compraDesde;
    }

    if ($compraHasta !== '') {
        $whereExcel[] = "fecha_compra <= ?";
        $paramsExcel[] = $compraHasta;
    }

    $sqlExcel = "SELECT * FROM equipos";
    if ($whereExcel) $sqlExcel .= " WHERE " . implode(" AND ", $whereExcel);
    $sqlExcel .= " ORDER BY sucursal_usuario ASC, usuario_asignado ASC, nombre_equipo ASC, mac ASC";

    try {
        $stmtExcel = $pdo->prepare($sqlExcel);
        $stmtExcel->execute($paramsExcel);
        $rowsExcel = $stmtExcel->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $rowsExcel = [];
    }

    $nombreArchivo = 'equipos_' . date('Ymd_His') . '.xls';
    header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $nombreArchivo . '"');
    header('Cache-Control: max-age=0');

    echo "\xEF\xBB\xBF";
    ?>
    <html>
    <head>
        <meta charset="UTF-8">
        <style>
            table{border-collapse:collapse;font-family:Arial,sans-serif;font-size:11px;}
            th{background:#111;color:#ffc107;font-weight:bold;border:1px solid #333;padding:6px;}
            td{border:1px solid #999;padding:5px;mso-number-format:"\@";}
            .date{mso-number-format:"dd-mm-yyyy";}
        </style>
    </head>
    <body>
        <table>
            <thead>
                <tr>
                    <th>MAC</th>
                    <th>Nombre equipo</th>
                    <th>Usuario asignado</th>
                    <th>Sucursal</th>
                    <th>Area</th>
                    <th>Estado equipo</th>
                    <th>Activo/Inactivo</th>
                    <th>Fecha compra</th>
                    <th>Antiguedad</th>
                    <th>Tipo equipo</th>
                    <th>Marca / modelo</th>
                    <th>Numero serie</th>
                    <th>Procesador</th>
                    <th>Memoria RAM</th>
                    <th>Tipo disco</th>
                    <th>Windows</th>
                    <th>Licencia Windows</th>
                    <th>En dominio</th>
                    <th>Impresora asignada</th>
                    <th>Conexion remota</th>
                    <th>OC SAP</th>
                    <th>Costo</th>
                    <th>Ultimo formateo</th>
                    <th>Ultima mantencion</th>
                    <th>Categoria</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rowsExcel as $e): ?>
                    <?php
                        $inactivo = strtolower(trim((string)($e['inactivo'] ?? '')));
                        $estadoActivo = in_array($inactivo, ['si','sí','s','y','1','true','inactivo'], true) ? 'Inactivo' : 'Activo';
                    ?>
                    <tr>
                        <td><?= h($e['mac'] ?? '') ?></td>
                        <td><?= h($e['nombre_equipo'] ?? '') ?></td>
                        <td><?= h($e['usuario_asignado'] ?? '') ?></td>
                        <td><?= h($e['sucursal_usuario'] ?? '') ?></td>
                        <td><?= h($e['area_usuario'] ?? '') ?></td>
                        <td><?= h($e['estado_equipo'] ?? '') ?></td>
                        <td><?= h($estadoActivo) ?></td>
                        <td class="date"><?= h(fechaInput($e['fecha_compra'] ?? '')) ?></td>
                        <td><?= h(antiguedadPcTexto($e['fecha_compra'] ?? '')) ?></td>
                        <td><?= h($e['tipo_equipo'] ?? '') ?></td>
                        <td><?= h($e['marca_modelo'] ?? '') ?></td>
                        <td><?= h($e['numero_serie'] ?? '') ?></td>
                        <td><?= h($e['procesador'] ?? '') ?></td>
                        <td><?= h($e['memoria'] ?? '') ?></td>
                        <td><?= h($e['tipo_disco'] ?? '') ?></td>
                        <td><?= h($e['windows'] ?? '') ?></td>
                        <td><?= h($e['nlicencia'] ?? '') ?></td>
                        <td><?= h($e['en_dominio'] ?? '') ?></td>
                        <td><?= h($e['impresora_asig'] ?? '') ?></td>
                        <td><?= h($e['conexion_remota'] ?? '') ?></td>
                        <td><?= h($e['oc_sap'] ?? '') ?></td>
                        <td><?= h($e['costo'] ?? '') ?></td>
                        <td class="date"><?= h(fechaInput($e['ultimo_formateo'] ?? '')) ?></td>
                        <td class="date"><?= h(fechaInput($e['ultima_mantencion'] ?? '')) ?></td>
                        <td><?= h($e['categoria'] ?? '') ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </body>
    </html>
    <?php
    exit;
}

/* =========================================================
   GUARDAR / ACTUALIZAR EQUIPO
   ========================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (function_exists('bloquearSiNoAdmin')) {
        bloquearSiNoAdmin();
    }

    $mac_original = normalizarMacEquipo($_POST['mac_original'] ?? '');
    $asignar_rut = normalizarMacEquipo($_POST['asignar_rut'] ?? ''); // normalizar rut es util aca tambien porque limpia caracteres
    $asignar_rut = trim((string)($_POST['asignar_rut'] ?? ''));
    /* Solo se tocan los campos que vengan en el formulario: así un formulario
       parcial (el maestro de equipos) no borra la OC, el costo ni las fechas. */
    $camposEnviados = [];
    $datos = [];
    foreach ($campos_equipo as $campo) {
        if (!array_key_exists($campo, $_POST)) continue;
        $camposEnviados[] = $campo;
        $datos[$campo] = valorPost($campo);
    }

    if (isset($datos['mac'])) $datos['mac'] = normalizarMacEquipo($datos['mac']);
    if (isset($datos['costo'])) $datos['costo'] = $datos['costo'] !== '' ? (float)$datos['costo'] : 0;
    if (isset($datos['inactivo'])) $datos['inactivo'] = $datos['inactivo'] !== '' ? $datos['inactivo'] : 'No';

    foreach (['fecha_compra', 'ultimo_formateo', 'ultima_mantencion'] as $campo_fecha) {
        if (array_key_exists($campo_fecha, $datos) && $datos[$campo_fecha] === '') {
            $datos[$campo_fecha] = null;
        }
    }
    if (!isset($datos['mac'])) $datos['mac'] = $mac_original;

    if ($datos['mac'] === '') {
        die('MAC_REQUERIDA: debes ingresar la MAC principal del equipo.');
    }

    // Lógica para asignar/desasignar usuario
    $usuarioAsignado = null;
    if ($asignar_rut !== '') {
        $stmtUser = $pdo->prepare("SELECT rut, dv, nombre, sucursal, area, cargo FROM usuarios WHERE rut = ? LIMIT 1");
        $stmtUser->execute([$asignar_rut]);
        $usuarioAsignado = $stmtUser->fetch(PDO::FETCH_ASSOC);
    }

    if ($usuarioAsignado) {
        /* Al elegir un usuario, su sucursal y área manda. */
        $datos['usuario_asignado'] = trim((string)($usuarioAsignado['nombre'] ?? ''));
        $datos['sucursal_usuario'] = trim((string)($usuarioAsignado['sucursal'] ?? ''));
        $datos['area_usuario'] = trim((string)($usuarioAsignado['area'] ?? ''));
        foreach (['usuario_asignado', 'sucursal_usuario', 'area_usuario'] as $campoUsr) {
            if (!in_array($campoUsr, $camposEnviados, true)) $camposEnviados[] = $campoUsr;
        }
    } elseif (isset($_POST['desasignar_usuario'])) {
        /* Desasignar explícitamente: el equipo queda libre pero conserva su
           sucursal si el formulario la manda. */
        $datos['usuario_asignado'] = '';
        $datos['area_usuario'] = '';
        foreach (['usuario_asignado', 'area_usuario'] as $campoUsr) {
            if (!in_array($campoUsr, $camposEnviados, true)) $camposEnviados[] = $campoUsr;
        }
    }

    // Buscamos si el equipo ya tenía un usuario asignado distinto
    $equipoAnterior = [];
    $prevUser = null;
    if ($mac_original !== '') {
        $stmtPrev = $pdo->prepare("SELECT * FROM equipos WHERE mac = ? LIMIT 1");
        $stmtPrev->execute([$mac_original]);
        $equipoAnterior = $stmtPrev->fetch(PDO::FETCH_ASSOC) ?: [];
    } else {
        $stmtPrev = $pdo->prepare("SELECT * FROM equipos WHERE mac = ? LIMIT 1");
        $stmtPrev->execute([$datos['mac']]);
        $equipoAnterior = $stmtPrev->fetch(PDO::FETCH_ASSOC) ?: [];
    }
    $prevUser = trim((string)($equipoAnterior['usuario_asignado'] ?? ''));

    /* Cómo queda el equipo: lo enviado manda, y lo que el formulario no trae
       se mantiene con lo que ya estaba guardado. Así un formulario parcial no
       borra datos ni al equipo ni a la ficha del usuario. */
    $equipoFinal = array_merge(is_array($equipoAnterior) ? $equipoAnterior : [], $datos);

    if ($mac_original === '') {
        $cols = implode(', ', $campos_equipo);
        $marks = implode(', ', array_fill(0, count($campos_equipo), '?'));
        $stmt = $pdo->prepare("INSERT INTO equipos ($cols) VALUES ($marks)");
        $stmt->execute(array_map(fn($c) => $datos[$c] ?? '', $campos_equipo));
    } else {
        /* Se actualiza solo lo que vino en el formulario. */
        $camposUpdate = array_values(array_unique($camposEnviados));
        if ($camposUpdate) {
            $sets = implode(', ', array_map(fn($c) => "$c = ?", $camposUpdate));
            $stmt = $pdo->prepare("UPDATE equipos SET $sets WHERE mac = ?");
            $params = array_map(fn($c) => $datos[$c], $camposUpdate);
            $params[] = $mac_original;
            $stmt->execute($params);
        }
    }

    /* Se compara con CÓMO QUEDA el equipo, no con lo que vino en el formulario:
       si el formulario no trae el usuario asignado —la ficha del equipo no lo
       edita, eso se hace en usuarios— el equipo no cambió de manos y no se debe
       anotar ninguna reasignación. */
    registrarHistorialEquipo(
        $pdo,
        $equipoAnterior,
        $equipoFinal,
        $mac_original === '' ? 'Registro inicial' : (trim((string)($equipoFinal['usuario_asignado'] ?? '')) === '' ? 'Desasignación' : 'Reasignación'),
        'equipos.php',
        $mac_original === '' ? 'Equipo creado desde equipos.php.' : 'Cambio guardado desde equipos.php.'
    );

    // Sincronización a la tabla usuarios
    try {
        // 1. Si había un usuario asignado a esta MAC y se desasignó o cambió a otro, se lo quitamos en la tabla usuarios.
        if ($prevUser && $prevUser !== trim((string)($equipoFinal['usuario_asignado'] ?? ''))) {
            $pdo->prepare("UPDATE usuarios SET mac_asig = NULL, nombre_equipo = NULL, tipo_equipo = NULL, procesador = NULL, memoria = NULL, windows = NULL WHERE nombre = ? AND (mac_asig = ? OR mac_asig = ?)")
                ->execute([$prevUser, $mac_original, $datos['mac']]);
        }

        // 2. Si hay un usuario nuevo asignado, le inyectamos los datos técnicos a su fila.
        if ($usuarioAsignado) {
            $pdo->prepare("UPDATE usuarios SET mac_asig = ?, nombre_equipo = ?, tipo_equipo = ?, procesador = ?, memoria = ?, windows = ? WHERE rut = ?")
                ->execute([
                    $datos['mac'],
                    $equipoFinal['nombre_equipo'] ?? '',
                    $equipoFinal['tipo_equipo'] ?? '',
                    $equipoFinal['procesador'] ?? '',
                    $equipoFinal['memoria'] ?? '',
                    $equipoFinal['windows'] ?? '',
                    $asignar_rut
                ]);
        }
    } catch (PDOException $e) {
        // En caso de faltar columnas en usuarios, no aborta el guardado principal.
    }

    /* En la ventana incrustada no se navega: se avisa a la página de atrás. */
    if ($embed_equipo) {
        header('Location: equipos.php?embed=1&guardado=1&editar=' . rawurlencode($datos['mac']));
        exit;
    }
    if ($volver_sucursal_equipo !== '') {
        header('Location: sucursales_infra.php?sucursal=' . rawurlencode($volver_sucursal_equipo));
        exit;
    }
    header('Location: equipos.php?buscar=' . urlencode($datos['mac']));
    exit;
}

/* =========================================================
   ELIMINAR EQUIPO
   ========================================================= */
if (isset($_GET['delete'])) {
    if (function_exists('bloquearSiNoAdmin')) {
        bloquearSiNoAdmin();
    }

    $mac_a_borrar = normalizarMacEquipo($_GET['delete']);
    if ($mac_a_borrar !== '') {
        /* No se borra de inmediato: pasa a la papelera y se puede recuperar
           durante 30 días. */
        require_once 'papelera_lib.php';
        $stEqB = $pdo->prepare('SELECT id, nombre_equipo, sucursal_usuario FROM equipos WHERE mac = ? LIMIT 1');
        $stEqB->execute([$mac_a_borrar]);
        $datosEqB = $stEqB->fetch(PDO::FETCH_ASSOC) ?: [];
        $enviadoEqB = false;
        if (!empty($datosEqB['id'])) {
            $etiquetaEqB = trim(($datosEqB['nombre_equipo'] ?: 'Equipo') . ' · ' . $mac_a_borrar);
            $enviadoEqB = enviarAPapelera($pdo, 'equipos', 'equipos', (int)$datosEqB['id'],
                $etiquetaEqB, (string)($datosEqB['sucursal_usuario'] ?? ''));
        }
        if (!$enviadoEqB) $pdo->prepare('DELETE FROM equipos WHERE mac = ?')->execute([$mac_a_borrar]);
        try {
            $pdo->prepare("
                UPDATE usuarios
                SET mac_asig = NULL,
                    nombre_equipo = NULL,
                    tipo_equipo = NULL,
                    procesador = NULL,
                    memoria = NULL,
                    windows = NULL,
                    tarjeta_wifi = NULL
                WHERE UPPER(REPLACE(REPLACE(REPLACE(COALESCE(mac_asig, ''), ':', ''), '-', ''), ' ', '')) = UPPER(REPLACE(REPLACE(REPLACE(?, ':', ''), '-', ''), ' ', ''))
            " )->execute([$mac_a_borrar]);
        } catch (PDOException $e) {
            // No bloquea el borrado.
        }
    }

    header('Location: equipos.php');
    exit;
}

/* =========================================================
   LECTURA
   ========================================================= */
$equipos = [];
/* En la ventana incrustada solo se muestra el formulario: no hace falta traer
   los cientos de equipos del listado ni su historial. */
if (!$embed_equipo) {
    try {
        $stmt = $pdo->query('SELECT * FROM equipos ORDER BY nombre_equipo ASC, mac ASC');
        $equipos = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $equipos = [];
    }
}

$historial_equipos = [];
try {
    if ($embed_equipo) throw new RuntimeException('sin historial en la ventana');
    $stmtHist = $pdo->query("
        SELECT *
        FROM equipos_historial_asignaciones
        ORDER BY creado_en DESC, id DESC
    ");
    foreach ($stmtHist->fetchAll(PDO::FETCH_ASSOC) as $hRow) {
        $keyHist = macKeyHistorialEquipo($hRow['equipo_mac'] ?? '');
        if ($keyHist === '') continue;
        if (!isset($historial_equipos[$keyHist])) $historial_equipos[$keyHist] = [];
        $historial_equipos[$keyHist][] = $hRow;
    }
} catch (Throwable $e) {
    $historial_equipos = [];
}

$total_equipos = count($equipos);
$total_activos = 0;
$total_inactivos = 0;
$total_sin_usuario = 0;

foreach ($equipos as $e) {
    $inactivo = strtolower(trim((string)($e['inactivo'] ?? '')));
    $esInactivo = in_array($inactivo, ['si', 'sí', 's', 'y', '1'], true);
    if ($esInactivo) $total_inactivos++; else $total_activos++;

    if (trim((string)($e['usuario_asignado'] ?? '')) === '') {
        $total_sin_usuario++;
    }
}

$sucursales_equipos = [];
foreach ($equipos as $e) {
    $suc = trim((string)($e['sucursal_usuario'] ?? ''));
    if ($suc !== '' && strtoupper($suc) !== 'NULL' && !in_array($suc, $sucursales_equipos, true)) {
        $sucursales_equipos[] = $suc;
    }
}
natcasesort($sucursales_equipos);
$sucursales_equipos = array_values($sucursales_equipos);

$buscar_inicial = trim((string)($_GET['buscar'] ?? ($_GET['mac'] ?? '')));
$mac_inicial = normalizarMacEquipo($_GET['mac'] ?? '');
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Equipos - Soporte IT</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <link rel="stylesheet" href="css/estilos.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    

    <style>
        

        :root {
            --black:#111;
            --yellow:#ffc107;
            --cyan:#17a2b8;
            --red:#dc3545;
            --green:#28a745;
            --gray-bg:#f1f3f6;
            --muted:#666;
        }
        * { box-sizing: border-box; }
        body {
            margin:0;
            background:var(--gray-bg);
            color:#111;
            font-family:Arial, Helvetica, sans-serif;
            overflow:hidden;
        }
        .main-content {
            height:100vh;
            overflow:hidden;
            display:flex;
            flex-direction:column;
            background:var(--gray-bg);
        }
        .topbar {
            height:72px;
            background:#fff;
            border-bottom:1px solid #ddd;
            display:flex;
            align-items:center;
            justify-content:space-between;
            padding:0 30px;
            flex:0 0 auto;
        }
        .topbar h1 { margin:0; font-size:21px; font-weight:900; }
        .topbar p { margin:4px 0 0; font-size:13px; color:#555; }
        .top-actions { display:flex; gap:10px; align-items:center; flex-wrap:wrap; justify-content:flex-end; }
        .top-pill {
            height:38px;
            padding:0 16px;
            border-radius:999px;
            border:none;
            font-weight:900;
            text-transform:uppercase;
            display:inline-flex;
            align-items:center;
            gap:8px;
            text-decoration:none;
            cursor:pointer;
            font-size:12px;
            white-space:nowrap;
        }
        .top-pill.black { background:#111; color:var(--yellow); border:1px solid var(--yellow); }
        .top-pill.yellow { background:var(--yellow); color:#111; }
        .top-pill.cyan { background:var(--cyan); color:#fff; }
        .page {
            height:calc(100vh - 72px);
            overflow:hidden;
            padding:24px 30px 18px;
            display:block;
        }
        .right-column { min-height:0; height:100%; overflow:hidden; }
        .box {
            background:#fff;
            border-radius:12px;
            border-top:5px solid #111;
            box-shadow:0 4px 14px rgba(0,0,0,.05);
            padding:20px;
            margin-bottom:14px;
        }
        .box h2 {
            margin:0 0 14px;
            font-size:18px;
            font-weight:900;
            text-transform:uppercase;
            border-bottom:1px solid #e6e6e6;
            padding-bottom:10px;
        }

        .box-title-row {
            display:flex;
            align-items:center;
            justify-content:space-between;
            gap:12px;
            border-bottom:1px solid #e6e6e6;
            padding-bottom:10px;
            margin-bottom:14px;
        }
        .box-title-row h2 {
            margin:0 !important;
            border-bottom:none !important;
            padding-bottom:0 !important;
            line-height:1.2;
        }
        .btn-new-crud {
            height:34px;
            min-width:92px;
            padding:0 14px;
            border:none;
            border-radius:999px;
            background:#111;
            color:#ffc107;
            border:1px solid #ffc107;
            font-size:11px;
            font-weight:900;
            text-transform:uppercase;
            display:inline-flex;
            align-items:center;
            justify-content:center;
            gap:6px;
            cursor:pointer;
            box-shadow:0 3px 8px rgba(0,0,0,.08);
            white-space:nowrap;
        }
        .btn-new-crud:hover {
            background:#ffc107;
            color:#111;
        }
        #formEquipo {
            display:grid;
            grid-template-columns:1fr 1fr;
            gap:11px 12px;
        }
        .section-title {
            grid-column:1 / -1;
            background:#f8f9fa;
            border-left:4px solid var(--yellow);
            color:#111;
            padding:9px 10px;
            font-size:12px;
            font-weight:900;
            text-transform:uppercase;
            margin-top:4px;
        }
        .form-group { min-width:0; }
        .span-2 { grid-column:1 / -1; }
        .form-group label {
            display:block;
            font-size:11px;
            font-weight:900;
            color:#555;
            text-transform:uppercase;
            margin-bottom:6px;
            letter-spacing:.25px;
        }
        .form-control {
            width:100%;
            height:40px;
            border:1px solid #d0d0d0;
            border-radius:7px;
            padding:0 11px;
            font-weight:700;
            background:#fff;
            outline:none;
        }
        .form-control:focus { border-color:var(--yellow); box-shadow:0 0 0 3px rgba(255,193,7,.12); }
        textarea.form-control { min-height:68px; padding-top:9px; resize:vertical; }
        .readonly-note {
            grid-column:1 / -1;
            border-left:5px solid var(--cyan);
            background:#f2fbfd;
            border-radius:9px;
            padding:10px 12px;
            font-size:12px;
            font-weight:800;
            color:#333;
            display:none;
            line-height:1.35;
        }
        .readonly-note.show { display:block; }
        .crud-actions {
            grid-column:1 / -1;
            display:grid;
            grid-template-columns:1fr 1fr;
            gap:10px;
            margin-top:8px;
        }
        .crud-actions .delete-row { grid-column:1 / -1; }
        .btn {
            height:46px;
            border:none;
            border-radius:8px;
            font-weight:900;
            text-transform:uppercase;
            cursor:pointer;
            display:inline-flex;
            align-items:center;
            justify-content:center;
            gap:7px;
            text-decoration:none;
        }
        .btn-save { background:var(--yellow); color:#111; }
        .btn-clear { background:#111; color:#fff; }
        .btn-delete { background:var(--red); color:#fff; width:100%; display:none; }
        .summary-box { border-top-color:var(--yellow); }
        .summary-grid { display:grid; grid-template-columns:repeat(2, 1fr); gap:10px; }
        .summary-card {
            border:1px solid #eee;
            border-left:4px solid var(--cyan);
            border-radius:10px;
            padding:10px;
            background:#fafafa;
        }
        .summary-card b { display:block; font-size:20px; font-weight:900; }
        .summary-card span { display:block; margin-top:2px; color:#555; font-size:11px; font-weight:800; }
        .list-header {
            display:flex;
            justify-content:space-between;
            align-items:flex-start;
            gap:18px;
            margin-bottom:12px;
        }
        .list-header h2 { margin:0; font-size:22px; text-transform:uppercase; font-weight:900; }
        .list-header p { margin:4px 0 0; color:#555; font-size:13px; }
        .list-header-acciones { flex:0 0 auto; display:flex; align-items:center; gap:8px; }
        /* Verde como el de los listados de usuarios, y del mismo alto que el
           boton negro que tiene al lado. */
        .btn-excel-equipos {
            flex:0 0 auto;
            height:36px;
            border:1px solid #b7e0c2;
            border-radius:8px;
            background:#fff;
            color:#198754;
            font-family:inherit;
            font-size:11.5px;
            font-weight:900;
            text-transform:uppercase;
            letter-spacing:.3px;
            padding:0 15px;
            cursor:pointer;
            display:inline-flex;
            align-items:center;
            gap:8px;
        }
        .btn-excel-equipos:hover { background:#198754; color:#fff; border-color:#198754; }
        .filters-top {
            display:grid;
            grid-template-columns:minmax(420px, 1fr) 180px auto;
            gap:12px;
            margin-bottom:14px;
        }
        .search-wrap { position:relative; }
        .search-wrap i {
            position:absolute;
            left:15px;
            top:50%;
            transform:translateY(-50%);
            color:#888;
            font-size:18px;
        }
        .search-wrap input {
            width:100%;
            height:46px;
            border-radius:999px;
            border:1px solid #d6d6d6;
            padding:0 18px 0 44px;
            font-weight:800;
            outline:none;
            background:#fff;
        }
        .btn-reset {
            height:46px;
            padding:0 20px;
            border-radius:999px;
            border:1px solid #d6d6d6;
            background:#fff;
            font-weight:900;
            text-transform:uppercase;
            cursor:pointer;
        }
        .list-box { height:100%; overflow:hidden; }
        .table-scroll {
            height:calc(100vh - 235px);
            overflow-y:auto;
            overflow-x:hidden;
            padding-right:8px;
        }
        table { width:100%; border-collapse:separate; border-spacing:0 8px; table-layout:fixed; }
        thead th {
            position:sticky;
            top:0;
            background:var(--gray-bg);
            z-index:10;
            text-align:left;
            font-size:11px;
            color:#555;
            text-transform:uppercase;
            font-weight:900;
            padding:6px 12px 8px;
            border-bottom:2px solid #111;
        }
        tbody tr { background:#fff; cursor:default; transition:.16s ease; }
        tbody tr:hover { background:#f8fbfc; transform:translateY(-1px); }
        tbody tr.selected { background:#fff8dd; }
        tbody td {
            height:62px;
            padding:9px 12px;
            border-top:2px solid #111;
            border-bottom:2px solid #111;
            vertical-align:middle;
            font-size:12px;
        }
        tbody td:first-child { border-left:2px solid #111; border-radius:10px 0 0 10px; }
        tbody td:last-child { border-right:2px solid #111; border-radius:0 10px 10px 0; }
        .main-cell b { display:block; font-weight:900; font-size:14px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
        .main-cell span, .cell-small { display:block; margin-top:3px; color:#555; font-size:11px; font-weight:700; line-height:1.15; }
        .mono { font-family:Consolas, monospace; font-weight:900; }
        .pill {
            display:inline-flex;
            align-items:center;
            justify-content:center;
            min-width:72px;
            height:25px;
            border-radius:6px;
            font-weight:900;
            font-size:10.5px;
            text-transform:uppercase;
            padding:0 8px;
        }
        .pill.ok { background:#0aa35c; color:#fff; }
        .pill.lock { background:var(--red); color:#fff; }
        .pill.gray { background:#6c757d; color:#fff; }
        .small-btn {
            height:30px;
            border-radius:6px;
            border:1px solid #d2d2d2;
            background:#fff;
            color:#111;
            font-weight:900;
            text-transform:uppercase;
            font-size:11px;
            cursor:pointer;
            display:inline-flex;
            align-items:center;
            justify-content:center;
            gap:5px;
            min-width:82px;
        }
        .modal-center {
            display:none;
            position:fixed;
            inset:0;
            background:rgba(0,0,0,.58);
            z-index:99999;
            align-items:center;
            justify-content:center;
            padding:20px;
        }
        .modal-box {
            width:min(460px, 95vw);
            background:#fff;
            border-radius:18px;
            border-top:7px solid var(--yellow);
            box-shadow:0 18px 50px rgba(0,0,0,.35);
            padding:28px;
            text-align:center;
        }
        .modal-box.danger { border-top-color:var(--red); }
        .modal-box h2 { margin:0 0 8px; font-size:22px; font-weight:900; }
        .modal-box p { margin:0 auto 16px; color:#555; max-width:360px; line-height:1.35; }
        .modal-info { background:#f5f6f8; border:1px solid #e2e2e2; border-radius:12px; padding:12px; font-weight:900; margin-bottom:18px; line-height:1.3; }
        .modal-actions { display:grid; grid-template-columns:1fr 1fr; gap:10px; }
        .modal-actions button, .modal-actions a {
            height:44px;
            border-radius:9px;
            border:none;
            font-weight:900;
            text-transform:uppercase;
            cursor:pointer;
            text-decoration:none;
            display:inline-flex;
            align-items:center;
            justify-content:center;
        }
        .modal-cancel { background:#111; color:#fff; }
        .modal-confirm { background:var(--yellow); color:#111; }
        .modal-delete { background:var(--red); color:#fff; }
        .report-modal-form { text-align:left; margin-top:14px; display:grid; gap:12px; }
        .report-modal-form label { display:block; font-size:11px; font-weight:900; color:#555; text-transform:uppercase; margin-bottom:6px; }
        .report-modal-form input, .report-modal-form select { width:100%; height:42px; border:1px solid #d0d0d0; border-radius:9px; padding:0 12px; font-weight:800; outline:none; }
        .report-modal-form input:focus, .report-modal-form select:focus { border-color:var(--yellow); box-shadow:0 0 0 3px rgba(255,193,7,.12); }
        .report-note { background:#fff8df; border:1px solid #ffe08a; border-radius:10px; padding:10px 12px; color:#5d4700; font-size:12px; font-weight:800; line-height:1.35; text-align:left; }
        .modal-box.acta-modal { width:min(860px, 96vw); text-align:left; max-height:92vh; overflow-y:auto; }
        .acta-modal h2 { text-align:center; }
        .acta-modal p { text-align:center; max-width:720px; }
        .acta-form-grid { display:grid; grid-template-columns:repeat(2, minmax(0, 1fr)); gap:12px; margin-top:14px; }
        .acta-form-grid .span-2 { grid-column:1 / -1; }
        .acta-form-grid label { display:block; font-size:11px; font-weight:900; color:#555; text-transform:uppercase; margin-bottom:6px; }
        .acta-form-grid input, .acta-form-grid select, .acta-form-grid textarea {
            width:100%; min-height:42px; border:1px solid #d0d0d0; border-radius:9px; padding:0 12px; font-weight:800; outline:none; background:#fff;
        }
        .acta-sucursal-direccion {
            margin-top:7px;
            min-height:36px !important;
            font-size:10.5px;
            color:#111;
            background:#fff !important;
        }
        .acta-form-grid textarea { min-height:74px; padding-top:10px; resize:vertical; }
        .acta-form-grid input:focus, .acta-form-grid select:focus, .acta-form-grid textarea:focus { border-color:var(--yellow); box-shadow:0 0 0 3px rgba(255,193,7,.12); }
        .check-grid { display:grid; grid-template-columns:repeat(3, minmax(0, 1fr)); gap:8px; }
        .check-grid label {
            margin:0; border:1px solid #e2e2e2; border-radius:9px; padding:9px 10px; display:flex; align-items:center; gap:8px; text-transform:none; font-size:12px; color:#111; background:#fafafa;
        }
        .check-grid input { width:auto; min-height:0; }
        .acta-user-search-wrap { position:relative; width:100%; }
        .acta-user-results {
            display:none;
            position:absolute;
            left:0;
            right:0;
            top:calc(100% + 6px);
            z-index:99999;
            background:#fff;
            border:1px solid #d0d0d0;
            border-radius:10px;
            box-shadow:0 14px 30px rgba(0,0,0,.18);
            max-height:210px;
            overflow-y:auto;
            padding:6px;
        }
        .acta-user-results.show { display:block; }
        .acta-user-option {
            width:100%;
            border:0;
            background:#fff;
            color:#111;
            text-align:left;
            padding:9px 10px;
            border-radius:8px;
            cursor:pointer;
            font-weight:900;
            font-size:12px;
            line-height:1.2;
        }
        .acta-user-option:hover,
        .acta-user-option.active {
            background:#ffc107;
            color:#111;
        }
        .acta-user-option small {
            display:block;
            font-weight:800;
            color:#555;
            margin-top:3px;
        }
        .acta-user-empty {
            padding:9px 10px;
            color:#777;
            font-size:12px;
            font-weight:800;
        }
        .mini-section-label { grid-column:1 / -1; background:#f8f9fa; border-left:4px solid var(--yellow); padding:9px 10px; font-size:12px; font-weight:900; text-transform:uppercase; color:#111; margin-top:2px; }
        @media (max-width:720px){ .acta-form-grid{grid-template-columns:1fr;} .acta-form-grid .span-2{grid-column:auto;} .check-grid{grid-template-columns:1fr;} }

        @media (max-width:1250px) {
            .page { overflow-y:auto; }
            .right-column { height:auto; overflow:visible; }
            .table-scroll { height:650px; overflow-x:auto; }
            table { min-width:980px; }
            .filters-top { grid-template-columns:1fr; }
        }


        /* === AJUSTE SOLO LISTADO, MISMO ESTILO QUE usuarios.php === */
        .topbar{
            min-height:78px;
            height:auto;
            padding:16px 30px;
            gap:18px;
        }
        .topbar h1{font-size:22px;line-height:1.1;}
        .topbar p{font-size:13px;font-weight:500;color:#555;}
        .top-actions{gap:10px;flex-wrap:wrap;}
        .top-pill{height:40px;border-radius:999px;padding:0 16px;font-size:12px;}
        .page{
            height:calc(100vh - 78px);
            overflow-y:auto;
            padding:28px 32px 34px;
            display:block;
        }
        .right-column{
            height:auto;
            min-height:0;
            overflow:visible;
        }
        .list-box{
            height:auto;
            overflow:visible;
        }
        .list-header{
            margin-bottom:12px;
        }
        .list-header h2{
            font-size:22px;
            letter-spacing:.3px;
        }
        .list-header p{
            font-size:13px;
            color:#555;
            font-weight:500;
        }
        .equipos-summary-grid{
            display:grid;
            grid-template-columns:repeat(4,minmax(0,1fr));
            gap:14px;
            margin:10px 0 16px;
        }
        .equipos-summary-card{
            background:#fff;
            border:1px solid #e5e7eb;
            border-left:4px solid var(--yellow);
            border-radius:12px;
            box-shadow:0 6px 18px rgba(0,0,0,.04);
            min-height:72px;
            padding:14px 16px;
            display:flex;
            flex-direction:column;
            justify-content:center;
        }
        .equipos-summary-card b{
            font-size:23px;
            font-weight:900;
            line-height:1;
        }
        .equipos-summary-card span{
            margin-top:7px;
            color:#555;
            font-size:11px;
            font-weight:900;
            text-transform:uppercase;
        }
        .filters-top{
            display:grid;
            grid-template-columns:minmax(420px,1fr) 180px 190px;
            gap:12px;
            align-items:center;
            margin:14px 0 18px;
        }
        .search-wrap input,
        #filterLibres,
        .btn-reset{
            height:46px;
            border-radius:999px !important;
        }
        #filterLibres{
            width:100% !important;
        }
        .table-scroll{
            height:calc(100vh - 342px);
            overflow-y:auto;
            overflow-x:hidden;
            padding-right:8px;
        }
        #eqTable{
            width:100%;
            border-collapse:separate;
            border-spacing:0 8px;
            table-layout:fixed;
        }
        #eqTable thead th{
            top:0;
            background:var(--gray-bg);
            border-bottom:2px solid #111;
            color:#555;
            padding:8px 12px 9px;
            font-size:11px;
        }
        #eqTable tbody tr{cursor:default;}
        #eqTable tbody tr:hover{background:#fff8dd;transform:none;}
        #eqTable tbody td{
            height:58px;
            background:#fff;
            border-top:2px solid #111;
            border-bottom:2px solid #111;
            padding:9px 12px;
        }
        #eqTable tbody td:first-child{border-left:2px solid #111;border-radius:10px 0 0 10px;}
        #eqTable tbody td:last-child{border-right:2px solid #111;border-radius:0 10px 10px 0;}
        .main-cell b{font-size:14px;}
        .main-cell span,.cell-small{font-size:11px;color:#444;}

        /* Botón borrar por fila: solo icono */
        #eqTable .btn-row-delete {
            appearance:none !important;
            -webkit-appearance:none !important;
            width:32px !important;
            height:32px !important;
            min-width:32px !important;
            border:2px solid #111 !important;
            border-radius:9px !important;
            background:#dc3545 !important;
            color:#111 !important;
            font-size:0 !important;
            cursor:pointer !important;
            display:inline-flex !important;
            align-items:center !important;
            justify-content:center !important;
            padding:0 !important;
            box-shadow:none !important;
            line-height:1 !important;
        }
        #eqTable .btn-row-delete i {
            color:#111 !important;
            font-size:15px !important;
            margin:0 !important;
        }
        #eqTable .btn-row-delete:hover {
            background:#c92f3f !important;
            transform:translateY(-1px);
        }
        .row-actions-equipo{
            display:flex;
            align-items:center;
            justify-content:center;
            gap:7px;
        }
        #eqTable .btn-row-history{
            appearance:none !important;
            -webkit-appearance:none !important;
            width:32px !important;
            height:32px !important;
            min-width:32px !important;
            border:2px solid #111 !important;
            border-radius:9px !important;
            background:#fff8df !important;
            color:#111 !important;
            cursor:pointer !important;
            display:inline-flex !important;
            align-items:center !important;
            justify-content:center !important;
            padding:0 !important;
        }
        #eqTable .btn-row-history i{
            color:#111 !important;
            font-size:14px !important;
            margin:0 !important;
        }
        #eqTable .btn-row-history:hover{
            background:#ffc107 !important;
            transform:translateY(-1px);
        }
        .history-list{
            display:grid;
            gap:10px;
            margin-top:14px;
            max-height:55vh;
            overflow:auto;
            text-align:left;
        }
        .history-item{
            border:1px solid #e5e7eb;
            border-left:5px solid #ffc107;
            border-radius:12px;
            padding:11px 12px;
            background:#fafafa;
        }
        .history-item b{
            display:block;
            font-size:13px;
            font-weight:900;
            color:#111;
        }
        .history-item span{
            display:block;
            margin-top:4px;
            font-size:11px;
            font-weight:800;
            color:#555;
            line-height:1.35;
        }
        .history-empty{
            border:1px dashed #d1d5db;
            border-radius:12px;
            padding:18px;
            color:#666;
            font-weight:900;
            text-align:center;
        }
        @media (max-width:1250px){
            .page{height:auto;overflow-y:visible;}
            .filters-top{grid-template-columns:1fr;}
            .equipos-summary-grid{grid-template-columns:repeat(2,minmax(0,1fr));}
            .table-scroll{height:650px;overflow-x:auto;}
            #eqTable{min-width:980px;}
        }
        @media (max-width:720px){
            .topbar{align-items:flex-start;flex-direction:column;padding:18px;}
            .page{padding:18px;}
            .equipos-summary-grid{grid-template-columns:1fr;}
        }

        /* === Maestro de equipos: formulario a la izquierda, listado a la derecha === */
        .page.pagina-con-maestro{display:flex;gap:20px;align-items:flex-start}
        .page.pagina-con-maestro .left-column{flex:0 0 330px;max-width:330px}
        .page.pagina-con-maestro .right-column{flex:1 1 auto;min-width:0}
        .form-equipo-maestro{padding:14px 16px 16px;display:flex;flex-direction:column;gap:9px}
        .form-equipo-maestro.modo-edicion{box-shadow:inset 0 0 0 2px #ffc107}
        .form-equipo-maestro label{display:flex;flex-direction:column;gap:4px;font-size:9px;font-weight:900;text-transform:uppercase;color:#334155}
        .form-equipo-maestro input,.form-equipo-maestro select{width:100%;height:33px;border:1px solid #cfd6e2;border-radius:6px;padding:0 8px;font-size:11px;font-weight:800;color:#111;background:#fff;outline:none;box-sizing:border-box}
        .form-equipo-maestro input:focus,.form-equipo-maestro select:focus{border-color:#ffc107;box-shadow:0 0 0 3px rgba(255,193,7,.18)}
        .form-equipo-maestro .obligatorio{color:#dc2626}
        .form-equipo-fila{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:9px}
        .form-equipo-grupo{margin:5px 0 -2px;padding-left:7px;border-left:3px solid var(--yellow);color:#111;font-size:9px;font-weight:900;text-transform:uppercase;letter-spacing:.4px}
        .pista-codigo{font-size:9px;font-weight:800;text-transform:none;color:#69788e}
        .pista-codigo.sugerencia{color:#8b6510}
        .busca-usuario{position:relative;display:block}
        .busca-usuario-lista{position:absolute;z-index:60;top:calc(100% + 3px);left:0;right:0;max-height:210px;overflow-y:auto;background:#fff;border:1px solid #cfd6e2;border-radius:6px;box-shadow:0 8px 20px rgba(15,23,42,.14);padding:3px}
        .busca-usuario-lista[hidden]{display:none}
        .busca-usuario-opcion{display:block;padding:5px 7px;border-radius:4px;cursor:pointer;text-transform:none}
        .busca-usuario-opcion b,.busca-usuario-opcion i{display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
        .busca-usuario-opcion b{font-size:11px;font-weight:900;color:#111}
        .busca-usuario-opcion i{font-size:9px;font-weight:800;font-style:normal;color:#69788e}
        .busca-usuario-opcion.activa{background:#fff8e1}
        .busca-usuario-opcion mark{background:#ffe08a;color:#111;padding:0;border-radius:2px}
        .busca-usuario-vacio{display:block;padding:6px 7px;font-size:9px;font-weight:800;text-transform:none;color:#69788e}
        .pista-usuario{display:block;margin:-4px 0 0;font-size:9px;font-weight:800;color:#69788e}
        .pista-usuario.enlazado{color:#166534}
        .pista-usuario.suelto{color:#8b6510}
        .form-equipo-acciones{display:flex;gap:8px;margin-top:4px}
        .btn-eq-guardar{flex:1;height:36px;border:0;border-radius:7px;background:#ffc107;color:#111;font-size:11px;font-weight:900;text-transform:uppercase;cursor:pointer}
        .btn-eq-limpiar{height:36px;padding:0 14px;border:0;border-radius:7px;background:#111;color:#fff;font-size:11px;font-weight:900;text-transform:uppercase;cursor:pointer}
        .eq-filtro-cuenta{align-self:center;color:#5f6f86;font-size:11px;font-weight:900;white-space:nowrap}
        .volver-sucursal-eq{display:inline-flex;align-items:center;gap:6px;margin:0 16px 4px;padding:6px 11px;border-radius:7px;background:#111;color:#ffc107;text-decoration:none;font-size:10px;font-weight:900;text-transform:uppercase}
        .btn-row-edit{width:30px;height:30px;border:0;border-radius:7px;background:#fff8dc;color:#8b6510;cursor:pointer;font-size:11px}
        .btn-row-edit:hover{background:#ffc107;color:#111}
        @media(max-width:1200px){.page.pagina-con-maestro{flex-direction:column}.page.pagina-con-maestro .left-column{flex:1 1 auto;max-width:none;width:100%}}
        /* Modo incrustado: el formulario solo, para abrirlo en una ventana
           encima de la vista de sucursal. */
        body.embed-equipo{background:#fff;height:auto;min-height:0;overflow:auto;display:block}
        body.embed-equipo .main-content{display:block;margin:0;padding:0;height:auto;min-height:0;width:100%;overflow:visible}
        body.embed-equipo .page{padding:0;height:auto;overflow:visible}
        body.embed-equipo .page.pagina-con-maestro{display:block}
        body.embed-equipo .page.pagina-con-maestro .left-column{flex:none;max-width:none;width:100%}
        body.embed-equipo .list-box{border:0;border-radius:0;box-shadow:none}
        body.embed-equipo .volver-sucursal-eq{display:none}
        body.embed-equipo .form-equipo-acciones{position:sticky;bottom:0;background:#fff;padding-bottom:4px}


/* =========================================================
   LA GRILLA
   Antes cada fila era una tarjeta de 62 px con borde negro y tres líneas por
   celda. Acá se pasa a una grilla tipo planilla: un dato por celda, una línea
   por celda, líneas finas y filas del alto de una línea. Con eso entran casi
   tres veces más equipos en la misma pantalla.

   Va al final de la hoja a propósito: arriba hay reglas con !important que
   habría que pelear una por una.
   ========================================================= */
#eqTable {
    border-collapse: collapse !important;
    border-spacing: 0 !important;
    table-layout: fixed !important;
    width: 100% !important;
    font-size: 12px !important;
}

/* Cabecera fija: al bajar por los 445 equipos se sigue viendo qué es cada
   columna. Va pegada en el thead y no solo en cada th: con las reglas que ya
   traía la tabla, el sticky por celda no tomaba. */
#eqTable thead {
    position: sticky !important;
    top: 0 !important;
    z-index: 6 !important;
}
#eqTable thead th {
    position: sticky !important;
    top: 0 !important;
    z-index: 5 !important;
    background: #111 !important;
    color: #fff !important;
    height: 30px !important;
    padding: 4px 8px !important;
    font-size: 10px !important;
    font-weight: 900 !important;
    text-transform: uppercase !important;
    letter-spacing: .3px !important;
    text-align: left !important;
    border: 1px solid #2b2b2b !important;
    border-bottom: 2px solid var(--yellow) !important;
    white-space: nowrap !important;
    overflow: hidden !important;
}

/* El filtro de sucursal, dentro de su columna. */
#eqTable thead th.th-filter { padding-bottom: 5px !important; }
#eqTable thead th .column-filter {
    display: block;
    width: 100%;
    height: 20px;
    margin-top: 3px;
    border: 1px solid #444;
    border-radius: 4px;
    background: #fff;
    color: #111;
    font-size: 10px;
    font-weight: 800;
    padding: 0 2px;
}

#eqTable tbody tr {
    background: #fff !important;
    transform: none !important;
}
/* Solo apretable cuando hay maestro donde cargar el equipo. */
.pagina-con-maestro #eqTable tbody tr { cursor: pointer !important; }
#eqTable tbody tr:nth-child(even) { background: #fafbfc !important; }
#eqTable tbody tr:hover { background: #fff8e1 !important; }

#eqTable tbody td {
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
}
#eqTable tbody td b { font-weight: 900 !important; font-size: 12px !important; }
#eqTable .mono { font-family: Consolas, monospace !important; font-weight: 800 !important; font-size: 11px !important; }

/* Lo que no está no ocupa espacio ni distrae. */
#eqTable .vacio { color: #c4cad1 !important; font-weight: 700 !important; }
#eqTable .icono-extra { margin-left: 5px !important; color: #9aa3ad !important; font-size: 10px !important; }

/* Columnas angostas, en píxeles: en porcentaje quedaban cortadas. */
#eqTable thead th.col-num    { width: 40px !important; }
#eqTable thead th.col-mac    { width: 132px !important; }
#eqTable thead th.col-ram    { width: 56px !important; }
#eqTable thead th.col-compra { width: 84px !important; }
#eqTable thead th.col-accion { width: 62px !important; }

/* Solo el cuerpo: en la cabecera el "#" queda blanco como los otros rótulos. */
#eqTable tbody .col-num {
    width: 40px !important;
    text-align: right !important;
    color: #9aa3ad !important;
    font-weight: 700 !important;
    background: #f4f6f8 !important;
}
#eqTable tbody tr:hover .col-num { background: #f3e7c0 !important; }
#eqTable .col-compra { font-variant-numeric: tabular-nums !important; }

/* La fila que se está editando queda marcada. */
#eqTable tbody tr.fila-en-maestro td {
    background: #fff8e1 !important;
    box-shadow: inset 0 0 0 1px var(--yellow);
}

/* Las acciones, en iconos y en una sola línea. */
#eqTable .td-accion { text-align: center !important; }
#eqTable .td-accion .row-actions-equipo {
    display: flex !important;
    flex-direction: row !important;
    gap: 4px !important;
    justify-content: center !important;
}
#eqTable .td-accion button {
    height: 20px !important;
    width: 26px !important;
    min-width: 26px !important;
    padding: 0 !important;
    font-size: 10px !important;
    border-radius: 4px !important;
    flex: 0 0 26px !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
}

/* La tabla toma el espacio que queda de verdad, sin pasarse del borde de la
   pantalla ni dejar la última fila cortada. */
.right-column .list-box {
    display: flex !important;
    flex-direction: column !important;
    height: 100% !important;
    min-height: 0 !important;
    overflow: hidden !important;
}
.right-column .list-header,
.right-column .filters-top { flex: 0 0 auto !important; }
.right-column .table-scroll {
    flex: 1 1 0 !important;
    min-height: 0 !important;
    height: auto !important;
    max-height: none !important;
    overflow-y: auto !important;
    padding-bottom: 10px !important;
    scrollbar-gutter: stable !important;
}


/* Los botones de arriba del listado (Equipos, Activos, Generar acta, PC antiguos,
   PC con usuario activo, Exportar todos PC) quedan ocultos: eran demasiados y la
   barra se veía cargada. Todo sigue existiendo y funcionando; para volver a
   mostrarlos basta con borrar esta regla. */
body:not(.embed-equipo) .equipos-actions { display: none !important; }


/* =========================================================
   EL MAESTRO, FIJO Y A LA ALTURA DEL LISTADO
   Misma idea que en usuarios.php: la columna toma el alto de la pantalla, los
   campos se desplazan dentro y los botones quedan pegados abajo.
   ========================================================= */
/* El maestro se ve igual que el de usuarios.php: mismo alto de campos, mismas
   etiquetas, mismos títulos de sección y mismos botones. La idea es que el
   sistema se sienta uno solo y no una página distinta por sección. */
/* La caja va blanca: sin fondo se confundía con el gris de la página y el
   maestro no se veía como una tarjeta aparte. */
body:not(.embed-equipo) .left-column .list-box {
    background: #fff !important;
    border-top: 5px solid #111 !important;
    border-radius: 12px !important;
    box-shadow: 0 4px 14px rgba(0,0,0,.05) !important;
}
body:not(.embed-equipo) .left-column .list-header {
    padding: 16px 16px 10px !important;
    border-bottom: 2px solid #eee !important;
    margin-bottom: 0 !important;
}
body:not(.embed-equipo) .left-column .list-header h2 {
    font-size: 15px !important;
    font-weight: 900 !important;
    text-transform: uppercase !important;
    color: #111 !important;
    margin: 0 !important;
}
body:not(.embed-equipo) .left-column .list-header p {
    margin: 4px 0 0 !important;
    font-size: 11px !important;
    font-weight: 800 !important;
    color: #666 !important;
    line-height: 1.3 !important;
}
/* Botón para empezar un equipo nuevo, al lado del título. */
.btn-maestro-nuevo {
    flex: 0 0 auto;
    border: 0;
    border-radius: 7px;
    background: var(--yellow);
    color: #111;
    padding: 7px 12px;
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: .3px;
    cursor: pointer;
    white-space: nowrap;
}
.btn-maestro-nuevo:hover { background: #e0a800; }

/* Historial del equipo cargado. Con el nombre escrito: un icono suelto no le
   dice nada a quien entra por primera vez. */
.maestro-acciones-fila {
    flex: 0 0 auto;
    display: flex;
    gap: 7px;
    padding: 0 16px 10px;
    border-bottom: 1px solid #f0f0f0;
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
.btn-maestro-texto:hover:not(:disabled) { background: #111; color: var(--yellow); border-color: #111; }
.btn-maestro-texto:hover:not(:disabled) i { color: var(--yellow); }
.btn-maestro-texto:disabled { opacity: .45; cursor: default; }

.btn-eq-eliminar {
    border: 0;
    border-radius: 8px;
    background: var(--red);
    color: #fff;
    font-weight: 900;
    text-transform: uppercase;
    cursor: pointer;
    align-items: center;
    justify-content: center;
    gap: 6px;
}
.btn-eq-eliminar:hover { background: #b52a37; }

/* Los tres botones en una sola línea, repartiéndose el ancho. Van con flex y no
   con grid a propósito: así, cuando Eliminar está oculto porque no hay equipo
   cargado, los otros dos ocupan todo y no queda un hueco. */
body:not(.embed-equipo) .form-equipo-acciones {
    display: flex !important;
    flex-wrap: nowrap !important;
    align-items: center !important;
    gap: 7px !important;
}
/* Ojo: acá no se toca el display. Eliminar se muestra y se esconde por estilo
   en línea desde el JS, y un display con !important se lo pasaba por encima
   dejándolo visible sin equipo cargado. */
body:not(.embed-equipo) .form-equipo-acciones button {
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
}
/* En la columna más angosta el texto solo, sin los iconos, para que no se corte. */
@media (max-width: 1200px) {
    body:not(.embed-equipo) .form-equipo-acciones button i { display: none !important; }
}
body:not(.embed-equipo) .left-column .list-header {
    display: flex !important;
    align-items: flex-start !important;
    justify-content: space-between !important;
    gap: 10px !important;
}

/* Sin relleno abajo: ese espacio lo pone la fila de botones, que es la que
   queda pegada al borde. Si no, el campo siguiente se asomaba por debajo. */
body:not(.embed-equipo) #formEquipoMaestro { padding: 14px 16px 0 !important; gap: 9px !important; }

/* El aviso de "estás editando" iba como borde amarillo por dentro del
   formulario, que es el que scrollea: quedaba enmarcando el área de scroll,
   cortando los campos y sin cuadrar con la tarjeta. Ahora se avisa pintando de
   amarillo el borde de arriba de la tarjeta, que sí calza con ella. */
body:not(.embed-equipo) #formEquipoMaestro.modo-edicion { box-shadow: none !important; }
body:not(.embed-equipo) .left-column .list-box:has(#formEquipoMaestro.modo-edicion) {
    border-top-color: var(--yellow) !important;
}
body:not(.embed-equipo) #formEquipoMaestro label {
    font-size: 11px !important;
    font-weight: 900 !important;
    text-transform: uppercase !important;
    color: #555 !important;
    letter-spacing: .3px !important;
    gap: 6px !important;
}
body:not(.embed-equipo) #formEquipoMaestro input,
body:not(.embed-equipo) #formEquipoMaestro select {
    height: 38px !important;
    font-size: 13px !important;
    font-weight: 800 !important;
    border-radius: 8px !important;
    padding: 0 10px !important;
}
/* Los títulos de sección, con la misma barra amarilla del maestro de usuarios. */
body:not(.embed-equipo) #formEquipoMaestro .form-equipo-grupo {
    background: #f8f9fa !important;
    border-left: 4px solid var(--yellow) !important;
    color: #111 !important;
    padding: 7px 9px !important;
    font-size: 11px !important;
    font-weight: 900 !important;
    text-transform: uppercase !important;
    margin: 5px 0 0 !important;
}
body:not(.embed-equipo) #formEquipoMaestro .form-equipo-fila { gap: 9px 10px !important; }
body:not(.embed-equipo) #formEquipoMaestro .pista-codigo,
body:not(.embed-equipo) #formEquipoMaestro .pista-usuario { font-size: 10px !important; line-height: 1.25 !important; }

/* Botones iguales a los del maestro de usuarios. */
body:not(.embed-equipo) .btn-eq-guardar,
body:not(.embed-equipo) .btn-eq-limpiar {
    height: 42px !important;
    font-size: 12px !important;
    border-radius: 8px !important;
}
body:not(.embed-equipo) .btn-eq-limpiar { padding: 0 18px !important; }

/* Ojo: todo esto no aplica en la ventana incrustada (body.embed-equipo), donde
   el formulario va solo y a todo el ancho de la ventana. */
body:not(.embed-equipo) .page.pagina-con-maestro { align-items: stretch !important; }
body:not(.embed-equipo) .page.pagina-con-maestro .left-column {
    flex: 0 0 350px !important;
    max-width: 350px !important;
    height: 100% !important;
    min-height: 0 !important;
    overflow: hidden !important;
}
body:not(.embed-equipo) .page.pagina-con-maestro .left-column .list-box {
    display: flex !important;
    flex-direction: column !important;
    max-height: 100% !important;
    min-height: 0 !important;
    overflow: hidden !important;
}
body:not(.embed-equipo) .page.pagina-con-maestro .left-column .list-header { flex: 0 0 auto !important; }
body:not(.embed-equipo) #formEquipoMaestro {
    flex: 1 1 auto !important;
    min-height: 0 !important;
    overflow-y: auto !important;
}
body:not(.embed-equipo) #formEquipoMaestro .form-equipo-acciones {
    position: sticky !important;
    bottom: 0 !important;
    background: #fff !important;
    padding-top: 10px !important;
    padding-bottom: 14px !important;
    margin-top: 2px !important;
    border-top: 1px solid #e5e7eb !important;
}

/* En pantallas más chicas el maestro se angosta y la grilla mantiene un ancho
   mínimo legible, corriéndose de lado. */
@media (max-width: 1600px) {
    body:not(.embed-equipo) .page.pagina-con-maestro .left-column { flex: 0 0 320px !important; max-width: 320px !important; }
    #eqTable { min-width: 1180px !important; }
    .right-column .table-scroll { overflow-x: auto !important; }
}
@media (max-width: 1200px) {
    body:not(.embed-equipo) .page.pagina-con-maestro { flex-direction: row !important; }
    body:not(.embed-equipo) .page.pagina-con-maestro .left-column { flex: 0 0 290px !important; max-width: 290px !important; }
    body:not(.embed-equipo) .form-equipo-fila { grid-template-columns: minmax(0, 1fr) !important; }
}

/* =========================================================
   LA FICHA DEL EQUIPO
   Lo mismo que en el listado de usuarios: el maestro fijo de la izquierda ya no
   se muestra y al apretar una fila entra este panel por la derecha con los datos
   del equipo y su impresora. El formulario de la izquierda sigue en la página,
   escondido, porque de ahí salen las listas de sucursales y el historial.
   En la ventana incrustada (equipos.php?embed=1) el maestro SÍ se muestra: es lo
   único que se ve ahí.
   ========================================================= */
/* Se esconde la columna del maestro y el listado se queda con la fila entera.
   La página sigue siendo flex: es de ahí que el listado saca su alto. Ponerla en
   "block" dejaba la tabla en 10 px de alto y no se veía ninguna fila. */
body:not(.embed-equipo) .page.pagina-con-maestro .left-column { display: none !important; }
body:not(.embed-equipo) .page.pagina-con-maestro .right-column { flex: 1 1 auto !important; width: 100% !important; max-width: none !important; }
/* Todo el alto: la barra de 72 px de arriba se sacó y el título quedó dentro del
   listado, así que ya no hay que descontarla. */
body:not(.embed-equipo) .page.pagina-con-maestro { height: 100vh !important; }

.btn-nuevo-equipo {
    flex: 0 0 auto;
    height: 36px;
    border: 1px solid #111;
    border-radius: 8px;
    background: #111;
    color: var(--yellow);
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
.btn-nuevo-equipo:hover { background: var(--yellow); color: #111; }
.right-column .list-header { display: flex; align-items: center; justify-content: space-between; gap: 14px; flex-wrap: wrap; }

.panel-equipo {
    position: fixed;
    top: 0;
    right: 0;
    bottom: 0;
    width: min(880px, 64vw);
    background: #f3f5f8;
    border-left: 1px solid #d7dde5;
    box-shadow: -18px 0 40px rgba(0,0,0,.18);
    z-index: 1400;
    display: none;
    flex-direction: column;
}
.panel-equipo.abierto { display: flex; }

.panel-equipo-head {
    flex: 0 0 auto;
    background: #111;
    border-bottom: 3px solid var(--yellow);
    padding: 14px 18px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
}
.panel-equipo-quien { display: flex; align-items: center; gap: 13px; min-width: 0; }
.panel-equipo-icono {
    flex: 0 0 auto;
    width: 46px;
    height: 46px;
    border-radius: 999px;
    background: var(--yellow);
    color: #111;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 18px;
}
.panel-equipo-head h2 {
    margin: 0;
    font-size: 18px;
    font-weight: 900;
    color: #fff;
    line-height: 1.15;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.panel-equipo-head .sub {
    display: block;
    margin-top: 3px;
    font-size: 11px;
    font-weight: 800;
    color: #cbd5e1;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.eq-acciones-cabecera { display: flex; gap: 14px; margin-top: 6px; }
.eq-accion-cabecera {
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
.eq-accion-cabecera:hover { color: #fff; text-decoration: underline; }
.eq-accion-cabecera.borrar { color: #ff9b9b; }
.eq-accion-cabecera:disabled { color: #6b7280; cursor: default; text-decoration: none; }

.panel-equipo-cerrar {
    background: none;
    border: 0;
    color: #fff;
    font-size: 30px;
    line-height: 1;
    cursor: pointer;
    padding: 0 4px;
}
.panel-equipo-cerrar:hover { color: var(--yellow); }

.panel-equipo-pestanas {
    flex: 0 0 auto;
    display: flex;
    gap: 4px;
    background: #fff;
    border-bottom: 1px solid #e5e7eb;
    padding: 0 12px;
}
.eq-pestana {
    border: 0;
    background: none;
    padding: 12px 14px;
    font-family: inherit;
    font-size: 12.5px;
    font-weight: 900;
    color: #6b7684;
    cursor: pointer;
    border-bottom: 3px solid transparent;
    display: inline-flex;
    align-items: center;
    gap: 7px;
}
.eq-pestana:hover { color: #111; }
.eq-pestana.activa { color: #111; border-bottom-color: var(--yellow); }
.eq-punto { width: 7px; height: 7px; border-radius: 999px; background: transparent; }
.eq-pestana.con-datos .eq-punto { background: var(--yellow); }

#formFichaEquipo { flex: 1 1 auto; min-height: 0; display: flex; flex-direction: column; }
.panel-equipo-cuerpo { flex: 1 1 auto; min-height: 0; overflow-y: auto; padding: 18px; }
.eq-panel { display: none; }
.eq-panel.abierto { display: block; }

.panel-equipo-pie {
    flex: 0 0 auto;
    display: flex;
    gap: 9px;
    padding: 12px 18px;
    border-top: 1px solid #e5e7eb;
    background: #fff;
}
.btn-eq-ficha-guardar,
.btn-eq-ficha-cancelar {
    height: 34px;
    border-radius: 6px;
    padding: 0 16px;
    font-family: inherit;
    font-size: 12.5px;
    font-weight: 800;
    cursor: pointer;
    white-space: nowrap;
}
.btn-eq-ficha-guardar { border: 1px solid #111; background: #111; color: var(--yellow); }
.btn-eq-ficha-guardar:hover { background: var(--yellow); border-color: var(--yellow); color: #111; }
.btn-eq-ficha-cancelar { border: 1px solid #cfd6de; background: #fff; color: #4b5563; }
.btn-eq-ficha-cancelar:hover { background: #f3f5f8; color: #111; }

.eq-grupo { background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; padding: 14px 16px; margin-bottom: 13px; }
.eq-grupo-titulo {
    margin: 0 0 12px;
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: .5px;
    color: #111;
    border-left: 4px solid var(--yellow);
    padding-left: 9px;
}
.eq-datos { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px 18px; }
.eq-dato { min-width: 0; }
.eq-dato.ancho { grid-column: 1 / -1; }
.eq-dato .rotulo {
    display: block;
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: .4px;
    color: #6b7684;
    margin-bottom: 3px;
}
.eq-dato .valor { display: block; font-size: 14px; font-weight: 800; color: #111; word-break: break-word; line-height: 1.3; }
.eq-dato .valor.mono { font-family: Consolas, monospace; font-size: 13px; }
.eq-dato .valor.vacio { color: #a9b2bd; font-weight: 700; }
.eq-dato input,
.eq-dato select {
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
}
.eq-dato input:focus,
.eq-dato select:focus { border-color: var(--yellow); box-shadow: 0 0 0 3px rgba(255,193,7,.18); }
.eq-dato input[readonly] { background: #f4f6f8; color: #5b6675; }
.eq-dato .mono-campo { font-family: Consolas, monospace; }
.eq-pista { display: block; margin-top: 5px; font-size: 11px; font-weight: 800; color: #7c8797; line-height: 1.3; }

.eq-vacio {
    padding: 30px 20px;
    text-align: center;
    color: #6b7684;
    font-size: 13px;
    font-weight: 800;
    background: #f7f9fb;
    border: 1px dashed #d7dde5;
    border-radius: 12px;
}
.eq-vacio i { display: block; font-size: 22px; color: #c3cbd5; margin-bottom: 9px; }

/* Los buscadores del panel: el mismo cuadro amarillo del listado de usuarios. */
.eq-master-box {
    border: 1px solid #ffe08a;
    border-left: 5px solid var(--yellow);
    background: #fffaf0;
    border-radius: 12px;
    padding: 12px;
}
.eq-master-title {
    display: flex;
    align-items: center;
    gap: 8px;
    color: #6c5700;
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    margin-bottom: 8px;
}
.eq-search-wrap { position: relative; }
.eq-search-wrap > i { position: absolute; left: 12px; top: 50%; transform: translateY(-50%); color: #8b7a3f; }
.eq-search-input {
    width: 100%;
    height: 40px;
    border: 2px solid var(--yellow);
    border-radius: 10px;
    background: #fff;
    padding: 0 12px 0 36px;
    font-size: 12px;
    font-weight: 900;
    color: #111;
    outline: none;
    font-family: inherit;
}
.eq-master-help { display: block; margin-top: 7px; font-size: 10.5px; font-weight: 800; color: #6c5700; line-height: 1.3; }
.eq-results {
    display: none;
    margin-top: 9px;
    border: 1px solid #eee;
    border-radius: 12px;
    background: #fff;
    max-height: 235px;
    overflow-y: auto;
    box-shadow: 0 12px 22px rgba(0,0,0,.08);
}
.eq-results.show { display: block; }
.eq-item {
    width: 100%;
    border: 0;
    border-bottom: 1px solid #f0f0f0;
    background: #fff;
    text-align: left;
    padding: 10px 12px;
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    gap: 10px;
    align-items: center;
    font-family: inherit;
    cursor: pointer;
}
.eq-item:last-child { border-bottom: 0; }
.eq-item:hover { background: #fff8df; }
.eq-item-titulo { display: block; font-size: 12.5px; font-weight: 900; color: #111; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.eq-item-meta { display: block; margin-top: 3px; font-size: 10.8px; font-weight: 800; color: #666; line-height: 1.25; }
.eq-pill {
    height: 24px;
    border-radius: 999px;
    padding: 0 9px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 9.5px;
    font-weight: 900;
    text-transform: uppercase;
    white-space: nowrap;
    background: #e8f7ee;
    color: #147a35;
}
.eq-pill.gris { background: #fff3cd; color: #8a6500; }
.eq-empty { padding: 12px; background: #f8f9fa; color: #666; font-size: 12px; font-weight: 900; }

.eq-aviso {
    display: flex;
    align-items: center;
    gap: 9px;
    border: 1px solid var(--yellow);
    border-left: 5px solid var(--yellow);
    background: #fffdf3;
    border-radius: 10px;
    padding: 10px 13px;
    margin-bottom: 12px;
    font-size: 12.5px;
    font-weight: 800;
    color: #4a4a4a;
    line-height: 1.35;
}
.eq-aviso i { color: #b58900; }
.eq-aviso b { color: #111; }
.eq-aviso.sin { border-color: #d7dde5; border-left-color: #98a3b1; background: #f7f9fb; color: #56606d; }
.eq-aviso.sin i { color: #98a3b1; }

@media (max-width: 1100px) {
    .panel-equipo { width: 100%; }
    .eq-datos { grid-template-columns: minmax(0, 1fr); }
}
    </style>
</head>
<body class="<?= $embed_equipo ? 'embed-equipo' : '' ?>">
<?php if (!$embed_equipo) include 'sidebar.php'; ?>

<div class="main-content">

    <section class="page<?= $esAdminModulo ? ' pagina-con-maestro' : '' ?>">
        <?php if ($esAdminModulo): ?>
        <div class="left-column">
            <div class="list-box">
                <?php /* En la ventana incrustada el título ya lo pone la ventana. */ ?>
                <?php if (!$embed_equipo): ?>
                <div class="list-header">
                    <div>
                        <h2>Agregar / editar equipo</h2>
                        <p id="eqMaestroSub">Aprieta una fila del listado para cargarla ac&aacute;.</p>
                    </div>
                    <?php /* Igual que en el maestro de usuarios: deja el formulario en
                             blanco para cargar un equipo nuevo. */ ?>
                    <button type="button" class="btn-maestro-nuevo" onclick="nuevoEquipoMaestro()" title="Dejar el formulario en blanco para cargar un equipo nuevo">
                        <i class="fas fa-plus"></i> Nuevo
                    </button>
                </div>

                <?php /* El historial del PC ya no está en cada fila: se ve acá, del equipo
                         que esté cargado. Va con el nombre escrito y no solo con un icono:
                         quien entre por primera vez tiene que entender qué hace. */ ?>
                <div class="maestro-acciones-fila">
                    <button type="button" id="btnHistorialEquipoMaestro" class="btn-maestro-texto" onclick="historialEquipoDesdeMaestro()" title="Ver el historial de asignaciones del equipo cargado" disabled>
                        <i class="fas fa-clock-rotate-left"></i> Ver historial
                    </button>
                </div>
                <?php endif; ?>
                <?php if ($volver_sucursal_equipo !== ''): ?>
                    <a class="volver-sucursal-eq" href="sucursales_infra.php?sucursal=<?= rawurlencode($volver_sucursal_equipo) ?>">
                        <i class="fas fa-arrow-left"></i> Volver a <?= h($volver_sucursal_equipo) ?>
                    </a>
                <?php endif; ?>
                <form method="POST" action="equipos.php" class="form-equipo-maestro" id="formEquipoMaestro">
                    <input type="hidden" name="mac_original" id="eq_mac_original">
                    <?php if ($embed_equipo): ?>
                        <input type="hidden" name="embed" value="1">
                    <?php elseif ($volver_sucursal_equipo !== ''): ?>
                        <input type="hidden" name="volver_sucursal" value="<?= h($volver_sucursal_equipo) ?>">
                    <?php endif; ?>
                    <label>MAC principal <span class="obligatorio">*</span>
                        <input type="text" name="mac" id="eq_mac" required placeholder="AA-BB-CC-DD-EE-FF">
                    </label>
                    <label>Nombre equipo
                        <input type="text" name="nombre_equipo" id="eq_nombre_equipo" placeholder="13-HENRIQUEZ-NB">
                        <small id="eq_pista_codigo"></small>
                    </label>
                    <label>Sucursal
                        <select name="sucursal_usuario" id="eq_sucursal_usuario">
                            <option value="">Sin sucursal</option>
                            <?php foreach ($sucursalesEquipoMaestro as $sucOpcion): ?>
                                <option value="<?= h($sucOpcion) ?>"><?= h($sucOpcion) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <div class="form-equipo-fila">
                        <label>Usuario asignado
                            <span class="busca-usuario">
                                <input type="text" name="usuario_asignado" id="eq_usuario_asignado" autocomplete="off"
                                       placeholder="Escribe el nombre" role="combobox" aria-expanded="false"
                                       aria-controls="eq_usuario_lista" aria-autocomplete="list"
                                       oninput="buscarUsuarioEquipo(this)" onkeydown="teclaUsuarioEquipo(event)" onblur="cerrarUsuarioEquipo()">
                                <span class="busca-usuario-lista" id="eq_usuario_lista" role="listbox" hidden></span>
                            </span>
                        </label>
                        <label>&Aacute;rea
                            <input type="text" name="area_usuario" id="eq_area_usuario">
                        </label>
                    </div>
                    <input type="hidden" name="asignar_rut" id="eq_asignar_rut">
                    <input type="hidden" name="desasignar_usuario" id="eq_desasignar" value="1" disabled>
                    <small class="pista-usuario" id="eq_pista_usuario"></small>
                    <?php /* Mismos campos y opciones que al registrar un PC en
                             registro_nuevo_usuarios.php, más la sucursal. */ ?>
                    <div class="form-equipo-fila">
                        <label>Marca / modelo
                            <input type="text" name="marca_modelo" id="eq_marca_modelo" placeholder="Lenovo / Dell / HP">
                        </label>
                        <label>N&uacute;mero de serie
                            <input type="text" name="numero_serie" id="eq_numero_serie" placeholder="S/N">
                        </label>
                    </div>

                    <p class="form-equipo-grupo">Hardware</p>
                    <div class="form-equipo-fila">
                        <label>Tipo equipo
                            <select name="tipo_equipo" id="eq_tipo_equipo">
                                <option value="">&mdash; Seleccionar &mdash;</option>
                                <option value="PC">PC</option>
                                <option value="Notebook">Notebook</option>
                                <option value="Macbook">Macbook</option>
                            </select>
                        </label>
                        <label>Procesador
                            <input type="text" name="procesador" id="eq_procesador" placeholder="i5 / i7 / Ryzen">
                        </label>
                    </div>
                    <div class="form-equipo-fila">
                        <label>Memoria RAM
                            <input type="text" name="memoria" id="eq_memoria" placeholder="8 / 16 / 20GB">
                        </label>
                        <label>Tipo disco
                            <select name="tipo_disco" id="eq_tipo_disco">
                                <option value="">&mdash; Seleccionar &mdash;</option>
                                <option value="SSD">SSD</option>
                                <option value="HDD">HDD</option>
                            </select>
                        </label>
                    </div>

                    <p class="form-equipo-grupo">Software y estado</p>
                    <div class="form-equipo-fila">
                        <label>Sistema operativo
                            <select name="windows" id="eq_windows">
                                <option value="">&mdash; Seleccionar &mdash;</option>
                                <option value="W10">W10</option>
                                <option value="W11">W11</option>
                            </select>
                        </label>
                        <label>Key / licencia Windows
                            <input type="text" name="nlicencia" id="eq_nlicencia" maxlength="29" autocomplete="off" placeholder="XXXXX-XXXXX-XXXXX-XXXXX-XXXXX">
                        </label>
                    </div>
                    <div class="form-equipo-fila">
                        <label>Tarjeta wifi
                            <select name="wifi" id="eq_wifi">
                                <option value="">&mdash;</option>
                                <option>S&iacute;</option>
                                <option>No</option>
                            </select>
                        </label>
                        <label>Estado del PC
                            <select name="estado_equipo" id="eq_estado_equipo">
                                <option>PC nuevo</option>
                                <option>PC usado</option>
                                <option>Reasignado desde otro usuario</option>
                                <option>En revisi&oacute;n</option>
                                <option>Inactivo</option>
                            </select>
                        </label>
                    </div>
                    <label>Fecha compra
                        <input type="date" name="fecha_compra" id="eq_fecha_compra">
                    </label>
                    <label>&iquest;PC funcionando?
                        <?php /* En la base sigue siendo la columna "inactivo" (Y/N), que es
                                 como lo graba el registro de PC y como lo leen los informes:
                                 funcionando = N, no funcionando = Y. */ ?>
                        <select name="inactivo" id="eq_inactivo">
                            <option value="N">S&iacute;</option>
                            <option value="Y">No</option>
                        </select>
                        <small class="pista-codigo">Con "No" sale del listado de su sucursal.</small>
                    </label>
                    <div class="form-equipo-acciones">
                        <button type="submit" class="btn-eq-guardar"><i class="fas fa-save"></i> Guardar</button>
                        <?php if ($embed_equipo): ?>
                            <button type="button" class="btn-eq-limpiar" onclick="cerrarVentanaEquipo()">Cerrar</button>
                        <?php else: ?>
                            <button type="button" class="btn-eq-limpiar" onclick="limpiarEquipoMaestro()">Limpiar</button>
                            <?php /* Borrar el equipo se hace acá, como en el maestro de
                                     usuarios: aparece solo cuando hay uno cargado. */ ?>
                            <button type="button" id="btnEliminarEquipoMaestro" class="btn-eq-eliminar" onclick="eliminarEquipoDesdeMaestro()" style="display:none;">
                                <i class="fas fa-trash"></i> Eliminar
                            </button>
                        <?php endif; ?>
                    </div>
                </form>
            </div>
        </div>
        <?php endif; ?>
        <?php /* En la ventana incrustada solo va el formulario. */ ?>
        <?php if (!$embed_equipo): ?>
        <div class="right-column">
            <div class="list-box">
                <?php /* Un solo título arriba, como en el listado de usuarios: la barra
                         de la página se sacó y el botón de crear vive en esta línea. */ ?>
                <div class="list-header">
                    <div>
                        <h2>Listado de Equipos</h2>
                        <p><?= $esAdminModulo
                                ? 'Aprieta una fila y se abre la ficha de ese equipo para verla y modificarla.'
                                : 'Vista de consulta de los equipos registrados.' ?></p>
                    </div>
                    <?php if ($esAdminModulo): ?>
                        <?php /* Los dos botones de la cabecera. El de Excel abre la ventana
                                 con los filtros: estado, sucursal y fechas de compra. */ ?>
                        <div class="list-header-acciones">
                            <button type="button" class="btn-excel-equipos" onclick="abrirExportarExcel()">
                                <i class="fas fa-file-excel"></i> Excel
                            </button>
                            <button type="button" class="btn-nuevo-equipo" onclick="nuevaFichaEquipo()">
                                <i class="fas fa-plus"></i> Nuevo equipo
                            </button>
                        </div>
                    <?php endif; ?>
                </div>

                <?php /* Las tarjetas de total/activos/libres/inactivos se sacaron: los
                         mismos números ya están en las pastillas de arriba y acá solo
                         le quitaban alto al listado. */ ?>

                <div class="filters-top">
                    <div class="search-wrap">
                        <i class="fas fa-search"></i>
                        <input type="text" id="eqSearch" placeholder="Filtrar por MAC, nombre equipo, usuario, sucursal o modelo..." oninput="filterTable()" value="<?= h($buscar_inicial) ?>">
                    </div>
                    <select id="filterLibres" class="form-control" style="width: 170px; border-radius: 999px; height: 46px;" onchange="filterTable()">
                        <option value="">Todos los equipos</option>
                        <option value="libres">Equipos libres</option>
                        <?php /* Los que quedaron con "¿PC funcionando? No" y salieron
                                 del listado de su sucursal se encuentran acá. */ ?>
                        <option value="nofuncionan">No funcionando</option>
                        <option value="sinsucursal">Sin sucursal registrada</option>
                        <option value="sincodigo">Sin c&oacute;digo de sucursal en el nombre</option>
                        <option value="porarreglar">Sin sucursal y sin c&oacute;digo</option>
                    </select>
                    <?php /* El filtro de sucursal se movió a su propia columna, como en el
                             listado de usuarios: se ve al lado del dato que filtra. */ ?>
                    <button type="button" class="btn-reset" onclick="limpiarFiltros()"><i class="fas fa-eraser"></i> Limpiar filtros</button>
                    <span id="eqFiltroCuenta" class="eq-filtro-cuenta"></span>
                </div>

                <div class="table-scroll">
                    <table id="eqTable">
                        <thead>
                            <tr>
                                <?php /* Un dato por celda y una línea por celda: la grilla no crece
                                         hacia abajo. Las columnas angostas van en píxeles desde el
                                         CSS; el resto en porcentaje sumando 100. */ ?>
                                <th class="col-num">#</th>
                                <th class="col-mac">MAC</th>
                                <th style="width:16%;">Equipo</th>
                                <th style="width:19%;">Usuario</th>
                                <th class="th-filter" style="width:12%;">
                                    Sucursal
                                    <select id="filterSucursal" class="column-filter" onchange="filterTable()" onclick="event.stopPropagation()">
                                        <option value="">Todas</option>
                                        <?php foreach ($sucursalesEquipoMaestro as $sucFiltro): ?>
                                            <option value="<?= h($sucFiltro) ?>"><?= h($sucFiltro) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </th>
                                <th style="width:10%;">Tipo</th>
                                <th style="width:13%;">Procesador</th>
                                <th class="col-ram">RAM</th>
                                <th style="width:16%;">Modelo</th>
                                <th style="width:14%;">Estado</th>
                                <th class="col-compra">Compra</th>
                                <?php /* No hay columna de acciones: el equipo se edita apretando
                                         la fila, y borrar e historial están en el maestro. */ ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php $filaNumEq = 0; ?>
                            <?php foreach ($equipos as $e):
                                $filaNumEq++;
                                $mac = trim((string)($e['mac'] ?? ''));
                                $nombre_equipo = trim((string)($e['nombre_equipo'] ?? ''));
                                $modelo = trim((string)($e['marca_modelo'] ?? ''));
                                $usuario_asignado = trim((string)($e['usuario_asignado'] ?? ''));
                                $sucursal_usuario = trim((string)($e['sucursal_usuario'] ?? ''));
                                $area_usuario = trim((string)($e['area_usuario'] ?? ''));
                                $inactivo = strtolower(trim((string)($e['inactivo'] ?? '')));
                                $esInactivo = in_array($inactivo, ['si','sí','s','y','1'], true);
                                $estado = $esInactivo ? 'Inactivo' : 'Activo';
                                $esLibre = ($usuario_asignado === '');
                                $historialEquipoActual = $historial_equipos[macKeyHistorialEquipo($mac)] ?? [];
                                $search = strtolower(
                                    $mac . ' ' . $nombre_equipo . ' ' . $modelo . ' ' . ($e['numero_serie'] ?? '') . ' ' .
                                    $usuario_asignado . ' ' . $sucursal_usuario . ' ' . $area_usuario . ' ' .
                                    ($e['windows'] ?? '') . ' ' . ($e['procesador'] ?? '') . ' ' . ($e['memoria'] ?? '') . ' ' .
                                    ($e['tipo_equipo'] ?? '') . ' ' . ($e['conexion_remota'] ?? '')
                                );
                            ?>
                            <?php
                            /* Marcas para los filtros: sin sucursal registrada y sin
                               código de sucursal en el nombre (formato 10-XXX-YY-NB). */
                            $sinSucursalFila = trim((string)($e['sucursal_usuario'] ?? '')) === '';
                            $codigoFila = '';
                            if (preg_match('/^\s*([A-Za-z0-9]{1,3})\s*-/', (string)($e['nombre_equipo'] ?? ''), $mCodFila)) {
                                $codigoFila = strtoupper($mCodFila[1]);
                                if (ctype_digit($codigoFila)) $codigoFila = (string)(int)$codigoFila;
                            }
                            $sinCodigoFila = !isset($codigosPcEquipoMaestro[$codigoFila]);
                            ?>
                            <tr data-search="<?= h($search) ?>" data-mac="<?= h(strtolower($mac)) ?>" data-libre="<?= $esLibre ? 'true' : 'false' ?>" data-sinsucursal="<?= $sinSucursalFila ? 'true' : 'false' ?>" data-sincodigo="<?= $sinCodigoFila ? 'true' : 'false' ?>" data-inactivo="<?= in_array(strtolower(trim((string)($e['inactivo'] ?? ''))), ['si','sí','s','y','1'], true) ? 'true' : 'false' ?>" data-sucursal="<?= h(trim((string)($e['sucursal_usuario'] ?? ''))) ?>"<?php if ($esAdminModulo): ?> data-historial="<?= h(base64_encode(json_encode($historialEquipoActual, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))) ?>" onclick='abrirFichaEquipo(<?= h(json_encode($e, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>)'<?php endif; ?>>
                                <?php
                                    /* Una celda, un dato. Lo que no hay va en gris tenue en vez de
                                       "Sin ...", y lo que no alcanza a mostrarse queda en el
                                       tooltip de su celda. */
                                    $vacioEq = '<span class="vacio">—</span>';
                                    $procesadorEq = trim((string)($e['procesador'] ?? ''));
                                    $memoriaEq    = trim((string)($e['memoria'] ?? ''));
                                    $discoEq      = trim((string)($e['tipo_disco'] ?? ''));
                                    $tipoEq       = trim((string)($e['tipo_equipo'] ?? ''));
                                    $estadoEq     = trim((string)($e['estado_equipo'] ?? ''));
                                    $serieEq      = trim((string)($e['numero_serie'] ?? ''));
                                    $remotaEq     = trim((string)($e['conexion_remota'] ?? ''));
                                    $ocSapEq      = trim((string)($e['oc_sap'] ?? ''));
                                    $compraEq     = trim((string)($e['fecha_compra'] ?? ''));
                                    if ($compraEq === '0000-00-00') $compraEq = '';
                                    $compraTxtEq  = $compraEq !== '' ? date('d-m-Y', strtotime($compraEq)) : '';
                                ?>
                                <td class="col-num"><?= (int)$filaNumEq ?></td>

                                <td class="col-mac" title="<?= h($mac) ?><?= $serieEq !== '' ? ' · S/N: ' . h($serieEq) : '' ?>">
                                    <?= $mac !== '' ? '<span class="mono">' . h($mac) . '</span>' : $vacioEq ?>
                                </td>

                                <td title="<?= h($nombre_equipo) ?><?= $remotaEq !== '' ? ' · Remoto: ' . h($remotaEq) : '' ?>">
                                    <?= $nombre_equipo !== '' ? '<b>' . h($nombre_equipo) . '</b>' : $vacioEq ?>
                                    <?php if ($remotaEq !== ''): ?>
                                        <i class="fas fa-desktop icono-extra" title="Remoto: <?= h($remotaEq) ?>"></i>
                                    <?php endif; ?>
                                </td>

                                <td title="<?= h($usuario_asignado) ?><?= $area_usuario !== '' ? ' · ' . h($area_usuario) : '' ?>">
                                    <?= $usuario_asignado !== '' ? h($usuario_asignado) : $vacioEq ?>
                                </td>

                                <td title="<?= h($sucursal_usuario) ?>"><?= $sucursal_usuario !== '' ? h($sucursal_usuario) : $vacioEq ?></td>

                                <td title="<?= h($tipoEq) ?>"><?= $tipoEq !== '' ? h($tipoEq) : $vacioEq ?></td>

                                <td title="<?= h($procesadorEq) ?><?= $discoEq !== '' ? ' · Disco: ' . h($discoEq) : '' ?>">
                                    <?= $procesadorEq !== '' ? h($procesadorEq) : $vacioEq ?>
                                </td>

                                <td class="col-ram" title="<?= h($memoriaEq) ?>"><?= $memoriaEq !== '' ? h($memoriaEq) : $vacioEq ?></td>

                                <td title="<?= h($modelo) ?>"><?= $modelo !== '' ? h($modelo) : $vacioEq ?></td>

                                <td title="<?= h($estadoEq) ?><?= $ocSapEq !== '' ? ' · OC/SAP: ' . h($ocSapEq) : '' ?>">
                                    <?= $estadoEq !== '' ? h($estadoEq) : $vacioEq ?>
                                </td>

                                <td class="col-compra" title="<?= h($compraTxtEq) ?>"><?= $compraTxtEq !== '' ? h($compraTxtEq) : $vacioEq ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <?php endif; ?>
    </section>
</div>

<?php if ($esAdminModulo && !$embed_equipo): ?>
<?php /*
   LA FICHA DEL EQUIPO
   Se aprieta una fila y entra este panel por la derecha, igual que la ficha de
   las personas: los datos del equipo en la primera pestaña y su impresora en la
   segunda, que es lo único que un equipo tiene asociado. Los datos ya vienen con
   la fila, así que no se pide nada al servidor al abrirla.
*/ ?>
<aside id="panelEquipo" class="panel-equipo" aria-hidden="true">
    <div class="panel-equipo-head">
        <div class="panel-equipo-quien">
            <span class="panel-equipo-icono"><i class="fas fa-desktop"></i></span>
            <div>
                <h2 id="eqFichaNombre">Ficha del equipo</h2>
                <span class="sub" id="eqFichaSub"></span>
                <div class="eq-acciones-cabecera">
                    <button type="button" class="eq-accion-cabecera" id="eqFichaHistorial" onclick="historialDesdeLaFichaEquipo()">
                        <i class="fas fa-clock-rotate-left"></i> Ver historial
                    </button>
                    <button type="button" class="eq-accion-cabecera borrar" id="eqFichaBorrar" onclick="eliminarDesdeLaFichaEquipo()">
                        <i class="fas fa-trash"></i> Eliminar equipo
                    </button>
                </div>
            </div>
        </div>
        <button type="button" class="panel-equipo-cerrar" onclick="cerrarFichaEquipo()" title="Cerrar la ficha (Esc)">&times;</button>
    </div>

    <?php /* Sin pestañas: la ficha del equipo muestra solo el equipo. La impresora
             se ve y se cambia en la ficha de la persona. */ ?>
    <form action="equipos.php" method="POST" id="formFichaEquipo" onsubmit="return confirmarGuardarFichaEquipo(event)">
        <?php /* Solo viaja la MAC con la que se identifica el equipo: el servidor
                 escribe únicamente los campos que manda el formulario, así que al
                 no venir el usuario asignado ni la impresora, esos datos no cambian. */ ?>
        <input type="hidden" name="mac_original" id="eqf_mac_original">

        <div class="panel-equipo-cuerpo">
            <div class="eq-panel abierto" data-panel="equipo" id="eqPanelEquipo"></div>
        </div>

        <div class="panel-equipo-pie">
            <button type="submit" class="btn-eq-ficha-guardar">Guardar cambios</button>
            <button type="button" class="btn-eq-ficha-cancelar" onclick="cerrarFichaEquipo()">Cancelar cambios</button>
        </div>
    </form>
</aside>
<?php endif; ?>

<?php if ($esAdminModulo): ?>
<div id="modalEliminarEquipo" class="modal-center">
    <div class="modal-box danger">
        <h2><i class="fas fa-triangle-exclamation"></i> ¿Borrar PC?</h2>
        <p>Esto eliminará el equipo desde la tabla <b>equipos</b>. Si estaba asignado a un usuario, también se limpiará su PC en la ficha del usuario.</p>
        <div class="modal-info" id="eliminarEquipoInfo">Equipo seleccionado</div>
        <div class="modal-actions">
            <button type="button" class="modal-cancel" onclick="cerrarEliminarEquipo()">Cancelar</button>
            <a href="#" id="linkEliminarEquipo" class="modal-delete"><i class="fas fa-trash"></i> Sí, borrar</a>
        </div>
    </div>
</div>


<div id="modalHistorialEquipo" class="modal-center">
    <div class="modal-box" style="width:min(680px,95vw);text-align:left;">
        <h2 style="text-align:center;"><i class="fas fa-clock-rotate-left"></i> Historial del PC</h2>
        <p id="historialEquipoTitulo" style="text-align:center;max-width:620px;">Equipo seleccionado</p>
        <div id="historialEquipoLista" class="history-list"></div>
        <div class="modal-actions" style="margin-top:16px;grid-template-columns:1fr;">
            <button type="button" class="modal-cancel" onclick="cerrarHistorialEquipo()">Cerrar</button>
        </div>
    </div>
</div>



<div id="modalActaEntrega" class="modal-center">
    <div class="modal-box acta-modal">
        <h2><i class="fas fa-file-signature"></i> Acta de entrega de equipo</h2>
        <p>Busca el usuario por nombre o completa manualmente. Al generar el acta, se creará automáticamente el link único para firma electrónica.</p>

        <form class="report-modal-form" method="POST" action="equipos.php" target="_blank" id="formActaEntrega">
            <input type="hidden" name="acta_entrega" value="1">
            <input type="hidden" name="receptor_correo" id="actaCorreo">

            <div class="acta-form-grid">
                <div class="mini-section-label">Colaborador que recibe</div>

                <div class="span-2">
                    <label>Buscar usuario registrado</label>
                    <div class="acta-user-search-wrap">
                        <input type="text"
                               id="actaBuscarUsuario"
                               placeholder="Escribe nombre del usuario..."
                               autocomplete="off"
                               oninput="buscarUsuarioActa()"
                               onfocus="buscarUsuarioActa()"
                               onkeydown="teclasBuscadorActa(event)">
                        <div id="actaResultadosUsuarios" class="acta-user-results"></div>
                    </div>
                </div>

                <div>
                    <label>Nombre usuario</label>
                    <input type="text" name="receptor_nombre" id="actaNombre" placeholder="Nombre y apellido" required>
                </div>

                <div>
                    <label>Sucursal</label>
                    <select id="actaSucursalSelect" onchange="aplicarSucursalActa(this.value)" required>
                        <option value="">Selecciona sucursal</option>
                        <?php foreach ($sucursales_acta as $sucActa): ?>
                            <option value="<?= h($sucActa['sucursal']) ?>"><?= h($sucActa['sucursal']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <input type="hidden" name="receptor_sucursal" id="actaSucursal">
                    <input type="text" id="actaSucursalDireccion" class="acta-sucursal-direccion" placeholder="Direccion de sucursal" oninput="actualizarSucursalActaDesdeCampos()">
                </div>

                <div class="mini-section-label">Equipo entregado</div>

                <div>
                    <label>Tipo de equipo</label>
                    <select name="tipo_equipo_manual" id="actaTipoEquipo">
                        <option value="Notebook">Notebook</option>
                        <option value="PC">PC</option>
                        <option value="MacBook">MacBook</option>
                    </select>
                </div>

                <div>
                    <label>Modelo</label>
                    <input type="text" name="marca_modelo_manual" id="actaModeloEquipo" placeholder="Ej: Lenovo V14 / Dell Latitude / MacBook Air">
                </div>

                <div class="span-2">
                    <label>Número de serie</label>
                    <input type="text" name="serie_manual" id="actaSerieEquipo" placeholder="S/N">
                </div>

                <div>
                    <label>Fecha de entrega</label>
                    <input type="date" name="fecha_entrega" value="<?= h(date('Y-m-d')) ?>" required>
                </div>

                <div>
                    <label>¿Quien entrega?</label>
                    <input type="text" name="entrega_por" value="<?= h($_SESSION['nombre_usuario'] ?? 'Soporte TI') ?>" placeholder="Nombre de quien entrega">
                </div>

                <div class="mini-section-label">Accesorios entregados</div>

                <div class="span-2 check-grid">
                    <label><input type="checkbox" name="accesorios[]" value="Cargador PC" checked> Cargador PC</label>
                    <label><input type="checkbox" name="accesorios[]" value="Mouse"> Mouse</label>
                    <label><input type="checkbox" name="accesorios[]" value="Teclado"> Teclado</label>
                    <label><input type="checkbox" name="accesorios[]" value="Monitor"> Monitor</label>
                    <label><input type="checkbox" name="accesorios[]" value="Bolso"> Bolso</label>
                    <label><input type="checkbox" name="accesorios[]" value="Adaptador"> Adaptador</label>
                </div>
                <div class="span-2">
                    <label>Observaciones</label>
                    <textarea name="observaciones_acta" placeholder="Ej: Equipo nuevo, se entrega configurado con Office, correo, dominio, impresoras, etc."></textarea>
                </div>

                <div class="report-note span-2">
                    El acta se abre en una pestaña nueva para imprimir o guardar como PDF.
                </div>
            </div>

            <div class="modal-actions" style="margin-top:16px;">
                <button type="button" class="modal-cancel" onclick="cerrarActaEntrega()">Cancelar</button>
                <button type="submit" class="modal-confirm" style="background:#111;color:#ffc107;">
                    <i class="fas fa-file-signature"></i> Generar acta
                </button>
            </div>
        </form>
    </div>
</div>

<div id="modalInformeAntiguos" class="modal-center">
    <div class="modal-box">
        <h2><i class="fas fa-file-pdf"></i> Informe PC antiguos</h2>
        <p>Filtra por sucursal y genera un informe con usuarios activos que tienen PC asignado, ordenado por fecha de compra más antigua.</p>
        <form class="report-modal-form" method="GET" action="equipos.php" target="_blank">
            <input type="hidden" name="informe_pc_antiguos" value="1">
            <div><label>Sucursal</label><select name="sucursal"><option value="">Todas las sucursales</option><?php foreach ($sucursales_equipos as $suc): ?><option value="<?= h($suc) ?>"><?= h($suc) ?></option><?php endforeach; ?></select></div>
            <div><label>Límite de equipos</label><select name="limite"><option value="0">Mostrar todos</option><option value="10">Top 10 más antiguos</option><option value="20">Top 20 más antiguos</option><option value="50">Top 50 más antiguos</option></select></div>
            <div><label>Título opcional</label><input type="text" name="titulo" placeholder="Ej: Renovación de notebooks 2026"></div>
            <div class="report-note">El informe considera solo equipos activos, con usuario asignado activo y fecha de compra válida. Se abre en una pestaña nueva para imprimirlo o guardarlo como PDF.</div>
            <div class="modal-actions"><button type="button" class="modal-cancel" onclick="cerrarInformeAntiguos()">Cancelar</button><button type="submit" class="modal-confirm"><i class="fas fa-file-pdf"></i> Generar informe</button></div>
        </form>
    </div>
</div>

<div id="modalExportarExcel" class="modal-center">
    <div class="modal-box">
        <h2><i class="fas fa-file-excel"></i> Exportar todos los PC</h2>
        <p>Descarga el listado de PC filtrado por estado, sucursal y fecha de compra.</p>
        <form class="report-modal-form" method="GET" action="equipos.php">
            <input type="hidden" name="exportar_excel" value="1">
            <div>
                <label>Estado</label>
                <select name="estado">
                    <option value="">Todos</option>
                    <option value="activos">Activos</option>
                    <option value="inactivos">Inactivos</option>
                    <option value="asignados">Con usuario asignado</option>
                    <option value="libres">Libres / sin usuario</option>
                </select>
            </div>
            <div>
                <label>Sucursal</label>
                <select name="sucursal">
                    <option value="">Todas las sucursales</option>
                    <?php foreach ($sucursales_equipos as $suc): ?>
                        <option value="<?= h($suc) ?>"><?= h($suc) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label>Compra desde</label>
                <input type="date" name="compra_desde">
            </div>
            <div>
                <label>Compra hasta</label>
                <input type="date" name="compra_hasta">
            </div>
            <div class="report-note">Si dejas los filtros en blanco, exporta todos los PC. El archivo se abre en Excel.</div>
            <div class="modal-actions">
                <button type="button" class="modal-cancel" onclick="cerrarExportarExcel()">Cancelar</button>
                <button type="submit" class="modal-confirm" style="background:#198754;color:#fff;">
                    <i class="fas fa-download"></i> Descargar Excel
                </button>
            </div>
        </form>
    </div>
</div>

<?php endif; ?>

<script>
    const buscarInicial = <?= json_encode($buscar_inicial, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;

    function filterTable() {
        const q = (document.getElementById('eqSearch').value || '').toLowerCase().trim();
        const filterLibres = document.getElementById('filterLibres').value;
        const selSucursal = document.getElementById('filterSucursal');
        const sucursalBuscada = selSucursal ? normalizarNombreEq(selSucursal.value) : '';

        let visibles = 0;
        document.querySelectorAll('#eqTable tbody tr').forEach(row => {
            const txt = row.dataset.search || '';
            const esLibre = row.dataset.libre === 'true';
            const sinSucursal = row.dataset.sinsucursal === 'true';
            const sinCodigo = row.dataset.sincodigo === 'true';
            const noFunciona = row.dataset.inactivo === 'true';

            let show = true;
            if (q && !txt.includes(q)) show = false;
            if (filterLibres === 'libres' && !esLibre) show = false;
            if (filterLibres === 'nofuncionan' && !noFunciona) show = false;
            if (sucursalBuscada && normalizarNombreEq(row.dataset.sucursal) !== sucursalBuscada) show = false;
            if (filterLibres === 'sinsucursal' && !sinSucursal) show = false;
            if (filterLibres === 'sincodigo' && !sinCodigo) show = false;
            if (filterLibres === 'porarreglar' && !(sinSucursal && sinCodigo)) show = false;

            row.style.display = show ? '' : 'none';
            if (show) visibles++;
        });
        const aviso = document.getElementById('eqFiltroCuenta');
        if (aviso) aviso.textContent = visibles + ' equipo(s) a la vista';
    }

    function limpiarFiltros() {
        document.getElementById('eqSearch').value = '';
        document.getElementById('filterLibres').value = '';
        const selSucursal = document.getElementById('filterSucursal');
        if (selSucursal) selSucursal.value = '';
        filterTable();
    }

    function abrirEliminarEquipo(mac, nombre, usuario) {
        const info = document.getElementById('eliminarEquipoInfo');
        const link = document.getElementById('linkEliminarEquipo');
        const modal = document.getElementById('modalEliminarEquipo');
        if (!info || !link || !modal) return;
        const detalleUsuario = usuario && usuario !== 'Sin usuario' ? `Asignado a: ${escapeHtml(usuario)}` : 'Sin usuario asignado';
        info.innerHTML = `<div style="font-weight:900">${escapeHtml(nombre || 'Sin nombre equipo')}</div><div style="font-family:Consolas,monospace;margin-top:4px">MAC: ${escapeHtml(mac || 'Sin MAC')}</div><div style="margin-top:4px;color:#555">${detalleUsuario}</div>`;
        link.href = `equipos.php?delete=${encodeURIComponent(mac || '')}`;
        modal.style.display = 'flex';
    }

    function cerrarEliminarEquipo() {
        const modal = document.getElementById('modalEliminarEquipo');
        if (modal) modal.style.display = 'none';
    }

    function textoUsuarioHistorial(valor) {
        const limpio = String(valor || '').trim();
        return limpio ? limpio : 'Libre / sin usuario';
    }

    function abrirHistorialEquipoDesdeBoton(btn) {
        if (!btn) return;
        let historial = [];
        try {
            const raw = atob(btn.dataset.historial || 'W10=');
            const bytes = Uint8Array.from(raw, c => c.charCodeAt(0));
            historial = JSON.parse(new TextDecoder('utf-8').decode(bytes));
        } catch (e) {
            historial = [];
        }
        abrirHistorialEquipo(btn.dataset.mac || '', btn.dataset.nombre || 'Sin nombre equipo', historial);
    }

    function abrirHistorialEquipo(mac, nombre, historial) {
        const modal = document.getElementById('modalHistorialEquipo');
        const titulo = document.getElementById('historialEquipoTitulo');
        const lista = document.getElementById('historialEquipoLista');
        if (!modal || !titulo || !lista) return;

        titulo.textContent = `${nombre || 'Sin nombre equipo'} · MAC ${mac || 'Sin MAC'}`;
        const rows = Array.isArray(historial) ? historial : [];

        if (!rows.length) {
            lista.innerHTML = '<div class="history-empty">Este PC todavía no tiene movimientos registrados.</div>';
        } else {
            lista.innerHTML = rows.map(row => {
                const fecha = escapeHtml(row.creado_en || '');
                const accion = escapeHtml(row.accion || 'Movimiento');
                const origen = escapeHtml(row.origen || '');
                const anterior = escapeHtml(textoUsuarioHistorial(row.usuario_anterior));
                const nuevo = escapeHtml(textoUsuarioHistorial(row.usuario_nuevo));
                const sucAnterior = escapeHtml(row.sucursal_anterior || 'Sin sucursal');
                const sucNueva = escapeHtml(row.sucursal_nueva || 'Sin sucursal');
                const obs = row.observacion ? `<span>${escapeHtml(row.observacion)}</span>` : '';
                return `
                    <div class="history-item">
                        <b>${accion}: ${anterior} → ${nuevo}</b>
                        <span>${fecha}${origen ? ' · ' + origen : ''}</span>
                        <span>${sucAnterior} → ${sucNueva}</span>
                        ${obs}
                    </div>
                `;
            }).join('');
        }

        modal.style.display = 'flex';
    }

    function cerrarHistorialEquipo() {
        document.getElementById('modalHistorialEquipo').style.display = 'none';
    }

    function escapeHtml(value) {
        return String(value || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function abrirInformeAntiguos() {
        const modal = document.getElementById('modalInformeAntiguos');
        if (modal) modal.style.display = 'flex';
    }

    function cerrarInformeAntiguos() {
        const modal = document.getElementById('modalInformeAntiguos');
        if (modal) modal.style.display = 'none';
    }

    function abrirExportarExcel() {
        const modal = document.getElementById('modalExportarExcel');
        if (modal) modal.style.display = 'flex';
    }

    function cerrarExportarExcel() {
        const modal = document.getElementById('modalExportarExcel');
        if (modal) modal.style.display = 'none';
    }

    <?php /* La ventana incrustada no tiene el acta de entrega, así que no carga
             su lista de usuarios, que es lo más pesado de esta página. */ ?>
    const usuariosActa = <?php
        $usuariosActaJs = [];
        $usuariosActaKeys = [];

        foreach ($embed_equipo ? [] : $usuarios_activos as $u) {
            $nombreU = trim((string)($u['nombre'] ?? ''));
            if ($nombreU === '') {
                continue;
            }

            $claveUsuarioActa = normalizarClaveActaUsuario($nombreU);
            $equipoActa = $equipos_acta_por_usuario[$claveUsuarioActa] ?? [];
            $rutCompleto = trim((string)($u['rut'] ?? ''));
            if ($rutCompleto !== '' && trim((string)($u['dv'] ?? '')) !== '') {
                $rutCompleto .= '-' . trim((string)$u['dv']);
            }

            $usuariosActaKeys[$claveUsuarioActa] = true;
            $usuariosActaJs[] = [
                'nombre' => $nombreU,
                'sucursal' => trim((string)($u['sucursal'] ?? '')),
                'correo' => trim((string)($u['correo'] ?? '')),
                'rut' => $rutCompleto,
                'tipo_equipo' => trim((string)($equipoActa['tipo_equipo'] ?? '')),
                'modelo' => trim((string)($equipoActa['marca_modelo'] ?? '')),
                'numero_serie' => trim((string)($equipoActa['numero_serie'] ?? '')),
                'nombre_equipo' => trim((string)($equipoActa['nombre_equipo'] ?? '')),
                'mac' => trim((string)($equipoActa['mac'] ?? '')),
            ];
        }

        foreach ($embed_equipo ? [] : $equipos_acta_por_usuario as $claveUsuarioActa => $equipoActa) {
            if (isset($usuariosActaKeys[$claveUsuarioActa])) {
                continue;
            }

            $nombreEquipoUsuario = trim((string)($equipoActa['usuario_asignado'] ?? ''));
            if ($nombreEquipoUsuario === '') {
                continue;
            }

            $usuariosActaJs[] = [
                'nombre' => $nombreEquipoUsuario,
                'sucursal' => trim((string)($equipoActa['sucursal_usuario'] ?? '')),
                'correo' => '',
                'rut' => '',
                'tipo_equipo' => trim((string)($equipoActa['tipo_equipo'] ?? '')),
                'modelo' => trim((string)($equipoActa['marca_modelo'] ?? '')),
                'numero_serie' => trim((string)($equipoActa['numero_serie'] ?? '')),
                'nombre_equipo' => trim((string)($equipoActa['nombre_equipo'] ?? '')),
                'mac' => trim((string)($equipoActa['mac'] ?? '')),
            ];
        }

        echo json_encode($usuariosActaJs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    ?>;

    const sucursalesActa = <?= json_encode($sucursales_acta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;

    function abrirActaEntrega() {
        const modal = document.getElementById('modalActaEntrega');
        if (modal) {
            modal.style.display = 'flex';
            cerrarResultadosActa();
        }
    }

    function cerrarActaEntrega() {
        const modal = document.getElementById('modalActaEntrega');
        if (modal) {
            modal.style.display = 'none';
        }
    }

    function normalizarTextoActa(valor) {
        return String(valor || '')
            .toLowerCase()
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .trim();
    }

    function normalizarTipoEquipoActa(valor) {
        const tipo = normalizarTextoActa(valor);
        if (tipo.includes('mac')) return 'MacBook';
        if (tipo.includes('pc') || tipo.includes('desktop') || tipo.includes('escritorio')) return 'PC';
        return 'Notebook';
    }

    function formatoSucursalActa(sucursal) {
        if (!sucursal) return '';
        return direccionSucursalActa(sucursal);
    }

    function limpiarCiudadActa(valor) {
        return String(valor || '')
            .replace(/\s*-\s*Chile\s*$/i, '')
            .replace(/\s*-\s*Per[uú]\s*$/i, '')
            .trim();
    }

    function direccionSucursalActa(sucursal) {
        if (!sucursal) return '';

        const direccion = String(sucursal.direccion || '').trim();
        const ciudad = limpiarCiudadActa(sucursal.ciudad);
        const direccionNormalizada = normalizarTextoActa(direccion);
        const ciudadNormalizada = normalizarTextoActa(ciudad);

        if (!direccion) return ciudad;
        if (!ciudad || ciudadNormalizada === 'santiago' || direccionNormalizada.includes(ciudadNormalizada)) {
            return direccion;
        }

        return `${direccion}, ${ciudad}`;
    }

    function buscarSucursalActa(valor) {
        const original = String(valor || '').trim();
        const buscada = normalizarTextoActa(original);
        if (!buscada) return null;

        const alias = {
            'casa matriz': 'santa rosa',
            'sala de ventas': 'santa rosa',
            'san joaquin': 'santa rosa',
            'v region': 'vina del mar',
            'vina': 'vina del mar',
            'viña': 'vina del mar',
            'peru': 'peru'
        };

        let clave = alias[buscada] || buscada;
        if (buscada.includes('sta rosa') || buscada.includes('santa rosa') || buscada.includes('5220')) {
            clave = 'santa rosa';
        }
        if (buscada.includes('el roble') && buscada.includes('bodega3')) {
            clave = 'quilicura';
        }
        if (buscada.includes('el roble') && (buscada.includes('bodega10') || buscada.includes('bodega 10'))) {
            clave = 'valle grande';
        }
        const encontrada = sucursalesActa.find(function(s) {
            const nombre = normalizarTextoActa(s.sucursal);
            return nombre === clave || clave.includes(nombre) || nombre.includes(clave);
        });

        return encontrada || null;
    }

    function resolverSucursalActa(valor) {
        const original = String(valor || '').trim();
        const encontrada = buscarSucursalActa(original);
        return encontrada ? formatoSucursalActa(encontrada) : original;
    }

    function actualizarSucursalActaDesdeCampos() {
        const select = document.getElementById('actaSucursalSelect');
        const hidden = document.getElementById('actaSucursal');
        const direccion = document.getElementById('actaSucursalDireccion');

        if (!hidden) return;

        const direccionTexto = direccion ? String(direccion.value || '').trim() : '';

        hidden.value = direccionTexto;
    }

    function aplicarSucursalActa(valor) {
        const select = document.getElementById('actaSucursalSelect');
        const hidden = document.getElementById('actaSucursal');
        const direccion = document.getElementById('actaSucursalDireccion');
        const encontrada = buscarSucursalActa(valor);

        if (encontrada) {
            if (select) select.value = encontrada.sucursal;
            if (direccion) direccion.value = direccionSucursalActa(encontrada);
            actualizarSucursalActaDesdeCampos();
            return;
        }

        const original = String(valor || '').trim();
        if (select) select.value = '';
        if (direccion) direccion.value = original;
        actualizarSucursalActaDesdeCampos();
    }

    function cerrarResultadosActa() {
        const box = document.getElementById('actaResultadosUsuarios');
        if (box) {
            box.classList.remove('show');
            box.innerHTML = '';
        }
    }

    function seleccionarUsuarioActa(index) {
        const usuario = usuariosActa[index];
        if (!usuario) {
            return;
        }

        const buscador = document.getElementById('actaBuscarUsuario');
        const nombre = document.getElementById('actaNombre');
        const correo = document.getElementById('actaCorreo');
        const tipoEquipo = document.getElementById('actaTipoEquipo');
        const modeloEquipo = document.getElementById('actaModeloEquipo');
        const serieEquipo = document.getElementById('actaSerieEquipo');

        if (buscador) buscador.value = usuario.nombre || '';
        if (nombre) nombre.value = usuario.nombre || '';
        aplicarSucursalActa(usuario.sucursal || '');
        if (correo) correo.value = usuario.correo || '';
        if (tipoEquipo && usuario.tipo_equipo) tipoEquipo.value = normalizarTipoEquipoActa(usuario.tipo_equipo);
        if (modeloEquipo) modeloEquipo.value = usuario.modelo || usuario.nombre_equipo || '';
        if (serieEquipo) serieEquipo.value = usuario.numero_serie || '';

        cerrarResultadosActa();
    }

    function buscarUsuarioActa() {
        const input = document.getElementById('actaBuscarUsuario');
        const box = document.getElementById('actaResultadosUsuarios');

        if (!input || !box) {
            return;
        }

        const q = normalizarTextoActa(input.value);

        if (q.length < 2) {
            cerrarResultadosActa();
            return;
        }

        const resultados = usuariosActa
            .map((u, index) => ({ ...u, index }))
            .filter(u => {
                const textoBuscable = [
                    u.nombre,
                    u.sucursal,
                    u.correo,
                    u.rut,
                    u.nombre_equipo,
                    u.modelo,
                    u.numero_serie
                ].map(normalizarTextoActa).join(' ');

                return textoBuscable.includes(q);
            })
            .slice(0, 12);

        if (!resultados.length) {
            box.innerHTML = '<div class="acta-user-empty">Sin resultados. Puedes escribir el nombre manualmente abajo.</div>';
            box.classList.add('show');
            return;
        }

        box.innerHTML = resultados.map((u, pos) => {
            const sucursal = u.sucursal ? `<small>${escapeHtmlActa(u.sucursal)}</small>` : '<small>Sin sucursal registrada</small>';
            const equipo = u.numero_serie
                ? `<small>Equipo: ${escapeHtmlActa(u.modelo || u.nombre_equipo || u.tipo_equipo || 'Asignado')} · S/N ${escapeHtmlActa(u.numero_serie)}</small>`
                : '';
            return `
                <button type="button"
                        class="acta-user-option ${pos === 0 ? 'active' : ''}"
                        onclick="seleccionarUsuarioActa(${u.index})">
                    ${escapeHtmlActa(u.nombre)}
                    ${sucursal}
                    ${equipo}
                </button>
            `;
        }).join('');

        box.classList.add('show');
    }

    function teclasBuscadorActa(event) {
        const box = document.getElementById('actaResultadosUsuarios');
        if (!box || !box.classList.contains('show')) {
            return;
        }

        const opciones = Array.from(box.querySelectorAll('.acta-user-option'));
        if (!opciones.length) {
            return;
        }

        let actual = opciones.findIndex(btn => btn.classList.contains('active'));

        if (event.key === 'ArrowDown') {
            event.preventDefault();
            opciones[actual]?.classList.remove('active');
            actual = actual >= opciones.length - 1 ? 0 : actual + 1;
            opciones[actual].classList.add('active');
            opciones[actual].scrollIntoView({ block: 'nearest' });
        }

        if (event.key === 'ArrowUp') {
            event.preventDefault();
            opciones[actual]?.classList.remove('active');
            actual = actual <= 0 ? opciones.length - 1 : actual - 1;
            opciones[actual].classList.add('active');
            opciones[actual].scrollIntoView({ block: 'nearest' });
        }

        if (event.key === 'Enter') {
            event.preventDefault();
            opciones[actual >= 0 ? actual : 0].click();
        }

        if (event.key === 'Escape') {
            cerrarResultadosActa();
        }
    }

    function escapeHtmlActa(valor) {
        return String(valor || '').replace(/[&<>"']/g, function (m) {
            return {
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#039;'
            }[m];
        });
    }

    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') {
            cerrarActaEntrega();
            cerrarInformeAntiguos();
            cerrarEliminarEquipo();
            cerrarExportarExcel();
        }
    });

    document.addEventListener('click', function(e) {
        const modalActa = document.getElementById('modalActaEntrega');
        const modalInforme = document.getElementById('modalInformeAntiguos');
        const modalEliminar = document.getElementById('modalEliminarEquipo');
        const modalHistorial = document.getElementById('modalHistorialEquipo');
        const modalExportar = document.getElementById('modalExportarExcel');
        const buscadorActa = document.querySelector('.acta-user-search-wrap');

        if (buscadorActa && !buscadorActa.contains(e.target)) cerrarResultadosActa();
        if (modalActa && e.target === modalActa) cerrarActaEntrega();
        if (modalInforme && e.target === modalInforme) cerrarInformeAntiguos();
        if (modalEliminar && e.target === modalEliminar) cerrarEliminarEquipo();
        if (modalHistorial && e.target === modalHistorial) cerrarHistorialEquipo();
        if (modalExportar && e.target === modalExportar) cerrarExportarExcel();
    });

    document.addEventListener('DOMContentLoaded', function() {
        filterTable();

        const paramsActa = new URLSearchParams(window.location.search);
        const abrirActaDirecto =
            paramsActa.get('abrir_acta') === '1' ||
            paramsActa.get('open_acta') === '1' ||
            paramsActa.get('acta_modal') === '1';

        if (abrirActaDirecto) {
            abrirActaEntrega();
        }

        if (buscarInicial) {
            const firstVisible = Array.from(document.querySelectorAll('#eqTable tbody tr')).find(row => row.style.display !== 'none');
            if (firstVisible) firstVisible.scrollIntoView({ block: 'center' });
        }
    });

    /* ----- Maestro de equipos: cargar un equipo del listado en el formulario ----- */
    const CODIGOS_PC_EQUIPO = <?= json_encode($codigosPcEquipoMaestro, JSON_UNESCAPED_UNICODE) ?>;
    const USUARIOS_EQUIPO = <?= json_encode($usuariosEquipoMaestro, JSON_UNESCAPED_UNICODE) ?>;

    /* Sin tildes ni mayúsculas, para comparar y para buscar. */
    function planoEq(v){
        return String(v || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
    }
    function normalizarNombreEq(v){
        return planoEq(v).replace(/\s+/g, ' ').trim();
    }
    function escaparEq(v){
        return String(v == null ? '' : v).replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
    }

    /* ----- Buscador de usuarios: no muestra la lista completa, va filtrando
       lo que se escribe (nombre, sucursal o área) y ofrece hasta 8 resultados. ----- */
    const MAX_RESULTADOS_USUARIO = 8;
    let resultadosUsuarioEq = [];
    let activoUsuarioEq = -1;

    function cajaUsuarioEq(){ return document.getElementById('eq_usuario_lista'); }

    function resaltarEq(texto, termino){
        const plano = planoEq(texto);
        const pos = termino === '' ? -1 : plano.indexOf(termino);
        if (pos < 0) return escaparEq(texto);
        return escaparEq(texto.slice(0, pos)) + '<mark>' + escaparEq(texto.slice(pos, pos + termino.length)) + '</mark>' + escaparEq(texto.slice(pos + termino.length));
    }

    function buscarUsuarioEquipo(input){
        vincularUsuarioEquipo(input);

        const caja = cajaUsuarioEq();
        if (!caja) return;
        const termino = normalizarNombreEq(input.value);
        if (termino === '') { cerrarUsuarioEquipo(); return; }

        /* Cada palabra escrita tiene que estar en el nombre, la sucursal o el área. */
        const palabras = termino.split(' ');
        resultadosUsuarioEq = USUARIOS_EQUIPO.filter(u => {
            const donde = normalizarNombreEq(u.nombre + ' ' + u.sucursal + ' ' + u.area);
            return palabras.every(p => donde.indexOf(p) !== -1);
        }).slice(0, MAX_RESULTADOS_USUARIO);

        if (!resultadosUsuarioEq.length) {
            caja.innerHTML = '<span class="busca-usuario-vacio">Ning&uacute;n usuario con ese nombre</span>';
        } else {
            caja.innerHTML = resultadosUsuarioEq.map((u, i) => {
                const detalle = [u.sucursal, u.area].filter(Boolean).join(' · ');
                return '<span class="busca-usuario-opcion" role="option" data-indice="' + i + '"'
                    + ' title="' + escaparEq(u.nombre + (detalle ? ' — ' + detalle : '')) + '"'
                    + ' onmousedown="event.preventDefault();elegirUsuarioEquipo(' + i + ')">'
                    + '<b>' + resaltarEq(u.nombre, palabras[0]) + '</b>'
                    + (detalle ? '<i>' + escaparEq(detalle) + '</i>' : '')
                    + '</span>';
            }).join('');
        }
        activoUsuarioEq = -1;
        caja.hidden = false;
        input.setAttribute('aria-expanded', 'true');
    }

    function marcarActivoUsuarioEq(){
        const caja = cajaUsuarioEq();
        if (!caja) return;
        caja.querySelectorAll('.busca-usuario-opcion').forEach((op, i) => {
            op.classList.toggle('activa', i === activoUsuarioEq);
            if (i === activoUsuarioEq) op.scrollIntoView({ block: 'nearest' });
        });
    }

    function cerrarUsuarioEquipo(){
        const caja = cajaUsuarioEq();
        if (caja) { caja.hidden = true; caja.innerHTML = ''; }
        resultadosUsuarioEq = [];
        activoUsuarioEq = -1;
        const input = document.getElementById('eq_usuario_asignado');
        if (input) input.setAttribute('aria-expanded', 'false');
    }

    function elegirUsuarioEquipo(indice){
        const usuario = resultadosUsuarioEq[indice];
        const input = document.getElementById('eq_usuario_asignado');
        if (!usuario || !input) return;
        input.value = usuario.nombre;
        cerrarUsuarioEquipo();
        vincularUsuarioEquipo(input);
        input.focus();
    }

    function teclaUsuarioEquipo(evento){
        const caja = cajaUsuarioEq();
        const abierta = caja && !caja.hidden && resultadosUsuarioEq.length;
        if (evento.key === 'Escape') { cerrarUsuarioEquipo(); return; }
        if (!abierta) return;
        if (evento.key === 'ArrowDown' || evento.key === 'ArrowUp') {
            evento.preventDefault();
            const total = resultadosUsuarioEq.length;
            const paso = evento.key === 'ArrowDown' ? 1 : -1;
            activoUsuarioEq = activoUsuarioEq < 0
                ? (paso === 1 ? 0 : total - 1)
                : (activoUsuarioEq + paso + total) % total;
            marcarActivoUsuarioEq();
            return;
        }
        if (evento.key === 'Enter' && activoUsuarioEq >= 0) {
            evento.preventDefault();
            elegirUsuarioEquipo(activoUsuarioEq);
        }
    }

    /* Si el nombre escrito calza con un usuario de la lista, el equipo queda
       enlazado a su ficha: hereda sucursal y área, y el usuario recibe la MAC. */
    function vincularUsuarioEquipo(input){
        const pista = document.getElementById('eq_pista_usuario');
        const rutOculto = document.getElementById('eq_asignar_rut');
        const desasignar = document.getElementById('eq_desasignar');
        const escrito = normalizarNombreEq(input.value);
        const usuario = escrito === '' ? null : USUARIOS_EQUIPO.find(u => normalizarNombreEq(u.nombre) === escrito);

        if (rutOculto) rutOculto.value = usuario ? usuario.rut : '';
        if (desasignar) desasignar.disabled = (escrito !== '');

        if (usuario) {
            ponerValorEquipo('eq_sucursal_usuario', usuario.sucursal);
            ponerValorEquipo('eq_area_usuario', usuario.area);
            if (pista) {
                pista.textContent = 'Se enlaza con la ficha de ' + usuario.nombre + (usuario.sucursal ? ' (' + usuario.sucursal + ')' : '');
                pista.className = 'pista-usuario enlazado';
            }
            return;
        }
        if (pista) {
            if (escrito === '') {
                pista.textContent = 'Sin usuario: el equipo queda libre.';
                pista.className = 'pista-usuario';
            } else {
                pista.textContent = 'No está en la lista de usuarios: se guarda solo como texto.';
                pista.className = 'pista-usuario suelto';
            }
        }
    }

    function codigoSucursalDeNombre(nombreEquipo){
        const m = String(nombreEquipo || '').match(/^\s*([A-Za-z0-9]{1,3})\s*-/);
        if (!m) return '';
        let codigo = m[1].toUpperCase();
        if (/^\d+$/.test(codigo)) codigo = String(parseInt(codigo, 10));
        return CODIGOS_PC_EQUIPO[codigo] || '';
    }

    /* Pone un valor en el formulario. En los desplegables, si lo que está
       guardado no figura entre las opciones se agrega como una opción más: así
       al guardar no se pierde lo que había (por ejemplo Windows W7 o un MAC). */
    function ponerValorEquipo(id, valor){
        const campo = document.getElementById(id);
        if (!campo) return;
        valor = (valor === null || valor === undefined) ? '' : String(valor);
        // Hay filas con el texto "NULL" guardado; eso es no tener dato.
        if (valor.trim().toUpperCase() === 'NULL') valor = '';
        if (campo.tagName !== 'SELECT') { campo.value = valor; return; }
        campo.querySelectorAll('option[data-guardada]').forEach(o => o.remove());
        /* Sin tildes ni mayúsculas: lo guardado como "Si" calza con la opción "Sí". */
        const opcion = Array.from(campo.options).find(o => normalizarNombreEq(o.value) === normalizarNombreEq(valor));
        if (opcion) { campo.value = opcion.value; return; }
        if (valor.trim() === '') { campo.value = ''; return; }
        const nueva = document.createElement('option');
        nueva.value = valor;
        nueva.textContent = valor;
        nueva.dataset.guardada = '1';
        campo.appendChild(nueva);
        campo.value = valor;
    }

    /* La fecha solo se carga si es una fecha de verdad. */
    function fechaEquipoValida(valor){
        const v = String(valor || '').slice(0, 10);
        return (/^\d{4}-\d{2}-\d{2}$/.test(v) && v !== '0000-00-00') ? v : '';
    }

    function editarEquipoMaestro(datos){
        if (!datos) return;
        ponerValorEquipo('eq_mac_original', datos.mac);
        ponerValorEquipo('eq_mac', datos.mac);
        ponerValorEquipo('eq_nombre_equipo', datos.nombre_equipo);
        ponerValorEquipo('eq_usuario_asignado', datos.usuario_asignado);
        ponerValorEquipo('eq_area_usuario', datos.area_usuario);
        ponerValorEquipo('eq_tipo_equipo', datos.tipo_equipo);
        ponerValorEquipo('eq_marca_modelo', datos.marca_modelo);
        ponerValorEquipo('eq_numero_serie', datos.numero_serie);
        ponerValorEquipo('eq_estado_equipo', datos.estado_equipo);
        ponerValorEquipo('eq_sucursal_usuario', datos.sucursal_usuario);
        /* Los mismos datos del registro de PC. */
        ponerValorEquipo('eq_procesador', datos.procesador);
        ponerValorEquipo('eq_memoria', datos.memoria);
        ponerValorEquipo('eq_tipo_disco', datos.tipo_disco);
        ponerValorEquipo('eq_wifi', datos.wifi);
        ponerValorEquipo('eq_windows', datos.windows);
        ponerValorEquipo('eq_nlicencia', datos.nlicencia);
        ponerValorEquipo('eq_fecha_compra', fechaEquipoValida(datos.fecha_compra));
        /* En la base el inactivo va como Y/N; los "Si"/"No" antiguos se equiparan. */
        const inactivoEq = String(datos.inactivo || '').trim().toLowerCase();
        ponerValorEquipo('eq_inactivo', ['y','si','sí','s','1','true','inactivo'].includes(inactivoEq) ? 'Y' : 'N');

        /* Si no tiene sucursal, se propone la que dice el código de su nombre. */
        const pista = document.getElementById('eq_pista_codigo');
        const selectSuc = document.getElementById('eq_sucursal_usuario');
        const sugerida = codigoSucursalDeNombre(datos.nombre_equipo);
        if (pista) {
            if (!String(datos.sucursal_usuario || '').trim() && sugerida) {
                pista.textContent = 'Por su código debería ser: ' + sugerida;
                pista.className = 'pista-codigo sugerencia';
                if (selectSuc && selectSuc.value === '') ponerValorEquipo('eq_sucursal_usuario', sugerida);
            } else if (sugerida) {
                pista.textContent = 'Código del nombre: ' + sugerida;
                pista.className = 'pista-codigo';
            } else {
                pista.textContent = '';
                pista.className = 'pista-codigo';
            }
        }

        const campoUsuario = document.getElementById('eq_usuario_asignado');
        if (campoUsuario) vincularUsuarioEquipo(campoUsuario);

        const form = document.getElementById('formEquipoMaestro');
        if (form) {
            form.classList.add('modo-edicion');
            /* El maestro está fijo al lado: se sube su propio scroll, sin mover
               la página. */
            form.scrollTo({ top: 0, behavior: 'smooth' });
        }

        marcarFilaEquipo(datos.mac);
        textoMaestroEquipo(datos);

        /* Se recuerda cuál está cargado para los botones de borrar e historial. */
        equipoEnMaestro = datos;
        habilitarBotonesMaestroEquipo(true);
    }

    /* El equipo que está cargado en el maestro. */
    let equipoEnMaestro = null;

    function habilitarBotonesMaestroEquipo(hay) {
        const borrar = document.getElementById('btnEliminarEquipoMaestro');
        if (borrar) borrar.style.display = hay ? 'inline-flex' : 'none';
        const historial = document.getElementById('btnHistorialEquipoMaestro');
        if (historial) historial.disabled = !hay;
    }

    /* Borrar el equipo cargado: abre la misma confirmación de siempre. */
    function eliminarEquipoDesdeMaestro() {
        if (!equipoEnMaestro) {
            alert('Primero aprieta la fila del equipo que quieres borrar.');
            return;
        }
        abrirEliminarEquipo(
            equipoEnMaestro.mac || '',
            equipoEnMaestro.nombre_equipo || 'Sin nombre equipo',
            equipoEnMaestro.usuario_asignado || 'Sin usuario'
        );
    }

    /* El historial del equipo cargado. Viaja en la fila del listado, que es
       donde se armó con los datos del servidor. */
    function historialEquipoDesdeMaestro() {
        if (!equipoEnMaestro) return;
        const clave = String(equipoEnMaestro.mac || '').trim().toLowerCase();
        const fila = clave !== '' ? document.querySelector('#eqTable tbody tr[data-mac="' + clave + '"]') : null;

        let historial = [];
        try {
            const raw = atob((fila && fila.dataset.historial) || 'W10=');
            const bytes = Uint8Array.from(raw, c => c.charCodeAt(0));
            historial = JSON.parse(new TextDecoder('utf-8').decode(bytes));
        } catch (e) {
            historial = [];
        }

        abrirHistorialEquipo(
            equipoEnMaestro.mac || '',
            equipoEnMaestro.nombre_equipo || 'Sin nombre equipo',
            historial
        );
    }

    /* Marca en el listado la fila que se está editando. */
    function marcarFilaEquipo(mac) {
        document.querySelectorAll('#eqTable tbody tr.fila-en-maestro')
            .forEach(tr => tr.classList.remove('fila-en-maestro'));
        const clave = String(mac || '').trim().toLowerCase();
        if (clave === '') return;
        const fila = document.querySelector('#eqTable tbody tr[data-mac="' + clave + '"]');
        if (fila) fila.classList.add('fila-en-maestro');
    }

    /* Deja dicho arriba del maestro qué equipo se está editando. */
    function textoMaestroEquipo(datos) {
        const sub = document.getElementById('eqMaestroSub');
        if (!sub) return;
        if (!datos) {
            sub.textContent = 'Aprieta una fila del listado para cargarla acá.';
            return;
        }
        const partes = [];
        if (datos.nombre_equipo) partes.push(datos.nombre_equipo);
        else if (datos.mac) partes.push(datos.mac);
        if (datos.usuario_asignado) partes.push(datos.usuario_asignado);
        if (datos.sucursal_usuario) partes.push(datos.sucursal_usuario);
        sub.textContent = 'Editando: ' + (partes.length ? partes.join(' · ') : 'equipo sin datos');
    }

    function limpiarEquipoMaestro(){
        const form = document.getElementById('formEquipoMaestro');
        if (!form) return;
        form.reset();
        ponerValorEquipo('eq_mac_original', '');
        ponerValorEquipo('eq_asignar_rut', '');
        const pista = document.getElementById('eq_pista_codigo');
        if (pista) pista.textContent = '';
        const pistaUsr = document.getElementById('eq_pista_usuario');
        if (pistaUsr) pistaUsr.textContent = '';
        const desasignar = document.getElementById('eq_desasignar');
        if (desasignar) desasignar.disabled = true;
        cerrarUsuarioEquipo();
        form.classList.remove('modo-edicion');
        marcarFilaEquipo('');
        textoMaestroEquipo(null);
        equipoEnMaestro = null;
        habilitarBotonesMaestroEquipo(false);
    }

    /* Botón "Nuevo" del encabezado: deja el maestro en blanco y pone el foco en
       la MAC, que es el dato obligatorio. */
    function nuevoEquipoMaestro() {
        limpiarEquipoMaestro();
        const sub = document.getElementById('eqMaestroSub');
        if (sub) sub.textContent = 'Equipo nuevo: llena los datos y guarda.';
        const mac = document.getElementById('eq_mac');
        if (mac) mac.focus();
    }

    /* =========================================================
       LA FICHA DEL EQUIPO
       El panel ancho que se abre encima del listado, igual que la ficha de las
       personas. Los datos vienen con la fila, así que abrir es instantáneo.
       El guardado usa el mismo POST de siempre y el servidor escribe SOLO los
       campos que vienen en el formulario, así que lo que no se muestra no se toca.
       ========================================================= */
    let equipoEnFicha = null;

    /* Vale como dato lo que no sea vacío ni un relleno tipo "NULL" o "N/A". */
    function valorEq(v) {
        const t = String(v ?? '').trim();
        if (t === '') return '';
        if (['NULL', 'N/A', 'NA', '-', '—', '0000-00-00', 'SININFO'].includes(t.toUpperCase())) return '';
        return t;
    }

    function grupoEq(titulo, html) {
        return '<div class="eq-grupo"><h3 class="eq-grupo-titulo">' + escaparEq(titulo) + '</h3>' +
               '<div class="eq-datos">' + html + '</div></div>';
    }

    /* Un dato de solo lectura, con su rótulo arriba. */
    function datoEq(rotulo, valor, opciones) {
        const o = opciones || {};
        const v = valorEq(valor);
        return '<div class="eq-dato' + (o.ancho ? ' ancho' : '') + '">' +
               '<span class="rotulo">' + escaparEq(rotulo) + '</span>' +
               '<span class="valor' + (o.mono ? ' mono' : '') + (v === '' ? ' vacio' : '') + '">' +
               (v === '' ? 'No registra' : escaparEq(v)) + '</span></div>';
    }

    /* Un campo editable. El "name" es el mismo de la tabla equipos y el id lleva
       "eqf_" para no chocar con el maestro escondido. */
    function campoEq(rotulo, nombre, valor, opciones) {
        const o = opciones || {};
        const v = String(valor ?? '').trim();
        const id = 'eqf_' + nombre;
        const valorMostrado = o.tipo === 'date'
            ? (v.substring(0, 10) === '0000-00-00' ? '' : v.substring(0, 10))
            : v;

        return '<div class="eq-dato' + (o.ancho ? ' ancho' : '') + '">' +
               '<label class="rotulo" for="' + id + '">' + escaparEq(rotulo) + '</label>' +
               '<input type="' + (o.tipo || 'text') + '" name="' + nombre + '" id="' + id + '"' +
               ' class="' + (o.mono ? 'mono-campo' : '') + '"' +
               ' value="' + escaparEq(valorMostrado) + '"' +
               ' placeholder="' + escaparEq(o.pista || '') + '"' +
               (o.soloLectura ? ' readonly' : '') + '>' +
               (o.ayuda ? '<small class="eq-pista">' + escaparEq(o.ayuda) + '</small>' : '') +
               '</div>';
    }

    /* Un desplegable con su lista fija. Si lo guardado no está en la lista se
       agrega, para no perder el valor que ya tenía el equipo. */
    function selectEq(rotulo, nombre, valor, lista, opciones) {
        const o = opciones || {};
        const v = valorEq(valor);
        const opts = lista.slice();

        /* "Si" y "Sí" son lo mismo: se compara sin tildes para no duplicar la
           opción ni perder lo que ya estaba guardado. */
        const calza = (a, b) => normalizarNombreEq(a).toLowerCase() === normalizarNombreEq(b).toLowerCase();
        const yaEsta = v !== '' && opts.some(x => calza(x.valor ?? x, v));
        if (v !== '' && !yaEsta) opts.push({ valor: v, texto: v + ' (lo que tiene guardado)' });

        return '<div class="eq-dato' + (o.ancho ? ' ancho' : '') + '">' +
               '<label class="rotulo" for="eqf_' + nombre + '">' + escaparEq(rotulo) + '</label>' +
               '<select name="' + nombre + '" id="eqf_' + nombre + '">' +
               (o.sinVacio ? '' : '<option value="">— Seleccionar —</option>') +
               opts.map(x => {
                   const val = x.valor ?? x;
                   const txt = x.texto ?? x;
                   /* Si calza con lo guardado se deja tal cual está en la base
                      ("Si" en vez de "Sí"): guardar sin tocar nada no debe cambiar
                      ni una letra. */
                   const esta = v !== '' && calza(val, v);
                   return '<option value="' + escaparEq(esta ? v : val) + '"' + (esta ? ' selected' : '') + '>' +
                          escaparEq(txt) + '</option>';
               }).join('') +
               '</select>' +
               (o.ayuda ? '<small class="eq-pista">' + escaparEq(o.ayuda) + '</small>' : '') +
               '</div>';
    }

    /* Dibuja las dos pestañas con los datos del equipo. */
    function pintarFichaEquipo(e) {
        const datos = e || {};
        document.getElementById('eqf_mac_original').value = datos.mac || '';

        /* --- Equipo: los mismos apartados de la ficha del usuario --- */
        let html = grupoEq('Identificación del equipo',
            selectEq('Tipo de equipo', 'tipo_equipo', datos.tipo_equipo, ['PC', 'Notebook', 'Macbook', 'All in One']) +
            campoEq('Nombre del equipo', 'nombre_equipo', datos.nombre_equipo, {pista: 'Ej: 13-HENRIQUEZ-NB'}) +
            campoEq('MAC principal', 'mac', datos.mac, {ancho: true, mono: true, pista: 'AA-BB-CC-DD-EE-FF'}) +
            campoEq('Marca / modelo', 'marca_modelo', datos.marca_modelo, {pista: 'Lenovo / Dell / HP'}) +
            campoEq('Número de serie', 'numero_serie', datos.numero_serie, {mono: true, pista: 'S/N'})
        );

        html += grupoEq('Hardware',
            campoEq('Procesador', 'procesador', datos.procesador, {pista: 'i5 / i7 / Ryzen'}) +
            campoEq('Memoria RAM', 'memoria', datos.memoria, {pista: '8 / 16 / 20GB'}) +
            selectEq('Tipo de disco', 'tipo_disco', datos.tipo_disco, ['SSD', 'HDD'])
        );

        html += grupoEq('Software y estado',
            selectEq('Sistema operativo', 'windows', datos.windows, ['W10', 'W11']) +
            campoEq('Key / licencia Windows', 'nlicencia', datos.nlicencia, {mono: true, pista: 'XXXXX-XXXXX-XXXXX-XXXXX-XXXXX'}) +
            selectEq('Tarjeta wifi', 'wifi', datos.wifi, ['Sí', 'No']) +
            selectEq('Estado del PC', 'estado_equipo', datos.estado_equipo,
                     ['PC nuevo', 'PC usado', 'Reasignado desde otro usuario', 'En revisión', 'Inactivo']) +
            campoEq('Fecha de compra', 'fecha_compra', datos.fecha_compra, {tipo: 'date'}) +
            selectEq('¿PC funcionando?', 'inactivo', esInactivoEq(datos.inactivo) ? 'Y' : 'N',
                     [{valor: 'N', texto: 'Sí'}, {valor: 'Y', texto: 'No'}],
                     {sinVacio: true, ayuda: 'Con "No" sale del listado de su sucursal.'})
        );

        /* Lo que no se toca desde acá —a quién está entregado y su impresora— no
           viaja en el formulario, así que el servidor no escribe esas columnas y
           esos datos quedan como estaban. El usuario y la impresora se manejan en
           la ficha de la persona. */

        document.getElementById('eqPanelEquipo').innerHTML = html;
    }

    function esInactivoEq(v) {
        return ['y', 'si', 'sí', 's', '1', 'true', 'inactivo'].includes(String(v || '').trim().toLowerCase());
    }

    function fechaTextoEq(v) {
        const t = valorEq(v);
        if (t === '') return '';
        const p = t.substring(0, 10).split('-');
        return p.length === 3 ? (p[2] + '-' + p[1] + '-' + p[0]) : t;
    }

    /* El filtrado es el mismo para los dos buscadores del panel. */
    function filtrarListaEq(idLista, idCampo, textoVacio, abrirTodo) {
        const lista = document.getElementById(idLista);
        const campo = document.getElementById(idCampo);
        if (!lista || !campo) return;

        const q = String(campo.value || '').trim().toLowerCase();
        if (q === '') { abrirTodo(); return; }

        let visibles = 0;
        lista.querySelectorAll('.eq-item').forEach(i => {
            const calza = (i.dataset.buscar || '').includes(q);
            i.style.display = calza ? 'grid' : 'none';
            if (calza) visibles++;
        });

        lista.classList.add('show');
        let vacio = lista.querySelector('.eq-empty.sin-coincidencias');
        if (visibles === 0 && !vacio) {
            vacio = document.createElement('div');
            vacio.className = 'eq-empty sin-coincidencias';
            vacio.textContent = textoVacio;
            lista.appendChild(vacio);
        } else if (visibles > 0 && vacio) {
            vacio.remove();
        }
    }

    /* La ficha tiene un solo apartado, así que esto solo sube el contenido al
       abrirla o al avisar de un campo que falta. */
    function abrirPestanaEquipo() {
        const cuerpo = document.querySelector('.panel-equipo-cuerpo');
        if (cuerpo) cuerpo.scrollTop = 0;
    }

    function abrirFichaEquipo(datos) {
        const panel = document.getElementById('panelEquipo');
        if (!panel) { editarEquipoMaestro(datos); return; }

        /* El maestro escondido se sigue cargando: de ahí salen el historial y el
           borrado, que ya estaban hechos. */
        editarEquipoMaestro(datos);
        equipoEnFicha = datos || {};

        document.getElementById('eqFichaNombre').textContent =
            valorEq(datos.nombre_equipo) || valorEq(datos.mac) || 'Equipo sin nombre';
        document.getElementById('eqFichaSub').textContent =
            [valorEq(datos.usuario_asignado) || 'Sin usuario', valorEq(datos.sucursal_usuario), valorEq(datos.mac)]
                .filter(Boolean).join(' · ');

        habilitarAccionesFichaEquipo(true);
        pintarFichaEquipo(datos);
        abrirPestanaEquipo();

        panel.classList.add('abierto');
        panel.setAttribute('aria-hidden', 'false');
    }

    /* Un equipo nuevo: la misma ficha en blanco. Sin MAC original, el servidor lo
       crea en vez de modificarlo. */
    function nuevaFichaEquipo() {
        const panel = document.getElementById('panelEquipo');
        if (!panel) { nuevoEquipoMaestro(); return; }

        limpiarEquipoMaestro();
        equipoEnFicha = null;
        document.getElementById('eqFichaNombre').textContent = 'Equipo nuevo';
        document.getElementById('eqFichaSub').textContent = 'Llena los datos y aprieta Guardar cambios';
        habilitarAccionesFichaEquipo(false);

        pintarFichaEquipo({});
        abrirPestanaEquipo('equipo');
        panel.classList.add('abierto');
        panel.setAttribute('aria-hidden', 'false');

        const mac = document.getElementById('eqf_mac');
        if (mac) mac.focus();
    }

    function habilitarAccionesFichaEquipo(hay) {
        ['eqFichaHistorial', 'eqFichaBorrar'].forEach(id => {
            const b = document.getElementById(id);
            if (b) b.disabled = !hay;
        });
    }

    function cerrarFichaEquipo() {
        const panel = document.getElementById('panelEquipo');
        if (!panel) return;
        panel.classList.remove('abierto');
        panel.setAttribute('aria-hidden', 'true');
        marcarFilaEquipo('');
    }

    function eliminarDesdeLaFichaEquipo() {
        if (!equipoEnFicha) {
            alert('Este equipo todavía no está guardado, así que no hay nada que borrar.');
            return;
        }
        eliminarEquipoDesdeMaestro();
    }

    function historialDesdeLaFichaEquipo() {
        if (!equipoEnFicha) return;
        historialEquipoDesdeMaestro();
    }

    /* Guardar desde la ficha: se avisa qué se va a guardar, como en el resto. */
    function confirmarGuardarFichaEquipo(event) {
        const mac = document.getElementById('eqf_mac');
        if (!mac || String(mac.value || '').trim() === '') {
            event.preventDefault();
            alert('Falta la MAC principal: es el dato con el que se identifica el equipo.');
            abrirPestanaEquipo('equipo');
            mac && mac.focus();
            return false;
        }

        const nombre = document.getElementById('eqf_nombre_equipo');
        const quien = equipoEnFicha ? valorEq(equipoEnFicha.usuario_asignado) : '';
        const resumen = (nombre && nombre.value ? nombre.value : mac.value) +
                        (quien ? ' · ' + quien : ' · sin usuario');
        if (!confirm('¿Guardar los cambios de este equipo?\n\n' + resumen)) {
            event.preventDefault();
            return false;
        }
        return true;
    }

    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') cerrarFichaEquipo();
    });

    /*
       Misma regla que en usuarios.php: el maestro se baja hasta quedar a la
       altura de la tabla, pero solo con lo que sobre. Si el formulario es largo
       y no alcanza, se queda arriba — vale más ver los campos que la simetría.
       Lo que hay encima de la tabla cambia de alto según el texto, así que se
       mide en vez de usar un número fijo.
    */
    function alinearMaestroEquipos() {
        const col = document.querySelector('.pagina-con-maestro .left-column');
        const caja = col ? col.querySelector('.list-box') : null;
        const form = document.getElementById('formEquipoMaestro');
        const tabla = document.querySelector('.right-column .table-scroll');
        if (!col || !caja || !form || !tabla) return;

        col.style.paddingTop = '0px';
        const dif = Math.round(tabla.getBoundingClientRect().top - col.getBoundingClientRect().top);
        if (dif <= 0) return;

        /* Alto que necesita el maestro completo: la caja más lo que al
           formulario no le alcanza a mostrar. */
        const necesita = caja.clientHeight + (form.scrollHeight - form.clientHeight);
        const sobra = Math.round(col.clientHeight - necesita);
        col.style.paddingTop = Math.max(0, Math.min(dif, sobra)) + 'px';
    }

    document.addEventListener('DOMContentLoaded', alinearMaestroEquipos);
    window.addEventListener('load', alinearMaestroEquipos);
    window.addEventListener('resize', alinearMaestroEquipos);

    /* Se llegó con ?editar=MAC desde la vista de sucursal: se abre ese equipo y
       el listado queda filtrado en su sucursal. */
    const EQUIPO_A_EDITAR = <?= json_encode($equipo_a_editar, JSON_UNESCAPED_UNICODE) ?>;
    const SUCURSAL_VUELTA_EQ = <?= json_encode($volver_sucursal_equipo, JSON_UNESCAPED_UNICODE) ?>;
    if (EQUIPO_A_EDITAR) {
        /* Se deja a la vista solo el equipo que se viene a editar. */
        const filtro = document.getElementById('eqSearch');
        const objetivo = String(EQUIPO_A_EDITAR.nombre_equipo || EQUIPO_A_EDITAR.mac || '').trim();
        if (filtro && objetivo) {
            filtro.value = objetivo;
            if (typeof filterTable === 'function') filterTable();
        }
        editarEquipoMaestro(EQUIPO_A_EDITAR);
    }

    <?php if ($embed_equipo): ?>
    /* Ventana incrustada sobre la vista de sucursal: no navega, avisa a la
       página de atrás para que se cierre sola. */
    function cerrarVentanaEquipo(){
        if (window.parent !== window) window.parent.postMessage({tipo: 'equipo-cerrar'}, '*');
    }
    <?php if ($equipo_guardado_embed): ?>
    if (window.parent !== window) {
        window.parent.postMessage({
            tipo: 'equipo-guardado',
            mac: <?= json_encode($editar_equipo_get, JSON_UNESCAPED_UNICODE) ?>
        }, '*');
    }
    <?php endif; ?>
    <?php endif; ?>

    const campoNombreEquipoMaestro = document.getElementById('eq_nombre_equipo');
    if (campoNombreEquipoMaestro) {
        campoNombreEquipoMaestro.addEventListener('input', function(){
            const pista = document.getElementById('eq_pista_codigo');
            const sugerida = codigoSucursalDeNombre(this.value);
            if (!pista) return;
            pista.textContent = sugerida ? ('Por su código: ' + sugerida) : '';
            pista.className = 'pista-codigo' + (sugerida ? ' sugerencia' : '');
        });
    }
</script>
</body>
</html>
