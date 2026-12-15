<?php
require 'conexion.php';
require 'auth.php';
require 'remoto_lib.php';   /* la clave del remoto es de la cuenta, no de la persona */
require 'anexos_estado.php';   /* la regla de ocupado/disponible de los anexos, una sola para todos */

$puedeEditarMapa = function_exists('esAdmin') ? esAdmin() : false;

function h($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

function dato($v, $fallback = 'N/A') {
    $v = trim((string)($v ?? ''));
    if ($v === '' || strtoupper($v) === 'NULL' || strtoupper($v) === 'N/A') return $fallback;
    return $v;
}

function datoMonitorMapa($v) {
    $v = trim((string)($v ?? ''));
    if ($v === '' || strtoupper($v) === 'NULL' || strtoupper($v) === 'N/A' || $v === '-') {
        return 'Sin monitor';
    }
    return $v;
}

function fechaMapa($fecha, $fallback = 'N/A') {
    $fecha = trim((string)($fecha ?? ''));
    if ($fecha === '' || $fecha === '0000-00-00' || strtoupper($fecha) === 'NULL') return $fallback;
    $ts = strtotime($fecha);
    return $ts ? date('d-m-Y', $ts) : $fecha;
}

function fechaInputMapa($fecha) {
    $fecha = trim((string)($fecha ?? ''));
    if ($fecha === '' || $fecha === '0000-00-00' || strtoupper($fecha) === 'NULL') return '';

    if (preg_match('/^(\d{2})-(\d{2})-(\d{4})$/', $fecha, $m)) {
        return $m[3] . '-' . $m[2] . '-' . $m[1];
    }

    if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $fecha, $m)) {
        return $m[3] . '-' . $m[2] . '-' . $m[1];
    }

    $ts = strtotime($fecha);
    return $ts ? date('Y-m-d', $ts) : '';
}

function normalizarNombreMapa($nombre) {
    $nombre = mb_strtolower(trim((string)$nombre), 'UTF-8');
    $nombre = str_replace(['á','é','í','ó','ú','ñ','ü'], ['a','e','i','o','u','n','u'], $nombre);
    $nombre = preg_replace('/[^a-z0-9 ]+/u', ' ', $nombre);
    return trim(preg_replace('/\s+/', ' ', $nombre));
}

function parseImpresoraAsignada($texto) {
    $texto = trim((string)$texto);
    $out = ['raw' => $texto, 'nombre' => '', 'hh' => '', 'ip' => '', 'serie' => ''];
    if ($texto === '') return $out;

    $partes = array_map('trim', explode('|', $texto));
    $out['nombre'] = $partes[0] ?? '';

    foreach ($partes as $p) {
        if (preg_match('/\bHH\s*[:#-]?\s*([0-9]+)/i', $p, $m)) $out['hh'] = trim($m[1]);
        if (preg_match('/\bIP\s*[:#-]?\s*([0-9]{1,3}(?:\.[0-9]{1,3}){3})/i', $p, $m)) $out['ip'] = trim($m[1]);
        if (preg_match('/\bS\/?N\s*[:#-]?\s*(.+)$/i', $p, $m)) $out['serie'] = trim($m[1]);
    }

    if ($out['ip'] === '' && preg_match('/([0-9]{1,3}(?:\.[0-9]{1,3}){3})/', $texto, $m)) {
        $out['ip'] = trim($m[1]);
    }

    return $out;
}


function armarImpresoraAsignadaMapa(array $imp) {
    $sucursal = trim((string)($imp['sucursal'] ?? ''));
    $ubicacion = trim((string)($imp['ubicacion_fisica'] ?? ''));
    $hh = trim((string)($imp['hh'] ?? ''));
    $ip = trim((string)($imp['ip'] ?? ''));
    $serie = trim((string)($imp['numero_serie'] ?? ''));

    $nombre = trim($sucursal . ($ubicacion !== '' ? ' - ' . $ubicacion : ''));
    if ($nombre === '') $nombre = 'Impresora';

    $partes = [$nombre];
    if ($hh !== '') $partes[] = 'HH ' . $hh;
    if ($ip !== '') $partes[] = 'IP ' . $ip;
    if ($serie !== '') $partes[] = 'S/N ' . $serie;

    return implode(' | ', $partes);
}

function etiquetaImpresoraSelectMapa(array $imp) {
    $sucursal = trim((string)($imp['sucursal'] ?? ''));
    $ubicacion = trim((string)($imp['ubicacion_fisica'] ?? ''));
    $hh = trim((string)($imp['hh'] ?? ''));
    $ip = trim((string)($imp['ip'] ?? ''));
    $tipo = trim((string)($imp['tipo_uso'] ?? ''));

    $label = trim($sucursal . ($ubicacion !== '' ? ' - ' . $ubicacion : ''));
    if ($label === '') $label = 'Impresora registrada';
    if ($hh !== '') $label .= ' | HH ' . $hh;
    if ($ip !== '') $label .= ' | IP ' . $ip;
    if ($tipo !== '') $label .= ' | ' . $tipo;

    return $label;
}

function columnaExiste(PDO $pdo, $tabla, $columna) {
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

function columnasUsuariosMapa(PDO $pdo) {
    static $cols = null;
    if ($cols !== null) return $cols;

    $cols = [];
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM `usuarios`");
        while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (!empty($r['Field'])) $cols[] = $r['Field'];
        }
    } catch (Throwable $e) {
        $cols = [];
    }

    /* Fallback según estructura real usada por usuarios.php. */
    if (!$cols) {
        $cols = [
            'rut','dv','nombre','area','cargo','sucursal','sexo','bloqueado','f_desvinculado','fecha_ingreso',
            'correo','pass_correo','celular','anexo','mac_celular','modelo_telefono_fijo','numero_fijo',
            'fecha_entrega_celular','modelo_celular','mac_asig','windows','procesador','memoria','nombre_equipo',
            'tipo_equipo','impresora_asig','monitor','tarjeta_wifi','usuario_remoto','servidor','compartido',
            'clave_remoto','usuario_sap','licencia_sap','clave_sap','cotizador','clave_cotizador','cotizador','clave_cotizador'
        ];
    }

    return $cols;
}

function actualizarUsuariosCamposPorNombreMapa(PDO $pdo, $nombre, array $campos) {
    $nombre = trim((string)$nombre);
    if ($nombre === '') {
        throw new Exception('No se recibió el nombre del usuario para actualizar.');
    }

    $cols = columnasUsuariosMapa($pdo);
    $sets = [];
    $params = [];

    foreach ($campos as $campo => $valor) {
        if (!in_array($campo, $cols, true)) {
            continue;
        }
        $sets[] = "`$campo` = ?";
        $params[] = trim((string)$valor);
    }

    if (!$sets) {
        throw new Exception('Los campos que intenta guardar no existen en la tabla usuarios.');
    }

    $stmtCount = $pdo->prepare("SELECT COUNT(*) FROM usuarios WHERE LOWER(TRIM(nombre)) = LOWER(TRIM(?))");
    $stmtCount->execute([$nombre]);
    $coincidencias = (int)$stmtCount->fetchColumn();

    if ($coincidencias <= 0) {
        throw new Exception('No se encontró usuario en tabla usuarios con el nombre: ' . $nombre);
    }

    $params[] = $nombre;
    $sql = "UPDATE usuarios SET " . implode(', ', $sets) . " WHERE LOWER(TRIM(nombre)) = LOWER(TRIM(?))";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    return $coincidencias;
}

function actualizarEquipoDesdeMapa(PDO $pdo, array $usuario, array $datos) {
    $mac = trim((string)($datos['mac_asig'] ?? ''));
    if ($mac === '') return;

    $macKey = strtoupper(preg_replace('/[^A-F0-9]/', '', $mac));
    if ($macKey === '') return;

    try {
        $stmt = $pdo->prepare("UPDATE equipos SET usuario_asignado=?, sucursal_usuario=?, area_usuario=?, fecha_asignacion=CURDATE(), origen_asignacion='Manual mapa.php' WHERE UPPER(REPLACE(REPLACE(REPLACE(mac, ':', ''), '-', ''), ' ', '')) = ?");
        $stmt->execute([
            trim((string)($usuario['nombre'] ?? '')),
            trim((string)($usuario['sucursal'] ?? '')),
            trim((string)($usuario['area'] ?? '')),
            $macKey
        ]);
    } catch (Throwable $e) {
        // No bloquea el guardado principal de usuarios.
    }
}


function normalizarMacMapa($mac) {
    $mac = strtoupper(trim((string)$mac));
    $limpia = preg_replace('/[^A-F0-9]/', '', $mac);
    if (strlen($limpia) === 12) {
        return implode('-', str_split($limpia, 2));
    }
    return $mac;
}

function macKeyMapa($mac) {
    return strtoupper(preg_replace('/[^A-F0-9]/', '', (string)$mac));
}

function normalizarAnexoMapa($anexo) {
    $anexo = trim((string)($anexo ?? ''));
    // En anexos puede venir desde Excel como texto, con espacios, tab, saltos o formato raro.
    // Dejamos solo el valor limpio para comparar contra usuarios.anexo y anexos_maestro.anexo.
    $anexo = str_replace(["\r", "\n", "\t", "\xc2\xa0"], '', $anexo);
    return trim($anexo);
}

function estadoExcelAnexoLimpioMapa($estado) {
    $estado = strtoupper(trim((string)($estado ?? '')));
    $estado = str_replace(["\r", "\n", "\t", "\xc2\xa0"], '', $estado);
    return trim($estado);
}

function anexoDisponibleParaUsuarioMapa(PDO $pdo, $anexo, $nombreActual) {
    $anexo = normalizarAnexoMapa($anexo);
    $nombreActual = trim((string)$nombreActual);
    if ($anexo === '') return true;

    /*
       Validación para anexos telefónicos.
       Se compara principalmente por número de anexo, porque viene desde Excel y
       algunas veces MySQL puede fallar por collation/espacios invisibles aunque
       visualmente el anexo aparezca como LIBRE.

       Regla:
       - Debe existir en anexos_maestro.
       - Debe existir en el maestro.
       - No debe estar asignado en usuarios.anexo a otra persona.
       - Si el mismo usuario ya lo tenía, se permite guardar.
    */
    $anexoNum = preg_replace('/\D+/', '', $anexo);
    if ($anexoNum === '') return false;

    try {
        /*
           El anexo tiene que existir en el maestro y no estar ocupado. Ocupado es
           lo mismo que dice la ficha del usuario en usuarios.php: lo tiene alguien
           del sistema, o en el Excel aparece con dueño (nombre_excel) o marcado
           como OCUPADO. Así las dos pantallas dicen lo mismo.
        */
        asegurarColumnasAnexos($pdo);
        $stmt = $pdo->prepare("
            SELECT TRIM(COALESCE(nombre_excel,'')) AS nombre_excel,
                   UPPER(TRIM(COALESCE(estado_excel,''))) AS estado_excel,
                   COALESCE(compartido, 0) AS compartido
            FROM anexos_maestro
            WHERE CAST(TRIM(COALESCE(anexo,'')) AS UNSIGNED) = CAST(? AS UNSIGNED)
            LIMIT 1
        ");
        $stmt->execute([$anexoNum]);
        $filaMaestro = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$filaMaestro) return false;

        /* Un compartido (recepción, puesto) lo usan varios: se le puede dar a
           una persona más aunque ya lo tengan otros. */
        if ((int)$filaMaestro['compartido'] === 1) return true;

        if (trim((string)$filaMaestro['nombre_excel']) !== '' || $filaMaestro['estado_excel'] === 'OCUPADO') {
            return false;
        }
    } catch (Throwable $e) {
        return false;
    }

    try {
        $stmt = $pdo->prepare("
            SELECT nombre
            FROM usuarios
            WHERE CAST(TRIM(COALESCE(anexo,'')) AS UNSIGNED) = CAST(? AS UNSIGNED)
              AND TRIM(COALESCE(anexo,'')) <> ''
            LIMIT 5
        ");
        $stmt->execute([$anexoNum]);
        $ocupantes = $stmt->fetchAll(PDO::FETCH_COLUMN);

        foreach ($ocupantes as $ocupante) {
            $ocupante = trim((string)$ocupante);
            if ($ocupante === '') continue;
            if (mb_strtolower($ocupante, 'UTF-8') !== mb_strtolower($nombreActual, 'UTF-8')) {
                return false;
            }
        }
    } catch (Throwable $e) {
        return false;
    }

    return true;
}

function anexosMaestroOpcionesMapa(PDO $pdo, $nombreActual = '') {
    $nombreActual = trim((string)$nombreActual);
    asegurarColumnasAnexos($pdo);   /* la columna compartido, antes de leerla */
    try {
        $stmt = $pdo->prepare("
            SELECT
                a.id,
                a.anexo,
                a.estado_excel,
                a.nombre_excel,
                a.sucursal,
                a.mac,
                u.nombre AS asignado_en_usuarios,
                COALESCE(a.compartido, 0) AS compartido,
                /* Mismo criterio que la ficha de usuarios.php: ocupado si lo tiene
                   alguien del sistema, o si el Excel trae dueño o lo marca OCUPADO.
                   Un compartido se puede elegir igual. */
                CASE
                    WHEN COALESCE(a.compartido, 0) = 1 THEN 'COMPARTIDO'
                    WHEN u.nombre IS NOT NULL AND TRIM(u.nombre) <> '' THEN 'OCUPADO_SISTEMA'
                    WHEN TRIM(COALESCE(a.nombre_excel, '')) <> '' THEN 'OCUPADO_EXCEL'
                    WHEN UPPER(TRIM(COALESCE(a.estado_excel, ''))) = 'OCUPADO' THEN 'OCUPADO_EXCEL'
                    ELSE 'LIBRE'
                END AS estado_real,
                CASE
                    WHEN u.nombre IS NOT NULL AND TRIM(u.nombre) <> '' AND LOWER(TRIM(u.nombre)) = LOWER(TRIM(?)) THEN 1
                    ELSE 0
                END AS es_usuario_actual
            FROM anexos_maestro a
            LEFT JOIN usuarios u
                ON TRIM(u.anexo) COLLATE utf8mb4_general_ci = TRIM(a.anexo) COLLATE utf8mb4_general_ci
            ORDER BY CAST(a.anexo AS UNSIGNED) ASC, a.anexo ASC,
                     (LOWER(TRIM(COALESCE(u.nombre, ''))) = LOWER(TRIM(?))) DESC
        ");
        $stmt->execute([$nombreActual, $nombreActual]);
        /* Un compartido lo tienen varios y el JOIN lo trae una vez por cada uno:
           queda una sola fila por anexo, con todos los nombres juntos. Si uno
           de ellos es la persona del mapa, esa fila manda (es "el suyo"). */
        $porAnexo = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $fila) {
            $clave = trim((string)$fila['anexo']);
            if (!isset($porAnexo[$clave])) { $porAnexo[$clave] = $fila; continue; }
            $otro = trim((string)$fila['asignado_en_usuarios']);
            if ($otro !== '') $porAnexo[$clave]['asignado_en_usuarios'] = trim($porAnexo[$clave]['asignado_en_usuarios'] . ', ' . $otro, ', ');
        }
        return array_values($porAnexo);
    } catch (Throwable $e) {
        return [];
    }
}

function columnasTablaMapa(PDO $pdo, $tabla) {
    static $cache = [];
    if (isset($cache[$tabla])) return $cache[$tabla];

    $cols = [];
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM `$tabla`");
        while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (!empty($r['Field'])) $cols[] = $r['Field'];
        }
    } catch (Throwable $e) {
        $cols = [];
    }

    $cache[$tabla] = $cols;
    return $cols;
}

function obtenerEquipoPorMacMapa(PDO $pdo, $mac) {
    $key = macKeyMapa($mac);
    if ($key === '') return null;

    try {
        $stmt = $pdo->prepare("SELECT * FROM equipos WHERE UPPER(REPLACE(REPLACE(REPLACE(mac, ':', ''), '-', ''), ' ', '')) = ? LIMIT 1");
        $stmt->execute([$key]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

function liberarPcAnteriorUsuariosMapa(PDO $pdo, $mac, $nombreActual) {
    $key = macKeyMapa($mac);
    $nombreActual = trim((string)$nombreActual);
    if ($key === '') return;

    try {
        $stmt = $pdo->prepare("
            UPDATE usuarios
            SET mac_asig='', nombre_equipo='', windows='', procesador='', memoria='', tipo_equipo='', monitor=''
            WHERE UPPER(REPLACE(REPLACE(REPLACE(mac_asig, ':', ''), '-', ''), ' ', '')) = ?
              AND LOWER(TRIM(nombre)) <> LOWER(TRIM(?))
        ");
        $stmt->execute([$key, $nombreActual]);
    } catch (Throwable $e) {
        // No bloquea el guardado del usuario actual.
    }
}


function liberarEquipoAsignadoEnEquiposMapa(PDO $pdo, $mac, $nombreEquipo, $nombreUsuario) {
    $mac = trim((string)$mac);
    $nombreEquipo = trim((string)$nombreEquipo);
    $nombreUsuario = trim((string)$nombreUsuario);
    $key = macKeyMapa($mac);

    $cols = columnasTablaMapa($pdo, 'equipos');
    if (!$cols) return false;

    $sets = [];
    $params = [];
    $valoresLiberar = [
        'usuario_asignado' => '',
        'sucursal_usuario' => '',
        'area_usuario' => '',
        'origen_asignacion' => 'Liberado desde mapa.php'
    ];

    foreach ($valoresLiberar as $campo => $valor) {
        if (in_array($campo, $cols, true)) {
            $sets[] = "`$campo` = ?";
            $params[] = $valor;
        }
    }

    if (!$sets) return false;

    if ($key !== '') {
        $sql = "UPDATE equipos SET " . implode(', ', $sets) . " WHERE UPPER(REPLACE(REPLACE(REPLACE(mac, ':', ''), '-', ''), ' ', '')) = ?";
        $params[] = $key;
    } elseif ($nombreEquipo !== '') {
        if ($nombreUsuario !== '') {
            $sql = "UPDATE equipos SET " . implode(', ', $sets) . " WHERE LOWER(TRIM(nombre_equipo)) = LOWER(TRIM(?)) AND LOWER(TRIM(usuario_asignado)) = LOWER(TRIM(?))";
            $params[] = $nombreEquipo;
            $params[] = $nombreUsuario;
        } else {
            $sql = "UPDATE equipos SET " . implode(', ', $sets) . " WHERE LOWER(TRIM(nombre_equipo)) = LOWER(TRIM(?))";
            $params[] = $nombreEquipo;
        }
    } else {
        return false;
    }

    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

function liberarPcAnteriorDelUsuarioSiCambiaMapa(PDO $pdo, $macActual, $nombreEquipoActual, $macNueva, $nombreEquipoNuevo, $nombreUsuario) {
    $macActualKey = macKeyMapa($macActual);
    $macNuevaKey = macKeyMapa($macNueva);
    $nombreEquipoActual = trim((string)$nombreEquipoActual);
    $nombreEquipoNuevo = trim((string)$nombreEquipoNuevo);

    if ($macActualKey !== '' && $macActualKey !== $macNuevaKey) {
        liberarEquipoAsignadoEnEquiposMapa($pdo, $macActual, $nombreEquipoActual, $nombreUsuario);
        return;
    }

    if ($macActualKey === '' && $nombreEquipoActual !== '' && strcasecmp($nombreEquipoActual, $nombreEquipoNuevo) !== 0) {
        liberarEquipoAsignadoEnEquiposMapa($pdo, '', $nombreEquipoActual, $nombreUsuario);
    }
}

function upsertEquipoMapa(PDO $pdo, array $usuario, array $datosPc) {
    $mac = normalizarMacMapa($datosPc['mac_asig'] ?? '');
    $key = macKeyMapa($mac);
    if ($key === '') return;

    $cols = columnasTablaMapa($pdo, 'equipos');
    if (!$cols) return;

    $data = [
        'mac' => $mac,
        'nombre_equipo' => trim((string)($datosPc['nombre_equipo'] ?? '')),
        'tipo_equipo' => trim((string)($datosPc['tipo_equipo'] ?? '')),
        'marca_modelo' => trim((string)($datosPc['marca_modelo'] ?? '')),
        'numero_serie' => trim((string)($datosPc['numero_serie'] ?? '')),
        'procesador' => trim((string)($datosPc['procesador'] ?? '')),
        'memoria' => trim((string)($datosPc['memoria'] ?? '')),
        'tipo_disco' => trim((string)($datosPc['tipo_disco'] ?? '')),
        'tarjeta_wifi' => trim((string)($datosPc['tarjeta_wifi'] ?? '')),
        'windows' => trim((string)($datosPc['windows'] ?? '')),
        'estado' => trim((string)($datosPc['estado_equipo'] ?? 'Activo')),
        'usuario_asignado' => trim((string)($usuario['nombre'] ?? '')),
        'sucursal_usuario' => trim((string)($usuario['sucursal'] ?? '')),
        'area_usuario' => trim((string)($usuario['area'] ?? '')),
        'fecha_asignacion' => date('Y-m-d'),
        'origen_asignacion' => 'Manual mapa.php',
        'fecha_compra' => trim((string)($datosPc['fecha_compra'] ?? '')),
        'nlicencia' => trim((string)($datosPc['nlicencia'] ?? ''))
    ];

    $existe = obtenerEquipoPorMacMapa($pdo, $mac);

    try {
        if ($existe) {
            $sets = [];
            $params = [];
            foreach ($data as $campo => $valor) {
                if ($campo === 'mac') continue;
                if (!in_array($campo, $cols, true)) continue;
                $sets[] = "`$campo` = ?";
                $params[] = $valor;
            }
            if ($sets) {
                $params[] = $key;
                $stmt = $pdo->prepare("UPDATE equipos SET " . implode(', ', $sets) . " WHERE UPPER(REPLACE(REPLACE(REPLACE(mac, ':', ''), '-', ''), ' ', '')) = ?");
                $stmt->execute($params);
            }
        } else {
            $insertCols = [];
            $marks = [];
            $params = [];
            foreach ($data as $campo => $valor) {
                if (!in_array($campo, $cols, true)) continue;
                $insertCols[] = "`$campo`";
                $marks[] = '?';
                $params[] = $valor;
            }
            if ($insertCols) {
                $stmt = $pdo->prepare("INSERT INTO equipos (" . implode(', ', $insertCols) . ") VALUES (" . implode(', ', $marks) . ")");
                $stmt->execute($params);
            }
        }
    } catch (Throwable $e) {
        // No bloquea el guardado principal del usuario.
    }
}

function datosPcDesdeEquipoMapa(array $eq) {
    return [
        'tipo_equipo' => $eq['tipo_equipo'] ?? '',
        'nombre_equipo' => $eq['nombre_equipo'] ?? '',
        'mac_asig' => normalizarMacMapa($eq['mac'] ?? ''),
        'marca_modelo' => $eq['marca_modelo'] ?? '',
        'numero_serie' => $eq['numero_serie'] ?? '',
        'windows' => $eq['windows'] ?? '',
        'procesador' => $eq['procesador'] ?? '',
        'memoria' => $eq['memoria'] ?? '',
        'tipo_disco' => $eq['tipo_disco'] ?? '',
        'tarjeta_wifi' => $eq['tarjeta_wifi'] ?? '',
        'estado_equipo' => $eq['estado_equipo'] ?? ($eq['estado'] ?? 'Activo'),
        'fecha_compra' => $eq['fecha_compra'] ?? '',
        'nlicencia' => $eq['nlicencia'] ?? '',
        'monitor' => $eq['monitor'] ?? ''
    ];
}

function remotoDatosVaciosMapa(array $datos) {
    foreach (['usuario_remoto','servidor','ip_remoto','clave_remoto'] as $campo) {
        if (trim((string)($datos[$campo] ?? '')) !== '') return false;
    }
    return true;
}

function liberarRemotoMapa(PDO $pdo, array $usuario, array $datos = []) {
    $nombre = trim((string)($usuario['nombre'] ?? ''));
    if ($nombre === '') return;

    try {
        /*
            Al desasignar desde mapa.php se quita SOLO la relación con este usuario.
            No se borra la credencial RDP del maestro y tampoco se toca SAP/Cotizador.
            Así el remoto queda disponible para reutilizarlo después.
        */
        $stmt = $pdo->prepare("
            UPDATE remotos
            SET
                asignado_1 = '',
                asignado_2 = ''
            WHERE LOWER(TRIM(asignado_1)) = LOWER(TRIM(?))
        ");
        $stmt->execute([$nombre]);
    } catch (Throwable $e) {
        // No bloquea el guardado principal de usuarios.
    }
}

function sincronizarRemotoMapa(PDO $pdo, array $usuario, array $datos) {
    $nombre = trim((string)($usuario['nombre'] ?? ''));
    if ($nombre === '') return;

    $usuario_remoto = trim((string)($datos['usuario_remoto'] ?? ''));
    $servidor = trim((string)($datos['servidor'] ?? ''));
    $ip_remoto = trim((string)($datos['ip_remoto'] ?? ''));
    $clave_remoto = trim((string)($datos['clave_remoto'] ?? ''));
    $usuario_sap = trim((string)($datos['usuario_sap'] ?? ''));
    $licencia_sap = trim((string)($datos['licencia_sap'] ?? ''));
    $clave_sap = trim((string)($datos['clave_sap'] ?? ''));
    $sucursal = trim((string)($usuario['sucursal'] ?? ''));

    if ($usuario_remoto === '' && $servidor === '' && $ip_remoto === '' && $clave_remoto === '' && $usuario_sap === '' && $licencia_sap === '' && $clave_sap === '') return;

    try {
        $stmt = $pdo->prepare("SELECT id FROM remotos WHERE LOWER(TRIM(asignado_1)) = LOWER(TRIM(?)) ORDER BY id ASC LIMIT 1");
        $stmt->execute([$nombre]);
        $id = $stmt->fetchColumn();

        if ($id) {
            $stmtUp = $pdo->prepare("UPDATE remotos SET usuario=?, servidor=?, tipo_conexion=?, usuario_sap=?, clave_remoto=?, clave_sap=?, asignado_1=?, asignado_2=?, asignado_3=? WHERE id=?");
            $stmtUp->execute([$usuario_remoto, $servidor, $licencia_sap, $usuario_sap, $clave_remoto, $clave_sap, $nombre, $sucursal, $ip_remoto, $id]);
        } else {
            $stmtIns = $pdo->prepare("INSERT INTO remotos (usuario, servidor, tipo_conexion, usuario_sap, clave_remoto, clave_sap, asignado_1, asignado_2, asignado_3) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmtIns->execute([$usuario_remoto, $servidor, $licencia_sap, $usuario_sap, $clave_remoto, $clave_sap, $nombre, $sucursal, $ip_remoto]);
        }
    } catch (Throwable $e) {
        // No corta el mapa si tabla remotos no permite actualizar por algún dato puntual.
    }
}

function obtenerRemotoPorIdMapa(PDO $pdo, $id) {
    $id = trim((string)$id);
    if ($id === '') return null;
    try {
        $stmt = $pdo->prepare("SELECT * FROM remotos WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

function valorPrimeroMapa($nuevo, $actual = '') {
    $nuevo = trim((string)($nuevo ?? ''));
    return $nuevo !== '' ? $nuevo : trim((string)($actual ?? ''));
}

function actualizarRemotoSeleccionadoMapa(PDO $pdo, $id, array $usuario, array $datos) {
    /*
        IMPORTANTE:
        Al seleccionar una credencial que ya está asignada a otra persona, NO se modifica
        ni se desasigna ese registro original. Se copian los datos al usuario actual y se
        crea/actualiza una fila propia para este usuario en remotos.
    */
    $id = trim((string)$id);
    $nombre = trim((string)($usuario['nombre'] ?? ''));
    if ($id === '' || $nombre === '') return false;

    $sucursal = trim((string)($usuario['sucursal'] ?? ''));
    $usuarioRemoto = trim((string)($datos['usuario_remoto'] ?? ''));
    $servidor = trim((string)($datos['servidor'] ?? ''));
    $clave = trim((string)($datos['clave_remoto'] ?? ''));
    $ip = trim((string)($datos['ip_remoto'] ?? ''));

    try {
        $stmtExiste = $pdo->prepare("SELECT id FROM remotos WHERE LOWER(TRIM(asignado_1)) = LOWER(TRIM(?)) ORDER BY id ASC LIMIT 1");
        $stmtExiste->execute([$nombre]);
        $idUsuario = $stmtExiste->fetchColumn();

        if ($idUsuario) {
            $stmt = $pdo->prepare("
                UPDATE remotos
                SET usuario = ?,
                    servidor = ?,
                    clave_remoto = ?,
                    asignado_1 = ?,
                    asignado_2 = ?,
                    asignado_3 = ?
                WHERE id = ?
            ");
            $stmt->execute([$usuarioRemoto, $servidor, $clave, $nombre, $sucursal, $ip, $idUsuario]);
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO remotos (usuario, servidor, tipo_conexion, usuario_sap, clave_remoto, clave_sap, asignado_1, asignado_2, asignado_3)
                VALUES (?, ?, '', '', ?, '', ?, ?, ?)
            ");
            $stmt->execute([$usuarioRemoto, $servidor, $clave, $nombre, $sucursal, $ip]);
        }
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

function actualizarSapSeleccionadoMapa(PDO $pdo, $id, array $usuario, array $datos) {
    $id = trim((string)$id);
    $nombre = trim((string)($usuario['nombre'] ?? ''));
    if ($id === '' || $nombre === '') return false;

    $sucursal = trim((string)($usuario['sucursal'] ?? ''));
    try {
        $stmt = $pdo->prepare("
            UPDATE remotos
            SET usuario_sap = ?,
                clave_sap = ?,
                tipo_conexion = ?,
                asignado_1 = CASE WHEN TRIM(COALESCE(asignado_1,'')) = '' THEN ? ELSE asignado_1 END,
                asignado_2 = CASE WHEN TRIM(COALESCE(asignado_2,'')) = '' THEN ? ELSE asignado_2 END
            WHERE id = ?
        ");
        $stmt->execute([
            trim((string)($datos['usuario_sap'] ?? '')),
            trim((string)($datos['clave_sap'] ?? '')),
            trim((string)($datos['licencia_sap'] ?? '')),
            $nombre,
            $sucursal,
            $id
        ]);
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

function asignarCotizadorTablaMapa(PDO $pdo, $tabla, $id, array $usuario, array $datos) {
    $tabla = trim((string)$tabla);
    $id = trim((string)$id);
    if ($tabla === '' || $id === '') return false;

    $cols = columnasTablaMapa($pdo, $tabla);
    if (!$cols) return false;

    $sets = [];
    $params = [];
    $posibles = [
        'cotizador' => trim((string)($datos['cotizador'] ?? '')),
        'clave_cotizador' => trim((string)($datos['clave_cotizador'] ?? '')),
        'asignado_a' => trim((string)($usuario['nombre'] ?? '')),
        'nombre_usuario' => trim((string)($usuario['nombre'] ?? '')),
        'sucursal' => trim((string)($usuario['sucursal'] ?? '')),
        'estado' => 'Asignado'
    ];

    foreach ($posibles as $campo => $valor) {
        if (in_array($campo, $cols, true)) {
            $sets[] = "`$campo` = ?";
            $params[] = $valor;
        }
    }

    if (!$sets) return false;
    $params[] = $id;

    try {
        $stmt = $pdo->prepare("UPDATE `$tabla` SET " . implode(', ', $sets) . " WHERE id = ?");
        $stmt->execute($params);
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

function asegurarTablaCotizadorCredencialesMapa(PDO $pdo) {
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS cotizador_credenciales (
                id INT AUTO_INCREMENT PRIMARY KEY,
                cotizador VARCHAR(180) NOT NULL,
                clave_cotizador VARCHAR(255) DEFAULT NULL,
                asignado_a VARCHAR(180) DEFAULT NULL,
                nombre_usuario VARCHAR(180) DEFAULT NULL,
                sucursal VARCHAR(150) DEFAULT NULL,
                estado VARCHAR(40) DEFAULT 'Libre',
                observacion TEXT DEFAULT NULL,
                creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                actualizado_en DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_cotizador (cotizador),
                INDEX idx_asignado_a (asignado_a),
                INDEX idx_estado (estado)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    } catch (Throwable $e) {
        throw new Exception('No se pudo crear/verificar la tabla cotizador_credenciales: ' . $e->getMessage());
    }
}

function limpiarCsvMapa($valor) {
    $valor = (string)($valor ?? '');
    $valor = preg_replace('/^\xEF\xBB\xBF/', '', $valor);
    $valor = str_replace(["\xEF\xBB\xBF", "\xE2\x80\x8E", "\xE2\x80\x8F", "\u{FEFF}"], '', $valor);
    return trim($valor, " \t\n\r\0\x0B\"");
}

function normalizarHeaderCsvMapa($valor) {
    $valor = mb_strtolower(limpiarCsvMapa($valor), 'UTF-8');
    $valor = str_replace(['á','é','í','ó','ú','ü','ñ'], ['a','e','i','o','u','u','n'], $valor);
    $valor = preg_replace('/[^a-z0-9]+/', '_', $valor);
    return trim($valor, '_');
}

function delimitadorCsvMapa($ruta) {
    $linea = '';
    $fh = fopen($ruta, 'r');
    if ($fh) {
        $linea = fgets($fh) ?: '';
        fclose($fh);
    }
    $candidatos = [";", ",", "\t", "|"];
    $mejor = ";";
    $max = -1;
    foreach ($candidatos as $d) {
        $count = substr_count($linea, $d);
        if ($count > $max) {
            $max = $count;
            $mejor = $d;
        }
    }
    return $mejor;
}

function valorCsvPorAliasMapa(array $fila, array $alias) {
    foreach ($alias as $a) {
        if (array_key_exists($a, $fila) && limpiarCsvMapa($fila[$a]) !== '') {
            return limpiarCsvMapa($fila[$a]);
        }
    }
    return '';
}

function importarCotizadoresCsvMapa(PDO $pdo, $archivoTmp) {
    if (!is_uploaded_file($archivoTmp) && !file_exists($archivoTmp)) {
        throw new Exception('No se recibió un archivo CSV válido.');
    }

    asegurarTablaCotizadorCredencialesMapa($pdo);

    $delim = delimitadorCsvMapa($archivoTmp);
    $fh = fopen($archivoTmp, 'r');
    if (!$fh) {
        throw new Exception('No se pudo leer el archivo CSV.');
    }

    $headersRaw = fgetcsv($fh, 0, $delim);
    if (!$headersRaw) {
        fclose($fh);
        throw new Exception('El CSV está vacío.');
    }

    $headers = array_map('normalizarHeaderCsvMapa', $headersRaw);
    $headersConocidos = ['cotizador','usuario_cotizador','usuario','user','nombre','clave_cotizador','clave','password','contrasena','pass','asignado_a','asignado','nombre_usuario','sucursal','estado','observacion','obs'];
    $tieneHeader = false;
    foreach ($headers as $h) {
        if (in_array($h, $headersConocidos, true)) {
            $tieneHeader = true;
            break;
        }
    }

    $insertados = 0;
    $actualizados = 0;
    $omitidos = 0;

    $procesar = function(array $cols) use ($pdo, &$insertados, &$actualizados, &$omitidos) {
        $fila = [];
        foreach ($cols as $k => $v) {
            $fila[$k] = limpiarCsvMapa($v);
        }

        $cotizador = valorCsvPorAliasMapa($fila, ['cotizador','usuario_cotizador','usuario','user','nombre',0]);
        $clave = valorCsvPorAliasMapa($fila, ['clave_cotizador','clave','password','contrasena','pass',1]);
        $asignado = valorCsvPorAliasMapa($fila, ['asignado_a','asignado','nombre_usuario',2]);
        $sucursal = valorCsvPorAliasMapa($fila, ['sucursal',3]);
        $estado = valorCsvPorAliasMapa($fila, ['estado',4]);
        $observacion = valorCsvPorAliasMapa($fila, ['observacion','obs',5]);

        if ($cotizador === '') {
            $omitidos++;
            return;
        }
        if ($estado === '') $estado = $asignado !== '' ? 'Asignado' : 'Libre';

        $stmtExiste = $pdo->prepare("SELECT id FROM cotizador_credenciales WHERE LOWER(TRIM(cotizador)) = LOWER(TRIM(?)) ORDER BY id ASC LIMIT 1");
        $stmtExiste->execute([$cotizador]);
        $id = $stmtExiste->fetchColumn();

        if ($id) {
            $stmt = $pdo->prepare("UPDATE cotizador_credenciales SET clave_cotizador=?, asignado_a=?, nombre_usuario=?, sucursal=?, estado=?, observacion=? WHERE id=?");
            $stmt->execute([$clave, $asignado, $asignado, $sucursal, $estado, $observacion, $id]);
            $actualizados++;
        } else {
            $stmt = $pdo->prepare("INSERT INTO cotizador_credenciales (cotizador, clave_cotizador, asignado_a, nombre_usuario, sucursal, estado, observacion) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([$cotizador, $clave, $asignado, $asignado, $sucursal, $estado, $observacion]);
            $insertados++;
        }
    };

    if ($tieneHeader) {
        while (($cols = fgetcsv($fh, 0, $delim)) !== false) {
            if (!$cols || (count($cols) === 1 && limpiarCsvMapa($cols[0] ?? '') === '')) continue;
            $fila = [];
            foreach ($headers as $i => $h) {
                if ($h === '') $h = $i;
                $fila[$h] = $cols[$i] ?? '';
            }
            $procesar($fila);
        }
    } else {
        $procesar($headersRaw);
        while (($cols = fgetcsv($fh, 0, $delim)) !== false) {
            if (!$cols || (count($cols) === 1 && limpiarCsvMapa($cols[0] ?? '') === '')) continue;
            $procesar($cols);
        }
    }

    fclose($fh);

    return [
        'insertados' => $insertados,
        'actualizados' => $actualizados,
        'omitidos' => $omitidos
    ];
}




$sucursales_opciones_mapa = [
    'Arica', 'Iquique', 'Antofagasta', 'Calama', 'Copiapo', 'La Serena', 'Salamanca',
    'Los Andes', 'Viña del mar', 'Casa Matriz', 'Sala de Ventas', 'Quilicura', 'Valle Grande',
    'Rancagua', 'Talca', 'Concepcion', 'Los Angeles', 'Temuco', 'Puerto Montt', 'Punta Arenas',
    'Peru', 'Uruguay', 'Externo', 'Grupo'
];

$areas_opciones_mapa = [
    'Cobranza','Comex','Compras','Contabilidad','Diseño','ECommerce','Externo','Facturacion',
    'Fall Protection','General','Informatica','Logística','Marketing','Planificación',
    'Recursos Humanos','Servicio Tecnico','Taller Corporativo','Ventas'
];

$cargos_opciones_mapa = [
    'Administrativo','Asistente','Bodega','Externo','Gerente','Grupo','Jefe Bodega','Jefe Sucursal','Logística','Vendedor'
];

function opcionSeleccionadaMapa($actual, $valor) {
    return mb_strtolower(trim((string)$actual), 'UTF-8') === mb_strtolower(trim((string)$valor), 'UTF-8') ? 'selected' : '';
}

$alerta = '';
$alerta_tipo = 'ok';

/* Parámetros de retorno cuando se llega desde la vista de sucursal.
   Solo viaja el NOMBRE de la sucursal (nunca una URL) para no permitir redirecciones externas.
   ?abrir=pc            -> abre solo el modal de PC al cargar la ficha.
   ?volver_sucursal=X   -> al guardar vuelve a sucursales_infra.php?sucursal=X. */
$abrir_get = trim((string)($_GET['abrir'] ?? ''));
$volver_sucursal = trim((string)($_POST['volver_sucursal'] ?? ($_GET['volver_sucursal'] ?? '')));

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion_mapa'] ?? '') !== '') {
    if (!$puedeEditarMapa) {
        http_response_code(403);
        exit('No autorizado.');
    }

    $accion = trim((string)$_POST['accion_mapa']);
    $rut_post = trim((string)($_POST['rut'] ?? ''));
    $nombre_ref = trim((string)($_POST['nombre_ref'] ?? ''));

    $usuario_post = null;

    /* El RUT solo se usa para volver a abrir la misma ficha y rescatar el nombre actual visible.
       El UPDATE real se hace por NOMBRE, porque tu sistema cruza la información por nombre. */
    if ($rut_post !== '') {
        $stmtU = $pdo->prepare("SELECT * FROM usuarios WHERE rut = ? LIMIT 1");
        $stmtU->execute([$rut_post]);
        $usuario_post = $stmtU->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($usuario_post && $nombre_ref === '') {
            $nombre_ref = trim((string)($usuario_post['nombre'] ?? ''));
        }
    }

    if (!$usuario_post && $nombre_ref !== '') {
        $stmtU = $pdo->prepare("SELECT * FROM usuarios WHERE LOWER(TRIM(nombre)) = LOWER(TRIM(?)) ORDER BY rut ASC LIMIT 1");
        $stmtU->execute([$nombre_ref]);
        $usuario_post = $stmtU->fetch(PDO::FETCH_ASSOC) ?: ['nombre' => $nombre_ref];
    }

    try {
        if ($nombre_ref === '') {
            throw new Exception('No se pudo identificar el nombre del usuario para actualizar.');
        }

        if ($accion === 'guardar_usuario') {
            $datos = [
                'nombre' => $_POST['nombre_usuario'] ?? '',
                'cargo' => $_POST['cargo'] ?? '',
                'area' => $_POST['area'] ?? '',
                'sucursal' => $_POST['sucursal'] ?? '',
                'bloqueado' => $_POST['bloqueado'] ?? 'No'
            ];

            $cant = actualizarUsuariosCamposPorNombreMapa($pdo, $nombre_ref, $datos);

            $nuevoNombreRef = trim((string)($datos['nombre'] ?? ''));
            if ($nuevoNombreRef !== '') {
                $nombre_ref = $nuevoNombreRef;
            }

            $alerta = 'Datos del usuario actualizados en ' . $cant . ' registro(s).';
        }

        if ($accion === 'guardar_movil') {
            $forzarDesasignarMovil = trim((string)($_POST['forzar_desasignar_movil'] ?? '')) === '1';
            /* El anexo con el que quedaba antes: al cambiarlo o quitarlo tiene que
               volver a quedar disponible en el maestro. */
            $anexoAntesMapa = normalizarAnexoMapa($usuario_post['anexo'] ?? '');

            if ($forzarDesasignarMovil) {
                $cant = actualizarUsuariosCamposPorNombreMapa($pdo, $nombre_ref, [
                    'anexo' => '',
                    'celular' => '',
                    'modelo_celular' => '',
                    'fecha_entrega_celular' => '',
                    'mac_celular' => ''
                ]);
                /* El maestro queda al día: el anexo vuelve a estar disponible. */
                sincronizarAnexos($pdo, [$anexoAntesMapa]);
                $alerta = 'Teléfono/equipo móvil desasignado correctamente en ' . $cant . ' registro(s).';
            } else {
                $anexoPost = normalizarAnexoMapa($_POST['anexo'] ?? '');
                $anexoActual = normalizarAnexoMapa($usuario_post['anexo'] ?? '');

                /*
                    El anexo no se escribe a mano: se elige del maestro. Si el que se
                    eligió lo tiene otra persona, ya no se bloquea el guardado: se le
                    quita a esa persona y se le pasa a esta. La pantalla avisó de quién
                    era y quien guarda dijo que sí.
                */
                $avisoQuitado = '';
                if ($anexoPost !== '' && $anexoPost !== $anexoActual) {
                    $quitados = quitarAnexoAOtros($pdo, $anexoPost, $nombre_ref);
                    $avisoQuitado = avisoAnexoQuitado($quitados);
                }

                $cant = actualizarUsuariosCamposPorNombreMapa($pdo, $nombre_ref, [
                    'anexo' => $anexoPost,
                    'celular' => $_POST['celular'] ?? '',
                    'modelo_celular' => $_POST['modelo_celular'] ?? '',
                    'fecha_entrega_celular' => fechaInputMapa($_POST['fecha_entrega_celular'] ?? ''),
                    'mac_celular' => normalizarMacMapa($_POST['mac_celular'] ?? '')
                ]);
                /* El maestro queda al día con el anexo nuevo y con el que dejó. */
                sincronizarAnexos($pdo, [$anexoPost, $anexoAntesMapa]);
                $alerta = 'Teléfono/equipo móvil actualizado en ' . $cant . ' registro(s).';
                if ($avisoQuitado !== '') $alerta .= ' ' . $avisoQuitado;
            }
        }

        if ($accion === 'guardar_correo') {
            $cant = actualizarUsuariosCamposPorNombreMapa($pdo, $nombre_ref, [
                'correo' => $_POST['correo'] ?? '',
                'pass_correo' => $_POST['pass_correo'] ?? ''
            ]);
            $alerta = 'Correo actualizado en ' . $cant . ' registro(s).';
        }

        if ($accion === 'guardar_remoto') {
            $forzarDesasignarRemoto = trim((string)($_POST['forzar_desasignar_remoto'] ?? '')) === '1';
            $remoto_id_seleccionado = $forzarDesasignarRemoto ? '' : trim((string)($_POST['remoto_id_seleccionado'] ?? ''));
            $remotoSeleccionado = $forzarDesasignarRemoto ? null : obtenerRemotoPorIdMapa($pdo, $remoto_id_seleccionado);

            $datos = [
                'usuario_remoto' => $forzarDesasignarRemoto ? '' : ($_POST['usuario_remoto'] ?? ''),
                'servidor' => $forzarDesasignarRemoto ? '' : ($_POST['servidor'] ?? ''),
                'ip_remoto' => $forzarDesasignarRemoto ? '' : ($_POST['ip_remoto'] ?? ''),
                'clave_remoto' => $forzarDesasignarRemoto ? '' : ($_POST['clave_remoto'] ?? '')
            ];

            if ($remotoSeleccionado) {
                $datos['usuario_remoto'] = valorPrimeroMapa($datos['usuario_remoto'], $remotoSeleccionado['usuario'] ?? '');
                $datos['servidor'] = valorPrimeroMapa($datos['servidor'], $remotoSeleccionado['servidor'] ?? '');
                $datos['ip_remoto'] = valorPrimeroMapa($datos['ip_remoto'], $remotoSeleccionado['asignado_3'] ?? '');
                $datos['clave_remoto'] = valorPrimeroMapa($datos['clave_remoto'], $remotoSeleccionado['clave_remoto'] ?? '');
            }

            /* ip_remoto NO se guarda en usuarios; en tu sistema va en remotos.asignado_3. */
            $cant = actualizarUsuariosCamposPorNombreMapa($pdo, $nombre_ref, [
                'usuario_remoto' => $datos['usuario_remoto'],
                'servidor' => $datos['servidor'],
                'clave_remoto' => $datos['clave_remoto']
            ]);

            if (remotoDatosVaciosMapa($datos)) {
                liberarRemotoMapa($pdo, $usuario_post ?: ['nombre' => $nombre_ref], $datos);
                $alerta = 'Conexión remota eliminada en ' . $cant . ' registro(s).';
            } else {
                if ($remotoSeleccionado) {
                    actualizarRemotoSeleccionadoMapa($pdo, $remoto_id_seleccionado, $usuario_post ?: ['nombre' => $nombre_ref], $datos);
                } else {
                    sincronizarRemotoMapa($pdo, $usuario_post ?: ['nombre' => $nombre_ref], [
                        'usuario_remoto' => $datos['usuario_remoto'],
                        'servidor' => $datos['servidor'],
                        'ip_remoto' => $datos['ip_remoto'],
                        'clave_remoto' => $datos['clave_remoto'],
                        'usuario_sap' => $usuario_post['usuario_sap'] ?? '',
                        'licencia_sap' => $usuario_post['licencia_sap'] ?? '',
                        'clave_sap' => $usuario_post['clave_sap'] ?? ''
                    ]);
                }

                $alerta = ($remotoSeleccionado ? 'Remoto libre asignado' : 'Conexión remota actualizada') . ' en ' . $cant . ' registro(s).';

                /* La clave es de la CUENTA: si otra gente entra con la misma cuenta RDP, le
                   queda igual a todos. El servidor y la IP NO se copian a propósito: la misma
                   cuenta puede estar en terminal servers distintos y cada persona entra por el
                   suyo (Talca03 la usan tres personas en TS2, TS3 y TS4). */
                $cuentaRdp = sincronizarClaveRemota($pdo, $datos["usuario_remoto"], $datos["clave_remoto"], $datos["servidor"], $datos["ip_remoto"], $nombre_ref);
                $avisoCompartida = avisoCuentaRemotaCompartida($cuentaRdp, $nombre_ref);
                if ($avisoCompartida !== "") $alerta .= " " . $avisoCompartida;
            }
        }

        if ($accion === 'guardar_sap') {
            $sap_id_seleccionado = trim((string)($_POST['sap_id_seleccionado'] ?? ''));
            $sapSeleccionado = obtenerRemotoPorIdMapa($pdo, $sap_id_seleccionado);

            $datos = [
                'usuario_sap' => $_POST['usuario_sap'] ?? '',
                'licencia_sap' => $_POST['licencia_sap'] ?? '',
                'clave_sap' => $_POST['clave_sap'] ?? ''
            ];

            if ($sapSeleccionado) {
                $datos['usuario_sap'] = valorPrimeroMapa($datos['usuario_sap'], $sapSeleccionado['usuario_sap'] ?? '');
                $datos['clave_sap'] = valorPrimeroMapa($datos['clave_sap'], $sapSeleccionado['clave_sap'] ?? '');
                $datos['licencia_sap'] = valorPrimeroMapa($datos['licencia_sap'], $sapSeleccionado['tipo_conexion'] ?? '');
            }

            $cant = actualizarUsuariosCamposPorNombreMapa($pdo, $nombre_ref, $datos);
            $alerta = 'SAP guardado en ' . $cant . ' registro(s).';

            /* La clave de SAP también es de la cuenta: hay cuentas que comparten
               dos personas y tienen que quedar con la misma. */
            sincronizarCuentaSap($pdo, $datos["usuario_sap"], $datos["clave_sap"]);
        }

        if ($accion === 'guardar_cotizador') {
            $cotizador_id_seleccionado = trim((string)($_POST['cotizador_id_seleccionado'] ?? ''));
            $cotizador_tabla_seleccionada = trim((string)($_POST['cotizador_tabla_seleccionada'] ?? ''));

            $datos = [
                'cotizador' => $_POST['cotizador'] ?? '',
                'clave_cotizador' => $_POST['clave_cotizador'] ?? ''
            ];

            if ($cotizador_id_seleccionado !== '' && $cotizador_tabla_seleccionada !== '') {
                try {
                    $colsCot = columnasTablaMapa($pdo, $cotizador_tabla_seleccionada);
                    if ($colsCot) {
                        $stmtCot = $pdo->prepare("SELECT * FROM `$cotizador_tabla_seleccionada` WHERE id = ? LIMIT 1");
                        $stmtCot->execute([$cotizador_id_seleccionado]);
                        $cotSel = $stmtCot->fetch(PDO::FETCH_ASSOC) ?: [];
                        $datos['cotizador'] = valorPrimeroMapa($datos['cotizador'], $cotSel['cotizador'] ?? ($cotSel['usuario_cotizador'] ?? ($cotSel['usuario'] ?? '')));
                        $datos['clave_cotizador'] = valorPrimeroMapa($datos['clave_cotizador'], $cotSel['clave_cotizador'] ?? ($cotSel['clave'] ?? ''));
                    }
                } catch (Throwable $e) {
                    // No bloquea el guardado manual.
                }
            }

            $cant = actualizarUsuariosCamposPorNombreMapa($pdo, $nombre_ref, $datos);
            $alerta = 'Cotizador guardado en ' . $cant . ' registro(s).';
        }

        if ($accion === 'importar_cotizador_csv') {
            if (empty($_FILES['csv_cotizador']['tmp_name'])) {
                throw new Exception('Debes seleccionar un archivo CSV de cotizadores.');
            }

            $resImport = importarCotizadoresCsvMapa($pdo, $_FILES['csv_cotizador']['tmp_name']);
            $alerta = 'CSV de cotizadores importado. Nuevos: ' . $resImport['insertados'] . ', actualizados: ' . $resImport['actualizados'] . ', omitidos: ' . $resImport['omitidos'] . '.';
        }

        if ($accion === 'guardar_impresora') {
            $impresora_id = trim((string)($_POST['impresora_id'] ?? ''));
            $impresora_asig = '';

            if ($impresora_id !== '') {
                $stmtImpSel = $pdo->prepare("SELECT * FROM impresoras WHERE id = ? LIMIT 1");
                $stmtImpSel->execute([$impresora_id]);
                $impSel = $stmtImpSel->fetch(PDO::FETCH_ASSOC);

                if (!$impSel) {
                    throw new Exception('La impresora seleccionada ya no existe en el maestro de impresoras.');
                }

                $impresora_asig = armarImpresoraAsignadaMapa($impSel);
            }

            $cant = actualizarUsuariosCamposPorNombreMapa($pdo, $nombre_ref, [
                'impresora_asig' => $impresora_asig
            ]);

            $alerta = ($impresora_asig === '')
                ? 'Impresora quitada en ' . $cant . ' registro(s).'
                : 'Impresora asignada en ' . $cant . ' registro(s).';
        }

        if ($accion === 'borrar_pc') {
            $macActualPc = trim((string)($_POST['mac_actual'] ?? ($usuario_post['mac_asig'] ?? '')));
            $nombreEquipoActualPc = trim((string)($_POST['nombre_equipo_actual'] ?? ($usuario_post['nombre_equipo'] ?? '')));

            $cant = actualizarUsuariosCamposPorNombreMapa($pdo, $nombre_ref, [
                'mac_asig' => '',
                'nombre_equipo' => '',
                'windows' => '',
                'procesador' => '',
                'memoria' => '',
                'tipo_equipo' => '',
                'tarjeta_wifi' => '',
                'monitor' => ''
            ]);

            liberarEquipoAsignadoEnEquiposMapa($pdo, $macActualPc, $nombreEquipoActualPc, $nombre_ref);
            $alerta = 'PC desasignado correctamente en ' . $cant . ' registro(s).';
        }

        if ($accion === 'guardar_pc') {
            $pc_existente_mac = trim((string)($_POST['pc_existente_mac'] ?? ''));
            $usuarioBasePc = $usuario_post ?: ['nombre' => $nombre_ref];
            $macActualPc = trim((string)($_POST['mac_actual'] ?? ($usuario_post['mac_asig'] ?? '')));
            $nombreEquipoActualPc = trim((string)($_POST['nombre_equipo_actual'] ?? ($usuario_post['nombre_equipo'] ?? '')));

            if ($pc_existente_mac !== '') {
                $equipoSel = obtenerEquipoPorMacMapa($pdo, $pc_existente_mac);

                /*
                    Antes aquí se cortaba con:
                    "El PC seleccionado ya no existe en equipos."
                    En tu BD hay equipos históricos con MAC/formato irregular, por eso ahora
                    si no lo encuentra exacto, usa los datos visibles del modal y continúa.
                */
                if ($equipoSel) {
                    $datosPc = datosPcDesdeEquipoMapa($equipoSel);
                    $datosEquipoExtra = [
                        'marca_modelo' => $equipoSel['marca_modelo'] ?? '',
                        'numero_serie' => $equipoSel['numero_serie'] ?? '',
                        'tipo_disco' => $equipoSel['tipo_disco'] ?? '',
                        'tarjeta_wifi' => $equipoSel['tarjeta_wifi'] ?? '',
                        'estado_equipo' => $equipoSel['estado'] ?? ($equipoSel['estado_equipo'] ?? 'Activo'),
                        'fecha_compra' => $equipoSel['fecha_compra'] ?? '',
                        'nlicencia' => $equipoSel['nlicencia'] ?? ''
                    ];
                } else {
                    $datosPc = [
                        'tipo_equipo' => $_POST['tipo_equipo'] ?? '',
                        'nombre_equipo' => $_POST['nombre_equipo'] ?? '',
                        'mac_asig' => normalizarMacMapa($_POST['mac_asig'] ?? $pc_existente_mac),
                        'windows' => $_POST['windows'] ?? '',
                        'procesador' => $_POST['procesador'] ?? '',
                        'memoria' => $_POST['memoria'] ?? '',
                        'monitor' => $_POST['monitor'] ?? ''
                    ];
                    $datosEquipoExtra = [
                        'marca_modelo' => $_POST['marca_modelo'] ?? '',
                        'numero_serie' => $_POST['numero_serie'] ?? '',
                        'tipo_disco' => $_POST['tipo_disco'] ?? '',
                        'tarjeta_wifi' => $_POST['tarjeta_wifi'] ?? '',
                        'estado_equipo' => $_POST['estado_equipo'] ?? 'PC usado',
                        'fecha_compra' => $_POST['fecha_compra'] ?? '',
                        'nlicencia' => $_POST['nlicencia'] ?? ''
                    ];
                }

                if (trim((string)$datosPc['mac_asig']) !== '') {
                    liberarPcAnteriorUsuariosMapa($pdo, $datosPc['mac_asig'], $nombre_ref);
                }

                liberarPcAnteriorDelUsuarioSiCambiaMapa($pdo, $macActualPc, $nombreEquipoActualPc, $datosPc['mac_asig'] ?? '', $datosPc['nombre_equipo'] ?? '', $nombre_ref);
                $cant = actualizarUsuariosCamposPorNombreMapa($pdo, $nombre_ref, $datosPc);
                upsertEquipoMapa($pdo, $usuarioBasePc, array_merge($datosPc, $datosEquipoExtra));
                $alerta = 'PC asignado/actualizado en ' . $cant . ' registro(s).';
            } else {
                $datosPc = [
                    'tipo_equipo' => $_POST['tipo_equipo'] ?? '',
                    'nombre_equipo' => $_POST['nombre_equipo'] ?? '',
                    'mac_asig' => normalizarMacMapa($_POST['mac_asig'] ?? ''),
                    'windows' => $_POST['windows'] ?? '',
                    'procesador' => $_POST['procesador'] ?? '',
                    'memoria' => $_POST['memoria'] ?? '',
                    'monitor' => $_POST['monitor'] ?? ''
                ];

                if (trim((string)$datosPc['mac_asig']) !== '') {
                    liberarPcAnteriorUsuariosMapa($pdo, $datosPc['mac_asig'], $nombre_ref);
                }

                liberarPcAnteriorDelUsuarioSiCambiaMapa($pdo, $macActualPc, $nombreEquipoActualPc, $datosPc['mac_asig'] ?? '', $datosPc['nombre_equipo'] ?? '', $nombre_ref);
                $cant = actualizarUsuariosCamposPorNombreMapa($pdo, $nombre_ref, $datosPc);
                upsertEquipoMapa($pdo, $usuarioBasePc, array_merge($datosPc, [
                    'marca_modelo' => $_POST['marca_modelo'] ?? '',
                    'numero_serie' => $_POST['numero_serie'] ?? '',
                    'tipo_disco' => $_POST['tipo_disco'] ?? '',
                    'tarjeta_wifi' => $_POST['tarjeta_wifi'] ?? '',
                    'estado_equipo' => $_POST['estado_equipo'] ?? 'PC usado',
                    'fecha_compra' => $_POST['fecha_compra'] ?? '',
                    'nlicencia' => $_POST['nlicencia'] ?? ''
                ]));
                $alerta = 'Computador actualizado en ' . $cant . ' registro(s).';
            }
        }

        if ($alerta === '') {
            throw new Exception('Acción no reconocida.');
        }

        // Si se llegó desde la vista de sucursal a editar el PC, se vuelve allá al guardar.
        // Solo aplica a las acciones de PC: editar otra cosa (correo, móvil, etc.) deja al usuario en el mapa.
        if ($volver_sucursal !== '' && in_array($accion, ['guardar_pc', 'borrar_pc'], true)) {
            header('Location: sucursales_infra.php?sucursal=' . rawurlencode($volver_sucursal));
            exit;
        }

        header('Location: mapa.php?rut=' . urlencode($rut_post) . '&msg=' . urlencode($alerta));
        exit;
    } catch (Throwable $e) {
        $alerta = 'Error al guardar en BD: ' . $e->getMessage();
        $alerta_tipo = 'bad';
    }
}

if (isset($_GET['msg']) && trim((string)$_GET['msg']) !== '') {
    $alerta = trim((string)$_GET['msg']);
}

$rut_get = trim((string)($_GET['rut'] ?? ''));
$usuario = null;
$remoto = null;
$impresora_bd = null;
$impresora_parseada = [];
$usuario_es_casa_matriz = false;
$impresora_es_casa_matriz = false;
$impresoras_opciones = [];
$equipos_opciones = [];
$equipo_usuario_actual = null;

try {
    $stmtImpOpc = $pdo->query("
        SELECT id, hh, sucursal, ubicacion_fisica, ip, tipo_uso, numero_serie, modelo, ultimo_contador
        FROM impresoras
        ORDER BY sucursal ASC, ubicacion_fisica ASC, hh ASC
    ");
    $impresoras_opciones = $stmtImpOpc->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $impresoras_opciones = [];
}

try {
    $stmtEqOpc = $pdo->query("
        SELECT *
        FROM equipos
        ORDER BY nombre_equipo ASC, mac ASC
    ");
    $equipos_opciones = $stmtEqOpc->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $equipos_opciones = [];
}


$remotos_opciones_mapa = [];
$sap_opciones_mapa = [];
$cotizador_opciones_mapa = [];
$anexos_opciones_mapa = [];

function normalizarKeyCredencialMapa($v) {
    $v = mb_strtolower(trim((string)$v), 'UTF-8');
    $v = str_replace(['á','é','í','ó','ú','ñ','ü'], ['a','e','i','o','u','n','u'], $v);
    $v = preg_replace('/\s+/', ' ', $v);
    return trim($v);
}

function deduplicarRemotosOpcionesMapa(array $rows) {
    $out = [];
    $idx = [];

    foreach ($rows as $r) {
        $usuario = normalizarKeyCredencialMapa($r['usuario'] ?? '');
        $servidor = normalizarKeyCredencialMapa($r['servidor'] ?? '');
        $ip = normalizarKeyCredencialMapa($r['asignado_3'] ?? '');
        $clave = normalizarKeyCredencialMapa($r['clave_remoto'] ?? '');

        if ($usuario === '' && $servidor === '' && $ip === '' && $clave === '') continue;

        $key = $usuario . '|' . $servidor . '|' . $ip . '|' . $clave;
        $libre = trim((string)($r['asignado_1'] ?? '')) === '';

        if (!isset($idx[$key])) {
            $r['_usos_credencial'] = 1;
            $idx[$key] = count($out);
            $out[] = $r;
        } else {
            $pos = $idx[$key];
            $out[$pos]['_usos_credencial'] = (int)($out[$pos]['_usos_credencial'] ?? 1) + 1;

            // Si existe una fila libre de la misma credencial, se prefiere esa como opción visible.
            if ($libre && trim((string)($out[$pos]['asignado_1'] ?? '')) !== '') {
                $r['_usos_credencial'] = $out[$pos]['_usos_credencial'];
                $out[$pos] = $r;
            }
        }
    }

    usort($out, function($a, $b) {
        return strcasecmp((string)($a['usuario'] ?? ''), (string)($b['usuario'] ?? ''))
            ?: strcasecmp((string)($a['servidor'] ?? ''), (string)($b['servidor'] ?? ''))
            ?: strcasecmp((string)($a['asignado_3'] ?? ''), (string)($b['asignado_3'] ?? ''));
    });

    return $out;
}

function deduplicarSapOpcionesMapa(array $rows) {
    $out = [];
    $idx = [];

    foreach ($rows as $r) {
        $usuario = normalizarKeyCredencialMapa($r['usuario_sap'] ?? '');
        $perfil = normalizarKeyCredencialMapa($r['tipo_conexion'] ?? '');
        $clave = normalizarKeyCredencialMapa($r['clave_sap'] ?? '');

        if ($usuario === '' && $perfil === '' && $clave === '') continue;

        $key = $usuario . '|' . $perfil . '|' . $clave;
        $libre = trim((string)($r['asignado_1'] ?? '')) === '';

        if (!isset($idx[$key])) {
            $r['_usos_credencial'] = 1;
            $idx[$key] = count($out);
            $out[] = $r;
        } else {
            $pos = $idx[$key];
            $out[$pos]['_usos_credencial'] = (int)($out[$pos]['_usos_credencial'] ?? 1) + 1;
            if ($libre && trim((string)($out[$pos]['asignado_1'] ?? '')) !== '') {
                $r['_usos_credencial'] = $out[$pos]['_usos_credencial'];
                $out[$pos] = $r;
            }
        }
    }

    usort($out, function($a, $b) {
        return strcasecmp((string)($a['usuario_sap'] ?? ''), (string)($b['usuario_sap'] ?? ''))
            ?: strcasecmp((string)($a['tipo_conexion'] ?? ''), (string)($b['tipo_conexion'] ?? ''));
    });

    return $out;
}

try {
    $stmtRemOpc = $pdo->query("SELECT * FROM remotos ORDER BY asignado_1 ASC, usuario ASC, servidor ASC, id ASC");
    $remotos_opciones_mapa = deduplicarRemotosOpcionesMapa($stmtRemOpc->fetchAll(PDO::FETCH_ASSOC));
} catch (Throwable $e) {
    $remotos_opciones_mapa = [];
}

try {
    $stmtSapOpc = $pdo->query("
        SELECT *
        FROM remotos
        WHERE TRIM(COALESCE(usuario_sap,'')) <> ''
           OR TRIM(COALESCE(clave_sap,'')) <> ''
        ORDER BY asignado_1 ASC, usuario_sap ASC, id ASC
    ");
    $sap_opciones_mapa = deduplicarSapOpcionesMapa($stmtSapOpc->fetchAll(PDO::FETCH_ASSOC));
} catch (Throwable $e) {
    $sap_opciones_mapa = [];
}

foreach (['cotizador_credenciales', 'cotizadores'] as $tablaCot) {
    try {
        if (columnasTablaMapa($pdo, $tablaCot)) {
            $stmtCotOpc = $pdo->query("SELECT *, '$tablaCot' AS _tabla_origen FROM `$tablaCot` ORDER BY id ASC");
            $cotizador_opciones_mapa = $stmtCotOpc->fetchAll(PDO::FETCH_ASSOC);
            break;
        }
    } catch (Throwable $e) {
        $cotizador_opciones_mapa = [];
    }
}


if ($rut_get !== '') {
    $stmt = $pdo->prepare("SELECT * FROM usuarios WHERE rut = ? LIMIT 1");
    $stmt->execute([$rut_get]);
    $usuario = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

if ($usuario) {
    $usuario_es_casa_matriz = (stripos(trim((string)($usuario['sucursal'] ?? '')), 'Casa Matriz') === 0);

    try {
        $stmtRem = $pdo->query("SELECT usuario, servidor, tipo_conexion, usuario_sap, clave_remoto, clave_sap, asignado_1, asignado_2, asignado_3 FROM remotos WHERE asignado_1 IS NOT NULL AND TRIM(asignado_1) <> ''");
        $remotos = $stmtRem->fetchAll(PDO::FETCH_ASSOC);
        $nombreUserKey = normalizarNombreMapa($usuario['nombre'] ?? '');

        foreach ($remotos as $r) {
            if ($nombreUserKey !== '' && normalizarNombreMapa($r['asignado_1'] ?? '') === $nombreUserKey) {
                $remoto = $r;
                break;
            }
        }

        if ($remoto) {
            if (trim((string)($usuario['usuario_remoto'] ?? '')) === '') $usuario['usuario_remoto'] = $remoto['usuario'] ?? '';
            if (trim((string)($usuario['servidor'] ?? '')) === '') $usuario['servidor'] = $remoto['servidor'] ?? '';
            if (trim((string)($usuario['clave_remoto'] ?? '')) === '') $usuario['clave_remoto'] = $remoto['clave_remoto'] ?? '';
            if (trim((string)($usuario['usuario_sap'] ?? '')) === '') $usuario['usuario_sap'] = $remoto['usuario_sap'] ?? '';
            if (trim((string)($usuario['licencia_sap'] ?? '')) === '') $usuario['licencia_sap'] = $remoto['tipo_conexion'] ?? '';
            if (trim((string)($usuario['clave_sap'] ?? '')) === '') $usuario['clave_sap'] = $remoto['clave_sap'] ?? '';
            $usuario['ip_remoto'] = trim((string)($remoto['asignado_3'] ?? ''));
        } else {
            $usuario['ip_remoto'] = trim((string)($usuario['ip_remoto'] ?? ''));
        }
    } catch (Throwable $e) {
        $usuario['ip_remoto'] = trim((string)($usuario['ip_remoto'] ?? ''));
    }

    $impresora_parseada = parseImpresoraAsignada($usuario['impresora_asig'] ?? '');

    if (!empty($impresora_parseada['ip'])) {
        try {
            $stmtImp = $pdo->prepare("SELECT * FROM impresoras WHERE TRIM(ip) = ? LIMIT 1");
            $stmtImp->execute([$impresora_parseada['ip']]);
            $impresora_bd = $stmtImp->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Throwable $e) {
            $impresora_bd = null;
        }
    }

    $macUsuarioActual = trim((string)($usuario['mac_asig'] ?? ''));

    /*
        PC actual del usuario:
        La tarjeta muestra datos guardados en usuarios, pero el modal de edición debe traer
        la ficha completa desde equipos (marca/modelo, serie, disco, licencia, fecha compra, etc.).
        Si no hacemos este cruce, esos campos aparecen vacíos hasta seleccionar el mismo PC desde el buscador.
    */
    $equipo_usuario_actual = null;
    if ($macUsuarioActual !== '') {
        $equipo_usuario_actual = obtenerEquipoPorMacMapa($pdo, $macUsuarioActual);
    }

    if (!$equipo_usuario_actual && trim((string)($usuario['nombre_equipo'] ?? '')) !== '') {
        try {
            $stmtEqActual = $pdo->prepare("SELECT * FROM equipos WHERE LOWER(TRIM(nombre_equipo)) = LOWER(TRIM(?)) ORDER BY id ASC LIMIT 1");
            $stmtEqActual->execute([trim((string)($usuario['nombre_equipo'] ?? ''))]);
            $equipo_usuario_actual = $stmtEqActual->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Throwable $e) {
            $equipo_usuario_actual = null;
        }
    }

    if ($equipo_usuario_actual) {
        /* Completa datos técnicos que puedan faltar en usuarios con la ficha real de equipos. */
        foreach ([
            'tipo_equipo', 'nombre_equipo', 'windows', 'procesador', 'memoria', 'monitor', 'tarjeta_wifi'
        ] as $campoPcActual) {
            if (trim((string)($usuario[$campoPcActual] ?? '')) === '' && isset($equipo_usuario_actual[$campoPcActual])) {
                $usuario[$campoPcActual] = $equipo_usuario_actual[$campoPcActual];
            }
        }
        if (trim((string)($usuario['mac_asig'] ?? '')) === '' && trim((string)($equipo_usuario_actual['mac'] ?? '')) !== '') {
            $usuario['mac_asig'] = $equipo_usuario_actual['mac'];
        }
    }

    $anexos_opciones_mapa = anexosMaestroOpcionesMapa($pdo, $usuario['nombre'] ?? '');
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Soporte IT - Mapa Relacional</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="stylesheet" href="css/estilos.css">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        :root{--black:#111;--yellow:#ffc107;--cyan:#17a2b8;--red:#dc3545;--green:#28a745;--purple:#605ca8;--bg:#f1f3f6;}
        *{box-sizing:border-box;} body{background:var(--bg);color:#111;overflow:hidden;} .main-content{min-height:100vh;overflow:hidden;}
        .topbar{height:78px;background:#fff;border-bottom:1px solid #ddd;display:flex;align-items:center;justify-content:space-between;padding:0 32px;gap:18px;flex:0 0 auto;}
        .topbar-title{font-size:22px;font-weight:900;text-transform:uppercase;color:#111;letter-spacing:.5px;} .topbar-subtitle{display:block;margin-top:4px;font-size:12px;color:#666;font-weight:700;}
        .topbar-right{display:flex;align-items:center;gap:12px;min-width:0;}
        .map-access-actions{display:flex;align-items:center;gap:8px;flex-shrink:0;}
        .map-access-btn{height:42px;border-radius:999px;padding:0 14px;border:none;text-decoration:none;font-size:11px;font-weight:900;text-transform:uppercase;display:inline-flex;align-items:center;justify-content:center;gap:7px;white-space:nowrap;box-shadow:0 6px 15px rgba(0,0,0,.08);}
        .map-access-btn.black{background:#111;color:#ffc107;}
        .map-access-btn.cyan{background:#17a2b8;color:#fff;}
        .map-access-btn.yellow{background:#ffc107;color:#111;}
        .map-access-btn:hover{transform:translateY(-1px);filter:brightness(.97);}
        .empty-module-actions{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin:18px auto 0;max-width:620px;}
        .empty-module-actions .map-access-btn{height:46px;border-radius:12px;width:100%;}

        .search-box{position:relative;width:min(760px,52vw);} .search-box input{width:100%;height:52px;padding:0 18px 0 52px;border-radius:999px;border:2px solid #d8d8d8;background:#fff;color:#111;outline:none;font-size:15px;font-weight:900;box-shadow:0 4px 12px rgba(0,0,0,.04);} .search-box input:focus{border-color:var(--yellow);box-shadow:0 0 0 4px rgba(255,193,7,.20),0 8px 20px rgba(0,0,0,.08);} .search-box i{position:absolute;left:18px;top:50%;transform:translateY(-50%);color:#777;font-size:20px;z-index:2;}
        .search-box .results-box{position:absolute;top:60px;left:0;width:100%;background:#fff;border-radius:16px;box-shadow:0 18px 38px rgba(0,0,0,.20);z-index:999;display:none;overflow:hidden;border:1px solid #eee;max-height:360px;overflow-y:auto;}
        .item{padding:14px 16px;border-bottom:1px solid #eee;cursor:pointer;color:#333;display:grid;grid-template-columns:minmax(0,1fr) auto;gap:12px;font-size:13px;font-weight:900;align-items:center;min-height:58px;} .item:hover{background:#fff8df;} .item-info{min-width:0;line-height:1.15;} .item-info b{display:block;color:#111;font-size:13px;font-weight:900;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;margin-bottom:4px;} .item-info small{display:block;color:#777;font-weight:800;font-size:11px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;} .item .open-pill{background:var(--yellow);color:#111;border-radius:999px;padding:5px 9px;font-size:10px;font-weight:900;white-space:nowrap;text-transform:uppercase;} .item.no-action{cursor:default;color:#777;} .item.no-action:hover{background:#fff;}
        .page-content{padding:30px;height:calc(100vh - 78px);overflow-y:auto;} .map-wrapper{display:flex;align-items:flex-start;gap:22px;justify-content:center;padding-top:18px;flex-wrap:wrap;} .column{display:flex;flex-direction:column;gap:18px;}
        .card{background:#fff;border-radius:13px;box-shadow:0 8px 22px rgba(0,0,0,.07);width:340px;position:relative;overflow:hidden;border:1px solid #e7e7e7;border-top:6px solid #111;} .card-header{padding:14px 16px;font-weight:900;font-size:14px;display:flex;align-items:center;gap:10px;border-bottom:1px solid #eee;text-transform:uppercase;letter-spacing:.2px;background:#fff;} .card-header .edit-card-btn{margin-left:auto;border:none;border-radius:8px;background:#111;color:#ffc107;height:28px;padding:0 10px;font-size:10px;font-weight:900;cursor:pointer;text-transform:uppercase;display:inline-flex;align-items:center;gap:5px;}
        .card-body{padding:16px 17px;font-size:12px;} .card-user{border-top-color:#111}.card-pc{border-top-color:var(--cyan)}.card-pc .card-header{color:var(--cyan)}.card-mobile{border-top-color:var(--yellow)}.card-mobile .card-header{color:#8a6500}.card-mail{border-top-color:var(--green)}.card-mail .card-header{color:var(--green)}.card-remote{border-top-color:var(--red)}.card-remote .card-header{color:var(--red)}.card-sap{border-top-color:#f39c12}.card-sap .card-header{color:#b36b00}.card-cotizador{border-top-color:#111}.card-cotizador .card-header{color:#111}.card-print{border-top-color:var(--purple)}.card-print .card-header{color:var(--purple)}
        .card.compact-empty{box-shadow:0 5px 15px rgba(0,0,0,.055);transition:.18s ease;}
        .card.compact-empty.is-collapsed .card-body{display:none;}
        /* Compras: amarillo Treck oscuro, para no confundirla con Teléfono. */
        .column-compras{margin-left:12px}.card-compras{border-top-color:#c9a227}.card-compras .card-header{color:#7a5a00}
        .card-compras .edit-card-btn{text-decoration:none}
        .card-compras .compras-cuenta{background:#fff4d6;color:#7a5a00}
        .compras-vacio{margin:0;color:#5b6675;font-weight:700;line-height:1.5}
        .compra-mapa{border:1px solid #eee;border-radius:9px;overflow:hidden;margin:0 0 9px}
        .compra-mapa:last-child{margin-bottom:0}
        .compra-mapa-cab{display:flex;align-items:center;gap:10px;padding:8px 10px;background:#fafbfc;text-decoration:none;color:#111}
        .compra-mapa-cab:hover{background:#fffbea}
        .compra-mapa-cab > .fa-folder{font-size:22px;color:#ffc107}
        .compra-mapa-nombre{flex:1;min-width:0;display:flex;flex-direction:column;line-height:1.3}
        .compra-mapa-nombre b{font-size:12.5px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
        .compra-mapa-nombre small{font-size:10.5px;font-weight:700;color:#5b6675}
        .compra-mapa-ir{font-size:11px;color:#9aa3ad}
        .compra-mapa-cab{border-radius:9px}
        .card.compact-empty.is-collapsed .card-header{min-height:52px;border-bottom:none;}
        .card.compact-empty:not(.is-collapsed) .card-header{border-bottom:1px solid #eee;}
        .mini-status-card{margin-left:auto;border-radius:999px;padding:4px 8px;background:#f1f3f6;color:#666;font-size:9.5px;font-weight:900;text-transform:uppercase;white-space:nowrap;}
        .card-mobile.compact-empty .mini-status-card{background:#fff8df;color:#8a6500;}
        .card-pc.compact-empty .mini-status-card{background:#e8f7fb;color:#0b6b7d;}
        .card-print.compact-empty .mini-status-card{background:#f0efff;color:#4b43a0;}
        .card-mail.compact-empty .mini-status-card{background:#e8f7ee;color:#147a35;}
        .card-remote.compact-empty .mini-status-card{background:#fdecef;color:#b82130;}
        .card-sap.compact-empty .mini-status-card{background:#fff8df;color:#8a6500;}
        .card-cotizador.compact-empty .mini-status-card{background:#f1f3f6;color:#111;}
        .toggle-empty-card-btn{border:none;border-radius:8px;background:#f1f3f6;color:#111;height:28px;width:32px;font-size:11px;font-weight:900;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;flex:0 0 auto;}
        .toggle-empty-card-btn:hover{background:#ffc107;color:#111;}
        .card.compact-empty:not(.is-collapsed) .toggle-empty-card-btn{background:#ffc107;color:#111;}
        .card.compact-empty .edit-card-btn{margin-left:0;}
        /* Compactos iguales: título | estado | +/- | editar */
        .card.compact-empty .card-header{
            display:grid !important;
            grid-template-columns:minmax(0,1fr) auto auto auto !important;
            align-items:center !important;
            gap:8px !important;
        }
        .card.compact-empty .card-header > i{margin-right:2px;}
        .card.compact-empty .card-title-text{
            min-width:0 !important;
            white-space:normal !important;
            line-height:1.15 !important;
        }
        .card.compact-empty .mini-status-card{
            justify-self:end !important;
            white-space:nowrap !important;
        }
        .card.compact-empty .toggle-empty-card-btn{justify-self:end !important;}
        .card.compact-empty .edit-card-btn{justify-self:end !important;}
        .btn-copiar-dato{margin-left:7px;vertical-align:middle;border:0;background:none;color:#9aa3ad;padding:0 2px;font-size:13px;line-height:1;cursor:pointer}.btn-copiar-dato:hover{color:#111}.btn-copiar-dato.copiado{color:#16a34a}
        .data-row{display:grid;grid-template-columns:108px minmax(0,1fr);gap:10px;padding:7px 0;border-bottom:1px dashed #e8e8e8;align-items:start;} .data-row:last-child{border-bottom:none}.data-label{color:#666;font-weight:800}.data-val{font-weight:900;color:#111;text-align:right;word-break:break-word;line-height:1.25}.danger-text{color:var(--red)} .connector-right{display:flex;align-items:center;justify-content:center;color:#b8b8b8;font-size:22px;padding-top:58px;min-width:26px;}
        .mobile-subtitle{height:30px;border-radius:8px;margin:4px 0 7px;padding:0 10px;display:flex;align-items:center;gap:7px;font-size:11px;font-weight:900;text-transform:uppercase;background:#fff7dc;color:#8a6500;border-left:4px solid var(--yellow);}
        .mobile-subtitle.equipment{background:#f7f7f7;color:#111;border-left-color:#111;margin-top:12px;}
        .sap-subtitle{margin:2px 0 8px;padding:7px 9px;border-radius:8px;background:#fff8df;border-left:4px solid #f39c12;color:#8a6500;font-size:11px;font-weight:900;text-transform:uppercase;letter-spacing:.35px;display:flex;align-items:center;gap:7px;}
        .sap-subtitle.cotizador{margin-top:13px;background:#f8f9fa;border-left-color:#111;color:#111;}
        .sap-modal-title{display:flex;align-items:center;gap:7px;margin-top:2px;}
        .sap-modal-title.cotizador{margin-top:10px;}
        .card-actions{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-top:12px}.btn-mini{height:34px;border-radius:8px;border:none;font-size:11px;font-weight:900;text-transform:uppercase;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;justify-content:center;gap:6px}.btn-mini.yellow{background:var(--yellow);color:#111}.btn-mini.black{background:#111;color:#fff}.btn-mini.cyan{background:var(--cyan);color:#fff}.btn-mini.red{background:var(--red);color:#fff}.btn-mini.full{grid-column:1/-1}.btn-mini.disabled{background:#e9ecef;color:#777;pointer-events:none}.raw-box{margin-top:10px;padding:9px 10px;background:#f8f9fa;border:1px solid #eee;border-radius:9px;font-size:11px;color:#444;font-weight:800;line-height:1.35;}
        .empty-state{width:100%;min-height:calc(100vh - 170px);display:flex;align-items:center;justify-content:center;padding:30px 20px}.empty-search-card{width:min(780px,94%);background:#fff;border-radius:24px;border-top:7px solid var(--yellow);box-shadow:0 18px 42px rgba(0,0,0,.10);padding:34px;text-align:center}.empty-search-icon{width:76px;height:76px;border-radius:50%;background:#111;color:var(--yellow);display:flex;align-items:center;justify-content:center;font-size:30px;margin:0 auto 18px}.empty-search-card h2{margin:0;font-size:26px;color:#111;font-weight:900}.empty-search-card p{margin:8px auto 22px;color:#666;font-size:14px;font-weight:700;max-width:560px;line-height:1.35}.empty-search-card .search-box{width:100%;margin:0 auto;text-align:left}.empty-search-card .search-box input{height:62px;font-size:17px;padding-left:58px;border:2px solid #111;border-radius:18px}.empty-search-card .search-box i{left:21px;font-size:22px}.search-hint{margin-top:12px;color:#777;font-size:12px;font-weight:800}.status-pill{display:inline-flex;align-items:center;justify-content:center;min-height:26px;padding:0 9px;border-radius:999px;font-size:10px;font-weight:900;text-transform:uppercase}.status-pill.ok{background:#e8f7ee;color:#147a35}.status-pill.bad{background:#fdecef;color:#b82130;}
        .alerta-mapa{position:fixed;top:92px;right:24px;z-index:3000;max-width:320px;margin:0;padding:10px 13px;border-radius:10px;font-weight:900;font-size:12px;border-left:4px solid #28a745;background:#e8f7ee;color:#147a35;box-shadow:0 10px 25px rgba(0,0,0,.14);transition:opacity .25s ease,transform .25s ease}.alerta-mapa.bad{background:#fdecef;color:#b82130;border-left-color:#dc3545}.alerta-mapa.hide{opacity:0;transform:translateY(-8px);pointer-events:none;}
        .modal-backdrop{position:fixed;inset:0;background:rgba(0,0,0,.55);z-index:2000;display:none;align-items:center;justify-content:center;padding:20px}.modal-backdrop.show{display:flex}.modal-box{width:min(560px,96vw);background:#fff;border-radius:18px;border-top:7px solid var(--yellow);box-shadow:0 20px 60px rgba(0,0,0,.35);padding:22px}.modal-box h3{margin:0 0 14px;font-size:22px;font-weight:900}.modal-grid{display:grid;grid-template-columns:1fr 1fr;gap:12px}.modal-field{display:flex;flex-direction:column;gap:6px}.modal-field.full{grid-column:1/-1}.modal-field label{font-size:11px;font-weight:900;text-transform:uppercase;color:#555}.modal-field input,.modal-field select{height:40px;border:1px solid #ccc;border-radius:8px;padding:0 10px;font-weight:800;outline:none}.modal-field input:focus{border-color:var(--yellow);box-shadow:0 0 0 3px rgba(255,193,7,.18)}.modal-actions{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:18px}.btn-modal{height:44px;border:none;border-radius:10px;font-weight:900;text-transform:uppercase;cursor:pointer}.btn-modal.cancel{background:#111;color:#fff}.btn-modal.save{background:var(--yellow);color:#111}.btn-modal.danger{background:#dc3545;color:#fff}.modal-hint{font-size:12px;color:#666;font-weight:700;margin:-4px 0 14px;}
        .selector-stock-box{grid-column:1/-1;border:1px solid #ffe08a;background:#fffaf0;border-left:5px solid #ffc107;border-radius:12px;padding:12px;margin-bottom:4px;}
        .selector-stock-box label{display:block;font-size:11px;font-weight:900;text-transform:uppercase;color:#5d4700;margin-bottom:7px;}
        .selector-stock-box select{width:100%;height:42px;border:1px solid #d8c36d;border-radius:9px;background:#fff;padding:0 10px;font-weight:900;outline:none;}
        .selector-stock-box select:focus{border-color:#ffc107;box-shadow:0 0 0 3px rgba(255,193,7,.18);}
        .selector-stock-help{display:block;margin-top:7px;font-size:11px;color:#6c5700;font-weight:800;line-height:1.3;}
        .selector-stock-preview{margin-top:8px;padding:8px 9px;border-radius:9px;background:#fff;border:1px solid #eee;color:#333;font-size:11px;font-weight:800;line-height:1.35;display:none;}

        /* Selector buscable para credenciales del mapa */
        .selector-stock-box select{display:none !important;}
        .smart-credential-search{position:relative;margin-top:8px;}
        .smart-credential-input-wrap{position:relative;}
        .smart-credential-input-wrap i{position:absolute;left:13px;top:50%;transform:translateY(-50%);color:#8a6500;font-size:14px;z-index:1;}
        .smart-credential-input{width:100%;height:44px;border:2px solid #ffc107;border-radius:12px;background:#fff;padding:0 42px 0 38px;font-size:12.5px;font-weight:900;color:#111;outline:none;box-shadow:0 4px 14px rgba(0,0,0,.04);}
        .smart-credential-input:focus{box-shadow:0 0 0 4px rgba(255,193,7,.18),0 8px 20px rgba(0,0,0,.08);}
        .smart-credential-clear{position:absolute;right:8px;top:50%;transform:translateY(-50%);width:27px;height:27px;border:0;border-radius:50%;background:#111;color:#ffc107;font-weight:900;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;}
        .smart-credential-list{display:none;margin-top:9px;border:1px solid #ffe08a;border-radius:13px;background:#fff;overflow:hidden;max-height:245px;overflow-y:auto;box-shadow:0 12px 24px rgba(0,0,0,.08);}
        .smart-credential-list.show{display:block;}
        #modalSap .smart-credential-list{max-height:185px;}
        #modalSap .selector-stock-box{padding-bottom:10px;}
        #modalCotizador .smart-credential-list{max-height:185px;}
        #modalCotizador .selector-stock-box{padding-bottom:10px;}
        .csv-import-note{grid-column:1/-1;margin-top:4px;padding:10px 12px;border-radius:12px;background:#f8f9fa;border-left:5px solid #111;color:#444;font-size:11px;font-weight:800;line-height:1.35;}
        .smart-credential-item{width:100%;border:0;border-bottom:1px solid #f0f0f0;background:#fff;text-align:left;padding:10px 12px;cursor:pointer;display:grid;grid-template-columns:minmax(0,1fr) auto;gap:10px;align-items:center;}
        .smart-credential-item:last-child{border-bottom:0;}
        .smart-credential-item:hover{background:#fff8df;}
        .smart-credential-item.active{background:#fff3bf;border-left:5px solid #ffc107;padding-left:7px;}
        .smart-credential-item.manual{background:#f8f9fa;}
        .smart-credential-item.manual:hover{background:#fff8df;}
        .smart-credential-title{display:block;font-size:12.5px;font-weight:900;color:#111;line-height:1.25;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
        .smart-credential-meta{display:block;margin-top:3px;font-size:10.8px;font-weight:800;color:#666;line-height:1.25;}
        .smart-credential-pill{height:24px;border-radius:999px;padding:0 8px;display:inline-flex;align-items:center;justify-content:center;font-size:9.5px;font-weight:900;text-transform:uppercase;white-space:nowrap;background:#e8f7ee;color:#147a35;}
        .smart-credential-pill.busy{background:#fdecef;color:#b82130;}
        .smart-credential-empty{padding:12px;background:#f8f9fa;color:#666;font-size:12px;font-weight:900;}
        .smart-credential-selected{margin-top:8px;border:1px solid #ffe08a;background:#fff8df;border-radius:10px;padding:9px 10px;color:#4f3b00;font-size:11px;font-weight:900;line-height:1.3;display:none;}

        .modal-actions.triple{grid-template-columns:1fr 1fr 1fr;}
        .impresora-search-input{width:100%;height:42px;border:1px solid #ccc;border-radius:8px;padding:0 12px;font-weight:900;outline:none;margin-bottom:10px;background:#fff;}
        .impresora-search-input:focus{border-color:var(--yellow);box-shadow:0 0 0 3px rgba(255,193,7,.18)}
        .impresora-search-help{font-size:11px;color:#666;font-weight:800;margin:0 0 8px 0;line-height:1.25;}
        #selectImpresoraMapa{display:none;}
        .impresora-result-list{border:1px solid #e2e2e2;border-radius:12px;background:#fff;overflow:hidden;max-height:260px;overflow-y:auto;}
        .impresora-result-item{width:100%;border:0;border-bottom:1px solid #eee;background:#fff;text-align:left;padding:11px 12px;cursor:pointer;font-weight:900;color:#111;display:block;}
        .impresora-result-item:last-child{border-bottom:0;}
        .impresora-result-item:hover{background:#fff8df;}
        .impresora-result-item.active{background:#fff3bf;border-left:5px solid var(--yellow);padding-left:7px;}
        .impresora-result-item.clear{background:#fff5f5;color:#b82130;border-left:5px solid #dc3545;padding-left:7px;}
        .impresora-result-item.clear:hover{background:#fdecef;}
        .impresora-result-item.clear.active{background:#fdecef;border-left:5px solid #dc3545;color:#b82130;}
        .impresora-result-title{display:block;font-size:13px;line-height:1.25;}
        .impresora-result-meta{display:block;margin-top:3px;color:#666;font-size:11px;font-weight:800;line-height:1.25;}
        .impresora-selected-box{margin:8px 0 10px 0;border:1px solid #ffe08a;background:#fff8df;color:#4f3b00;border-radius:10px;padding:9px 10px;font-size:11px;font-weight:900;line-height:1.25;}
        .impresora-selected-box.clear-selected{border-color:#f5b7bd;background:#fdecef;color:#b82130;}


        .pc-map-section{border:1px solid #e3e3e3;border-left:5px solid var(--cyan);background:#f8fdff;border-radius:12px;padding:13px;margin-bottom:14px;}
        .pc-map-section.new{border-left-color:var(--yellow);background:#fffdf4;}
        .pc-map-title{font-size:13px;font-weight:900;text-transform:uppercase;margin:0 0 8px;color:#111;display:flex;align-items:center;gap:8px;}
        .pc-map-help{font-size:12px;color:#666;font-weight:800;line-height:1.35;margin:0 0 10px;}
        .section-subtitle{padding:8px 10px;background:#f8f9fa;border-left:4px solid #ffc107;color:#111;font-size:11px;font-weight:900;text-transform:uppercase;letter-spacing:.3px;}
        .pc-map-search{height:42px;width:100%;border:1px solid #ccc;border-radius:8px;padding:0 12px;font-weight:900;outline:none;background:#fff;}
        .pc-map-search:focus{border-color:var(--yellow);box-shadow:0 0 0 3px rgba(255,193,7,.18);}
        .pc-results{max-height:185px;overflow:auto;border:1px solid #eee;border-radius:10px;background:#fff;margin-top:10px;}
        .pc-result-item{width:100%;border:0;border-bottom:1px solid #eee;background:#fff;padding:10px 12px;text-align:left;cursor:pointer;display:block;}
        .pc-result-item:hover,.pc-result-item.active{background:#fff4c2;}
        .pc-result-title{display:block;font-size:13px;font-weight:900;color:#111;line-height:1.2;}
        .pc-result-meta{display:block;margin-top:3px;font-size:11px;font-weight:800;color:#666;line-height:1.25;}
        .pc-selected-box{display:none;margin-top:9px;border:1px solid #ffe08a;background:#fff8df;border-radius:9px;padding:9px 10px;font-size:12px;font-weight:900;color:#5d4700;}
        .pc-selected-box.show{display:block;}
        .pc-clear-selection{margin-top:9px;height:32px;border:0;border-radius:8px;background:#111;color:#fff;font-size:11px;font-weight:900;text-transform:uppercase;cursor:pointer;padding:0 12px;}

        /* =========================================================
           MODAL PC: DISEÑO MÁS ANCHO, ORDENADO Y COMPACTO
           Buscar PC existente queda a la izquierda y datos manuales a la derecha.
           ========================================================= */
        #modalPc.modal-backdrop{align-items:center;justify-content:center;padding:18px;overflow:auto;}
        #modalPc .modal-box{
            width:min(1080px,96vw) !important;
            max-height:88vh !important;
            overflow-y:auto !important;
            display:grid !important;
            grid-template-columns:minmax(310px,.85fr) minmax(430px,1.15fr) !important;
            gap:12px 16px !important;
            padding:22px 24px 18px !important;
        }
        #modalPc .modal-box h3,
        #modalPc .modal-box .modal-hint,
        #modalPc .modal-box > input[type="hidden"],
        #modalPc .modal-box > .modal-actions{
            grid-column:1 / -1 !important;
        }
        #modalPc .modal-box h3{
            margin:0 !important;
            font-size:24px !important;
            line-height:1.1 !important;
        }
        #modalPc .modal-box .modal-hint{
            margin:-4px 0 2px 0 !important;
            max-width:880px !important;
            line-height:1.25 !important;
            font-size:12px !important;
        }
        #modalPc .pc-map-section{
            margin:0 !important;
            padding:14px 15px !important;
            min-height:0 !important;
        }
        #modalPc .pc-map-section:first-of-type{
            align-self:start !important;
        }
        #modalPc .pc-map-section.new{
            align-self:start !important;
        }
        #modalPc .pc-map-title{
            font-size:13px !important;
            margin-bottom:6px !important;
        }
        #modalPc .pc-map-help{
            font-size:11px !important;
            line-height:1.28 !important;
            margin-bottom:9px !important;
        }
        #modalPc .pc-map-search{
            height:39px !important;
            font-size:12px !important;
        }
        #modalPc .pc-results{
            max-height:255px !important;
            overflow-y:auto !important;
            margin-top:9px !important;
        }
        #modalPc .pc-result-item{
            padding:8px 10px !important;
        }
        #modalPc .pc-result-title{
            font-size:12px !important;
        }
        #modalPc .pc-result-meta{
            font-size:10.5px !important;
        }
        #modalPc .pc-selected-box{
            font-size:11px !important;
            padding:8px 9px !important;
            line-height:1.25 !important;
        }
        #modalPc .pc-clear-selection{
            height:30px !important;
            font-size:10.5px !important;
            margin-top:8px !important;
        }
        #modalPc .pc-map-section.new .modal-grid{
            grid-template-columns:repeat(2,minmax(0,1fr)) !important;
            gap:8px 12px !important;
        }
        #modalPc .modal-field{
            gap:4px !important;
        }
        #modalPc .modal-field label{
            font-size:10.5px !important;
            line-height:1.1 !important;
        }
        #modalPc .modal-field input,
        #modalPc .modal-field select{
            height:37px !important;
            font-size:12px !important;
            padding:0 10px !important;
        }
        #modalPc .modal-actions{
            position:sticky !important;
            bottom:-18px !important;
            background:#fff !important;
            border-top:1px solid #eee !important;
            padding-top:14px !important;
            margin-top:2px !important;
            z-index:5 !important;
        }
        #modalPc .btn-modal{
            height:46px !important;
            font-size:13px !important;
        }
        @media(max-width:920px){
            #modalPc .modal-box{
                width:min(650px,96vw) !important;
                grid-template-columns:1fr !important;
                max-height:90vh !important;
            }
            #modalPc .pc-map-section.new .modal-grid{
                grid-template-columns:1fr !important;
            }
            #modalPc .pc-results{max-height:210px !important;}
        }



        /* =========================================================
           FIX DISEÑO PC: MODAL SIMPLE Y ORDENADO
           No muestra buscador y formulario gigante al mismo tiempo.
           ========================================================= */
        #modalPc.modal-backdrop{
            padding:14px !important;
            align-items:center !important;
            justify-content:center !important;
        }
        #modalPc .modal-box{
            width:min(760px,96vw) !important;
            max-height:92vh !important;
            overflow-y:auto !important;
            display:block !important;
            padding:22px 24px 18px !important;
            border-top:7px solid var(--yellow) !important;
        }
        #modalPc .modal-box h3{
            margin:0 0 6px !important;
            font-size:24px !important;
            line-height:1.1 !important;
        }
        #modalPc .modal-box .modal-hint{
            margin:0 0 14px !important;
            font-size:12px !important;
            line-height:1.35 !important;
            color:#666 !important;
            font-weight:800 !important;
        }
        #modalPc .pc-mode-tabs{
            display:grid !important;
            grid-template-columns:1fr 1fr !important;
            gap:10px !important;
            margin:0 0 12px !important;
        }
        #modalPc .pc-mode-btn{
            border:1px solid #ddd !important;
            background:#fff !important;
            color:#111 !important;
            border-radius:12px !important;
            padding:12px 12px !important;
            text-align:left !important;
            cursor:pointer !important;
            font-weight:900 !important;
            min-height:72px !important;
        }
        #modalPc .pc-mode-btn b{
            display:block !important;
            font-size:13px !important;
            text-transform:uppercase !important;
        }
        #modalPc .pc-mode-btn span{
            display:block !important;
            margin-top:5px !important;
            font-size:11px !important;
            color:#666 !important;
            line-height:1.2 !important;
        }
        #modalPc .pc-mode-btn.active{
            border-color:#17a2b8 !important;
            background:#f3fdff !important;
            box-shadow:0 0 0 3px rgba(23,162,184,.10) !important;
        }
        #modalPc .pc-map-section{
            display:none !important;
            margin:0 0 12px !important;
            padding:14px 15px !important;
            border-radius:14px !important;
            border:1px solid #e0e0e0 !important;
            background:#fff !important;
        }
        #modalPc .pc-map-section.active{
            display:block !important;
        }
        #modalPc .pc-map-section.existing{
            border-left:5px solid #17a2b8 !important;
            background:#f8fdff !important;
        }
        #modalPc .pc-map-section.new{
            border-left:5px solid #ffc107 !important;
            background:#fffdf4 !important;
        }
        #modalPc .pc-map-title{
            font-size:14px !important;
            margin-bottom:5px !important;
        }
        #modalPc .pc-map-help{
            margin:0 0 10px !important;
            font-size:11.5px !important;
            line-height:1.3 !important;
        }
        #modalPc .pc-map-search{
            height:42px !important;
            font-size:13px !important;
            border-radius:9px !important;
        }
        #modalPc .pc-results{
            max-height:185px !important;
            overflow-y:auto !important;
            margin-top:10px !important;
        }
        #modalPc .pc-result-item{
            padding:9px 11px !important;
        }
        #modalPc .pc-result-title{
            font-size:12.5px !important;
        }
        #modalPc .pc-result-meta{
            font-size:10.8px !important;
        }
        #modalPc .pc-selected-box{
            font-size:11.5px !important;
            padding:9px 10px !important;
            margin:8px 0 0 !important;
        }
        #modalPc .pc-current-box{
            display:flex !important;
            align-items:flex-start !important;
            gap:8px !important;
            background:#fff8df !important;
            border:1px solid #ffe08a !important;
            border-radius:10px !important;
            padding:9px 10px !important;
            margin:0 0 10px !important;
            color:#5d4700 !important;
            font-size:11.5px !important;
            font-weight:900 !important;
            line-height:1.3 !important;
        }
        #modalPc .pc-current-box i{
            margin-top:2px !important;
            color:#111 !important;
        }
        #modalPc .pc-new-helper{
            border:1px solid #ffe08a !important;
            background:#fff8df !important;
            border-radius:10px !important;
            padding:10px !important;
            margin:0 0 10px !important;
            display:grid !important;
            grid-template-columns:minmax(0,1fr) auto !important;
            gap:10px !important;
            align-items:center !important;
        }
        #modalPc .pc-new-helper span{
            font-size:11.5px !important;
            font-weight:850 !important;
            color:#5d4700 !important;
            line-height:1.35 !important;
        }
        #modalPc .pc-new-helper button{
            height:34px !important;
            border:0 !important;
            border-radius:999px !important;
            background:#ffc107 !important;
            color:#111 !important;
            font-size:10.5px !important;
            font-weight:900 !important;
            text-transform:uppercase !important;
            padding:0 12px !important;
            cursor:pointer !important;
            white-space:nowrap !important;
        }
        #modalPc .pc-clear-selection{
            display:none !important;
        }
        #modalPc .pc-map-section.new .modal-grid{
            display:grid !important;
            grid-template-columns:repeat(2,minmax(0,1fr)) !important;
            gap:9px 12px !important;
        }
        #modalPc .modal-field.full{
            grid-column:1 / -1 !important;
        }
        #modalPc .modal-field label{
            font-size:10.5px !important;
            margin-bottom:2px !important;
        }
        #modalPc .modal-field input,
        #modalPc .modal-field select{
            height:38px !important;
            font-size:12px !important;
            border-radius:8px !important;
            padding:0 10px !important;
        }
        #modalPc .modal-actions{
            position:sticky !important;
            bottom:-18px !important;
            background:#fff !important;
            border-top:1px solid #eee !important;
            padding-top:13px !important;
            margin-top:8px !important;
            display:grid !important;
            grid-template-columns:1fr 1fr !important;
            gap:10px !important;
            z-index:5 !important;
        }
        #modalPc .modal-actions.pc-actions{
            grid-template-columns:repeat(3,minmax(0,1fr)) !important;
            gap:8px !important;
        }
        #modalPc .modal-actions.pc-actions .btn-modal{
            height:40px !important;
            font-size:11.5px !important;
            padding:0 8px !important;
            white-space:nowrap !important;
        }
        @media(max-width:720px){
            #modalPc .pc-mode-tabs{grid-template-columns:1fr !important;}
            #modalPc .pc-map-section.new .modal-grid{grid-template-columns:1fr !important;}
            #modalPc .pc-new-helper{grid-template-columns:1fr !important;}
        }

        @media(max-width:1200px){body{overflow:auto;height:auto;min-height:100vh}.main-content{overflow:visible}.page-content{height:auto;overflow:visible}.map-wrapper{justify-content:flex-start}.connector-right{display:none}} @media(max-width:820px){.topbar{height:auto;min-height:78px;flex-direction:column;align-items:flex-start;padding:18px}.topbar-right{width:100%;flex-direction:column;align-items:stretch}.map-access-actions{width:100%;display:grid;grid-template-columns:1fr 1fr}.search-box{width:100%}.page-content{padding:18px}.card{width:100%}.column{width:100%}.modal-grid{grid-template-columns:1fr}.empty-module-actions{grid-template-columns:1fr}}

        .anexo-master-box{grid-column:1/-1;border:1px solid #ffe08a;background:#fffaf0;border-left:5px solid #ffc107;border-radius:12px;padding:12px;margin-bottom:4px;}
        .anexo-master-title{display:flex;align-items:center;gap:8px;color:#6c5700;font-size:11px;font-weight:900;text-transform:uppercase;margin-bottom:8px;}
        .anexo-search-wrap{position:relative;}
        .anexo-search-wrap i{position:absolute;left:12px;top:50%;transform:translateY(-50%);color:#777;}
        .anexo-search-input{width:100%;height:40px;border:2px solid #ffc107;border-radius:10px;background:#fff;padding:0 12px 0 36px;font-size:12px;font-weight:900;outline:none;}
        .anexo-master-help{display:block;margin-top:7px;font-size:10.5px;font-weight:800;color:#6c5700;line-height:1.3;}
        .anexo-results{display:none;margin-top:9px;border:1px solid #eee;border-radius:12px;background:#fff;max-height:235px;overflow-y:auto;box-shadow:0 12px 22px rgba(0,0,0,.08);}
        .anexo-results.show{display:block;}
        .anexo-item{width:100%;border:0;border-bottom:1px solid #f0f0f0;background:#fff;text-align:left;padding:10px 12px;display:grid;grid-template-columns:minmax(0,1fr) auto;gap:10px;align-items:center;}
        .anexo-item:last-child{border-bottom:0;}
        .anexo-item.usable{cursor:pointer;}
        .anexo-item.usable:hover{background:#fff8df;}
        /* Las ocupadas también se pueden apretar: al hacerlo el sistema avisa de
           quién es el anexo y pregunta si se le pasa a esta persona. */
        .anexo-item.busy{opacity:.9;cursor:pointer;background:#fafafa;}
        .anexo-item.busy:hover{background:#fff1f1;}
        .anexo-title{display:block;font-size:12.5px;font-weight:900;color:#111;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
        .anexo-meta{display:block;margin-top:3px;font-size:10.8px;font-weight:800;color:#666;line-height:1.25;}
        .anexo-pill{height:24px;border-radius:999px;padding:0 9px;display:inline-flex;align-items:center;justify-content:center;font-size:9.5px;font-weight:900;text-transform:uppercase;white-space:nowrap;background:#e8f7ee;color:#147a35;}
        .anexo-pill.busy{background:#fff3cd;color:#8a6500;}
        /* Los mismos colores que la ficha de usuarios.php: verde disponible, rojo
           ocupado, amarillo el de la propia persona. */
        .anexo-pill.libre{background:#e8f7ee;color:#147a35;}
        .anexo-pill.ocupado{background:#fdecec;color:#b02a2a;}
        .anexo-pill.actual{background:#ffc107;color:#111;}
        .anexo-item.busy .anexo-title{color:#8a3b3b;}
        .anexo-item.busy .anexo-meta{color:#a86a6a;}
        .anexo-empty{padding:12px;background:#f8f9fa;color:#666;font-size:12px;font-weight:900;}
        .input-readonly-map{background:#f8f9fa !important;color:#111;cursor:not-allowed;}

        /* Permisos: soporte solo visualiza, sin botones ni modales de edición */
        body.rol-soporte .edit-card-btn,
        body.rol-soporte .toggle-empty-card-btn,
        body.rol-soporte .btn-modal.save,
        body.rol-soporte .btn-modal.danger,
        body.rol-soporte .modal-backdrop {
            display: none !important;
        }
        body.rol-soporte .card.compact-empty .card-header {
            grid-template-columns: minmax(0,1fr) auto !important;
        }

    </style>
</head>
<body class="<?= $puedeEditarMapa ? 'rol-admin' : 'rol-soporte' ?>">

<?php include 'sidebar.php'; ?>

<div class="main-content">
    <div class="topbar">
        <div>
            <div class="topbar-title">Vista conectada</div>
            <small class="topbar-subtitle">Usuario, equipo, correo, SAP/remoto e impresora asignada.</small>
        </div>
        <div class="topbar-right">
            <?php if ($volver_sucursal !== ''): ?>
                <a class="map-access-btn black" href="sucursales_infra.php?sucursal=<?= rawurlencode($volver_sucursal) ?>" title="Volver a la sucursal <?= h($volver_sucursal) ?>">
                    <i class="fas fa-arrow-left"></i> Volver a <?= h($volver_sucursal) ?>
                </a>
            <?php endif; ?>
            <div class="search-box map-search-box">
                <i class="fas fa-search"></i>
                <input type="text" class="map-search-input" id="q" placeholder="Buscar por nombre, apellido o RUT..." autocomplete="off">
                <div class="results-box"></div>
            </div>
        </div>
    </div>

    <div class="page-content">
        <?php if ($alerta !== ''): ?>
            <div class="alerta-mapa <?= $alerta_tipo === 'bad' ? 'bad' : '' ?>"><?= h($alerta) ?></div>
        <?php endif; ?>

        <?php if (!$usuario): ?>
            <div class="empty-state">
                <div class="empty-search-card">
                    <div class="empty-search-icon"><i class="fas fa-diagram-project"></i></div>
                    <h2>Ingresa un usuario para abrir su mapa</h2>
                    <p>Escribe el nombre, apellido o RUT. Al seleccionar un resultado se cargará altiro el mapa relacional completo.</p>
                    <div class="search-box map-search-box">
                        <i class="fas fa-search"></i>
                        <input type="text" class="map-search-input" id="q_big" placeholder="Ej: Benjamin Henriquez, Javiera, 21241271..." autocomplete="off" autofocus>
                        <div class="results-box"></div>
                    </div>
                    <div class="search-hint">Tip: también puedes presionar Enter para abrir el primer resultado encontrado.</div>

                    <div class="empty-module-actions">
                        <a href="usuarios.php" class="map-access-btn black">
                            <i class="fas fa-users"></i> Ver todos los usuarios
                        </a>
                        <a href="equipos.php" class="map-access-btn cyan">
                            <i class="fas fa-desktop"></i> Ver listado de PC
                        </a>
                    </div>
                </div>
            </div>
        <?php else: ?>
            <?php
                $rut_completo = dato($usuario['rut'] ?? '', '') . (dato($usuario['dv'] ?? '', '') !== '' ? '-' . dato($usuario['dv'] ?? '', '') : '');
                $ip_impresora = $impresora_bd['ip'] ?? ($impresora_parseada['ip'] ?? '');
                $hh_impresora = $impresora_bd['hh'] ?? ($impresora_parseada['hh'] ?? '');
                $serie_impresora = $impresora_bd['numero_serie'] ?? ($impresora_parseada['serie'] ?? '');
                $sucursal_impresora = $impresora_bd['sucursal'] ?? '';
                $ubicacion_impresora = $impresora_bd['ubicacion_fisica'] ?? '';
                $nombre_impresora = trim($sucursal_impresora . ($ubicacion_impresora !== '' ? ' - ' . $ubicacion_impresora : ''));
                if ($nombre_impresora === '') $nombre_impresora = $impresora_parseada['nombre'] ?? '';
                $impresora_es_casa_matriz = (stripos(trim((string)$sucursal_impresora), 'Casa Matriz') === 0 || stripos(trim((string)$nombre_impresora), 'Casa Matriz') === 0 || stripos(trim((string)($usuario['impresora_asig'] ?? '')), 'Casa Matriz') === 0);
                $ip_remoto = trim((string)($usuario['ip_remoto'] ?? ''));
                $pc_marca_modelo = $equipo_usuario_actual['marca_modelo'] ?? '';
                $pc_numero_serie = $equipo_usuario_actual['numero_serie'] ?? '';
                $pc_tipo_disco = $equipo_usuario_actual['tipo_disco'] ?? '';
                $pc_tarjeta_wifi = $equipo_usuario_actual['tarjeta_wifi'] ?? ($usuario['tarjeta_wifi'] ?? '');
                $pc_estado_equipo = $equipo_usuario_actual['estado_equipo'] ?? ($equipo_usuario_actual['estado'] ?? 'Activo');
                $pc_fecha_compra = $equipo_usuario_actual['fecha_compra'] ?? '';
                $pc_nlicencia = $equipo_usuario_actual['nlicencia'] ?? '';

                $valorVisibleModulo = function($v) {
                    $v = trim((string)($v ?? ''));
                    return $v !== '' && strtoupper($v) !== 'NULL' && strtoupper($v) !== 'N/A';
                };

                $movil_vacio = !(
                    $valorVisibleModulo($usuario['anexo'] ?? '') ||
                    $valorVisibleModulo($usuario['mac_celular'] ?? '') ||
                    $valorVisibleModulo($usuario['celular'] ?? '') ||
                    $valorVisibleModulo($usuario['numero_fijo'] ?? '') ||
                    $valorVisibleModulo($usuario['modelo_celular'] ?? '') ||
                    $valorVisibleModulo($usuario['modelo_telefono_fijo'] ?? '')
                );

                $pc_vacio = !(
                    $valorVisibleModulo($usuario['tipo_equipo'] ?? '') ||
                    $valorVisibleModulo($usuario['nombre_equipo'] ?? '') ||
                    $valorVisibleModulo($usuario['mac_asig'] ?? '') ||
                    $valorVisibleModulo($usuario['windows'] ?? '') ||
                    $valorVisibleModulo($usuario['procesador'] ?? '') ||
                    $valorVisibleModulo($usuario['memoria'] ?? '') ||
                    $valorVisibleModulo($usuario['monitor'] ?? '')
                );

                $impresion_vacia = !(
                    $valorVisibleModulo($nombre_impresora ?? '') ||
                    $valorVisibleModulo($hh_impresora ?? '') ||
                    $valorVisibleModulo($ip_impresora ?? '') ||
                    $valorVisibleModulo($serie_impresora ?? '') ||
                    $valorVisibleModulo($usuario['impresora_asig'] ?? '')
                );

                $correo_vacio = !(
                    $valorVisibleModulo($usuario['correo'] ?? '') ||
                    $valorVisibleModulo($usuario['pass_correo'] ?? '')
                );

                $remoto_vacio = !(
                    $valorVisibleModulo($usuario['usuario_remoto'] ?? '') ||
                    $valorVisibleModulo($usuario['servidor'] ?? '') ||
                    $valorVisibleModulo($ip_remoto ?? '') ||
                    $valorVisibleModulo($usuario['clave_remoto'] ?? '')
                );

                /*
                    SAP y Cotizador se muestran en recuadros separados.
                    No usamos licencia_sap para decidir si SAP se minimiza, porque puede quedar
                    con un valor interno/perfil aunque en la tarjeta se vea todo como N/A.
                */
                $sap_vacio = !(
                    $valorVisibleModulo($usuario['usuario_sap'] ?? '') ||
                    $valorVisibleModulo($usuario['clave_sap'] ?? '')
                );

                $cotizador_vacio = !(
                    $valorVisibleModulo($usuario['cotizador'] ?? '') ||
                    $valorVisibleModulo($usuario['clave_cotizador'] ?? '')
                );

                /* Sus compras: las carpetas de Gestión de compras enlazadas a su RUT,
                   la más nueva primero. En el mapa va solo la carpeta; los documentos
                   se ven al abrirla. */
                $compras_usuario = [];
                try {
                    $stCompras = $pdo->prepare("SELECT c.id, c.nombre, c.creado_en,
                                                       (SELECT COUNT(*) FROM compras_carpetas_archivos a WHERE a.carpeta_id = c.id) AS n_docs
                                                  FROM compras_carpetas c
                                                 WHERE c.id IN (SELECT p.carpeta_id FROM compras_carpetas_personas p WHERE p.rut = ?)
                                                 ORDER BY c.creado_en DESC, c.nombre");
                    $stCompras->execute([(string)($usuario['rut'] ?? '')]);
                    $compras_usuario = $stCompras->fetchAll(PDO::FETCH_ASSOC);
                } catch (Throwable $e) {
                    /* Sin las tablas de carpetas todavía: no tiene compras. */
                    $compras_usuario = [];
                }
                $compras_vacio = !$compras_usuario;

            ?>
            <div class="map-wrapper">
                <div class="column">
                    <div class="card card-user">
                        <div class="card-header"><i class="fas fa-user-circle"></i> Datos del Usuario <button class="edit-card-btn" type="button" onclick="abrirModal('modalUsuario')"><i class="fas fa-pen"></i> Editar</button></div>
                        <div class="card-body">
                            <div class="data-row"><span class="data-label">Nombre:</span><span class="data-val"><?= h(dato($usuario['nombre'] ?? '', 'Sin nombre')) ?></span></div>
                            <div class="data-row"><span class="data-label">RUT:</span><span class="data-val"><?= h($rut_completo ?: 'Sin RUT') ?></span></div>
                            <div class="data-row"><span class="data-label">Cargo:</span><span class="data-val"><?= h(dato($usuario['cargo'] ?? '')) ?></span></div>
                            <div class="data-row"><span class="data-label">Área:</span><span class="data-val"><?= h(dato($usuario['area'] ?? '')) ?></span></div>
                            <div class="data-row"><span class="data-label">Sucursal:</span><span class="data-val"><?= h(dato($usuario['sucursal'] ?? '')) ?></span></div>
                            <div class="data-row"><span class="data-label">Estado:</span><span class="data-val"><?php if (strtolower(trim((string)($usuario['bloqueado'] ?? 'No'))) === 'si'): ?><span class="status-pill bad">Bloqueado</span><?php else: ?><span class="status-pill ok">Activo</span><?php endif; ?></span></div>
                        </div>
                    </div>

                    <div class="card card-mobile <?= $movil_vacio ? 'compact-empty is-collapsed' : '' ?>" id="cardMovilMapa">
                        <div class="card-header"><span class="card-title-text"><i class="fas fa-mobile-alt"></i> Teléfono / Equipo</span> <?php if ($movil_vacio): ?><span class="mini-status-card">Sin asignar</span><button class="toggle-empty-card-btn" type="button" onclick="toggleCardVacioMapa('cardMovilMapa', this)" title="Abrir/cerrar"><i class="fas fa-plus"></i></button><?php endif; ?> <button class="edit-card-btn" type="button" onclick="abrirModal('modalMovil')"><i class="fas fa-pen"></i> Editar</button></div>
                        <div class="card-body">
                            <div class="mobile-subtitle"><i class="fas fa-phone"></i> Anexo</div>
                            <div class="data-row"><span class="data-label">Anexo:</span><span class="data-val"><?= h(dato($usuario['anexo'] ?? '', 'Sin asignar')) ?></span></div>
                            <div class="data-row"><span class="data-label">Usuario:</span><span class="data-val"><?= h(dato($usuario['nombre'] ?? '', 'Sin nombre')) ?></span></div>
                            <div class="data-row"><span class="data-label">MAC anexo:</span><span class="data-val" style="font-family:monospace;"><?= h(dato($usuario['mac_celular'] ?? '', 'No registra')) ?></span></div>
                            <div class="mobile-subtitle equipment"><i class="fas fa-mobile-screen-button"></i> Celular</div>
                            <div class="data-row"><span class="data-label">Número:</span><span class="data-val"><?= h(dato($usuario['celular'] ?? '', 'Sin asignar')) ?></span></div>
                            <div class="data-row"><span class="data-label">Equipo:</span><span class="data-val"><?= h(dato($usuario['modelo_celular'] ?? '', 'No registra')) ?></span></div>
                            <div class="data-row"><span class="data-label">Entrega:</span><span class="data-val"><?= h(fechaMapa($usuario['fecha_entrega_celular'] ?? '', 'No registra')) ?></span></div>
                        </div>
                    </div>
                </div>

                <div class="connector-right"><i class="fas fa-arrow-right"></i></div>

                <div class="column">
                    <div class="card card-pc <?= $pc_vacio ? 'compact-empty is-collapsed' : '' ?>" id="cardPcMapa">
                        <div class="card-header"><span class="card-title-text"><i class="fas fa-laptop"></i> Computador Asignado</span> <?php if ($pc_vacio): ?><span class="mini-status-card">Sin asignar</span><button class="toggle-empty-card-btn" type="button" onclick="toggleCardVacioMapa('cardPcMapa', this)" title="Abrir/cerrar"><i class="fas fa-plus"></i></button><?php endif; ?> <button class="edit-card-btn" type="button" onclick="abrirModal('modalPc')"><i class="fas fa-pen"></i> Editar</button></div>
                        <div class="card-body">
                            <div class="data-row"><span class="data-label">Tipo:</span><span class="data-val"><?= h(dato($usuario['tipo_equipo'] ?? '')) ?></span></div>
                            <div class="data-row"><span class="data-label">Nombre:</span><span class="data-val"><?= h(dato($usuario['nombre_equipo'] ?? '')) ?></span></div>
                            <div class="data-row"><span class="data-label">MAC:</span><span class="data-val" style="font-family:monospace;"><?= h(dato($usuario['mac_asig'] ?? '')) ?></span></div>
                            <div class="data-row"><span class="data-label">S.O:</span><span class="data-val"><?= h(dato($usuario['windows'] ?? '')) ?></span></div>
                            <div class="data-row"><span class="data-label">Procesador:</span><span class="data-val"><?= h(dato($usuario['procesador'] ?? '')) ?></span></div>
                            <div class="data-row"><span class="data-label">RAM:</span><span class="data-val"><?= h(dato($usuario['memoria'] ?? '')) ?></span></div>
                            <div class="data-row"><span class="data-label">Monitor:</span><span class="data-val"><?= h(datoMonitorMapa($usuario['monitor'] ?? '')) ?></span></div>
                        </div>
                    </div>

                    <div class="card card-print <?= $impresion_vacia ? 'compact-empty is-collapsed' : '' ?>" id="cardImpresionMapa">
                        <div class="card-header"><span class="card-title-text"><i class="fas fa-print"></i> Impresión</span> <?php if ($impresion_vacia): ?><span class="mini-status-card">Sin asignar</span><button class="toggle-empty-card-btn" type="button" onclick="toggleCardVacioMapa('cardImpresionMapa', this)" title="Abrir/cerrar"><i class="fas fa-plus"></i></button><?php endif; ?> <button class="edit-card-btn" type="button" onclick="abrirModal('modalImpresora')"><i class="fas fa-pen"></i> Editar</button></div>
                        <div class="card-body">
                            <div class="data-row"><span class="data-label">Equipo:</span><span class="data-val"><?= h(dato($nombre_impresora, 'No registra')) ?></span></div>
                            <div class="data-row"><span class="data-label">HH:</span><span class="data-val"><?= h(dato($hh_impresora, 'N/A')) ?></span></div>
                            <div class="data-row"><span class="data-label">IP:</span><span class="data-val"><?= h(dato($ip_impresora, 'N/A')) ?></span></div>
                            <div class="data-row"><span class="data-label">S/N:</span><span class="data-val"><?= h(dato($serie_impresora, 'N/A')) ?></span></div>
                            <?php if ($impresora_bd): ?>
                                <div class="data-row"><span class="data-label">Tipo:</span><span class="data-val"><?= h(dato($impresora_bd['tipo_uso'] ?? '')) ?></span></div>
                                <div class="data-row"><span class="data-label">Contador:</span><span class="data-val"><?= intval($impresora_bd['ultimo_contador'] ?? 0) > 0 ? number_format((int)$impresora_bd['ultimo_contador'], 0, ',', '.') : 'N/A' ?></span></div>
                            <?php endif; ?>
                            <?php if (!empty($usuario['impresora_asig'])): ?><div class="raw-box"><?= h($usuario['impresora_asig']) ?></div><?php endif; ?>
                            <div class="card-actions">
                                <?php if ($impresora_es_casa_matriz): ?><a class="btn-mini cyan full" href="img/mapa_casa_matriz.png" target="_blank"><i class="fas fa-map-location-dot"></i> Ver mapa Casa Matriz</a><?php endif; ?>
                                <?php if ($ip_impresora !== ''): ?><a class="btn-mini yellow" href="http://<?= h($ip_impresora) ?>/web/guest/es/websys/webArch/mainFrame.cgi" target="_blank"><i class="fas fa-print"></i> Abrir IP</a><button type="button" class="btn-mini black" onclick="copiarTexto('<?= h($usuario['impresora_asig'] ?? $ip_impresora) ?>')"><i class="fas fa-copy"></i> Copiar</button><?php else: ?><span class="btn-mini disabled"><i class="fas fa-ban"></i> Sin IP</span><span class="btn-mini disabled"><i class="fas fa-copy"></i> Copiar</span><?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="connector-right"><i class="fas fa-arrow-right"></i></div>

                <div class="column">
                    <div class="card card-mail <?= $correo_vacio ? 'compact-empty is-collapsed' : '' ?>" id="cardCorreoMapa">
                        <div class="card-header"><span class="card-title-text"><i class="fas fa-envelope"></i> Correo Electrónico</span> <?php if ($correo_vacio): ?><span class="mini-status-card">Sin asignar</span><button class="toggle-empty-card-btn" type="button" onclick="toggleCardVacioMapa('cardCorreoMapa', this)" title="Abrir/cerrar"><i class="fas fa-plus"></i></button><?php endif; ?> <button class="edit-card-btn" type="button" onclick="abrirModal('modalCorreo')"><i class="fas fa-pen"></i> Editar</button></div>
                        <div class="card-body">
                            <?php /* Cada dato con su botón "Copiar", para pegarlo directo al configurar el correo. */ ?>
                            <?php $correoCopiar = strtolower(trim((string)($usuario['correo'] ?? ''))); $claveCopiar = trim((string)($usuario['pass_correo'] ?? '')); ?>
                            <div class="data-row"><span class="data-label">Dirección:</span><span class="data-val"><?= h(strtolower(dato($usuario['correo'] ?? '', 'Sin asignar'))) ?><?php if ($correoCopiar !== ''): ?><button type="button" class="btn-copiar-dato" data-copiar="<?= h($correoCopiar) ?>" onclick="copiarDatoMapa(this)" title="Copiar la dirección" aria-label="Copiar la dirección"><i class="far fa-copy"></i></button><?php endif; ?></span></div>
                            <div class="data-row"><span class="data-label">Clave:</span><span class="data-val danger-text"><?= h(dato($usuario['pass_correo'] ?? '')) ?><?php if ($claveCopiar !== ''): ?><button type="button" class="btn-copiar-dato" data-copiar="<?= h($claveCopiar) ?>" onclick="copiarDatoMapa(this)" title="Copiar la clave" aria-label="Copiar la clave"><i class="far fa-copy"></i></button><?php endif; ?></span></div>
                        </div>
                    </div>

                    <div class="card card-remote <?= $remoto_vacio ? 'compact-empty is-collapsed' : '' ?>" id="cardRemotoMapa">
                        <div class="card-header"><span class="card-title-text"><i class="fas fa-network-wired"></i> Conexión Remota</span> <?php if ($remoto_vacio): ?><span class="mini-status-card">Sin asignar</span><button class="toggle-empty-card-btn" type="button" onclick="toggleCardVacioMapa('cardRemotoMapa', this)" title="Abrir/cerrar"><i class="fas fa-plus"></i></button><?php endif; ?> <button class="edit-card-btn" type="button" onclick="abrirModal('modalRemoto')"><i class="fas fa-pen"></i> Editar</button></div>
                        <div class="card-body">
                            <div class="data-row"><span class="data-label">Usuario RDP:</span><span class="data-val"><?= h(dato($usuario['usuario_remoto'] ?? '')) ?></span></div>
                            <div class="data-row"><span class="data-label">Servidor:</span><span class="data-val"><?= h(dato($usuario['servidor'] ?? '')) ?></span></div>
                            <div class="data-row"><span class="data-label">IP remoto:</span><span class="data-val"><?= h(dato($ip_remoto, 'N/A')) ?></span></div>
                            <div class="data-row"><span class="data-label">Clave RDP:</span><span class="data-val danger-text"><?= h(dato($usuario['clave_remoto'] ?? '')) ?></span></div>
                        </div>
                    </div>

                    <div class="card card-sap <?= $sap_vacio ? 'compact-empty is-collapsed' : '' ?>" id="cardSapMapa">
                        <div class="card-header"><span class="card-title-text"><i class="fas fa-cube"></i> SAP</span> <?php if ($sap_vacio): ?><span class="mini-status-card">Sin asignar</span><button class="toggle-empty-card-btn" type="button" onclick="toggleCardVacioMapa('cardSapMapa', this)" title="Abrir/cerrar"><i class="fas fa-plus"></i></button><?php endif; ?> <button class="edit-card-btn" type="button" onclick="abrirModal('modalSap')"><i class="fas fa-pen"></i> Editar</button></div>
                        <div class="card-body">
                            <div class="data-row"><span class="data-label">Usuario SAP:</span><span class="data-val"><?= h(dato($usuario['usuario_sap'] ?? '')) ?></span></div>
                            <div class="data-row"><span class="data-label">Clave SAP:</span><span class="data-val danger-text"><?= h(dato($usuario['clave_sap'] ?? '')) ?></span></div>
                        </div>
                    </div>

                    <div class="card card-cotizador <?= $cotizador_vacio ? 'compact-empty is-collapsed' : '' ?>" id="cardCotizadorMapa">
                        <div class="card-header"><span class="card-title-text"><i class="fas fa-file-invoice-dollar"></i> Cotizador</span> <?php if ($cotizador_vacio): ?><span class="mini-status-card">Sin asignar</span><button class="toggle-empty-card-btn" type="button" onclick="toggleCardVacioMapa('cardCotizadorMapa', this)" title="Abrir/cerrar"><i class="fas fa-plus"></i></button><?php endif; ?> <button class="edit-card-btn" type="button" onclick="abrirModal('modalCotizador')"><i class="fas fa-pen"></i> Editar</button></div>
                        <div class="card-body">
                            <div class="data-row"><span class="data-label">Cotizador:</span><span class="data-val"><?= h(dato($usuario['cotizador'] ?? '')) ?></span></div>
                            <div class="data-row"><span class="data-label">Clave Cotizador:</span><span class="data-val danger-text"><?= h(dato($usuario['clave_cotizador'] ?? '')) ?></span></div>
                        </div>
                    </div>
                </div>

                <?php /* Las compras van aparte, a la derecha: hay espacio y no son parte
                         del recorrido usuario → equipo → accesos, por eso sin flecha.
                         En pantallas angostas baja sola debajo de las otras. */ ?>
                <div class="column column-compras">
                    <?php /* Las compras que se le hicieron: las carpetas de Gestión de compras
                             que tienen a esta persona en "Corresponde a". */ ?>
                    <div class="card card-compras <?= $compras_vacio ? 'compact-empty is-collapsed' : '' ?>" id="cardComprasMapa">
                        <div class="card-header"><span class="card-title-text"><i class="fas fa-bag-shopping"></i> Compras</span>
                            <?php if ($compras_vacio): ?><span class="mini-status-card">Sin compras</span><button class="toggle-empty-card-btn" type="button" onclick="toggleCardVacioMapa('cardComprasMapa', this)" title="Abrir/cerrar"><i class="fas fa-plus"></i></button>
                            <?php else: ?><span class="mini-status-card compras-cuenta"><?= count($compras_usuario) ?></span><?php endif; ?>
                            <a class="edit-card-btn" href="gestion_compras.php" title="Ir a las carpetas de compras"><i class="fas fa-folder-open"></i> Carpetas</a>
                        </div>
                        <div class="card-body">
                            <?php if ($compras_vacio): ?>
                                <p class="compras-vacio">No tiene compras asignadas. Se asignan en <b>Gestión de compras → Carpetas</b>, eligiendo a la persona en «Corresponde a».</p>
                            <?php endif; ?>
                            <?php foreach ($compras_usuario as $cc): ?>
                                <div class="compra-mapa">
                                    <a class="compra-mapa-cab" href="gestion_compras.php?carpeta=<?= (int)$cc['id'] ?>" title="Abrir la carpeta">
                                        <i class="fas fa-folder"></i>
                                        <span class="compra-mapa-nombre"><b><?= h($cc['nombre']) ?></b>
                                            <small><?= (int)$cc['n_docs'] ?> <?= (int)$cc['n_docs'] === 1 ? 'documento' : 'documentos' ?> · <?= h(fechaMapa(substr((string)$cc['creado_en'], 0, 10), '')) ?></small></span>
                                        <i class="fas fa-chevron-right compra-mapa-ir"></i>
                                    </a>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div>

            <?php if ($puedeEditarMapa): ?>
            <div id="modalUsuario" class="modal-backdrop">
                <form class="modal-box" method="POST" onsubmit="return confirmarModal('¿Guardar datos del usuario?')">
                    <h3>Editar datos del usuario</h3>
                    <p class="modal-hint">Actualiza nombre, cargo, área, sucursal y estado. El guardado se hace por nombre actual para mantener la misma lógica del mapa.</p>
                    <input type="hidden" name="accion_mapa" value="guardar_usuario">
                    <input type="hidden" name="rut" value="<?= h($usuario['rut'] ?? '') ?>">
                    <input type="hidden" name="nombre_ref" value="<?= h($usuario['nombre'] ?? '') ?>">
                    <div class="modal-grid">
                        <div class="modal-field full"><label>Nombre</label><input name="nombre_usuario" value="<?= h($usuario['nombre'] ?? '') ?>"></div>
                        <div class="modal-field"><label>Cargo</label><select name="cargo">
                            <?php $cargoActualUser = trim((string)($usuario['cargo'] ?? '')); ?>
                            <option value="">— Seleccionar —</option>
                            <?php if ($cargoActualUser !== '' && !in_array($cargoActualUser, $cargos_opciones_mapa, true)): ?>
                                <option value="<?= h($cargoActualUser) ?>" selected><?= h($cargoActualUser) ?></option>
                            <?php endif; ?>
                            <?php foreach ($cargos_opciones_mapa as $c): ?>
                                <option value="<?= h($c) ?>" <?= opcionSeleccionadaMapa($cargoActualUser, $c) ?>><?= h($c) ?></option>
                            <?php endforeach; ?>
                        </select></div>
                        <div class="modal-field"><label>Área</label><select name="area">
                            <?php $areaActualUser = trim((string)($usuario['area'] ?? '')); ?>
                            <option value="">— Seleccionar —</option>
                            <?php if ($areaActualUser !== '' && !in_array($areaActualUser, $areas_opciones_mapa, true)): ?>
                                <option value="<?= h($areaActualUser) ?>" selected><?= h($areaActualUser) ?></option>
                            <?php endif; ?>
                            <?php foreach ($areas_opciones_mapa as $a): ?>
                                <option value="<?= h($a) ?>" <?= opcionSeleccionadaMapa($areaActualUser, $a) ?>><?= h($a) ?></option>
                            <?php endforeach; ?>
                        </select></div>
                        <div class="modal-field"><label>Sucursal</label><select name="sucursal">
                            <?php $sucursalActualUser = trim((string)($usuario['sucursal'] ?? '')); ?>
                            <option value="">— Seleccionar —</option>
                            <?php if ($sucursalActualUser !== '' && !in_array($sucursalActualUser, $sucursales_opciones_mapa, true)): ?>
                                <option value="<?= h($sucursalActualUser) ?>" selected><?= h($sucursalActualUser) ?></option>
                            <?php endif; ?>
                            <?php foreach ($sucursales_opciones_mapa as $s): ?>
                                <option value="<?= h($s) ?>" <?= opcionSeleccionadaMapa($sucursalActualUser, $s) ?>><?= h($s) ?></option>
                            <?php endforeach; ?>
                        </select></div>
                        <div class="modal-field"><label>Bloqueado</label><select name="bloqueado">
                            <?php $bloqActual = strtolower(trim((string)($usuario['bloqueado'] ?? 'No'))); ?>
                            <option value="No" <?= $bloqActual === 'si' ? '' : 'selected' ?>>No</option>
                            <option value="Si" <?= $bloqActual === 'si' ? 'selected' : '' ?>>Sí</option>
                        </select></div>
                    </div>
                    <div class="modal-actions"><button type="button" class="btn-modal cancel" onclick="cerrarModal('modalUsuario')">Cancelar</button><button class="btn-modal save">Guardar</button></div>
                </form>
            </div>

            <div id="modalMovil" class="modal-backdrop">
                <form class="modal-box" method="POST" onsubmit="return confirmarModal('¿Guardar teléfono/equipo móvil de este usuario?')">
                    <h3>Editar / asignar anexo y celular</h3>
                    <p class="modal-hint">Selecciona el anexo desde el maestro y registra el celular asociado al usuario.</p>
                    <input type="hidden" name="accion_mapa" value="guardar_movil">
                    <input type="hidden" name="rut" value="<?= h($usuario['rut'] ?? '') ?>">
                    <input type="hidden" name="nombre_ref" value="<?= h($usuario['nombre'] ?? '') ?>">
                    <input type="hidden" name="forzar_desasignar_movil" id="forzar_desasignar_movil" value="0">
                    <?php /* Se pone en 1 cuando el anexo elegido lo tenía otra persona y
                             se confirmó pasárselo a esta. */ ?>
                    <input type="hidden" name="forzar_reasignar_anexo" id="forzar_reasignar_anexo" value="0">
                    <div class="modal-grid">
                        <div class="modal-field full"><div class="section-subtitle sap-modal-title"><i class="fas fa-phone"></i> Anexo</div></div>
                        <div class="anexo-master-box">
                            <div class="anexo-master-title"><i class="fas fa-list"></i> Maestro de anexos telefónicos</div>
                            <div class="anexo-search-wrap">
                                <i class="fas fa-search"></i>
                                <input type="text" id="buscarAnexoMapa" class="anexo-search-input" placeholder="Buscar anexo, sucursal o persona..." onfocus="abrirListaAnexosMapa()" onclick="abrirListaAnexosMapa()" oninput="filtrarAnexosMapa()" autocomplete="off">
                            </div>
                            <div id="listaAnexosMapa" class="anexo-results">
                                <?php if (!$anexos_opciones_mapa): ?>
                                    <div class="anexo-empty">No hay anexos cargados en anexos_maestro. Primero importa el CSV.</div>
                                <?php else: ?>
                                    <?php foreach ($anexos_opciones_mapa as $aOpt): ?>
                                        <?php
                                            $anexoOpt = trim((string)($aOpt['anexo'] ?? ''));
                                            $sucursalOpt = trim((string)($aOpt['sucursal'] ?? ''));
                                            $nombreExcelOpt = trim((string)($aOpt['nombre_excel'] ?? ''));
                                            $asignadoSistemaOpt = trim((string)($aOpt['asignado_en_usuarios'] ?? ''));
                                            $estadoRealOpt = trim((string)($aOpt['estado_real'] ?? ''));
                                            $esActualOpt = (int)($aOpt['es_usuario_actual'] ?? 0) === 1;
                                            $compartidoOpt = $estadoRealOpt === 'COMPARTIDO';
                                            $usableOpt = ($estadoRealOpt === 'LIBRE' || $esActualOpt || $compartidoOpt);
                                            /* Igual que en la ficha de usuarios.php: si lo tiene alguien del
                                               sistema se dice quién; si no, solo "Ocupado". */
                                            if ($esActualOpt) {
                                                $porQueOpt = 'es el de esta persona';
                                            } elseif ($compartidoOpt) {
                                                $porQueOpt = 'Compartido' . ($asignadoSistemaOpt !== '' ? ' · lo usan ' . $asignadoSistemaOpt : ($nombreExcelOpt !== '' ? ' · ' . $nombreExcelOpt : ''));
                                            } elseif ($asignadoSistemaOpt !== '') {
                                                $porQueOpt = 'lo tiene ' . $asignadoSistemaOpt;
                                            } elseif (!$usableOpt) {
                                                $porQueOpt = 'Ocupado';
                                            } else {
                                                $porQueOpt = 'Disponible';
                                            }
                                            $metaOpt = ($sucursalOpt !== '' ? 'Sucursal: ' . $sucursalOpt : 'Sin sucursal') . ' · ' . $porQueOpt;
                                            $textoBuscarOpt = trim($anexoOpt . ' ' . $sucursalOpt . ' ' . $asignadoSistemaOpt . ' ' .
                                                              ($usableOpt ? 'disponible libre' : 'ocupado'));
                                            $pillOpt = $esActualOpt ? 'Actual' : ($compartidoOpt ? 'Compartido' : ($usableOpt ? 'Disponible' : 'Ocupado'));
                                            $claseP = $esActualOpt ? 'actual' : ($usableOpt ? 'libre' : 'ocupado');
                                            if ($esActualOpt) { $cuentaActualMapa = true; }
                                            elseif ($usableOpt) { $librescMapa = ($librescMapa ?? 0) + 1; }
                                            else { $ocupadoscMapa = ($ocupadoscMapa ?? 0) + 1; }
                                        ?>
                                        <button type="button"
                                            class="anexo-item <?= $usableOpt ? 'usable' : 'busy' ?>"
                                            data-search="<?= h(mb_strtolower($textoBuscarOpt, 'UTF-8')) ?>"
                                            data-anexo="<?= h($anexoOpt) ?>"
                                            data-mac="<?= h($aOpt['mac'] ?? '') ?>"
                                            data-usable="<?= $usableOpt ? '1' : '0' ?>"
                                            data-motivo="<?= h($porQueOpt) ?>"
                                            onclick="seleccionarAnexoMapa(this)">
                                            <span>
                                                <span class="anexo-title">Anexo <?= h($anexoOpt) ?><?= $sucursalOpt !== '' ? ' · ' . h($sucursalOpt) : '' ?></span>
                                                <span class="anexo-meta"><?= h($metaOpt) ?></span>
                                            </span>
                                            <span class="anexo-pill <?= $claseP ?>"><?= h($pillOpt) ?></span>
                                        </button>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </div>
                            <span class="anexo-master-help">En verde los <b><?= (int)($librescMapa ?? 0) ?> disponibles</b> y en rojo los <b><?= (int)($ocupadoscMapa ?? 0) ?> ocupados</b>, con el nombre de quién lo tiene. Si eliges uno ocupado, el sistema te pregunta antes de quitárselo a esa persona.</span>
                        </div>
                        <div class="modal-field"><label>Anexo</label><input id="mapa_anexo_movil" class="input-readonly-map" name="anexo" value="<?= h($usuario['anexo'] ?? '') ?>" readonly placeholder="Selecciona desde el maestro"></div>
                        <div class="modal-field"><label>Usuario</label><input id="mapa_persona_movil" class="input-readonly-map" value="<?= h($usuario['nombre'] ?? '') ?>" readonly></div>
                        <div class="modal-field full"><label>MAC anexo</label><input id="mapa_mac_celular" name="mac_celular" value="<?= h($usuario['mac_celular'] ?? '') ?>" placeholder="44:DB:26:XX:XX:XX"></div>
                        <div class="modal-field full"><div class="section-subtitle sap-modal-title cotizador"><i class="fas fa-mobile-screen-button"></i> Celular</div></div>
                        <div class="modal-field"><label>Número celular</label><input id="mapa_celular_movil" name="celular" value="<?= h($usuario['celular'] ?? '') ?>" placeholder="+56 9 1234 5678"></div>
                        <div class="modal-field"><label>Equipo / modelo</label><input id="mapa_modelo_celular" name="modelo_celular" value="<?= h($usuario['modelo_celular'] ?? '') ?>" placeholder="Ej: Samsung Galaxy A07"></div>
                        <div class="modal-field"><label>Fecha entrega</label><input id="mapa_fecha_entrega_celular" name="fecha_entrega_celular" type="date" value="<?= h(fechaInputMapa($usuario['fecha_entrega_celular'] ?? '')) ?>"></div>
                    </div>
                    <div class="modal-actions triple"><button type="button" class="btn-modal cancel" onclick="cerrarModal('modalMovil')">Cancelar</button><button type="button" class="btn-modal danger" onclick="desasignarMovilMapa(this.form)">Desasignar</button><button class="btn-modal save">Guardar</button></div>
                </form>
            </div>

            <div id="modalCorreo" class="modal-backdrop">
                <form class="modal-box" method="POST" onsubmit="return confirmarModal('¿Guardar correo?')">
                    <h3>Editar correo</h3><input type="hidden" name="accion_mapa" value="guardar_correo"><input type="hidden" name="rut" value="<?= h($usuario['rut'] ?? '') ?>"><input type="hidden" name="nombre_ref" value="<?= h($usuario['nombre'] ?? '') ?>">
                    <div class="modal-grid"><div class="modal-field full"><label>Correo</label><input name="correo" value="<?= h($usuario['correo'] ?? '') ?>"></div><div class="modal-field full"><label>Contraseña correo</label><input name="pass_correo" value="<?= h($usuario['pass_correo'] ?? '') ?>"></div></div>
                    <div class="modal-actions"><button type="button" class="btn-modal cancel" onclick="cerrarModal('modalCorreo')">Cancelar</button><button class="btn-modal save">Guardar</button></div>
                </form>
            </div>

            <div id="modalRemoto" class="modal-backdrop">
                <form class="modal-box" method="POST" onsubmit="return confirmarModal('¿Guardar conexión remota?')">
                    <h3>Editar / asignar conexión remota</h3>
                    <p class="modal-hint">Puedes seleccionar un remoto creado anteriormente o completar los datos manualmente. Al guardar quedará asociado a este usuario en el mapa.</p>
                    <input type="hidden" name="accion_mapa" value="guardar_remoto">
                    <input type="hidden" name="rut" value="<?= h($usuario['rut'] ?? '') ?>">
                    <input type="hidden" name="nombre_ref" value="<?= h($usuario['nombre'] ?? '') ?>">
                    <input type="hidden" name="forzar_desasignar_remoto" id="forzar_desasignar_remoto" value="0">
                    <div class="modal-grid">
                        <div class="selector-stock-box">
                            <label><i class="fas fa-box-open"></i> Seleccionar remoto creado / libre</label>
                            <select name="remoto_id_seleccionado" id="selectRemotoLibreMapa" onchange="aplicarRemotoLibreMapa()">
                                <option value="">— No seleccionar, escribir manualmente —</option>
                                <?php foreach ($remotos_opciones_mapa as $rOpt): ?>
                                    <?php
                                        $rid = trim((string)($rOpt['id'] ?? ''));
                                        $ru = trim((string)($rOpt['usuario'] ?? ''));
                                        $rs = trim((string)($rOpt['servidor'] ?? ''));
                                        $rip = trim((string)($rOpt['asignado_3'] ?? ''));
                                        $rclave = trim((string)($rOpt['clave_remoto'] ?? ''));
                                        $rasig = trim((string)($rOpt['asignado_1'] ?? ''));
                                        $label = trim(($ru !== '' ? $ru : 'Sin usuario RDP') . ' | ' . ($rs !== '' ? $rs : 'Sin servidor') . ' | ' . ($rip !== '' ? $rip : 'Sin IP'));
                                        $buscar = trim($ru . ' ' . $rs . ' ' . $rip);
                                    ?>
                                    <option value="<?= h($rid) ?>"
                                            data-usuario="<?= h($ru) ?>"
                                            data-servidor="<?= h($rs) ?>"
                                            data-ip="<?= h($rip) ?>"
                                            data-clave="<?= h($rclave) ?>"
                                            data-asignado="<?= h($rasig) ?>"
                                            data-usos="<?= h($rOpt['_usos_credencial'] ?? 1) ?>"
                                            data-search="<?= h($buscar) ?>"><?= h($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <div class="smart-credential-search" data-smart-select="selectRemotoLibreMapa">
                                <div class="smart-credential-input-wrap">
                                    <i class="fas fa-search"></i>
                                    <input type="text" id="buscarRemotoLibreMapa" class="smart-credential-input" placeholder="Buscar RDP por usuario remoto, servidor o IP..." autocomplete="off" oninput="renderSmartCredentialSelect('selectRemotoLibreMapa')" onfocus="renderSmartCredentialSelect('selectRemotoLibreMapa')">
                                    <button type="button" class="smart-credential-clear" onclick="limpiarSmartCredentialSelect('selectRemotoLibreMapa')">×</button>
                                </div>
                                <div class="smart-credential-list" id="lista_selectRemotoLibreMapa"></div>
                                <div class="smart-credential-selected" id="seleccion_selectRemotoLibreMapa"></div>
                            </div>
                            <span class="selector-stock-help">Selecciona el usuario RDP que quieres copiar a esta ficha. Si esa credencial ya la usa otra persona, no se le quitará: se reutiliza para este usuario.</span>
                            <div id="previewRemotoLibreMapa" class="selector-stock-preview"></div>
                        </div>
                        <div class="modal-field"><label>Usuario RDP</label><input id="mapa_usuario_remoto" name="usuario_remoto" value="<?= h($usuario['usuario_remoto'] ?? '') ?>"></div>
                        <div class="modal-field"><label>Servidor</label><input id="mapa_servidor" name="servidor" value="<?= h($usuario['servidor'] ?? '') ?>"></div>
                        <div class="modal-field full"><label>IP remoto</label><input id="mapa_ip_remoto" name="ip_remoto" value="<?= h($ip_remoto) ?>"></div>
                        <div class="modal-field full"><label>Clave RDP</label><input id="mapa_clave_remoto" name="clave_remoto" value="<?= h($usuario['clave_remoto'] ?? '') ?>"></div>
                    </div>
                    <div class="modal-actions triple">
                        <button type="button" class="btn-modal cancel" onclick="cerrarModal('modalRemoto')">Cancelar</button>
                        <button type="button" class="btn-modal danger" onclick="desasignarRemotoAsignadoMapa(this)">Desasignar</button>
                        <button class="btn-modal save">Guardar</button>
                    </div>
                </form>
            </div>

            <div id="modalSap" class="modal-backdrop">
                <form class="modal-box" method="POST" onsubmit="return confirmarModal('¿Guardar SAP?')">
                    <h3>Editar / asignar SAP</h3>
                    <p class="modal-hint">Selecciona una credencial SAP creada anteriormente o escribe los datos manualmente. Esto se guarda solo en la ficha del usuario.</p>
                    <input type="hidden" name="accion_mapa" value="guardar_sap">
                    <input type="hidden" name="rut" value="<?= h($usuario['rut'] ?? '') ?>">
                    <input type="hidden" name="nombre_ref" value="<?= h($usuario['nombre'] ?? '') ?>">
                    <input type="hidden" name="licencia_sap" id="mapa_licencia_sap" value="<?= h($usuario['licencia_sap'] ?? '') ?>">
                    <div class="modal-grid sap-modal-grid">
                        <div class="modal-field full"><div class="section-subtitle sap-modal-title"><i class="fas fa-cube"></i> SAP</div></div>
                        <div class="selector-stock-box">
                            <label><i class="fas fa-box-open"></i> Seleccionar SAP creado / libre</label>
                            <select name="sap_id_seleccionado" id="selectSapLibreMapa" onchange="aplicarSapLibreMapa()">
                                <option value="">— No seleccionar, escribir manualmente —</option>
                                <?php foreach ($sap_opciones_mapa as $sOpt): ?>
                                    <?php
                                        $sid = trim((string)($sOpt['id'] ?? ''));
                                        $su = trim((string)($sOpt['usuario_sap'] ?? ''));
                                        $sclave = trim((string)($sOpt['clave_sap'] ?? ''));
                                        $slic = trim((string)($sOpt['tipo_conexion'] ?? ''));
                                        $sasig = trim((string)($sOpt['asignado_1'] ?? ''));
                                        $labelSap = trim(($su !== '' ? $su : 'Sin usuario SAP') . ' | ' . ($slic !== '' ? $slic : 'Sin perfil'));
                                        $buscarSap = trim($su . ' ' . $slic);
                                    ?>
                                    <option value="<?= h($sid) ?>"
                                            data-usuario-sap="<?= h($su) ?>"
                                            data-clave-sap="<?= h($sclave) ?>"
                                            data-licencia-sap="<?= h($slic) ?>"
                                            data-asignado="<?= h($sasig) ?>"
                                            data-usos="<?= h($sOpt['_usos_credencial'] ?? 1) ?>"
                                            data-search="<?= h($buscarSap) ?>"><?= h($labelSap) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <div class="smart-credential-search" data-smart-select="selectSapLibreMapa">
                                <div class="smart-credential-input-wrap">
                                    <i class="fas fa-search"></i>
                                    <input type="text" id="buscarSapLibreMapa" class="smart-credential-input" placeholder="Buscar SAP por usuario o perfil..." autocomplete="off" oninput="renderSmartCredentialSelect('selectSapLibreMapa')" onfocus="renderSmartCredentialSelect('selectSapLibreMapa')">
                                    <button type="button" class="smart-credential-clear" onclick="limpiarSmartCredentialSelect('selectSapLibreMapa')">×</button>
                                </div>
                                <div class="smart-credential-list" id="lista_selectSapLibreMapa"></div>
                                <div class="smart-credential-selected" id="seleccion_selectSapLibreMapa"></div>
                            </div>
                            <span class="selector-stock-help">El SAP queda guardado en usuarios.usuario_sap y usuarios.clave_sap.</span>
                            <div id="previewSapLibreMapa" class="selector-stock-preview"></div>
                        </div>
                        <div class="modal-field"><label>Usuario SAP</label><input id="mapa_usuario_sap" name="usuario_sap" value="<?= h($usuario['usuario_sap'] ?? '') ?>"></div>
                        <div class="modal-field"><label>Clave SAP</label><input id="mapa_clave_sap" name="clave_sap" value="<?= h($usuario['clave_sap'] ?? '') ?>"></div>
                    </div>
                    <div class="modal-actions">
                        <button type="button" class="btn-modal cancel" onclick="cerrarModal('modalSap')">Cancelar</button>
                        <button class="btn-modal save">Guardar</button>
                    </div>
                </form>
            </div>

            <div id="modalCotizador" class="modal-backdrop">
                <form class="modal-box" method="POST" onsubmit="return confirmarModal('¿Guardar cotizador?')">
                    <h3>Editar / asignar cotizador</h3>
                    <p class="modal-hint">Selecciona un cotizador importado o escribe los datos manualmente. Esto se guarda solo en la ficha del usuario.</p>
                    <input type="hidden" name="accion_mapa" value="guardar_cotizador">
                    <input type="hidden" name="rut" value="<?= h($usuario['rut'] ?? '') ?>">
                    <input type="hidden" name="nombre_ref" value="<?= h($usuario['nombre'] ?? '') ?>">
                    <input type="hidden" name="cotizador_tabla_seleccionada" id="cotizador_tabla_seleccionada" value="">
                    <div class="modal-grid sap-modal-grid">
                        <div class="modal-field full"><div class="section-subtitle sap-modal-title cotizador"><i class="fas fa-file-invoice-dollar"></i> Cotizador</div></div>
                        <div class="selector-stock-box">
                            <label><i class="fas fa-box-open"></i> Seleccionar cotizador importado / creado</label>
                            <select name="cotizador_id_seleccionado" id="selectCotizadorLibreMapa" onchange="aplicarCotizadorLibreMapa()">
                                <option value="">— No seleccionar, escribir manualmente —</option>
                                <?php foreach ($cotizador_opciones_mapa as $cOpt): ?>
                                    <?php
                                        $cid = trim((string)($cOpt['id'] ?? ''));
                                        $ctabla = trim((string)($cOpt['_tabla_origen'] ?? ''));
                                        $cu = trim((string)($cOpt['cotizador'] ?? ($cOpt['usuario_cotizador'] ?? ($cOpt['usuario'] ?? ''))));
                                        $cclave = trim((string)($cOpt['clave_cotizador'] ?? ($cOpt['clave'] ?? '')));
                                        $casig = trim((string)($cOpt['asignado_a'] ?? ($cOpt['nombre_usuario'] ?? '')));
                                        $labelCot = trim(($cu !== '' ? $cu : 'Sin usuario cotizador'));
                                        $buscarCot = trim($cu);
                                    ?>
                                    <option value="<?= h($cid) ?>"
                                            data-tabla="<?= h($ctabla) ?>"
                                            data-cotizador="<?= h($cu) ?>"
                                            data-clave-cotizador="<?= h($cclave) ?>"
                                            data-asignado="<?= h($casig) ?>"
                                            data-search="<?= h($buscarCot) ?>"><?= h($labelCot) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <div class="smart-credential-search" data-smart-select="selectCotizadorLibreMapa">
                                <div class="smart-credential-input-wrap">
                                    <i class="fas fa-search"></i>
                                    <input type="text" id="buscarCotizadorLibreMapa" class="smart-credential-input" placeholder="Buscar cotizador por usuario..." autocomplete="off" oninput="renderSmartCredentialSelect('selectCotizadorLibreMapa')" onfocus="renderSmartCredentialSelect('selectCotizadorLibreMapa')">
                                    <button type="button" class="smart-credential-clear" onclick="limpiarSmartCredentialSelect('selectCotizadorLibreMapa')">×</button>
                                </div>
                                <div class="smart-credential-list" id="lista_selectCotizadorLibreMapa"></div>
                                <div class="smart-credential-selected" id="seleccion_selectCotizadorLibreMapa"></div>
                            </div>
                            <span class="selector-stock-help">Los cotizadores del listado se cargan desde la tabla cotizador_credenciales o cotizadores.</span>
                            <div id="previewCotizadorLibreMapa" class="selector-stock-preview"></div>
                        </div>
                        <div class="modal-field"><label>Cotizador</label><input id="mapa_cotizador" name="cotizador" value="<?= h($usuario['cotizador'] ?? '') ?>" placeholder="Ej: Cotizador web, GVentas1, Sí..."></div>
                        <div class="modal-field"><label>Clave cotizador</label><input id="mapa_clave_cotizador" name="clave_cotizador" value="<?= h($usuario['clave_cotizador'] ?? '') ?>"></div>
                        
                    </div>
                    <div class="modal-actions">
                        <button type="button" class="btn-modal cancel" onclick="cerrarModal('modalCotizador')">Cancelar</button>
                        <button class="btn-modal save">Guardar</button>
                    </div>
                </form>
            </div>

            <div id="modalImportCotizador" class="modal-backdrop">
                <form class="modal-box" method="POST" enctype="multipart/form-data" onsubmit="return confirmarModal('¿Importar CSV de cotizadores?')">
                    <h3>Importar cotizadores desde CSV</h3>
                    <p class="modal-hint">El archivo puede traer columnas como cotizador, clave_cotizador, asignado_a, sucursal, estado y observacion. Si no trae encabezados, se tomará la primera columna como cotizador y la segunda como clave.</p>
                    <input type="hidden" name="accion_mapa" value="importar_cotizador_csv">
                    <input type="hidden" name="rut" value="<?= h($usuario['rut'] ?? '') ?>">
                    <input type="hidden" name="nombre_ref" value="<?= h($usuario['nombre'] ?? '') ?>">
                    <div class="modal-grid">
                        <div class="modal-field full"><label>Archivo CSV</label><input type="file" name="csv_cotizador" id="csv_cotizador" accept=".csv,text/csv" required></div>
                        <div class="csv-import-note">
                            Formato recomendado: cotizador;clave_cotizador;asignado_a;sucursal;estado;observacion
                        </div>
                    </div>
                    <div class="modal-actions">
                        <button type="button" class="btn-modal cancel" onclick="cerrarModal('modalImportCotizador')">Cancelar</button>
                        <button class="btn-modal save"><i class="fas fa-upload"></i> Importar</button>
                    </div>
                </form>
            </div>

            <div id="modalPc" class="modal-backdrop">
                <form class="modal-box" method="POST" onsubmit="return confirmarSubmitPcMapa()">
                    <h3>Editar computador</h3>
                    <p class="modal-hint">Desde aquí puedes buscar un PC existente, editar el PC actual o crear un PC nuevo y asignarlo al usuario. No necesitas ir a registro_nuevo_usuarios.php para este caso.</p>
                    <input type="hidden" name="accion_mapa" id="accionPcMapa" value="guardar_pc">
                    <input type="hidden" name="rut" value="<?= h($usuario['rut'] ?? '') ?>">
                    <input type="hidden" name="nombre_ref" value="<?= h($usuario['nombre'] ?? '') ?>">
                    <input type="hidden" name="pc_existente_mac" id="pc_existente_mac" value="">
                    <input type="hidden" name="mac_actual" value="<?= h($usuario['mac_asig'] ?? '') ?>">
                    <input type="hidden" name="nombre_equipo_actual" value="<?= h($usuario['nombre_equipo'] ?? '') ?>">
                    <input type="hidden" name="volver_sucursal" value="<?= h($volver_sucursal) ?>">

                    <div class="pc-mode-tabs">
                        <button type="button" id="pcModoExistenteBtn" class="pc-mode-btn active" onclick="seleccionarModoPcMapa('existente')">
                            <b><i class="fas fa-magnifying-glass"></i> Usar PC existente</b>
                            <span>Busca otro equipo ya registrado y asígnalo al usuario.</span>
                        </button>
                        <button type="button" id="pcModoManualBtn" class="pc-mode-btn" onclick="usarManualPcMapa()">
                            <b><i class="fas fa-pen-to-square"></i> Editar / crear PC</b>
                            <span>Edita el PC actual o crea uno nuevo y asígnalo al usuario.</span>
                        </button>
                    </div>

                    <div class="pc-map-section existing active" id="pcSectionExistente">
                        <div class="pc-map-title"><i class="fas fa-magnifying-glass"></i> Buscar PC existente</div>
                        <p class="pc-map-help">Busca por nombre del PC, MAC, usuario asignado, sucursal o modelo. Haz clic en un resultado para asignarlo.</p>
                        <input type="text" class="pc-map-search" id="filtroPcMapa" placeholder="Ej: 13-HENRIQUEZ, 88-A4, Benjamin..." oninput="filtrarPcMapa()">
                        <div id="pcSeleccionadoMapa" class="pc-selected-box"></div>
                        <button type="button" class="pc-clear-selection" onclick="usarManualPcMapa()"><i class="fas fa-eraser"></i> Usar datos manuales</button>
                        <div id="resultadosPcMapa" class="pc-results"></div>
                    </div>

                    <div class="pc-map-section new" id="pcSectionManual">
                        <div class="pc-map-title"><i class="fas fa-circle-plus"></i> Editar PC actual / crear PC nuevo</div>
                        <div class="pc-current-box" id="pcActualBoxMapa">
                            <i class="fas fa-laptop"></i>
                            <span id="pcActualTextoMapa">PC actual cargado para edición.</span>
                        </div>
                        <div class="pc-new-helper">
                            <span><b>¿Le entregarás otro computador?</b></span>
                            <button type="button" onclick="prepararNuevoPcMapa()"><i class="fas fa-circle-plus"></i> Crear PC nuevo</button>
                        </div>
                        <div class="modal-grid">
                            <div class="modal-field full"><div class="section-subtitle">Identificación del equipo</div></div>
                            <div class="modal-field"><label>Tipo equipo</label><select name="tipo_equipo" id="pc_tipo_equipo">
                                <?php $tipoActualPc = trim((string)($usuario['tipo_equipo'] ?? '')); ?>
                                <option value="">— Seleccionar —</option>
                                <option value="PC" <?= $tipoActualPc === 'PC' ? 'selected' : '' ?>>PC</option>
                                <option value="Notebook" <?= $tipoActualPc === 'Notebook' ? 'selected' : '' ?>>Notebook</option>
                                <option value="Macbook" <?= $tipoActualPc === 'Macbook' ? 'selected' : '' ?>>Macbook</option>
                            </select></div>
                            <div class="modal-field"><label>Nombre equipo</label><input name="nombre_equipo" id="pc_nombre_equipo" value="<?= h($usuario['nombre_equipo'] ?? '') ?>" placeholder="13-HENRIQUEZ-NB"></div>
                            <div class="modal-field full"><label>MAC principal</label><input name="mac_asig" id="pc_mac_asig" value="<?= h($usuario['mac_asig'] ?? '') ?>" placeholder="88-A4-C2-F3-A5-F4" maxlength="17" oninput="formatearMacInput(this)" onpaste="setTimeout(()=>formatearMacInput(this),0)"></div>
                            <div class="modal-field"><label>Marca / modelo</label><input name="marca_modelo" id="pc_marca_modelo" value="<?= h($pc_marca_modelo) ?>" placeholder="Lenovo / Dell / HP"></div>
                            <div class="modal-field"><label>Número de serie</label><input name="numero_serie" id="pc_numero_serie" value="<?= h($pc_numero_serie) ?>" placeholder="S/N"></div>

                            <div class="modal-field full"><div class="section-subtitle">Hardware</div></div>
                            <div class="modal-field"><label>Procesador</label><input name="procesador" id="pc_procesador" value="<?= h($usuario['procesador'] ?? '') ?>" placeholder="i5 / i7 / Ryzen"></div>
                            <div class="modal-field"><label>Memoria RAM</label><input name="memoria" id="pc_memoria" value="<?= h($usuario['memoria'] ?? '') ?>" placeholder="8 / 16 / 20GB"></div>
                            <div class="modal-field"><label>Tipo disco</label><select name="tipo_disco" id="pc_tipo_disco">
                                <?php $discoActualPc = trim((string)$pc_tipo_disco); ?>
                                <option value="">— Seleccionar —</option>
                                <option value="SSD" <?= $discoActualPc === 'SSD' ? 'selected' : '' ?>>SSD</option>
                                <option value="HDD" <?= $discoActualPc === 'HDD' ? 'selected' : '' ?>>HDD</option>
                            </select></div>
                            <div class="modal-field"><label>Monitor</label><input name="monitor" id="pc_monitor" value="<?= h($usuario['monitor'] ?? '') ?>" placeholder="Ej: Monitor Samsung 24&quot; / Sin monitor"></div>

                            <div class="modal-field full"><div class="section-subtitle">Software y estado</div></div>
                            <div class="modal-field"><label>Sistema operativo</label><select name="windows" id="pc_windows">
                                <?php $winActualPc = trim((string)($usuario['windows'] ?? '')); ?>
                                <option value="">— Seleccionar —</option>
                                <option value="W10" <?= $winActualPc === 'W10' ? 'selected' : '' ?>>W10</option>
                                <option value="W11" <?= $winActualPc === 'W11' ? 'selected' : '' ?>>W11</option>
                            </select></div>
                            <div class="modal-field"><label>Key / licencia Windows</label><input name="nlicencia" id="pc_nlicencia" value="<?= h($pc_nlicencia) ?>" placeholder="XXXXX-XXXXX-XXXXX-XXXXX-XXXXX" maxlength="29" oninput="formatearKeyWindowsInput(this)" onpaste="setTimeout(()=>formatearKeyWindowsInput(this),0)"></div>
                            <div class="modal-field"><label>Tarjeta WiFi</label><select name="tarjeta_wifi" id="pc_tarjeta_wifi">
                                <?php $wifiActualPc = trim((string)$pc_tarjeta_wifi); ?>
                                <option value="">—</option><option value="Si" <?= $wifiActualPc === 'Si' ? 'selected' : '' ?>>Sí</option><option value="No" <?= $wifiActualPc === 'No' ? 'selected' : '' ?>>No</option>
                            </select></div>
                            <div class="modal-field"><label>Estado del PC</label><select name="estado_equipo" id="pc_estado_equipo">
                                <?php
                                    $estadoActualPc = trim((string)$pc_estado_equipo);
                                    if ($estadoActualPc === 'Equipo Nuevo') $estadoActualPc = 'PC nuevo';
                                    if ($estadoActualPc === 'Activo' || $estadoActualPc === 'Equipo Usado' || $estadoActualPc === 'Compra Masiva 2022' || $estadoActualPc === '') $estadoActualPc = 'PC usado';
                                ?>
                                <option value="PC nuevo" <?= $estadoActualPc === 'PC nuevo' ? 'selected' : '' ?>>PC nuevo</option>
                                <option value="PC usado" <?= $estadoActualPc === 'PC usado' ? 'selected' : '' ?>>PC usado</option>
                                <option value="Reasignado desde otro usuario" <?= $estadoActualPc === 'Reasignado desde otro usuario' ? 'selected' : '' ?>>Reasignado desde otro usuario</option>
                                <option value="En revisión" <?= $estadoActualPc === 'En revisión' ? 'selected' : '' ?>>En revisión</option>
                                <option value="Inactivo" <?= $estadoActualPc === 'Inactivo' ? 'selected' : '' ?>>Inactivo</option>
                            </select></div>
                            <div class="modal-field"><label>Fecha compra</label><input type="date" name="fecha_compra" id="pc_fecha_compra" value="<?= h($pc_fecha_compra) ?>"></div>
                        </div>
                    </div>

                    <div class="modal-actions pc-actions">
                        <button type="submit" class="btn-modal danger" onclick="document.getElementById('accionPcMapa').value='borrar_pc'; return confirm('¿Seguro que quieres desasignar el PC de este usuario? El equipo quedará libre en equipos.');"><i class="fas fa-unlink"></i> Desasignar PC</button>
                        <button type="button" class="btn-modal cancel" onclick="cerrarModal('modalPc')">Cancelar</button>
                        <button type="submit" class="btn-modal save" onclick="document.getElementById('accionPcMapa').value='guardar_pc';">Guardar</button>
                    </div>
                </form>
            </div>

            <script>
            window.equiposMapa = [
                <?php foreach ($equipos_opciones as $eq):
                    $macEq = trim((string)($eq['mac'] ?? ''));
                    $nombreEq = trim((string)($eq['nombre_equipo'] ?? ''));
                    $usuarioEq = trim((string)($eq['usuario_asignado'] ?? ''));
                    $sucursalEq = trim((string)($eq['sucursal_usuario'] ?? ''));
                    $areaEq = trim((string)($eq['area_usuario'] ?? ''));
                    $modeloEq = trim((string)($eq['marca_modelo'] ?? ''));
                    $tipoEq = trim((string)($eq['tipo_equipo'] ?? ''));
                    $winEq = trim((string)($eq['windows'] ?? ''));
                    $procEq = trim((string)($eq['procesador'] ?? ''));
                    $memEq = trim((string)($eq['memoria'] ?? ''));
                    $discoEq = trim((string)($eq['tipo_disco'] ?? ''));
                    $serieEq = trim((string)($eq['numero_serie'] ?? ''));
                    $wifiEq = trim((string)($eq['tarjeta_wifi'] ?? ''));
                    $estadoEq = trim((string)($eq['estado'] ?? ''));
                    $fechaEq = trim((string)($eq['fecha_compra'] ?? ''));
                    $nlicenciaEq = trim((string)($eq['nlicencia'] ?? ''));
                    $searchEq = trim($nombreEq . ' ' . $macEq . ' ' . $usuarioEq . ' ' . $sucursalEq . ' ' . $areaEq . ' ' . $modeloEq . ' ' . $tipoEq . ' ' . $serieEq . ' ' . $nlicenciaEq);
                ?>
                {
                    mac: <?= json_encode($macEq, JSON_UNESCAPED_UNICODE) ?>,
                    nombre: <?= json_encode($nombreEq, JSON_UNESCAPED_UNICODE) ?>,
                    usuario: <?= json_encode($usuarioEq, JSON_UNESCAPED_UNICODE) ?>,
                    sucursal: <?= json_encode($sucursalEq, JSON_UNESCAPED_UNICODE) ?>,
                    area: <?= json_encode($areaEq, JSON_UNESCAPED_UNICODE) ?>,
                    modelo: <?= json_encode($modeloEq, JSON_UNESCAPED_UNICODE) ?>,
                    tipo: <?= json_encode($tipoEq, JSON_UNESCAPED_UNICODE) ?>,
                    windows: <?= json_encode($winEq, JSON_UNESCAPED_UNICODE) ?>,
                    procesador: <?= json_encode($procEq, JSON_UNESCAPED_UNICODE) ?>,
                    memoria: <?= json_encode($memEq, JSON_UNESCAPED_UNICODE) ?>,
                    disco: <?= json_encode($discoEq, JSON_UNESCAPED_UNICODE) ?>,
                    serie: <?= json_encode($serieEq, JSON_UNESCAPED_UNICODE) ?>,
                    wifi: <?= json_encode($wifiEq, JSON_UNESCAPED_UNICODE) ?>,
                    estado: <?= json_encode($estadoEq, JSON_UNESCAPED_UNICODE) ?>,
                    fecha: <?= json_encode($fechaEq, JSON_UNESCAPED_UNICODE) ?>,
                    nlicencia: <?= json_encode($nlicenciaEq, JSON_UNESCAPED_UNICODE) ?>,
                    search: <?= json_encode($searchEq, JSON_UNESCAPED_UNICODE) ?>
                },
                <?php endforeach; ?>
            ];
            </script>

            <div id="modalImpresora" class="modal-backdrop">
                <form class="modal-box" method="POST">
                    <h3>Editar impresora asignada</h3>
                    <p class="modal-hint">Selecciona una impresora del maestro de impresoras. Se guardará en usuarios.impresora_asig para que aparezca en el mapa y en usuarios.php.</p>
                    <input type="hidden" name="accion_mapa" value="guardar_impresora">
                    <input type="hidden" name="rut" value="<?= h($usuario['rut'] ?? '') ?>">
                    <input type="hidden" name="nombre_ref" value="<?= h($usuario['nombre'] ?? '') ?>">
                    <div class="modal-grid">
                        <div class="modal-field full">
                            <label>Buscar impresora registrada</label>
                            <input type="text"
                                   id="filtroImpresoraMapa"
                                   class="impresora-search-input"
                                   placeholder="Ej: informatica, HH 201428, 10.100.1.24, serie..."
                                   autocomplete="off"
                                   oninput="filtrarImpresorasMapa()">
                            <div class="impresora-search-help">Escribe para filtrar y haz clic en la impresora que quieres asignar. Para quitar la actual, usa el botón rojo “Desasignar impresora”.</div>
                            <div id="impresoraSeleccionadaMapa" class="impresora-selected-box clear-selected">Acción seleccionada: Desasignar impresora</div>

                            <select name="impresora_id" id="selectImpresoraMapa" aria-hidden="true" tabindex="-1">
                                <option value="">DESASIGNAR_IMPRESORA</option>
                                <?php foreach ($impresoras_opciones as $impOpt): ?>
                                    <?php
                                        $selectedImp = '';
                                        $etiquetaImp = etiquetaImpresoraSelectMapa($impOpt);
                                        if ($impresora_bd && (string)($impresora_bd['id'] ?? '') === (string)($impOpt['id'] ?? '')) {
                                            $selectedImp = 'selected';
                                        }
                                    ?>
                                    <option value="<?= h($impOpt['id'] ?? '') ?>" data-search="<?= h(mb_strtolower($etiquetaImp, 'UTF-8')) ?>" <?= $selectedImp ?>><?= h($etiquetaImp) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <div id="resultadosImpresoraMapa" class="impresora-result-list"></div>
                        </div>
                    </div>
                    <div class="modal-actions"><button type="button" class="btn-modal cancel" onclick="cerrarModal('modalImpresora')">Cancelar</button><button class="btn-modal save">Guardar</button></div>
                </form>
            </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<script>
const puedeEditarMapa = <?= $puedeEditarMapa ? 'true' : 'false' ?>;
const searchInputs = Array.from(document.querySelectorAll('.map-search-input'));
let resultadosActualesMapa = [];

function escapeHtml(value) { return String(value || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;'); }
function getResultsBox(input) { const box = input.closest('.map-search-box'); return box ? box.querySelector('.results-box') : null; }
function cerrarResultadosMapa(){ document.querySelectorAll('.results-box').forEach(box=>{box.style.display='none';box.innerHTML='';}); }
function abrirMapaUsuario(rut){ if(!rut) return; window.location.href='mapa.php?rut='+encodeURIComponent(rut); }
function normalizarBusquedaMapa(txt){
    return String(txt || '')
        .toLowerCase()
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g,'')
        .replace(/ñ/g,'n')
        .replace(/z/g,'s')
        .replace(/[^a-z0-9]+/g,' ')
        .replace(/\s+/g,' ')
        .trim();
}

function textoUsuarioBusquedaMapa(u){
    return normalizarBusquedaMapa([
        u.nombre || '',
        u.rut || '',
        u.dv || '',
        u.correo || '',
        u.sucursal || '',
        u.cargo || '',
        u.area || ''
    ].join(' '));
}

function tokensBusquedaMapa(valor){
    return normalizarBusquedaMapa(valor).split(' ').filter(t => t.length >= 2);
}

function variantesBusquedaMapa(valor){
    const raw = String(valor || '').trim();
    const tokensOriginales = raw.split(/\s+/).filter(t => t.length >= 2);
    const variantes = new Set([raw]);

    tokensOriginales.forEach(t => {
        variantes.add(t);
        // Caso típico: el usuario escribe Cortes, pero en BD está Cortez.
        if(/s$/i.test(t)) variantes.add(t.replace(/s$/i, 'z'));
        if(/z$/i.test(t)) variantes.add(t.replace(/z$/i, 's'));
    });

    return Array.from(variantes).filter(v => v.trim().length >= 2).slice(0, 6);
}

function renderResultadosUsuariosMapa(res, lista){
    resultadosActualesMapa = lista;
    res.innerHTML = '';

    if(lista.length > 0){
        lista.forEach(u => {
            const rut = u.rut || '';
            const nombre = u.nombre || 'Sin nombre';
            const sucursal = u.sucursal || 'Sin sucursal';
            const cargo = u.cargo || 'Sin cargo';
            const d = document.createElement('div');
            d.className = 'item';
            d.innerHTML = `<div class="item-info"><b>${escapeHtml(nombre)}</b><small><i class="fas fa-map-marker-alt"></i> ${escapeHtml(sucursal)} · ${escapeHtml(cargo)}</small></div><span class="open-pill">Abrir</span>`;
            d.onclick = () => abrirMapaUsuario(rut);
            res.appendChild(d);
        });
        res.style.display = 'block';
        return;
    }

    res.innerHTML = '<div class="item no-action"><div class="item-info"><b>No se encontraron resultados</b><small>Prueba con otro nombre, apellido o RUT.</small></div></div>';
    res.style.display = 'block';
}

function buscarMapa(input){
    const valor = input.value.trim();
    const res = getResultsBox(input);
    searchInputs.forEach(other => { if(other !== input) other.value = input.value; });
    if(!res) return;
    if(valor.length < 2){ cerrarResultadosMapa(); return; }

    res.innerHTML = '<div class="item no-action"><div class="item-info"><b>Buscando usuario...</b><small>Espera un momento</small></div></div>';
    res.style.display = 'block';

    const tokens = tokensBusquedaMapa(valor);
    const consultas = variantesBusquedaMapa(valor);

    Promise.all(consultas.map(q =>
        fetch('api_buscar.php?q=' + encodeURIComponent(q), {cache:'no-store'})
            .then(r => r.json())
            .catch(() => [])
    )).then(respuestas => {
        const porRut = new Map();
        respuestas.flat().forEach(u => {
            if(!u || !u.rut) return;
            if(!porRut.has(String(u.rut))) porRut.set(String(u.rut), u);
        });

        let lista = Array.from(porRut.values());

        // Filtro inteligente: permite buscar "Juan Cortez" aunque el nombre sea
        // "Juan Manuel Cortez Urra", y también tolera Cortes/Cortez.
        const coincidenTodos = lista.filter(u => {
            const txt = textoUsuarioBusquedaMapa(u);
            return tokens.every(t => txt.includes(t));
        });

        if(coincidenTodos.length > 0) lista = coincidenTodos;

        lista.sort((a,b) => {
            const ta = textoUsuarioBusquedaMapa(a);
            const tb = textoUsuarioBusquedaMapa(b);
            const score = (txt) => tokens.reduce((acc,t) => acc + (txt.includes(t) ? 1 : 0), 0);
            return score(tb) - score(ta) || String(a.nombre || '').localeCompare(String(b.nombre || ''), 'es');
        });

        renderResultadosUsuariosMapa(res, lista.slice(0, 10));
    }).catch(() => {
        res.innerHTML = '<div class="item no-action"><div class="item-info"><b>Error al buscar</b><small>Revisa api_buscar.php o la conexión.</small></div></div>';
        res.style.display = 'block';
    });
}
searchInputs.forEach(input=>{input.addEventListener('input',function(){buscarMapa(this);});input.addEventListener('keydown',function(e){if(e.key==='Enter'){e.preventDefault();if(resultadosActualesMapa.length>0&&resultadosActualesMapa[0].rut){abrirMapaUsuario(resultadosActualesMapa[0].rut);}}});});
document.addEventListener('click',(e)=>{if(!e.target.closest('.map-search-box') && !e.target.closest('.modal-box') && !e.target.closest('.edit-card-btn')) cerrarResultadosMapa();});
function toggleCardVacioMapa(cardId, btn){
    const card = document.getElementById(cardId);
    if(!card) return;
    const collapsed = card.classList.toggle('is-collapsed');
    const icon = btn ? btn.querySelector('i') : null;
    if(icon){
        icon.classList.toggle('fa-plus', collapsed);
        icon.classList.toggle('fa-minus', !collapsed);
    }
}
/* Copiar un dato sin ventanas: el botón dice "Copiado" un momento y vuelve solo.
   En http (sin certificado) el portapapeles moderno no está, así que se usa el
   método antiguo con un campo escondido. */
function copiarDatoMapa(btn){
    const texto = String(btn.dataset.copiar || '');
    if(!texto) return;
    const listo = function(ok){
        const antes = btn.innerHTML;
        btn.innerHTML = ok ? '<i class="fas fa-check"></i>' : '<i class="fas fa-xmark"></i>';
        btn.title = ok ? 'Copiado' : 'No se pudo copiar';
        btn.classList.toggle('copiado', ok);
        setTimeout(function(){ btn.innerHTML = antes; btn.classList.remove('copiado'); }, 1500);
    };
    if(navigator.clipboard && window.isSecureContext){
        navigator.clipboard.writeText(texto).then(function(){ listo(true); }, function(){ listo(false); });
        return;
    }
    const temp = document.createElement('textarea');
    temp.value = texto; temp.setAttribute('readonly', ''); temp.style.position = 'fixed'; temp.style.left = '-9999px';
    document.body.appendChild(temp); temp.select();
    let ok = false;
    try { ok = document.execCommand('copy'); } catch(e) { ok = false; }
    document.body.removeChild(temp);
    listo(ok);
}
function copiarTexto(texto){texto=String(texto||'').trim(); if(!texto) return; if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(texto).then(()=>alert('Copiado'));return;} const temp=document.createElement('textarea'); temp.value=texto; temp.setAttribute('readonly',''); temp.style.position='fixed'; temp.style.left='-9999px'; document.body.appendChild(temp); temp.select(); try{document.execCommand('copy');alert('Copiado');}catch(e){alert('Copia manualmente: '+texto);} document.body.removeChild(temp);}
function abrirModal(id){
    if(!puedeEditarMapa) return;
    const el=document.getElementById(id);
    if(el) el.classList.add('show');
    if(id==='modalImpresora'){
        const filtro=document.getElementById('filtroImpresoraMapa');
        if(filtro){
            filtro.value='';
            actualizarCajaImpresoraSeleccionada();
            renderResultadosImpresoraMapa();
            setTimeout(()=>filtro.focus(),80);
        }
    }
    if(id==='modalPc'){
        limpiarSeleccionPcMapa(true);
        actualizarPcActualBoxMapa();

        const macActual = String(document.getElementById('pc_mac_asig')?.value || '').trim();
        const nombreActualPc = String(document.getElementById('pc_nombre_equipo')?.value || '').trim();

        // Si el usuario ya tiene PC, abrimos directo en modo manual para editar sus datos actuales.
        // Si no tiene PC, abrimos el buscador para asignar uno existente.
        if(macActual !== '' || nombreActualPc !== ''){
            seleccionarModoPcMapa('manual');
            const nombre=document.getElementById('pc_nombre_equipo');
            if(nombre) setTimeout(()=>nombre.focus(),80);
        } else {
            seleccionarModoPcMapa('existente');
            renderPcMapa();
            const filtroPc=document.getElementById('filtroPcMapa');
            if(filtroPc) setTimeout(()=>filtroPc.focus(),80);
        }
    }
    if(id==='modalRemoto'){
        cerrarSmartCredentialSelect('selectRemotoLibreMapa');
        const b=document.getElementById('buscarRemotoLibreMapa');
        if(b) setTimeout(()=>b.focus(),80);
    }
    if(id==='modalSap'){
        cerrarSmartCredentialSelect('selectSapLibreMapa');
        const b=document.getElementById('buscarSapLibreMapa');
        if(b) setTimeout(()=>b.focus(),80);
    }
    if(id==='modalCotizador'){
        cerrarSmartCredentialSelect('selectCotizadorLibreMapa');
        const b=document.getElementById('buscarCotizadorLibreMapa');
        if(b) setTimeout(()=>b.focus(),80);
    }
    if(id==='modalImportCotizador'){
        const f=document.getElementById('csv_cotizador');
        if(f) setTimeout(()=>f.focus(),80);
    }
}
function actualizarCajaImpresoraSeleccionada(){
    const select=document.getElementById('selectImpresoraMapa');
    const box=document.getElementById('impresoraSeleccionadaMapa');
    if(!select || !box) return;
    const opt=select.options[select.selectedIndex];
    
    if(select.value === ''){
        box.textContent='Acción seleccionada: Desasignar impresora';
        box.classList.add('clear-selected');
    } else {
        box.textContent='Impresora seleccionada: ' + (opt ? opt.textContent : '');
        box.classList.remove('clear-selected');
    }

}

function seleccionarImpresoraMapa(valor){
    const select=document.getElementById('selectImpresoraMapa');
    const filtro=document.getElementById('filtroImpresoraMapa');
    if(!select) return;
    select.value=String(valor || '');

    // Al hacer clic, dejamos visible lo elegido en el buscador para que sea claro.
    const opt=select.options[select.selectedIndex];
    if(filtro && opt && select.value !== '') filtro.value=opt.textContent.trim();
    if(filtro && select.value === '') filtro.value='';

    actualizarCajaImpresoraSeleccionada();
    renderResultadosImpresoraMapa();
}

function renderResultadosImpresoraMapa(){
    const filtro=document.getElementById('filtroImpresoraMapa');
    const select=document.getElementById('selectImpresoraMapa');
    const cont=document.getElementById('resultadosImpresoraMapa');
    if(!filtro || !select || !cont) return;

    const q=filtro.value.trim().toLowerCase();
    const opciones=Array.from(select.options).slice(1);
    const visibles=opciones.filter(opt=>{
        const texto=(opt.dataset.search || opt.textContent || '').toLowerCase();
        return q==='' || texto.includes(q);
    }).slice(0, 8);

    let html=`<button type="button" class="impresora-result-item clear ${select.value===''?'active':''}" onclick="seleccionarImpresoraMapa('')"><span class="impresora-result-title"><i class="fas fa-unlink"></i> Desasignar impresora</span><span class="impresora-result-meta">Quita la impresora actualmente asignada al usuario</span></button>`;

    if(visibles.length===0){
        html+=`<div class="impresora-result-item"><span class="impresora-result-title">No hay coincidencias</span><span class="impresora-result-meta">Prueba con otra sucursal, HH, IP o serie.</span></div>`;
    } else {
        visibles.forEach(opt=>{
            const active=String(select.value)===String(opt.value) ? 'active' : '';
            const texto=escapeHtml(opt.textContent || '');
            html+=`<button type="button" class="impresora-result-item ${active}" onclick="seleccionarImpresoraMapa('${escapeHtml(opt.value)}')"><span class="impresora-result-title">${texto}</span><span class="impresora-result-meta">Clic para usar esta impresora</span></button>`;
        });
    }
    cont.innerHTML=html;
}

function filtrarImpresorasMapa(){
    // Solo filtra la lista de tarjetas. NO selecciona automáticamente.
    // La impresora se asigna únicamente cuando haces clic en una tarjeta.
    renderResultadosImpresoraMapa();
}


function actualizarPcActualBoxMapa(){
    const box=document.getElementById('pcActualBoxMapa');
    const txt=document.getElementById('pcActualTextoMapa');
    if(!box || !txt) return;

    const nombre=String(document.getElementById('pc_nombre_equipo')?.value || '').trim();
    const mac=String(document.getElementById('pc_mac_asig')?.value || '').trim();
    const tipo=String(document.getElementById('pc_tipo_equipo')?.value || '').trim();
    const so=String(document.getElementById('pc_windows')?.value || '').trim();

    if(nombre==='' && mac===''){
        txt.textContent='Este usuario no tiene PC asignado todavía. Puedes buscar uno existente o registrar uno manualmente.';
        return;
    }

    const partes=[];
    if(nombre) partes.push(nombre);
    if(mac) partes.push('MAC ' + mac);
    if(tipo) partes.push(tipo);
    if(so) partes.push(so);
    txt.textContent='Editando PC actual: ' + partes.join(' · ');
}

function seleccionarModoPcMapa(modo){
    const btnExistente=document.getElementById('pcModoExistenteBtn');
    const btnManual=document.getElementById('pcModoManualBtn');
    const secExistente=document.getElementById('pcSectionExistente');
    const secManual=document.getElementById('pcSectionManual');
    if(btnExistente) btnExistente.classList.toggle('active', modo==='existente');
    if(btnManual) btnManual.classList.toggle('active', modo==='manual');
    if(secExistente) secExistente.classList.toggle('active', modo==='existente');
    if(secManual) secManual.classList.toggle('active', modo==='manual');
}

function usarManualPcMapa(){
    limpiarSeleccionPcMapa(false);
    actualizarPcActualBoxMapa();
    seleccionarModoPcMapa('manual');
    const nombre=document.getElementById('pc_nombre_equipo');
    if(nombre) setTimeout(()=>nombre.focus(),80);
}

function prepararNuevoPcMapa(){
    limpiarSeleccionPcMapa(true);
    seleccionarModoPcMapa('manual');

    [
        'pc_tipo_equipo',
        'pc_nombre_equipo',
        'pc_mac_asig',
        'pc_marca_modelo',
        'pc_numero_serie',
        'pc_windows',
        'pc_procesador',
        'pc_memoria',
        'pc_tipo_disco',
        'pc_monitor',
        'pc_tarjeta_wifi',
        'pc_fecha_compra',
        'pc_nlicencia'
    ].forEach(id => setCampoPc(id, ''));

    setCampoPc('pc_estado_equipo', 'PC nuevo');

    const txt=document.getElementById('pcActualTextoMapa');
    if(txt){
        txt.textContent='Nuevo PC para asignar.';
    }

    const nombre=document.getElementById('pc_nombre_equipo');
    if(nombre) setTimeout(()=>nombre.focus(),80);
}

function renderPcMapa(){
    const cont=document.getElementById('resultadosPcMapa');
    const filtro=document.getElementById('filtroPcMapa');
    if(!cont || !filtro) return;
    const q=filtro.value.trim().toLowerCase();
    const lista=(window.equiposMapa || []).filter(eq=>{
        const txt=String(eq.search || '').toLowerCase();
        return q==='' || txt.includes(q);
    }).slice(0, 8);

    if(lista.length===0){
        cont.innerHTML='<button type="button" class="pc-result-item" onclick="prepararNuevoPcMapa()"><span class="pc-result-title"><i class="fas fa-circle-plus"></i> No existe, crear PC nuevo</span><span class="pc-result-meta">Completa los datos del computador y al guardar quedará asignado a este usuario.</span></button>';
        return;
    }

    cont.innerHTML=lista.map(eq=>{
        const asignado=eq.usuario ? `Asignado a: ${escapeHtml(eq.usuario)}` : 'Libre / sin usuario asignado';
        const titulo=`${escapeHtml(eq.nombre || 'Sin nombre equipo')} · ${escapeHtml(eq.mac || 'Sin MAC')}`;
        const meta=`${asignado} · ${escapeHtml(eq.sucursal || 'Sin sucursal')} · ${escapeHtml(eq.tipo || 'Sin tipo')} · ${escapeHtml(eq.modelo || '')}`;
        return `<button type="button" class="pc-result-item" onclick="seleccionarPcMapa('${escapeHtml(eq.mac || '')}')"><span class="pc-result-title">${titulo}</span><span class="pc-result-meta">${meta}</span></button>`;
    }).join('');
}

function filtrarPcMapa(){
    seleccionarModoPcMapa('existente');
    limpiarSeleccionPcMapa(false);
    renderPcMapa();
}

function formatearKeyWindows(valor){
    let limpio = String(valor || '').toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 25);
    return limpio.match(/.{1,5}/g)?.join('-') || '';
}

function formatearKeyWindowsInput(input){
    if(!input) return;
    const cursorAlFinal = input.selectionStart === input.value.length;
    input.value = formatearKeyWindows(input.value);
    if(cursorAlFinal){
        input.setSelectionRange(input.value.length, input.value.length);
    }
}

function formatearMac(valor){
    const original = String(valor || '').toUpperCase().trim();
    if(original.startsWith('SIN-MAC')) return original;
    let limpio = original.replace(/[^A-F0-9]/g, '').slice(0, 12);
    return limpio.match(/.{1,2}/g)?.join('-') || '';
}

function formatearMacInput(input){
    if(!input) return;
    const cursorAlFinal = input.selectionStart === input.value.length;
    input.value = formatearMac(input.value);
    if(cursorAlFinal){
        input.setSelectionRange(input.value.length, input.value.length);
    }
}

function setCampoPc(id, valor){
    const el=document.getElementById(id);
    if(el){
        el.value = (id === 'pc_nlicencia') ? formatearKeyWindows(valor || '') : (id === 'pc_mac_asig' ? formatearMac(valor || '') : (valor || ''));
    }
}

function seleccionarPcMapa(mac){
    seleccionarModoPcMapa('existente');
    const eq=(window.equiposMapa || []).find(e=>String(e.mac || '')===String(mac || ''));
    if(!eq) return;
    setCampoPc('pc_existente_mac', eq.mac || '');
    setCampoPc('filtroPcMapa', `${eq.nombre || 'Sin nombre'} ${eq.mac ? '· ' + eq.mac : ''}`);
    setCampoPc('pc_tipo_equipo', eq.tipo || '');
    setCampoPc('pc_nombre_equipo', eq.nombre || '');
    setCampoPc('pc_mac_asig', eq.mac || '');
    setCampoPc('pc_marca_modelo', eq.modelo || '');
    setCampoPc('pc_numero_serie', eq.serie || '');
    setCampoPc('pc_windows', eq.windows || '');
    setCampoPc('pc_procesador', eq.procesador || '');
    setCampoPc('pc_memoria', eq.memoria || '');
    setCampoPc('pc_tipo_disco', eq.disco || '');
    setCampoPc('pc_tarjeta_wifi', eq.wifi || '');
    setCampoPc('pc_estado_equipo', normalizarEstadoPcMapa(eq.estado || 'PC usado'));
    setCampoPc('pc_fecha_compra', (eq.fecha && eq.fecha !== '0000-00-00') ? eq.fecha : '');
    setCampoPc('pc_nlicencia', eq.nlicencia || '');

    actualizarPcActualBoxMapa();

    const box=document.getElementById('pcSeleccionadoMapa');
    if(box){
        const asignado=eq.usuario ? `Actualmente asignado a ${escapeHtml(eq.usuario)}. Al guardar se desvinculará de esa persona.` : 'Actualmente libre o sin usuario asignado.';
        box.innerHTML=`PC seleccionado: <b>${escapeHtml(eq.nombre || 'Sin nombre')}</b> · ${escapeHtml(eq.mac || '')}<br>${asignado}`;
        box.classList.add('show');
    }
    renderPcMapa();
}

function limpiarSeleccionPcMapa(limpiarFiltro=true){
    const hidden=document.getElementById('pc_existente_mac');
    if(hidden) hidden.value='';
    const box=document.getElementById('pcSeleccionadoMapa');
    if(box){ box.classList.remove('show'); box.innerHTML=''; }
    if(limpiarFiltro){
        const filtro=document.getElementById('filtroPcMapa');
        if(filtro) filtro.value='';
        renderPcMapa();
    }
}

function setValorMapa(id, valor){
    const el=document.getElementById(id);
    if(el) el.value = valor || '';
}


function idsSmartCredential(selectId){
    const mapa={
        selectRemotoLibreMapa:'buscarRemotoLibreMapa',
        selectSapLibreMapa:'buscarSapLibreMapa',
        selectCotizadorLibreMapa:'buscarCotizadorLibreMapa'
    };
    return {
        input: mapa[selectId] || '',
        lista: 'lista_' + selectId,
        seleccion: 'seleccion_' + selectId
    };
}

function textoSmartCredential(opt){
    return String((opt && (opt.dataset.search || opt.textContent)) || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g,'');
}

function datosSmartCredential(selectId, opt){
    if(!opt) return {titulo:'Sin datos', meta:'', estado:'Libre', ocupado:false};
    if(!opt.value){
        return {titulo:'Escribir manualmente', meta:'No usar credencial creada. Completa los campos de abajo.', estado:'Manual', ocupado:false, manual:true};
    }

    if(selectId === 'selectRemotoLibreMapa'){
        const usuario = opt.dataset.usuario || 'Sin usuario RDP';
        const servidor = opt.dataset.servidor || 'Sin servidor';
        const ip = opt.dataset.ip || 'Sin IP';
        const usos = parseInt(opt.dataset.usos || '1', 10);
        const usoTxt = usos > 1 ? ' · Ya se usa en ' + usos + ' fichas' : '';
        return {
            titulo: usuario + ' · ' + servidor,
            meta: 'IP: ' + ip + usoTxt + ' · Se copiará a este usuario',
            estado: 'Usar',
            ocupado: false
        };
    }

    if(selectId === 'selectSapLibreMapa'){
        const usuario = opt.dataset.usuarioSap || 'Sin usuario SAP';
        const perfil = opt.dataset.licenciaSap || 'Sin perfil';
        const usos = parseInt(opt.dataset.usos || '1', 10);
        const usoTxt = usos > 1 ? 'Ya se usa en ' + usos + ' fichas · ' : '';
        return {
            titulo: usuario + ' · ' + perfil,
            meta: usoTxt + 'Se copiará a este usuario',
            estado: 'Usar',
            ocupado: false
        };
    }

    if(selectId === 'selectCotizadorLibreMapa'){
        const usuario = opt.dataset.cotizador || 'Sin usuario cotizador';
        return {
            titulo: usuario,
            meta: 'Se copiará a este usuario',
            estado: 'Usar',
            ocupado: false
        };
    }

    return {titulo: opt.textContent || 'Credencial', meta:'', estado:'', ocupado:false};
}

function renderSmartCredentialSelect(selectId){
    const select=document.getElementById(selectId);
    const ids=idsSmartCredential(selectId);
    const input=document.getElementById(ids.input);
    const lista=document.getElementById(ids.lista);
    if(!select || !input || !lista) return;

    const q=String(input.value || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g,'').trim();
    const opciones=Array.from(select.options);
    const manual=opciones.find(o=>!o.value) || null;

    lista.innerHTML='';

    // La lista queda cerrada por defecto y solo se abre al escribir.
    if(q === ''){
        lista.classList.remove('show');
        actualizarResumenSmartCredential(selectId);
        return;
    }

    const visibles=opciones.filter(o=>o.value && textoSmartCredential(o).includes(q)).slice(0, 10);

    if(manual){
        lista.appendChild(crearItemSmartCredential(selectId, manual));
    }

    if(visibles.length===0){
        const empty=document.createElement('div');
        empty.className='smart-credential-empty';
        empty.innerHTML='No hay coincidencias. Puedes escribir manualmente abajo.';
        lista.appendChild(empty);
    } else {
        visibles.forEach(opt=>lista.appendChild(crearItemSmartCredential(selectId,opt)));
    }

    lista.classList.add('show');
    actualizarResumenSmartCredential(selectId);
}

function cerrarSmartCredentialSelect(selectId){
    const ids=idsSmartCredential(selectId);
    const input=document.getElementById(ids.input);
    const lista=document.getElementById(ids.lista);
    if(input) input.value='';
    if(lista){
        lista.innerHTML='';
        lista.classList.remove('show');
    }
    actualizarResumenSmartCredential(selectId);
}

function crearItemSmartCredential(selectId,opt){
    const select=document.getElementById(selectId);
    const d=datosSmartCredential(selectId,opt);
    const btn=document.createElement('button');
    btn.type='button';
    btn.className='smart-credential-item' + (d.manual ? ' manual' : '') + (select && String(select.value)===String(opt.value) ? ' active' : '');
    btn.innerHTML=`
        <div>
            <span class="smart-credential-title">${escapeHtml(d.titulo)}</span>
            <span class="smart-credential-meta">${escapeHtml(d.meta)}</span>
        </div>
        <span class="smart-credential-pill ${d.ocupado ? 'busy' : ''}">${escapeHtml(d.estado)}</span>
    `;
    btn.onclick=()=>seleccionarSmartCredential(selectId,opt.value);
    return btn;
}

function seleccionarSmartCredential(selectId,value){
    const select=document.getElementById(selectId);
    const ids=idsSmartCredential(selectId);
    const input=document.getElementById(ids.input);
    if(!select) return;
    select.value=String(value || '');
    const opt=select.selectedOptions ? select.selectedOptions[0] : null;
    if(input){
        input.value = opt && opt.value ? datosSmartCredential(selectId,opt).titulo : '';
    }

    if(selectId==='selectRemotoLibreMapa') aplicarRemotoLibreMapa();
    if(selectId==='selectSapLibreMapa') aplicarSapLibreMapa();
    if(selectId==='selectCotizadorLibreMapa') aplicarCotizadorLibreMapa();

    const lista=document.getElementById(ids.lista);
    if(lista) lista.classList.remove('show');
    actualizarResumenSmartCredential(selectId);
}

function limpiarSmartCredentialSelect(selectId){
    const select=document.getElementById(selectId);
    const ids=idsSmartCredential(selectId);
    const input=document.getElementById(ids.input);
    const lista=document.getElementById(ids.lista);
    if(input) input.value='';
    if(select) select.value='';
    if(selectId==='selectRemotoLibreMapa') aplicarRemotoLibreMapa();
    if(selectId==='selectSapLibreMapa') aplicarSapLibreMapa();
    if(selectId==='selectCotizadorLibreMapa') aplicarCotizadorLibreMapa();
    if(lista){ lista.innerHTML=''; lista.classList.remove('show'); }
    actualizarResumenSmartCredential(selectId);
}

function actualizarResumenSmartCredential(selectId){
    const select=document.getElementById(selectId);
    const ids=idsSmartCredential(selectId);
    const box=document.getElementById(ids.seleccion);
    if(!select || !box) return;
    const opt=select.selectedOptions ? select.selectedOptions[0] : null;
    if(!opt || !opt.value){
        box.style.display='none';
        box.innerHTML='';
        return;
    }
    const d=datosSmartCredential(selectId,opt);
    box.innerHTML='<b>Seleccionado:</b> '+escapeHtml(d.titulo)+'<br>'+escapeHtml(d.meta);
    box.style.display='block';
}

function inicializarSmartCredentialSelects(){
    ['selectRemotoLibreMapa','selectSapLibreMapa','selectCotizadorLibreMapa'].forEach(id=>{
        const select=document.getElementById(id);
        if(select){
            renderSmartCredentialSelect(id);
        }
    });
}

function aplicarRemotoLibreMapa(){
    const sel=document.getElementById('selectRemotoLibreMapa');
    const opt=sel && sel.selectedOptions ? sel.selectedOptions[0] : null;
    const preview=document.getElementById('previewRemotoLibreMapa');
    if(!opt || !opt.value){ if(preview){preview.style.display='none'; preview.innerHTML='';} return; }
    setValorMapa('mapa_usuario_remoto', opt.dataset.usuario || '');
    setValorMapa('mapa_servidor', opt.dataset.servidor || '');
    setValorMapa('mapa_ip_remoto', opt.dataset.ip || '');
    setValorMapa('mapa_clave_remoto', opt.dataset.clave || '');
    if(preview){
        preview.innerHTML='<b>Remoto seleccionado:</b> '+escapeHtml(opt.dataset.usuario || 'Sin usuario')+' · '+escapeHtml(opt.dataset.servidor || 'Sin servidor')+'<br>IP: '+escapeHtml(opt.dataset.ip || 'Sin IP')+'<br>Se copiará a este usuario sin quitárselo a nadie.';
        preview.style.display='block';
    }
}

function limpiarRemotoAsignadoMapa(){
    setValorMapa('selectRemotoLibreMapa','');
    const buscador=document.getElementById('buscarRemotoLibreMapa');
    if(buscador) buscador.value='';
    setValorMapa('mapa_usuario_remoto','');
    setValorMapa('mapa_servidor','');
    setValorMapa('mapa_ip_remoto','');
    setValorMapa('mapa_clave_remoto','');
    const preview=document.getElementById('previewRemotoLibreMapa');
    if(preview){preview.style.display='none'; preview.innerHTML='';}
    if(typeof renderSmartCredentialSelect === 'function') renderSmartCredentialSelect('selectRemotoLibreMapa');
}

function desasignarRemotoAsignadoMapa(btn){
    if(!confirm('¿Desasignar la conexión remota solo de este usuario?\n\nNo se borrará la credencial del maestro y no se le quitará a otros usuarios.')) return false;
    limpiarRemotoAsignadoMapa();
    const flag=document.getElementById('forzar_desasignar_remoto');
    if(flag) flag.value='1';
    const form=btn ? btn.closest('form') : document.querySelector('#modalRemoto form');
    if(form) form.submit();
    return false;
}

function aplicarSapLibreMapa(){
    const sel=document.getElementById('selectSapLibreMapa');
    const opt=sel && sel.selectedOptions ? sel.selectedOptions[0] : null;
    const preview=document.getElementById('previewSapLibreMapa');
    if(!opt || !opt.value){ if(preview){preview.style.display='none'; preview.innerHTML='';} return; }
    setValorMapa('mapa_usuario_sap', opt.dataset.usuarioSap || '');
    setValorMapa('mapa_clave_sap', opt.dataset.claveSap || '');
    setValorMapa('mapa_licencia_sap', opt.dataset.licenciaSap || '');
    if(preview){
        preview.innerHTML='<b>SAP seleccionado:</b> '+escapeHtml(opt.dataset.usuarioSap || 'Sin usuario SAP')+'<br>Se copiará a este usuario sin quitárselo a nadie.';
        preview.style.display='block';
    }
}

function aplicarCotizadorLibreMapa(){
    const sel=document.getElementById('selectCotizadorLibreMapa');
    const opt=sel && sel.selectedOptions ? sel.selectedOptions[0] : null;
    const preview=document.getElementById('previewCotizadorLibreMapa');
    if(!opt || !opt.value){
        setValorMapa('cotizador_tabla_seleccionada','');
        if(preview){preview.style.display='none'; preview.innerHTML='';}
        return;
    }
    setValorMapa('cotizador_tabla_seleccionada', opt.dataset.tabla || '');
    setValorMapa('mapa_cotizador', opt.dataset.cotizador || '');
    setValorMapa('mapa_clave_cotizador', opt.dataset.claveCotizador || '');
    if(preview){
        const asignado=opt.dataset.asignado ? 'Actualmente asignado a: '+escapeHtml(opt.dataset.asignado) : 'Estado: Libre / sin asignar';
        preview.innerHTML='<b>Cotizador seleccionado:</b> '+escapeHtml(opt.dataset.cotizador || 'Sin usuario cotizador')+'<br>'+asignado;
        preview.style.display='block';
    }
}

function limpiarSapMapa(){
    if(confirm('¿Desasignar SAP de este usuario?')){
        setValorMapa('selectSapLibreMapa','');
        setValorMapa('mapa_usuario_sap','');
        setValorMapa('mapa_clave_sap','');
        setValorMapa('mapa_licencia_sap','');
        const p=document.getElementById('previewSapLibreMapa');
        if(p){p.style.display='none'; p.innerHTML='';}
    }
}

function limpiarCotizadorMapa(){
    if(confirm('¿Desasignar cotizador de este usuario?')){
        setValorMapa('selectCotizadorLibreMapa','');
        setValorMapa('cotizador_tabla_seleccionada','');
        setValorMapa('mapa_cotizador','');
        setValorMapa('mapa_clave_cotizador','');
        const p=document.getElementById('previewCotizadorLibreMapa');
        if(p){p.style.display='none'; p.innerHTML='';}
    }
}

function limpiarSapCotizadorMapa(){
    limpiarSapMapa();
    limpiarCotizadorMapa();
}


function abrirListaAnexosMapa(){
    const lista=document.getElementById('listaAnexosMapa');
    if(!lista) return;
    const items=Array.from(lista.querySelectorAll('.anexo-item'));
    items.forEach(item=>{ item.style.display='grid'; });
    const empty=lista.querySelector('.anexo-empty.dynamic');
    if(empty) empty.remove();
    lista.classList.add('show');
}

function filtrarAnexosMapa(){
    const q=(document.getElementById('buscarAnexoMapa')?.value || '').toLowerCase().trim();
    const lista=document.getElementById('listaAnexosMapa');
    if(!lista) return;
    const items=Array.from(lista.querySelectorAll('.anexo-item'));
    let visibles=0;

    // Si el campo está vacío, igual muestra el listado completo al hacer clic/focus.
    if(q === ''){
        abrirListaAnexosMapa();
        return;
    }

    items.forEach(item=>{
        const txt=(item.dataset.search || '').toLowerCase();
        const show=txt.includes(q);
        item.style.display=show ? 'grid' : 'none';
        if(show) visibles++;
    });

    let empty=lista.querySelector('.anexo-empty.dynamic');
    lista.classList.add('show');
    if(visibles===0 && !empty){
        empty=document.createElement('div');
        empty.className='anexo-empty dynamic';
        empty.textContent='No hay coincidencias para esa búsqueda.';
        lista.appendChild(empty);
    } else if(visibles>0 && empty){
        empty.remove();
    }
}

function seleccionarAnexoMapa(btn){
    if(!btn) return;

    /*
       Si el anexo lo tiene otra persona ya no se bloquea: se avisa de quién es y
       se pregunta si se le pasa a esta. Al aceptar queda marcado el campo
       escondido y el servidor se lo quita al anterior al guardar.
    */
    if(btn.dataset.usable !== '1'){
        const anexo = btn.dataset.anexo || '';
        const motivo = String(btn.dataset.motivo || '');
        const dueno = motivo.indexOf('lo tiene ') === 0 ? motivo.substring(9) : '';
        const persona = (document.getElementById('mapa_persona_movil')?.value || '').trim() || 'esta persona';

        const pregunta = dueno !== ''
            ? 'El anexo ' + anexo + ' lo tiene ' + dueno + '.\n\n¿Se lo quitas a ' + dueno + ' y se lo pasas a ' + persona + '?'
            : 'El anexo ' + anexo + ' figura ocupado.\n\n¿Se lo asignas igual a ' + persona + '?';
        if(!confirm(pregunta)) return;

        const flag = document.getElementById('forzar_reasignar_anexo');
        if(flag) flag.value = '1';
    }
    setValorMapa('mapa_anexo_movil', btn.dataset.anexo || '');
    const macActual=(document.getElementById('mapa_mac_celular')?.value || '').trim();
    if((btn.dataset.mac || '').trim() !== '' && macActual === ''){
        setValorMapa('mapa_mac_celular', btn.dataset.mac || '');
    }
    const buscador=document.getElementById('buscarAnexoMapa');
    const lista=document.getElementById('listaAnexosMapa');
    if(buscador) buscador.value='';
    if(lista) lista.classList.remove('show');
}

function desasignarMovilMapa(form){
    if(!form) return;
    if(!confirm('¿Desasignar el anexo y celular de este usuario? Se limpiará número, anexo, equipo, fecha y MAC anexo en usuarios.')) return;
    const flag=form.querySelector('[name="forzar_desasignar_movil"]') || document.getElementById('forzar_desasignar_movil');
    if(flag) flag.value='1';
    setValorMapa('mapa_celular_movil','');
    setValorMapa('mapa_anexo_movil','');
    setValorMapa('mapa_modelo_celular','');
    setValorMapa('mapa_fecha_entrega_celular','');
    setValorMapa('mapa_mac_celular','');
    form.submit();
}

function cerrarModal(id){const el=document.getElementById(id); if(el) el.classList.remove('show');}
function confirmarModal(msg){return confirm(msg || '¿Guardar cambios?');}
document.querySelectorAll('.modal-backdrop').forEach(m=>{m.addEventListener('click',e=>{if(e.target===m)m.classList.remove('show');});});
inicializarSmartCredentialSelects();
actualizarCajaImpresoraSeleccionada();
renderResultadosImpresoraMapa();
renderPcMapa();
formatearKeyWindowsInput(document.getElementById('pc_nlicencia'));
formatearMacInput(document.getElementById('pc_mac_asig'));

<?php if ($abrir_get === 'pc' && $usuario && $puedeEditarMapa): ?>
// Se llegó desde la vista de sucursal con ?abrir=pc: se abre directo el editor de PC.
abrirModal('modalPc');
<?php endif; ?>


setTimeout(()=>{
    const alerta=document.querySelector('.alerta-mapa');
    if(alerta){
        alerta.classList.add('hide');
        setTimeout(()=>alerta.remove(),300);
    }
},5000);


function confirmarSubmitPcMapa(){var acc=document.getElementById('accionPcMapa'); if(acc&&acc.value==='borrar_pc') return true; return confirm('¿Guardar computador y asignarlo a este usuario?');}
</script>
</body>
</html>
