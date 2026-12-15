<?php
/* REGISTRO_MODULOS_INDEPENDIENTES_FIX_REMOTOS_V3_2026_06_05: guarda remoto/SAP directamente en tabla remotos sin bloquear por detección de tabla. */
/* REGISTRO_MODULOS_INDEPENDIENTES_2026_06_05: permite guardar usuario completo o módulos independientes: PC libre, remoto/SAP, teléfono, correo o impresora sin exigir usuario/PC. */
/* REGISTRO_FIX_PC_LIBRE_KEY_WINDOWS_2026_06_03: permite guardar PC libre sin usuario, evita mac NULL y guarda key/licencia Windows en equipos.nlicencia. */
/* REGISTRO_MAC_KEY_AUTO_GUIONES_2026_06_03: formatea MAC y Key Windows automáticamente mientras se escribe. */
require 'conexion.php';
require 'auth.php';
require 'remoto_lib.php';   /* la clave del remoto es de la cuenta, no de la persona */
require 'anexos_estado.php';   /* la regla de ocupado/disponible de los anexos, una sola para todos */

if (isset($pdo) && $pdo instanceof PDO) {
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
}

function h($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

function limpio($v) {
    $v = trim((string)($v ?? ''));
    if (strtoupper($v) === 'NULL') return '';
    return $v;
}

function normalizarRut($rut) {
    $rut = trim((string)$rut);
    $rut = str_replace(['.', ' '], '', $rut);
    return $rut;
}

function normalizarMac($mac) {
    $mac = strtoupper(trim((string)$mac));
    $mac = preg_replace('/[^A-F0-9]/', '', $mac);
    if (strlen($mac) !== 12) return '';
    return implode('-', str_split($mac, 2));
}

function macKey($mac) {
    return strtoupper(preg_replace('/[^A-F0-9]/', '', (string)$mac));
}

function normalizarSucursalRegistro($sucursal) {
    $s = trim((string)$sucursal);
    $k = mb_strtolower($s, 'UTF-8');
    $k = str_replace(['á','é','í','ó','ú','ñ','ü'], ['a','e','i','o','u','n','u'], $k);
    $k = preg_replace('/\s+/', ' ', $k);

    if (in_array($k, ['santa rosa', 'santiago', 'casa matriz'], true)) return 'Casa Matriz';
    if (in_array($k, ['cd valle grande', 'centro de distribucion', 'centro distribucion', 'valle grande'], true)) return 'Valle Grande';
    if (in_array($k, ['sala de ventas', 'sala ventas'], true)) return 'Sala de Ventas';
    if (in_array($k, ['peru', 'perú'], true)) return 'Peru';
    if (in_array($k, ['uruguay'], true)) return 'Uruguay';
    if (in_array($k, ['externo'], true)) return 'Externo';
    if (in_array($k, ['grupo'], true)) return 'Grupo';
    return $s;
}

function fechaSql($fecha) {
    $fecha = trim((string)$fecha);
    if ($fecha === '' || strtoupper($fecha) === 'NULL' || $fecha === '0000-00-00') return null;
    $ts = strtotime($fecha);
    return $ts ? date('Y-m-d', $ts) : null;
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

function tablaExiste(PDO $pdo, $tabla) {
    $tabla = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$tabla);
    if ($tabla === '') return false;

    // Primero intenta con una consulta directa. Es más confiable cuando SHOW TABLES LIKE falla
    // por permisos, cotejamiento o nombre de base de datos.
    try {
        $pdo->query("SELECT 1 FROM `$tabla` LIMIT 1");
        return true;
    } catch (Throwable $e) {
        // sigue al segundo intento
    }

    try {
        $stmt = $pdo->prepare("SHOW TABLES LIKE ?");
        $stmt->execute([$tabla]);
        return (bool)$stmt->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

function filtrarColumnas(PDO $pdo, $tabla, array $datos) {
    $out = [];
    foreach ($datos as $c => $v) {
        if (columnaExiste($pdo, $tabla, $c)) $out[$c] = $v;
    }
    return $out;
}

function insertarFila(PDO $pdo, $tabla, array $datos) {
    $datosFiltrados = filtrarColumnas($pdo, $tabla, $datos);

    /*
       Respaldo para tu caso: si SHOW COLUMNS falla o devuelve vacío, no mostramos
       "No hay columnas válidas". Para usuarios usamos columnas reales que ya existen
       en tu BD y que se ven en phpMyAdmin: rut, dv, nombre, area, cargo, sucursal,
       bloqueado, correo, pass_correo, etc.
    */
    if (!$datosFiltrados && $tabla === 'usuarios') {
        $columnasSegurasUsuarios = [
            'rut','dv','nombre','area','cargo','sucursal','sexo','bloqueado',
            'f_desvinculado','fecha_ingreso','correo','pass_correo','anexo',
            'mac_celular','celular','modelo_celular','numero_fijo','modelo_telefono_fijo',
            'mac_asig','nombre_equipo','windows','procesador','memoria','tipo_equipo',
            'tarjeta_wifi','impresora_asig','usuario_remoto','servidor','clave_remoto',
            'usuario_sap','licencia_sap','clave_sap','cotizador','clave_cotizador','monitor','compartido'
        ];
        foreach ($columnasSegurasUsuarios as $c) {
            if (array_key_exists($c, $datos)) $datosFiltrados[$c] = $datos[$c];
        }
    }

    if (!$datosFiltrados && $tabla === 'equipos') {
        $columnasSegurasEquipos = [
            'mac','wifi','windows','nlicencia','memoria','procesador','tipo_disco',
            'nombre_equipo','usuario_asignado','sucursal_usuario','area_usuario',
            'fecha_asignacion','origen_asignacion','marca_modelo','tipo_equipo',
            'categoria','oc_sap','costo','fecha_compra','numero_serie','en_dominio',
            'impresora_asig','conexion_remota','estado_equipo','inactivo',
            'ultimo_formateo','ultima_mantencion'
        ];
        foreach ($columnasSegurasEquipos as $c) {
            if (array_key_exists($c, $datos)) $datosFiltrados[$c] = $datos[$c];
        }
    }

    if (!$datosFiltrados && $tabla === 'equipos') {
        $columnasSegurasEquipos = [
            'mac','wifi','windows','nlicencia','memoria','procesador','tipo_disco',
            'nombre_equipo','usuario_asignado','sucursal_usuario','area_usuario',
            'fecha_asignacion','origen_asignacion','marca_modelo','tipo_equipo',
            'categoria','oc_sap','costo','fecha_compra','numero_serie','en_dominio',
            'impresora_asig','conexion_remota','estado_equipo','inactivo',
            'ultimo_formateo','ultima_mantencion'
        ];
        foreach ($columnasSegurasEquipos as $c) {
            if (array_key_exists($c, $datos)) $datosFiltrados[$c] = $datos[$c];
        }
    }

    if (!$datosFiltrados && $tabla === 'remotos') {
        $columnasSegurasRemotos = [
            'usuario','servidor','tipo_conexion','usuario_sap','clave_remoto','clave_sap','asignado_1','asignado_2','asignado_3'
        ];
        foreach ($columnasSegurasRemotos as $c) {
            if (array_key_exists($c, $datos)) $datosFiltrados[$c] = $datos[$c];
        }
    }

    if (!$datosFiltrados && $tabla === 'escritorios_remotos') {
        $columnasSegurasEscritorios = [
            'rut_usuario','nombre_usuario','nombre_normalizado','sucursal','cargo','usuario_remoto','clave_remoto','servidor','ip_servidor','estado','observacion'
        ];
        foreach ($columnasSegurasEscritorios as $c) {
            if (array_key_exists($c, $datos)) $datosFiltrados[$c] = $datos[$c];
        }
    }

    if (!$datosFiltrados) {
        // No corta el flujo si realmente no hay nada que insertar.
        return false;
    }

    $cols = array_keys($datosFiltrados);
    $marks = array_fill(0, count($cols), '?');
    $sql = "INSERT INTO `$tabla` (`" . implode('`,`', $cols) . "`) VALUES (" . implode(',', $marks) . ")";
    try {
        $stmt = $pdo->prepare($sql);
        $ok = $stmt->execute(array_values($datosFiltrados));
        if (!$ok) {
            $err = $stmt->errorInfo();
            throw new Exception($err[2] ?? 'Error desconocido al insertar.');
        }
        return true;
    } catch (Throwable $e) {
        throw new Exception("Error SQL insertando en $tabla: " . $e->getMessage());
    }
}

function actualizarFila(PDO $pdo, $tabla, array $datos, $whereSql, array $whereParams) {
    $datosFiltrados = filtrarColumnas($pdo, $tabla, $datos);

    if (!$datosFiltrados && $tabla === 'usuarios') {
        $columnasSegurasUsuarios = [
            'rut','dv','nombre','area','cargo','sucursal','sexo','bloqueado',
            'f_desvinculado','fecha_ingreso','correo','pass_correo','anexo',
            'mac_celular','celular','modelo_celular','numero_fijo','modelo_telefono_fijo',
            'mac_asig','nombre_equipo','windows','procesador','memoria','tipo_equipo',
            'tarjeta_wifi','impresora_asig','usuario_remoto','servidor','clave_remoto',
            'usuario_sap','licencia_sap','clave_sap','cotizador','clave_cotizador','monitor','compartido'
        ];
        foreach ($columnasSegurasUsuarios as $c) {
            if (array_key_exists($c, $datos)) $datosFiltrados[$c] = $datos[$c];
        }
    }

    if (!$datosFiltrados && $tabla === 'remotos') {
        $columnasSegurasRemotos = [
            'usuario','servidor','tipo_conexion','usuario_sap','clave_remoto','clave_sap','asignado_1','asignado_2','asignado_3'
        ];
        foreach ($columnasSegurasRemotos as $c) {
            if (array_key_exists($c, $datos)) $datosFiltrados[$c] = $datos[$c];
        }
    }

    if (!$datosFiltrados && $tabla === 'escritorios_remotos') {
        $columnasSegurasEscritorios = [
            'rut_usuario','nombre_usuario','nombre_normalizado','sucursal','cargo','usuario_remoto','clave_remoto','servidor','ip_servidor','estado','observacion'
        ];
        foreach ($columnasSegurasEscritorios as $c) {
            if (array_key_exists($c, $datos)) $datosFiltrados[$c] = $datos[$c];
        }
    }

    if (!$datosFiltrados) {
        return false;
    }

    $sets = [];
    foreach (array_keys($datosFiltrados) as $c) $sets[] = "`$c` = ?";
    $sql = "UPDATE `$tabla` SET " . implode(', ', $sets) . " WHERE " . $whereSql;
    try {
        $stmt = $pdo->prepare($sql);
        $ok = $stmt->execute(array_merge(array_values($datosFiltrados), $whereParams));
        if (!$ok) {
            $err = $stmt->errorInfo();
            throw new Exception($err[2] ?? 'Error desconocido al actualizar.');
        }
        return true;
    } catch (Throwable $e) {
        throw new Exception("Error SQL actualizando $tabla: " . $e->getMessage());
    }
}

function generarRutProvisorio(PDO $pdo) {
    do {
        $rut = (string)random_int(99000000, 99999999);
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM usuarios WHERE rut = ?");
        $stmt->execute([$rut]);
        $existe = (int)$stmt->fetchColumn() > 0;
    } while ($existe);
    return [$rut, '0'];
}

function asegurarTablaTelefonosLibres(PDO $pdo) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS `telefonos_libres` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `anexo` VARCHAR(50) DEFAULT NULL,
        `mac_celular` VARCHAR(50) DEFAULT NULL,
        `celular` VARCHAR(100) DEFAULT NULL,
        `modelo_celular` VARCHAR(150) DEFAULT NULL,
        `numero_fijo` VARCHAR(100) DEFAULT NULL,
        `modelo_telefono_fijo` VARCHAR(150) DEFAULT NULL,
        `estado` VARCHAR(50) DEFAULT 'Libre',
        `asignado_a` VARCHAR(150) DEFAULT '',
        `fecha_registro` DATETIME DEFAULT CURRENT_TIMESTAMP,
        `actualizado_en` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY `idx_anexo` (`anexo`),
        KEY `idx_mac_celular` (`mac_celular`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function guardarTelefonoLibre(PDO $pdo, array $datos) {
    asegurarTablaTelefonosLibres($pdo);
    $anexo = trim((string)($datos['anexo'] ?? ''));
    $mac = trim((string)($datos['mac_celular'] ?? ''));
    $celular = trim((string)($datos['celular'] ?? ''));

    $id = false;
    if ($mac !== '') {
        $stmt = $pdo->prepare("SELECT id FROM telefonos_libres WHERE UPPER(REPLACE(REPLACE(REPLACE(mac_celular, ':', ''), '-', ''), ' ', '')) = UPPER(REPLACE(REPLACE(REPLACE(?, ':', ''), '-', ''), ' ', '')) LIMIT 1");
        $stmt->execute([$mac]);
        $id = $stmt->fetchColumn();
    }
    if (!$id && $anexo !== '') {
        $stmt = $pdo->prepare("SELECT id FROM telefonos_libres WHERE TRIM(anexo) = TRIM(?) LIMIT 1");
        $stmt->execute([$anexo]);
        $id = $stmt->fetchColumn();
    }
    if (!$id && $celular !== '') {
        $stmt = $pdo->prepare("SELECT id FROM telefonos_libres WHERE TRIM(celular) = TRIM(?) LIMIT 1");
        $stmt->execute([$celular]);
        $id = $stmt->fetchColumn();
    }

    if ($id) {
        actualizarFila($pdo, 'telefonos_libres', $datos, 'id = ?', [$id]);
    } else {
        insertarFila($pdo, 'telefonos_libres', $datos);
    }
}

function asegurarTablaCorreosLibres(PDO $pdo) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS `correos_libres` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `correo` VARCHAR(190) DEFAULT NULL,
        `pass_correo` VARCHAR(190) DEFAULT NULL,
        `estado` VARCHAR(50) DEFAULT 'Libre',
        `asignado_a` VARCHAR(150) DEFAULT '',
        `fecha_registro` DATETIME DEFAULT CURRENT_TIMESTAMP,
        `actualizado_en` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY `uniq_correo` (`correo`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function guardarCorreoLibre(PDO $pdo, array $datos) {
    asegurarTablaCorreosLibres($pdo);
    $correo = trim((string)($datos['correo'] ?? ''));
    if ($correo === '') {
        insertarFila($pdo, 'correos_libres', $datos);
        return;
    }
    $stmt = $pdo->prepare("SELECT id FROM correos_libres WHERE LOWER(TRIM(correo)) = LOWER(TRIM(?)) LIMIT 1");
    $stmt->execute([$correo]);
    $id = $stmt->fetchColumn();
    if ($id) {
        actualizarFila($pdo, 'correos_libres', $datos, 'id = ?', [$id]);
    } else {
        insertarFila($pdo, 'correos_libres', $datos);
    }
}

function asegurarTablaImpresorasLibres(PDO $pdo) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS `impresoras_asignaciones_libres` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `impresora_asig` TEXT NOT NULL,
        `estado` VARCHAR(50) DEFAULT 'Libre',
        `asignado_a` VARCHAR(150) DEFAULT '',
        `fecha_registro` DATETIME DEFAULT CURRENT_TIMESTAMP,
        `actualizado_en` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function guardarImpresoraLibre(PDO $pdo, $impresora_asig) {
    asegurarTablaImpresorasLibres($pdo);
    insertarFila($pdo, 'impresoras_asignaciones_libres', [
        'impresora_asig' => $impresora_asig,
        'estado' => 'Libre',
        'asignado_a' => ''
    ]);
}

function asegurarTablaRemotosRegistro(PDO $pdo) {
    // Tabla que lee remotos.php: SELECT * FROM remotos ORDER BY usuario ASC
    // Si no existe en la BD actual, se crea con las columnas que usa ese módulo.
    $pdo->exec("CREATE TABLE IF NOT EXISTS `remotos` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `usuario` VARCHAR(190) DEFAULT '',
        `servidor` VARCHAR(100) DEFAULT '',
        `tipo_conexion` VARCHAR(190) DEFAULT '',
        `usuario_sap` VARCHAR(190) DEFAULT '',
        `clave_remoto` VARCHAR(190) DEFAULT '',
        `clave_sap` VARCHAR(190) DEFAULT '',
        `asignado_1` VARCHAR(190) DEFAULT '',
        `asignado_2` VARCHAR(190) DEFAULT '',
        `asignado_3` VARCHAR(190) DEFAULT '',
        `fecha_registro` DATETIME DEFAULT CURRENT_TIMESTAMP,
        `actualizado_en` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY `idx_usuario` (`usuario`),
        KEY `idx_servidor` (`servidor`),
        KEY `idx_asignado_1` (`asignado_1`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function normalizarTextoRegistro($txt) {
    $txt = mb_strtolower(trim((string)$txt), 'UTF-8');
    $txt = str_replace(['á','é','í','ó','ú','ñ','ü'], ['a','e','i','o','u','n','u'], $txt);
    $txt = preg_replace('/[^a-z0-9 ]+/u', ' ', $txt);
    $txt = preg_replace('/\s+/', ' ', $txt);
    return trim($txt);
}

function guardarRemotoSapRegistro(PDO $pdo, array $datos) {
    /*
       IMPORTANTE:
       No bloqueamos el guardado con tablaExiste(), porque en algunos entornos
       SHOW TABLES / SELECT 1 puede fallar por permisos aunque la tabla exista
       y remotos.php la use correctamente.

       Aquí se intenta crear solo si no existe y luego se continúa directo con
       INSERT/UPDATE sobre remotos. Si realmente no existiera, MySQL devolverá
       el error exacto del INSERT/UPDATE.
    */
    try {
        asegurarTablaRemotosRegistro($pdo);
    } catch (Throwable $e) {
        // Si el usuario MySQL no tiene permiso CREATE, no pasa nada si la tabla ya existe.
    }

    $hayUsuario = !empty($datos['hayUsuario']);
    $nombre = limpio($datos['nombre'] ?? '');
    $rut = normalizarRut($datos['rut'] ?? '');
    $sucursal = limpio($datos['sucursal'] ?? '');
    $cargo = limpio($datos['cargo'] ?? '');
    $usuario_remoto = limpio($datos['usuario_remoto'] ?? '');
    $servidor = limpio($datos['servidor'] ?? '');
    $ip_remoto = limpio($datos['ip_remoto'] ?? '');
    $clave_remoto = limpio($datos['clave_remoto'] ?? '');
    $usuario_sap = limpio($datos['usuario_sap'] ?? '');
    $licencia_sap = limpio($datos['licencia_sap'] ?? '');
    $clave_sap = limpio($datos['clave_sap'] ?? '');

    $usuarioPrincipal = $usuario_remoto !== '' ? $usuario_remoto : $usuario_sap;
    if ($usuarioPrincipal === '') {
        throw new Exception('Para guardar remoto/SAP debes indicar al menos Usuario RDP o Usuario SAP.');
    }

    $remotoDatos = [
        'usuario' => $usuarioPrincipal,
        'servidor' => $servidor,
        'tipo_conexion' => $licencia_sap,
        'usuario_sap' => $usuario_sap,
        'clave_remoto' => $clave_remoto,
        'clave_sap' => $clave_sap,
        'asignado_1' => ($hayUsuario ? $nombre : ''),
        'asignado_2' => $sucursal,
        'asignado_3' => $ip_remoto
    ];

    $remId = false;

    // 1) Si el usuario ya existe, actualiza su fila de remoto/SAP.
    if ($hayUsuario && $nombre !== '') {
        $stmt = $pdo->prepare("SELECT id FROM remotos WHERE LOWER(TRIM(COALESCE(asignado_1, ''))) = LOWER(TRIM(?)) LIMIT 1");
        $stmt->execute([$nombre]);
        $remId = $stmt->fetchColumn();
    }

    // 2) Si es módulo libre, evita duplicar exactamente la misma credencial.
    if (!$remId && $usuarioPrincipal !== '' && $servidor !== '' && $ip_remoto !== '') {
        $stmt = $pdo->prepare("
            SELECT id
            FROM remotos
            WHERE LOWER(TRIM(COALESCE(usuario, ''))) = LOWER(TRIM(?))
              AND LOWER(TRIM(COALESCE(servidor, ''))) = LOWER(TRIM(?))
              AND LOWER(TRIM(COALESCE(asignado_3, ''))) = LOWER(TRIM(?))
            LIMIT 1
        ");
        $stmt->execute([$usuarioPrincipal, $servidor, $ip_remoto]);
        $remId = $stmt->fetchColumn();
    }

    // 3) Para SAP sin servidor/IP, evita duplicar el mismo usuario SAP libre.
    if (!$remId && $usuario_sap !== '' && $usuario_remoto === '' && $servidor === '' && $ip_remoto === '') {
        $stmt = $pdo->prepare("
            SELECT id
            FROM remotos
            WHERE LOWER(TRIM(COALESCE(usuario_sap, ''))) = LOWER(TRIM(?))
              AND TRIM(COALESCE(asignado_1, '')) = ''
            LIMIT 1
        ");
        $stmt->execute([$usuario_sap]);
        $remId = $stmt->fetchColumn();
    }

    if ($remId) {
        actualizarFila($pdo, 'remotos', $remotoDatos, 'id = ?', [$remId]);
    } else {
        insertarFila($pdo, 'remotos', $remotoDatos);
    }

    // Verificación obligatoria para evitar el falso "guardado" cuando no aparece en remotos.php.
    $params = [$usuarioPrincipal];
    $sqlVer = "SELECT COUNT(*) FROM remotos WHERE LOWER(TRIM(COALESCE(usuario, ''))) = LOWER(TRIM(?))";
    if ($servidor !== '') {
        $sqlVer .= " AND LOWER(TRIM(COALESCE(servidor, ''))) = LOWER(TRIM(?))";
        $params[] = $servidor;
    }
    if ($ip_remoto !== '') {
        $sqlVer .= " AND LOWER(TRIM(COALESCE(asignado_3, ''))) = LOWER(TRIM(?))";
        $params[] = $ip_remoto;
    }
    $stmtVer = $pdo->prepare($sqlVer);
    $stmtVer->execute($params);
    if ((int)$stmtVer->fetchColumn() <= 0) {
        throw new Exception('El remoto/SAP se intentó guardar, pero no se pudo verificar en la tabla remotos. Revisa si conexion.php apunta a la misma BD que phpMyAdmin.');
    }

    // También lo deja en el catálogo escritorios_remotos para que aparezca como credencial seleccionable en remotos.php.
    if (tablaExiste($pdo, 'escritorios_remotos')) {
        try {
            $catDatos = [
                'rut_usuario' => ($hayUsuario ? $rut : ''),
                'nombre_usuario' => ($hayUsuario ? $nombre : ''),
                'nombre_normalizado' => ($hayUsuario ? normalizarTextoRegistro($nombre) : ''),
                'sucursal' => $sucursal,
                'cargo' => $cargo,
                'usuario_remoto' => $usuarioPrincipal,
                'clave_remoto' => $clave_remoto,
                'servidor' => $servidor,
                'ip_servidor' => $ip_remoto,
                'estado' => ($hayUsuario ? 'activo' : 'libre'),
                'observacion' => ($hayUsuario ? 'Creado desde registro_nuevo_usuarios.php' : 'Libre creado desde registro_nuevo_usuarios.php')
            ];

            $catId = false;
            if ($usuarioPrincipal !== '' && $servidor !== '' && $ip_remoto !== '') {
                $stmtCat = $pdo->prepare("
                    SELECT id
                    FROM escritorios_remotos
                    WHERE LOWER(TRIM(COALESCE(usuario_remoto, ''))) = LOWER(TRIM(?))
                      AND LOWER(TRIM(COALESCE(servidor, ''))) = LOWER(TRIM(?))
                      AND LOWER(TRIM(COALESCE(ip_servidor, ''))) = LOWER(TRIM(?))
                    LIMIT 1
                ");
                $stmtCat->execute([$usuarioPrincipal, $servidor, $ip_remoto]);
                $catId = $stmtCat->fetchColumn();
            }
            if (!$catId && $usuarioPrincipal !== '' && $servidor !== '') {
                $stmtCat = $pdo->prepare("
                    SELECT id
                    FROM escritorios_remotos
                    WHERE LOWER(TRIM(COALESCE(usuario_remoto, ''))) = LOWER(TRIM(?))
                      AND LOWER(TRIM(COALESCE(servidor, ''))) = LOWER(TRIM(?))
                    LIMIT 1
                ");
                $stmtCat->execute([$usuarioPrincipal, $servidor]);
                $catId = $stmtCat->fetchColumn();
            }

            if ($catId) {
                actualizarFila($pdo, 'escritorios_remotos', $catDatos, 'id = ?', [$catId]);
            } else {
                insertarFila($pdo, 'escritorios_remotos', $catDatos);
            }
        } catch (Throwable $e) {
            // No bloquea el guardado principal en remotos.php si el catálogo tiene otra estructura.
        }
    }
}

$sucursales_opciones = [
    'Arica', 'Iquique', 'Antofagasta', 'Calama', 'Copiapo', 'La Serena', 'Salamanca',
    'Los Andes', 'Viña del mar', 'Casa Matriz', 'Sala de Ventas', 'Quilicura', 'Valle Grande',
    'Rancagua', 'Talca', 'Concepcion', 'Los Angeles', 'Temuco', 'Puerto Montt', 'Punta Arenas',
    'Peru', 'Uruguay', 'Externo', 'Grupo'
];

$areas_opciones = ['Cobranza','Comex','Compras','Contabilidad','Diseño','ECommerce','Externo','Facturacion','Fall Protection','General','Informatica','Logística','Marketing','Planificación','Recursos Humanos','Servicio Tecnico','Taller Corporativo','Ventas'];

$cargos_opciones = ['Administrativo','Asistente','Bodega','Externo','Gerente','Grupo','Jefe Bodega','Jefe Sucursal','Logística','Vendedor'];

$mensaje_ok = '';
$mensaje_error = '';

function hayValorRegistro($v) {
    $v = trim((string)($v ?? ''));
    return $v !== '' && strtoupper($v) !== 'NULL' && strtoupper($v) !== 'N/A';
}

function validarAnexoSeleccionadoRegistro(PDO $pdo, $anexo, $rutActual = '') {
    $anexo = limpio($anexo);
    if ($anexo === '') return;

    if (!tablaExiste($pdo, 'anexos_maestro')) {
        throw new Exception('Para asignar anexos debes cargar primero el maestro de anexos.');
    }

    $rutActual = normalizarRut($rutActual);

    asegurarColumnasAnexos($pdo);
    $stmt = $pdo->prepare("
        SELECT
            a.anexo,
            a.estado_excel,
            a.nombre_excel,
            COALESCE(a.compartido, 0) AS compartido,
            u.nombre AS asignado_en_usuarios,
            u.rut AS rut_usuario
        FROM anexos_maestro a
        LEFT JOIN usuarios u
            ON TRIM(u.anexo) COLLATE utf8mb4_general_ci = TRIM(a.anexo) COLLATE utf8mb4_general_ci
           AND (? = '' OR TRIM(COALESCE(u.rut, '')) <> TRIM(?))
        WHERE TRIM(a.anexo) COLLATE utf8mb4_general_ci = TRIM(?) COLLATE utf8mb4_general_ci
        LIMIT 1
    ");
    $stmt->execute([$rutActual, $rutActual, $anexo]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        throw new Exception('El anexo ' . $anexo . ' no existe en el maestro. Debes seleccionarlo desde el listado.');
    }

    /* Un compartido (recepción, puesto) lo usan varios: se le puede dar a una
       persona más aunque ya lo tengan otros. */
    if ((int)($row['compartido'] ?? 0) === 1) return;

    if (trim((string)($row['asignado_en_usuarios'] ?? '')) !== '') {
        throw new Exception('El anexo ' . $anexo . ' ya está asignado en usuarios a: ' . $row['asignado_en_usuarios'] . '.');
    }

    if (mb_strtoupper(trim((string)($row['estado_excel'] ?? '')), 'UTF-8') === 'OCUPADO') {
        $ref = trim((string)($row['nombre_excel'] ?? ''));
        throw new Exception('El anexo ' . $anexo . ' figura como ocupado en el maestro' . ($ref !== '' ? ' por: ' . $ref : '') . '.');
    }
}

/* =========================================================
   AJAX: GENERAR RUT PROVISORIO PARA COMPLETAR EN PANTALLA
   ========================================================= */
if (isset($_GET['action']) && $_GET['action'] === 'generar_rut_provisorio') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        [$rutProv, $dvProv] = generarRutProvisorio($pdo);
        echo json_encode([
            'ok' => true,
            'rut' => $rutProv,
            'dv' => $dvProv,
            'rut_visible' => number_format((int)$rutProv, 0, '', '.') . '-' . $dvProv
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'message' => 'No se pudo generar RUT provisorio.']);
    }
    exit;
}



/* =========================================================
   AJAX: BUSCAR EQUIPOS EN VIVO DESDE BD
   ========================================================= */
if (isset($_GET['action']) && $_GET['action'] === 'buscar_equipos_live') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $q = trim((string)($_GET['q'] ?? ''));
        $qLike = '%' . $q . '%';
        $cols = "id, mac, nombre_equipo, marca_modelo, windows, procesador, memoria, tipo_equipo, numero_serie, usuario_asignado, sucursal_usuario, area_usuario, tipo_disco, wifi, estado_equipo, fecha_compra, nlicencia";

        if ($q === '') {
            $stmt = $pdo->query("SELECT $cols FROM equipos ORDER BY nombre_equipo ASC, mac ASC LIMIT 80");
        } else {
            $stmt = $pdo->prepare("\n                SELECT $cols\n                FROM equipos\n                WHERE COALESCE(nombre_equipo,'') LIKE ?\n                   OR COALESCE(mac,'') LIKE ?\n                   OR REPLACE(REPLACE(REPLACE(COALESCE(mac,''), '-', ''), ':', ''), ' ', '') LIKE REPLACE(REPLACE(REPLACE(?, '-', ''), ':', ''), ' ', '')\n                   OR COALESCE(usuario_asignado,'') LIKE ?\n                   OR COALESCE(sucursal_usuario,'') LIKE ?\n                   OR COALESCE(area_usuario,'') LIKE ?\n                   OR COALESCE(marca_modelo,'') LIKE ?\n                   OR COALESCE(numero_serie,'') LIKE ?\n                   OR COALESCE(windows,'') LIKE ?\n                   OR COALESCE(procesador,'') LIKE ?\n                   OR COALESCE(memoria,'') LIKE ?\n                   OR COALESCE(tipo_equipo,'') LIKE ?\n                   OR COALESCE(nlicencia,'') LIKE ?\n                ORDER BY nombre_equipo ASC, mac ASC\n                LIMIT 80\n            ");
            $stmt->execute([$qLike,$qLike,$qLike,$qLike,$qLike,$qLike,$qLike,$qLike,$qLike,$qLike,$qLike,$qLike,$qLike]);
        }

        echo json_encode(['ok' => true, 'equipos' => $stmt->fetchAll(PDO::FETCH_ASSOC)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'equipos' => [], 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    exit;
}

/* Datos para selects */
$usuarios_activos = [];
try {
    $stmt = $pdo->query("SELECT rut, dv, nombre, area, cargo, sucursal, correo FROM usuarios WHERE nombre IS NOT NULL AND TRIM(nombre) <> '' AND (bloqueado IS NULL OR TRIM(bloqueado) = '' OR LOWER(TRIM(bloqueado)) IN ('no','0','activo')) ORDER BY nombre ASC");
    $usuarios_activos = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $usuarios_activos = []; }

$equipos_libres = [];
try {
    $stmt = $pdo->query("SELECT mac, nombre_equipo, marca_modelo, windows, procesador, memoria, tipo_equipo, numero_serie, usuario_asignado, tipo_disco, wifi, estado_equipo, fecha_compra, nlicencia FROM equipos ORDER BY nombre_equipo ASC, mac ASC");
    $equipos_libres = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $equipos_libres = []; }

$impresoras = [];
try {
    $stmt = $pdo->query("SELECT id, sucursal, ubicacion_fisica, tipo_uso, ip, hh, numero_serie FROM impresoras ORDER BY sucursal ASC, ubicacion_fisica ASC, hh ASC");
    $impresoras = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $impresoras = []; }

$anexos_disponibles = [];
try {
    /*
       Maestro de anexos:
       - anexos_maestro trae el catálogo completo del Excel.
       - usuarios.anexo manda sobre lo realmente asignado.
       - En pantalla se muestran TODOS: libres, ocupados por Excel y ocupados por usuarios.
       - Solo se permite USAR los que están LIBRES en Excel y no aparecen en usuarios.anexo,
         o los compartidos (recepciones y puestos), que los usan varios.
    */
    asegurarColumnasAnexos($pdo);
    $stmt = $pdo->query("
        SELECT
            a.id,
            a.anexo,
            a.estado_excel,
            a.nombre_excel,
            a.sucursal,
            a.mac,
            u.nombre AS asignado_en_usuarios,
            u.rut AS rut_usuario,
            CASE
                WHEN COALESCE(a.compartido, 0) = 1 THEN 'COMPARTIDO'
                WHEN u.nombre IS NOT NULL AND TRIM(u.nombre) <> '' THEN 'OCUPADO EN SISTEMA'
                WHEN UPPER(TRIM(a.estado_excel)) = 'OCUPADO' THEN 'OCUPADO SEGUN EXCEL'
                ELSE 'LIBRE PARA ASIGNAR'
            END AS estado_real
        FROM anexos_maestro a
        LEFT JOIN usuarios u
            ON TRIM(u.anexo) COLLATE utf8mb4_general_ci = TRIM(a.anexo) COLLATE utf8mb4_general_ci
        ORDER BY CAST(a.anexo AS UNSIGNED) ASC
    ");
    /* Un compartido lo tienen varios y el JOIN lo trae una vez por cada uno:
       queda una sola fila por anexo, con los nombres juntos. */
    $anexos_disponibles = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $filaAx) {
        $claveAx = trim((string)$filaAx['anexo']);
        if (!isset($anexos_disponibles[$claveAx])) { $anexos_disponibles[$claveAx] = $filaAx; continue; }
        $otroAx = trim((string)$filaAx['asignado_en_usuarios']);
        if ($otroAx !== '') $anexos_disponibles[$claveAx]['asignado_en_usuarios'] = trim($anexos_disponibles[$claveAx]['asignado_en_usuarios'] . ', ' . $otroAx, ', ');
    }
    $anexos_disponibles = array_values($anexos_disponibles);
} catch (Throwable $e) {
    $anexos_disponibles = [];
}

$anexos_total = count($anexos_disponibles);
$anexos_libres_total = 0;
$anexos_ocupados_total = 0;
foreach ($anexos_disponibles as $ax) {
    $estadoRealAx = strtoupper(trim((string)($ax['estado_real'] ?? '')));
    if ($estadoRealAx === 'LIBRE PARA ASIGNAR' || $estadoRealAx === 'COMPARTIDO') {
        $anexos_libres_total++;
    } else {
        $anexos_ocupados_total++;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $nombre = limpio($_POST['nombre'] ?? '');
        $hayUsuario = ($nombre !== '');

        $rutVisible = normalizarRut($_POST['rut_visible'] ?? '');
        $rut = normalizarRut($_POST['rut'] ?? '');
        $dv = strtoupper(limpio($_POST['dv'] ?? ''));

        if ($rut === '' && $rutVisible !== '') {
            $rutLimpio = strtoupper(preg_replace('/[^0-9K]/', '', $rutVisible));
            if (strlen($rutLimpio) > 1) {
                $rut = substr($rutLimpio, 0, -1);
                $dv = substr($rutLimpio, -1);
            }
        }

        if ($rut === '' && $hayUsuario) {
            [$rut, $dv] = generarRutProvisorio($pdo);
        }

        $area = limpio($_POST['area'] ?? '');
        $cargo = limpio($_POST['cargo'] ?? '');
        $sucursal = normalizarSucursalRegistro($_POST['sucursal'] ?? '');
        $bloqueado = limpio($_POST['bloqueado'] ?? 'No') ?: 'No';

        $correo = limpio($_POST['correo'] ?? '');
        $pass_correo = limpio($_POST['pass_correo'] ?? '');

        $anexo = limpio($_POST['anexo'] ?? '');
        $mac_celular = normalizarMac($_POST['mac_celular'] ?? '');
        $celular = limpio($_POST['celular'] ?? '');
        $modelo_celular = limpio($_POST['modelo_celular'] ?? '');
        $numero_fijo = limpio($_POST['numero_fijo'] ?? '');
        $modelo_telefono_fijo = limpio($_POST['modelo_telefono_fijo'] ?? '');

        $mac_pc = normalizarMac($_POST['mac_pc'] ?? '');
        $nombre_equipo = limpio($_POST['nombre_equipo'] ?? '');
        $marca_modelo = limpio($_POST['marca_modelo'] ?? '');
        $tipo_equipo = limpio($_POST['tipo_equipo'] ?? '');
        $numero_serie = limpio($_POST['numero_serie'] ?? '');
        $windows = limpio($_POST['windows'] ?? '');
        $procesador = limpio($_POST['procesador'] ?? '');
        $memoria = limpio($_POST['memoria'] ?? '');
        $tipo_disco = limpio($_POST['tipo_disco'] ?? '');
        $wifi = limpio($_POST['wifi'] ?? '');
        $estado_equipo = limpio($_POST['estado_equipo'] ?? 'PC usado');
        $fecha_compra_pc = fechaSql($_POST['fecha_compra_pc'] ?? '');
        $nlicencia = limpio($_POST['nlicencia'] ?? '');

        $impresora_asig = limpio($_POST['impresora_asig'] ?? '');

        $usuario_remoto = limpio($_POST['usuario_remoto'] ?? '');
        $servidor = limpio($_POST['servidor'] ?? '');
        $ip_remoto = limpio($_POST['ip_remoto'] ?? '');
        $clave_remoto = limpio($_POST['clave_remoto'] ?? '');
        $usuario_sap = limpio($_POST['usuario_sap'] ?? '');
        // La licencia SAP ya no se solicita en el formulario. Se deja disponible solo por compatibilidad con tablas antiguas.
        $licencia_sap = limpio($_POST['licencia_sap'] ?? '');
        $clave_sap = limpio($_POST['clave_sap'] ?? '');
        $cotizador = limpio($_POST['cotizador'] ?? '');
        $clave_cotizador = limpio($_POST['clave_cotizador'] ?? '');

        // Permite guardar por módulos.
        // Puede existir un PC libre sin usuario y también se puede dejar correo preparado
        // sin tener todavía el nombre real del usuario.
        $hayCorreoSolo = ($correo !== '' || $pass_correo !== '');
        $hayTelefonoSolo = ($anexo !== '' || $mac_celular !== '' || $celular !== '' || $modelo_celular !== '' || $numero_fijo !== '' || $modelo_telefono_fijo !== '');
        $hayPcSolo = ($mac_pc !== '' || $nombre_equipo !== '' || $marca_modelo !== '' || $tipo_equipo !== '' || $numero_serie !== '' || $windows !== '' || $nlicencia !== '' || $procesador !== '' || $memoria !== '' || $tipo_disco !== '' || $wifi !== '' || $fecha_compra_pc !== null);
        $hayImpresoraSolo = ($impresora_asig !== '');
        $hayRemotoSapSolo = ($usuario_remoto !== '' || $servidor !== '' || $ip_remoto !== '' || $clave_remoto !== '' || $usuario_sap !== '' || $licencia_sap !== '' || $clave_sap !== '' || $cotizador !== '' || $clave_cotizador !== '');

        /*
           ÚNICA RESTRICCIÓN:
           El correo no se puede guardar como módulo libre. Si escribes correo o clave,
           debe existir un usuario/nombre para que quede asignado en usuarios.
        */
        if (!$hayUsuario && $hayCorreoSolo) {
            throw new Exception('Para guardar un correo debes completar primero los datos del usuario. El correo no se guarda libre sin usuario.');
        }

        $hayAlgoParaGuardar = ($hayUsuario || $hayTelefonoSolo || $hayPcSolo || $hayImpresoraSolo || $hayRemotoSapSolo);

        if (!$hayAlgoParaGuardar) {
            throw new Exception('No se ingresaron datos para guardar. Puedes registrar usuario completo, PC libre, remoto/SAP, teléfono o impresora por separado.');
        }

        // El anexo no se escribe manualmente: debe venir desde el maestro y estar realmente libre.
        if ($anexo !== '') {
            validarAnexoSeleccionadoRegistro($pdo, $anexo, $rut);
        }

        // Si no hay nombre, NO se crea ficha provisoria en usuarios.
        // Cada módulo se guarda libre/no asignado en su propia tabla cuando corresponde.

        if ($hayUsuario) {
            $usuarioDatos = [
                'rut' => $rut,
                'dv' => $dv,
                'nombre' => $nombre,
                'area' => $area,
                'cargo' => $cargo,
                'sucursal' => $sucursal,
                'sexo' => '',
                'bloqueado' => $bloqueado,
                'f_desvinculado' => null,
                'fecha_ingreso' => null,
                'correo' => $correo,
                'pass_correo' => $pass_correo,
                'anexo' => $anexo,
                'mac_celular' => $mac_celular,
                'celular' => $celular,
                'modelo_celular' => $modelo_celular,
                'numero_fijo' => $numero_fijo,
                'modelo_telefono_fijo' => $modelo_telefono_fijo,
                'mac_asig' => $mac_pc,
                'nombre_equipo' => $nombre_equipo,
                'windows' => $windows,
                'procesador' => $procesador,
                'memoria' => $memoria,
                'tipo_equipo' => $tipo_equipo,
                'tarjeta_wifi' => $wifi,
                'impresora_asig' => $impresora_asig,
                'usuario_remoto' => $usuario_remoto,
                'servidor' => $servidor,
                'clave_remoto' => $clave_remoto,
                'usuario_sap' => $usuario_sap,
                'licencia_sap' => $licencia_sap,
                'clave_sap' => $clave_sap,
                'cotizador' => $cotizador,
                'clave_cotizador' => $clave_cotizador,
                'monitor' => '',
                'compartido' => ''
            ];

            $stmtExiste = $pdo->prepare("SELECT COUNT(*) FROM usuarios WHERE rut = ?");
            $stmtExiste->execute([$rut]);
            $existeUsuario = (int)$stmtExiste->fetchColumn() > 0;

            if ($existeUsuario) {
                actualizarFila($pdo, 'usuarios', $usuarioDatos, 'rut = ?', [$rut]);
            } else {
                insertarFila($pdo, 'usuarios', $usuarioDatos);
            }

            /* Refuerzo fuerte: vuelve a escribir todos los campos clave en usuarios.
               Así el mapa relacional, usuarios.php y firmas toman la misma información. */
            try {
                actualizarFila($pdo, 'usuarios', [
                    'nombre' => $nombre,
                    'area' => $area,
                    'cargo' => $cargo,
                    'sucursal' => $sucursal,
                    'bloqueado' => $bloqueado,
                    'correo' => $correo,
                    'pass_correo' => $pass_correo,
                    'anexo' => $anexo,
                    'mac_celular' => $mac_celular,
                    'celular' => $celular,
                    'modelo_celular' => $modelo_celular,
                    'numero_fijo' => $numero_fijo,
                    'modelo_telefono_fijo' => $modelo_telefono_fijo,
                    'mac_asig' => $mac_pc,
                    'nombre_equipo' => $nombre_equipo,
                    'windows' => $windows,
                    'procesador' => $procesador,
                    'memoria' => $memoria,
                    'tipo_equipo' => $tipo_equipo,
                    'tarjeta_wifi' => $wifi,
                    'impresora_asig' => $impresora_asig,
                    'usuario_remoto' => $usuario_remoto,
                    'servidor' => $servidor,
                    'clave_remoto' => $clave_remoto,
                    'usuario_sap' => $usuario_sap,
                    'licencia_sap' => $licencia_sap,
                    'clave_sap' => $clave_sap,
                    'cotizador' => $cotizador,
                    'clave_cotizador' => $clave_cotizador
                ], 'rut = ?', [$rut]);
            } catch (Throwable $e) {
                // No corta el alta si por alguna razón puntual falla el refuerzo.
            }

            /* La clave es de la CUENTA: si otra gente entra con la misma cuenta RDP, le
               queda igual a todos. El servidor y la IP NO se copian a propósito: la misma
               cuenta puede estar en terminal servers distintos y cada persona entra por el
               suyo (Talca03 la usan tres personas en TS2, TS3 y TS4). */
            sincronizarClaveRemota($pdo, $usuario_remoto, $clave_remoto, $servidor, $ip_remoto, $nombre);
            sincronizarCuentaSap($pdo, $usuario_sap, $clave_sap);

            /* Verificación real: si no quedó en la tabla usuarios, avisa en pantalla. */
            $stmtVerificaUsuario = $pdo->prepare("SELECT COUNT(*) FROM usuarios WHERE rut = ?");
            $stmtVerificaUsuario->execute([$rut]);
            if ((int)$stmtVerificaUsuario->fetchColumn() <= 0) {
                throw new Exception('No se pudo verificar el guardado del usuario en la tabla usuarios.');
            }

            /* El maestro de anexos queda al día con el que se le entregó, así el
               listado de usuarios y el mapa relacional dicen lo mismo. */
            sincronizarAnexos($pdo, [$anexo]);
        }

        /* Guardar/actualizar equipo solo si se ingresó PC.
           IMPORTANTE:
           - Permite guardar PC libre sin usuario.
           - Si se edita un PC existente SIN usuario en el formulario, conserva su asignación actual.
           - Si hay usuario cargado, el PC se asigna/reasigna a ese usuario.
           - Si el PC existe por MAC o por nombre_equipo, se actualiza.
           - Guarda también la Key/Licencia de Windows en equipos.nlicencia.
        */
        if ($mac_pc !== '' || $nombre_equipo !== '' || $marca_modelo !== '' || $tipo_equipo !== '' || $numero_serie !== '' || $windows !== '' || $nlicencia !== '' || $procesador !== '' || $memoria !== '' || $tipo_disco !== '' || $wifi !== '' || $fecha_compra_pc !== null) {
            $usuarioAnteriorPc = '';
            $macRealIngresada = ($mac_pc !== '');

            // La columna equipos.mac no permite NULL. Si no tienes MAC, generamos una provisoria.
            // Queda visible como SIN-MAC-XXXXXX para que después puedas editarla cuando tengas la real.
            if ($mac_pc === '') {
                $baseSinMac = $nombre_equipo !== '' ? $nombre_equipo : ('PC-' . date('YmdHis'));
                $mac_pc = 'SIN-MAC-' . strtoupper(substr(md5($baseSinMac . microtime(true)), 0, 8));
            }

            $macKeyPc = macKey($mac_pc);
            $eqId = false;
            $equipoActual = [];

            // 1) Busca primero si el PC ya existe por MAC.
            if ($macRealIngresada) {
                $stmtEq = $pdo->prepare("SELECT * FROM equipos WHERE UPPER(REPLACE(REPLACE(REPLACE(mac, ':', ''), '-', ''), ' ', '')) = ? LIMIT 1");
                $stmtEq->execute([$macKeyPc]);
                $equipoActual = $stmtEq->fetch(PDO::FETCH_ASSOC) ?: [];
                $eqId = $equipoActual['id'] ?? false;
            }

            // 2) Si no lo encontró por MAC, intenta por nombre del equipo.
            if (!$eqId && $nombre_equipo !== '') {
                $stmtEqNombre = $pdo->prepare("SELECT * FROM equipos WHERE LOWER(TRIM(nombre_equipo)) = LOWER(TRIM(?)) LIMIT 1");
                $stmtEqNombre->execute([$nombre_equipo]);
                $equipoActual = $stmtEqNombre->fetch(PDO::FETCH_ASSOC) ?: [];
                $eqId = $equipoActual['id'] ?? false;
            }

            $usuarioAnteriorPc = trim((string)($equipoActual['usuario_asignado'] ?? ''));

            /*
               Si se está registrando/editando un PC SIN usuario, NO se libera ni se cambia
               la asignación actual. Esto permite editar desde registro_nuevo_usuarios.php un PC
               aunque no sepas de quién es, y luego el mapa del usuario asignado mostrará los datos actualizados.
            */
            if ($hayUsuario && $macRealIngresada) {
                try {
                    /* Limpia cualquier usuario activo/inactivo que tenga la misma MAC, excepto el usuario actual. */
                    $pdo->prepare("
                        UPDATE usuarios
                        SET mac_asig='',
                            nombre_equipo='',
                            windows='',
                            procesador='',
                            memoria='',
                            tipo_equipo='',
                            tarjeta_wifi=''
                        WHERE UPPER(REPLACE(REPLACE(REPLACE(mac_asig, ':', ''), '-', ''), ' ', '')) = ?
                          AND rut <> ?
                    ")->execute([$macKeyPc, $rut]);

                    /* Si equipos decía que lo tenía otra persona, también limpia esa ficha por nombre. */
                    if ($usuarioAnteriorPc !== '' && mb_strtolower($usuarioAnteriorPc, 'UTF-8') !== mb_strtolower($nombre, 'UTF-8')) {
                        $pdo->prepare("
                            UPDATE usuarios
                            SET mac_asig='',
                                nombre_equipo='',
                                windows='',
                                procesador='',
                                memoria='',
                                tipo_equipo='',
                                tarjeta_wifi=''
                            WHERE LOWER(TRIM(nombre)) = LOWER(TRIM(?))
                        ")->execute([$usuarioAnteriorPc]);
                    }
                } catch (Throwable $e) {
                    // No bloquea el alta si la limpieza falla.
                }
            }

            if ($hayUsuario) {
                $usuarioAsignadoEquipo = $nombre;
                $sucursalEquipo = $sucursal;
                $areaEquipo = $area;
                $fechaAsignacionEquipo = date('Y-m-d');
                $origenAsignacionEquipo = 'Registro nuevo usuarios';
            } else {
                // Si no hay usuario en pantalla, conserva lo que ya tenía el PC.
                $usuarioAsignadoEquipo = trim((string)($equipoActual['usuario_asignado'] ?? ''));
                $sucursalEquipo = trim((string)($equipoActual['sucursal_usuario'] ?? ''));
                $areaEquipo = trim((string)($equipoActual['area_usuario'] ?? ''));
                $fechaAsignacionEquipo = $equipoActual['fecha_asignacion'] ?? null;
                $origenAsignacionEquipo = trim((string)($equipoActual['origen_asignacion'] ?? '')) ?: 'Edición PC desde registro';
            }

            $equipoDatos = [
                'mac' => $mac_pc,
                'wifi' => $wifi,
                'windows' => $windows,
                'memoria' => $memoria,
                'procesador' => $procesador,
                'tipo_disco' => $tipo_disco,
                'nombre_equipo' => $nombre_equipo,
                'usuario_asignado' => $usuarioAsignadoEquipo,
                'sucursal_usuario' => $sucursalEquipo,
                'area_usuario' => $areaEquipo,
                'fecha_asignacion' => $fechaAsignacionEquipo,
                'origen_asignacion' => $origenAsignacionEquipo,
                'marca_modelo' => $marca_modelo,
                'tipo_equipo' => $tipo_equipo,
                'numero_serie' => $numero_serie,
                'estado_equipo' => $estado_equipo,
                'inactivo' => ($estado_equipo === 'Inactivo' ? 'Y' : 'N'),
                'fecha_compra' => $fecha_compra_pc,
                'nlicencia' => $nlicencia,
                'categoria' => $equipoActual['categoria'] ?? 'Nuevo',
                'oc_sap' => $equipoActual['oc_sap'] ?? '',
                'costo' => $equipoActual['costo'] ?? 0,
                'en_dominio' => $equipoActual['en_dominio'] ?? '',
                'impresora_asig' => $impresora_asig,
                'conexion_remota' => $servidor,
                'ultimo_formateo' => $equipoActual['ultimo_formateo'] ?? null,
                'ultima_mantencion' => $equipoActual['ultima_mantencion'] ?? null
            ];

            if ($eqId) {
                actualizarFila($pdo, 'equipos', $equipoDatos, 'id = ?', [$eqId]);
            } else {
                insertarFila($pdo, 'equipos', $equipoDatos);

                // Guarda el ID recién creado para verificar y reforzar por ID, no solo por MAC/texto.
                $nuevoEqId = $pdo->lastInsertId();
                if ($nuevoEqId) {
                    $eqId = $nuevoEqId;
                } else {
                    // Respaldo por si el driver no devuelve lastInsertId.
                    try {
                        if ($mac_pc !== '') {
                            $stmtBuscaEqNuevo = $pdo->prepare("SELECT id FROM equipos WHERE TRIM(mac) = TRIM(?) OR UPPER(REPLACE(REPLACE(REPLACE(mac, ':', ''), '-', ''), ' ', '')) = ? ORDER BY id DESC LIMIT 1");
                            $stmtBuscaEqNuevo->execute([$mac_pc, $macKeyPc]);
                            $eqId = $stmtBuscaEqNuevo->fetchColumn() ?: $eqId;
                        }
                        if (!$eqId && $nombre_equipo !== '') {
                            $stmtBuscaEqNombreNuevo = $pdo->prepare("SELECT id FROM equipos WHERE LOWER(TRIM(nombre_equipo)) = LOWER(TRIM(?)) ORDER BY id DESC LIMIT 1");
                            $stmtBuscaEqNombreNuevo->execute([$nombre_equipo]);
                            $eqId = $stmtBuscaEqNombreNuevo->fetchColumn() ?: $eqId;
                        }
                    } catch (Throwable $e) {
                        // No bloquea; la verificación robusta sigue más abajo.
                    }
                }
            }

            /*
               Refuerzo de actualización del PC:
               En algunos casos el PC se encuentra por nombre o por MAC, pero ciertos campos
               técnicos como nlicencia pueden quedar sin refrescar si el UPDATE genérico no toma
               la columna por estructura/caché. Esta actualización directa asegura que la Key de
               Windows y los datos técnicos queden escritos en equipos, que es lo que luego lee mapa.php.
            */
            try {
                $setsRefPc = [];
                $paramsRefPc = [];
                $camposRefPc = [
                    'mac' => $mac_pc,
                    'nombre_equipo' => $nombre_equipo,
                    'marca_modelo' => $marca_modelo,
                    'tipo_equipo' => $tipo_equipo,
                    'numero_serie' => $numero_serie,
                    'windows' => $windows,
                    'nlicencia' => $nlicencia,
                    'procesador' => $procesador,
                    'memoria' => $memoria,
                    'tipo_disco' => $tipo_disco,
                    'wifi' => $wifi,
                    'estado_equipo' => $estado_equipo,
                    'fecha_compra' => $fecha_compra_pc
                ];

                foreach ($camposRefPc as $cRef => $vRef) {
                    if (columnaExiste($pdo, 'equipos', $cRef)) {
                        $setsRefPc[] = "`$cRef` = ?";
                        $paramsRefPc[] = $vRef;
                    }
                }

                if ($setsRefPc) {
                    if ($eqId) {
                        $paramsRefPc[] = $eqId;
                        $stmtRefPc = $pdo->prepare("UPDATE equipos SET " . implode(', ', $setsRefPc) . " WHERE id = ?");
                        $stmtRefPc->execute($paramsRefPc);
                    } elseif ($macRealIngresada) {
                        $paramsRefPc[] = $macKeyPc;
                        $stmtRefPc = $pdo->prepare("UPDATE equipos SET " . implode(', ', $setsRefPc) . " WHERE UPPER(REPLACE(REPLACE(REPLACE(mac, ':', ''), '-', ''), ' ', '')) = ?");
                        $stmtRefPc->execute($paramsRefPc);
                    } elseif ($nombre_equipo !== '') {
                        $paramsRefPc[] = $nombre_equipo;
                        $stmtRefPc = $pdo->prepare("UPDATE equipos SET " . implode(', ', $setsRefPc) . " WHERE LOWER(TRIM(nombre_equipo)) = LOWER(TRIM(?))");
                        $stmtRefPc->execute($paramsRefPc);
                    }
                }
            } catch (Throwable $e) {
                // No corta el flujo; la verificación de existencia sigue abajo.
            }

            /* Si hay usuario, asegura que quede con el PC asignado después de limpiar duplicados. */
            if ($hayUsuario) {
                actualizarFila($pdo, 'usuarios', [
                    'mac_asig' => $mac_pc,
                    'nombre_equipo' => $nombre_equipo,
                    'windows' => $windows,
                    'procesador' => $procesador,
                    'memoria' => $memoria,
                    'tipo_equipo' => $tipo_equipo,
                    'tarjeta_wifi' => $wifi
                ], 'rut = ?', [$rut]);
            } elseif ($usuarioAsignadoEquipo !== '') {
                /*
                   Si el PC ya estaba asignado a alguien y solo se editaron sus datos técnicos,
                   refresca esos datos en la ficha del usuario. No cambia dueño.
                */
                try {
                    $pdo->prepare("
                        UPDATE usuarios
                        SET mac_asig = ?,
                            nombre_equipo = ?,
                            windows = ?,
                            procesador = ?,
                            memoria = ?,
                            tipo_equipo = ?,
                            tarjeta_wifi = ?
                        WHERE LOWER(TRIM(nombre)) = LOWER(TRIM(?))
                    ")->execute([
                        $mac_pc,
                        $nombre_equipo,
                        $windows,
                        $procesador,
                        $memoria,
                        $tipo_equipo,
                        $wifi,
                        $usuarioAsignadoEquipo
                    ]);
                } catch (Throwable $e) {
                    // No bloquea la edición del PC si la ficha de usuario no coincide exactamente por nombre.
                }
            }

            /* Verificación real de guardado del PC.
               Antes se verificaba solo por MAC normalizada y podía dar falso error
               cuando el equipo fue encontrado por nombre, cuando la MAC quedó con otro
               formato o cuando el INSERT devolvió un ID válido. Ahora se verifica primero
               por ID y luego por MAC/nombre como respaldo. */
            $pcGuardadoOk = false;

            try {
                if (!empty($eqId)) {
                    $stmtVerPc = $pdo->prepare("SELECT COUNT(*) FROM equipos WHERE id = ?");
                    $stmtVerPc->execute([$eqId]);
                    $pcGuardadoOk = ((int)$stmtVerPc->fetchColumn() > 0);
                }

                if (!$pcGuardadoOk && $mac_pc !== '') {
                    $stmtVerPc = $pdo->prepare("
                        SELECT COUNT(*)
                        FROM equipos
                        WHERE TRIM(mac) = TRIM(?)
                           OR UPPER(REPLACE(REPLACE(REPLACE(mac, ':', ''), '-', ''), ' ', '')) = ?
                    ");
                    $stmtVerPc->execute([$mac_pc, $macKeyPc]);
                    $pcGuardadoOk = ((int)$stmtVerPc->fetchColumn() > 0);
                }

                if (!$pcGuardadoOk && $nombre_equipo !== '') {
                    $stmtVerPc = $pdo->prepare("SELECT COUNT(*) FROM equipos WHERE LOWER(TRIM(nombre_equipo)) = LOWER(TRIM(?))");
                    $stmtVerPc->execute([$nombre_equipo]);
                    $pcGuardadoOk = ((int)$stmtVerPc->fetchColumn() > 0);
                }
            } catch (Throwable $e) {
                $pcGuardadoOk = false;
            }

            if (!$pcGuardadoOk) {
                throw new Exception('No se pudo verificar el guardado del PC en la tabla equipos. Revisa que la MAC o el nombre del equipo existan en equipos.');
            }
        }

        /* Guardar remoto/SAP si hay datos.
           CORRECCIÓN:
           - Siempre guarda en tabla remotos, que es la que lee remotos.php.
           - Si no hay usuario, queda libre/sin asignar.
           - Además intenta dejarlo en escritorios_remotos como catálogo seleccionable.
           - Si algo no se guarda realmente, muestra error y no un falso OK.
        */
        $hayRemoto = ($usuario_remoto !== '' || $servidor !== '' || $ip_remoto !== '' || $clave_remoto !== '' || $usuario_sap !== '' || $licencia_sap !== '' || $clave_sap !== '');
        if ($hayRemoto) {
            guardarRemotoSapRegistro($pdo, [
                'hayUsuario' => $hayUsuario,
                'rut' => $rut,
                'nombre' => $nombre,
                'sucursal' => $sucursal,
                'cargo' => $cargo,
                'usuario_remoto' => $usuario_remoto,
                'servidor' => $servidor,
                'ip_remoto' => $ip_remoto,
                'clave_remoto' => $clave_remoto,
                'usuario_sap' => $usuario_sap,
                'licencia_sap' => $licencia_sap,
                'clave_sap' => $clave_sap
            ]);
        }

        /* Guardar teléfono libre si se ingresó teléfono/anexo sin usuario. */
        if (!$hayUsuario && $hayTelefonoSolo) {
            guardarTelefonoLibre($pdo, [
                'anexo' => $anexo,
                'mac_celular' => $mac_celular,
                'celular' => $celular,
                'modelo_celular' => $modelo_celular,
                'numero_fijo' => $numero_fijo,
                'modelo_telefono_fijo' => $modelo_telefono_fijo,
                'estado' => 'Libre',
                'asignado_a' => ''
            ]);
        }

        /* El correo no se guarda libre: debe estar asociado a un usuario. */

        /* Guardar una impresora seleccionada sin usuario como asignación libre/referencia. */
        if (!$hayUsuario && $hayImpresoraSolo) {
            guardarImpresoraLibre($pdo, $impresora_asig);
        }

        if ($hayUsuario) {
            $mensaje_ok = 'Registro guardado correctamente. Usuario: ' . $nombre . ' · RUT: ' . $rut . '-' . $dv . '. Ya puedes buscarlo en usuarios.php o mapa.php.';
        } elseif ($mac_pc !== '' || $nombre_equipo !== '') {
            $mensaje_ok = 'Equipo guardado correctamente como PC libre, sin usuario asignado.';
        } elseif ($hayRemoto) {
            $mensaje_ok = 'Remoto/SAP guardado correctamente como libre, sin usuario asignado.';
        } elseif ($hayTelefonoSolo) {
            $mensaje_ok = 'Teléfono/anexo guardado correctamente como libre, sin usuario asignado.';

        } elseif ($hayImpresoraSolo) {
            $mensaje_ok = 'Impresora guardada correctamente como referencia libre, sin usuario asignado.';
        } else {
            $mensaje_ok = '';
            $mensaje_error = '';
        }
        $_POST = [];
    } catch (Throwable $e) {
        $mensaje_error = $e->getMessage();
    }
}

function impLabel($p) {
    $sucursal = limpio($p['sucursal'] ?? '');
    $ubicacion = limpio($p['ubicacion_fisica'] ?? '');
    $nombre = $sucursal;
    if (mb_strtolower($sucursal, 'UTF-8') === 'casa matriz' && $ubicacion !== '') {
        $nombre = 'Casa Matriz - ' . $ubicacion;
    }
    if ($nombre === '') $nombre = 'Impresora sin sucursal';
    return $nombre;
}

function impValue($p) {
    $partes = [];
    $partes[] = impLabel($p);
    if (limpio($p['hh'] ?? '') !== '') $partes[] = 'HH ' . limpio($p['hh']);
    if (limpio($p['ip'] ?? '') !== '') $partes[] = 'IP ' . limpio($p['ip']);
    if (limpio($p['numero_serie'] ?? '') !== '') $partes[] = 'S/N ' . limpio($p['numero_serie']);
    return implode(' | ', $partes);
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Registro nuevo usuarios - Soporte IT</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="stylesheet" href="css/estilos.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        :root {
            --black:#111;
            --yellow:#ffc107;
            --cyan:#17a2b8;
            --green:#28a745;
            --red:#dc3545;
            --gray:#f1f3f6;
            --purple:#6f62b5;
            --orange:#f39c12;
            --line:#c9cdd2;
        }

        * { box-sizing:border-box; }

        body {
            margin:0;
            background:var(--gray);
            color:#111;
            font-family:Arial, Helvetica, sans-serif;
            overflow:hidden;
        }

        .main-content {
            height:100vh;
            overflow:hidden;
            display:flex;
            flex-direction:column;
            background:var(--gray);
        }

        .topbar {
            height:72px;
            background:#fff;
            border-bottom:1px solid #ddd;
            display:flex;
            align-items:center;
            justify-content:flex-start;
            padding:0 30px;
            flex:0 0 auto;
        }

        .topbar h1 {
            margin:0;
            font-size:22px;
            font-weight:900;
            text-transform:uppercase;
            letter-spacing:.8px;
        }

        .topbar p {
            margin:4px 0 0;
            color:#555;
            font-size:13px;
            font-weight:700;
        }

        .top-actions {
            display:flex;
            gap:10px;
            align-items:center;
            flex-wrap:wrap;
        }

        .pill-top {
            height:40px;
            padding:0 17px;
            border-radius:999px;
            border:none;
            background:#111;
            color:#ffc107;
            font-size:12px;
            font-weight:900;
            text-transform:uppercase;
            display:inline-flex;
            align-items:center;
            gap:8px;
            text-decoration:none;
            box-shadow:0 6px 18px rgba(0,0,0,.08);
        }

        .pill-top.yellow { background:#ffc107; color:#111; }
        .pill-top.cyan { background:#17a2b8; color:#fff; }

        .page {
            height:calc(100vh - 72px);
            overflow:auto;
            padding:28px 32px 38px;
        }

        .alert {
            max-width:1320px;
            margin:0 auto 16px;
            border-radius:12px;
            padding:13px 15px;
            font-weight:900;
            font-size:13px;
        }

        .alert.ok { background:#e9f8ee; color:#146c2e; border:1px solid #bfe7cb; }
        .alert.err { background:#fdecef; color:#9f1230; border:1px solid #f4b4c0; }

        /* =========================================================
           REGISTRO NUEVO USUARIOS - DISEÑO TIPO MAPA RELACIONAL
           ========================================================= */
        .layout-registro {
            width:100%;
            max-width:1320px;
            margin:0 auto;
            display:grid;
            grid-template-columns:1fr 1.14fr .95fr;
            gap:18px;
            align-items:start;
        }

        .registro-col {
            display:flex;
            flex-direction:column;
            gap:14px;
            min-width:0;
        }

        .card {
            background:#fff;
            border-radius:14px;
            border-top:5px solid #111;
            box-shadow:0 9px 22px rgba(0,0,0,.055);
            overflow:hidden;
            min-width:0;
        }

        .card.user { border-top-color:#111; }
        .card.mobile { border-top-color:#ffc107; }
        .card.pc { border-top-color:#17a2b8; }
        .card.print { border-top-color:#6f62b5; }
        .card.mail { border-top-color:#28a745; }
        .card.remote { border-top-color:#dc3545; }
        .card.sap { border-top-color:#f39c12; }
        .card.save { border-top-color:#ffc107; }

        .flow-arrow,
        .layout-registro::after {
            display:none !important;
        }

        .card-head {
            min-height:50px;
            border-bottom:1px solid #eee;
            padding:0 16px;
            display:flex;
            align-items:center;
            justify-content:center;
            gap:10px;
            background:#fff;
        }

        .card-head h2 {
            margin:0;
            font-size:14px;
            font-weight:900;
            text-transform:uppercase;
            letter-spacing:.7px;
            display:flex;
            align-items:center;
            gap:9px;
            line-height:1.15;
        }

        .card.pc .card-head h2 { color:#17a2b8; }
        .card.mobile .card-head h2 { color:#9a6d00; }
        .card.print .card-head h2 { color:#6f62b5; }
        .card.mail .card-head h2 { color:#28a745; }
        .card.remote .card-head h2 { color:#dc3545; }
        .card.sap .card-head h2 { color:#b36b00; }

        .sap-cotizador-body {
            display: flex;
            flex-direction: column;
            gap: 12px;
        }

        .credential-section {
            border: 1px solid #eeeeee;
            border-radius: 12px;
            background: #fff;
            padding: 12px;
        }

        .credential-title {
            display: flex;
            align-items: center;
            gap: 8px;
            min-height: 30px;
            margin-bottom: 10px;
            padding: 7px 9px;
            border-radius: 9px;
            background: #fff8df;
            border-left: 4px solid #f39c12;
            color: #8a6500;
            font-size: 11px;
            font-weight: 900;
            text-transform: uppercase;
            letter-spacing: .35px;
        }

        .credential-title.cotizador {
            background: #f8f9fa;
            border-left-color: #111;
            color: #111;
        }

        .credential-divider {
            position: relative;
            height: 18px;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .credential-divider::before {
            content: "";
            position: absolute;
            left: 0;
            right: 0;
            height: 1px;
            background: #d7d7d7;
        }

        .credential-divider span {
            position: relative;
            width: 34px;
            height: 6px;
            border-radius: 999px;
            background: #ffc107;
            box-shadow: 0 0 0 6px #fff;
        }

        .card-body {
            padding:14px 16px 16px;
        }

        .grid-2 {
            display:grid;
            grid-template-columns:1fr 1fr;
            gap:10px 12px;
        }

        .span-2 { grid-column:1 / -1; }

        label {
            display:block;
            font-size:10.5px;
            font-weight:900;
            text-transform:uppercase;
            color:#555;
            margin-bottom:5px;
            letter-spacing:.35px;
        }

        .form-control {
            width:100%;
            height:38px;
            border:1px solid #d2d2d2;
            border-radius:8px;
            background:#fff;
            padding:0 11px;
            font-weight:800;
            color:#111;
            outline:none;
            font-size:12.5px;
        }

        textarea.form-control {
            height:64px;
            padding-top:9px;
            resize:vertical;
            line-height:1.3;
        }

        .form-control:focus {
            border-color:#ffc107;
            box-shadow:0 0 0 3px rgba(255,193,7,.15);
        }

        .mini-help {
            display:block;
            margin-top:5px;
            color:#666;
            font-size:10.5px;
            font-weight:700;
            line-height:1.25;
        }

        .btn-mini {
            height:38px;
            border:none;
            border-radius:8px;
            background:#f2f2f2;
            color:#666;
            padding:0 12px;
            font-weight:900;
            font-size:10.5px;
            text-transform:uppercase;
            cursor:pointer;
            white-space:nowrap;
        }

        .btn-mini.black {
            background:#111;
            color:#ffc107;
        }

        .btn-mini:hover { filter:brightness(.95); }



        .select-search-wrap {
            display:grid;
            grid-template-columns:1fr;
            gap:8px;
        }



        .live-results {
            display:none;
            border:1px solid #d7d7d7;
            border-radius:10px;
            background:#fff;
            max-height:260px;
            overflow-y:auto;
            box-shadow:0 10px 24px rgba(0,0,0,.12);
            margin-top:2px;
        }

        .live-results.show { display:block; }

        .live-item {
            width:100%;
            border:0;
            background:#fff;
            text-align:left;
            padding:10px 12px;
            cursor:pointer;
            border-bottom:1px solid #eee;
            font-weight:800;
            color:#111;
        }

        .live-item:last-child { border-bottom:0; }
        .live-item:hover { background:#fff8df; }

        .live-title {
            display:block;
            font-size:13px;
            font-weight:900;
            color:#111;
            line-height:1.25;
        }

        .live-sub {
            display:block;
            margin-top:3px;
            font-size:11px;
            font-weight:800;
            color:#666;
            line-height:1.25;
        }

        .live-empty {
            padding:12px;
            font-size:12px;
            color:#777;
            font-weight:800;
            background:#f8f9fa;
        }

        .anexo-selector-box {
            grid-column: 1 / -1;
            border: 1px solid #ffe08a;
            border-left: 5px solid #ffc107;
            background: #fffdf4;
            border-radius: 13px;
            padding: 13px;
            margin-bottom: 4px;
        }

        .anexo-selector-title {
            display: flex;
            align-items: center;
            gap: 8px;
            margin: 0 0 8px;
            color: #8a6500;
            font-size: 11px;
            font-weight: 900;
            text-transform: uppercase;
            letter-spacing: .35px;
        }

        .anexo-search-row {
            position: relative;
        }

        .anexo-search-row i {
            position: absolute;
            left: 12px;
            top: 50%;
            transform: translateY(-50%);
            color: #777;
            font-size: 14px;
            z-index: 2;
        }

        .anexo-search-input {
            padding-left: 36px !important;
            border-color: #ffc107 !important;
            background: #fff !important;
        }

        .anexo-selected-preview {
            margin-top: 8px;
            display: none;
            border: 1px solid #c8ead4;
            background: #e9f8ee;
            color: #146c2e;
            border-radius: 10px;
            padding: 8px 10px;
            font-size: 11px;
            font-weight: 900;
            line-height: 1.3;
        }

        .anexo-selected-preview.show { display: block; }

        .readonly-field {
            background: #f4f5f7 !important;
            color: #555 !important;
            cursor: not-allowed !important;
        }

        .only-mac-note {
            grid-column: 1 / -1;
            margin: -2px 0 2px;
            padding: 9px 11px;
            border-radius: 10px;
            background: #f8f9fa;
            border-left: 4px solid #ffc107;
            color: #555;
            font-size: 11px;
            font-weight: 800;
            line-height: 1.3;
        }

        .live-item.anexo-item {
            display: grid;
            grid-template-columns: minmax(0,1fr) auto;
            gap: 10px;
            align-items: center;
        }

        .anexo-pill-free {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            height: 24px;
            padding: 0 9px;
            border-radius: 999px;
            background: #e9f8ee;
            color: #0f7a35;
            font-size: 10px;
            font-weight: 900;
            text-transform: uppercase;
            white-space: nowrap;
        }


        .anexo-pill-busy {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            height: 24px;
            padding: 0 9px;
            border-radius: 999px;
            background: #fdecef;
            color: #b82130;
            font-size: 10px;
            font-weight: 900;
            text-transform: uppercase;
            white-space: nowrap;
        }

        .anexo-pill-excel {
            background: #fdecef;
            color: #b82130;
        }

        .live-item.anexo-item.disabled {
            cursor: not-allowed;
            opacity: .88;
            background: #fafafa;
        }

        .live-item.anexo-item.disabled:hover {
            background: #fafafa;
        }

        .anexo-stats {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 8px;
            margin: 8px 0 10px;
        }

        .anexo-stat {
            border: 1px solid #eee;
            border-radius: 10px;
            background: #fff;
            padding: 8px 10px;
            font-size: 11px;
            font-weight: 900;
            color: #555;
        }

        .anexo-stat b {
            display: block;
            font-size: 17px;
            color: #111;
            margin-bottom: 2px;
        }

        .select-legacy-hidden { display:none !important; }

        .equipo-warning {
            display:none;
            margin-top:8px;
            background:#fff7df;
            border:1px solid #ffe08a;
            border-left:4px solid #ffc107;
            border-radius:10px;
            padding:9px 10px;
            color:#594500;
            font-size:11px;
            font-weight:800;
            line-height:1.35;
        }

        .card.pc .card-body {
            padding-bottom:14px;
        }

        .section-subtitle {
            margin-top: 4px;
            padding: 8px 10px;
            background: #f8f9fa;
            border-left: 4px solid #ffc107;
            color: #111;
            font-size: 11px;
            font-weight: 900;
            text-transform: uppercase;
            letter-spacing: .3px;
        }

        .preview {
            background:#f8f9fa;
            border:1px solid #e6e6e6;
            border-radius:10px;
            padding:10px 11px;
            margin-top:8px;
            font-size:11px;
            color:#555;
            font-weight:800;
            line-height:1.4;
        }

        .preview b { color:#111; }

        .section-note {
            background:#fff7df;
            border:1px solid #ffe08a;
            color:#594500;
            border-radius:12px;
            padding:12px 14px;
            font-size:12px;
            font-weight:800;
            line-height:1.35;
        }

        .actions-save {
            display:grid;
            grid-template-columns:1fr;
            gap:10px;
        }

        .btn-main {
            height:46px;
            border:none;
            border-radius:9px;
            font-weight:900;
            text-transform:uppercase;
            cursor:pointer;
            font-size:13px;
        }

        .btn-save { background:#ffc107; color:#111; }
        .btn-main.save-only { width:100%; height:46px; }
        .btn-clear { background:#111; color:#fff; }

        .btn-map {
            background:#17a2b8;
            color:#fff;
            text-decoration:none;
            display:flex;
            align-items:center;
            justify-content:center;
            border-radius:9px;
            font-weight:900;
            text-transform:uppercase;
            height:42px;
            font-size:11px;
        }

        .save-links {
            display:grid;
            grid-template-columns:1fr 1fr 1fr;
            gap:10px;
        }

        .pc-advanced {
            grid-column:1 / -1;
            border:1px solid #e4e8eb;
            border-radius:10px;
            background:#f8fbfc;
            overflow:hidden;
        }

        .pc-advanced summary {
            list-style:none;
            cursor:pointer;
            padding:11px 12px;
            font-size:11px;
            font-weight:900;
            text-transform:uppercase;
            color:#0b7587;
            display:flex;
            align-items:center;
            justify-content:center;
            gap:10px;
        }

        .pc-advanced summary::-webkit-details-marker { display:none; }

        .pc-advanced summary::after {
            content:'+';
            width:22px;
            height:22px;
            border-radius:50%;
            background:#17a2b8;
            color:#fff;
            display:inline-flex;
            align-items:center;
            justify-content:center;
            font-weight:900;
        }

        .pc-advanced[open] summary::after { content:'−'; }

        .pc-advanced-inner {
            border-top:1px solid #e4e8eb;
            padding:12px;
            display:grid;
            grid-template-columns:1fr 1fr;
            gap:10px 12px;
            background:#fff;
        }



        /* =========================================================
           PASO 4 - PC EXISTENTE VS PC NUEVO
           ========================================================= */
        .pc-body-clear {
            display: block;
            padding: 18px !important;
        }

        .pc-choice-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 12px;
            margin-bottom: 14px;
        }

        .pc-mode-card {
            border: 2px solid #e4e7ea;
            border-radius: 14px;
            background: #fff;
            padding: 14px;
            cursor: pointer;
            transition: .16s ease;
            min-height: 118px;
        }

        .pc-mode-card:hover {
            transform: translateY(-1px);
            box-shadow: 0 10px 22px rgba(0,0,0,.06);
        }

        .pc-mode-card.active {
            border-color: #17a2b8;
            background: #f2fbfd;
            box-shadow: 0 0 0 3px rgba(23,162,184,.12);
        }

        .pc-mode-badge {
            display: inline-flex;
            align-items: center;
            height: 22px;
            padding: 0 9px;
            border-radius: 999px;
            background: #111;
            color: #ffc107;
            font-size: 10px;
            font-weight: 900;
            text-transform: uppercase;
            margin-bottom: 8px;
        }

        .pc-mode-card h4 {
            margin: 0 0 6px;
            font-size: 13px;
            font-weight: 900;
            text-transform: uppercase;
            color: #111;
            display: flex;
            align-items: center;
            gap: 7px;
        }

        .pc-mode-card p {
            margin: 0;
            color: #555;
            font-size: 11.5px;
            font-weight: 700;
            line-height: 1.35;
        }

        .pc-option-box {
            border: 1px solid #e1e5e8;
            border-radius: 14px;
            background: #fff;
            padding: 14px;
            margin-bottom: 14px;
        }

        .pc-option-existing {
            border-left: 5px solid #17a2b8;
            background: #f8fdff;
        }

        .pc-option-new {
            border-left: 5px solid #ffc107;
            background: #fffdfa;
        }

        .pc-option-head {
            display: flex;
            justify-content:center;
            align-items: center;
            gap: 12px;
            margin-bottom: 8px;
        }

        .pc-option-head span {
            display: block;
            color: #777;
            font-size: 10px;
            font-weight: 900;
            text-transform: uppercase;
            letter-spacing: .35px;
        }

        .pc-option-head h3 {
            margin: 2px 0 0;
            color: #111;
            font-size: 14px;
            font-weight: 900;
            text-transform: uppercase;
        }

        .pc-option-help {
            margin: 0 0 11px;
            color: #555;
            font-size: 11.5px;
            font-weight: 800;
            line-height: 1.35;
        }

        .pc-search-input {
            height: 44px;
            border-color: #b9dfe6;
            background: #fff;
        }

        .pc-form-block {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 10px 12px;
        }

        .pc-option-box.muted {
            opacity: 1;
        }

        .pc-option-head.simple h3 {
            margin: 0;
            color: #111;
            font-size: 14px;
            font-weight: 900;
            text-transform: uppercase;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .pc-option-existing,
        .pc-option-new {
            margin-bottom: 16px;
        }

        @media (max-width:1250px) {
            body { overflow:auto; }
            .main-content { height:auto; min-height:100vh; }
            .page { height:auto; }
            .layout-registro {
                grid-template-columns:1fr 1fr;
            }
            .registro-col.right { grid-column:1 / -1; display:grid; grid-template-columns:1fr 1fr; gap:14px; }
        }

        @media (max-width:820px) {
            .pc-choice-grid, .pc-form-block { grid-template-columns:1fr; }
            .pc-option-head { flex-direction:column; align-items:flex-start; }
            .pc-option-head .btn-mini { width:100%; }
            .topbar {
                height:auto;
                padding:18px;
                align-items:flex-start;
                gap:12px;
                flex-direction:column;
            }
            .top-actions { width:100%; }
            .pill-top { flex:1; justify-content:center; }
            .page { padding:18px; }
            .layout-registro { grid-template-columns:1fr; }
            .registro-col.right { display:flex; grid-column:auto; }
            .grid-2, .pc-advanced-inner { grid-template-columns:1fr; }
            .save-links { grid-template-columns:1fr; }
        }
    


        /* Paso 6 compacto: se elimina el título grande para evitar scroll */
        .wizard-panel-compact .card {
            margin-bottom: 10px;
        }

        .wizard-panel-compact .card-body {
            padding: 14px 18px;
        }

        .wizard-panel-compact .card-head {
            min-height: 44px;
        }

        .wizard-panel-compact .wizard-controls {
            margin-top: 8px;
            padding: 10px 14px;
        }

        .wizard-panel-compact .credential-divider {
            margin: 10px 0;
        }
        /* =========================================================
           REGISTRO POR PASOS
           ========================================================= */
        .wizard-shell {
            max-width: 980px;
            margin: 0 auto;
            padding-bottom: 40px;
        }

        .wizard-progress {
            position: sticky;
            top: 0;
            z-index: 50;
            background: rgba(241,243,246,.96);
            backdrop-filter: blur(6px);
            border: 1px solid #e1e1e1;
            border-radius: 18px;
            padding: 10px;
            display: grid;
            grid-template-columns: repeat(7, minmax(0, 1fr));
            gap: 8px;
            margin-bottom: 18px;
            box-shadow: 0 8px 24px rgba(0,0,0,.06);
        }

        .wizard-dot {
            border: 1px solid #ddd;
            background: #fff;
            color: #555;
            border-radius: 12px;
            min-height: 48px;
            font-size: 11px;
            font-weight: 900;
            text-transform: uppercase;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            padding: 7px 6px;
            line-height: 1.1;
        }

        .wizard-dot span {
            width: 22px;
            height: 22px;
            border-radius: 50%;
            background: #eee;
            color: #111;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 11px;
            font-weight: 900;
            flex: 0 0 auto;
        }

        .wizard-dot.active {
            background: #111;
            color: #ffc107;
            border-color: #111;
            box-shadow: 0 8px 22px rgba(0,0,0,.12);
        }

        .wizard-dot.active span {
            background: #ffc107;
            color: #111;
        }

        .wizard-dot.done {
            border-color: #ffc107;
            color: #111;
        }

        .wizard-panel {
            display: none;
            animation: pasoFade .16s ease-out;
        }

        .wizard-panel.active {
            display: block;
        }

        @keyframes pasoFade {
            from { opacity: 0; transform: translateY(8px); }
            to { opacity: 1; transform: translateY(0); }
        }

        .wizard-title {
            background: #fff;
            border-radius: 16px;
            border-left: 6px solid #ffc107;
            padding: 14px 18px;
            margin-bottom: 14px;
            box-shadow: 0 10px 24px rgba(0,0,0,.05);
        }

        .wizard-title b {
            font-size: 11px;
            color: #888;
            text-transform: uppercase;
            letter-spacing: .5px;
        }

        .wizard-title h3 {
            margin: 4px 0 3px;
            font-size: 22px;
            font-weight: 900;
            text-transform: uppercase;
            letter-spacing: .5px;
        }

        .wizard-title p {
            margin: 0;
            font-size: 12px;
            color: #555;
            font-weight: 700;
            line-height: 1.35;
        }

        .wizard-panel .card {
            margin-bottom: 14px;
        }

        .wizard-panel .card-body {
            padding: 18px;
        }

        .wizard-controls {
            display: flex;
            justify-content:center;
            align-items: center;
            gap: 12px;
            margin-top: 12px;
            background: #fff;
            border-radius: 16px;
            padding: 14px;
            border-top: 4px solid #ffc107;
            box-shadow: 0 10px 24px rgba(0,0,0,.05);
        }

        .wizard-controls.first {
            justify-content: flex-end;
        }

        .btn-main.btn-next,
        .btn-main.btn-back,
        .btn-main.btn-save-wizard {
            width: auto;
            min-width: 170px;
            height: 46px;
            border-radius: 10px;
            border: none;
            font-size: 12px;
            font-weight: 900;
            text-transform: uppercase;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
        }

        .btn-main.btn-next {
            background: #ffc107;
            color: #111;
        }

        .btn-main.btn-back {
            background: #111;
            color: #fff;
        }

        .btn-main.btn-save-wizard {
            background: #ffc107;
            color: #fff;
        }

        .btn-main.btn-save-wizard:hover {
            filter: brightness(.96);
            transform: translateY(-1px);
        }

        .save-only {
            width: 100%;
            height: 54px;
            border-radius: 10px;
        }

        @media (max-width: 980px) {
            .wizard-progress {
                grid-template-columns: repeat(2, minmax(0, 1fr));
                position: relative;
            }

            .wizard-dot {
                justify-content: flex-start;
                padding-left: 10px;
            }
        }

        @media (max-width: 620px) {
            .wizard-controls {
                flex-direction: column;
            }

            .btn-main.btn-next,
            .btn-main.btn-back,
            .btn-main.btn-save-wizard {
                width: 100%;
            }
        }


        /* FIX FINAL ALINEACIÓN: los 3 botones al mismo alto */
        .wizard-controls {
            margin-top: 8px !important;
            padding: 10px 14px !important;
            display: flex !important;
            justify-content: center !important;
            align-items: center !important;
            gap: 8px !important;
            flex-wrap: nowrap !important;
            line-height: 1 !important;
        }

        .wizard-controls .btn-main,
        .wizard-controls .btn-main.btn-back,
        .wizard-controls .btn-main.btn-next,
        .wizard-controls .btn-main.btn-save-wizard {
            width: 96px !important;
            min-width: 96px !important;
            max-width: 96px !important;
            height: 32px !important;
            min-height: 32px !important;
            max-height: 32px !important;
            margin: 0 !important;
            padding: 0 !important;
            border-radius: 8px !important;
            border: 2px solid #111 !important;
            background: #ffc107 !important;
            color: #111 !important;
            font-size: 10px !important;
            line-height: 32px !important;
            font-weight: 900 !important;
            text-transform: uppercase !important;
            box-shadow: none !important;
            display: inline-flex !important;
            align-items: center !important;
            justify-content: center !important;
            gap: 5px !important;
            flex: 0 0 96px !important;
            position: relative !important;
            top: 0 !important;
            transform: none !important;
            vertical-align: middle !important;
            appearance: none !important;
            -webkit-appearance: none !important;
        }

        .wizard-controls .btn-main i {
            display: inline-flex !important;
            align-items: center !important;
            justify-content: center !important;
            width: 10px !important;
            height: 10px !important;
            font-size: 10px !important;
            line-height: 10px !important;
            margin: 0 !important;
            padding: 0 !important;
            position: static !important;
            transform: none !important;
        }

        .wizard-controls .btn-main:hover {
            background: #111 !important;
            color: #ffc107 !important;
        }


        /* =========================================================
           PASO PC - CHULETA FLOTANTE DE CÓDIGOS
           No ocupa espacio del formulario.
           ========================================================= */
        .pc-floating-guide{
            position:fixed;
            right:18px;
            top:132px;
            width:238px;
            max-height:calc(100vh - 165px);
            overflow:auto;
            z-index:80;
            background:#fff;
            border:2px solid #111;
            border-top:5px solid #ffc107;
            border-radius:12px;
            box-shadow:0 12px 28px rgba(0,0,0,.18);
            padding:12px;
            font-family:Consolas, "Courier New", monospace;
            display:none;
        }

        .wizard-panel.active[data-step="4"] .pc-floating-guide{
            display:block;
        }

        .pc-floating-guide h4{
            margin:0 0 8px;
            font-family:Arial, Helvetica, sans-serif;
            font-size:12px;
            font-weight:900;
            text-transform:uppercase;
            color:#111;
            display:flex;
            align-items:center;
            gap:6px;
        }

        .pc-floating-guide .format{
            background:#fff8df;
            border:1px dashed #d6a800;
            border-radius:8px;
            padding:7px;
            margin-bottom:8px;
            font-family:Arial, Helvetica, sans-serif;
            font-size:10px;
            font-weight:900;
            line-height:1.25;
        }

        .pc-floating-guide pre{
            margin:0;
            font-size:11px;
            line-height:1.28;
            color:#111;
            white-space:pre;
        }

        .pc-floating-guide .guide-section{
            margin-top:10px;
            padding-top:8px;
            border-top:1px solid #ddd;
        }

        .pc-floating-guide .guide-note{
            margin-top:8px;
            padding-top:8px;
            border-top:1px solid #ddd;
            font-family:Arial, Helvetica, sans-serif;
            font-size:10px;
            line-height:1.25;
            font-weight:800;
            color:#555;
        }

        @media (max-width:1450px){
            .pc-floating-guide{
                width:210px;
                right:10px;
                font-size:10px;
            }

            .pc-floating-guide pre{
                font-size:10px;
            }
        }

        @media (max-width:1250px){
            .pc-floating-guide{
                position:relative;
                right:auto;
                top:auto;
                width:100%;
                max-height:260px;
                margin-top:12px;
                display:block;
            }

            .wizard-panel:not(.active) .pc-floating-guide{
                display:none;
            }
        }

</style>
</head>
<body>
<?php include 'sidebar.php'; ?>

<div class="main-content">
    <div class="topbar">
        <div>
            <h1>Registro nuevo usuarios</h1>
        </div>
    </div>

    <div class="page">
        <?php if ($mensaje_ok): ?><div class="alert ok"><i class="fas fa-check-circle"></i> <?= h($mensaje_ok) ?></div><?php endif; ?>
        <?php if ($mensaje_error): ?><div class="alert err"><i class="fas fa-triangle-exclamation"></i> <?= h($mensaje_error) ?></div><?php endif; ?>

        <div id="mensajePaginaRegistro"></div>

        <form method="POST" id="formRegistro" onsubmit="return confirmarRegistro()">
            <div class="wizard-shell">
                <div class="wizard-progress">
                    <button type="button" class="wizard-dot active" data-step="1" onclick="irPasoRegistro(1)">
                        <span>1</span> Datos usuario
                    </button>
                    <button type="button" class="wizard-dot" data-step="2" onclick="irPasoRegistro(2)">
                        <span>2</span> Correo
                    </button>
                    <button type="button" class="wizard-dot" data-step="3" onclick="irPasoRegistro(3)">
                        <span>3</span> Teléfono
                    </button>
                    <button type="button" class="wizard-dot" data-step="4" onclick="irPasoRegistro(4)">
                        <span>4</span> PC
                    </button>
                    <button type="button" class="wizard-dot" data-step="5" onclick="irPasoRegistro(5)">
                        <span>5</span> Impresión
                    </button>
                    <button type="button" class="wizard-dot" data-step="6" onclick="irPasoRegistro(6)">
                        <span>6</span> Remoto / SAP
                    </button>
                    <button type="button" class="wizard-dot" data-step="7" onclick="irPasoRegistro(7)">
                        <span>7</span> Guardar
                    </button>
                </div>

                <div class="wizard-panel active" data-step="1">
                    <div class="wizard-title">
                        <b>Paso 1 de 7</b>
                        <h3>Datos del usuario</h3>
                    </div>
                                        <div class="card user">
                    <div class="card-head"><h2><i class="fas fa-user-circle"></i> Datos del usuario</h2></div>
                    <div class="card-body grid-2">
                        <div class="span-2">
                            <label>RUT opcional</label>
                            <div style="display:grid;grid-template-columns:1fr auto;gap:10px;">
                                <input type="text" class="form-control" name="rut_visible" id="rut_visible" placeholder="Ej: 11.111.111-1 o déjalo vacío">
                                <button type="button" class="btn-mini black" onclick="marcarSinRut()"><i class="fas fa-wand-magic-sparkles"></i> Sin RUT</button>
                            </div>
                            <input type="hidden" name="rut" id="rut">
                            <input type="hidden" name="dv" id="dv">
                            <span class="mini-help"></span>
                        </div>
                        <div class="span-2">
                            <label>Nombre completo</label>
                            <input type="text" class="form-control" name="nombre" id="nombre" placeholder="Nombre y apellido">
                        </div>
                        <div>
                            <label>Área</label>
                            <select class="form-control" name="area" id="area">
                                <option value="">— Seleccionar —</option>
                                <?php foreach ($areas_opciones as $a): ?><option value="<?= h($a) ?>"><?= h($a) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label>Cargo / perfil</label>
                            <select class="form-control" name="cargo" id="cargo">
                                <option value="">— Seleccionar —</option>
                                <?php foreach ($cargos_opciones as $c): ?><option value="<?= h($c) ?>"><?= h($c) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label>Sucursal</label>
                            <select class="form-control" name="sucursal" id="sucursal">
                                <option value="">— Seleccionar —</option>
                                <?php foreach ($sucursales_opciones as $s): ?><option value="<?= h($s) ?>"><?= h($s) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label>Bloqueado</label>
                            <select class="form-control" name="bloqueado" id="bloqueado">
                                <option value="No">No</option>
                                <option value="Si">Sí</option>
                            </select>
                        </div>
                    </div>
                </div>
                    <div class="wizard-controls first">
                        <button type="submit" class="btn-main btn-save btn-save-wizard">
                            <i class="fas fa-save"></i> Guardar
                        </button>
                        <button type="button" class="btn-main btn-next" onclick="siguientePasoRegistro()">
                            Siguiente <i class="fas fa-arrow-right"></i>
                        </button>
                    </div>
                </div>

                <div class="wizard-panel" data-step="2">
                    <div class="wizard-title">
                        <b>Paso 2 de 7</b>
                        <h3>Correo electrónico</h3>
                    </div>
                                        <div class="card mail">
                    <div class="card-head"><h2><i class="fas fa-envelope"></i> Correo electrónico</h2></div>
                    <div class="card-body grid-2">
                        <div class="span-2">
                            <label>Correo</label>
                            <input type="email" class="form-control" name="correo" id="correo" placeholder="usuario@treck.cl">
                        </div>
                        <div class="span-2">
                            <label>Pass correo</label>
                            <input type="text" class="form-control" name="pass_correo" id="pass_correo" placeholder="Clave/código del correo">
                        </div>
                    </div>
                </div>
                    <div class="wizard-controls">
                        <button type="button" class="btn-main btn-back" onclick="pasoAnteriorRegistro()"><i class="fas fa-arrow-left"></i> Atrás</button>
                        <button type="submit" class="btn-main btn-save btn-save-wizard"><i class="fas fa-save"></i> Guardar</button>
                        <button type="button" class="btn-main btn-next" onclick="siguientePasoRegistro()">Siguiente <i class="fas fa-arrow-right"></i></button>
                    </div>
                </div>

                <div class="wizard-panel" data-step="3">
                    <div class="wizard-title">
                        <b>Paso 3 de 7</b>
                        <h3>Equipo móvil / anexo</h3>
                    </div>
                                        <div class="card mobile">
                    <div class="card-head"><h2><i class="fas fa-mobile-screen-button"></i> Equipo móvil / anexo</h2></div>
                    <div class="card-body grid-2">
                        <div class="anexo-selector-box">
                            <div class="anexo-selector-title"><i class="fas fa-list-check"></i> Maestro de anexos telefónicos</div>
                            <div class="anexo-search-row">
                                <i class="fas fa-search"></i>
                                <input type="text" class="form-control anexo-search-input" id="anexo_search" placeholder="Buscar anexo, sucursal o persona..." autocomplete="off" onfocus="filtrarAnexosDisponiblesRegistro(true)" oninput="filtrarAnexosDisponiblesRegistro(true)">
                            </div>
                            <div class="live-results" id="anexo_resultados"></div>
                            <div class="anexo-selected-preview" id="anexo_preview"></div>
                            <small class="mini-help">Busca y selecciona un anexo del maestro. Los ocupados se muestran como referencia, pero no se pueden usar.</small>
                        </div>
                        <div><label>Anexo seleccionado</label><input type="text" class="form-control readonly-field" name="anexo" id="anexo" placeholder="Selecciona un anexo desde el maestro" readonly onkeydown="return false;"></div>
                        <div><label>MAC celular</label><input type="text" class="form-control" name="mac_celular" id="mac_celular" placeholder="44-DB-D2-64-E9-42" maxlength="17" autocomplete="off"></div>
                        <input type="hidden" name="celular" id="celular" value="">
                        <input type="hidden" name="modelo_celular" id="modelo_celular" value="">
                        <input type="hidden" name="numero_fijo" id="numero_fijo" value="">
                        <input type="hidden" name="modelo_telefono_fijo" id="modelo_telefono_fijo" value="">
                    </div>
                </div>
                    <div class="wizard-controls">
                        <button type="button" class="btn-main btn-back" onclick="pasoAnteriorRegistro()"><i class="fas fa-arrow-left"></i> Atrás</button>
                        <button type="submit" class="btn-main btn-save btn-save-wizard"><i class="fas fa-save"></i> Guardar</button>
                        <button type="button" class="btn-main btn-next" onclick="siguientePasoRegistro()">Siguiente <i class="fas fa-arrow-right"></i></button>
                    </div>
                </div>

                <div class="wizard-panel" data-step="4">
                    <div class="wizard-title">
                        <b>Paso 4 de 7</b>
                        <h3>Computador asignado</h3>
                        <p>Busca un PC existente para editarlo o asignarlo. Si no está cargado, completa abajo los datos del PC nuevo.</p>
                    </div>
                                        <div class="card pc">
                    <div class="card-head"><h2><i class="fas fa-laptop"></i> Computador asignado</h2></div>
                    <div class="card-body pc-body-clear">
                        <div class="pc-option-box pc-option-existing" id="pcBoxExistente">
                            <div class="pc-option-head simple">
                                <div>
                                    <h3><i class="fas fa-magnifying-glass"></i> Buscar PC existente</h3>
                                </div>
                                <button type="button" class="btn-mini black" onclick="limpiarEquipoSeleccionado()"><i class="fas fa-broom"></i> Limpiar PC</button>
                            </div>
                            <p class="pc-option-help">Busca por nombre del PC, MAC o usuario actual/anterior. Si hay usuario cargado, se asigna a ese usuario. Si no hay usuario, solo se editan los datos del PC y se conserva su asignación actual.</p>
                            <div class="select-search-wrap">
                                <input type="text" class="form-control pc-search-input" id="equipo_search" placeholder="Ej: Benjamin, 13-HENRIQUEZ, 88-A4..." oninput="filtrarEquiposExistentes()" onfocus="filtrarEquiposExistentes()">
                                <div id="equipo_resultados" class="live-results"></div>
                                <select class="form-control select-legacy-hidden" id="equipo_existente" onchange="cargarEquipoExistente()">
                                    <option value="">— Seleccionar equipo registrado —</option>
                                    <?php foreach ($equipos_libres as $e):
                                        $label = trim(($e['nombre_equipo'] ?? '') . ' · ' . ($e['mac'] ?? '') . ' · ' . ($e['usuario_asignado'] ? 'Actual: '.$e['usuario_asignado'] : 'Libre'));
                                    ?>
                                        <option data-search="<?= h(mb_strtolower($label . ' ' . ($e['usuario_asignado'] ?? '') . ' ' . ($e['nombre_equipo'] ?? '') . ' ' . ($e['mac'] ?? ''), 'UTF-8')) ?>" value='<?= h(json_encode($e, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>'><?= h($label) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div id="equipoWarning" class="equipo-warning"></div>
                        </div>

                        <div class="pc-option-box pc-option-new" id="pcBoxNuevo">
                            <div class="pc-option-head simple">
                                <div>
                                    <h3><i class="fas fa-circle-plus"></i> Registrar / editar PC</h3>
                                </div>
                            </div>
                            <p class="pc-option-help">Si seleccionaste un PC existente, aquí puedes editar sus datos. Si no existe, completa estos datos y se creará como equipo nuevo. Si no hay usuario cargado, queda libre o conserva su asignación actual.</p>

                            <div class="pc-form-block">
                                <div class="section-subtitle span-2">Identificación del equipo</div>
                                <div><label>MAC principal</label><input type="text" class="form-control" name="mac_pc" id="mac_pc" placeholder="88-A4-C2-F3-A5-F4" maxlength="17" autocomplete="off"></div>
                                <div><label>Nombre equipo</label><input type="text" class="form-control" name="nombre_equipo" id="nombre_equipo" placeholder="13-HENRIQUEZ-NB"></div>
                                <div><label>Marca / modelo</label><input type="text" class="form-control" name="marca_modelo" id="marca_modelo" placeholder="Lenovo / Dell / HP"></div>
                                <div><label>Número de serie</label><input type="text" class="form-control" name="numero_serie" id="numero_serie" placeholder="S/N"></div>

                                <div class="section-subtitle span-2">Hardware</div>
                                <div><label>Tipo equipo</label><select class="form-control" name="tipo_equipo" id="tipo_equipo"><option value="">— Seleccionar —</option><option value="PC">PC</option><option value="Notebook">Notebook</option><option value="Macbook">Macbook</option></select></div>
                                <div><label>Procesador</label><input type="text" class="form-control" name="procesador" id="procesador" placeholder="i5 / i7 / Ryzen"></div>
                                <div><label>Memoria RAM</label><input type="text" class="form-control" name="memoria" id="memoria" placeholder="8 / 16 / 20GB"></div>
                                <div><label>Tipo disco</label><select class="form-control" name="tipo_disco" id="tipo_disco"><option value="">— Seleccionar —</option><option value="SSD">SSD</option><option value="HDD">HDD</option></select></div>

                                <div class="section-subtitle span-2">Software y estado</div>
                                <div><label>Sistema operativo</label><select class="form-control" name="windows" id="windows"><option value="">— Seleccionar —</option><option value="W10">W10</option><option value="W11">W11</option></select></div>
                                <div><label>Key / licencia Windows</label><input type="text" class="form-control" name="nlicencia" id="nlicencia" placeholder="XXXXX-XXXXX-XXXXX-XXXXX-XXXXX" maxlength="29" autocomplete="off"></div>
                                <div><label>Tarjeta wifi</label><select class="form-control" name="wifi" id="wifi"><option value="">—</option><option>Sí</option><option>No</option></select></div>
                                <div><label>Estado del PC</label><select class="form-control" name="estado_equipo" id="estado_equipo"><option>PC nuevo</option><option>PC usado</option><option>Reasignado desde otro usuario</option><option>En revisión</option><option>Inactivo</option></select></div>
                                <div><label>Fecha compra</label><input type="date" class="form-control" name="fecha_compra_pc" id="fecha_compra_pc"></div>
                            </div>
                        </div>

                            <aside class="pc-floating-guide" aria-label="Códigos para nombre de PC">
                                <h4><i class="fas fa-note-sticky"></i> Códigos PC</h4>
                                <div class="format">
                                    Formato: Código sucursal - área - iniciales - tipo<br>
                                    Ejemplo: <b>13-INF-IH-NB</b>
                                </div>
<pre>4    La Serena
8    Concepcion
3    Copiapo
5    Viña del mar
14   CM Sala de ventas
2    Antofagasta
6    Rancagua
10   Puerto Montt
17   Quilicura
16   Iquique
9    Temuco
15   Los Andes
18   Los Angeles
12   Punta Arenas
21   Calama
7    Talca
41   Salamanca
11   Arica
UY   Uruguay
PE   Perú</pre>

                                <div class="guide-section">
<pre>JS   Jefe Sucursal
LG   Logistica
VS   Ventas
ADM  Administrativo
ASI  Asistente
MKT  Marketing
GR   Gerencia
INF  Informatica</pre>
                                </div>

                                <div class="guide-note">
                                    Tipo: <b>NB</b> Notebook, <b>PC</b> escritorio.
                                </div>
                            </aside>

                    </div>
                </div>
                    <div class="wizard-controls">
                        <button type="button" class="btn-main btn-back" onclick="pasoAnteriorRegistro()"><i class="fas fa-arrow-left"></i> Atrás</button>
                        <button type="submit" class="btn-main btn-save btn-save-wizard"><i class="fas fa-save"></i> Guardar</button>
                        <button type="button" class="btn-main btn-next" onclick="siguientePasoRegistro()">Siguiente <i class="fas fa-arrow-right"></i></button>
                    </div>
                </div>

                <div class="wizard-panel" data-step="5">
                    <div class="wizard-title">
                        <b>Paso 5 de 7</b>
                        <h3>Impresión</h3>
                    </div>
                                        <div class="card print">
                    <div class="card-head"><h2><i class="fas fa-print"></i> Impresión</h2></div>
                    <div class="card-body grid-2">
                        <div class="span-2">
                            <label>Buscar impresora asignada</label>
                            <input type="text" class="form-control" id="impresora_search" placeholder="Busca por sucursal, HH, IP o ubicación. Ej: Quilicura, Casa Matriz, 10.100..." oninput="filtrarImpresorasExistentes()" onfocus="filtrarImpresorasExistentes()">
                            <div id="impresora_resultados" class="live-results"></div>
                            <select class="form-control select-legacy-hidden" id="impresora_select" onchange="seleccionarImpresora()">
                                <option value="">— Sin impresora asignada —</option>
                                <?php foreach ($impresoras as $p): ?>
                                    <option value="<?= h(impValue($p)) ?>"><?= h(impLabel($p) . ' · HH ' . limpio($p['hh'] ?? 'N/A') . ' · IP ' . limpio($p['ip'] ?? 'N/A')) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="span-2">
                            <label>Texto guardado en usuario</label>
                            <textarea class="form-control" name="impresora_asig" id="impresora_asig" placeholder="Se completa al seleccionar impresora"></textarea>
                        </div>
                    </div>
                </div>
                    <div class="wizard-controls">
                        <button type="button" class="btn-main btn-back" onclick="pasoAnteriorRegistro()"><i class="fas fa-arrow-left"></i> Atrás</button>
                        <button type="submit" class="btn-main btn-save btn-save-wizard"><i class="fas fa-save"></i> Guardar</button>
                        <button type="button" class="btn-main btn-next" onclick="siguientePasoRegistro()">Siguiente <i class="fas fa-arrow-right"></i></button>
                    </div>
                </div>

                <div class="wizard-panel wizard-panel-compact" data-step="6">
                                        <div class="card remote">
                    <div class="card-head"><h2><i class="fas fa-network-wired"></i> Conexión remota</h2></div>
                    <div class="card-body grid-2">
                        <div><label>Usuario RDP</label><input type="text" class="form-control" name="usuario_remoto" id="usuario_remoto" placeholder="Ej: jbustos"></div>
                        <div><label>Servidor</label><input type="text" class="form-control" name="servidor" id="servidor" placeholder="TS1 / TS4"></div>
                        <div><label>IP remoto</label><input type="text" class="form-control" name="ip_remoto" id="ip_remoto" placeholder="216.24.124.107:55005"></div>
                        <div><label>Clave RDP</label><input type="text" class="form-control" name="clave_remoto" id="clave_remoto" placeholder="Clave remoto"></div>
                    </div>
                </div>
                                        <div class="card sap">
                    <div class="card-head"><h2><i class="fas fa-cubes"></i> SAP / Cotizador</h2></div>
                    <div class="card-body sap-cotizador-body">
                        <div class="credential-section">
                            <div class="credential-title">
                                <i class="fas fa-cube"></i>
                                <span>Credenciales SAP</span>
                            </div>
                            <div class="grid-2">
                                <div><label>Usuario SAP</label><input type="text" class="form-control" name="usuario_sap" id="usuario_sap" placeholder="Ej: VAndes01"></div>
                                <div><label>Clave SAP</label><input type="text" class="form-control" name="clave_sap" id="clave_sap" placeholder="Clave SAP si aplica"></div>
                            </div>
                        </div>

                        <div class="credential-divider">
                            <span></span>
                        </div>

                        <div class="credential-section">
                            <div class="credential-title cotizador">
                                <i class="fas fa-file-invoice-dollar"></i>
                                <span>Credenciales Cotizador</span>
                            </div>
                            <div class="grid-2">
                                <div><label>Usuario Cotizador</label><input type="text" class="form-control" name="cotizador" id="cotizador" placeholder="Ej: VAndes01"></div>
                                <div><label>Clave Cotizador</label><input type="text" class="form-control" name="clave_cotizador" id="clave_cotizador" placeholder="Clave cotizador si aplica"></div>
                            </div>
                        </div>

                        <input type="hidden" name="licencia_sap" id="licencia_sap" value="">
                        <div class="preview"><b>Se sincroniza:</b> usuarios.usuario_sap, usuarios.clave_sap, usuarios.cotizador y usuarios.clave_cotizador para que aparezca en el Mapa Relacional.</div>
                    </div>
                </div>
                    <div class="wizard-controls">
                        <button type="button" class="btn-main btn-back" onclick="pasoAnteriorRegistro()"><i class="fas fa-arrow-left"></i> Atrás</button>
                        <button type="submit" class="btn-main btn-save btn-save-wizard"><i class="fas fa-save"></i> Guardar</button>
                        <button type="button" class="btn-main btn-next" onclick="siguientePasoRegistro()">Siguiente <i class="fas fa-arrow-right"></i></button>
                    </div>
                </div>

                <div class="wizard-panel" data-step="7">
                    <div class="wizard-title">
                        <b>Paso 7 de 7</b>
                        <h3>Guardar información</h3>
                        <p>Al guardar, el usuario queda en usuarios.php. Si agregaste PC, impresora, remoto o SAP, quedará vinculado en el sistema.</p>
                    </div>
                                        <div class="card save">
                        <div class="card-head"><h2><i class="fas fa-floppy-disk"></i> Guardar información</h2></div>
                        <div class="card-body">
                            <button type="submit" class="btn-main btn-save save-only">
                                <i class="fas fa-save"></i> Guardar información
                            </button>
                        </div>
                    </div>
                    <div class="wizard-controls">
                        <button type="button" class="btn-main btn-back" onclick="pasoAnteriorRegistro()">
                            <i class="fas fa-arrow-left"></i> Atrás
                        </button>
                    </div>
                </div>
            </div>
        </form>
    </div>
</div>

<script>

    const equiposRegistroData = <?= json_encode($equipos_libres, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    let equipoSeleccionadoRegistro = null;
    let equipoLiveTimer = null;
    let equipoLiveSeq = 0;
    const impresorasRegistroData = <?= json_encode(array_map(function($p){ return [
        'id' => $p['id'] ?? '',
        'label' => impLabel($p),
        'value' => impValue($p),
        'sucursal' => limpio($p['sucursal'] ?? ''),
        'ubicacion_fisica' => limpio($p['ubicacion_fisica'] ?? ''),
        'tipo_uso' => limpio($p['tipo_uso'] ?? ''),
        'ip' => limpio($p['ip'] ?? ''),
        'hh' => limpio($p['hh'] ?? ''),
        'numero_serie' => limpio($p['numero_serie'] ?? ''),
        'search' => mb_strtolower(impLabel($p) . ' ' . limpio($p['sucursal'] ?? '') . ' ' . limpio($p['ubicacion_fisica'] ?? '') . ' ' . limpio($p['tipo_uso'] ?? '') . ' ' . limpio($p['ip'] ?? '') . ' ' . limpio($p['hh'] ?? '') . ' ' . limpio($p['numero_serie'] ?? ''), 'UTF-8')
    ]; }, $impresoras), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;

    const anexosRegistroData = <?= json_encode(array_map(function($a){
        $asignado = limpio($a['asignado_en_usuarios'] ?? '');
        $nombreExcel = limpio($a['nombre_excel'] ?? '');
        $estadoReal = limpio($a['estado_real'] ?? 'LIBRE PARA ASIGNAR');
        return [
            'id' => $a['id'] ?? '',
            'anexo' => limpio($a['anexo'] ?? ''),
            'estado_excel' => limpio($a['estado_excel'] ?? ''),
            'estado_real' => $estadoReal,
            'nombre_excel' => $nombreExcel,
            'sucursal' => limpio($a['sucursal'] ?? ''),
            'mac' => limpio($a['mac'] ?? ''),
            'asignado_en_usuarios' => $asignado,
            'rut_usuario' => limpio($a['rut_usuario'] ?? ''),
            'puede_usarse' => in_array(mb_strtoupper($estadoReal, 'UTF-8'), ['LIBRE PARA ASIGNAR', 'COMPARTIDO'], true),
            'search' => mb_strtolower(limpio($a['anexo'] ?? '') . ' ' . $nombreExcel . ' ' . limpio($a['sucursal'] ?? '') . ' ' . limpio($a['mac'] ?? '') . ' ' . $asignado . ' ' . $estadoReal, 'UTF-8')
        ];
    }, $anexos_disponibles), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
function limpiarRutInput(value) { return String(value || '').toUpperCase().replace(/[^0-9K]/g, ''); }
function formatearRutCompleto(value) {
    const clean = limpiarRutInput(value);
    if (clean.length <= 1) return clean;
    const dv = clean.slice(-1);
    let cuerpo = clean.slice(0, -1).replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    return cuerpo + '-' + dv;
}
function partirRut(value) {
    const clean = limpiarRutInput(value);
    if (clean.length <= 1) return {rut: clean, dv: ''};
    return {rut: clean.slice(0, -1), dv: clean.slice(-1)};
}
function sincronizarRutHidden() {
    const visible = document.getElementById('rut_visible');
    const rut = document.getElementById('rut');
    const dv = document.getElementById('dv');
    if (!visible || !rut || !dv) return;
    const partes = partirRut(visible.value);
    rut.value = partes.rut;
    dv.value = partes.dv;
    visible.value = formatearRutCompleto(visible.value);
}
async function marcarSinRut() {
    const visible = document.getElementById('rut_visible');
    const rut = document.getElementById('rut');
    const dv = document.getElementById('dv');
    const btn = event && event.currentTarget ? event.currentTarget : null;

    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Generando';
    }

    try {
        const res = await fetch('registro_nuevo_usuarios.php?action=generar_rut_provisorio', { cache: 'no-store' });
        const data = await res.json();

        if (!data || !data.ok) throw new Error('No se pudo generar desde servidor');

        visible.value = data.rut_visible || formatearRutCompleto(String(data.rut || '') + String(data.dv || ''));
        rut.value = data.rut || '';
        dv.value = data.dv || '';
    } catch (e) {
        /* Respaldo local si falla el fetch. El servidor igual valida y guarda. */
        const n = String(99000000 + Math.floor(Math.random() * 999999));
        visible.value = formatearRutCompleto(n + '0');
        rut.value = n;
        dv.value = '0';
    }

    if (btn) {
        btn.disabled = false;
        btn.innerHTML = '<i class="fas fa-wand-magic-sparkles"></i> Sin RUT';
    }
}
function normalizarMacJs(mac) {
    const textoOriginal = String(mac || '').trim();
    if (/^SIN-MAC-/i.test(textoOriginal)) return textoOriginal.toUpperCase();
    const raw = textoOriginal.toUpperCase().replace(/[^A-F0-9]/g, '');
    if (raw.length !== 12) return textoOriginal;
    return raw.match(/.{1,2}/g).join('-');
}

function formatearMacEnVivoRegistro(input) {
    if (!input) return;
    const valorOriginal = String(input.value || '');
    if (/^SIN-MAC-/i.test(valorOriginal.trim())) {
        input.value = valorOriginal.toUpperCase();
        return;
    }
    const raw = valorOriginal.toUpperCase().replace(/[^A-F0-9]/g, '').slice(0, 12);
    input.value = raw.match(/.{1,2}/g)?.join('-') || '';
}

function formatearKeyWindowsRegistro(input) {
    if (!input) return;
    const raw = String(input.value || '').toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 25);
    input.value = raw.match(/.{1,5}/g)?.join('-') || '';
}
function textoEquipoBusqueda(e) {
    return String([
        e.nombre_equipo || '', e.mac || '', e.usuario_asignado || '', e.sucursal_usuario || '',
        e.area_usuario || '', e.marca_modelo || '', e.numero_serie || '', e.windows || '',
        e.procesador || '', e.memoria || '', e.tipo_equipo || '', e.nlicencia || ''
    ].join(' ')).toLowerCase();
}

function seleccionarModoPc(modo) {
    const box = document.getElementById('equipo_resultados');
    if (modo === 'nuevo') {
        if (box) { box.classList.remove('show'); box.innerHTML = ''; }
    }
}

function limpiarEquipoSeleccionado() {
    if (!confirm('¿Limpiar los datos del computador asignado?')) return;
    equipoSeleccionadoRegistro = null;
    ['equipo_search','mac_pc','nombre_equipo','marca_modelo','tipo_equipo','numero_serie','windows','nlicencia','procesador','memoria','tipo_disco','fecha_compra_pc'].forEach(id => {
        const el = document.getElementById(id);
        if (el) el.value = '';
    });
    const wifi = document.getElementById('wifi');
    if (wifi) wifi.value = '';
    const estado = document.getElementById('estado_equipo');
    if (estado) estado.value = 'PC usado';
    const warning = document.getElementById('equipoWarning');
    if (warning) { warning.style.display = 'none'; warning.innerHTML = ''; }
    seleccionarModoPc('existente');
}

function renderEquiposResultadosRegistro(resultados) {
    const box = document.getElementById('equipo_resultados');
    if (!box) return;

    resultados = Array.isArray(resultados) ? resultados.slice(0, 80) : [];

    if (!resultados.length) {
        box.innerHTML = '<div class="live-empty">No encontré equipos con esa búsqueda.</div>';
        box.classList.add('show');
        window.__equiposFiltradosRegistro = [];
        return;
    }

    box.innerHTML = resultados.map((e, idx) => {
        const actual = e.usuario_asignado ? 'Actual: ' + e.usuario_asignado : 'Libre';
        const titulo = (e.nombre_equipo || 'Sin nombre equipo') + ' · ' + (e.mac || 'Sin MAC');
        const sub = actual + (e.sucursal_usuario ? ' · ' + e.sucursal_usuario : '') + (e.marca_modelo ? ' · ' + e.marca_modelo : '') + (e.nlicencia ? ' · Key cargada' : '');
        return `<button type="button" class="live-item" onclick="cargarEquipoDesdeResultado(${idx})">
            <span class="live-title">${escapeHtmlJs(titulo)}</span>
            <span class="live-sub">${escapeHtmlJs(sub)}</span>
        </button>`;
    }).join('');

    window.__equiposFiltradosRegistro = resultados;
    box.classList.add('show');
}

function filtrarEquiposExistentes() {
    const qOriginal = String(document.getElementById('equipo_search')?.value || '').trim();
    const q = qOriginal.toLowerCase();
    const box = document.getElementById('equipo_resultados');
    if (!box) return;

    clearTimeout(equipoLiveTimer);

    if (q.length < 2) {
        box.classList.remove('show');
        box.innerHTML = '';
        window.__equiposFiltradosRegistro = [];
        return;
    }

    box.innerHTML = '<div class="live-empty"><i class="fas fa-spinner fa-spin"></i> Buscando en la base de datos actual...</div>';
    box.classList.add('show');

    const seq = ++equipoLiveSeq;
    equipoLiveTimer = setTimeout(() => {
        fetch('registro_nuevo_usuarios.php?action=buscar_equipos_live&q=' + encodeURIComponent(qOriginal) + '&_=' + Date.now(), {cache:'no-store'})
            .then(r => r.json())
            .then(data => {
                if (seq !== equipoLiveSeq) return;
                if (data && data.ok && Array.isArray(data.equipos)) {
                    renderEquiposResultadosRegistro(data.equipos);
                    return;
                }
                const fallback = (equiposRegistroData || []).filter(e => textoEquipoBusqueda(e).includes(q)).slice(0, 80);
                renderEquiposResultadosRegistro(fallback);
            })
            .catch(() => {
                if (seq !== equipoLiveSeq) return;
                const fallback = (equiposRegistroData || []).filter(e => textoEquipoBusqueda(e).includes(q)).slice(0, 80);
                renderEquiposResultadosRegistro(fallback);
            });
    }, 160);
}
function cargarEquipoDesdeResultado(index) {
    const e = (window.__equiposFiltradosRegistro || [])[index];
    if (!e) return;
    seleccionarModoPc('existente');
    cargarEquipoData(e);
    const box = document.getElementById('equipo_resultados');
    if (box) box.classList.remove('show');
    const input = document.getElementById('equipo_search');
    if (input) input.value = (e.nombre_equipo || '') + (e.mac ? ' · ' + e.mac : '');
}
function normalizarEstadoPcRegistro(valor) {
    const v = String(valor || '').trim().toLowerCase();
    if (v === 'activo') return 'PC usado';
    if (v === 'equipo nuevo') return 'PC nuevo';
    if (v === 'compra masiva 2022') return 'PC usado';
    if (v === 'nuevo') return 'PC nuevo';
    if (v === 'usado') return 'PC usado';
    if (v === 'inactivo') return 'Inactivo';
    if (v === 'en taller') return 'En revisión';
    return valor || 'PC usado';
}
function cargarEquipoData(e) {
    equipoSeleccionadoRegistro = e || null;
    const warning = document.getElementById('equipoWarning');
    if (warning) { warning.style.display = 'none'; warning.innerHTML = ''; }
    document.getElementById('mac_pc').value = normalizarMacJs(e.mac || '');
    document.getElementById('nombre_equipo').value = e.nombre_equipo || '';
    document.getElementById('marca_modelo').value = e.marca_modelo || '';
    document.getElementById('tipo_equipo').value = e.tipo_equipo || '';
    document.getElementById('numero_serie').value = e.numero_serie || '';
    document.getElementById('windows').value = e.windows || '';
    if (document.getElementById('nlicencia')) { document.getElementById('nlicencia').value = e.nlicencia || ''; formatearKeyWindowsRegistro(document.getElementById('nlicencia')); }
    document.getElementById('procesador').value = e.procesador || '';
    document.getElementById('memoria').value = e.memoria || '';
    if (e.tipo_disco) document.getElementById('tipo_disco').value = e.tipo_disco || '';
    if (e.wifi) document.getElementById('wifi').value = e.wifi || '';
    if (e.estado_equipo) {
        const estadoActualPc = normalizarEstadoPcRegistro(e.estado_equipo || '');
        const estadoEl = document.getElementById('estado_equipo');
        if (estadoEl) estadoEl.value = estadoActualPc;
    }
    if (e.fecha_compra && e.fecha_compra !== '0000-00-00') document.getElementById('fecha_compra_pc').value = String(e.fecha_compra).substring(0,10);

    if (e.usuario_asignado && warning) {
        const nombreFormulario = String(document.getElementById('nombre')?.value || '').trim();
        if (nombreFormulario !== '') {
            warning.innerHTML = '<b>Ojo:</b> este PC actualmente aparece asignado a <b>' + escapeHtmlJs(e.usuario_asignado) + '</b>. Como estás registrando/editando un usuario, al guardar se reasignará a ese usuario.';
        } else {
            warning.innerHTML = '<b>Ojo:</b> este PC actualmente aparece asignado a <b>' + escapeHtmlJs(e.usuario_asignado) + '</b>. Como no hay usuario cargado en el paso 1, al guardar solo se editarán los datos del PC y se conservará esa asignación.';
        }
        warning.style.display = 'block';
    }
}
function cargarEquipoExistente() {
    const sel = document.getElementById('equipo_existente');
    if (!sel || !sel.value) return;
    try { cargarEquipoData(JSON.parse(sel.value)); } catch (err) {}
}
function escapeHtmlJs(value) {
    return String(value || '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[m]));
}
function filtrarAnexosDisponiblesRegistro(mostrarTodo = false) {
    const q = String(document.getElementById('anexo_search')?.value || '').toLowerCase().trim();
    const box = document.getElementById('anexo_resultados');
    if (!box) return;

    let resultados = (anexosRegistroData || []).filter(a => {
        const txt = String(a.search || '').toLowerCase();
        return q === '' ? true : txt.includes(q);
    }).slice(0, 200);

    if (!mostrarTodo && q.length < 1) {
        box.classList.remove('show');
        box.innerHTML = '';
        return;
    }

    if (!resultados.length) {
        box.innerHTML = '<div class="live-empty">No hay anexos con esa búsqueda. Prueba con otro número, sucursal o nombre.</div>';
        box.classList.add('show');
        window.__anexosFiltradosRegistro = [];
        return;
    }

    box.innerHTML = resultados.map((a, idx) => {
        const estadoReal = String(a.estado_real || '').toUpperCase();
        const libre = !!a.puede_usarse || estadoReal === 'LIBRE PARA ASIGNAR';
        const ocupadoSistema = estadoReal === 'OCUPADO EN SISTEMA';
        const ocupadoExcel = estadoReal === 'OCUPADO SEGUN EXCEL';
        const compartido = estadoReal === 'COMPARTIDO';
        const titulo = 'Anexo ' + (a.anexo || 'N/A') + (a.sucursal ? ' · ' + a.sucursal : '');
        let asignado = '';
        if (compartido) {
            asignado = 'Compartido' + (a.asignado_en_usuarios ? ': lo usan ' + a.asignado_en_usuarios : (a.nombre_excel ? ': ' + a.nombre_excel : ''));
        } else if (ocupadoSistema && a.asignado_en_usuarios) {
            asignado = 'Asignado a: ' + a.asignado_en_usuarios;
        } else if (ocupadoExcel && a.nombre_excel) {
            asignado = 'Asignado a: ' + a.nombre_excel;
        } else if (ocupadoExcel) {
            asignado = 'Anexo ocupado';
        } else {
            asignado = 'Libre para asignar';
        }
        const persona = compartido
            ? asignado
            : (ocupadoSistema
                ? (a.asignado_en_usuarios || '')
                : (ocupadoExcel ? (a.nombre_excel || '') : 'Disponible'));
        const sucursalTxt = a.sucursal ? 'Sucursal: ' + a.sucursal : 'Sin sucursal';
        const sub = [
            sucursalTxt,
            persona
        ].filter(Boolean).join(' · ');
        const pill = libre
            ? '<span class="anexo-pill-free">' + (compartido ? 'Compartido' : 'Usar') + '</span>'
            : `<span class="anexo-pill-busy ${ocupadoExcel ? 'anexo-pill-excel' : ''}">Ocupado</span>`;
        const disabledClass = libre ? '' : ' disabled';
        const action = libre ? `onclick="cargarAnexoDesdeResultado(${idx})"` : `onclick="alert('Este anexo no está libre para asignar. ${escapeHtmlJs(asignado)}')"`;
        return `<button type="button" class="live-item anexo-item${disabledClass}" ${action}>
            <span>
                <span class="live-title">${escapeHtmlJs(titulo)}</span>
                <span class="live-sub">${escapeHtmlJs(sub)}</span>
            </span>
            ${pill}
        </button>`;
    }).join('');

    window.__anexosFiltradosRegistro = resultados;
    box.classList.add('show');
}

function cargarAnexoDesdeResultado(index) {
    const a = (window.__anexosFiltradosRegistro || [])[index];
    if (!a) return;

    const estadoReal = String(a.estado_real || '').toUpperCase();
    const libre = !!a.puede_usarse || estadoReal === 'LIBRE PARA ASIGNAR';
    if (!libre) {
        const asignado = a.asignado_en_usuarios || a.nombre_excel || 'ocupado';
        alert('Este anexo no está libre para asignar. Está asociado a: ' + asignado + '.');
        return;
    }

    const anexo = document.getElementById('anexo');
    const mac = document.getElementById('mac_celular');
    const buscador = document.getElementById('anexo_search');
    const box = document.getElementById('anexo_resultados');
    const preview = document.getElementById('anexo_preview');

    if (anexo) anexo.value = a.anexo || '';
    if (mac && a.mac) mac.value = normalizarMacJs(a.mac);
    if (buscador) buscador.value = 'Anexo ' + (a.anexo || '') + (a.sucursal ? ' · ' + a.sucursal : '');

    if (preview) {
        const detalle = 'Seleccionado: anexo ' + (a.anexo || 'N/A') +
            (a.sucursal ? ' · Sucursal: ' + a.sucursal : '') +
            '. Al guardar, quedará en usuarios.anexo. Puedes escribir o corregir la MAC antes de guardar.';
        preview.textContent = detalle;
        preview.classList.add('show');
    }

    if (box) {
        box.classList.remove('show');
        box.innerHTML = '';
    }
}
function filtrarImpresorasExistentes() {
    const q = String(document.getElementById('impresora_search')?.value || '').toLowerCase().trim();
    const box = document.getElementById('impresora_resultados');
    if (!box) return;

    if (q.length < 2) {
        box.classList.remove('show');
        box.innerHTML = '';
        return;
    }

    const resultados = (impresorasRegistroData || []).filter(p => String(p.search || '').toLowerCase().includes(q)).slice(0, 60);

    if (!resultados.length) {
        box.innerHTML = '<div class="live-empty">No encontré impresoras con esa búsqueda.</div>';
        box.classList.add('show');
        return;
    }

    box.innerHTML = resultados.map((p, idx) => {
        const titulo = (p.label || 'Impresora sin nombre') + ' · HH ' + (p.hh || 'N/A');
        const sub = 'IP ' + (p.ip || 'N/A') + (p.tipo_uso ? ' · ' + p.tipo_uso : '') + (p.numero_serie ? ' · S/N ' + p.numero_serie : '');
        return `<button type="button" class="live-item" onclick="cargarImpresoraDesdeResultado(${idx})">
            <span class="live-title">${escapeHtmlJs(titulo)}</span>
            <span class="live-sub">${escapeHtmlJs(sub)}</span>
        </button>`;
    }).join('');

    window.__impresorasFiltradasRegistro = resultados;
    box.classList.add('show');
}
function cargarImpresoraDesdeResultado(index) {
    const p = (window.__impresorasFiltradasRegistro || [])[index];
    if (!p) return;
    document.getElementById('impresora_asig').value = p.value || '';
    const input = document.getElementById('impresora_search');
    if (input) input.value = (p.label || '') + (p.hh ? ' · HH ' + p.hh : '');
    const box = document.getElementById('impresora_resultados');
    if (box) box.classList.remove('show');
}
function seleccionarImpresora() {
    const sel = document.getElementById('impresora_select');
    document.getElementById('impresora_asig').value = sel.value || '';
}
function valorCampoRegistro(id) {
    return String(document.getElementById(id)?.value || '').trim();
}

function hayDatosModuloRegistro(ids) {
    return ids.some(id => valorCampoRegistro(id) !== '');
}


function mostrarMensajePaginaRegistro(mensaje, tipo = 'err') {
    const box = document.getElementById('mensajePaginaRegistro');
    if (!box) return;
    const clase = tipo === 'ok' ? 'ok' : 'err';
    const icono = tipo === 'ok' ? 'fa-check-circle' : 'fa-triangle-exclamation';
    box.innerHTML = `<div class="alert ${clase}"><i class="fas ${icono}"></i> ${escapeHtmlJs(mensaje)}</div>`;
    box.scrollIntoView({behavior:'smooth', block:'start'});
}

function confirmarRegistro() {
    sincronizarRutHidden();

    const nombre = valorCampoRegistro('nombre');
    const correo = valorCampoRegistro('correo');
    const passCorreo = valorCampoRegistro('pass_correo');
    const anexo = valorCampoRegistro('anexo');
    const celular = valorCampoRegistro('celular');
    const modeloCelular = valorCampoRegistro('modelo_celular');
    const numeroFijo = valorCampoRegistro('numero_fijo');
    const modeloFijo = valorCampoRegistro('modelo_telefono_fijo');
    const impresora = valorCampoRegistro('impresora_asig');
    const usuarioRemoto = valorCampoRegistro('usuario_remoto');
    const servidor = valorCampoRegistro('servidor');
    const ipRemoto = valorCampoRegistro('ip_remoto');
    const claveRemoto = valorCampoRegistro('clave_remoto');
    const usuarioSap = valorCampoRegistro('usuario_sap');
    const licenciaSap = valorCampoRegistro('licencia_sap');
    const claveSap = valorCampoRegistro('clave_sap');
    const cotizador = valorCampoRegistro('cotizador');
    const claveCotizador = valorCampoRegistro('clave_cotizador');

    const nombreEquipo = valorCampoRegistro('nombre_equipo');
    const marcaModelo = valorCampoRegistro('marca_modelo');
    const tipoEquipo = valorCampoRegistro('tipo_equipo');
    const numeroSerie = valorCampoRegistro('numero_serie');
    const windows = valorCampoRegistro('windows');
    const procesador = valorCampoRegistro('procesador');
    const memoria = valorCampoRegistro('memoria');
    const tipoDisco = valorCampoRegistro('tipo_disco');
    const wifi = valorCampoRegistro('wifi');
    const fechaCompra = valorCampoRegistro('fecha_compra_pc');
    const keyWindows = valorCampoRegistro('nlicencia');
    const macPc = normalizarMacJs(valorCampoRegistro('mac_pc'));
    const macCelular = normalizarMacJs(valorCampoRegistro('mac_celular'));

    if (document.getElementById('mac_pc')) document.getElementById('mac_pc').value = macPc;
    if (document.getElementById('mac_celular')) document.getElementById('mac_celular').value = macCelular;
    if (document.getElementById('nlicencia')) formatearKeyWindowsRegistro(document.getElementById('nlicencia'));

    const hayDatosUsuario = hayDatosModuloRegistro(['nombre','rut_visible','area','cargo','sucursal']);
    const hayDatosCorreo = correo !== '' || passCorreo !== '';
    const hayDatosTelefono = anexo !== '' || macCelular !== '' || celular !== '' || modeloCelular !== '' || numeroFijo !== '' || modeloFijo !== '';
    const hayDatosPc = macPc !== '' || nombreEquipo !== '' || marcaModelo !== '' || tipoEquipo !== '' || numeroSerie !== '' || windows !== '' || procesador !== '' || memoria !== '' || tipoDisco !== '' || wifi !== '' || fechaCompra !== '' || keyWindows !== '';
    const hayDatosImpresion = impresora !== '';
    const hayDatosRemotoSap = usuarioRemoto !== '' || servidor !== '' || ipRemoto !== '' || claveRemoto !== '' || usuarioSap !== '' || licenciaSap !== '' || claveSap !== '' || cotizador !== '' || claveCotizador !== '';

    if (!hayDatosUsuario && !hayDatosCorreo && !hayDatosTelefono && !hayDatosPc && !hayDatosImpresion && !hayDatosRemotoSap) {
        mostrarMensajePaginaRegistro('No hay datos para guardar. Puedes registrar un usuario completo o guardar un módulo independiente: PC, remoto/SAP, teléfono o impresora.');
        return false;
    }

    /*
       Restricción visual:
       Si se ingresó correo, debe existir usuario. No usamos confirm() del navegador;
       el aviso se muestra dentro de la página.
    */
    if (!nombre && hayDatosCorreo) {
        mostrarMensajePaginaRegistro('Para guardar un correo debes completar primero los datos del usuario. El correo no se guarda libre sin usuario.');
        return false;
    }

    const usuarioAnterior = equipoSeleccionadoRegistro && equipoSeleccionadoRegistro.usuario_asignado
        ? String(equipoSeleccionadoRegistro.usuario_asignado).trim()
        : '';

    if (usuarioAnterior && nombre && usuarioAnterior.toLowerCase() !== nombre.toLowerCase()) {
        return confirm(
            'Este PC actualmente está asignado a: ' + usuarioAnterior + '\n\n' +
            'Si guardas, el sistema lo reasignará a: ' + nombre + '.\n\n' +
            '¿Confirmas el cambio?'
        );
    }

    /*
       Ya no se muestra la advertencia del navegador cuando no hay usuario.
       PC, anexo, remoto/SAP, impresora y teléfono pueden guardarse como LIBRE / SIN ASIGNAR.
       El correo queda bloqueado arriba.
    */
    return true;
}
function limpiarRegistro() {
    if (!confirm('¿Limpiar todos los campos del registro?')) return;
    document.getElementById('formRegistro').reset();
    equipoSeleccionadoRegistro = null;
    document.getElementById('rut').value = '';
    document.getElementById('dv').value = '';
    document.getElementById('impresora_asig').value = '';
    ['equipo_resultados','impresora_resultados','anexo_resultados'].forEach(id => {
        const box = document.getElementById(id);
        if (box) { box.classList.remove('show'); box.innerHTML = ''; }
    });
    const anexoPreview = document.getElementById('anexo_preview');
    if (anexoPreview) { anexoPreview.classList.remove('show'); anexoPreview.textContent = ''; }
}
document.addEventListener('click', function(e){
    const equipoZona = e.target.closest('.pc');
    const impresoraZona = e.target.closest('.print');
    const anexoZona = e.target.closest('.mobile');
    if (!equipoZona) {
        const box = document.getElementById('equipo_resultados');
        if (box) box.classList.remove('show');
    }
    if (!impresoraZona) {
        const box = document.getElementById('impresora_resultados');
        if (box) box.classList.remove('show');
    }
    if (!anexoZona) {
        const box = document.getElementById('anexo_resultados');
        if (box) box.classList.remove('show');
    }
});

document.addEventListener('DOMContentLoaded', function(){
    mostrarPasoRegistro(1);
    seleccionarModoPc('existente');
    ['mac_pc','nombre_equipo','marca_modelo','numero_serie','tipo_equipo','procesador','memoria','tipo_disco','windows','nlicencia','wifi','estado_equipo','fecha_compra_pc'].forEach(id => {
        const el = document.getElementById(id);
        if (el) el.addEventListener('focus', () => seleccionarModoPc('nuevo'));
    });
    const rutVisible = document.getElementById('rut_visible');
    if (rutVisible) {
        rutVisible.addEventListener('input', sincronizarRutHidden);
        rutVisible.addEventListener('blur', sincronizarRutHidden);
    }

    ['mac_pc','mac_celular'].forEach(id => {
        const el = document.getElementById(id);
        if (el) {
            el.addEventListener('input', () => formatearMacEnVivoRegistro(el));
            el.addEventListener('paste', () => setTimeout(() => formatearMacEnVivoRegistro(el), 0));
            el.addEventListener('blur', () => { el.value = normalizarMacJs(el.value); });
        }
    });

    const keyWindows = document.getElementById('nlicencia');
    if (keyWindows) {
        keyWindows.addEventListener('input', () => formatearKeyWindowsRegistro(keyWindows));
        keyWindows.addEventListener('paste', () => setTimeout(() => formatearKeyWindowsRegistro(keyWindows), 0));
        keyWindows.addEventListener('blur', () => formatearKeyWindowsRegistro(keyWindows));
    }
});

let pasoRegistroActual = 1;
const totalPasosRegistro = 7;

function validarPasoRegistro(paso) {
    // No bloqueamos el avance: puedes registrar solo usuario, solo PC, o completar por partes.
    return true;
}

function mostrarPasoRegistro(paso) {
    paso = Math.max(1, Math.min(totalPasosRegistro, parseInt(paso, 10) || 1));
    pasoRegistroActual = paso;

    document.querySelectorAll('.wizard-panel').forEach(panel => {
        panel.classList.toggle('active', parseInt(panel.dataset.step, 10) === paso);
    });

    document.querySelectorAll('.wizard-dot').forEach(dot => {
        const n = parseInt(dot.dataset.step, 10);
        dot.classList.toggle('active', n === paso);
        dot.classList.toggle('done', n < paso);
    });

    const page = document.querySelector('.page');
    if (page) page.scrollTo({ top: 0, behavior: 'smooth' });
}

function siguientePasoRegistro() {
    if (!validarPasoRegistro(pasoRegistroActual)) return;
    mostrarPasoRegistro(pasoRegistroActual + 1);
}

function pasoAnteriorRegistro() {
    mostrarPasoRegistro(pasoRegistroActual - 1);
}

function irPasoRegistro(paso) {
    paso = parseInt(paso, 10) || 1;
    mostrarPasoRegistro(paso);
}

</script>
</body>
</html>
